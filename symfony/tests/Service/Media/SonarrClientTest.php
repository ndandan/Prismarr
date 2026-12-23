<?php

namespace App\Tests\Service\Media;

use App\Entity\ServiceInstance;
use App\Service\Media\SonarrClient;
use App\Service\Media\ServiceHealthCache;
use App\Service\ServiceInstanceProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[AllowMockObjectsWithoutExpectations]
class SonarrClientTest extends TestCase
{
    /**
     * Builds a SonarrClient with stubbed deps and only the public methods we
     * want to override (getManualImportPreview + sendCommand). Lets us
     * exercise manualImportFromQueueItems() end-to-end without hitting the wire.
     *
     * @param list<string> $methodsToMock
     */
    private function clientMock(array $methodsToMock): SonarrClient
    {
        return $this->getMockBuilder(SonarrClient::class)
            ->setConstructorArgs([
                $this->createMock(ServiceInstanceProvider::class),
                $this->createMock(LoggerInterface::class),
                $this->createMock(ServiceHealthCache::class),
            ])
            ->onlyMethods($methodsToMock)
            ->getMock();
    }

    public function testManualImportForwardsEnrichedPayloadFromPreview(): void
    {
        $preview = [
            [
                'path'         => '/dl/Show.S01E01.mkv',
                'folderName'   => 'Show.S01',
                'series'       => ['id' => 42],
                'episodes'     => [['id' => 1001], ['id' => 1002]],
                'releaseGroup' => 'GROUP',
                'quality'      => ['quality' => ['id' => 7, 'name' => 'WEBDL-1080p'], 'revision' => ['version' => 1]],
                'languages'    => [['id' => 5, 'name' => 'French']],
                'rejections'   => [],
            ],
        ];

        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->method('getManualImportPreview')->willReturn($preview);
        $client->expects($this->once())
            ->method('sendCommand')
            ->with('ManualImport', $this->callback(function (array $body) {
                if (($body['importMode'] ?? null) !== 'auto') return false;
                if (count($body['files'] ?? []) !== 1) return false;
                $f = $body['files'][0];
                return $f['seriesId']     === 42
                    && $f['episodeIds']   === [1001, 1002]
                    && $f['releaseGroup'] === 'GROUP'
                    && ($f['quality']['quality']['id'] ?? null) === 7
                    && ($f['languages'][0]['name'] ?? null) === 'French';
            }))
            ->willReturn(['id' => 999]);

        $r = $client->manualImportFromQueueItems([['path' => '/dl/Show.S01', 'downloadId' => '']]);
        $this->assertTrue($r['ok']);
        $this->assertSame(999, $r['cmdId']);
        $this->assertSame(1, $r['imported']);
        $this->assertSame(0, $r['skipped']);
    }

