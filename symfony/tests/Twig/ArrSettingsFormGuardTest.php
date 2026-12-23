<?php

namespace App\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Review 2026-12-22, M4 + M7: Radarr / Sonarr settings pages.
 */
class ArrSettingsFormGuardTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../templates/';

    private function current(mixed $value): string
    {
        $twig = new Environment(new FilesystemLoader(self::ROOT));

        return trim($twig->createTemplate(
            "{% import 'radarr/_select_macros.html.twig' as sel %}{{ sel.current(value, ['none', 'forms']) }}",
        )->render(['value' => $value]));
    }

    public function testAnUnknownStoredValueGetsItsOwnSelectedOption(): void
    {
        $this->assertSame('<option value="oidc" selected>oidc</option>', $this->current('oidc'));
        $this->assertStringNotContainsString('<b>', $this->current('<b>'));
    }

    public function testKnownAndMissingValuesAddNothing(): void
    {
        $this->assertSame('', $this->current('forms'));
        $this->assertSame('', $this->current(null));
        $this->assertSame('', $this->current(''));
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        foreach (['radarr', 'sonarr'] as $app) {
            foreach (['settings', 'media_management'] as $page) {
                yield "$app/$page" => ["$app/$page.html.twig"];
            }
        }
    }

    /** The list given to the macro must be exactly the options that follow it. */
    #[DataProvider('pages')]
    public function testTheKnownValuesMatchTheOptionsOfEachSelect(string $tpl): void
    {
        $src = (string) file_get_contents(self::ROOT . $tpl);
        $this->assertGreaterThan(0, preg_match_all('/sel\.current\([^\[]+\[([^\]]*)\]\) \}\}(.*?)<\/select>/s', $src, $m, PREG_SET_ORDER));
        foreach ($m as [, $known, $options]) {
            preg_match_all("/'([^']*)'/", $known, $k);
            preg_match_all('/<option value="([^"]*)"/', $options, $o);
            $this->assertSame($o[1], $k[1], $tpl);
        }
    }

    /**
     * M4: a listener on document outlives a Turbo visit, and the Custom
     * filters page has delete buttons with the same class: one click there
     * also deleted the custom format with the same id.
     */
    public function testCustomFormatDeleteIsNotBoundOnTheDocument(): void
    {
        foreach (['radarr', 'sonarr'] as $app) {
            $src = (string) file_get_contents(self::ROOT . "$app/custom_formats.html.twig");
            $this->assertStringNotContainsString("document.addEventListener('click'", $src, $app);
            $this->assertStringContainsString("document.querySelectorAll('.btn-cf-delete')", $src, $app);
        }
    }
}
