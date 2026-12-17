// Shapes from docs/api-contract.md. Only what the Employee, Procurement and Manager journeys read or send.
// Employee and staff shapes are separate types: Employee screens never receive staff fields.

export type Role = 'EMPLOYEE' | 'PROCUREMENT' | 'MANAGER';

export type RequestStatus = 'DRAFT' | 'SUBMITTED' | 'PENDING_APPROVAL' | 'APPROVED' | 'REJECTED';

/** Staff history events. The two Manager assignment events do not change the status and may repeat. */
export type AuditEvent =
  | 'CREATED'
  | 'SUBMITTED'
  | 'FORWARDED'
  | 'APPROVED'
  | 'REJECTED'
  | 'MANAGER_ASSIGNED'
  | 'MANAGER_REASSIGNED';

/** The Employee sees both Manager assignment events as one generic event, without names or reason. */
export type EmployeeAuditEvent = Exclude<AuditEvent, 'MANAGER_ASSIGNED' | 'MANAGER_REASSIGNED'> | 'MANAGER_ASSIGNMENT_CHANGED';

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
  event: EmployeeAuditEvent;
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

// ---- Staff (Procurement/Manager) shapes, §3.2–3.5. Never used by Employee screens. ----

/** A user named in staff responses (the assigned Manager, a Manager to choose from). */
export interface UserRef {
  id: number;
  name: string;
}

export interface Actor {
  id: number;
  name: string;
  role: Role;
}

/** A quotation. `total_amount` is a decimal string ("2950.00"), never a number. */
export interface Quotation {
  id: number;
  supplier_id: number;
  /** The supplier's name when this supplier was chosen for the quotation, not its current name. */
  supplier_name: string;
  total_amount: string;
  currency: string;
  updated_at: string;
}

export interface Forwarding {
  selected_quotation_id: number;
  recommendation_reason: string;
  forwarded_by: Actor | null;
  forwarded_at: string | null;
}

/** Copy taken when the request was forwarded; later changes never alter it. */
export interface ForwardingSnapshot {
  selected_quotation_id: number;
  supplier_name: string;
  total_amount: string;
  currency: string;
  recommendation_reason: string;
  quotation_revision: number;
  /** The Manager chosen at forwarding; null on requests forwarded before Managers were assigned. */
  assigned_manager: UserRef | null;
}

/** Details of a MANAGER_ASSIGNED / MANAGER_REASSIGNED entry. Staff-only, the reason included. */
export interface AssignmentChange {
  previous_manager: UserRef | null;
  assigned_manager: UserRef;
  reason: string;
}

export interface StaffHistoryEntry {
  event: AuditEvent;
  from_status: RequestStatus | null;
  to_status: RequestStatus;
  actor: Actor;
  occurred_at: string;
  note: string | null;
  forwarding_snapshot: ForwardingSnapshot | null;
  assignment: AssignmentChange | null;
}

export interface StaffDecision {
  outcome: 'APPROVED' | 'REJECTED';
  note: string | null;
  decided_by: Actor;
  decided_at: string;
}

export interface StaffRequestDetail {
  id: number;
  title: string | null;
  justification: string | null;
  currency: string | null;
  status: RequestStatus;
  owner: { id: number; name: string };
  /** The CURRENT responsible Manager: only they may decide. Null before forwarding and on legacy requests. */
  assigned_manager: UserRef | null;
  items: Item[];
  /** +1 on every quotation create/edit/delete; forwarding must name the revision the user saw. */
  quotation_revision: number;
  quotations: Quotation[];
  forwarding: Forwarding | null;
  decision: StaffDecision | null;
  history: StaffHistoryEntry[];
  allowed_actions: string[];
  created_at: string;
  updated_at: string;
}

export interface StaffRequestSummary {
  id: number;
  title: string | null;
  status: RequestStatus;
  currency: string | null;
  owner: { id: number; name: string };
  assigned_manager: UserRef | null;
  created_at: string;
  updated_at: string;
}

/** One UTC month ("2026-12") of business events. */
export interface OverviewMonth {
  month: string;
  submitted: number;
  approved: number;
  rejected: number;
}

/** A request waiting for the current user. */
export interface OverviewActionItem {
  id: number;
  title: string | null;
  status: RequestStatus;
  owner: UserRef;
  currency: string | null;
  /** Decimal string; null while no quotation is selected. */
  selected_amount: string | null;
  waiting_since: string;
}

/** GET /api/overview (§2.6). Every figure covers all non-draft requests; only `needs_action` is personal. */
export interface Overview {
  status_counts: Record<Exclude<RequestStatus, 'DRAFT'>, number>;
  unassigned_pending: number;
  /** Always 12 entries, oldest first, ending with the current month. */
  monthly: OverviewMonth[];
  /** One decimal-string total per currency; never add them together. */
  approved_value: { currency: string; total_amount: string }[];
  /** `total` counts every waiting request; `items` holds at most 6, longest waiting first. */
  needs_action: { total: number; items: OverviewActionItem[] };
}

export interface Supplier {
  id: number;
  name: string;
  contact_details: string | null;
  created_at: string;
  updated_at: string;
}

export interface SupplierInput {
  name: string | null;
  contact_details: string | null;
}

/** Quotation create body; PATCH takes any subset. Money stays a string end to end. */
export interface QuotationInput {
  supplier_id: number | null;
  total_amount: string | null;
  currency: string | null;
}

export interface ForwardInput {
  /** null when nothing is selected; the API reports it as a field error. */
  selected_quotation_id: number | null;
  recommendation_reason: string;
  /** The `quotation_revision` the user last saw. A mismatch is 409 QUOTATIONS_CHANGED. */
  expected_quotation_revision: number;
  /** null when no Manager is chosen; the API reports it as a field error. */
  assigned_manager_id: number | null;
}

/** Assign or change the Manager of a PENDING_APPROVAL request (Procurement only). */
export interface AssignmentInput {
  assigned_manager_id: number | null;
  /** The current Manager this screen shows (null if none). A mismatch is 409 ASSIGNMENT_CHANGED. */
  expected_assigned_manager_id: number | null;
  /** Internal: staff see it in the history, the requester never does. */
  reason: string;
}

/** Approve body: the comment is optional; blank is stored as null. Visible to the requester. */
export interface ApproveInput {
  comment: string | null;
}

/** Reject body: the reason is required and non-blank. Visible to the requester. */
export interface RejectInput {
  reason: string;
}
