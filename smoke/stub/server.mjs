// Fixture stub for the Playwright smoke suite: stands in for every service
// Prismarr talks to on the compose network. No dependencies beyond Node itself.
//
//   <METHOD> /<service>/<path>   ->  fixtures/<service>/<path>.<METHOD>.json
//                                    (or .txt / .png for a text or image answer)
//   GET /static/<file>           ->  fixtures/_static/<file>
//
// Query strings and one trailing slash are ignored, except on the endpoints in
// SELECTORS: those serve everything from one URL, so the RPC method or mode
// becomes the last part of the fixture path. JSON string values that are
// exactly {{date:±N[d|h|m]}} or {{day:±N}} become UTC dates relative to "now",
// and {{ms:±N[d|h|m]}} / {{s:±N[d|h|m]}} an epoch number in milliseconds or
// seconds, so calendar and history fixtures never go stale. A request with no
// (readable) fixture is recorded; the suite's last test reads
// GET /__smoke/unmatched and fails on anything listed there.
//
// What the app writes is recorded too, oldest first: GET /__smoke/writes gives
// { method, path, query, body } for each call that is not a plain read, and
// DELETE empties the list. A test can then check what reached the service, not
// only what the browser sent to Prismarr.
import http from 'node:http';
import https from 'node:https';
import { readFileSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const TYPES = { '.png': 'image/png', '.jpg': 'image/jpeg', '.svg': 'image/svg+xml', '.json': 'application/json' };
const WRITES_KEPT = 200;
const UNIT_MS = { d: 86400000, h: 3600000, m: 60000 };

// One-URL APIs: what tells their calls apart.
const SELECTORS = {
  '/sabnzbd/api': (url) => url.searchParams.get('mode'),
  '/deluge/json': (url, rpc) => rpc.method,
  '/transmission/rpc': (url, rpc) => rpc.method,
};

// TmdbClient's address is hard-coded, so the stub also answers under that name
// (a network alias, over TLS) and maps it to a fixture folder.
const HOST_PREFIX = { 'api.themoviedb.org': '/tmdb' };

const DELUGE_COOKIE = '_session_id=smoke-session';
const QBIT_COOKIE = 'SID=smoke-session';
const TRANSMISSION_SESSION = 'smoke-session';

async function readBody(req) {
  const chunks = [];
  for await (const c of req) chunks.push(c);
  return Buffer.concat(chunks).toString('utf8');
}

function parseJson(body, otherwise) {
  try {
    return JSON.parse(body) ?? otherwise;
  } catch {
    return otherwise;
  }
}

/** The session handshakes the real clients go through. Returns true once answered. */
function handshake(req, res, p, rpc) {
  const cookie = req.headers.cookie ?? '';
  if (p === '/qbittorrent/api/v2/auth/login') {
    res.setHeader('set-cookie', `${QBIT_COOKIE}; HttpOnly; path=/`);
    send(res, 200, 'Ok.', 'text/plain');
    return true;
  }
  if (p.startsWith('/qbittorrent/') && !cookie.includes(QBIT_COOKIE)) {
    send(res, 403, 'Forbidden', 'text/plain');
    return true;
  }
  if (p === '/deluge/json') {
    if (rpc.method === 'auth.login') {
      res.setHeader('set-cookie', `${DELUGE_COOKIE}; Path=/json`);
      send(res, 200, { result: true, error: null, id: rpc.id });
      return true;
    }
    if (!cookie.includes(DELUGE_COOKIE)) {
      send(res, 200, { result: null, error: { code: 1, message: 'Not authenticated' }, id: rpc.id });
      return true;
    }
  }
  if (p === '/transmission/rpc' && req.headers['x-transmission-session-id'] !== TRANSMISSION_SESSION) {
    res.setHeader('x-transmission-session-id', TRANSMISSION_SESSION);
    send(res, 409, 'Conflict', 'text/plain');
    return true;
  }
  return false;
}

/** RPC fixtures hold only the payload; the envelope echoes the call. */
function envelope(p, rpc, data) {
  if (p === '/deluge/json') return { result: data, error: null, id: rpc.id };
  if (p === '/transmission/rpc') return { result: 'success', arguments: data, tag: rpc.tag };
  return data;
}

function isoSeconds(date) {
  return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
}

function substitute(value, now) {
  if (Array.isArray(value)) return value.map((v) => substitute(v, now));
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, substitute(v, now)]));
  }
  if (typeof value !== 'string') return value;
  let m = /^\{\{date:([+-]\d+)([dhm])\}\}$/.exec(value);
  if (m) return isoSeconds(new Date(now.getTime() + Number(m[1]) * UNIT_MS[m[2]]));
  m = /^\{\{ms:([+-]\d+)([dhm])\}\}$/.exec(value);
  if (m) return now.getTime() + Number(m[1]) * UNIT_MS[m[2]];
  m = /^\{\{s:([+-]\d+)([dhm])\}\}$/.exec(value);
  if (m) return Math.floor((now.getTime() + Number(m[1]) * UNIT_MS[m[2]]) / 1000);
  m = /^\{\{day:([+-]\d+)\}\}$/.exec(value);
  if (m) return isoSeconds(new Date(now.getTime() + Number(m[1]) * UNIT_MS.d)).slice(0, 10);
  return value;
}

