// drawStackedBar(): the Tautulli page's chart renderer. On a Turbo visit the
// inline page script runs as soon as Turbo inserts it, while the Chart.js
// script it depends on is still loading. When the chart JSON arrived first,
// `new Chart` threw a ReferenceError that the fetch .catch swallowed, leaving
// every graph card blank until a full refresh. It now waits for
// window.prismarrWhenChart() (base.html.twig; see chart-ready.test.mjs).
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const flush = () => new Promise((resolve) => setImmediate(resolve));

function load({ chartLoaded, answer = { categories: ['Mon'], series: [{ name: 'TV', data: [3] }] } }) {
  const built = [];
  const reasons = [];
  function FakeChart(canvas, config) {
    this.canvas = canvas;
    this.config = config;
    this.destroy = () => {};
    built.push(this);
  }
  let release;
  const ready = chartLoaded ? Promise.resolve() : new Promise((resolve) => { release = resolve; });
  const win = { prismarrWhenChart: () => ready };
  if (chartLoaded) win.Chart = FakeChart;
  const els = {
    '#plays-wrap': { style: {} },
    '[data-plays-empty]': { style: {} },
    '#tautulli-plays': { id: 'tautulli-plays' },
  };
  const ctx = runSlice('tautulli/index.html.twig', 'var SERIES_COLORS', 'drawStackedBar', {
    window: win,
    fetch: () => Promise.resolve({
      ok: true,
      json: () => Promise.resolve(answer),
    }),
    chartEmptyText: (el, error) => reasons.push(error),
    frag: (sel) => els[sel] || null,
    charts: {},
    state: { metric: 'plays' },
    fmtDuration: String,
  });
  const finishChartLoad = () => { win.Chart = FakeChart; release(); };
  return { ctx, built, reasons, finishChartLoad };
}

const OPTS = { id: 'tautulli-plays', url: '/tautulli/api/plays', wrap: '#plays-wrap', empty: '[data-plays-empty]' };

describe('drawStackedBar (tautulli/index.html.twig)', () => {
  it('draws once Chart.js finishes loading when the data arrived first', async () => {
    const { ctx, built, finishChartLoad } = load({ chartLoaded: false });
    ctx.drawStackedBar(OPTS);
    await flush();
    assert.equal(built.length, 0, 'must wait for Chart.js, not throw');
    finishChartLoad();
    await flush();
    assert.equal(built.length, 1);
    assert.equal(built[0].canvas.id, 'tautulli-plays');
    assert.deepEqual(built[0].config.data.labels, ['Mon']);
  });

  it('draws straight away when Chart.js is already loaded', async () => {
    const { ctx, built } = load({ chartLoaded: true });
    ctx.drawStackedBar(OPTS);
    await flush();
    assert.equal(built.length, 1);
  });

  it('says why a chart is empty when Tautulli failed', async () => {
    const { ctx, built, reasons } = load({ chartLoaded: true, answer: { categories: [], series: [], error: 'auth' } });
    ctx.drawStackedBar(OPTS);
    await flush();
    assert.equal(built.length, 0);
    assert.deepEqual(reasons, ['auth']);
  });
});
