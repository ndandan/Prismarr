<?php

namespace App\Service;

use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\UnifiClient;
use App\Service\Media\Usenet\SabnzbdClient;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Gluetun verdict for the health chip (topbar + dashboard health card) and
 * the dashboard VPN tile.
 *
 *  - state:  up | degraded (Gluetun answers, VPN not running) | down
 *            (unreachable / login refused / HTTP error) | unverified (Gluetun
 *            answers but has no public IP yet) | leak
 *  - leak:   the home WAN IP (from UniFi) compared with every IP we can see
 *            from the outside: Gluetun's own, the one Deluge's peers see, and
 *            the one SABnzbd looks up from its own network. Gluetun's kill
 *            switch makes "Gluetun reports the home IP" rare; the common leak
 *            is a download client that isn't routed through Gluetun at all,
 *            which only the clients' own view reveals. null = can't tell: no
 *            UniFi, no IP to compare, or a home address the outside never sees
 *            (private or CGNAT: a router behind another router). `checked` and
 *            `unchecked` say who was really compared.
 *
 * The verdict is cached briefly (topbar + dashboard poll it); the clients'
 * IPs longer, since SABnzbd looks its address up from an outside server.
 *
 * @phpstan-type Verdict array{state: string, reason: ?string, http: ?int, latencyMs: ?int, vpn: array<mixed>,
 *                              wan_ip: ?string, leak: ?bool, deluge_ip: ?string, sabnzbd_ip: ?string,
 *                              deluge_port: ?int, port_sync: ?bool, wan_public: bool,
 *                              leaks: list<string>, checked: list<string>, unchecked: list<string>}
 */
class VpnHealth
{
    private const VERDICT_TTL   = 10;
    private const CLIENT_IP_TTL = 300;
    /** A lookup that failed is tried again soon, not after CLIENT_IP_TTL. */
    private const CLIENT_IP_RETRY_TTL = 30;
    /** How long a client that stops answering is still taken to be where it was last seen. */
    private const LAST_IP_TTL = 600;
    /** SABnzbd looks its address up online: ask less often when that fails. */
    private const SAB_IP_RETRY_TTL = 120;
    /** How long the last home address can still prove a leak while UniFi is silent. */
    private const LAST_WAN_TTL = 86400;

    /** Chip colour: the VPN cards' teal. */
    private const COLOR = '#14b8a6';

    public function __construct(
        private readonly GluetunClient $gluetun,
        private readonly ConfigService $config,
        private readonly TranslatorInterface $translator,
        private readonly CacheInterface $cache,
        private readonly ?UnifiClient $unifi = null,
        private readonly ?DelugeClient $deluge = null,
        private readonly ?SabnzbdClient $sabnzbd = null,
    ) {}

    public function isConfigured(): bool
    {
        return ($this->config->get('gluetun_url') ?? '') !== '';
    }

