<?php

namespace App\Tests\Controller;

use App\Entity\Setting;
use App\Service\ConfigService;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\RadarrClient;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Review 2026-12-22, M11 + M13: two selects on the settings page did not
 * contain the current value, so the browser submitted their first option:
 * Prowlarr and Seerr switched to English, Prismarr's clock to Africa/Abidjan.
 */
#[AllowMockObjectsWithoutExpectations]
class AdminSettingsLanguageTimezoneTest extends AbstractWebTestCase
{
    private string $systemTz = 'UTC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->systemTz = date_default_timezone_get();
        $this->client->disableReboot();
        foreach (['prowlarr_url' => 'http://prowlarr.invalid:9696', 'prowlarr_api_key' => 'k', 'jellyseerr_url' => 'http://seerr.invalid:5055', 'jellyseerr_api_key' => 'k'] as $k => $v) {
            $this->em()->persist(new Setting($k, $v));
        }
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->systemTz);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>|null $prowlarr GET config/ui, null = no answer
     * @param array<string, mixed>|null $seerr    GET settings/main, null = no answer
     */
    private function arrange(?array $prowlarr, ?array $seerr, bool $accepts = true): void
    {
        $this->prowlarrSaves = $this->seerrSaves = [];
        $this->prowlarr = $prowlarr;
        $this->seerr = $seerr;
        if ($this->arranged) {
            return;
        }
        $this->arranged = true;

        $p = $this->createMock(ProwlarrClient::class);
        $p->method('getUiConfig')->willReturnCallback(fn (): ?array => $this->prowlarr);
        $p->method('updateUiConfig')->willReturnCallback(function (array $d) use ($accepts): ?array {
            $this->prowlarrSaves[] = $d;
            return $accepts ? $d : null;
        });
        static::getContainer()->set(ProwlarrClient::class, $p);

        $s = $this->createMock(JellyseerrClient::class);
        $s->method('getMainSettings')->willReturnCallback(fn (): ?array => $this->seerr);
        $s->method('getUserSettingsMain')->willReturnCallback(fn (): ?array => $this->seerr === null ? null : ['username' => 'admin', 'locale' => $this->ownerLocale ?? $this->seerr['locale']]);
        $s->method('updateMainSettings')->willReturnCallback(function (array $d) use ($accepts): ?array {
            $this->seerrSaves[] = $d;
            return $accepts ? $d : null;
        });
        $s->method('updateUserSettings')->willReturnCallback(function (int $id, array $d) use ($accepts): ?array {
            $this->seerrSaves[] = $d;
            return $accepts ? $d : null;
        });
        static::getContainer()->set(JellyseerrClient::class, $s);

        // Radarr answers, but its UI settings don't load.
        $r = $this->createMock(RadarrClient::class);
        $r->method('withInstance')->willReturnSelf();
        $r->method('getUiConfig')->willReturn(null);
        $r->method('getLanguages')->willReturn([['id' => 1, 'name' => 'English']]);
        $r->expects($this->never())->method('updateUiConfig');
        static::getContainer()->set(RadarrClient::class, $r);
    }

    private bool $arranged = false;

    private ?string $ownerLocale = null;

    /** @var array<string, mixed>|null */
    private ?array $prowlarr = null;

    /** @var array<string, mixed>|null */
    private ?array $seerr = null;

    /** @var list<array<string, mixed>> */
    private array $prowlarrSaves = [];

    /** @var list<array<string, mixed>> */
    private array $seerrSaves = [];

    /** Open Settings and submit the Languages form as it is. */
    private function saveLanguagesUntouched(): void
    {
        $form = $this->client->request('GET', '/admin/settings')->filter('form[action$="/languages/save"]')->form();
        $this->client->submit($form);
        $this->assertResponseRedirects();
    }

    public function testSavingLanguagesKeepsAnUnlistedLanguage(): void
    {
        $this->arrange(['id' => 1, 'uiLanguage' => 'nl', 'theme' => 'dark'], ['locale' => 'xx-YY']);
        $this->saveLanguagesUntouched();

        $this->assertSame([], $this->prowlarrSaves);
        $this->assertSame([], $this->seerrSaves);
    }

    public function testAServiceWhoseSettingsDidNotLoadIsLeftAlone(): void
    {
        $this->arrange(null, null);
        $crawler = $this->client->request('GET', '/admin/settings');

        $this->assertCount(0, $crawler->filter('select[name="prowlarr_ui"], select[name="jellyseerr_ui"], select[name^="radarr_ui"]'));
        $this->client->submit($crawler->filter('form[action$="/languages/save"]')->form());
        $this->assertSame([], $this->prowlarrSaves);
        $this->assertSame([], $this->seerrSaves);
    }

    /** The page was open while the service went down: never post a config made of one field. */
    public function testNothingIsWrittenWhenTheCurrentSettingsCannotBeRead(): void
    {
        $this->arrange(['id' => 1, 'uiLanguage' => 'en'], ['locale' => 'en']);
        $form = $this->client->request('GET', '/admin/settings')->filter('form[action$="/languages/save"]')->form();
        $form['prowlarr_ui'] = 'fr';
        $form['jellyseerr_ui'] = 'fr';
        $this->arrange(null, null);
        $this->client->submit($form);

        $this->assertSame([], $this->prowlarrSaves);
        $this->assertSame([], $this->seerrSaves);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-warning', 'Prowlarr, Seerr');
    }

    /** The page shows Seerr's own language only: the owner's different one is not touched. */
    public function testTheSeerrOwnersOwnLanguageIsKept(): void
    {
        $this->ownerLocale = 'fr';
        $this->arrange(['id' => 1, 'uiLanguage' => 'en'], ['locale' => 'en']);
        $this->saveLanguagesUntouched();

        $this->assertSame([], $this->seerrSaves);
    }

    public function testARefusedSaveIsNotReportedAsSaved(): void
    {
        $this->arrange(['id' => 1, 'uiLanguage' => 'en'], ['locale' => 'en'], accepts: false);
        $form = $this->client->request('GET', '/admin/settings')->filter('form[action$="/languages/save"]')->form();
        $form['prowlarr_ui'] = 'fr';
        $form['jellyseerr_ui'] = 'pt-BR';
        $this->client->submit($form);

        $this->assertSame('fr', $this->prowlarrSaves[0]['uiLanguage']);
        $this->assertSame(['locale' => 'pt-BR'], $this->seerrSaves[0]);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-warning', 'Prowlarr, Seerr');
    }

    /** @return iterable<string, array{string}> */
    public static function aliases(): iterable
    {
        yield 'US/Eastern'    => ['US/Eastern'];
        yield 'Asia/Calcutta' => ['Asia/Calcutta'];
        yield 'Etc/UTC'       => ['Etc/UTC'];
    }

    #[DataProvider('aliases')]
    public function testSavingSettingsKeepsASystemTimeZoneAlias(string $tz): void
    {
        $this->arrange(['uiLanguage' => 'en'], ['locale' => 'en']);
        date_default_timezone_set($tz);
        $form = $this->client->request('GET', '/admin/settings')->filter('select[name="display_timezone"]')->closest('form')?->form();
        $this->assertNotNull($form);
        $this->assertSame($tz, $form['display_timezone']->getValue());
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $config = static::getContainer()->get(ConfigService::class);
        $config->invalidate();
        $this->assertSame($tz, $config->get('display_timezone'));
    }
}
