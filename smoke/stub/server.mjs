// Fixture stub for the Playwright smoke suite: stands in for Radarr, Sonarr
// and UniFi on the compose network. No dependencies beyond Node itself.
//
//   <METHOD> /<service>/<path>   ->  fixtures/<service>/<path>.<METHOD>.json
//   GET /static/<file>           ->  fixtures/_static/<file>
//
// Query strings and one trailing slash are ignored. JSON string values that
// are exactly {{date:±N[d|h|m]}} or {{day:±N}} become UTC dates relative to
// "now", and {{ms:±N[d|h|m]}} becomes an epoch-milliseconds number, so
// calendar and history fixtures never go stale. A request with no fixture gets
// a 404 and is recorded; the suite's last test reads GET /__smoke/unmatched
// and fails on anything listed there.
import http from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const TYPES = { '.png': 'image/png', '.jpg': 'image/jpeg', '.svg': 'image/svg+xml', '.json': 'application/json' };
const UNIT_MS = { d: 86400000, h: 3600000, m: 60000 };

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
  m = /^\{\{day:([+-]\d+)\}\}$/.exec(value);
  if (m) return isoSeconds(new Date(now.getTime() + Number(m[1]) * UNIT_MS.d)).slice(0, 10);
  return value;
}

function send(res, status, body, type = 'application/json') {
  res.writeHead(status, { 'content-type': type });
  res.end(typeof body === 'string' || Buffer.isBuffer(body) ? body : JSON.stringify(body));
}

export function createStub({ fixturesDir, now = () => new Date() }) {
  const unmatched = new Map();

  return http.createServer(async (req, res) => {
    let p;
    try {
      p = decodeURIComponent(new URL(req.url, 'http://stub').pathname);
    } catch {
      return send(res, 400, { error: 'bad path' });
    }
    if (p.split('/').includes('..')) return send(res, 400, { error: 'bad path' });
    if (p.length > 1 && p.endsWith('/')) p = p.slice(0, -1);

    if (p === '/__smoke/health') return send(res, 200, { ok: true });
    if (p === '/__smoke/unmatched') {
      if (req.method === 'DELETE') unmatched.clear();
      return send(res, 200, [...unmatched.values()]);
    }

    if (p.startsWith('/static/')) {
      try {
        const file = path.join(fixturesDir, '_static', p.slice('/static/'.length));
        return send(res, 200, await readFile(file), TYPES[path.extname(file)] ?? 'application/octet-stream');
      } catch {
        // fall through to the unmatched record below
      }
    } else {
      try {
        const raw = await readFile(path.join(fixturesDir, `${p}.${req.method}.json`), 'utf8');
        return send(res, 200, substitute(JSON.parse(raw), now()));
      } catch (e) {
        if (e.code !== 'ENOENT') return send(res, 500, { error: String(e.message) });
      }
    }

    unmatched.set(`${req.method} ${p}`, { method: req.method, path: p });
    console.log(`stub: no fixture for ${req.method} ${p}`);
    return send(res, 404, { error: 'no fixture', method: req.method, path: p });
  });
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const fixturesDir = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'fixtures');
  const port = Number(process.env.PORT ?? 8080);
  createStub({ fixturesDir }).listen(port, () => console.log(`stub: listening on ${port}`));
}
