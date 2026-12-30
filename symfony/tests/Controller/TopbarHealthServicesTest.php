<?php

namespace App\Tests\Controller;

use App\Service\HealthCatalog;
use App\Service\HealthService;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * The topbar health indicator and its API must cover every service of
 * HealthCatalog, so the topbar, the API and the dashboard widget never drift.
 * (Fork: the topbar renders the API's `chips`, which HealthService::chips()
 * builds from HealthCatalog — so there is no separate JS label list to pin.)
 */
#[AllowMockObjectsWithoutExpectations]
final class TopbarHealthServicesTest extends AbstractWebTestCase
{
    public function testApiReportsEveryCatalogService(): void
    {
        $this->client->request('GET', '/api/health/services');
        self::assertResponseIsSuccessful();

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        foreach (array_keys(HealthCatalog::FLAT_SERVICES) as $service) {
            self::assertArrayHasKey($service, $data['services']);
            self::assertNull($data['services'][$service], $service . ' is not configured in the test kernel');
        }
    }

    /** A VPN nobody can vouch for is listed, but it is neither up nor down. */
    public function testAnUnverifiedChipIsNotCounted(): void
    {
        $chips = [
            ['id' => 'deluge', 'name' => 'Deluge', 'status' => 'up', 'latencyMs' => 4, 'color' => '#3e7bbf'],
            ['id' => 'gluetun', 'name' => 'Gluetun', 'status' => 'unknown', 'latencyMs' => null, 'color' => '#14b8a6', 'note' => 'n'],
        ];
        $health = $this->createMock(HealthService::class);
        $health->method('chips')->willReturn($chips);
        static::getContainer()->set(HealthService::class, $health);

        $this->client->request('GET', '/api/health/services');
        self::assertResponseIsSuccessful();

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(1, $data['ok']);
        self::assertSame(1, $data['total']);
        self::assertSame($chips, $data['chips']);
    }
}
