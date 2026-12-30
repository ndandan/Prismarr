<?php

namespace App\Tests\Service;

use App\Service\ConfigService;
use App\Service\HomeIpLookup;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The optional online lookup of the home IP, for the VPN leak check when UniFi
 * can't give it. Off unless the admin turned it on.
 */
#[AllowMockObjectsWithoutExpectations]
class HomeIpLookupTest extends TestCase
{
    private int $requests = 0;
    private string $logged = '';

    private function lookup(string|false $body, int $code = 200, ?string $setting = '1', ?CacheInterface $cache = null): HomeIpLookup
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(static fn (string $k): ?string => $k === 'vpn_home_ip_lookup' ? $setting : null);
        $logger = new class(function (string $line): void { $this->logged .= $line; }) extends AbstractLogger {
            public function __construct(private readonly \Closure $sink) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->sink)($message . json_encode($context));
            }
        };

        return new class($config, $cache ?? new ArrayAdapter(), $logger, function () use ($body, $code): array {
            $this->requests++;
            return ['body' => $body, 'code' => $code];
        }) extends HomeIpLookup {
            public function __construct(ConfigService $config, CacheInterface $cache, AbstractLogger $logger, private readonly \Closure $answer)
            {
                parent::__construct($config, $cache, $logger);
            }

            protected function request(): array
            {
                return ($this->answer)();
            }
        };
    }

    public function testOffByDefaultAndNeverAsks(): void
    {
        foreach ([null, '', '0', 'yes'] as $setting) {
            $lookup = $this->lookup('203.0.113.50', setting: $setting);
            $this->assertFalse($lookup->isEnabled());
            $this->assertNull($lookup->get());
        }
        $this->assertSame(0, $this->requests);
    }

    public function testTheAnswerIsKept(): void
    {
        $lookup = $this->lookup("203.0.113.50\n");

        $this->assertTrue($lookup->isEnabled());
        $this->assertSame('203.0.113.50', $lookup->get());
        $this->assertSame('203.0.113.50', $lookup->get());
        $this->assertSame(1, $this->requests);
    }

    /** Gluetun reconnected: an answer from before says nothing about now. */
    public function testEachVpnAddressHasItsOwnAnswer(): void
    {
        $lookup = $this->lookup('203.0.113.50');
        $lookup->get('192.0.2.1');
        $lookup->get('192.0.2.2');
        $lookup->get('192.0.2.1');
        $this->assertSame(2, $this->requests);

        $this->assertSame('203.0.113.50', $lookup->refresh('192.0.2.1'));
        $this->assertSame(3, $this->requests);
    }

    /** @return iterable<string, array{string|false, int}> */
    public static function failures(): iterable
    {
        yield 'no answer'   => [false, 0];
        yield 'error'       => ['203.0.113.50', 500];
        yield 'a web page'  => ['<html>Sign in to the Wi-Fi 203.0.113.50</html>', 200];
        yield 'IPv6'        => ['2001:db8::1', 200];
        yield 'empty'       => ['', 200];
    }

    #[DataProvider('failures')]
    public function testAFailureIsNoAddressAndIsNotRepeatedAtOnce(string|false $body, int $code): void
    {
        $lookup = $this->lookup($body, $code);

        $this->assertNull($lookup->get());
        $this->assertNull($lookup->get());
        $this->assertSame(1, $this->requests);
        $this->assertNotSame('', $this->logged);
        $this->assertStringNotContainsString('203.0.113.50', $this->logged, 'no address in the log');
    }

    public function testAnswersLiveLongerThanFailures(): void
    {
        foreach ([['203.0.113.50', 900], [false, 300]] as [$body, $ttl]) {
            $cache = new ArrayAdapter();
            $this->lookup($body, $body === false ? 0 : 200, cache: $cache)->get();
            $expiries = (new \ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($cache);
            $this->assertCount(1, $expiries);
            $this->assertEqualsWithDelta(microtime(true) + $ttl, array_values($expiries)[0], 5);
        }
    }
}
