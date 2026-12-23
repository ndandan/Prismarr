<?php

namespace App\Tests\Controller;

use App\Controller\BazarrController;
use App\Service\ConfigService;
use App\Service\Media\BazarrClient;
use App\Service\Media\BazarrPosterResolver;
use App\Service\Media\BazarrSubtitleIndex;
use App\Service\ServiceInstanceProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

/**
 * Review 2026-12-22, M25: a Bazarr with a job queue answers a manual download
 * at once (204, no job id) and works on it later. The page follows the job
 * instead of announcing a subtitle that may never arrive.
 */
#[AllowMockObjectsWithoutExpectations]
class BazarrDownloadJobTest extends TestCase
{
    /** @param list<list<array<string, mixed>>|null> $jobs one answer per getJobs() call */
    private function controller(array $jobs, ?BazarrSubtitleIndex $index = null, int $error = 404): BazarrController
    {
        $client = $this->createMock(BazarrClient::class);
        $client->method('downloadMovie')->willReturn(true);
        $client->method('downloadEpisode')->willReturn(true);
        $client->method('getJobs')->willReturnCallback(static function () use (&$jobs): ?array { return array_shift($jobs); });
        $client->method('getLastError')->willReturn(['code' => $error, 'method' => 'GET', 'path' => '/system/jobs', 'message' => 'x']);
        $c = new BazarrController($client, $this->createMock(ConfigService::class), new NullLogger(), $index ?? $this->createMock(BazarrSubtitleIndex::class), $this->createMock(ServiceInstanceProvider::class), $this->createMock(BazarrPosterResolver::class));
        $c->setContainer(new Container());

        return $c;
    }

    /** @return array<string, mixed> */
    private function download(BazarrController $c): array
    {
        return json_decode((string) $c->apiDownloadMovie(Request::create('/', 'POST', ['radarrid' => '42']))->getContent(), true);
    }

    public function testAQueuedDownloadReturnsItsJob(): void
    {
        $index = $this->createMock(BazarrSubtitleIndex::class);
        $index->expects($this->never())->method('refreshItem');
        $old = ['job_id' => 7, 'job_name' => 'Manually downloading Subtitles for Alien', 'status' => 'running'];
        $c = $this->controller([[$old], [$old, ['job_id' => 8, 'job_name' => 'Syncing', 'status' => 'pending'], ['job_id' => 9, 'job_name' => 'Manually downloading Subtitles', 'status' => 'pending']]], $index);

        $this->assertSame(['ok' => true, 'queued' => true, 'job' => 9], $this->download($c));
    }

    public function testWithoutAFoundJobItOnlySaysQueued(): void
    {
        $this->assertSame(['ok' => true, 'queued' => true, 'job' => null], $this->download($this->controller([[], []])));
        $this->assertSame(['ok' => true, 'queued' => true, 'job' => null], $this->download($this->controller([null], error: 0)));
    }

    public function testABazarrWithoutAQueueDownloadsAtOnce(): void
    {
        $index = $this->createMock(BazarrSubtitleIndex::class);
        $index->expects($this->once())->method('refreshItem')->with('movie', 42);
        $this->assertSame(['ok' => true, 'queued' => false, 'job' => null], $this->download($this->controller([null], $index)));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function states(): iterable
    {
        yield 'waiting'  => ['pending', 'pending', false];
        yield 'running'  => ['running', 'running', false];
        yield 'done'     => ['completed', 'completed', true];
        yield 'failed'   => ['failed', 'failed', false];
        yield 'canceled' => ['canceled', 'failed', false];
    }

    #[DataProvider('states')]
    public function testTheJobReportsHowItEnded(string $status, string $expected, bool $refreshes): void
    {
        $index = $this->createMock(BazarrSubtitleIndex::class);
        $index->expects($refreshes ? $this->once() : $this->never())->method('refreshItem')->with('series', 12);
        $c = $this->controller([[['job_id' => 9, 'job_name' => 'Failed: throttled', 'status' => $status]]], $index);
        $data = json_decode((string) $c->apiDownloadJob(9, Request::create('/', 'GET', ['type' => 'episode', 'id' => '12']))->getContent(), true);

        $this->assertSame($expected, $data['status']);
        $this->assertSame($status === 'failed' || $status === 'canceled' ? 'Failed: throttled' : null, $data['message']);
    }

    public function testAJobNameThatIsNotAReasonIsNotShownAsOne(): void
    {
        $c = $this->controller([[['job_id' => 9, 'job_name' => 'Manually downloading Subtitles for X', 'status' => 'failed']]]);
        $this->assertNull(json_decode((string) $c->apiDownloadJob(9, Request::create('/'))->getContent(), true)['message']);
    }

    /** Bazarr 1.5.3 lists jobs but downloads at once: nothing to follow, so the badge is refreshed now. */
    public function testAQueueWithoutOurJobStillRefreshesTheBadge(): void
    {
        $index = $this->createMock(BazarrSubtitleIndex::class);
        $index->expects($this->once())->method('refreshItem')->with('movie', 42);
        $this->download($this->controller([[], []], $index));
    }

    public function testAnUnknownJobSaysSo(): void
    {
        foreach ([[], null] as $jobs) {
            $data = json_decode((string) $this->controller([$jobs])->apiDownloadJob(9, Request::create('/'))->getContent(), true);
            $this->assertSame('unknown', $data['status']);
        }
    }
}
