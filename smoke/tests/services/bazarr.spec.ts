import { test, expect } from '../../lib/guard';

// Fixtures: smoke/fixtures/bazarr. The subtitle index is filled in the
// background after the first visit, so the first assertion waits for it.
test('bazarr overview, tabs and a manual search', async ({ page }) => {
  await page.goto('/bazarr');
  const view = page.locator('turbo-frame#bazarr-view');
  await expect(async () => {
    await page.reload();
    await expect(view.getByText('Smoke Test Movie').first()).toBeVisible({ timeout: 2_000 });
  }).toPass({ timeout: 20_000 });

  // Wait for the address too: the same titles are on several tabs.
  const openTab = async (path: string) => {
    await page.locator(`a.btn[href="${path}"]`).first().click();
    await expect(page).toHaveURL(path);
  };
  await openTab('/bazarr/series');
  await expect(view.getByText('Placeholder Show').first()).toBeVisible();
  // History is a page of its own, outside the frame.
  await openTab('/bazarr/history');
  await expect(page.getByText('Fixture Episode').filter({ visible: true }).first()).toBeVisible();
  await openTab('/bazarr/movies');

  await view.locator('[data-bazarr-search]').filter({ hasText: 'Smoke Test Movie' }).first().click();
  const dialog = page.locator('#bazarr-search-modal');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('smoke-provider');
});

// The quick-look looks like a Bootstrap window but is not one, and Bootstrap's
// own toggle throws when it finds it open: the badge inside it did nothing.
test('the missing-subtitles badge works from inside the quick-look', async ({ page }) => {
  await page.goto('/');
  const badge = page.locator('#ql-modal [data-bazarr-search]');
  await expect(async () => {
    await page.reload();
    await page.locator('[data-ql-trigger][data-ql-source="library"]', { hasText: 'Smoke Test Movie' }).first().click();
    await expect(badge).toBeVisible({ timeout: 2_000 });
  }).toPass({ timeout: 20_000 });
  await badge.click();
  const dialog = page.locator('#bazarr-search-modal');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('smoke-provider');

  // Escape closes the window on top, not the quick-look under it. Bootstrap
  // listens once the window has faded in and taken the focus.
  await expect(dialog).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(page.locator('#ql-modal')).toBeVisible();
});
