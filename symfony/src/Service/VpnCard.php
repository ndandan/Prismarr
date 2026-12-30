<?php

namespace App\Service;

use App\Service\Media\GluetunClient;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The VPN card of the qBittorrent, Deluge and Usenet pages: one ready-to-show
 * array for the first render (Twig) and the refresh route (JSON), so the page
 * scripts only copy fields and never decide what the VPN's state is.
 *
 * `state` is GluetunClient::stateOf(), plus:
 *   leak      this client, or Gluetun itself, uses the home IP; overrides all
 *   checking  connected, but the leak check hasn't answered yet (page renders
 *             don't wait for it)
 *
 * Without Gluetun, a client expected behind a VPN (Settings → Display) gets a
 * card about itself only: `leak`, `clear` (not on the home IP), `unverified`
 * or `checking`, with its own outside address.
 *
 * @phpstan-import-type Verdict from VpnHealth
 * @phpstan-type Client 'qbittorrent'|'deluge'|'sabnzbd'|'nzbget'
 */
class VpnCard
{
    public function __construct(
        private readonly GluetunClient $gluetun,
        private readonly ConfigService $config,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly ?VpnHealth $vpnHealth = null,
    ) {}

    /**
     * Gluetun being down or refusing the login still yields a card, so the
     * admin sees why instead of a card that silently vanished.
     *
     * @param Client $client
     * @param (callable(bool): array{port?: ?int, interface?: ?string})|null $clientInfo asked once, with "is there a Gluetun?";
     *                                                                                    a throw means "unknown"
     * @param bool $cachedOnly page renders pass true: the leak verdict is used only when already cached
     * @return array<string, mixed>|null null = no card on this page
     */
    public function build(string $client, ?callable $clientInfo = null, bool $cachedOnly = false): ?array
    {
        if (($this->config->get('gluetun_url') ?? '') === '') {
            return $this->vpnHealth?->isExpected($client) === true
                ? $this->withoutGluetun($this->vpnHealth, $client, $clientInfo, $cachedOnly)
                : null;
        }
        if ($this->config->get('vpn_client_' . $client) === 'no') {
            return null; // outside the VPN on purpose
        }
        $vpn   = $this->gluetun->getSummary();
        $state = GluetunClient::stateOf($vpn);

        $leak = null;
        if ($this->vpnHealth !== null) {
            $verdict = $this->verdict($cachedOnly);
            $leak    = $this->vpnHealth->leakFor($client, $verdict);
            if ($leak !== null) {
                $state = 'leak';
            } elseif ($cachedOnly && $verdict === null && $state === 'connected') {
                $state = 'checking';
            }
        }

        $ip = $vpn['public_ip'] ?? null;
        return [
            'configured'   => true,
            'public_ip'    => is_string($ip) && $ip !== '' ? $ip : null,
            'country'      => $vpn['country'] ?? null,
            'city'         => $vpn['city'] ?? null,
            'organization' => $vpn['organization'] ?? null,
            'leak'         => $leak['reason'] ?? null,
            'leak_text'    => $leak['text'] ?? null,
            'leak_hint'    => $leak['hint'] ?? null,
            'show_provider'  => true,
            'interface'      => null,
            'interface_text' => null,
        ] + $this->label($state, $vpn, $leak['hint'] ?? '') + $this->ports($client, $vpn, $this->info($client, $clientInfo, true));
    }

    /**
     * @param Client $client
     * @param (callable(bool): array{port?: ?int, interface?: ?string})|null $clientInfo
     * @return array<string, mixed>
     */
    private function withoutGluetun(VpnHealth $health, string $client, ?callable $clientInfo, bool $cachedOnly): array
    {
        $verdict = $this->verdict($cachedOnly);
        $leak    = $health->leakFor($client, $verdict);
        [$state, $hint] = match (true) {
            $leak !== null                                => ['leak', $leak['hint']],
            $verdict === null && $cachedOnly              => ['checking', ''],
            $verdict === null                             => ['unverified', $this->translator->trans('vpn_card.refresh_failed')],
            in_array($client, $verdict['checked'], true)  => ['clear', ''],
            default                                       => ['unverified', $health->whyText($verdict['why'][$client] ?? 'no_answer')],
        };
        $interface = $this->info($client, $clientInfo, false)['interface'] ?? null;

        return [
            'configured'     => true,
            'public_ip'      => $verdict['ips'][$client] ?? null,
            'country'        => null,
            'city'           => null,
            'organization'   => null,
            'leak'           => $leak['reason'] ?? null,
            'leak_text'      => $leak['text'] ?? null,
            'leak_hint'      => $leak['hint'] ?? null,
            'show_provider'  => false,
            'interface'      => $interface,
            'interface_text' => $interface === null ? null : $this->translator->trans('vpn_card.bound_to', ['{name}' => $interface]),
            'hint'           => $hint,
        ] + $this->label($state, [], $hint) + $this->ports($client, [], []);
    }

