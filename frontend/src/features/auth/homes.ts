import type { Role } from '@/lib/api/types';

/** Where each role's screens start. Managers have no screens yet. */
export const ROLE_HOMES: Partial<Record<Role, string>> = {
  EMPLOYEE: '/requests',
  PROCUREMENT: '/procurement/requests',
};
