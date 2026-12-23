// Review 2026-12-22, batch 5: windows that are used for one title after the
// other. A late answer for the previous title must not touch the open one
// (M30, M31, M34), and the series file window must close as a whole (M37) and
// keep its message line (M38).
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const flush = async () => { for (let i = 0; i < 4; i++) await new Promise((r) => setImmediate(r)); };
const source = (tpl) => readFileSync(new URL(`../../templates/${tpl}`, import.meta.url), 'utf8');
const i18n = new Proxy({}, { get: (_, k) => String(k) });

// Elements are made on first use and remembered by id.
function page() {
  const els = {};
  const element = () => ({
    style: {}, dataset: {}, innerHTML: '', textContent: '', className: '', disabled: false, children: [],
    classList: { add() {}, remove() {}, contains: () => false },
    appendChild(c) { this.children.push(c); }, setAttribute() {}, querySelectorAll: () => [], querySelector: () => null,
  });
  const waiting = [];
  const said = [];
  const ask = (url) => new Promise((resolve, reject) => waiting.push({ url, resolve, reject }));
  const say = (msg, type) => said.push(`${type}: ${msg}`);
  return {
    els, waiting, said, element,
    el: (id) => (els[id] ||= element()),
    async answer(i, value) { waiting[i].resolve(value); await flush(); },
    async fail(i, err = new Error('HTTP 502')) { waiting[i].reject(err); await flush(); },
    globals(extra = {}) {
      const el = this.el;
      return {
        document: { getElementById: el, querySelector: () => null, createElement: element },
        BASE: '', INSTANCE_SLUG: 'x', DEFAULT_RADARR_SLUG: 'x', DEFAULT_SONARR_SLUG: 'x',
        FILM_I18N: i18n, SERIES_I18N: i18n, tpl: (s) => s, esc: (s) => String(s),
        ajaxGet: ask, ajaxPost: ask, setTimeout() {}, clearInterval() {},
        ...extra,
      };
    },
  };
}

describe('film window', () => {
  const load = (fn, extra) => {
    const p = page();
    const rendered = [];
    p.rendered = rendered;
    const visit = runSlice('media/films.html.twig', '/* ── Modal commands', 'movieGuard', p.globals());
    p.visit = visit;
    const { movieReporter } = runSlice('media/films.html.twig', 'function movieReporter(', 'movieReporter', {
      movieGuard: visit.movieGuard, currentMovie: { title: 'Old Film' }, showPageBanner: (m, t) => p.said.push(`page ${t}: ${m}`),
      window: { _prismarrToast: (m, t) => p.said.push(`toast ${t}: ${m}`) },
    });
    p.reporter = movieReporter;
    p.ctx = runSlice('media/films.html.twig', `function ${fn}(`, fn, p.globals({
      movieGuard: visit.movieGuard,
      renderReleases: (r) => rendered.push(r),
      buildCreditCard: (c) => ({ card: c.personName }),
      movieReporter, inSearchFeedback: (m, t) => p.said.push(`${t}: ${m}`),
      failText: (e) => (e.data && e.data.error) || 'network',
      showSearchFeedback: (m, t) => p.said.push(`${t}: ${m}`),
      currentMovie: null, currentReleases: [], releasesSeq: 0, RELEASES_LOADING: 'SPINNER',
      ...extra,
    }));
    return p;
  };

  it('shows the releases of the film they were asked for', async () => {
    const p = load('loadReleases');
    p.ctx.loadReleases(1);
    await p.answer(0, [{ guid: 'a' }]);
    assert.equal(p.rendered.length, 1);
  });

  it('drops releases that arrive after another film was opened', async () => {
    const p = load('loadReleases');
    p.ctx.loadReleases(1);
    p.visit.leaveMovie();
    await p.answer(0, [{ guid: 'a' }]);
    assert.equal(p.rendered.length, 0);
  });

  it('shows the spinner again after a failed search', async () => {
    const p = load('loadReleases');
    p.ctx.loadReleases(1);
    await p.fail(0);
    assert.match(p.el('releases-loading').innerHTML, /text-danger/);
    p.ctx.loadReleases(1);
    assert.equal(p.el('releases-loading').innerHTML, 'SPINNER');
  });

  it('drops a cast that arrives after another film was opened', async () => {
    const p = load('loadCredits');
    p.ctx.loadCredits(1);
    p.visit.leaveMovie();
    p.waiting[1].resolve({});
    await p.answer(0, [{ type: 'cast', personName: 'Old', personTmdbId: 1 }]);
    assert.equal(p.el('cast-scroll').children.length, 0);
  });

  it('names the film above the page when it failed after the user moved on', () => {
    const p = load('loadReleases');
    const inWindow = [];
    const report = p.reporter((m, t) => inWindow.push(`${t}: ${m}`));
    report('in time', 'danger');
    p.visit.leaveMovie();
    report('too late', 'danger');
    report('done', 'success'); // nobody needs that one any more
    assert.deepEqual(inWindow, ['danger: in time']);
    assert.deepEqual(p.said, ['page danger: Old Film: too late', 'toast danger: Old Film: too late']);
  });

  it('puts the star back and says so when following a person fails', async () => {
    for (const bad of ['reject', 'refused']) {
      const p = load('toggleFollow');
      const svg = { fill: 'none', setAttribute(k, v) { this[k] = v; } };
      const cls = new Set();
      const bm = { dataset: { tmdb: '5' }, querySelector: () => svg, classList: { contains: (c) => cls.has(c), toggle: (c, on) => (on ? cls.add(c) : cls.delete(c)) } };
      const following = {};
      p.ctx.toggleFollow(bm, following);
      assert.ok(cls.has('active'));
      if (bad === 'reject') await p.fail(0); else await p.answer(0, { ok: false });
      assert.equal(cls.has('active'), false, bad);
      assert.equal(svg.fill, 'none');
      assert.deepEqual(following, {});
      assert.equal(p.said.length, 1);
    }
  });
});

