// Review 2026-12-22, batch 5: buttons that did nothing, or failed without a
// word (M39, M40, M45, M48 and the older *arr buttons).
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const flush = async () => { for (let i = 0; i < 6; i++) await new Promise((r) => setImmediate(r)); };
const plain = (v) => JSON.parse(JSON.stringify(v));
const source = (tpl) => readFileSync(new URL(`../../templates/${tpl}`, import.meta.url), 'utf8');

describe('subtitle search from inside the quick-look (M39)', () => {
  // The quick-look is not a Bootstrap window, but looks like one (.modal.show).
  // Bootstrap's own toggle hides the open window first, finds no instance for
  // this one, and throws.
  const load = (quicklook) => {
    const did = [];
    const ctx = runSlice('bazarr/_search_modal.html.twig', 'function openSearchModal(', 'openSearchModal', {
      quicklookOpen: () => quicklook,
      triggerEl: () => ({ click: () => did.push('toggle') }),
      modalEl: () => ({ id: 'MODAL', setAttribute() {} }),
      window: { tabler: { Modal: { getOrCreateInstance: (m) => ({ show: () => did.push(`show ${m.id}`) }) } } },
    });
    ctx.openSearchModal();
    return did;
  };
  it('opens on top of the quick-look', () => assert.deepEqual(load(true), ['show MODAL']));
  it('uses the normal toggle elsewhere', () => assert.deepEqual(load(false), ['toggle']));
  it('is what every search goes through', () => assert.match(source('bazarr/_search_modal.html.twig'), /function doSearch\([\s\S]{0,500}\n\s+openSearchModal\(\);/));
});

describe('quick-add lookup (M40)', () => {
  const load = (answer) => {
    const urls = [];
    const ctx = runSlice('base.html.twig', '/* ── Quick-add lookup', 'qaResolve', {
      BASE: '', fetch: (u) => { urls.push(u); return answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer); },
    });
    return { ctx, urls };
  };
  const reply = (body, ok = true) => ({ ok, json: async () => body });

  it('does not ask TMDb about a series that has no TMDb id', async () => {
    const q = load(reply({}));
    assert.equal(await q.ctx.qaResolve({ type: 'serie', id: 121361, tvdbId: 121361 }), null);
    assert.deepEqual(q.urls, []);
  });
  it('falls back to the default instance when TMDb is off, unknown or down', async () => {
    for (const a of [reply({ error: 'not found' }, false), reply({ error: 'x' }), new Error('down')]) {
      assert.equal(await load(a).ctx.qaResolve({ type: 'film', id: 603, tmdbId: 603 }), null);
    }
  });
  it('returns what TMDb and the instances say', async () => {
    const q = load(reply({ candidates: [{ slug: 'radarr-1' }], instances: [] }));
    assert.equal((await q.ctx.qaResolve({ type: 'film', id: 603 })).candidates.length, 1);
    assert.deepEqual(q.urls, ['/decouverte/resolve/movie/603']);
  });
});

describe('search result without a preview (M40)', () => {
  it('offers to add it instead of showing an empty window', () => {
    const calls = [];
    const added = [];
    const ctx = runSlice('base.html.twig', 'function openDetailFor(', 'openDetailFor', {
      BASE: '', window: { prismarrQl: { openUrl: (u, f) => calls.push([u, f]) } }, closeResults() {}, quickAddFor: (i) => added.push(i.id),
    });
    ctx.openDetailFor({ type: 'film', id: 603, tmdbId: 603 });
    calls[0][1]();
    assert.deepEqual(added, [603]);
    ctx.openDetailFor({ type: 'serie', id: 5 });
    assert.deepEqual(added, [603, 5]);
    ctx.openDetailFor({ type: 'film', id: 9, inLibrary: true, instance: { slug: 'radarr-1' } });
    assert.equal(calls[1][1], undefined, 'a film you have is not offered again');
  });
});

