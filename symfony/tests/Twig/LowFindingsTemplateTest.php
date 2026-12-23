<?php

namespace App\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Review 2026-12-22, batch 6: what the templates print. */
class LowFindingsTemplateTest extends KernelTestCase
{
    private const ROOT = __DIR__ . '/../../templates/';

    /**
     * Twig variables that are the app's own words, not data from a service.
     * Anything else printed into a script goes through JSON_HEX_TAG: a release
     * named "<!--<script>" otherwise swallows the rest of the page (sec-3).
     */
    private const OWN = ['modal_id', 'schema_url', 'save_url_add', 'save_url_edit', 'modal_title_add', 'modal_title_edit', '_slug'];

    public function testServiceDataInScriptsCannotOpenATag(): void
    {
        $bad = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS)) as $f) {
            preg_match_all('/\{\{\s*([A-Za-z_][\w.]*)\s*\|\s*json_encode\s*\|\s*raw\s*\}\}/', (string) file_get_contents($f->getPathname()), $m);
            foreach (array_diff($m[1], self::OWN) as $var) {
                if ($var !== 'stats.years') { // years and numbers, from Prismarr
                    $bad[] = $f->getFilename() . ': ' . $var;
                }
            }
        }
        $this->assertSame([], $bad);
    }

    /** @return iterable<string, array{string, string}> */
    public static function fixed(): iterable
    {
        yield 'sec-4 network'          => ['sonarr/library_import.html.twig', "esc(s.network || '')"];
        yield 'sec-4 studio'           => ['radarr/suggestions.html.twig', 'window.escHtml(m.studio)'];
        yield 'sec-4 genre'            => ['radarr/suggestions.html.twig', 'window.escHtml(g)'];
        yield 'fe1-12 mini picker'     => ['calendrier/index.html.twig', "curDay = d.getDate();\n                selDate = ds;"];
        yield 'fe1-11 confirm'         => ['media/films.html.twig', "getElementById('btn-delete-radarr-only').addEventListener('click', function () {\n    if (!confirm("];
        yield 'fe2-11 theme toggle'    => ['base.html.twig', "if (window._prismarrThemeBound) return;\n        window._prismarrThemeBound = true;\n        document.addEventListener('click'"];
        yield 'fe2-10 recently viewed' => ['decouverte/index.html.twig', 'lib_slug: d.lib_slug'];
        yield 'ops-6 UniFi TLS'        => ['admin/settings.html.twig', "'unifi_site', 'unifi_skip_tls_verify']"];
        yield 'ops-6 Unraid TLS'       => ['admin/settings.html.twig', "'unraid_api_key', 'unraid_skip_tls_verify']"];
        yield 'ops-6 box'              => ['admin/settings.html.twig', "formData.append(key, input.checked ? '1' : '0')"];
        yield 'arr-11 exclusion year'  => ['radarr/exclusions.html.twig', 'ex.movieYear'];
        yield 'req-11 Discord'         => ['jellyseerr/user_detail.html.twig', '{% if settings.discordId is defined %}'];
    }

    #[DataProvider('fixed')]
    public function testTheFixIsThere(string $template, string $needle): void
    {
        $this->assertStringContainsString($needle, str_replace("\r", '', (string) file_get_contents(self::ROOT . $template)));
    }

    public function testNoFrenchLiteralsInGlobalScripts(): void
    {
        foreach (['base.html.twig' => ['Erreur sur', "'Voir'"], 'decouverte/explorer.html.twig' => ["'Charger plus'"]] as $file => $words) {
            foreach ($words as $word) {
                $this->assertStringNotContainsString($word, (string) file_get_contents(self::ROOT . $file));
            }
        }
        // "New seasons only" is not a value Sonarr has.
        $this->assertStringNotContainsString("{v:'new'", (string) file_get_contents(self::ROOT . 'media/series.html.twig'));
    }

    /** @param array<string, mixed> $server */
    private function server(array $server): string
    {
        self::bootKernel();
        self::getContainer()->get('translator')->setLocale('en');

        return self::getContainer()->get('twig')->render('dashboard/_server.html.twig', ['server' => $server + [
            'system' => null, 'array' => null, 'parity' => null, 'ups' => null, 'docker' => null, 'network' => null, 'info' => null, 'reachable' => true,
        ]]);
    }

    public function testAFailedDiskAndAFailedParityCheckAreShown(): void
    {
        $disk = static fn(string $name, ?string $status): array => ['name' => $name, 'temp' => 30, 'status' => $status, 'size' => 10.0, 'free' => 5.0, 'used' => 5.0];
        $html = $this->server([
            'array'  => ['state' => 'STARTED', 'capacity' => ['free' => 1.0, 'used' => 1.0, 'total' => 2.0], 'disks' => [$disk('disk1', 'DISK_OK'), $disk('disk2', 'DISK_DSBL'), $disk('disk3', 'DISK_NP')], 'parities' => [], 'caches' => []],
            'parity' => ['running' => false, 'progress' => null, 'elapsed' => null, 'etaSeconds' => null, 'errors' => null, 'last' => ['dateEpoch' => null, 'duration' => null, 'errors' => null, 'status' => 'CANCELLED']],
        ]);
        $this->assertSame(1, substr_count($html, 'Needs attention'));
        $this->assertStringContainsString('title="DISK_DSBL"', $html);
        $this->assertStringContainsString('Cancelled', $html);
        $this->assertDoesNotMatchRegularExpression('/\b0 errors/i', $html, 'unknown is not zero');
    }

    public function testAPoolOnlyServerShowsItsPools(): void
    {
        $pool = ['name' => 'tank', 'temp' => null, 'status' => 'DISK_OK', 'size' => 10.0, 'free' => 5.0, 'used' => 5.0];
        $html = $this->server(['array' => ['state' => 'STARTED', 'capacity' => ['free' => null, 'used' => null, 'total' => null], 'disks' => [], 'parities' => [], 'caches' => [$pool]]]);
        $this->assertStringContainsString('tank', $html);
        $this->assertStringNotContainsString('Needs attention', $html);
    }
}