describe('series window', () => {
  const load = (fn, extra = {}) => {
    const p = page();
    p.el('modal-serie-title').textContent = 'Old Show';
    p.visit = runSlice('media/series.html.twig', '/* ── Which series is open', 'fileReporter', p.globals({
      SEARCH_ICON: 'S', REFRESH_ICON: 'R', HISTORY_ICON: 'H', FILES_ICON: 'F', EDIT_ICON: 'E',
      showBanner: (m, t) => p.said.push(`${t}: ${m}`), showPageBanner: (m, t, id) => p.said.push(`page ${id} ${t}: ${m}`), currentId: '7',
      window: { _prismarrToast: (m, t) => p.said.push(`toast ${t}: ${m}`) },
      ...(extra.esc ? { esc: extra.esc } : {}),
    }));
    p.rendered = [];
    p.ctx = runSlice('media/series.html.twig', `function ${fn}(`, fn, p.globals({
      serieReporter: p.visit.serieReporter,
      renderEpReleases: (r) => p.rendered.push(r),
      closeFileOverlay() {}, fileOverlayOpen: false,
      searchInProgress: false, epReleasesSeq: 0, currentEpReleases: [],
      ...extra,
    }));
    return p;
  };

  it('gives every button back when another series is opened', () => {
    const p = load('postAction');
    const ids = ['monitor', 'refresh', 'search', 'delete', 'history', 'files', 'edit'].map((n) => `btn-serie-${n}`);
    for (const id of ids) p.el(id).disabled = true;
    for (const id of ids.filter((i) => !/monitor|delete/.test(i))) p.el(id).innerHTML = 'spinner';
    p.visit.resetSerieButtons();
    for (const id of ids) assert.equal(p.el(id).disabled, false, id);
    for (const id of ids) assert.doesNotMatch(p.el(id).innerHTML, /spinner/, id);
  });

  it('postAction always says why it failed, and always hands the button back', async () => {
    for (const [answer, text] of [[{ ok: true, json: async () => ({ ok: false, error: '<b>no</b>' }) }, 'danger: esc(<b>no</b>)'], [null, 'danger: esc(d_network_error)']]) {
      let undone = 0;
      const p = load('postAction', { esc: (s) => `esc(${s})`, fetch: () => (answer ? Promise.resolve(answer) : Promise.reject(new Error('down'))) });
      p.ctx.postAction('/x', {}, null, () => { undone++; });
      await flush();
      assert.equal(undone, 1);
      assert.deepEqual(p.said, [text]);
    }
  });

  it('puts a failure of the previous series above the page, with its name', async () => {
    let reject;
    const p = load('postAction', { fetch: () => new Promise((_, r) => { reject = r; }) });
    p.ctx.postAction('/x', {}, null, () => {});
    p.visit.leaveSerie();
    p.el('modal-serie-title').textContent = 'New Show';
    reject(new Error('down'));
    await flush();
    assert.deepEqual(p.said, ['page 7 danger: Old Show: d_network_error', 'toast danger: Old Show: d_network_error']);
  });

  it('shows only the releases of the last search', async () => {
    const p = load('loadEpReleases');
    p.ctx.loadEpReleases('/ep/1', 'Title 1', 'LOADING', 'ERR');
    p.ctx.loadEpReleases('/ep/2', 'Title 2', 'LOADING', 'ERR');
    await p.answer(0, [{ guid: 'old' }]);
    assert.equal(p.rendered.length, 0);
    assert.equal(p.ctx.searchInProgress, true, 'the second search still runs');
    await p.answer(1, [{ guid: 'new' }]);
    assert.equal(p.rendered[0][0].guid, 'new');
    assert.equal(p.ctx.searchInProgress, false);
  });

  it('starts every release search with a spinner, also after a failure', async () => {
    const p = load('loadEpReleases');
    p.ctx.loadEpReleases('/ep/1', 'T', 'LOADING', 'ERR');
    await p.fail(0);
    assert.match(p.el('ep-releases-loading').innerHTML, /ERR/);
    p.ctx.loadEpReleases('/ep/1', 'T', 'LOADING', 'ERR');
    assert.equal(p.el('ep-releases-loading').innerHTML, 'LOADING');
  });
});