for (const app of ['radarr', 'sonarr']) {
  describe(`metadata switch (${app}, M45)`, () => {
    it('sends the whole item back with only the switch changed', () => {
      const ctx = runSlice(`${app}/metadata.html.twig`, 'function toggledMetadata(', 'toggledMetadata');
      const item = { id: 1, name: 'Kodi', enable: false, implementation: 'XbmcMetadata', configContract: 'XbmcMetadataSettings', fields: [{ name: 'movieMetadata', value: true }], tags: [] };
      const btn = { closest: () => ({ querySelector: () => ({ dataset: { editItem: JSON.stringify(item) } }) }) };
      assert.deepEqual(plain(ctx.toggledMetadata(btn)), { ...item, enable: true });
      assert.match(source(`${app}/metadata.html.twig`), /body: JSON\.stringify\(toggledMetadata\(btn\)\)/);
    });
  });
}

describe('concurrent streams chart (M48)', () => {
  it('draws the maximum as a line over the stack, not on top of it', () => {
    const ctx = runSlice('tautulli/index.html.twig', 'function chartDataset(', 'chartDataset', { SERIES_COLORS: {} });
    assert.equal(ctx.chartDataset({ name: 'Direct Play', data: [3] }).type, 'bar');
    const max = ctx.chartDataset({ name: 'Max. Concurrent Streams', data: [4] });
    assert.equal(max.type, 'line');
    assert.equal(max.fill, false);
    assert.ok(max.order < 0, 'in front of the bars: Chart.js draws the last dataset first');
  });
});

describe('import list that needs a sign-in', () => {
  it('says where to add it instead of showing "startOAuth"', () => {
    const src = source('radarr/_schema_modal.html.twig');
    assert.match(src, /case 'oAuth':[\s\S]{0,400}I18N\.oauth_help/);
  });
});

// Every call that changes something must say when it failed. A catch that only
// gives the button back looks like a button that does nothing.
describe('*arr pages report failed actions', () => {
  // The whole expression starting at `at`, up to its `;` or the end of what holds it.
  function expression(src, at) {
    let depth = 0;
    let quote = '';
    for (let i = at; i < src.length; i++) {
      const c = src[i];
      if (quote) { if (c === '\\') i++; else if (c === quote) quote = ''; continue; }
      if (c === '/' && src[i + 1] === '/') { i = src.indexOf('\n', i); continue; }
      if (c === "'" || c === '"') quote = c;
      else if ('([{'.includes(c)) depth++;
      else if (')]}'.includes(c)) { if (--depth < 0) return src.slice(at, i); } else if (c === ';' && depth === 0) return src.slice(at, i);
    }
    throw new Error('unbalanced');
  }

  // Follow-ups nobody clicked for: a failure is harmless and shows up elsewhere.
  const BACKGROUND = /\/queue\/' \+ queueId \+ '\/delete', \{ blacklist|\/rescan'|\/command\/refresh-downloads'|\/queue\/refresh'/;
  // settle(false) and next count the failures and report them together.
  const SAYS = /Banner|Feedback|Toast|StatusMsg|Failed\(|failed\(|say\(|report\(|settle\(false\)|\(next, next\)|result\.innerHTML|progCell\.innerHTML|resultEl\.textContent|importBtn\.textContent|alert\(/;

  for (const tpl of ['media/films.html.twig', 'media/series.html.twig', 'media/series_missing.html.twig', 'media/series_blocklist.html.twig', 'radarr/metadata.html.twig', 'sonarr/metadata.html.twig']) {
    it(tpl, () => {
      const src = source(tpl).replace(/\r/g, '');
      const silent = [];
      for (const m of src.matchAll(/(?:ajaxPost|fetch)\(/g)) {
        const before = src.slice(Math.max(0, m.index - 24), m.index);
        if (/function $|return $|\.push\($/.test(before)) continue;
        const e = expression(src, m.index);
        if (m[0] === 'fetch(' && !e.includes("method: 'POST'")) continue;
        if (BACKGROUND.test(e.split('.then(')[0])) continue;
        const at = Math.max(e.lastIndexOf('.catch('), e.replace(/\}, function \(/g, '},  function(').lastIndexOf('},  function('), e.lastIndexOf('}, function('), e.lastIndexOf('.then(next, next)'));
        if (at === -1 || !SAYS.test(e.slice(at))) silent.push(`${src.slice(0, m.index).split('\n').length}: ${e.slice(0, 150).replace(/\s+/g, ' ')}`);
      }
      assert.deepEqual(silent, [], silent.join("\n"));
    });
  }
});
