<?php

namespace App\Tests\Service;

use App\Service\ConfigService;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\UnifiClient;
use App\Service\Media\Usenet\SabnzbdClient;
use App\Service\VpnCard;
use App\Service\VpnHealth;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * VpnCard: what the qBittorrent, Deluge and Usenet pages show about the VPN,
 * on first render and on refresh. The real VpnHealth runs over mocked clients.
 */
#[AllowMockObjectsWithoutExpectations]
class VpnCardTest extends TestCase
{
    private const VPN_IP  = '192.208.14.180';
    private const HOME_IP = '203.0.113.50';

    private const UP = [
        'ok' => true, 'error' => null, 'http' => null, 'status' => 'running', 'public_ip' => self::VPN_IP,
        'country' => 'Canada', 'city' => 'Toronto', 'region' => 'Ontario', 'organization' => 'Example VPN',
        'timezone' => 'America/Toronto', 'forwarded_port' => 40517, 'port_error' => null,
    ];

    private VpnHealth $health;
    private int $outsideCalls = 0;

    /**
     * @param array<string, mixed>|null $summary null = Gluetun not configured
     * @param array<string, string>     $settings
     * @param array{ip: ?string, supported: bool, connected: bool}|null $qbt getExternalAddress()
     */
    private function make(?array $summary, ?string $delugeIp = self::VPN_IP, bool $healthThrows = false, array $settings = [], ?array $qbt = null): VpnCard
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(static fn (string $k): ?string => $settings[$k] ?? match ($k) {
            'gluetun_url'   => $summary === null ? null : 'http://gluetun:8000',
            'deluge_url'    => 'http://deluge:8112',
            'unifi_url'     => 'https://unifi',
            'unifi_api_key' => 'k',
            default         => null,
        });

        $gluetun = $this->createMock(GluetunClient::class);
        if ($summary === null) {
            $gluetun->expects($this->never())->method('getSummary');
        } else {
            $gluetun->method('getSummary')->willReturn($summary);
        }

        $unifi = $this->createMock(UnifiClient::class);
        $unifi->method('overview')->willReturnCallback(function (): array {
            $this->outsideCalls++;
            return ['wan' => ['ip' => self::HOME_IP]];
        });
        $deluge = $this->createMock(DelugeClient::class);
        $deluge->method('getExternalIp')->willReturnCallback(function () use ($delugeIp): ?string {
            $this->outsideCalls++;
            return $delugeIp;
        });

