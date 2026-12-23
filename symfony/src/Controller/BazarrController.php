<?php

namespace App\Controller;

use App\Controller\Concerns\ApiClientErrorTrait;
use App\Entity\ServiceInstance;
use App\Service\Cache\BazarrIndexRefresher;
use App\Service\ConfigService;
use App\Service\Media\BazarrClient;
use App\Service\Media\BazarrLangs;
use App\Service\Media\BazarrPosterResolver;
use App\Service\Media\BazarrSubtitleIndex;
use App\Service\Media\ServiceHealthCache;
use App\Service\ServiceInstanceProvider;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin-only Bazarr subtitle-management section: the Wanted shell plus the
 * Movies/Series/History tabs, all under one route prefix so
 * ServiceRouteGuardSubscriber's `app_bazarr_` rule covers every page. The
 * `app_bazarr_api_*` JSON routes are carved out of that rule
 * (`exclude_prefix`) — background fetches need the JSON error shape below,
 * not a 302 to HTML.
 *
 * Fails closed like every other media-client controller: an unreachable or
 * unconfigured Bazarr renders the shell with the error banner instead of a
 * 500, matching Tautulli/UniFi.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/bazarr', name: 'app_bazarr_')]
class BazarrController extends AbstractController
{
    use ApiClientErrorTrait;

    /** Landing "most missing" poster row: enough to fill a horizontal scroller without becoming a scroll itself. */
    private const MOST_MISSING_LIMIT = 16;

    /** Coalescing marker for apiRefresh()'s inline rebuild — see that method's docblock. */
    private const INLINE_REFRESH_MARKER = 'bazarr_subtitle_index.inline_refresh';

    /** cache.app flag: this Bazarr has no job queue (404 on /system/jobs, Bazarr < 1.6). */
    private const JOB_LOOKUP_TIMEOUT = 10;
    private const JOBS_UNSUPPORTED_KEY = 'bazarr.jobs_unsupported';
    private const JOBS_UNSUPPORTED_TTL = 3600;

    /**
     * Seconds. Must outlive apiRefresh()'s worst-case inline run (two
     * library-budget lists + two badges calls, plus a margin for processing)
     * or a double-clicked Retry could stack a second rebuild behind a
     * still-running first one. apiRefresh() also uses it as its PHP time
     * limit, so the run is cut off before the marker can expire under it.
     */
    private const INLINE_REFRESH_MARKER_TTL = 2 * BazarrClient::LIBRARY_TIMEOUT + 2 * BazarrClient::DEFAULT_TIMEOUT + 10;

    /**
     * PHP time limit for the /providers/* actions: past the client budget so
     * a slow provider answers with Prismarr's JSON error, not a fatal page
     * (PHP_MAX_EXECUTION_TIME can be lowered, and FrankenPHP's limit is
     * wall-clock).
     */
    private const PROVIDER_TIME_LIMIT = BazarrClient::PROVIDER_TIMEOUT + 35;

    public function __construct(
        private readonly BazarrClient $bazarr,
        private readonly ConfigService $config,
        private readonly LoggerInterface $logger,
        private readonly BazarrSubtitleIndex $bazarrIndex,
        private readonly ServiceInstanceProvider $instances,
        private readonly BazarrPosterResolver $posters,
    ) {}

    #[Route('', name: 'index')]
    public function index(Request $request): Response
    {
        $error = false;
        $items = [];
        $counts = ['movies' => 0, 'episodes' => 0, 'providers' => 0];
        $warming = false;

        try {
            if (!$this->bazarr->ping()) {
                $error = true;
            } else {
                $badges      = $this->bazarrIndex->badgeCounts();
                $mostMissing = $this->bazarrIndex->mostMissing();

                $counts  = $badges['counts'];
                $warming = $badges['state'] === 'warming' || $mostMissing['state'] === 'warming';

                $items = $mostMissing['items'];
                // Merge the two per-kind candidate lists, re-rank across kinds with
                // the rule the old buildMostMissing() used, and cut to the strip's
                // size.
                usort($items, static fn (array $a, array $b): int
                    => ($b['missingCount'] <=> $a['missingCount']) ?: strcasecmp($a['title'], $b['title']));
                $items = array_slice($items, 0, self::MOST_MISSING_LIMIT);

                // Posters are joined HERE, from MediaLibraryCache, so their
                // freshness follows the library rather than the Bazarr window.
                $moviePosters  = $this->posters->postersFor('movie');
                $seriesPosters = $this->posters->postersFor('series');
                foreach ($items as $i => $item) {
                    $map = $item['kind'] === 'movie' ? $moviePosters : $seriesPosters;
                    $items[$i]['poster'] = $item['id'] !== null ? ($map[$item['id']] ?? null) : null;
                }
            }
        } catch (\Throwable $e) {
            $error = true;
            $this->logger->warning('Bazarr index failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        return $this->renderBazarrView($request, 'wanted', [
            'error'        => $error,
            'counts'       => $counts,
            'most_missing' => $items,
            'warming'      => $warming,
            'service_url'  => $this->config->get('bazarr_url'),
        ]);
    }

