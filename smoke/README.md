# Playwright smoke suite (fork-only)

Drives a real Prismarr container in Chromium, the way the live check on Unraid
does, and fails on what only a browser shows: CSP violations, console errors,
uncaught page errors, 5xx responses, handlers or timers that stack up across
Turbo visits, and backend calls nobody stubbed.

```
make smoke                      # or: bash smoke/run.sh
bash smoke/run.sh --project=chromium tests/unifi.spec.ts   # args go to `playwright test`
SMOKE_KEEP=1 make smoke         # leave the stack up afterwards
make test-smoke-stub            # unit tests for the stub server
```

Only Docker is needed. `run.sh` always starts from an empty database.

## What it can't catch

Every service here is played by a stand-in whose replies were written from what
Prismarr's code expects. So a green run says the pages work in a browser, not
that Prismarr is right about the real service. Example: NZBGet answers "OK" to
a retry it refused, and no fixture would have shown that. Keep a quick check
against the real services for buttons that change something (Retry, Add torrent,
a Bazarr download), and read the service's own source or API docs when writing
a fixture.

## How it fits together

`docker-compose.smoke.yml` (project `prismarr-smoke`, separate from the dev
`prismarr` container):

- `prismarr`: the image built from this checkout, fresh volume.
- `stub` (`stub/server.mjs`): answers for Radarr, Sonarr, UniFi, TMDb, Seerr,
  qBittorrent, Deluge, Transmission, SABnzbd and Bazarr from `fixtures/`, one
  folder each, including the login or session handshake of the torrent clients.
- `certs`: writes a certificate for `api.themoviedb.org`, valid for this run
  only. TMDb's address is hard-coded in `TmdbClient`, so the stub answers under
  that name over TLS and `php-smoke.ini` makes the app container trust it.
- `runner`: the official Playwright image, pinned to the same version as
  `@playwright/test` in `package.json`. Bump both together.
- `deps`: the same image, run first to `npm ci` into a volume the runner
  shares. It is the only container with internet access.

`prismarr`, `stub` and `runner` share an internal network with no internet: a
run never depends on GitHub, TMDb or any other outside service, and the
browser's outside requests (web font, avatars, posters) can only be answered
by the guard's stand-ins.

The tests run in two stages:

1. `tests/*.spec.ts` (project `chromium`): `seed.sh` wrote the admin user, the
   two instances (`radarr-1`, `sonarr-1`) and the UniFi settings straight into
   the database. Nothing else is set up, so these also cover an install without
   the other services (that is how the 503 without a TMDb key was found).
2. `tests/services/*.spec.ts` (project `services`): `services.setup.ts` first
   saves the other services through the Settings page.

Running one project runs the ones before it too.

The service is called `prismarr`, not `app`: `.app` is an HSTS-preloaded TLD,
so Chromium forces a host named `app` onto https.

## Checking what a service received

The stub keeps every call that writes (and every call to a one-URL API). Clear
the list, click, then read it:

```ts
await clearWrites(request);                                     // smoke/lib/writes.ts
await page.locator('#modal-dc-save').click();
const sent = await writesTo(request, '/radarr/api/v3/downloadclient/3');
```

## Adding a fixture

A request `<METHOD> /<service>/<path>` is answered from
`fixtures/<service>/<path>.<METHOD>.json` (query string and a trailing slash
ignored). Use `.txt` or `.png` instead of `.json` for a plain-text or image
answer. When the app calls something with no fixture, the stub answers 404
and the last test of the run fails, listing the path: add the file. A fixture
that is not valid JSON is listed the same way.

Some services take every call on one URL. There the RPC method or mode is the
last part of the path, and Deluge and Transmission fixtures hold only the
result, without the envelope:

| Call | Fixture |
|---|---|
| Deluge `core.get_torrents_status` | `deluge/json/core.get_torrents_status.POST.json` |
| Transmission `torrent-get` | `transmission/rpc/torrent-get.POST.json` |
| SABnzbd `mode=queue` | `sabnzbd/api/queue.GET.json` |

String values that are exactly one token are rewritten on every request, so
dates never go stale:

| Token | Becomes |
|---|---|
| `{{date:+1d}}`, `{{date:-90m}}`, `{{date:+3h}}` | ISO UTC `2026-12-11T12:00:00Z` |
| `{{day:-2}}` | `2026-12-08` |
| `{{ms:-1h}}` | epoch milliseconds, as a number |
| `{{s:-1h}}` | epoch seconds, as a number |

Fixture data is invented: no real titles, names, MACs or IPs. Keep calendar
offsets between 1 and 3 days so a run near midnight or a week boundary stays
in range.

## Reading a failure

The run prints each failure. The HTML report and traces land in
`playwright-report/` and `test-results/`
(`npx playwright show-trace test-results/<test>/trace.zip`). CI uploads both
when the job fails.
