import { test, expect } from '../lib/guard';

// Fixture library: smoke/fixtures/radarr + smoke/fixtures/sonarr (invented
// titles). Each journey asserts fixture text is on screen: dashboard sections
// hide when their data is empty, so "no errors" alone would pass on a blank page.

test('dashboard shows the library and what is coming up', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  await expect(page.locator('[data-ql-trigger]', { hasText: 'Smoke Test Movie' }).first()).toBeVisible();
  await expect(page.getByText('Placeholder Show').first()).toBeVisible();
  await expect(page.locator('[data-dash-error]')).toHaveCount(0);
});

test('quick-look opens from a library tile', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  const tile = page.locator('[data-ql-trigger][data-ql-source="library"]', { hasText: 'Smoke Test Movie' }).first();
  await tile.click();
  // By role: assistive tech must announce the quick-look as a modal dialog.
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('Smoke Test Movie');
  await expect(dialog).toContainText('A placeholder film about testing dashboards.');
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
});

test('quick-look is named and manages focus for keyboard users', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  const tile = page.locator('[data-ql-trigger][data-ql-source="library"]', { hasText: 'Smoke Test Movie' }).first();
  await tile.focus();
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  // Focus moves into the dialog, which takes its name from the item's title.
  await expect(dialog).toBeFocused();
  await expect(dialog).toHaveAccessibleName('Smoke Test Movie (2025)');
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  // Closing returns focus to the tile that opened it.
  await expect(tile).toBeFocused();
});

test('Tab and Shift+Tab stay inside the open quick-look', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  const tile = page.locator('[data-ql-trigger][data-ql-source="library"]', { hasText: 'Smoke Test Movie' }).first();
  await tile.focus();
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('A placeholder film about testing dashboards.');
  const focusInside = () => page.evaluate(() => !!document.getElementById('ql-modal')?.contains(document.activeElement));
  // More presses than the preview has controls, so each direction wraps.
  for (const key of ['Tab', 'Shift+Tab']) {
    for (let i = 0; i < 8; i++) {
      await page.keyboard.press(key);
      expect(await focusInside(), `${key} #${i + 1} left the dialog`).toBe(true);
    }
  }
});

test('films page lists the library', async ({ page }) => {
  await page.goto('/medias/radarr-1/films');
  for (const title of ['Smoke Test Movie', 'Fixture Film Two', 'Stub Picture Three']) {
    // The page renders both a grid and a (hidden) table view of the library.
    await expect(page.getByText(title).filter({ visible: true }).first()).toBeVisible();
  }
});
