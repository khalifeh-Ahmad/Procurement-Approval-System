import { defineConfig, devices } from '@playwright/test';

// Browser tests against the real Laravel API. Both servers are started here on their own ports,
// and the API runs with --env=testing, so it uses the isolated `procurement_test` database
// (backend/README.md, Testing) — never the development database. Existing servers are never reused.
const FRONTEND_PORT = Number(process.env.E2E_FRONTEND_PORT ?? 3101);
const API_PORT = Number(process.env.E2E_API_PORT ?? 8101);

export const FRONTEND_URL = `http://localhost:${FRONTEND_PORT}`;
export const API_URL = `http://localhost:${API_PORT}`;

export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  workers: 1,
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
      // Non-destructive: applies pending migrations and (re)seeds the dev accounts in procurement_test.
      command: `php artisan migrate --env=testing --force && php artisan db:seed --env=testing --force && php artisan serve --env=testing --host=localhost --port=${API_PORT}`,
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
