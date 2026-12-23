// Review 2026-12-22, batch 4: actions that reported success (or nothing at
// all) when they had failed: M14, M15, M18, M19, M25, M28.
import { readFileSync, readdirSync } from 'node:fs';
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const flush = async () => { for (let i = 0; i < 6; i++) await new Promise((r) => setImmediate(r)); };
const plain = (v) => JSON.parse(JSON.stringify(v));
const reply = (body, ok = true, status = ok ? 200 : 500) => ({ ok, status, json: () => Promise.resolve(body) });

describe('quick-add resetQaFields (base.html.twig)', () => {
  const type = { value: 'anime' };
  const ctx = runSlice('base.html.twig', 'function resetQaFields(', 'resetQaFields', { document: { getElementById: () => type } });

  it('does not keep "anime" from the previous series', () => {
    ctx.resetQaFields({ type: 'serie', seriesType: 'standard' });
    assert.equal(type.value, 'standard');
    ctx.resetQaFields({ type: 'serie', seriesType: 'anime' });
    assert.equal(type.value, 'anime');
    ctx.resetQaFields({ type: 'serie' });
    assert.equal(type.value, 'standard');
  });
});

describe('watchlist toggle (_quicklook.html.twig)', () => {
  const load = (answer) => {
    const sent = [];
    const ctx = runSlice('_quicklook.html.twig', '/* ── Watchlist toggle', 'wlToggle', {
      BASE: '', fetch: (url, o) => { sent.push(JSON.parse(o.body)); return Promise.resolve(answer); },
    });
    return { ctx, sent };
  };

  it('says what it wants, so a stale page cannot invert it', async () => {
    const { ctx, sent } = load(reply({ action: 'added' }));
    assert.equal(await ctx.wlToggle({ tmdb_id: 1, type: 'tv' }, true), true);
    assert.equal(sent[0].action, 'add');
    await ctx.wlToggle({ tmdb_id: 1, type: 'tv' }, false);
    assert.equal(sent[1].action, 'remove');
  });

  it('rejects when the server failed instead of answering "removed"', async () => {
    await assert.rejects(load(reply({ error: 'x' }, false, 400)).ctx.wlToggle({}, true));
    await assert.rejects(load(reply({ error: 'x' })).ctx.wlToggle({}, true));
  });
});

describe('import lists (radarr/_schema_modal.html.twig)', () => {
  const ctx = runSlice('radarr/_schema_modal.html.twig', '/* ── Payload helpers', 'buildPayload');

  it('gives a new list the values its app needs to accept it', () => {
    assert.deepEqual(plain(ctx.listDefaults({ enableAutomaticAdd: false, shouldMonitor: 'unknown' })), { shouldMonitor: 'all', seriesType: 'standard', seasonFolder: true });
    assert.deepEqual(plain(ctx.listDefaults({ enableAuto: false, minimumAvailability: 'tba' })), { minimumAvailability: 'released' });
    assert.deepEqual(plain(ctx.listDefaults({ enableRss: true })), {});
  });
});

