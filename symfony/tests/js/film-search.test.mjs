// Review 2026-12-22, A3: the Films search re-read "the open film" at every
// step, so opening another film while a search ran could grab a release for a
// film nobody had searched.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); };

function page() {
  const calls = [];
  const waiting = {};
  const timers = new Map();
  let nextTimer = 1;
  const answer = (method, url) => {
    calls.push(`${method} ${url.replace('/medias/radarr-1/', '')}`);
    return new Promise((resolve) => { (waiting[url.replace('/medias/radarr-1/', '')] ||= []).push(resolve); });
  };
  const button = () => ({ disabled: false, innerHTML: '' });
  const ctx = runSlice('media/films.html.twig', '/* ── Modal commands', 'startMovieRefresh', {
    BASE: '', INSTANCE_SLUG: 'radarr-1', DEFAULT_RADARR_SLUG: 'radarr-1', INDEXER_COUNT: 2, SEARCH_ICON: 'ICON',
    FILM_I18N: new Proxy({}, { get: (_, k) => String(k) }),
    tpl: (s) => s, esc: (s) => s, indexersMsg: () => '', idxQueryMsg: () => '',
    showSearchFeedback() {}, hideSearchFeedback() {}, setTimeout() {},
    cmdState: (c) => c.status,
    cmdInterval: (fn) => { timers.set(nextTimer, fn); return nextTimer++; },
    clearInterval: (id) => timers.delete(id),
    ajaxPost: (url) => answer('POST', url), ajaxGet: (url) => answer('GET', url),
    askCmd: (id) => answer('GET', `/medias/radarr-1/films/command/${id}`),
    movieRefreshed: (id) => calls.push(`refreshed ${id}`),
  });
  return {
    ctx, calls, timers, button,
    async reply(url, value) { const r = waiting[url].shift(); assert.ok(r, `nothing waits for ${url}`); r(value); await settle(); },
    async tick() { for (const fn of [...timers.values()]) fn(); await settle(); },
    grabs: () => calls.filter((c) => c.endsWith('/grab')),
  };
}

describe('startMovieSearch', () => {
  it('grabs the best approved release of the film it was started for', async () => {
    const p = page();
    p.ctx.startMovieSearch(p.button(), 1, 'A');
    await p.reply('films/1/search', { ok: true, cmdId: 9 });
    await p.tick();
    await p.reply('films/command/9', { status: 'completed' });
    await p.reply('films/1/history', []);
    await p.reply('films/queue', { records: [] });
    await p.reply('films/1/releases', [{ approved: true, guid: 'g', indexerId: 1, indexer: 'i', title: 't' }]);
    assert.deepEqual(p.grabs(), ['POST films/1/grab']);
  });

  it('stops when the film is closed before the search is even accepted', async () => {
    const p = page();
    p.ctx.startMovieSearch(p.button(), 1, 'A');
    p.ctx.leaveMovie(); // closed, another film opened
    await p.reply('films/1/search', { ok: true, cmdId: 9 });
    await p.tick();
    assert.equal(p.timers.size, 0);
    assert.deepEqual(p.calls, ['POST films/1/search']);
  });

  it('does not grab when the film is closed while releases are loading', async () => {
    const p = page();
    p.ctx.startMovieSearch(p.button(), 1, 'A');
    await p.reply('films/1/search', { ok: true, cmdId: 9 });
    await p.tick();
    await p.reply('films/command/9', { status: 'completed' });
    await p.reply('films/1/history', []);
    await p.reply('films/queue', { records: [] });
    p.ctx.leaveMovie();
    await p.tick();
    assert.equal(p.timers.size, 0, 'the countdown stops writing into the next film');
    await p.reply('films/1/releases', [{ approved: true, guid: 'g', indexerId: 1, indexer: 'i', title: 't' }]);
    assert.deepEqual(p.grabs(), []);
  });

  it('acts once when two polls both report "completed"', async () => {
    const p = page();
    p.ctx.startMovieSearch(p.button(), 1, 'A');
    await p.reply('films/1/search', { ok: true, cmdId: 9 });
    await p.tick();
    await p.tick();
    await p.reply('films/command/9', { status: 'completed' });
    await p.reply('films/command/9', { status: 'completed' });
    assert.equal(p.calls.filter((c) => c === 'GET films/1/history').length, 1);
  });

  it('keeps its own timer when "Refresh & scan" starts during the search', async () => {
    const p = page();
    p.ctx.startMovieSearch(p.button(), 1, 'A');
    await p.reply('films/1/search', { ok: true, cmdId: 9 });
    p.ctx.startMovieRefresh(p.button(), 1);
    await p.reply('films/1/refresh', { ok: true, cmdId: 10 });
    assert.equal(p.timers.size, 2);
    await p.tick();
    await p.reply('films/command/9', { status: 'completed' });
    assert.equal(p.timers.size, 1, 'the finished search no longer polls');
    await p.reply('films/command/10', { status: 'completed' });
    assert.equal(p.timers.size, 0);
    assert.ok(p.calls.includes('refreshed 1'));
  });
});
