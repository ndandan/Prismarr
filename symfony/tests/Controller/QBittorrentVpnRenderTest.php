<?php

namespace App\Tests\Controller;

use App\Controller\SetupController;
use App\Entity\Setting;
use App\Entity\User;
use App\Service\Media\GluetunClient;
use App\Service\Media\QBittorrentClient;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Renders the qBittorrent page for real so the VPN card's Twig is parsed:
 * a red dot now says why Gluetun gave no IP (login refused / unreachable /
 * HTTP error), with what to check in the tooltip. Without a seeded
 * qbittorrent_url the route guard 302s before the controller runs.
 */
#[AllowMockObjectsWithoutExpectations]
class QBittorrentVpnRenderTest extends WebTestCase
{
    private KernelBrowser $client;

    private const UP = [
        'ok' => true, 'error' => null, 'http' => null, 'status' => 'running', 'public_ip' => '203.0.113.7',
        'country' => 'Netherlands', 'city' => 'Amsterdam', 'region' => 'North Holland', 'organization' => 'Example VPN',
        'timezone' => 'Europe/Amsterdam', 'forwarded_port' => 51413, 'port_error' => null,
    ];

    private const NO_IP = [
        'status' => null, 'public_ip' => null, 'country' => null, 'city' => null, 'region' => null,
        'organization' => null, 'timezone' => null, 'forwarded_port' => null,
    ];

