import type { Page } from '@playwright/test';
import { expect } from './guard';

declare global {
  interface Window {
    __smokeWindowMark?: number;
    __smokeTurboLoad?: Promise<void>;
  }
}

/** Arms a turbo:load wait, runs `go`, waits, and proves no full reload happened. */
export async function viaTurbo(page: Page, go: () => Promise<void>): Promise<void> {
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
