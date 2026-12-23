// Review 2026-12-22, M5: a condition whose value holds a double quote was cut
// at the quote when the form was rendered, and saved that way.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const esc = (s) => (s === null || s === undefined ? '' : String(s)
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'));

for (const app of ['radarr', 'sonarr']) {
  const render = (field, value) => runSlice(`${app}/custom_formats.html.twig`, '// Render a field from a spec schema', 'renderSpecField', { esc })
    .renderSpecField(field, 0, value);

  describe(`${app}: renderSpecField`, () => {
    it('keeps a regex with double quotes whole', () => {
      const html = render({ name: 'value', type: 'textbox', label: 'Regex' }, '\\b(DV|"Dolby Vision")\\b');
      assert.ok(html.includes('value="\\b(DV|&quot;Dolby Vision&quot;)\\b"'), html);
    });

    it('offers the stored value of a dropdown even when it is not an option', () => {
      const html = render({ name: 'value', type: 'select', selectOptions: [{ value: 1, name: 'one' }] }, 9);
      assert.match(html, /<option value="9" selected>/);
    });

    it('escapes option names and labels', () => {
      const html = render({ name: 'value', type: 'select', label: '<b>L</b>', selectOptions: [{ value: 1, name: '<i>x</i>' }] }, 1);
      assert.doesNotMatch(html, /<b>|<i>/);
    });
  });

  describe(`${app}: conditions are never lost`, () => {
    const setup = (loads) => {
      const save = { disabled: true };
      const cards = [];
      const ctx = runSlice(`${app}/custom_formats.html.twig`, "// Put the item's conditions in the form", 'showSpecs', {
        specsShown: false,
        editingItem: { specifications: [{ name: 'a' }, { name: 'b' }] },
        loadSchema: async () => loads.shift(),
        createSpecCard: (_, spec) => cards.push(spec.name),
        document: { getElementById: () => save },
      });
      return { ctx, save, cards };
    };

    it('keeps Save off when the schema did not load, and shows the conditions on the next try', async () => {
      const { ctx, save, cards } = setup([[], [{ implementation: 'X' }]]);
      await ctx.showSpecs();
      assert.equal(save.disabled, true);
      await ctx.showSpecs(); // "Add condition"
      assert.deepEqual(cards, ['a', 'b']);
      assert.equal(save.disabled, false);
    });

    it('shows them once when two loads overlap', async () => {
      const { ctx, cards } = setup([[{ implementation: 'X' }], [{ implementation: 'X' }]]);
      await Promise.all([ctx.showSpecs(), ctx.showSpecs()]);
      assert.deepEqual(cards, ['a', 'b']);
    });

    it('keeps an unknown condition type and hidden fields as stored', () => {
      const card = (value, spec) => ({
        _spec: spec,
        querySelector: (s) => ({ '.spec-impl-select': { value }, '.spec-name-input': { value: spec.name }, '.spec-negate-check': { checked: true }, '.spec-required-check': { checked: false } })[s] || null,
      });
      const cards = [
        card('stored', { name: 'new', implementation: 'NewSpec', fields: [{ name: 'v', value: 3 }] }),
        card('0', { name: 'known', implementation: 'X', fields: [{ name: 'hidden', value: 7 }] }),
      ];
      const ctx = runSlice(`${app}/custom_formats.html.twig`, '// Collect all specs from DOM', 'collectSpecs', { document: { querySelectorAll: () => cards } });
      const out = JSON.parse(JSON.stringify(ctx.collectSpecs([{ implementation: 'X', fields: [{ name: 'hidden', value: 1 }] }])));
      assert.deepEqual(out[0], { name: 'new', implementation: 'NewSpec', fields: [{ name: 'v', value: 3 }], negate: true, required: false });
      assert.deepEqual(out[1].fields, [{ name: 'hidden', value: 7 }]);
    });
  });
}
