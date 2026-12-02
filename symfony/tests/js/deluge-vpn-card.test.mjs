// refreshVpn(): the Gluetun VPN card on the Deluge page. It polls
// /deluge/api/vpn and fills the card: status dot, IP, location, provider,
// Gluetun's forwarded port, Deluge's listen port and the sync badge.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const TEMPLATE = 'deluge/index.html.twig';
const flush = () => new Promise((resolve) => setImmediate(resolve));

const I18N = {
  vpn: {
    sync_ok: 'OK',
    sync_ko: 'KO',
    sync_unknown: '-',
    sync_title_match: 'match',
    sync_title_desync_tpl: 'VPN __VPN__ vs Deluge __DELUGE__',
    sync_title_unknown: 'unknown',
    connected: 'connected',
    error_auth: 'Login refused',
    error_unreachable: 'Unreachable',
    error_http: 'HTTP __CODE__',
    hint_auth: 'auth hint __CODE__',
    hint_unreachable: 'unreachable hint',
    hint_http: 'http hint __CODE__',
    port_refused: 'port route refused',
  },
};

function tpl(template, map) {
  let s = String(template);
  for (const k of Object.keys(map)) s = s.split(`__${k}__`).join(map[k]);
  return s;
}

function load(answer, { cardPresent = true } = {}) {
  const els = {};
  const document = {
    getElementById: (id) => {
      if (!cardPresent) return null;
      els[id] ??= { textContent: '', className: '', title: '', hidden: false };
      return els[id];
    },
  };
  const urls = [];
  const fetch = (url) => {
    urls.push(url);
    return Promise.resolve({ json: () => Promise.resolve(answer) });
  };
  const ctx = runSlice(TEMPLATE, '// ── VPN (Gluetun)', 'refreshVpn', {
    fetch, document, BASE: '/deluge', QBT_I18N: I18N, tpl,
  });
  return { ctx, els, urls };
}

const VPN = {
  configured: true, ok: true, public_ip: '203.0.113.7', country: 'Netherlands', city: 'Amsterdam',
  organization: 'Example VPN', forwarded_port: 51413, deluge_port: 6881, port_sync: false,
};

describe('Deluge VPN card refreshVpn', () => {
  it('polls the Deluge VPN endpoint and fills the card', async () => {
    const { ctx, els, urls } = load(VPN);
    ctx.refreshVpn();
    await flush();

    assert.deepEqual(urls, ['/deluge/api/vpn']);
    assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot connected');
    assert.equal(els['deluge-vpn-ip'].textContent, '203.0.113.7');
    assert.equal(els['deluge-vpn-city'].textContent, 'Amsterdam');
    assert.equal(els['deluge-vpn-provider'].textContent, 'Example VPN');
    assert.equal(els['deluge-vpn-port'].textContent, 51413);
    assert.equal(els['deluge-listen-port'].textContent, 6881);
  });

  it('flags an out-of-sync port with both ports in the tooltip', async () => {
    const { ctx, els } = load(VPN);
    ctx.refreshVpn();
    await flush();

    assert.equal(els['deluge-port-sync'].className, 'qbt-port-badge desync');
    assert.equal(els['deluge-port-sync'].textContent, 'KO');
    assert.equal(els['deluge-port-sync'].title, 'VPN 51413 vs Deluge 6881');
  });

  it('shows a red dot and dashes when Gluetun is unreachable or refuses the login', async () => {
    const { ctx, els } = load({ configured: true, ok: false, public_ip: null, forwarded_port: null, deluge_port: 6881, port_sync: null });
    ctx.refreshVpn();
    await flush();

    assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot disconnected');
    assert.equal(els['deluge-vpn-ip'].textContent, '—');
    assert.equal(els['deluge-port-sync'].className, 'qbt-port-badge unknown');
  });

  it('says the login was refused, with the HTTP code in the hint', async () => {
    const { ctx, els } = load({ configured: true, ok: false, error: 'auth', http: 401, port_error: 'auth', deluge_port: 6881, port_sync: null });
    ctx.refreshVpn();
    await flush();

    assert.equal(els['deluge-vpn-error'].hidden, false);
    assert.equal(els['deluge-vpn-error'].textContent, 'Login refused');
    assert.equal(els['deluge-vpn-error'].title, 'auth hint 401');
    assert.equal(els['deluge-vpn-loc'].hidden, true);
    assert.equal(els['deluge-vpn-dot'].title, 'auth hint 401');
    assert.equal(els['deluge-port-sync'].title, 'port route refused');
  });

  it('says Gluetun is unreachable', async () => {
    const { ctx, els } = load({ configured: true, ok: false, error: 'unreachable', http: null, port_sync: null });
    ctx.refreshVpn();
    await flush();

    assert.equal(els['deluge-vpn-error'].textContent, 'Unreachable');
    assert.equal(els['deluge-vpn-error'].title, 'unreachable hint');
  });

  it('hides the reason again once Gluetun answers', async () => {
    const { ctx, els } = load(VPN);
    ctx.refreshVpn();
    await flush();

    assert.equal(els['deluge-vpn-error'].hidden, true);
    assert.equal(els['deluge-vpn-loc'].hidden, false);
    assert.equal(els['deluge-vpn-dot'].title, 'connected');
  });

  it('shows the leak line and turns the dot red when Deluge leaks', async () => {
    const { ctx, els } = load({ ...VPN, port_sync: true, leak: 'leak_deluge', leak_text: 'Leak: Deluge', leak_hint: 'Deluge peers see 198.51.100.9' });
    ctx.refreshVpn();
    await flush();

    assert.equal(els['deluge-vpn-leak'].hidden, false);
    assert.equal(els['deluge-vpn-leak'].textContent, 'Leak: Deluge');
    assert.equal(els['deluge-vpn-leak'].title, 'Deluge peers see 198.51.100.9');
    assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot disconnected');
  });

  it('hides the leak line once the leak is gone', async () => {
    const { ctx, els } = load({ ...VPN, leak: null, leak_text: null, leak_hint: null });
    ctx.refreshVpn();
    await flush();

    assert.equal(els['deluge-vpn-leak'].hidden, true);
    assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot connected');
    assert.equal(els['deluge-vpn-provider'].title, 'Example VPN');
  });

  it('leaves the page alone when Gluetun is not configured', async () => {
    const { ctx, els } = load({ configured: false });
    ctx.refreshVpn();
    await flush();

    assert.deepEqual(Object.keys(els), []);
  });

  it('does not throw when the card is not on the page', async () => {
    const { ctx } = load(VPN, { cardPresent: false });
    ctx.refreshVpn();
    await flush();
  });
});
