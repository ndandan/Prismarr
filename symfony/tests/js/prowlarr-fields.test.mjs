// Review 2026-12-22, M9: a field that holds several values was shown as a
// single-choice list and saved back as one value.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const ctx = runSlice('prowlarr/index.html.twig', '// ── Fields with several values', 'readField', { esc });
const plain = (v) => JSON.parse(JSON.stringify(v));
const field = { name: 'cats', type: 'select', value: [2, 5], selectOptions: [{ value: 2, name: 'Two' }, { value: 5, name: '<Five>' }, { value: 7, name: 'Seven' }] };

describe('multiField', () => {
  it('marks every stored value and escapes names', () => {
    const html = ctx.multiField(field);
    assert.equal((html.match(/aria-pressed="true"/g) || []).length, 2);
    assert.ok(html.includes('&lt;Five&gt;'));
  });
  it('keeps a stored value that is not among the options', () => {
    assert.match(ctx.multiField({ ...field, value: [99] }), /data-val="99"[^>]*aria-pressed="true"/);
  });
});

describe('readField', () => {
  const pills = (...vals) => ({ dataset: { multi: '1' }, querySelectorAll: () => vals.map((v) => ({ dataset: { val: v } })) });
  it('reads all selected values with their original type', () => {
    assert.deepEqual(plain(ctx.readField(field, pills('2', '7'))), [2, 7]);
  });
  it('reads an empty selection as an empty list', () => {
    assert.deepEqual(plain(ctx.readField(field, pills())), []);
  });
  it('leaves a list shown as text alone until it is edited', () => {
    const f = { name: 'x', type: 'tag', value: [1, 2] };
    assert.deepEqual(plain(ctx.readField(f, { type: 'text', dataset: {}, value: '1,2' })), [1, 2]);
    assert.deepEqual(plain(ctx.readField(f, { type: 'text', dataset: {}, value: '1, 3' })), [1, 3]);
  });
  it('still reads the plain types', () => {
    assert.equal(ctx.readField({ type: 'number' }, { type: 'number', dataset: {}, value: '4' }), 4);
    assert.equal(ctx.readField({ type: 'select', value: 1, selectOptions: [{ value: 1 }, { value: 2 }] }, { type: 'select-one', dataset: {}, value: '2' }), 2);
    assert.equal(ctx.readField({ type: 'checkbox' }, { type: 'checkbox', dataset: {}, checked: true }), true);
  });
});
