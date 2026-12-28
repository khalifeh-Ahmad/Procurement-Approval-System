import type { Role } from '@/lib/api/types';

/** Where each role's screens start: staff on their Overview, Employees on their own requests, Finance on budgets. */
export const ROLE_HOMES: Record<Role, string> = {
  EMPLOYEE: '/requests',
  PROCUREMENT: '/procurement',
  MANAGER: '/manager',
  FINANCE: '/finance',
};