    /**
     * @return Verdict|null null when Gluetun is not configured
     */
    public function check(): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }
        return $this->cache->get('vpn_health.verdict.' . $this->identity(), function (ItemInterface $item): array {
            $item->expiresAfter(self::VERDICT_TTL);
            return $this->compute();
        });
    }

    /**
     * The verdict if one is already cached, never computing it: for page
     * renders, which don't wait for the clients or an outside lookup.
     * Read as a plain item: CacheInterface::get() would wait for another
     * request that is computing it (LockRegistry, up to 30 s).
     *
     * @return Verdict|null
     */
    public function cached(): ?array
    {
        if (!$this->isConfigured() || !$this->cache instanceof CacheItemPoolInterface) {
            return null;
        }
        $item = $this->cache->getItem('vpn_health.verdict.' . $this->identity());
        /** @var Verdict|null $verdict stored by check() */
        $verdict = $item->isHit() ? $item->get() : null;
        return $verdict;
    }

    /**
     * The Gluetun row for HealthService::chips(), or null when not configured.
     *
     * @return array{id: string, name: string, status: string, latencyMs: ?int, color: string, note: ?string,
     *               leak: bool, forwardedPort: ?int, portSync: ?bool}|null
     */
    public function chip(): ?array
    {
        $v = $this->check();
        if ($v === null) {
            return null;
        }
        $up = $v['state'] === 'up';
        return [
            'id'        => 'gluetun',
            'name'      => 'Gluetun',
            'status'    => match ($v['state']) {
                'up'       => HealthService::classifyLatency($v['latencyMs'] ?? 0),
                'degraded' => 'degraded',
                'unverified' => 'unknown', // neutral: not counted, raises no alert
                default    => 'down', // down, leak
            },
            'latencyMs' => $up ? $v['latencyMs'] : null,
            'color'     => self::COLOR,
            'note'      => $this->note($v),
            // For the topbar's VPN alerts (base.html.twig vpnAlerts()).
            'leak'          => $v['leak'] === true,
            'forwardedPort' => is_int($v['vpn']['forwarded_port'] ?? null) ? $v['vpn']['forwarded_port'] : null,
            'portSync'      => $v['port_sync'],
        ];
    }

    /**
     * The leak that concerns one download client's page: that client leaking,
     * or Gluetun itself reporting the home IP (which affects every client
     * behind it). Null when there's none (or no verdict).
     *
     * @param 'qbittorrent'|'deluge'|'sabnzbd'|'nzbget' $client NZBGet can't report its IP: only Gluetun's own leak
     *                                                          applies (qBittorrent: not checked yet)
     * @param Verdict|null $v from check() or cached()
     * @return array{reason: string, text: string, hint: string}|null
     */
    public function leakFor(string $client, ?array $v): ?array
    {
        if ($v === null) {
            return null;
        }
        $reason = match (true) {
            in_array('gluetun', $v['leaks'], true) => 'leak_gluetun',
            in_array($client, $v['leaks'], true)   => 'leak_' . $client,
            default                                => null,
        };
        if ($reason === null) {
            return null;
        }
        return match ($reason) {
            'leak_deluge'  => ['reason' => 'leak_deluge', 'text' => $this->translator->trans('vpn_card.leak_note_deluge'),
                               'hint' => $this->translator->trans('vpn_card.leak_detail_deluge')],
            'leak_sabnzbd' => ['reason' => 'leak_sabnzbd', 'text' => $this->translator->trans('vpn_card.leak_note_sabnzbd'),
                               'hint' => $this->translator->trans('vpn_card.leak_detail_sabnzbd')],
            default        => ['reason' => 'leak_gluetun', 'text' => $this->translator->trans('vpn_card.leak_note_gluetun'),
                               'hint' => $this->translator->trans('vpn_card.leak_detail_gluetun')],
        };
    }

    /**
     * The Settings "Test connection" result for Gluetun, in HealthService::
     * diagnose()'s shape. Probes fresh (never the cached verdict), with the
     * typed values when given. A Gluetun that answers but whose VPN isn't
     * running is reported as such, not as "connected".
     *
     * @param array<string, ?string>|null $overrides
     * @return array{ok: bool, category: string, http: ?int}
     */
    public function diagnose(?array $overrides): array
    {
        $typedUrl = ($overrides['gluetun_url'] ?? '') !== '';
        if (!$this->isConfigured() && !$typedUrl) {
            return ['ok' => false, 'category' => 'unconfigured', 'http' => null];
        }
        // Same SSRF guard as every other service's Test (HealthService::httpProbe):
        // HTTP(S) only, no link-local / cloud-metadata targets. Never probed if blocked.
        if ($typedUrl && HealthService::urlBlockedReason(trim((string) $overrides['gluetun_url'])) !== null) {
            return ['ok' => false, 'category' => 'network', 'http' => null];
        }
        $client = $overrides !== null ? $this->gluetun->withOverrides($overrides) : $this->gluetun;
        try {
            $vpn = $client->getSummary();
        } catch (\Throwable) {
            return ['ok' => false, 'category' => 'network', 'http' => null];
        }

        $http = is_int($vpn['http'] ?? null) ? $vpn['http'] : null;
        if (!($vpn['ok'] ?? false)) {
            $category = match (true) {
                ($vpn['error'] ?? null) === 'auth'        => 'auth',
                ($vpn['error'] ?? null) === 'unreachable' => 'network',
                $http === 404                             => 'not_found',
                $http !== null && $http >= 500            => 'server_error',
                default                                   => 'unknown',
            };
            return ['ok' => false, 'category' => $category, 'http' => $http];
        }

        $status = $vpn['status'] ?? null;
        if (is_string($status) && $status !== 'running') {
            return ['ok' => false, 'category' => 'vpn_stopped', 'http' => 200];
        }
        return ['ok' => true, 'category' => 'ok', 'http' => 200];
    }

    /**
     * Short reason for the chip (null when all is well).
     *
     * @param array{reason: ?string, http: ?int, vpn: array<mixed>, leaks?: list<string>} $v
     */
    public function note(array $v): ?string
    {
        // Every client that leaks, not just the first one found.
        $leaks = $v['leaks'] ?? [];
        if (count($leaks) > 1) {
            return implode(' · ', array_map(fn (string $who): string => (string) $this->note(['reason' => 'leak_' . $who, 'http' => null, 'vpn' => []]), $leaks));
        }
        return match ($v['reason']) {
            null                => null,
            'auth'              => $this->translator->trans('vpn_card.error_auth'),
            'unreachable'       => $this->translator->trans('vpn_card.error_unreachable'),
            'vpn_stopped'       => $this->translator->trans('vpn_card.vpn_stopped', ['{status}' => (string) ($v['vpn']['status'] ?? '?')]),
            'unverified'        => $this->translator->trans('vpn_card.hint_unverified'),
            'leak_gluetun'      => $this->translator->trans('vpn_card.leak_note_gluetun'),
            'leak_deluge'       => $this->translator->trans('vpn_card.leak_note_deluge'),
            'leak_sabnzbd'      => $this->translator->trans('vpn_card.leak_note_sabnzbd'),
            default             => str_replace('__CODE__', (string) ($v['http'] ?? ''), $this->translator->trans('vpn_card.error_http')),
        };
    }

    private function identity(): string
    {
        return hash('xxh128', (string) $this->config->get('gluetun_url'));
    }

    /** @return Verdict */
    private function compute(): array
    {
        $start = hrtime(true);
        try {
            $vpn = $this->gluetun->getSummary();
        } catch (\Throwable) {
            $vpn = ['ok' => false, 'error' => 'unreachable', 'http' => null];
        }
        $latencyMs = (int) round((hrtime(true) - $start) / 1e6);

        $wan       = $this->wanIp();
        // UniFi silent: its last address can still show a leak, but no longer
        // that there is none (it may have changed since).
        $known     = $wan ?? $this->lastWanIp();
        $wanPublic = $known !== null && self::isPublicIp($known);
        $seen      = ['gluetun' => self::validIp($vpn['public_ip'] ?? null)] + $this->clientIps($known);

        // Leak: any outside view of us that equals the home connection.
        $leaks = $checked = $unchecked = [];
        if ($known !== null && $wanPublic) {
            foreach ($seen as $who => $ip) {
                $same = $ip === null ? null : self::sameConnection($ip, $known);
                if ($same === null || ($wan === null && !$same)) {
                    $unchecked[] = $who;
                    continue;
                }
                $checked[] = $who;
                if ($same) {
                    $leaks[] = $who;
                }
            }
        }
        // Gluetun on the home IP takes every client behind it along: one cause.
        if (in_array('gluetun', $leaks, true)) {
            $leaks = ['gluetun'];
        }
        $leak = $leaks !== [] ? true : ($checked !== [] ? false : null);

        [$state, $reason] = $leak === true ? ['leak', 'leak_' . $leaks[0]] : match (GluetunClient::stateOf($vpn)) {
            'error'      => ['down', is_string($vpn['error'] ?? null) ? $vpn['error'] : 'unreachable'],
            'stopped'    => ['degraded', 'vpn_stopped'],
            'unverified' => ['unverified', 'unverified'],
            'connected'  => ['up', null],
        };

        $delugePort = null;
        if ($this->delugeConfigured()) {
            try {
                $delugePort = $this->deluge?->getListenPort();
            } catch (\Throwable) {
            }
        }
        $forwarded = $vpn['forwarded_port'] ?? null;

        return [
            'state'       => $state,
            'reason'      => $reason,
            'http'        => is_int($vpn['http'] ?? null) ? $vpn['http'] : null,
            'latencyMs'   => $latencyMs,
            'vpn'         => $vpn,
            'wan_ip'      => $leak === true ? $known : $wan,
            'leak'        => $leak,
            'wan_public'  => $wanPublic && ($wan !== null || $leak === true),
            'leaks'       => $leaks,
            'checked'     => $checked,
            'unchecked'   => $unchecked,
            'deluge_ip'   => $seen['deluge'] ?? null,
            'sabnzbd_ip'  => $seen['sabnzbd'] ?? null,
            'deluge_port' => $delugePort,
            'port_sync'   => $forwarded !== null && $delugePort !== null ? $forwarded === $delugePort : null,
        ];
    }

    /** Home WAN IP from UniFi (null without UniFi, or when it doesn't say). */
    private function wanIp(): ?string
    {
        try {
            $ip = $this->unifi?->overview()['wan']['ip'] ?? null;
        } catch (\Throwable) {
            return null;
        }
        $ip = self::validIp($ip);
        if ($ip !== null) {
            $this->remember('vpn_health.last_wan', $ip, self::LAST_WAN_TTL);
        }
        return $ip;
    }

    private function lastWanIp(): ?string
    {
        return $this->serviceConfigured('unifi') ? $this->remembered('vpn_health.last_wan') : null;
    }

    private function remember(string $key, string $value, int $ttl): void
    {
        // INF: always recompute, i.e. overwrite what was stored.
        $this->cache->get($key, static function (ItemInterface $item) use ($value, $ttl): string {
            $item->expiresAfter($ttl);
            return $value;
        }, \INF);
    }

    private function remembered(string $key): ?string
    {
        /** @var ?string $value stored by remember(), maybe in an earlier request */
        $value = $this->cache->get($key, static function (ItemInterface $item, bool &$save): ?string {
            $save = false;
            return null;
        });
        return $value;
    }

    private static function validIp(mixed $ip): ?string
    {
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /** False for addresses the internet never sees: private, reserved and CGNAT (100.64.0.0/10). */
    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $long = ip2long($ip);
        return $long === false || ($long & 0xFFC00000) !== 0x64400000;
    }

    /**
     * Is this the home connection? Null when the two can't be compared: IPv4
     * against IPv6, or two different IPv6 addresses (every device at home has
     * its own, so a different one is no proof of a VPN).
     */
    private static function sameConnection(string $ip, string $wan): ?bool
    {
        $a = (string) inet_pton($ip);
        $b = (string) inet_pton($wan);
        if ($a === $b) {
            return true;
        }
        return strlen($a) === 4 && strlen($b) === 4 ? false : null;
    }

    /**
     * What each configured download client sees as its own address, null when
     * it didn't say.
     *
     * @return array<'deluge'|'sabnzbd', ?string>
     */
    private function clientIps(?string $wan): array
    {
        $ips = [];
        if ($this->delugeConfigured()) {
            $ips['deluge'] = $this->clientIp('deluge', fn (): ?string => $this->deluge?->getExternalIp(), $wan);
        }
        if ($this->sabnzbd !== null && $this->serviceConfigured('sabnzbd')) {
            $ips['sabnzbd'] = $this->clientIp('sabnzbd', fn (): ?string => $this->sabnzbd->getPublicIp(), $wan);
        }
        return $ips;
    }

    /** @param callable(): ?string $lookup */
    private function clientIp(string $who, callable $lookup, ?string $wan): ?string
    {
        $lastKey = 'vpn_health.last_ip.' . $who;
        // Per home address: after a change, an older answer proves nothing.
        $key = 'vpn_health.client_ip.' . $who . '.' . hash('xxh128', (string) $wan);
        $retry = $who === 'sabnzbd' ? self::SAB_IP_RETRY_TTL : self::CLIENT_IP_RETRY_TTL;
        $ip = $this->cache->get($key, function (ItemInterface $item) use ($lookup, $lastKey, $retry): ?string {
            try {
                $ip = $lookup();
            } catch (\Throwable) {
                $ip = null;
            }
            $item->expiresAfter($ip === null ? $retry : self::CLIENT_IP_TTL);
            if ($ip !== null) {
                $this->remember($lastKey, $ip, self::LAST_IP_TTL);
            }
            return $ip;
        });
        if ($ip !== null || $wan === null) {
            return $ip;
        }
        // One lookup that failed is no proof that a leak is over.
        $last = $this->remembered($lastKey);
        return $last === $wan ? $last : null;
    }

    private function delugeConfigured(): bool
    {
        return $this->deluge !== null && $this->serviceConfigured('deluge');
    }

    /** Configured and not switched off in Settings (same rule as HealthService::isConfigured). */
    private function serviceConfigured(string $service): bool
    {
        return ($this->config->get($service . '_url') ?? '') !== ''
            && $this->config->get($service . '_enabled') !== '0';
    }
}
