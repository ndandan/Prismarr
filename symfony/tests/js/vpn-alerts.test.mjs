// vpnAlerts(): toasts when the Gluetun chip changes between two topbar
// health polls (base.html.twig). The last seen state lives in
// sessionStorage, so a Turbo visit or a reload doesn't re-announce it, and
// the very first sighting is a silent baseline.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const I18N = {
  'vpn.alert.down': 'VPN down: __NOTE__',
  'vpn.alert.down_plain': 'VPN down',
  'vpn.alert.leak': 'VPN leak: __NOTE__',
  'vpn.alert.up': 'VPN back up',
  'vpn.alert.port': 'Port changed to __PORT__',
  'vpn.alert.port_desync': 'Port changed to __PORT__, Deluge out of sync',
};

function memoryStorage() {
  const m = {};
  return { getItem: (k) => (k in m ? m[k] : null), setItem: (k, v) => { m[k] = String(v); }, _m: m };
}

function load(storage = memoryStorage()) {
  const toasts = [];
  const window = { _i18n: I18N, _prismarrToast: (msg, type) => toasts.push({ msg, type }), sessionStorage: storage };
  const ctx = runSlice('base.html.twig', '// ── VPN alerts', 'vpnAlerts', { window });
  return { ctx, toasts, storage };
}

const chip = (over = {}) => ({ id: 'gluetun', name: 'Gluetun', status: 'up', latencyMs: 3, note: null, leak: false, forwardedPort: 40517, portSync: true, ...over });
const unknown = (over = {}) => chip({ status: 'unknown', note: 'no address yet', latencyMs: null, ...over });
const other = { id: 'deluge', name: 'Deluge', status: 'up', latencyMs: 4 };

