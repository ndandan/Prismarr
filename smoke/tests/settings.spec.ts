import { test, expect } from '../lib/guard';

// The stack has no internet, so the version/changelog block (fetched from
// GitHub server-side by AppVersion) renders its offline state. The page must
// still render cleanly and show the seeded settings.

test('settings render offline with the seeded values', async ({ page }) => {
  test.setTimeout(30_000);
  const started = Date.now();
  await page.goto('/admin/settings');
  test.info().annotations.push({ type: 'render-ms', description: String(Date.now() - started) });
  await expect(page.locator('input[name="unifi_url"]')).toHaveValue('http://stub:8080/unifi');
  await expect(page.locator('input[name="unifi_site"]')).toHaveValue('default');
  await expect(page.getByText('Current version').first()).toBeAttached();
});
