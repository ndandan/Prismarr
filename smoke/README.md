# Playwright smoke suite (fork-only)

Drives a real Prismarr container in Chromium, the way the live check on Unraid
does, and fails on what only a browser shows: CSP violations, console errors,
uncaught page errors, 5xx responses, handlers or timers that stack up across
Turbo visits, and backend calls nobody stubbed.

```
make smoke                      # or: bash smoke/run.sh
bash smoke/run.sh tests/unifi.spec.ts   # args go to `playwright test`
SMOKE_KEEP=1 make smoke         # leave the stack up afterwards
make test-smoke-stub            # unit tests for the stub server
```

Only Docker is needed. `run.sh` always starts from an empty database.

## How it fits together

`docker-compose.smoke.yml` (project `prismarr-smoke`, separate from the dev
`prismarr` container):

- `prismarr`: the image built from this checkout, fresh volume.
- `stub` (`stub/server.mjs`): answers for Radarr (`/radarr`), Sonarr
  (`/sonarr`) and UniFi (`/unifi`) from `fixtures/`.
- `runner`: the official Playwright image, pinned to the same version as
  `@playwright/test` in `package.json`. Bump both together.
- `deps`: the same image, run first to `npm ci` into a volume the runner
  shares. It is the only container with internet access.

`prismarr`, `stub` and `runner` share an internal network with no internet: a
run never depends on GitHub, TMDb or any other outside service, and the
browser's outside requests (web font, avatars, posters) can only be answered
by the guard's stand-ins. TMDb is not stubbed (its
address is hard-coded in `TmdbClient`), so Discover, search and trending are
not covered.

`seed.sh` writes the admin user, the two instances (`radarr-1`, `sonarr-1`)
and the UniFi settings straight into the database, then clears the caches.

The service is called `prismarr`, not `app`: `.app` is an HSTS-preloaded TLD,
so Chromium forces a host named `app` onto https.

## Adding a fixture

A request `<METHOD> /<service>/<path>` is answered from
`fixtures/<service>/<path>.<METHOD>.json` (query string and a trailing slash
ignored). When the app calls something with no fixture, the stub answers 404
and the last test of the run fails, listing the path: add the file.

String values that are exactly one token are rewritten on every request, so
dates never go stale:

| Token | Becomes |
|---|---|
| `{{date:+1d}}`, `{{date:-90m}}`, `{{date:+3h}}` | ISO UTC `2026-12-11T12:00:00Z` |
| `{{day:-2}}` | `2026-12-08` |
| `{{ms:-1h}}` | epoch milliseconds, as a number |

Fixture data is invented: no real titles, names, MACs or IPs. Keep calendar
offsets between 1 and 3 days so a run near midnight or a week boundary stays
in range.

## Reading a failure

The run prints each failure. The HTML report and traces land in
`playwright-report/` and `test-results/`
(`npx playwright show-trace test-results/<test>/trace.zip`). CI uploads both
when the job fails.
