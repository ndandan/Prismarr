// Review 2026-12-22, batch 6: the LOW findings that live in inline scripts.
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const flush = async () => { for (let i = 0; i < 6; i++) await new Promise((r) => setImmediate(r)); };
const source = (tpl) => readFileSync(new URL(`../../templates/${tpl}`, import.meta.url), 'utf8').replace(/\r/g, '');
const words = new Proxy({}, { get: (_, k) => String(k) });
const plain = (v) => JSON.parse(JSON.stringify(v));

// fetch() whose answers the test gives by hand.
function network() {
  const calls = [];
  const fetch = (url) => new Promise((resolve, reject) => calls.push({
    url,
    json: async (body, status = 200) => { resolve({ ok: status < 400, status, json: async () => body, text: async () => body }); await flush(); },
    fail: async () => { reject(new Error('down')); await flush(); },
  }));
  return { calls, fetch };
}

function elements() {
  const els = {};
  return { els, get: (id) => (els[id] ||= { id, style: {}, dataset: {}, className: '', textContent: '', innerHTML: '', value: '', options: [], disabled: false }) };
}

const select = (values, value = values[0]) => ({
  value, options: values.map((v) => ({ value: v })), add(o) { this.options.push(o); },
});

describe('quick-add options', () => {
  const load = () => {
    const net = network();
    const dom = elements();
    const filled = [];
    const ctx = runSlice('base.html.twig', '/* ── Quick-add options', 'loadProfilesFolders', {
      BASE: '', qaCache: {}, qaSeq: 1, qaSelectedSlug: 'a', fetch: net.fetch,
      fillSelects: (film, d) => filled.push((d.profiles || []).map((p) => p.id).join()),
      document: { getElementById: dom.get }, window: { _i18n: {} },
    });
    return { ...net, dom, filled, ctx };
  };

  it('empties the lists while the next instance loads, and says so when it is down', async () => {
    const p = load();
    p.ctx.loadProfilesFolders(true, 'a');
    assert.deepEqual(p.filled, ['']);
    await p.calls[0].json({ error: 'guard' }, 503);
    await p.calls[1].json([]);
    assert.deepEqual(p.filled, [''], 'nothing of the previous instance to add with');
    assert.match(p.dom.get('qa-result').className, /alert-danger/);
    p.ctx.loadProfilesFolders(true, 'a');
    assert.equal(p.calls.length, 4, 'a failure is not remembered');
  });

  it('ignores the answer of an instance that is no longer selected', async () => {
    const p = load();
    p.ctx.loadProfilesFolders(true, 'a');
    p.ctx.qaSelectedSlug = 'b';
    p.ctx.loadProfilesFolders(true, 'b');
    await p.calls[2].json([{ id: 'B' }]); await p.calls[3].json(['/b']);
    await p.calls[0].json([{ id: 'A' }]); await p.calls[1].json(['/a']);
    assert.deepEqual(p.filled, ['', '', 'B']);
    p.ctx.qaSelectedSlug = 'a';
    p.ctx.loadProfilesFolders(true, 'a');
    assert.equal(p.filled.at(-1), 'A', 'but it is kept for later');
    assert.equal(p.calls.length, 4);
  });

  it('takes an empty profile list for a failure', async () => {
    const p = load();
    p.ctx.loadProfilesFolders(false, 'a');
    await p.calls[0].json([]); await p.calls[1].json(['/a']);
    assert.match(p.dom.get('qa-result').className, /alert-danger/);
  });
});

