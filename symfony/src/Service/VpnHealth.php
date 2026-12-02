<?php

namespace App\Service;

use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\UnifiClient;
use App\Service\Media\Usenet\SabnzbdClient;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Gluetun verdict for the health chip (topbar + dashboard health card) and
 * the dashboard VPN tile.
 *
 *  - state:  up | degraded (Gluetun answers, VPN not running) | down (no
 *            public IP: unreachable / login refused / HTTP error) | leak
 *  - leak:   the home WAN IP (from UniFi) compared with every IP we can see
 *            from the outside: Gluetun's own, the one Deluge's peers see, and
 *            the one SABnzbd looks up from its own network. Gluetun's kill
 *            switch makes "Gluetun reports the home IP" rare; the common leak
 *            is a download client that isn't routed through Gluetun at all,
 *            which only the clients' own view reveals. null = can't tell (no
 *            UniFi, or no IP to compare).
 *
 * The verdict is cached briefly (topbar + dashboard poll it); the clients'
 * IPs longer, since SABnzbd looks its address up from an outside server.
 *
 * @phpstan-type Verdict array{state: string, reason: ?string, http: ?int, latencyMs: ?int, vpn: array<mixed>,
 *                              wan_ip: ?string, leak: ?bool, deluge_ip: ?string, sabnzbd_ip: ?string,
 *                              deluge_port: ?int, port_sync: ?bool}
 */
class VpnHealth
{
    private const VERDICT_TTL   = 10;
    private const CLIENT_IP_TTL = 300;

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
     * @param 'deluge'|'sabnzbd'|'nzbget' $client NZBGet can't report its IP: only Gluetun's own leak applies
     * @return array{reason: string, text: string, hint: string}|null
     */
    public function leakFor(string $client): ?array
    {
        $v = $this->check();
        if ($v === null || $v['leak'] !== true || !in_array($v['reason'], ['leak_' . $client, 'leak_gluetun'], true)) {
            return null;
        }
        $ip = ['{ip}' => (string) $v['wan_ip']];
        return match ($v['reason']) {
            'leak_deluge'  => ['reason' => 'leak_deluge', 'text' => $this->translator->trans('vpn_card.leak_note_deluge'),
                               'hint' => $this->translator->trans('vpn_card.leak_detail_deluge', $ip)],
            'leak_sabnzbd' => ['reason' => 'leak_sabnzbd', 'text' => $this->translator->trans('vpn_card.leak_note_sabnzbd'),
                               'hint' => $this->translator->trans('vpn_card.leak_detail_sabnzbd', $ip)],
            default        => ['reason' => 'leak_gluetun', 'text' => $this->translator->trans('vpn_card.leak_note_gluetun'),
                               'hint' => $this->translator->trans('vpn_card.leak_detail_gluetun', $ip)],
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
     * @param array{reason: ?string, http: ?int, vpn: array<mixed>} $v
     */
    public function note(array $v): ?string
    {
        return match ($v['reason']) {
            null                => null,
            'auth'              => $this->translator->trans('vpn_card.error_auth'),
            'unreachable'       => $this->translator->trans('vpn_card.error_unreachable'),
            'vpn_stopped'       => $this->translator->trans('vpn_card.vpn_stopped', ['{status}' => (string) ($v['vpn']['status'] ?? '?')]),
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

        $wan      = $this->wanIp();
        $clients  = $this->clientIps();
        $vpnIp    = is_string($vpn['public_ip'] ?? null) ? $vpn['public_ip'] : null;

        // Leak: any outside view of us that equals the home connection.
        $leakBy = null;
        $leak   = null;
        if ($wan !== null) {
            $seen = array_filter(['gluetun' => $vpnIp, 'deluge' => $clients['deluge'], 'sabnzbd' => $clients['sabnzbd']], static fn (?string $ip): bool => $ip !== null);
            if ($seen !== []) {
                $leak = false;
                foreach ($seen as $who => $ip) {
                    if ($ip === $wan) {
                        $leak   = true;
                        $leakBy = $who;
                        break;
                    }
                }
            }
        }

        $status = $vpn['status'] ?? null;
        [$state, $reason] = match (true) {
            $leak === true                              => ['leak', 'leak_' . $leakBy],
            !($vpn['ok'] ?? false)                       => ['down', is_string($vpn['error'] ?? null) ? $vpn['error'] : 'unreachable'],
            is_string($status) && $status !== 'running'  => ['degraded', 'vpn_stopped'],
            default                                      => ['up', null],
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
            'wan_ip'      => $wan,
            'leak'        => $leak,
            'deluge_ip'   => $clients['deluge'],
            'sabnzbd_ip'  => $clients['sabnzbd'],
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
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /** @return array{deluge: ?string, sabnzbd: ?string} */
    private function clientIps(): array
    {
        $deluge  = $this->delugeConfigured();
        $sabnzbd = $this->serviceConfigured('sabnzbd') && $this->sabnzbd !== null;
        if (!$deluge && !$sabnzbd) {
            return ['deluge' => null, 'sabnzbd' => null];
        }
        $key = 'vpn_health.client_ips.' . ($deluge ? 'd' : '') . ($sabnzbd ? 's' : '');
        return $this->cache->get($key, function (ItemInterface $item) use ($deluge, $sabnzbd): array {
            $item->expiresAfter(self::CLIENT_IP_TTL);
            $ips = ['deluge' => null, 'sabnzbd' => null];
            try {
                $ips['deluge'] = $deluge ? $this->deluge?->getExternalIp() : null;
            } catch (\Throwable) {
            }
            try {
                $ips['sabnzbd'] = $sabnzbd ? $this->sabnzbd?->getPublicIp() : null;
            } catch (\Throwable) {
            }
            return $ips;
        });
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
