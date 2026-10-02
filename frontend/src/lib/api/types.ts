// Shapes from docs/api-contract.md. Only what the Employee journey reads or sends.

export type Role = 'EMPLOYEE' | 'PROCUREMENT' | 'MANAGER';

export type RequestStatus = 'DRAFT' | 'SUBMITTED' | 'PENDING_APPROVAL' | 'APPROVED' | 'REJECTED';

export type AuditEvent = 'CREATED' | 'SUBMITTED' | 'FORWARDED' | 'APPROVED' | 'REJECTED';

export interface User {
  id: number;
  name: string;
  email: string;
  role: Role;
}

export interface Item {
  id: number;
  description: string | null;
  quantity: number | null;
}

/** Employee history entry (§3.1): actor role only, never a name or forwarding detail. */
export interface EmployeeHistoryEntry {
  event: AuditEvent;
  from_status: RequestStatus | null;
  to_status: RequestStatus;
  actor_role: Role;
  occurred_at: string;
  note: string | null;
}

/** The Manager's decision as the Employee sees it; `note` is the comment or reason, verbatim. */
export interface EmployeeDecision {
  outcome: 'APPROVED' | 'REJECTED';
  note: string | null;
  decided_at: string;
}

export interface EmployeeRequestDetail {
  id: number;
  title: string | null;
  justification: string | null;
  currency: string | null;
  status: RequestStatus;
  items: Item[];
  decision: EmployeeDecision | null;
  history: EmployeeHistoryEntry[];
  /** UI hint computed by the backend; the server enforces every action regardless. */
  allowed_actions: string[];
  created_at: string;
  updated_at: string;
}

export interface EmployeeRequestSummary {
  id: number;
  title: string | null;
  status: RequestStatus;
  currency: string | null;
  created_at: string;
  updated_at: string;
}

export interface PageMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface Paginated<T> {
  data: T[];
  meta: PageMeta;
}

/** Body of POST/PUT /api/requests: every key present, values may be null, items may be empty. */
export interface DraftInput {
  title: string | null;
  justification: string | null;
  currency: string | null;
  items: { description: string | null; quantity: number | null }[];
}
