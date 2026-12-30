<?php

namespace App\Tests\Controller;

use App\Repository\SettingRepository;
use App\Service\ConfigService;
use App\Tests\AbstractWebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Settings → Display: which download clients should be behind a VPN, and the
 * online lookup of the home IP. They sit with the display preferences, but
 * they are not looks: a reset of those must not touch them.
 */
final class AdminSettingsVpnOptionsTest extends AbstractWebTestCase
{
    private const LOOKUP = 'vpn_home_ip_lookup';

    /** @param array<string, ?string> $values */
    private function store(array $values): void
    {
        static::getContainer()->get(SettingRepository::class)->setMany($values);
        static::getContainer()->get(ConfigService::class)->invalidate();
    }

    private function stored(string $name): ?string
    {
        $this->em()->clear();
        return static::getContainer()->get(SettingRepository::class)->get($name);
    }

    private function settingsPage(): Crawler
    {
        $crawler = $this->client->request('GET', '/admin/settings');
        self::assertResponseIsSuccessful();
        return $crawler;
    }

    private function form(): Form
    {
        return $this->settingsPage()->filter('form[action$="/admin/settings"]')->form();
    }

    private function save(Form $form): void
    {
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/settings');
    }

    public function testNothingIsOfferedWithoutADownloadClient(): void
    {
        $page = $this->settingsPage();

        self::assertCount(0, $page->filter('[name^="vpn_client_"]'));
        self::assertCount(0, $page->filter('[name="' . self::LOOKUP . '"]'));
    }

    public function testOnlyClientsThatAreSetUpAreOffered(): void
    {
        $this->store(['deluge_url' => 'http://deluge.test:8112']);
        $page = $this->settingsPage();

        self::assertCount(1, $page->filter('select[name="vpn_client_deluge"]'));
        self::assertSame(['auto', 'yes', 'no'], $page->filter('select[name="vpn_client_deluge"] option')->extract(['value']));
        self::assertCount(0, $page->filter('[name="vpn_client_qbittorrent"]'));
        self::assertCount(0, $page->filter('[name="vpn_client_sabnzbd"]'));
        self::assertCount(1, $page->filter('input[type="checkbox"][name="' . self::LOOKUP . '"]'));
        self::assertNull($page->filter('input[type="checkbox"][name="' . self::LOOKUP . '"]')->attr('checked'), 'off by default');
        self::assertStringContainsString('api.ipify.org', $page->filter('.display-grid')->text(), 'says who is asked');
    }

    /** It asks an outside service: always possible to turn off. */
    public function testALookupThatIsOnIsAlwaysOffered(): void
    {
        $this->store([self::LOOKUP => '1']);

        self::assertCount(1, $this->settingsPage()->filter('input[type="checkbox"][name="' . self::LOOKUP . '"][checked]'));
    }

    public function testAChoiceIsSavedAndShownAgain(): void
    {
        $this->store(['qbittorrent_url' => 'http://qbt.test:8080']);
        $form = $this->form();
        $form['vpn_client_qbittorrent'] = 'yes';
        $this->save($form);

        self::assertSame('yes', $this->stored('vpn_client_qbittorrent'));
        self::assertSame('yes', $this->form()['vpn_client_qbittorrent']->getValue());
    }

    public function testAnInvalidChoiceFallsBackToAutomatic(): void
    {
        $this->store(['deluge_url' => 'http://deluge.test:8112', 'vpn_client_deluge' => 'yes']);
        $values = $this->form()->getPhpValues();
        $values['vpn_client_deluge'] = 'maybe';
        $this->client->request('POST', '/admin/settings', $values);

        self::assertNull($this->stored('vpn_client_deluge'));
        self::assertSame('auto', $this->form()['vpn_client_deluge']->getValue());
    }

    /** Deluge's fields emptied for a while: its choice must still be there afterwards. */
    public function testAChoiceThatIsNotOnThePageIsKept(): void
    {
        $this->store(['vpn_client_deluge' => 'no', self::LOOKUP => '1']);
        $this->save($this->form());

        self::assertSame('no', $this->stored('vpn_client_deluge'));
        self::assertSame('1', $this->stored(self::LOOKUP), 'an absent switch is not a switch turned off');
    }

    public function testTheLookupIsSwitchedOnAndOff(): void
    {
        $this->store(['sabnzbd_url' => 'http://sab.test:8080']);

        foreach ([true, false] as $on) {
            $form  = $this->form();
            $field = $form[self::LOOKUP];
            self::assertInstanceOf(ChoiceFormField::class, $field);
            $on ? $field->tick() : $field->untick();
            $this->save($form);
            self::assertSame($on ? '1' : '0', $this->stored(self::LOOKUP));
        }
    }

    public function testResettingTheDisplayKeepsThem(): void
    {
        $chosen = ['vpn_client_qbittorrent' => 'yes', 'vpn_client_deluge' => 'no', 'vpn_client_sabnzbd' => 'yes', self::LOOKUP => '1'];
        $this->store($chosen + ['display_ui_density' => 'compact']);

        $this->client->submit($this->settingsPage()->filter('form[action$="/reset-display"]')->form());
        self::assertResponseRedirects('/admin/settings');

        self::assertNull($this->stored('display_ui_density'));
        foreach ($chosen as $key => $value) {
            self::assertSame($value, $this->stored($key), $key);
        }
    }

    public function testABackupCarriesThem(): void
    {
        $chosen = ['vpn_client_qbittorrent' => 'yes', 'vpn_client_deluge' => 'no', 'vpn_client_sabnzbd' => 'yes', self::LOOKUP => '1'];
        $this->store($chosen);
        $this->client->request('GET', '/admin/settings/export');
        $export = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->store(array_fill_keys(array_keys($chosen), null));
        $this->import($export);
        foreach ($chosen as $key => $value) {
            self::assertSame($value, $this->stored($key), $key);
        }

        $export['settings']['vpn_client_deluge'] = 'maybe';
        $this->import($export);
        self::assertNull($this->stored('vpn_client_deluge'));
    }

    /** @param array<string, mixed> $export */
    private function import(array $export): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'prismarr-vpn-');
        file_put_contents($file, json_encode($export, JSON_THROW_ON_ERROR));
        $token = $this->settingsPage()->filter('form[action$="/import"] input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/admin/settings/import', ['_csrf_token' => $token], ['config' => new UploadedFile($file, 'export.json', 'application/json', test: true)]);
        self::assertResponseRedirects('/admin/settings');
    }
}
