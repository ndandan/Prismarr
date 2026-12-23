<?php

namespace App\Tests\Controller;

use App\Entity\ServiceInstance;
use App\Entity\Setting;
use App\Service\ConfigService;
use App\Service\HealthService;
use App\Service\Media\RadarrClient;
use App\Service\Media\SonarrClient;
use App\Service\ServiceInstanceProvider;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Review 2026-12-22, batch 4: M16, M26, M27, M29, M49. */
#[AllowMockObjectsWithoutExpectations]
class FalseSuccessTest extends AbstractWebTestCase
{
    private function guardSaysUp(): void
    {
        $health = $this->createMock(HealthService::class);
        $health->method('isHealthy')->willReturn(true);
        $health->method('isConfigured')->willReturn(true);
        static::getContainer()->set(HealthService::class, $health);
    }

    /** @return iterable<string, array{class-string<RadarrClient|SonarrClient>, string}> */
    public static function apps(): iterable
    {
        yield 'radarr' => [RadarrClient::class, '/medias/radarr-1/radarr'];
        yield 'sonarr' => [SonarrClient::class, '/medias/sonarr-1/sonarr'];
    }

    /** @param class-string<RadarrClient|SonarrClient> $class */
    #[DataProvider('apps')]
    public function testARestoredBackupRestartsTheApp(string $class, string $base): void
    {
        $this->guardSaysUp();
        $this->client->disableReboot();
        $restarts = [true, false];
        $c = $this->createMock($class);
        $c->method('restoreBackup')->willReturn(true);
        $c->expects($this->exactly(2))->method('restart')->willReturnCallback(static function () use (&$restarts): bool { return (bool) array_shift($restarts); });
        static::getContainer()->set($class, $c);

        foreach ([true, false] as $restarting) {
            $this->client->request('POST', $base . '/sauvegardes/3/restaurer', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
            $this->assertSame(['ok' => true, 'restarting' => $restarting], json_decode((string) $this->client->getResponse()->getContent(), true));
        }
    }

    /** @param class-string<RadarrClient|SonarrClient> $class */
    #[DataProvider('apps')]
    public function testAFailedRestoreDoesNotRestart(string $class, string $base): void
    {
        $this->guardSaysUp();
        $c = $this->createMock($class);
        $c->method('restoreBackup')->willReturn(false);
        $c->expects($this->never())->method('restart');
        static::getContainer()->set($class, $c);
        $this->client->request('POST', $base . '/sauvegardes/3/restaurer', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        $this->assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['ok']);
    }

    /** Radarr and Sonarr ignore an API key sent with their settings. @param class-string<RadarrClient|SonarrClient> $class */
    #[DataProvider('apps')]
    public function testTheApiKeyIsNotOfferedForRegeneration(string $class, string $base): void
    {
        $this->guardSaysUp();
        $c = $this->createMock($class);
        $c->method('getHostConfig')->willReturn(['id' => 1, 'apiKey' => 'abc']);
        static::getContainer()->set($class, $c);
        $this->client->request('GET', $base . '/parametres');
        $this->assertInputValueSame('apiKey', 'abc');
        $this->assertSelectorNotExists('#btn-regen-api');
        $this->assertStringNotContainsString('Math.random', (string) $this->client->getResponse()->getContent());
        $this->assertSelectorExists('[data-api-key-help]');
    }

    /** @param class-string<RadarrClient|SonarrClient> $class */
    #[DataProvider('apps')]
    public function testAnImportListFormAsksForWhatTheAppRequires(string $class, string $base): void
    {
        $this->guardSaysUp();
        $c = $this->createMock($class);
        $c->method('getImportLists')->willReturn([]);
        $c->method('getQualityProfiles')->willReturn([['id' => 4, 'name' => 'HD & more']]);
        $c->method('getRootFolders')->willReturn([['id' => 1, 'path' => '/data/media']]);
        static::getContainer()->set($class, $c);
        $this->client->request('GET', $base . '/listes-import');
        $this->assertSelectorTextSame('#modal-il-quality option[value="4"]', 'HD & more');
        $this->assertSelectorExists('#modal-il-root option[value="/data/media"]');
        $this->assertSelectorExists('#modal-il-auto');
    }

    /** Turbo ignores a 200 answer to a form: the message never showed. */
    public function testAWrongPasswordIsReported(): void
    {
        $this->client->request('GET', '/profil');
        $form = $this->client->getCrawler()->filter('input[name="current_password"]')->closest('form')?->form();
        $this->assertNotNull($form);
        $form['current_password'] = 'not-it';
        $form['new_password'] = 'long-enough-1';
        $form['confirm_password'] = 'long-enough-1';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.alert-danger', 'password');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function origins(): iterable
    {
        yield 'other port'         => ['https://bob:pw@h.lan:9696', 'https://h.lan:1234', 'https://h.lan:1234'];
        yield 'https to http'      => ['https://bob:pw@h.lan', 'http://h.lan', 'http://h.lan'];
        yield 'other host'         => ['https://bob:pw@h.lan', 'https://evil.lan', 'https://evil.lan'];
        yield 'default port'       => ['https://bob:pw@h.lan', 'HTTPS://H.lan:443/x', 'HTTPS://bob:pw@H.lan:443/x'];
        yield 'its own login'      => ['https://bob:pw@h.lan', 'https://amy:x@h.lan', 'https://amy:x@h.lan'];
        yield 'nothing stored'     => ['https://h.lan', 'https://h.lan/y', 'https://h.lan/y'];
    }

    /** A stored login only goes back to the exact server it was for. */
    #[DataProvider('origins')]
    public function testImportedUrlsGetTheStoredLoginOnlyForTheSameOrigin(string $stored, string $imported, string $expected): void
    {
        $m = new \ReflectionMethod(\App\Controller\AdminSettingsController::class, 'withCredentialsOf');
        $this->assertSame($expected, $m->invoke(null, $imported, $stored));
    }

    public function testAnImportThatDropsAStoredLoginSaysSo(): void
    {
        $this->em()->persist(new Setting('prowlarr_url', 'https://bob:pw@prowlarr.lan'));
        $this->em()->flush();
        $token = $this->client->request('GET', '/admin/settings')->filter('form[action$="/settings/import"]')->form()['_csrf_token']->getValue();
        $tmp = (string) tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($tmp, json_encode(['prismarr_export_version' => 2, 'settings' => ['prowlarr_url' => 'http://prowlarr.lan'], 'instances' => []]));
        $this->client->request('POST', '/admin/settings/import', ['_csrf_token' => $token], ['config' => new UploadedFile($tmp, 'e.json', 'application/json', test: true)]);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-warning', 're-enter it');
    }

    public function testAnExpiredSettingsFormIsReported(): void
    {
        $this->client->request('POST', '/admin/settings', ['_csrf_token' => 'stale']);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testTheExportHasNoPasswordsInItsUrlsAndImportingItKeepsThem(): void
    {
        $this->em()->persist(new Setting('prowlarr_url', 'http://bob:p@ss:w0rd@prowlarr.lan:9696/base'));
        $this->em()->persist(new Setting('tautulli_url', 'http://tautulli.lan:8181'));
        $this->em()->flush();
        $instances = static::getContainer()->get(ServiceInstanceProvider::class);
        $radarr = $instances->getBySlug(ServiceInstance::TYPE_RADARR, 'radarr-1');
        $this->assertNotNull($radarr);
        $instances->update($radarr, 'Radarr', 'http://amy:hunter2@radarr.lan:7878', null, 'radarr-1', true, 0);

        $this->client->request('GET', '/admin/settings/export');
        $json = (string) $this->client->getResponse()->getContent();
        foreach (['bob', 'w0rd', 'p@ss', 'amy', 'hunter2'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $data = json_decode($json, true);
        $this->assertSame('http://prowlarr.lan:9696/base', $data['settings']['prowlarr_url']);
        $this->assertSame('http://tautulli.lan:8181', $data['settings']['tautulli_url']);
        $this->assertContains('http://radarr.lan:7878', array_column($data['instances'], 'url'));

        // Importing it back must not lose them, like the API keys.
        $form = $this->client->request('GET', '/admin/settings')->filter('form[action$="/settings/import"]')->form();
        $tmp = (string) tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($tmp, $json);
        $this->client->request('POST', '/admin/settings/import', ['_csrf_token' => $form['_csrf_token']->getValue()], ['config' => new UploadedFile($tmp, 'e.json', 'application/json', test: true)]);
        $this->assertResponseRedirects();
        $config = static::getContainer()->get(ConfigService::class);
        $config->invalidate();
        $this->assertSame('http://bob:p@ss:w0rd@prowlarr.lan:9696/base', $config->get('prowlarr_url'));
        $this->em()->clear();
        $urls = array_map(static fn (ServiceInstance $i): string => $i->getUrl(), $this->em()->getRepository(ServiceInstance::class)->findBy(['type' => 'radarr']));
        $this->assertSame(['http://amy:hunter2@radarr.lan:7878'], $urls);
    }
}
