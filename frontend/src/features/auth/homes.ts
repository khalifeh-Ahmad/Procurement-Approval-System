import type { Role } from '@/lib/api/types';

/** Where each role's screens start. */
export const ROLE_HOMES: Record<Role, string> = {
  EMPLOYEE: '/requests',
  PROCUREMENT: '/procurement/requests',
  MANAGER: '/manager/requests',
};