        $qbittorrent = $this->createMock(QBittorrentClient::class);
        $qbittorrent->method('getExternalAddress')->willReturnCallback(function () use ($qbt): ?array {
            $this->outsideCalls++;
            return $qbt;
        });

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id, array $p = []): string => $id
            . (str_contains($id, '_http') || str_contains($id, 'hint_auth') ? ' __CODE__' : '')
            . (str_contains($id, 'desync') ? ' __VPN__ __DELUGE__ __QBT__' : '')
            . ($p !== [] ? ' ' . implode(' ', $p) : ''));

        $this->health = new VpnHealth($gluetun, $config, $translator, new ArrayAdapter(), $unifi, $deluge, $this->createMock(SabnzbdClient::class), $qbittorrent);
        $health = $this->health;
        if ($healthThrows) {
            $health = $this->createMock(VpnHealth::class);
            $health->method('isExpected')->willReturn(true);
            $health->method('check')->willThrowException(new \RuntimeException('cache down'));
        }

        return new VpnCard($gluetun, $config, $translator, new NullLogger(), $health);
    }

    /** @return callable(): array{port: ?int} */
    private static function port(?int $port): callable
    {
        return static fn (): array => ['port' => $port];
    }

    public function testNoGluetunMeansNoCard(): void
    {
        $this->assertNull($this->make(null)->build('deluge'));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function states(): iterable
    {
        $down = ['ok' => false, 'public_ip' => null, 'status' => null];
        yield 'connected'   => [[], ['state' => 'connected', 'dot' => 'connected', 'text' => 'vpn_card.state_connected', 'hint' => 'vpn_card.connected']];
        yield 'stopped'     => [['status' => 'stopped', 'public_ip' => ''], ['state' => 'stopped', 'dot' => 'warn', 'text' => 'vpn_card.vpn_stopped stopped', 'hint' => '']];
        yield 'starting'    => [['status' => 'starting', 'public_ip' => ''], ['state' => 'stopped', 'dot' => 'warn', 'text' => 'vpn_card.vpn_stopped starting', 'hint' => '']];
        yield 'no address'  => [['public_ip' => ''], ['state' => 'unverified', 'dot' => 'unknown', 'text' => 'vpn_card.state_unverified', 'hint' => 'vpn_card.hint_unverified']];
        yield 'login'       => [['error' => 'auth', 'http' => 401] + $down, ['state' => 'error', 'dot' => 'disconnected', 'text' => 'vpn_card.error_auth', 'hint' => 'vpn_card.hint_auth 401']];
        yield 'unreachable' => [['error' => 'unreachable'] + $down, ['state' => 'error', 'dot' => 'disconnected', 'text' => 'vpn_card.error_unreachable', 'hint' => 'vpn_card.hint_unreachable']];
        yield 'http error'  => [['error' => 'http', 'http' => 502] + $down, ['state' => 'error', 'dot' => 'disconnected', 'text' => 'vpn_card.error_http 502', 'hint' => 'vpn_card.hint_http 502']];
        yield 'bad answer'  => [['error' => null] + $down, ['state' => 'error', 'dot' => 'disconnected', 'text' => 'vpn_card.error_unreachable', 'hint' => 'vpn_card.hint_unreachable']];
    }

    /**
     * @param array<string, mixed>  $change
     * @param array<string, string> $expected
     */
    #[DataProvider('states')]
    public function testState(array $change, array $expected): void
    {
        $card = $this->make($change + self::UP)->build('deluge');

        $this->assertTrue($card['configured']);
        $this->assertSame($expected, array_intersect_key($card, $expected));
        $this->assertNull($card['leak']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function leakingWhile(): iterable
    {
        yield 'connected' => [[]];
        yield 'stopped'   => [['status' => 'stopped', 'public_ip' => '']];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('leakingWhile')]
    public function testALeakOverridesEverything(array $change): void
    {
        $card = $this->make($change + self::UP, self::HOME_IP)->build('deluge');

        $this->assertSame('leak', $card['state']);
        $this->assertSame('disconnected', $card['dot']);
        $this->assertSame('vpn_card.leak_title', $card['text']);
        $this->assertSame('leak_deluge', $card['leak']);
        $this->assertSame('vpn_card.leak_note_deluge', $card['leak_text']);
        $this->assertSame('vpn_card.leak_detail_deluge', $card['leak_hint']);
    }

    public function testAnotherClientsLeakIsNotShownHere(): void
    {
        $this->assertSame('connected', $this->make(self::UP, self::HOME_IP)->build('qbittorrent')['state']);
    }

    /** A page render never waits for the leak check: it says so instead of guessing green. */
    public function testRenderWithoutACachedVerdictIsChecking(): void
    {
        $card = $this->make(self::UP)->build('deluge', null, true);

        $this->assertSame('checking', $card['state']);
        $this->assertSame('unknown', $card['dot']);
        $this->assertSame('vpn_card.checking', $card['text']);
        $this->assertSame(self::VPN_IP, $card['public_ip']);
        $this->assertSame(0, $this->outsideCalls);
    }

    public function testRenderUsesACachedVerdict(): void
    {
        $vpnCard = $this->make(self::UP, self::HOME_IP);
        $this->health->check();
        $calls = $this->outsideCalls;

        $this->assertSame('leak', $vpnCard->build('deluge', null, true)['state']);
        $this->assertSame($calls, $this->outsideCalls);
    }

    public function testRenderShowsAStoppedVpnAtOnce(): void
    {
        $card = $this->make(['status' => 'stopped', 'public_ip' => ''] + self::UP)->build('deluge', null, true);

        $this->assertSame('stopped', $card['state']);
        $this->assertSame(0, $this->outsideCalls);
    }

    public function testAFailingLeakCheckIsNotALeak(): void
    {
        $card = $this->make(self::UP, self::VPN_IP, true)->build('deluge');

        $this->assertSame('connected', $card['state']);
        $this->assertNull($card['leak']);
    }

    // ── Which clients ────────────────────────────────────────────────────────

    /** Set to "No": outside the VPN on purpose, so its page says nothing about one. */
    public function testAClientSetToNoHasNoCard(): void
    {
        $vpnCard = $this->make(self::UP, self::HOME_IP, settings: ['vpn_client_deluge' => 'no']);

        $this->assertNull($vpnCard->build('deluge'));
        $this->assertSame('connected', $vpnCard->build('qbittorrent')['state'], 'only that client');
    }

    public function testWithGluetunAQbittorrentLeakShowsOnItsCard(): void
    {
        $card = $this->make(self::UP, settings: ['qbittorrent_url' => 'http://qbt:8080'], qbt: ['ip' => self::HOME_IP, 'supported' => true, 'connected' => true])->build('qbittorrent');

        $this->assertSame('leak', $card['state']);
        $this->assertSame('vpn_card.leak_note_qbittorrent', $card['leak_text']);
    }

    // ── Without Gluetun ──────────────────────────────────────────────────────

    private const DELUGE_YES = ['vpn_client_deluge' => 'yes'];

    public function testNzbgetHasNoCardWithoutGluetun(): void
    {
        $this->assertNull($this->make(null, settings: ['vpn_client_nzbget' => 'yes', 'nzbget_url' => 'http://nzb:6789'])->build('nzbget'));
    }

    /** @return iterable<string, array{?string, array<string, ?string>}> */
    public static function withoutGluetun(): iterable
    {
        yield 'clear'      => ['198.51.100.4', ['state' => 'clear', 'dot' => 'connected', 'text' => 'vpn_card.state_clear', 'hint' => '', 'public_ip' => '198.51.100.4', 'leak' => null]];
        yield 'leak'       => [self::HOME_IP, ['state' => 'leak', 'dot' => 'disconnected', 'text' => 'vpn_card.leak_title', 'hint' => 'vpn_card.leak_detail_client Deluge', 'public_ip' => self::HOME_IP, 'leak' => 'leak_deluge']];
        yield 'unverified' => [null, ['state' => 'unverified', 'dot' => 'unknown', 'text' => 'vpn_card.state_unverified', 'hint' => 'vpn_card.why_no_answer', 'public_ip' => null, 'leak' => null]];
    }

    /** @param array<string, ?string> $expected */
    #[DataProvider('withoutGluetun')]
    public function testStateWithoutGluetun(?string $delugeIp, array $expected): void
    {
        $card = $this->make(null, $delugeIp, settings: self::DELUGE_YES)->build('deluge', self::port(6881));

        $this->assertEquals($expected, array_intersect_key($card, $expected));
        $this->assertTrue($card['configured']);
        $this->assertFalse($card['show_ports'], 'no forwarded port to compare with');
        $this->assertFalse($card['show_provider']);
        $this->assertNull($card['country']);
    }

    public function testWithoutGluetunARenderIsCheckingAndAsksNobody(): void
    {
        $card = $this->make(null, settings: self::DELUGE_YES)->build('deluge', null, true);

        $this->assertSame('checking', $card['state']);
        $this->assertNull($card['public_ip']);
        $this->assertSame(0, $this->outsideCalls);
    }

    public function testWithoutGluetunAFailingCheckIsUnverified(): void
    {
        $card = $this->make(null, healthThrows: true, settings: self::DELUGE_YES)->build('deluge');

        $this->assertSame('unverified', $card['state']);
        $this->assertSame('vpn_card.refresh_failed', $card['hint']);
    }

    public function testTheBoundInterfaceIsShownWithoutGluetunOnly(): void
    {
        $yes  = ['qbittorrent_url' => 'http://qbt:8080', 'vpn_client_qbittorrent' => 'yes'];
        $on   = static fn (?string $name): callable => static fn (): array => ['port' => 6881, 'interface' => $name];

        $card = $this->make(null, settings: $yes)->build('qbittorrent', $on('wg0'));
        $this->assertSame('wg0', $card['interface']);
        $this->assertSame('vpn_card.bound_to wg0', $card['interface_text']);
        $this->assertNull($this->make(null, settings: $yes)->build('qbittorrent', $on(null))['interface']);

        $card = $this->make(self::UP, settings: $yes)->build('qbittorrent', $on('wg0'));
        $this->assertNull($card['interface']);
        $this->assertTrue($card['show_provider']);
    }

    // ── Ports ────────────────────────────────────────────────────────────────

    public function testPortsInSync(): void
    {
        $card = $this->make(self::UP)->build('deluge', self::port(40517));

        $this->assertTrue($card['show_ports']);
        $this->assertSame(40517, $card['forwarded_port']);
        $this->assertSame(40517, $card['client_port']);
        $this->assertTrue($card['port_sync']);
        $this->assertSame('match', $card['sync_class']);
        $this->assertSame('deluge.vpn.sync_ok', $card['sync_text']);
        $this->assertSame('deluge.vpn.sync_title_match', $card['sync_title']);
    }

    public function testPortsOutOfSyncNameBothPorts(): void
    {
        $vpnCard = $this->make(self::UP);
        $card = $vpnCard->build('deluge', self::port(6881));

        $this->assertFalse($card['port_sync']);
        $this->assertSame('desync', $card['sync_class']);
        $this->assertSame('deluge.vpn.sync_title_desync_tpl 40517 6881 __QBT__', $card['sync_title']);
        $this->assertSame('qbittorrent.vpn.sync_title_desync_tpl 40517 __DELUGE__ 6881', $vpnCard->build('qbittorrent', self::port(6881))['sync_title']);
    }

    public function testNoForwardedPortHidesThePorts(): void
    {
        $card = $this->make(['forwarded_port' => null] + self::UP)->build('deluge', self::port(6881));

        $this->assertFalse($card['show_ports']);
        $this->assertNull($card['port_sync']);
    }

    public function testARefusedPortRouteIsShown(): void
    {
        $card = $this->make(['forwarded_port' => null, 'port_error' => 'auth'] + self::UP)->build('deluge', self::port(6881));

        $this->assertTrue($card['show_ports']);
        $this->assertSame('unknown', $card['sync_class']);
        $this->assertSame('deluge.vpn.port_refused', $card['sync_title']);
    }

    public function testUsenetHasNoPorts(): void
    {
        $this->assertFalse($this->make(self::UP)->build('sabnzbd')['show_ports']);
    }

    public function testAClientThatThrowsStillGetsACard(): void
    {
        $card = $this->make(self::UP)->build('deluge', static fn (): array => throw new \RuntimeException('rpc down'));

        $this->assertNull($card['client_port']);
        $this->assertNull($card['port_sync']);
        $this->assertSame(self::VPN_IP, $card['public_ip']);
    }

    /** Gluetun gives '' for an address it doesn't have. */
    public function testABlankAddressIsNoAddress(): void
    {
        $this->assertNull($this->make(['public_ip' => ''] + self::UP)->build('deluge')['public_ip']);
    }
}
