import { API_URL } from '../../playwright.config';

/**
 * Asks the running API, not the command that started it, for its live DATABASE() and CURRENT_USER().
 * Global setup and teardown (playwright.config.ts): anything but the isolated test database and its
 * restricted account fails the run.
 */
export default async function assertTestDatabase() {
  const response = await fetch(`${API_URL}/api/testing/database`, { headers: { Accept: 'application/json' } });
  const body = await response.text();
  const found = response.ok ? (JSON.parse(body) as { database: string; account: string }) : null;

  if (found?.database !== 'procurement_test' || !found.account.startsWith('procurement_test@')) {
    throw new Error(`The API is not on the isolated test database: ${response.status} ${body.slice(0, 300)}`);
  }
}
