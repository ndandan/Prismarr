import type { ProblemKind } from './guard';

// Problems every test may ignore. Each entry needs a reason a reviewer can
// check. The target is an empty list: fix the page rather than adding here.
// For a problem a single test provokes on purpose, use guard.expect() in that
// test instead.
export interface AllowedProblem {
  kind: ProblemKind;
  pattern: RegExp;
  reason: string;
}

export const allowlist: AllowedProblem[] = [
  // KNOWN APP BUG, found by this suite on 2026-12-10. Remove both entries
  // when it is fixed. _quicklook.html.twig fetches /decouverte/watchlist/status
  // on every full page load; the route's `tmdb_` prefix makes
  // ServiceRouteGuardSubscriber answer 503 when no TMDb key is set, although
  // the watchlist is a local table.
  {
    kind: 'http5xx',
    pattern: /^503 GET \/decouverte\/watchlist\/status$/,
    reason: 'KNOWN BUG: watchlist status 503s without a TMDb key (route guard on tmdb_ prefix)',
  },
  {
    kind: 'console',
    pattern: /^Failed to load resource: the server responded with a status of 503 \(Service Unavailable\)$/,
    reason: 'KNOWN BUG: browser log line for the watchlist status 503 above',
  },
];
