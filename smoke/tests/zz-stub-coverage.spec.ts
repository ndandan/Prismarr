import { test, expect } from '@playwright/test';

// Runs after every other test (project `coverage` depends on `services`).
// Any request the stub had no fixture for means a page rendered an error or
// empty state the other tests may not have noticed: add the fixture.
test('the stub had a fixture for every backend call', async ({ request }) => {
  const res = await request.get('http://stub:8080/__smoke/unmatched');
  const missing: { method: string; path: string; error?: string }[] = await res.json();
  expect(
    missing,
    `no fixture for:\n${missing.map((m) => `  ${m.method} ${m.path}${m.error ? ` (${m.error})` : ''}`).join('\n')}\nadd smoke/fixtures/<path>.<METHOD>.json (see smoke/README.md)`,
  ).toEqual([]);
});
