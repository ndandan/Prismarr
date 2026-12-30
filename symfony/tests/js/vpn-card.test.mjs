// _vpn_card_script.html.twig: fills the VPN card of the qBittorrent, Deluge
// and Usenet pages from their /api/vpn route. The server decides the state
// and its wording; the script only copies fields, so a stopped VPN can't turn
// green here.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const flush = () => new Promise((resolve) => setImmediate(resolve));

function element() {
  const classes = new Set();
  const secret = { classList: { toggle: (c, on) => (on ? classes.add(c) : classes.delete(c)) } };
  const attrs = {};
  return {
    textContent: '', className: '', title: '', hidden: false, isConnected: true, classes, attrs,
    closest: (s) => (s === '.ip-secret' ? secret : null),
    setAttribute: (k, v) => { attrs[k] = v; },
    getAttribute: (k) => attrs[k] ?? null,
  };
}

const json = (data) => () => Promise.resolve({ ok: true, json: () => Promise.resolve(data) });

function load(answer, { ports = true, card = true } = {}) {
  const els = {};
  const document = {
    getElementById: (id) => {
      if (!card) return null;
      if (!ports && /-(ports|port|client-port|port-sync)$/.test(id)) return null;
      els[id] ??= element();
      return els[id];
    },
  };
  const urls = [];
  const timers = [];
  const ctx = runSlice('_vpn_card_script.html.twig', '// ── VPN card', 'vpnCardStart', {
    document,
    fetch: (url) => { urls.push(url); return answer(); },
    setInterval: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
    VPN_CARD_I18N: { unverified: 'Unverified', refresh_failed: 'No answer' },
  });
  return { ctx, els, urls, timers };
}

const VPN = {
  configured: true, state: 'connected', dot: 'connected', text: 'Connected', hint: 'Connected to Gluetun',
  public_ip: '203.0.113.7', country: 'Netherlands', city: 'Amsterdam', organization: 'Example VPN',
  show_ports: true, forwarded_port: 51413, client_port: 6881, port_sync: false,
  sync_class: 'desync', sync_text: 'KO', sync_title: '51413 vs 6881',
  leak: null, leak_text: null, leak_hint: null,
};

