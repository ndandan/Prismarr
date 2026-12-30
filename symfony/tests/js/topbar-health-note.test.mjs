// renderHealth(): the topbar health popover. A chip may carry a `note` (the
// Gluetun chip: "Login refused", "Leak: …"), shown after the state and
// escaped like the name.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

function el() {
  const classes = new Set();
  return {
    textContent: '',
    innerHTML: '',
    classList: { add: (c) => classes.add(c), remove: (...cs) => cs.forEach((c) => classes.delete(c)), has: (c) => classes.has(c) },
  };
}

function load() {
  const dot = el(), summ = el(), list = el();
  const escHtml = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const ctx = runSlice('base.html.twig', 'var STATUS_I18N', 'renderHealth', {
    dot, summ, list,
    window: { _i18n: { 'health.status_up': 'Up', 'health.status_down': 'Down', 'health.status_unknown': 'Unverified' }, escHtml },
  });
  return { ctx, dot, list };
}

describe('topbar renderHealth chip notes', () => {
  it('shows the note after the state, escaped', () => {
    const { ctx, list } = load();
    ctx.renderHealth({ ok: 0, total: 1, chips: [
      { id: 'gluetun', name: 'Gluetun', status: 'down', latencyMs: null, color: '#14b8a6', note: 'Leak: <b>x</b>' },
    ] });

    assert.match(list.innerHTML, /Down · Leak: &lt;b&gt;x&lt;\/b&gt;/);
    assert.doesNotMatch(list.innerHTML, /<b>x<\/b>/);
  });

  it('shows an unverified chip in grey', () => {
    const { ctx, list } = load();
    ctx.renderHealth({ ok: 0, total: 0, chips: [
      { id: 'gluetun', name: 'Gluetun', status: 'unknown', latencyMs: null, color: '#14b8a6', note: null },
    ] });

    assert.match(list.innerHTML, /prismarr-health-row-dot is-unk"/);
    assert.match(list.innerHTML, />Unverified</);
  });

  it('renders chips without a note as before', () => {
    const { ctx, list } = load();
    ctx.renderHealth({ ok: 1, total: 1, chips: [
      { id: 'deluge', name: 'Deluge', status: 'up', latencyMs: 12, color: '#3e7bbf' },
    ] });

    assert.match(list.innerHTML, /Up · 12 ms</);
    assert.doesNotMatch(list.innerHTML, /undefined|null/);
  });
});
