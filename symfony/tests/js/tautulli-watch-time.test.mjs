// fmtDuration(): the Tautulli page's chart-axis and tooltip formatter for the
// Play Duration metric. It follows the same rules as the server-side
// `watch_time` filter (WatchTimeExtension): days + hours + minutes, rounded to
// the nearest minute, units from the translated templates in WATCH_TIME.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const WATCH_TIME = { dhm: '__D__d __H__h __M__m', hm: '__H__h __M__m', m: '__M__m' };

function load() {
  return runSlice('tautulli/index.html.twig', 'function fmtDuration(', 'fmtDuration', { WATCH_TIME });
}

describe('fmtDuration (tautulli/index.html.twig)', () => {
  it('rounds to the nearest minute', () => {
    const { fmtDuration } = load();
    assert.equal(fmtDuration(1368235), '15d 20h 4m'); // 380h 3m 55s
    assert.equal(fmtDuration(29), '0m');
    assert.equal(fmtDuration(30), '1m');
  });

  it('carries into days and keeps inner zero units', () => {
    const { fmtDuration } = load();
    assert.equal(fmtDuration(13173383), '152d 11h 16m');
    assert.equal(fmtDuration(86370), '1d 0h 0m');
    assert.equal(fmtDuration(173100), '2d 0h 5m');
  });

  it('drops leading zero units', () => {
    const { fmtDuration } = load();
    assert.equal(fmtDuration(66090), '18h 22m');
    assert.equal(fmtDuration('2700'), '45m');
  });

  it('treats junk and negatives as zero', () => {
    const { fmtDuration } = load();
    assert.equal(fmtDuration(null), '0m');
    assert.equal(fmtDuration('abc'), '0m');
    assert.equal(fmtDuration(-60), '0m');
  });
});
