// Behaviour tests for the smoke-suite stub server. Run: make test-smoke-stub
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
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
