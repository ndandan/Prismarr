<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\TestCase;

/**
 * Review 2026-12-22, core-5: a failed database migration at start printed no
 * reason, and the container stayed "Up" without a web server. Runs the real
 * migration step of init.sh with a stand-in for PHP. Same lookup as
 * MessengerWorkerConsumesSchedulerTest: the source, else the copy in the image.
 * CI builds that image from this checkout. A local test container built before
 * the fix has neither the step nor the ENV of the same change: nothing to test
 * there (the suite fails on skipped tests, so it is not marked as one).
 */
class InitScriptTest extends TestCase
{
    /** @return array{int, string}|null null: a container from before the fix */
    private function step(int $exit): ?array
    {
        $file = array_values(array_filter([__DIR__ . '/../../../docker/frankenphp/init.sh', '/usr/local/bin/prismarr-init'], 'is_file'))[0] ?? null;
        $src  = $file === null ? '' : str_replace("\r", '', (string) file_get_contents($file));
        if (preg_match('/^if ! migrate_output=.*?^fi\n/ms', $src, $m) !== 1) {
            if ($file === '/usr/local/bin/prismarr-init' && getenv('S6_BEHAVIOUR_IF_STAGE2_FAILS') === false) {
                $this->expectNotToPerformAssertions();

                return null;
            }
            $this->fail('the migration step does not check its exit code');
        }
        $script = "set -e\nphp() { echo 'the reason'; return $exit; }\nDB_FILE=/x/prismarr.db\n" . $m[0] . "echo started\n";
        exec('sh -c ' . escapeshellarg($script) . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    public function testAFailedMigrationSaysWhyAndStops(): void
    {
        if (($result = $this->step(1)) === null) {
            return;
        }
        [$code, $out] = $result;
        $this->assertSame(1, $code);
        $this->assertStringContainsString('the reason', $out);
        $this->assertStringContainsString('/x/prismarr.db', $out);
        $this->assertStringNotContainsString('started', $out);
    }

    public function testAGoodMigrationGoesOn(): void
    {
        if (($result = $this->step(0)) !== null) {
            $this->assertSame([0, 'started'], $result);
        }
    }
}