function send(res, status, body, type = 'application/json') {
  res.writeHead(status, { 'content-type': type });
  res.end(typeof body === 'string' || Buffer.isBuffer(body) ? body : JSON.stringify(body));
}

export function createHandler({ fixturesDir, now = () => new Date() }) {
  const unmatched = new Map();
  const writes = [];

  return async (req, res) => {
    let url;
    let p;
    try {
      url = new URL(req.url, 'http://stub');
      p = decodeURIComponent(url.pathname);
    } catch {
      return send(res, 400, { error: 'bad path' });
    }
    if (p.split('/').includes('..')) return send(res, 400, { error: 'bad path' });
    if (p.length > 1 && p.endsWith('/')) p = p.slice(0, -1);
    p = (HOST_PREFIX[(req.headers.host ?? '').split(':')[0]] ?? '') + p;

    if (p === '/__smoke/health') return send(res, 200, { ok: true });
    if (p === '/__smoke/unmatched') {
      if (req.method === 'DELETE') unmatched.clear();
      return send(res, 200, [...unmatched.values()]);
    }

    if (p === '/__smoke/writes') {
      if (req.method === 'DELETE') writes.length = 0;
      return send(res, 200, writes);
    }

    const body = await readBody(req);
    const rpc = parseJson(body, {});
    if (handshake(req, res, p, rpc)) return undefined;
    const endpoint = p;
    if (SELECTORS[endpoint]) {
      const name = String(SELECTORS[endpoint](url, rpc) ?? '');
      if (!/^\w[\w.-]*$/.test(name)) return send(res, 400, { error: 'bad method or mode' });
      p = `${endpoint}/${name}`;
    }
    // SABnzbd writes with GET too: its calls are all recorded, by mode.
    if (req.method !== 'GET' || SELECTORS[endpoint]) {
      writes.push({ method: req.method, path: p, query: Object.fromEntries(url.searchParams), body: parseJson(body, body) });
      if (writes.length > WRITES_KEPT) writes.shift();
    }

    let error;
    if (p.startsWith('/static/')) {
      try {
        const file = path.join(fixturesDir, '_static', p.slice('/static/'.length));
        return send(res, 200, await readFile(file), TYPES[path.extname(file)] ?? 'application/octet-stream');
      } catch {
        // fall through to the unmatched record below
      }
    } else {
      const file = path.join(fixturesDir, `${p}.${req.method}`);
      try {
        const raw = await readFile(`${file}.json`, 'utf8');
        // Serialised here, so a fixture that is a bare string stays JSON.
        return send(res, 200, JSON.stringify(envelope(endpoint, rpc, substitute(JSON.parse(raw), now()))));
      } catch (e) {
        if (e.code !== 'ENOENT') error = String(e.message);
      }
      if (!error) {
        try {
          return send(res, 200, (await readFile(`${file}.txt`, 'utf8')).trim(), 'text/plain');
        } catch {
          // not a text fixture either
        }
        try {
          return send(res, 200, await readFile(`${file}.png`), TYPES['.png']);
        } catch {
          // fall through to the unmatched record below
        }
      }
    }

    // `error` = the fixture exists but is not valid JSON.
    unmatched.set(`${req.method} ${p}`, { method: req.method, path: p, ...(error && { error }) });
    console.log(`stub: ${error ?? 'no fixture'} for ${req.method} ${p}`);
    return send(res, error ? 500 : 404, { error: error ?? 'no fixture', method: req.method, path: p });
  };
}

export const createStub = (options) => http.createServer(createHandler(options));

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const fixturesDir = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'fixtures');
  const port = Number(process.env.PORT ?? 8080);
  const handler = createHandler({ fixturesDir });
  http.createServer(handler).listen(port, () => console.log(`stub: listening on ${port}`));
  if (process.env.TLS_DIR) {
    const tls = (name) => readFileSync(path.join(process.env.TLS_DIR, name));
    https.createServer({ cert: tls('cert.pem'), key: tls('key.pem') }, handler)
      .listen(443, () => console.log('stub: listening on 443 (TLS)'));
  }
}
