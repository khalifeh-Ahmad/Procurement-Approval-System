import { request, type APIRequestContext } from '@playwright/test';
import { API_URL, FRONTEND_URL } from '../../playwright.config';

// Arranges data the Employee screens cannot create (quotations, forwarding, decisions) by
// calling the real API as Procurement / Manager, through the same Sanctum cookie + CSRF flow.

export const PASSWORD = 'password'; // DevUserSeeder, development/testing only
export const accounts = {
  employee: 'employee@procurement.test',
  procurement: 'procurement@procurement.test',
  manager: 'manager@procurement.test',
};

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