// The helpers above only help where they are used.
describe('both windows use them', () => {
  const films = source('media/films.html.twig').replace(/\r/g, '');
  const series = source('media/series.html.twig').replace(/\r/g, '');

  it('opening or closing a title starts a new visit and frees the buttons', () => {
    assert.match(films, /'show\.bs\.modal', function \(event\) \{\n\s+leaveMovie\(\);[\s\S]{0,500}getElementById\('btn-monitor'\)\.disabled = false;/);
    assert.match(films, /'hidden\.bs\.modal', function \(\) \{\n\s+leaveMovie\(\);/);
    assert.match(series, /'show\.bs\.modal', function \(event\) \{\n\s+leaveSerie\(\);\n\s+resetSerieButtons\(\);/);
    assert.match(series, /'hidden\.bs\.modal', function\(\) \{\n\s+leaveSerie\(\);/);
  });

  it('the open title is only changed by its own answers', () => {
    assert.match(films, /if \(live\(\)\) \{\n\s+currentMovie = data\.movie;/);
    assert.match(films, /if \(!live\(\)\) return;\n\s+currentMonitored = data\.monitored;/);
    assert.match(series, /if \(!live\(\)\) return;\n\s+currentMonitored = data\.monitored;/);
  });

  it('no timer reloads the episodes of whatever series is open by then', () => {
    assert.doesNotMatch(series, /setTimeout\(loadEpisodes/);
    for (const m of series.matchAll(/^.*\bloadEpisodes\(\);.*$/gm)) {
      if (/^    loadEpisodes\(\);$/.test(m[0])) continue; // the open handler itself
      assert.match(m[0], /[lL]ive\(\)|== currentId/, m[0].trim());
    }
  });

  it('a new title starts without the last one\'s messages, and is not reloaded for it', () => {
    assert.match(films, /'show\.bs\.modal', function \(event\) \{[\s\S]{0,900}deleteStatus\.remove\(\);/);
    assert.match(films, /if \(!live\(\)\) \{[^}]*removeMovie\(movieId\);\n\s+return;\n\s+\}\n\s+setTimeout\(function\(\) \{\n\s+safeReload/);
    assert.match(series, /if \(!live\(\)\) return;\n\s+showBanner\(SERIES_I18N\.d_file_deleted/);
    assert.match(series, /if \(load !== episodesSeq\) return;\n\s+epContainer\.innerHTML = '<div class="text-danger/);
  });
});

describe('series file window', () => {
  const load = () => {
    const p = page();
    p.modal = { style: {} };
    p.ctx = runSlice('media/series.html.twig', 'var fileOverlayOpen', 'closeFileOverlay', p.globals({ modalEl: p.modal, FILE_OVERLAY_LOADING: 'SPINNER' }));
    return p;
  };

  it('starts from a spinner built in the script: after "Back" the page can hold an error', () => {
    for (const tpl of ['media/films.html.twig', 'media/series.html.twig', 'decouverte/index.html.twig']) {
      assert.doesNotMatch(source(tpl), /_LOADING = .*\.innerHTML/, tpl);
    }
  });

  it('closes with its backdrop, and gives the series window back', () => {
    const p = load();
    p.ctx.openFileOverlay();
    assert.equal(p.modal.style.visibility, 'hidden');
    p.ctx.closeFileOverlay();
    assert.equal(p.el('ep-filemanager-backdrop').style.display, 'none');
    assert.equal(p.modal.style.visibility, '');
  });

  it('knows when it was closed or opened for something else', () => {
    const p = load();
    const first = p.ctx.openFileOverlay();
    assert.equal(first(), true);
    p.ctx.closeFileOverlay();
    assert.equal(first(), false);
    const second = p.ctx.openFileOverlay();
    assert.equal(first(), false);
    assert.equal(second(), true);
  });

  it('starts with a spinner and without the last message', () => {
    const p = load();
    p.el('ep-filemanager-loading').innerHTML = 'old error';
    p.el('ep-filemanager-feedback').style.display = '';
    p.ctx.openFileOverlay();
    assert.equal(p.el('ep-filemanager-loading').innerHTML, 'SPINNER');
    assert.equal(p.el('ep-filemanager-feedback').style.display, 'none');
  });

  it('is only ever closed through closeFileOverlay()', () => {
    const src = source('media/series.html.twig');
    assert.equal(src.split("getElementById('ep-filemanager-overlay').style.display = 'none'").length, 2, 'closeFileOverlay() only');
    assert.doesNotMatch(src, /\boverlay\.style\.display = 'none'/);
  });

  it('writes messages through showFmFeedback(), which keeps the text element', () => {
    const src = source('media/series.html.twig');
    assert.doesNotMatch(src, /var fb = document\.getElementById\('ep-filemanager-feedback'\)/);
  });
});

describe('quick-look', () => {
  const load = () => {
    const p = page();
    const body = p.element();
    const win = { location: { href: 'here' } };
    const opened = [];
    const fetches = [];
    const ctx = runSlice('_quicklook.html.twig', '/* ── One quick-look at a time', 'qlOpenUrl', {
      window: win, QL_ERROR: 'Could not load',
      qlOpen: () => opened.push(1), qlBody: () => body, esc: String,
      qlClose() { ctx.qlTurn(); }, // the real one: see the source check below
      fetch: (url) => new Promise((resolve, reject) => fetches.push({ url, resolve: (html, ok = true) => resolve({ ok, text: async () => html }), reject })),
    });
    win.escHtml = String;
    return { ctx, body, win, fetches, opened };
  };

  it('shows the last item asked for', async () => {
    const q = load();
    q.ctx.qlOpenUrl('/a');
    q.ctx.qlOpenUrl('/b');
    q.fetches[1].resolve('<p>B</p>');
    await flush();
    q.fetches[0].resolve('<p>A</p>');
    await flush();
    assert.equal(q.body.innerHTML, '<p>B</p>');
  });

  it('does not jump to the page once it was closed', async () => {
    const q = load();
    q.ctx.qlOpenUrl('/a', '/films');
    q.ctx.qlClose();
    q.fetches[0].reject(new Error('down'));
    await flush();
    assert.equal(q.win.location.href, 'here');
    assert.match(source('_quicklook.html.twig'), /function qlClose\(\) \{\s+qlTurn\(\);/);
  });

  it('says so when it cannot load and there is no page to go to', async () => {
    for (const how of ['reject', 'empty']) {
      const q = load();
      q.ctx.qlOpenUrl('/a');
      if (how === 'reject') q.fetches[0].reject(new Error('down')); else q.fetches[0].resolve('', false);
      await flush();
      assert.match(q.body.innerHTML, /Could not load/, how);
    }
  });

  it('runs a fallback function, also when the server answers with its error box', async () => {
    for (const html of ['', '<div class="ql-error">nope</div>']) {
      const q = load();
      let ran = 0;
      q.ctx.qlOpenUrl('/a', () => { ran++; });
      q.fetches[0].resolve(html);
      await flush();
      assert.equal(ran, 1);
    }
  });

  it('is opened through openUrl() everywhere', () => {
    for (const tpl of ['base.html.twig', 'decouverte/explorer.html.twig']) assert.doesNotMatch(source(tpl), /prismarrQl\.open\(\)/, tpl);
  });
});

describe('Discover detail window', () => {
  it('shows the last title asked for, and nothing after it was closed', async () => {
    const shown = [];
    const fetches = [];
    const loading = { innerHTML: '' };
    const ctx = runSlice('decouverte/index.html.twig', 'function loadDetail(', 'loadDetail', {
      BASE: '', TMDB_I18N: i18n, escHtml: String, detailLoading: loading, openDetailModal() {}, detailSeq: 0,
      renderDetail: (d) => shown.push(d.id),
      fetch: () => new Promise((resolve) => fetches.push((id) => resolve({ json: async () => ({ id }) }))),
    });
    ctx.loadDetail('movie', 1);
    ctx.loadDetail('movie', 2);
    fetches[1](2);
    await flush();
    fetches[0](1);
    await flush();
    assert.deepEqual(shown, [2]);
    ctx.loadDetail('movie', 3);
    ctx.detailSeq++; // closeDetailModal()
    fetches[2](3);
    await flush();
    assert.deepEqual(shown, [2]);
    assert.match(source('decouverte/index.html.twig'), /function closeDetailModal\(\) \{\s+detailSeq\+\+;/);
  });
});
