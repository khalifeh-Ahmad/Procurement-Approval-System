import type { EmployeeRequestDetail, User } from '@/lib/api/types';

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
