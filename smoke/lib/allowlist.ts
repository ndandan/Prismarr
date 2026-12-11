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

export const allowlist: AllowedProblem[] = [];