    /**
     * @param Client $client
     * @param (callable(bool): array{port?: ?int, interface?: ?string})|null $clientInfo
     * @return array{port?: ?int, interface?: ?string}
     */
    private function info(string $client, ?callable $clientInfo, bool $gluetun): array
    {
        if ($clientInfo === null) {
            return [];
        }
        try {
            return $clientInfo($gluetun);
        } catch (\Throwable $e) {
            $this->logger->warning('VPN card: client details unavailable', ['client' => $client, 'exception' => $e::class, 'message' => $e->getMessage()]);
            return [];
        }
    }

    /** @return Verdict|null */
    private function verdict(bool $cachedOnly): ?array
    {
        try {
            return $cachedOnly ? $this->vpnHealth?->cached() : $this->vpnHealth?->check();
        } catch (\Throwable $e) {
            $this->logger->warning('VPN leak check failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * @param 'error'|'stopped'|'unverified'|'connected'|'checking'|'leak'|'clear' $state
     * @param array<mixed> $vpn
     * @return array{state: string, dot: string, text: string, hint: string}
     */
    private function label(string $state, array $vpn, string $leakHint): array
    {
        $t    = $this->translator;
        $code = ['__CODE__' => (string) ($vpn['http'] ?? '')];
        [$dot, $text, $hint] = match ($state) {
            'error' => ['disconnected', ...match ($vpn['error'] ?? 'unreachable') {
                'auth'        => [$t->trans('vpn_card.error_auth'), strtr($t->trans('vpn_card.hint_auth'), $code)],
                'unreachable' => [$t->trans('vpn_card.error_unreachable'), $t->trans('vpn_card.hint_unreachable')],
                default       => [strtr($t->trans('vpn_card.error_http'), $code), strtr($t->trans('vpn_card.hint_http'), $code)],
            }],
            'stopped'    => ['warn', $t->trans('vpn_card.vpn_stopped', ['{status}' => (string) ($vpn['status'] ?? '?')]), ''],
            'unverified' => ['unknown', $t->trans('vpn_card.state_unverified'), $t->trans('vpn_card.hint_unverified')],
            'checking'   => ['unknown', $t->trans('vpn_card.checking'), ''],
            'leak'       => ['disconnected', $t->trans('vpn_card.leak_title'), $leakHint],
            'clear'      => ['connected', $t->trans('vpn_card.state_clear'), ''],
            'connected'  => ['connected', $t->trans('vpn_card.state_connected'), $t->trans('vpn_card.connected')],
        };
        return ['state' => $state, 'dot' => $dot, 'text' => $text, 'hint' => $hint];
    }

    /**
     * Gluetun's forwarded port against the torrent client's own. Usenet
     * clients need no forwarded port, so they never show it.
     *
     * @param Client $client
     * @param array<mixed> $vpn
     * @param array{port?: ?int, interface?: ?string} $info
     * @return array<string, mixed>
     */
    private function ports(string $client, array $vpn, array $info): array
    {
        $torrent   = $client === 'qbittorrent' || $client === 'deluge';
        $forwarded = $vpn['forwarded_port'] ?? null;
        $error     = $vpn['port_error'] ?? null;
        $port      = $info['port'] ?? null;
        $show = $torrent && ($forwarded !== null || $error !== null);
        $sync = $forwarded !== null && $port !== null ? $forwarded === $port : null;

        $t      = $this->translator;
        $deluge = $client === 'deluge';
        [$class, $text, $title] = match (true) {
            $sync === true  => ['match', $deluge ? $t->trans('deluge.vpn.sync_ok') : $t->trans('qbittorrent.vpn.sync_ok'),
                $deluge ? $t->trans('deluge.vpn.sync_title_match') : $t->trans('qbittorrent.vpn.sync_title_match')],
            $sync === false => ['desync', $deluge ? $t->trans('deluge.vpn.sync_ko') : $t->trans('qbittorrent.vpn.sync_ko'),
                $deluge
                    ? strtr($t->trans('deluge.vpn.sync_title_desync_tpl'), ['__VPN__' => (string) $forwarded, '__DELUGE__' => (string) $port])
                    : strtr($t->trans('qbittorrent.vpn.sync_title_desync_tpl'), ['__VPN__' => (string) $forwarded, '__QBT__' => (string) $port])],
            $error === 'auth' => ['unknown', $deluge ? $t->trans('deluge.vpn.sync_unknown') : $t->trans('qbittorrent.vpn.sync_unknown'),
                $deluge ? $t->trans('deluge.vpn.port_refused') : $t->trans('qbittorrent.vpn.port_refused')],
            default         => ['unknown', $deluge ? $t->trans('deluge.vpn.sync_unknown') : $t->trans('qbittorrent.vpn.sync_unknown'),
                $deluge ? $t->trans('deluge.vpn.sync_title_unknown') : $t->trans('qbittorrent.vpn.sync_title_unknown')],
        };

        return [
            'show_ports'     => $show,
            'forwarded_port' => $forwarded,
            'client_port'    => $port,
            'port_sync'      => $sync,
            'port_error'     => $error,
            'sync_class'     => $class,
            'sync_text'      => $text,
            'sync_title'     => $title,
        ];
    }
}