    /**
     * @param array<string, mixed>|null $summary null = Gluetun not configured
     * @param array<string, string>     $settings
     */
    private function boot(?array $summary, array $settings = []): void
    {
        $this->client = static::createClient();
        static::getContainer()->get('cache.app')->clear();

        $em = static::getContainer()->get('doctrine')->getManager();
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $qbt = $this->createMock(QBittorrentClient::class);
        $qbt->method('ping')->willReturn(true);
        $qbt->method('getVersion')->willReturn('v5.0.0');
        $qbt->method('getTorrents')->willReturn([]);
        $qbt->method('getStats')->willReturn([]);
        $qbt->method('getCategories')->willReturn([]);
        $qbt->method('getTags')->willReturn([]);
        $qbt->method('getListenPort')->willReturn(6881);
        $qbt->method('getBoundInterface')->willReturn('wg0');
        static::getContainer()->set(QBittorrentClient::class, $qbt);

        $gluetun = $this->createMock(GluetunClient::class);
        $gluetun->method('getSummary')->willReturn($summary ?? []);
        static::getContainer()->set(GluetunClient::class, $gluetun);

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $admin = new User();
        $admin->setEmail('admin@test.local');
        $admin->setDisplayName('Admin Test');
        $admin->setRoles(['ROLE_ADMIN']);
        $admin->setPassword($hasher->hashPassword($admin, 'admin-password'));
        $em->persist($admin);
        $em->persist(new Setting(SetupController::SETUP_DONE_KEY, '1'));
        $em->persist(new Setting('qbittorrent_url', 'http://qbt.test:8080'));
        $em->persist(new Setting('qbittorrent_user', 'admin'));
        if ($summary !== null) {
            $em->persist(new Setting('gluetun_url', 'http://gluetun.test:8000'));
        }
        foreach ($settings as $key => $value) {
            $em->persist(new Setting($key, $value));
        }
        $em->flush();

        $this->client->loginUser($admin);
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        if (static::$booted) {
            static::getContainer()->get('cache.app')->clear();
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function locales(): iterable
    {
        yield 'english' => ['en'];
        yield 'french'  => ['fr'];
    }

    public function testTheCardWithoutGluetun(): void
    {
        $this->boot(null, ['vpn_client_qbittorrent' => 'yes']);

        $this->client->request('GET', '/qbittorrent');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#qbt-vpn-card[data-vpn-state="checking"]');
        $this->assertSelectorTextSame('#qbt-vpn-bound', 'Bound to wg0');
        foreach (['#qbt-vpn-provider', '#qbt-vpn-ports', '#qbt-vpn-loc'] as $id) {
            $this->assertSelectorExists($id . '[hidden]');
        }

        $this->client->request('GET', '/qbittorrent/api/vpn');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('unverified', $data['state']);
        $this->assertSame('Bound to wg0', $data['interface_text']);
    }

    #[DataProvider('locales')]
    public function testRefusedLoginIsSpelledOut(string $locale): void
    {
        $this->boot(['ok' => false, 'error' => 'auth', 'http' => 401, 'port_error' => 'auth'] + self::NO_IP);

        $this->client->request('GET', '/qbittorrent?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        if (preg_match('/\b(qbittorrent\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
        $crawler = $this->client->getCrawler();
        $this->assertNotNull($crawler->filter('#qbt-vpn-loc')->attr('hidden'));
        $this->assertSelectorTextSame('#qbt-vpn-state', $locale === 'fr' ? 'Connexion refusée' : 'Login refused');
        $hint = (string) $crawler->filter('#qbt-vpn-state')->attr('title');
        $this->assertStringContainsString('401', $hint);
        $this->assertStringContainsString('/v1/publicip/ip', $hint);
        $this->assertSame($hint, $crawler->filter('#qbt-vpn-dot')->attr('title'));
    }

    public function testUnreachableGluetunIsSpelledOut(): void
    {
        $this->boot(['ok' => false, 'error' => 'unreachable', 'http' => null, 'port_error' => 'unreachable'] + self::NO_IP);

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('#qbt-vpn-state', 'Gluetun unreachable');
        $this->assertStringContainsString('URL', (string) $this->client->getCrawler()->filter('#qbt-vpn-state')->attr('title'));
    }

    public function testOtherHttpErrorShowsTheCode(): void
    {
        $this->boot(['ok' => false, 'error' => 'http', 'http' => 502, 'port_error' => 'http'] + self::NO_IP);

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('#qbt-vpn-state', 'Gluetun error (HTTP 502)');
    }

    public function testHealthyCardSaysConnected(): void
    {
        $this->boot(self::UP);
        $this->client->request('GET', '/qbittorrent/api/vpn');

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        $this->assertSelectorTextSame('#qbt-vpn-state', 'Connected');
        $this->assertSelectorExists('#qbt-vpn-dot.connected');
        $this->assertNull($crawler->filter('#qbt-vpn-loc')->attr('hidden'));
        $this->assertSelectorTextSame('#qbt-vpn-ip', '203.0.113.7');
    }

    /** Gluetun still answers with the VPN stopped: that used to stay green. */
    public function testAStoppedVpnIsNotGreen(): void
    {
        $this->boot(['status' => 'stopped', 'public_ip' => ''] + self::UP);

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#qbt-vpn-dot.connected');
        $this->assertSelectorExists('#qbt-vpn-dot.warn');
        $this->assertSelectorTextSame('#qbt-vpn-state', 'VPN not running (stopped)');

        $this->client->request('GET', '/qbittorrent/api/vpn');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('stopped', $data['state']);
        $this->assertSame('warn', $data['dot']);
    }

    /** Page renders don't wait for the leak check: grey first, never green on a guess. */
    public function testFirstRenderIsStillChecking(): void
    {
        $this->boot(self::UP);

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#qbt-vpn-card[data-vpn-state="checking"]');
        $this->assertSelectorExists('#qbt-vpn-dot.unknown');
        $this->assertSelectorTextSame('#qbt-vpn-state', 'Checking…');
    }

    /** It used to be there with a red dot and a dash. */
    public function testNoCardWithoutGluetun(): void
    {
        $this->boot(null);

        $this->client->request('GET', '/qbittorrent');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#qbt-vpn-card');
        $this->assertSelectorCount(3, '.col-lg-4 > .qbt-total-card, .col-lg-4 > .qbt-session-card');

        $this->client->request('GET', '/qbittorrent/api/vpn');
        $this->assertSame(['configured' => false], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testPollReportsThePorts(): void
    {
        $this->boot(self::UP);

        $this->client->request('GET', '/qbittorrent/api/vpn');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->assertSame(6881, $data['client_port']);
        $this->assertFalse($data['port_sync']);
        $this->assertStringContainsString('51413', $data['sync_title']);
    }
}
