<?php

namespace App\Tests\Service\Media;

use App\Service\ConfigService;
use App\Service\Media\EmbyClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\ServiceHealthCache;
use App\Service\Media\SonarrClient;
use App\Service\Media\TautulliClient;
use App\Service\Media\TorrentResolverService;
use App\Service\Media\TracearrClient;
use App\Service\Media\TransmissionClient;
use App\Service\ServiceInstanceProvider;
use App\Entity\ServiceInstance;
use App\Tests\Support\LocalHttp;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** Review 2026-12-22, batch 6: client findings, against a real local server. */
#[AllowMockObjectsWithoutExpectations]
class LowFindingsClientTest extends TestCase
{
    private string $base = '';
    private ServiceHealthCache $health;

    protected function setUp(): void
    {
        $this->base = rtrim(LocalHttp::serverUrl() ?? '', '/');
        if ($this->base === '') {
            $this->markTestSkipped('no local server here');
        }
        $this->health = new ServiceHealthCache(new ArrayAdapter());
    }

    /** @param array<string, string> $values */
    private function config(array $values): ConfigService
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(static fn(string $k): ?string => $values[$k] ?? null);
        $config->method('require')->willReturnCallback(static fn(string $k): string => $values[$k] ?? '');
        $config->method('has')->willReturnCallback(static fn(string $k): bool => isset($values[$k]));

