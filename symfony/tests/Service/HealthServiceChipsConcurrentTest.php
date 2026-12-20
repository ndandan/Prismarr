<?php

namespace App\Tests\Service;

use App\Controller\HealthController;
use App\Service\Http\ConcurrentCurl;
use App\Tests\Support\LocalHttp;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Container\ContainerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\LockRegistry;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Every chips() characterization case from the parent re-run through the
 * concurrent cold sweep (results must be identical, each ping issued exactly
 * once), plus the cases that prove the sweep actually overlaps.
 */
#[AllowMockObjectsWithoutExpectations]
class HealthServiceChipsConcurrentTest extends HealthServiceChipsTest
{
    /** @var list<list<string>> keys of every run() batch */
    private array $batches = [];

    protected function setUp(): void
    {
        $batches = &$this->batches;
        $this->runner = new class ($batches) extends ConcurrentCurl {
            /** @param list<list<string>> $batches */
            public function __construct(private array &$batches) {}

            public function run(array $tasks): array
            {
                $this->batches[] = array_map('strval', array_keys($tasks));
                return parent::run($tasks);
            }
        };
    }

    /** A ping that holds a real ~$ms transfer open, then reports up. */
    private static function slowPing(int $ms): \Closure
    {
        return static function () use ($ms): bool {
            ConcurrentCurl::exec(LocalHttp::blackholeHandle($ms));
            return true;
        };
    }

    public function testColdSweepOverlapsThePings(): void
    {
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k',
            'sabnzbd_url' => 'http://s', 'sabnzbd_api_key' => 'k', 'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];
        $svc = $this->make($settings, [
            'radarr:r1' => self::slowPing(400),
            'radarr:r2' => self::slowPing(400),
            'sonarr:s1' => self::slowPing(400),
            'prowlarr'  => self::slowPing(400),
            'tmdb'      => self::slowPing(400),
            'sabnzbd'   => self::slowPing(400),
            'bazarr'    => self::slowPing(400),
        ], ['radarr' => ['r1', 'r2'], 'sonarr' => ['s1']]);

        $t     = hrtime(true);
        $chips = $svc->chips();
        $ms    = (hrtime(true) - $t) / 1e6;

        self::assertCount(7, $chips);
        // One-at-a-time this is ~2800 ms; overlapped it is ~one ping. The
        // bound sits halfway, so a busy CI runner has room either way.
        self::assertLessThan(1600, $ms, "cold sweep of 7 x 400 ms pings took {$ms} ms");
        foreach ($chips as $chip) {
            // Latency is still each service's OWN round-trip, not the batch total.
            self::assertSame('up', $chip['status'], $chip['name']);
            self::assertGreaterThanOrEqual(350, $chip['latencyMs'], $chip['name']);
            self::assertLessThan(750, $chip['latencyMs'], $chip['name']);
        }
    }

    public function testOnlyPoolMissesAreProbedAndInOneBatch(): void
    {
        $pool     = new ArrayAdapter();
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k',
            'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];

        // An earlier request already cached Prowlarr.
        $this->make($settings, ['prowlarr' => true], pool: $pool)->statusFor('prowlarr');
        $this->batches = [];

        $svc = $this->make($settings, ['radarr:r1' => true, 'sonarr:s1' => false, 'tmdb' => true, 'bazarr' => true],
            ['radarr' => ['r1'], 'sonarr' => ['s1']], pool: $pool);

        self::assertSame(
            ['radarr|Radarr R1|up', 'sonarr|Sonarr S1|down', 'tmdb|TMDb|up', 'prowlarr|Prowlarr|up', 'bazarr|Bazarr|up'],
            self::summary($svc->chips()),
        );
        // Unconfigured services ride along (they resolve to null without a
        // ping); the cached one does not.
        self::assertCount(1, $this->batches);
        self::assertContains('radarr:r1', $this->batches[0]);
        self::assertContains('sonarr:s1', $this->batches[0]);
        self::assertContains('tmdb', $this->batches[0]);
        self::assertContains('bazarr', $this->batches[0]);
        self::assertNotContains('prowlarr', $this->batches[0]);
    }

