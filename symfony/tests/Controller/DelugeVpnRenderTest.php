<?php

namespace App\Tests\Controller;

use App\Controller\SetupController;
use App\Entity\Setting;
use App\Entity\User;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\UnifiClient;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Renders the Deluge page for real with and without Gluetun configured, so
 * the VPN card's Twig is parsed in CI. Without a seeded deluge_url the route
 * guard 302s before the controller runs. Own setup (like
 * JellyseerrIssuesRenderTest) so both client stubs are in place before the
 * container builds the real ones.
 */
#[AllowMockObjectsWithoutExpectations]
class DelugeVpnRenderTest extends WebTestCase
{
    private KernelBrowser $client;

    /** Calls the leak check makes: UniFi for the home IP, Deluge for the IP its peers see. */
    private int $outsideCalls = 0;

    private const SUMMARY = [
        'ok' => true, 'status' => 'running', 'public_ip' => '203.0.113.7', 'country' => 'Netherlands',
        'city' => 'Amsterdam', 'region' => 'North Holland', 'organization' => 'Example <b>VPN</b>',
        'timezone' => 'Europe/Amsterdam', 'forwarded_port' => 51413,
    ];

    /**
     * @param array<string, mixed>|null $summary
     * @param string|null $wanIp      home IP from UniFi (null = UniFi not configured)
     * @param string|null $externalIp the IP Deluge's peers see
     */
    private function boot(bool $withGluetun, ?int $delugePort = 6881, ?array $summary = null, ?string $wanIp = null, ?string $externalIp = null): void
    {
        $this->client = static::createClient();
        static::getContainer()->get('cache.app')->clear();

        $em = static::getContainer()->get('doctrine')->getManager();
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $deluge = $this->createMock(DelugeClient::class);
        $deluge->method('ping')->willReturn(true);
        $deluge->method('getVersion')->willReturn('2.1.1');
        $deluge->method('getTorrents')->willReturn([]);
        $deluge->method('getStats')->willReturn([]);
        $deluge->method('getLabels')->willReturn([]);
        $deluge->method('getListenPort')->willReturn($delugePort);
        $deluge->method('getExternalIp')->willReturnCallback(function () use ($externalIp): ?string {
            $this->outsideCalls++;
            return $externalIp;
        });
        static::getContainer()->set(DelugeClient::class, $deluge);

        $unifi = $this->createMock(UnifiClient::class);
        $unifi->method('overview')->willReturnCallback(function () use ($wanIp): ?array {
            $this->outsideCalls++;
            return $wanIp === null ? null : ['wan' => ['ip' => $wanIp]];
        });
        static::getContainer()->set(UnifiClient::class, $unifi);

        $gluetun = $this->createMock(GluetunClient::class);
        if ($withGluetun) {
            $gluetun->method('getSummary')->willReturn($summary ?? self::SUMMARY);
        } else {
            $gluetun->expects($this->never())->method('getSummary');
        }
        static::getContainer()->set(GluetunClient::class, $gluetun);

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $admin = new User();
        $admin->setEmail('admin@test.local');
        $admin->setDisplayName('Admin Test');
        $admin->setRoles(['ROLE_ADMIN']);
        $admin->setPassword($hasher->hashPassword($admin, 'admin-password'));
        $em->persist($admin);
        $em->persist(new Setting(SetupController::SETUP_DONE_KEY, '1'));
        $em->persist(new Setting('deluge_url', 'http://deluge.test:8112'));
        $em->persist(new Setting('deluge_password', 'pw'));
        if ($withGluetun) {
            $em->persist(new Setting('gluetun_url', 'http://gluetun.test:8000'));
        }
        if ($wanIp !== null) {
            $em->persist(new Setting('unifi_url', 'https://unifi.test'));
            $em->persist(new Setting('unifi_api_key', 'k'));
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

    #[DataProvider('locales')]
    public function testCardRendersWithGluetunConfigured(string $locale): void
    {
        $this->boot(true);
        $this->client->request('GET', '/deluge/api/vpn');

        $this->client->request('GET', '/deluge?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        if (preg_match('/\b(deluge\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
        $this->assertSelectorExists('#deluge-vpn-card');
        $this->assertSelectorTextSame('#deluge-vpn-ip', '203.0.113.7');
        $this->assertSelectorTextSame('#deluge-vpn-port', '51413');
        $this->assertSelectorTextSame('#deluge-client-port', '6881');
        $this->assertSelectorExists('#deluge-vpn-dot.connected');
        $this->assertSelectorExists('#deluge-port-sync.desync');
        $title = (string) $this->client->getCrawler()->filter('#deluge-port-sync')->attr('title');
        $this->assertStringContainsString('51413', $title);
        $this->assertStringContainsString('6881', $title);
        $this->assertSame(4, $this->client->getCrawler()->filter('.qbt-stat-card.qbt-total-card, .qbt-vpn-card, .qbt-session-card')->count());
        $this->assertStringNotContainsString('Example <b>VPN</b>', $html, 'provider name is escaped');
    }

    /**
     * A red dot alone could not tell "VPN down" from "Gluetun refused the
     * login". The card now says which, with what to check in the tooltip.
     */
    #[DataProvider('locales')]
    public function testRefusedLoginIsSpelledOut(string $locale): void
    {
        $this->boot(true, 6881, [
            'ok' => false, 'error' => 'auth', 'http' => 401, 'status' => null, 'public_ip' => null,
            'country' => null, 'city' => null, 'region' => null, 'organization' => null, 'timezone' => null,
            'forwarded_port' => null, 'port_error' => 'auth',
        ]);

        $this->client->request('GET', '/deluge?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        if (preg_match('/\b(deluge\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
        $crawler = $this->client->getCrawler();
        $this->assertSelectorExists('#deluge-vpn-dot.disconnected');
        $this->assertNotNull($crawler->filter('#deluge-vpn-loc')->attr('hidden'));
        $this->assertSelectorTextSame('#deluge-vpn-state', $locale === 'fr' ? 'Connexion refusée' : 'Login refused');
        $hint = (string) $crawler->filter('#deluge-vpn-state')->attr('title');
        $this->assertStringContainsString('401', $hint);
        $this->assertStringContainsString('/v1/publicip/ip', $hint);
        $this->assertSame($hint, $crawler->filter('#deluge-vpn-dot')->attr('title'));
        $this->assertStringContainsString('/v1/portforward', (string) $crawler->filter('#deluge-port-sync')->attr('title'));
    }

    public function testUnreachableGluetunIsSpelledOut(): void
    {
        $this->boot(true, 6881, [
            'ok' => false, 'error' => 'unreachable', 'http' => null, 'status' => null, 'public_ip' => null,
            'country' => null, 'city' => null, 'region' => null, 'organization' => null, 'timezone' => null,
            'forwarded_port' => null, 'port_error' => 'unreachable',
        ]);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('#deluge-vpn-state', 'Gluetun unreachable');
        $this->assertStringContainsString('URL', (string) $this->client->getCrawler()->filter('#deluge-vpn-state')->attr('title'));
    }

    public function testHealthyCardSaysConnected(): void
    {
        $this->boot(true);
        $this->client->request('GET', '/deluge/api/vpn');

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('#deluge-vpn-state', 'Connected');
        $this->assertSelectorExists('.ip-secret:not(.is-empty) #deluge-vpn-ip');
        $this->assertNull($this->client->getCrawler()->filter('#deluge-vpn-loc')->attr('hidden'));
    }

    /** Deluge's peers seeing the home IP: the card says so, dot red. */
    #[DataProvider('locales')]
    public function testDelugeLeakIsShownOnTheCard(string $locale): void
    {
        $this->boot(true, 51413, null, '198.51.100.9', '198.51.100.9');
        $this->client->request('GET', '/deluge/api/vpn');

        $this->client->request('GET', '/deluge?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        if (preg_match('/\b(deluge\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
        $crawler = $this->client->getCrawler();
        $this->assertNull($crawler->filter('#deluge-vpn-leak')->attr('hidden'));
        $this->assertSelectorTextContains('#deluge-vpn-leak', 'Deluge');
        $this->assertStringNotContainsString('198.51.100.9', $html, 'the home IP is not printed on this page');
        $this->assertSelectorExists('#deluge-vpn-dot.disconnected');
    }

    public function testNoLeakLineWhenDelugeUsesTheVpn(): void
    {
        $this->boot(true, 51413, null, '198.51.100.9', '203.0.113.7');
        $this->client->request('GET', '/deluge/api/vpn');

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertNotNull($this->client->getCrawler()->filter('#deluge-vpn-leak')->attr('hidden'));
        $this->assertSelectorExists('#deluge-vpn-dot.connected');
    }

    /** Long provider names are truncated, the full name in the tooltip. */
    public function testProviderNameKeepsItsFullTextInTheTooltip(): void
    {
        $this->boot(true);

        $this->client->request('GET', '/deluge');

        $this->assertSame('Example <b>VPN</b>', $this->client->getCrawler()->filter('#deluge-vpn-provider')->attr('title'));
        $this->assertStringContainsString('text-truncate', (string) $this->client->getCrawler()->filter('#deluge-vpn-provider')->attr('class'));
    }

    public function testMatchingPortsShowTheSyncBadge(): void
    {
        $this->boot(true, 51413);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#deluge-port-sync.match');
    }

    public function testNoCardWithoutGluetun(): void
    {
        $this->boot(false);

        $this->client->request('GET', '/deluge');
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#deluge-vpn-card');
        $this->assertStringNotContainsString('col-lg-3', $html, 'the three remaining cards keep their thirds');
    }

    /** A leaking client on a cold cache: the render asks nobody, the refresh finds it. */
    public function testRenderDoesNotRunTheLeakCheck(): void
    {
        $this->boot(true, 51413, null, '198.51.100.9', '198.51.100.9');

        $this->client->request('GET', '/deluge');
        $this->assertSelectorTextSame('#deluge-vpn-state', 'Checking…');
        $this->assertSame(0, $this->outsideCalls);

        $this->client->request('GET', '/deluge/api/vpn');
        $this->assertSame('leak', json_decode((string) $this->client->getResponse()->getContent(), true)['state']);
        $this->assertSame(2, $this->outsideCalls);
    }

    public function testPortsAreHiddenWithoutPortForwarding(): void
    {
        $this->boot(true, 6881, ['forwarded_port' => null] + self::SUMMARY);

        $this->client->request('GET', '/deluge');

        $this->assertNotNull($this->client->getCrawler()->filter('#deluge-vpn-ports')->attr('hidden'));
    }

    /** Gluetun still answers with the VPN stopped: that used to stay green. */
    public function testAStoppedVpnIsNotGreen(): void
    {
        $this->boot(true, 6881, ['status' => 'stopped', 'public_ip' => ''] + self::SUMMARY);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#deluge-vpn-dot.connected');
        $this->assertSelectorExists('#deluge-vpn-dot.warn');
        $this->assertSelectorTextSame('#deluge-vpn-state', 'VPN not running (stopped)');

        $this->client->request('GET', '/deluge/api/vpn');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('stopped', $data['state']);
        $this->assertSame('warn', $data['dot']);
    }

    /** Page renders don't wait for the leak check: grey first, never green on a guess. */
    public function testFirstRenderIsStillChecking(): void
    {
        $this->boot(true);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#deluge-vpn-card[data-vpn-state="checking"]');
        $this->assertSelectorExists('#deluge-vpn-dot.unknown');
        $this->assertSelectorTextSame('#deluge-vpn-state', 'Checking…');
    }

    public function testTurboCleanupClearsTheVpnPoller(): void
    {
        $base = (string) file_get_contents(__DIR__ . '/../../templates/base.html.twig');
        $page = (string) file_get_contents(__DIR__ . '/../../templates/deluge/index.html.twig');

        $this->assertStringContainsString("'_prismarrDelugeVpnTimer'", $base, 'turbo:before-render must clear the Deluge VPN poller');
        $this->assertStringContainsString('window._prismarrDelugeVpnTimer = window.prismarrVpnCard.start(', $page);
    }
}
