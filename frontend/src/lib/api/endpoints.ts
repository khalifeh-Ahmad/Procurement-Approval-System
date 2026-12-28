import { apiRequest } from './client';
import type {
  ApproveInput,
  AssignmentInput,
  Budget,
  BudgetAmountInput,
  BudgetDetail,
  BudgetInput,
  Department,
  DraftInput,
  EmployeeRequestDetail,
  EmployeeRequestSummary,
  ForwardInput,
  Overview,
  Paginated,
  QuotationInput,
  RejectInput,
  RequestStatus,
  StaffRequestDetail,
  StaffRequestSummary,
  Supplier,
  SupplierInput,
  User,
  UserRef,
} from './types';

type Envelope<T> = { data: T };

const unwrap = <T>(promise: Promise<Envelope<T>>): Promise<T> => promise.then((body) => body.data);

function withQuery(path: string, query: Record<string, string | number | undefined>): string {
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value === undefined || value === '') continue;
    if (key === 'page' && Number(value) <= 1) continue;
    params.set(key, String(value));
  }
  const search = params.toString();

  return search ? `${path}?${search}` : path;
}

type ListQuery = { status?: RequestStatus; page?: number };

/** `me`: requests whose level-1 Manager is the caller (Managers only). `none`: requests without a Manager (staff). */
export type AssignedFilter = 'me' | 'none';

export const api = {
  login: (email: string, password: string) =>
    unwrap(apiRequest<Envelope<User>>('/api/login', { method: 'POST', body: { email, password } })),

  logout: () => apiRequest<void>('/api/logout', { method: 'POST' }),

  me: () => unwrap(apiRequest<Envelope<User>>('/api/me')),

  currencies: () => unwrap(apiRequest<Envelope<string[]>>('/api/currencies')),

  // ---- Employee ----

  listRequests: (query: ListQuery = {}) =>
    apiRequest<Paginated<EmployeeRequestSummary>>(withQuery('/api/requests', query)),

  getRequest: (id: number) => unwrap(apiRequest<Envelope<EmployeeRequestDetail>>(`/api/requests/${id}`)),

  createDraft: (input: DraftInput) =>
    unwrap(apiRequest<Envelope<EmployeeRequestDetail>>('/api/requests', { method: 'POST', body: input })),

  replaceDraft: (id: number, input: DraftInput) =>
    unwrap(apiRequest<Envelope<EmployeeRequestDetail>>(`/api/requests/${id}`, { method: 'PUT', body: input })),

  submit: (id: number) =>
    unwrap(apiRequest<Envelope<EmployeeRequestDetail>>(`/api/requests/${id}/submit`, { method: 'POST' })),

  // ---- Procurement (same read URLs; the API answers in the staff shape for staff roles) ----

  /**
   * Managers only: `approver: 'me'` is what is assigned to the caller at either level, in any status;
   * `actionable_for: 'me'` is what awaits their decision now.
   */
  listStaffRequests: (
    query: ListQuery & { assigned_to?: AssignedFilter; approver?: 'me'; actionable_for?: 'me' } = {},
  ) =>
    apiRequest<Paginated<StaffRequestSummary>>(withQuery('/api/requests', query)),

  getStaffRequest: (id: number) => unwrap(apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${id}`)),

  getOverview: () => unwrap(apiRequest<Envelope<Overview>>('/api/overview')),

  listSuppliers: (query: { search?: string; page?: number } = {}) =>
    apiRequest<Paginated<Supplier>>(withQuery('/api/suppliers', query)),

  createSupplier: (input: SupplierInput) =>
    unwrap(apiRequest<Envelope<Supplier>>('/api/suppliers', { method: 'POST', body: input })),

  updateSupplier: (id: number, input: SupplierInput) =>
    unwrap(apiRequest<Envelope<Supplier>>(`/api/suppliers/${id}`, { method: 'PATCH', body: input })),

  addQuotation: (requestId: number, input: QuotationInput) =>
    unwrap(
      apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${requestId}/quotations`, { method: 'POST', body: input }),
    ),

  updateQuotation: (requestId: number, quotationId: number, input: QuotationInput) =>
    unwrap(
      apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${requestId}/quotations/${quotationId}`, {
        method: 'PATCH',
        body: input,
      }),
    ),

  deleteQuotation: (requestId: number, quotationId: number) =>
    unwrap(
      apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${requestId}/quotations/${quotationId}`, {
        method: 'DELETE',
      }),
    ),

  forward: (requestId: number, input: ForwardInput) =>
    unwrap(apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${requestId}/forward`, { method: 'POST', body: input })),

  listManagers: () => unwrap(apiRequest<Envelope<UserRef[]>>('/api/managers')),

  assignManager: (requestId: number, input: AssignmentInput) =>
    unwrap(
      apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${requestId}/assignment`, { method: 'POST', body: input }),
    ),

  // ---- Manager (reads are the staff ones above) ----

  approve: (requestId: number, input: ApproveInput) =>
    unwrap(apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${requestId}/approve`, { method: 'POST', body: input })),

  reject: (requestId: number, input: RejectInput) =>
    unwrap(apiRequest<Envelope<StaffRequestDetail>>(`/api/requests/${requestId}/reject`, { method: 'POST', body: input })),

  // ---- Finance ----

  listDepartments: () => unwrap(apiRequest<Envelope<Department[]>>('/api/departments')),

  /** Without `year`, the budgets of every year. */
  listBudgets: (query: { year?: number; page?: number } = {}) =>
    apiRequest<Paginated<Budget>>(withQuery('/api/budgets', query)),

  getBudget: (id: number) => unwrap(apiRequest<Envelope<BudgetDetail>>(`/api/budgets/${id}`)),

  createBudget: (input: BudgetInput) =>
    unwrap(apiRequest<Envelope<BudgetDetail>>('/api/budgets', { method: 'POST', body: input })),

  changeBudgetAmount: (id: number, input: BudgetAmountInput) =>
    unwrap(apiRequest<Envelope<BudgetDetail>>(`/api/budgets/${id}`, { method: 'PATCH', body: input })),
};