    public function testTopbarEndpointSweepsOnceForChipsAndLegacyMaps(): void
    {
        // /api/health/services builds the legacy services/instances maps AND
        // the chip list. The cold sweep must cover both in one batch; the
        // legacy pass is then served from the memo (each ping still once).
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $health   = $this->make($settings, ['radarr:r1' => true, 'radarr:r2' => false, 'prowlarr' => true, 'tmdb' => false],
            ['radarr' => ['r1', 'r2']]);

        $controller = new HealthController();
        $checker    = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(fn (string $id) => $id === 'security.authorization_checker' ? $checker : null);
        $controller->setContainer($container);

        self::assertNotNull($this->provider);
        $payload = json_decode((string) $controller->servicesHealth($health, $this->provider)->getContent(), true);

        self::assertCount(1, $this->batches);
        self::assertContains('radarr:r1', $this->batches[0]);
        self::assertContains('prowlarr', $this->batches[0]);
        self::assertTrue($payload['services']['prowlarr']);
        self::assertFalse($payload['services']['tmdb']);
        self::assertNull($payload['services']['jellyseerr']);
        self::assertFalse($payload['services']['radarr']); // AND of r1 (up) and r2 (down)
        self::assertSame([true, false], array_column($payload['instances']['radarr'], 'state'));
        self::assertSame(2, $payload['ok']);
        self::assertSame(4, $payload['total']);
    }

    public function testSweepWorksThroughTheProductionFilesystemPool(): void
    {
        // cache.app is a FilesystemAdapter whose get() runs callbacks under
        // LockRegistry — the sweep lock, the read-only probes and the writes
        // all nest inside it. Prove the round-trip on the real adapter.
        $dir  = sys_get_temp_dir() . '/prismarr-health-pool-' . bin2hex(random_bytes(4));
        $pool = self::lockingFilesystemPool($dir);
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        try {
            $first = $this->make($settings, ['radarr:r1' => true, 'prowlarr' => false, 'tmdb' => true], ['radarr' => ['r1']], pool: $pool)->chips();
            self::assertCount(1, $this->batches);
            self::assertSame(['radarr|Radarr R1|up', 'tmdb|TMDb|up', 'prowlarr|Prowlarr|down'], self::summary($first));

            // Next request: everything pooled → no pings (mocks forbid them), no batch.
            $this->batches = [];
            $second = $this->make($settings, [], ['radarr' => ['r1']], pool: $pool)->chips();
            self::assertSame(self::summary($first), self::summary($second));
            self::assertSame($first[0]['latencyMs'], $second[0]['latencyMs']);
            self::assertSame([], $this->batches);
        } finally {
            $pool->clear();
            @rmdir($dir);
        }
    }

    /**
     * cache.app as FrankenPHP runs it. Since Symfony 8.1 a pool only wraps
     * get() callbacks in LockRegistry outside the cli/phpdbg/embed SAPIs, so
     * under PHPUnit (cli) a plain pool never locks. FrankenPHP reports its own
     * SAPI ("frankenphp", classic and worker mode), so production does lock:
     * install the same wrapper explicitly to model it.
     */
    private static function lockingFilesystemPool(string $dir): FilesystemAdapter
    {
        $pool = new FilesystemAdapter('', 0, $dir);
        $pool->setCallbackWrapper(LockRegistry::compute(...));

        return $pool;
    }

