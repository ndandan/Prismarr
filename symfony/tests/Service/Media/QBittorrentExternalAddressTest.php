<?php

namespace App\Tests\Service\Media;

use App\Service\ConfigService;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\ServiceHealthCache;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The outside address qBittorrent's peers see, for the VPN leak check.
 * qBittorrent reports it in /transfer/info since 5.1.0; it is the last one
 * reported, so it says whether qBittorrent is still connected too.
 */
#[AllowMockObjectsWithoutExpectations]
class QBittorrentExternalAddressTest extends TestCase
{
    private string $url = '';

    /** @param array<string, mixed>|null $info null = qBittorrent doesn't answer */
    private function client(?array $info): QBittorrentClient
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('require')->willReturn('http://qbit.test:8080');
        $config->method('get')->willReturn(null); // no user / password → proxy mode, no login call

        $client = $this->getMockBuilder(QBittorrentClient::class)
            ->setConstructorArgs([$config, new NullLogger(), new ServiceHealthCache(new ArrayAdapter())])
            ->onlyMethods(['exec'])
            ->getMock();
        $client->method('exec')->willReturnCallback(function (\CurlHandle $ch, array $opts) use ($info): array {
            $this->url = $opts[CURLOPT_URL];
            curl_close($ch);
            return $info === null
                ? [false, 0, 'Connection refused', false]
                : [json_encode($info, JSON_THROW_ON_ERROR), 200, '', false];
        });
        return $client;
    }

    /** @return iterable<string, array{array<string, mixed>, array{ip: ?string, supported: bool, connected: bool}}> */
    public static function answers(): iterable
    {
        $up = ['connection_status' => 'connected'];
        yield 'IPv4'                => [['last_external_address_v4' => '203.0.113.7', 'last_external_address_v6' => '2001:db8::1'] + $up, ['ip' => '203.0.113.7', 'supported' => true, 'connected' => true]];
        yield 'IPv6 only'           => [['last_external_address_v4' => '', 'last_external_address_v6' => '2001:db8::1'] + $up, ['ip' => '2001:db8::1', 'supported' => true, 'connected' => true]];
        yield 'no peer yet'         => [['last_external_address_v4' => '', 'last_external_address_v6' => ''] + $up, ['ip' => null, 'supported' => true, 'connected' => true]];
        yield 'before 5.1'          => [$up, ['ip' => null, 'supported' => false, 'connected' => true]];
        yield 'not an address'      => [['last_external_address_v4' => 'n/a'] + $up, ['ip' => null, 'supported' => true, 'connected' => true]];
        yield 'firewalled is up'    => [['last_external_address_v4' => '203.0.113.7', 'connection_status' => 'firewalled'], ['ip' => '203.0.113.7', 'supported' => true, 'connected' => true]];
        yield 'disconnected'        => [['last_external_address_v4' => '203.0.113.7', 'connection_status' => 'disconnected'], ['ip' => '203.0.113.7', 'supported' => true, 'connected' => false]];
    }

    /**
     * @param array<string, mixed> $info
     * @param array{ip: ?string, supported: bool, connected: bool} $expected
     */
    #[DataProvider('answers')]
    public function testExternalAddress(array $info, array $expected): void
    {
        $this->assertSame($expected, $this->client($info)->getExternalAddress());
        $this->assertSame('http://qbit.test:8080/api/v2/transfer/info', $this->url);
    }

    public function testNoAnswerIsNull(): void
    {
        $this->assertNull($this->client(null)->getExternalAddress());
    }

    public function testBoundInterface(): void
    {
        $client = $this->client([]);

        $this->assertSame('wg0', $client->getBoundInterface(['current_interface_name' => 'wg0', 'current_network_interface' => '{guid}']));
        $this->assertSame('tun0', $client->getBoundInterface(['current_interface_name' => '', 'current_network_interface' => 'tun0']));
        $this->assertNull($client->getBoundInterface(['current_interface_name' => '', 'current_network_interface' => '']));
        $this->assertNull($client->getBoundInterface([]));
        $this->assertNull($client->getBoundInterface(null));
    }
}
