// Review 2026-12-22, M8: previews of a cancelled bulk rename arrived late and
// were added to the next one, so titles nobody had selected were renamed.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const settle = async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); };
const plain = (v) => JSON.parse(JSON.stringify(v));

for (const page of ['films', 'series']) {
  const load = () => runSlice(`media/${page}.html.twig`, '/* ── Bulk rename previews', 'collectRenamePreviews');

  describe(`${page}: collectRenamePreviews`, () => {
    it('ignores the answers of a run that was replaced', async () => {
      const ctx = load();
      const late = {};
      const seen = [];
      ctx.collectRenamePreviews([1, 2], (id) => new Promise((r) => { late[id] = r; }), (r) => seen.push(plain(r)));
      ctx.collectRenamePreviews([4], () => Promise.resolve([{ n: 4 }]), (r) => seen.push(plain(r)));
      await settle();
      late[1]([{ n: 1 }]); late[2]([{ n: 2 }]);
      await settle();
      assert.deepEqual(seen, [[{ id: 4, proposals: [{ n: 4 }], failed: false }]]);
    });

    it('finishes when a preview fails, even the last one, and keeps the order', async () => {
      const seen = [];
      load().collectRenamePreviews([3, 1, 2], (id) => (id === 2 ? Promise.reject(new Error('x')) : Promise.resolve(id === 1 ? [] : [{ n: id }])), (r) => seen.push(plain(r)));
      await settle();
      assert.deepEqual(seen, [[
        { id: 3, proposals: [{ n: 3 }], failed: false },
        { id: 1, proposals: [], failed: false },
        { id: 2, proposals: [], failed: true },
      ]]);
    });
  });
}
