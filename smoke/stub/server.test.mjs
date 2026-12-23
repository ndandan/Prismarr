// Behaviour tests for the smoke-suite stub server. Run: make test-smoke-stub
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { createStub } from './server.mjs';

const fixturesDir = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'fixtures');
let server;
let base;

before(async () => {
  server = createStub({ fixturesDir, now: () => new Date('2026-12-10T12:00:00Z') });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  base = `http://127.0.0.1:${server.address().port}`;
});

after(() => new Promise((resolve) => server.close(resolve)));

const get = (p, init) => fetch(base + p, init);

test('serves fixture by method and path', async () => {
  const r = await get('/_test/api/thing');
  assert.equal(r.status, 200);
  assert.match(r.headers.get('content-type'), /application\/json/);
  assert.deepEqual(await r.json(), { name: 'thing', tags: ['a', 'b'] });
});

test('ignores query and trailing slash', async () => {
  const r = await get('/_test/api/thing/?a=1&b=2');
  assert.equal(r.status, 200);
  assert.deepEqual(await r.json(), { name: 'thing', tags: ['a', 'b'] });
});

test('serves numeric sub-path', async () => {
  const r = await get('/_test/api/thing/7');
  assert.deepEqual(await r.json(), { id: 7 });
});

test('substitutes date tokens', async () => {
  const r = await get('/_test/api/dates');
  assert.deepEqual(await r.json(), {
    at: '2026-12-11T12:00:00Z',
    day: '2026-12-08',
    n: '2026-12-10T10:30:00Z',
    nested: [{ h: '2026-12-10T15:00:00Z' }],
    plain: 'x {{day:+1}}',
  });
});

test('substitutes epoch-millisecond tokens as numbers', async () => {
  const r = await get('/_test/api/epoch');
  assert.deepEqual(await r.json(), {
    rows: [{ time: Date.parse('2026-12-10T11:00:00Z') }, { time: Date.parse('2026-12-09T12:00:00Z') }],
  });
});

test('records unmatched requests', async () => {
  await get('/__smoke/unmatched', { method: 'DELETE' });
  const r = await get('/_test/api/thing', { method: 'POST' });
  assert.equal(r.status, 404);
  assert.deepEqual(await r.json(), { error: 'no fixture', method: 'POST', path: '/_test/api/thing' });
  await get('/_test/api/thing', { method: 'POST' });
  const list = await (await get('/__smoke/unmatched')).json();
  assert.deepEqual(list, [{ method: 'POST', path: '/_test/api/thing' }]);
  await get('/__smoke/unmatched', { method: 'DELETE' });
  assert.deepEqual(await (await get('/__smoke/unmatched')).json(), []);
});

test('records what is written, and not what is read', async () => {
  await get('/__smoke/writes', { method: 'DELETE' });
  await get('/_test/api/thing?a=1');
  await post('/_test/api/thing?force=true', { a: 1 });
  await get('/_test/api/thing', { method: 'PUT', body: 'x=1' });
  await get('/sabnzbd/api?mode=queue&output=json');
  assert.deepEqual(await (await get('/__smoke/writes')).json(), [
    { method: 'POST', path: '/_test/api/thing', query: { force: 'true' }, body: { a: 1 } },
    { method: 'PUT', path: '/_test/api/thing', query: {}, body: 'x=1' },
    { method: 'GET', path: '/sabnzbd/api/queue', query: { mode: 'queue', output: 'json' }, body: '' },
  ]);
  for (let i = 0; i < 250; i++) await post('/_test/api/thing', { i });
  const kept = await (await get('/__smoke/writes')).json();
  assert.equal(kept.length, 200);
  assert.equal(kept.at(-1).body.i, 249);
  await get('/__smoke/writes', { method: 'DELETE' });
  assert.deepEqual(await (await get('/__smoke/writes')).json(), []);
  await get('/__smoke/unmatched', { method: 'DELETE' });
});

test('rejects path traversal', async () => {
  // %2F keeps fetch from normalising the dot segments away client-side.
  const r = await get('/_test/..%2F..%2Fstub%2Fserver.test');
  assert.equal(r.status, 400);
});

test('serves static png', async () => {
  const r = await get('/static/poster.png');
  assert.equal(r.status, 200);
  assert.equal(r.headers.get('content-type'), 'image/png');
  const bytes = new Uint8Array(await r.arrayBuffer());
  assert.deepEqual([...bytes.slice(1, 4)], [80, 78, 71]);
});

