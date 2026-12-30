<?php

namespace App\Tests\Controller;

use App\Dashboard\DashboardSections;
use App\Entity\Setting;
use App\Service\HealthService;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\UnifiClient;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The dashboard's Gluetun pieces: the VPN tile (its own reorderable section,
 * admin-only like the network widget) and the Gluetun chip in the shared
 * "Services health" card, with its reason note.
 */
#[AllowMockObjectsWithoutExpectations]
class DashboardVpnTest extends AbstractWebTestCase
{
    private const SUMMARY = [
        'ok' => true, 'error' => null, 'http' => null, 'status' => 'running',
        'public_ip' => '192.208.14.180', 'country' => 'Canada', 'city' => 'Toronto', 'region' => 'Ontario',
        'organization' => 'Example <b>VPN</b>', 'timezone' => 'America/Toronto', 'forwarded_port' => 40517, 'port_error' => null,
    ];

    private const HOME_IP = '203.0.113.50';

    /**
     * Real VpnHealth over mocked clients (VpnHealth itself is inlined, so the
     * container can't swap it).
     *
     * @param array<string, mixed>|null $summary  null = Gluetun not configured
     * @param string|null|false         $wanIp    false = UniFi not configured
     * @param string|null|false         $delugeIp false = Deluge not configured
     */
    private function arrange(?array $summary, string|null|false $wanIp = self::HOME_IP, string|null|false $delugeIp = '192.208.14.180'): void
    {
        $em = $this->em();
        if ($summary !== null) {
            $em->persist(new Setting('gluetun_url', 'http://gluetun.test:8000'));
        }
        if ($wanIp !== false) {
            $em->persist(new Setting('unifi_url', 'https://unifi.test'));
            $em->persist(new Setting('unifi_api_key', 'k'));
        }
        if ($delugeIp !== false) {
            $em->persist(new Setting('deluge_url', 'http://deluge.test:8112'));
        }
        $em->flush();

        $gluetun = $this->createMock(GluetunClient::class);
        $gluetun->method('getSummary')->willReturn($summary ?? []);
        static::getContainer()->set(GluetunClient::class, $gluetun);

        $unifi = $this->createMock(UnifiClient::class);
        $unifi->method('overview')->willReturn($wanIp === false ? null : ['wan' => ['ip' => $wanIp]]);
        static::getContainer()->set(UnifiClient::class, $unifi);

        $deluge = $this->createMock(DelugeClient::class);
        $deluge->method('getExternalIp')->willReturn($delugeIp === false ? null : $delugeIp);
        $deluge->method('getListenPort')->willReturn($delugeIp === false ? null : 40517);
        static::getContainer()->set(DelugeClient::class, $deluge);
    }

    private function assertNoLeakedKeys(string $html): void
    {
        if (preg_match('/\b(vpn_card|dashboard\.vpn)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('unresolved translation key "%s"', $m[0]));
        }
    }

    public function testVpnSectionIsRegistered(): void
    {
        $this->assertContains('vpn', DashboardSections::DEFAULT_ORDER);
        $this->assertArrayHasKey('vpn', DashboardSections::META);
    }

    public function testDashboardShowsTheVpnSectionWhenGluetunIsConfigured(): void
    {
        $this->arrange(self::SUMMARY);

        $this->client->request('GET', '/tableau-de-bord');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-section-key="vpn"] [data-dash-widget="vpn"]');
    }

