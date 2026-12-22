import { test, expect } from '../../lib/guard';

// Fixtures: smoke/fixtures/seerr (one pending and one available request, one open issue).
test('seerr lists requests and opens one', async ({ page }) => {
  await page.goto('/jellyseerr');
  const request = page.getByText('Discover Film Alpha').filter({ visible: true }).first();
  await expect(request).toBeVisible();
  await expect(page.locator('.js-action-btn[data-action="approve"]')).toHaveCount(1);
  await expect(page.locator('#sidebar-seerr-badge')).toHaveText('1');
  await request.click();
  const dialog = page.locator('#modal-request-detail');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('An invented film for the smoke suite.');
});

test('seerr issues page lists the open issue', async ({ page }) => {
  await page.goto('/jellyseerr/issues');
  await expect(page.getByText('The subtitles are out of sync.').filter({ visible: true }).first()).toBeVisible();
});

test('the blocklist removal message survives the reload', async ({ page }) => {
  page.on('dialog', (d) => void d.accept());
  await page.goto('/jellyseerr/blocklist');
  const reloaded = page.waitForResponse((r) => r.request().method() === 'GET' && new URL(r.url()).pathname === '/jellyseerr/blocklist');
  await page.locator('[data-blocklist-remove="990102"]').click();
  await reloaded;
  await page.waitForLoadState('networkidle');
  await expect(page.locator('.prismarr-toast-success')).toBeVisible();
  // It still goes away by itself.
  await expect(page.locator('.prismarr-toast')).toHaveCount(0, { timeout: 8_000 });
});