    /**
     * Two response shapes, one URL:
     *  - a normal request renders the full page (shell + nav + the frame with
     *    this view's content already inside it — no double fetch);
     *  - a Turbo frame navigation (the `Turbo-Frame` request header, set
     *    automatically by Turbo) renders ONLY the frame.
     *
     * The frame response MUST still contain the <turbo-frame id="bazarr-view">
     * element: Turbo locates the replacement by matching that id inside the
     * response, and a bare inner fragment leaves the frame empty with a
     * "Response has no matching <turbo-frame>" console error. That is what
     * bazarr/_bare.html.twig exists for.
     *
     * Vary: Turbo-Frame because both shapes share one URL.
     *
     * @param array<string, mixed> $params
     */
    private function renderBazarrView(Request $request, string $view, array $params): Response
    {
        $frame    = $request->headers->get('Turbo-Frame') !== null;
        $template = $frame ? 'bazarr/_bare.html.twig' : 'bazarr/_shell.html.twig';

        $response = $this->render($template, $params + ['view' => $view]);
        $response->setVary('Turbo-Frame');

        return $response;
    }

    #[Route('/movies', name: 'movies')]
    public function movies(Request $request): Response
    {
        $error = false;
        $cards = [];
        $languages = [];
        $warming = false;

        try {
            if (!$this->bazarr->ping()) {
                $error = true;
            } else {
                $out     = $this->bazarrIndex->movieCards();
                $warming = $out['state'] === 'warming';
                $cards     = $out['cards'];
                $languages = $out['languages'];

                $posters = $this->posters->postersFor('movie');
                foreach ($cards as $i => $card) {
                    $cards[$i]['poster'] = $card['movieId'] !== null ? ($posters[$card['movieId']] ?? null) : null;
                }
            }
        } catch (\Throwable $e) {
            $error = true;
            $this->logger->warning('Bazarr movies failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        return $this->renderBazarrView($request, 'movies', [
            'error'       => $error,
            'cards'       => $cards,
            'languages'   => $languages,
            'warming'     => $warming,
            'service_url' => $this->config->get('bazarr_url'),
        ]);
    }

    #[Route('/series', name: 'series')]
    public function series(Request $request): Response
    {
        $error = false;
        $cards = [];
        $languages = [];
        $warming = false;

        try {
            if (!$this->bazarr->ping()) {
                $error = true;
            } else {
                $out     = $this->bazarrIndex->seriesCards();
                $warming = $out['state'] === 'warming';
                $cards     = $out['cards'];
                $languages = $out['languages'];

                $posters = $this->posters->postersFor('series');
                foreach ($cards as $i => $card) {
                    $cards[$i]['poster'] = $card['seriesId'] !== null ? ($posters[$card['seriesId']] ?? null) : null;
                }
            }
        } catch (\Throwable $e) {
            $error = true;
            $this->logger->warning('Bazarr series failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        return $this->renderBazarrView($request, 'series', [
            'error'       => $error,
            'cards'       => $cards,
            'languages'   => $languages,
            'warming'     => $warming,
            'service_url' => $this->config->get('bazarr_url'),
        ]);
    }

    /** Rows per History card; each card pages independently. */
    public const HISTORY_PAGE_SIZE = 50;

    /**
     * Subtitle history, one 50-row slice per card. Rendering Bazarr's whole
     * history (~13k rows / 4 MB on a real install) took the page 7-11 s.
     * `movies_page` / `episodes_page` are 1-based and independent, so paging
     * one card keeps the other where it was. A card whose fetch fails gets
     * the error banner instead of "No history", without discarding the other.
     */
    #[Route('/history', name: 'history')]
    public function history(Request $request): Response
    {
        $pages = [
            'movies'   => self::parseHistoryPage($request->query->all()['movies_page'] ?? null),
            'episodes' => self::parseHistoryPage($request->query->all()['episodes_page'] ?? null),
        ];
        $error = false;
        $cards = [];

        try {
            if (!$this->bazarr->ping()) {
                $error = true;
            } else {
                foreach ($pages as $kind => $page) {
                    $start = ($page - 1) * self::HISTORY_PAGE_SIZE;
                    $slice = $this->bazarr->getHistoryPage($kind, $start, self::HISTORY_PAGE_SIZE);
                    // Past the end (stale link, hand-edited URL): clamp to the last page, once.
                    if ($slice !== null && $slice['rows'] === [] && $slice['total'] > 0) {
                        $page = max(1, (int) ceil($slice['total'] / self::HISTORY_PAGE_SIZE));
                        $pages[$kind] = $page;
                        $start = ($page - 1) * self::HISTORY_PAGE_SIZE;
                        $slice = $this->bazarr->getHistoryPage($kind, $start, self::HISTORY_PAGE_SIZE);
                    }
                    $cards[$kind] = [
                        'error' => $slice === null,
                        'rows'  => $slice['rows'] ?? [],
                        'total' => $slice['total'] ?? 0,
                        'page'  => $page,
                        'from'  => $start + 1,
                        'to'    => $start + count($slice['rows'] ?? []),
                    ];
                }
                $error = $cards['movies']['error'] && $cards['episodes']['error'];
            }
        } catch (\Throwable $e) {
            $error = true;
            $this->logger->warning('Bazarr history failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        return $this->render('bazarr/history.html.twig', [
            'error'       => $error,
            'cards'       => $cards,
            'pages'       => $pages,
            'page_size'   => self::HISTORY_PAGE_SIZE,
            'service_url' => $this->config->get('bazarr_url'),
        ]);
    }

