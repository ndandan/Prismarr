<?php

namespace App\Tests\Translation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ItalianTranslationTest extends TestCase
{
    /**
     * Fork: upstream keys whose English the fork rewrote, so upstream's Italian
     * translates the wrong text. Their Italian lives in translations/fork/,
     * which the translator loads last (sync 2026-12-09).
     */
    private const FORK_OVERRIDES = [
        'admin.display.transmission_refresh.help',
        'admin.updates.description',
        'admin.updates.no_remote_info',
        'admin.updates.roadmap',
        'admin.updates.up_to_date',
        'admin.updates.upgrade_hint_html',
        'bazarr.stat.providers',
        'dashboard.quicklook.seasons',
        'media.api.warning_format',
    ];

    /** @return array<string, string> */
    private function catalog(string $locale): array
    {
        $path = dirname(__DIR__, 2) . '/translations/messages+intl-icu.' . $locale . '.yaml';
        $flat = $this->flatten(Yaml::parseFile($path));

        // Fork: fork-only keys live in translations/fork/ (see sync 2026-12-09).
        return $locale === 'it' ? $this->forkCatalog('it') + $flat : $flat;
    }

    /** @return array<string, string> */
    private function forkCatalog(string $locale): array
    {
        return $this->flatten(Yaml::parseFile(dirname(__DIR__, 2) . '/translations/fork/messages+intl-icu.' . $locale . '.yaml'));
    }

    /** @return array<string, string> */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $flat += $this->flatten($value, $path);
            } else {
                $flat[$path] = (string) $value;
            }
        }

        return $flat;
    }

    public function testItalianCatalogMatchesEnglishKeysAndPreservesArguments(): void
    {
        $english = $this->catalog('en');
        $italian = $this->catalog('it');
        // Fork: sorted, since the fork file can't follow EN order.
        $englishKeys = array_keys($english);
        $italianKeys = array_keys($italian);
        sort($englishKeys);
        sort($italianKeys);
        $this->assertSame($englishKeys, $italianKeys);

        foreach ($english as $key => $message) {
            // ICU argument names and JS replacement tokens must stay unchanged.
            $pattern = '/\{([a-zA-Z_][\w]*)(?=\s*[,}])|__[A-Z_]+__|%[\w]+%/';
            preg_match_all($pattern, $message, $sourceTokens);
            preg_match_all($pattern, $italian[$key], $translatedTokens);
            sort($sourceTokens[0]);
            sort($translatedTokens[0]);
            $this->assertSame($sourceTokens[0], $translatedTokens[0], $key);

            preg_match_all('/<\/?[a-zA-Z][^>]*>/', $message, $sourceTags);
            preg_match_all('/<\/?[a-zA-Z][^>]*>/', $italian[$key], $translatedTags);
            $this->assertSame($sourceTags[0], $translatedTags[0], $key);
        }
    }

    // Fork: the fork file overrides upstream's Italian only for the listed
    // keys. Once upstream translates a fork-only key, drop it from
    // translations/fork/ so upstream's wording is the one shown.
    public function testForkItalianFileOnlyOverridesTheListedKeys(): void
    {
        $upstream = $this->flatten(Yaml::parseFile(dirname(__DIR__, 2) . '/translations/messages+intl-icu.it.yaml'));
        $overlap  = array_keys(array_intersect_key($this->forkCatalog('it'), $upstream));
        sort($overlap);
        $this->assertSame(self::FORK_OVERRIDES, $overlap);
    }

    public function testAllItalianMessagesCompileWithIcu(): void
    {
        foreach ($this->catalog('it') as $key => $message) {
            $this->assertNotFalse(\MessageFormatter::create('it', $message), $key);
        }
    }

    public function testItalianPluralMessagesRender(): void
    {
        $catalog = $this->catalog('it');
        $formatter = new \MessageFormatter('it', $catalog['topbar.health.summary_partial']);

        $this->assertSame('1 servizio non disponibile', $formatter->format(['count' => 1]));
        $this->assertSame('2 servizi non disponibili', $formatter->format(['count' => 2]));
    }

    public function testNewServiceAndSubtitlePluralMessagesRender(): void
    {
        $catalog = $this->catalog('it');
        foreach ([
            'admin.services.instances_count' => ['1 istanza', '2 istanze'],
            'bazarr.badge.missing_count' => ['1 sottotitolo mancante', '2 sottotitoli mancanti'],
            'bazarr.badge.missing_episodes' => ['1 episodio con sottotitoli mancanti', '2 episodi con sottotitoli mancanti'],
        ] as $key => [$singular, $plural]) {
            $formatter = new \MessageFormatter('it', $catalog[$key]);
            $this->assertSame($singular, $formatter->format(['count' => 1]));
            $this->assertSame($plural, $formatter->format(['count' => 2]));
        }
    }
}
