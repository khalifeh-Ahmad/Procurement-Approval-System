import { request, type APIRequestContext } from '@playwright/test';
import { API_URL, FRONTEND_URL } from '../../playwright.config';

// Arranges data the Employee screens cannot create (quotations, forwarding, decisions) by
// calling the real API as Procurement / Manager, through the same Sanctum cookie + CSRF flow.

export const PASSWORD = 'password'; // DevUserSeeder, development/testing only
export const accounts = {
  employee: 'employee@procurement.test',
  procurement: 'procurement@procurement.test',
  manager: 'manager@procurement.test',
  manager2: 'manager2@procurement.test',
};

/** DevUserSeeder names of the two Managers. */
export const managerNames = { manager: 'Dev Manager', manager2: 'Dev Manager Two' };

export class ApiSession {
  private constructor(private readonly ctx: APIRequestContext) {}

  static async login(email: string): Promise<ApiSession> {
    const ctx = await request.newContext({
      baseURL: API_URL,
      // Sanctum starts a session only for requests from the stateful frontend origin.
      extraHTTPHeaders: { Origin: FRONTEND_URL, Referer: `${FRONTEND_URL}/`, Accept: 'application/json' },
    });
    const session = new ApiSession(ctx);
    await session.call('GET', '/sanctum/csrf-cookie');
    await session.call('POST', '/api/login', { email, password: PASSWORD });
    return session;
  }

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  async call(method: string, path: string, data?: unknown): Promise<any> {
    const cookies = (await this.ctx.storageState()).cookies;
    const token = cookies.find((c) => c.name === 'XSRF-TOKEN')?.value;
    const response = await this.ctx.fetch(path, {
      method,
      data,
      headers: token ? { 'X-XSRF-TOKEN': decodeURIComponent(token) } : {},
    });
    if (!response.ok()) throw new Error(`${method} ${path} → ${response.status()}: ${await response.text()}`);
    return response.status() === 204 ? null : response.json();
  }

  dispose() {
    return this.ctx.dispose();
  }
}

/** A Manager's user id, as Procurement sees it in GET /api/managers. */
export async function managerId(procurement: ApiSession, name: string): Promise<number> {
  const managers: { id: number; name: string }[] = (await procurement.call('GET', '/api/managers')).data;
  const found = managers.find((m) => m.name === name);
  if (!found) throw new Error(`No Manager named ${name}`);
  return found.id;
}
