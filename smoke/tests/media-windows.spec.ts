import type { Page, Route } from '@playwright/test';
import { test, expect } from '../lib/guard';

// The Films and Series windows serve one title after the other (review
// 2026-12-22, batch 5). The answers are made up here, so that the test decides
// when each one arrives.

type Answer = (route: Route, path: string) => unknown;

async function answer(page: Page, base: string, answers: Record<string, Answer>) {
  await page.route((u) => u.pathname.startsWith(`${base}/`), (route) => {
    const path = new URL(route.request().url()).pathname.slice(base.length + 1);
    const hit = answers[`${route.request().method()} ${path}`];
    return hit ? hit(route, path) : route.fulfill({ json: [] });
  });
}

test('films: a late answer and a failed button stay with their own film', async ({ page, guard }) => {
  guard.expect('console', /400/);
  let releasesOfOne: Route | undefined;
  let monitorOfOne: Route | undefined;
  await answer(page, '/medias/radarr-1/films', {
    'GET 1/releases': (r) => { releasesOfOne = r; },
    'POST 1/monitor': (r) => { monitorOfOne = r; },
    'POST 2/monitor': (r) => r.fulfill({ status: 400, json: { ok: false, error: 'Radarr said no' } }),
  });
  await page.goto('/medias/radarr-1/films');
  const film = page.locator('#modal-film');
  const open = async (id: number) => {
    await page.locator(`#movies-grid .media-card[data-id="${id}"]`).click();
    await expect(film).toBeFocused();
  };

  await open(1);
  await film.locator('#btn-interactive').click();
  await film.locator('#btn-monitor').click();
  await expect.poll(() => !!releasesOfOne && !!monitorOfOne).toBe(true);
  await page.keyboard.press('Escape');
  await expect(film).toBeHidden();

  await open(2);
  await expect(film.locator('#btn-monitor')).toBeEnabled();
  await monitorOfOne!.fulfill({ status: 400, json: { ok: false, error: 'Film one refused' } });
  await expect(page.locator('#warnings-banner')).toContainText('Smoke Test Movie: Film one refused');
  await expect(page.locator('#prismarr-toasts')).toContainText('Smoke Test Movie: Film one refused'); // in front of the open window
  await expect(film.locator('#search-feedback')).toBeHidden();
  await releasesOfOne!.fulfill({ json: [{ title: 'Release of film one', guid: 'g', indexerId: 1, indexer: 'i', quality: 'q', approved: true, rejections: [], languages: [], scoreDetails: [], customFormatScore: 0, sizeMb: 1, age: 1, protocol: 'usenet' }] });
  await film.locator('#btn-monitor').click();
  await expect(film.locator('#search-feedback')).toContainText('Radarr said no');
  await expect(film.locator('#btn-monitor')).toBeEnabled();
  await expect(film.locator('#releases-tbody tr')).toHaveCount(0);
});

test('series: the file window closes completely and still works after an edit', async ({ page, guard }) => {
  guard.expect('console', /400/);
  const info = { id: 1, title: 'Placeholder Show', path: '/tv/Placeholder Show', monitored: true, qualityProfileId: 1, seasonFolder: true, seriesType: 'standard', tags: [], episodeCount: 11, episodeFileCount: 10, percent: 91, status: 'continuing' };
  await answer(page, '/medias/sonarr-1/series', {
    'GET 1/info': (r) => r.fulfill({ json: info }),
    'POST 1/edit': (r) => r.fulfill({ json: { ok: true } }),
    'POST 1/monitor': (r) => r.fulfill({ status: 400, json: { ok: false, error: 'Sonarr said no' } }),
    'GET 1/rename': (r) => r.fulfill({ json: [{ episodeFileId: 5, seasonNumber: 1, episodeNumbers: [1], existingPath: 'a.mkv', newPath: 'b.mkv' }] }),
    'POST 1/rename': (r) => r.fulfill({ status: 400, json: { ok: false, error: 'Rename refused' } }),
  });
  await answer(page, '/medias/sonarr-1/sonarr', {});
  await page.goto('/medias/sonarr-1/series');
  await page.locator('#series-grid .media-card[data-id="1"]').click();
  const serie = page.locator('#modal-serie');
  const files = page.locator('#ep-filemanager-overlay');
  const backdrop = page.locator('#ep-filemanager-backdrop');
  await expect(serie).toBeFocused();

  await serie.locator('#btn-serie-monitor').click();
  await expect(page.locator('#modal-serie-banner')).toContainText('Sonarr said no');
  await expect(serie.locator('#btn-serie-monitor')).toBeEnabled();

  // Save an edit: the window says so, then closes with its backdrop.
  await serie.locator('#btn-serie-edit').click();
  await files.locator('#edit-save').click();
  await expect(page.locator('#ep-filemanager-feedback')).toBeVisible();
  await expect(files).toBeHidden();
  await expect(backdrop).toBeHidden();
  await expect(serie).toBeVisible();

  // The message line still works afterwards.
  await serie.locator('#btn-serie-rename').click();
  await files.getByRole('button', { name: /rename/i }).last().click();
  await expect(page.locator('#ep-filemanager-feedback-text')).toContainText('Rename refused');
});
