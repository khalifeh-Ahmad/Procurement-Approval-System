import type { EmployeeRequestDetail, Overview, OverviewActionItem, Quotation, StaffRequestDetail, Supplier, User } from '@/lib/api/types';

export const employee: User = { id: 1, name: 'Dev Employee', email: 'employee@procurement.test', role: 'EMPLOYEE' };

export function draft(overrides: Partial<EmployeeRequestDetail> = {}): EmployeeRequestDetail {
  return {
    id: 42,
    title: 'Laptops',
    justification: null,
    currency: null,
    status: 'DRAFT',
    items: [{ id: 1, description: 'Laptop', quantity: null }],
    decision: null,
    history: [
      { event: 'CREATED', from_status: null, to_status: 'DRAFT', actor_role: 'EMPLOYEE', occurred_at: '2026-09-28T08:00:00Z', note: null },
    ],
    allowed_actions: ['edit', 'submit'],
    created_at: '2026-09-28T08:00:00Z',
    updated_at: '2026-09-28T08:00:00Z',
    ...overrides,
  };
}

export const procurementUser: User = {
  id: 2,
  name: 'Dev Procurement',
  email: 'procurement@procurement.test',
  role: 'PROCUREMENT',
};

export function quotation(overrides: Partial<Quotation> = {}): Quotation {
  return {
    id: 700,
    supplier_id: 10,
    supplier_name: 'Supplier A',
    total_amount: '3100.00',
    currency: 'EUR',
    updated_at: '2026-09-30T10:01:00Z',
    ...overrides,
  };
}

export function supplier(overrides: Partial<Supplier> = {}): Supplier {
  return {
    id: 10,
    name: 'Supplier A',
    contact_details: null,
    created_at: '2026-09-01T00:00:00Z',
    updated_at: '2026-09-01T00:00:00Z',
    ...overrides,
  };
}

/** A SUBMITTED request as Procurement sees it (contract §3.2). */
export function staffRequest(overrides: Partial<StaffRequestDetail> = {}): StaffRequestDetail {
  const quotations = overrides.quotations ?? [];
  return {
    id: 42,
    title: 'Laptops for new hires',
    justification: 'Two developers start on 3 November.',
    currency: 'EUR',
    status: 'SUBMITTED',
    owner: { id: 1, name: 'Dev Employee' },
    assigned_manager: null,
    items: [{ id: 1, description: 'Laptop', quantity: 2 }],
    quotation_revision: 0,
    quotations,
    forwarding: null,
    decision: null,
    history: [
      { event: 'CREATED', from_status: null, to_status: 'DRAFT', actor: { id: 1, name: 'Dev Employee', role: 'EMPLOYEE' }, occurred_at: '2026-09-28T08:00:00Z', note: null, forwarding_snapshot: null, assignment: null },
      { event: 'SUBMITTED', from_status: 'DRAFT', to_status: 'SUBMITTED', actor: { id: 1, name: 'Dev Employee', role: 'EMPLOYEE' }, occurred_at: '2026-09-28T08:20:11Z', note: null, forwarding_snapshot: null, assignment: null },
    ],
    allowed_actions:
      quotations.length > 0
        ? ['add_quotation', 'update_quotation', 'delete_quotation', 'forward']
        : ['add_quotation', 'update_quotation', 'delete_quotation'],
    created_at: '2026-09-28T08:00:00Z',
    updated_at: '2026-09-30T10:07:30Z',
    ...overrides,
  };
}

export const managerUser: User = { id: 3, name: 'Dev Manager', email: 'manager@procurement.test', role: 'MANAGER' };

