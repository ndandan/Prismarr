<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The home connection's public IPv4 as an outside service sees it, for the VPN
 * leak check when UniFi can't give it. Off by default (vpn_home_ip_lookup): it
 * is an outside request, and only right when Prismarr itself isn't behind the
 * VPN. The address is fixed, so there is no user-supplied URL to guard.
 */
class HomeIpLookup
{
    private const URL = 'https://api.ipify.org';
    private const TTL = 900;
    /** A failed lookup is tried again sooner. */
    private const RETRY_TTL = 300;

    public function __construct(
        private readonly ConfigService $config,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {}

    public function isEnabled(): bool
    {
        return $this->config->get('vpn_home_ip_lookup') === '1';
    }

    /**
     * Null when switched off, or when the service gave no IPv4 address.
     *
     * @param ?string $vpnIp the VPN's address right now, if known: an answer from
     *                       before it changed may be that VPN's old address
     */
    public function get(?string $vpnIp = null): ?string
    {
        if (!$this->isEnabled()) {
            return null;
        }
        return $this->cache->get(self::key($vpnIp), function (ItemInterface $item): ?string {
            $res = $this->request();
            $ip  = $res['code'] === 200 && is_string($res['body']) ? trim($res['body']) : '';
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                // Not the answer itself: it can hold an address.
                $this->logger->warning('Home IP lookup failed', ['code' => $res['code']]);
                $item->expiresAfter(self::RETRY_TTL);
                return null;
            }
            $item->expiresAfter(self::TTL);
            return $ip;
        });
    }

    /** Asks again now, for when an answer that may be 15 minutes old isn't enough. */
    public function refresh(?string $vpnIp = null): ?string
    {
        $this->cache->delete(self::key($vpnIp));
        return $this->get($vpnIp);
    }

    private static function key(?string $vpnIp): string
    {
        return 'vpn_health.home_ip_lookup.' . hash('xxh128', (string) $vpnIp);
    }

    /**
     * Separate from get() so tests can answer without the internet.
     *
     * @return array{body: string|false, code: int}
     */
    protected function request(): array
    {
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['body' => is_string($body) ? $body : false, 'code' => $code];
    }
}
