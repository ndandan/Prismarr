import { test as base, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { allowlist } from './allowlist';
import { installTimerRegistry } from './timers';

// Every spec imports `test` from here. The auto fixture watches the page for
// the problems the live check used to find by hand, and fails the test in
// teardown if any turned up that the test did not declare with guard.expect().

export type ProblemKind = 'csp' | 'console' | 'pageerror' | 'http5xx';

export interface Problem {
  kind: ProblemKind;
  text: string;
  url: string;
}

export interface Guard {
  problems(): Problem[];
  /** This test provokes problems of this kind on purpose. */
  expect(kind: ProblemKind, pattern: RegExp): void;
}

interface CspReport {
  violatedDirective: string;
  blockedURI: string;
  sourceFile: string;
  lineNumber: number;
}

declare global {
  interface Window {
    __smokeReportCsp(report: CspReport): void;
  }
}

const APP_HOST = 'prismarr';
const LOCAL_HOSTS = new Set([APP_HOST, 'stub']);
const PLACEHOLDER_PNG = readFileSync(path.join(__dirname, '..', 'fixtures', '_static', 'poster.png'));

function installCspListener(): void {
  document.addEventListener('securitypolicyviolation', (e) => {
    window.__smokeReportCsp({
      violatedDirective: e.violatedDirective,
      blockedURI: e.blockedURI,
      sourceFile: e.sourceFile,
      lineNumber: e.lineNumber,
    });
  });
}

const matches = (p: Problem, rule: { kind: ProblemKind; pattern: RegExp }): boolean =>
  p.kind === rule.kind && rule.pattern.test(p.text);

export const test = base.extend<{ guard: Guard }>({
  guard: [
    async ({ page }, use) => {
      const problems: Problem[] = [];
      const expected: { kind: ProblemKind; pattern: RegExp }[] = [];

      // A binding, not an in-page array: reports survive full page loads.
      await page.exposeBinding('__smokeReportCsp', (source, r: CspReport) => {
        problems.push({
          kind: 'csp',
          text: `${r.violatedDirective} blocked ${r.blockedURI || '(inline)'} at ${r.sourceFile}:${r.lineNumber}`,
          url: source.page.url(),
        });
      });
      await page.addInitScript(installCspListener);
      await page.addInitScript(installTimerRegistry);

      page.on('console', (m) => {
        if (m.type() === 'error') problems.push({ kind: 'console', text: m.text(), url: page.url() });
      });
      page.on('pageerror', (e) => problems.push({ kind: 'pageerror', text: e.message, url: page.url() }));
      page.on('response', (r) => {
        const u = new URL(r.url());
        if (u.hostname === APP_HOST && r.status() >= 500) {
          problems.push({ kind: 'http5xx', text: `${r.status()} ${r.request().method()} ${u.pathname}${u.search}`, url: page.url() });
        }
      });

      // The stack has no internet. Answer outside requests (web font CSS,
      // avatar and poster images) instead of aborting them: Chromium logs an
      // aborted or failed load as a console error.
      await page.route((url) => !LOCAL_HOSTS.has(url.hostname), (route) => {
        const host = new URL(route.request().url()).hostname;
        if (host === 'rsms.me') return route.fulfill({ status: 200, contentType: 'text/css', body: '' });
        return route.fulfill({ status: 200, contentType: 'image/png', body: PLACEHOLDER_PNG });
      });

      await use({
        problems: () => [...problems],
        expect: (kind, pattern) => { expected.push({ kind, pattern }); },
      });

      const unexpected = problems.filter((p) => !expected.some((e) => matches(p, e)) && !allowlist.some((a) => matches(p, a)));
      expect(
        unexpected,
        `browser problems:\n${unexpected.map((p) => `  [${p.kind}] ${p.text}  (on ${p.url})`).join('\n')}`,
      ).toEqual([]);
    },
    { auto: true },
  ],
});

export { expect };
