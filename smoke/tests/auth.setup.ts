import { test as setup, expect } from '@playwright/test';
import { EMAIL, password } from '../lib/creds';

// Log in once and share the session (login throttling allows 5 attempts).
setup('log in as the seeded admin', async ({ page }) => {
  await page.goto('/login');
  await page.locator('input[name="_username"]').fill(EMAIL);
  await page.locator('input[name="_password"]').fill(password());
  await Promise.all([
    page.waitForURL((url) => !url.pathname.startsWith('/login')),
    page.locator('form[action$="/login"] [type="submit"]').click(),
  ]);
  await expect(page).not.toHaveURL(/\/(login|setup)/);
  await page.context().storageState({ path: '.auth/admin.json' });
});
