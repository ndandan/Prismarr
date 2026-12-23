// Review 2026-12-22, M10 + M12: the Seerr settings pages posted every field on
// each save, including the ones they had failed to load or could not show, and
// a 4K permission could never be taken away.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const ctx = runSlice('jellyseerr/_settings_helpers.html.twig', '// ── Seerr settings forms', 'permissionBits');
const plain = (v) => JSON.parse(JSON.stringify(v));

describe('changedValues', () => {
  it('returns only what differs from the page as it was loaded', () => {
    assert.deepEqual(plain(ctx.changedValues({ a: 'x', b: true, q: { n: 1 } }, { a: 'x', b: false, q: { n: 1 } })), { b: false });
    assert.deepEqual(plain(ctx.changedValues({ a: '' }, { a: '' })), {});
  });
});

describe('fieldValue', () => {
  it('reads the loaded and the current state of each kind of field', () => {
    const box = { type: 'checkbox', checked: false, defaultChecked: true };
    assert.deepEqual([ctx.fieldValue(box, true), ctx.fieldValue(box)], [true, false]);
    const text = { type: 'text', value: 'new', defaultValue: 'old' };
    assert.deepEqual([ctx.fieldValue(text, true), ctx.fieldValue(text)], ['old', 'new']);
    const select = { type: 'select-one', value: 'fr', options: [{ value: '' }, { value: 'pt-BR', defaultSelected: true }, { value: 'fr' }] };
    assert.deepEqual([ctx.fieldValue(select, true), ctx.fieldValue(select)], ['pt-BR', 'fr']);
    assert.equal(ctx.fieldValue({ type: 'select-one', value: 'fr', options: [{ value: '' }, { value: 'fr' }] }, true), '');
  });
});

describe('languageValue', () => {
  const box = (value, checked, defaultChecked = checked) => ({ type: 'checkbox', value, checked, defaultChecked });
  it('joins the ticked languages', () => {
    assert.equal(ctx.languageValue([box('en', true), box('fr', false), box('pt', true)]), 'en|pt');
  });
  it('keeps "server" or "all" alone, and drops it once a language is ticked', () => {
    assert.equal(ctx.languageValue([box('server', true), box('en', false)]), 'server');
    assert.equal(ctx.languageValue([box('server', true), box('en', true, false)]), 'en');
    assert.equal(ctx.languageValue([box('all', true), box('en', true, false)], true), 'all');
  });
});

describe('settingsPayload', () => {
  it('sends stored values as they were, with the changes on top', () => {
    const out = ctx.settingsPayload({ username: 'a', locale: 'pt-BR', email: null, watchlistSyncTv: true, globalMovieQuotaLimit: 3 }, { username: 'b' });
    assert.deepEqual(plain(out), { username: 'b', locale: 'pt-BR', watchlistSyncTv: true });
  });
});

describe('permissionBits', () => {
  const row = (bit, checked, extra = {}) => ({ bit, checked, disabled: false, locked: false, ...extra });
  it('takes away a 4K permission that was unticked', () => {
    assert.equal(ctx.permissionBits([row(32, true), row(1024, false)], 32 | 1024), 32);
  });
  it('keeps a 4K permission that cannot be edited because there is no 4K server', () => {
    assert.equal(ctx.permissionBits([row(32, true), row(1024, true, { disabled: true, locked: true })], 32 | 1024), 32 | 1024);
    assert.equal(ctx.permissionBits([row(32, true), row(1024, false, { disabled: true, locked: true })], 32), 32);
  });
  it('keeps permissions this page does not list', () => {
    assert.equal(ctx.permissionBits([row(32, false)], 32 | 64 | 4), 64 | 4);
  });
  it('leaves out what a ticked parent already covers', () => {
    assert.equal(ctx.permissionBits([row(16, true), row(8192, true, { disabled: true })], 16), 16);
  });
});