describe('vpnAlerts', () => {
  it('stays silent on the first sighting (baseline)', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([other, chip({ status: 'down', note: 'Login refused' })]);
    assert.deepEqual(toasts, []);
  });

  it('announces the VPN going down, with the reason', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([chip()]);
    ctx.vpnAlerts([chip({ status: 'down', note: 'Login refused', latencyMs: null })]);
    assert.deepEqual(toasts, [{ msg: 'VPN down: Login refused', type: 'danger' }]);
  });

  it('announces a stopped VPN as a warning', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([chip()]);
    ctx.vpnAlerts([chip({ status: 'degraded', note: 'VPN not running (stopped)' })]);
    assert.deepEqual(toasts, [{ msg: 'VPN down: VPN not running (stopped)', type: 'warning' }]);
  });

  it('announces a leak once, as danger', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([chip()]);
    ctx.vpnAlerts([chip({ status: 'down', leak: true, note: 'Leak: Deluge is not using the VPN' })]);
    ctx.vpnAlerts([chip({ status: 'down', leak: true, note: 'Leak: Deluge is not using the VPN' })]);
    assert.deepEqual(toasts, [{ msg: 'VPN leak: Leak: Deluge is not using the VPN', type: 'danger' }]);
  });

  it('announces a second client that starts leaking, not one that stops', () => {
    const { ctx, toasts } = load();
    const leak = (note) => ctx.vpnAlerts([chip({ status: 'down', leak: true, note })]);
    ctx.vpnAlerts([chip()]);
    leak('Deluge leaks');
    leak('Deluge leaks · SABnzbd leaks');
    leak('SABnzbd leaks');
    assert.deepEqual(toasts.map((t) => t.msg), ['VPN leak: Deluge leaks', 'VPN leak: Deluge leaks · SABnzbd leaks']);
  });

  it('says nothing when the VPN goes unverified and comes back', () => {
    const { ctx, toasts } = load();
    [chip(), unknown(), chip()].forEach((c) => ctx.vpnAlerts([c]));
    assert.deepEqual(toasts, []);
  });

  it('announces a leak found after an unverified first poll', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([unknown()]);
    ctx.vpnAlerts([chip({ status: 'down', leak: true, note: 'Deluge leaks' })]);
    assert.deepEqual(toasts, [{ msg: 'VPN leak: Deluge leaks', type: 'danger' }]);
  });

  it('does not say "back up" after an unverified first poll', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([unknown()]);
    ctx.vpnAlerts([chip()]);
    assert.deepEqual(toasts, []);
  });

  it('still says "back up" when an outage passed through unverified', () => {
    const { ctx, toasts } = load();
    [chip({ status: 'down', note: 'x' }), unknown(), chip()].forEach((c) => ctx.vpnAlerts([c]));
    assert.deepEqual(toasts, [{ msg: 'VPN back up', type: 'success' }]);
  });

  it('does not repeat a leak seen before an unverified poll', () => {
    const { ctx, toasts } = load();
    const leak = chip({ status: 'down', leak: true, note: 'Deluge leaks' });
    [chip(), leak, unknown(), leak].forEach((c) => ctx.vpnAlerts([c]));
    assert.equal(toasts.length, 1);
  });

  it('does not repeat a leak stored by an earlier version', () => {
    const storage = memoryStorage();
    storage.setItem('prismarr.vpn.last', JSON.stringify({ up: false, leak: true, port: null }));
    const { ctx, toasts } = load(storage);
    ctx.vpnAlerts([chip({ status: 'down', leak: true, note: 'Deluge leaks', forwardedPort: null })]);
    assert.deepEqual(toasts, []);
  });

  it('announces the VPN coming back', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([chip({ status: 'down', note: 'Gluetun unreachable' })]);
    ctx.vpnAlerts([chip({ status: 'slow' })]);
    assert.deepEqual(toasts, [{ msg: 'VPN back up', type: 'success' }]);
  });

  it('announces a new forwarded port, and a Deluge out of sync', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([chip()]);
    ctx.vpnAlerts([chip({ forwardedPort: 51820, portSync: true })]);
    ctx.vpnAlerts([chip({ forwardedPort: 60000, portSync: false })]);
    assert.deepEqual(toasts, [
      { msg: 'Port changed to 51820', type: 'info' },
      { msg: 'Port changed to 60000, Deluge out of sync', type: 'warning' },
    ]);
  });

  it('does not treat a port going unknown as a change', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([chip()]);
    ctx.vpnAlerts([chip({ forwardedPort: null, portSync: null })]);
    ctx.vpnAlerts([chip()]);
    assert.deepEqual(toasts, []);
  });

  it('keeps its memory across page loads (sessionStorage)', () => {
    const storage = memoryStorage();
    load(storage).ctx.vpnAlerts([chip()]);
    const second = load(storage);
    second.ctx.vpnAlerts([chip({ status: 'down', note: 'Gluetun unreachable' })]);
    assert.deepEqual(second.toasts, [{ msg: 'VPN down: Gluetun unreachable', type: 'danger' }]);
  });

  it('announces a leak without Gluetun, also as the first thing it finds out', () => {
    const alone = (over) => chip({ id: 'vpn', name: 'VPN', latencyMs: null, forwardedPort: null, portSync: null, ...over });
    for (const before of ['up', 'unknown']) {
      const { ctx, toasts } = load();
      ctx.vpnAlerts([alone({ status: before })]);
      ctx.vpnAlerts([alone({ status: 'down', leak: true, note: 'qBittorrent' })]);
      assert.deepEqual(toasts, [{ msg: 'VPN leak: qBittorrent', type: 'danger' }], before);
    }
  });

  it('never says the VPN is back without Gluetun: nobody knows that', () => {
    const { ctx, toasts } = load();
    ctx.vpnAlerts([chip({ id: 'vpn', status: 'down', leak: true, note: 'qBittorrent' })]);
    ctx.vpnAlerts([chip({ id: 'vpn', status: 'up' })]);
    assert.deepEqual(toasts, []);
  });

  it('does nothing without a Gluetun chip (non-admin, or not configured)', () => {
    const { ctx, toasts, storage } = load();
    ctx.vpnAlerts([other]);
    ctx.vpnAlerts([]);
    assert.deepEqual(toasts, []);
    assert.deepEqual(storage._m, {});
  });

  it('survives storage that throws', () => {
    const throwing = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };
    const { ctx, toasts } = load(throwing);
    ctx.vpnAlerts([chip()]);
    ctx.vpnAlerts([chip({ status: 'down', note: 'x' })]);
    assert.deepEqual(toasts, []);
  });
});
