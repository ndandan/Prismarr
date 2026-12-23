<?php

namespace App\Tests\Controller;

use App\Entity\ServiceInstance;
use App\Service\ServiceInstanceProvider;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The add / edit / default / on-off / delete buttons of Settings > Services (review 2026-12-22, ops-11). */
class AdminInstancesControllerTest extends AbstractWebTestCase
{
    private function instances(): ServiceInstanceProvider
    {
        $p = static::getContainer()->get(ServiceInstanceProvider::class);
        $p->invalidate();
        $this->em()->clear();

        return $p;
    }

    private function second(): ServiceInstance
    {
        return $this->instances()->create('radarr', 'Radarr 4K', 'http://r4k.invalid:7878', 'secret', 'radarr-4k');
    }

    /** @param array<string, string> $fields */
    private function submit(string $action, array $fields = []): void
    {
        $form = $this->client->request('GET', '/admin/settings')->filter('form[action$="/admin/instances/' . $action . '"]')->form();
        foreach ($fields as $name => $value) {
            $form[$name] = $value;
        }
        $this->client->submit($form);
        $this->assertResponseRedirects();
    }

    /** The row buttons send their own token and address. */
    private function press(int $id, string $action): void
    {
        $btn = $this->client->request('GET', '/admin/settings')->filter('[data-instance-action="' . $action . '"][data-instance-url$="/admin/instances/' . $id . '/' . $action . '"]');
        $this->assertCount(1, $btn, $action);
        $this->client->request('POST', (string) $btn->attr('data-instance-url'), ['_csrf_token' => (string) $btn->attr('data-instance-csrf')]);
        $this->assertResponseRedirects();
    }

    public function testAdd(): void
    {
        $this->submit('radarr/add', ['name' => 'Radarr 4K', 'url' => 'http://r4k.invalid:7878', 'api_key' => 'k2']);
        $all = $this->instances()->getAll('radarr');
        $this->assertCount(2, $all);
        $new = $all[1];
        $this->assertSame(['Radarr 4K', 'http://r4k.invalid:7878', 'k2', false], [$new->getName(), $new->getUrl(), $new->getApiKey(), $new->isDefault()]);
        $this->assertCount(1, $this->instances()->getAll('sonarr'));
    }

    public function testAnEditWithoutAKeyKeepsTheStoredOne(): void
    {
        $id = $this->second()->getId();
        $this->submit($id . '/edit', ['name' => 'Renamed', 'url' => 'http://moved.invalid']);
        $i = $this->instances()->getBySlug('radarr', 'radarr-4k');
        $this->assertSame(['Renamed', 'http://moved.invalid', 'secret'], [$i?->getName(), $i?->getUrl(), $i?->getApiKey()]);
        $this->assertSame('http://radarr.invalid:7878', $this->instances()->getBySlug('radarr', 'radarr-1')?->getUrl());
    }

    public function testDefaultOffAndDeleteActOnTheirOwnInstance(): void
    {
        $id = (int) $this->second()->getId();
        $this->press($id, 'set-default');
        $this->assertSame('radarr-4k', $this->instances()->getDefault('radarr')?->getSlug());
        $this->press($id, 'toggle-enabled');
        $this->assertFalse($this->instances()->getBySlug('radarr', 'radarr-4k')?->isEnabled());
        $this->assertTrue($this->instances()->getBySlug('radarr', 'radarr-1')?->isEnabled());
        $this->press($id, 'delete');
        $this->assertSame(['radarr-1'], array_map(static fn(ServiceInstance $i): string => $i->getSlug(), $this->instances()->getAll('radarr')));
        $this->assertSame('radarr-1', $this->instances()->getDefault('radarr')?->getSlug());
    }

    /** @return iterable<string, array{string}> */
    public static function writes(): iterable
    {
        foreach (['edit', 'delete', 'set-default', 'toggle-enabled'] as $w) {
            yield $w => [$w];
        }
    }

    #[DataProvider('writes')]
    public function testAWrongTokenChangesNothing(string $write): void
    {
        $id = $this->second()->getId();
        $this->client->request('POST', '/admin/instances/' . $id . '/' . $write, ['_csrf_token' => 'nope', 'name' => 'Hacked', 'url' => 'http://evil.invalid']);
        $i = $this->instances()->getBySlug('radarr', 'radarr-4k');
        $this->assertSame(['Radarr 4K', 'http://r4k.invalid:7878', true, false], [$i?->getName(), $i?->getUrl(), $i?->isEnabled(), $i?->isDefault()]);
    }
}
