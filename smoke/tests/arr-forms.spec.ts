import { test, expect } from '../lib/guard';

// Radarr copies the whole body of a save onto the stored item, so a property
// the form leaves out or misreads is lost. These save one small change and
// check that everything else goes out as it came in.

test('saving a download client changes only the edited field', async ({ page }) => {
  await page.goto('/medias/radarr-1/radarr/clients-telechargement');
  await page.locator('button[data-edit-item]').click();
  const dialog = page.locator('#modal-dc');
  await expect(dialog.getByLabel('Host')).toHaveValue('qbit "lan"');
  await dialog.locator('#modal-dc-name').fill('Renamed');

  const saved = page.waitForRequest((r) => r.method() === 'POST');
  await dialog.locator('#modal-dc-save').click();
  const body = (await saved).postDataJSON();
  expect(body).toMatchObject({ name: 'Renamed', enable: true, removeCompletedDownloads: true, removeFailedDownloads: false, priority: 1 });
  const values = Object.fromEntries(body.fields.map((f: { name: string; value: unknown }) => [f.name, f.value]));
  expect(values).toEqual({ host: 'qbit "lan"', port: 8080, movieCategory: 'radarr' });
});

test('saving a quality definition leaves unlimited sizes and other rows alone', async ({ page }) => {
  await page.goto('/medias/radarr-1/radarr/qualite');
  await page.locator('.quality-def-row[data-def-id="7"] .def-title').fill('Bluray HD');

  const saved = page.waitForRequest((r) => r.method() === 'POST');
  await page.locator('#btn-save-definitions').click();
  const rows = (await saved).postDataJSON();
  expect(rows).toHaveLength(1);
  expect(rows[0]).toMatchObject({ id: 7, title: 'Bluray HD', minSize: 17.1, preferredSize: null, maxSize: null });
});

test('typing one size sends only that size', async ({ page }) => {
  await page.goto('/medias/radarr-1/radarr/qualite');
  const max = page.locator('.quality-def-row[data-def-id="9"] .val-input-max');
  await max.fill('20');
  await max.blur();

  const saved = page.waitForRequest((r) => r.method() === 'POST');
  await page.locator('#btn-save-definitions').click();
  const rows = (await saved).postDataJSON();
  expect(rows).toHaveLength(1);
  expect(rows[0]).toMatchObject({ id: 9, minSize: 33.8, preferredSize: 95 });
  expect(rows[0].maxSize).toBeCloseTo(341.3, 1);
});

test('a custom format keeps conditions with quotes in them', async ({ page }) => {
  await page.goto('/medias/radarr-1/radarr/formats');
  await page.locator('button[data-edit-item]').click();
  await page.locator('#cf-name').fill('DV renamed');

  const saved = page.waitForRequest((r) => r.method() === 'POST');
  await page.locator('#btn-cf-save').click();
  const body = (await saved).postDataJSON();
  expect(body).toMatchObject({ id: 5, name: 'DV renamed' });
  expect(body.specifications).toHaveLength(1);
  expect(body.specifications[0]).toMatchObject({ implementation: 'ReleaseTitleSpecification', fields: [{ name: 'value', value: '\\b(DV|"Dolby Vision")\\b' }] });
});

test('a login method this page does not know stays selected', async ({ page }) => {
  await page.goto('/medias/radarr-1/radarr/parametres');
  await expect(page.locator('select[name="authenticationMethod"]')).toHaveValue('oidc');
  await expect(page.locator('select[name="logLevel"]')).toHaveValue('info');
});
