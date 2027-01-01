// Shapes from docs/api-contract.md. Only what the Employee, Procurement, Manager and Finance journeys read or send.
// Employee and staff shapes are separate types: Employee screens never receive staff fields.

export type Role = 'EMPLOYEE' | 'PROCUREMENT' | 'MANAGER' | 'FINANCE';

export type RequestStatus = 'DRAFT' | 'SUBMITTED' | 'PENDING_APPROVAL' | 'APPROVED' | 'REJECTED';

/**
 * Staff history events. The two Manager assignment events do not change the status and may repeat.
 * LEVEL_1_APPROVED is the first of two approvals: the request stays PENDING_APPROVAL.
 * The order events keep it APPROVED; the API does not record the cancellation events and ORDER_CLOSED yet.
 */
export type AuditEvent =
  | 'CREATED'
  | 'SUBMITTED'
  | 'FORWARDED'
  | 'LEVEL_1_APPROVED'
  | 'APPROVED'
  | 'REJECTED'
  | 'MANAGER_ASSIGNED'
  | 'MANAGER_REASSIGNED'
  | 'ORDER_ISSUED'
  | 'ORDER_CORRECTION_REQUESTED'
  | 'ORDER_CORRECTION_WITHDRAWN'
  | 'ORDER_CORRECTION_DECLINED'
  | 'ORDER_RECORDED_IN_ERROR'
  | 'ORDER_CANCELLATION_REQUESTED'
  | 'ORDER_CANCELLATION_WITHDRAWN'
  | 'ORDER_CANCELLATION_DECLINED'
  | 'ORDER_CANCELLED'
  | 'ORDER_CLOSED';

/**
 * The Employee sees both Manager assignment events as one generic event, without names or reason, and of the
 * order events only these four.
 */
export type EmployeeAuditEvent =
  | Exclude<AuditEvent, 'MANAGER_ASSIGNED' | 'MANAGER_REASSIGNED' | `ORDER_${string}`>
  | 'MANAGER_ASSIGNMENT_CHANGED'
  | 'ORDER_ISSUED'
  | 'ORDER_RECORDED_IN_ERROR'
  | 'ORDER_CANCELLED'
  | 'ORDER_CLOSED';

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

/** A request needs one approval or two, in order. */
export type ApprovalLevel = 1 | 2;

/** The demo policy: an amount at or above this one needs two approvals. A decimal string, never a number. */
export interface ApprovalThreshold {
  amount: string;
  currency: string;
}

/** A quotation. `total_amount` is a decimal string ("2950.00"), never a number. */
export interface Quotation {
  id: number;
  supplier_id: number;
  /** The supplier's name when this supplier was chosen for the quotation, not its current name. */
  supplier_name: string;
  total_amount: string;
  currency: string;
  /** How many approvals forwarding this quotation would need. Null once the request is no longer SUBMITTED. */
  approval_levels_if_selected: ApprovalLevel | null;
  /** Whether the available budget covers it; false without a budget. Null once the request is no longer SUBMITTED. */
  fits_budget_if_selected: boolean | null;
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
  /** These three are null on requests forwarded before two-level approval; second_manager also with one level. */
  approval_levels: ApprovalLevel | null;
  approval_threshold: string | null;
  second_manager: UserRef | null;
  /** Where the amount was reserved; null on requests forwarded before budgets were used. */
  budget: Pick<Budget, 'id' | 'department' | 'year'> | null;
}

/** Details of a MANAGER_ASSIGNED / MANAGER_REASSIGNED entry. Staff-only, the reason included. */
export interface AssignmentChange {
  previous_manager: UserRef | null;
  assigned_manager: UserRef;
  reason: string;
}

/** Every status but RECORDED_IN_ERROR counts as the request's order. The API does not write the CANCELLATION_ statuses, CLOSED and CANCELLED yet. */
export type OrderStatus =
  | 'ISSUED'
  | 'CORRECTION_REQUESTED'
  | 'CORRECTION_DECLINED'
  | 'CANCELLATION_REQUESTED'
  | 'CANCELLATION_DECLINED'
  | 'CLOSED'
  | 'CANCELLED'
  | 'RECORDED_IN_ERROR';

/** An order as Procurement recorded it: a copy of the approved quotation and the requested items. */
export interface Order {
  id: number;
  status: Exclude<OrderStatus, 'RECORDED_IN_ERROR'>;
  /** The UTC day Procurement says it placed the order ("2026-10-05"), not when it was recorded. */
  placed_on: string;
  supplier_name: string;
  total_amount: string;
  currency: string;
  /** `id` is the order line's, not the requested item's. `received_quantity` is always null so far. */
  items: { id: number; description: string; quantity: number; received_quantity: number | null }[];
  /** The correction that is pending or was declined; `status` says which. Null on every other status. */
  unsettled_request: {
    /** Sent back to withdraw, decline or confirm this request, or to replace it after a decline. */
    id: number;
    reason: string;
    requested_by: Actor;
    requested_at: string;
    /** The Manager who gave the final approval: the only one who may confirm or decline. */
    confirming_manager: UserRef;
    /** Null while pending. */
    decline_reason: string | null;
  } | null;
}

/** Details of an ORDER_… entry. Staff-only. What does not apply to the event is null. */
export interface OrderEntryDetails {
  order_id: number;
  placed_on: string | null;
  correction_request_id: number | null;
  cancellation_request_id: number | null;
  replaces_request_id: number | null;
  reason: string | null;
  note: string | null;
  released_amount: string | null;
}

