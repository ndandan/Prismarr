<?php

namespace App\Tests\Controller;

use App\Controller\DashboardController;
use App\Controller\JellyseerrController;
use App\Entity\ServiceInstance;
use App\Entity\Setting;
use App\Entity\User;
use App\Service\HealthService;
use App\Service\Media\MediaLibraryCache;
use App\Service\Media\RadarrClient;
use App\Service\Media\SonarrClient;
use App\Service\Media\TracearrClient;
use App\Service\Media\TransmissionClient;
use App\Service\Media\Usenet\SabnzbdClient;
use App\Service\ServiceInstanceProvider;
use App\Tests\AbstractWebTestCase;
use App\Controller\UsenetController;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Review 2026-12-22, batch 6: the LOW findings that live on the server. */
#[AllowMockObjectsWithoutExpectations]
class LowFindingsTest extends AbstractWebTestCase
{
    private const FAILED = ['code' => 500, 'method' => 'GET', 'path' => '/x', 'message' => 'boom'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        $health = $this->createMock(HealthService::class);
        $health->method('isHealthy')->willReturn(true);
        $health->method('isConfigured')->willReturnCallback(static fn(string $s): bool => $s !== 'tmdb');
        static::getContainer()->set(HealthService::class, $health);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $answers
     * @return T&\PHPUnit\Framework\MockObject\MockObject
     */
    private function put(string $class, array $answers): object
    {
        $c = $this->createMock($class);
        foreach ($answers as $method => $value) {
            $c->method($method)->willReturn($value);
        }
        if ($class === RadarrClient::class || $class === SonarrClient::class) {
            $type = $class === RadarrClient::class ? 'radarr' : 'sonarr';
            $c->method('getInstance')->willReturn(new ServiceInstance($type, $type . '-1', 'X', 'http://x.invalid', 'k'));
            $c->method('withInstance')->willReturnSelf();
        }
        static::getContainer()->set($class, $c);

        return $c;
    }

    /** @return array<string, mixed> */
    private function post(string $url, mixed $body = []): array
    {
        $this->client->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode((object) $body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function library(): MediaLibraryCache
    {
        return static::getContainer()->get(MediaLibraryCache::class);
    }

    // ── sec-1 ────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{string, string}> */
    public static function homePages(): iterable
    {
        foreach (['films', 'series', 'qbittorrent'] as $page) {
            yield $page => [$page, '/tableau-de-bord'];
        }
        yield 'dashboard' => ['dashboard', '/tableau-de-bord'];
    }

    #[DataProvider('homePages')]
    public function testAPlainUserLandsOnAPageTheyMayOpen(string $home, string $expected): void
    {
        $user = (new User())->setEmail('u@test.local')->setDisplayName('U')->setRoles(['ROLE_USER'])->setPassword('x');
        $this->em()->persist($user);
        $this->em()->persist(new Setting('display_home_page', $home));
        $this->em()->flush();
        $this->client->loginUser($user);
        $this->client->request('GET', '/');
        $this->assertResponseRedirects($expected);
    }

    // ── Library: lib-5, 6, 7, 9 and the outage part of fe1-12 ────────────────

    public function testTheQuickLookNeverShowsAnotherInstancesTitle(): void
    {
        $this->put(RadarrClient::class, ['getMovies' => [['id' => 12, 'title' => 'Wrong film']], 'getMovie' => ['id' => 12, 'title' => 'Right film']]);
        $second = new ServiceInstance('radarr', 'radarr-4k', 'Radarr 4K', 'http://r4k.invalid', 'k');
        $this->em()->persist($second->setEnabled(true));
        $this->em()->flush();
        // The 4K list failed: only the first instance's rows are there.
        $this->library()->movies('radarr-1', static fn(): array => [['id' => 12, 'title' => 'Wrong film', '_instanceSlug' => 'radarr-1']]);
        $dashboard = static::getContainer()->get(DashboardController::class);
        (new \ReflectionProperty($dashboard, 'moviesCache'))->setValue($dashboard, [['id' => 12, 'title' => 'Wrong film', '_instanceSlug' => 'radarr-1']]);
        $row = (new \ReflectionMethod($dashboard, 'findLibraryRow'))->invoke($dashboard, 'movie', 'radarr-4k', 12);
        $this->assertSame('Right film', $row['title'] ?? null);
    }

    public function testAnUpcomingTileLinksToItsOwnInstance(): void
    {
        $item = ['id' => 7, 'type' => 'movie', 'slug' => 'radarr-4k', 'title' => 'T', 'subtitle' => null, 'date' => new \DateTimeImmutable(), 'badge' => null, 'poster' => null, 'allDay' => true];
        $html = static::getContainer()->get('twig')->render('dashboard/_upcoming.html.twig', [
            'upcoming' => [$item], 'upcoming_days' => ['d' => ['isToday' => true, 'dow' => 'M', 'dom' => 1, 'items' => [$item, ['slug' => null] + $item]]],
        ]);
        $this->assertStringContainsString('/medias/radarr-4k/films?open=7', $html);
        $this->assertStringContainsString('/medias/radarr-1/films?open=7', $html, 'without a slug: the default instance');
    }

    public function testOnlineSearchKnowsTitlesOfEveryInstance(): void
    {
        // The lookup runs on radarr-1, which has neither film (id 0).
        $this->put(RadarrClient::class, ['lookupMovies' => [['id' => 0, 'tmdbId' => 603, 'title' => 'On 4K'], ['id' => 0, 'tmdbId' => 604, 'title' => 'Nowhere']]]);
        $this->put(SonarrClient::class, ['lookupSeries' => [['id' => 0, 'tvdbId' => 81, 'title' => 'On B'], ['id' => 0, 'title' => 'No id at all']]]);
        $this->library()->movies('radarr-1', static fn(): array => [['id' => 5, 'title' => 'On 4K', 'tmdbId' => 603]]);
        $this->library()->series('sonarr-1', static fn(): array => [['id' => 9, 'title' => 'On B', 'tvdbId' => 81], ['id' => 10, 'title' => 'Old row']]);

        $this->client->request('GET', '/medias/radarr-1/search/online?q=on');
        $rows = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(['On 4K' => true, 'Nowhere' => false, 'On B' => true, 'No id at all' => false], array_column($rows, 'inLibrary', 'title'));

        $this->client->request('GET', '/medias/radarr-1/search?q=on');
        $this->assertStringNotContainsString('_x_id', (string) $this->client->getResponse()->getContent());
    }

    public function testAChangeInTheLibraryAlsoRefreshesTheSearch(): void
    {
        $this->put(SonarrClient::class, ['setEpisodeMonitored' => true]);
        $this->library()->series('sonarr-1', static fn(): array => [['id' => 9, 'title' => 'Old']]);
        $cache = static::getContainer()->get('cache.app');
        $cache->get('prismarr_search_series_v3', static fn(): array => [['title' => 'Old']]);

        $this->assertTrue($this->post('/medias/sonarr-1/series/episode/3/monitor', ['monitored' => false])['ok']);
        $this->assertNull($this->library()->peekSeries('sonarr-1'), 'the counts of the series follow its episodes');
        $this->assertFalse($cache->hasItem('prismarr_search_series_v3'));
    }

    public function testAnOutageIsNotNothingMissing(): void
    {
        $this->put(SonarrClient::class, ['getEpisodes' => [], 'getLastError' => self::FAILED]);
        $answer = $this->post('/medias/sonarr-1/series/4/search');
        $this->assertFalse($answer['ok']);
        $this->assertSame('boom', $answer['error']);
    }

    // ── Radarr and Sonarr admin: arr-12 ──────────────────────────────────────

    /** @return iterable<string, array{class-string<RadarrClient|SonarrClient>, string, string}> */
    public static function apps(): iterable
    {
        yield 'radarr' => [RadarrClient::class, '/medias/radarr-1/radarr', 'getMovies'];
        yield 'sonarr' => [SonarrClient::class, '/medias/sonarr-1/sonarr', 'getSeries'];
    }

    /** @param class-string<RadarrClient|SonarrClient> $class */
    #[DataProvider('apps')]
    public function testACommandTheAppRefusedIsNotReportedAsStarted(string $class, string $base, string $list): void
    {
        $this->put($class, ['createBackup' => null, 'installUpdate' => null, 'getLastError' => self::FAILED]);
        $this->assertFalse($this->post($base . '/sauvegardes/creer')['ok']);
        $this->assertFalse($this->post($base . '/mises-a-jour/installer')['ok']);
    }

    /** @return iterable<string, array{class-string<RadarrClient|SonarrClient>, string, string, bool, bool, ?int}> */
    public static function scans(): iterable
    {
        foreach (self::apps() as $app => [$class, $base, $list]) {
            yield "$app: no folder list"    => [$class, $base, $list, false, true, null];
            yield "$app: no library list"   => [$class, $base, $list, true, true, null];
            yield "$app: an empty library"  => [$class, $base, $list, true, false, 1];
        }
    }

    /** @param class-string<RadarrClient|SonarrClient> $class */
    #[DataProvider('scans')]
    public function testAFailedImportScanIsNotEverythingImported(string $class, string $base, string $list, bool $folders, bool $failed, ?int $found): void
    {
        $this->put($class, [
            'getFilesystem' => $folders ? ['directories' => [['name' => 'A', 'path' => '/m/A']]] : [],
            $list           => [],
            'getLastError'  => $failed ? self::FAILED : null,
        ]);
        $answer = $this->post($base . '/import-bibliotheque/scan', ['folder' => '/m']);
        $this->assertSame($found !== null, $answer['ok']);
        $this->assertCount($found ?? 0, $answer['folders'] ?? []);
    }

    public function testTheSonarrCalendarEntryOpensTheCalendar(): void
    {
        $this->put(SonarrClient::class, []);
        $this->client->request('GET', '/medias/sonarr-1/sonarr/calendrier');
        $this->assertResponseRedirects('/calendrier');
    }

    // ── Seerr, downloads: req-9, dl-7, dl-8, sub-6 ───────────────────────────

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function requests(): iterable
    {
        yield 'a new season of a show with others there' => [['status' => 1, 'media' => ['status' => 4]], 'Pending'];
        yield '4K wanted, HD there'    => [['status' => 1, 'is4k' => true, 'media' => ['status' => 5, 'status4k' => 1]], 'Pending'];
        yield '4K approved, HD there'  => [['status' => 2, 'is4k' => true, 'media' => ['status' => 5, 'status4k' => 3]], 'Processing'];
        yield '4K there'               => [['status' => 5, 'is4k' => true, 'media' => ['status' => 1, 'status4k' => 5]], 'Available'];
        yield 'failed'                 => [['status' => 4, 'media' => ['status' => 3]], 'Failed'];
        yield 'declined'               => [['status' => 3, 'media' => ['status' => 5]], 'Declined'];
        yield 'done, then removed'     => [['status' => 5, 'media' => ['status' => 1]], 'Completed'];
        yield 'there'                  => [['status' => 2, 'media' => ['status' => 5]], 'Available'];
        yield 'something new'          => [['status' => 9, 'media' => ['status' => 1]], 'Unknown'];
    }

    /** @param array<string, mixed> $request */
    #[DataProvider('requests')]
    public function testSeerrRequestLabels(array $request, string $label): void
    {
        static::getContainer()->get('translator')->setLocale('en');
        $c = static::getContainer()->get(JellyseerrController::class);
        $this->assertSame($label, (new \ReflectionMethod($c, 'enrichRequest'))->invoke($c, $request)['_statusLabel']);
    }

    public function testATorrentTransmissionAlreadyHasIsNotAdded(): void
    {
        $this->em()->persist(new Setting('transmission_url', 'http://tr.invalid'));
        $this->em()->flush();
        $this->put(TransmissionClient::class, ['addTorrentFromUrl' => false, 'duplicates' => 1, 'getLastError' => null]);
        $answer = $this->post('/transmission/api/add', ['urls' => 'magnet:?xt=urn:btih:' . str_repeat('a', 40)]);
        $this->assertResponseStatusCodeSame(409);
        $this->assertStringContainsString('already has this torrent', $answer['error']);
    }

    public function testARetriedDownloadLeavesTheRecentHistory(): void
    {
        $results = [false, true];
        $sab = $this->put(SabnzbdClient::class, []);
        $sab->method('retryItem')->willReturnCallback(static function () use (&$results): bool { return (bool) array_shift($results); });
        $cache = static::getContainer()->get('cache.app');
        $key = UsenetController::recentHistoryCacheKey('sabnzbd');
        $cache->get($key, static fn(): array => ['items' => [1], 'total' => 1]);
        $this->post('/usenet/sabnzbd/history/SABnzbd_nzo_a/retry');
        $this->assertTrue($cache->hasItem($key), 'a refused retry changes nothing');
        $this->post('/usenet/sabnzbd/history/SABnzbd_nzo_a/retry');
        $this->assertFalse($cache->hasItem($key));
    }

    public function testAFailedHistoryPageIsNotTheEndOfTheList(): void
    {
        $this->put(TracearrClient::class, ['getHistory' => ['rows' => [], 'nextCursor' => null], 'getLastError' => self::FAILED]);
        $this->client->request('GET', '/tracearr/api/history?cursor=abc');
        $this->assertResponseStatusCodeSame(502);
        $this->client->request('GET', '/tracearr/api/history');
        $this->assertResponseIsSuccessful(); // the first page carries the reason itself
    }

    // ── Settings: ops-9, ops-11 ──────────────────────────────────────────────

    /** @param array<string, mixed> $file */
    private function import(array $file): void
    {
        $token = $this->client->request('GET', '/admin/settings')->filter('form[action$="/settings/import"]')->form()['_csrf_token']->getValue();
        $tmp = (string) tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($tmp, json_encode($file));
        $this->client->request('POST', '/admin/settings/import', ['_csrf_token' => $token], ['config' => new UploadedFile($tmp, 'e.json', 'application/json', test: true)]);
        $this->assertResponseRedirects();
        $this->em()->clear();
        $this->instances()->invalidate();
    }

    private function instances(): ServiceInstanceProvider
    {
        return static::getContainer()->get(ServiceInstanceProvider::class);
    }

    public function testTheDefaultProfileSurvivesExportAndImport(): void
    {
        $radarr = $this->instances()->getBySlug('radarr', 'radarr-1');
        $this->assertNotNull($radarr);
        $this->instances()->update($radarr, 'Radarr', $radarr->getUrl(), null, defaultQualityProfileId: 6);
        $this->client->request('GET', '/admin/settings/export');
        $export = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(6, array_column($export['instances'], 'default_quality_profile_id', 'slug')['radarr-1']);

        foreach ($export['instances'] as &$row) {
            if ($row['slug'] === 'radarr-1') { $row['default_quality_profile_id'] = 9; }
        }
        unset($row);
        $this->import($export);
        $this->assertSame(9, $this->instances()->getBySlug('radarr', 'radarr-1')?->getDefaultQualityProfileId());

        foreach ($export['instances'] as &$row) { unset($row['default_quality_profile_id']); }
        unset($row);
        $this->import($export);
        $this->assertSame(9, $this->instances()->getBySlug('radarr', 'radarr-1')?->getDefaultQualityProfileId(), 'an older file says nothing about it');
    }

    public function testAnOldFileRestoresItsServers(): void
    {
        $sonarr = $this->instances()->getBySlug('sonarr', 'sonarr-1');
        $this->assertNotNull($sonarr);
        $this->instances()->delete($sonarr);
        $this->import(['prismarr_export_version' => 1, 'settings' => [
            'radarr_url' => 'http://moved.invalid:7878', 'sonarr_url' => 'http://new-sonarr.invalid:8989', 'display_language' => 'en',
        ]]);
        $this->assertSame('http://moved.invalid:7878', $this->instances()->getDefault('radarr')?->getUrl());
        $this->assertSame('http://new-sonarr.invalid:8989', $this->instances()->getDefault('sonarr')?->getUrl());

        // A v2 file's flat keys are leftovers: its instances are what counts.
        $this->import(['prismarr_export_version' => 2, 'settings' => ['radarr_url' => 'http://stale.invalid'], 'instances' => []]);
        $this->assertSame('http://moved.invalid:7878', $this->instances()->getDefault('radarr')?->getUrl());
    }

    /** The server of an old file is found by its address; a moved default keeps its on/off state. */
    public function testAnOldFileTouchesTheRightInstance(): void
    {
        $old = $this->instances()->getBySlug('radarr', 'radarr-1');
        $new = $this->instances()->create('radarr', 'Radarr 4K', 'http://r4k.invalid:7878', 'secret', 'radarr-4k');
        $this->assertNotNull($old);
        $this->instances()->setDefault($new);
        $this->import(['prismarr_export_version' => 1, 'settings' => ['radarr_url' => 'http://radarr.invalid:7878/']]);
        $now = $this->instances()->getDefault('radarr');
        $this->assertSame(['radarr-4k', 'http://r4k.invalid:7878', 'secret'], [$now?->getSlug(), $now?->getUrl(), $now?->getApiKey()]);

        $sonarr = $this->instances()->getBySlug('sonarr', 'sonarr-1');
        $this->assertNotNull($sonarr);
        $this->instances()->update($sonarr, 'My Sonarr', $sonarr->getUrl(), null, 'sonarr-1', false);
        $this->import(['prismarr_export_version' => 1, 'settings' => ['sonarr_url' => 'http://moved.invalid']]);
        $sonarr = $this->instances()->getBySlug('sonarr', 'sonarr-1');
        $this->assertSame(['My Sonarr', 'http://moved.invalid', false], [$sonarr?->getName(), $sonarr?->getUrl(), $sonarr?->isEnabled()]);
    }

    /** Remove, then a new address: the old key must not go to the new server. */
    public function testStartingOverForgetsTheSecretsLeftEmpty(): void
    {
        $this->em()->persist(new Setting('unraid_url', 'http://old.invalid'));
        $this->em()->persist(new Setting('unraid_api_key', 'old-key'));
        $this->em()->flush();
        $form = $this->client->request('GET', '/admin/settings')->filter('form:has([data-svc-remove-flag])')->form();
        $form['_remove_unraid'] = '2';
        $form['unraid_url']     = 'http://new.invalid';
        $form['unraid_api_key'] = ''; // Remove empties it
        $this->client->submit($form);
        $this->em()->clear();
        $stored = $this->em()->getRepository(Setting::class)->getAll();
        $this->assertSame('http://new.invalid', $stored['unraid_url'] ?? null);
        $this->assertNull($stored['unraid_api_key'] ?? null);
    }

    public function testAnOldFilesBlockedServerIsRefused(): void
    {
        $this->import(['prismarr_export_version' => 1, 'settings' => ['radarr_url' => 'http://169.254.169.254/']]);
        $this->assertSame('http://radarr.invalid:7878', $this->instances()->getDefault('radarr')?->getUrl());
    }
}
