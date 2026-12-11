import { test, expect } from '../lib/guard';

// Fixture console: smoke/fixtures/unifi (site "default", invented clients).

test('unifi page renders clients and devices', async ({ page }) => {
  // On load each region hydrates from /unifi/api/<panel>; the batched
  // /unifi/api/panels poll only starts one 10 s tick later.
  const live = page.waitForResponse((r) => new URL(r.url()).pathname === '/unifi/api/live');
  const map = page.waitForResponse((r) => new URL(r.url()).pathname === '/unifi/api/map');
  await page.goto('/unifi');
  expect((await live).status()).toBe(200);
  expect((await map).status()).toBe(200);
  await expect(page.getByText('smoke-laptop').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByText('Smoke Gateway').filter({ visible: true }).first()).toBeVisible();
});
