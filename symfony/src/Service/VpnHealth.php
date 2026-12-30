<?php

namespace App\Service;

use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\UnifiClient;
use App\Service\Media\Usenet\SabnzbdClient;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * VPN verdict for the health chip (topbar + dashboard health card) and the
 * dashboard VPN tile: Gluetun's state, and a leak check that works with or
 * without Gluetun.
 *
 *  - state:  with Gluetun: up | degraded (Gluetun answers, VPN not running) |
 *            down (unreachable / login refused / HTTP error) | unverified
 *            (Gluetun answers but has no public IP yet) | leak
 *            without: clear (not on the home IP) | unverified | leak
 *  - leak:   the home WAN IP (from UniFi, or the optional online lookup)
 *            compared with every IP we can see from the outside: Gluetun's
 *            own, the one qBittorrent's and Deluge's peers see, and the one
 *            SABnzbd looks up from its own network. Gluetun's kill switch
 *            makes "Gluetun reports the home IP" rare; the common leak is a
 *            download client that isn't routed through the VPN at all, which
 *            only the clients' own view reveals. null = can't tell: no home
 *            IP, no IP to compare, or a home address the outside never sees
 *            (private or CGNAT: a router behind another router). `checked` and
 *            `unchecked` say who was really compared, `why` says why a client
 *            wasn't.
 *
 * Which clients count is the admin's choice (vpn_client_*): `yes`, `no`, or
 * `auto` = only when Gluetun is set up, so nobody without a VPN is warned.
 *
 * The verdict is cached briefly (topbar + dashboard poll it); the clients'
 * IPs longer, since SABnzbd looks its address up from an outside server.
 *
 * @phpstan-type Why 'no_home_ip'|'home_private'|'home_is_vpn'|'lookup_failed'|'old_home_ip'|'too_old'|'no_peer'|'offline'|'other_family'|'no_answer'
 * @phpstan-type Home array{ip: ?string, known: ?string, why: Why|null, looked_up: bool}
 * @phpstan-type Verdict array{gluetun: bool, state: string, reason: ?string, http: ?int, latencyMs: ?int, vpn: array<mixed>,
 *                              wan_ip: ?string, leak: ?bool, ips: array<string, ?string>, why: array<string, Why>, why_home: Why|null,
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

    private const CLIENT_NAMES = ['qbittorrent' => 'qBittorrent', 'deluge' => 'Deluge', 'sabnzbd' => 'SABnzbd'];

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
        private readonly ?QBittorrentClient $qbittorrent = null,
        private readonly ?HomeIpLookup $homeIp = null,
    ) {}

    public function hasGluetun(): bool
    {
        return ($this->config->get('gluetun_url') ?? '') !== '';
    }

    /** Is there anything to say about a VPN: Gluetun, or a client expected behind one. */
    public function isConfigured(): bool
    {
        if ($this->hasGluetun()) {
            return true;
        }
        foreach (array_keys(self::CLIENT_NAMES) as $client) {
            if ($this->isExpected($client)) {
                return true;
            }
        }
        return false;
    }

    /** Is this download client set up, and meant to be behind the VPN? */
    public function isExpected(string $client): bool
    {
        $service = match ($client) {
            'qbittorrent' => $this->qbittorrent,
            'deluge'      => $this->deluge,
            'sabnzbd'     => $this->sabnzbd,
            default       => null,
        };
        if ($service === null || !$this->serviceConfigured($client)) {
            return false;
        }
        return match ($this->config->get('vpn_client_' . $client)) {
            'yes'   => true,
            'no'    => false,
            default => $this->hasGluetun(), // auto
        };
    }

    /**
     * @return Verdict|null null when there is no VPN to check, see isConfigured()
     */
    public function check(): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }
        /** @var Verdict $verdict */
        $verdict = $this->cache->get('vpn_health.verdict.' . $this->identity(), function (ItemInterface $item): array {
            $item->expiresAfter(self::VERDICT_TTL);
            return $this->compute();
        });
        return $verdict;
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
     * The VPN row for HealthService::chips(), or null when not configured.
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
            'id'        => $v['gluetun'] ? 'gluetun' : 'vpn',
            'name'      => $v['gluetun'] ? 'Gluetun' : 'VPN',
            'status'    => match ($v['state']) {
                'clear'    => 'up',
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
     * @param 'qbittorrent'|'deluge'|'sabnzbd'|'nzbget' $client NZBGet can't report its IP: only Gluetun's own leak applies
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
        $who = self::CLIENT_NAMES[$client] ?? null;
        if (!$v['gluetun'] && $who !== null) {
            return ['reason' => $reason, 'text' => (string) $this->leakNote($reason),
                    'hint' => $this->translator->trans('vpn_card.leak_detail_client', ['{who}' => $who])];
        }
        return match ($reason) {
            'leak_qbittorrent' => ['reason' => 'leak_qbittorrent', 'text' => $this->translator->trans('vpn_card.leak_note_qbittorrent'),
                               'hint' => $this->translator->trans('vpn_card.leak_detail_qbittorrent')],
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
        if (!$this->hasGluetun() && !$typedUrl) {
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
     * @param Verdict $v
     */
    public function note(array $v): ?string
    {
        // Every client that leaks, not just the first one found.
        if ($v['leaks'] !== []) {
            return implode(' · ', array_filter(array_map(fn (string $who): ?string => $this->leakNote('leak_' . $who), $v['leaks'])));
        }
        if (!$v['gluetun']) {
            return $this->noteWithoutGluetun($v);
        }
        return match ($v['reason']) {
            null                => null,
            'auth'              => $this->translator->trans('vpn_card.error_auth'),
            'unreachable'       => $this->translator->trans('vpn_card.error_unreachable'),
            'vpn_stopped'       => $this->translator->trans('vpn_card.vpn_stopped', ['{status}' => (string) ($v['vpn']['status'] ?? '?')]),
            'unverified'        => $this->translator->trans('vpn_card.hint_unverified'),
            default             => str_replace('__CODE__', (string) ($v['http'] ?? ''), $this->translator->trans('vpn_card.error_http')),
        };
    }

    private function leakNote(string $reason): ?string
    {
        return match ($reason) {
            'leak_gluetun'     => $this->translator->trans('vpn_card.leak_note_gluetun'),
            'leak_qbittorrent' => $this->translator->trans('vpn_card.leak_note_qbittorrent'),
            'leak_deluge'      => $this->translator->trans('vpn_card.leak_note_deluge'),
            'leak_sabnzbd'     => $this->translator->trans('vpn_card.leak_note_sabnzbd'),
            default            => null,
        };
    }

    /** @param Verdict $v */
    private function noteWithoutGluetun(array $v): ?string
    {
        if ($v['state'] === 'clear') {
            return $v['unchecked'] === [] ? null
                : $this->translator->trans('vpn_card.leak_unchecked', ['{who}' => implode(', ', $this->names($v['unchecked']))]);
        }
        return implode(' ', array_unique(array_map($this->whyText(...), array_values($v['why'])))) ?: null;
    }

    /**
     * Why a client could not be checked, in words.
     *
     * @param Why $why
     */
    public function whyText(string $why): string
    {
        return match ($why) {
            'no_home_ip'   => $this->translator->trans('vpn_card.why_no_home_ip'),
            'home_private' => $this->translator->trans('vpn_card.why_home_private'),
            'home_is_vpn'  => $this->translator->trans('vpn_card.why_home_is_vpn'),
            'lookup_failed' => $this->translator->trans('vpn_card.why_lookup_failed'),
            'old_home_ip'  => $this->translator->trans('vpn_card.why_old_home_ip'),
            'too_old'      => $this->translator->trans('vpn_card.why_too_old'),
            'no_peer'      => $this->translator->trans('vpn_card.why_no_peer'),
            'offline'      => $this->translator->trans('vpn_card.why_offline'),
            'other_family' => $this->translator->trans('vpn_card.why_other_family'),
            'no_answer'    => $this->translator->trans('vpn_card.why_no_answer'),
        };
    }

    /**
     * @param list<string> $clients
     * @return list<string>
     */
    private function names(array $clients): array
    {
        return array_map(static fn (string $c): string => self::CLIENT_NAMES[$c] ?? 'Gluetun', $clients);
    }

    /** Every setting the verdict depends on: changing one must not show the old verdict. */
    private function identity(): string
    {
        $values = [];
        foreach (['gluetun_url', 'vpn_client_qbittorrent', 'vpn_client_deluge', 'vpn_client_sabnzbd', 'vpn_home_ip_lookup'] as $key) {
            $values[] = (string) $this->config->get($key);
        }
        return hash('xxh128', implode("\n", $values));
    }

    /** @return Verdict */
    private function compute(): array
    {
        $gluetun   = $this->hasGluetun();
        $vpn       = [];
        $latencyMs = null;
        if ($gluetun) {
            $start = hrtime(true);
            try {
                $vpn = $this->gluetun->getSummary();
            } catch (\Throwable) {
                $vpn = ['ok' => false, 'error' => 'unreachable', 'http' => null];
            }
            $latencyMs = (int) round((hrtime(true) - $start) / 1e6);
        }
        $vpnIp = self::validIp($vpn['public_ip'] ?? null);

        // With a `why`, `known` is an earlier home address: it can still show a
        // leak, but no longer that there is none (it may have changed since).
        $home    = $this->home($vpnIp);
        $clients = $this->clientIps($home['known']);
        if ($home['looked_up'] && $this->hasNewAddress($clients, $home['ip'])) {
            // The lookup can be 15 minutes old, and the home address may have
            // changed since: a client on the new one must not pass for a VPN.
            $home    = $this->home($vpnIp, true);
            $clients = $this->clientIps($home['known']);
            $this->rememberAddresses($clients, $home['ip']);
        }
        ['ip' => $wan, 'known' => $known, 'why' => $whyHome] = $home;
        $wanPublic = $known !== null && self::isPublicIp($known);
        $previous  = $this->remembered('vpn_health.previous_home');
        $seen      = ($gluetun ? ['gluetun' => ['ip' => $vpnIp, 'why' => null]] : []) + $clients;

        // Leak: any outside view of us that equals the home connection.
        $leaks = $checked = $unchecked = [];
        /** @var array<string, Why> $why */
        $why = [];
        foreach ($seen as $who => ['ip' => $ip, 'why' => $whyClient]) {
            $same = $ip === null || !$wanPublic ? null : self::sameConnection($ip, $known);
            // Peers can go on naming the home address of before a change.
            $old  = $ip !== null && $ip === $previous;
            // An address that may be out of date proves a leak, not its absence.
            if ($same === true || ($same === false && $whyHome === null && $whyClient === null && !$old)) {
                $checked[] = $who;
                if ($same) {
                    $leaks[] = $who;
                }
                continue;
            }
            if ($wanPublic) {
                $unchecked[] = $who;
            }
            if ($who !== 'gluetun') {
                $why[$who] = $whyClient ?? $whyHome ?? ($old ? 'old_home_ip' : 'other_family');
            }
        }
        // Gluetun on the home IP takes every client behind it along: one cause.
        if (in_array('gluetun', $leaks, true)) {
            $leaks = ['gluetun'];
        }
        $leak = $leaks !== [] ? true : ($checked !== [] ? false : null);

        [$state, $reason] = match (true) {
            $leak === true => ['leak', 'leak_' . $leaks[0]],
            !$gluetun      => $leak === false ? ['clear', null] : ['unverified', 'unverified'],
            default        => match (GluetunClient::stateOf($vpn)) {
                'error'      => ['down', is_string($vpn['error'] ?? null) ? $vpn['error'] : 'unreachable'],
                'stopped'    => ['degraded', 'vpn_stopped'],
                'unverified' => ['unverified', 'unverified'],
                'connected'  => ['up', null],
            },
        };

        // Only means something next to Gluetun's forwarded port.
        $delugePort = null;
        if ($gluetun && $this->isExpected('deluge')) {
            try {
                $delugePort = $this->deluge?->getListenPort();
            } catch (\Throwable) {
            }
        }
        $forwarded = $vpn['forwarded_port'] ?? null;

        return [
            'gluetun'     => $gluetun,
            'state'       => $state,
            'reason'      => $reason,
            'http'        => is_int($vpn['http'] ?? null) ? $vpn['http'] : null,
            'latencyMs'   => $latencyMs,
            'vpn'         => $vpn,
            'wan_ip'      => $leak === true ? $known : $wan,
            'leak'        => $leak,
            'wan_public'  => $wanPublic && ($whyHome === null || $leak === true),
            'leaks'       => $leaks,
            'checked'     => $checked,
            'unchecked'   => $unchecked,
            'why'         => $why,
            'why_home'    => $whyHome,
            'ips'         => array_map(static fn (array $s): ?string => $s['ip'], array_diff_key($seen, ['gluetun' => true])),
            'deluge_port' => $delugePort,
            'port_sync'   => $forwarded !== null && $delugePort !== null ? $forwarded === $delugePort : null,
        ];
    }

    /**
     * The home address: UniFi's when it is a public one, otherwise the online
     * lookup's. `known` is `ip`, or else the last one we had; `why` says why
     * there is nothing current to compare with.
     *
     * @param bool $refresh don't settle for a looked-up address from the cache
     * @return Home
     */
    private function home(?string $vpnIp, bool $refresh = false): array
    {
        $unifi = $this->unifiWanIp();
        if ($unifi !== null && self::isPublicIp($unifi)) {
            return $this->acceptHome('vpn_health.last_wan', $unifi, false);
        }

        $why = $unifi !== null ? 'home_private' : 'no_home_ip';
        if ($this->homeIp?->isEnabled() === true) {
            $why = 'lookup_failed';
            try {
                $ip = $refresh ? $this->homeIp->refresh($vpnIp) : $this->homeIp->get($vpnIp);
            } catch (\Throwable) {
                $ip = null;
            }
            if ($ip !== null && $ip === $vpnIp) {
                // Prismarr itself is behind the VPN, so nothing looked up before counts either.
                $why = 'home_is_vpn';
                $this->cache->delete('vpn_health.last_lookup');
                $this->cache->delete('vpn_health.previous_home');
            } elseif ($ip !== null && self::isPublicIp($ip) && $this->isNotTheVpn($ip, $vpnIp)) {
                return $this->acceptHome('vpn_health.last_lookup', $ip, true);
            }
        }
        return ['ip' => $unifi, 'known' => $this->lastHomeIp() ?? $unifi, 'why' => $why, 'looked_up' => false];
    }

    /**
     * Prismarr may be behind the VPN itself, so with Gluetun a looked-up
     * address needs an IPv4 one from Gluetun to tell it from, or must have been
     * told apart before.
     */
    private function isNotTheVpn(string $ip, ?string $vpnIp): bool
    {
        if (!$this->hasGluetun() || $this->remembered('vpn_health.last_lookup') === $ip) {
            return true;
        }
        return $vpnIp !== null && self::sameConnection($ip, $vpnIp) === false;
    }

    /** @return Home */
    private function acceptHome(string $lastKey, string $ip, bool $lookedUp): array
    {
        $last = $this->remembered($lastKey);
        if ($last !== null && $last !== $ip) {
            $this->remember('vpn_health.previous_home', $last, self::LAST_WAN_TTL);
        }
        $this->remember($lastKey, $ip, self::LAST_WAN_TTL);
        return ['ip' => $ip, 'known' => $ip, 'why' => null, 'looked_up' => $lookedUp];
    }

    /**
     * Does a client report an address other than home that no lookup has been
     * made for yet?
     *
     * @param array<string, array{ip: ?string, why: Why|null}> $clients
     */
    private function hasNewAddress(array $clients, ?string $home): bool
    {
        foreach ($clients as $who => ['ip' => $ip]) {
            if ($ip !== null && $ip !== $home && $this->remembered('vpn_health.looked_up_for.' . $who) !== $ip . ' ' . $home) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, array{ip: ?string, why: Why|null}> $clients */
    private function rememberAddresses(array $clients, ?string $home): void
    {
        foreach ($clients as $who => ['ip' => $ip]) {
            if ($ip !== null && $home !== null) {
                $this->remember('vpn_health.looked_up_for.' . $who, $ip . ' ' . $home, self::LAST_WAN_TTL);
            }
        }
    }

    /** Home WAN IP from UniFi (null without UniFi, or when it doesn't say). */
    private function unifiWanIp(): ?string
    {
        try {
            return self::validIp($this->unifi?->overview()['wan']['ip'] ?? null);
        } catch (\Throwable) {
            return null;
        }
    }

    private function lastHomeIp(): ?string
    {
        return ($this->serviceConfigured('unifi') ? $this->remembered('vpn_health.last_wan') : null)
            ?? ($this->homeIp?->isEnabled() === true ? $this->remembered('vpn_health.last_lookup') : null);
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
     * What each client meant to be behind the VPN sees as its own address, or
     * why it can't say (`offline` comes with its last one).
     *
     * @return array<'qbittorrent'|'deluge'|'sabnzbd', array{ip: ?string, why: Why|null}>
     */
    private function clientIps(?string $wan): array
    {
        $ips = [];
        if ($this->isExpected('qbittorrent')) {
            $ips['qbittorrent'] = $this->clientIp('qbittorrent', fn (): array => self::qbittorrentIp($this->qbittorrent?->getExternalAddress()), $wan);
        }
        if ($this->isExpected('deluge')) {
            $ips['deluge'] = $this->clientIp('deluge', fn (): array => self::plainIp($this->deluge?->getExternalIp()), $wan);
        }
        if ($this->isExpected('sabnzbd')) {
            $ips['sabnzbd'] = $this->clientIp('sabnzbd', fn (): array => self::plainIp($this->sabnzbd?->getPublicIp()), $wan);
        }
        return $ips;
    }

    /** @return array{ip: ?string, why: Why|null} */
    private static function plainIp(?string $ip): array
    {
        return ['ip' => $ip, 'why' => $ip === null ? 'no_answer' : null];
    }

    /**
     * @param array{ip: ?string, supported: bool, connected: bool}|null $answer
     * @return array{ip: ?string, why: Why|null}
     */
    private static function qbittorrentIp(?array $answer): array
    {
        return ['ip' => $answer['ip'] ?? null, 'why' => match (true) {
            $answer === null       => 'no_answer',
            !$answer['supported']  => 'too_old',
            $answer['ip'] === null => 'no_peer',
            !$answer['connected']  => 'offline',
            default                => null,
        }];
    }

    /**
     * @param callable(): array{ip: ?string, why: Why|null} $lookup
     * @return array{ip: ?string, why: Why|null}
     */
    private function clientIp(string $who, callable $lookup, ?string $wan): array
    {
        $lastKey = 'vpn_health.last_ip.' . $who;
        // Per home address: after a change, an older answer proves nothing.
        $key = 'vpn_health.client_ip.v2.' . $who . '.' . hash('xxh128', (string) $wan);
        $retry = $who === 'sabnzbd' ? self::SAB_IP_RETRY_TTL : self::CLIENT_IP_RETRY_TTL;
        /** @var array{ip: ?string, why: Why|null} $seen */
        $seen = $this->cache->get($key, function (ItemInterface $item) use ($lookup, $lastKey, $retry): array {
            try {
                $seen = $lookup();
            } catch (\Throwable) {
                $seen = ['ip' => null, 'why' => 'no_answer'];
            }
            $item->expiresAfter($seen['why'] !== null ? $retry : self::CLIENT_IP_TTL);
            if ($seen['ip'] !== null) {
                $this->remember($lastKey, $seen['ip'], self::LAST_IP_TTL);
            }
            return $seen;
        });
        if ($seen['ip'] !== null || $wan === null) {
            return $seen;
        }
        // One lookup that failed is no proof that a leak is over.
        $last = $this->remembered($lastKey);
        return $last === $wan ? ['ip' => $last, 'why' => null] : $seen;
    }

    /** Configured and not switched off in Settings (same rule as HealthService::isConfigured). */
    private function serviceConfigured(string $service): bool
    {
        return ($this->config->get($service . '_url') ?? '') !== ''
            && $this->config->get($service . '_enabled') !== '0';
    }
}
