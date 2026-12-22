import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/guard';
import { viaTurbo } from '../../lib/turbo';

// The sidebar badges (qBittorrent, Deluge, Transmission, Seerr, SABnzbd) and
// the Usenet page poll with a timeout that re-arms itself. Discover runs the
// three torrent pollers, the dashboard none of them, and all of these pages
// are reached by Turbo, so anything left behind shows up as an extra name.
const visit = (page: Page, path: string) =>
  viaTurbo(page, () => page.evaluate((p) => window.Turbo!.visit(p), path));

const running = (page: Page) =>
  page.evaluate(() => ({ intervals: window.__smokeTimers.live(), chains: window.__smokeTimers.chains() }));

test('no poller outlives its page or stacks after Turbo round-trips', async ({ page }) => {
  await page.goto('/tableau-de-bord');
  await page.waitForLoadState('networkidle');
  await expect.poll(async () => (await running(page)).chains).toEqual(['poll', 'pollSeerr']);
  const base = await running(page);

  for (let i = 0; i < 2; i++) {
    await visit(page, '/decouverte');
    await expect.poll(async () => (await running(page)).chains)
      .toEqual(expect.arrayContaining(['pollDeluge', 'pollQbt', 'pollTransmission']));
    await visit(page, '/usenet/sabnzbd');
    await expect(page.getByText('Usenet.Smoke.One').filter({ visible: true }).first()).toBeVisible();
    await visit(page, '/bazarr');
    await visit(page, '/tableau-de-bord');
    await page.waitForLoadState('networkidle');
  }

  await expect.poll(() => running(page)).toEqual(base);
});
