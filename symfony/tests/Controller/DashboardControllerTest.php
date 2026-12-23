<?php

namespace App\Tests\Controller;

use App\Controller\DashboardController;
use App\Entity\ServiceInstance;
use App\Repository\Media\WatchlistItemRepository;
use App\Service\ConfigService;
use App\Service\DashboardLayoutService;
use App\Service\HealthService;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\SonarrClient;
use App\Service\Media\TautulliClient;
use App\Service\Media\TmdbClient;
use App\Service\Media\TransmissionClient;
use App\Service\ServiceInstanceProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Pins the dashboard "Services health" widget data: radarr/sonarr expand to
 * one chip per enabled instance (named after the instance), unconfigured
 * services drop out, single services keep one chip.
 */
#[AllowMockObjectsWithoutExpectations]
class DashboardControllerTest extends TestCase
{
    private function instance(string $slug, string $name): ServiceInstance
    {
        $i = $this->createMock(ServiceInstance::class);
        $i->method('getSlug')->willReturn($slug);
        $i->method('getName')->willReturn($name);
        return $i;
    }

    private function cacheItem(): \Symfony\Contracts\Cache\ItemInterface
    {
        $item = $this->createMock(\Symfony\Contracts\Cache\ItemInterface::class);
        $item->method('expiresAfter')->willReturnSelf();
        return $item;
    }

    private function attachRouter(DashboardController $c): void
    {
        $router = $this->createMock(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            fn(string $name, array $params = []) => '/' . $name . (isset($params['slug']) ? '/' . $params['slug'] : '')
        );
        $container = $this->createMock(\Psr\Container\ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(fn(string $id) => $id === 'router' ? $router : null);
        $c->setContainer($container);
    }

    /**
     * Construction helper: threads radarr/sonarr, libraryCache and the
     * enabled-instance provider through named parameters; every other
     * argument falls back to whatever the
     * neighbouring positional constructions above already pass. Defaults
     * $instances to one enabled Radarr instance (radarr-1) so a test that
     * only cares about the shared library cache doesn't have to restate the
     * fan-out wiring every time.
     */
    private function makeController(
        ?HealthService $health = null,
        ?RadarrClient $radarr = null,
        ?SonarrClient $sonarr = null,
        ?JellyseerrClient $jellyseerr = null,
        ?TmdbClient $tmdb = null,
        ?WatchlistItemRepository $watchlistRepo = null,
        ?ServiceInstanceProvider $instances = null,
        ?\Psr\Log\LoggerInterface $logger = null,
        ?TranslatorInterface $translator = null,
        ?CacheInterface $cache = null,
        ?TautulliClient $tautulli = null,
        ?\App\Service\DashboardLayoutService $layout = null,
        ?\App\Service\Media\MediaLibraryCache $libraryCache = null,
    ): DashboardController {
        if ($instances === null) {
            $instances = $this->createMock(ServiceInstanceProvider::class);
            $instances->method('getEnabled')->willReturnCallback(
                fn(string $type): array => $type === ServiceInstance::TYPE_RADARR
                    ? [$this->instance('radarr-1', 'Radarr')] : []
            );
        }

        $controller = new DashboardController(
            $health ?? $this->createMock(HealthService::class),
            $radarr ?? $this->createMock(RadarrClient::class),
            $sonarr ?? $this->createMock(SonarrClient::class),
            $jellyseerr ?? $this->createMock(JellyseerrClient::class),
            $tmdb ?? $this->createMock(TmdbClient::class),
            $watchlistRepo ?? $this->createMock(WatchlistItemRepository::class),
            $instances,
            $logger ?? new NullLogger(),
            $translator ?? $this->createMock(TranslatorInterface::class),
            $cache ?? $this->createMock(CacheInterface::class),
            $tautulli ?? $this->createMock(TautulliClient::class),
            $layout ?? new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
            libraryCache: $libraryCache,
        );
        $this->attachRouter($controller);

        return $controller;
    }

    /**
     * The 7-day release calendar barely moves, but it shared the 45 s widget
     * TTL, so most cold dashboard opens re-fetched every Radarr/Sonarr
     * calendar. It keeps 5 minutes; the other aggregates keep 45 s, and an
     * empty result is still not cached.
     */
    public function testUpcomingCalendarIsCachedLongerThanTheOtherWidgets(): void
    {
        $ttls  = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(function (string $key, callable $cb) use (&$ttls) {
            $item = $this->createMock(\Symfony\Contracts\Cache\ItemInterface::class);
            $item->method('expiresAfter')->willReturnCallback(function ($ttl) use (&$ttls, $key, $item) {
                $ttls[$key] = $ttl;
                return $item;
            });
            return $cb($item);
        });
        $controller = $this->makeController(cache: $cache);
        $cached = new \ReflectionMethod($controller, 'cached');

        $cached->invoke($controller, 'upcoming', fn() => [['title' => 'x']]);
        $cached->invoke($controller, 'plex_history', fn() => [['title' => 'x']]);
        $cached->invoke($controller, 'houndarr.arr_wanted', fn() => []);

        $this->assertSame(300, $ttls['dash.upcoming']);
        $this->assertSame(45, $ttls['dash.plex_history']);
        $this->assertSame(0, $ttls['dash.houndarr.arr_wanted'], 'an empty result is not cached');
    }

    public function testDashboardMoviesComeFromTheSharedLibraryCacheAndStayInstanceTagged(): void
    {
        $pool = new \Symfony\Component\Cache\Adapter\ArrayAdapter();
        $bus  = new class implements \Symfony\Component\Messenger\MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): \Symfony\Component\Messenger\Envelope
            {
                return new \Symfony\Component\Messenger\Envelope($message);
            }
        };
        $swr     = new \App\Service\Cache\StaleWhileRevalidateCache($pool, $pool, $bus, new \Psr\Log\NullLogger());
        $library = new \App\Service\Media\MediaLibraryCache($swr);