describe('saving an import list (radarr/_schema_modal.html.twig)', () => {
  const TPL = 'radarr/_schema_modal.html.twig';
  const select = (...values) => ({
    options: values.map((value) => ({ value })), value: values[0] ?? '',
    add(o) { this.options.push(o); }, set selectedIndex(i) { this.value = this.options[i]?.value ?? ''; },
  });
  const form = (schema, item, quality, root) => {
    const els = {};
    const el = (id) => (els[id] ??= { value: '', checked: false, classList: { toggle() {}, remove() {}, add() {} } });
    els.quality = quality; els.root = root;
    const { listDefaults, buildPayload } = runSlice(TPL, '/* ── Payload helpers', 'buildPayload');
    const feedback = [];
    const ctx = runSlice(TPL, 'function optionKeys(', 'collectPayload', {
      LISTS: true, MODE: 'default', MID: 'm', I18N: { error_list_required: 'REQUIRED' }, el, listDefaults, buildPayload,
      editingItem: item, currentImpl: schema, renderedValues: {}, document: { querySelectorAll: () => [] },
      Option: function (text, value) { this.value = value; }, showFeedback: (m) => feedback.push(m),
    });
    ctx.fillOptions(schema);
    el('name').value = 'My list';
    return { el, feedback, save: () => { const p = ctx.collectPayload(); return p && plain(p); } };
  };
  const SONARR = { implementation: 'Trakt', enableAutomaticAdd: false, shouldMonitor: 'unknown', qualityProfileId: 0, fields: [] };

  it('sends the profile and folder of a new one, switched on', () => {
    const p = form(SONARR, null, select('4', '6'), select('/tv')).save();
    assert.deepEqual([p.qualityProfileId, p.rootFolderPath, p.enableAutomaticAdd, p.shouldMonitor], [4, '/tv', true, 'all']);
    const r = form({ enabled: false, enableAuto: true, minimumAvailability: 'tba', fields: [] }, null, select('4'), select('/films')).save();
    assert.deepEqual([r.qualityProfileId, r.rootFolderPath, r.enabled, r.enableAuto, r.minimumAvailability], [4, '/films', true, true, 'released']);
  });

  it('keeps what an existing one has, even when the app no longer lists it', () => {
    const item = { id: 2, enableAutomaticAdd: false, shouldMonitor: 'future', qualityProfileId: 9, rootFolderPath: '/gone', fields: [] };
    const p = form(SONARR, item, select('4'), select('/tv')).save();
    assert.deepEqual([p.qualityProfileId, p.rootFolderPath, p.enableAutomaticAdd, p.shouldMonitor], [9, '/gone', false, 'future']);
  });

  it('says what is missing instead of sending a list the app refuses', () => {
    const f = form(SONARR, null, select(), select('/tv'));
    assert.equal(f.save(), null);
    assert.deepEqual(f.feedback, ['REQUIRED']);
  });
});

