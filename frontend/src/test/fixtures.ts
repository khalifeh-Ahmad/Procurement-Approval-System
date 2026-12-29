import type { Budget, BudgetDetail, EmployeeRequestDetail, Overview, OverviewActionItem, Quotation, StaffHistoryEntry, StaffRequestDetail, Supplier, User } from '@/lib/api/types';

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

export const financeUser: User = { id: 5, name: 'Dev Finance', email: 'finance@procurement.test', role: 'FINANCE' };

export function quotation(overrides: Partial<Quotation> = {}): Quotation {
  return {
    id: 700,
    supplier_id: 10,
    supplier_name: 'Supplier A',
    total_amount: '3100.00',
    currency: 'EUR',
    approval_levels_if_selected: 1,
    fits_budget_if_selected: true,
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
    department: { id: 1, name: 'Operations' },
    budget: requestBudget(),
    assigned_manager: null,
    approval: null,
    approval_policy: { amount: '10000.00', currency: 'EUR' },
    items: [{ id: 1, description: 'Laptop', quantity: 2 }],
    quotation_revision: 0,
    quotations,
    forwarding: null,
    decision: null,
    approved_before_orders: false,
    order: null,
    orders_recorded_in_error: [],
    history: [
      { event: 'CREATED', from_status: null, to_status: 'DRAFT', actor: { id: 1, name: 'Dev Employee', role: 'EMPLOYEE' }, occurred_at: '2026-09-28T08:00:00Z', note: null, approval_level: null, forwarding_snapshot: null, assignment: null, order: null },
      { event: 'SUBMITTED', from_status: 'DRAFT', to_status: 'SUBMITTED', actor: { id: 1, name: 'Dev Employee', role: 'EMPLOYEE' }, occurred_at: '2026-09-28T08:20:11Z', note: null, approval_level: null, forwarding_snapshot: null, assignment: null, order: null },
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
      quotation({ id: 700, supplier_id: 10, supplier_name: 'Supplier A', total_amount: '3100.00', approval_levels_if_selected: null, fits_budget_if_selected: null }),
      quotation({ id: 701, supplier_id: 11, supplier_name: 'Supplier B', total_amount: '2950.00', approval_levels_if_selected: null, fits_budget_if_selected: null }),
    ],
  });
  const procurement = { id: 2, name: 'Dev Procurement', role: 'PROCUREMENT' as const };
  return {
    ...submitted,
    status: 'PENDING_APPROVAL',
    budget: requestBudget({ reserved_amount: '2950.00', available_amount: '57050.00' }),
    assigned_manager: { id: managerUser.id, name: managerUser.name },
    approval: { levels: 1, current_level: 1, threshold: { amount: '10000.00', currency: 'EUR' }, second_manager: null },
    approval_policy: null,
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
        approval_level: null,
        forwarding_snapshot: {
          selected_quotation_id: 701,
          supplier_name: 'Supplier B',
          total_amount: '2950.00',
          currency: 'EUR',
          recommendation_reason: 'Lowest price, 5-day delivery',
          quotation_revision: 2,
          assigned_manager: { id: managerUser.id, name: managerUser.name },
          approval_levels: 1,
          approval_threshold: '10000.00',
          second_manager: null,
          budget: { id: 7, department: { id: 1, name: 'Operations' }, year: 2027 },
        },
        assignment: null,
        order: null,
      },
    ],
    allowed_actions: ['approve', 'reject'],
    ...overrides,
  };
}

export const secondManager: User = { id: 4, name: 'Dev Manager Two', email: 'manager2@procurement.test', role: 'MANAGER' };

/**
 * A PENDING_APPROVAL request of 12000.00 EUR (Supplier B again) that needs two approvals: level 1 is
 * managerUser's, level 2 is secondManager's. At level 2, level 1 was approved with a comment.
 */
