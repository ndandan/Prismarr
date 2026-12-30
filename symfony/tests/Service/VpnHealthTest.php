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

    /** @var array<string, ?string>|null what diagnose() handed GluetunClient::withOverrides() */
    private ?array $overridesSeen = null;

    /**
     * @param array<string, mixed>|null $summary  null = Gluetun not configured
     * @param string|null|false         $wanIp    false = UniFi not configured
     * @param string|null|false         $delugeIp false = Deluge not configured
     * @param string|null|false         $sabIp    false = SABnzbd not configured
     */
    private function make(?array $summary, string|null|false $wanIp = false, string|null|false $delugeIp = false, ?int $delugePort = null, string|null|false $sabIp = false, ?ArrayAdapter $cache = null): VpnHealth
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(fn (string $k): ?string => match ($k) {
            'gluetun_url' => $summary === null ? null : 'http://gluetun:8000',
            'deluge_url'  => $delugeIp === false ? null : 'http://deluge:8112',
            'sabnzbd_url' => $sabIp === false ? null : 'http://sab:8080',
            'unifi_url'   => $wanIp === false ? null : 'https://unifi',
            'unifi_api_key' => $wanIp === false ? null : 'k',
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

        return new VpnHealth($gluetun, $config, $translator, $cache ?? new ArrayAdapter(), $unifi, $deluge, $sab);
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
        $keys = array_values(array_filter(array_keys($expiries), static fn ($k): bool => str_starts_with((string) $k, 'vpn_health.client_ip.deluge')));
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
