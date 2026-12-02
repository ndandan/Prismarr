<?php

namespace App\Tests\Service\Media;

use App\Service\ConfigService;
use App\Service\Media\GluetunClient;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Regression suite for the Gluetun control-server integration:
 *
 *  1. The client used to authenticate with `Authorization: Bearer <key>`, but
 *     Gluetun reads the key from the `X-API-Key` header, so any configured key
 *     would not work and the integration only worked if the authentication was
 *     set to "none".
 *  2. The endpoint fallbacks `/v1/wireguard/status` and
 *     `/v1/wireguard/portforwarded` don't exist.
 */
#[AllowMockObjectsWithoutExpectations]
class GluetunClientTest extends TestCase
{
    private function makeClient(?string $apiKey, ?string $user = null, ?string $password = null): GluetunClient
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnMap([
            ['gluetun_url', 'http://gluetun:8000'],
            ['gluetun_api_key', $apiKey],
            ['gluetun_user', $user],
            ['gluetun_password', $password],
        ]);

        return new GluetunClient($config, $this->createMock(LoggerInterface::class));
    }

    private function invokePrivate(GluetunClient $client, string $method): mixed
    {
        return (new \ReflectionMethod($client, $method))->invoke($client);
    }

    public function testAuthHeaderUsesXApiKeyNotBearer(): void
    {
        $headers = $this->invokePrivate($this->makeClient('s3cret-key'), 'authHeaders');

        $this->assertSame(['X-API-Key: s3cret-key'], $headers);
        $this->assertStringNotContainsStringIgnoringCase(
            'authorization',
            implode("\n", $headers),
            'Gluetun does not accept Authorization: Bearer'
        );
    }

    public function testNoAuthHeaderWhenKeyIsBlank(): void
    {
        foreach (['', null] as $blank) {
            $headers = $this->invokePrivate($this->makeClient($blank), 'authHeaders');
            $this->assertSame([], $headers);
        }
    }

    /**
     * Gluetun's control-server roles can use `auth = "basic"` (username +
     * password) instead of an API key. Before, the client only knew the
     * X-API-Key header, so a basic-auth setup answered 401 to every call.
     */
    public function testBasicAuthOptionsWhenUsernameIsSet(): void
    {
        $opts = $this->invokePrivate($this->makeClient(null, 'admin', 'pa:ss'), 'authOptions');

        $this->assertSame(CURLAUTH_BASIC, $opts[CURLOPT_HTTPAUTH] ?? null);
        $this->assertSame('admin', $opts[CURLOPT_USERNAME] ?? null);
        // Separate USERNAME/PASSWORD options, so a ':' in the password survives.
        $this->assertSame('pa:ss', $opts[CURLOPT_PASSWORD] ?? null);
        $this->assertArrayNotHasKey(CURLOPT_USERPWD, $opts);
    }

    public function testBasicAuthWithEmptyPasswordStillSendsUsername(): void
    {
        $opts = $this->invokePrivate($this->makeClient(null, 'admin', null), 'authOptions');

        $this->assertSame('admin', $opts[CURLOPT_USERNAME] ?? null);
        $this->assertSame('', $opts[CURLOPT_PASSWORD] ?? null);
    }

    public function testNoBasicAuthOptionsWhenUsernameIsBlank(): void
    {
        foreach (['', null] as $blank) {
            $opts = $this->invokePrivate($this->makeClient('key', $blank, 'ignored'), 'authOptions');
            $this->assertSame([], $opts);
        }
    }

    /**
     * Both configured: send both. Gluetun accepts a request when any role
     * whose routes match authenticates it, so the extra credential is harmless.
     */
    public function testApiKeyAndBasicAuthCanBeSentTogether(): void
    {
        $client = $this->makeClient('s3cret-key', 'admin', 'pw');

        $this->assertSame(['X-API-Key: s3cret-key'], $this->invokePrivate($client, 'authHeaders'));
        $this->assertSame('admin', $this->invokePrivate($client, 'authOptions')[CURLOPT_USERNAME] ?? null);
    }

    public function testResetForgetsBasicAuthCredentials(): void
    {
        $client = $this->makeClient(null, 'admin', 'pw');
        $this->invokePrivate($client, 'authOptions');
        $client->reset();

        $ref = new \ReflectionClass($client);
        $this->assertSame('', $ref->getProperty('username')->getValue($client));
        $this->assertSame('', $ref->getProperty('password')->getValue($client));
    }

    public function testStatusPathsAreUnifiedFirstWithNoWireguardEndpoint(): void
    {
        $paths = $this->invokePrivate($this->makeClient(null), 'statusPaths');

        $this->assertSame(['/v1/vpn/status', '/v1/openvpn/status'], $paths);
        $this->assertNoWireguardPath($paths);
    }

    public function testPortPathsAreUnifiedFirstWithNoWireguardEndpoint(): void
    {
        $paths = $this->invokePrivate($this->makeClient(null), 'portPaths');

        $this->assertSame(['/v1/portforward', '/v1/openvpn/portforwarded'], $paths);
        $this->assertNoWireguardPath($paths);
    }

    private function assertNoWireguardPath(array $paths): void
    {
        foreach ($paths as $path) {
            $this->assertStringNotContainsString(
                '/wireguard/',
                $path,
                'Gluetun does not have /v1/wireguard/* control endpoints.'
            );
        }
    }
}
