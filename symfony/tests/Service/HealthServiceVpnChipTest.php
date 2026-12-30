<?php

namespace App\Tests\Service;

use App\Service\ConfigService;
use App\Service\HealthService;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\SonarrClient;
use App\Service\Media\TmdbClient;
use App\Service\VpnHealth;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The Gluetun chip joins the one chip list the topbar popover and the
 * dashboard health card both render. Admin-only (like Unraid / UniFi), and a
 * failing VPN check must never take the rest of the list down with it.
 */
#[AllowMockObjectsWithoutExpectations]
class HealthServiceVpnChipTest extends TestCase
{
    private const CHIP = ['id' => 'gluetun', 'name' => 'Gluetun', 'status' => 'down', 'latencyMs' => null, 'color' => '#14b8a6', 'note' => 'Login refused'];

    private function health(VpnHealth $vpn): HealthService
    {
        // Nothing else configured, so the list is only what the VPN adds.
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturn(null);

        return new HealthService(
            $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class),
            $this->createMock(ProwlarrClient::class),
            $this->createMock(JellyseerrClient::class),
            $this->createMock(QBittorrentClient::class),
            $this->createMock(TmdbClient::class),
            config: $config,
            vpnHealth: $vpn,
        );
    }

    public function testAdminsGetTheGluetunChip(): void
    {
        $vpn = $this->createMock(VpnHealth::class);
        $vpn->method('chip')->willReturn(self::CHIP);

        $this->assertSame([self::CHIP], $this->health($vpn)->chips(true));
    }

    public function testNonAdminsNeverTriggerTheVpnCheck(): void
    {
        $vpn = $this->createMock(VpnHealth::class);
        $vpn->expects($this->never())->method('chip');

        $this->assertSame([], $this->health($vpn)->chips(false));
    }

    public function testNoChipWhenGluetunIsNotConfigured(): void
    {
        $vpn = $this->createMock(VpnHealth::class);
        $vpn->method('chip')->willReturn(null);

        $this->assertSame([], $this->health($vpn)->chips(true));
    }

    /** Without Gluetun there is only a leak check, and nothing says it failed on a leak. */
    public function testAFailingCheckWithoutGluetunIsNeutral(): void
    {
        $vpn = $this->createMock(VpnHealth::class);
        $vpn->method('isConfigured')->willReturn(true);
        $vpn->method('hasGluetun')->willReturn(false);
        $vpn->method('chip')->willThrowException(new \RuntimeException('boom'));

        $chips = $this->health($vpn)->chips(true);

        $this->assertSame('vpn', $chips[0]['id']);
        $this->assertSame('unknown', $chips[0]['status']);
    }

    /** The Settings "Test connection" button for Gluetun goes through VpnHealth. */
    public function testDiagnoseGluetunDelegatesToVpnHealth(): void
    {
        $typed = ['gluetun_url' => 'http://typed:8000'];
        $vpn = $this->createMock(VpnHealth::class);
        $vpn->expects($this->once())->method('diagnose')->with($typed)
            ->willReturn(['ok' => false, 'category' => 'auth', 'http' => 401]);

        $this->assertSame(['ok' => false, 'category' => 'auth', 'http' => 401], $this->health($vpn)->diagnose('gluetun', $typed));
    }

    public function testAFailingVpnCheckIsADownChipNotAnError(): void
    {
        $vpn = $this->createMock(VpnHealth::class);
        $vpn->method('isConfigured')->willReturn(true);
        $vpn->method('hasGluetun')->willReturn(true);
        $vpn->method('chip')->willThrowException(new \RuntimeException('boom'));

        $chips = $this->health($vpn)->chips(true);

        $this->assertCount(1, $chips);
        $this->assertSame('gluetun', $chips[0]['id']);
        $this->assertSame('down', $chips[0]['status']);
    }
}