/** A PENDING_APPROVAL request as the Manager sees it (contract §3.4): Supplier B (701) recommended. */
export function pendingRequest(overrides: Partial<StaffRequestDetail> = {}): StaffRequestDetail {
  const submitted = staffRequest({
    quotation_revision: 2,
    quotations: [
      quotation({ id: 700, supplier_id: 10, supplier_name: 'Supplier A', total_amount: '3100.00' }),
      quotation({ id: 701, supplier_id: 11, supplier_name: 'Supplier B', total_amount: '2950.00' }),
    ],
  });
  const procurement = { id: 2, name: 'Dev Procurement', role: 'PROCUREMENT' as const };
  return {
    ...submitted,
    status: 'PENDING_APPROVAL',
    assigned_manager: { id: managerUser.id, name: managerUser.name },
    forwarding: {
      selected_quotation_id: 701,
      recommendation_reason: 'Lowest price, 5-day delivery',
      forwarded_by: procurement,
      forwarded_at: '2026-09-30T13:05:40Z',
    },
    history: [
      ...submitted.history,
      {
        event: 'FORWARDED',
        from_status: 'SUBMITTED',
        to_status: 'PENDING_APPROVAL',
        actor: procurement,
        occurred_at: '2026-09-30T13:05:40Z',
        note: null,
        forwarding_snapshot: {
          selected_quotation_id: 701,
          supplier_name: 'Supplier B',
          total_amount: '2950.00',
          currency: 'EUR',
          recommendation_reason: 'Lowest price, 5-day delivery',
          quotation_revision: 2,
          assigned_manager: { id: managerUser.id, name: managerUser.name },
        },
        assignment: null,
      },
    ],
    allowed_actions: ['approve', 'reject'],
    ...overrides,
  };
}

/** `request` after a Manager's decision, as the API returns it (every role gets no actions). */
export function decided(
  request: StaffRequestDetail,
  outcome: 'APPROVED' | 'REJECTED',
  note: string | null,
  manager: User = managerUser,
): StaffRequestDetail {
  const decidedBy = { id: manager.id, name: manager.name, role: manager.role };
  const decidedAt = '2026-10-02T09:14:03Z';
  return {
    ...request,
    status: outcome,
    allowed_actions: [],
    decision: { outcome, note, decided_by: decidedBy, decided_at: decidedAt },
    history: [
      ...request.history,
      { event: outcome, from_status: 'PENDING_APPROVAL', to_status: outcome, actor: decidedBy, occurred_at: decidedAt, note, forwarding_snapshot: null, assignment: null },
    ],
  };
}

/** A request in `needs_action` as Procurement gets it (contract §3.5): SUBMITTED, nothing selected. */
export function actionItem(overrides: Partial<OverviewActionItem> = {}): OverviewActionItem {
  return {
    id: 100,
    title: 'Laptops for new hires',
    status: 'SUBMITTED',
    owner: { id: 1, name: 'Dev Employee' },
    currency: 'EUR',
    selected_amount: null,
    waiting_since: '2026-12-02T13:05:40Z',
    ...overrides,
  };
}

/** GET /api/overview (contract §3.5): January to December 2026, the current month last. */
export function overview(overrides: Partial<Overview> = {}): Overview {
  const submitted = [1, 0, 2, 3, 4, 5, 3, 6, 4, 5, 7, 2];
  const approved = [0, 1, 0, 2, 3, 4, 2, 5, 3, 4, 5, 1];
  const rejected = [0, 0, 1, 0, 1, 0, 1, 0, 1, 0, 1, 2];
  return {
    status_counts: { SUBMITTED: 4, PENDING_APPROVAL: 8, APPROVED: 30, REJECTED: 7 },
    unassigned_pending: 0,
    monthly: submitted.map((count, i) => ({
      month: `2026-${String(i + 1).padStart(2, '0')}`,
      submitted: count,
      approved: approved[i],
      rejected: rejected[i],
    })),
    approved_value: [
      { currency: 'EUR', total_amount: '18250.00' },
      { currency: 'USD', total_amount: '4100.50' },
    ],
    needs_action: { total: 1, items: [actionItem()] },
    ...overrides,
  };
}