    public function testASecondRequestWaitsForAnInFlightSweepInsteadOfReprobing(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('needs pcntl/posix to run two "requests" at once');
        }
        $dir      = sys_get_temp_dir() . '/prismarr-health-pool-' . bin2hex(random_bytes(4));
        $ready    = $dir . '.sweeping';
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child = request A: cold sweep with slow pings. Fresh lock-file
            // handles — inherited ones would share the parent's flock state.
            try {
                LockRegistry::setFiles(LockRegistry::setFiles([]));
                // A probe runs only inside the sweep, i.e. while A holds the
                // sweep lock: its first call tells the parent A is mid-sweep.
                $slow = static function () use ($ready): bool {
                    touch($ready);
                    return self::slowPing(600)();
                };
                $this->make($settings, ['radarr:r1' => $slow, 'prowlarr' => $slow, 'tmdb' => $slow], ['radarr' => ['r1']], pool: self::lockingFilesystemPool($dir))->chips();
            } finally {
                posix_kill(getmypid(), SIGKILL); // the child must never return into PHPUnit
            }
        }

        try {
            // Request B arrives while A is mid-sweep (however slow the runner is to get A there).
            $deadline = hrtime(true) + 10_000_000_000;
            while (!file_exists($ready) && hrtime(true) < $deadline) {
                usleep(5_000);
            }
            self::assertFileExists($ready, 'request A never started its sweep');
            $t     = hrtime(true);
            $chips = $this->make($settings, [], ['radarr' => ['r1']], pool: self::lockingFilesystemPool($dir))->chips();
            $ms    = (hrtime(true) - $t) / 1e6;

            // B pinged nothing (mocks forbid it), ran no batch, waited for A
            // and served A's verdicts.
            self::assertSame(['radarr|Radarr R1|up', 'tmdb|TMDb|up', 'prowlarr|Prowlarr|up'], self::summary($chips));
            self::assertSame([], $this->batches);
            self::assertGreaterThan(200, $ms, "B returned after {$ms} ms — it did not wait for A's sweep");
        } finally {
            pcntl_waitpid($pid, $status);
            (new FilesystemAdapter('', 0, $dir))->clear();
            @rmdir($dir);
            @unlink($ready);
        }
    }

    public function testWarmCacheMakesNoBatch(): void
    {
        $pool     = new ArrayAdapter();
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $this->make($settings, ['prowlarr' => true, 'tmdb' => true], pool: $pool)->chips();
        $this->batches = [];

        $this->make($settings, [], pool: $pool)->chips();

        self::assertSame([], $this->batches);
    }

    public function testAPoolWriteFailureKeepsTheSweptResults(): void
    {
        // Every status key is read twice by the sweep (the read-only pass,
        // then again under the lock) and written once. Fail every write: the
        // probes already ran, so their results must be kept for this request
        // instead of being thrown away and re-pinged (the mocks allow one
        // ping each).
        $pool = new class extends ArrayAdapter {
            /** @var array<string, int> */
            private array $calls = [];

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                if (str_contains($key, 'health.status.') && !str_ends_with($key, 'sweep_lock')
                    && ($this->calls[$key] = ($this->calls[$key] ?? 0) + 1) === 3) {
                    throw new \RuntimeException('cache backend full');
                }
                return parent::get($key, $callback, $beta, $metadata);
            }
        };
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        $chips = $this->make($settings, ['radarr:r1' => true, 'prowlarr' => false, 'tmdb' => true], ['radarr' => ['r1']], pool: $pool)->chips();

        self::assertSame(['radarr|Radarr R1|up', 'tmdb|TMDb|up', 'prowlarr|Prowlarr|down'], self::summary($chips));
        self::assertCount(1, $this->batches);
    }

    /**
     * Review fix: work a probe does synchronously before its transfer (the
     * SSRF guard's DNS lookup in Bazarr/Tautulli) blocks the whole multi
     * loop. Those probes now start FIRST, so the stall happens before any
     * other service's clock starts — healthy services are not charged for it.
     */
    public function testASynchronousStallInOneProbeIsNotChargedToTheOthers(): void
    {
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k',
            'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];
        $svc = $this->make($settings, [
            'radarr:r1' => self::slowPing(300),
            'sonarr:s1' => self::slowPing(300),
            'prowlarr'  => self::slowPing(300),
            'tmdb'      => self::slowPing(300),
            'bazarr'    => static function (): bool {
                usleep(900_000); // a blocking DNS lookup before the transfer
                ConcurrentCurl::exec(LocalHttp::blackholeHandle(100));
                return true;
            },
        ], ['radarr' => ['r1'], 'sonarr' => ['s1']]);

        foreach ($svc->chips() as $chip) {
            if ($chip['name'] === 'Bazarr') {
                continue;
            }
            self::assertSame('up', $chip['status'], $chip['name'] . ' must not be marked slow by another probe\'s stall');
            self::assertLessThan(750, $chip['latencyMs'], $chip['name']);
        }
    }

    /**
     * Review fix #2/#17: a synchronous stall in a probe that sorts AFTER
     * healthy ones in the catalog (Emby, after Radarr/Sonarr/Prowlarr) must
     * neither time out their transfers — they used to be kicked into the
     * multi loop before the stall, failing with CURLE_OPERATION_TIMEDOUT and
     * reading as "down" — nor count in their latency.
     */
    public function testAStallInALaterProbeNeitherTimesOutNorSlowsEarlierOnes(): void
    {
        $base = LocalHttp::serverUrl();
        if ($base === null) {
            self::markTestSkipped('PHP built-in server unavailable here');
        }
        // A real transfer whose total timeout (400 ms) is far below the stall.
        $ping = static function () use ($base): bool {
            $ch = LocalHttp::serverHandle($base, 20);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 400);

            return ConcurrentCurl::exec($ch) !== false;
        };
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k',
            'emby_url' => 'http://e', 'emby_api_key' => 'k'];
        $svc = $this->make($settings, [
            'radarr:r1' => $ping,
            'sonarr:s1' => $ping,
            'prowlarr'  => $ping,
            'emby'      => static function () use ($ping): bool {
                usleep(900_000); // a blocking DNS lookup before the transfer
                return $ping();
            },
        ], ['radarr' => ['r1'], 'sonarr' => ['s1']]);

        $chips = $svc->chips();
        self::assertCount(4, $chips);
        foreach ($chips as $chip) {
            if ($chip['name'] === 'Emby') {
                continue;
            }
            self::assertSame('up', $chip['status'], $chip['name'] . ' must not be timed out or slowed by Emby\'s stall');
            self::assertLessThan(750, $chip['latencyMs'], $chip['name']);
        }
    }

    /**
     * Review fix #17: ordering only protects probes started AFTER a stall.
     * Tautulli (sync-setup group, earlier in the catalog) used to be kicked
     * into the multi loop before Bazarr's blocking lookup ran, and timed out
     * → "down". Its transfer must now survive; only its latency (measured
     * from its own start) may include the sibling's stall.
     */
    public function testAStallInTheSetupGroupDoesNotTimeOutAnEarlierMemberOfIt(): void
    {
        $base = LocalHttp::serverUrl();
        if ($base === null) {
            self::markTestSkipped('PHP built-in server unavailable here');
        }
        $ping = static function () use ($base): bool {
            $ch = LocalHttp::serverHandle($base, 20);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 400);

            return ConcurrentCurl::exec($ch) !== false;
        };
        $settings = ['tautulli_url' => 'http://t', 'tautulli_api_key' => 'k',
            'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];
        $svc = $this->make($settings, [
            'tautulli' => $ping,
            'bazarr'   => static function () use ($ping): bool {
                usleep(900_000); // a blocking DNS lookup before the transfer
                return $ping();
            },
        ]);

        $byName = array_column($svc->chips(), 'status', 'name');
        self::assertCount(2, $byName);
        self::assertNotSame('down', $byName['Tautulli'], 'Tautulli\'s transfer must not time out during Bazarr\'s stall');
        self::assertNotSame('down', $byName['Bazarr']);
    }

    /** Review fix: a fully cached chips() call must not queue behind the sweep lock. */
    public function testAWarmChipsCallNeverTouchesTheSweepLock(): void
    {
        $keys = [];
        $pool = new class ($keys) extends ArrayAdapter {
            /** @param list<string> $keys */
            public function __construct(private array &$keys) { parent::__construct(); }

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                $this->keys[] = $key;

                return parent::get($key, $callback, $beta, $metadata);
            }
        };
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $pings    = ['radarr:r1' => true, 'sonarr:s1' => true, 'prowlarr' => true, 'tmdb' => true];
        $this->make($settings, $pings, ['radarr' => ['r1'], 'sonarr' => ['s1']], pool: $pool)->chips(); // cold: sweeps
        $keys = [];

        $this->make($settings, [], ['radarr' => ['r1'], 'sonarr' => ['s1']], pool: $pool)->chips(); // warm: no ping may run

        self::assertSame([], array_values(array_filter($keys, static fn (string $k): bool => str_contains($k, 'sweep_lock'))));
    }
}
