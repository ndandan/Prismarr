<?php

namespace App\Tests\Controller;

use App\Entity\Setting;
use App\Service\HealthService;
use App\Service\Media\JellyseerrClient;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Review 2026-12-22, M10: what the Seerr settings pages show when a value is
 * not in their lists, when TMDb's lists are empty, and when Seerr's own
 * settings could not be loaded. The save itself: tests/js/seerr-settings-save.
 */
#[AllowMockObjectsWithoutExpectations]
class SeerrSettingsPagesTest extends AbstractWebTestCase
{
    /**
     * @param array<string, mixed>|null       $settings
     * @param list<array<string, string>>     $languages
     */
    private function arrange(?array $settings, array $languages = []): void
    {
        $this->em()->persist(new Setting('jellyseerr_url', 'http://seerr.invalid:5055'));
        $this->em()->persist(new Setting('jellyseerr_api_key', 'k'));
        $this->em()->flush();

        $s = $this->createMock(JellyseerrClient::class);
        $s->method('getMainSettings')->willReturn($settings);
        $s->method('getUserSettingsMain')->willReturn($settings);
        $s->method('getUser')->willReturn(['id' => 5, 'displayName' => 'Bob', 'email' => 'bob@example.test', 'permissions' => 32, 'userType' => 2]);
        $s->method('getLanguages')->willReturn($languages);
        $s->method('getRegions')->willReturn([]);
        $s->expects($this->never())->method('updateMainSettings');
        $s->method('ping')->willReturn(true);
        static::getContainer()->set(JellyseerrClient::class, $s);
        // The route guard sends every other page of a service that is down to its index.
        $health = $this->createMock(HealthService::class);
        $health->method('isHealthy')->willReturn(true);
        $health->method('isConfigured')->willReturn(true);
        static::getContainer()->set(HealthService::class, $health);
    }

    private const STORED = ['locale' => 'pt-BR', 'discoverRegion' => 'BR', 'streamingRegion' => 'PT', 'originalLanguage' => 'pt|en', 'applicationTitle' => '</script><b>x'];

    /** @return iterable<string, array{string, string}> */
    public static function pages(): iterable
    {
        yield 'general' => ['/jellyseerr/parametres', 'select[data-key="%s"]'];
        yield 'user'    => ['/jellyseerr/utilisateurs/5', 'select#js-set-%s'];
    }

    #[DataProvider('pages')]
    public function testStoredValuesStaySelectedWithoutTheirLists(string $url, string $select): void
    {
        $this->arrange(self::STORED, [['iso_639_1' => 'en', 'english_name' => 'English']]);
        $crawler = $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        $names = str_contains($select, 'data-key') ? ['locale', 'discoverRegion', 'streamingRegion'] : ['lang', 'discover', 'streaming'];
        foreach (array_combine($names, ['pt-BR', 'BR', 'PT']) as $name => $value) {
            $this->assertSame($value, $crawler->filter(sprintf($select, $name) . ' option[selected]')->attr('value'), $name);
        }
        $this->assertSame(['pt', 'en'], $crawler->filter('.js-lang-cb[checked]')->each(static fn($n) => $n->attr('value')));
        $this->assertStringNotContainsString('</script><b>', (string) $this->client->getResponse()->getContent());
    }

    /** Seerr stores "server" or "all" for a user: words, not languages. */
    public function testServerDefaultIsShownByName(): void
    {
        $this->arrange(['originalLanguage' => 'server'], [['iso_639_1' => 'en', 'english_name' => 'English']]);
        $crawler = $this->client->request('GET', '/jellyseerr/utilisateurs/5');
        $this->assertStringContainsString('Server setting', $crawler->filter('#js-lang-display')->text());
        $this->assertStringContainsString('Server setting', $crawler->filter('.js-lang-option')->first()->text());
    }

    /**
     * Review 2026-12-22, M46: Seerr 3 renamed these settings. It merges
     * whatever it is sent, so the old names were saved and never read.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function blockedNames(): iterable
    {
        yield 'Seerr 3'      => [['hideBlocklisted' => true, 'blocklistedTags' => '12', 'blocklistedTagsLimit' => 80], 'block'];
        yield 'Seerr 3, with left-overs of our own old saves' => [['hideBlocklisted' => true, 'blocklistedTags' => '12', 'blocklistedTagsLimit' => 80, 'blacklistedTags' => 'old', 'hideBlacklisted' => false], 'block'];
        yield 'Jellyseerr 2' => [['hideBlacklisted' => true, 'blacklistedTags' => '12', 'blacklistedTagsLimit' => 80], 'black'];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('blockedNames')]
    public function testBlockedTagsUseTheNamesTheServerHas(array $settings, string $word): void
    {
        $this->arrange($settings);
        $crawler = $this->client->request('GET', '/jellyseerr/parametres');

        $this->assertSame('12', $crawler->filter(sprintf('[data-key="%slistedTags"]', $word))->attr('value'));
        $this->assertSame('80', $crawler->filter(sprintf('[data-key="%slistedTagsLimit"]', $word))->attr('value'));
        $this->assertCount(1, $crawler->filter(sprintf('[data-key="hide%slisted"][checked]', ucfirst($word))));
        $other = $word === 'block' ? 'black' : 'block';
        $this->assertCount(0, $crawler->filter(sprintf('[data-key*="%slisted"], [data-key*="%slisted"]', $other, ucfirst($other))));
    }

    /** Seerr refuses an empty body. */
    public function testAnEmptySaveIsNotSent(): void
    {
        $this->arrange(['locale' => 'en']);
        $this->client->request('POST', '/jellyseerr/parametres/save', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], '{}');
        $this->assertSame('{"ok":true}', $this->client->getResponse()->getContent());
    }

    public function testAGeneralPageThatDidNotLoadCannotBeSaved(): void
    {
        $this->arrange(null);
        $crawler = $this->client->request('GET', '/jellyseerr/parametres');
        $this->assertCount(1, $crawler->filter('#js-save-main[disabled]'));
        $this->assertSelectorExists('.page-body .alert-danger');
    }

    public function testAUsersPageThatDidNotLoadCannotBeSaved(): void
    {
        $this->arrange(null);
        $crawler = $this->client->request('GET', '/jellyseerr/parametres/utilisateurs');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#js-save-users[disabled]'));
    }

    public function testAUserWhoseSettingsDidNotLoadHasNothingToSaveFrom(): void
    {
        $this->arrange(null);
        $this->client->request('GET', '/jellyseerr/utilisateurs/5');
        $this->assertStringContainsString('var storedSettings = null;', (string) $this->client->getResponse()->getContent());
    }
}
