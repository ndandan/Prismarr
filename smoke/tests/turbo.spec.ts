import type { Page } from '@playwright/test';
import { test, expect } from '../lib/guard';

// Turbo keeps one window alive across visits and re-runs each page's inline
// scripts, so a page that forgets to clear a timer or guard a listener stacks
// another copy on every visit. These checks bounce between pages the way a
// user does (sidebar links) and count what is left running.

declare global {
  interface Window {
    __smokeWindowMark?: number;
    __smokeTurboLoad?: Promise<void>;
    Turbo?: { visit(url: string): void };
    Chart?: { getChart(canvas: HTMLCanvasElement | null): unknown };
  }
}

// Partner page: /unifi, which runs its own pollers. Not the films page: it
// sets turbo-visit-control=reload, so every visit to it is a full load.
const DASHBOARD_LINK = 'a.nav-link[href="/tableau-de-bord"]';
const UNIFI_LINK = 'a.nav-link[href="/unifi"]';

/** Arms a turbo:load wait, runs `go`, waits, and proves no full reload happened. */
async function viaTurbo(page: Page, go: () => Promise<void>): Promise<void> {
  const mark = await page.evaluate(() => {
    window.__smokeWindowMark ??= Math.random();
    window.__smokeTurboLoad = new Promise<void>((resolve) =>
      document.addEventListener('turbo:load', () => resolve(), { once: true }));
    return window.__smokeWindowMark;
  });
  await go();
  await page.evaluate(() => window.__smokeTurboLoad);
  expect(await page.evaluate(() => window.__smokeWindowMark), 'expected a Turbo visit, got a full page load').toBe(mark);
}

const clickNav = (page: Page, selector: string) =>
  viaTurbo(page, () => page.locator(selector).filter({ visible: true }).first().click());

async function dashboardSettled(page: Page): Promise<void> {
  await expect(page.getByText('Placeholder Show').filter({ visible: true }).first()).toBeVisible();
  await page.waitForLoadState('networkidle');
}

test('no stacked intervals after Turbo round-trips', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  await dashboardSettled(page);
  const base = await page.evaluate(() => window.__smokeTimers.live());

  for (let i = 0; i < 2; i++) {
    await clickNav(page, UNIFI_LINK);
    await expect(page.getByText('smoke-laptop').filter({ visible: true }).first()).toBeVisible();
    await clickNav(page, DASHBOARD_LINK);
    await dashboardSettled(page);
  }

  expect(await page.evaluate(() => window.__smokeTimers.live())).toBe(base);
});

test('retry fires once after Turbo round-trips', async ({ page, guard }) => {
  const UPCOMING = '/tableau-de-bord/widget/upcoming';
  guard.expect('http5xx', new RegExp(`^503 GET ${UPCOMING}$`));
  guard.expect('console', /status of 503/);

  let failing = true;
  let calls = 0;
  await page.route((url) => url.pathname === UPCOMING, (route) => {
    calls++;
    return failing ? route.fulfill({ status: 503, body: '' }) : route.continue();
  });

  const retry = page.locator('[data-dash-widget="upcoming"] [data-dash-retry]');
  await page.goto('/tableau-de-bord');
  await expect(retry).toBeVisible();
  await clickNav(page, UNIFI_LINK);
  await clickNav(page, DASHBOARD_LINK);
  await expect(retry).toBeVisible();

  failing = false;
  calls = 0;
  await retry.click();
  await expect(page.locator('[data-dash-widget="upcoming"]').getByText('Placeholder Show').first()).toBeVisible();
  await page.waitForLoadState('networkidle');
  expect(calls, 'one click on Retry should send one request').toBe(1);
});

test('chart draws after a Turbo visit', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  await dashboardSettled(page);
  await viaTurbo(page, () => page.evaluate(() => window.Turbo!.visit('/medias/radarr-1/radarr/stats')));
  await page.waitForFunction(() =>
    !!window.Chart && !!window.Chart.getChart(document.getElementById('chart-decades') as HTMLCanvasElement | null),
  undefined, { timeout: 10_000 });
});
