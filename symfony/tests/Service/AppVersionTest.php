<?php

namespace App\Tests\Service;

use App\Service\AppVersion;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class AppVersionTest extends TestCase
{
    public function testCurrentReturnsConstant(): void
    {
        $svc = new AppVersion($this->emptyCache(), new NullLogger());
        $this->assertSame(AppVersion::VERSION, $svc->current());
    }

    public function testRuntimeVersionFromEnvOverridesConstant(): void
    {
        $svc = new AppVersion($this->emptyCache(), new NullLogger(), '1.1.0-beta.3');
        $this->assertSame('1.1.0-beta.3', $svc->current());
    }

    public function testRuntimeVersionFallsBackOnEmptyOrDevPlaceholder(): void
    {
        $this->assertSame(AppVersion::VERSION, (new AppVersion($this->emptyCache(), new NullLogger(), ''))->current());
        $this->assertSame(AppVersion::VERSION, (new AppVersion($this->emptyCache(), new NullLogger(), 'dev'))->current());
    }

    public function testReleasesReadsFromCacheWhenHit(): void
    {
        $cached = [
            ['tag' => '1.2.3', 'name' => 'v1.2.3', 'body' => 'changes', 'published_at' => '2026-04-26T10:00:00Z', 'html_url' => 'https://example/1.2.3'],
        ];

        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn($cached);

        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);

        $svc = new AppVersion($pool, new NullLogger());
        $this->assertSame($cached, $svc->releases());
    }

    public function testLatestReturnsFirstTagFromCache(): void
    {
        $cached = [
            ['tag' => '9.9.9', 'name' => 'v9.9.9', 'body' => '', 'published_at' => '', 'html_url' => ''],
            ['tag' => '0.0.1', 'name' => 'v0.0.1', 'body' => '', 'published_at' => '', 'html_url' => ''],
        ];
        $svc = $this->withCachedReleases($cached);
        $this->assertSame('9.9.9', $svc->latest());
    }

    public function testUpstreamReleasesNoLongerDriveIsUpdateAvailable(): void
    {
        $releases = [['tag' => '99.0.0', 'name' => 'v99', 'body' => '', 'body_html' => '', 'published_at' => '', 'html_url' => '']];
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn($releases);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $v = new AppVersion($pool, new NullLogger(), '1.2.3'); // no SHA → behind unknown
        self::assertFalse($v->isUpdateAvailable());
    }

    public function testRenderBodyEmptyReturnsEmpty(): void
    {
        $this->assertSame('', AppVersion::renderBody(''));
    }

    public function testRenderBodyEscapesHtml(): void
    {
        $html = AppVersion::renderBody('<script>alert(1)</script>');
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testRenderBodyHandlesBoldItalicCode(): void
    {
        $html = AppVersion::renderBody('plain **bold** *italic* `code` end');
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<em>italic</em>', $html);
        $this->assertStringContainsString('<code', $html);
        $this->assertStringContainsString('>code</code>', $html);
    }

    public function testRenderBodyHandlesHeadingsAndLists(): void
    {
        $html = AppVersion::renderBody("## Added\n- one item\n- two\n\n### Changed\n- three");
        $this->assertStringContainsString('<h5', $html);
        $this->assertStringContainsString('Added</h5>', $html);
        $this->assertStringContainsString('<h6', $html);
        $this->assertStringContainsString('Changed</h6>', $html);
        $this->assertStringContainsString('<ul', $html);
        $this->assertStringContainsString('<li>one item</li>', $html);
        $this->assertStringContainsString('<li>three</li>', $html);
    }

    // The fork CHANGELOG groups its own entries under "### Fork-only …" with
    // "#### Added"-style categories; a #### line must be a heading, not text.
    public function testRenderBodyRendersFourthLevelHeadings(): void
    {
        $html = AppVersion::renderBody("### Fork-only (already on `:latest`)\n#### Added\n- one");
        $this->assertStringContainsString('Fork-only (already on <code', $html);
        $this->assertMatchesRegularExpression('#<h6[^>]*>Added</h6>#', $html);
        $this->assertStringNotContainsString('####', $html);
    }

    public function testRenderBodyAllowsHttpsLinksOnly(): void
    {
        $html = AppVersion::renderBody('See [docs](https://example.org/page) here');
        $this->assertStringContainsString('<a href="https://example.org/page" target="_blank" rel="noopener">docs</a>', $html);

        // javascript: must never produce an <a> tag — it falls through as escaped text.
        $jsAttempt = AppVersion::renderBody('Click [me](javascript:alert(1)) please');
        $this->assertStringNotContainsString('<a ', $jsAttempt);
        $this->assertStringNotContainsString('href=', $jsAttempt);
    }

    public function testResetClearsInProcessCache(): void
    {
        $svc = $this->withCachedReleases([
            ['tag' => '1.0.0', 'name' => '', 'body' => '', 'published_at' => '', 'html_url' => ''],
        ]);
        $this->assertSame('1.0.0', $svc->latest());
        $svc->reset();
        // Should not throw — pool still returns the same cached payload.
        $this->assertSame('1.0.0', $svc->latest());
    }

    public function testParseComparePayloadReadsAheadBy(): void
    {
        // `commits` still arrives on the real payload but the parser no
        // longer extracts it — the history feed reads it from a separate
        // endpoint now, so only `behind` survives.
        $payload = [
            'ahead_by' => 3,
            'commits'  => [
                ['sha' => str_repeat('a', 40), 'html_url' => 'https://x/a', 'commit' => ['message' => "first subject\n\nbody", 'committer' => ['date' => '2026-08-01T10:00:00Z']]],
            ],
        ];
        $parsed = AppVersion::parseComparePayload($payload);
        self::assertSame(['behind' => 3], $parsed);
    }

    public function testParseComparePayloadRejectsGarbage(): void
    {
        self::assertNull(AppVersion::parseComparePayload(null));
        self::assertNull(AppVersion::parseComparePayload('nope'));
        self::assertNull(AppVersion::parseComparePayload(['commits' => []])); // no ahead_by
    }

    public function testParseCommitListHappyPath(): void
    {
        $data = [
            ['sha' => str_repeat('a', 40), 'html_url' => 'https://x/a', 'commit' => ['message' => "first subject\n\nbody", 'committer' => ['date' => '2026-08-01T10:00:00Z']]],
            ['sha' => str_repeat('b', 40), 'html_url' => 'https://x/b', 'commit' => ['message' => 'second subject', 'committer' => ['date' => '2026-08-01T11:00:00Z']]],
        ];
        $parsed = AppVersion::parseCommitList($data);
        self::assertCount(2, $parsed);
        // No reversal: the list-commits API already returns newest-first, so
        // index 0 stays the API's first element.
        self::assertSame('aaaaaaa', $parsed[0]['sha7']);
        self::assertSame('first subject', $parsed[0]['subject']);
        self::assertSame('2026-08-01T10:00:00Z', $parsed[0]['date']);
        self::assertSame('https://x/a', $parsed[0]['html_url']);
        self::assertSame('bbbbbbb', $parsed[1]['sha7']);
        self::assertSame('second subject', $parsed[1]['subject']);
        self::assertSame('https://x/b', $parsed[1]['html_url']);
    }

    public function testParseCommitListCapsAtThirtyCommits(): void
    {
        $commits = [];
        for ($i = 0; $i < 40; $i++) {
            $commits[] = ['sha' => sprintf('%040d', $i), 'html_url' => 'https://x/' . $i, 'commit' => ['message' => 'c' . $i, 'committer' => ['date' => '']]];
        }
        $parsed = AppVersion::parseCommitList($commits);
        self::assertCount(30, $parsed);
        // No reversal: the first element of the (newest-first) input stays first.
        self::assertSame('c0', $parsed[0]['subject']);
        self::assertSame('c29', $parsed[29]['subject']);
    }

    public function testParseCommitListRejectsGarbage(): void
    {
        self::assertSame([], AppVersion::parseCommitList(null));
        self::assertSame([], AppVersion::parseCommitList('nope'));
        // Non-array entries mixed into an otherwise-valid array are skipped,
        // not fatal.
        $parsed = AppVersion::parseCommitList([
            null,
            'nope',
            ['sha' => str_repeat('c', 40), 'html_url' => 'https://x/c', 'commit' => ['message' => 'ok', 'committer' => ['date' => '']]],
        ]);
        self::assertCount(1, $parsed);
        self::assertSame('ccccccc', $parsed[0]['sha7']);
    }

    public function testRecentMainHistoryReadsFromCacheWhenHit(): void
    {
        $cached = [['sha7' => 'abc1234', 'subject' => 's', 'date' => '2026-08-01T10:00:00Z', 'html_url' => 'https://x']];
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn($cached);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::never())->method('save');
        $v = new AppVersion($pool, new NullLogger());
        self::assertSame($cached, $v->recentMainHistory());
    }

    public function testRecentMainHistoryCachedFailureMarkerReturnsEmptyWithoutRefetching(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn([]);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::never())->method('save');
        $v = new AppVersion($pool, new NullLogger());
        self::assertSame([], $v->recentMainHistory());
    }

    public function testSliceChangelogKeepsUnreleasedPlusTwoSections(): void
    {
        $md = "# Changelog\n\nintro\n\n## [Unreleased]\n\n- a\n\n## [1.1.0]\n\n- b\n\n## [1.0.0]\n\n- c\n\n## [0.9.0]\n\n- d\n";
        $sliced = AppVersion::sliceChangelog($md);
        self::assertStringContainsString('[Unreleased]', $sliced);
        self::assertStringContainsString('[1.0.0]', $sliced);
        self::assertStringNotContainsString('[0.9.0]', $sliced);
        self::assertStringNotContainsString('# Changelog', $sliced); // prelude dropped
    }

    public function testSliceChangelogWithFewerSectionsKeepsWhatExists(): void
    {
        $md = "## [Unreleased]\n\n- a\n\n## [1.0.0]\n\n- b\n";
        self::assertSame($md, AppVersion::sliceChangelog($md));
    }

    public function testSliceChangelogWithoutSectionsReturnsInputUnchanged(): void
    {
        self::assertSame("just text\n", AppVersion::sliceChangelog("just text\n"));
    }

    public function testCommitsBehindIsNullWithoutBuiltSha(): void
    {
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->expects(self::never())->method('getItem'); // no SHA → no fetch, no cache
        $v = new AppVersion($pool, new NullLogger(), '1.2.3', '');
        self::assertNull($v->commitsBehind());
        self::assertFalse($v->isUpdateAvailable());
        self::assertNull($v->builtSha());
        self::assertNull($v->builtShaShort());
    }

    public function testCommitsBehindReadsFromCacheWhenHit(): void
    {
        $cached = ['behind' => 5];
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn($cached);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $v = new AppVersion($pool, new NullLogger(), '1.2.3', str_repeat('a', 40));
        self::assertSame(5, $v->commitsBehind());
        self::assertTrue($v->isUpdateAvailable());
        self::assertSame('aaaaaaa', $v->builtShaShort());
    }

    public function testZeroBehindMeansUpToDate(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn(['behind' => 0]);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $v = new AppVersion($pool, new NullLogger(), '1.2.3', str_repeat('a', 40));
        self::assertSame(0, $v->commitsBehind());
        self::assertFalse($v->isUpdateAvailable());
    }

    public function testUpstreamExposesFirstReleaseOrNull(): void
    {
        $releases = [['tag' => '1.1.1', 'name' => 'v1.1.1', 'body' => '', 'body_html' => '', 'published_at' => '2026-06-10T00:00:00Z', 'html_url' => 'https://gh/rel']];
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn($releases);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $v = new AppVersion($pool, new NullLogger(), '1.2.3');
        self::assertSame(['tag' => '1.1.1', 'published_at' => '2026-06-10T00:00:00Z', 'html_url' => 'https://gh/rel'], $v->upstream());
    }

    public function testCachedCompareFailureMarkerIsRespectedWithoutResaving(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn(['behind' => null]);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::never())->method('save');
        $v = new AppVersion($pool, new NullLogger(), '1.2.3', str_repeat('a', 40));
        self::assertNull($v->commitsBehind());
        self::assertFalse($v->isUpdateAvailable());
    }

    public function testChangelogCachedFailureMarkerReturnsNullWithoutRefetching(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn('');
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::never())->method('save');
        $v = new AppVersion($pool, new NullLogger(), '1.2.3');
        self::assertNull($v->changelogHtml());
    }

    /**
     * Drive the shared read-through (private cachedOrLoad) on a MISS and
     * report [stored value, stored TTL, returned value]. The write path
     * needs the network when driven through the public methods, so this is
     * the only place the success-vs-failure TTL split is pinned.
     *
     * @param callable(): array{0: mixed, 1: bool} $load
     * @return array{0: mixed, 1: int|null, 2: mixed}
     */
    private function loadOnMiss(callable $load): array
    {
        $stored = null;
        $ttl    = null;
        $item   = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->method('set')->willReturnCallback(function ($v) use (&$stored, $item) {
            $stored = $v;

            return $item;
        });
        $item->method('expiresAfter')->willReturnCallback(function ($t) use (&$ttl, $item) {
            $ttl = $t;

            return $item;
        });
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::once())->method('save')->with($item);

        $v = new AppVersion($pool, new NullLogger(), '1.2.3');
        $m = new \ReflectionMethod(AppVersion::class, 'cachedOrLoad');
        $returned = $m->invoke($v, 'k', static fn (mixed $c): bool => is_array($c), $load);

        return [$stored, $ttl, $returned];
    }

    public function testCachedOrLoadStoresASuccessForTheFullTtl(): void
    {
        [$stored, $ttl, $returned] = $this->loadOnMiss(static fn () => [['ok'], false]);

        self::assertSame(['ok'], $stored);
        self::assertSame(['ok'], $returned);
        self::assertSame(3600, $ttl);
    }

    public function testCachedOrLoadStoresAFailureMarkerBriefly(): void
    {
        [$stored, $ttl, $returned] = $this->loadOnMiss(static fn () => [[], true]);

        self::assertSame([], $stored);
        self::assertSame([], $returned);
        self::assertSame(120, $ttl);
    }

    public function testCachedOrLoadRefetchesWhenTheCachedShapeIsRejected(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn('not-an-array');
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::once())->method('save');

        $v = new AppVersion($pool, new NullLogger(), '1.2.3');
        $m = new \ReflectionMethod(AppVersion::class, 'cachedOrLoad');

        self::assertSame(['fresh'], $m->invoke($v, 'k', static fn (mixed $c): bool => is_array($c), static fn () => [['fresh'], false]));
    }

    /**
     * @param list<array{tag:string,name:string,body:string,published_at:string,html_url:string}> $cached
     */
    private function withCachedReleases(array $cached, string $runtimeVersion = ''): AppVersion
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn($cached);

        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);

        return new AppVersion($pool, new NullLogger(), $runtimeVersion);
    }

    private function emptyCache(): CacheItemPoolInterface
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);

        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);

        return $pool;
    }
}
