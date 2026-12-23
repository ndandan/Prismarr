<?php

namespace App\Tests\Service\Media;

use App\Entity\ServiceInstance;
use App\Service\ConfigService;
use App\Service\Media\BazarrClient;
use App\Service\Media\DelugeClient;
use App\Service\Media\EmbyClient;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\ServiceHealthCache;
use App\Service\Media\SonarrClient;
use App\Service\Media\TautulliClient;
use App\Service\Media\TracearrClient;
use App\Service\Media\TransmissionClient;
use App\Service\Media\Usenet\NzbgetClient;
use App\Service\Media\Usenet\SabnzbdClient;
use App\Service\ServiceInstanceProvider;
use App\Tests\Support\LocalHttp;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Review 2026-12-22, M20-M24: after one failed call the circuit breaker
 * answers "nothing" for 10 seconds. Every client must say that this was a
 * failure, or its pages show an outage as an empty list. Real clients, no
 * mocked getLastError(): that is how the gap stayed hidden.
 */
#[AllowMockObjectsWithoutExpectations]
class ClientOpenCircuitErrorTest extends TestCase
{
    private const DEAD = 'http://127.0.0.1:1'; // nothing listens on port 1

    /** @return iterable<string, array{class-string, string, callable(object): mixed}> */
    public static function clients(): iterable
    {
        yield 'Radarr'          => [RadarrClient::class, 'radarr', static fn (RadarrClient $c) => $c->getCalendar(7, 0)];
        yield 'Radarr batch'    => [RadarrClient::class, 'radarr', static fn (RadarrClient $c) => $c->multiGet(['status' => ['path' => '/api/v3/system/status']])];
        yield 'Radarr delete'   => [RadarrClient::class, 'radarr', static fn (RadarrClient $c) => $c->deleteBlocklistItem(1)];
        yield 'Radarr command'  => [RadarrClient::class, 'radarr', static fn (RadarrClient $c) => $c->rssSync()];
        yield 'Sonarr'          => [SonarrClient::class, 'sonarr', static fn (SonarrClient $c) => $c->getCalendar(7, 0)];
        yield 'Sonarr batch'    => [SonarrClient::class, 'sonarr', static fn (SonarrClient $c) => $c->multiGet(['status' => ['path' => '/api/v3/system/status']])];
        yield 'Prowlarr'        => [ProwlarrClient::class, 'prowlarr', static fn (ProwlarrClient $c) => $c->getIndexers()];
        yield 'Prowlarr search' => [ProwlarrClient::class, 'prowlarr', static fn (ProwlarrClient $c) => $c->search('x')];
        yield 'Seerr'           => [JellyseerrClient::class, 'jellyseerr', static fn (JellyseerrClient $c) => $c->getUsers()];
        yield 'Bazarr'          => [BazarrClient::class, 'bazarr', static fn (BazarrClient $c) => $c->getMovies()];
        yield 'qBittorrent'     => [QBittorrentClient::class, 'qbittorrent', static fn (QBittorrentClient $c) => $c->getTorrents()];
        yield 'Deluge'          => [DelugeClient::class, 'deluge', static fn (DelugeClient $c) => $c->getTorrents()];
        yield 'Transmission'    => [TransmissionClient::class, 'transmission', static fn (TransmissionClient $c) => $c->getTorrents()];
        yield 'SABnzbd'         => [SabnzbdClient::class, 'sabnzbd', static fn (SabnzbdClient $c) => $c->getQueue()];
        yield 'SABnzbd upload'  => [SabnzbdClient::class, 'sabnzbd', static fn (SabnzbdClient $c) => $c->addNzbFromFiles([['content' => 'x', 'name' => 'x.nzb']])];
        yield 'NZBGet'          => [NzbgetClient::class, 'nzbget', static fn (NzbgetClient $c) => $c->getQueue()];
        yield 'Tautulli'        => [TautulliClient::class, 'tautulli', static fn (TautulliClient $c) => $c->getLibraries()];
        yield 'Tracearr'        => [TracearrClient::class, 'tracearr', static fn (TracearrClient $c) => $c->getUsers()];
        yield 'Emby'            => [EmbyClient::class, 'emby', static fn (EmbyClient $c) => $c->getActivity()];
    }

