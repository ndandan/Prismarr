import { test, expect } from '../lib/guard';

// Proves each guard check catches what it claims to: a guard that silently
// stopped reporting would make every other test pass vacuously.

test('catches a CSP violation', async ({ page, guard }) => {
  guard.expect('csp', /script-src/);
  guard.expect('console', /Content Security Policy/);
  await page.goto('/tableau-de-bord');
  await page.evaluate(() => {
    const s = document.createElement('script');
    s.textContent = 'window.__smokeInjected = 1';
    document.body.appendChild(s);
  });
  await expect.poll(() => guard.problems().filter((p) => p.kind === 'csp').length).toBeGreaterThan(0);
});

test('catches console.error and page errors', async ({ page, guard }) => {
  guard.expect('console', /smoke-boom/);
  guard.expect('pageerror', /smoke-throw/);
  await page.goto('/tableau-de-bord');
  await page.evaluate(() => {
    console.error('smoke-boom');
    setTimeout(() => { throw new Error('smoke-throw'); });
  });
  const seen = (kind: string, re: RegExp) => guard.problems().some((p) => p.kind === kind && re.test(p.text));
  await expect.poll(() => seen('console', /smoke-boom/) && seen('pageerror', /smoke-throw/)).toBe(true);
});

test('answers outside hosts instead of letting them fail', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  // An image, not fetch(): the app's CSP allows ui-avatars.com in img-src only.
  const status = await page.evaluate(() => new Promise<string>((resolve) => {
    const img = new Image();
    // fixtures/_static/poster.png is 2×3: any other size means the request
    // left the stack instead of being answered by the guard.
    img.onload = () => resolve(img.naturalWidth === 2 && img.naturalHeight === 3 ? 'ok' : `${img.naturalWidth}x${img.naturalHeight}`);
    img.onerror = () => resolve('failed');
    img.src = 'https://ui-avatars.com/api/?name=smoke';
  }));
  expect(status).toBe('ok');
});

test('counts live intervals', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  const before = await page.evaluate(() => window.__smokeTimers.live());
  const id = await page.evaluate(() => window.setInterval(() => {}, 1000));
  expect(await page.evaluate(() => window.__smokeTimers.live())).toBe(before + 1);
  await page.evaluate((i) => window.clearInterval(i), id);
  expect(await page.evaluate(() => window.__smokeTimers.live())).toBe(before);
});

test('counts pending timeouts until they fire or are cleared', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  const mine = () => page.evaluate(() => window.__smokeTimers.chains().filter((n) => n.startsWith('smoke')));
  const id = await page.evaluate(() => {
    window.setTimeout(function smokeShort() {}, 1000);
    return window.setTimeout(function smokeLong() {}, 60_000);
  });
  expect(await mine()).toEqual(['smokeLong', 'smokeShort']);
  await expect.poll(mine).toEqual(['smokeLong']);
  // The app clears some of its timeouts with clearInterval.
  await page.evaluate((i) => window.clearInterval(i), id);
  expect(await mine()).toEqual([]);
});
