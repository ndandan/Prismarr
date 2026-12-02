<?php

namespace App\Tests\Service;

use App\Service\ConfigService;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\UnifiClient;
use App\Service\Media\Usenet\SabnzbdClient;
use App\Service\VpnHealth;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * VpnHealth: the Gluetun verdict behind the health chip and the dashboard
 * VPN tile — VPN up / down (with the reason) / stopped, plus a leak check
 * against the home WAN IP that UniFi reports.
 */
#[AllowMockObjectsWithoutExpectations]
class VpnHealthTest extends TestCase
{
    private const UP = [
        'ok' => true, 'error' => null, 'http' => null, 'status' => 'running',
        'public_ip' => '192.208.14.180', 'country' => 'Canada', 'city' => 'Toronto', 'region' => 'Ontario',
        'organization' => 'Example VPN', 'timezone' => 'America/Toronto', 'forwarded_port' => 40517, 'port_error' => null,
    ];

    private const HOME_IP = '203.0.113.50';

    private int $summaryCalls = 0;

    /**
     * @param array<string, mixed>|null $summary  null = Gluetun not configured
     * @param string|null|false         $wanIp    false = UniFi not configured
     * @param string|null|false         $delugeIp false = Deluge not configured
     * @param string|null|false         $sabIp    false = SABnzbd not configured
     */
    private function make(?array $summary, string|null|false $wanIp = false, string|null|false $delugeIp = false, ?int $delugePort = null, string|null|false $sabIp = false): VpnHealth
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(fn (string $k): ?string => match ($k) {
            'gluetun_url' => $summary === null ? null : 'http://gluetun:8000',
            'deluge_url'  => $delugeIp === false ? null : 'http://deluge:8112',
            'sabnzbd_url' => $sabIp === false ? null : 'http://sab:8080',
            default       => null,
        });

        $gluetun = $this->createMock(GluetunClient::class);
        if ($summary === null) {
            $gluetun->expects($this->never())->method('getSummary');
        } else {
            $gluetun->method('getSummary')->willReturnCallback(function () use ($summary): array {
                $this->summaryCalls++;
                return $summary;
            });
        }

        $unifi = $this->createMock(UnifiClient::class);
        $unifi->method('overview')->willReturn($wanIp === false ? null : ['wan' => ['ip' => $wanIp]]);

        $deluge = $this->createMock(DelugeClient::class);
        if ($delugeIp === false) {
            $deluge->expects($this->never())->method('getExternalIp');
        } else {
            $deluge->method('getExternalIp')->willReturn($delugeIp);
        }
        $deluge->method('getListenPort')->willReturn($delugePort);

