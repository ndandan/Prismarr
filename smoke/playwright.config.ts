import { defineConfig, devices } from '@playwright/test';

// Runs inside the `runner` container of docker-compose.smoke.yml, where the
// app answers at http://prismarr:7070. One worker: every test shares one seeded
// SQLite database and one admin session.
export default defineConfig({
  testDir: 'tests',
  retries: 0,
  workers: 1,
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    // Not "app": `.app` is an HSTS-preloaded TLD, so Chromium forces a bare
    // host named "app" onto https and the plain-http server fails.
    baseURL: 'http://prismarr:7070',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [
    { name: 'setup', testMatch: /.*\.setup\.ts/ },
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'], storageState: '.auth/admin.json' },
      dependencies: ['setup'],
      testIgnore: /zz-stub-coverage/,
    },
    { name: 'coverage', testMatch: /zz-stub-coverage\.spec\.ts/, dependencies: ['chromium'] },
  ],
});
