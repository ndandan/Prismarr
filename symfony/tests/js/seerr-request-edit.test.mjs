// Review 2026-12-22, M2: the edit form of a request preselected the first
// profile and folder when the request had none of its own, and saving any other
// change (the requester, a season) moved the title to that profile and folder.
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { runSlice } from './support/template-script.mjs';

const ctx = runSlice('jellyseerr/index.html.twig', '// ── Request edit: server, profile, folder', 'requestTarget');
const plain = (v) => JSON.parse(JSON.stringify(v));
const svc = {
  server: { id: 0, activeProfileId: 6, activeDirectory: '/films' },
  profiles: [{ id: 1, name: 'Any' }, { id: 6, name: 'HD' }],
  rootFolders: [{ path: '/archive' }, { path: '/films' }],
};

describe('requestDefaults', () => {
  it('preselects the server defaults when the request has no choice of its own', () => {
    assert.deepEqual(plain(ctx.requestDefaults({ profileId: null, rootFolder: null }, svc)), { profile: 6, folder: '/films' });
  });
  it("preselects the request's own choice", () => {
    assert.deepEqual(plain(ctx.requestDefaults({ profileId: 1, rootFolder: '/archive' }, svc)), { profile: 1, folder: '/archive' });
  });
});

describe('requestTarget', () => {
  const target = (req, profile, folder, s = svc) => plain(ctx.requestTarget(req, s, profile, folder));

  it('sends nothing for a request without a choice when nothing was picked', () => {
    assert.deepEqual(target({ profileId: null, rootFolder: null, serverId: null }, '6', '/films'), {});
  });
  it('sends the picked profile with the server it belongs to, even server 0', () => {
    assert.deepEqual(target({ profileId: null, rootFolder: null, serverId: null }, '1', '/films'), { serverId: 0, profileId: 1 });
  });
  it("keeps the request's own values, including server 0", () => {
    assert.deepEqual(target({ profileId: 6, rootFolder: '/films', serverId: 0 }, '6', '/archive'), { serverId: 0, profileId: 6, rootFolder: '/archive' });
  });
  it('keeps the stored values when the server could not be read', () => {
    assert.deepEqual(target({ profileId: 6, rootFolder: '/films', serverId: 2 }, '', '', {}), { serverId: 2, profileId: 6, rootFolder: '/films' });
  });
});

describe('serviceQuery', () => {
  it('asks for server 0 when the request is on it', () => {
    assert.equal(ctx.serviceQuery({ serverId: 0 }), '?serverId=0');
  });
  it('asks for the default 4K server of a 4K request', () => {
    assert.equal(ctx.serviceQuery({ serverId: null, is4k: true }), '?is4k=1');
  });
});