    /** Upper bound on a History page number (100000 x 50 rows) — keeps `($page-1)*50` far from int overflow. */
    private const HISTORY_MAX_PAGE = 100000;

    /** Junk (arrays, non-numerics, overflow) lands on page 1 / the cap, never a 400 or a TypeError. */
    public static function parseHistoryPage(mixed $raw): int
    {
        if (!is_string($raw) && !is_int($raw)) {
            return 1;
        }
        $v = filter_var($raw, FILTER_VALIDATE_INT);
        if ($v === false) {
            // Digits-only but too big for an int => cap; anything else => page 1.
            return is_string($raw) && ctype_digit($raw) ? self::HISTORY_MAX_PAGE : 1;
        }

        return max(1, min(self::HISTORY_MAX_PAGE, $v));
    }

    /**
     * Episode drill-down for one Sonarr series. `series_title` and
     * `series_tracked` come from a per-id getSeries([$seriesId]) lookup —
     * best-effort: a miss falls back to a generic "Series #{id}" heading and
     * an unknown (null) tracked state. A failed EPISODE fetch shows the error
     * banner rather than an empty table (getEpisodes() answers [] on failure).
     */
    #[Route('/series/{seriesId}', name: 'series_detail', requirements: ['seriesId' => '\d+'])]
    public function seriesDetail(int $seriesId): Response
    {
        $error = false;
        $episodes = [];
        $seriesTitle = null;
        $seriesTracked = null;

        try {
            if (!$this->bazarr->ping()) {
                $error = true;
            } else {
                $episodes = $this->bazarr->getEpisodes($seriesId);
                if ($this->bazarr->getLastError() !== null) {
                    $error = true;
                } else {
                    foreach ($this->bazarr->getSeries([$seriesId]) as $s) {
                        if ((int) ($s['sonarrSeriesId'] ?? 0) === $seriesId) {
                            $seriesTitle = (string) ($s['title'] ?? '');
                            // Same rule as computeSeriesStatus(): no language
                            // profile means Bazarr isn't tracking it.
                            $seriesTracked = ($s['profileId'] ?? null) !== null;
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $error = true;
            $this->logger->warning('Bazarr series detail failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        return $this->render('bazarr/series_detail.html.twig', [
            'error'        => $error,
            'series_id'    => $seriesId,
            'series_title' => $seriesTitle,
            'series_tracked' => $seriesTracked,
            'episodes'     => $episodes,
            'service_url'  => $this->config->get('bazarr_url'),
        ]);
    }

    /**
     * Manual subtitle search for one Radarr movie. searchMovie() returns a
     * provider-result list, either bare or wrapped in a `{data: [...]}`
     * envelope depending on the Bazarr version — the `$r['data'] ?? $r`
     * unwrap handles both.
     */
    #[Route('/api/search/movie/{radarrId}', name: 'api_search_movie', methods: ['GET'], requirements: ['radarrId' => '\d+'])]
    public function apiSearchMovie(int $radarrId): JsonResponse
    {
        set_time_limit(self::PROVIDER_TIME_LIMIT);
        $r = $this->bazarr->searchMovie($radarrId);

        return $r !== null
            ? $this->json(['ok' => true, 'results' => $r['data'] ?? $r])
            : $this->jsonClientError('Bazarr', $this->bazarr);
    }

    /**
     * Manual subtitle search for one Sonarr episode. Same envelope handling
     * as apiSearchMovie().
     */
    #[Route('/api/search/episode/{episodeId}', name: 'api_search_episode', methods: ['GET'], requirements: ['episodeId' => '\d+'])]
    public function apiSearchEpisode(int $episodeId): JsonResponse
    {
        set_time_limit(self::PROVIDER_TIME_LIMIT);
        $r = $this->bazarr->searchEpisode($episodeId);

        return $r !== null
            ? $this->json(['ok' => true, 'results' => $r['data'] ?? $r])
            : $this->jsonClientError('Bazarr', $this->bazarr);
    }

    /**
     * Present/missing subtitle languages for one Radarr movie, fetched by the
     * film-detail modal on open. Fail-closed like the badge it sits beside:
     * a gated (multi-instance) / untracked / absent movie — AND a genuinely
     * unreachable Bazarr — all answer the same 200 `tracked:false`, never a
     * JSON error. Reads via movieLanguagesSingle() (Task 8): the map is
     * consulted first (fresh or stale, zero extra Bazarr load), and only a
     * genuine hard miss makes ONE per-id `getMovies([$radarrId])` call rather
     * than waiting on the bulk 5,382-row refill — this endpoint answers for
     * exactly one movie per open, so the single-item fallback is safe here
     * (never call it from a grid/list — see BazarrSubtitleIndex::movieStatusSingle()
     * docblock and TemplateStructureGuardTest). Every failure path — gated,
     * untracked, absent, or a failed fallback fetch — still degrades to the
     * same untracked shape, so this action has nothing left to branch on; a
     * modal opening on a down Bazarr just renders no chips instead of an
     * error toast.
     */
    #[Route('/api/subtitles/movie/{radarrId}', name: 'api_subtitles_movie', methods: ['GET'], requirements: ['radarrId' => '\d+'])]
    public function apiSubtitlesMovie(int $radarrId): JsonResponse
    {
        return $this->json(['ok' => true, ...$this->bazarrIndex->movieLanguagesSingle($radarrId)]);
    }

    /**
     * Present/missing subtitle languages per Sonarr episode for one series,
     * fetched by the series-detail modal on open. Same fail-closed contract
     * as apiSubtitlesMovie(): the multi-instance Sonarr gate answers 200
     * `tracked:false, episodes:{}` (a bare sonarrEpisodeId is ambiguous across
     * two enabled Sonarr instances), and any other failure — an unreachable
     * Bazarr, an empty/absent series — degrades to `tracked:true` with an
     * empty or partial episodes map rather than a JSON error, since
     * BazarrClient::getEpisodes() already fails closed to `[]` on a transport
     * failure. Episodes missing `sonarrEpisodeId` are skipped — nothing to
     * key them by.
     *
     * Unlike the movie endpoint this reads BazarrClient directly rather than
     * through BazarrSubtitleIndex: there is no cross-request cache for the
     * per-episode detail (the series drill-down page is a low-traffic modal
     * open, not a badge rendered on every card), so the extra caching layer
     * would only add complexity for no real benefit here.
     */
    #[Route('/api/subtitles/series/{sonarrSeriesId}', name: 'api_subtitles_series', methods: ['GET'], requirements: ['sonarrSeriesId' => '\d+'])]
    public function apiSubtitlesSeries(int $sonarrSeriesId): JsonResponse
    {
        if (!$this->instances->hasExactlyOneEnabled(ServiceInstance::TYPE_SONARR)) {
            return $this->json(['ok' => true, 'tracked' => false, 'episodes' => []]);
        }

        $episodes = [];
        foreach ($this->bazarr->getEpisodes($sonarrSeriesId) as $episode) {
            if (!isset($episode['sonarrEpisodeId'])) {
                continue;
            }
            $episodes[(int) $episode['sonarrEpisodeId']] = BazarrLangs::extract($episode);
        }

        return $this->json(['ok' => true, 'tracked' => true, 'episodes' => $episodes]);
    }

    /**
     * One item's current subtitles (external files and embedded tracks, with
     * the path / database id the subtitle tools need) plus its missing
     * languages, for the subtitle modal's "Current subtitles" section.
     * Fail-closed like the language endpoints above: a bare Radarr/Sonarr id
     * is ambiguous across two enabled instances, and an absent item, a missing
     * series id or an unreachable Bazarr all answer `tracked:false`.
     * Pre-1.6 Bazarr has no subtitle `id`, so `id` is null (no Extract).
     */
    #[Route('/api/files/{kind}/{id}', name: 'api_files', methods: ['GET'], requirements: ['kind' => 'movie|episode', 'id' => '\d+'])]
    public function apiFiles(string $kind, int $id, Request $request): JsonResponse
    {
        $untracked = ['ok' => true, 'tracked' => false, 'subtitles' => [], 'missing' => []];
        if (!$this->instances->hasExactlyOneEnabled($kind === 'movie' ? ServiceInstance::TYPE_RADARR : ServiceInstance::TYPE_SONARR)) {
            return $this->json($untracked);
        }

        $item = null;
        if ($kind === 'movie') {
            $item = $this->bazarr->getMovies([$id])[0] ?? null;
        } else {
            $seriesId = $request->query->getInt('seriesId');
            if ($seriesId <= 0) {
                return $this->json($untracked);
            }
            foreach ($this->bazarr->getEpisodes($seriesId) as $episode) {
                if ((int) ($episode['sonarrEpisodeId'] ?? 0) === $id) {
                    $item = $episode;
                    break;
                }
            }
        }
        if (!is_array($item)) {
            return $this->json($untracked);
        }

        $subtitles = [];
        foreach (is_array($item['subtitles'] ?? null) ? $item['subtitles'] : [] as $s) {
            if (!is_array($s) || !is_string($s['code2'] ?? null) || $s['code2'] === '') {
                continue;
            }
            $path = is_string($s['path'] ?? null) && $s['path'] !== '' ? $s['path'] : null;
            $subtitles[] = [
                'name'     => (string) ($s['name'] ?? $s['code2']),
                'code2'    => $s['code2'],
                'path'     => $path,
                'forced'   => (bool) ($s['forced'] ?? false),
                'hi'       => (bool) ($s['hi'] ?? false),
                'id'       => is_numeric($s['id'] ?? null) ? (int) $s['id'] : null,
                'embedded' => $path === null,
            ];
        }
        $missing = [];
        foreach (is_array($item['missing_subtitles'] ?? null) ? $item['missing_subtitles'] : [] as $m) {
            if (!is_array($m) || !is_string($m['code2'] ?? null) || $m['code2'] === '') {
                continue;
            }
            $missing[] = [
                'name'   => (string) ($m['name'] ?? $m['code2']),
                'code2'  => $m['code2'],
                'forced' => (bool) ($m['forced'] ?? false),
                'hi'     => (bool) ($m['hi'] ?? false),
            ];
        }

        return $this->json(['ok' => true, 'tracked' => true, 'subtitles' => $subtitles, 'missing' => $missing]);
    }

    /**
     * Summary of Bazarr 1.6's job queue for the jobs chip: running and
     * pending counts plus the first running job's name, progress message and
     * percentage. `supported:false` hides the chip (Bazarr < 1.6, or the queue
     * couldn't be read).
     */
    #[Route('/api/jobs', name: 'api_jobs', methods: ['GET'])]
    public function apiJobs(CacheItemPoolInterface $cacheApp): JsonResponse
    {
        $out = ['ok' => true, 'supported' => false, 'running' => 0, 'pending' => 0, 'message' => null, 'progress' => null];

        // Review 2026-11-21 L5: a Bazarr without the queue answers 404, and
        // every 404 logs a warning. Remember it for an hour instead of asking
        // on every Bazarr page view (a settings save clears cache.app).
        $noQueue = $cacheApp->getItem(self::JOBS_UNSUPPORTED_KEY);
        if ($noQueue->isHit()) {
            return $this->json($out);
        }

        $jobs = $this->bazarr->getJobs();
        if ($jobs === null) {
            if ((int) ($this->bazarr->getLastError()['code'] ?? 0) === 404) {
                $cacheApp->save($noQueue->set(true)->expiresAfter(self::JOBS_UNSUPPORTED_TTL));

                return $this->json($out);
            }
            // Unreachable or failing is not "no queue": hide the chip for now
            // (supported unknown) and let it poll again.
            $out['ok']        = false;
            $out['supported'] = null;

            return $this->json($out);
        }
        $out['supported'] = true;

        foreach ($jobs as $job) {
            $status = $job['status'] ?? null;
            if ($status === 'pending') {
                $out['pending']++;
                continue;
            }
            if ($status !== 'running') {
                continue;
            }
            $out['running']++;
            if ($out['running'] > 1) {
                continue;
            }
            $name    = trim((string) ($job['job_name'] ?? ''));
            $detail  = trim((string) ($job['progress_message'] ?? ''));
            $message = implode(': ', array_filter([$name, $detail], fn(string $p) => $p !== ''));
            $out['message'] = $message !== '' ? $message : null;
            $max = (int) ($job['progress_max'] ?? 0);
            if (!empty($job['is_progress']) && $max > 0) {
                $out['progress'] = (int) max(0, min(100, round(100 * (int) ($job['progress_value'] ?? 0) / $max)));
            }
        }

        return $this->json($out);
    }

    /**
     * Bazarr's health issues for the badge in the Bazarr nav (batch 3).
     * `ok:false` hides the badge when Bazarr can't be read.
     */
    #[Route('/api/health', name: 'api_health', methods: ['GET'])]
    public function apiHealth(): JsonResponse
    {
        $issues = $this->bazarr->getHealth();

        return $this->json(['ok' => $issues !== null, 'issues' => $issues ?? []]);
    }

    /**
     * Sync / Translate / Extract one subtitle through Bazarr (queued as a job
     * on Bazarr's side). Same same-origin convention as the download routes.
     * Bazarr's refusals come back as a `reason` the modal translates; a
     * transport failure falls back to the generic client error.
     */
    #[Route('/api/subtitle-action', name: 'api_subtitle_action', methods: ['POST'])]
    public function apiSubtitleAction(Request $request): JsonResponse
    {
        set_time_limit(self::PROVIDER_TIME_LIMIT);
        $in = $request->request;
        $str = static fn(string $k): string => is_scalar($in->all()[$k] ?? null) ? trim((string) $in->all()[$k]) : '';
        $flag = static fn(string $k): bool => in_array($str($k), ['1', 'true', 'True'], true);

        $action      = $str('action');
        $type        = $str('type');
        $id          = ctype_digit($str('id')) ? (int) $str('id') : 0;
        $language    = $str('language');
        $path        = $str('path') !== '' ? $str('path') : null;
        $subtitlesId = ctype_digit($str('subtitles_id')) && (int) $str('subtitles_id') > 0 ? (int) $str('subtitles_id') : null;

        $valid = in_array($action, ['sync', 'translate', 'extract'], true)
            && in_array($type, ['movie', 'episode'], true)
            && $id > 0
            && preg_match('/^[A-Za-z]{2,3}([-_][A-Za-z]{2,4})?$/', $language) === 1
            && match ($action) {
                'sync'      => $path !== null,
                'extract'   => $subtitlesId !== null,
                'translate' => $path !== null || $subtitlesId !== null,
            };
        if (!$valid) {
            return $this->json(['ok' => false, 'error' => 'invalid request'], 400);
        }

        if ($this->bazarr->subtitleAction($action, $type, $id, $language, $path, $subtitlesId, $flag('forced'), $flag('hi'))) {
            // Review 2026-11-21 L2: a new or synced file can change the item's
            // missing languages, so refresh it like the download routes do.
            if ($type === 'movie') {
                $this->bazarrIndex->refreshItem('movie', $id);
            } elseif (ctype_digit($str('seriesid')) && (int) $str('seriesid') > 0) {
                $this->bazarrIndex->refreshItem('series', (int) $str('seriesid'));
            } else {
                $this->bazarrIndex->requestRefresh(BazarrSubtitleIndex::KEY_SERIES);
            }
            $this->bazarrIndex->requestRefresh(BazarrSubtitleIndex::KEY_BADGES);

            return $this->json(['ok' => true]);
        }

        // Bazarr 1.5 answers only when the work is done. Out of budget after
        // connecting = it is still running there, not a failure: saying so
        // (and keeping the button off) avoids a second sync of the same file.
        if ($this->bazarr->lastErrorTimedOut()) {
            return $this->json(['ok' => false, 'reason' => 'still_running'], 504);
        }

        // Review 2026-11-21 L4, from Bazarr's source: 404 = no such movie or
        // episode in Bazarr, 500 / 501 = the subtitle / media file path is
        // missing. Bazarr never returns the 502 its docs list.
        $reason = match ((int) ($this->bazarr->getLastError()['code'] ?? 0)) {
            415      => 'image_based',
            409      => 'file_error',
            404      => 'not_found',
            500, 501 => 'path_mapping',
            default  => null,
        };

        return $reason !== null
            ? $this->json(['ok' => false, 'reason' => $reason], 502)
            : $this->jsonClientError('Bazarr', $this->bazarr);
    }

    /**
     * Download a specific subtitle result for a movie. No CSRF token —
     * follows the Deluge convention (#[IsGranted] + same-origin fetch only).
     *
     * Refetches just this movie and patches the badge/langs maps in place on
     * success — dropping the whole pool (the old invalidate() behaviour)
     * would make the very next visitor pay a fresh 'pending' hard miss for
     * the item the user just fixed. See BazarrSubtitleIndex::refreshItem().
     *
     * Without a usable radarrid there is nothing to patch in place: queue a
     * bulk rebuild of the movies + badges datasets instead of invalidate()'s
     * blanket delete (fix round 1, IMPORTANT 3) — invalidate() would also
     * blank the langs/cards/most-missing maps this mutation never touched,
     * turning every badge on the Films page 'pending' until the next full
     * rebuild lands. A stale-with-one-stale-row index beats a hard-missing
     * one; the queued rebuild fixes it within one consumer cycle either way.
     */
    #[Route('/api/download/movie', name: 'api_download_movie', methods: ['POST'])]
    public function apiDownloadMovie(Request $request): JsonResponse
    {
        set_time_limit(self::PROVIDER_TIME_LIMIT);
        $known = $this->lastJobId();
        $ok = $this->bazarr->downloadMovie($request->request->all());
        $job = $ok && $known !== false ? $this->findDownloadJob($known) : null;
        if ($job !== null) {
            return $this->json(['ok' => true, 'queued' => true, 'job' => $job]);
        }
        // No job to follow (Bazarr 1.5.3 has the queue but downloads at once): refresh now.
        if ($ok) {
            $radarrId = $request->request->getInt('radarrid');
            if ($radarrId > 0) {
                $this->bazarrIndex->refreshItem('movie', $radarrId);
            } else {
                $this->bazarrIndex->requestRefresh(BazarrSubtitleIndex::KEY_MOVIES);
            }
            // The wanted-movies count changed either way.
            $this->bazarrIndex->requestRefresh(BazarrSubtitleIndex::KEY_BADGES);
        }

        return $ok ? $this->json(['ok' => true, 'queued' => $known !== false, 'job' => null]) : $this->jsonClientError('Bazarr', $this->bazarr);
    }

    /**
     * Download a specific subtitle result for an episode. No CSRF token —
     * follows the Deluge convention (#[IsGranted] + same-origin fetch only).
     *
     * Episode subtitles roll up into series-level status: with the Sonarr
     * series id the body now carries (Bazarr requires it), refetch just that
     * series and patch its badge in place, like the movie path — a queued
     * bulk rebuild alone no-ops while the series map is still fresh (review
     * 2026-10-08). Without a usable id, fall back to queueing the bulk
     * rebuild rather than invalidate()'s blanket delete (fix round 1,
     * IMPORTANT 3): invalidate() would also blank movies/cards/most-missing
     * that this mutation never touched. The badge counts are queued either
     * way.
     */
    #[Route('/api/download/episode', name: 'api_download_episode', methods: ['POST'])]
    public function apiDownloadEpisode(Request $request): JsonResponse
    {
        set_time_limit(self::PROVIDER_TIME_LIMIT);
        $known = $this->lastJobId();
        $ok = $this->bazarr->downloadEpisode($request->request->all());
        $job = $ok && $known !== false ? $this->findDownloadJob($known) : null;
        if ($job !== null) {
            return $this->json(['ok' => true, 'queued' => true, 'job' => $job]);
        }
        // No job to follow (Bazarr 1.5.3 has the queue but downloads at once): refresh now.
        if ($ok) {
            // Read leniently: InputBag::get() throws on a non-scalar, which
            // would turn this already-successful download into a 400.
            $rawSeriesId = $request->request->all()['seriesid'] ?? null;
            $seriesId    = is_scalar($rawSeriesId) ? (int) $rawSeriesId : 0;
            if ($seriesId > 0) {
                $this->bazarrIndex->refreshItem('series', $seriesId);
            } else {
                $this->bazarrIndex->requestRefresh(BazarrSubtitleIndex::KEY_SERIES);
            }
            $this->bazarrIndex->requestRefresh(BazarrSubtitleIndex::KEY_BADGES);
        }

        return $ok ? $this->json(['ok' => true, 'queued' => $known !== false, 'job' => null]) : $this->jsonClientError('Bazarr', $this->bazarr);
    }

    /**
     * Highest job id in Bazarr's queue right now. Null when the queue exists
     * but couldn't be read, false on a Bazarr without one: there a download
     * is finished when the request returns.
     */
    private function lastJobId(): int|false|null
    {
        // Above the default: a Bazarr too busy to list its jobs in time is not
        // marked down, which would refuse the download that follows.
        $jobs = $this->bazarr->getJobs(self::JOB_LOOKUP_TIMEOUT);
        if ($jobs === null) {
            return (int) ($this->bazarr->getLastError()['code'] ?? 404) === 404 ? false : null;
        }

        return max([0, ...array_map(static fn(array $j): int => (int) ($j['job_id'] ?? 0), $jobs)]);
    }

    /**
     * Bazarr only queued the download and doesn't return the job: it is the
     * first manual download that appeared since. The page then follows it
     * through apiDownloadJob() (review 2026-12-22, M25).
     */
    private function findDownloadJob(?int $known): ?int
    {
        $ids = [];
        foreach ($known === null ? [] : ($this->bazarr->getJobs() ?? []) as $job) {
            $id = (int) ($job['job_id'] ?? 0);
            if ($id > $known && stripos((string) ($job['job_name'] ?? ''), 'manually download') !== false) {
                $ids[] = $id;
            }
        }

        return $ids === [] ? null : min($ids);
    }

    /**
     * How a queued manual download is doing: pending, running, completed,
     * failed, or unknown (Bazarr forgot the job, or can't be read). Bazarr
     * 1.5.6 to 1.6.2 also calls a failed download completed, and nothing in
     * its answer tells them apart. A finished one patches the badges of
     * the movie or series it was for (?type=&id=).
     */
    #[Route('/api/download/job/{job}', name: 'api_download_job', methods: ['GET'], requirements: ['job' => '\d+'])]
    public function apiDownloadJob(int $job, Request $request): JsonResponse
    {
        $status  = 'unknown';
        $message = null;
        foreach ($this->bazarr->getJobs() ?? [] as $row) {
            if ((int) ($row['job_id'] ?? 0) !== $job) {
                continue;
            }
            $raw     = (string) ($row['status'] ?? '');
            $status  = $raw === 'canceled' ? 'failed' : (in_array($raw, ['pending', 'running', 'completed', 'failed'], true) ? $raw : 'unknown');
            // Bazarr renames a failed job to its reason. Other names say nothing about it.
            $name    = trim((string) ($row['job_name'] ?? ''));
            $message = $status === 'failed' && stripos($name, 'failed') === 0 ? $name : null;
        }

        $id = $request->query->getInt('id');
        if ($status === 'completed' && $id > 0) {
            $this->bazarrIndex->refreshItem($request->query->get('type') === 'movie' ? 'movie' : 'series', $id);
            $this->bazarrIndex->requestRefresh(BazarrSubtitleIndex::KEY_BADGES);
        }

        return $this->json(['ok' => true, 'status' => $status, 'message' => $message]);
    }

    /**
     * Trigger Bazarr's automatic "search missing" for one Radarr movie.
     *
     * Bazarr's search-missing is asynchronous on its own side, so the
     * immediate per-id refetch below may still report the old count — the
     * queued bulk rebuild (refreshItem()'s own requestRefresh) is what
     * eventually corrects it. Same behaviour as before this task, just
     * without the 7 s invalidate()-then-refill penalty.
     */
    #[Route('/api/auto/movie/{radarrId}', name: 'api_auto_movie', methods: ['POST'], requirements: ['radarrId' => '\d+'])]
    public function apiAutoMovie(int $radarrId): JsonResponse
    {
        $ok = $this->bazarr->searchMissingMovie($radarrId);
        if ($ok) {
            $this->bazarrIndex->refreshItem('movie', $radarrId);
        }

        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Bazarr', $this->bazarr);
    }

    /**
     * Trigger Bazarr's automatic "search missing" for one Sonarr series. See
     * apiAutoMovie()'s note on Bazarr's own search being asynchronous.
     */
    #[Route('/api/auto/series/{seriesId}', name: 'api_auto_series', methods: ['POST'], requirements: ['seriesId' => '\d+'])]
    public function apiAutoSeries(int $seriesId): JsonResponse
    {
        $ok = $this->bazarr->searchMissingSeries($seriesId);
        if ($ok) {
            $this->bazarrIndex->refreshItem('series', $seriesId);
        }

        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Bazarr', $this->bazarr);
    }

    /**
     * Force an inline rebuild of the Bazarr datasets and report truthfully on
     * what it achieved. This is the ONLY inline Bazarr fetch left in the app:
     * admin-only, explicitly user-driven (the warming panel's Retry button),
     * rate-limited by the refresher's own freshness check, and bounded by
     * BazarrClient's timeouts — up to FOUR client calls can happen inline
     * (getMovies + getBadgeCounts for the movies refresh, a /badges-only
     * retry when that one didn't land, getSeries for the series refresh);
     * the two full lists run on LIBRARY_TIMEOUT (30 s) and the badges calls
     * on DEFAULT_TIMEOUT (8 s), so the worst case is ~76 s
     * (time limit: INLINE_REFRESH_MARKER_TTL) before this responds — only when Bazarr is that slow, which is exactly
     * when the old flat 8 s budget made Retry fail every time. It exists so a dead
     * messenger-worker is recoverable from the UI instead of leaving the tab
     * warming forever.
     *
     * Fix round 1, IMPORTANT 1: does NOT invalidate() up front. A stuck index
     * is already hard-missing or stale — that is why an admin is clicking
     * Retry — so BazarrIndexRefresher::refresh()'s own "already fresh"
     * early-return does not fire anyway. Blanking the pool first would leave
     * every badge hard-missing for the whole inline fetch, AND leave nothing
     * rebuilt at all if the fetch fails or the breaker is open — exactly the
     * case an admin needing Retry is most likely to be in, which would make
     * the response's unconditional old `{"ok": true}` a lie. Instead this
     * reads the resulting freshness back through the index's non-blocking
     * datasetState() afterwards and reports it, and answers with fail-closed
     * JSON (HTTP 200, never a 500) even when the breaker is open — the
     * breaker check below never calls the client at all.
     *
     * Final-review fix-wave: the inline cost above means a double-
     * clicked Retry (or two admins) must not stack two of these in flight at
     * once. Before any of that inline work, a coalescing marker is acquired
     * in `cache.app` — best-effort check-then-set, the same shape as
     * StaleWhileRevalidateCache::requestRefresh()'s own `.refreshing` marker
     * — and a request that finds it already set answers `reason:
     * "already_running"` immediately, without touching Bazarr at all. The
     * marker is deliberately never deleted early on success: it simply
     * expires after MARKER_TTL, capping how often this endpoint's own
     * worst-case cost can be paid.
     *
     * @return JsonResponse {ok: bool, movies: 'fresh'|'stale'|'pending', series: 'fresh'|'stale'|'pending', badges: 'fresh'|'stale'|'pending', reason: 'breaker_open'|'fetch_failed'|'already_running'|null}
     */
    #[Route('/api/refresh', name: 'api_refresh', methods: ['POST'])]
    public function apiRefresh(BazarrIndexRefresher $refresher, ServiceHealthCache $health, CacheItemPoolInterface $cacheApp): JsonResponse
    {
        set_time_limit(self::INLINE_REFRESH_MARKER_TTL);
        // Breaker first: a breaker_open answer does no work, so it must not
        // take the coalescing marker — that would block every Retry for the
        // marker TTL after Bazarr had already recovered (review 2026-10-08).
        if ($health->isDown(BazarrClient::SERVICE)) {
            return $this->json([
                'ok'     => false,
                'movies' => $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_MOVIES),
                'series' => $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_SERIES),
                'badges' => $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_BADGES),
                'reason' => 'breaker_open',
            ]);
        }

        $marker = $cacheApp->getItem(self::INLINE_REFRESH_MARKER);
        if ($marker->isHit()) {
            return $this->json([
                'ok'     => false,
                'movies' => $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_MOVIES),
                'series' => $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_SERIES),
                'badges' => $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_BADGES),
                'reason' => 'already_running',
            ]);
        }
        $marker->set(true);
        $marker->expiresAfter(self::INLINE_REFRESH_MARKER_TTL);
        $cacheApp->save($marker);

        $refresher->refresh(BazarrSubtitleIndex::KEY_MOVIES);
        // A movies refresh that just ran already wrote the counts (this is
        // then a cheap fresh-key no-op); one that found the movie map fresh
        // didn't, so the counts get their own cheap /badges retry.
        $refresher->refresh(BazarrSubtitleIndex::KEY_BADGES);
        $refresher->refresh(BazarrSubtitleIndex::KEY_SERIES);

        $movies = $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_MOVIES);
        $series = $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_SERIES);
        // The landing page also gates on the counts, so "ok" includes them.
        $badges = $this->bazarrIndex->datasetState(BazarrSubtitleIndex::KEY_BADGES);
        $ok     = $movies === 'fresh' && $series === 'fresh' && $badges === 'fresh';

        return $this->json([
            'ok'     => $ok,
            'movies' => $movies,
            'series' => $series,
            'badges' => $badges,
            'reason' => $ok ? null : 'fetch_failed',
        ]);
    }
}
