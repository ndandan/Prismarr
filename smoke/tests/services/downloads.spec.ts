import { test, expect } from '../../lib/guard';
import { clearWrites, writesTo } from '../../lib/writes';

// Fixtures: smoke/fixtures/{qbittorrent,deluge,transmission,sabnzbd}. Each
// page logs in to its client (or does its session handshake) through the
// stub, so a torrent on screen proves the whole path.
const TORRENT_PAGES = [
  { path: '/qbittorrent', torrent: 'Smoke.Torrent.One', modal: '#qbt-modal-detail' },
  { path: '/deluge', torrent: 'Deluge.Smoke.One', modal: '#qbt-modal-detail' },
  { path: '/transmission', torrent: 'Transmission.Smoke.One', modal: '#trs-modal-detail' },
];

for (const { path, torrent, modal } of TORRENT_PAGES) {
  test(`${path} lists torrents and opens the detail`, async ({ page }) => {
    await page.goto(path);
    const row = page.locator('[data-hash]').filter({ hasText: torrent }).filter({ visible: true }).first();
    await expect(row).toBeVisible();
    await row.getByText(torrent).first().click();
    const dialog = page.locator(modal);
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText(torrent);
    // The poll redraws the list while the detail is open.
    await page.waitForResponse((r) => new URL(r.url()).pathname === `${path}/api/torrents`);
    await expect(row).toBeVisible();
  });
}

test('sabnzbd shows the queue and the recent history', async ({ page }) => {
  await page.goto('/usenet/sabnzbd');
  await expect(page.getByText('Usenet.Smoke.One').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByText('Usenet.Smoke.Done').filter({ visible: true }).first()).toBeVisible();
});

test('one click on Retry sends one request', async ({ page, request }) => {
  await clearWrites(request);
  let calls = 0;
  page.on('request', (r) => { if (r.method() === 'POST' && r.url().endsWith('/retry')) calls++; });
  await page.goto('/usenet/sabnzbd/history');
  const retry = page.locator('[data-usenet-retry]');
  // Only the failed entry offers it.
  await expect(retry).toHaveCount(1);
  const answer = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().endsWith('/retry'));
  await retry.click();
  expect(await (await answer).json()).toEqual({ ok: true });
  await page.waitForLoadState('networkidle');
  expect(calls).toBe(1);
  // SABnzbd was asked once, for a job that is really in its history.
  const asked = await writesTo(request, '/sabnzbd/api/retry');
  expect(asked).toHaveLength(1);
  expect(asked[0].query.value).toMatch(/^SABnzbd_nzo_/);
});

// The page reloads itself right after the message appears. The reload used to
// replace #prismarr-toasts, so the message was gone after about 40 ms.
test('the Retry success message stays on screen', async ({ page }) => {
  await page.goto('/usenet/sabnzbd/history');
  const reloaded = page.waitForResponse((r) => r.request().method() === 'GET' && new URL(r.url()).pathname === '/usenet/sabnzbd/history');
  await page.locator('[data-usenet-retry]').click();
  await reloaded;
  await page.waitForLoadState('networkidle');
  await expect(page.locator('.prismarr-toast-success')).toBeVisible();
});
