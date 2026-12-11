import { test, expect } from '@playwright/test';

test('dashboard renders with stubbed services', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  await expect(page).toHaveURL(/\/tableau-de-bord/);
  await page.waitForLoadState('networkidle');
  // Widgets that could not reach their service render [data-dash-error].
  await expect(page.locator('[data-dash-error]')).toHaveCount(0);
});