    private function make(string $class, ServiceHealthCache $health, string $url = self::DEAD): object
    {
        if (in_array($class, [RadarrClient::class, SonarrClient::class], true)) {
            $type      = $class === RadarrClient::class ? ServiceInstance::TYPE_RADARR : ServiceInstance::TYPE_SONARR;
            $instances = $this->createMock(ServiceInstanceProvider::class);
            $instances->method('getDefault')->willReturn(new ServiceInstance($type, $type . '-1', 'Main', $url, 'k'));
            // Bound, as MultiInstanceBinderSubscriber does for every page.
            return (new $class($instances, new NullLogger(), $health))->withInstance($instances->getDefault($type));
        }
        $value  = static fn (string $k): ?string => match (true) {
            str_ends_with($k, '_url')     => $url,
            str_ends_with($k, '_enabled') => null,
            default                       => 'x',
        };
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback($value);
        $config->method('has')->willReturn(true);
        $config->method('require')->willReturnCallback(static fn (string $k): string => (string) $value($k));

        return new $class($config, new NullLogger(), $health);
    }

    /** @param callable(object): mixed $read */
    #[DataProvider('clients')]
    public function testARefusedConnectionAndTheTenSecondsAfterItAreReported(string $class, string $service, callable $read): void
    {
        $health = new ServiceHealthCache(new ArrayAdapter());
        $first  = $this->make($class, $health);
        $read($first);
        $this->assertNotNull($first->getLastError(), 'the refused connection itself');
        $cause = $first->getLastError()['message'];

        $read($first);
        $this->assertSame($cause, $first->getLastError()['message'], 'a second call keeps the real reason');

        $this->assertTrue($health->isDown($service) || $health->isDown($service, $service . '-1'), 'the breaker is open');
        $next = $this->make($class, $health); // the next page load
        $read($next);
        $this->assertNotNull($next->getLastError(), 'skipped because of the open breaker');
        $this->assertSame(0, (int) $next->getLastError()['code']);
        $this->assertStringContainsString('circuit open', (string) $next->getLastError()['message']);
    }

    /** @return iterable<string, array{class-string<RadarrClient|SonarrClient>, string}> */
    public static function arrs(): iterable
    {
        yield 'Radarr' => [RadarrClient::class, 'radarr'];
        yield 'Sonarr' => [SonarrClient::class, 'sonarr'];
    }

    /** The status call's success must not hide that the queue itself was refused. */
    public function testAnNzbgetQueueThatFailedIsNotEmpty(): void
    {
        LocalHttp::serverUrl() ?? $this->markTestSkipped('no local server');
        LocalHttp::route('/jsonrpc', 200, '{"error":{"message":"Invalid procedure"}}', 'listgroups');
        LocalHttp::route('/jsonrpc', 200, '{"result":{"DownloadRate":0}}', 'status');
        /** @var NzbgetClient $c */
        $c = $this->make(NzbgetClient::class, new ServiceHealthCache(new ArrayAdapter()), rtrim((string) LocalHttp::serverUrl(), '/'));

        $this->assertSame([], $c->getQueue()->items);
        $this->assertNotNull($c->getLastError());
    }

    /** Optional follow-up calls (show ids, "last seen") must not look like the main read failed. */
    public function testATracearrDetailThatFailsLeavesTheListAlone(): void
    {
        LocalHttp::serverUrl() ?? $this->markTestSkipped('no local server');
        $uuid = '11111111-2222-4333-8444-555555555555';
        LocalHttp::route('/api/v2/public/history', 200, (string) json_encode(['data' => [['id' => 'a', 'mediaType' => 'episode', 'media' => ['type' => 'episode', 'title' => 'E', 'showId' => $uuid], 'showId' => $uuid]], 'meta' => []]));
        LocalHttp::route('/api/v2/public/media/' . $uuid, 404, '{}');
        LocalHttp::route('/api/v1/public/users', 200, (string) json_encode(['data' => [['id' => 'u', 'username' => 'bob', 'lastActivityAt' => null]]]));
        LocalHttp::route('/api/v1/public/history', 500, '{}');
        /** @var TracearrClient $c */
        $c = $this->make(TracearrClient::class, new ServiceHealthCache(new ArrayAdapter()), rtrim((string) LocalHttp::serverUrl(), '/'));

        $c->getHistory();
        $c->showTmdbId($uuid);
        $this->assertNull($c->getLastError(), 'history');
        $this->assertCount(1, $c->getUsers());
        $this->assertNull($c->getLastError(), 'users');
    }

    /** M24: connected but slow. Only a real curl_multi transfer shows the timeout code. */
    #[DataProvider('arrs')]
    public function testASlowBatchDoesNotOpenTheBreaker(string $class, string $service): void
    {
        $health = new ServiceHealthCache(new ArrayAdapter());
        /** @var RadarrClient|SonarrClient $client */
        $client = $this->make($class, $health, rtrim(LocalHttp::blackholeUrl(), '/'));

        $this->assertSame(['status' => null], $client->multiGet(['status' => ['path' => '/api/v3/system/status']], 1));
        $this->assertNotNull($client->getLastError());
        $this->assertFalse($health->isDown($service) || $health->isDown($service, $service . '-1'), 'slow is not down');
    }
}