describe('VPN card', () => {
  it('shows the client alone without Gluetun', async () => {
    const { ctx, els } = load(json({ ...VPN, state: 'clear', country: null, organization: null, show_ports: false, show_provider: false, interface: 'wg0', interface_text: 'Bound to wg0' }));
    ctx.vpnCardRefresh('qbt', '/x');
    await flush();
    assert.equal(els['qbt-vpn-provider'].hidden, true);
    assert.equal(els['qbt-vpn-loc'].hidden, true);
    assert.equal(els['qbt-vpn-bound'].hidden, false);
    assert.equal(els['qbt-vpn-bound'].textContent, 'Bound to wg0');
  });

  it('shows the provider, and no interface, with Gluetun', async () => {
    const { ctx, els } = load(json({ ...VPN, show_provider: true, interface: null, interface_text: null }));
    ctx.vpnCardRefresh('qbt', '/x');
    await flush();
    assert.equal(els['qbt-vpn-provider'].hidden, false);
    assert.equal(els['qbt-vpn-bound'].hidden, true);
  });

  for (const prefix of ['qbt', 'deluge']) {
    it(`fills the ${prefix} card`, async () => {
      const { ctx, els, urls } = load(json(VPN));
      ctx.vpnCardRefresh(prefix, '/x/api/vpn');
      await flush();

      const get = (id) => els[`${prefix}-${id}`];
      assert.deepEqual(urls, ['/x/api/vpn']);
      assert.equal(get('vpn-card').attrs['data-vpn-state'], 'connected');
      assert.equal(get('vpn-dot').className, 'qbt-vpn-dot connected');
      assert.equal(get('vpn-dot').title, 'Connected to Gluetun');
      assert.equal(get('vpn-state').textContent, 'Connected');
      assert.equal(get('vpn-state').title, 'Connected to Gluetun');
      assert.equal(get('vpn-ip').textContent, '203.0.113.7');
      assert.equal(get('vpn-ip').classes.has('is-empty'), false);
      assert.equal(get('vpn-loc').hidden, false);
      assert.equal(get('vpn-country').textContent, 'Netherlands');
      assert.equal(get('vpn-city').textContent, ' · Amsterdam');
      assert.equal(get('vpn-provider').textContent, 'Example VPN');
      assert.equal(get('vpn-provider').title, 'Example VPN');
      assert.equal(get('vpn-ports').hidden, false);
      assert.equal(get('vpn-port').textContent, '51413');
      assert.equal(get('client-port').textContent, '6881');
      assert.equal(get('port-sync').className, 'qbt-port-badge desync');
      assert.equal(get('port-sync').textContent, 'KO');
      assert.equal(get('port-sync').title, '51413 vs 6881');
      assert.equal(get('vpn-leak').hidden, true);
    });
  }

  it('fills the Usenet strip, which has no ports', async () => {
    const { ctx, els } = load(json({ ...VPN, show_ports: false }), { ports: false });
    ctx.vpnCardRefresh('usenet', '/usenet/sabnzbd/api/vpn');
    await flush();
    assert.equal(els['usenet-vpn-state'].textContent, 'Connected');
  });

  it('shows a stopped VPN: amber, no address, no location, no ports', async () => {
    const { ctx, els } = load(json({ ...VPN, state: 'stopped', dot: 'warn', text: 'VPN not running (stopped)', hint: '',
      public_ip: null, country: null, city: null, organization: null, forwarded_port: null, show_ports: false }));
    ctx.vpnCardRefresh('deluge', '/x');
    await flush();

    assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot warn');
    assert.equal(els['deluge-vpn-state'].textContent, 'VPN not running (stopped)');
    assert.equal(els['deluge-vpn-ip'].textContent, '—');
    assert.equal(els['deluge-vpn-ip'].classes.has('is-empty'), true);
    assert.equal(els['deluge-vpn-loc'].hidden, true);
    assert.equal(els['deluge-vpn-provider'].textContent, '—');
    assert.equal(els['deluge-vpn-ports'].hidden, true);
  });

  it('shows the leak line, and hides it once the leak is gone', async () => {
    const { ctx, els } = load(json(VPN));
    ctx.vpnCardFill('deluge', { ...VPN, state: 'leak', dot: 'disconnected', leak: 'leak_deluge', leak_text: 'Leak: Deluge', leak_hint: 'Check it' });
    assert.equal(els['deluge-vpn-leak'].hidden, false);
    assert.equal(els['deluge-vpn-leak'].textContent, 'Leak: Deluge');
    assert.equal(els['deluge-vpn-leak'].title, 'Check it');
    assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot disconnected');

    ctx.vpnCardFill('deluge', VPN);
    assert.equal(els['deluge-vpn-leak'].hidden, true);
    assert.equal(els['deluge-vpn-leak'].textContent, '');
  });

  const failures = {
    'the network fails': () => Promise.reject(new Error('offline')),
    'the server errors': () => Promise.resolve({ ok: false, json: () => Promise.resolve({}) }),
    'a login page comes back': () => Promise.resolve({ ok: true, json: () => Promise.reject(new SyntaxError('<html>')) }),
    'the card could not be built': json({ configured: true, state: null }),
  };
  for (const [name, answer] of Object.entries(failures)) {
    it(`goes unverified when ${name}`, async () => {
      const { ctx, els } = load(answer);
      ctx.vpnCardFill('deluge', VPN);
      ctx.vpnCardRefresh('deluge', '/x');
      await flush();

      assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot unknown');
      assert.equal(els['deluge-vpn-state'].textContent, 'Unverified');
      assert.equal(els['deluge-vpn-state'].title, 'No answer');
    });
  }

  it('keeps showing a leak when a refresh fails', async () => {
    const { ctx, els } = load(failures['the network fails']);
    ctx.vpnCardFill('deluge', { ...VPN, state: 'leak', dot: 'disconnected', text: 'Possible leak', leak: 'leak_deluge', leak_text: 'Leak: Deluge' });
    ctx.vpnCardRefresh('deluge', '/x');
    await flush();

    assert.equal(els['deluge-vpn-dot'].className, 'qbt-vpn-dot disconnected');
    assert.equal(els['deluge-vpn-state'].textContent, 'Possible leak');
    assert.equal(els['deluge-vpn-leak'].hidden, false);
  });

  it('ignores an answer for a page that is gone', async () => {
    for (const answer of [json(VPN), failures['the network fails']]) {
      const { ctx, els } = load(answer);
      ctx.vpnCardRefresh('deluge', '/x');
      els['deluge-vpn-card'].isConnected = false;
      await flush();
      assert.equal(els['deluge-vpn-dot'], undefined);
    }
  });

  it('leaves the card alone when Gluetun is no longer configured', async () => {
    const { ctx, els } = load(json({ configured: false }));
    ctx.vpnCardRefresh('deluge', '/x');
    await flush();
    assert.deepEqual(Object.keys(els), ['deluge-vpn-card']);
  });

  it('asks at once only when the page is still checking, then every 30 s', () => {
    for (const [state, asked] of [['checking', 1], ['connected', 0]]) {
      const { ctx, els, urls, timers } = load(json(VPN));
      els['deluge-vpn-card'] = element();
      els['deluge-vpn-card'].attrs['data-vpn-state'] = state;
      assert.equal(ctx.vpnCardStart('deluge', '/x'), 1);
      assert.equal(urls.length, asked);
      assert.equal(timers[0].ms, 30000);
      timers[0].fn();
      assert.equal(urls.length, asked + 1);
    }
  });

  it('does nothing without a card', () => {
    const { ctx, urls, timers } = load(json(VPN), { card: false });
    assert.equal(ctx.vpnCardStart('deluge', '/x'), null);
    ctx.vpnCardRefresh('deluge', '/x');
    assert.equal(urls.length + timers.length, 0);
  });
});