        $sab = $this->createMock(SabnzbdClient::class);
        if ($sabIp === false) {
            $sab->expects($this->never())->method('getPublicIp');
        } else {
            $sab->method('getPublicIp')->willReturn($sabIp);
        }

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn (string $id, array $p = []): string => $id . ($p !== [] ? json_encode($p) : ''));

        return new VpnHealth($gluetun, $config, $translator, new ArrayAdapter(), $unifi, $deluge, $sab);
    }

    public function testNotConfiguredMeansNoVerdictAndNoChip(): void
    {
        $vpn = $this->make(null);

        $this->assertFalse($vpn->isConfigured());
        $this->assertNull($vpn->check());
        $this->assertNull($vpn->chip());
    }

    public function testHealthyVpn(): void
    {
        $v = $this->make(self::UP, self::HOME_IP)->check();

        $this->assertSame('up', $v['state']);
        $this->assertNull($v['reason']);
        $this->assertFalse($v['leak'], 'checked against UniFi and clean');
        $this->assertSame(self::HOME_IP, $v['wan_ip']);
        $this->assertSame('192.208.14.180', $v['vpn']['public_ip']);
        $this->assertIsInt($v['latencyMs']);
    }

    public function testRefusedLoginIsDownWithTheReason(): void
    {
        $summary = ['ok' => false, 'error' => 'auth', 'http' => 401, 'status' => null, 'public_ip' => null] + self::UP;
        $vpn = $this->make($summary, self::HOME_IP);

        $v = $vpn->check();
        $this->assertSame('down', $v['state']);
        $this->assertSame('auth', $v['reason']);
        $this->assertNull($v['leak'], 'no VPN IP: nothing to compare');

        $chip = $vpn->chip();
        $this->assertSame('down', $chip['status']);
        $this->assertSame('vpn_card.error_auth', $chip['note']);
    }

    public function testUnreachableGluetun(): void
    {
        $summary = ['ok' => false, 'error' => 'unreachable', 'http' => null, 'status' => null, 'public_ip' => null] + self::UP;
        $this->assertSame('unreachable', $this->make($summary)->check()['reason']);
    }

    public function testStoppedVpnIsDegraded(): void
    {
        $vpn = $this->make(['status' => 'stopped'] + self::UP);

        $v = $vpn->check();
        $this->assertSame('degraded', $v['state']);
        $this->assertSame('vpn_stopped', $v['reason']);
        $this->assertSame('degraded', $vpn->chip()['status']);
        $this->assertStringStartsWith('vpn_card.vpn_stopped', (string) $vpn->chip()['note']);
    }

    /** Status unknown (route refused): the IP answered, so not "stopped". */
    public function testUnknownVpnStatusIsNotDegraded(): void
    {
        $this->assertSame('up', $this->make(['status' => null] + self::UP)->check()['state']);
    }

    public function testGluetunReportingTheHomeIpIsALeak(): void
    {
        $vpn = $this->make(['public_ip' => self::HOME_IP] + self::UP, self::HOME_IP);

        $v = $vpn->check();
        $this->assertSame('leak', $v['state']);
        $this->assertSame('leak_gluetun', $v['reason']);
        $this->assertTrue($v['leak']);
        $this->assertSame('down', $vpn->chip()['status'], 'a leak must read as red');
    }

    /** The case comparing Gluetun alone can't see: Deluge not routed through it. */
    public function testDelugePeersSeeingTheHomeIpIsALeak(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, self::HOME_IP)->check();

        $this->assertSame('leak', $v['state']);
        $this->assertSame('leak_deluge', $v['reason']);
        $this->assertSame(self::HOME_IP, $v['deluge_ip']);
    }

    public function testDelugeOnTheVpnIpIsClean(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, '192.208.14.180')->check();

        $this->assertSame('up', $v['state']);
        $this->assertFalse($v['leak']);
    }

    /** SABnzbd reports the public IPv4 it sees from inside its own network. */
    public function testSabnzbdSeeingTheHomeIpIsALeak(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, false, null, self::HOME_IP)->check();

        $this->assertSame('leak', $v['state']);
        $this->assertSame('leak_sabnzbd', $v['reason']);
        $this->assertSame(self::HOME_IP, $v['sabnzbd_ip']);
    }

    public function testEveryClientOnTheVpnIpIsClean(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, '192.208.14.180', null, '192.208.14.180')->check();

        $this->assertSame('up', $v['state']);
        $this->assertFalse($v['leak']);
        $this->assertSame('192.208.14.180', $v['deluge_ip']);
        $this->assertSame('192.208.14.180', $v['sabnzbd_ip']);
    }

    /** A client that can't say (null) is not checked, and not a leak. */
    public function testClientsWithoutAnIpAreNotALeak(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, null, null, null)->check();

        $this->assertSame('up', $v['state']);
        $this->assertFalse($v['leak']);
    }

    public function testNoUnifiMeansLeakNotChecked(): void
    {
        $v = $this->make(self::UP, false, '192.208.14.180')->check();

        $this->assertSame('up', $v['state']);
        $this->assertNull($v['leak']);
        $this->assertNull($v['wan_ip']);
    }

    public function testUnknownWanIpMeansLeakNotChecked(): void
    {
        $this->assertNull($this->make(self::UP, null)->check()['leak']);
    }

    public function testDelugePortSyncIsReported(): void
    {
        $this->assertTrue($this->make(self::UP, false, null, 40517)->check()['port_sync']);
        $this->assertFalse($this->make(self::UP, false, null, 6881)->check()['port_sync']);
        $this->assertNull($this->make(self::UP)->check()['port_sync'], 'no Deluge: no port check');
    }

    public function testVerdictIsCachedBriefly(): void
    {
        $vpn = $this->make(self::UP);

        $vpn->check();
        $vpn->check();
        $this->assertSame(1, $this->summaryCalls);
    }

    public function testChipShape(): void
    {
        $chip = $this->make(self::UP)->chip();

        $this->assertSame('gluetun', $chip['id']);
        $this->assertSame('Gluetun', $chip['name']);
        $this->assertContains($chip['status'], ['up', 'slow', 'very_slow']);
        $this->assertNull($chip['note']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $chip['color']);
    }
}
