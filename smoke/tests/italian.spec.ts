import { test, expect } from '../lib/guard';

// One page in Italian through the one-off ?_locale=it (LocaleSubscriber
// honours it without persisting), so the shared admin session stays English
// for every other test. No Turbo hops here: they would drop the query.
// Missing Italian keys fall back to English silently and key parity is
// already ItalianTranslationTest's job, so this checks what only a render
// shows: the locale applied, known strings, and no raw translation keys.

const RAW_KEY = /\b[a-z][a-z0-9_]*(\.[a-z0-9_]+){2,}\b/g;

test('dashboard renders in Italian', async ({ page }) => {
  await page.goto('/tableau-de-bord?_locale=it');
  await expect(page.locator('html')).toHaveAttribute('lang', 'it');
  await expect(page.getByText('Calendario').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByText('Impostazioni').first()).toBeAttached();
  await expect(page.locator('input[placeholder^="Cerca un film"]').first()).toBeAttached();
  // Fixture data still renders (the page is populated, not an error state).
  await expect(page.locator('[data-ql-trigger]', { hasText: 'Smoke Test Movie' }).first()).toBeVisible();
  await page.waitForLoadState('networkidle');
  const rawKeys = (await page.locator('body').innerText()).match(RAW_KEY) ?? [];
  expect(rawKeys, `untranslated keys on the page: ${rawKeys.join(', ')}`).toEqual([]);
});
