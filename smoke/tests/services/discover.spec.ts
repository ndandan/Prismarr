import { test, expect } from '../../lib/guard';

// Fixtures: smoke/fixtures/tmdb, served as https://api.themoviedb.org.
test('discover lists titles and opens a detail', async ({ page }) => {
  await page.goto('/decouverte');
  const card = page.locator('.media-card[data-tmdb-id="990101"]').first();
  await expect(card).toBeVisible();
  await card.click();
  const dialog = page.locator('#tmdb-detail-modal');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('Ada Placeholder');
});

test('discover search finds a title', async ({ page }) => {
  await page.goto('/decouverte');
  await page.locator('#tmdb-search').fill('alpha');
  // The best match sits above the grid, so look at the whole results area.
  const results = page.locator('#srch-results');
  await expect(results).toContainText('Discover Film Alpha');
  await expect(results).toContainText('Discover Series Alpha');
});

test('topbar search finds library titles and new ones', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  await page.locator('#global-search-input').fill('smoke test');
  const results = page.locator('#global-search-results');
  await expect(results).toContainText('Smoke Test Movie');
  await expect(results).toContainText('Discover Film Alpha');
});

test('dashboard renders with every service set up', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  await expect(page.locator('[data-ql-trigger]', { hasText: 'Smoke Test Movie' }).first()).toBeVisible();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('[data-dash-error]')).toHaveCount(0);
});
