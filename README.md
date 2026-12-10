<p align="center">
  <img src="symfony/public/img/prismarr/prismarr-logo-horizontal.png" alt="Prismarr" width="420">
</p>

<p align="center">
  <strong>One dashboard for your self-hosted media stack.</strong>
</p>

<p align="center">
  This is <a href="https://github.com/ndandan/Prismarr"><strong>ndandan's fork</strong></a> of
  <a href="https://github.com/Shoshuo/Prismarr"><strong>Shoshuo/Prismarr</strong></a> —
  it tracks upstream closely and adds extra integrations and dashboard features on top.
</p>

<p align="center">
  <a href="https://github.com/ndandan/Prismarr/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/ndandan/Prismarr/ci.yml?branch=main&label=CI" alt="CI"></a>
  <a href="https://github.com/ndandan/Prismarr/pkgs/container/prismarr"><img src="https://img.shields.io/badge/GHCR-ndandan%2Fprismarr-2496ED?logo=docker&logoColor=white" alt="GHCR image"></a>
  <a href="https://github.com/ndandan/Prismarr/commits/main"><img src="https://img.shields.io/github/last-commit/ndandan/Prismarr?color=6366f1" alt="Last commit"></a>
  <a href="https://github.com/Shoshuo/Prismarr"><img src="https://img.shields.io/badge/upstream-Shoshuo%2FPrismarr-f59e0b?logo=github" alt="Upstream"></a>
</p>

<p align="center">
  <a href="https://github.com/ndandan/Prismarr/blob/main/LICENSE"><img src="https://img.shields.io/badge/license-AGPL--3.0-blue" alt="AGPL-3.0"></a>
  <img src="https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white" alt="PHP 8.4">
  <img src="https://img.shields.io/badge/Symfony-8-000000?logo=symfony&logoColor=white" alt="Symfony 8">
  <img src="https://img.shields.io/badge/FrankenPHP-1.13-orange" alt="FrankenPHP 1.13">
  <img src="https://img.shields.io/badge/SQLite-zero--config-003B57?logo=sqlite&logoColor=white" alt="SQLite">
</p>

<p align="center">
  <a href="#about-this-fork">About this fork</a> ·
  <a href="#features">Features</a> ·
  <a href="#quick-start">Quick start</a> ·
  <a href="#configuration">Configuration</a> ·
  <a href="#upgrade">Upgrade</a> ·
  <a href="#contributing">Contributing</a> ·
  <a href="#license">License</a>
</p>

---

<p align="center">
  <img src="docs/screenshots/showcase.gif" alt="Prismarr showcase" width="100%">
</p>

<details>
<summary><strong>Static screenshots</strong> (click to expand)</summary>
<br>

<p align="center">
  <img src="docs/screenshots/dashboard.png" width="49%" alt="Dashboard">
  <img src="docs/screenshots/discover.png" width="49%" alt="Search">
</p>
<p align="center">
  <img src="docs/screenshots/calendar.png" width="49%" alt="Calendar">
  <img src="docs/screenshots/radarr.png" width="49%" alt="Movies (Radarr)">
</p>
<p align="center">
  <img src="docs/screenshots/sonarr.png" width="49%" alt="Series (Sonarr)">
  <img src="docs/screenshots/requests.png" width="49%" alt="Requests (Seerr)">
</p>
<p align="center">
  <img src="docs/screenshots/deluge.png" width="49%" alt="Downloads (Deluge)">
  <img src="docs/screenshots/sabnzbd.png" width="49%" alt="Downloads (SABnzbd)">
</p>
<p align="center">
  <img src="docs/screenshots/plex-activity.png" width="49%" alt="Plex activity (Tautulli)">
  <img src="docs/screenshots/prowlarr.png" width="49%" alt="Indexers (Prowlarr)">
</p>
<p align="center">
  <img src="docs/screenshots/settings.png" width="49%" alt="Settings (custom theme)">
</p>

</details>

---

## About

**Prismarr** brings Radarr, Sonarr, Prowlarr, Seerr, your download
clients and TMDb together in a single modern Symfony interface. No more
juggling tabs to manage your library.