export interface StaffHistoryEntry {
  event: AuditEvent;
  from_status: RequestStatus | null;
  to_status: RequestStatus;
  actor: Actor;
  occurred_at: string;
  note: string | null;
  /** The level a decision or Manager assignment belongs to; null on every other event. */
  approval_level: ApprovalLevel | null;
  forwarding_snapshot: ForwardingSnapshot | null;
  assignment: AssignmentChange | null;
  order: OrderEntryDetails | null;
}

export interface StaffDecision {
  outcome: 'APPROVED' | 'REJECTED';
  note: string | null;
  decided_by: Actor;
  decided_at: string;
  approval_level: ApprovalLevel;
}

/** Where a forwarded request stands. `current_level` stays at the level that decided. */
export interface ApprovalProgress {
  levels: ApprovalLevel;
  current_level: ApprovalLevel;
  /** The level-2 Manager; null with one level. The level-1 Manager is `assigned_manager`. */
  second_manager: UserRef | null;
}

export interface StaffRequestDetail {
  id: number;
  title: string | null;
  justification: string | null;
  currency: string | null;
  status: RequestStatus;
  owner: { id: number; name: string };
  /** The owner's department when submitting. Null: forwarded before departments existed. */
  department: { id: number; name: string } | null;
  /**
   * While SUBMITTED the budget forwarding would use now, afterwards the one it used, with its current figures.
   * Null: none exists, or forwarded before budgets were used.
   */
  budget: Omit<Budget, 'created_at' | 'updated_at'> | null;
  /** The level-1 Manager (the one who approved, once level 1 has). Null before forwarding and on legacy requests. */
  assigned_manager: UserRef | null;
  /** Null before forwarding. `threshold` is the one frozen at forwarding; null on older requests (one level). */
  approval: (ApprovalProgress & { threshold: ApprovalThreshold | null }) | null;
  /** What forwarding would apply now; null once the request is no longer SUBMITTED. */
  approval_policy: ApprovalThreshold | null;
  items: Item[];
  /** +1 on every quotation create/edit/delete; forwarding must name the revision the user saw. */
  quotation_revision: number;
  quotations: Quotation[];
  forwarding: Forwarding | null;
  decision: StaffDecision | null;
  /** Approved before orders were recorded here: `order` stays null, which says nothing about a purchase. */
  approved_before_orders: boolean;
  /** The order that counts; null when none is recorded. */
  order: Order | null;
  /** Kept records of orders that were never placed, newest first. */
  orders_recorded_in_error: Pick<Order, 'id' | 'placed_on'>[];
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
  approval: ApprovalProgress | null;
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
  /** The level that waits for this Manager; null for Procurement. */
  approval_level: ApprovalLevel | null;
  /** When it began waiting here: submitted, forwarded, or (level 2) approved at level 1. */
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
  /** The level-2 Manager; null when the amount needs one approval (the API refuses a Manager then). */
  second_manager_id: number | null;
}

/** Assign or change the Manager of one level of a PENDING_APPROVAL request (Procurement only). */
export interface AssignmentInput {
  level: ApprovalLevel;
  assigned_manager_id: number | null;
  /** That level's Manager as this screen shows it (null if none). A mismatch is 409 ASSIGNMENT_CHANGED. */
  expected_assigned_manager_id: number | null;
  /** Internal: staff see it in the history, the requester never does. */
  reason: string;
}

/** Approve body: the comment is optional; blank is stored as null. Visible to the requester. */
export interface ApproveInput {
  comment: string | null;
  /** The level on screen. A mismatch is 409 APPROVAL_LEVEL_CHANGED. */
  expected_approval_level: ApprovalLevel;
}

/** Reject body: the reason is required and non-blank. Visible to the requester. */
export interface RejectInput {
  reason: string;
  /** As in ApproveInput. */
  expected_approval_level: ApprovalLevel;
}

// ---- Finance shapes, §2.7. Staff see the figures of one budget in the request detail (§3.2), Employees
// nothing. Every amount is a decimal string. ----

export interface Department {
  id: number;
  name: string;
}

/** One department, calendar year (UTC) and currency. Budgets of different currencies are never added together. */
export interface Budget {
  id: number;
  department: Department;
  year: number;
  currency: string;
  /** The limit Finance set. */
  amount: string;
  reserved_amount: string;
  /** Permission to buy, not money paid. */
  approved_amount: string;
  /** What is neither reserved nor approved, computed by the API. */
  available_amount: string;
  created_at: string;
  updated_at: string;
}

/** The creation of a budget (`previous_amount` null) or a change of its amount. */
export interface BudgetChange {
  previous_amount: string | null;
  new_amount: string;
  reason: string;
  changed_by: UserRef;
  occurred_at: string;
}

/** `changes` is oldest first. */
export interface BudgetDetail extends Budget {
  changes: BudgetChange[];
}

export interface BudgetInput {
  department_id: number | null;
  /** The current or next UTC year. */
  year: number | null;
  currency: string | null;
  amount: string | null;
  reason: string;
}

/** Only the amount of a budget can change. */
export interface BudgetAmountInput {
  amount: string | null;
  /** The amount this screen shows. A mismatch is 409 BUDGET_CHANGED. */
  expected_amount: string;
  reason: string;
}
