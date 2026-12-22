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
    { name: 'setup', testMatch: /auth\.setup\.ts/ },
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'], storageState: '.auth/admin.json' },
      dependencies: ['setup'],
      testIgnore: [/zz-stub-coverage/, /services\//],
    },
    // The tests above run with only Radarr, Sonarr and UniFi set up, so they
    // also cover an install without the rest. This stage then saves the other
    // services through the Settings page, for the tests in tests/services/.
    {
      name: 'services-setup',
      testMatch: /services\/services\.setup\.ts/,
      use: { ...devices['Desktop Chrome'], storageState: '.auth/admin.json' },
      dependencies: ['chromium'],
    },
    {
      name: 'services',
      testMatch: /services\/.*\.spec\.ts/,
      use: { ...devices['Desktop Chrome'], storageState: '.auth/admin.json' },
      dependencies: ['services-setup'],
    },
    { name: 'coverage', testMatch: /zz-stub-coverage\.spec\.ts/, dependencies: ['services'] },
  ],
});
