<?php

namespace App\Tests\Twig;

use App\Tests\AbstractWebTestCase;

/**
 * VPN and home IPs are masked until the user asks for them: every template
 * prints them through the secret() macro of _ip.html.twig, never directly.
 */
class HiddenIpGuardTest extends AbstractWebTestCase
{
    private const TEMPLATE_ROOT = __DIR__ . '/../../templates/';

    /** Pages not moved to the macro yet. */
    private const PENDING = ['deluge/index.html.twig', 'qbittorrent/index.html.twig', 'usenet/index.html.twig'];

    public function testNoAddressIsPrintedOutsideTheMacro(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::TEMPLATE_ROOT, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::TEMPLATE_ROOT)));
            if (!str_ends_with($relative, '.twig') || in_array($relative, self::PENDING, true)) {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            preg_match_all('/\{\{(?:(?!\}\}).)*?(?:public_ip|wan_ip|wan\.ip)\b(?:(?!\}\}).)*\}\}/s', $src, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$print, $offset]) {
                if (!str_contains($print, '.secret(')) {
                    $offenders[] = sprintf('%s:%d %s', $relative, substr_count($src, "\n", 0, $offset) + 1, $print);
                }
            }
        }

        self::assertSame([], $offenders, 'Print VPN and home IPs with secret() from _ip.html.twig.');
    }

    private function secret(string $args): string
    {
        return static::getContainer()->get('twig')
            ->createTemplate("{% import '_ip.html.twig' as ip %}{{ ip.secret(" . $args . ') }}')->render();
    }

    public function testTheMacroMasksTheAddress(): void
    {
        $html = $this->secret("'203.0.113.7', 'x-ip'");

        self::assertStringContainsString('<span class="ip-real" id="x-ip">203.0.113.7</span>', $html);
        self::assertStringContainsString('ip-mask" aria-hidden="true">•••.•••.•••.•••<', $html);
        self::assertStringContainsString('<button type="button" class="ip-toggle" data-ip-toggle>', $html);
        self::assertStringContainsString('Show IP addresses', $html);
        self::assertStringContainsString('Hide IP addresses', $html);
        self::assertStringNotContainsString('is-empty', $html);
        self::assertSame(1, substr_count($html, '203.0.113.7'));
    }

    public function testNoAddressShowsADash(): void
    {
        foreach (["null, 'x-ip'", "'', 'x-ip'"] as $args) {
            $html = $this->secret($args);
            self::assertStringContainsString('ip-secret is-empty', $html);
            self::assertStringContainsString('<span class="ip-real" id="x-ip">—</span>', $html);
        }
    }

    public function testTheMacroEscapes(): void
    {
        self::assertStringContainsString('&lt;b&gt;', $this->secret("'<b>'"));
    }

    public function testTheDashboardNetworkTileMasksTheHomeAddress(): void
    {
        $html = static::getContainer()->get('twig')->render('dashboard/_network.html.twig', [
            'net' => ['wan' => ['status' => 'ok', 'ip' => '203.0.113.50', 'uptimeSeconds' => null, 'latencyMs' => null, 'downBps' => null, 'upBps' => null],
                      'clients' => null, 'devices' => [], 'gateway' => null],
            'chart' => null,
        ]);

        self::assertStringContainsString('<span class="ip-real">203.0.113.50</span>', $html);
        self::assertSame(1, substr_count($html, '203.0.113.50'));
    }
}
