// Review 2026-12-22, M3: Seerr replaces the whole server on save. Anime
// settings that were never set were saved as the first profile and folder, and
// options this form doesn't show were dropped.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const ctx = runSlice('jellyseerr/settings/services.html.twig', '// ── Server payload', 'serverPayload');
const plain = (v) => JSON.parse(JSON.stringify(v));

describe('serverPayload', () => {
  it('keeps the options this form does not show, without the read-only id', () => {
    const out = plain(ctx.serverPayload({ id: 0, monitorNewItems: 'all', name: 'old' }, { name: 'new' }));
    assert.deepEqual(out, { monitorNewItems: 'all', name: 'new' });
  });
  it('drops the anime settings left on "same as standard"', () => {
    const out = plain(ctx.serverPayload(
      { id: 1, activeAnimeProfileId: 4, activeAnimeProfileName: 'Anime', activeAnimeDirectory: '/anime' },
      { activeAnimeProfileId: null, activeAnimeProfileName: null, activeAnimeDirectory: null },
    ));
    assert.deepEqual(out, {});
  });
  it('sends anime settings that are set', () => {
    assert.equal(ctx.serverPayload({}, { activeAnimeProfileId: 4 }).activeAnimeProfileId, 4);
  });
});

describe('parseTags', () => {
  it('sends tag ids as numbers', () => {
    assert.deepEqual(plain(ctx.parseTags(' 1, 12,,')), [1, 12]);
  });
});