describe('Discover', () => {
  const click = (star) => ({ target: { closest: (s) => (s === '.wl-star' ? star : null) }, stopPropagation() {}, preventDefault() {} });
  const load = () => {
    const toggled = [];
    const { starClick } = runSlice('decouverte/index.html.twig', 'function starClick(', 'starClick', { toggleWatchlist: (...a) => toggled.push(a.slice(0, 6)) });
    return { toggled, starClick };
  };

  it('the star of the best match works', () => {
    const p = load();
    p.starClick(click({
      dataset: { tmdbId: '603', tmdbType: 'movie', title: 'The Matrix', poster: 'https://image.tmdb.org/t/p/w342/m.jpg', vote: '8.2', year: '1999' },
      classList: { contains: (c) => c === 'srch-best-wl' }, closest: () => null,
    }));
    assert.deepEqual(plain(p.toggled), [['603', 'movie', 'The Matrix', '/m.jpg', '8.2', '1999']]);
  });

  it('the star of a card still takes the title from its card, others are left alone', () => {
    const p = load();
    const card = { dataset: { tmdbTitle: 'Card', tmdbVote: '7', tmdbYear: '2001' }, querySelector: () => ({ src: 'https://image.tmdb.org/t/p/w185/c.jpg' }) };
    p.starClick(click({ dataset: { tmdbId: '1', tmdbType: 'tv' }, classList: { contains: () => false }, closest: () => card }));
    p.starClick(click({ dataset: {}, classList: { contains: () => false }, closest: () => null }));
    assert.deepEqual(plain(p.toggled), [['1', 'tv', 'Card', '/c.jpg', '7', '2001']]);
    assert.match(source('decouverte/index.html.twig'), /bindDoc\('click', 'click10', starClick\);/);
    assert.match(source('decouverte/index.html.twig'), /srch-best-wl'[^\n]*data-title="' \+ escHtml/);
  });

  it('tags are printed as badges, not as text', () => {
    assert.doesNotMatch(source('decouverte/index.html.twig'), /addRow\([^\n]*<span/);
  });
});

describe('Explorer', () => {
  it('one click opens one quick-look, however often the page was visited', () => {
    const on = new Set();
    const window = {};
    const document = { addEventListener: (t, f) => on.add(f), removeEventListener: (t, f) => on.delete(f) };
    for (let visit = 0; visit < 3; visit++) {
      const { bindDoc } = runSlice('decouverte/explorer.html.twig', 'function bindDoc(', 'bindDoc', { window, document });
      bindDoc('card', () => visit);
      bindDoc('star', () => visit);
    }
    assert.equal(on.size, 2);
    assert.doesNotMatch(source('decouverte/explorer.html.twig'), /^  document\.addEventListener/m);
  });

  const load = () => {
    const net = network();
    const rows = [];
    const said = [];
    const loadMoreBtn = { disabled: false, innerHTML: '', textContent: '' };
    const ctx = runSlice('decouverte/explorer.html.twig', 'function loadMore(', 'loadMore', {
      BASE: '', EX_I18N: words, currentMode: 'discover', currentPage: 1, totalPages: 5, lastLabel: 'L', loadMoreBtn, URLSearchParams,
      lastParams: { params: new URLSearchParams({ genres: '28' }) }, fetch: net.fetch, render: (r) => rows.push(...r),
      window: { _prismarrToast: (m) => said.push(m) },
    });
    return { ...net, rows, said, loadMoreBtn, ctx };
  };

  it('"Load more" goes on with the search on screen, one page at a time', async () => {
    const p = load();
    p.ctx.loadMore();
    assert.equal(p.calls[0].url, '/decouverte/filter?genres=28&page=2');
    await p.calls[0].json({ page: 2, results: ['x'] });
    assert.deepEqual([p.rows, p.ctx.currentPage, p.loadMoreBtn.disabled, p.loadMoreBtn.textContent], [['x'], 2, false, 'load_more']);
  });

  it('a failed page can be asked for again', async () => {
    const p = load();
    p.ctx.loadMore();
    await p.calls[0].fail();
    assert.deepEqual([p.ctx.currentPage, p.loadMoreBtn.disabled, p.said], [1, false, ['network_error']]);
  });

  it('TMDb being down is not an empty page', async () => {
    const p = load();
    p.ctx.loadMore();
    await p.calls[0].json({ page: 1, total_pages: 1, results: [] });
    assert.deepEqual([p.rows, p.ctx.currentPage, p.said], [[], 1, ['network_error']]);
    assert.match(source('decouverte/explorer.html.twig'), /'ex-clear'[\s\S]{0,900}?lastParams = null;/);
  });

  it('drops a page of the previous search', async () => {
    const p = load();
    p.ctx.loadMore();
    p.ctx.lastParams = { params: new URLSearchParams({ genres: '35' }) };
    await p.calls[0].json({ results: ['old'] });
    assert.deepEqual([p.rows, p.ctx.currentPage], [[], 1]);
  });
});

describe('torrent pages', () => {
  for (const tpl of ['qbittorrent', 'deluge', 'transmission']) {
    it(`${tpl}: a torrent stopped by an error can be resumed`, () => {
      const src = source(`${tpl}/index.html.twig`);
      const { canResume } = runSlice(`${tpl}/index.html.twig`, 'function canResume(', 'canResume');
      assert.deepEqual(['paused', 'error', 'downloading', 'seeding'].map(canResume), [true, true, false, false]);
      assert.equal(src.match(/canResume\(/g).length, 4, 'row, refresh and window');
      assert.match(src, /\{% if t\.state in \['paused', 'error'\] %\}\n\s+<button/);
      assert.doesNotMatch(src, /state === 'paused' *\?/);
    });
  }

  it('a refused file priority goes back to the stored one', async () => {
    for (const [answer, value, stored] of [[{ ok: false, error: 'no' }, '1', '1'], [undefined, '1', '1'], [{ ok: true }, '7', '7']]) {
      const sel = { value: '7', dataset: { hash: 'h', id: '3' }, options: [{ value: '1', defaultSelected: true }, { value: '7', defaultSelected: false }] };
      const { saveFilePrio } = runSlice('qbittorrent/index.html.twig', 'function saveFilePrio(', 'saveFilePrio', { BASE: '', qbtAction: async () => answer });
      saveFilePrio(sel);
      await flush();
      assert.equal(sel.value, value);
      assert.equal(sel.options.find((o) => o.defaultSelected).value, stored);
    }
  });

  it('a changed category shows on its row', () => {
    const { syncCatTag } = runSlice('qbittorrent/index.html.twig', 'function syncCatTag(', 'syncCatTag', { buildCatTag: (c) => `<${c}>` });
    let tag = { remove() { tag = null; } };
    const added = [];
    const row = { dataset: { cat: 'films' }, querySelector: (s) => (s.endsWith('.qbt-tag') ? tag : { insertAdjacentHTML: (_, h) => added.push(h) }) };
    syncCatTag(row, { category: 'Films' });
    assert.ok(tag, 'unchanged');
    syncCatTag(row, { category: 'TV' });
    assert.deepEqual([tag, added, row.dataset.cat], [null, ['<TV>'], 'tv']);
    syncCatTag(row, { category: '' });
    assert.deepEqual([added.length, row.dataset.cat], [1, '']);
  });

  it('bulk category answers like every other action', () => {
    assert.match(source('qbittorrent/index.html.twig'), /qbtAction\(null, BASE \+ '\/api\/bulk\/category'/);
  });

  it('usenet: a filter takes hidden jobs out of the selection, and Delete says how many', () => {
    const ctx = runSlice('usenet/index.html.twig', 'function unselectHidden(', 'unselectHidden', { selected: { a: true, b: true, c: false }, visibleQueue: () => [{ id: 'b' }, { id: 'c' }] });
    ctx.unselectHidden();
    assert.deepEqual(plain(ctx.selected), { b: true });
    const src = source('usenet/index.html.twig');
    assert.match(src, /unselectHidden\(\);[^\n]*\n\s+renderQueue\(\);\n\s+\}\)\n\s+\.catch/, 'also after a poll');
    assert.match(src, /statusFilter = filterSel\.value;\n\s+unselectHidden\(\);/);
    assert.match(src, /confirm\(plural\(ids\.length, I18N\.bulk_delete_one, I18N\.bulk_delete_many\)\)/);
  });
});

describe('Tautulli and Tracearr history', () => {
  const load = (tpl, extra) => {
    const net = network();
    const box = { innerHTML: '', insertAdjacentHTML(_, h) { this.innerHTML += h; }, querySelector() { const m = /cursor="(\w+)"/.exec(this.innerHTML); this.innerHTML = this.innerHTML.replace(/\[cursor="\w+"\]/, ''); return m ? { getAttribute: () => m[1], remove() {} } : null; } };
    const more = { style: { display: '' } };
    const said = [];
    const ctx = runSlice(tpl, 'var historyLoading = false;', 'loadHistory', {
      BASE: '', fetch: net.fetch, get: net.fetch, HISTORY_PAGE: 1, historyStart: 0, historyCursor: null, HISTORY_ERROR: 'down', URLS: { history: '/h' },
      state: { userId: '' }, frag: (s) => (/more/.test(s) ? more : box), window: { _prismarrToast: (m) => said.push(m) }, ...extra,
    });
    return { ...net, box, more, said, ctx };
  };

  it('Tautulli: a user picked while the history loads is not ignored', async () => {
    const p = load('tautulli/index.html.twig');
    p.ctx.loadHistory(false);
    p.ctx.state.userId = '7';
    p.ctx.loadHistory(false);
    assert.match(p.calls[1].url, /user=7$/);
    await p.calls[1].json('mine');
    await p.calls[0].json('everyone');
    assert.equal(p.box.innerHTML, 'mine');
    p.ctx.loadHistory(true); p.ctx.loadHistory(true);
    assert.equal(p.calls.length, 3, 'a double-click still asks once');
  });

  it('Tautulli: charts and stats drop the answers of the previous user', () => {
    const src = source('tautulli/index.html.twig');
    assert.match(src, /if \(seq !== chartSeq\[opts\.id\]\) return;/);
    assert.match(src, /if \(box && asked === qs\(\)\) box\.innerHTML = html;/);
  });

  it('Tracearr: a double-click adds a page once, a failed page keeps the button', async () => {
    // The printed text of the empty list is Twig: cut it out of the slice.
    const src = source('tracearr/index.html.twig');
    const from = src.indexOf('  var historyLoading = false;');
    const code = src.slice(from, src.indexOf('\n  }\n', from) + 4).replace(/\{\{.*?\}\}/g, '');
    const { runInNewContext } = await import('node:vm');
    const p = load('tautulli/index.html.twig');
    const ctx = { ...p.ctx, get: p.fetch, encodeURIComponent, historyCursor: null, frag: p.ctx.frag, window: p.ctx.window };
    runInNewContext(code, ctx);
    ctx.loadHistory(false);
    await p.calls[0].json('one[cursor="c1"]');
    ctx.loadHistory(true); ctx.loadHistory(true);
    assert.equal(p.calls.length, 2);
    await p.calls[1].json('', 502);
    assert.deepEqual([p.box.innerHTML, p.more.style.display, ctx.historyCursor, p.said], ['one', '', 'c1', ['down']]);
    ctx.loadHistory(true);
    assert.match(p.calls[2].url, /cursor=c1$/);
    await p.calls[2].json('two');
    assert.deepEqual([p.box.innerHTML, p.more.style.display], ['onetwo', 'none']);
  });
});

describe('other late or lost answers', () => {
  it('Tracearr charts belong to the period last picked', () => {
    assert.match(source('tracearr/index.html.twig'), /var seq = \+\+chartSeq;[\s\S]{0,600}if \(seq !== chartSeq\) return;\n\s+d = d \|\|/);
  });

  it('Transmission says why files were refused', () => {
    assert.match(source('transmission/index.html.twig'), /\(d && d\.error\) \? d\.error : TRS_I18N\.toast\.add_files_ko/);
  });

  for (const [tpl, kind] of [['films', 'films'], ['series', 'series']]) {
    it(`${tpl}: every command poll can give up`, async () => {
      const src = source(`media/${tpl}.html.twig`);
      let up = false;
      const urls = [];
      const { askCmd } = runSlice(`media/${tpl}.html.twig`, 'var cmdMisses = {};', 'askCmd', {
        BASE: '', INSTANCE_SLUG: 'x', DEFAULT_RADARR_SLUG: 'd', DEFAULT_SONARR_SLUG: 'd', CMD_MISSES_MAX: 3, Promise,
        ajaxGet: async (u) => { urls.push(u); if (!up) throw new Error('down'); return { status: 'started' }; },
      });
      let lost = 0;
      const answers = [];
      const ask = async () => { askCmd(5, () => lost++).then((c) => answers.push(c.status)); await flush(); };
      await ask(); await ask();
      up = true; await ask();
      up = false; await ask(); await ask();
      assert.deepEqual([lost, answers], [0, ['started']]);
      await ask(); await ask();
      assert.equal(lost, 1, 'said once');
      assert.equal(urls[0], `/medias/x/${kind}/command/5`);
      // Only askCmd itself and the shared poller, which counts by itself, ask directly.
      assert.equal(src.match(/\/command\/' \+ \w/g).length, 2);
    });
  }
});

describe('Seerr schedule editor', () => {
  const shown = (cron) => {
    const range = (n) => Array.from({ length: n }, (_, i) => String(i));
    const quarters = ['0', '15', '30', '45'];
    const els = {
      'cron-type': { value: '' }, 'cron-custom-val': { value: '' }, 'cron-preview': {},
      'cron-seconds-val': select(['10', '30']), 'cron-minutes-val': select(['1', '5', '10']), 'cron-hours-val': select(['1', '6']),
      'cron-daily-hour': select(range(24)), 'cron-daily-min': select(quarters),
      'cron-weekly-day': select(range(7)), 'cron-weekly-hour': select(range(24)), 'cron-weekly-min': select(quarters),
    };
    const ctx = runSlice('jellyseerr/settings/tasks_cache.html.twig', 'function buildCron(', 'parseCronToUI', { document: { getElementById: (id) => els[id] }, showGroup() {} });
    ctx.parseCronToUI(cron);
    return [els['cron-type'].value, ctx.buildCron()];
  };

  it('saving without a change keeps the schedule', () => {
    for (const [cron, type] of [
      ['*/30 * * * * *', 'seconds'], ['0 */5 * * * *', 'minutes'], ['0 0 */6 * * *', 'hours'], ['0 30 3 * * *', 'daily'], ['0 0 4 * * 1', 'weekly'],
      ['0 */3 * * * *', 'custom'], ['0 * * * * *', 'custom'], ['0 20 3 * * *', 'custom'], ['0 0 1,13 * * *', 'custom'],
      ['0 */5 3 * * *', 'custom'], ['*/30 * 4 * * *', 'custom'], ['0 0 4 * * MON', 'custom'], ['0 0 4 1 * *', 'custom'],
    ]) assert.deepEqual(shown(cron), [type, cron]);
  });
});

describe('*arr custom filters', () => {
  for (const [app, first] of [['radarr', 'movieIndex'], ['sonarr', 'series']]) {
    it(`${app}: keeps a type it does not list`, () => {
      const sel = select([first, 'calendar']);
      const { setFilterType } = runSlice(`${app}/custom_filters.html.twig`, 'function setFilterType(', 'setFilterType', {
        document: { getElementById: () => sel }, Option: function (t, v) { this.value = v; },
      });
      setFilterType('calendar');
      setFilterType('newThing');
      assert.deepEqual([sel.value, sel.options.length], ['newThing', 3]);
      setFilterType('newThing');
      assert.equal(sel.options.length, 3);
      const src = source(`${app}/custom_filters.html.twig`);
      assert.match(src, new RegExp(`<option value="${first}">`));
      assert.doesNotMatch(src, /value="customFilter"|value="movie"/);
    });
  }
});

describe('Films and Series', () => {
  for (const [tpl, flag] of [['films', 'blockFilmModal'], ['series', 'blockModal']]) {
    it(`${tpl}: the click after a bookmark opens the window`, () => {
      assert.doesNotMatch(source(`media/${tpl}.html.twig`), new RegExp(`${flag} = true`));
      assert.match(source(`media/${tpl}.html.twig`), new RegExp(`${flag} = !!e\\.target\\.closest\\(`));
    });
  }

  for (const [tpl, fn] of [['media/films.html.twig', 'pollFilmCmd'], ['media/series.html.twig', 'pollCmd']]) {
    it(`${fn}: gives up, and frees the button, when the server stays away`, async () => {
      let tick;
      const said = [];
      const done = [];
      let stopped = false;
      const down = async () => { throw new Error('down'); };
      const ctx = runSlice(tpl, `function ${fn}(`, fn, {
        BASE: '', INSTANCE_SLUG: 'x', DEFAULT_RADARR_SLUG: 'x', DEFAULT_SONARR_SLUG: 'x', FILM_I18N: words, SERIES_I18N: words, CMD_MISSES_MAX: 3, currentId: '7',
        tpl: (s) => s, esc: (s) => s, failText: () => 'd_network_error', cmdState: (c) => c.status, ajaxGet: down, fetch: down,
        cmdInterval: (f) => { tick = f; return 1; }, clearInterval: () => { stopped = true; },
        showPageBannerHtml() {}, showBanner() {}, showPageBanner: (m, t) => said.push(`${t}: ${m}`),
      });
      ctx[fn](5, 'label', fn === 'pollCmd' ? (ok) => done.push(ok) : undefined, '7');
      tick(); tick(); await flush();
      assert.equal(stopped, false);
      const up = async () => ({ status: 'started', json: async () => ({ status: 'started' }) });
      ctx.ajaxGet = up; ctx.fetch = up;
      tick(); await flush(); // an answer in between starts the count again
      ctx.ajaxGet = down; ctx.fetch = down;
      tick(); tick(); await flush();
      assert.equal(stopped, false);
      tick(); tick(); await flush();
      assert.equal(stopped, true);
      assert.deepEqual(said, ['danger: d_network_error'], 'said once');
      if (fn === 'pollCmd') assert.deepEqual(done, [false]);
    });
  }

  it('both file windows offer every language', async () => {
    const asked = [];
    const ctx = runSlice('media/series.html.twig', 'function loadLanguages(', 'loadLanguages', {
      BASE: '', INSTANCE_SLUG: 'x', DEFAULT_SONARR_SLUG: 'x', langListCache: null, LANG_LIST: null, ajaxGet: async (u) => { asked.push(u); if (asked.length === 1) throw new Error('down'); return [{ id: 1 }]; },
    });
    await ctx.loadLanguages();
    assert.deepEqual(plain(ctx.LANG_LIST), []);
    await ctx.loadLanguages(); await ctx.loadLanguages();
    assert.deepEqual([plain(ctx.LANG_LIST), asked.length], [[{ id: 1 }], 2]);
    assert.equal(source('media/series.html.twig').match(/var pLangs = loadLanguages\(\);/g).length, 2);
  });
});

describe('Settings', () => {
  it('typing after Remove starts over instead of wiping what was typed', () => {
    const src = source('admin/settings.html.twig');
    const from = src.indexOf("document.querySelectorAll('[data-svc-remove-flag]')");
    const code = src.slice(from, src.indexOf('\n      });\n', from) + 10);
    let typed;
    const gone = [];
    const label = { textContent: 'undo' };
    const flag = { value: '1', closest: () => item };
    const item = { classList: { remove: (c) => gone.push(c) }, querySelector: (s) => (s === '.svc-fields' ? { addEventListener: (_, f) => { typed = f; } } : label) };
    new Function('document', 'SVC_REMOVE', code)({ querySelectorAll: () => [flag] }, 'remove');
    typed({ target: { type: 'text', value: '' } });
    assert.equal(flag.value, '1');
    typed({ target: { type: 'text', value: 'http://new' } });
    assert.deepEqual([flag.value, gone, label.textContent], ['2', ['is-removed'], 'remove']);
  });

  it('Remove and Undo leave switches alone and remember a fresh start', () => {
    const src = source('admin/settings.html.twig');
    const from = src.indexOf("document.querySelectorAll('[data-svc-remove]')");
    const code = src.slice(from, src.indexOf('\n      });\n', from) + 10);
    const url = { value: 'http://a', dataset: {} };
    const flag = { value: '2', dataset: {} };
    let asked;
    const item = {
      querySelector: (s) => (s === '[data-svc-remove-flag]' ? flag : null),
      querySelectorAll: (s) => { asked = s; return [url]; }, classList: { toggle() {} },
    };
    const btn = { closest: () => item, querySelector: () => null };
    new Function('document', 'SVC_REMOVE', 'SVC_UNDO', code)({ querySelectorAll: () => [btn] }, 'r', 'u');
    btn.onclick();
    assert.deepEqual([flag.value, url.value], ['1', '']);
    btn.onclick();
    assert.deepEqual([flag.value, url.value], ['2', 'http://a']);
    assert.match(asked, /:not\(\[type=checkbox\]\)/);
  });
});
