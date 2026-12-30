<?php

namespace App\Tests\Service;

use App\Service\ConfigService;
use App\Service\HomeIpLookup;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\UnifiClient;
use App\Service\Media\Usenet\SabnzbdClient;
use App\Service\VpnHealth;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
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
    private int $lookups = 0;

    /** @var array<string, ?string>|null what diagnose() handed GluetunClient::withOverrides() */
    private ?array $overridesSeen = null;

    /**
     * @param array<string, mixed>|null $summary  null = Gluetun not configured
     * @param string|null|false         $wanIp    false = UniFi not configured
     * @param string|null|false         $delugeIp false = Deluge not configured
     * @param string|null|false         $sabIp    false = SABnzbd not configured
     * @param array{ip: ?string, supported: bool, connected: bool}|null|false $qbt getExternalAddress(); false = not configured
     * @param string|null|false         $lookup   the online home IP lookup; false = switched off
     * @param array<string, string>     $expect   client => auto | yes | no
     */
    private function make(?array $summary, string|null|false $wanIp = false, string|null|false $delugeIp = false, ?int $delugePort = null, string|null|false $sabIp = false, ?ArrayAdapter $cache = null, array|null|false $qbt = false, string|null|false $lookup = false, array $expect = []): VpnHealth
    {
        // A client nobody expects behind the VPN must not even be asked.
        $checked = static fn (string $client): bool => match ($expect[$client] ?? 'auto') {
            'yes'   => true,
            'no'    => false,
            default => $summary !== null,
        };
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(fn (string $k): ?string => match ($k) {
            'gluetun_url' => $summary === null ? null : 'http://gluetun:8000',
            'deluge_url'  => $delugeIp === false ? null : 'http://deluge:8112',
            'sabnzbd_url' => $sabIp === false ? null : 'http://sab:8080',
            'unifi_url'   => $wanIp === false ? null : 'https://unifi',
            'unifi_api_key' => $wanIp === false ? null : 'k',
            'qbittorrent_url' => $qbt === false ? null : 'http://qbt:8080',
            'vpn_home_ip_lookup' => $lookup === false ? null : '1',
            'vpn_client_qbittorrent' => $expect['qbittorrent'] ?? null,
            'vpn_client_deluge' => $expect['deluge'] ?? null,
            'vpn_client_sabnzbd' => $expect['sabnzbd'] ?? null,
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
        $gluetun->method('withOverrides')->willReturnCallback(function (array $o) use ($gluetun): GluetunClient {
            $this->overridesSeen = $o;
            return $gluetun;
        });

        $unifi = $this->createMock(UnifiClient::class);
        $unifi->method('overview')->willReturn($wanIp === false ? null : ['wan' => ['ip' => $wanIp]]);

        $deluge = $this->createMock(DelugeClient::class);
        if ($delugeIp === false || !$checked('deluge')) {
            $deluge->expects($this->never())->method('getExternalIp');
        } else {
            $deluge->method('getExternalIp')->willReturn($delugeIp);
        }
        $deluge->method('getListenPort')->willReturn($delugePort);

        $sab = $this->createMock(SabnzbdClient::class);
        if ($sabIp === false || !$checked('sabnzbd')) {
            $sab->expects($this->never())->method('getPublicIp');
        } else {
            $sab->method('getPublicIp')->willReturn($sabIp);
        }

        $qbittorrent = $this->createMock(QBittorrentClient::class);
        if ($qbt === false || !$checked('qbittorrent')) {
            $qbittorrent->expects($this->never())->method('getExternalAddress');
        } else {
            $qbittorrent->method('getExternalAddress')->willReturn($qbt);
        }

        // The real lookup with its own cache; only the outside request is replaced.
        $cache ??= new ArrayAdapter();
        $homeIp = new class($config, $cache, new NullLogger(), function () use ($lookup): string|false {
            $this->lookups++;
            return $lookup ?? false;
        }) extends HomeIpLookup {
            public function __construct(ConfigService $config, ArrayAdapter $cache, NullLogger $logger, private readonly \Closure $answer)
            {
                parent::__construct($config, $cache, $logger);
            }

            protected function request(): array
            {
                $body = ($this->answer)();
                return ['body' => $body, 'code' => $body === false ? 0 : 200];
            }
        };

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn (string $id, array $p = []): string => $id . ($p !== [] ? json_encode($p) : ''));

        return new VpnHealth($gluetun, $config, $translator, $cache, $unifi, $deluge, $sab, $qbittorrent, $homeIp);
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

    public function testRunningWithoutAnIpIsUnverified(): void
    {
        $v = $this->make(['public_ip' => ''] + self::UP)->check();

        $this->assertSame('unverified', $v['state']);
        $this->assertSame('unverified', $v['reason']);
    }

    /** Neither green (not proven) nor red or amber (Gluetun restarting would raise an alert). */
    public function testUnverifiedChipIsNeutral(): void
    {
        $chip = $this->make(['public_ip' => ''] + self::UP)->chip();

        $this->assertSame('unknown', $chip['status']);
        $this->assertNull($chip['latencyMs']);
        $this->assertFalse($chip['leak']);
        $this->assertSame('vpn_card.hint_unverified', $chip['note']);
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
        $this->assertSame(self::HOME_IP, $v['ips']['deluge']);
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
        $this->assertSame(self::HOME_IP, $v['ips']['sabnzbd']);
    }

    public function testEveryClientOnTheVpnIpIsClean(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, '192.208.14.180', null, '192.208.14.180')->check();

        $this->assertSame('up', $v['state']);
        $this->assertFalse($v['leak']);
        $this->assertSame('192.208.14.180', $v['ips']['deluge']);
        $this->assertSame('192.208.14.180', $v['ips']['sabnzbd']);
    }

    /** A client that can't say (null) is not checked, and not a leak. */
    public function testClientsWithoutAnIpAreNotALeak(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, null, null, null)->check();

        $this->assertSame('up', $v['state']);
        $this->assertFalse($v['leak']);
    }

    // ── Review 2026-12-22: "No leak" only when it was really compared ───────

    /** @return iterable<string, array{string}> */
    public static function nonPublicWanIps(): iterable
    {
        yield 'private (router behind a router)' => ['192.168.1.20'];
        yield 'CGNAT'                            => ['100.72.10.4'];
        yield 'link-local'                       => ['169.254.3.3'];
        yield 'private IPv6'                     => ['fd12:3456::1'];
    }

    /** M32: such an address never equals what the outside sees, leak or not. */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonPublicWanIps')]
    public function testANonPublicWanAddressMeansLeakNotChecked(string $wan): void
    {
        $v = $this->make(self::UP, $wan, '192.208.14.180')->check();

        $this->assertNull($v['leak']);
        $this->assertSame('up', $v['state']);
        $this->assertFalse($v['wan_public']);
    }

    /** M32: an IPv6 address says nothing about the home IPv4. */
    public function testAddressesOfAnotherFamilyAreNotCompared(): void
    {
        $v = $this->make(['public_ip' => ''] + self::UP, self::HOME_IP, '2001:db8:1::7')->check();

        $this->assertNull($v['leak']);
        $this->assertSame([], $v['checked']);
        $this->assertSame(['gluetun', 'deluge'], $v['unchecked']);
    }

    /** Devices at home each have their own IPv6 address: a different one proves nothing. */
    public function testDifferentIpv6AddressesAreNotCalledClean(): void
    {
        $this->assertNull($this->make(['public_ip' => '2001:db8:2::1'] + self::UP, '2001:db8:1::1')->check()['leak']);
        $this->assertTrue($this->make(['public_ip' => '2001:db8:1:0::1'] + self::UP, '2001:db8:1::1')->check()['leak'], 'same address, other spelling');
    }

    public function testAClientThatCouldNotBeCheckedIsNamed(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, null, null, '192.208.14.180')->check();

        $this->assertFalse($v['leak']);
        $this->assertSame(['gluetun', 'sabnzbd'], $v['checked']);
        $this->assertSame(['deluge'], $v['unchecked']);
    }

    /** M35: both leaking clients are named, and each page shows its own. */
    public function testEveryLeakingClientIsReported(): void
    {
        $vpn = $this->make(self::UP, self::HOME_IP, self::HOME_IP, null, self::HOME_IP);

        $this->assertSame(['deluge', 'sabnzbd'], $vpn->check()['leaks']);
        $this->assertSame('leak_deluge', $vpn->leakFor('deluge', $vpn->check())['reason']);
        $this->assertSame('leak_sabnzbd', $vpn->leakFor('sabnzbd', $vpn->check())['reason']);
        $this->assertNull($vpn->leakFor('nzbget', $vpn->check()));
        $this->assertStringContainsString('leak_note_deluge', (string) $vpn->chip()['note']);
        $this->assertStringContainsString('leak_note_sabnzbd', (string) $vpn->chip()['note']);
    }

    /**
     * M33: one failed lookup is no proof the leak is over, and the failure
     * must not be remembered as long as an answer.
     */
    public function testAFailedLookupDoesNotEndALeak(): void
    {
        $cache = new ArrayAdapter();
        $this->assertTrue($this->make(self::UP, self::HOME_IP, self::HOME_IP, cache: $cache)->check()['leak']);

        $this->expire($cache, 'vpn_health.verdict.');
        $this->expire($cache, 'vpn_health.client_ip.');
        $v = $this->make(self::UP, self::HOME_IP, null, cache: $cache)->check();
        $this->assertTrue($v['leak'], 'Deluge did not answer: still the last thing we know');

        $this->expire($cache, 'vpn_health.verdict.');
        $this->expire($cache, 'vpn_health.client_ip.');
        $v = $this->make(self::UP, self::HOME_IP, '192.208.14.180', cache: $cache)->check();
        $this->assertFalse($v['leak'], 'Deluge answered with the VPN address');
    }

    /** UniFi restarting, or its key expired: the leak did not stop. */
    public function testALeakOutlivesAUnifiThatStopsAnswering(): void
    {
        $cache = new ArrayAdapter();
        $this->assertTrue($this->make(self::UP, self::HOME_IP, self::HOME_IP, cache: $cache)->check()['leak']);

        $this->expire($cache, 'vpn_health.verdict.');
        $v = $this->make(self::UP, null, self::HOME_IP, cache: $cache)->check();
        $this->assertSame('leak', $v['state']);
        $this->assertSame(self::HOME_IP, $v['wan_ip']);
    }

    /** The remembered home address can prove a leak, never its absence: it may have changed. */
    public function testARememberedHomeIpNeverSaysNoLeak(): void
    {
        $cache = new ArrayAdapter();
        $this->assertFalse($this->make(self::UP, self::HOME_IP, cache: $cache)->check()['leak']);

        $this->expire($cache, 'vpn_health.verdict.');
        $v = $this->make(self::UP, null, cache: $cache)->check();
        $this->assertNull($v['leak']);
        $this->assertNull($v['wan_ip']);

        $this->expire($cache, 'vpn_health.verdict.');
        $this->assertNull($this->make(['public_ip' => self::HOME_IP] + self::UP, false, cache: $cache)->check()['leak'], 'UniFi removed: not used any more');
    }

    /** A new home address must not be compared with what the client answered before the change. */
    public function testANewHomeIpAsksTheClientsAgain(): void
    {
        $cache = new ArrayAdapter();
        $this->make(self::UP, self::HOME_IP, self::HOME_IP, cache: $cache)->check();

        $this->expire($cache, 'vpn_health.verdict.');
        $this->assertTrue($this->make(self::UP, '203.0.113.99', '203.0.113.99', cache: $cache)->check()['leak']);
    }

    public function testAFailedLookupIsRetriedSoon(): void
    {
        $cache = new ArrayAdapter();
        $this->make(self::UP, self::HOME_IP, null, cache: $cache)->check();

        $expiries = (new \ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($cache);
        $keys = array_values(array_filter(array_keys($expiries), static fn ($k): bool => str_starts_with((string) $k, 'vpn_health.client_ip.v2.deluge')));
        $this->assertCount(1, $keys);
        $this->assertLessThanOrEqual(30, $expiries[$keys[0]] - microtime(true));
    }

    private function expire(ArrayAdapter $cache, string $prefix): void
    {
        foreach (array_keys($cache->getValues()) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                $cache->deleteItem($key);
            }
        }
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

    // ── Which clients are checked ───────────────────────────────────────────

    private const VPN_IP = '192.208.14.180';

    /** @return iterable<string, array{?string, bool, bool}> setting, with Gluetun, checked */
    public static function expectations(): iterable
    {
        yield 'auto, Gluetun'       => [null, true, true];
        yield 'auto, no Gluetun'    => [null, false, false];
        yield 'invalid = auto'      => ['maybe', false, false];
        yield 'yes, Gluetun'        => ['yes', true, true];
        yield 'yes, no Gluetun'     => ['yes', false, true];
        yield 'no, Gluetun'         => ['no', true, false];
        yield 'no, no Gluetun'      => ['no', false, false];
    }

    #[DataProvider('expectations')]
    public function testWhichClientsAreChecked(?string $setting, bool $gluetun, bool $expected): void
    {
        $expect = $setting === null ? [] : ['deluge' => $setting];
        $vpn = $this->make($gluetun ? self::UP : null, self::HOME_IP, self::HOME_IP, expect: $expect);

        $this->assertSame($expected, $vpn->isExpected('deluge'));
        $this->assertSame($gluetun, $vpn->hasGluetun());
        $this->assertSame($expected ? ['deluge'] : [], $vpn->check()['leaks'] ?? []);
    }

    public function testAClientThatIsNotSetUpIsNeverExpected(): void
    {
        $vpn = $this->make(null, self::HOME_IP, expect: ['deluge' => 'yes', 'qbittorrent' => 'yes', 'sabnzbd' => 'yes']);

        $this->assertFalse($vpn->isConfigured());
        $this->assertNull($vpn->check());
    }

    /** Deluge and UniFi, but no VPN anywhere: nobody asked for a leak check. */
    public function testNoVpnMeansNoVerdictAndNoWarning(): void
    {
        $vpn = $this->make(null, self::HOME_IP, self::HOME_IP);

        $this->assertFalse($vpn->isConfigured());
        $this->assertNull($vpn->check());
        $this->assertNull($vpn->chip());
    }

    // ── Without Gluetun ─────────────────────────────────────────────────────

    public function testWithoutGluetunAClientOnTheHomeIpIsALeak(): void
    {
        $vpn = $this->make(null, self::HOME_IP, self::HOME_IP, expect: ['deluge' => 'yes']);
        $v   = $vpn->check();

        $this->assertFalse($v['gluetun']);
        $this->assertSame([], $v['vpn']);
        $this->assertSame('leak', $v['state']);
        $this->assertSame('leak_deluge', $v['reason']);
        $this->assertSame(['deluge' => self::HOME_IP], $v['ips']);

        $leak = $vpn->leakFor('deluge', $v);
        $this->assertSame('vpn_card.leak_note_deluge', $leak['text']);
        $this->assertSame('vpn_card.leak_detail_client{"{who}":"Deluge"}', $leak['hint'], 'no advice about Gluetun');
    }

    public function testWithoutGluetunAnotherAddressIsClear(): void
    {
        $v = $this->make(null, self::HOME_IP, '198.51.100.4', expect: ['deluge' => 'yes'])->check();

        $this->assertSame('clear', $v['state']);
        $this->assertNull($v['reason']);
        $this->assertFalse($v['leak']);
    }

    public function testWithoutGluetunNothingKnownIsUnverified(): void
    {
        $v = $this->make(null, self::HOME_IP, null, expect: ['deluge' => 'yes'])->check();

        $this->assertSame('unverified', $v['state']);
        $this->assertSame(['deluge' => 'no_answer'], $v['why']);
    }

    public function testOneClearAndOneUnknownIsClearAndSaysSo(): void
    {
        $vpn = $this->make(null, self::HOME_IP, '198.51.100.4', null, null, expect: ['deluge' => 'yes', 'sabnzbd' => 'yes']);
        $v   = $vpn->check();

        $this->assertSame('clear', $v['state']);
        $this->assertSame(['sabnzbd'], $v['unchecked']);
        $this->assertSame('vpn_card.leak_unchecked{"{who}":"SABnzbd"}', $vpn->chip()['note']);
    }

    /** @return iterable<string, array{string|null, string, string}> Deluge IP, chip status, note */
    public static function chipsWithoutGluetun(): iterable
    {
        yield 'leak'       => [self::HOME_IP, 'down', 'vpn_card.leak_note_deluge'];
        yield 'clear'      => ['198.51.100.4', 'up', ''];
        yield 'unverified' => [null, 'unknown', 'vpn_card.why_no_answer'];
    }

    #[DataProvider('chipsWithoutGluetun')]
    public function testChipWithoutGluetun(?string $delugeIp, string $status, string $note): void
    {
        $chip = $this->make(null, self::HOME_IP, $delugeIp, expect: ['deluge' => 'yes'])->chip();

        $this->assertSame('vpn', $chip['id']);
        $this->assertSame('VPN', $chip['name']);
        $this->assertSame($status, $chip['status']);
        $this->assertNull($chip['latencyMs'], 'nothing was pinged');
        $this->assertSame($note, (string) $chip['note']);
        $this->assertSame($status === 'down', $chip['leak']);
        $this->assertNull($chip['forwardedPort']);
    }

    /** "Test connection" is about Gluetun itself. */
    public function testDiagnoseWithoutGluetunIsUnconfigured(): void
    {
        $vpn = $this->make(null, self::HOME_IP, null, expect: ['deluge' => 'yes']);

        $this->assertSame('unconfigured', $vpn->diagnose(null)['category']);
    }

    // ── qBittorrent ─────────────────────────────────────────────────────────

    /** @return iterable<string, array{array{ip: ?string, supported: bool, connected: bool}|null, ?bool, ?string}> */
    public static function qbittorrentAnswers(): iterable
    {
        $a = static fn (?string $ip, bool $supported = true, bool $connected = true): array => ['ip' => $ip, 'supported' => $supported, 'connected' => $connected];
        yield 'on the VPN'              => [$a('198.51.100.4'), false, null];
        yield 'on the home IP'          => [$a(self::HOME_IP), true, null];
        yield 'before 5.1'              => [$a(null, false), null, 'too_old'];
        yield 'no peer yet'             => [$a(null), null, 'no_peer'];
        yield 'offline, old address'    => [$a('198.51.100.4', true, false), null, 'offline'];
        yield 'offline, on the home IP' => [$a(self::HOME_IP, true, false), true, null];
        yield 'no answer'               => [null, null, 'no_answer'];
    }

    /** @param array{ip: ?string, supported: bool, connected: bool}|null $answer */
    #[DataProvider('qbittorrentAnswers')]
    public function testQbittorrent(?array $answer, ?bool $leak, ?string $why): void
    {
        $v = $this->make(null, self::HOME_IP, qbt: $answer, expect: ['qbittorrent' => 'yes'])->check();

        $this->assertSame($leak, $v['leak']);
        $this->assertSame($why, $v['why']['qbittorrent'] ?? null);
    }

    public function testQbittorrentIsCheckedBehindGluetunToo(): void
    {
        $vpn = $this->make(self::UP, self::HOME_IP, qbt: ['ip' => self::HOME_IP, 'supported' => true, 'connected' => true]);
        $v   = $vpn->check();

        $this->assertSame('leak_qbittorrent', $v['reason']);
        $this->assertSame('vpn_card.leak_note_qbittorrent', $vpn->chip()['note']);
        $this->assertSame('vpn_card.leak_detail_qbittorrent', $vpn->leakFor('qbittorrent', $v)['hint']);
        $this->assertNull($vpn->leakFor('deluge', $v));
    }

    public function testAClientOutsideTheVpnOnPurposeIsNoLeak(): void
    {
        $v = $this->make(self::UP, self::HOME_IP, false, null, self::HOME_IP, expect: ['sabnzbd' => 'no'])->check();

        $this->assertSame('up', $v['state']);
        $this->assertArrayNotHasKey('sabnzbd', $v['ips']);
    }

    // ── The home IP ─────────────────────────────────────────────────────────

    public function testAPublicUnifiAddressIsEnough(): void
    {
        $v = $this->make(null, self::HOME_IP, self::HOME_IP, lookup: '198.51.100.99', expect: ['deluge' => 'yes'])->check();

        $this->assertSame(self::HOME_IP, $v['wan_ip']);
        $this->assertSame(0, $this->lookups);
    }

    /** @return iterable<string, array{string|null|false}> */
    public static function unusableUnifi(): iterable
    {
        yield 'no UniFi' => [false];
        yield 'silent'   => [null];
        yield 'private'  => ['192.168.1.20'];
        yield 'CGNAT'    => ['100.72.1.9'];
    }

    #[DataProvider('unusableUnifi')]
    public function testOtherwiseTheLookupIsUsed(string|null|false $unifi): void
    {
        $v = $this->make(null, $unifi, self::HOME_IP, lookup: self::HOME_IP, expect: ['deluge' => 'yes'])->check();

        $this->assertSame(self::HOME_IP, $v['wan_ip']);
        $this->assertTrue($v['wan_public']);
        $this->assertTrue($v['leak']);
    }

    /** @return iterable<string, array{string|null|false, string|null|false, string}> UniFi, lookup, why */
    public static function noHomeIp(): iterable
    {
        yield 'neither'                    => [false, false, 'no_home_ip'];
        yield 'both silent'                => [null, null, 'lookup_failed'];
        yield 'private, lookup off'        => ['192.168.1.20', false, 'home_private'];
        yield 'private, lookup failing'    => ['192.168.1.20', null, 'lookup_failed'];
    }

    #[DataProvider('noHomeIp')]
    public function testWithoutAHomeIpItSaysWhy(string|null|false $unifi, string|null|false $lookup, string $why): void
    {
        $v = $this->make(null, $unifi, '198.51.100.4', lookup: $lookup, expect: ['deluge' => 'yes'])->check();

        $this->assertSame('unverified', $v['state']);
        $this->assertSame(['deluge' => $why], $v['why']);
        $this->assertSame(['deluge' => '198.51.100.4'], $v['ips'], 'its own address is still known');
    }

    /** Prismarr behind the VPN: the lookup finds the VPN's address, and every client would look like a leak. */
    public function testALookupThatFindsTheVpnIsNotALeak(): void
    {
        $cache = new ArrayAdapter();
        $v = $this->make(self::UP, false, self::VPN_IP, lookup: self::VPN_IP, cache: $cache)->check();

        $this->assertNull($v['leak']);
        $this->assertSame('up', $v['state']);
        $this->assertNull($v['wan_ip']);
        $this->assertSame('home_is_vpn', $v['why']['deluge']);

        // Gluetun reconnects with another address; Deluge's peers still name the old one.
        $this->expire($cache, 'vpn_health.verdict.');
        $new = ['public_ip' => '192.208.14.200'] + self::UP;
        $v = $this->make($new, false, self::VPN_IP, lookup: '192.208.14.200', cache: $cache)->check();
        $this->assertNull($v['leak']);
        $this->assertSame('home_is_vpn', $v['why']['deluge']);
    }

    /**
     * Gluetun gives no address (login refused, say): the looked-up address may
     * be the VPN's, unless it was told apart from Gluetun's before.
     */
    public function testALookupThatCannotBeToldFromTheVpnProvesNothing(): void
    {
        $refused = ['ok' => false, 'error' => 'auth', 'http' => 401];
        $v = $this->make($refused, false, self::VPN_IP, lookup: self::VPN_IP)->check();
        $this->assertNull($v['leak']);
        $this->assertSame('down', $v['state']);

        $cache = new ArrayAdapter();
        $this->make(self::UP, false, self::HOME_IP, lookup: self::HOME_IP, cache: $cache)->check();
        $this->expire($cache, 'vpn_health.verdict.');
        $this->assertTrue($this->make($refused, false, self::HOME_IP, lookup: self::HOME_IP, cache: $cache)->check()['leak']);
    }

    /** Gluetun reports IPv6, the lookup is always IPv4: nobody can tell whether it is the VPN's. */
    public function testALookupIsNotTheHomeIpWhileGluetunReportsIpv6(): void
    {
        $v6 = ['public_ip' => '2001:db8::77'] + self::UP;
        $v  = $this->make($v6, false, self::VPN_IP, lookup: self::VPN_IP)->check();

        $this->assertNull($v['leak']);
        $this->assertSame('lookup_failed', $v['why']['deluge']);
    }

    /**
     * Prismarr behind Gluetun. Its login is refused at first, then it comes back
     * on another address while the lookup is still in the cache.
     */
    public function testALookupFromBeforeGluetunCouldBeReadIsAskedAgain(): void
    {
        $cache = new ArrayAdapter();
        $this->make(['ok' => false, 'error' => 'auth', 'http' => 401], false, self::VPN_IP, lookup: self::VPN_IP, cache: $cache)->check();

        $back = ['public_ip' => '192.208.14.200'] + self::UP;
        foreach ([$back, self::UP] as $gluetun) {
            $this->expire($cache, 'vpn_health.verdict.');
            $v = $this->make($gluetun, false, self::VPN_IP, lookup: $gluetun['public_ip'], cache: $cache)->check();
            $this->assertNull($v['leak']);
            $this->assertSame('home_is_vpn', $v['why_home']);
        }
    }

    // ── The home IP changes ─────────────────────────────────────────────────

    /** Peers can go on naming the old home address: that is no VPN. */
    public function testTheOldHomeIpIsNotAVpn(): void
    {
        $cache = new ArrayAdapter();
        $yes   = ['deluge' => 'yes'];
        $this->assertTrue($this->make(null, self::HOME_IP, self::HOME_IP, cache: $cache, expect: $yes)->check()['leak']);

        $this->expire($cache, 'vpn_health.verdict.');
        $v = $this->make(null, '203.0.113.99', self::HOME_IP, cache: $cache, expect: $yes)->check();
        $this->assertSame('unverified', $v['state']);
        $this->assertSame('old_home_ip', $v['why']['deluge']);

        $this->expire($cache, 'vpn_health.');
        $this->assertSame('clear', $this->make(null, '203.0.113.99', '198.51.100.4', cache: $cache, expect: $yes)->check()['state']);
    }

    /** The looked-up address is kept for a while: before "not using your home IP", ask again. */
    public function testALeakThatMovesWithTheHomeIpIsStillALeak(): void
    {
        $cache = new ArrayAdapter();
        $yes   = ['deluge' => 'yes'];
        $this->assertTrue($this->make(null, false, self::HOME_IP, lookup: self::HOME_IP, cache: $cache, expect: $yes)->check()['leak']);

        $this->expire($cache, 'vpn_health.verdict.');
        $this->expire($cache, 'vpn_health.client_ip.');
        $v = $this->make(null, false, '203.0.113.99', lookup: '203.0.113.99', cache: $cache, expect: $yes)->check();
        $this->assertTrue($v['leak']);
        $this->assertSame('203.0.113.99', $v['wan_ip']);
    }

    public function testAnAddressIsOnlyLookedUpAgainOnce(): void
    {
        $cache = new ArrayAdapter();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('clear', $this->make(null, false, '198.51.100.4', lookup: self::HOME_IP, cache: $cache, expect: ['deluge' => 'yes'])->check()['state']);
            $this->expire($cache, 'vpn_health.verdict.');
        }
        $this->assertSame(2, $this->lookups, 'the lookup itself, and once more for this new client address');
    }

    /** An address taken for the home one, then recognised as the VPN's, is forgotten. */
    public function testAnAddressRecognisedAsTheVpnIsForgotten(): void
    {
        $cache = new ArrayAdapter();
        // Gluetun's own answer still lags behind its reconnect.
        $this->make(['public_ip' => '192.208.14.200'] + self::UP, false, null, lookup: self::VPN_IP, cache: $cache)->check();

        foreach ([self::VPN_IP, null] as $lookup) {
            $this->expire($cache, 'vpn_health.verdict.');
            $this->expire($cache, 'vpn_health.home_ip_lookup');
            $v = $this->make(self::UP, false, self::VPN_IP, lookup: $lookup, cache: $cache)->check();
            $this->assertNull($v['leak']);
        }
    }

    /** Its listen port has nothing to do with Gluetun's forwarded one. */
    public function testNoPortCheckForADelugeOutsideTheVpn(): void
    {
        $this->assertFalse($this->make(self::UP, self::HOME_IP, null, 6881)->check()['port_sync']);
        $this->assertNull($this->make(self::UP, self::HOME_IP, null, 6881, expect: ['deluge' => 'no'])->check()['port_sync']);
    }

    /** From UniFi, the same address can only be the home one. */
    public function testTheSameAddressFromUnifiIsAGluetunLeak(): void
    {
        $this->assertSame('leak_gluetun', $this->make(['public_ip' => self::HOME_IP] + self::UP, self::HOME_IP, self::HOME_IP)->check()['reason']);
    }

    public function testARememberedLookupProvesALeakButNotItsAbsence(): void
    {
        $yes = ['deluge' => 'yes'];
        foreach ([[self::HOME_IP, true], ['198.51.100.4', null]] as [$delugeIp, $leak]) {
            $cache = new ArrayAdapter();
            $this->make(null, false, $delugeIp, lookup: self::HOME_IP, cache: $cache, expect: $yes)->check();
            $this->expire($cache, 'vpn_health.verdict.');
            $this->expire($cache, 'vpn_health.home_ip_lookup');

            $v = $this->make(null, false, $delugeIp, lookup: null, cache: $cache, expect: $yes)->check();
            $this->assertSame($leak, $v['leak']);
        }
    }

    /** UniFi moved behind another router: what it said before can show a leak, not rule one out. */
    public function testAnEarlierHomeIpNeverSaysNoLeakBehindAPrivateOne(): void
    {
        foreach ([[self::HOME_IP, true], ['198.51.100.4', null]] as [$delugeIp, $leak]) {
            $cache = new ArrayAdapter();
            $this->make(null, self::HOME_IP, $delugeIp, cache: $cache, expect: ['deluge' => 'yes'])->check();
            $this->expire($cache, 'vpn_health.verdict.');

            $v = $this->make(null, '192.168.1.20', $delugeIp, cache: $cache, expect: ['deluge' => 'yes'])->check();
            $this->assertSame($leak, $v['leak']);
            $this->assertSame($leak === true, $v['wan_public']);
        }
    }

    public function testAChangedSettingChangesTheVerdict(): void
    {
        $cache = new ArrayAdapter();
        $this->assertSame('leak', $this->make(self::UP, self::HOME_IP, self::HOME_IP, cache: $cache)->check()['state']);
        $this->assertSame('up', $this->make(self::UP, self::HOME_IP, self::HOME_IP, cache: $cache, expect: ['deluge' => 'no'])->check()['state']);
    }

    public function testCachedNeverComputesAVerdict(): void
    {
        $vpn = $this->make(self::UP);

        $this->assertNull($vpn->cached());
        $this->assertNull($vpn->cached(), 'the miss is not stored');
        $this->assertSame(0, $this->summaryCalls);
        $this->assertSame($vpn->check(), $vpn->cached());
        $this->assertNull($this->make(null)->cached());
    }

    /**
     * CacheInterface::get() waits (up to 30 s, not under the CLI) for another
     * request computing the same key, so a page render must not go through it.
     */
    public function testCachedNeverWaitsForARunningCheck(): void
    {
        $cache = new class extends ArrayAdapter {
            public int $gets = 0;

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                $this->gets++;
                return parent::get($key, $callback, $beta, $metadata);
            }
        };
        $vpn = $this->make(self::UP, cache: $cache);

        $this->assertNull($vpn->cached());
        $this->assertSame(0, $cache->gets);

        $verdict = $vpn->check();
        $gets    = $cache->gets;
        $this->assertSame($verdict, $vpn->cached());
        $this->assertSame($gets, $cache->gets);
    }

    public function testChipShape(): void
    {
        $chip = $this->make(self::UP, false, null, 6881)->chip();

        $this->assertSame('gluetun', $chip['id']);
        $this->assertSame('Gluetun', $chip['name']);
        $this->assertContains($chip['status'], ['up', 'slow', 'very_slow']);
        $this->assertNull($chip['note']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $chip['color']);
        // For the topbar's VPN alerts (base.html.twig vpnAlerts()).
        $this->assertFalse($chip['leak']);
        $this->assertSame(40517, $chip['forwardedPort']);
        $this->assertFalse($chip['portSync']);
    }

    public function testChipFlagsALeak(): void
    {
        $chip = $this->make(self::UP, self::HOME_IP, self::HOME_IP)->chip();

        $this->assertTrue($chip['leak']);
    }

    // ── leakFor(): the leak line on the Deluge / Usenet pages ───────────────

    public function testLeakForTheClientThatLeaks(): void
    {
        $vpn = $this->make(self::UP, self::HOME_IP, self::HOME_IP);
        $leak = $vpn->leakFor('deluge', $vpn->check());

        $this->assertSame('leak_deluge', $leak['reason']);
        $this->assertSame('vpn_card.leak_note_deluge', $leak['text']);
        $this->assertSame('vpn_card.leak_detail_deluge', $leak['hint'], 'no address in a tooltip: IPs are hidden');
    }

    /** SABnzbd leaking is the Usenet page's business, not Deluge's. */
    public function testNoLeakForAnotherClient(): void
    {
        $vpn = $this->make(self::UP, self::HOME_IP, false, null, self::HOME_IP);

        $this->assertNull($vpn->leakFor('deluge', $vpn->check()));
        $this->assertSame('leak_sabnzbd', $vpn->leakFor('sabnzbd', $vpn->check())['reason']);
    }

    /** Gluetun reporting the home IP affects every client behind it. */
    public function testGluetunLeakConcernsEveryClient(): void
    {
        $vpn = $this->make(['public_ip' => self::HOME_IP] + self::UP, self::HOME_IP);

        $this->assertSame('leak_gluetun', $vpn->leakFor('deluge', $vpn->check())['reason']);
        $this->assertSame('leak_gluetun', $vpn->leakFor('sabnzbd', $vpn->check())['reason']);
    }

    public function testNoLeakNoLine(): void
    {
        $vpn = $this->make(self::UP, self::HOME_IP, '192.208.14.180');
        $this->assertNull($vpn->leakFor('deluge', $vpn->check()));
        $this->assertNull($vpn->leakFor('deluge', null));
        $this->assertNull($this->make(null)->leakFor('deluge', null), 'not configured');
    }

    // ── diagnose(): the Settings "Test connection" button ───────────────────

    /** @return iterable<string, array{array<string, mixed>, array{ok: bool, category: string, http: ?int}}> */
    public static function diagnoses(): iterable
    {
        yield 'connected'        => [[], ['ok' => true, 'category' => 'ok', 'http' => 200]];
        yield 'status unknown'   => [['status' => null], ['ok' => true, 'category' => 'ok', 'http' => 200]];
        yield 'login refused'    => [['ok' => false, 'error' => 'auth', 'http' => 401, 'public_ip' => null], ['ok' => false, 'category' => 'auth', 'http' => 401]];
        yield 'forbidden'        => [['ok' => false, 'error' => 'auth', 'http' => 403, 'public_ip' => null], ['ok' => false, 'category' => 'auth', 'http' => 403]];
        yield 'unreachable'      => [['ok' => false, 'error' => 'unreachable', 'http' => null, 'public_ip' => null], ['ok' => false, 'category' => 'network', 'http' => null]];
        yield 'wrong path'       => [['ok' => false, 'error' => 'http', 'http' => 404, 'public_ip' => null], ['ok' => false, 'category' => 'not_found', 'http' => 404]];
        yield 'server error'     => [['ok' => false, 'error' => 'http', 'http' => 502, 'public_ip' => null], ['ok' => false, 'category' => 'server_error', 'http' => 502]];
        yield 'odd answer'       => [['ok' => false, 'error' => 'http', 'http' => 418, 'public_ip' => null], ['ok' => false, 'category' => 'unknown', 'http' => 418]];
        yield 'vpn not running'  => [['status' => 'stopped'], ['ok' => false, 'category' => 'vpn_stopped', 'http' => 200]];
    }

    /**
     * @param array<string, mixed> $summary
     * @param array{ok: bool, category: string, http: ?int} $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('diagnoses')]
    public function testDiagnose(array $summary, array $expected): void
    {
        $this->assertSame($expected, $this->make($summary + self::UP)->diagnose(null));
    }

    public function testDiagnoseProbesTheTypedValues(): void
    {
        // An IP literal: the SSRF guard resolves hostnames, and a made-up one
        // can take seconds to fail in CI (past an earlier test's time limit).
        $typed = ['gluetun_url' => 'http://192.0.2.20:8000', 'gluetun_user' => 'bob'];
        $this->make(self::UP)->diagnose($typed);

        $this->assertSame($typed, $this->overridesSeen);
    }

    /** Fresh every click: never the cached verdict. */
    public function testDiagnoseIsNotCached(): void
    {
        $vpn = $this->make(self::UP);
        $vpn->check();
        $vpn->diagnose(null);

        $this->assertSame(2, $this->summaryCalls);
    }

    /**
     * Security review: the typed URL goes through the same SSRF guard as
     * every other service's Test (HealthService::urlBlockedReason) and is
     * never probed when blocked.
     *
     * @return iterable<string, array{string}>
     */
    public static function blockedUrls(): iterable
    {
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'file scheme'    => ['file:///etc/passwd'];
        yield 'gopher'         => ['gopher://127.0.0.1:70/'];
        yield 'ipv6 link-local' => ['http://[fe80::1]:8000/'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blockedUrls')]
    public function testDiagnoseRefusesBlockedUrls(string $url): void
    {
        $vpn = $this->make(self::UP);

        $this->assertSame(['ok' => false, 'category' => 'network', 'http' => null], $vpn->diagnose(['gluetun_url' => $url]));
        $this->assertNull($this->overridesSeen, 'never probed');
        $this->assertSame(0, $this->summaryCalls);
    }

    public function testDiagnoseWithNothingConfiguredOrTyped(): void
    {
        $this->assertSame(['ok' => false, 'category' => 'unconfigured', 'http' => null], $this->make(null)->diagnose(null));
    }

    /**
     * Fork twins of two cases from upstream's HealthServiceGluetunTest (its
     * HealthService::diagnoseGluetun() is VpnHealth::diagnose() here; that
     * file was dropped in the 1.4.0 sync).
     */
    private function bare(GluetunClient $gluetun, ?string $savedUrl): VpnHealth
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(fn (string $k): ?string => $k === 'gluetun_url' ? $savedUrl : null);
        $gluetun->method('withOverrides')->willReturn($gluetun);

        return new VpnHealth(
            $gluetun, $config, $this->createMock(TranslatorInterface::class), new ArrayAdapter(),
            $this->createMock(UnifiClient::class), $this->createMock(DelugeClient::class), $this->createMock(SabnzbdClient::class),
        );
    }

    public function testDiagnoseATypedUrlIsEnoughWhenNothingIsSaved(): void
    {
        $gluetun = $this->createMock(GluetunClient::class);
        $gluetun->method('getSummary')->willReturn(self::UP);

        $this->assertSame(['ok' => true, 'category' => 'ok', 'http' => 200], $this->bare($gluetun, null)->diagnose(['gluetun_url' => 'http://192.0.2.10:8000']));
    }

    public function testDiagnoseTreatsAClientExceptionAsANetworkFailure(): void
    {
        $gluetun = $this->createMock(GluetunClient::class);
        $gluetun->method('getSummary')->willThrowException(new \RuntimeException('boom'));

        $this->assertSame(['ok' => false, 'category' => 'network', 'http' => null], $this->bare($gluetun, 'http://gluetun:8000')->diagnose(null));
    }
}
