// Review 2026-12-22, A1: "Save" on the quality definitions posted every row
// from its sliders, turned "unlimited" (null) into 0 and cut limits at 400.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const plain = (v) => JSON.parse(JSON.stringify(v));

for (const app of ['radarr', 'sonarr']) {
  const load = () => runSlice(`${app}/quality.html.twig`, '/* ── Size limits', 'changedDefinition');
  const change = (orig, title, rendered, current, total) => {
    const r = load().changedDefinition(orig, title, rendered, current, total);
    return r === null ? null : plain(r);
  };

  describe(`${app}: changedDefinition`, () => {
    const remux = { id: 24, title: 'Remux-2160p', minSize: 0, preferredSize: null, maxSize: null };

    it('skips a row nobody touched', () => {
      const r = { min: 0, pref: 2000, max: 2000 };
      assert.equal(change(remux, 'Remux-2160p', r, { ...r }, 2000), null);
    });

    it('keeps "unlimited" when only the title changed', () => {
      const r = { min: 35, pref: 95, max: 1000 };
      const d = change({ id: 1, title: 'WEBDL-2160p', minSize: 35, preferredSize: 95, maxSize: null }, 'WEB 4K', r, { ...r }, 1000);
      assert.deepEqual(d, { id: 1, title: 'WEB 4K', minSize: 35, preferredSize: 95, maxSize: null });
    });

    it('keeps the exact stored numbers of the handles that did not move', () => {
      const r = { min: 187.4, pref: 1999, max: 2000 };
      const d = change({ id: 1, title: 't', minSize: 187.42, preferredSize: 1999, maxSize: 2000 }, 't', r, { ...r, min: 100 }, 2000);
      assert.deepEqual(d, { id: 1, title: 't', minSize: 100, preferredSize: 1999, maxSize: 2000 });
    });

    it('reads the end of the slider as unlimited, and a lower position as a limit', () => {
      const r = { min: 0, pref: 95, max: 100 };
      const orig = { id: 1, title: 't', minSize: 0, preferredSize: 95, maxSize: 100 };
      assert.equal(change(orig, 't', r, { ...r, max: 2000 }, 2000).maxSize, null);
      assert.equal(change(remux, 'Remux-2160p', { min: 0, pref: 2000, max: 2000 }, { min: 0, pref: 2000, max: 500 }, 2000).maxSize, 500);
    });

    it('never turns the minimum into null', () => {
      const r = { min: 0, pref: 2000, max: 2000 };
      assert.equal(change(remux, 'Remux-2160p', r, { ...r, min: 2000 }, 2000).minSize, 2000);
    });
  });

  describe(`${app}: moveSize`, () => {
    const { moveSize } = runSlice(`${app}/quality.html.twig`, '/* ── Size limits', 'moveSize');
    const move = (sizes, which, value, follows, push) => plain(moveSize(sizes, which, value, 2000, follows, push));

    it('leaves the other sizes exactly as they were when one is typed', () => {
      assert.deepEqual(move({ min: 35, pref: 95, max: 2000 }, 'max', 341.3, false, true), { min: 35, pref: 95, max: 341.3 });
      assert.deepEqual(move({ min: 1, pref: 2000, max: 2000 }, 'min', 3, true, true), { min: 3, pref: 2000, max: 2000 });
    });
    it('takes an unlimited preferred size down with max, and back up', () => {
      const down = move({ min: 1, pref: 2000, max: 2000 }, 'max', 300, true, false);
      assert.deepEqual(down, { min: 1, pref: 300, max: 300 });
      assert.deepEqual(move(down, 'max', 2000, true, false), { min: 1, pref: 2000, max: 2000 });
    });
    it('stops a dragged handle at its neighbour, and lets a typed value push it', () => {
      assert.deepEqual(move({ min: 1, pref: 50, max: 60 }, 'min', 80, false, false), { min: 50, pref: 50, max: 60 });
      assert.deepEqual(move({ min: 1, pref: 50, max: 60 }, 'min', 80, false, true), { min: 80, pref: 80, max: 80 });
      assert.deepEqual(move({ min: 10, pref: 50, max: 60 }, 'max', 5, false, false), { min: 10, pref: 50, max: 50 });
    });
  });
}
