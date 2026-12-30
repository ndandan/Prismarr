// Hidden IPs (base.html.twig head script): every VPN / home IP is masked
// until the eye button is pressed. The choice is one attribute on <html>, so
// a card redrawn by its refresh needs no script, and it is kept in
// localStorage.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

function memoryStorage(initial = {}) {
  const m = { ...initial };
  return {
    getItem: (k) => (k in m ? m[k] : null),
    setItem: (k, v) => { m[k] = String(v); },
    removeItem: (k) => { delete m[k]; },
    _m: m,
  };
}

function load(localStorage) {
  const attrs = {};
  const listeners = [];
  const document = {
    documentElement: {
      hasAttribute: (k) => k in attrs,
      setAttribute: (k, v) => { attrs[k] = v; },
      removeAttribute: (k) => { delete attrs[k]; },
    },
    addEventListener: (type, fn) => listeners.push({ type, fn }),
  };
  const onWindow = {};
  const window = { addEventListener: (type, fn) => { onWindow[type] = fn; } };
  const ctx = runSlice('base.html.twig', '// ── Hidden IPs', 'initHiddenIps', { document, window, localStorage });
  ctx.initHiddenIps();
  const press = (hit = true) => listeners.forEach((l) => l.fn({ target: { closest: (s) => (hit && s === '[data-ip-toggle]' ? {} : null) } }));
  return { ctx, attrs, listeners, press, onWindow };
}

describe('hidden IPs', () => {
  it('hides by default and stores nothing', () => {
    const storage = memoryStorage();
    const { attrs } = load(storage);
    assert.deepEqual(attrs, {});
    assert.deepEqual(storage._m, {});
  });

  it('shows on a press, remembers it, and hides on the next', () => {
    const storage = memoryStorage();
    const { attrs, press } = load(storage);
    press();
    assert.equal(attrs['data-show-ip'], '1');
    assert.equal(storage._m['prismarr.showIp'], '1');
    press();
    assert.deepEqual(attrs, {});
    assert.deepEqual(storage._m, {});
  });

  it('is shown from the start when it was left on', () => {
    const { attrs } = load(memoryStorage({ 'prismarr.showIp': '1' }));
    assert.equal(attrs['data-show-ip'], '1');
  });

  it('ignores clicks elsewhere', () => {
    const { attrs, press } = load(memoryStorage());
    press(false);
    assert.deepEqual(attrs, {});
  });

  it('still works when the browser blocks storage', () => {
    const boom = () => { throw new Error('SecurityError'); };
    const { attrs, press } = load({ getItem: boom, setItem: boom, removeItem: boom });
    press();
    assert.equal(attrs['data-show-ip'], '1');
    press();
    assert.deepEqual(attrs, {});
  });

  it('follows the other open tabs', () => {
    const storage = memoryStorage({ 'prismarr.showIp': '1' });
    const { attrs, onWindow } = load(storage);
    storage.removeItem('prismarr.showIp');
    onWindow.storage({ key: 'something.else' });
    assert.equal(attrs['data-show-ip'], '1');
    onWindow.storage({ key: 'prismarr.showIp' });
    assert.deepEqual(attrs, {}, 'hidden in another tab');
    storage.setItem('prismarr.showIp', '1');
    onWindow.storage({ key: 'prismarr.showIp' });
    assert.equal(attrs['data-show-ip'], '1');
    storage.removeItem('prismarr.showIp');
    onWindow.storage({ key: null });
    assert.deepEqual(attrs, {}, 'site data cleared');
  });

  it('catches up when the browser brings a page back', () => {
    const storage = memoryStorage({ 'prismarr.showIp': '1' });
    const { attrs, onWindow } = load(storage);
    storage.removeItem('prismarr.showIp');
    onWindow.pageshow({ persisted: false });
    assert.equal(attrs['data-show-ip'], '1');
    onWindow.pageshow({ persisted: true });
    assert.deepEqual(attrs, {});
  });

  it('listens once however often the script runs', () => {
    const { ctx, listeners } = load(memoryStorage());
    ctx.initHiddenIps();
    assert.equal(listeners.length, 1);
  });
});