test('health endpoint answers', async () => {
  assert.equal((await get('/__smoke/health')).status, 200);
});

test('substitutes epoch-second tokens as numbers', async () => {
  const r = await get('/_test/api/seconds');
  assert.deepEqual(await r.json(), { added: Date.parse('2026-12-10T10:00:00Z') / 1000 });
});

test('serves a text fixture as it is', async () => {
  const r = await get('/_test/api/version');
  assert.match(r.headers.get('content-type'), /text\/plain/);
  assert.equal(await r.text(), 'v5.1.2');
});

test('serves an image fixture', async () => {
  const r = await get('/seerr/avatarproxy/smoke');
  assert.equal(r.headers.get('content-type'), 'image/png');
});

test('reports a malformed fixture as unmatched', async () => {
  await get('/__smoke/unmatched', { method: 'DELETE' });
  assert.equal((await get('/_test/api/broken')).status, 500);
  const list = await (await get('/__smoke/unmatched')).json();
  assert.equal(list.length, 1);
  assert.equal(list[0].path, '/_test/api/broken');
  assert.match(list[0].error, /JSON/);
  await get('/__smoke/unmatched', { method: 'DELETE' });
});

const post = (p, body, headers = {}) => get(p, { method: 'POST', body: JSON.stringify(body), headers });

test('qBittorrent wants the session cookie its login sets', async () => {
  assert.equal((await get('/qbittorrent/api/v2/app/version')).status, 403);
  const login = await get('/qbittorrent/api/v2/auth/login', { method: 'POST', body: 'username=smoke&password=x' });
  assert.equal(await login.text(), 'Ok.');
  const cookie = login.headers.get('set-cookie').split(';')[0];
  assert.match(cookie, /^SID=/);
  assert.equal((await get('/qbittorrent/api/v2/app/version', { headers: { cookie } })).status, 200);
});

test('Deluge picks the fixture by RPC method and wraps the result', async () => {
  const denied = await (await post('/deluge/json', { method: 'daemon.get_version', params: [], id: 1 })).json();
  assert.equal(denied.error.code, 1);
  const login = await post('/deluge/json', { method: 'auth.login', params: ['x'], id: 2 });
  assert.deepEqual(await login.json(), { result: true, error: null, id: 2 });
  const cookie = login.headers.get('set-cookie').split(';')[0];
  const r = await (await post('/deluge/json', { method: 'web.connected', params: [], id: 3 }, { cookie })).json();
  assert.deepEqual(r, { result: true, error: null, id: 3 });
});

test('Transmission answers 409 with a session id first', async () => {
  const rpc = '/transmission/rpc';
  const first = await post(rpc, { method: 'session-get', tag: 1 });
  assert.equal(first.status, 409);
  const id = first.headers.get('x-transmission-session-id');
  const r = await (await post(rpc, { method: 'session-get', tag: 2 }, { 'x-transmission-session-id': id })).json();
  assert.equal(r.result, 'success');
  assert.equal(r.tag, 2);
  assert.ok(r.arguments.version);
});

test('SABnzbd picks the fixture by mode and records a missing one by it', async () => {
  const r = await (await get('/sabnzbd/api?mode=queue&output=json')).json();
  assert.ok(Array.isArray(r.queue.slots));
  await get('/__smoke/unmatched', { method: 'DELETE' });
  assert.equal((await get('/sabnzbd/api?mode=nope')).status, 404);
  assert.equal((await get('/sabnzbd/api?mode=../../radarr/api/v3/movie')).status, 400);
  const list = await (await get('/__smoke/unmatched')).json();
  assert.deepEqual(list, [{ method: 'GET', path: '/sabnzbd/api/nope' }]);
  await get('/__smoke/unmatched', { method: 'DELETE' });
});

test('requests for the TMDb host read the tmdb fixtures', async () => {
  // fetch() does not let a caller set Host, so this one goes through http.
  const status = await new Promise((resolve, reject) => {
    http.get(`${base}/3/genre/movie/list?api_key=x`, { headers: { host: 'api.themoviedb.org' } }, (res) => {
      res.resume();
      resolve(res.statusCode);
    }).on('error', reject);
  });
  assert.equal(status, 200);
});