It's not a replacement for Radarr or Sonarr - those run side by side and
keep doing what they do best. Prismarr is the unified control surface:
one search bar that hits the local library and TMDb, one calendar that
merges movie releases and episode airs, one dashboard that surfaces what
matters today (a recent download, a pending request, a trending pick),
and one settings page where every API key lives - never on disk in plain
text and never in environment variables.

The whole thing ships as a single Docker container with SQLite inside.
First boot asks for a language and an admin account, then drops you on the
Services settings to plug your services in. No external database, no Redis,
no per-service `.env` files. Pull the image, mount one volume, you're up.

Prismarr is created and maintained by [Shoshuo](https://github.com/Shoshuo).
This repository is a personal fork of it — see below for what's different.

---

## About this fork

This fork stays close to upstream (it merges upstream regularly and keeps
its code mergeable back), and everything general-purpose gets offered back
as an upstream PR. What lives here:

**Contributed back and merged upstream** — these started here and are now
part of the original project:

- Library-page performance rework (short-TTL library cache + batched `curl_multi` *arr calls) — [#56](https://github.com/Shoshuo/Prismarr/pull/56)
- CI/workflow modernisation with fork-friendly guards — [#59](https://github.com/Shoshuo/Prismarr/pull/59)
- Plex activity via Tautulli (dashboard widget + full Plex Activity page) and latency-aware health chips — [#60](https://github.com/Shoshuo/Prismarr/pull/60)
- In-place quick-look modal on the dashboard — [#61](https://github.com/Shoshuo/Prismarr/pull/61)
- Plex Activity statistics, graphs and per-user filter — [#62](https://github.com/Shoshuo/Prismarr/pull/62)
- Dashboard theming: 17 glance-style HSL presets with an admin Theme picker — [#66](https://github.com/Shoshuo/Prismarr/pull/66)
- Dashboard layout customization: reorder + hide/show sections — [#68](https://github.com/Shoshuo/Prismarr/pull/68)
- One unified rich detail modal everywhere (top-bar search, dashboard, Explorer, Plex activity) — [#69](https://github.com/Shoshuo/Prismarr/pull/69)
- Search fix: keep the global search icon from overlapping text in compact density — [#70](https://github.com/Shoshuo/Prismarr/pull/70)
- Performance slice: cross-request service-health caching, browser cache headers on static assets, prod cache pre-warmed at image build — [#74](https://github.com/Shoshuo/Prismarr/pull/74)
- Plex items open the app-global quick-look modal — [#75](https://github.com/Shoshuo/Prismarr/pull/75)
- Deluge tab: full torrent management via deluge-web JSON-RPC — [#76](https://github.com/Shoshuo/Prismarr/pull/76)

Upstream took that second wave (#66–#76) by rebasing the branches straight into
`main`, so those pull requests show as *closed* rather than *merged* — the code
is upstream either way, with the original commit authorship intact. A third
download client (Transmission) landed upstream from a parallel community
contribution around the same time, so this fork now runs upstream's Transmission
page rather than the one it built.

**Merged upstream in Beta 1.3.0 (2026-10-12)** — the third, fourth and fifth
contribution waves, 21 pull requests in all:

- Fixes: library pages no longer report a big instance unreachable (#41) — [#90](https://github.com/Shoshuo/Prismarr/pull/90); TMDb region priority from the locale — [#96](https://github.com/Shoshuo/Prismarr/pull/96); SABnzbd actions fail closed — [#97](https://github.com/Shoshuo/Prismarr/pull/97); Transmission detail speeds — [#98](https://github.com/Shoshuo/Prismarr/pull/98); the Display date/time preference everywhere — [#102](https://github.com/Shoshuo/Prismarr/pull/102); greeting follows the display timezone — [#113](https://github.com/Shoshuo/Prismarr/pull/113); series queue/header escaping — [#121](https://github.com/Shoshuo/Prismarr/pull/121)
- Features: per-instance library filter memory — [#92](https://github.com/Shoshuo/Prismarr/pull/92); mobile filter drawer + packed settings cards — [#93](https://github.com/Shoshuo/Prismarr/pull/93); setup wizard on stock Tabler — [#94](https://github.com/Shoshuo/Prismarr/pull/94); tracker links in interactive search — [#99](https://github.com/Shoshuo/Prismarr/pull/99); SABnzbd/NZBGet history inline — [#100](https://github.com/Shoshuo/Prismarr/pull/100); Prowlarr grab to the download client — [#101](https://github.com/Shoshuo/Prismarr/pull/101); episode quality + custom-format score — [#104](https://github.com/Shoshuo/Prismarr/pull/104); default quality profile per instance — [#105](https://github.com/Shoshuo/Prismarr/pull/105); Bazarr subtitles — [#109](https://github.com/Shoshuo/Prismarr/pull/109); Plex episode codes — [#111](https://github.com/Shoshuo/Prismarr/pull/111)
- Performance: OPcache preloading — [#91](https://github.com/Shoshuo/Prismarr/pull/91); opt-in FrankenPHP worker mode (`PRISMARR_WORKER`) — [#95](https://github.com/Shoshuo/Prismarr/pull/95); stale-while-revalidate library cache — [#107](https://github.com/Shoshuo/Prismarr/pull/107); Ctrl+K search index normalized once — [#108](https://github.com/Shoshuo/Prismarr/pull/108)

The fork has since synced onto 1.3.0 and follows upstream's redesigns
(Search page, two-step setup, Services settings list) — see
[docs/FORK-CHANGES.md](docs/FORK-CHANGES.md#upstream-beta-130-sync-2026-10-12).

**Fork-only** — only available here:

- **Wokeometer scores (optional, paid API):** a score, one-line summary and
  link for titles in the Wokeometer catalog, shown in the detail views from a
  locally synced copy of the catalog — browsing never calls the API. See
  [docs/wokeometer.md](docs/wokeometer.md).
- **Stricter security defaults:** an enforcing nonce-based CSP (no
  `'unsafe-inline'` scripts), a cross-site request guard on state-changing
  actions, and template-escaping guard tests over the TMDb/*arr strings the
  pages render.
- **Unraid server widget:** an admin-only dashboard section for the Unraid 7
  GraphQL API — array and disk health, parity status with live check progress
  and ETA, CPU/RAM/uptime, per-container Docker status chips with an
  update-waiting marker, live network throughput, and UPS state.
- **Houndarr widget:** a read-only dashboard stat tile for
  [Houndarr](https://github.com/av1155/houndarr) backlog searching — tracked /
  eligible / cooldown / unreleased counts and 7-day searches, plus a health chip.
- **UniFi Network widget:** an admin-only dashboard section for the UniFi OS
  Network API — live WAN up/download bandwidth, client counts
  (wired/wireless/guest), a 24-hour usage graph, and per-device infrastructure
  status (gateway/switches/APs) with gateway CPU/RAM.
- **UniFi Network tab (`/unifi`):** a full admin-only network-operations page
  over the classic UniFi Network API — WAN/gateway/client tiles, 7-day traffic
  and 30-day speedtest trends as server-rendered SVG (no charting library on the
  wire), device inventory, RF environment (per-AP radios plus a neighbouring-AP
  scan), VLAN inventory, wireless clients, live talkers, top clients and
  DHCP-reservation mismatches. Three readers own their own endpoint group and
  cadence (live 10 s / infrastructure 60 s / history 300 s) and a coalescing
  poller batches every due region into one request per tick, so each endpoint is
  hit once per cycle however many panels use it. Read-only, and every panel
  degrades to an empty state instead of letting a sick console break the page.
  Reuses the widget's UniFi settings — no extra configuration.

The full details live in [docs/FORK-CHANGES.md](docs/FORK-CHANGES.md) and the
[CHANGELOG](CHANGELOG.md). The fork is run daily on a real homelab (Unraid),
and every change lands through the same quality gate as upstream: PHP lint,
Twig lint and the full PHPUnit suite must be green in CI before an image is
published.

---

## Features

Everything upstream Prismarr does, plus the fork additions (marked **fork**):

- **Movies & Series:** Radarr and Sonarr libraries with five view modes, **multiple instances side by side** (1080p / 4K / Anime, each first-class in the UI), global `Ctrl+K` search and a quick-add modal with a per-instance target picker.
- **Unified calendar:** movie and episode releases merged across instances, deduped by `tmdbId` / `tvdbId`, with month / week / day views and iCal export.
- **Dashboard:** hero spotlight, upcoming releases, pending Seerr requests, live service health, watchlist, trending and latest additions. Paints instantly, each widget hydrates on its own.
- **Dashboard customization:** an admin can reorder and hide/show every dashboard section, and pick one of 17 theme presets (or leave it on Classic).
- **Quick-look everywhere:** clicking any media tile — dashboard, top-bar search result, Explorer, Plex activity — opens one rich in-place detail modal (poster, synopsis, ratings, release/air dates, watchlist, Add/Manage deep-links) instead of navigating away.
- **Downloads:** full qBittorrent dashboard (server-side pagination, sorting, filters, drag-and-drop upload), a full Deluge tab (live table, labels, seeding columns, detail panel, add/limits — via deluge-web JSON-RPC), a full Transmission tab (same list/table/compact views, bulk actions, detail modal and add-by-URL/file, with a read-only filter over Transmission's own labels — via the Transmission RPC API), plus dedicated SABnzbd and NZBGet pages. Optional Gluetun integration.
- **Search:** one box for movies, series and people, typo-tolerant with a Google-style "did you mean", inline filters (type, genre, rating, sort, hide what you have), a large best-match card and each result's library status. With the box empty: trending movie and series banners, recommendations from your library, trending rows, plus the watchlist and an explorer.
- **Plex activity (Tautulli):** optional read-only page (now playing, watch stats, graphs with a per-user filter, history) plus a "Current Plex activity" dashboard widget. The API key stays server-side and responses are sanitised.
- **Subtitles (Bazarr):** optional admin-only page with Wanted / Movies / Series / History views, plus a per-title subtitle badge on the Films and Series pages, in the quick-look modal and in `Ctrl+K` results — click a badge to search and download a subtitle without leaving Prismarr. The subtitle modal can also Sync, Translate or Extract an existing subtitle (Bazarr 1.6+), and the Bazarr menu shows running jobs and Bazarr's own health issues. Refreshes happen off the request path, so the badges cost nothing to render.
- **Tracearr:** optional read-only page for Plex / Jellyfin / Emby activity (now playing, overview stats, graphs, history, users, open rule violations) via Tracearr's public API. The API key stays server-side and responses are sanitised.
- **Emby activity:** optional "Current Emby activity" dashboard widget read straight from Emby Server's Sessions API (no Tautulli-style add-on needed). Same read-only, server-side-key, sanitised-payload rules as the Plex widget.
- **Theming:** a full instance theme chosen in `/admin/settings → Display` from a catalogue of 17 glance-style presets (HSL colour model resolved to CSS variables server-side, light and dark). Picking a preset fixes the palette for everyone; the default **Classic** mode instead keeps the per-browser light/dark toggle in the topbar, so an install that never picks a theme looks exactly as it did before theming existed.
- **Unraid server monitoring (fork):** optional admin-only dashboard section — array/parity health with live check progress, disks, CPU/RAM, Docker containers (with an update-waiting marker), network throughput and UPS, via the Unraid 7 GraphQL API.
- **Houndarr (fork):** optional dashboard stat tile with backlog-search totals and a health chip.
- **UniFi network monitoring (fork):** optional admin-only dashboard section — live WAN up/download, client counts (wired/wireless/guest), a 24-hour usage graph and gateway/switch/AP status, via the UniFi OS Network API. Plus a full **UniFi Network tab** (`/unifi`, admin-only): 7-day traffic and 30-day speedtest trends, device inventory, RF environment (AP radios and neighbouring APs), VLANs, wireless clients, live talkers, top clients and DHCP-reservation mismatches — read-only, and every panel falls back to an empty state rather than breaking the page.
- **Wokeometer scores (fork, optional):** a Wokeometer score out of 10, a one-line summary and a link to the full analysis for any title in the Wokeometer catalog (library items, Search, dashboard), in the quick-look, Films/Series and Search modals. The catalog is synced into a local database by the background worker, so **opening a title never calls the Wokeometer API** and nothing about your library is sent to it. **This is not free:** the Wokeometer API is prepaid at **$0.05 per request**. The initial full sync (started only when you press **Sync now**) took **279 requests, about $14**, on a real install (13,916 titles), and the automatic monthly incremental sync then costs roughly 2-60 requests ($0.10-$3) depending on how much the catalog changed. Browsing costs nothing. See [docs/wokeometer.md](docs/wokeometer.md).
- **Preferences:** theme, UI density, timezone, date format, English / French / Italian UI and TMDb metadata language, settings export / import (credentials always stripped).
- **Security:** Symfony auth with login rate-limiter, non-root container, a strict nonce-based CSP (`script-src` with no `'unsafe-inline'`, enforced), SSRF protection on user-provided URLs, CSRF on every mutation.

---

## Quick start

### Requirements

- Docker and Docker Compose
- At least one of: qBittorrent, Deluge, Transmission, Radarr, Sonarr, Prowlarr, Seerr
- Optional: Gluetun if qBittorrent runs behind a VPN
- Optional: a Deluge instance (deluge-web URL + password) for the Deluge tab
- Optional: a Transmission instance (RPC URL; user/password only if the daemon requires them) for the Transmission tab
- Optional: a TMDb API key (free) to enable the Search page
- Optional: Tautulli, Tracearr or Emby for playback activity, Bazarr for subtitles
- Optional: an Unraid 7 server (GraphQL API key) for the server monitoring widget
- Optional: a Houndarr instance (URL + API key) for the backlog-search widget
- Optional: a Wokeometer API key ([wokeometer.app/account/developer](https://wokeometer.app/account/developer), prepaid credits at $0.05/request — the initial sync took 279 requests (about $14) on a real install, then roughly 2-60 requests a month; see [docs/wokeometer.md](docs/wokeometer.md)) for the score in the detail views

### Which image?

| Image | What you get |
|---|---|
| `ghcr.io/ndandan/prismarr:latest` | **This fork** — upstream Prismarr plus everything listed above |
| `shoshuo/prismarr:latest` | The original upstream project (Docker Hub) |

The instructions below use the fork image. Both use the same volume layout,
so switching between them is just changing the `image:` line (back up first —
the fork may carry schema migrations upstream doesn't have yet).

### Install

**Step 1.** Create a file named `docker-compose.yml`:

```yaml
services:
  prismarr:
    image: ghcr.io/ndandan/prismarr:latest
    container_name: prismarr
    restart: unless-stopped
    stop_grace_period: 30s
    ports:
      - "7070:7070"
    volumes:
      - prismarr_data:/var/www/html/var/data

volumes:
  prismarr_data:
```

#### Bind-mount variant (Servarr-style layout)

If you prefer host folders next to your other Servarr containers (Radarr, Sonarr, etc.) for easy browsing, replace the named volume with a bind-mount. The container target must stay at `/var/www/html/var/data`:

```yaml
    volumes:
      - ./prismarr-config:/var/www/html/var/data
```

Drop the top-level `volumes:` block, and create the host folder before first start: `mkdir -p ./prismarr-config`.

> [!warning]
> If you write your own compose, the container target for the data volume must be `/var/www/html/var/data`. Prismarr does not use the Servarr `/config` or `/app/config` convention. A bind-mount on the wrong path silently creates an anonymous volume that resets on every redeploy, with no error in the logs.

> [!warning]
> **Unraid:** map the data volume to a dedicated subfolder on your **cache pool** (`/mnt/cache/appdata/prismarr`), not to `/mnt/user/...`. The `/mnt/user` share goes through FUSE (shfs), where session and database I/O can saturate the share. Prismarr releases the session lock early on read-only requests, which removes the worst of it, but a dedicated cache-pool subfolder (never the `appdata` root, so the startup `chown` stays scoped) remains the right mapping.

---

**Step 2.** Start the container:

```bash
docker compose up -d
```

**Step 3.** Open `http://localhost:7070` in your browser. The setup wizard
asks for the interface language and creates the admin account, then opens
`/admin/settings` on the Services section, where you add TMDb, Radarr,
Sonarr, Prowlarr, Seerr, your download clients and the optional services.
Each card has a Test button.

Unraid, UniFi and Houndarr (fork) are added from the same Services list.

Wokeometer is configured from the same page (**Settings → Services → Metadata
enrichment**), but it has no Test-connection button — a test would spend paid
API credits. Saving the key does not start a billed sync: press **Sync now** to
run the initial catalog sync; see [docs/wokeometer.md](docs/wokeometer.md).

`APP_SECRET` and `MERCURE_JWT_SECRET` are auto-generated on first boot and
persisted in the `prismarr_data` volume. No `.env` editing required.

### Default port

Prismarr listens on `7070`. To use a different port, change the left side of
the mapping in `docker-compose.yml`:

```yaml
ports:
  - "8080:7070"  # access on http://localhost:8080
```

---

## Configuration

Everything is configured from the UI:

- **First boot**: the setup wizard at `/setup` (language + admin account)
- **Later**: the Settings page at `/admin/settings` (admin only)

External service credentials (TMDb / Radarr / Sonarr / Prowlarr / Seerr /
Tautulli / Unraid / Houndarr API keys, qBittorrent, Deluge and Transmission
passwords, service URLs),
display preferences and language are stored in the SQLite database
(`setting` table). They never appear in environment variables or in any
committable file.

Two framework-level secrets - `APP_SECRET` and `MERCURE_JWT_SECRET` - are
auto-generated on first boot and persisted inside the volume at
`var/data/.env.local`. They never leave the volume; you don't have to set,
rotate or back them up manually.

### Environment variables (optional)

| Variable | Default | Purpose |
|---|---|---|
| `APP_ENV` | `prod` | Switch to `dev` for local development only |
| `PRISMARR_PORT` | `7070` | Internal listening port |
| `TRUSTED_PROXIES` | `127.0.0.1,REMOTE_ADDR` | Peers whose `X-Forwarded-*` headers are believed. `REMOTE_ADDR` means "whichever peer connects directly", re-resolved on every request (also in worker mode), so a proxy / cloudflared on the Docker network works out of the box. It also means a client that can reach the port **directly** may forward a fake IP or scheme for itself (login throttling keys on that IP) — when the port is reachable from untrusted networks, pin the value to your proxy's address or CIDR (e.g. `172.18.0.0/16`) or `PRIVATE_SUBNETS` |
| `PRISMARR_TRUSTED_ORIGINS` | _(unset)_ | Extra browser origins allowed to submit forms, comma-separated (e.g. `prismarr.lan` or `https://dash.example.com`). Only needed if your reverse proxy **rewrites the Host header** and logins / saves fail with a "cross-site request blocked" warning in the log — the app otherwise refuses state-changing requests that the browser reports as coming from another site |
| `PRISMARR_FRAME_ANCESTORS` | _(unset)_ | Space-separated origins allowed to embed Prismarr in an iframe (Organizr, Heimdall…). Unset = only Prismarr can frame itself; setting it drops `X-Frame-Options` |
| `PRISMARR_MERCURE_CORS_ORIGINS` | `*` | Browser origins the embedded Mercure hub (live updates) accepts; narrow it to your dashboard's origin behind a reverse proxy |
| `DEFAULT_URI` | `http://localhost:7070` | Base URL used when a link has to be generated outside a request (CLI commands, Messenger workers) |
| `DATABASE_URL` | `sqlite:///%kernel.project_dir%/var/data/prismarr.db` | Doctrine DSN — SQLite inside the data volume by default |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default` | Queue transport for the background refreshes (library, Bazarr, search vocabulary, Wokeometer) |
| `MERCURE_URL` / `MERCURE_PUBLIC_URL` | `http://localhost:7070/.well-known/mercure` | Internal and browser-facing URLs of the embedded Mercure hub; point the public one at your external origin behind a proxy |
| `MERCURE_JWT_SECRET` | _(generated)_ | Hub signing secret — auto-generated on first boot into `.env.local`; 32+ characters if you set it yourself |
| `TZ` | `UTC` | Container time zone (e.g. `Europe/Paris`, `Pacific/Honolulu`). Drives both the OS clock and the PHP date helpers — see upstream issue [#12](https://github.com/Shoshuo/Prismarr/issues/12) |
| `PHP_MEMORY_LIMIT` | `1024M` | PHP memory ceiling per request. Bump (e.g. `2048M`, `-1` for unlimited) if you have a very large Radarr / Sonarr library — see upstream issue [#13](https://github.com/Shoshuo/Prismarr/issues/13) |
| `PHP_MAX_EXECUTION_TIME` | `120` | PHP wall-time ceiling per request, in seconds. Bump alongside `PHP_MEMORY_LIMIT` if the films / series page times out |
| `PRISMARR_WORKER` | _(unset)_ | Enables FrankenPHP/Symfony **worker mode** — the kernel is booted once and kept resident, skipping the per-request bootstrap for faster responses. Set to `1` (or `true`) for the default worker count, or to a number (e.g. `4`) to run that many workers. Off by default / `0` / `false` = classic per-request mode; no image rebuild needed to toggle |
| `PRISMARR_WORKER_NUM` | _(2× CPU)_ | Optional explicit worker-thread count; overrides the count when `PRISMARR_WORKER` is enabled. Leave unset to use FrankenPHP's default (2× the available CPUs) |

### Persistent data

Everything lives in the `prismarr_data` Docker volume:

- `prismarr.db` (SQLite database)
- `.env.local` (auto-generated secrets)
- `sessions/` (login sessions)
- `cache/` (TMDb / cover thumbnails)
- `avatars/` (uploaded user avatars)

A standard backup is `docker run --rm -v prismarr_data:/data -v $(pwd):/backup alpine tar czf /backup/prismarr-data.tgz -C /data .`.

### Reverse proxy

Prismarr handles HSTS and Permissions-Policy headers itself. When sitting
behind a reverse proxy that terminates TLS (Traefik, nginx, Caddy,
Cloudflare Tunnel), set `TRUSTED_PROXIES` to your proxy network so that
Symfony reads the right `X-Forwarded-*` headers.

---

## Upgrade

```bash
docker compose pull
docker compose up -d
```

SQLite migrations run automatically on container start. The `prismarr_data`
volume is preserved.

### Image tags

The fork publishes two tags to GHCR, built by GitHub Actions:

- **`ghcr.io/ndandan/prismarr:latest`** — rebuilt from `main`. This is the
  stable fork build; nothing reaches `main` without green CI (lint + PHPStan +
  full PHPUnit suite) and a live test. Each build reports its own commit
  (`main-<sha>`), and **Settings → Updates** tells you how many commits behind
  fork `main` you are, with the fork changelog as the release notes.
- **`ghcr.io/ndandan/prismarr:beta`** — pre-release builds of in-progress
  feature branches, used to test on a real deployment before merging.

> [!warning]
> **`:beta` can be broken, regress features, or lose data.** Do not run it on
> an instance you care about, and back up the `prismarr_data` volume before
> switching — a pre-release migration may not be reversible.

The fork does not cut versioned releases; for pinned semver tags, use the
upstream image (`shoshuo/prismarr:1.x.x`) — minus the fork-only features.

---

## Tech stack

- **Backend**: PHP 8.4 / Symfony 8 / Doctrine ORM
- **Server**: FrankenPHP (Caddy + PHP embed; optional resident worker mode) supervised by s6-overlay
- **Frontend**: Tabler UI + Alpine.js + Turbo (Hotwire) via Symfony AssetMapper
- **Database**: SQLite (zero-config, automatic Doctrine migrations)
- **Cache + sessions**: filesystem (no Redis required)
- **Queue**: Symfony Messenger (Doctrine transport)
- **Real-time**: Mercure SSE built into Caddy

A single Docker container ships everything. The fork's GHCR image is built
for `linux/amd64` (its target deployment is Unraid); the upstream Docker Hub
image also ships `arm64` if you need ARM.

---

## FAQ

**Why a fork?**
To add integrations the upstream project considers out of scope (Unraid
server monitoring, Houndarr) and to iterate on features before proposing
them upstream. Everything general-purpose is offered back as a PR — five
have been merged so far, and several more are open.

**Will this fork drift away from upstream?**
No — staying mergeable is an explicit goal. Upstream changes are merged in
regularly, upstream-origin code is left untouched even when fork changes
obsolete it, and fork features are built to sit on top rather than rewrite.

**Does Prismarr need internet access?**
Only for TMDb (cover art, metadata, search) and the Servarr
services you point it at. The app itself works fully on a LAN; if
you don't configure TMDb, the Search page is the only feature
that goes dark.

**Can I run it behind a reverse proxy?**
Yes. Set `TRUSTED_PROXIES` to your proxy network (see Configuration).
HSTS and Permissions-Policy headers are emitted by the embedded Caddy.

**Where are my API keys stored? Is it safe?**
In the SQLite database (table `setting`). The database lives in the
`prismarr_data` Docker volume, never in environment variables, never
in any file under version control. The export feature strips every
key matching `api_key`, `password` or `secret` so accidentally
sharing your config is safe.

**How do I back up my install?**
Snapshot the `prismarr_data` Docker volume (one-liner in the
Configuration section). It contains the SQLite DB, the auto-generated
secrets, sessions, cache and avatars - everything needed to restore.

**Can I switch between the fork image and the upstream image?**
Yes, they share the same volume layout — but back up first. The fork can
carry database migrations upstream doesn't have yet, and a downgrade
across a migration may require restoring the backup.

**Can I contribute a translation in another language?**
Yes - duplicate `symfony/translations/messages+intl-icu.en.yaml` to
your locale (e.g. `messages+intl-icu.de.yaml`), translate, and open
a PR. Also add the locale to `LocaleSubscriber::SUPPORTED`,
`framework.enabled_locales` in `symfony/config/packages/translation.yaml`,
and the interface language options in `AdminSettingsController` and
`symfony/templates/admin/settings.html.twig`. Add its language-name keys
to the translation catalogs. The setup wizard uses the supported locale list.

---

## Contributing

- **Improvements to core Prismarr** are best opened against
  [upstream](https://github.com/Shoshuo/Prismarr) so every user benefits —
  that's where this fork sends its own general-purpose work.
- **Issues and PRs about fork-only features** (Unraid widget, Houndarr
  widget, anything in [FORK-CHANGES.md](docs/FORK-CHANGES.md)) are welcome
  here.

The upstream contributor docs apply to this fork too:
[CONTRIBUTING.md](CONTRIBUTING.md), [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md),
[SECURITY.md](SECURITY.md) (no public issues for vulnerabilities).

Before any commit: `make check` (PHP lint + Twig lint + JavaScript behaviour
tests + PHPStan + full PHPUnit suite).

---

## License

[AGPL-3.0](LICENSE) - you may use, modify and redistribute Prismarr freely,
including in self-hosted production. Derivatives must remain open source
under the same license. This fork inherits and keeps the upstream license.

---

## Acknowledgements

- **[Shoshuo](https://github.com/Shoshuo)** — Prismarr's author and
  maintainer. The overwhelming majority of this codebase is their work; the
  original project lives at
  [Shoshuo/Prismarr](https://github.com/Shoshuo/Prismarr), with a
  [Discord](https://discord.gg/wd4hwU3jTF) and a
  [Buy Me a Coffee](https://buymeacoffee.com/shoshuo) page if you'd like to
  support it.
- [Overseerr / Seerr](https://github.com/Fallenbagel/jellyseerr) and the
  [Servarr](https://wiki.servarr.com/) family (Radarr, Sonarr, Prowlarr,
  Bazarr…) for the inspiration.
- [Tabler](https://tabler.io/) for the UI kit.
- [Tautulli](https://tautulli.com/), [Houndarr](https://github.com/av1155/houndarr)
  and the [Unraid API](https://docs.unraid.net/API/) for the services the
  fork integrates.

---

> ## Note on AI usage
>
> The upstream project documents its AI usage in the
> [original README](https://github.com/Shoshuo/Prismarr#note-on-ai-usage);
> that note covers the bulk of this codebase and stands as written.
>
> The fork's additions (Tautulli, quick-look, themes, layout customization,
> Unraid and Houndarr widgets, the performance work) were built with heavy use
> of [Claude Code](https://claude.com/claude-code) (Anthropic), with the fork
> maintainer directing the design, reviewing the changes, and verifying each
> feature live on a real deployment before it ships. Nothing lands without
> green CI: PHP lint, Twig lint and the full PHPUnit suite.
