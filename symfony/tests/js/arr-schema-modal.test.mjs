// Review 2026-12-22, A2 / M5: the shared Radarr/Sonarr edit modal. The *arr
// copies every property of the body onto the stored item, so whatever the
// payload leaves out is reset (a saved download client came back disabled).
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const TPL = 'radarr/_schema_modal.html.twig';
const esc = (s) => (s === null || s === undefined ? '' : String(s)
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'));
const plain = (v) => JSON.parse(JSON.stringify(v));

const payloadHelpers = () => runSlice(TPL, '/* ── Payload helpers', 'buildPayload');
const build = (schema, item, name, inputs = {}, flags = {}) =>
  plain(payloadHelpers().buildPayload(schema, item, name, inputs, flags));

const CLIENT_SCHEMA = {
  implementation: 'QBittorrent', implementationName: 'qBittorrent', configContract: 'QBittorrentSettings',
  enable: false, protocol: 'torrent', priority: 1, removeCompletedDownloads: true, removeFailedDownloads: true,
  presets: [{ name: 'x' }],
  fields: [{ name: 'host', value: 'localhost' }, { name: 'movieCategory', value: 'radarr' }, { name: 'secret', hidden: 'hidden' }],
};
const CLIENT = {
  id: 3, name: 'qBit', implementation: 'QBittorrent', configContract: 'QBittorrentSettings',
  enable: true, protocol: 'torrent', priority: 1, removeCompletedDownloads: true, removeFailedDownloads: false, tags: [4],
  fields: [{ name: 'host', value: '10.0.0.5' }, { name: 'movieCategory', value: 'films' }],
};

describe('buildPayload', () => {
  it('keeps every property the form does not know (a saved client stays enabled)', () => {
    const p = build(CLIENT_SCHEMA, CLIENT, 'qBit', { movieCategory: { rendered: 'films', current: 'movies' } });
    assert.equal(p.enable, true);
    assert.equal(p.removeCompletedDownloads, true);
    assert.equal(p.removeFailedDownloads, false);
    assert.equal(p.priority, 1);
    assert.deepEqual(p.tags, [4]);
    assert.equal(p.id, 3);
    assert.equal('enableRss' in p, false, 'indexer flags do not belong on a download client');
    assert.deepEqual(p.fields.find((f) => f.name === 'movieCategory'), { name: 'movieCategory', value: 'movies' });
    assert.deepEqual(p.fields.find((f) => f.name === 'host'), { name: 'host', value: '10.0.0.5' });
  });

  it('starts a new item from the schema entry, without its presets', () => {
    const p = build(CLIENT_SCHEMA, null, 'New', {}, { enable: true });
    assert.equal(p.enable, true);
    assert.equal(p.removeCompletedDownloads, true);
    assert.equal(p.name, 'New');
    assert.deepEqual(p.tags, []);
    assert.equal('presets' in p, false);
    assert.equal('id' in p, false);
  });

  it('keeps indexer and notification properties it has no control for', () => {
    const indexer = build({ fields: [] }, { id: 1, enableRss: true, downloadClientId: 7, seasonSearchMaximumSingleEpisodeAge: 3, fields: [] }, 'I', {}, { enableRss: false });
    assert.equal(indexer.downloadClientId, 7);
    assert.equal(indexer.seasonSearchMaximumSingleEpisodeAge, 3);
    assert.equal(indexer.enableRss, false);
    const notif = build({ fields: [] }, { id: 1, onSeriesDelete: true, fields: [] }, 'N', {}, { onGrab: true });
    assert.equal(notif.onSeriesDelete, true);
    assert.equal(notif.onGrab, true);
  });

  it('sends an untouched field back exactly as it was stored', () => {
    const headers = [{ key: 'X-A', value: '1' }];
    const schema = { fields: [{ name: 'headers', type: 'keyValueList' }, { name: 'args' }, { name: 'age', value: 5 }] };
    const item = { id: 1, fields: [{ name: 'headers', value: headers }, { name: 'args', value: '--title "My lib"' }, { name: 'age' }, { name: 'gone', value: 'kept' }] };
    const p = build(schema, item, 'W', { args: { rendered: '--title ', current: '--title ' }, age: { rendered: null, current: null } });
    assert.deepEqual(p.fields[0].value, headers);
    assert.equal(p.fields[1].value, '--title "My lib"');
    assert.equal(p.fields[2].value, null, 'a stored empty value does not become the schema default');
    assert.deepEqual(p.fields[3], { name: 'gone', value: 'kept' });
  });

  it('does not change the item it was given', () => {
    const before = plain(CLIENT);
    build(CLIENT_SCHEMA, CLIENT, 'renamed', { host: { rendered: 'a', current: 'b' } }, { enable: false });
    assert.deepEqual(CLIENT, before);
  });
});

describe('renderField', () => {
  const I18N = { cats_placeholder: '', csv_help: '', csv_placeholder: '', path_placeholder: '', newznab: new Proxy({}, { get: (_, k) => 'L-' + String(k) }) };
  const render = (field, item) => {
    const ctx = runSlice(TPL, '/* ── Payload helpers', 'renderField', { MID: 'm', I18N, esc });
    return ctx.renderField(field, item);
  };

  it('keeps a double quote inside the value', () => {
    const html = render({ name: 'args', type: 'textbox', label: 'Args' }, { fields: [{ name: 'args', value: '--title "My lib"' }] });
    assert.match(html, /value="--title &quot;My lib&quot;"/);
  });

  it('escapes labels and help texts', () => {
    const html = render({ name: 'a', type: 'textbox', label: '<b>L</b>', helpText: '<i>H</i>' }, null);
    assert.doesNotMatch(html, /<b>|<i>/);
  });

  it('shows and ticks categories that are not in the built-in list', () => {
    const html = render({ name: 'categories', type: 'select' }, { fields: [{ name: 'categories', value: [5000, 5030, 5040, 100027] }] });
    for (const c of [5000, 5030, 5040, 100027]) assert.match(html, new RegExp(`data-val="${c}" checked`));
  });

  it('labels TV and TV/HD with their Newznab numbers', () => {
    const html = render({ name: 'categories', type: 'select' }, { fields: [{ name: 'categories', value: [5000, 5040] }] });
    assert.match(html, /L-tv <small[^>]*>\(5000\)/);
    assert.match(html, /L-tv_hd <small[^>]*>\(5040\)/);
  });

  it('keeps a multi-select value the options do not offer', () => {
    const html = render({ name: 's', type: 'select', selectOptions: [{ value: 1, name: 'one' }] }, { fields: [{ name: 's', value: [1, 9] }] });
    assert.match(html, /data-val="9" checked/);
  });

  it('offers the stored value of a dropdown even when it is not an option', () => {
    const html = render({ name: 's', type: 'select', selectOptions: [{ value: 1, name: 'one' }] }, { fields: [{ name: 's', value: 9 }] });
    assert.match(html, /<option value="9" selected>/);
  });

  it('leaves structured values out of the form (they travel untouched)', () => {
    assert.equal(render({ name: 'headers', type: 'keyValueList' }, null), '');
    assert.equal(render({ name: 'h', type: 'textbox' }, { fields: [{ name: 'h', value: [{ key: 'a' }] }] }), '');
  });
});
