import { test as setup, expect } from '../../lib/guard';

// Saves the remaining services through the Settings page, the way a user
// does, so the settings form is covered too. The credentials are placeholders
// the stub accepts; they only ever exist in the throwaway database.
const STUB = 'http://stub:8080';
const KEY = 'smoke-key';

const SERVICES: Record<string, Record<string, string>> = {
  tmdb: { tmdb_api_key: KEY },
  jellyseerr: { jellyseerr_url: `${STUB}/seerr`, jellyseerr_api_key: KEY },
  qbittorrent: { qbittorrent_url: `${STUB}/qbittorrent`, qbittorrent_user: 'smoke', qbittorrent_password: KEY },
  deluge: { deluge_url: `${STUB}/deluge`, deluge_password: KEY },
  transmission: { transmission_url: `${STUB}/transmission` },
  sabnzbd: { sabnzbd_url: `${STUB}/sabnzbd`, sabnzbd_api_key: KEY },
  bazarr: { bazarr_url: `${STUB}/bazarr`, bazarr_api_key: KEY },
};

setup('save the other services in Settings', async ({ page }) => {
  await page.goto('/admin/settings');
  for (const [id, fields] of Object.entries(SERVICES)) {
    const card = page.locator(`[data-service-card="${id}"]`);
    await card.locator('[data-svc-toggle]').click();
    for (const [name, value] of Object.entries(fields)) await card.locator(`input[name="${name}"]`).fill(value);
  }
  await page.locator('[data-settings-footer] button[type="submit"]').click();
  // Saved services come back expanded, with their URL in the row.
  await expect(page.locator('[data-service-card="bazarr"] [data-svc-toggle]')).toContainText(`${STUB}/bazarr`);
  await expect(page.locator('[data-service-card].is-open')).toHaveCount(3 + Object.keys(SERVICES).length);
});
