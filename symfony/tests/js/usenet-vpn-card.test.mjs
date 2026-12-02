// refreshUsenetVpn(): the Gluetun VPN strip on the Usenet page. Polls
// <page>/api/vpn and fills the strip: status dot, IP, location, provider,
// and the reason when Gluetun gives no answer.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const TEMPLATE = 'usenet/index.html.twig';
const flush = () => new Promise((resolve) => setImmediate(resolve));

const I18N = {
  connected: 'connected',
  error_auth: 'Login refused',
  error_unreachable: 'Unreachable',
  error_http: 'HTTP __CODE__',
  hint_auth: 'auth hint __CODE__',
  hint_unreachable: 'unreachable hint',
  hint_http: 'http hint __CODE__',
};

function load(answer, { present = true } = {}) {
  const els = {};
  const card = {
    dataset: { vpnUrl: '/usenet/sabnzbd/api/vpn' },
    isConnected: true,
    querySelector: (sel) => {
      if (!present) return null;
      const id = sel.replace(/^#/, '');
      els[id] ??= { textContent: '', className: '', title: '', hidden: false };
      return els[id];
    },
  };
  const urls = [];
  const fetch = (url) => {
    urls.push(url);
    return Promise.resolve({ json: () => Promise.resolve(answer) });
  };
  const ctx = runSlice(TEMPLATE, '// ── VPN strip (Gluetun)', 'refreshUsenetVpn', {
    fetch, VPN_CARD: card, VPN_I18N: I18N,
  });
  return { ctx, els, urls };
}

const VPN = {
  configured: true, ok: true, error: null, http: null, public_ip: '203.0.113.7',
  country: 'Netherlands', city: 'Amsterdam', organization: 'Example VPN',
};

describe('Usenet VPN strip refreshUsenetVpn', () => {
  it('polls the card URL and fills the strip', async () => {
    const { ctx, els, urls } = load(VPN);
    ctx.refreshUsenetVpn();
    await flush();

    assert.deepEqual(urls, ['/usenet/sabnzbd/api/vpn']);
    assert.equal(els['usenet-vpn-dot'].className, 'qbt-vpn-dot connected');
    assert.equal(els['usenet-vpn-dot'].title, 'connected');
    assert.equal(els['usenet-vpn-ip'].textContent, '203.0.113.7');
    assert.equal(els['usenet-vpn-country'].textContent, 'Netherlands');
    assert.equal(els['usenet-vpn-city'].textContent, 'Amsterdam');
    assert.equal(els['usenet-vpn-provider'].textContent, 'Example VPN');
    assert.equal(els['usenet-vpn-error'].hidden, true);
    assert.equal(els['usenet-vpn-loc'].hidden, false);
  });

  it('says the login was refused, with the code in the hint', async () => {
    const { ctx, els } = load({ configured: true, ok: false, error: 'auth', http: 403, public_ip: null });
    ctx.refreshUsenetVpn();
    await flush();

    assert.equal(els['usenet-vpn-dot'].className, 'qbt-vpn-dot disconnected');
    assert.equal(els['usenet-vpn-error'].hidden, false);
    assert.equal(els['usenet-vpn-error'].textContent, 'Login refused');
    assert.equal(els['usenet-vpn-error'].title, 'auth hint 403');
    assert.equal(els['usenet-vpn-dot'].title, 'auth hint 403');
    assert.equal(els['usenet-vpn-loc'].hidden, true);
    assert.equal(els['usenet-vpn-ip'].textContent, '—');
  });

  it('says Gluetun is unreachable', async () => {
    const { ctx, els } = load({ configured: true, ok: false, error: 'unreachable', http: null });
    ctx.refreshUsenetVpn();
    await flush();

    assert.equal(els['usenet-vpn-error'].textContent, 'Unreachable');
    assert.equal(els['usenet-vpn-error'].title, 'unreachable hint');
  });

  it('shows the leak line and turns the dot red when SABnzbd leaks', async () => {
    const { ctx, els } = load({ ...VPN, leak: 'leak_sabnzbd', leak_text: 'Leak: SABnzbd', leak_hint: 'SABnzbd sees 198.51.100.9' });
    ctx.refreshUsenetVpn();
    await flush();

    assert.equal(els['usenet-vpn-leak'].hidden, false);
    assert.equal(els['usenet-vpn-leak'].textContent, 'Leak: SABnzbd');
    assert.equal(els['usenet-vpn-leak'].title, 'SABnzbd sees 198.51.100.9');
    assert.equal(els['usenet-vpn-dot'].className, 'qbt-vpn-dot disconnected');
  });

  it('hides the leak line when there is none', async () => {
    const { ctx, els } = load({ ...VPN, leak: null });
    ctx.refreshUsenetVpn();
    await flush();

    assert.equal(els['usenet-vpn-leak'].hidden, true);
  });

  it('leaves the strip alone when Gluetun is not configured', async () => {
    const { ctx, els } = load({ configured: false });
    ctx.refreshUsenetVpn();
    await flush();

    assert.deepEqual(Object.keys(els), []);
  });

  it('does not throw when the strip elements are missing', async () => {
    const { ctx } = load(VPN, { present: false });
    ctx.refreshUsenetVpn();
    await flush();
  });
});
