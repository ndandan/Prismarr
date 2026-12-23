// window.prismarrWhenChart() (base.html.twig) + every page that loads Chart.js.
//
// On a Turbo visit, Turbo re-inserts a page's scripts in order: the external
// chart.umd.min.js gets async=false, but the inline page script after it runs
// the moment it is inserted, before Chart.js has loaded. Drawing then threw a
// ReferenceError (blank graph cards until a full refresh). Pages wait for the
// shared helper before constructing a chart.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { runSlice } from './support/template-script.mjs';

const TEMPLATES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../templates');
const flush = () => new Promise((resolve) => setImmediate(resolve));

function helper({ chartLoaded, script = true }) {
  const listeners = [];
  const win = chartLoaded ? { Chart: function Chart() {} } : {};
  const el = { addEventListener: (type, cb) => { if (type === 'load') listeners.push(cb); } };
  const ctx = runSlice('base.html.twig', 'function prismarrWhenChart(', 'prismarrWhenChart', {
    window: win,
    document: { querySelector: (sel) => (script && sel.indexOf('chart.umd') !== -1 ? el : null) },
    Promise,
  });
  const fireLoad = () => { win.Chart = function Chart() {}; listeners.splice(0).forEach((cb) => cb()); };
  return { when: ctx.prismarrWhenChart, fireLoad };
}

describe('prismarrWhenChart (base.html.twig)', () => {
  it('resolves at once when Chart.js is already loaded', async () => {
    const { when } = helper({ chartLoaded: true });
    let done = false;
    when().then(() => { done = true; });
    await flush();
    assert.equal(done, true);
  });

  it('waits for the Chart.js script to load', async () => {
    const { when, fireLoad } = helper({ chartLoaded: false });
    let done = false;
    when().then(() => { done = true; });
    await flush();
    assert.equal(done, false);
    fireLoad();
    await flush();
    assert.equal(done, true);
  });

  it('does not hang when the page has no Chart.js script', async () => {
    const { when } = helper({ chartLoaded: false, script: false });
    let done = false;
    when().then(() => { done = true; });
    await flush();
    assert.equal(done, true);
  });
});

function walk(dir) {
  return readdirSync(dir).flatMap((name) => {
    const p = path.join(dir, name);
    return statSync(p).isDirectory() ? walk(p) : (p.endsWith('.twig') ? [p] : []);
  });
}

describe('pages that load Chart.js', () => {
  const pages = walk(TEMPLATES).filter((p) => readFileSync(p, 'utf8').includes("asset('static/chart/chart.umd"));

  it('are found (guard against a moved asset path)', () => {
    assert.ok(pages.length >= 3, `expected the Chart.js pages, found ${pages.length}`);
  });

  for (const page of pages) {
    const rel = path.relative(TEMPLATES, page).replace(/\\/g, '/');
    it(`${rel} waits for prismarrWhenChart and never uses a bare Chart global`, () => {
      const src = readFileSync(page, 'utf8');
      assert.match(src, /window\.prismarrWhenChart\(\)/);
      assert.doesNotMatch(src, /new Chart\(/);
    });
  }
});

describe('tracearr refreshCharts (tracearr/index.html.twig)', () => {
  it('draws only after Chart.js is ready', async () => {
    let release;
    const ready = new Promise((resolve) => { release = resolve; });
    const drawn = [];
    const reasons = [];
    const ctx = runSlice('tracearr/index.html.twig', 'function refreshCharts(', 'refreshCharts', {
      window: { prismarrWhenChart: () => ready },
      get: () => Promise.resolve({ ok: true, json: () => Promise.resolve({ plays: {}, quality: {}, error: 'unreachable' }) }),
      URLS: { charts: '/tracearr/api/charts' },
      period: 'month',
      drawChart: (id) => drawn.push(id),
      drawQuality: () => drawn.push('quality'),
      frag: (sel) => sel,
      chartEmptyText: (el, error) => reasons.push([el, error]),
    });
    ctx.refreshCharts();
    await flush();
    assert.deepEqual(drawn, []);
    release();
    await flush();
    assert.deepEqual(drawn, ['plays', 'hour', 'dow', 'platforms', 'concurrent', 'quality']);
    assert.deepEqual(reasons[0], ['[data-tracearr-plays-empty]', 'unreachable']);
    assert.equal(reasons.length, 6, 'every chart says why it is empty');
  });
});

describe('radarr drawDecades (radarr/stats.html.twig)', () => {
  it('builds the decades chart from window.Chart', () => {
    const built = [];
    const ctx = runSlice('radarr/stats.html.twig', 'function drawDecades(', 'drawDecades', {
      window: { Chart: function (el, cfg) { built.push({ el, cfg }); } },
      ctx: { id: 'chart-decades' },
      labels: ['1990', '2000'],
      data: [3, 5],
      _I18N: { chart_films_label: 'Films', tooltip_one: '1 film', tooltip_many_tpl: '__COUNT__ films' },
    });
    ctx.drawDecades();
    assert.equal(built.length, 1);
    assert.equal(built[0].el.id, 'chart-decades');
    assert.deepEqual(built[0].cfg.data.labels, ['1990', '2000']);
  });
});
