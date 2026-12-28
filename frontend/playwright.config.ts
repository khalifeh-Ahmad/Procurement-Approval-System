import { defineConfig, devices } from '@playwright/test';

// Browser tests against the real Laravel API. Both servers are started here on their own ports, and
// the API uses the isolated `procurement_test` database — never the development database: e2e:serve
// refuses any other database or account before it writes, and fixes the one it checked for the server's
// whole life (backend/README.md, Testing). Existing servers are never reused.
const FRONTEND_PORT = Number(process.env.E2E_FRONTEND_PORT ?? 3101);
const API_PORT = Number(process.env.E2E_API_PORT ?? 8101);

export const FRONTEND_URL = `http://localhost:${FRONTEND_PORT}`;
export const API_URL = `http://localhost:${API_PORT}`;

export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  workers: 1,
  // Before the first test and after the last, the running API must report the test database itself.
  globalSetup: './e2e/support/database.ts',
  globalTeardown: './e2e/support/database.ts',
  retries: process.env.CI ? 1 : 0,
  forbidOnly: Boolean(process.env.CI),
  reporter: process.env.CI ? 'github' : 'list',
  use: {
    baseURL: FRONTEND_URL,
    trace: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: [
    {
      // Checks the database, then applies pending migrations, (re)seeds the dev accounts and serves
      // (backend/routes/console.php). Do not run migrate or db:seed here directly: they check nothing.
      command: `php artisan e2e:serve --env=testing --port=${API_PORT}`,
      cwd: '../backend',
      url: `${API_URL}/up`,
      reuseExistingServer: false,
      timeout: 120_000,
      env: {
        // The API must treat this test frontend as its stateful (cookie) origin.
        FRONTEND_URL,
        SANCTUM_STATEFUL_DOMAINS: `localhost:${FRONTEND_PORT}`,
        // As in phpunit.xml: no cache shared between requests, so the login throttle (5 per minute per
        // account) does not carry over between tests or runs. The specs log the same accounts in often.
        CACHE_STORE: 'array',
      },
    },
    {
      command: `npm run build && npm run start -- --port ${FRONTEND_PORT}`,
      url: FRONTEND_URL + '/login',
      reuseExistingServer: false,
      timeout: 240_000,
      env: { NEXT_PUBLIC_API_URL: API_URL, NEXT_DIST_DIR: '.next-e2e' },
    },
  ],
});
