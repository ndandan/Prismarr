# Fork changes — what differs from upstream Prismarr

The running record of how this fork (`ndandan/Prismarr`) differs from the
upstream project ([Shoshuo/Prismarr](https://github.com/Shoshuo/Prismarr)).
Everything below is merged to `main` and published to
`ghcr.io/ndandan/prismarr:latest`.

*Last updated: 2026-12-10 (covers 2026-06-13 → 2026-12-10; synced to upstream 1.4.0 beta `53922f4`, fork-only Italian strings in `symfony/translations/fork/`; fix sweep sent upstream as #151–#154).*

**How the fork works:** upstream is merged in regularly, upstream-origin code
is left untouched even when fork changes obsolete it (so the fork stays
mergeable both ways), and everything general-purpose is offered back as an
upstream PR. Every change lands through the same quality gate as upstream —
PHP lint, Twig lint, the JS behaviour tests and the full PHPUnit suite (~2,630 tests) green in CI, plus
a live test on a real Unraid deployment — before an image is published.
Since 2026-07-31 that gate also includes PHPStan at level 7.

---

## 1. Contributed back — merged upstream (2026-06-26)

These started as fork work (they were the bulk of earlier versions of this
document) and are now part of the original project, so they no longer
represent a diff:

- **Library-page performance rework** — [#56](https://github.com/Shoshuo/Prismarr/pull/56).
  Short-TTL (45 s) per-instance cache on the heavy `getMovies()` / `getSeries()`
  payloads (`MediaLibraryCache`, write-through invalidation, empty results not
  cached) plus a `curl_multi` batch (`multiGet()`) for the per-page status /
  queue / indexers / health / calendar calls. Warm revisits ~3× faster; a slow
  instance costs one timeout window instead of stacking one per call.
- **CI / workflow modernisation with fork-friendly guards** — [#59](https://github.com/Shoshuo/Prismarr/pull/59).
  All pinned GitHub Actions bumped to current majors, `workflow_dispatch` on
  CI, and the Docker Hub README sync guarded with
  `if: github.repository == 'Shoshuo/Prismarr'` so forks don't fail on missing
  secrets.
- **Plex activity via Tautulli + latency-aware health chips** — [#60](https://github.com/Shoshuo/Prismarr/pull/60).
  The optional read-only Tautulli integration: "Current Plex activity"
  dashboard widget (streams, transcode breakdown, bandwidth, per-session
  cards) and the full Plex Activity page (now playing, watch statistics,
  graphs, history, libraries), with the API key kept server-side and every
  response sanitised. Plus `HealthService::statusFor()`: five-state
  latency-aware health chips (up / slow / very_slow / down / degraded) with a
  round-trip reading.
- **In-place quick-look modal on the dashboard** — [#61](https://github.com/Shoshuo/Prismarr/pull/61).
  Clicking any dashboard media tile opens a read-only detail modal in place
  (poster, status, rating, genres, synopsis, Manage/Discover deep-link)
  instead of navigating away; server-rendered fail-open fragments reusing the
  dashboard's library cache.
- **Plex Activity statistics, graphs and per-user filter** — [#62](https://github.com/Shoshuo/Prismarr/pull/62).
  Most-popular tiles, Play Count ⇄ Play Duration toggle, four new graphs, a
  privacy-safe Users overview table, and a page-wide per-user filter — all
  read-only, allow-listed, fail-open.

---

## 2. Contributed back — absorbed upstream (2026-08-15)

Everything in this section started as fork work, was offered upstream, and is
now part of the original project — so like section 1 it no longer represents a
diff. It is kept separate because of *how* it landed: rather than merging the
pull requests, upstream rebased the branches straight into `main` and closed
them. GitHub therefore shows #66/#68/#69/#70/#74/#75/#76 as **closed, not
merged**, even though the commits are upstream with their original authorship
intact. Read the PR links below as "where this was proposed", not as open work.

### Dashboard themes — [#66](https://github.com/Shoshuo/Prismarr/pull/66)

Glance-style theming (shipped 2026-06-24). One admin-chosen instance theme in
Settings → Display: 17 presets using the full glance colour model (HSL
background/primary/positive/negative, contrast and text-saturation
multipliers, a `light` flag). `ThemeService` resolves the preset into concrete
CSS variables **server-side** — no flash of unthemed content — injected into
`base.html.twig`; the accent picker gains a `theme_default` option. The
default preset, `midnight`, reproduces the pre-themes dark look exactly, so
upgrading is a visual no-op until an admin picks something else.

Two non-obvious pieces: Turbo Drive keeps the persistent `<html>` element
across visits, so the themed `:root` block is `data-turbo-track="reload"` (a
theme change forces one full reload; normal navigation stays fast), and the
sticky topbar uses a themed `--prismarr-topbar-bg` instead of a hardcoded
near-black.

**New code:** `App\Theme\ColorMath`, `App\Theme\ThemePresets`,
`ThemeService::resolve()`, `ThemeExtension`, a `display_theme` setting kept in
sync with the preset table by a test.

**OLED presets (2026-11-23, fork-only so far):** `oled_black` and `oled_soft`,
both on a `#000` background. OLED Soft lifts cards to `#0b0b0b` through the
normal surface math; OLED Black sets a new optional preset flag, `flat`, that
keeps cards, card footers and the sidebar on the background colour, also
emits Tabler's own panel tokens (`--tblr-bg-surface`, `-secondary`,
`-tertiary`, `--tblr-bg-forms`: modals, dropdowns, quick-look, calendar cells,
dashboard tiles, form fields) as that colour, and raises the dark border alpha
from 0.08 to 0.12 so panels still read. Presets without the flag resolve
unchanged.

### Dashboard layout customization — [#68](https://github.com/Shoshuo/Prismarr/pull/68)

Reorder + hide/show every dashboard section (shipped 2026-06-26). Global,
admin-only, two editing surfaces: an on-dashboard **edit mode** (native HTML5
drag-to-reorder, per-section Hide buttons, Save/Cancel — no new JS
dependency) and a "Dashboard layout" card in `/admin/settings` mirroring the
sidebar-visibility pattern. The hero stays pinned at top.

**New code:** a `DashboardSections` static registry, a
`DashboardLayoutService` resolver (config keys `dashboard_section_order` CSV +
`dashboard_hide_<key>`, mirroring the sidebar keys), dashboard sections
extracted into `dashboard/sections/_*.html.twig` partials rendered from a
data-driven loop (each self-gates on its service being configured), and a
`POST /admin/settings/dashboard-layout` endpoint. Edit mode skips zero-height
(empty/gated-out) section wrappers so they can't grow phantom drag handles.

### One unified detail modal everywhere — [#69](https://github.com/Shoshuo/Prismarr/pull/69)

Shipped in three slices (2026-06-26/27), prompted by maintainer feedback on
the original search-modal PR ("one modal, less code to maintain"):

- **Search results open the rich modal.** Top-bar `Ctrl+K` results open the
  quick-look instead of navigating, with movie theater/digital/physical
  release dates and series air status (first/next/ended) as styled chips, and
  Add (quick-add picker) / Manage actions.
- **The quick-look became app-global** (shared partial + delegated handlers in
  `base.html.twig`) and was **enriched** with cast, watch providers, trailer
  link, TMDb/IMDb links and a watchlist toggle — all extracted from the TMDb
  payload the endpoints already fetched (`append_to_response`), so zero extra
  API calls.
- **The Explorer/Discovery modal was retired** (~270 lines deleted) and the
  Explorer page repointed at the global quick-look. The TMDb quick-look
  view-model now cross-references the library (fail-open scan of the cached
  libraries), so in-library items show a status badge + Manage deep-link and
  everything else gets a first-class Add button.

Also open upstream: [#70](https://github.com/Shoshuo/Prismarr/pull/70), a
small fix stopping the global-search icon overlapping its text in compact
density.

### Plex items open the global quick-look — [#75](https://github.com/Shoshuo/Prismarr/pull/75) (stacked on #69)

Clicking a title on the Plex Activity page or the dashboard Plex widget now
opens the same global quick-look modal as everywhere else, replacing the
bespoke Tautulli metadata pop-up. The click resolves the item's TMDb id
server-side (`GET /tautulli/api/quicklook/{ratingKey}`, one `get_metadata`
call — seasons resolve via parent guids, episodes via grandparent guids, with
one metadata hop to the show for older payloads that lack show-level guids),
and only the numeric TMDb id reaches the browser, preserving the existing
guid allow-list stance. Items with no TMDb match (music, home videos) fall
back to the legacy Plex modal so every click keeps working.

### Performance batch — [#74](https://github.com/Shoshuo/Prismarr/pull/74)

- **Cross-request service-health cache.** `HealthService`'s 10 s verdict memo
  lived in a per-object array, which classic (non-worker) FrankenPHP throws
  away every request — so every topbar/dashboard poll, from every open tab,
  re-pinged all services with sequential blocking calls. Verdicts now share
  `cache.app` (same 10 s TTL): at most one probe sweep per window for the
  whole install, with a generation token so "Test connection" / settings saves
  invalidate instantly.
- **Browser cache headers on static assets.** Caddy serves the content-hashed
  `/assets/*` with `immutable, max-age=31536000`, and the `/static/*` vendor
  bundles + `/img/*` with a one-day TTL — repeat loads stop re-negotiating
  ~600 KB of CSS/JS.
- **Prod cache pre-warmed at image build.** The Dockerfile runs
  `cache:warmup` after `asset-map:compile`, so the first request after a
  container (re)start no longer pays the 1–3 s container/route/Twig compile.
  Env vars stay runtime-resolved placeholders, so the boot-generated
  `APP_SECRET` doesn't invalidate the baked cache.

### Deluge tab — [#76](https://github.com/Shoshuo/Prismarr/pull/76)

A full torrent-management `/deluge` page (shipped 2026-07-05) mirroring the
qBittorrent tab, via the deluge-web JSON-RPC API: live table with server-side
pagination/filter/sort/search, read-only Label filter (labels stay owned by
Sonarr/Radarr), seeding-focused Ratio / Uploaded / Completed columns, detail
panel (files, trackers, peers) with Radarr/Sonarr resolve, single/bulk
actions, session-wide Pause/Resume All, add via magnet/URL/.torrent
(SSRF-guarded, bencode-validated), per-torrent + global speed limits, sidebar
badge with completion toasts. The client judges success on the JSON-RPC
envelope (deluge-web answers HTTP 200 even on failure), auto-reconnects a
daemon-disconnected web UI, supports reverse-proxy auth (empty password) and
sits behind the same circuit breaker + SSRF locks as every other client.

---

## 3. Shipped in the fork

On the fork's `main`. Much of this section was later proposed upstream and
**merged in Beta 1.3.0 (2026-10-12)** — worker mode and OPcache preloading,
the mobile filter drawer, the Tabler setup wizard (since replaced upstream by a
two-step setup), Bazarr, the stale-while-revalidate library cache and the
date/time preference sweep among them. Those entries are kept as the record of
how the work was built; the list of what landed upstream is in the
[1.3.0 sync](#upstream-beta-130-sync-2026-10-12) entry at the end of this
section.

### Houndarr widget (2026-07-04)

Optional read-only [Houndarr](https://github.com/av1155/houndarr) integration
(URL + API key in `/admin/settings`, per-service kill switch, Test
connection). A dashboard section — participating in layout customization like
every other — with:

- **Stat tiles** for the backlog-search totals: Tracked, Eligible
  (highlighted), Cooldown, Unreleased and 7-day Searches, hydrating
  asynchronously and refreshing every 60 s.
- **A stacked library-health bar** built from those totals.
- **Per-instance Radarr/Sonarr "wanted" rows** — Wanted + Cutoff-unmet counts
  pulled from the fork's own *arr clients (45 s cached), matching the numbers
  Houndarr itself displays.
- **A Houndarr chip** in the unified health list (topbar + dashboard).

Houndarr's API key authorizes exactly one endpoint (`GET /api/v1/widget`), so
the client is allow-list-normalized end to end, caches results for 45 s — a
rejected key is cached too, so polling can't trip Houndarr's per-IP 429
lockout — and fails open: an unreachable Houndarr renders a muted offline
state and never breaks the dashboard. No dedicated page, since the API exposes
nothing richer. Whether to propose this upstream is undecided — it's
service-monitoring-adjacent, which the maintainer has signalled is out of
scope (see the Unraid widget below).

### UniFi Network widget (2026-07-05)

Admin-only dashboard section pulling from the **UniFi OS Network API** (read-only
local API key, configured in `/admin/settings` with kill switch, optional
TLS-verify skip and Test connection). Non-admins never trigger an API call — the
route and partial are both role-gated.

- **WAN tile:** live download and upload bandwidth, client-polled every 30 s
  against a 20 s server-side cache.
- **Clients tile:** client count split by wired, wireless and guest networks.
- **24-hour usage chart:** inline-SVG graph showing bandwidth over time with a
  moving 24-hour window, built by a pure geometry helper (`NetworkUsageChart`)
  from the same 20 s-cached overview.
- **Infrastructure row:** per-device status chip (gateway, switches, APs) —
  green when online, red when offline — plus gateway CPU/RAM %, all from the
  same cached overview.

`UnifiClient::overview()` fires one call per endpoint (health / hourly report /
device list) so a missing or drifted endpoint degrades one block instead of
blanking the widget, caches the combined result for 20 s, and fails open: a
transport-level failure (connect refused/timed out, DNS) on the first call
short-circuits the remaining two calls instead of paying their connect timeout
too. Each call runs with an 8 s total / 3 s connect cURL timeout.

**Files:** `symfony/src/Service/Media/UnifiClient.php`,
`symfony/src/Dashboard/NetworkUsageChart.php`, `symfony/src/Dashboard/DashboardSections.php`
(section registration), `HealthService` and `AdminSettingsController` edits (UniFi
chip, admin settings card, kill switch, test fields), `DashboardController` edit
(network widget route), dashboard templates
(`templates/dashboard/sections/_network.html.twig`,
`templates/dashboard/_network.html.twig`, `templates/dashboard/index.html.twig`,
`templates/admin/settings.html.twig`), `unifi.svg`, translations
(`translations/messages+intl-icu.en.yaml`, `translations/messages+intl-icu.fr.yaml`), tests.

### Setup wizard on stock Tabler primitives (2026-07-10) — superseded upstream 2026-10-12

*Merged upstream as #94, then replaced by upstream's two-step setup (language
+ admin account); services are now added from Settings → Services.*

The first-run wizard (`templates/setup/`) carried its own mini design system —
custom stepper, buttons, card, badges, test-result dots, secret toggles and
section headers. All of it was consolidated onto the stock Tabler components
the rest of the app already loads:

- `.wizard-steps` → Tabler `.steps.steps-counter` (plus one accent rule so
  completed steps render green; a skipped step's predecessor renders indigo via
  stock Tabler sibling selectors — deliberate and informative).
- `.test-result` dots → `.status` pills; `.btn-wizard-*` → stock `.btn`
  variants (the accent gradient survives as `.btn-wizard-accent`);
  `.wizard-card` → `.card`; service recap rows → list-group + badges.
- Secret fields → `input-group` reveal toggle driven by a `[data-toggle-for]`
  JS selector; section headers → `.hr-text.hr-text-left`; eyebrow text →
  `.subheader`; all bespoke form-control overrides deleted.

Net **−268 lines of custom CSS**; every remaining flourish lives in a single
commented "Prismarr accent layer" block in `setup/_layout.html.twig`. One
Tabler gotcha worth keeping on record: Tabler ships **two** unrelated `.steps`
components, and the doc-steps one bleeds `margin/padding/border-left` onto the
stepper — those are explicitly zeroed. Behaviour unchanged: PHPUnit 794/794,
`lint:twig` clean, and all 7 wizard steps live-verified on a fresh empty-DB
container in dark, light and 390 px widths.

**Files:** the eight `symfony/templates/setup/*.html.twig` templates (merge
`968da85`, 4 commits).

### Runtime & performance (2026-07-10 → 2026-07-11) — worker mode and preloading merged upstream (#95, #91)

A batch of runtime work, some general enough to propose upstream later:

- **Opt-in FrankenPHP/Symfony worker mode** (`PRISMARR_WORKER`, default OFF).
  Boots the Symfony kernel once and keeps it resident, skipping the
  per-request bootstrap — the single biggest remaining per-request cost. On the
  homelab it cut a health poll ~46 ms → ~3 ms (~15×) and a large Films render
  ~3.0 s → ~0.3 s (~10×); TMDb-bound pages are unchanged, as expected.
  Symfony 8's default runtime drives FrankenPHP's worker loop natively (no
  `APP_RUNTIME` / extra Composer package). Correctness across the shared-kernel
  boundary rests on every request-scoped service implementing `ResetInterface`;
  this closed the last two gaps (`HealthService`, `DashboardController`), which
  also removed a latent staleness edge in classic mode. `PRISMARR_WORKER_NUM`
  pins the thread count.
- **OPcache preload of the framework + app class graph.** `php.ini` sets
  `opcache.preload` to Symfony's `config/preload.php` (backed by the build-time
  `cache:warmup`), linking ~1,300 classes into shared memory at boot. FrankenPHP
  reports `PHP_SAPI` as `frankenphp` (not `embed`), so Symfony's preload runs
  rather than short-circuiting (verified: 1,336 scripts preloaded).
- **Dashboard poller consolidation.** The dashboard's five live widgets (Plex
  10 s; health/server/network 30 s; Houndarr 60 s) each ran their own
  `setInterval` + fragment request, firing up to four simultaneous requests at
  the 30 s alignment. One coalescing scheduler now ticks at the GCD of the
  cadences and batches every widget due on a tick into a single
  `GET /tableau-de-bord/widgets?w=…` request returning a `{name: html}` map —
  ~13 → ~6 requests/min, aligned burst collapsed to one. Cadences are declared
  per widget via `data-dash-poll`; initial hydration still fetches each fragment
  in parallel for fast first paint; fail-open / hidden-tab / Turbo-singleton
  behaviour is preserved.

### Mobile & settings polish (2026-07-10) — merged upstream (#93)

*The packed service-card grid was later replaced by upstream's Services list in
1.3.0; the mobile filter drawer stays.*

- **Library filters collapse into a drawer on mobile.** Below 992 px the
  Films/Series filter card becomes a Bootstrap offcanvas opened by a
  `Filtres (n)` button, with an **Apply** button that runs a single navigation
  (no reload-per-tap); at ≥992 px the toolbar is inline exactly as before.
  Discover's Filters panel becomes a slide-in drawer at all widths. One
  responsive offcanvas markup drives both states.
- **Settings service-cards pack tightly.** The "Services externes" grid used
  row tracks sized to the tallest card, leaving dead space beside short cards;
  it's now CSS multi-column packing (`columns: 2 320px`) with the multi-instance
  Radarr/Sonarr cards spanning both columns.

### Design-critique & accessibility pass (2026-07-11)

A dual-agent design critique run at the owner's request drove a fork-only
polish round (merge `5e62504`); all additive, several upstream-worthy:

- **Light-preset legibility.** Four of the 17 theme presets set `light`, so
  `data-bs-theme="light"` is reachable — but fork components hardcoded dark
  colour literals (calendar numbers/labels/pills, Jellyseerr hero, Prowlarr
  chips/labels, changelog text, series-detail header). Those are now theme
  tokens (or pinned opaque-dark where the surface is deliberately dark).
- **Calendar quick-look + legend-true colours.** Calendar events now open the
  app-global quick-look in place (library detail for known items, media page
  otherwise) instead of ejecting to `/medias?open=…`; episode blocks recoloured
  to the blue/cyan family that matches their filter-chip legend.
- **Keyboard accessibility.** Media/watchlist/calendar cards that open the
  quick-look gained `tabindex=0` + `role=button` + `aria-label` + a shared
  Enter/Space handler and a `:focus-visible` ring.
- **Tabler round 3.** Sparse `.ribbon` "New" flags on items added ≤7 days, and
  an `.avatar-list` of current Plex viewers on the dashboard widget.
- **Locale-aware TMDb regions.** Release dates, certifications and watch
  providers were hardcoded FR-first; a new `TmdbClient::regionPriority(locale)`
  drives country ordering from the active UI locale (en → US/GB, fr → FR/BE, …)
  with a common fallback, wired through every pick site and unit-tested.
- **Shared component vocabulary.** Three near-duplicated patterns unified into
  reusable partials — `_view_switcher`, `_stat_tiles`, `_filter_pills` — with
  one CSS vocabulary; the infinite `dl-pulse` sidebar animation retired for a
  static glow + reduced-motion-guarded pulse-on-increase.

### UniFi Network tab — `/unifi` (2026-07-25)

A full network-operations page over the **classic** UniFi Network API (merge
`a7daffe`), going well beyond the dashboard widget above. `#[IsGranted('ROLE_ADMIN')]`
gates the whole controller: network topology and per-client detail are not for
regular users. Reuses the widget's existing UniFi settings — no new config keys.

- **Panels.** WAN / gateway / client tiles; 7-day traffic and 30-day speedtest
  trends as **server-rendered SVG** (no charting library shipped to the browser);
  device inventory; RF environment (per-AP radio table plus a neighbouring-AP
  scan); VLAN inventory; wireless clients; live talkers; top clients; and a
  DHCP-reservation mismatch list.
- **Three readers, three cadences.** Each reader owns one endpoint group and its
  own interval — live 10 s, infrastructure 60 s, history 300 s — so every
  upstream endpoint is hit **once per cycle** regardless of how many panels
  consume it. A page-scoped coalescing poller then batches every region due on a
  tick into a single `/unifi/api/panels` request (`/unifi/api/{panel}` with
  `panel ∈ live|infra|history` remains addressable individually).
- **Fail-soft and read-only.** No endpoint mutates anything, and every panel
  answers `200` with an empty state rather than letting a sick console 500 the
  page.
- **Built on a seam so the widget can't regress.** A two-method `UnifiFetcher`
  abstraction sits under both surfaces, so the already-shipped dashboard widget
  is insulated from the tab's much wider endpoint surface.
- **Field map verified against a live console**, not the docs: gateway-only
  `temperatures[]`, radio width from `bw`, a radio `satisfaction` of `-1`
  normalised to `null`, neighbours via `POST stat/rogueap`, and the gateway's
  `lan_ip` preferred over the WAN address in `ip`.

Live-verified on `:beta` in dark and light, desktop and 390 px, with poller
coalescing confirmed and polling confirmed to stop after a Turbo navigation.

Fork-only in practice — it is deep infrastructure monitoring rather than media
management, so it is a poor upstream fit (same reasoning as the Unraid widget in
§4), but nothing in it is fork-specific if upstream ever wants it.

**Topology map (2026-10-24, merge `917b3b0`).** The tab now opens with a
left-to-right map: internet → gateway → switches → APs → wired clients.
- `UnifiTopologyBuilder` turns `stat/device` + `stat/sta` into a graph with
  per-link rates and utilisation (the busier of down/up against the link
  speed; the internet edge uses the optional plan speed, else the last
  speedtest). Uplink loops and self-uplinks fall back to the gateway;
  under-negotiated ports are flagged. `TopologyLayout` does the geometry
  server-side; the fragment is SVG plus a detail strip, re-rendered on the
  10 s live tick.
- Selection (click, keyboard, `?node=` deep link) highlights the path and
  opens the node's detail section; map state lives in the shell, outside the
  swapped fragment, so selection, scroll and focus survive every poll. Nodes
  are toggle buttons with `aria-pressed`, and a polite live region in the
  shell announces map selections.
- Per-client 1-hour sparklines load lazily from `/unifi/api/spark/{mac}`
  (MAC-validated, cached client-side for five minutes).
- Optional `unifi_plan_down_mbps` / `unifi_plan_up_mbps` settings in the UniFi
  card (Mbps, free text, clearable).
- Console GETs are memoised for 5 s so batched panels share one call, and a
  transport failure is remembered per path for the same window, so a dead
  console costs one connect timeout per tick instead of one per panel.

**Review fixes (2026-11-04).** The tab's retry buttons now use their own
`data-unifi-retry` attribute and its hydrator only selects `[data-unifi-region]`
nodes: sharing the dashboard's `data-dash-retry` meant one click ran both pages'
once-per-session handlers. Its `turbo:load` listener is bound once per session,
and a `turbo:before-cache` handler clears `data-dash-loaded` so a Back restore
re-hydrates regions that were still loading.

### Transmission tab (2026-07-25) — superseded upstream 2026-08-15

> **No longer a fork diff.** Upstream shipped its own Transmission integration
> on 2026-08-15, from the same contributor's work via a parallel route. At the
> sync the fork adopted **upstream's page template** in place of the one below:
> the two were the same UI, but upstream's uses a properly namespaced
> `transmission.*` translation block (this fork's borrowed 216 `qbittorrent.*`
> keys) and carries the cross-client reload guard. The fork's own
> `TransmissionClient` was kept, since it kept two fixes upstream lacks — the
> requested `rateDownload`/`rateUpload` fields and PHPStan-clean casts. The
> account below is retained for the RPC/i18n findings, which still apply.

A third download client alongside qBittorrent and Deluge (merge `79e8ce3`),
reworked from **jeromelefeuvre's fork PR #18** with the contributor's
authorship preserved. Feature parity with the Deluge tab: list/table/compact
views, filtering, search, sort, server-side pagination, bulk actions
(pause/resume/delete/recheck plus pause-all/resume-all), a per-torrent detail
modal (general/files/trackers/peers), add-by-URL and add-by-file, and a
read-only category filter derived from Transmission's own labels. Registered
everywhere a service must be: setup-wizard step, admin settings card with
kill switch, sidebar entry, topbar poll and health circuit breaker.

- **RPC session handshake handled transparently.** Transmission answers a
  request without a valid `X-Transmission-Session-Id` with HTTP `409` carrying
  the real token; the client caches it and retries. The wizard's Test button
  and the health check both treat that `409` as *reachable*, while a genuine
  `401` (bad RPC password) is reported as an auth failure. User/password are
  optional, matching qBittorrent's reverse-proxy-friendly config shape.
- **Reused the qBittorrent translation namespace.** `templates/deluge/` already
  referenced 224 `qbittorrent.*` keys against 5 `deluge.*`, so the fork's real
  convention for a second torrent client is to reuse that namespace rather than
  carve out a private one — which cut the contribution's `transmission:` block
  from 208 keys per locale to 15.
- **Test gap it exposed.** Nothing in CI rendered *any* torrent template:
  `ServiceRouteGuardSubscriber` redirects the torrent routes to the setup
  wizard whenever the service URL is unset (always true under the web test
  case), and the smoke test only asserts `status < 500`, so the 302 passed and
  the body was never parsed — four nonexistent `transmission.*` keys nearly
  shipped as raw dotted strings. `TransmissionRenderTest` now seeds the URL,
  injects a mock client, renders both locales and fails on any leaked
  `qbittorrent.*` / `deluge.*` / `transmission.*` key. qBittorrent and Deluge
  still have no equivalent gate.

Candidate to offer upstream — nothing about it is fork-specific.

### qBittorrent stale-pagination guard (2026-07-25)

Contributed by **[@jeromelefeuvre](https://github.com/jeromelefeuvre)** (fork PR
[#17](https://github.com/ndandan/Prismarr/pull/17), merge `48d30f3`). The 3 s
poll aborts an in-flight request, but `abort()` is a no-op once the response has
already arrived — common against a fast local qBittorrent, where the round-trip
beats the click-to-JS-execution delay. A poll issued for the *previous* page
could then land after the click's own response and repaint the list with stale
rows. Each request now carries a sequence number and only the newest may apply.

Touches the upstream-origin `templates/qbittorrent/index.html.twig`, so it is an
upstream fix as much as a fork one — a good PR candidate alongside the poller fix
below.

### Cross-page torrent poller fix (2026-07-25)

All three torrent pages leaked their 3-second refresh poller across Turbo
navigations. The `setInterval` handle lived in each page script's closure, and
Turbo Drive re-executes the incoming page's `<script>` with a *fresh* closure
while the outgoing page's closure and its live interval survive — so
`clearInterval` could only ever reach the caller's own timer, never the orphan.
Because all three templates render the same element ids (`qbt-list`,
`qbt-stat-total`, …), the orphan's existence guards still passed against its
successor's DOM, so it kept writing its own client's torrents over the page the
user was looking at, two pollers overwriting each other at 3 s apiece. The
`turbo:before-render` cleanup in `base.html.twig` could not help: it clears
named globals, and a closure variable has no name to clear.

Fix: hoist the handle to one shared global, `window._prismarrTorrentPagePollTimer`
(a single name serves all three, since only one torrent page is ever mounted),
routed through a `clearPollTimer()` helper that both `startRefresh()` and
`stopRefresh()` call, and add that name to the `turbo:before-render` cleanup
array so navigating to a **non**-torrent page — which re-executes no torrent
script — stops the interval too. `TorrentPagePollerTest` (11 cases) pins both
halves across all three templates and fails if a closure-scoped `refreshTimer`
ever returns; `TransmissionRegistrationTest` pins the cleanup array literal.

Pre-existing between qBittorrent and Deluge; the Transmission tab added a third
page to the cycle, which is what surfaced it. Live-verified on `:beta` with the
two clients holding distinguishable data — Deluge 54 torrents, Transmission 0:
Deluge → Transmission gave 18 Transmission polls at a clean 3.0 s and **zero**
Deluge polls over 51 s with the count holding at 0 (the bug would have painted
54), the reverse direction held 54, and a torrent page → dashboard nulled the
handle with zero torrent polls in 52 s. Known residue: `refreshCtrl` and
`refreshSeq` are still closure-scoped, so a fetch already in flight when
navigation starts can apply once to the incoming page before its own poller
corrects it on the next beat — a single self-correcting frame, not observable in
the live run. Namespacing the shared element ids per page is the deeper cause
and remains unaddressed.

Applies to an upstream-origin file (`templates/qbittorrent/index.html.twig`) as
well as the two fork-added ones, so the qBittorrent half is an upstream bug —
milder there, since with one torrent page there is no second page to corrupt,
but the poller still survives into every other page. Good upstream PR candidate.

### Code-review remediation, Phase 1 (2026-07-31)

The first phase of a whole-codebase review (merge `9d469ff`) — the ship-blockers
and the systemic findings, ahead of the CSP work below:

- **`/search/online` 500'd on a cold cache.** The action passed a fake cache
  callback, `fn(ItemInterface $item) => ($item->expiresAfter(60)) ?: []`.
  `expiresAfter()` is fluent and returns `$this`, so the `?:` fallback is
  unreachable: a miss returned the cache item itself, `array_column()` got a
  non-array and threw, and the `ItemInterface` was written into the pool for
  60 s. The repro is mundane — save any admin setting (which clears
  `cache.app`), then `Ctrl+K`. Both search actions now share one real index
  builder.
- **Three XSS escaping sweeps.** 14 sinks in the Discover detail modal
  (TMDb-supplied strings), 28 across the three Jellyseerr templates
  (requester-controlled names), 17 across the calendar's four render paths
  (Radarr/Sonarr titles), plus the Explorer's `escHtml` hardened to match its
  Discover sibling. A 58-row `TemplateEscapingGuardTest` pins every site. These
  stop the *injection*; the CSP phase below stops the *execution*.
- **SABnzbd `action()` failed open.** An absent `status` key defaulted to
  `true`, so any unrecognised `200` — a reverse proxy's page, a different
  SABnzbd version — was reported as a successful pause/resume/delete/add. Pure
  actions always carry `status`; its absence is now a logged failure, matching
  `NzbgetClient`'s existing `=== true` strictness.
- **A logging blackout on four integrations.** `TautulliClient::recordError()`
  swallowed the failure it is named for, and the Gluetun, Unraid, UniFi and
  Houndarr clients logged transport and decode failures at `debug` — which
  production Monolog never writes. A misconfigured integration therefore
  rendered its muted offline state with nothing to triage from. `recordError()`
  warns, and 11 `debug` calls become `warning`, all still behind the existing
  enabled/configured guards so an unconfigured service stays quiet.
- **PHPStan level 7 added to `make check`** (and so to CI, with no workflow
  edit). Level 6 is strictly dominated — 812 missing-iterable-annotation errors
  over level 5, zero correctness findings — so the jump is to 7, with the
  annotation debt ignored *by identifier* rather than baselined so new files
  don't inherit it. 17 real bugs were fixed before the 160-entry baseline was
  taken, which is now shrink-only. Headline: `transliterator_transliterate()`
  returns `false` on failure, coerced to `''`, which made the library search's
  `str_contains()` match every item — one bad transliteration silently turned
  search into "match everything". Also an undefined-method call in
  `TmdbController` (the watchlist repository lacked the
  `@extends ServiceEntityRepository<…>` generic its three siblings declare, so
  `find()` analysed as bare `object`), five `foreach` loops over
  `preg_split()`'s `list<string>|false`, and a `preg_quote()` with no delimiter
  argument.

Almost all of it applies to upstream-origin code, so most of this phase is an
upstream fix as much as a fork one — a good PR candidate once the later phases
settle. Phases 3 and 4 (client abstraction and the duplication findings; CSRF
and the avatar IDOR) are still open.

### Enforcing CSP with a session-stable nonce (2026-08-01)

Phase 2 of the same review (merge `de7540e`): `script-src` drops
`'unsafe-inline'` **and** `data:` for a nonce policy, enforced — Report-Only
retired. Phase 1 escaped the sinks; this stops execution, which is the durable
fix for the class. Every inline `<script>` the app emits (118) carries a nonce
and all 18 inline `on*=` handlers were converted to `addEventListener`
registrations, since a nonce cannot rescue an attribute handler — CSP blocks
those unconditionally. `style-src 'unsafe-inline'` deliberately stays: inline
`style=` is pervasive here and style injection is the strictly lower-severity
class.

The approach was chosen over the ES-module migration upstream issue #32 asks
for: nonce-first is a mechanical diff across 96 templates instead of a
months-scale rewrite with maximal merge-conflict surface, and it reaches the
same security outcome.

- **The nonce is session-stable, and that is the load-bearing design
  decision.** One random value per session (`_csp_nonce`), rotated at the login
  boundary by a `LoginSuccessEvent` subscriber, with a per-request value when
  there is no session. Per-request rotation — the textbook answer — breaks
  Hotwire Turbo two independent ways. (1) The importmap polyfill loader is an
  inline script inside a `data-turbo-track="reload"` head element, so a
  changing nonce changes that element's *body text*; Turbo reads the tracked
  head as changed and forces a full reload on every navigation. (2) Turbo
  re-stamps the scripts it re-injects with the newest
  `<meta name="csp-nonce">` value, which the original document's policy — still
  the one being enforced — has never heard of, so they are blocked. Both are
  invisible on a hard refresh, which is why the `:beta` sweeps navigated in-app
  only.
- **CSP headers are gated to HTML responses** (`governsADocument()`). JSON and
  API responses carry no policy — and stop minting an orphan session per
  cookieless poll: the 30 s Docker healthcheck alone was creating ~2,880
  session files a day.
- **One shared page-lifecycle helper.** `window.registerPageLifecycle(init)`
  runs `init` at parse time and invokes the teardown it returns from a
  self-removing `turbo:before-render` listener. It replaced the leaky
  registrations on the base health poller, the Plex pill, Films, Series and
  Discover, which stacked one handler per visit: visiting Discover *K* times
  and then clicking the watchlist star fired *K* POSTs — add, remove, add — and
  the star silently reverted. Exactly one POST now. This promotes a pattern
  thirteen templates already hand-rolled correctly; the duplicated badge
  pollers and the ~198 cross-template duplicate element ids remain deferred.
- **`app.js` no longer imports its CSS from JavaScript.** AssetMapper compiles
  a CSS import into a `data:application/javascript` stub module, and
  `script-src` no longer allows `data:` — so the browser refused the stub and
  with it the entire module graph hanging off it: Turbo, Stimulus (including
  the stateless-CSRF cookie controller), Alpine, Chart.js. The page rendered
  and every piece of scripted behaviour was gone. The stylesheet loads via
  `<link>`; a guard test prevents the regression.

Verified in three layers, because PHPUnit executes no JavaScript and
`lint:twig` does not parse script bodies: `CspNonceGuardTest`,
`PageLifecycleGuardTest` and `CspNonceRenderTest` in CI (1063 tests / 2855
assertions), then a Report-Only `:beta` round, then an enforcing `:beta` round —
two live confirmation cycles, worker mode on, navigating in-app throughout.

Fork-only for now. It is a different (and better) answer to upstream's #32
rather than a drop-in PR, so offering it upstream is a later decision, not a
planned one.

### Fork-aware Updates settings page (2026-08-01)

`/admin/settings#section-updates` tracked **upstream** (merge `5042601`):
`AppVersion` polled Shoshuo/Prismarr's releases feed, whose newest tag predates
most of what this fork ships. So the page told fork users that a two-month-old
release was an "available upgrade" over their strictly newer build, rendered
upstream's release notes as if they described the running software, and printed
Docker Hub upgrade instructions for an image the fork does not publish. A
related wart: `ghcr.yml` stamped every main build with the hardcoded
`1.1.0-tautulli`, so `:latest` misreported its own version no matter what was
in it.

Approach A of three — **SHA-anchored compare**, over date comparison and
registry-digest comparison:

- **Builds stamp their commit.** Main images report `main-<short sha>` and
  carry the full SHA as `PRISMARR_GIT_SHA` (also the OCI
  `org.opencontainers.image.revision` label). Branch dispatches keep
  `beta-<branch>`. A local build leaves it empty and the app hides the
  behind-check entirely — no error, no badge, no guess.
- **A truthful badge.** `AppVersion::commitsBehind()` reads `ahead_by` from
  GitHub's compare API (`<built sha>...main` on the fork), yielding
  *N commits behind fork main* (links to the compare view) or *Up to date with
  fork main*. `isUpdateAvailable()` is redefined as `(commitsBehind() ?? 0) > 0`;
  the old `version_compare` against upstream tags — the actual bug — is gone. A
  SHA GitHub doesn't know (rebased, pruned) returns null and hides the badge
  rather than reporting zero.
- **The fork CHANGELOG is the release notes.** Raw-fetched and bounded to
  `## [Unreleased]` plus the two most recent released sections, through the
  existing `renderBody()` markdown renderer (which escapes first).
- **A date-grouped commit feed** from the same compare payload — one article
  per day, newest first. Both the bucketing *and* the header label run in the
  viewer's timezone; doing the bucketing in UTC and labelling locally (or the
  reverse) puts a commit under a header that contradicts its own displayed
  timestamp.
- **Upgrade instructions that apply:** the `ghcr.io/ndandan/prismarr:latest`
  pull, plus the Unraid **Force Update** note, because Apply alone does not
  re-pull.
- **Upstream demoted** to an informational "last release" block with no
  "available" phrasing anywhere in it, and in the About card the fork
  source/issues rows sit above the retained upstream rows, now explicitly
  labelled *Upstream* — provenance and credit, not an update source.
- **Resilience.** Three GitHub reads, each cached 1 h, each writing a 120 s
  failure marker on a miss. Without the marker a GitHub outage costs stacked
  8 s timeouts on *every* request; with it, one slow render per two-minute
  window. Every block degrades to an honest "unavailable" state — the page
  always renders at least the current version string, and nothing thrown
  escapes `AppVersion`. At most 3 unauthenticated calls per cache hour against
  a 60/hr budget, so no token and no configuration.

Full EN + FR strings; `UpdatesSectionGuardTest` asserts no `Shoshuo` URL
survives outside the labeled upstream block and that both locales carry every
new key. 1079 tests / 2941 assertions; live-verified on `:beta`.

Fork-only by nature — the whole point is that it tracks *this* repository — so
no upstream PR is planned.

### Upstream resync (2026-08-15)

Upstream came back after a dormant spell and took the fork's whole second wave
(section 2). Merging its 65 commits back down was mostly a matter of deciding,
per file, which side was the superset — but three things in it are worth
recording, because each would have shipped a silent breakage.

- **A duplicate array key git never flagged.** Both sides had added a
  `display_theme` entry to `AdminSettingsController::DISPLAY_OPTIONS`, at
  different offsets, so the merge kept **both** with no conflict marker. PHP
  resolves a duplicate literal key to the last one, so the app would have
  behaved correctly while carrying a dead block above it — the kind of thing
  that surfaces months later when someone edits the wrong one. Ours was
  dropped in favour of the Classic-aware entry.
- **Already-present code on both sides.** `HealthService` and
  `DelugeController` had each grown Transmission handling independently, so
  taking upstream's side of those hunks would have produced a duplicate
  `'transmission'` match arm and a second `case 'transmission':`. Resolved to
  the fork's copy after checking the rest of each file for the same symbol.
- **Un-nonced inline scripts.** Upstream still ships `script-src` with
  `'unsafe-inline'`, so its templates carry bare `<script>` tags. Under this
  fork's enforcing nonce policy those are simply not executed — the page
  renders and every scripted behaviour on it silently disappears. Adopting
  upstream's Deluge and Transmission templates therefore required re-applying
  `nonce="{{ csp_nonce() }}"`, and an audit turned up two more that had
  auto-merged into `base.html.twig`: the **Deluge and Transmission sidebar
  badge pollers**. The check that finds them is "an inline `<script>` with
  neither `src=` nor `csp_nonce`"; it now reports zero repo-wide.

Also dropped upstream's `testServicesHealthExpandsOneChipPerInstance`, which
reflects on `DashboardController::servicesHealth` — a method this fork
consolidated into `HealthService::chips()` long ago, so the test would have
failed with a `ReflectionException` rather than a useful assertion.

What the sync brought *in* that the fork wanted: the torrent-page full-reload
guard (which closes the last open item from the cross-page poller fix above),
Classic theme mode, the `deluge.*` translation namespace, the 4+ instance
Radarr/Sonarr sidebar dropdown fix, and PHPUnit 14 test hygiene.

### Bazarr integration (2026-08-29) — [#103](https://github.com/ndandan/Prismarr/issues/103), merged upstream (#109)

New optional [Bazarr](https://www.bazarr.media) subtitle-management
integration, single-instance flat config under `/admin/settings` (URL + API
key, kill switch, Test connection), admin-only, and fails closed like every
other media-client controller.

- **Subtitle-management tab (`/bazarr`)** with Wanted / Movies / Series /
  History sub-views, manual provider search + download per item, and a
  one-click auto-search action.
- **Subtitle-status badges** surfaced wherever a media item is already
  rendered: the Films/Series grids, the global quick-look modal, and global
  search results — so subtitle coverage is visible without opening the
  Bazarr tab.

### Bazarr/library responsiveness — stale-while-revalidate caching (2026-09-02) — merged upstream (#107, #108)

The Bazarr integration above and the pre-existing Radarr/Sonarr library cache both had the same
shape of problem: a slow external refill (Bazarr's `/movies?length=-1`, 4–8 s on 5,382 rows; the
45 s-TTL library payload) sat directly in a user request's critical path, and the Bazarr tab itself
had no cross-request cache at all — 7–12 s on the landing page, 4–8 s on Movies, on *every* load.
Full architecture record and the "as built" deviations from it:
`docs/perf/2026-09-01-optimization-architecture.md`.

- **One shared cache primitive, `App\Service\Cache\StaleWhileRevalidateCache`**, wraps `cache.app`
  with an explicit soft/hard TTL per key: a read past the soft TTL still serves the stale value and
  asks for a refresh; a read past the hard TTL is a true miss. `MediaLibraryCache` (Radarr/Sonarr) and
  the new `BazarrSubtitleIndex` datasets (movie/series tuples, langs, grid cards, most-missing, badge
  counts) are both built on it, so a slow Bazarr or *arr fetch no longer blocks the request that
  triggered it — it renders from whatever's cached (or a muted "pending" badge state on a genuine cold
  start) while the refill runs out-of-band.
- **Refreshes run in the existing `messenger-worker` s6 service**, previously-dormant plumbing:
  `App\Message\RefreshCacheKey` is dispatched to the `async` transport (routed in `messenger.yaml`)
  and picked up by `App\MessageHandler\RefreshCacheKeyHandler`, which hands it to whichever
  `App\Service\Cache\CacheRefresherInterface` (`BazarrIndexRefresher` / `MediaLibraryRefresher`)
  supports that key. A cache-level coalescing marker keeps concurrent requests from queuing duplicate
  refreshes. The consumer's `--memory-limit` is raised 256M → 512M (a 5,382-row Bazarr decode peaks
  around 120–180 MB; at 256M the consumer would recycle after nearly every refresh).
- **The subtitle-status badge gains a `pending` state**, visually distinct from "nothing missing" —
  needed because a hard cache miss (e.g. right after a deploy, before any refresh has run) is
  otherwise indistinguishable from a genuinely clean item. A subtitle download or auto-search still
  patches that item's own badge immediately, independent of the background refresh cycle.
- **The Bazarr tab (`/bazarr`, `/bazarr/movies`, `/bazarr/series`) is now one Turbo Frame shell**: the
  header and pill navigation render once, and switching views swaps only the framed content against
  the same cache the badges read, instead of three separate full-page loads each re-fetching Bazarr's
  entire wanted lists.
- **Global search (`Ctrl+K`) got the same treatment as the library cache**: its per-request title
  index is pre-normalized once per 60 s cache window instead of re-transliterating every title (and
  again inside the sort comparator) on every keystroke.

**Files**: `symfony/src/Service/Cache/` (new — `StaleWhileRevalidateCache`,
`CacheRefresherInterface`, `BazarrIndexRefresher`, `MediaLibraryRefresher`), `symfony/src/Message/`
and `symfony/src/MessageHandler/` (new — both upstream-neutral namespaces),
`symfony/config/packages/messenger.yaml` (one routing entry), `docker/frankenphp/s6/messenger-worker/run`
(memory-limit bump), plus surgical edits to `BazarrSubtitleIndex`, `BazarrController`,
`MediaController`, `DashboardController`, `MediaLibraryCache` and the Bazarr templates. No upstream
file, service, route or public method was renamed or moved — every new class lives in a namespace
upstream doesn't use, and every touched shared file (`MediaController`, `DashboardController`,
`MediaLibraryCache`, `_subtitle_badge.html.twig`, `_quicklook_body.html.twig`) kept its existing
public surface.

### Wokeometer integration (2026-09-29)

New optional [Wokeometer](https://wokeometer.app) integration: a score out of
10, a one-line summary and a link to the full analysis for any title in the
Wokeometer catalog (library items, Discover, dashboard), in the global
quick-look, the Films/Series modals and the Discover modal. Full user-facing documentation: [`docs/wokeometer.md`](wokeometer.md).

The design constraint is cost. The Wokeometer API is prepaid and bills one
credit ($0.05) per request, including empty pages, so **opening a media detail
view makes zero API calls**. This is not a free integration: on the first live
install the initial full sync took **279 requests (about $14)** for 13,916
titles, and the automatic monthly incremental sync then costs roughly 2-60
requests ($0.10-$3) depending on how much the catalog changed. The catalog is mirrored into a local SQLite table
and every lookup is a single indexed read on `(tmdb_id, media_type)`.

- **Sync runs only in the messenger worker.** The `messenger-worker` s6
  service now consumes `async scheduler_wokeometer`; a Symfony Scheduler
  provider (`#[AsSchedule('wokeometer')]`, `#hourly` cron) fires a tick that
  only checks the database for due-ness and queues `SyncWokeometerCatalog` to
  `async` (the handler is bound to `fromTransport: 'async'` and re-checks
  due-ness when it consumes a scheduled start). Due-ness (30 days since the
  last success) lives in SQLite, so a container that was down simply syncs on
  its next tick. Single-consumer contract: no second `messenger:consume async`.
- **Manual initial full sync, then automatic monthly incremental**
  (`updated_since` = last run start minus a 48 h overlap): about 180-220
  requests (roughly $9-11) for the first sync — started only by **Sync now**;
  saving a key never bills — and about 2-60 for a month's changes. Runs are
  chunked (8 pages, 1.2 s pacing), keyed with persisted `Idempotency-Key`s so a
  retried page is replayed free within Wokeometer's 24 h idempotency window,
  guarded by a compare-and-set lock (30 min stale takeover; resume-vs-fresh
  decided inside the CAS; every run write owner-checked) in the single-row
  `wokeometer_sync_state` table, capped at 600 requests per run, and
  resumable: a failed run keeps its cursor and the stop's backoff
  (transient/10×429/409/disabled mid-run 1 h, internal error 6 h,
  auth/forbidden/out of credits 24 h, invalid 7 d) decides when the schedule
  retries it. Runaway stops (`request_cap`, and `halted` for a cursor that did
  not advance or an unreadable run phase) discard the position and **pause
  automatic sync** until a manual **Sync now** (which confirms first). A manual
  **Sync now** bypasses and clears the backoff; **Full resync** always starts
  over. Deletion sweep after a full run is per media type and skips a phase
  that returned nothing.
- **TMDb-only matching, no fuzzy fallback.** List rows carry no `tmdb_id`, so it
  is derived from `external_source = tmdb` + a numeric `external_id`; series
  match only series-level rows; season rows are stored but never matched.
- **Stored minimally on purpose:** ids, type, title, release date, score,
  TL;DR, slug, timestamps. No poster, overview or audience data (Wokeometer's
  terms forbid redistributing third-party media data). Attribution is a
  "Wokeometer" label, a link to the public page and an "automated assessment"
  disclaimer.
- **Not a probed service.** It is deliberately absent from `HealthService`
  (toggles, colors, chips), the sidebar and the route guard, and has no Test
  button — each of those would spend credits. Settings gets a standalone card
  under a new "Metadata enrichment" group with the API key (empty = unchanged,
  excluded from export), an enable toggle, an automatic-sync toggle, live
  stats and the two sync buttons; the key is kept out of
  `AdminSettingsController::FIELDS`.
- **Guards:** a registration guard test (routing, the not-a-health-service
  rules, card/attribution/icon presence, schedule attribute), an EN/FR
  translation-parity test, the s6 consume-line guard and a source guard that
  the lookup path contains no HTTP client.

**Files**: `symfony/src/Service/Wokeometer/` (new), `symfony/src/Service/Media/WokeometerClient.php`,
`symfony/src/Repository/Media/Wokeometer*Repository.php`, `symfony/src/Entity/Media/Wokeometer*.php`,
`symfony/src/Message/`, `symfony/src/MessageHandler/`, `symfony/src/Scheduler/` (all new),
`symfony/src/Controller/WokeometerController.php` (new), one migration, plus surgical edits to
`AdminSettingsController`, `DashboardController`, `TmdbController::detail`, the settings, films, series,
Discover and quick-look templates, `messenger.yaml` and `docker/frankenphp/s6/messenger-worker/run`.

### Upstream Beta 1.3.0 sync (2026-10-12)

Upstream merged every open contribution PR from this fork — 21 in all, waves
three to five: #90–#102, #104, #105, #107–#109, #111, #113 and #121 — and
released them as **Beta 1.3.0** together with its own rework. It merged them
through integration branches, so the code is upstream but not under this
fork's commit SHAs; syncing back meant resolving ~99 conflicting files, half of
them the same file added on both sides.

**Direction: follow upstream's redesigns** wherever the two overlapped, and
re-wire the fork-only features onto them:

- **Discover → upstream's Search page** (one box for movies, series and
  people, typo-tolerant with "did you mean", best-match card). The fork's
  Wokeometer block was re-added to its detail modal.
- **Setup → upstream's two steps** (language + admin account). The fork's
  multi-step wizard templates were removed; services are added afterwards.
- **Settings → upstream's Services list** (grouped, collapsible rows with live
  status, Test, Remove and the per-service switch). Unraid, UniFi and Houndarr
  became rows in it (a `checkbox` field type was added for their skip-TLS
  toggles); the Wokeometer card stays a block of its own below it.
- **One service list for health.** Upstream's `HealthCatalog` is now the single
  flat-service list behind the topbar, the API and the dashboard; the fork's
  Houndarr, Unraid and UniFi were added to it, with Unraid/UniFi marked
  admin-only. `HealthService::chips()` keeps the fork's concurrent probe sweep.
- **Came along from upstream:** the Tracearr activity page, the Emby
  now-playing widget, the Transmission dashboard widget, official service
  logos, base-path-aware URLs and the bulk-delete fix.

**Kept from the fork** on the files both sides touched, because upstream's
copies would have regressed them:

- **The 30 s library budget.** Upstream's copy of the shared-cache refill paths
  (Bazarr poster resolver, dashboard library widgets) had dropped
  `LIBRARY_TIMEOUT`, which would have reopened the 2026-08-28 "large library
  marked unreachable" regression. For the files added on both sides the
  fork's copy was taken and only upstream's real changes (`BASE_PATH` URL
  prefixes) ported onto it.
- **Template escaping on the Search page.** Upstream's detail modal still
  spliced ~17 TMDb strings (alternative titles, reviews, provider and company
  names, video keys, external links) into HTML unescaped — the same sinks the
  fork closed on Discover in July. `TemplateEscapingGuardTest` caught every one
  of them; the fixes were re-applied (`escHtml()` / `encodeURI()` /
  `encodeURIComponent()`, and a quote-safe `escHtml`).
- **The enforcing nonce CSP.** Upstream's new inline scripts (Search,
  Tracearr, the Emby quick-look) got `nonce="{{ csp_nonce() }}"`; the repo-wide
  "inline `<script>` with neither `src=` nor a nonce" check reports zero.
- PHPStan (pinned to 2.2.7 / phpstan-symfony 2.0.20 — 2.3.x rules invalidate
  the baseline; upstream's new Search/Tracearr code is baselined like other
  upstream-origin code), `SafeUrl`, the em-dash date filters, floating
  episode air dates and the client-side date patterns.

**Found on `:beta`, not by the suite:** the Services list still uses upstream's
`.secret-wrapper` / `.secret-toggle` markup, whose CSS the fork had removed when
its own cards moved to `forms.secret_input` — so every API-key field showed its
show/hide button as a loose box underneath. Restoring upstream's CSS fixed it.

**A test-harness trap worth keeping:** running PHPUnit in the dev container
over the Windows bind mount silently skips ~37 test classes (1,777 tests
locally vs 2,044 in CI). The local run was green while CI failed on seven
tests; the reliable local run copies the tree into the container's own
filesystem first. Final gate: PHP lint, Twig lint, container lint, PHPStan 0
and **2,042 / 2,042** tests, CI green, live-verified on `:beta`.

### Seerr issues page (2026-11-04) — [#133](https://github.com/Shoshuo/Prismarr/issues/133), upstream PR [#134](https://github.com/Shoshuo/Prismarr/pull/134) open

A read-only **Issues** page next to Requests (merge `4ce53be`): Seerr's
`/api/v1/issue` list with Open / Resolved / All filters, newest /
last-modified sort and a `/issue/count` totals row. Each card shows the title
(quick-look on click), type, status, season/episode, the reporter's
description and reply count, with an "Open in Seerr" link for anything that
writes. The dashboard's Requests card gains an "N open issues reported" row,
hidden when nothing is open or Seerr doesn't answer. Admin-only like the rest
of the Seerr pages; EN + FR.

---

### Code-review remediation, review 2026-11-06 (2026-11-07) — branch `fix/review-2026-11-06`, live-checked on `:beta` and merged to `main` the same day

The sixth review and the first whole-codebase pass (11 finder + 5 verifier
subagents reading upstream Radarr/Sonarr/Prowlarr source for the API
contracts). 133 raw findings, 7 HIGH confirmed, everything in the report's
section 8 order fixed on one branch, one commit per section. The CHANGELOG's
`[Unreleased]` Security / Fixed / Performance entries carry the user-facing
wording; this is the fork-vs-upstream view.

- **Upstream-origin bugs fixed here (PR candidates, all in the CHANGELOG):**
  Sonarr library import without `path`; collection monitor toggle wiping the
  collection (PUT `{monitored}` only); Radarr queue Import handed a folder and
  deleting the queue item regardless; the hardcoded language list with 7 wrong
  ids (now `/api/v3/language` per instance) and the series "Save all" dirty
  rows; no `moveFiles` on path edits; write helpers opening the breaker on a
  slow-but-connected call; Turbo snapshot `dataset.init` markers killing the
  search box and sidebar toggle after Back/Forward; the qBittorrent route guard
  requiring a username (#10 proxies); `TRUSTED_PROXIES` resolved once per
  FrankenPHP worker; settings import keeping secrets across a host change and
  accepting any key; `parse_url` host concatenated into the CSP origin; the
  route guard and instance binder running before the firewall; the remaining
  innerHTML sinks; outage-as-empty on every download-client JSON route;
  date-only values compared as UTC instants on the dashboard, charts and iCal;
  the settings-save `cache.app->clear()` wiping every SWR dataset; Discover
  fetching full libraries per request; TMDb without a breaker; Seerr
  create-user, edit-modal server and logs cap; Prowlarr toggle without
  `forceSave`; `make lint` never failing; the 13 English strings in the FR
  catalogue the review listed by line.
- **Fork-only fixes:** dashboard layout Save un-hiding sections, the Prowlarr
  Enabled/Disabled filter (`.is-on` removed in 1064a50), the Houndarr widget
  memo wiped by `reset()`, Wokeometer cursor/watermark/auto-sync edge cases,
  the Seerr issues title cache, the UniFi chart labels in the display zone.
- **New seams and helpers:** `exec()` cURL seam in Radarr, Sonarr, Prowlarr,
  Jellyseerr, TMDb and qBittorrent (postAction and the read path) clients,
  mirroring Bazarr's;
  `ApiClientErrorTrait::clientFailed()`; `App\Util\CalendarDay`;
  `TrustedProxiesSubscriber`; the `cache.swr` pool;
  `RadarrClient::manualImportFromQueueItem()`; `ServiceRouteGuardSubscriber::serviceIdForRoute()`.
- **Live check on `:beta` (2026-11-07, the image from `e44b32e`):** the
  Deluge page refreshes on its own (four list fetches in ten seconds); a
  single-movie Refresh & scan ran to "Refresh complete!" (the completed path
  of the rewritten command banners; the stalled path has node-only evidence);
  the language endpoint returns no pseudo-languages (proof the new build is
  running); the Radarr queue was empty, so the multi-file Import stays
  unchecked; two Bazarr manual subtitle downloads landed (Bazarr history) but
  that movie's profile wants a forced track, so Bazarr's own status and the
  badge rightly did not change — the two-pool unit test remains the evidence
  for the per-item patch. One real bug: the series quick-look showed the UTC
  day for an evening broadcast (Treasure Island, 03:00 UTC → "Nov 9" with
  America/Chicago set; the dashboard calendar said Sunday the 8th). Twig's
  `default` filter treats `false` as empty, so `d.floating|default(true)`
  floated every chip; the final-review test checked the controller flag and
  the guard checked the expression, nothing rendered the day. Fixed in
  `d8673a8` with `(d.floating ?? true)`, a render test that pins the day in the
  display zone, and a hygiene guard that refuses `|default(true)` in any
  template.
- **Tests (+234 over the pre-review 2,224; suite 2,458 / 9,609 assertions):** anonymous sweep of every route +
  form-login/throttle/logout (`AuthBoundaryTest`), the POST route table of the
  nine integration controllers anonymous/cross-site/same-origin
  (`WriteRouteTableTest`), wire-contract tests through the new seams, EN/FR
  catalogue parity + literal-key existence, a `ResetInterface` sweep over
  every service, `failOnSkipped`/`failOnIncomplete`, a DNS stub and cache-pool
  reset in `AbstractWebTestCase`, and guard tests for every JS-shape fix.
- **Final whole-branch review (fresh reviewer, read-only):** one Critical
  (the Deluge page stopped auto-refreshing after its first fetch — the
  in-flight guard was ported without its sequence counter), six Important
  (quick-look episode chips floated UTC instants, the ResetInterface sweep
  missed indirect implementers, a poll cap relabelled as failure, an
  undocumented Seerr breaker change, a baseline count raised for new code,
  one unescaped banner) — all fixed with a failing test first before the
  push; nine minors ledgered, then fixed the same day in a second pass
  (`7fdecd5`, each with a failing test first): pseudo-languages (Any /
  Original / Unknown) left out of the language pickers; the single-file
  Sonarr update keeps the stored languages when none are sent; bulk series
  search runs its commands ten at a time through `ConcurrentCurl`; the
  qBittorrent read path goes through the `exec()` seam (a read-side contract
  test closes TQ-3); the write-route table also reports a 500 on an empty
  body (none found); a failed post-import queue re-read shows the row as
  unconfirmed instead of a spinner that never ends; internationalised
  hostnames are accepted as punycode by the URL guard and the CSP; the
  Bazarr patch journal moved into the dataset pool. That last one uncovered
  an HC-1 regression of this branch: `patchPooledMap()` read the SWR
  envelope from `cache.app` after the datasets had moved to `cache.swr`, so
  the per-item badge update after a subtitle action silently skipped
  (self-healed at the next bulk refresh; never released) — fixed with a
  two-pool test. The inline-JS helpers the guards grep for (`cmdState()` on
  the three media pages, `refreshData()` on the three torrent pages) were
  also executed under node with stubbed fetch/timers: 18 behaviour checks,
  not committed (CI has no node).
- **Traps recorded:** Symfony tracks subscriber *signatures*, not
  `getSubscribedEvents()` bodies — a changed listener priority needs
  `rm -rf var/cache/<env>` on a bind-mounted test container (the anonymous
  sweep caught the §2 fix not being live); an in-memory test cache pool
  cannot replace the filesystem pools because the test kernel reboots between
  requests; PHPUnit 13 with `--filter 'A|B|C' tests` silently left 39 of 150
  matching tests unrun — run test classes per file.
- **Deferred (LOW, ledgered):** a token-authenticated iCal feed, UTC-day
  handling in the remaining widgets, the UniFi readers' TTL memos under worker
  mode, dashboard "outage vs empty" rendering, torrent add-URL validators.
  All but the iCal feed were fixed on 2026-11-07 — see the next entry.

### Review 2026-11-06 deferred batch (2026-11-07) — branch `fix/review-p2-deferred`

Four of the five LOW items the remediation deferred, one commit each, every
fix proven red on the old code first:

- **UniFi reader memos (FF-1).** The Live, Infra, History and Map readers
  kept their TTL memo on the instance, which the services_resetter (or a
  fresh request) wiped, so each 10 s poll refetched the 300 s config
  endpoints and the history reports. `UnifiReadCache` keeps it in
  `cache.app`, keyed by `UnifiFetcher::cacheIdentity()` (console URL + site +
  key, the key `overview()` already used). Freshness is decided by the
  reader's clock, so the `nowOffset` tests still drive the TTLs. The Spark
  reader stays per-request by design.
- **Dashboard outage vs empty (C1 remnant).** `widgetUpcoming` answers 502
  when every Radarr/Sonarr instance failed the calendar call and
  `widgetRequests` when Seerr's pending-requests call failed; the dashboard
  JS already shows "failed to load" + Retry for a non-OK fragment.
- **UTC day in client-side dates (MT-11).** Seven `.substring(0, 10)` cuts
  of an ISO timestamp (series history overlays, Seerr requests and user
  profile) use `window._prismarrFmtDate(new Date(x))`; a hygiene guard
  refuses the pattern in any template.
- **Add-URL guard and NZB upload (DC-10).** The three torrent validators
  also run `HealthService::urlBlockedReason()` (decimal/hex IPv4, IPv4-mapped
  IPv6, trailing dot, DNS names to 169.254.169.254); Usenet add-file requires
  a valid `.nzb`/`.gz` upload — an upload PHP refused used to crash it (500).
- **Still deferred:** the token-authenticated iCal feed (new auth surface).

### Seerr avatars for Plex users (2026-11-07) — branch `fix/seerr-avatar-urls`

Found in the live check of the batch above. Seerr hands Plex-backed users an
absolute plex.tv avatar, and the requests, users and user-profile pages glued
the Seerr URL in front of every avatar (`http://seerr:5055https://plex.tv/…`),
so those avatars came up blank — no photo and no placeholder. The issues
page's rule now lives in `SeerrAvatarExtension::resolve()` (Twig
`seerr_avatar()`), with an inline `seerrAvatar()` twin in the two pages that
build avatars in JS: a Seerr path resolves against the Seerr URL, anything
absolute is '' and shows the placeholder (CSP img-src allows the Seerr origin,
not plex.tv). A hygiene guard refuses `service_url` concatenation in the Seerr
templates; `tests/js/seerr-avatar.test.mjs` runs both JS copies.

### JavaScript behaviour tests in `make check` (2026-11-07)

PHPUnit executes no JavaScript, so the review's worst finding — the Deluge
auto-refresh dead on a missing `refreshSeq` declaration — was invisible to
CI and caught only by a reviewer. The 18 scratch node checks are now a
committed suite, `symfony/tests/js/` (49 cases on Node's built-in
`node:test`, no npm dependencies): `cmdState()` on the films, missing-films
and series pages, and `refreshData()` on the Deluge, qBittorrent and
Transmission pages.

- **The tests read the templates, not a copy.** `support/template-script.mjs`
  slices each helper out of the live Twig file (from a start marker to the
  brace-matched end of the function) and runs it in a `node:vm` sandbox with
  stubbed `fetch`. A renamed marker, or Twig syntax inside the slice, fails
  the suite instead of skipping it. The templates are untouched: the helpers
  went upstream inline (wave 6), and moving them into asset modules would
  have made the fork diverge in those files.
- **`make test-js`** runs the suite in a throwaway `node:22-alpine`
  container (the host needs Docker only) and is part of `make check`, so CI
  runs it with no workflow logic change.
- **Proven red:** deleting `var refreshSeq = 0;` from the Deluge template
  fails all 8 Deluge cases; dropping `'orphaned'` from the films terminal
  states fails that page's terminal-state case.

### Migration upgrade test (2026-11-07)

Every PHPUnit test builds its schema from the entities with `SchemaTool`,
while every real install builds it by running the migrations
(`init.sh` runs `doctrine:migrations:migrate` on each boot). Nothing proved
the two agree, or that an older install's data survives an upgrade.
`tests/Migration/MigrationUpgradeTest.php` runs the real migrations against
its own SQLite file:

- **Fresh install matches the mapping:** after all migrations, every entity
  table has each mapped column with the same nullability and declared type,
  every named index and unique constraint, and no NOT NULL column the ORM
  does not know about. Column-level on purpose — on SQLite the comparator
  reports table rebuilds for identical DDL, and the Messenger table is
  created at runtime, so "schema diff is empty" can never pass.
- **Upgrade from v1.0 keeps data:** seeds a v1.0.0 database (user,
  watchlist, the four legacy Radarr/Sonarr settings), adds an avatar at the
  v1.0.x schema, migrates to latest, and asserts the rows survive, the
  legacy settings became `radarr-1` / `sonarr-1` instances (empty API key →
  NULL) and only those four settings were deleted.
- **Reboot runs nothing** at latest; a v1.0 install with an empty Radarr URL
  gets no instance.
- **Proven red:** an entity column with no migration ("column missing"), a
  broken v1.1.0 slug ("instances differ"), a migrated column made NOT NULL
  ("nullability differs"), a plain index made UNIQUE, and a migration that
  blanks setting values each fail it. The last two passed the first version
  of the test (uniqueness was only checked one way; settings were compared
  by name) and were closed in review.
- **Fidelity:** every migration file is byte-identical to what each release
  tag (v1.0.0 → v1.3.0) shipped, and `doctrine/migrations` has been 3.9.6
  since v1.0.0, so replaying them reproduces a real install's schema and
  `doctrine_migration_versions` table.
- **Not covered:** booting a new image over an existing data volume
  (`init.sh`, file ownership, env), column defaults, foreign keys (no entity
  has an association yet), and data-transforming migrations added later —
  each needs its own seeded case.

### "Ends at" on live Plex session cards (2026-11-10)

From a review of Tautulli 2.19.0/2.19.1 against Prismarr's Tautulli calls (no
breakage found: Prismarr sends the API key as `?apikey=` to `/api/v2`, which
the new header and no-password rules leave alone, and the image proxy only
ever receives `/library/metadata/…` paths). Tautulli renamed its activity
cards' ETA to "Ends At"; Prismarr's cards had only a progress bar. The shared
session card (dashboard widget, Plex Activity page, Tracearr page) now shows
"Ends at 21:42" in the display time zone and clock format. Tautulli sessions
compute it as `stream_duration − view_offset` (falling back to `duration`),
Tracearr sessions as `durationMs − progressMs`; live TV and sessions without a
position show nothing. The card re-renders on each poll, so a paused stream's
time moves forward the way Tautulli's does. Tests pin the normalizers and the
rendered card. Emby sessions use a separate card and are unchanged.

### UniFi history on Network 11.x (2026-11-12) — branch `fix/unifi-11-stats-engine`

UniFi Network 11.0 replaced its statistics engine and cleared history. On a
live 11.0.99 console every classic `stat/report` query (`hourly.site`,
`5minutes.site`, `daily.site`, `hourly.gw`, `archive.speedtest`,
`5minutes.user`) answers `rc: ok` with **zero rows**, so the `/unifi` 7-day
traffic and speedtest panels and the dashboard widget's 24 h graph went blank.
The data moved to the v2 API: `GET …/v2/api/site/<site>/aggregated-dashboard?historySeconds=N`,
narrowed with `&widgets=wan_activity[,speed_test]` (28 KB / 83 ms instead of
187 KB / 536 ms for 7 days; the un-narrowed 24 h payload is 598 KB / 2.6 s).
`UnifiFetcher::fetchV2()` adds the v2 GET (no ok-envelope there, same memo
and transport-failure semantics), and the pure `WanActivity` mapper turns
`wan_activity.total_activity.history` into the existing `{ts, downBytes,
upBytes}` series. Probe facts it encodes: `avg_*_rate_bps` is bytes/s despite
the name (points × bucket length summed exactly to the summary's `rx_bytes`);
7 d is hourly and 24 h is 5-minute (rolled up to hours for the widget);
buckets with no sample (before the migration, the one in progress) are
trimmed from the ends. Both `UnifiHistoryReader` and `UnifiClient::overview()`
still ask the classic report first and fall back only when it comes back
empty, so pre-11 consoles are unchanged. The speedtest panel shrinks to the
latest run, which is all v2 exposes (`speed_test.data` is one run per WAN).
Marking `request()`/`transportFailed()` `@phpstan-impure` also retired one
baseline entry.

**Topology sparkline follow-up (2026-11-12, branch `fix/unifi-11-client-spark`).**
`5minutes.user` is empty on 11.x too. `v2/…/clients/history` turned out to be
a fixed list of recently-offline clients (it ignores `macs` and
`historySeconds`); the source 11.0.99's own web app uses was found in its JS
bundle: `POST v2/…/app-traffic-rate?start=<ms>&end=<ms>&includeUnidentified=true`
with body `{client_macs: [mac]}` (seconds return an empty list). It returns
5-minute points with `rx_byte-r` / `tx_byte-r` in bytes/s over
`interval_seconds` ((rx + tx) × interval matched `total_bytes` exactly), and its
direction is the client's own (tx is what the client sent), the opposite of
`5minutes.user`'s AP-side naming. `UnifiSparkReader` falls back to it when the
classic report is empty; `fetchV2()` gained an optional POST body (never
memoised, like `fetch()`).

### Upstream release sweep: two latent bugs (2026-11-20) — branch `fix/qbit-stopped-seerr-sync`, upstream PR [#143](https://github.com/Shoshuo/Prismarr/pull/143) open

A sweep of every integration's recent releases (Radarr 7, Sonarr 4/5 beta,
Prowlarr 3, Bazarr 1.6, qBittorrent 5.3, Seerr 3.5, Tracearr 3.2, Unraid 7.4
and others) found nothing Prismarr calls broken, but turned up three bugs that
predate the updates:

- **qBittorrent "add paused" was ignored on 5.x.** qBittorrent 5.0 renamed the
  `/torrents/add` field `paused` to `stopped` and 5.x reads only `stopped`
  (`torrentscontroller.cpp`, release-5.3.0). Both add paths now send both
  fields. The multipart `.torrent` upload moved onto the `exec()` test seam,
  which dropped one PHPStan baseline entry.
- **`.torrent` uploads reported failure on qBittorrent 5.2+.** WebAPI 2.14
  answers a JSON summary (`{"added_torrent_ids":[…],"failure_count":0}`)
  instead of `Ok.`, and the client treated any body containing "fail" as a
  refusal. Only a body starting with `Fails.` (≤ 5.1) is one now. Found by a
  live check against a throwaway qBittorrent 5.3.0 container.
- **Seerr's Jellyfin library sync never scanned.** `POST
  /settings/jellyfin/sync` only starts the scanner when the body carries
  `start`; Prismarr sent an empty body and got a status reply. It now sends
  `{"start": true}` (verified from Seerr's source; the owner runs no Jellyfin).

### Integration upgrades from the release sweep (2026-11-21) — batches 1–3

Built in three batch branches, each live-checked on `:beta` before merging
(`e71adf2`, `f2fd116`, `c82aee3`).

- **Radarr 7 track lists** (film detail, technical card). Radarr 7 reports
  every track (`audioStreams[]` / `subtitleStreams[]`) and marks the flat
  `audioCodec` / `subtitles` fields obsolete. Audio tracks list one per line
  ("English AC3 5.1"), subtitle tracks as language chips with the F / HI
  markers the Bazarr chips use, duplicates merged ("Chinese ×2"); past 3 audio
  or 8 subtitle entries the rest fold into a native `<details>` "+N more".
  ISO 639-2 codes are named with `Intl.DisplayNames`; Radarr 6 keeps the old
  single lines.
- **Usenet Retry.** Failed rows on the Usenet history page and the downloads
  page's history preview get a Retry button (`POST
  /usenet/{client}/history/{id}/retry`): SABnzbd `mode=retry`, NZBGet
  `HistoryRetryFailed`.
- **Seerr blocklist page** (`/jellyseerr/blocklist`): title search, All /
  Manual / From-tags filter, 25 per page and a confirmed Remove. Seerr rejects
  `DELETE /blocklist/{tmdbId}` without `?mediaType=`, and removing also drops
  Seerr's media record.
- **Prowlarr search pickers.** Indexer and category pickers on the search box;
  the category list is Prowlarr's standard tree, or the chosen indexer's own
  tree including custom ids ≥ 100000. Categories go out as repeated
  `categories=` keys.
- **Bazarr subtitle tools.** The subtitle modal lists the item's external files
  and embedded tracks with the tools Bazarr can run on each: Sync (external
  file), Translate into one of the item's other missing languages, Extract
  (embedded track; Bazarr 1.6 exposes its id). They go through `PATCH
  /api/subtitles` and run as Bazarr jobs; Bazarr's refusals (image-based track,
  file error, path mapping, translation failure) come back as specific
  messages. The live check caught Translate offering English → English for an
  English subtitle with "English forced" missing; targets now exclude the
  subtitle's own language.
- **Bazarr jobs chip.** "1 running · 2 queued · 40%" next to the Bazarr nav
  from Bazarr 1.6's `/api/system/jobs`, polled every 5 s while visible, hidden
  when idle, stopped for good on Bazarr < 1.6.
- **Bazarr health badge.** Bazarr's own health issues (`/api/system/health`:
  inaccessible root folders, broken language profiles, no profile) as a
  "⚠ N issues" badge in the Bazarr nav that opens the list. Read once per
  page, hidden when healthy. Prismarr's dashboard health chip stays ping-only
  for every service; Radarr/Sonarr/Prowlarr issues also live on their own pages.
- **Seerr "Completed" card** from Seerr v3's `/request/count`, shown only when
  Seerr reports it. It is kept off the Available filter on purpose: the count
  includes requests whose media was deleted since, so it would not match that
  list.
- **Tracearr open violations.** An "Open violations" card on the Tracearr page
  with the 10 newest unacknowledged violations from the v2 public API
  (`/violations`): severity, rule, user, server, time; hidden on a Tracearr
  without v2. The Users list shows each user's violation count from v1's
  `totalViolations`. Display names needed no change: v1 `/users` already sends
  the identity name as `displayName`. Tracearr is not configured on the test
  deployment, so this one is covered by tests only.

Two template traps surfaced along the way: the app ships inline-SVG icons
(`_icons.html.twig`), not the Tabler icon font, so `<i class="ti …">` renders
empty (render tests now pin the SVG); and a popover anchored to a badge near
the right edge must flip leftwards (the Bazarr health list measures itself on
open).

### Review 2026-11-21: the five MEDIUM findings — branch `fix/review-2026-11-21`

A review of the 39 commits since the 2026-11-06 pass (report in
`docs/superpowers/reviews/2026-11-21-code-review.md`, gitignored) found no
HIGH and five MEDIUM defects, all in the batches above or the 2026-11-07
deferred batch. Each has a regression test that failed first.

- **Bazarr subtitle actions** (`BazarrClient::subtitleAction`). Bazarr 1.5
  runs sync and translate inside the PATCH request (checked in its v1.5.2
  source). The call now has the provider budget (45 s), so a timeout after
  connecting no longer opens the breaker; `lastErrorTimedOut()` lets the
  route answer `reason: still_running` (504), and the modal shows a warning
  and leaves the button disabled so a second click cannot start the same
  sync twice.
- **UniFi config memo** (`UnifiLiveReader::config`). Since the reader memos
  moved to `cache.app`, a failed `/rest/user` or `/stat/device-basic` was kept
  for the 300 s config TTL. Only a complete answer is stored now.
- **UniFi reader TTLs.** Each TTL equalled its poll cadence, so a poll that
  arrived a few ms early was served the previous poll's data. TTLs are now
  8 / 50 / 280 s against polls of 10 / 60 / 300 s.
- **Seerr blocklist page.** A failed blocklist call (the client returns an
  empty list) now shows the service banner via `clientFailed()`, and a page
  past the end redirects to the last page, as the issues page does.

### Review 2026-11-21: the LOW findings — branch `fix/wokeometer-503-and-review-lows`

Twelve of the sixteen LOW findings, plus the test gaps in the same areas.
Each has a regression test that failed first.

- **qBittorrent add** (L7-L9): non-string `urls` / `category` / `savepath`
  count as absent (was a TypeError); the two French literals go through the
  translator (`qbittorrent.upload.missing_url`); the URL guard splits on
  newlines only, as qBittorrent does.
- **Bazarr** (L2-L5): `apiSubtitleAction` refreshes the movie or series
  (the modal now sends `seriesid`) and the badge counts on success; the
  modal's toast never shows the raw `error`; reasons map 404 → `not_found`
  and 500 / 501 → `path_mapping`, and the dead 502 `translate_failed` is
  gone; `apiJobs` answers `supported: null` (keep polling) when Bazarr is
  unreachable and remembers a 404 for an hour in `cache.app`. The PATCH
  parameters moved into `bzActionParams()` with node:test coverage. The
  modal deliberately does NOT reload its list after a success: Bazarr 1.6
  queues the job and answers at once, so a reload re-enabled the button
  before the file existed (`d3fae2c`, guarded by a JS test).
- **Seerr blocklist** (L15, L19): tag-rule rows show a note instead of
  Remove, and their keywords as "TMDb keywords 12, 48"; a 404 from Seerr's
  DELETE (row removed, no media record) is a success. New tests for a failed
  Remove and for pager links keeping `q` / `filter`.
- **L1**: `PW_SEARCH_INDEXERS` uses `json_encode(JSON_HEX_TAG)`, tested by
  rendering the Prowlarr page with a hostile indexer name.
- **L6**: `widgetHero` passes `upcoming_unreachable`; the hero shows "—".
- **L17**: `ProwlarrController::MAX_SEARCH_CATEGORIES` = 50.
- **Plex "Ends at"**: a render test in Asia/Kathmandu with a 12 h clock
  (fails on a revert to raw `|date('H:i')`, checked).

Left as watch items: L10 (pre-flight URL guard limits, cloud hosts only),
L11 (UniFi hourly dip, cosmetic), L12 (needs a real one-point payload), L13
(Tracearr `pageSize`, unverified), L18 (speculative).

### Wokeometer: oversized pages (2026-11-21)

Wokeometer's developer docs now cap responses at 512 KB: a larger page is a
503 with code `response_too_large`, and an identical retry never succeeds. The
client classified every 503 as `transient`, so the sync retried the page with
the same key 3 times, stopped with `error`, and resumed into the same page
every hour: unbilled, but a run hitting it could never finish.

- `WokeometerClient` returns a new `too_large` outcome for that 503 and takes
  an optional `$limit` (1-50).
- `WokeometerSyncService` asks for the same page with fewer rows
  (`PAGE_LIMIT_STEPS` 50 → 25 → 10 → 5 → 1) on the next page slot, back to 50
  after the page commits. It is not counted as a transient failure, and a page
  still too large at 1 row stops as `invalid` (resumable, automatic sync
  paused). Five tries fit in one 8-page chunk.
- A smaller page is a different query, and reusing an Idempotency-Key for a
  different query is a 409. `pageKey()` derives a UUID-shaped key from the
  persisted key and the limit, so no schema change is needed and a resumed run
  re-asks for the smaller page under the same key: a page billed just before a
  crash replays for free.
- Two FF-4 / FF-5 regression tests from the 2026-11-06 review sat inside the
  `TestableWokeometerSyncService` helper class, so PHPUnit never ran them. They
  are moved into the test class; the FF-5 one now sets up a completed first
  full sync and uses the real `schedule` trigger (a scheduled start before the
  first full sync is refused by design). Each was checked to fail with its fix
  reverted.
- `X-Request-ID` (new in Wokeometer's docs) is kept on `WokeometerPageResult`
  when it is a short header-safe token, logged as `request_id` on failures,
  and appended to a stop's `last_error_message` as `(ID …)` (the message is
  trimmed, never the id, to fit the 255-char cap). No schema change.
- `statusSummary()` adds `reconcileSuggested` (a completed full sync at least
  `RECONCILE_SUGGEST_DAYS` = 90 days old); the card shows a "Last full sync"
  row and a warning hint when it is true. Display only: nothing is billed.

### Gluetun: login, VPN cards, health chip and leak check (2026-12-02) — branch `feat/gluetun-basic-auth`

Upstream's Gluetun integration only showed on the qBittorrent page and only
sent an API key. With SABnzbd and Deluge behind a Gluetun whose control server
uses a username/password role, nothing appeared anywhere.

- **Login.** `gluetun_user` / `gluetun_password` settings (clearable, the
  password treated as a secret) sent as HTTP Basic next to the API key
  (`CURLOPT_USERNAME`/`PASSWORD`, so a `:` survives).
- **Why the dot is red.** `GluetunClient::getSummary()` gains `error`
  (`auth` for 401/403, `unreachable`, `http`), `http` and `port_error`; the
  legacy-path 404 can't mask a unified-path 401. `{"port":0}` (forwarding off)
  is no port, which also fixes a false "Out of sync" on upstream's qBit card.
  The HTTP call moved to a `protected request()` seam for tests.
- **Deluge VPN card** (`/deluge/api/vpn`, `DelugeClient::getListenPort()`):
  IP, location, provider, forwarded port vs Deluge's real listen port, the
  reason line, a leak line. Four stat cards across only from `xl`.
- **Usenet VPN strip** (`/usenet/{client}/api/vpn`): one line on the
  SABnzbd / NZBGet page, shown even above the "client unreachable" banner.
  Shared `vpn_card.*` strings and `_gluetun_reason.html.twig` macros.
- **`VpnHealth`** (new service): one verdict — up / degraded (VPN not
  running) / down / leak. The **leak check** compares the home WAN IP from
  UniFi with Gluetun's IP, the IP Deluge's peers see (`core.get_external_ip`)
  and the public IPv4 SABnzbd looks up (`fullstatus` `publicipv4`), so a
  client not routed through Gluetun is caught. Verdict cached 10 s, client
  IPs 5 min.
- **Health chip**: an admin-only Gluetun chip appended by
  `HealthService::chips()` (not in `HealthCatalog`, which would force a kill
  switch); chips may carry a `note`. **Dashboard**: a `vpn` section with the
  full tile. **Alerts**: `vpnAlerts()` on the topbar health poll toasts on
  VPN down/stopped, leak, back up and port change (sessionStorage baseline).
- **Settings Test button** for Gluetun: `HealthService::diagnose('gluetun')` →
  `VpnHealth::diagnose()` with the typed values (`withOverrides()`), new
  `vpn_stopped` result.
- **Security review fixes:** the typed URL goes through
  `HealthService::urlBlockedReason()` and Test copies don't follow redirects;
  saved secrets are not sent when the typed URL is another origin.

Live-checked on `:beta` (Unraid) after each step. Upstream candidates: the
login, the port-0 fix and the red-dot reasons; the leak check and chip lean
on fork-only pieces (UniFi, dashboard sections).

### Upstream Beta 1.4.0 sync (2026-12-09) — branch `sync/upstream-1.4.0`

Upstream merged all 16 open contribution PRs from this fork (#124–#127, #134,
#135–#143, #145, #146) and released them with its own work as the **1.4.0
beta** (`53922f4`). Most of the 67 conflicting files were those PRs coming back
in the shape they were ported for upstream (no CSP nonce, `curl_exec` seams
instead of `ConcurrentCurl`, no `HostResolver`), so they were resolved to the
fork side. Ported onto it, each with the test upstream shipped:

- **JSON 503 from the route guard** (`9b2c616`): polls and quick actions of a
  disabled, unconfigured or unreachable service get a `503` JSON body with a
  reason code instead of a redirect to a full page and a stray flash.
- **qBittorrent reverse-proxy mode** (#130): the Test probe sends no `Referer`
  (qBit's CSRF check refused the proxy's). The guard was already URL-only here.
- **Prowlarr manual search gets 90 s** (#128); the "slow answer doesn't open
  the breaker" half was already on the fork.
- **Tracearr episode sessions** on the activity widget (#123).
- **Italian** (#120): catalog, locale switch, settings options, tests.

Also picked up: the **qBittorrent VPN card's red-dot reasons**, which had only
ever been on the `pr/gluetun-login` branch for upstream PR #145.

**Upstream-shaped twins stay fork-side.** Upstream's `HealthService::diagnoseGluetun()`
and `urlShapeReason()` are its ports of the fork's `VpnHealth::diagnose()` and
the `HostResolver`-backed `urlBlockedReason()`, so the fork keeps its own.
Upstream's `tests/Service/HealthServiceGluetunTest.php` was deleted here (its
cases live in `VpnHealthTest`): when a later sync shows it as a modify/delete
conflict, keep it deleted and port any new case into `VpnHealthTest`.

**Italian for the fork's own strings.** The fork's English catalog has 338
keys upstream's Italian lacks (UniFi, Unraid, Wokeometer, the VPN leak check,
the Seerr blocklist, Bazarr actions …), plus 8 upstream keys whose English the
fork rewrote (the Updates page, among others). Their Italian lives in
`symfony/translations/fork/messages+intl-icu.it.yaml`; upstream's `it.yaml`
stays byte-identical so later syncs merge it cleanly. `translation.yaml` makes
`translations/fork` the translator `default_path`, which Symfony loads last, so
the fork file wins where both define a key. `ItalianTranslationTest` checks
key parity across both files and pins the list of overrides.

The fork's own `[1.3.0]` changelog section had collected fork-only entries;
those now sit under `[Unreleased]`, and every released section matches
upstream's. Final gate: PHP/Twig/container lint, PHPStan 0, JS tests and
**2,861** PHPUnit tests.

### Fix sweep sent upstream (2026-12-10) — PRs [#151](https://github.com/Shoshuo/Prismarr/pull/151), [#152](https://github.com/Shoshuo/Prismarr/pull/152); issues [#153](https://github.com/Shoshuo/Prismarr/issues/153), [#154](https://github.com/Shoshuo/Prismarr/issues/154)

After the 1.4.0 sync, every fork bug fix was checked against upstream's
code. Of 117 fix commits in `symfony/src`, 57 were already upstream in some
form, 43 touch fork-only code, 2 are already in the wave-7 PRs (#149, #150),
and 15 were still needed. Nine template-only escaping fixes were checked too.
The report is in `.superpowers/sdd/2026-12-10-fix-sweep.md` (git-ignored).
What went upstream:

- **#151, escaping in the inline-JS pages (security).** Upstream's Seerr
  Requests/Users pages, the calendar views, the Discover modal, Explorer, the
  Series health banner and the Prowlarr form pages still spliced third-party
  strings into `innerHTML` and attributes. Its CSP allows `'unsafe-inline'`,
  so an injected handler runs; a Seerr user's display name reached the
  admin's session. This ports `7a0da46`, `965b555`, `c80561a`, `082ed4c`,
  `e0ac984`, `1bb8c79`, `f94df58` and part of `05e5aea`, plus the shared
  `window.escCssUrl` and the escaping guard tests. Templates only. It
  overlaps #149 on the Seerr avatar lines: whichever merges second needs
  `escCssUrl(seerrAvatar(…))`.
- **#152, backend fixes.** Ten small fixes, one commit each:
  - the SSRF guard's DNS cache (`HostResolver`, `1d75690`): this is the first
    time `HostResolver` goes upstream;
  - stored-timezone validation, em-dash date filters, and floating episode air
    dates (the template half of `e24760f`);
  - the Seerr request-title cache (MS-4 of `927a331`);
  - a partial Ctrl+K index kept 5 s, not 60;
  - a failed GitHub releases fetch cached for 2 minutes;
  - the "1 season" plural;
  - the async films-warnings format;
  - Gluetun/Tautulli failures logged as warnings.

  Three tests were new for upstream: the air-date guard, the plural, and the
  releases failure cache (through a now-protected `fetchFromGithub()`).
- **#153 and #154, filed as issues, not PRs.** These are a dashboard outage
  that renders as an empty week (fork `732f3ac`, the hero dash of `63a4368`,
  `c646349`) and charts left blank on Turbo visits (`7882c64`). Both fixes are
  mostly dashboard/page JS, which upstream's 2.0 React rewrite replaces, so
  the issues describe the bug and offer a PR.

Both PRs are based on upstream `main`, not stacked on #148–#150. Fork CI
passed on both: 1,700 and 1,649 tests on upstream's code. Still to send: the
qBittorrent add-request fix (`7f62a52`), once #150 merges, since both edit
`validateTorrentUrls()`.

### Review 2026-12-22, batch 1: forms that saved the wrong thing — branch `fix/review-2026-12-22-batch1`

The three HIGH findings and M1–M9 of the second whole-codebase review. Most had
one cause: an edit form rebuilt the object from its own inputs, while Radarr,
Sonarr and Seerr replace the stored object with whatever they receive.

- **Rule for edit forms:** start from the object the service sent, overlay only
  what changed, and always render the stored value as an option. See
  `buildPayload()` in `radarr/_schema_modal.html.twig` (used by both apps for
  download clients, indexers, import lists and notifications),
  `changedDefinition()` in `quality.html.twig`, `requestTarget()` and
  `serverPayload()` in the Seerr pages, `readField()` in `prowlarr/index.html.twig`,
  and the `sel.current()` macro in `radarr/_select_macros.html.twig`.
- **Rule for long-running modal actions:** capture the item id at the click and
  stop when the modal leaves it (`movieGuard()` in `media/films.html.twig`).
- **Library cache:** `ServiceInstanceProvider` drops `MediaLibraryCache` entries
  itself on every change of URL, key or slug, so no caller can forget it.
- **Tests:** `tests/js/{arr-schema-modal,arr-quality,arr-custom-formats,film-search,bulk-rename,seerr-request-edit,seerr-services,prowlarr-fields}.test.mjs`,
  `InstanceChangeClearsLibraryTest`, `ArrSettingsFormGuardTest`, and the smoke
  spec `smoke/tests/arr-forms.spec.ts`, which checks the request each form sends.
- **Not repaired by the fix:** settings an earlier save already changed in the
  other apps stay as they are and have to be corrected there.

### Review 2026-12-22, batch 2: leak check and silent overwrites — branch `fix/review-2026-12-22-batch2`

M10–M13, M32, M33, M35, M36, and two leftovers of batch 1.

- **`VpnHealth`** verdicts carry `leaks`, `checked`, `unchecked` and `wan_public`.
  `leak: false` means at least one address was really compared; the tile is green
  only when `unchecked` is empty. Two different IPv6 addresses count as "can't
  tell". A client's last answer is kept for 10 minutes, and used only when it was
  the home address and the client has stopped answering. UniFi's last address is
  kept for a day: while UniFi is silent it can prove a leak, never its absence.
- **`GluetunClient`** uses `ServiceHealthCache` (key `gluetun`) and stops at the
  first call without an answer; only the IP route marks it down for other requests.
  "Test connection" copies ignore both.
- **Seerr forms** share `jellyseerr/_settings_helpers.html.twig`. Main settings
  are merged by Seerr, so only changes are sent; a user's settings are replaced,
  so the stored object goes back with the changes on top.
- **`AdminSettingsController::loadedOrFail()` / `acceptedOrFail()`:** the clients
  answer null when a service is down. Never turn that into `[]` before a save.
- **Tests:** `VpnHealthTest`, `GluetunClientTest`, `DashboardVpnTest`,
  `AdminSettingsLanguageTimezoneTest`, `SeerrSettingsPagesTest`,
  `tests/js/seerr-settings-save.test.mjs`, `smoke/tests/services/seerr-settings.spec.ts`.

### Review 2026-12-22, batch 3: outages shown as outages — branch `fix/review-2026-12-22-batch3`

M20–M24 and lib-4.

- **`OpenCircuitErrorTrait`** (all 13 media clients with a breaker): a call skipped
  because the breaker is open records an error, so `getLastError() === null` means
  "the last call worked" again. An earlier connection error in the same request is
  kept, because it says more.
- **`OutageTrait::readFailed($result, $client)`** in controllers: call it right after
  the page's main read. The next successful call clears the error.
- **An optional detail must not hide the list it belongs to:** `TracearrClient::optional()`
  keeps the main read's error state around follow-up calls, and a failed Usenet
  history preview leaves the queue page up.
- **The open-breaker message is for logs.** `jsonClientError()` shows the caller's
  translated text instead when it gets one.
- **`multiGet()`** drains `curl_multi_info_read()`; without that `curl_errno()` stays
  0 and a timeout looks like a refused connection. It records failures too.
- **Tests use real clients against dead hosts** (`ClientOpenCircuitErrorTest`,
  `OutagePagesTest`): mocks that returned an error no client ever recorded are how
  this stayed hidden.

### Review 2026-12-22, batch 4: overwritten settings and false successes — branch `fix/review-2026-12-22-batch4`

M14–M16, M18, M19, M25–M29 and M49. (M17, and the Webhook half of M16, were
already fixed by batches 1 and 2.)

- **`window._prismarrWlToggle(item, add)`** (`_quicklook.html.twig`) is the only
  caller of `/decouverte/watchlist/toggle`: it always sends `action` and rejects on
  any answer other than added / removed.
- **`bulkSend()`** (films, series): one bulk edit or delete. `ajaxPost()` now puts
  the error body on `err.data`; an upstream 4xx is a refusal, anything else is
  "not confirmed", because Radarr and Sonarr keep working after our timeout.
- **Import lists** pass `list_profiles` / `list_folders` to `_schema_modal`. A new
  list also gets the defaults the apps' own form sets (`listDefaults()`): the
  schema's zero values are refused or add nothing.
- **Restore = `restoreBackup()` then `restart()`.** The restored `config.xml` can
  hold another API key. The app uses it from the restart on, so Prismarr is locked
  out until the key is updated: both messages say so.
- **The *arr API key is read-only here on purpose.** `SaveConfigDictionary` skips
  `ApiKey`. The `ResetApiKey` command exists, but would lock Prismarr out: the new
  key can't be read with the old one.
- **Bazarr downloads:** the POST answers 204 without a job id, so the job is the
  first "manually download" job newer than the ones listed before the call.
  Bazarr 1.5.6 to 1.6.2 also marks a failed download "completed"; only 1.6.3 and
  later report the failure.

### Review 2026-12-22, batch 5: late answers and dead buttons — branch `fix/review-2026-12-22-batch5`

M30, M31, M34, M37–M48, and older *arr buttons that failed without a message.

- **Guards for shared windows.** `movieGuard()` (films), `serieGuard()` (series
  window) and the function returned by `openFileOverlay()` (series file window)
  answer "is this still what the user is looking at?". Take one before the call and
  check it in every callback that touches the window. Grid cards are updated
  either way, by the id the call was made for.
- **Reporters.** `movieReporter()`, `serieReporter()` and `fileReporter()` write in
  the window while it is still the same one; a failure after the user moved on goes
  to the page banner with the title's name.
- **`closeFileOverlay()`** is the only way to close the series file window, and
  `showFmFeedback()` the only way to write in its message line.
- **`postAction()`** (series) shows the reason itself and always calls `errorCb`,
  which only has to give the button back.
- **`prismarrQl.openUrl(url, fallback)`** is the way to open the quick-look.
  `fallback` is an address, or a function run after closing. The turn counter is on
  `window`, because the click listeners belong to the first run of the script.
- **Bootstrap's `data-bs-toggle="modal"` throws while the quick-look is open:** it
  hides `.modal.show` first and finds no instance. `openSearchModal()` in the
  Bazarr window calls `tabler.Modal` directly in that case.
- **`tests/js/dead-buttons.test.mjs`** reads the *arr pages and fails on any POST
  whose failure is not reported.
- **`percent` is 100 only when nothing is missing** (`SonarrClient::percentOnDisk()`).
- **Seerr names:** the page uses `blocklisted…` when the server returned it, else
  `blacklisted…`. Seerr merges and keeps unknown keys, so a wrong name looks saved.

### Review 2026-12-22, batch 6: the LOW findings — branch `fix/review-2026-12-22-batch6`

All open LOW findings, quick-add's instance switch and command polls without a catch.

- **A failed init stops the container** (`S6_BEHAVIOUR_IF_STAGE2_FAILS=2` in the
  Dockerfile). `init.sh` prints the migration error and exits 1; a restart policy then
  retries it. `tests/Docker/InitScriptTest.php` runs that step of the script.
- **Library rows for search carry `_x_id`** (TMDb or TVDB id), so "in library" is
  matched across instances. It is stripped before anything is sent to the browser.
  `invalidateRadarrLibrary()` / `invalidateSonarrLibrary()` also drop the search index.
- **`JSON_HEX_TAG` on every service value printed into a script.**
  `tests/Twig/LowFindingsTemplateTest.php` fails on a new `x|json_encode|raw` that is
  not one of the app's own values.
- **`reset()` is checked by reflection:** `ResetInterfaceSweepTest` makes every scalar
  and array field of every resettable service dirty and expects `reset()` to undo it.
  A new per-request field therefore needs a line in `reset()`.
- **Command polls** give up after `CMD_MISSES_MAX` missed answers in a row (15, about
  30 s) and give the button back. New pollers ask through `askCmd(id, onLost)`.
- **`TransmissionClient::duplicates()`** tells "already there" from "failed": the RPC
  calls both a success. A batch fails only when an add failed or nothing was added.
- **Only 401, 403 or "Invalid apikey" is `auth`** for Tautulli and Emby; every other
  error is `unreachable`. TautulliClient records a wrong key as 401 whatever the answer.
- **Importing a v1 file** moves the default instance to `radarr_url` / `sonarr_url`,
  unless an instance has that address already. Same address checks as the form; a v2
  file's flat keys are ignored.
- **`_remove_<service>`** has a third value: 2 = removed, then filled in again. What was
  typed is saved, and secrets left empty are wiped instead of kept.
- **Smoke:** the stub records writes; `smoke/lib/writes.ts` reads them, so a test can
  check what the service received.

### Honest VPN status and hidden IPs (2026-12-29) — branch `feat/vpn-status-hidden-ip`

Prompted by upstream PRs #166 and #167. Gluetun drops its public IP when the tunnel goes
down but still answers the IP route, so the qBittorrent, Deluge and Usenet cards stayed
green with the VPN stopped.

- **`GluetunClient::stateOf()`** is the only place that decides the state: `error`,
  `stopped`, `unverified` (no address yet) or `connected`. An address with the status route
  refused still counts as connected. `VpnHealth` and the cards both use it.
- **`VpnCard`** (new service) builds the card of all three pages, for the first render and
  for `/api/vpn`: state, wording, ports, leak line. Shared markup in `_vpn_card.html.twig`
  (the Usenet strip has its own), shared refresh in `_vpn_card_script.html.twig`. The page
  scripts no longer decide anything. `/api/vpn` now has `client_port` instead of
  `qbt_port` / `deluge_port`.
- **Page renders no longer run the leak check.** They use a cached verdict, or say
  "Checking…" with a grey dot and ask `/api/vpn` at once. `VpnHealth::cached()` reads a plain
  cache item: `CacheInterface::get()` waits for whoever is computing the key (not under the
  CLI, so PHPUnit can't show it). A failed refresh says
  "Unverified"; a known leak stays on screen.
- **The qBittorrent card is gone without Gluetun** (it was a red dot and a dash). The port
  block shows only with a forwarded port or a port error.
- **Chip status `unknown`** (grey, "Unverified"): not counted in "x / y services up", and
  never news to `vpnAlerts()`, so a Gluetun restart raises no toast.
- **Hidden IPs.** `_ip.html.twig`'s `secret()` macro masks the VPN IP on the four VPN views
  and the home IP on the VPN tile, the network tile and `/unifi`. One attribute on `<html>`
  (`data-show-ip`, kept in `localStorage['prismarr.showIp']`) shows them all, in every open
  tab. The UniFi device list no longer falls back to a gateway's public address.
  `HiddenIpGuardTest` fails on an IP printed any other way. Leak texts no longer contain
  an address. This is for screenshots and people looking on, not access control: the value
  is still in the page.

### Leak check for any VPN (2026-12-29) — branch `feat/vpn-leak-check`

Second half of the answer to upstream #166 / #167 (#167 needs a companion container for one
provider). The leak check no longer needs Gluetun: the question "is this client on the home
IP?" is the same for every VPN.

- **Settings** `vpn_client_qbittorrent` / `_deluge` / `_sabnzbd`: `auto` (default: checked
  only with Gluetun), `yes`, `no`. In `AdminSettingsController::VPN_OPTIONS`, shown with the
  display preferences but kept by "Reset display preferences". Only clients that are set up
  are shown, and a choice that isn't on the page is left alone when saving.
- **Upgrade note:** qBittorrent is now checked too. Someone with Gluetun whose qBittorrent is
  outside it on purpose gets a leak warning until they choose No.
- **qBittorrent's address** is `last_external_address_v4` / `_v6` in `/api/v2/transfer/info`
  (qBittorrent 5.1+). It is the last one a peer reported, kept while offline: then it can
  prove a leak, never its absence.
- **`HomeIpLookup`** (`vpn_home_ip_lookup`, off by default): api.ipify.org, only when UniFi
  gives no public address, kept 15 minutes (a failure 5) for one Gluetun address, so a
  reconnect asks again. When it finds Gluetun's address, Prismarr itself is behind the VPN and
  the address is not used; while Gluetun gives no IPv4 address, a looked-up one counts only if
  it was told apart before. Two limits: with the lookup alone, Gluetun itself using the home
  IP looks the same as Prismarr being behind it, so only UniFi can show that leak; and behind
  a VPN without Gluetun it can't be detected at all, hence the help text.
- **A changing home IP** is no VPN: the previous home address is kept for a day and a client
  that still reports it is "Unverified", and before a client's new address counts as "not the
  home IP" the lookup is made again.
- **`VpnHealth`**: verdict keys `gluetun`, `ips`, `why`, `why_home`; without Gluetun the state
  is `clear`, `unverified` or `leak` and the chip id is `vpn`. `clear` means "not the home IP",
  not "on a VPN".
- **Cards and tile** without Gluetun show the client's own address, and for qBittorrent the
  interface it is bound to. A client set to No has no VPN card.

## 4. Fork-only — declined upstream

### Unraid server widget (v1 2026-07-01, v2 2026-07-02)

Offered to upstream and **declined 2026-07-04** — the maintainer found it
"really impressive and stylish" but outside Prismarr's media focus (and not
all users run Unraid). It stays a permanent fork feature.

An admin-only "Server" dashboard section pulling from the **Unraid 7 GraphQL
API** (read-only viewer-scoped key, configured in `/admin/settings` with kill
switch, optional TLS-verify skip and Test connection). Non-admins never
trigger an API call — the route and partial are both role-gated.

- **Array tile:** array state, capacity, per-disk health; a stopped array
  shows a neutral badge, not a false alarm.
- **Parity tile:** live check progress with an ETA computed from the API's
  own throughput counters (`mdResyncDb/mdResyncDt` — the same estimate
  Unraid's footer shows), plus the last-check summary (date, duration,
  errors). Two hard-won correctness fixes: the progress denominator falls
  back to `parities[].size` because `unraid-api` types `mdResyncSize` as a
  32-bit Int and nulls it on large arrays; and the last-check line is
  synthesized from the kernel's `vars.sbSynced2` stamp when `parityHistory`
  lags — Unraid only appends its parity log while the webGui's Main page is
  open in a browser, so the history can trail a finished check by days.
- **System tile:** CPU/RAM, uptime (the API returns a boot timestamp, not a
  duration), OS/version.
- **Docker row:** every container as a status chip (green running / grey
  stopped, alphabetical).
- **UPS tile:** charge, load and estimated runtime (the API reports seconds;
  the widget converts).

The client queries each group independently so one failing group doesn't
blank the rest, caches for 20 s in the app cache (until 2026-11-04 that cache
sat on the service object and was cleared after every request, so it never
hit), fails open, and fail-fasts the remaining
groups when the host itself is unreachable (~15 s → ~3 s first paint after an
outage).

**Container updates and network throughput (2026-11-21).** Each Docker chip
shows an up-arrow when Unraid's own update check (`isUpdateAvailable`) has an
image update waiting, with "· N updates" in the tile header, so it always
matches Unraid's Docker tab; an unraid-api without the field falls back to the
previous query. A network tile shows the main interface's download/upload
rates from `metrics.network` (bytes/s averaged since the API's previous read
by any client; br0 → bond0 → eth0 → first physical interface).

**Unified health chips** (shipped with v2): `HealthService::chips()` is now
the single chip-list builder — brand colours, latency, five-state dots,
SABnzbd/NZBGet included, Unraid admin-gated — feeding the dashboard health
section, a rewritten topbar health popover, and `/api/health/services` (new
`chips` key; the legacy `services`/`instances` keys are kept for upstream
parity).

---

## 5. Fork infrastructure

- **GHCR publishing** (`ghcr.yml`): push to `main` rebuilds
  `ghcr.io/ndandan/prismarr:latest` (amd64 — the target deployment is
  Unraid); a manual dispatch from a feature branch publishes **only**
  `ghcr.io/ndandan/prismarr:beta`, which is how features get live-tested on a
  real deployment before merging. Upstream's `beta.yml`/`release.yml` Docker
  Hub paths are left untouched (they no-op on the fork without Docker Hub
  secrets).
- **Patch-floating base image with a PHP security floor** (2026-10-21, for
  PHP2Shell, CVE-2026-109618 / CVE-2026-109619). The Dockerfile was pinned to
  `dunglas/frankenphp:1.3.6-php8.4-alpine`, an exact tag that froze PHP at
  8.4.2 (December 2024) and never received a patch. It now builds from
  `1.13-php8.4-alpine`, so every rebuild takes the newest FrankenPHP 1.13 and
  PHP 8.4 patch release, and an `ARG PHP_MIN_VERSION` check (8.4.27) fails the
  build on an older PHP, so CI and GHCR can never publish a vulnerable image.
  Raise the floor when the next PHP advisory lands. The bundled Mercure moved
  to its new Caddyfile syntax (`transport bolt { path }`, an `issuer prismarr`
  block, modern token validation; subscribers use `?match=`, not `?topic=`),
  and the SSE path is excluded from compression. Nothing in the app publishes
  or subscribes, so this has no visible effect, but `symfony/mercure` 0.7.2
  still mints old-style tokens that modern mode rejects; any future Mercure
  use needs RFC 9068 tokens or `protocol_version_compatibility 8`.
  Upstream 1.4.0 (2026-12-19) moved to FrankenPHP 1.14.2, Symfony 8.1 and an
  `apk upgrade` layer; the fork took all three but floats on
  `1.14-php8.4-alpine` and keeps the floor. Upstream's Docker Hub
  `rebuild.yml` is guarded to `Shoshuo/Prismarr`; the fork's equivalent is a
  Monday `schedule` on `ghcr.yml` that rebuilds `:latest` from `main` with
  `no-cache` and `pull: true`.
  Upstream fixed the same CVEs in its 1.3.0 release, so expect conflicts on the
  `FROM` line and the Mercure block at the next sync.
- **Playwright smoke suite** (`smoke/`, `make smoke`, CI job `smoke`;
  2026-12-10). The live check on Unraid used to be the only place that
  caught browser-only bugs (CSP × Turbo, Twig `|default(true)`, blank
  Chart.js graphs after a Turbo visit, stacked handlers). The suite builds
  the image, seeds a throwaway database, points Radarr, Sonarr and UniFi at
  a dependency-free fixture stub on a network with no internet, and drives
  Chromium through login, the dashboard, a quick-look, Films, `/unifi`,
  Settings and an Italian render. Every test fails on a CSP violation,
  console error, page error or 5xx; the run fails on any backend call
  without a fixture; Turbo checks bounce dashboard ↔ `/unifi` and count
  live intervals, Retry requests and chart instances. Each check was
  mutation-tested against the bug it targets. Widened 2026-12-21: a second
  stage saves TMDb, Seerr, qBittorrent, Deluge, Transmission, SABnzbd and
  Bazarr through the Settings page and visits their pages (TMDb is answered
  under its own name with a per-run certificate, no switch in the app), and
  the Turbo check also counts the pollers that re-arm a timeout. Fixtures
  can't show a wrong belief about a real service, so buttons that change
  something still need a live check. See `smoke/README.md`.
- **`.gitattributes`** pinning `docker/**` and `*.sh` to `eol=lf`, so a
  Windows checkout can still `docker build` a bootable image (CRLF in the
  s6-overlay control files makes `s6-rc-compile` reject every service).
- **README** rewritten for the fork (fork identity, GHCR install
  instructions, upstream-contribution status); this document tracks the
  detail.

Not fork work, but worth knowing it's included: the fork's `main` contains
everything upstream shipped through 2026-06-26, including upstream's
early-session-release fix for the Unraid FUSE (`/mnt/user`) lockup and the
Gluetun `X-API-Key` fix.

---

## Verification

- Full gate green in CI on `main`: PHP lint, Twig lint, PHPStan level 7
  (baseline shrink-only, added 2026-07-31), the JS behaviour tests (88, added
  2026-11-07) and the PHPUnit suite (2,628 tests / ~10,500 assertions as of
  2026-11-21). GHCR `:latest` rebuilds automatically on
  every push to `main`; CI runs independently, so tests are verified green
  *before* pushing.
- Every feature above was live-verified on a real Unraid deployment (usually
  via a `:beta` build of its branch) before merging: themes across presets and
  light/dark, layout edit-mode end-to-end (reorder, hide, persist, cancel),
  the unified modal from search/Explorer/dashboard/Plex surfaces, the Unraid
  widget against a real Unraid 7 box (including a live 44 h parity check for
  the progress/ETA/last-check paths), and the Houndarr widget against a live
  Houndarr install (its per-instance numbers cross-checked against Houndarr's
  own UI).