export function twoLevelRequest(level: 1 | 2, overrides: Partial<StaffRequestDetail> = {}): StaffRequestDetail {
  const request = pendingRequest();
  const second = { id: secondManager.id, name: secondManager.name };
  return {
    ...request,
    budget: requestBudget({ reserved_amount: '12000.00', available_amount: '48000.00' }),
    quotations: [request.quotations[0], { ...request.quotations[1], total_amount: '12000.00' }],
    approval: { levels: 2, current_level: level, threshold: { amount: '10000.00', currency: 'EUR' }, second_manager: second },
    history: [
      ...request.history.map((entry) =>
        entry.forwarding_snapshot
          ? {
              ...entry,
              forwarding_snapshot: { ...entry.forwarding_snapshot, total_amount: '12000.00', approval_levels: 2 as const, second_manager: second },
            }
          : entry,
      ),
      ...(level === 2 ? [firstApproval] : []),
    ],
    ...overrides,
  };
}

const firstApproval: StaffHistoryEntry = {
  event: 'LEVEL_1_APPROVED',
  from_status: 'PENDING_APPROVAL',
  to_status: 'PENDING_APPROVAL',
  actor: { id: managerUser.id, name: managerUser.name, role: 'MANAGER' },
  occurred_at: '2026-10-01T09:00:00Z',
  note: 'Needed this quarter',
  approval_level: 1,
  forwarding_snapshot: null,
  assignment: null,
  order: null,
};

/** `request` after a Manager's decision, as the API returns it to a Manager (no actions). */
export function decided(
  request: StaffRequestDetail,
  outcome: 'APPROVED' | 'REJECTED',
  note: string | null,
  manager: User = managerUser,
): StaffRequestDetail {
  const decidedBy = { id: manager.id, name: manager.name, role: manager.role };
  const decidedAt = '2026-10-02T09:14:03Z';
  const level = request.approval?.current_level ?? 1;
  return {
    ...request,
    status: outcome,
    allowed_actions: [],
    decision: { outcome, note, decided_by: decidedBy, decided_at: decidedAt, approval_level: level },
    history: [
      ...request.history,
      { event: outcome, from_status: 'PENDING_APPROVAL', to_status: outcome, actor: decidedBy, occurred_at: decidedAt, note, approval_level: level, forwarding_snapshot: null, assignment: null, order: null },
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
    approval_level: null,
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

/** A budget as the list returns it (contract §2.7): Operations, 2027, EUR 60000.00. */
export function budget(overrides: Partial<Budget> = {}): Budget {
  return {
    id: 7,
    department: { id: 1, name: 'Operations' },
    year: 2027,
    currency: 'EUR',
    amount: '60000.00',
    reserved_amount: '0.00',
    approved_amount: '0.00',
    available_amount: '60000.00',
    created_at: '2026-12-28T10:00:00Z',
    updated_at: '2026-12-29T09:30:00Z',
    ...overrides,
  };
}

/** The same budget as a staff request detail shows it (contract §3.2). */
export function requestBudget(overrides: Partial<Budget> = {}): StaffRequestDetail['budget'] {
  const { id, department, year, currency, amount, reserved_amount, approved_amount, available_amount } = budget(overrides);
  return { id, department, year, currency, amount, reserved_amount, approved_amount, available_amount };
}

/** The same budget with its history: created with 50000.00, then raised to 60000.00. */
export function budgetDetail(overrides: Partial<BudgetDetail> = {}): BudgetDetail {
  const finance = { id: financeUser.id, name: financeUser.name };
  return {
    ...budget(),
    changes: [
      { previous_amount: null, new_amount: '50000.00', reason: 'Plan 2027', changed_by: finance, occurred_at: '2026-12-28T10:00:00Z' },
      { previous_amount: '50000.00', new_amount: '60000.00', reason: 'Two more hires', changed_by: finance, occurred_at: '2026-12-29T09:30:00Z' },
    ],
    ...overrides,
  };
}