    /**
     * downloadId mode: when a torrent hash is available (queue items always
     * carry one), Sonarr resolves files in the original grab context, so the
     * preview returns episodes pre-matched even for filenames without a
     * SxxEyy marker. Verifies we forward downloadId to getManualImportPreview
     * and to the final command payload.
     */
    public function testManualImportPrefersDownloadIdOverFolder(): void
    {
        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->expects($this->once())
            ->method('getManualImportPreview')
            ->with(null, 'abc123', false)
            ->willReturn([
                [
                    'path'        => '/dl/Show/01.Soiree.des.debutants.mkv',
                    'series'      => ['id' => 5],
                    'episodes'    => [['id' => 333]],
                    'rejections'  => [],
                    'downloadId'  => 'abc123',
                ],
            ]);
        $client->expects($this->once())
            ->method('sendCommand')
            ->with('ManualImport', $this->callback(function (array $body) {
                return ($body['files'][0]['downloadId'] ?? null) === 'abc123';
            }))
            ->willReturn(['id' => 7]);

        $r = $client->manualImportFromQueueItems([['path' => '', 'downloadId' => 'abc123']]);
        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['imported']);
    }

    /**
     * Real-world case Joshua hit: Sonarr v4 splits a season into one queue
     * item per episode, but they all share the torrent's downloadId. Without
     * dedup, calling preview 7 times for the same hash returns 7 × 7 = 49
     * duplicate candidates and the user sees "0/49 imported, 49× Invalid
     * season or episode". One preview call per unique downloadId is enough.
     */
    public function testManualImportDedupesItemsSharingDownloadId(): void
    {
        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->expects($this->once())  // ← 7 items, but only 1 preview call
            ->method('getManualImportPreview')
            ->willReturn([
                ['path' => '/dl/E01.mkv', 'series' => ['id' => 5], 'episodes' => [['id' => 101]], 'rejections' => []],
                ['path' => '/dl/E02.mkv', 'series' => ['id' => 5], 'episodes' => [['id' => 102]], 'rejections' => []],
            ]);
        $client->expects($this->once())
            ->method('sendCommand')
            ->willReturn(['id' => 1]);

        $items = array_fill(0, 7, ['path' => '/dl/Show.S01', 'downloadId' => 'shared-hash']);
        $r = $client->manualImportFromQueueItems($items);
        $this->assertTrue($r['ok']);
        $this->assertSame(2, $r['imported']);
    }

    public function testManualImportSkipsRejectedFilesAndReturnsReason(): void
    {
        $preview = [
            [
                'path'        => '/dl/Bad.mkv',
                'episodes'    => [['id' => 1]],
                'rejections'  => [['reason' => 'Existing file on disk']],
            ],
        ];

        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->method('getManualImportPreview')->willReturn($preview);
        $client->expects($this->never())->method('sendCommand');

        $r = $client->manualImportFromQueueItems([['path' => '/dl/Bad', 'downloadId' => '']]);
        $this->assertFalse($r['ok']);
        $this->assertSame(0, $r['imported']);
        $this->assertSame(1, $r['skipped']);
        $this->assertSame(['Bad.mkv: Existing file on disk'], $r['reasons']);
    }

    public function testManualImportSkipsFilesWithNoEpisodeMatch(): void
    {
        $preview = [
            [
                'path'       => '/dl/Unknown.mkv',
                'episodes'   => [],
                'rejections' => [],
            ],
        ];

        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->method('getManualImportPreview')->willReturn($preview);
        $client->expects($this->never())->method('sendCommand');

        $r = $client->manualImportFromQueueItems([['path' => '/dl/Unknown', 'downloadId' => '']]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('no episode match', $r['reasons'][0]);
    }

    public function testManualImportHandlesEmptyPreview(): void
    {
        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->method('getManualImportPreview')->willReturn([]);
        $client->expects($this->never())->method('sendCommand');

        $r = $client->manualImportFromQueueItems([['path' => '/dl/Empty', 'downloadId' => '']]);
        $this->assertFalse($r['ok']);
        $this->assertSame(1, $r['skipped']);
        $this->assertStringContainsString('no preview for Empty', $r['reasons'][0]);
    }

    public function testManualImportIgnoresEmptyItems(): void
    {
        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->expects($this->never())->method('getManualImportPreview');
        $client->expects($this->never())->method('sendCommand');

        $r = $client->manualImportFromQueueItems([
            ['path' => '',    'downloadId' => ''],
            ['path' => '   ', 'downloadId' => ''],
        ]);
        $this->assertFalse($r['ok']);
        $this->assertSame(2, $r['skipped']);
    }

    public function testManualImportReturnsNotOkWhenSendCommandFails(): void
    {
        $preview = [[
            'path'       => '/dl/Show.S01E01.mkv',
            'episodes'   => [['id' => 1]],
            'rejections' => [],
            'series'     => ['id' => 1],
        ]];

        $client = $this->clientMock(['getManualImportPreview', 'sendCommand']);
        $client->method('getManualImportPreview')->willReturn($preview);
        $client->method('sendCommand')->willReturn(null); // Sonarr rejected

        $r = $client->manualImportFromQueueItems([['path' => '/dl/Show.S01', 'downloadId' => '']]);
        $this->assertFalse($r['ok']);
        $this->assertNull($r['cmdId']);
        $this->assertSame(0, $r['imported']);
        $this->assertContains('Sonarr command rejected', $r['reasons']);
    }

    /**
     * A client whose HTTP calls are answered by $answer(url).
     *
     * @param callable(string): array{0: string|false, 1: int, 2: string, 3: bool} $answer
     * @param list<array<int, mixed>> $calls
     */
    private function wiredClient(callable $answer, array &$calls = []): SonarrClient
    {
        $instance = new ServiceInstance(ServiceInstance::TYPE_SONARR, 'sonarr-1', 'Sonarr', 'http://sonarr.test:8989', 'k');
        $instance->setEnabled(true);
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('getDefault')->willReturn($instance);
        $client = $this->getMockBuilder(SonarrClient::class)
            ->setConstructorArgs([$instances, $this->createMock(LoggerInterface::class), new ServiceHealthCache(new ArrayAdapter())])
            ->onlyMethods(['exec', 'sendCommand'])
            ->getMock();
        $client->method('exec')->willReturnCallback(function (\CurlHandle $ch, array $opts) use ($answer, &$calls): array {
            $calls[] = $opts;
            curl_close($ch);
            return $answer((string) $opts[CURLOPT_URL]);
        });
        return $client;
    }

    /** Review 2026-12-22, M41: Sonarr reads the files for a preview, and 4 s is not enough for that. */
    public function testASlowItemDoesNotCancelTheRestOfTheImport(): void
    {
        $calls = [];
        $client = $this->wiredClient(static fn (string $url): array => str_contains($url, 'downloadId=SLOW')
            ? [false, 0, 'Operation timed out', true]
            : [(string) json_encode([['path' => '/dl/b.mkv', 'series' => ['id' => 1], 'episodes' => [['id' => 2]], 'rejections' => []]]), 200, '', false], $calls);
        $client->expects($this->once())->method('sendCommand')->willReturn(['id' => 9]);

        $r = $client->manualImportFromQueueItems([['path' => '/dl/a', 'downloadId' => 'SLOW'], ['path' => '/dl/b', 'downloadId' => 'OK']]);

        $this->assertTrue($r['ok']);
        $this->assertSame(1, $r['imported']);
        $this->assertSame(1, $r['skipped']);
        $this->assertStringContainsString('no answer', $r['reasons'][0]);
        $this->assertCount(2, $calls);
        $this->assertGreaterThanOrEqual(30, $calls[0][CURLOPT_TIMEOUT]);
    }

    public function testAnUnreachableSonarrStopsTheImportAtOnce(): void
    {
        $calls = [];
        $client = $this->wiredClient(static fn (): array => [false, 0, 'Connection refused', false], $calls);
        $client->expects($this->never())->method('sendCommand');

        $r = $client->manualImportFromQueueItems([['path' => '/dl/a', 'downloadId' => 'A'], ['path' => '/dl/b', 'downloadId' => 'B']]);

        $this->assertFalse($r['ok']);
        $this->assertCount(1, $calls);
    }

    /** M41: a lookup goes through SkyHook, a second server on the internet. */
    public function testASeriesLookupGetsMoreTimeThanALocalCall(): void
    {
        $calls = [];
        $client = $this->wiredClient(static fn (): array => ['[]', 200, '', false], $calls);
        $client->lookupSeries('x');
        $client->lookupSeriesRaw('tvdb:1');

        $this->assertGreaterThanOrEqual(10, $calls[0][CURLOPT_TIMEOUT]);
        $this->assertGreaterThanOrEqual(10, $calls[1][CURLOPT_TIMEOUT]);
    }

    /** M42: 1095 of 1100 is not "complete". */
    public function testPercentIsOneHundredOnlyWhenNothingIsMissing(): void
    {
        $stats = static fn (int $files, int $count): array => ['statistics' => ['episodeFileCount' => $files, 'episodeCount' => $count]];
        $client = $this->wiredClient(static fn (): array => [(string) json_encode([
            ['id' => 1, 'title' => 'Long', 'seasons' => [['seasonNumber' => 1] + $stats(299, 300), ['seasonNumber' => 2] + $stats(3, 3)]] + $stats(1095, 1100),
            ['id' => 2, 'title' => 'Done'] + $stats(10, 10),
            ['id' => 3, 'title' => 'Half'] + $stats(5, 10),
            ['id' => 4, 'title' => 'None'] + $stats(0, 0),
        ]), 200, '', false]);

        $series = $client->getSeries();

        $this->assertEquals([99, 100, 50, 0], array_column($series, 'percent'));
        $this->assertEquals([99, 100], array_column($series[0]['seasons'], 'percent'));
    }
}