        // Pre-warm the SHARED per-slug entry the Films page also reads.
        $swr->write('media.movies.radarr-1', [['id' => 42, 'title' => 'X', 'fanart' => 'f']], \App\Service\Media\MediaLibraryCache::HARD_TTL);

        $radarr = $this->createMock(\App\Service\Media\RadarrClient::class);
        $radarr->expects($this->never())->method('getMovies'); // warm shared entry ⇒ no upstream call

        $controller = $this->makeController(radarr: $radarr, libraryCache: $library);

        $rows = (new \ReflectionMethod($controller, 'movies'))->invoke($controller);

        $this->assertCount(1, $rows);
        $this->assertSame(42, $rows[0]['id']);
        $this->assertSame('radarr-1', $rows[0]['_instanceSlug'], 'dashboard rows must stay instance-tagged');
    }

    public function testQuickLookLibraryBuildsMovieViewModel(): void
    {
        $movieRow = [
            'id' => 42, 'title' => 'Dune', 'year' => 2021,
            'overview' => 'Paul Atreides arrives on Arrakis.',
            'genres' => ['Science Fiction', 'Adventure', 'Drama', 'Action', 'Extra'],
            'ratings' => 7.8, 'runtime' => 155,
            'poster' => 'https://img/poster.jpg', 'fanart' => 'https://img/fan.jpg',
            'quality' => 'Bluray-1080p', 'hasFile' => true, 'monitored' => true,
            'status' => 'released', '_instanceSlug' => 'radarr-1', '_instanceName' => 'Radarr',
        ];

        // cache->get(key, cb) returns cb() result; our movies() closure returns [$movieRow]
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));

        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_RADARR
                ? [$this->instance('radarr-1', 'Radarr')] : []
        );

        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('withInstance')->willReturnSelf();
        $radarr->method('getMovies')->willReturn([$movieRow]);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            fn(string $k, array $p = []) => $k === 'dashboard.quicklook.runtime' ? $p['min'] . ' min' : $k
        );

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $radarr,
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $this->createMock(TmdbClient::class), $this->createMock(WatchlistItemRepository::class),
            $instances, new NullLogger(), $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);

        $m = new ReflectionMethod(DashboardController::class, 'quickLookLibrary');
        $m->setAccessible(true);
        $vm = $m->invoke($controller, 'movie', 'radarr-1', 42);

        self::assertSame('Dune', $vm['title']);
        self::assertSame(2021, $vm['year']);
        self::assertSame('https://img/poster.jpg', $vm['poster']);
        self::assertSame('https://img/fan.jpg', $vm['backdrop']);
        self::assertCount(4, $vm['genres']); // sliced to 4
        self::assertSame(7.8, $vm['rating']);
        self::assertSame('155 min', $vm['metaLine']);
        self::assertSame('downloaded', $vm['statusBadge']['kind']);
        self::assertStringContainsString('open=42', $vm['actionUrl']);
        // Task 12 (Bazarr integration): the quick-look badge needs the
        // Radarr movie id threaded through — same id the route matched on.
        self::assertSame(42, $vm['radarrId']);
        self::assertNull($vm['sonarrId']);
    }

    public function testQuickLookLibrarySeriesAndUnknownId(): void
    {
        $seriesRow = [
            'id' => 7, 'title' => 'Severance', 'year' => 2022,
            'overview' => 'Work-life balance, perfected.', 'genres' => ['Drama', 'Sci-Fi'],
            'ratings' => 8.4, 'network' => 'Apple TV+', 'poster' => 'https://img/s.jpg',
            'fanart' => null, 'monitored' => true, 'hasFile' => false,
            'status' => 'continuing', '_instanceSlug' => 'sonarr-1', '_instanceName' => 'Sonarr',
        ];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_SONARR
                ? [$this->instance('sonarr-1', 'Sonarr')] : []
        );
        $sonarr = $this->createMock(SonarrClient::class);
        $sonarr->method('withInstance')->willReturnSelf();
        $sonarr->method('getSeries')->willReturn([$seriesRow]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $sonarr, $this->createMock(JellyseerrClient::class), $this->createMock(TmdbClient::class),
            $this->createMock(WatchlistItemRepository::class), $instances, new NullLogger(),
            $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookLibrary');
        $m->setAccessible(true);

        $vm = $m->invoke($controller, 'series', 'sonarr-1', 7);
        self::assertSame('Severance', $vm['title']);
        self::assertSame('Apple TV+', $vm['metaLine']);
        self::assertSame('monitored', $vm['statusBadge']['kind']);
        self::assertStringContainsString('open=7', $vm['actionUrl']);
        // Task 12 (Bazarr integration): series builder threads sonarrId, not radarrId.
        self::assertSame(7, $vm['sonarrId']);
        self::assertNull($vm['radarrId']);

        // Unknown id, instance lookup returns null → null view-model.
        $instances->method('getBySlug')->willReturn(null);
        self::assertNull($m->invoke($controller, 'series', 'sonarr-1', 999));
    }

    public function testTransmissionWidgetIsEmptyWhenUnconfiguredOrClientMissing(): void
    {
        $health = $this->createMock(HealthService::class);
        $health->method('isConfigured')->willReturnCallback(fn(string $s) => $s !== 'transmission');

        $trs = $this->createMock(TransmissionClient::class);
        $trs->expects(self::never())->method('getTorrents');

        $build = fn(?TransmissionClient $client) => new DashboardController(
            $health,
            $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class),
            $this->createMock(JellyseerrClient::class),
            $this->createMock(TmdbClient::class),
            $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class),
            new NullLogger(),
            $this->createMock(TranslatorInterface::class),
            $this->createMock(CacheInterface::class),
            $this->createMock(TautulliClient::class), new DashboardLayoutService($this->createMock(ConfigService::class)),
            transmission: $client,
        );

        // Empty body → the card hides itself client-side.
        self::assertSame('', $build($trs)->widgetTransmission()->getContent());
        self::assertSame('', $build(null)->widgetTransmission()->getContent());
    }

    public function testQuickLookTmdbMovieAndTv(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getMovie')->willReturn([
            'id' => 693134, 'title' => 'Dune: Part Two', 'release_date' => '2024-02-27',
            'overview' => 'Paul unites with the Fremen.', 'runtime' => 167,
            'vote_average' => 8.2, 'poster_path' => '/p.jpg', 'backdrop_path' => '/b.jpg',
            'genres' => [['id' => 1, 'name' => 'Science Fiction'], ['id' => 2, 'name' => 'Adventure']],
        ]);
        $tmdb->method('getTv')->willReturn([
            'id' => 95396, 'name' => 'Severance', 'first_air_date' => '2022-02-18',
            'overview' => 'Work-life balance.', 'number_of_seasons' => 2,
            'vote_average' => 8.4, 'poster_path' => '/s.jpg', 'backdrop_path' => null,
            'genres' => [['id' => 18, 'name' => 'Drama']],
            'networks' => [['id' => 2552, 'name' => 'Apple TV+']],
        ]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            fn(string $k, array $p = []) => $k === 'dashboard.quicklook.runtime' ? $p['min'] . ' min'
                : ($k === 'dashboard.quicklook.seasons' ? $p['count'] . ' saisons' : $k)
        );

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class), new NullLogger(),
            $translator, $this->createMock(CacheInterface::class), $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller); // quickLookTmdb calls generateUrl('tmdb_index')
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);

        $movie = $m->invoke($controller, 'movie', 693134);
        self::assertSame('Dune: Part Two', $movie['title']);
        self::assertSame(2024, $movie['year']);
        self::assertSame('https://image.tmdb.org/t/p/w342/p.jpg', $movie['poster']);
        self::assertSame('167 min', $movie['metaLine']);
        self::assertNull($movie['statusBadge']);
        self::assertStringContainsString('detail=movie/693134', $movie['actionUrl']);
        // Task 12 (Bazarr integration): the TMDb-only builder never carries an
        // *arr id — the quick-look badge stays hidden for these view-models.
        self::assertNull($movie['radarrId']);
        self::assertNull($movie['sonarrId']);

        $tv = $m->invoke($controller, 'tv', 95396);
        self::assertSame('Severance', $tv['title']);
        self::assertSame(2022, $tv['year']);
        self::assertNull($tv['backdrop']); // backdrop_path null → null
        self::assertSame('Apple TV+ · 2 saisons', $tv['metaLine']);
        self::assertStringContainsString('detail=tv/95396', $tv['actionUrl']);
        self::assertNull($tv['radarrId']);
        self::assertNull($tv['sonarrId']);
    }

    public function testQuickLookTmdbIncludesCastProvidersTrailerAndExternalIds(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getMovie')->willReturn([
            'id' => 693134, 'title' => 'Dune: Part Two', 'release_date' => '2024-02-27',
            'overview' => 'Paul unites with the Fremen.', 'runtime' => 167,
            'vote_average' => 8.2, 'poster_path' => '/p.jpg', 'backdrop_path' => '/b.jpg',
            'genres' => [['id' => 1, 'name' => 'Science Fiction']],
            'imdb_id' => 'tt15239678',
            'credits' => ['cast' => [
                ['name' => 'Timothée Chalamet', 'character' => 'Paul', 'profile_path' => '/tc.jpg'],
                ['name' => 'Zendaya', 'character' => 'Chani', 'profile_path' => null],
            ]],
            'videos' => ['results' => [
                ['site' => 'YouTube', 'type' => 'Teaser', 'official' => false, 'iso_639_1' => 'en', 'key' => 'TEASER'],
                ['site' => 'YouTube', 'type' => 'Trailer', 'official' => true, 'iso_639_1' => 'en', 'key' => 'TRAILER'],
                ['site' => 'Vimeo', 'type' => 'Trailer', 'official' => true, 'iso_639_1' => 'en', 'key' => 'VIMEO'],
            ]],
            'watch/providers' => ['results' => [
                'US' => ['flatrate' => [['provider_name' => 'Max', 'logo_path' => '/max.jpg']]],
                'FR' => ['flatrate' => [['provider_name' => 'Canal+', 'logo_path' => '/canal.jpg']]],
            ]],
        ]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            fn(string $k, array $p = []) => $k === 'dashboard.quicklook.runtime' ? $p['min'] . ' min' : $k
        );

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class), new NullLogger(),
            $translator, $this->createMock(CacheInterface::class), $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);

        $movie = $m->invoke($controller, 'movie', 693134);

        // Cast: top entries, profile paths expanded to full URLs (null stays null).
        self::assertCount(2, $movie['cast']);
        self::assertSame('Timothée Chalamet', $movie['cast'][0]['name']);
        self::assertSame('https://image.tmdb.org/t/p/w185/tc.jpg', $movie['cast'][0]['profile']);
        self::assertNull($movie['cast'][1]['profile']);

        // Providers: FR preferred over US (country priority), flatrate only.
        self::assertSame('Canal+', $movie['providers'][0]['name']);
        self::assertSame('https://image.tmdb.org/t/p/w92/canal.jpg', $movie['providers'][0]['logo']);

        // Trailer: official YouTube Trailer beats the teaser; Vimeo ignored.
        self::assertSame('TRAILER', $movie['trailerKey']);

        // External ids + identity for the modal's links/watchlist.
        self::assertSame('tt15239678', $movie['imdbId']);
        self::assertSame(693134, $movie['tmdbId']);
        self::assertSame('movie', $movie['tmdbType']);
        self::assertSame('/p.jpg', $movie['posterPath']);

        // Library lookup fails open (bare cache mock) → treated as not added,
        // so the body renders the Add affordance.
        self::assertFalse($movie['inLibrary']);
        self::assertNull($movie['statusBadge']);
    }

    public function testQuickLookTmdbInLibraryShowsManageDeepLink(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getMovie')->willReturn([
            'id' => 693134, 'title' => 'Dune: Part Two', 'release_date' => '2024-02-27',
            'overview' => '...', 'runtime' => 167, 'vote_average' => 8.2,
            'poster_path' => '/p.jpg', 'genres' => [['id' => 1, 'name' => 'Science Fiction']],
        ]);

        // Populated Radarr library so the tmdbId resolves to a Manage deep-link.
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_RADARR
                ? [$this->instance('radarr-1', 'Radarr')] : []
        );
        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('withInstance')->willReturnSelf();
        $radarr->method('getMovies')->willReturn([
            ['tmdbId' => 693134, 'id' => 42, 'hasFile' => true, 'monitored' => true],
        ]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $radarr,
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $instances, new NullLogger(), $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);

        $movie = $m->invoke($controller, 'movie', 693134);

        self::assertTrue($movie['inLibrary']);
        self::assertSame('downloaded', $movie['statusBadge']['kind']);
        self::assertStringContainsString('open=42', $movie['actionUrl']);
        self::assertStringContainsString('app_media_films', $movie['actionUrl']);
        self::assertSame('dashboard.quicklook.manage', $movie['actionLabel']);
        // Task 12 fix round: TMDb-keyed quick-look for a title already in the
        // library must wire radarrId from the match so the subtitle badge
        // shows on discover/trending/watchlist too, not just /films.
        self::assertSame(42, $movie['radarrId']);
        self::assertNull($movie['sonarrId']);
    }

    public function testQuickLookTmdbTvInLibrarySetsSonarrId(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getTv')->willReturn([
            'id' => 95396, 'name' => 'Severance', 'first_air_date' => '2022-02-18',
            'overview' => '...', 'number_of_seasons' => 2, 'vote_average' => 8.4,
            'poster_path' => '/s.jpg', 'genres' => [['id' => 18, 'name' => 'Drama']],
            'networks' => [['id' => 2552, 'name' => 'Apple TV+']],
        ]);

        // Populated Sonarr library so the tmdbId resolves to a Manage deep-link.
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_SONARR
                ? [$this->instance('sonarr-1', 'Sonarr')] : []
        );
        $sonarr = $this->createMock(SonarrClient::class);
        $sonarr->method('withInstance')->willReturnSelf();
        $sonarr->method('getSeries')->willReturn([
            ['tmdbId' => 95396, 'id' => 7, 'hasFile' => true, 'monitored' => true],
        ]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $sonarr, $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $instances, new NullLogger(), $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);

        $tv = $m->invoke($controller, 'tv', 95396);

        self::assertTrue($tv['inLibrary']);
        self::assertStringContainsString('open=7', $tv['actionUrl']);
        self::assertStringContainsString('app_media_series', $tv['actionUrl']);
        self::assertSame(7, $tv['sonarrId']);
        self::assertNull($tv['radarrId']);
    }

    public function testHeroSpotlightCarriesQuickLookFields(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturn([]); // no library movies → use TMDb branch
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $this->createMock(TmdbClient::class), $this->createMock(WatchlistItemRepository::class),
            $instances, new NullLogger(), $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller); // pickHeroSpotlight calls generateUrl
        $m = new ReflectionMethod(DashboardController::class, 'pickHeroSpotlight');
        $m->setAccessible(true);
        $vm = $m->invoke($controller, [[
            'id' => 555, 'media_type' => 'tv', 'name' => 'Show', 'backdrop_path' => '/b.jpg',
            'first_air_date' => '2020-01-01', 'overview' => 'x', 'vote_average' => 7.0,
        ]]);

        self::assertSame('tmdb', $vm['qlSource']);
        self::assertSame('tv', $vm['qlType']);
        self::assertSame(555, $vm['qlId']);
        self::assertNull($vm['qlSlug']);
    }

    public function testQuickLookLibraryMovieIncludesReleaseChips(): void
    {
        $movieRow = [
            'id' => 42, 'title' => 'Dune', 'year' => 2021, 'overview' => 'x',
            'genres' => [], 'ratings' => 7.8, 'runtime' => 155,
            'poster' => 'p', 'fanart' => 'f', 'hasFile' => true, 'monitored' => true,
            'status' => 'released', '_instanceSlug' => 'radarr-1', '_instanceName' => 'Radarr',
            'inCinemasAt' => new \DateTimeImmutable('-2 years'),
            'digitalAt'   => new \DateTimeImmutable('+30 days'),
            'physicalAt'  => null,
        ];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_RADARR
                ? [$this->instance('radarr-1', 'Radarr')] : []
        );
        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('withInstance')->willReturnSelf();
        $radarr->method('getMovies')->willReturn([$movieRow]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k, array $p = []) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $radarr,
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $this->createMock(TmdbClient::class), $this->createMock(WatchlistItemRepository::class),
            $instances, new NullLogger(), $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);

        $m = new ReflectionMethod(DashboardController::class, 'quickLookLibrary');
        $m->setAccessible(true);
        $vm = $m->invoke($controller, 'movie', 'radarr-1', 42);

        $kinds = array_column($vm['releaseDates'], 'kind');
        self::assertSame(['cinema', 'digital'], $kinds); // physical null → skipped, fixed order
        self::assertFalse($vm['releaseDates'][0]['upcoming']); // cinema 2y ago
        self::assertTrue($vm['releaseDates'][1]['upcoming']);  // digital +30d
        self::assertTrue($vm['releaseDates'][1]['floating'], 'Radarr release dates are calendar days (final review #2)');
    }

    public function testQuickLookTmdbMovieParsesReleaseDates(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getMovie')->willReturn([
            'id' => 603, 'title' => 'The Matrix', 'release_date' => '1999-03-31',
            'genres' => [], 'overview' => 'x', 'vote_average' => 8.2,
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'US', 'release_dates' => [
                    ['type' => 3, 'release_date' => '1999-03-31T00:00:00.000Z'],
                    ['type' => 4, 'release_date' => '2020-01-01T00:00:00.000Z'],
                ]],
                ['iso_3166_1' => 'FR', 'release_dates' => [
                    ['type' => 5, 'release_date' => '2099-01-01T00:00:00.000Z'],
                ]],
            ]],
        ]);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k, array $p = []) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class), new NullLogger(),
            $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);

        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);
        $vm = $m->invoke($controller, 'movie', 603);

        $kinds = array_column($vm['releaseDates'], 'kind');
        self::assertSame(['cinema', 'digital', 'physical'], $kinds);
        self::assertTrue($vm['releaseDates'][2]['upcoming']); // FR physical year 2099
    }

    public function testQuickLookTmdbTvZeroSeasonsRenders(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getTv')->willReturn([
            'id' => 12345, 'name' => 'Announced Show', 'first_air_date' => '2025-01-01',
            'overview' => 'Not yet aired.', 'number_of_seasons' => 0,
            'vote_average' => 0.0, 'poster_path' => '/ap.jpg', 'backdrop_path' => '/ab.jpg',
            'genres' => [['id' => 10, 'name' => 'Drama']],
            'networks' => [['id' => 9, 'name' => 'Net']],
        ]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            fn(string $k, array $p = []) => $k === 'dashboard.quicklook.seasons' ? $p['count'] . ' saisons' : $k
        );

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class), new NullLogger(),
            $translator, $this->createMock(CacheInterface::class), $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);

        $tv = $m->invoke($controller, 'tv', 12345);
        self::assertStringContainsString('0 saisons', $tv['metaLine']);
    }

    public function testQuickLookLibrarySeriesIncludesAirInfo(): void
    {
        $seriesRow = [
            'id' => 7, 'title' => 'Severance', 'year' => 2022, 'overview' => 'x',
            'genres' => [], 'ratings' => 8.4, 'network' => 'Apple TV+',
            'poster' => 's', 'fanart' => null, 'monitored' => true, 'hasFile' => false,
            'status' => 'continuing', 'ended' => false,
            'firstAired'     => new \DateTimeImmutable('-3 years'),
            'nextAiring'     => new \DateTimeImmutable('+10 days'),
            'previousAiring' => new \DateTimeImmutable('-20 days'),
            '_instanceSlug' => 'sonarr-1', '_instanceName' => 'Sonarr',
        ];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_SONARR
                ? [$this->instance('sonarr-1', 'Sonarr')] : []
        );
        $sonarr = $this->createMock(SonarrClient::class);
        $sonarr->method('withInstance')->willReturnSelf();
        $sonarr->method('getSeries')->willReturn([$seriesRow]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k, array $p = []) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $sonarr, $this->createMock(JellyseerrClient::class), $this->createMock(TmdbClient::class),
            $this->createMock(WatchlistItemRepository::class), $instances, new NullLogger(),
            $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookLibrary');
        $m->setAccessible(true);
        $vm = $m->invoke($controller, 'series', 'sonarr-1', 7);

        self::assertSame('continuing', $vm['airStatus']);
        $kinds = array_column($vm['releaseDates'], 'kind');
        self::assertContains('first_aired', $kinds);
        self::assertContains('next_episode', $kinds);
        self::assertNotContains('ended', $kinds);

        // Final review, Important #2: firstAired is a calendar day, but
        // nextAiring/previousAiring come from Sonarr's airDateUtc — instants
        // that must be converted to the display zone, never floated.
        $byKind = array_column($vm['releaseDates'], null, 'kind');
        self::assertTrue($byKind['first_aired']['floating']);
        self::assertFalse($byKind['next_episode']['floating'], 'an evening broadcast west of UTC is "tomorrow" in UTC');
    }

    public function testQuickLookLibrarySeriesEndedShowsEndDate(): void
    {
        $seriesRow = [
            'id' => 99, 'title' => 'The Wire', 'year' => 2002, 'overview' => 'Baltimore crime.',
            'genres' => [], 'ratings' => 9.3, 'network' => 'HBO',
            'poster' => 'w', 'fanart' => null, 'monitored' => false, 'hasFile' => false,
            'status' => 'ended', 'ended' => true,
            'firstAired'     => new \DateTimeImmutable('-5 years'),
            'nextAiring'     => null,
            'previousAiring' => new \DateTimeImmutable('-1 year'),
            '_instanceSlug' => 'sonarr-1', '_instanceName' => 'Sonarr',
        ];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_SONARR
                ? [$this->instance('sonarr-1', 'Sonarr')] : []
        );
        $sonarr = $this->createMock(SonarrClient::class);
        $sonarr->method('withInstance')->willReturnSelf();
        $sonarr->method('getSeries')->willReturn([$seriesRow]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k, array $p = []) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $sonarr, $this->createMock(JellyseerrClient::class), $this->createMock(TmdbClient::class),
            $this->createMock(WatchlistItemRepository::class), $instances, new NullLogger(),
            $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookLibrary');
        $m->setAccessible(true);
        $vm = $m->invoke($controller, 'series', 'sonarr-1', 99);

        self::assertSame('ended', $vm['airStatus']);
        $kinds = array_column($vm['releaseDates'], 'kind');
        self::assertContains('first_aired', $kinds);
        self::assertContains('ended', $kinds);
        self::assertNotContains('next_episode', $kinds);
    }

    public function testQuickLookTmdbTvIncludesAirInfo(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getTv')->willReturn([
            'id' => 95396, 'name' => 'Severance', 'first_air_date' => '2022-02-18',
            'genres' => [], 'overview' => 'x', 'vote_average' => 8.4,
            'status' => 'Returning Series', 'number_of_seasons' => 2,
            'networks' => [['name' => 'Apple TV+']],
            'next_episode_to_air' => ['air_date' => '2099-01-15'],
            'last_episode_to_air' => ['air_date' => '2022-04-08'],
        ]);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k, array $p = []) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class), new NullLogger(),
            $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);
        $vm = $m->invoke($controller, 'tv', 95396);

        self::assertSame('continuing', $vm['airStatus']);
        $kinds = array_column($vm['releaseDates'], 'kind');
        self::assertContains('first_aired', $kinds);
        self::assertContains('next_episode', $kinds);
    }

    // ── Wokeometer quick-look integration ───────────────────────────────

    /**
     * @param array<string, mixed> $row
     */
    private function wokeLibraryController(string $type, array $row, ?\App\Service\Wokeometer\WokeometerLookup $woke): DashboardController
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $k, callable $cb) => $cb($this->cacheItem()));

        $isSeries  = $type === 'series';
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $t): array => $t === ($isSeries ? ServiceInstance::TYPE_SONARR : ServiceInstance::TYPE_RADARR)
                ? [$this->instance($isSeries ? 'sonarr-1' : 'radarr-1', 'Inst')] : []
        );

        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('withInstance')->willReturnSelf();
        $radarr->method('getMovies')->willReturn($isSeries ? [] : [$row]);
        $sonarr = $this->createMock(SonarrClient::class);
        $sonarr->method('withInstance')->willReturnSelf();
        $sonarr->method('getSeries')->willReturn($isSeries ? [$row] : []);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $radarr, $sonarr,
            $this->createMock(JellyseerrClient::class), $this->createMock(TmdbClient::class),
            $this->createMock(WatchlistItemRepository::class), $instances, new NullLogger(),
            $translator, $cache, $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
            wokeometer: $woke,
        );
        $this->attachRouter($controller);

        return $controller;
    }

    /** @return array<string, mixed> */
    private function wokeView(): array
    {
        return ['score' => 7, 'tldr' => 'Summary.', 'url' => 'https://wokeometer.app/media/movie/x', 'analyzed' => true, 'title' => 'X', 'updatedAt' => 1];
    }

    private function invokeQuickLookLibrary(DashboardController $c, string $type, string $slug, int $id): mixed
    {
        $m = new ReflectionMethod(DashboardController::class, 'quickLookLibrary');
        $m->setAccessible(true);
        return $m->invoke($c, $type, $slug, $id);
    }

    public function testQuickLookLibraryMovieExposesWokeometerAndStillLacksTmdbId(): void
    {
        $woke = $this->createMock(\App\Service\Wokeometer\WokeometerLookup::class);
        $woke->expects($this->once())->method('forTmdb')->with('movie', 603)->willReturn($this->wokeView());

        $row = ['id' => 42, 'title' => 'The Matrix', 'tmdbId' => 603, 'hasFile' => true, 'monitored' => true, '_instanceSlug' => 'radarr-1'];
        $vm  = $this->invokeQuickLookLibrary($this->wokeLibraryController('movie', $row, $woke), 'movie', 'radarr-1', 42);

        self::assertSame($this->wokeView(), $vm['wokeometer']);
        // TRAP #1: a tmdbId on the library view-model would render a watchlist/TMDb button with an empty type.
        self::assertArrayNotHasKey('tmdbId', $vm);
        self::assertArrayNotHasKey('tmdbType', $vm);
    }

    public function testQuickLookLibrarySeriesLooksUpWithTvVocabulary(): void
    {
        $woke = $this->createMock(\App\Service\Wokeometer\WokeometerLookup::class);
        $woke->expects($this->once())->method('forTmdb')->with('tv', 95396)->willReturn($this->wokeView());

        $row = ['id' => 7, 'title' => 'Severance', 'tmdbId' => 95396, 'monitored' => true, '_instanceSlug' => 'sonarr-1'];
        $vm  = $this->invokeQuickLookLibrary($this->wokeLibraryController('series', $row, $woke), 'series', 'sonarr-1', 7);

        self::assertSame($this->wokeView(), $vm['wokeometer']);
    }

    public function testQuickLookLibraryRowWithoutTmdbIdSkipsTheLookup(): void
    {
        $woke = $this->createMock(\App\Service\Wokeometer\WokeometerLookup::class);
        $woke->expects($this->never())->method('forTmdb');

        $row = ['id' => 42, 'title' => 'No TMDb', '_instanceSlug' => 'radarr-1'];
        $vm  = $this->invokeQuickLookLibrary($this->wokeLibraryController('movie', $row, $woke), 'movie', 'radarr-1', 42);

        self::assertArrayHasKey('wokeometer', $vm);
        self::assertNull($vm['wokeometer']);
    }

    public function testQuickLookLibraryWithoutWokeometerServiceYieldsNull(): void
    {
        $row = ['id' => 42, 'title' => 'X', 'tmdbId' => 603, '_instanceSlug' => 'radarr-1'];
        $vm  = $this->invokeQuickLookLibrary($this->wokeLibraryController('movie', $row, null), 'movie', 'radarr-1', 42);

        self::assertNull($vm['wokeometer']);
        self::assertSame('X', $vm['title']);
    }

    public function testQuickLookLibraryLookupFailureLeavesTheViewModelIntact(): void
    {
        $woke = $this->createMock(\App\Service\Wokeometer\WokeometerLookup::class);
        $woke->method('forTmdb')->willThrowException(new \RuntimeException('db gone'));

        $row = ['id' => 42, 'title' => 'The Matrix', 'tmdbId' => 603, '_instanceSlug' => 'radarr-1'];
        $vm  = $this->invokeQuickLookLibrary($this->wokeLibraryController('movie', $row, $woke), 'movie', 'radarr-1', 42);

        self::assertNotNull($vm, 'a Wokeometer failure must not take the quick-look down');
        self::assertSame('The Matrix', $vm['title']);
        self::assertNull($vm['wokeometer']);
    }

    public function testQuickLookTmdbExposesWokeometerForBothTypes(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getMovie')->willReturn(['id' => 603, 'title' => 'The Matrix', 'release_date' => '1999-03-31']);
        $tmdb->method('getTv')->willReturn(['id' => 95396, 'name' => 'Severance', 'first_air_date' => '2022-02-18']);

        $woke  = $this->createMock(\App\Service\Wokeometer\WokeometerLookup::class);
        $calls = [];
        $woke->method('forTmdb')->willReturnCallback(function (string $t, int $id) use (&$calls) {
            $calls[] = [$t, $id];
            return $this->wokeView();
        });

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class), new NullLogger(),
            $translator, $this->createMock(CacheInterface::class), $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
            wokeometer: $woke,
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);

        $movie = $m->invoke($controller, 'movie', 603);
        $tv    = $m->invoke($controller, 'tv', 95396);

        self::assertSame($this->wokeView(), $movie['wokeometer']);
        self::assertSame($this->wokeView(), $tv['wokeometer']);
        self::assertSame([['movie', 603], ['tv', 95396]], $calls);
    }

    public function testQuickLookTmdbWithoutWokeometerServiceHasNullKey(): void
    {
        $tmdb = $this->createMock(TmdbClient::class);
        $tmdb->method('getMovie')->willReturn(['id' => 603, 'title' => 'The Matrix']);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn(string $k) => $k);

        $controller = new DashboardController(
            $this->createMock(HealthService::class), $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class), $this->createMock(JellyseerrClient::class),
            $tmdb, $this->createMock(WatchlistItemRepository::class),
            $this->createMock(ServiceInstanceProvider::class), new NullLogger(),
            $translator, $this->createMock(CacheInterface::class), $this->createMock(TautulliClient::class),
            new \App\Service\DashboardLayoutService($this->createMock(\App\Service\ConfigService::class)),
        );
        $this->attachRouter($controller);
        $m = new ReflectionMethod(DashboardController::class, 'quickLookTmdb');
        $m->setAccessible(true);

        $vm = $m->invoke($controller, 'movie', 603);
        self::assertArrayHasKey('wokeometer', $vm);
        self::assertNull($vm['wokeometer']);
    }

    // ── DD-3 (review 2026-11-06): a partial calendar must not be cached ─────

    public function testAPartialUpcomingCalendarIsNotCached(): void
    {
        $radarrInst = $this->instance('radarr-1', 'Radarr');
        $sonarrInst = new ServiceInstance(ServiceInstance::TYPE_SONARR, 'sonarr-1', 'Sonarr', 'http://s:8989', 'k');
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_RADARR ? [$radarrInst] : [$sonarrInst]
        );
        $instances->method('getDefault')->willReturn($radarrInst);

        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('withInstance')->willReturn($radarr);
        $radarr->method('getCalendar')->willReturn([
            ['id' => 1, 'title' => 'Movie', 'year' => 2026, 'tmdbId' => 5, 'digitalAt' => new \DateTimeImmutable('tomorrow', new \DateTimeZone('UTC'))],
        ]);
        $radarr->method('getLastError')->willReturn(null);

        $sonarr = $this->createMock(SonarrClient::class);
        $sonarr->method('withInstance')->willReturn($sonarr);
        $sonarr->method('getCalendar')->willReturn([]); // Sonarr timed out: [] + recorded error
        $sonarr->method('getLastError')->willReturn(['code' => 0, 'method' => 'GET', 'path' => '/api/v3/calendar', 'message' => 'timed out']);

        $cache = new \Symfony\Component\Cache\Adapter\ArrayAdapter();
        $controller = $this->makeController(radarr: $radarr, sonarr: $sonarr, instances: $instances, cache: $cache);

        $m = new ReflectionMethod(DashboardController::class, 'upcomingReleases');
        $m->setAccessible(true);
        $items = $m->invoke($controller);

        self::assertCount(1, $items, 'the Radarr half still renders');
        self::assertFalse($cache->hasItem('dash.upcoming'), 'half a calendar must not be served for 5 minutes');
    }

    public function testACompleteUpcomingCalendarIsCached(): void
    {
        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('withInstance')->willReturn($radarr);
        $radarr->method('getCalendar')->willReturn([
            ['id' => 1, 'title' => 'Movie', 'year' => 2026, 'tmdbId' => 5, 'digitalAt' => new \DateTimeImmutable('tomorrow', new \DateTimeZone('UTC'))],
        ]);
        $radarr->method('getLastError')->willReturn(null);
        $cache = new \Symfony\Component\Cache\Adapter\ArrayAdapter();
        $controller = $this->makeController(radarr: $radarr, cache: $cache);

        $m = new ReflectionMethod(DashboardController::class, 'upcomingReleases');
        $m->setAccessible(true);
        $m->invoke($controller);

        self::assertTrue($cache->hasItem('dash.upcoming'));
    }

    // ── C1 (review 2026-11-06): an outage is not an empty widget ────────────

    private function upcomingFlag(DashboardController $controller): bool
    {
        $m = new ReflectionMethod(DashboardController::class, 'upcomingReleases');
        $m->setAccessible(true);
        $m->invoke($controller);

        return (bool) (new \ReflectionProperty(DashboardController::class, 'upcomingUnreachable'))->getValue($controller);
    }

    private function calendarClient(string $class, ?array $error): \PHPUnit\Framework\MockObject\MockObject
    {
        $client = $this->createMock($class);
        $client->method('withInstance')->willReturn($client);
        $client->method('getCalendar')->willReturn([]);
        $client->method('getLastError')->willReturn($error);

        return $client;
    }

    private const TIMED_OUT = ['code' => 0, 'method' => 'GET', 'path' => '/api/v3/calendar', 'message' => 'timed out'];

    public function testUpcomingWidgetAnswers502WhenEveryLibraryFailed(): void
    {
        $health = $this->createMock(HealthService::class);
        $health->method('isConfigured')->willReturn(true);
        $controller = $this->makeController(
            health: $health,
            radarr: $this->calendarClient(RadarrClient::class, self::TIMED_OUT),
            cache: new \Symfony\Component\Cache\Adapter\ArrayAdapter(),
        );

        self::assertSame(502, $controller->widgetUpcoming()->getStatusCode(), 'the dashboard shows "failed to load" + Retry, not "Nothing this week"');
    }

    /** Review 2026-11-21 L6: the hero gets the same outage verdict as the calendar card. */
    public function testHeroIsToldWhenEveryLibraryFailed(): void
    {
        $health = $this->createMock(HealthService::class);
        $health->method('isConfigured')->willReturnCallback(fn(string $s): bool => $s === 'radarr');
        $controller = $this->makeController(
            health: $health,
            radarr: $this->calendarClient(RadarrClient::class, self::TIMED_OUT),
            cache: new \Symfony\Component\Cache\Adapter\ArrayAdapter(),
        );
        $params = [];
        $twig = $this->createMock(\Twig\Environment::class);
        $twig->method('render')->willReturnCallback(function (string $view, array $p) use (&$params): string { $params = $p; return ''; });
        $container = $this->createMock(\Psr\Container\ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(fn(string $id) => $id === 'twig' ? $twig : null);
        $controller->setContainer($container);

        $controller->widgetHero();

        self::assertTrue($params['upcoming_unreachable'] ?? null);
    }

    /** Review 2026-12-22, M20: the other library may have releases we could not read. */
    public function testAnEmptyWeekWithOneLibraryDownIsAnOutage(): void
    {
        $radarrInst = $this->instance('radarr-1', 'Radarr');
        $sonarrInst = new ServiceInstance(ServiceInstance::TYPE_SONARR, 'sonarr-1', 'Sonarr', 'http://s:8989', 'k');
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getEnabled')->willReturnCallback(
            fn(string $type): array => $type === ServiceInstance::TYPE_RADARR ? [$radarrInst] : [$sonarrInst]
        );
        $controller = $this->makeController(
            radarr: $this->calendarClient(RadarrClient::class, null),
            sonarr: $this->calendarClient(SonarrClient::class, self::TIMED_OUT),
            instances: $instances,
            cache: new \Symfony\Component\Cache\Adapter\ArrayAdapter(),
        );

        self::assertTrue($this->upcomingFlag($controller));
    }

    public function testAnEmptyWeekFromAHealthyLibraryIsNotAnOutage(): void
    {
        $controller = $this->makeController(
            radarr: $this->calendarClient(RadarrClient::class, null),
            cache: new \Symfony\Component\Cache\Adapter\ArrayAdapter(),
        );

        self::assertFalse($this->upcomingFlag($controller));
    }

    public function testRequestsWidgetAnswers502WhenSeerrFailed(): void
    {
        $health = $this->createMock(HealthService::class);
        $health->method('isConfigured')->willReturn(true);
        $seerr = $this->createMock(JellyseerrClient::class);
        $seerr->method('getRequests')->willReturn(['pageInfo' => [], 'results' => []]);
        $seerr->method('getLastError')->willReturn(['code' => 0, 'method' => 'GET', 'path' => '/api/v1/request', 'message' => 'circuit open']);
        $controller = $this->makeController(health: $health, jellyseerr: $seerr);

        self::assertSame(502, $controller->widgetRequests()->getStatusCode(), 'Seerr down is not "No pending requests"');
    }

    public function testNoPendingRequestsIsNotAnOutage(): void
    {
        $seerr = $this->createMock(JellyseerrClient::class);
        $seerr->method('getRequests')->willReturn(['pageInfo' => [], 'results' => []]);
        $seerr->method('getLastError')->willReturn(null);
        $controller = $this->makeController(jellyseerr: $seerr);

        $m = new ReflectionMethod(DashboardController::class, 'pendingRequests');
        $m->setAccessible(true);
        self::assertSame([], $m->invoke($controller));
        self::assertFalse((new \ReflectionProperty(DashboardController::class, 'requestsUnreachable'))->getValue($controller));
    }

    // ── C2 / DD-4 (review 2026-11-06): "today" is the display zone's date ───

    public function testTodayIsDerivedFromTheDisplayTimezoneNotTheProcessZone(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/Controller/DashboardController.php');
        self::assertStringNotContainsString("new \\DateTimeImmutable('today')", $src, 'every "today" goes through the display-zone helper');
        self::assertStringContainsString('CalendarDay::todayIn(', $src);
    }
}