describe('the pages use these helpers', () => {
  const dir = new URL('../../templates/', import.meta.url);
  const read = (p) => readFileSync(new URL(p, dir), 'utf8');

  it('only one place posts a watchlist toggle', () => {
    const users = readdirSync(dir, { recursive: true }).filter((p) => p.endsWith('.twig')).filter((p) => read(p.replace(/\\/g, '/')).includes('/watchlist/toggle'));
    assert.deepEqual(users, ['_quicklook.html.twig']);
  });

  it('bulk edits and deletes go through bulkSend', () => {
    for (const p of ['media/films.html.twig', 'media/series.html.twig']) {
      const lines = read(p).split('\n').filter((l) => /\/bulk\/(edit|delete)'/.test(l));
      assert.equal(lines.length, 3, p);
      for (const l of lines) assert.match(l, /^\s+bulkSend\(this, /);
    }
  });

  it('quick-add and the filtered actions are wired', () => {
    assert.match(read('base.html.twig'), /\n\s+resetQaFields\(qaItem\);/);
    assert.equal(read('media/series.html.twig').match(/\n\s+bulkCommand\(BASE/g).length, 2);
  });
});

for (const [name, tpl, i18n] of [['films', 'media/films.html.twig', 'FILM_I18N'], ['series', 'media/series.html.twig', 'SERIES_I18N']]) {
  describe(`bulk save (${name})`, () => {
    const load = (post) => {
      const log = [];
      const ctx = runSlice(tpl, '/* ── Bulk save', 'bulkSend', {
        ajaxPost: post,
        closeBulkModal: (id) => log.push(['closed', id]),
        showPageBanner: (msg, type) => log.push([type, msg]),
        [i18n]: { w_unconfirmed: 'UNCONFIRMED', w_generic_error: 'REFUSED', w_bulk_error: 'REFUSED' },
      });
      return { ctx, log };
    };

    it('stops spinning and says the outcome is unknown when no answer came', async () => {
      const { ctx, log } = load(() => Promise.reject(Object.assign(new Error('HTTP 500'), { status: 500 })));
      const btn = {};
      ctx.bulkSend(btn, 'Delete', 'modal-x', '/x', {}, () => log.push('ok'), () => log.push('refused'));
      assert.equal(btn.disabled, true);
      await flush();
      assert.equal(btn.disabled, false);
      assert.equal(btn.innerHTML, 'Delete');
      assert.deepEqual(log, [['closed', 'modal-x'], ['danger', 'UNCONFIRMED']]);
    });

    it('passes a clear refusal on', async () => {
      const { ctx, log } = load(() => Promise.reject(Object.assign(new Error('HTTP 500'), { data: { ok: false, http_code: 400, error: 'Root folder missing' } })));
      ctx.bulkSend({}, '', 'm', '/x', {}, () => log.push('ok'), (d) => log.push(d.error));
      await flush();
      assert.equal(log[1], 'Root folder missing');
    });

    it('hands over the answer otherwise', async () => {
      const ok = load(() => Promise.resolve({ ok: true }));
      ok.ctx.bulkSend({}, '', 'm', '/x', {}, () => ok.log.push('ok'), () => ok.log.push('refused'));
      const no = load(() => Promise.resolve({ ok: false, error: 'E' }));
      no.ctx.bulkSend({}, '', 'm', '/x', {}, () => no.log.push('ok'), (d) => no.log.push(d.error));
      await flush();
      assert.equal(ok.log[1], 'ok');
      assert.equal(no.log[1], 'E');
    });
  });
}

describe('series filtered actions (series.html.twig)', () => {
  const run = async (ids, post) => {
    const sent = [];
    const ctx = runSlice('media/series.html.twig', '/* ── Filtered actions', 'bulkCommand', { ajaxPost: (url, b) => { sent.push([url, b.seriesIds.length]); return post(b, sent.length); } });
    let accepted = null;
    ctx.bulkCommand('/series/bulk/search', ids, (n) => { accepted = n; });
    await flush();
    return { sent, accepted };
  };
  const ids = (n) => Array.from({ length: n }, (_, i) => i + 1);

  it('sends one request, not one per series', async () => {
    const r = await run(ids(40), (b) => Promise.resolve({ ok: true, launched: b.seriesIds.length }));
    assert.deepEqual(r, { sent: [['/series/bulk/search', 40]], accepted: 40 });
  });

  it('counts only what Sonarr accepted', async () => {
    assert.equal((await run(ids(5), () => Promise.resolve({ ok: true, launched: 3, failed: 2 }))).accepted, 3);
    assert.equal((await run(ids(5), () => Promise.reject(new Error('HTTP 502')))).accepted, 0);
    assert.equal((await run(ids(5), () => Promise.resolve({ ok: false }))).accepted, 0);
    assert.equal((await run(ids(5), () => Promise.resolve({ ok: true, cmdId: 1 }))).accepted, 5);
  });

  it('goes past the server limit of 500 per request', async () => {
    const r = await run(ids(1200), (b) => Promise.resolve({ ok: true, launched: b.seriesIds.length }));
    assert.deepEqual(r.sent.map((s) => s[1]), [500, 500, 200]);
    assert.equal(r.accepted, 1200);
  });
});

describe('Bazarr download (bazarr/_search_modal.html.twig)', () => {
  const run = async (answers) => {
    const timers = [];
    const ctx = runSlice('bazarr/_search_modal.html.twig', '/* ── Download job', 'watchDownload', {
      window: {},
      setTimeout: (fn) => { timers.push(fn); return timers.length; },
      fetch: () => { const a = answers.shift(); return a instanceof Error ? Promise.reject(a) : Promise.resolve(reply(a)); },
    });
    const done = [];
    ctx.watchDownload(7, '/job/7', (status, message) => done.push([status, message]));
    for (let i = 0; i < 200 && timers.length && !done.length; i++) { timers.shift()(); await flush(); }
    return done;
  };

  it('waits for Bazarr to finish, and passes its reason on', async () => {
    assert.deepEqual(await run([{ ok: true, status: 'pending' }, new Error('blip'), { ok: true, status: 'running' }, { ok: true, status: 'completed', message: 'done' }]), [['completed', 'done']]);
    assert.deepEqual(await run([{ ok: true, status: 'failed', message: 'All providers are throttled' }]), [['failed', 'All providers are throttled']]);
  });

  it('gives up without claiming anything', async () => {
    assert.deepEqual(await run(Array.from({ length: 300 }, () => ({ ok: true, status: 'running' }))), [['unknown', undefined]]);
  });
});
