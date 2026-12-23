import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/guard';

// Each form must send only what was changed: the stored language (pt-BR) and
// original language (xx) are not in the lists the page gets from Seerr.
async function saved(page: Page, button: string): Promise<Record<string, unknown>> {
  const request = page.waitForRequest((r) => r.method() === 'POST');
  await page.locator(button).click();
  return (await request).postDataJSON();
}

test('general settings send only the changed field', async ({ page }) => {
  await page.goto('/jellyseerr/parametres');
  await expect(page.locator('select[data-key="locale"]')).toHaveValue('pt-BR');
  await page.locator('[data-key="applicationTitle"]').fill('Renamed');
  expect(await saved(page, '#js-save-main')).toEqual({ applicationTitle: 'Renamed' });
  await expect(page.locator('#js-save-status .text-success')).toBeVisible();

  // Saving again has nothing to send: Seerr would refuse an empty body.
  let sent = 0;
  page.on('request', (r) => { if (r.method() === 'POST') sent++; });
  await expect(page.locator('#js-save-status')).toBeEmpty();
  await page.locator('#js-save-main').click();
  await expect(page.locator('#js-save-status .text-success')).toBeVisible();
  expect(sent).toBe(0);
});

test('user defaults send only the changed switch', async ({ page }) => {
  await page.goto('/jellyseerr/parametres/utilisateurs');
  await page.locator('[data-key="localLogin"]').uncheck();
  expect(await saved(page, '#js-save-users')).toEqual({ localLogin: false });
});

test("a user's other settings go back as they were", async ({ page }) => {
  await page.goto('/jellyseerr/utilisateurs/2');
  await page.locator('#js-set-username').evaluate((el: HTMLInputElement) => (el.value = 'renamed'));
  const request = page.waitForRequest((r) => r.method() === 'POST');
  await page.locator('#js-save-settings').evaluate((el: HTMLButtonElement) => el.click());
  const body = (await request).postDataJSON();
  expect(body).toMatchObject({ username: 'renamed', email: 'user@example.test', locale: 'pt-BR', watchlistSyncTv: true });
  expect(body).not.toHaveProperty('globalMovieQuotaLimit');
});

test('a 4K permission can be taken away', async ({ page }) => {
  await page.goto('/jellyseerr/utilisateurs/2');
  await page.locator('.js-perm-cb[value="1024"]').evaluate((el: HTMLInputElement) => el.click());
  const request = page.waitForRequest((r) => r.method() === 'POST');
  await page.locator('#js-save-perms').evaluate((el: HTMLButtonElement) => el.click());
  expect((await request).postDataJSON()).toEqual({ permissions: 32 });
});
