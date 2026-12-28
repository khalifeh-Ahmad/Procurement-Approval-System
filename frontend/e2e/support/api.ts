import { request, type APIRequestContext } from '@playwright/test';
import { API_URL, FRONTEND_URL } from '../../playwright.config';
import type { Budget } from '../../src/lib/api/types';

// Arranges data the Employee screens cannot create (quotations, forwarding, decisions) by
// calling the real API as Procurement / Manager, through the same Sanctum cookie + CSRF flow.

export const PASSWORD = 'password'; // DevUserSeeder, development/testing only
export const accounts = {
  employee: 'employee@procurement.test',
  procurement: 'procurement@procurement.test',
  manager: 'manager@procurement.test',
  manager2: 'manager2@procurement.test',
  manager3: 'manager3@procurement.test', // E2eThirdManagerSeeder: exists only in this suite's database
  finance: 'finance@procurement.test',
};

/** The Managers' names, as seeded. */
export const managerNames = { manager: 'Dev Manager', manager2: 'Dev Manager Two', manager3: 'Dev Manager Three' };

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

/** Logs in, runs `work`, and always ends the session. */
export async function as<T>(email: string, work: (session: ApiSession) => Promise<T>): Promise<T> {
  const session = await ApiSession.login(email);
  try {
    return await work(session);
  } finally {
    await session.dispose();
  }
}

/** A submitted EUR request with one quotation per amount, each from its own supplier. */
export async function arrangeQuoted(title: string, amounts: string[], supplier: string): Promise<number> {
  const id: number = await as(accounts.employee, async (employee) => {
    const created = await employee.call('POST', '/api/requests', {
      title,
      justification: 'The old one no longer works.',
      currency: 'EUR',
      items: [{ description: 'Projector', quantity: 2 }],
    });
    await employee.call('POST', `/api/requests/${created.data.id}/submit`);
    return created.data.id;
  });
  await as(accounts.procurement, async (procurement) => {
    for (const amount of amounts) await addQuotation(procurement, id, `${supplier} ${amount}`, amount);
  });
  return id;
}

export async function addQuotation(procurement: ApiSession, id: number, supplierName: string, amount: string) {
  const supplier = await procurement.call('POST', '/api/suppliers', { name: supplierName });
  await procurement.call('POST', `/api/requests/${id}/quotations`, {
    supplier_id: supplier.data.id,
    total_amount: amount,
    currency: 'EUR',
  });
}

/** Forwards the request's first quotation to Dev Manager, then Dev Manager Two. */
export const forwardToTwo = (id: number) =>
  as(accounts.procurement, async (procurement) => {
    const { quotations, quotation_revision } = (await procurement.call('GET', `/api/requests/${id}`)).data;
    await procurement.call('POST', `/api/requests/${id}/forward`, {
      selected_quotation_id: quotations[0].id,
      recommendation_reason: 'Best warranty.',
      expected_quotation_revision: quotation_revision,
      assigned_manager_id: await managerId(procurement, managerNames.manager),
      second_manager_id: await managerId(procurement, managerNames.manager2),
    });
  });

export const approveLevel1 = (id: number, comment: string | null = null) =>
  as(accounts.manager, (manager) => manager.call('POST', `/api/requests/${id}/approve`, { comment, expected_approval_level: 1 }));

/**
 * Rejects everything waiting for this Manager. The test database accumulates requests and the Overview
 * lists only the longest waiting ones, so a new request is on it only if nothing older is.
 */
export const clearInbox = (email: string) =>
  as(email, async (manager) => {
    for (;;) {
      const rows = (await manager.call('GET', '/api/requests?actionable_for=me')).data;
      if (rows.length === 0) return;
      for (const row of rows) {
        await manager.call('POST', `/api/requests/${row.id}/reject`, {
          reason: 'Cleared by the browser tests.',
          expected_approval_level: row.approval.current_level,
        });
      }
    }
  });

/** Money as whole cents, from the API's two-decimal strings. */
export const cents = (amount: string) => Number(amount.replace('.', ''));

/** The budget every EUR request of the Employee draws on: Operations, this UTC year (E2eBudgetSeeder). */
export async function eurBudget(finance: ApiSession): Promise<Budget> {
  const year = new Date().getUTCFullYear();
  const budgets: Budget[] = (await finance.call('GET', `/api/budgets?year=${year}`)).data;
  const found = budgets.find((b) => b.department.name === 'Operations' && b.currency === 'EUR');
  if (!found) throw new Error(`No Operations EUR budget for ${year}`);
  return found;
}

/** The amount to allocate so that exactly `available` is left. Earlier runs have used some of this budget. */
export function amountLeaving(budget: Budget, available: string): string {
  const total = cents(budget.reserved_amount) + cents(budget.approved_amount) + cents(available);
  return `${Math.trunc(total / 100)}.${String(total % 100).padStart(2, '0')}`;
}

/** What E2eBudgetSeeder guarantees. A spec that lowers the budget sets it back to this in afterEach. */
export const PLENTY = '1000000.00';

export const setAvailable = (available: string) =>
  as(accounts.finance, async (finance) => {
    const budget = await eurBudget(finance);
    const amount = amountLeaving(budget, available);
    if (amount === budget.amount) return; // the API refuses a change to the same amount
    await finance.call('PATCH', `/api/budgets/${budget.id}`, { amount, expected_amount: budget.amount, reason: 'Browser tests' });
  });