        return $config;
    }

    public function testATorrentThatIsAlreadyThereIsNotAdded(): void
    {
        $t = new TransmissionClient($this->config(['transmission_url' => $this->base . '/tr']), new NullLogger(), $this->health);
        LocalHttp::route('/tr/transmission/rpc', 200, '{"result":"success","arguments":{"torrent-added":{"id":1}}}');
        $this->assertTrue($t->addTorrentFromUrl('magnet:?xt=urn:btih:' . str_repeat('a', 40)));
        $this->assertSame(0, $t->duplicates());
        LocalHttp::route('/tr/transmission/rpc', 200, '{"result":"success","arguments":{"torrent-duplicate":{"id":1}}}');
        $this->assertFalse($t->addTorrentFromFiles([['content' => 'x', 'name' => 'x.torrent']]));
        $this->assertSame(1, $t->duplicates());
        $this->assertNull($t->getLastError());
        $t->reset();
        $this->assertSame(0, $t->duplicates());
    }

    /** One answer per torrent: a batch must not hide a failure, nor call a half success a failure. */
    public function testABatchWithADuplicate(): void
    {
        LocalHttp::route('/tb/transmission/rpc', 200, '{"result":"success","arguments":{"torrent-added":{"id":1}}}', 'btih:new');
        LocalHttp::route('/tb/transmission/rpc', 200, '{"result":"success","arguments":{"torrent-duplicate":{"id":1}}}', 'btih:old');
        LocalHttp::route('/tb/transmission/rpc', 200, '{"result":"invalid or corrupt torrent file"}', 'btih:bad');
        $t = new TransmissionClient($this->config(['transmission_url' => $this->base . '/tb']), new NullLogger(), $this->health);
        $this->assertTrue($t->addTorrentFromUrl("magnet:?xt=urn:btih:new\nmagnet:?xt=urn:btih:old"));
        $t->reset();
        $this->assertFalse($t->addTorrentFromUrl("magnet:?xt=urn:btih:bad\nmagnet:?xt=urn:btih:old"));
        $this->assertStringContainsString('corrupt', (string) ($t->getLastError()['message'] ?? ''));
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function tautulliErrors(): iterable
    {
        yield 'wrong key'       => [401, '{"response":{"result":"error","message":"Invalid apikey"}}', 'auth'];
        yield 'wrong key, 200'  => [200, '{"response":{"result":"error","message":"Invalid apikey"}}', 'auth'];
        yield 'its own error, 200' => [200, '{"response":{"result":"error","message":"Something broke"}}', 'unreachable'];
        yield 'its own error'   => [500, '{"response":{"result":"error","message":"Check the logs for errors"}}', 'unreachable'];
    }

    #[DataProvider('tautulliErrors')]
    public function testOnlyAWrongKeyIsCalledAWrongKeyByTautulli(int $code, string $body, string $error): void
    {
        LocalHttp::route('/ta/api/v2', $code, $body);
        $t = new TautulliClient($this->config(['tautulli_url' => $this->base . '/ta', 'tautulli_api_key' => 'k']), new NullLogger(), $this->health);
        $this->assertSame($error, $t->getActivity()['error']);
        $this->assertSame($error === 'auth' ? 401 : $code, $t->getLastError()['code'] ?? null, 'the Tautulli page tells them apart by this');
    }

    public function testARefusedPictureDoesNotStopTautulli(): void
    {
        LocalHttp::route('/ti/api/v2', 400, '');
        $t = new TautulliClient($this->config(['tautulli_url' => $this->base . '/ti', 'tautulli_api_key' => 'k']), new NullLogger(), $this->health);
        $this->assertNull($t->fetchImage('/library/sections/1/x', 100, 100));
        $this->assertFalse($this->health->isDown('tautulli'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function embyErrors(): iterable
    {
        yield 'wrong key' => [401, 'auth'];
        yield 'proxy'     => [502, 'unreachable'];
    }

    #[DataProvider('embyErrors')]
    public function testOnlyAWrongKeyIsCalledAWrongKeyByEmby(int $code, string $error): void
    {
        foreach (['/em/Sessions', '/em/emby/Sessions'] as $path) {
            LocalHttp::route($path, $code, 'nope');
        }
        $e = new EmbyClient($this->config(['emby_url' => $this->base . '/em', 'emby_api_key' => 'k']), new NullLogger(), $this->health);
        $this->assertSame($error, $e->getActivity()['error']);
    }

    /** @return iterable<string, array{?string, string}> */
    public static function zones(): iterable
    {
        yield 'the setting'    => ['America/New_York', 'America/New_York'];
        yield 'not set'        => [null, date_default_timezone_get()];
        yield 'a broken value' => ['Mars/Olympus', date_default_timezone_get()];
    }

    #[DataProvider('zones')]
    public function testTracearrCountsDaysInTheDisplayZone(?string $stored, string $expected): void
    {
        $c = new TracearrClient($this->config($stored === null ? [] : ['display_timezone' => $stored]), new NullLogger());
        $this->assertSame($expected, (new \ReflectionMethod($c, 'timezone'))->invoke($c));
    }

    private function radarr(): RadarrClient
    {
        $i = new ServiceInstance('radarr', 'radarr-1', 'R', $this->base . '/ra', 'k');
        $p = $this->createMock(ServiceInstanceProvider::class);
        $p->method('getDefault')->willReturn($i);

        return new RadarrClient($p, new NullLogger(), $this->health);
    }

    public function testTheNotificationTestSendsTheWholeNotification(): void
    {
        // Radarr refuses anything but the complete notification.
        LocalHttp::route('/ra/api/v3/notification/test', 200, '{}', '"implementation":"Webhook"');
        LocalHttp::route('/ra/api/v3/notification/test', 400, '[{"errorMessage":"incomplete"}]');
        LocalHttp::route('/ra/api/v3/notification/3', 200, '{"id":3,"implementation":"Webhook","fields":[]}');
        $this->assertTrue($this->radarr()->testNotification(3));
        LocalHttp::route('/ra/api/v3/notification/5', 200, '{"id":5,"implementation":"Broken"}');
        $this->assertFalse($this->radarr()->testNotification(5));
        LocalHttp::route('/ra/api/v3/notification/4', 404, '{}');
        $this->assertFalse($this->radarr()->testNotification(4), 'gone: nothing to test');
    }

    public function testAnExclusionKeepsItsYear(): void
    {
        LocalHttp::route('/ra/api/v3/exclusions', 201, '{"id":1}', '"movieYear":1999');
        $this->assertSame(['id' => 1], $this->radarr()->addImportListExclusion(603, 'The Matrix', 1999));
    }

    /** "Season 2" and COMPLETE are part of a film's name. */
    public function testAFilmKeepsItsSeason(): void
    {
        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('withInstance')->willReturnSelf();
        $radarr->method('getRawMovies')->willReturn([['id' => 1, 'title' => 'Open Water'], ['id' => 2, 'title' => 'Open Season'], ['id' => 3, 'title' => 'Open Season 2']]);
        $p = $this->createMock(ServiceInstanceProvider::class);
        $p->method('getEnabled')->willReturn([new ServiceInstance('radarr', 'radarr-1', 'R', 'http://r.invalid', 'k')]);
        $r = (new TorrentResolverService($radarr, $this->createMock(SonarrClient::class), $p))->resolve('radarr', 'Open.Season.2.1080p.BluRay.x264');
        $this->assertSame(3, $r['id'] ?? null, (string) json_encode($r));
    }

    /** @return iterable<string, array{string, string}> */
    public static function packs(): iterable
    {
        yield 'season'            => ['NCIS.Los.Angeles.S05.1080p.WEB-DL', 'ncis-la'];
        yield 'episode'           => ['NCIS.Los.Angeles.S05E03.1080p.WEB-DL', 'ncis-la'];
        yield 'the parent itself' => ['NCIS.S05.1080p.WEB-DL', 'ncis'];
        yield 'complete'          => ['NCIS.Los.Angeles.COMPLETE.1080p', 'ncis-la'];
        yield 'extra words'       => ['NCIS.Los.Angeles.Extended.S05.1080p', 'ncis-la'];
    }

    #[DataProvider('packs')]
    public function testASeasonPackOpensItsOwnShow(string $release, string $show): void
    {
        $ids = ['ncis' => 1, 'ncis-la' => 2];
        $sonarr = $this->createMock(SonarrClient::class);
        $sonarr->method('withInstance')->willReturnSelf();
        $sonarr->method('getRawAllSeries')->willReturn([['id' => 1, 'title' => 'NCIS'], ['id' => 2, 'title' => 'NCIS: Los Angeles']]);
        $p = $this->createMock(ServiceInstanceProvider::class);
        $p->method('getEnabled')->willReturn([new ServiceInstance('sonarr', 'sonarr-1', 'S', 'http://s.invalid', 'k')]);
        $r = (new TorrentResolverService($this->createMock(RadarrClient::class), $sonarr, $p))->resolve('sonarr', $release);
        $this->assertSame($ids[$show], $r['id'] ?? null, (string) json_encode($r));
    }
}