    public function testNoVpnSectionWithoutGluetun(): void
    {
        $this->arrange(null, false, false);

        $this->client->request('GET', '/tableau-de-bord');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-dash-widget="vpn"]');
    }

    /** @return iterable<string, array{string}> */
    public static function locales(): iterable
    {
        yield 'english' => ['en'];
        yield 'french'  => ['fr'];
    }

    /** Review 2026-12-22, M32: no green "No leak" on an address that can't be compared. */
    public function testTileSaysWhenTheHomeAddressIsNotPublic(): void
    {
        $this->arrange(self::SUMMARY, '192.168.1.20');

        $this->client->request('GET', '/tableau-de-bord/widget/vpn');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.vpn-tile-leak.is-ok');
        $this->assertSelectorTextContains('.vpn-tile-leak.is-unknown', 'not public');
        $this->assertSelectorTextSame('.vpn-tile-home .ip-real', '192.168.1.20');
        $this->assertNoLeakedKeys((string) $this->client->getResponse()->getContent());
    }

    public function testTileNamesAClientThatCouldNotBeChecked(): void
    {
        $this->arrange(self::SUMMARY, self::HOME_IP, null);

        $this->client->request('GET', '/tableau-de-bord/widget/vpn');

        $this->assertSelectorTextContains('.vpn-tile-leak.is-unknown', 'Deluge');
        $this->assertNoLeakedKeys((string) $this->client->getResponse()->getContent());
    }

    #[DataProvider('locales')]
    public function testTileShowsTheVpnAndAPassingLeakCheck(string $locale): void
    {
        $this->arrange(self::SUMMARY);

        $this->client->request('GET', '/tableau-de-bord/widget/vpn?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertNoLeakedKeys($html);
        $this->assertSelectorExists('.vpn-tile-dot.connected');
        $this->assertSelectorTextSame('.vpn-tile-ip .ip-real', '192.208.14.180');
        $this->assertSelectorTextSame('.vpn-tile-home .ip-real', self::HOME_IP);
        $this->assertSame(1, substr_count($html, '192.208.14.180'), 'the VPN IP only in its mask');
        $this->assertSame(1, substr_count($html, self::HOME_IP), 'the home IP only in its mask');
        $this->assertStringContainsString('Toronto', $html);
        $this->assertStringContainsString('40517', $html);
        $this->assertSelectorExists('.vpn-tile-leak.is-ok');
        $this->assertStringContainsString('Example &lt;b&gt;VPN&lt;/b&gt;', $html, 'provider escaped');
    }

    public function testTileFlagsALeakFromDeluge(): void
    {
        $this->arrange(self::SUMMARY, self::HOME_IP, self::HOME_IP);

        $this->client->request('GET', '/tableau-de-bord/widget/vpn');
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertNoLeakedKeys($html);
        $this->assertSelectorExists('.vpn-tile-leak.is-leak');
        $this->assertSelectorTextContains('.vpn-tile-leak', 'Deluge');
        $this->assertSelectorTextSame('.vpn-tile-home .ip-real', self::HOME_IP);
        $this->assertSame(1, substr_count($html, self::HOME_IP), 'the home IP only in its mask');
        $this->assertSelectorExists('.vpn-tile-dot.disconnected');
    }

    public function testTileSaysUnverifiedWithoutAnAddress(): void
    {
        $this->arrange(['public_ip' => ''] + self::SUMMARY, false, false);

        $this->client->request('GET', '/tableau-de-bord/widget/vpn');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('.vpn-tile-state', 'Unverified');
        $this->assertSelectorExists('.vpn-tile-dot.unknown');
    }

    public function testTileSaysWhenTheLeakCheckCannotRun(): void
    {
        $this->arrange(self::SUMMARY, false);

        $this->client->request('GET', '/tableau-de-bord/widget/vpn');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.vpn-tile-leak.is-unknown');
        $this->assertSelectorTextContains('.vpn-tile-leak', 'UniFi');
    }

    public function testTileShowsTheReasonWhenGluetunRefusesTheLogin(): void
    {
        $this->arrange(['ok' => false, 'error' => 'auth', 'http' => 401, 'public_ip' => null, 'status' => null] + self::SUMMARY, false, false);

        $this->client->request('GET', '/tableau-de-bord/widget/vpn');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.vpn-tile-state', 'Login refused');
        $this->assertStringContainsString('401', (string) $this->client->getCrawler()->filter('.vpn-tile-state')->attr('title'));
    }

    public function testTileIsEmptyForNonAdmins(): void
    {
        $this->arrange(self::SUMMARY);
        $this->admin->setRoles(['ROLE_USER']);
        $this->em()->flush();
        $this->client->loginUser($this->admin);

        $this->client->request('GET', '/tableau-de-bord/widget/vpn');

        $this->assertResponseIsSuccessful();
        $this->assertSame('', trim((string) $this->client->getResponse()->getContent()));
    }

    public function testHealthCardShowsTheGluetunChipWithItsNote(): void
    {
        $health = $this->createMock(HealthService::class);
        $health->method('isConfigured')->willReturn(false);
        $health->method('chips')->willReturn([
            ['id' => 'gluetun', 'name' => 'Gluetun', 'status' => 'down', 'latencyMs' => null, 'color' => '#14b8a6', 'note' => 'Leak: <home IP>'],
        ]);
        static::getContainer()->set(HealthService::class, $health);

        $this->client->request('GET', '/tableau-de-bord/widget/health');
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('img/services/gluetun.svg', $html);
        $this->assertSelectorTextContains('.service-chip-note', 'Leak:');
        $this->assertStringContainsString('&lt;home IP&gt;', $html, 'note escaped');
    }
}
