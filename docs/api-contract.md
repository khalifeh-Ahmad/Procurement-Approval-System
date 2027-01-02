# Procurement & Approval System — API Contract

Source of truth together with MVP requirements (revision 2) and the conceptual data model.

## Changelog

| Version | Change |
|---|---|
| 1.1 | Audit scope stated explicitly: only CREATED, SUBMITTED, FORWARDED, APPROVED, REJECTED create business audit entries (§7). |
| 1.1 | The error-check order (§2) is a *logical* contract — which status wins when several apply — not a promise about middleware execution order. |
| 1.1 | CSRF token mismatch returns Laravel's standard **419**; it is no longer remapped to 403 (§4, §6). |
| 1.1 | Abbreviated JSON examples are labelled **partial**; every success body uses the `{ "data": … }` envelope (§3). |
| 1.1 | Audit uniqueness: generated `step` (CREATED=0, SUBMITTED=1, FORWARDED=2, APPROVED=3, REJECTED=3) with `UNIQUE(purchase_request_id, step)` (see §7 note). An interim `UNIQUE(request_id, event)` was withdrawn: it allowed both APPROVED and REJECTED on one request. |
| 1.1 | Session cookies are the only login mechanism. No endpoint issues Sanctum bearer tokens, and `User` does not use `HasApiTokens`, so bearer tokens are never accepted. |
| 1.1 | Login from an origin not in `SANCTUM_STATEFUL_DOMAINS` is refused with 403 `STATEFUL_ORIGIN_REQUIRED` (no session can exist there). |
| 1.2 | Money input must be a decimal string too; a JSON number `total_amount` is 422 `VALIDATION_FAILED` (Conventions). |
| 1.2 | `GET /api/suppliers` takes an optional `search` (case-insensitive substring of the name), combinable with `page` (§2.3). |
| 1.2 | Quotation create/edit/delete on APPROVED/REJECTED is 409 `REQUEST_FINAL`; PENDING_APPROVAL stays 409 `QUOTATIONS_LOCKED` (§2.3). |
| 1.2 | Quotation PATCH retakes the `supplier_name` snapshot only when `supplier_id` changes to a different supplier (§2.3). |
| 1.3 | Forwarding finalised (§2.3, §3.3): input rules, the order of its 409/422 checks, and that it leaves `quotation_revision` unchanged. |
| 1.3 | A selected quotation that is not one of the request's (including an unknown id) is 422 `VALIDATION_FAILED` on `errors.selected_quotation_id` (§8.10). |
| 1.3 | `forward` is in `allowed_actions` only for Procurement on a SUBMITTED request with at least one quotation; the server still returns 422 `NO_QUOTATIONS` (§3.2, §8.11). |
| 1.3 | `forwarding.forwarded_by` / `forwarded_at` are read from the FORWARDED audit entry; the entry's `forwarding_snapshot` is a historical copy (§3.3, §7). |
| 1.3 | Database backstops for forwarding: the selection must be one of the request's own quotations, and selection + non-blank reason exist exactly in PENDING_APPROVAL/APPROVED/REJECTED (§7). |
| 1.4 | Manager decisions finalised (§2.4.1): input rules, `ALREADY_DECIDED` (APPROVED/REJECTED) vs `NOT_PENDING_APPROVAL` (SUBMITTED), 422 input before 409 state. |
| 1.4 | `comment` on approve is optional; missing, empty or whitespace-only is stored as null. Comment and reason are at most 2000 characters, trimmed (§8.4, §8.9). |
| 1.4 | The approval comment / rejection reason is the decision's audit `note`, and is visible to the Employee as `decision.note` and in the history (§3.1, §3.4). No server-side text filter; the UI must warn the Manager (§5.1, §8.13). |
| 1.4 | `approve`/`reject` are in `allowed_actions` only for a Manager on a PENDING_APPROVAL request (§3.4). |
| 1.4 | Database backstop for decisions: a CHECK on the APPROVED/REJECTED entry's shape (from PENDING_APPROVAL, matching `to_status`, by a MANAGER, REJECTED with a non-blank note), in addition to `UNIQUE(purchase_request_id, step)` (§7). |
| 2.0 | One responsible Manager per forwarded request (§2.5). `forward` requires `assigned_manager_id` (any MANAGER user). Staff shapes gain `assigned_manager` (current) and `forwarding_snapshot.assigned_manager` (chosen at forwarding, never changes). |
| 2.0 | Every Manager still sees every non-draft request, but only the assigned Manager may decide: 403 `NOT_ASSIGNED_MANAGER`, decided under the row lock **after** the state checks (§2, §2.4.1). `approve`/`reject` are in `allowed_actions` only for the assigned Manager. |
| 2.0 | `POST /api/requests/{id}/assignment` (Procurement only): assign the first Manager of a legacy request or reassign, with a required internal reason and `expected_assigned_manager_id` (409 `ASSIGNMENT_CHANGED` when stale). New audit events MANAGER_ASSIGNED / MANAGER_REASSIGNED (§7). Legacy PENDING_APPROVAL requests without a Manager cannot be decided until assigned; nobody is assigned automatically. |
| 2.0 | `GET /api/managers` (Procurement only). `GET /api/requests?assigned_to=me` (Managers) / `assigned_to=none` (staff). |
| 2.0 | Employee history shows both assignment events as one generic `MANAGER_ASSIGNMENT_CHANGED` with `actor_role` only: never Manager names, ids or the reason (§5). |
| 2.0 (schema) | Approval-level columns and database backstops for the planned two-level approval (§7). Schema only: no endpoint, request body or response changes, every request still has one level, and nothing about levels is returned. |
| 2.1 | `GET /api/overview` (Procurement and Managers): read-only dashboard figures over every non-draft request, plus the requests waiting for the caller (§2.6, §3.5). No other endpoint changes. |
| 2.2 | Two-level approval by amount (§2.3.1, §2.4.1). A **demo policy** (not a business rule, and not an exchange-rate equivalence): `10000.00` in each of EUR, USD, GBP. A selected quotation at or above the threshold of its own currency needs two Manager approvals, below it one; exact decimal comparison, never a conversion. The threshold, the number of levels and both Managers are frozen at forwarding (the Managers may still be reassigned). Requests forwarded before v2.2 stay one level (grandfathered). |
| 2.2 | **Breaking request bodies:** `forward` requires `second_manager_id` (present, `null` for one level); `approve`/`reject` require `expected_approval_level`; `assignment` requires `level`, and `expected_assigned_manager_id` is that level's current Manager. |
| 2.2 | Approving level 1 of two records LEVEL_1_APPROVED and keeps the request PENDING_APPROVAL at level 2; approving the last level, or rejecting at any level, is final. Only the Manager of the **current** level may decide (403 `NOT_ASSIGNED_MANAGER`). A stale level is 409 `APPROVAL_LEVEL_CHANGED` with `details.current_approval_level` (§2.4.1, §2.5, §4). |
| 2.2 | Once level 1 has approved, its Manager can no longer be changed; level 2 may be reassigned at either level; the two Managers always differ (§2.5). `allowed_actions` gains `assign_second_manager`; `assign_manager` is offered only while the current level is 1. |
| 2.2 | `GET /api/requests?actionable_for=me` (Managers): requests awaiting the caller's decision now (§2.1.1). `assigned_to=me` is unchanged: it is the **level-1** Manager only, in any status. `approver=me` (Managers): requests currently assigned to the caller at **either** level, in any status, so it includes those a level-2 Manager has decided. |
| 2.2 | Staff shapes gain `approval`, `approval_policy`, `approval_levels_if_selected`, `approval_level` and three `forwarding_snapshot` fields (§3.2–§3.4). |
| 2.2 | Overview: a Manager's `needs_action` is exactly `actionable_for=me`. At level 2, `waiting_since` is the time of the first approval, not of forwarding. Items gain `approval_level`. A first approval is not counted as an approval (§2.6). |
| 2.2 | The Employee sees the LEVEL_1_APPROVED event and its comment, nothing else about levels. Accepted: an Employee who knows the policy can infer from that event that the amount is at or above the threshold (§5). |
| 2.3 | Every Employee has a department. Submitting copies it to the request, where it never changes (§2.2). No new input, error code or endpoint. |
| 2.3 | The staff detail gains `department` (`{ id, name }` or `null`, §3.2). It is not in staff list rows, and Employee responses do not change (§5). |
| 2.3 | Database backstops for departments (§7). At the schema change, existing Employees joined a department "General" and SUBMITTED requests got their owner's; requests already forwarded or decided keep `null`. |
| 2.4 | New role FINANCE, which maintains budgets (§2.7): `GET /api/departments`, `GET/POST /api/budgets`, `GET/PATCH /api/budgets/{id}`, for Finance only. New codes: 409 `BUDGET_EXISTS` (`details.budget_id`) and `BUDGET_CHANGED` (`details.current_amount`) (§4). |
| 2.4 | Finance sees no requests: `GET /api/requests` and `GET /api/requests/{id}` now have a role list too, so Finance gets 403 `FORBIDDEN_ROLE` on every request, overview, Manager and supplier endpoint. Nothing changes for the other roles. |
| 2.4 | Budgets do not affect requests yet: nothing is reserved, `forward` and the decisions are unchanged, and no request response mentions a budget. |
| 2.5 | Requests use the budgets (§2.3.1, §2.4.1): forwarding reserves the selected amount in the budget of the request's department, the current UTC year and the currency; a rejection at either level releases it; the final approval moves it from reserved to approved. Bodies and success statuses do not change. |
| 2.5 | `forward` has two new refusals, both 422 on `errors.selected_quotation_id` and after every existing check: `NO_BUDGET` and `BUDGET_EXCEEDED` (§4). **A budget must exist before anything can be forwarded.** |
| 2.5 | The staff detail gains `budget`, `fits_budget_if_selected` on each quotation, and `forwarding_snapshot.budget` (§3.2, §3.3). List rows, the Overview, the Finance endpoints and every Employee response are unchanged. |
| 2.5 | Requests forwarded before v2.5 stay outside budget control: `budget` is `null` and their decisions change no budget. Database backstops in §7. |
| 2.5 | Managers see budget figures while they write a note the Employee reads, so the warning beside that field also names budget figures (§5.1). |
| 2.6 | Procurement records an order it has placed with the supplier: `POST /api/requests/{id}/order` (§2.8). The request stays APPROVED and nothing on it changes, not even `updated_at`. No budget changes. At most one order counts per request, and it cannot be changed, corrected, cancelled or closed yet. |
| 2.6 | New codes, all 409: `REQUEST_NOT_APPROVED`, `ORDER_NOT_TRACKED`, `ORDER_EXISTS` (with `details.order_status`) and `ORDER_CHANGED` (§4). |
| 2.6 | **Every request that is APPROVED when v2.6 is deployed stays outside:** `approved_before_orders` is `true`, no order can be recorded for it, and its `updated_at` does not change. |
| 2.6 | The staff detail gains `approved_before_orders`, `order`, `orders_recorded_in_error` and `history[].order` (§3.2, §3.6). **`allowed_actions` is no longer always empty on APPROVED:** Procurement gets `issue_order` while an order can be recorded. List rows, the Overview and the Finance endpoints are unchanged. |
| 2.6 | New audit event ORDER_ISSUED. The Employee sees it, without supplier, amount or date. Which events an Employee may see is now a fixed list, applied in the query (§5). Database backstops in §7. |
| 2.7 | An order that was recorded but never placed can be corrected (§2.8.1). Procurement asks (`POST …/order/correction`) or withdraws (`…/correction/withdraw`); the Manager who gave the final approval declines (`…/correction/decline`) or confirms (`…/correction/confirm`). After a confirmation the record is kept in `orders_recorded_in_error` and the real order can be recorded. The request does not change, not even `updated_at`, and the budget keeps the amount throughout. |
| 2.7 | New codes, all 409: `NOT_ORDERED`, `ORDER_FINAL` and `ORDER_UNSETTLED`. `ORDER_CHANGED` now also has `details.order_status` when an order counts. 403 `NOT_ASSIGNED_MANAGER` also answers a Manager who did not give the final approval, with its own message (§2, §4). |
| 2.7 | In the staff detail `order.status` can be `CORRECTION_REQUESTED` or `CORRECTION_DECLINED`, and `order.unsettled_request` is then set (§3.2, §3.7). `allowed_actions` on APPROVED gains `request_order_correction` and `withdraw_order_correction` for Procurement, `confirm_order_correction` and `decline_order_correction` for that Manager. |
| 2.7 | New audit events ORDER_CORRECTION_REQUESTED, ORDER_CORRECTION_WITHDRAWN, ORDER_CORRECTION_DECLINED and ORDER_RECORDED_IN_ERROR. The Employee sees only the last one (§3.1, §5). |
| 2.7 | **Until v2.11 no list shows a correction that waits for a Manager:** `actionable_for=me` and the Overview's `needs_action` leave it out (§2.1.1, §2.6). Only the request's detail shows it. |
| 2.8 | Procurement can report that a recorded order was cancelled with the supplier (§2.8.2): ask (`POST …/order/cancellation`) or withdraw (`…/cancellation/withdraw`); the Manager who gave the final approval declines (`…/cancellation/decline`). The request does not change, not even `updated_at`, and neither does a budget. **A cancellation cannot be confirmed before v2.9, so nothing is released yet.** |
| 2.8 | An order has at most one request that is pending or was declined, and asking for the other kind replaces it. So `POST …/order/correction` now also replaces a cancellation, and its `replaces_request_id` names the pending or declined request of either kind (§2.8.1). `ORDER_UNSETTLED` now means only that the same kind is already pending. No new codes. |
| 2.8 | In the staff detail `order.status` can be `CANCELLATION_REQUESTED` or `CANCELLATION_DECLINED`, with `order.unsettled_request` set as for a correction (§3.2, §3.8). `allowed_actions` on APPROVED gains `request_order_cancellation` and `withdraw_order_cancellation` for Procurement, also next to the correction actions, and `decline_order_cancellation` for that Manager. |
| 2.8 | New audit events ORDER_CANCELLATION_REQUESTED, ORDER_CANCELLATION_WITHDRAWN and ORDER_CANCELLATION_DECLINED, none of them visible to the Employee (§5). Until v2.11 no list shows a waiting cancellation, as with corrections. |
| 2.9 | **A cancellation can be confirmed (§2.8.2):** `POST …/order/cancellation/confirm`, by the Manager who gave the final approval. The order becomes CANCELLED and, in the same transaction, the full selected amount leaves the `approved_amount` of the budget the request was forwarded against, so that figure can now fall (§2.7). The request stays APPROVED and does not change, not even `updated_at`. This is final: no other order can be recorded for the request. No new codes. |
| 2.9 | In the staff detail `order.status` can be `CANCELLED`, with `order.unsettled_request` `null`, and `allowed_actions` is then `[]` for everyone. That Manager's `allowed_actions` gains `confirm_order_cancellation`, before `decline_order_cancellation`, while a cancellation is pending (§2.8.1, §3.9). |
| 2.9 | New audit event ORDER_CANCELLED, with `history[].order.released_amount` (`null` without a budget). The Employee sees the event, without amount or reason (§3.1, §5). Finance sees only the lower `approved_amount` (§5). |

## Conventions

- Base path `/api`, JSON only. Timestamps ISO-8601 UTC. A date without a time is `YYYY-MM-DD`, a UTC day. Money is a decimal **string** (`"2950.00"`) in requests and responses; input may have up to 2 decimals (`"7"`, `"7.5"`), responses always have 2. JSON numbers are refused (422).
- Success envelope: single resource `{ "data": { … } }`; list `{ "data": [ … ], "meta": { … } }`.
- Every mutation on a request returns the updated request detail in the caller's role shape.
- `allowed_actions` is a UI hint computed by the backend; the server enforces every action regardless.

---

## 1. Endpoints

| Group | Method & path | Purpose |
|---|---|---|
| Auth | `GET /sanctum/csrf-cookie` | Issue `XSRF-TOKEN` cookie |
| | `POST /api/login` | Start session |
| | `POST /api/logout` | End session |
| | `GET /api/me` | Current user + role |
| Shared reads | `GET /api/currencies` | Fixed currency list (D4) |
| | `GET /api/requests` | Role-scoped list |
| | `GET /api/requests/{id}` | Role-shaped detail (items, history; staff also quotations) |
| Staff | `GET /api/overview` | Dashboard figures and the caller's waiting requests (Procurement, Manager) |
| Employee | `POST /api/requests` | Create DRAFT (T0) |
| | `PUT /api/requests/{id}` | Replace draft content and items |
| | `POST /api/requests/{id}/submit` | T1 |
| Procurement | `GET /api/suppliers`, `POST /api/suppliers`, `PATCH /api/suppliers/{id}` | Supplier records |
| | `POST /api/requests/{id}/quotations` | Record quotation |
| | `PATCH /api/requests/{id}/quotations/{qid}` | Edit quotation |
| | `DELETE /api/requests/{id}/quotations/{qid}` | Remove quotation |
| | `POST /api/requests/{id}/forward` | T2 (atomic), chooses the Manager, or both when two approvals are needed |
| | `GET /api/managers` | Managers to choose from |
| | `POST /api/requests/{id}/assignment` | Assign or reassign the Manager of one approval level (PENDING_APPROVAL) |
| | `POST /api/requests/{id}/order` | Record an order already placed with the supplier (APPROVED) |
| | `POST /api/requests/{id}/order/correction` | Ask to have the recorded order confirmed as never placed |
| | `POST /api/requests/{id}/order/correction/withdraw` | Withdraw that: the order was placed and still stands |
| | `POST /api/requests/{id}/order/cancellation` | Report that the recorded order was cancelled with the supplier |
| | `POST /api/requests/{id}/order/cancellation/withdraw` | Withdraw that: the order still stands |
| Manager | `POST /api/requests/{id}/approve` | T3, or the first of two approvals |
| | `POST /api/requests/{id}/reject` | T4 |
| | `POST /api/requests/{id}/order/correction/decline` | Decline a correction |
| | `POST /api/requests/{id}/order/correction/confirm` | Confirm that the order was recorded in error |
| | `POST /api/requests/{id}/order/cancellation/decline` | Decline a cancellation |
| | `POST /api/requests/{id}/order/cancellation/confirm` | Confirm a cancellation and release the approved amount |
| Finance | `GET /api/departments` | Departments to choose from |
| | `GET /api/budgets`, `POST /api/budgets` | List and create budgets |
| | `GET /api/budgets/{id}`, `PATCH /api/budgets/{id}` | One budget with its changes; change its amount |

No endpoint edits/deletes audit entries, deletes drafts, cancels, or sends back. No endpoint deletes a budget, edits or
deletes its recorded changes, or creates a department. No endpoint places an order with a supplier or cancels one there, and none
closes or deletes a recorded order, or changes anything on it but its status.

## 2. Error precedence (logical contract)

When more than one failure condition applies to a call, the response reflects the **first** in this list:

1. 401 — no authenticated session
2. 403 — the caller's role may never use this endpoint (decided without loading the resource). One exception:
   403 `NOT_ASSIGNED_MANAGER` depends on the request, so it is decided under the row lock **after** the 409 state
   checks, the approval level included (§2.4.1): a Manager who is not assigned sees the same 409 as anyone else once
   the request has moved on. The same holds for a correction or cancellation of an order and the Manager who gave the final approval (§2.8.1, §2.8.2).
3. 404 — resource does not exist or is not visible to the caller
4. 422 — malformed input (shape, types, lengths, whitespace-only required text)
5. 409 — current state, approval level, quotation revision, assignment, order, correction, cancellation or budget conflicts (checked under the row lock; a
   duplicate budget by the unique key)
6. 422 — data-dependent rules (submission completeness, quotation belongs to request, zero quotations, currency mismatch,
   the Managers chosen for each approval level, no budget or not enough of it when forwarding, a budget amount below what is
   in use or unchanged, an order date before the day of the final approval)

> This describes **which outcome a client observes**, not the order in which framework middleware,
> form requests or services physically execute. Implementations may evaluate checks in any order
> as long as the observable result follows this precedence. (Exception: CSRF, see §4 — Laravel
> verifies it in the session middleware stack, so a 419 can be returned before authentication is considered.)

Visibility: an Employee sees only their own requests (including drafts). Procurement and Managers see every non-DRAFT request.
Finance sees none.
Visibility is not permission: every Manager can read every non-draft request, but only the Manager of its current approval
level may decide it, and only the one who gave the final approval may confirm or decline a correction
or cancellation of its order.

### 2.1 Auth & shared reads

| Endpoint | Role | Body | Success | Failures |
|---|---|---|---|---|
| `GET /sanctum/csrf-cookie` | any | — | 204 + cookie | — |
| `POST /api/login` | any | `{ email, password }` | 200 `{ data: { id, name, email, role } }`, session regenerated | 422 `VALIDATION_FAILED` (wrong credentials reported on `errors.email`), 429 throttled (5/min per email+IP), 419 CSRF, 403 `STATEFUL_ORIGIN_REQUIRED` |
| `POST /api/logout` | authenticated | — | 204, session invalidated | 401, 419 |
| `GET /api/me` | authenticated | — | 200 `{ data: { id, name, email, role } }` | 401 |
| `GET /api/currencies` | authenticated | — | 200 `{ data: ["EUR","USD","GBP"] }` | 401 |
| `GET /api/requests?status=&assigned_to=&approver=&actionable_for=&page=` | all but Finance | — | 200 role-shaped summaries; staff rows include `assigned_manager` (`{id,name}` or null) and `approval` (§2.1.1) | 401, 422 `VALIDATION_FAILED` on bad filter, or `assigned_to`/`approver`/`actionable_for` from a role that may not use that value, 403 `FORBIDDEN_ROLE` (Finance) |
| `GET /api/requests/{id}` | all but Finance | — | 200 role-shaped detail | 401, 403 `FORBIDDEN_ROLE` (Finance), 404 |

#### 2.1.1 Request list filters and the staff row

Filters combine with AND.

| Filter | Role | Meaning |
|---|---|---|
| `assigned_to=me` | Manager | The caller is the request's `assigned_manager`: its **level-1** Manager, in any status. |
| `assigned_to=none` | staff | No level-1 Manager (with `status=PENDING_APPROVAL`: legacy requests to assign). |
| `approver=me` | Manager | The caller is the request's Manager at **either level**, in any status: awaiting their turn, awaiting their decision, or decided. |
| `actionable_for=me` | Manager | Awaiting the caller's decision **now**: PENDING_APPROVAL, and the caller is the Manager of the current level. Exactly the requests whose `allowed_actions` offer them `approve`/`reject`. |

- `approver` and `actionable_for` take only `me`; any other value, or any use by Procurement or an Employee, is 422 `VALIDATION_FAILED`.
- `actionable_for` implies PENDING_APPROVAL: with another `status` the list is empty, not an error.
- Until v2.11 `actionable_for=me` does not hold corrections and cancellations waiting for the caller (§2.8.1, §2.8.2), and a staff row does not show them.
- After a first approval the request leaves the level-1 Manager's `actionable_for=me`, stays in their `assigned_to=me`, and
  enters the level-2 Manager's `actionable_for=me`.
- Decided for v2.2: `assigned_to=me` keeps its meaning, so a level-2 Manager's requests are never in it. `approver=me` holds
  them before, during and after their turn. It contains everything in the caller's `assigned_to=me` and `actionable_for=me`.
- All three follow the **current** assignment: a reassigned request leaves the former Manager's filters and enters the new
  Manager's. It stays in the unfiltered list, which shows every Manager every non-draft request.

A staff row's `approval` is `null` before forwarding, otherwise
`{ "levels": 1|2, "current_level": 1|2, "second_manager": {id,name}|null }`. `current_level` is the level awaiting a decision
or, once decided, the level that gave it.

### 2.2 Employee

| Endpoint | State | Body | Success | Failures |
|---|---|---|---|---|
| `POST /api/requests` | → DRAFT | optional, same shape as PUT | 201 Employee detail | 403 `FORBIDDEN_ROLE` (AC0.2), 422 |
| `PUT /api/requests/{id}` | DRAFT | `{ title, justification, currency, items: [ { description, quantity } ] }` — all keys present, values may be null, `items` fully replaces and may be empty | 200 Employee detail | 403, 404 (not owner / N1), 422, 409 `REQUEST_NOT_DRAFT` |
| `POST /api/requests/{id}/submit` | DRAFT → SUBMITTED | — | 200 Employee detail | 403, 404, 409 `REQUEST_NOT_DRAFT` (N10, N26), 422 `SUBMISSION_INCOMPLETE` listing every problem (AC1.2) |

Submitting also stores the Employee's department at that moment on the request (v2.3). Moving the Employee to another
department later does not change it. The Employee neither sends the department nor sees it in any response.

### 2.3 Procurement

| Endpoint | State | Body | Success | Failures |
|---|---|---|---|---|
| `GET /api/suppliers?search=&page=` | — | — | 200 suppliers ordered by name, paginated; `search` filters to names containing it (case-insensitive, `%`/`_` literal; blank = no filter) | 403, 422 `VALIDATION_FAILED` on bad `search`/`page` |
| `POST/PATCH /api/suppliers…` | — | `{ name, contact_details? }` | 200/201 supplier | 403, 404, 422 |
| `POST /api/requests/{id}/quotations` | SUBMITTED | `{ supplier_id, total_amount, currency }` | 201 staff detail, revision +1 | 403, 404, 422, 409 `QUOTATIONS_LOCKED` (PENDING_APPROVAL) / `REQUEST_FINAL` (APPROVED, REJECTED), 422 `CURRENCY_MISMATCH` |
| `PATCH …/quotations/{qid}` | SUBMITTED | subset of create; `supplier_name` snapshot is retaken only if `supplier_id` changes | 200 staff detail, revision +1 | as above + 404 if qid not in request |
| `DELETE …/quotations/{qid}` | SUBMITTED | — | 200 staff detail, revision +1 | 403, 404, 409 `QUOTATIONS_LOCKED` / `REQUEST_FINAL` |
| `POST /api/requests/{id}/forward` | SUBMITTED → PENDING_APPROVAL | `{ selected_quotation_id, recommendation_reason, expected_quotation_revision, assigned_manager_id, second_manager_id }` — see §2.3.1 | 200 staff detail, revision unchanged | 403, 404, 422 `VALIDATION_FAILED` (shape), 409 `ALREADY_FORWARDED` (PENDING_APPROVAL) / `REQUEST_FINAL` (APPROVED, REJECTED) / `QUOTATIONS_CHANGED`, 422 `NO_QUOTATIONS` / `VALIDATION_FAILED` (quotation not in request; user not a Manager; second Manager missing, not needed or the same) / `NO_BUDGET` / `BUDGET_EXCEEDED`. Any failure stores nothing. |
| `GET /api/managers` | — | — | 200 `{ data: [ { id, name } ] }`, every MANAGER user, by name | 403 |
| `POST /api/requests/{id}/assignment` | PENDING_APPROVAL (unchanged) | `{ level, assigned_manager_id, expected_assigned_manager_id, reason }` — see §2.5 | 200 staff detail | 403, 404, 422 `VALIDATION_FAILED`, 409 `NOT_PENDING_APPROVAL` (SUBMITTED) / `REQUEST_FINAL` / `APPROVAL_LEVEL_CHANGED` / `ASSIGNMENT_CHANGED`. Any failure stores nothing. |
| `POST /api/requests/{id}/order` | APPROVED (unchanged) | `{ placed_on, previous_order_id }` — see §2.8 | 201 staff detail | 403, 404, 422 `VALIDATION_FAILED` (shape), 409 `REQUEST_NOT_APPROVED` (SUBMITTED, PENDING_APPROVAL, REJECTED) / `ORDER_NOT_TRACKED` / `ORDER_EXISTS` / `ORDER_CHANGED`, 422 `VALIDATION_FAILED` (`placed_on` before the day of the final approval). Any failure stores nothing. |
| `POST /api/requests/{id}/order/correction` | order ISSUED, CORRECTION_DECLINED, CANCELLATION_REQUESTED or CANCELLATION_DECLINED → CORRECTION_REQUESTED | `{ order_id, replaces_request_id, reason }` — see §2.8.1 | 200 staff detail | 403, 404, 422 `VALIDATION_FAILED`, 409 `NOT_ORDERED` / `ORDER_FINAL` / `ORDER_CHANGED` / `ORDER_UNSETTLED`. Any failure stores nothing. |
| `POST /api/requests/{id}/order/correction/withdraw` | order CORRECTION_REQUESTED or CORRECTION_DECLINED → ISSUED | `{ correction_request_id, reason }` — see §2.8.1 | 200 staff detail | 403, 404, 422 `VALIDATION_FAILED`, 409 `NOT_ORDERED` / `ORDER_FINAL` / `ORDER_CHANGED`. Any failure stores nothing. |
| `POST /api/requests/{id}/order/cancellation` | order ISSUED, CANCELLATION_DECLINED, CORRECTION_REQUESTED or CORRECTION_DECLINED → CANCELLATION_REQUESTED | `{ order_id, replaces_request_id, reason }` — see §2.8.2 | 200 staff detail | as `…/order/correction` |
| `POST /api/requests/{id}/order/cancellation/withdraw` | order CANCELLATION_REQUESTED or CANCELLATION_DECLINED → ISSUED | `{ cancellation_request_id, reason }` — see §2.8.2 | 200 staff detail | as `…/order/correction/withdraw` |

#### 2.3.1 Forwarding rules

Input (422 `VALIDATION_FAILED`, before the resource state is considered):

- `selected_quotation_id`: required integer ≥ 1.
- `recommendation_reason`: required string, at most 2000 characters, trimmed; empty or whitespace-only is refused.
- `expected_quotation_revision`: required integer ≥ 0 — the `quotation_revision` the caller last saw.
- `assigned_manager_id`: required integer ≥ 1 — the level-1 Manager.
- `second_manager_id`: must be present; `null` or integer ≥ 1 — the level-2 Manager, `null` when one approval is enough.

**Approval policy (demo).** Each supported currency has a threshold in the server configuration, today `10000.00` for EUR,
USD and GBP. It is a demo policy, not a business rule, and the equal figures are not an exchange-rate equivalence. The
selected quotation's amount is compared, as an exact decimal, with the threshold of its own currency: **equal or above needs
two approvals, below needs one**. The server decides; the client never sends the number of levels. A currency without a valid
threshold is a server error (500), never silently one level.

Under the request row lock, in this order (first failure wins):

1. Status not SUBMITTED → 409 `ALREADY_FORWARDED` (PENDING_APPROVAL) or `REQUEST_FINAL` (APPROVED, REJECTED). The state conflict wins over a stale revision.
2. `expected_quotation_revision` ≠ current `quotation_revision` → 409 `QUOTATIONS_CHANGED`.
3. The request has no quotations → 422 `NO_QUOTATIONS` (`errors.selected_quotation_id`).
4. `selected_quotation_id` is not one of this request's quotations (another request's, or unknown) → 422 `VALIDATION_FAILED`, `errors.selected_quotation_id: ["The selected quotation does not belong to this request."]`.
5. `assigned_manager_id` is not a user with the MANAGER role (unknown, or another role) → 422 `VALIDATION_FAILED`, `errors.assigned_manager_id: ["The selected user is not a Manager."]`.

Then, all 422 `VALIDATION_FAILED` on `errors.second_manager_id`:

6. Two approvals are needed and it is `null` → `"A second Manager is required: the amount is at or above EUR 10000.00."`
7. One approval is needed and it is not `null` → `"This amount needs one approval; do not choose a second Manager."`
8. It is not a user with the MANAGER role → `"The selected user is not a Manager."`
9. It is the same user as `assigned_manager_id` → `"The second Manager must differ from the first."`

Then the budget (§2.7) of the request's `department`, the current UTC year and the selected quotation's currency is locked. Both
refusals are on `errors.selected_quotation_id`:

10. There is none → 422 `NO_BUDGET`: `"Operations has no EUR budget for 2027."`
11. The selected amount is more than its `available_amount` → 422 `BUDGET_EXCEEDED`:
    `"EUR 9800.00 is more than the EUR 4100.00 available to Operations in 2027."` Exactly the available amount is allowed.

They are 422, not 409: the request has not changed, so the same body may succeed later, once Finance raises the budget,
another request is rejected or the cancellation of an order is confirmed (v2.9). The client sends no expected budget; a forward only needs enough at that moment.

On success, in the same transaction: the whole selected amount is added to that budget's `reserved_amount`. The selection, the reason, the Managers, the budget, the number of levels and the applied threshold (also for one level) are stored, the current level is 1, status becomes PENDING_APPROVAL, and exactly one FORWARDED audit entry is written with its snapshot. The levels and the threshold are frozen: a later policy change affects only later forwards. So is the budget, and with it the year: a request forwarded in December and decided in January stays in the old year's budget. `quotation_revision` is not changed. Afterwards quotation create/edit/delete are 409 `QUOTATIONS_LOCKED`.

### 2.4 Manager

| Endpoint | State | Body | Success | Failures |
|---|---|---|---|---|
| `POST /api/requests/{id}/approve` | PENDING_APPROVAL → APPROVED, or level 1 → level 2 (status unchanged) | `{ expected_approval_level, comment?: string\|null }` — see §2.4.1 | 200 staff detail | 403, 404, 422 `VALIDATION_FAILED`, 409 `NOT_PENDING_APPROVAL` (SUBMITTED) / `ALREADY_DECIDED` (APPROVED, REJECTED) / `APPROVAL_LEVEL_CHANGED`, 403 `NOT_ASSIGNED_MANAGER` |
| `POST /api/requests/{id}/reject` | PENDING_APPROVAL → REJECTED | `{ expected_approval_level, reason }`, reason non-blank — see §2.4.1 | 200 staff detail | as approve + 422 `VALIDATION_FAILED` on a missing/blank reason |
| `POST /api/requests/{id}/order/correction/decline` | order CORRECTION_REQUESTED → CORRECTION_DECLINED | `{ correction_request_id, reason }` — see §2.8.1 | 200 staff detail | 403, 404, 422 `VALIDATION_FAILED`, 409 `NOT_ORDERED` / `ORDER_FINAL` / `ORDER_CHANGED`, 403 `NOT_ASSIGNED_MANAGER`. Any failure stores nothing. |
| `POST /api/requests/{id}/order/correction/confirm` | order CORRECTION_REQUESTED → RECORDED_IN_ERROR | `{ correction_request_id }` — see §2.8.1 | 200 staff detail | as decline |
| `POST /api/requests/{id}/order/cancellation/decline` | order CANCELLATION_REQUESTED → CANCELLATION_DECLINED | `{ cancellation_request_id, reason }` — see §2.8.2 | 200 staff detail | as `…/order/correction/decline` |
| `POST /api/requests/{id}/order/cancellation/confirm` | order CANCELLATION_REQUESTED → CANCELLED | `{ cancellation_request_id }` — see §2.8.2 | 200 staff detail | as `…/order/correction/decline` |

#### 2.4.1 Decision rules

One or two approval levels, fixed at forwarding (§2.3.1). Each level has one Manager: `assigned_manager` at level 1,
`approval.second_manager` at level 2. Only the Manager of the current level decides. Only MANAGER may call these endpoints
(403 `FORBIDDEN_ROLE` otherwise, before the request or the input is considered). A DRAFT, unknown or malformed id is 404.
This section covers `approve` and `reject`; for the endpoints about an order see §2.8.1 and §2.8.2.

Input (422 `VALIDATION_FAILED`, before the resource state is considered):

- `expected_approval_level` (approve and reject): required integer, 1 or 2 — the level the Manager saw and is deciding.
- Approve `comment`: optional, `null` or a string of at most 2000 characters, trimmed. Missing, empty or whitespace-only is stored as `null` (§8.4).
- Reject `reason`: required string, at most 2000 characters, trimmed; empty or whitespace-only is refused.

Under the request row lock, in this order (first failure wins):

1. Status APPROVED or REJECTED → 409 `ALREADY_DECIDED` (`details.current_status` is the outcome). This covers a repeated
   decision, the opposite decision, and a competing Manager who lost the race.
2. Status SUBMITTED → 409 `NOT_PENDING_APPROVAL`.
3. `expected_approval_level` ≠ the current level → 409 `APPROVAL_LEVEL_CHANGED`
   (`details: { current_status, current_approval_level }`). This covers a first approval sent twice and a decision made on a
   screen from before the first approval. It comes before the Manager check, so any Manager sees it.
4. The caller is not the Manager of the current level → 403 `NOT_ASSIGNED_MANAGER` (no `details`). This includes the other
   level's Manager, a legacy request with no Manager (§2.5) and a Manager who was replaced while their screen was open. The
   client should reload; retrying will not help.

On success, in the same transaction:

| Decision | Request | Budget (v2.5) | Audit entry (`from_status` PENDING_APPROVAL) |
|---|---|---|---|
| approve at level 1 of 2 | stays PENDING_APPROVAL, current level becomes 2 | unchanged, the amount stays reserved | LEVEL_1_APPROVED (`to_status` PENDING_APPROVAL), level 1 |
| approve at the last level (1 of 1, 2 of 2) | APPROVED, final | the amount moves from reserved to approved; available does not change | APPROVED, at that level |
| reject at any level | REJECTED, final | the whole amount is released | REJECTED, at that level |

The budget is the one the request was forwarded against, whatever the year is now, and the amount is that of the selected
quotation. A decision is never refused for budget reasons. A request forwarded before v2.5 has no budget, and deciding it changes
none. Reassigning a Manager (§2.5) never changes a budget. An approved amount leaves the budget only when the cancellation of its
order is confirmed (v2.9, §2.8.2).

Exactly one entry is written, with the Manager as actor and the comment or reason as `note`. A first approval cannot be
undone, and stays in the history if level 2 rejects. It is not a `decision`: that field stays `null` until the final one.
The server never retries a refused decision, and a client must not resend one automatically after a 409: the Manager has to
see the new level first. Nothing else changes: the selection, the recommendation reason, the quotations and
`quotation_revision` stay as forwarded. `decision` in both role shapes is read from the APPROVED/REJECTED entry. Any failure
stores nothing.

### 2.5 Manager assignment

Each approval level has one responsible Manager: `assigned_manager` for level 1 and, on a two-level request,
`approval.second_manager` for level 2. Both are the **current** ones: set by `forward`, changed only by
`POST …/assignment`, one level at a time. Once level 1 has approved, `assigned_manager` is the Manager who approved it and is
frozen. The two always differ. The FORWARDED entry's `forwarding_snapshot` keeps who was chosen at forwarding and never
changes; after a reassignment it differs from the request. Requests forwarded before v2 have no Manager (`null`). Nobody is
assigned to them automatically, and they cannot be decided until Procurement assigns one here, at level 1.

Only PROCUREMENT may call `assignment` (a Manager cannot hand a request on). Input (422 `VALIDATION_FAILED`):

- `level`: required integer, 1 or 2 — the approval level whose Manager changes.
- `assigned_manager_id`: required integer ≥ 1 — the new Manager of that level.
- `expected_assigned_manager_id`: must be present; `null` or integer ≥ 1 — that level's current Manager as the caller last
  saw it (`null` for a request without one).
- `reason`: required string, at most 2000 characters, trimmed; whitespace-only is refused. Staff-only.

Under the request row lock, in this order:

1. Status not PENDING_APPROVAL → 409 `NOT_PENDING_APPROVAL` (SUBMITTED: the Manager is chosen when forwarding) or `REQUEST_FINAL`.
2. `level` is 1 and the current level is 2 → 409 `APPROVAL_LEVEL_CHANGED` (`details` as in §2.4.1): level 1 has approved.
3. `expected_assigned_manager_id` ≠ that level's current Manager → 409 `ASSIGNMENT_CHANGED`.
4. `level` is 2 on a one-level request → 422 `VALIDATION_FAILED`, `errors.level: ["This request has one approval level."]`.
5. `assigned_manager_id` is not a MANAGER user, is already that level's Manager, or is the other level's Manager
   (`"This Manager already has the other approval level."`) → 422 `VALIDATION_FAILED` on `errors.assigned_manager_id`.

On success, in the same transaction: the Manager is stored and one audit entry is written with that level — MANAGER_ASSIGNED
when there was no Manager (only a legacy request, at level 1), MANAGER_REASSIGNED otherwise (the server chooses). Status and
current level do not change. Level 2 may be reassigned while the request is at level 1 or at level 2.

`allowed_actions` for Procurement on a PENDING_APPROVAL request: `assign_manager` while the current level is 1, then
`assign_second_manager` when there are two levels. A decision and an assignment take the same row lock, so whichever commits
first wins: a later decision by the replaced Manager is 403 `NOT_ASSIGNED_MANAGER`; a later assignment is 409
`REQUEST_FINAL` on a decided request, and 409 `APPROVAL_LEVEL_CHANGED` for level 1 after a first approval.

Staff history entries gain `assignment`: `null`, or for these two events
`{ "previous_manager": {id,name}|null, "assigned_manager": {id,name}, "reason": "…" }`.

### 2.6 Staff overview

| Endpoint | Role | Body | Success | Failures |
|---|---|---|---|---|
| `GET /api/overview` | PROCUREMENT, MANAGER | — (no parameters) | 200, same shape for both roles (§3.5) | 401, 403 `FORBIDDEN_ROLE` (Employee, Finance) |

Read-only. Every figure covers all non-draft requests, for both roles; only `needs_action` is personal. Drafts never
appear, not even as a count.

- `status_counts`: always the four non-draft statuses, zero included. Each equals `meta.total` of `GET /api/requests?status=…`.
- `unassigned_pending`: PENDING_APPROVAL requests without a level-1 Manager (legacy, §2.5).
- `monthly`: exactly 12 entries, oldest first, ending with the current month (UTC); months without events are zeros. Counts
  the SUBMITTED, APPROVED and REJECTED audit entries by `occurred_at`, so a request can count in one month as submitted and
  in a later one as decided. A LEVEL_1_APPROVED is not an approval and is not counted.
- `approved_value`: the sum of the selected quotations of APPROVED requests, all time, one entry per currency, ordered by
  currency; `[]` when nothing is approved. Amounts are never converted or added across currencies.
- `needs_action`: for Procurement every SUBMITTED request; for a Manager the requests awaiting their decision now, exactly
  those of `GET /api/requests?actionable_for=me` (§2.1.1). `total` counts all of them; `items` holds at most 6, longest
  waiting first (`waiting_since`, then `id`).
  - `waiting_since`: when the request was submitted (Procurement), forwarded (Manager at level 1) or approved at level 1
    (Manager at level 2: the request began waiting for that level then, not when it was forwarded). A reassignment, at either
    level, does not reset it.
  - `selected_amount`: the selected quotation's amount, `null` while none is selected (always on SUBMITTED).
  - `approval_level`: 1 or 2, the level awaiting the Manager; `null` for Procurement.

Orders (§2.8) change no figure here: `approved_value` counts decisions, whether or not an order is recorded, so it still includes
requests whose order was cancelled. Neither an approved
request without an order nor (until v2.11) a correction or cancellation waiting for a Manager is in `needs_action`.

### 2.7 Budgets (Finance)

One budget is one department, one calendar year (UTC) and one currency. Budgets are never added, converted or used to cover
each other. Since v2.5 forwarding reserves from them and a decision releases or approves (§2.3.1, §2.4.1); since v2.9 a
confirmed cancellation of an order releases too (§2.8.2). A department that has
no budget for the current UTC year and a request's currency cannot have that request forwarded, so next year's budgets have to
exist before 1 January. Requests forwarded before v2.5 are in no figure.

| Figure | Meaning |
|---|---|
| `amount` | The limit Finance set |
| `reserved_amount` | Selected quotations of requests waiting for a Manager |
| `approved_amount` | Selected quotations of approved requests, except those whose order is CANCELLED: permission to buy, not money paid |
| `available_amount` | `amount - reserved_amount - approved_amount`, never negative |

| Endpoint | Role | Body | Success | Failures |
|---|---|---|---|---|
| `GET /api/departments` | FINANCE | — | 200 `{ data: [ { id, name } ] }`, every department, by name, not paginated | 403 |
| `GET /api/budgets?year=&page=` | FINANCE | — | 200 budgets without `changes`, paginated: newest year first, then department name, currency. `year` is four digits; without it, every year. Page links keep it | 403, 422 `VALIDATION_FAILED` on bad `year`/`page` |
| `GET /api/budgets/{id}` | FINANCE | — | 200 budget with `changes`, oldest first | 403, 404 |
| `POST /api/budgets` | FINANCE | `{ department_id, year, currency, amount, reason }` | 201 budget with `changes`, and `Location` | 403, 422 `VALIDATION_FAILED`, 409 `BUDGET_EXISTS`. Any failure stores nothing. |
| `PATCH /api/budgets/{id}` | FINANCE | `{ amount, expected_amount, reason }` | 200 budget with `changes` | 403, 404, 422 `VALIDATION_FAILED`, 409 `BUDGET_CHANGED`. Any failure stores nothing. |

Input (422 `VALIDATION_FAILED`); every field is required:

- `amount`, `expected_amount`: decimal strings under the same rule as a quotation's `total_amount`: greater than zero, at most
  two decimals and ten digits before them, never a JSON number. They are compared by value: `"50000"` equals `"50000.00"`.
- `department_id`: an existing department. `currency`: one of `GET /api/currencies`.
- `year`: integer, the current or the next UTC year.
- `reason`: string, at most 2000 characters, trimmed; whitespace-only is refused.

**Create.** A second budget for the same department, year and currency is 409 `BUDGET_EXISTS`, with the existing one in
`details.budget_id`. The database's unique key decides, so of two simultaneous creates one succeeds and the other gets this 409.

**Change the amount.** Nothing else about a budget can change. A budget of a past year may still be changed. Under the budget
row lock, in this order (first failure wins):

1. `expected_amount` ≠ the current amount → 409 `BUDGET_CHANGED` (`details.current_amount`).
2. `amount` below reserved + approved → 422 on `errors.amount`:
   `"The amount cannot be below EUR 37500.00, which is already reserved or approved."` Exactly that amount is allowed.
3. `amount` equal to the current one → 422 on `errors.amount`: `"The amount is already EUR 50000.00."`

Creating a budget and changing its amount each record one entry in `changes`, in the same transaction. Requests that reserve,
release or approve do not, nor does a confirmed cancellation of an order (the request's history has it), but they do move the budget's `updated_at`.

`GET /api/budgets/7` → 200:

```json
{
  "data": {
    "id": 7,
    "department": { "id": 1, "name": "Operations" },
    "year": 2027,
    "currency": "EUR",
    "amount": "60000.00",
    "reserved_amount": "7500.00",
    "approved_amount": "30000.00",
    "available_amount": "22500.00",
    "created_at": "2026-12-28T10:00:00Z",
    "updated_at": "2027-02-11T14:20:00Z",
    "changes": [
      { "previous_amount": null, "new_amount": "50000.00", "reason": "Plan 2027", "changed_by": { "id": 5, "name": "Finance F" }, "occurred_at": "2026-12-28T10:00:00Z" },
      { "previous_amount": "50000.00", "new_amount": "60000.00", "reason": "Two more hires", "changed_by": { "id": 5, "name": "Finance F" }, "occurred_at": "2026-12-29T09:30:00Z" }
    ]
  }
}
```

```json
{ "code": "BUDGET_EXISTS", "message": "This department already has a budget for that year and currency.", "details": { "budget_id": 7 } }
```

```json
{ "code": "BUDGET_CHANGED", "message": "The budget amount has changed; review and retry.", "details": { "current_amount": "60000.00" } }
```

### 2.8 Orders

The system places no orders. Procurement places the order with the supplier, outside the system, and **then** records it here. An
order with `status` ISSUED means: Procurement recorded that it was placed on `placed_on`. The API does not check that with the
supplier. The request stays APPROVED, which remains final.

Only PROCUREMENT, any user with that role, may call `POST /api/requests/{id}/order` (403 `FORBIDDEN_ROLE` otherwise, before the
request or the input is considered). A DRAFT, unknown or malformed id is 404. Input (422 `VALIDATION_FAILED`, before the resource
state is considered):

- `placed_on`: required string, a real calendar date in exactly the form `YYYY-MM-DD`, not after today. Days are UTC, like the
  budget year, so shortly after midnight in Germany today's local date is still refused.
- `previous_order_id`: must be present; `null` or integer ≥ 1 — the newest entry of `orders_recorded_in_error` the caller saw, `null`
  when there was none.

Supplier, amount, currency and lines are not input: the order is an exact copy of the selected quotation and the requested items.

Under the request row lock, in this order (first failure wins):

1. Status not APPROVED → 409 `REQUEST_NOT_APPROVED`. Also for REJECTED, not `REQUEST_FINAL`.
2. The request was approved before orders were recorded in the system (`approved_before_orders`) → 409 `ORDER_NOT_TRACKED`.
3. It already has an order that counts → 409 `ORDER_EXISTS` (`details: { current_status, order_status }`). This covers a repeated call,
   a colleague who was faster, an order whose correction or cancellation is pending or was declined, and a cancelled order.
4. `previous_order_id` is not the newest record in `orders_recorded_in_error`, or is `null` although there is one → 409 `ORDER_CHANGED`. So
   a form from before a correction cannot bring the wrong record back.
5. `placed_on` is before the UTC day of the final approval → 422 `VALIDATION_FAILED`, `errors.placed_on:
   ["The date must not be earlier than the day of the final approval (2026-10-02, UTC)."]`. This compares days only. The day of the
   approval itself is accepted whatever the time, so the API does not ensure that the order was placed after the approval.

On success, in the same transaction: the order and its lines are stored, and one ORDER_ISSUED audit entry is written. Nothing on the
request changes, not even `updated_at`, and no budget changes: the amount has been set aside since the approval.

A request has at most one order that counts: any but those confirmed as recorded in error. An order that was never placed can be
corrected (§2.8.1). One that was cancelled with the supplier can be recorded as CANCELLED, and still counts (§2.8.2). Otherwise a
recorded order cannot be changed or closed yet, and a wrong date stays. The server never retries, and a client must not resend after a 409: reload first.

**Requests approved before v2.6** have `approved_before_orders: true`. Nobody recorded whether they were ordered, so they get no order,
and their `order: null` says nothing about a purchase. Requests in any other status at that moment are not marked, and can get an
order once they are approved.

`allowed_actions` contains `issue_order` for Procurement exactly while checks 1 to 3 pass.

#### 2.8.1 Correcting an order recorded in error

Only for a recorded order that was **never placed** with the supplier, for example one recorded on the wrong request. Not for a wrong
date, nor for a real order that was cancelled (§2.8.2). The API cannot check the statement, so a second person confirms it: the Manager who gave
the **final** approval, the level-2 Manager alone on a two-level request. Nobody else can, and there is no way to name another Manager.

| Action | Role | Order status | Audit entry |
|---|---|---|---|
| `correction` (ask): it was never placed | PROCUREMENT | ISSUED, CORRECTION_DECLINED, CANCELLATION_REQUESTED, CANCELLATION_DECLINED → CORRECTION_REQUESTED | ORDER_CORRECTION_REQUESTED |
| `withdraw`: it was placed and still stands | PROCUREMENT | CORRECTION_REQUESTED, CORRECTION_DECLINED → ISSUED | ORDER_CORRECTION_WITHDRAWN |
| `decline`: the reason does not convince | MANAGER, final approver | CORRECTION_REQUESTED → CORRECTION_DECLINED | ORDER_CORRECTION_DECLINED |
| `confirm` | MANAGER, final approver | CORRECTION_REQUESTED → RECORDED_IN_ERROR | ORDER_RECORDED_IN_ERROR |

Another role is 403 `FORBIDDEN_ROLE`, before the request or the input is considered. A DRAFT, unknown or malformed id is 404. Input
(422 `VALIDATION_FAILED`, before the resource state is considered):

- `order_id` (ask): required integer ≥ 1 — the `order.id` the caller saw.
- `replaces_request_id` (ask): must be present; `null` or integer ≥ 1 — the `order.unsettled_request.id` the caller saw, `null` when
  there was none. This is the request that the new one replaces, of either kind.
- `correction_request_id` (the others): required integer ≥ 1 — the `order.unsettled_request.id` the caller saw and means.
- `reason` (all but confirm): required string, at most 2000 characters, trimmed; whitespace-only is refused. Staff-only.

Under the request row lock, in this order (first failure wins):

1. No order that counts, whatever the request's status → 409 `NOT_ORDERED`. This covers a confirmation sent twice,
   until another order is recorded; then it is `ORDER_CHANGED`.
2. The order is CLOSED or CANCELLED → 409 `ORDER_FINAL`. No endpoint writes CLOSED yet.
3. Ask only:
   - `order_id` is not this order → 409 `ORDER_CHANGED`.
   - A correction is already pending (CORRECTION_REQUESTED) → 409 `ORDER_UNSETTLED`.
   - `replaces_request_id` is not the correction or cancellation that is pending or declined now, or is `null` although there is one → 409
     `ORDER_CHANGED`. So nobody replaces a request they have not seen.
4. Withdraw, decline, confirm: `correction_request_id` is not the current correction of this order → 409 `ORDER_CHANGED`. The id of a
   cancellation never matches here, nor does that of a correction that was replaced. For decline and confirm it must also still be
   pending. A Manager thus confirms exactly the reason they read.
5. Decline, confirm: the caller did not give the final approval → 403 `NOT_ASSIGNED_MANAGER` (no `details`).

On success, in the same transaction: the order's status changes and one audit entry is written. Nothing else changes: not the
order's other fields or lines, not the request (not even `updated_at`), and **no budget, also when confirmed**: the approval still holds.

- **Pending or declined**, the order still counts, so no other order can be recorded. After a decline it is not settled whether the order
  was placed; Procurement asks again with a better reason, asks for a cancellation instead (§2.8.2), or withdraws.
- **Replaced** by a cancellation, a correction can no longer be withdrawn, declined or confirmed.
- **Confirmed**, the record is kept in `orders_recorded_in_error`, `order` is `null`, and Procurement can record the real order. This cannot
  be undone.

`allowed_actions` on APPROVED while an order counts, for corrections and cancellations, in this order; `[]` for every other Manager and in
every other order status:

| Order status | PROCUREMENT | MANAGER, final approver |
|---|---|---|
| ISSUED | `request_order_cancellation`, `request_order_correction` | |
| CORRECTION_REQUESTED | `withdraw_order_correction`, `request_order_cancellation` | `confirm_order_correction`, `decline_order_correction` |
| CORRECTION_DECLINED | `withdraw_order_correction`, `request_order_correction`, `request_order_cancellation` | |
| CANCELLATION_REQUESTED | `withdraw_order_cancellation`, `request_order_correction` | `confirm_order_cancellation`, `decline_order_cancellation` |
| CANCELLATION_DECLINED | `withdraw_order_cancellation`, `request_order_cancellation`, `request_order_correction` | |

Until v2.11 no list shows that Manager a waiting correction or cancellation (§2.1.1, §2.6).

#### 2.8.2 Reporting an order as cancelled with the supplier

Only for an order that was placed and that Procurement **has already cancelled with the supplier**: nothing arrived and nothing will. The
API cancels nothing there and cannot check the statement, so the Manager who gave the final approval confirms it, as for a correction.
An order that was never placed needs a correction instead (§2.8.1).

| Action | Role | Order status | Audit entry |
|---|---|---|---|
| `cancellation` (ask): it was cancelled with the supplier | PROCUREMENT | ISSUED, CANCELLATION_DECLINED, CORRECTION_REQUESTED, CORRECTION_DECLINED → CANCELLATION_REQUESTED | ORDER_CANCELLATION_REQUESTED |
| `withdraw`: it still stands | PROCUREMENT | CANCELLATION_REQUESTED, CANCELLATION_DECLINED → ISSUED | ORDER_CANCELLATION_WITHDRAWN |
| `decline`: the reason does not convince | MANAGER, final approver | CANCELLATION_REQUESTED → CANCELLATION_DECLINED | ORDER_CANCELLATION_DECLINED |
| `confirm` (v2.9) | MANAGER, final approver | CANCELLATION_REQUESTED → CANCELLED | ORDER_CANCELLED |

Roles, input, checks and their order are those of §2.8.1, with `cancellation_request_id` in place of `correction_request_id`, and the two
kinds exchanged: asking while a cancellation is already pending is 409 `ORDER_UNSETTLED`, and the id of a correction never matches
`cancellation_request_id` (409 `ORDER_CHANGED`). A confirmation sent twice is 409 `ORDER_FINAL`. On success the order's status changes
and one audit entry is written; the request does not change, not even `updated_at`. Only a confirmation changes a budget.

- **One request per order.** Asking for the other kind replaces the request that is pending or was declined, in one step. Withdrawing first
  would state that the order still stands. There is no event of its own for this: the new entry names the replaced one in `replaces_request_id`.
- **Pending or declined**, a cancellation blocks as a correction does: the order still counts, so no other order can be recorded, and
  the budget keeps the amount. After a decline it is not settled whether the order still stands.
- **Procurement can always withdraw**, pending or declined, with a reason. The order is then ISSUED again.
- **Confirmed**, the full amount of the selected quotation leaves `approved_amount`, in the same transaction, and is available again.
  The budget is the one the request was forwarded against, whatever the year is now; `reserved_amount` and `amount` do not change. A
  request without a budget (forwarded before v2.5) releases nothing, and its order is CANCELLED all the same. `released_amount` on
  the history entry is the amount, or `null` without a budget.
- **This is final and cannot be undone.** `order` stays in the detail as CANCELLED and still counts, so recording is 409 `ORDER_EXISTS`,
  every action of §2.8.1 and §2.8.2 is 409 `ORDER_FINAL`, and `allowed_actions` is `[]` for everyone. Buying after all needs a new request.

## 3. Example JSON

### 3.1 Employee views own approved request — full response

`GET /api/requests/100` → 200

```json
{
  "data": {
    "id": 100,
    "title": "Laptops for new hires",
    "justification": "Two developers start on 3 November.",
    "currency": "EUR",
    "status": "APPROVED",
    "items": [
      { "id": 500, "description": "Laptop", "quantity": 2 },
      { "id": 501, "description": "Docking station", "quantity": 2 }
    ],
    "decision": { "outcome": "APPROVED", "note": "OK for Q4", "decided_at": "2026-10-02T09:14:03Z" },
    "history": [
      { "event": "CREATED",   "from_status": null,               "to_status": "DRAFT",            "actor_role": "EMPLOYEE",    "occurred_at": "2026-09-28T08:00:00Z", "note": null },
      { "event": "SUBMITTED", "from_status": "DRAFT",            "to_status": "SUBMITTED",        "actor_role": "EMPLOYEE",    "occurred_at": "2026-09-28T08:20:11Z", "note": null },
      { "event": "FORWARDED", "from_status": "SUBMITTED",        "to_status": "PENDING_APPROVAL", "actor_role": "PROCUREMENT", "occurred_at": "2026-09-30T13:05:40Z", "note": null },
      { "event": "APPROVED",  "from_status": "PENDING_APPROVAL", "to_status": "APPROVED",         "actor_role": "MANAGER",     "occurred_at": "2026-10-02T09:14:03Z", "note": "OK for Q4" }
    ],
    "allowed_actions": [],
    "created_at": "2026-09-28T08:00:00Z",
    "updated_at": "2026-10-02T09:14:03Z"
  }
}
```

Absent by design (not null): `quotations`, `quotation_revision`, `forwarding`, any supplier/amount/reason, `owner`, actor
names, (v2.3) `department`, (v2.6) `approved_before_orders`, `order` and `orders_recorded_in_error`, and (v2.2) `approval`, `approval_policy`, `approval_level` and anything else about levels, thresholds or Managers.

On a two-level request the history also gains the first approval, with the same six keys. Until the final decision `status`
stays PENDING_APPROVAL and `decision` stays `null`:

```json
{ "event": "LEVEL_1_APPROVED", "from_status": "PENDING_APPROVAL", "to_status": "PENDING_APPROVAL", "actor_role": "MANAGER", "occurred_at": "2026-10-01T10:00:00Z", "note": "Fine for this quarter" }
```

Once Procurement has recorded an order (§2.8), the history gains this entry, again with the same six keys. `note` is always `null`, and
nothing else in the response changes. `occurred_at` is when it was recorded, not the day the order was placed. The entry says
that an order was recorded as placed, not that it still stands, so a client must not present it as a current state:

```json
{ "event": "ORDER_ISSUED", "from_status": "APPROVED", "to_status": "APPROVED", "actor_role": "PROCUREMENT", "occurred_at": "2026-10-05T08:12:44Z", "note": null }
```

When a Manager confirms that this order was never placed (§2.8.1), or (v2.9) that it was cancelled with the supplier (§2.8.2), the
history gains one of these, again without a reason or an amount. Nothing shows that
a correction or cancellation was asked for, withdrawn or declined:

```json
{ "event": "ORDER_RECORDED_IN_ERROR", "from_status": "APPROVED", "to_status": "APPROVED", "actor_role": "MANAGER", "occurred_at": "2026-10-07T13:40:02Z", "note": null }
```

```json
{ "event": "ORDER_CANCELLED", "from_status": "APPROVED", "to_status": "APPROVED", "actor_role": "MANAGER", "occurred_at": "2026-10-07T13:40:02Z", "note": null }
```

### 3.2 Procurement views SUBMITTED request — full response

`GET /api/requests/100` → 200

```json
{
  "data": {
    "id": 100,
    "title": "Laptops for new hires",
    "justification": "Two developers start on 3 November.",
    "currency": "EUR",
    "status": "SUBMITTED",
    "owner": { "id": 1, "name": "Employee E" },
    "department": { "id": 1, "name": "Operations" },
    "budget": {
      "id": 4, "department": { "id": 1, "name": "Operations" }, "year": 2026, "currency": "EUR",
      "amount": "40000.00", "reserved_amount": "7000.00", "approved_amount": "30000.00", "available_amount": "3000.00"
    },
    "assigned_manager": null,
    "approval": null,
    "approval_policy": { "amount": "10000.00", "currency": "EUR" },
    "items": [
      { "id": 500, "description": "Laptop", "quantity": 2 },
      { "id": 501, "description": "Docking station", "quantity": 2 }
    ],
    "quotation_revision": 2,
    "quotations": [
      { "id": 700, "supplier_id": 10, "supplier_name": "Supplier A", "total_amount": "3100.00", "currency": "EUR", "approval_levels_if_selected": 1, "fits_budget_if_selected": false, "updated_at": "2026-09-30T10:01:00Z" },
      { "id": 701, "supplier_id": 11, "supplier_name": "Supplier B", "total_amount": "2950.00", "currency": "EUR", "approval_levels_if_selected": 1, "fits_budget_if_selected": true, "updated_at": "2026-09-30T10:07:30Z" }
    ],
    "forwarding": null,
    "decision": null,
    "approved_before_orders": false,
    "order": null,
    "orders_recorded_in_error": [],
    "history": [
      { "event": "CREATED",   "from_status": null,    "to_status": "DRAFT",     "actor": { "id": 1, "name": "Employee E", "role": "EMPLOYEE" }, "occurred_at": "2026-09-28T08:00:00Z", "note": null, "forwarding_snapshot": null, "assignment": null, "approval_level": null, "order": null },
      { "event": "SUBMITTED", "from_status": "DRAFT", "to_status": "SUBMITTED", "actor": { "id": 1, "name": "Employee E", "role": "EMPLOYEE" }, "occurred_at": "2026-09-28T08:20:11Z", "note": null, "forwarding_snapshot": null, "assignment": null, "approval_level": null, "order": null }
    ],
    "allowed_actions": ["add_quotation", "update_quotation", "delete_quotation", "forward"],
    "created_at": "2026-09-28T08:00:00Z",
    "updated_at": "2026-09-30T10:07:30Z"
  }
}
```

`forward` appears only while the request has at least one quotation; with none, `allowed_actions` is
`["add_quotation", "update_quotation", "delete_quotation"]`. Managers get `[]` on a SUBMITTED request.

`department` (v2.3) is the owner's department when the request was submitted, in every staff detail whatever the status. It is
`null` only on requests forwarded before departments existed.

`approval_policy` (the threshold forwarding would apply now) and each quotation's `approval_levels_if_selected` (1 or 2) are
set only while the request is SUBMITTED, otherwise `null`. They let the form ask for a second Manager without comparing
money in the browser; `forward` decides again under the lock.

`budget` (v2.5) is in every staff detail. While the request is SUBMITTED it is the budget forwarding would use now, or `null` when
there is none. Afterwards it is the one the request was forwarded against, or `null` when that was before v2.5. The figures are
always the current ones of the whole budget (§2.7), not those at forwarding. Each quotation's `fits_budget_if_selected` says
whether its amount is at most `available_amount` (`false` without a budget); `null` once the request is not SUBMITTED. It is a hint
too: another request may reserve first.

In every staff detail since v2.6:

- `approved_before_orders`: `true` on a request approved before v2.6 (§2.8). It tells "no order recorded" from "not tracked".
- `order`: `null`, or the order that counts, `{ id, status, placed_on, supplier_name, total_amount, currency, items, unsettled_request }` (§3.6). Each
  item is `{ id, description, quantity, received_quantity }`, where `id` is the order line's, not the requested item's. In v2.9 `status` is
  `"ISSUED"`, `"CORRECTION_REQUESTED"`, `"CORRECTION_DECLINED"`, `"CANCELLATION_REQUESTED"`, `"CANCELLATION_DECLINED"` or `"CANCELLED"`, and
  `received_quantity` is always `null`.
- `order.unsettled_request` (v2.7): `null` while ISSUED or CANCELLED, otherwise the correction or (v2.8) cancellation that is pending or was declined, `{ id, reason,
  requested_by, requested_at, confirming_manager, decline_reason }` (§3.7, §3.8). `order.status` says which kind it is. `decline_reason` is `null` while it is pending.
- `orders_recorded_in_error`: kept records of orders that were never placed, newest first, as `{ id, placed_on }` (§2.8.1). Who and why is in
  the history, under the same `order_id`.
- `history[].order`: `null` on every event but the order events (§3.6).

### 3.3 Forwarding

Request body:

```json
{ "selected_quotation_id": 701, "recommendation_reason": "Lowest price, 5-day delivery", "expected_quotation_revision": 2, "assigned_manager_id": 3, "second_manager_id": null }
```

200 — **partial response** (only changed fields shown; the real body is the full staff detail from §3.2):

```json
{
  "data": {
    "id": 100,
    "status": "PENDING_APPROVAL",
    "quotation_revision": 2,
    "budget": {
      "id": 4, "department": { "id": 1, "name": "Operations" }, "year": 2026, "currency": "EUR",
      "amount": "40000.00", "reserved_amount": "9950.00", "approved_amount": "30000.00", "available_amount": "50.00"
    },
    "assigned_manager": { "id": 3, "name": "Manager M" },
    "approval": { "levels": 1, "current_level": 1, "threshold": { "amount": "10000.00", "currency": "EUR" }, "second_manager": null },
    "approval_policy": null,
    "forwarding": {
      "selected_quotation_id": 701,
      "recommendation_reason": "Lowest price, 5-day delivery",
      "forwarded_by": { "id": 2, "name": "Procurement P", "role": "PROCUREMENT" },
      "forwarded_at": "2026-09-30T13:05:40Z"
    },
    "allowed_actions": ["assign_manager"]
  }
}
```

The history gains this entry (shown alone; earlier entries unchanged):

```json
{
  "event": "FORWARDED", "from_status": "SUBMITTED", "to_status": "PENDING_APPROVAL",
  "actor": { "id": 2, "name": "Procurement P", "role": "PROCUREMENT" },
  "occurred_at": "2026-09-30T13:05:40Z", "note": null,
  "forwarding_snapshot": {
    "selected_quotation_id": 701, "supplier_name": "Supplier B", "total_amount": "2950.00",
    "currency": "EUR", "recommendation_reason": "Lowest price, 5-day delivery", "quotation_revision": 2,
    "assigned_manager": { "id": 3, "name": "Manager M" },
    "approval_levels": 1, "approval_threshold": "10000.00", "second_manager": null,
    "budget": { "id": 4, "department": { "id": 1, "name": "Operations" }, "year": 2026 }
  },
  "assignment": null,
  "approval_level": null,
  "order": null
}
```

With a selected amount of `"10000.00"` or more and `"second_manager_id": 4`, the same call gives (**partial**):

```json
{
  "data": {
    "assigned_manager": { "id": 3, "name": "Manager M" },
    "approval": { "levels": 2, "current_level": 1, "threshold": { "amount": "10000.00", "currency": "EUR" }, "second_manager": { "id": 4, "name": "Manager N" } },
    "allowed_actions": ["assign_manager", "assign_second_manager"]
  }
}
```

`approval` is `null` before forwarding. `approval.threshold` is the one frozen at forwarding; `null` means the request was
forwarded before v2.2 and stays one level whatever its amount. In the snapshot, `approval_levels`, `approval_threshold` and
`second_manager` are all `null` on entries written before v2.2, and `budget` on entries written before v2.5. It names the budget
only: the figures are not copied.

`forwarded_by` and `forwarded_at` are the actor and time of the FORWARDED audit entry. The
`forwarding_snapshot` is a copy taken at forwarding time: later supplier renames or quotation changes
do not alter it. Every other history entry has `"forwarding_snapshot": null`. Neither `forwarding` nor
`forwarding_snapshot` ever appears in an Employee response; the Employee sees the FORWARDED entry as
`{ event, from_status, to_status, actor_role, occurred_at, note }` only (§3.1).

409 stale revision:

```json
{ "code": "QUOTATIONS_CHANGED", "message": "Quotations changed; review and retry.", "details": { "current_status": "SUBMITTED" } }
```

409 second forward:

```json
{ "code": "ALREADY_FORWARDED", "message": "This request has already been forwarded.", "details": { "current_status": "PENDING_APPROVAL" } }
```

422 two approvals needed, no second Manager:

```json
{ "code": "VALIDATION_FAILED", "message": "The given data was invalid.", "errors": { "second_manager_id": ["A second Manager is required: the amount is at or above EUR 10000.00."] } }
```

422 selected quotation not in the request:

```json
{ "code": "VALIDATION_FAILED", "message": "The given data was invalid.", "errors": { "selected_quotation_id": ["The selected quotation does not belong to this request."] } }
```

422 no budget, or not enough available:

```json
{ "code": "NO_BUDGET", "message": "There is no budget for this request.", "errors": { "selected_quotation_id": ["Operations has no EUR budget for 2027."] } }
```

```json
{ "code": "BUDGET_EXCEEDED", "message": "The selected quotation is more than the available budget.", "errors": { "selected_quotation_id": ["EUR 9800.00 is more than the EUR 4100.00 available to Operations in 2027."] } }
```

### 3.4 Manager views pending request and decides

`GET /api/requests/100` → 200 — **partial response** (same staff shape as §3.2; differing fields shown):

```json
{
  "data": {
    "id": 100,
    "status": "PENDING_APPROVAL",
    "budget": {
      "id": 4, "department": { "id": 1, "name": "Operations" }, "year": 2026, "currency": "EUR",
      "amount": "40000.00", "reserved_amount": "9950.00", "approved_amount": "30000.00", "available_amount": "50.00"
    },
    "assigned_manager": { "id": 3, "name": "Manager M" },
    "approval": { "levels": 1, "current_level": 1, "threshold": { "amount": "10000.00", "currency": "EUR" }, "second_manager": null },
    "forwarding": {
      "selected_quotation_id": 701,
      "recommendation_reason": "Lowest price, 5-day delivery",
      "forwarded_by": { "id": 2, "name": "Procurement P", "role": "PROCUREMENT" },
      "forwarded_at": "2026-09-30T13:05:40Z"
    },
    "decision": null,
    "allowed_actions": ["approve", "reject"]
  }
}
```

`allowed_actions` is `["approve", "reject"]` only for Manager M (the one of the current level); any other Manager gets the same body
with `"allowed_actions": []`, and a decision from them is:

```json
{ "code": "NOT_ASSIGNED_MANAGER", "message": "Only the Manager assigned to this request can decide it." }
```

`approve`/`reject` appear only for the current level's Manager on a PENDING_APPROVAL request. Procurement gets the
assignment actions there (§2.5). On REJECTED every role gets `[]`. On APPROVED Procurement gets `["issue_order"]` while an order can be
recorded (§2.8); the actions on a recorded order, for Procurement and for the Manager who gave the final approval, are in the table in §2.8.1.

`POST /api/requests/100/approve` `{ "expected_approval_level": 1, "comment": "OK for Q4" }` → 200 — **partial response**:

```json
{
  "data": {
    "id": 100,
    "status": "APPROVED",
    "budget": {
      "id": 4, "department": { "id": 1, "name": "Operations" }, "year": 2026, "currency": "EUR",
      "amount": "40000.00", "reserved_amount": "7000.00", "approved_amount": "32950.00", "available_amount": "50.00"
    },
    "decision": {
      "outcome": "APPROVED", "note": "OK for Q4",
      "decided_by": { "id": 3, "name": "Manager M", "role": "MANAGER" },
      "decided_at": "2026-10-02T09:14:03Z",
      "approval_level": 1
    },
    "allowed_actions": []
  }
}
```

`POST /api/requests/100/reject` `{ "expected_approval_level": 1, "reason": "Over budget this quarter" }` → 200 — **partial response**:

```json
{
  "data": {
    "id": 100,
    "status": "REJECTED",
    "budget": {
      "id": 4, "department": { "id": 1, "name": "Operations" }, "year": 2026, "currency": "EUR",
      "amount": "40000.00", "reserved_amount": "7000.00", "approved_amount": "30000.00", "available_amount": "3000.00"
    },
    "decision": {
      "outcome": "REJECTED", "note": "Over budget this quarter",
      "decided_by": { "id": 3, "name": "Manager M", "role": "MANAGER" },
      "decided_at": "2026-10-02T09:14:03Z",
      "approval_level": 1
    },
    "allowed_actions": []
  }
}
```

The history gains one entry (staff shape shown; the Employee sees it as `{ event, from_status, to_status, actor_role, occurred_at, note }`):

```json
{
  "event": "REJECTED", "from_status": "PENDING_APPROVAL", "to_status": "REJECTED",
  "actor": { "id": 3, "name": "Manager M", "role": "MANAGER" },
  "occurred_at": "2026-10-02T09:14:03Z", "note": "Over budget this quarter",
  "forwarding_snapshot": null, "assignment": null, "approval_level": 1, "order": null
}
```

`approval_level` is 1 or 2 on decision (LEVEL_1_APPROVED, APPROVED, REJECTED) and assignment entries, and `null` on every
other entry. Entries written before levels existed belong to level 1 and are returned as 1.

On a two-level request, Manager M's approval at level 1 is **not** final. 200 — **partial response**:

```json
{
  "data": {
    "id": 100,
    "status": "PENDING_APPROVAL",
    "assigned_manager": { "id": 3, "name": "Manager M" },
    "approval": { "levels": 2, "current_level": 2, "threshold": { "amount": "10000.00", "currency": "EUR" }, "second_manager": { "id": 4, "name": "Manager N" } },
    "decision": null,
    "allowed_actions": []
  }
}
```

The history gains the first approval; Manager N is now offered `["approve", "reject"]` and decides with
`"expected_approval_level": 2`:

```json
{
  "event": "LEVEL_1_APPROVED", "from_status": "PENDING_APPROVAL", "to_status": "PENDING_APPROVAL",
  "actor": { "id": 3, "name": "Manager M", "role": "MANAGER" },
  "occurred_at": "2026-10-01T10:00:00Z", "note": "Fine for this quarter",
  "forwarding_snapshot": null, "assignment": null, "approval_level": 1, "order": null
}
```

The comment/reason is **employee-visible** (`decision.note` and the history `note`), the first approval's comment included. The Employee's `decision` is
`{ outcome, note, decided_at }`, without `decided_by`.

409 lost race, repeated or opposite decision:

```json
{ "code": "ALREADY_DECIDED", "message": "This request has already been decided by another user. Reload to see the outcome.", "details": { "current_status": "APPROVED" } }
```

409 stale approval level (e.g. the first approval sent twice):

```json
{ "code": "APPROVAL_LEVEL_CHANGED", "message": "This request has moved to another approval level; review it before continuing.", "details": { "current_status": "PENDING_APPROVAL", "current_approval_level": 2 } }
```

409 not yet forwarded:

```json
{ "code": "NOT_PENDING_APPROVAL", "message": "This request is not awaiting approval.", "details": { "current_status": "SUBMITTED" } }
```

422 blank reason:

```json
{ "code": "VALIDATION_FAILED", "message": "The given data was invalid.", "errors": { "reason": ["The reason field is required."] } }
```

### 3.5 Staff overview

`GET /api/overview` as Manager M → 200 — `monthly` is shortened here; the real body always has 12 entries:

```json
{
  "data": {
    "status_counts": { "SUBMITTED": 4, "PENDING_APPROVAL": 3, "APPROVED": 12, "REJECTED": 2 },
    "unassigned_pending": 0,
    "monthly": [
      { "month": "2026-11", "submitted": 6, "approved": 5, "rejected": 1 },
      { "month": "2026-12", "submitted": 3, "approved": 2, "rejected": 0 }
    ],
    "approved_value": [
      { "currency": "EUR", "total_amount": "18250.00" },
      { "currency": "USD", "total_amount": "4100.50" }
    ],
    "needs_action": {
      "total": 1,
      "items": [
        {
          "id": 100,
          "title": "Laptops for new hires",
          "status": "PENDING_APPROVAL",
          "owner": { "id": 1, "name": "Employee E" },
          "currency": "EUR",
          "selected_amount": "2950.00",
          "waiting_since": "2026-12-02T13:05:40Z",
          "approval_level": 1
        }
      ]
    }
  }
}
```

### 3.6 Procurement records an order

`POST /api/requests/100/order` `{ "placed_on": "2026-10-05", "previous_order_id": null }` → 201 — **partial response** (only changed
fields shown; the real body is the full staff detail from §3.2):

```json
{
  "data": {
    "id": 100,
    "status": "APPROVED",
    "approved_before_orders": false,
    "order": {
      "id": 40,
      "status": "ISSUED",
      "placed_on": "2026-10-05",
      "supplier_name": "Supplier B",
      "total_amount": "2950.00",
      "currency": "EUR",
      "items": [
        { "id": 90, "description": "Laptop", "quantity": 2, "received_quantity": null },
        { "id": 91, "description": "Docking station", "quantity": 2, "received_quantity": null }
      ],
      "unsettled_request": null
    },
    "orders_recorded_in_error": [],
    "allowed_actions": ["request_order_cancellation", "request_order_correction"]
  }
}
```

The history gains this entry (staff shape shown; the Employee's is in §3.1). Of its `order` object only `order_id` and `placed_on` are
set on ORDER_ISSUED:

```json
{
  "event": "ORDER_ISSUED", "from_status": "APPROVED", "to_status": "APPROVED",
  "actor": { "id": 2, "name": "Procurement P", "role": "PROCUREMENT" },
  "occurred_at": "2026-10-05T08:12:44Z", "note": null,
  "forwarding_snapshot": null, "assignment": null, "approval_level": null,
  "order": {
    "order_id": 40, "placed_on": "2026-10-05", "correction_request_id": null, "cancellation_request_id": null,
    "replaces_request_id": null, "reason": null, "note": null, "released_amount": null
  }
}
```

409 the request is not approved, was approved before v2.6, already has an order, or the caller's `previous_order_id` is out of date:

```json
{ "code": "REQUEST_NOT_APPROVED", "message": "An order can be recorded only for an approved request.", "details": { "current_status": "PENDING_APPROVAL" } }
```

```json
{ "code": "ORDER_NOT_TRACKED", "message": "This request was approved before orders were recorded in the system, so no order can be recorded for it.", "details": { "current_status": "APPROVED" } }
```

```json
{ "code": "ORDER_EXISTS", "message": "An order has already been recorded for this request.", "details": { "current_status": "APPROVED", "order_status": "ISSUED" } }
```

```json
{ "code": "ORDER_CHANGED", "message": "The order records of this request have changed; review and retry.", "details": { "current_status": "APPROVED" } }
```

422 the day is before the final approval:

```json
{ "code": "VALIDATION_FAILED", "message": "The given data was invalid.", "errors": { "placed_on": ["The date must not be earlier than the day of the final approval (2026-10-02, UTC)."] } }
```

### 3.7 An order recorded in error is corrected

`POST /api/requests/100/order/correction` `{ "order_id": 40, "replaces_request_id": null, "reason": "Recorded on the wrong request." }`
→ 200 — **partial response**; the other `order` fields are unchanged (§3.6):

```json
{
  "data": {
    "id": 100,
    "status": "APPROVED",
    "order": {
      "id": 40,
      "status": "CORRECTION_REQUESTED",
      "unsettled_request": {
        "id": 812,
        "reason": "Recorded on the wrong request.",
        "requested_by": { "id": 2, "name": "Procurement P", "role": "PROCUREMENT" },
        "requested_at": "2026-10-06T09:30:00Z",
        "confirming_manager": { "id": 3, "name": "Manager M" },
        "decline_reason": null
      }
    },
    "orders_recorded_in_error": [],
    "allowed_actions": ["withdraw_order_correction", "request_order_cancellation"]
  }
}
```

`unsettled_request.id` is the id of the ORDER_CORRECTION_REQUESTED history entry, which has it as its own `correction_request_id`. The
entry that answers it has the same one, so each answer can be matched to its reason. Its `order` object:

```json
{
  "order_id": 40, "placed_on": null, "correction_request_id": 812, "cancellation_request_id": null,
  "replaces_request_id": null, "reason": "Recorded on the wrong request.", "note": null, "released_amount": null
}
```

`POST …/order/correction/decline` `{ "correction_request_id": 812, "reason": "Please check with the supplier first." }` → 200: `order.status` is
`"CORRECTION_DECLINED"` and `order.unsettled_request.decline_reason` the reason sent. Procurement may ask again, or for a cancellation (§3.8), with `"replaces_request_id": 812`,
or withdraw with `{ "correction_request_id": 812, "reason": "The supplier has the order." }`, which makes it `"ISSUED"` with `unsettled_request` `null`.

`POST …/order/correction/confirm` `{ "correction_request_id": 812 }` by Manager M, while it is pending → 200 — **partial response**:

```json
{
  "data": {
    "id": 100,
    "status": "APPROVED",
    "order": null,
    "orders_recorded_in_error": [{ "id": 40, "placed_on": "2026-10-05" }],
    "allowed_actions": []
  }
}
```

The ORDER_RECORDED_IN_ERROR entry has the Manager as `actor`, and of its `order` object only `order_id` and `correction_request_id` set. The real
order is then recorded with `"previous_order_id": 40` (§3.6).

409 no order counts, it has ended, the same kind of request is already pending, or an id is out of date:

```json
{ "code": "NOT_ORDERED", "message": "No order is recorded for this request.", "details": { "current_status": "APPROVED" } }
```

```json
{ "code": "ORDER_FINAL", "message": "This order is already closed or cancelled.", "details": { "current_status": "APPROVED", "order_status": "CLOSED" } }
```

```json
{ "code": "ORDER_UNSETTLED", "message": "A request about this order is not settled yet; review it before continuing.", "details": { "current_status": "APPROVED", "order_status": "CORRECTION_REQUESTED" } }
```

```json
{ "code": "ORDER_CHANGED", "message": "The order records of this request have changed; review and retry.", "details": { "current_status": "APPROVED", "order_status": "ISSUED" } }
```

403 a Manager who did not give the final approval:

```json
{ "code": "NOT_ASSIGNED_MANAGER", "message": "Only the Manager who gave the final approval can confirm or decline this." }
```

### 3.8 An order is reported as cancelled with the supplier

Correction 812 of order 40 is pending (§3.7), but Procurement finds out that the order was placed and has since been cancelled. `POST
/api/requests/100/order/cancellation` `{ "order_id": 40, "replaces_request_id": 812, "reason": "Cancelled by phone, nothing was delivered." }` → 200 —
**partial response**; the other `order` fields are unchanged. From an ISSUED order it is the same, with `"replaces_request_id": null`:

```json
{
  "data": {
    "id": 100,
    "status": "APPROVED",
    "order": {
      "id": 40,
      "status": "CANCELLATION_REQUESTED",
      "unsettled_request": {
        "id": 815,
        "reason": "Cancelled by phone, nothing was delivered.",
        "requested_by": { "id": 2, "name": "Procurement P", "role": "PROCUREMENT" },
        "requested_at": "2026-10-06T14:05:00Z",
        "confirming_manager": { "id": 3, "name": "Manager M" },
        "decline_reason": null
      }
    },
    "orders_recorded_in_error": [],
    "allowed_actions": ["withdraw_order_cancellation", "request_order_correction"]
  }
}
```

The `order` object of the ORDER_CANCELLATION_REQUESTED history entry, with its own id as `cancellation_request_id`:

```json
{
  "order_id": 40, "placed_on": null, "correction_request_id": null, "cancellation_request_id": 815,
  "replaces_request_id": 812, "reason": "Cancelled by phone, nothing was delivered.", "note": null, "released_amount": null
}
```

Correction 812 can no longer be answered: `POST …/order/correction/confirm` `{ "correction_request_id": 812 }` is now 409 `ORDER_CHANGED` with
`"order_status": "CANCELLATION_REQUESTED"`.

`POST …/order/cancellation/decline` `{ "cancellation_request_id": 815, "reason": "Please get it in writing." }` by Manager M → 200: `order.status` is
`"CANCELLATION_DECLINED"` and `order.unsettled_request.decline_reason` the reason sent. Procurement may ask again, or for a correction, with
`"replaces_request_id": 815`, or withdraw with `{ "cancellation_request_id": 815, "reason": "The supplier delivers after all." }`, which makes it
`"ISSUED"` with `unsettled_request` `null`.

### 3.9 A cancellation is confirmed

`POST /api/requests/100/order/cancellation/confirm` `{ "cancellation_request_id": 815 }` by Manager M, while it is pending (§3.8) → 200 —
**partial response**; the other `order` fields are unchanged. The EUR 2950.00 approved in §3.4 is available again:

```json
{
  "data": {
    "id": 100,
    "status": "APPROVED",
    "budget": {
      "id": 4, "department": { "id": 1, "name": "Operations" }, "year": 2026, "currency": "EUR",
      "amount": "40000.00", "reserved_amount": "7000.00", "approved_amount": "30000.00", "available_amount": "3000.00"
    },
    "order": { "id": 40, "status": "CANCELLED", "unsettled_request": null },
    "orders_recorded_in_error": [],
    "allowed_actions": []
  }
}
```

The ORDER_CANCELLED entry has the Manager as `actor`. Its `order` object, with `released_amount` `null` when the request has no budget:

```json
{
  "order_id": 40, "placed_on": null, "correction_request_id": null, "cancellation_request_id": 815,
  "replaces_request_id": null, "reason": null, "note": null, "released_amount": "2950.00"
}
```

409 the same call again, or any other request about this order (recording another one is `ORDER_EXISTS`):

```json
{ "code": "ORDER_FINAL", "message": "This order is already closed or cancelled.", "details": { "current_status": "APPROVED", "order_status": "CANCELLED" } }
```

## 4. Error contract

Error envelope (never wrapped in `data`):

```json
{ "code": "STABLE_CODE", "message": "Safe human-readable text", "errors": { "field": ["…"] }, "details": { "current_status": "…" } }
```

`errors` only on 422; `details` only on 409 (`APPROVAL_LEVEL_CHANGED` adds `current_approval_level`, the `ORDER_…` codes add `order_status` when an order counts;
the budget conflicts have only `budget_id` or `current_amount`, no `current_status`). Clients branch on `code`.

| Status | Meaning | Codes |
|---|---|---|
| 401 | No valid session | `UNAUTHENTICATED` |
| 403 | Role may never perform this action; login from a non-stateful origin; a Manager deciding a request whose current approval level is not theirs; or one answering a correction or cancellation of an order without having given the final approval | `FORBIDDEN_ROLE`, `STATEFUL_ORIGIN_REQUIRED`, `NOT_ASSIGNED_MANAGER` |
| 404 | Does not exist **or** not visible (indistinguishable) | `NOT_FOUND` |
| 409 | Valid input, but current state/level/revision/assignment/order/budget forbids it; reload, never resend automatically | `REQUEST_NOT_DRAFT`, `QUOTATIONS_LOCKED`, `ALREADY_FORWARDED`, `QUOTATIONS_CHANGED`, `NOT_PENDING_APPROVAL`, `ALREADY_DECIDED`, `REQUEST_FINAL`, `ASSIGNMENT_CHANGED`, `APPROVAL_LEVEL_CHANGED`, `BUDGET_EXISTS`, `BUDGET_CHANGED`, `REQUEST_NOT_APPROVED`, `ORDER_NOT_TRACKED`, `ORDER_EXISTS`, `ORDER_CHANGED`, `NOT_ORDERED`, `ORDER_FINAL`, `ORDER_UNSETTLED` |
| 419 | CSRF token missing/expired (Laravel default) | `CSRF_TOKEN_MISMATCH` |
| 422 | Fixable input problem, or a forward the budget does not cover | `VALIDATION_FAILED`, `SUBMISSION_INCOMPLETE`, `CURRENCY_MISMATCH`, `NO_QUOTATIONS`, `NO_BUDGET`, `BUDGET_EXCEEDED` |
| 429 | Login throttled | `TOO_MANY_ATTEMPTS` |

419 is Laravel's standard status for `TokenMismatchException`; we keep it rather than inventing a remap.
Client handling: re-fetch `/sanctum/csrf-cookie` and retry once; if it repeats, treat the session as expired.

Refused attempts are never business-audited (AC5.3).

## 5. Authorization & role-specific shapes

1. `auth:sanctum` → 401.
2. Role middleware per route group → 403.
3. Scoped lookup (never bare `find`): Employee `owner_id = me`; staff (Procurement, Manager) `status <> DRAFT`
   → 404. Any other role finds nothing: Finance is refused at step 2, and would see no request without it.
4. Form request validation → 422.
5. Domain action in one transaction: lock row → state check (409) → data rules (422) → write → audit → commit.

State is checked only under the row lock, never in a policy, to avoid time-of-check/time-of-use races.
Employee resources are explicit allow-lists; employee queries never load quotation data, and select only
employee-safe columns of `purchase_requests` and `audit_entries` (never `department_id`, `budget_id`, `selected_quotation_id`,
`recommendation_reason`, `assigned_manager_id`, the approval-level columns, `approved_before_orders` or the audit snapshot, order details, reason, Manager and level
columns). Both Manager
assignment events reach the Employee as one generic `MANAGER_ASSIGNMENT_CHANGED` history entry (`actor_role`, time,
`note: null`), never with Manager names, ids, the level or the reason. Next.js never filters fields.

The Employee sees the first approval of a two-level request as a LEVEL_1_APPROVED history entry with its comment (v2.2), but
never a level number, the number of levels, the threshold or the policy. Accepted consequence: the event exists only on
two-level requests, so an Employee who knows the policy can infer from it that the selected amount is at or above the
threshold (and from an approval without it, that the amount is below).

Which history events an Employee gets is a fixed list, applied in the query (v2.6): the eight events that existed before,
ORDER_ISSUED, ORDER_RECORDED_IN_ERROR and ORDER_CANCELLED (written since v2.9). An event that is not on the list never reaches them, so
a new one stays hidden until it is added on purpose. (The list also names ORDER_CLOSED, which no endpoint writes yet.)

Orders are staff data (v2.6): the Employee learns that an order was recorded as placed, confirmed as recorded in error or cancelled, by which role
and when, but never the supplier, the amount, the lines, `placed_on` or a reason. They are not told either that a request is outside order
tracking, or that a correction or cancellation is pending, was declined or was withdrawn. Finance sees nothing about orders but the effect of a
cancelled one on `approved_amount`, below.

Budgets are staff data (v2.5): their figures would reveal amounts. An Employee gets no budget field, and nothing in their
responses shows that a request waits because of a budget: it stays SUBMITTED. Procurement and Managers see the budget of a request
they can see, never the list of budgets or its changes. Finance sees the totals, but not which requests they come from. Accepted consequence: a change of `reserved_amount` between two reads
can be the amount of a single quotation, so Finance can infer an amount and its time, but not the request, its owner or the supplier.
The same holds for an `approved_amount` that falls between two reads (v2.9): Finance can infer the amount and time of a cancelled order, but
not the request, its owner or the supplier.

Authenticated responses are `Cache-Control: no-store, private`.

### 5.1 UI requirements: the decision note is employee-visible

The approval `comment` (at either level) and the rejection `reason` are stored as the decision's audit `note` and returned
**verbatim** to the request's Employee, as `history[].note` on the LEVEL_1_APPROVED/APPROVED/REJECTED entry and, for the
final decision, as `decision.note`. This is intended:
the Employee must be able to read why the request was approved or rejected. The API does not filter, redact or
classify the text, and will not (§8.13). The future frontend must therefore:

1. On the approve and reject forms, state next to the field, before submission, that the requester will see this text.
   Wording to the effect of "Visible to the requester. Do not include supplier names, amounts, budget figures or the
   recommendation."
2. Not present the comment or reason as an internal or staff-only note anywhere (no "private note" label, no lock icon).
3. Show the note to the Employee as plain text exactly as returned (escaped, not rendered as HTML or Markdown), and not
   hide or truncate it.
4. Not rely on the UI to protect staff-only data: the field is free text, and the warning is the only safeguard.

## 6. Authentication

Sanctum SPA cookie sessions (recommended for the first-party Next.js app). Requires frontend and API on the same
site; `SANCTUM_STATEFUL_DOMAINS`, `SESSION_DOMAIN`, CORS `supports_credentials`, `credentials: 'include'`.
CSRF via `XSRF-TOKEN` cookie → `X-XSRF-TOKEN` header; mismatch → **419**.

Unresolved deployment assumptions: hosting domains (same site?), subdomain vs path routing, whether Next.js SSR
calls the API, session store/lifetime, user provisioning (seeded only in MVP).

## 7. State-changing endpoints → acceptance criteria → audit

**Business audit events: the five workflow steps CREATED, SUBMITTED, FORWARDED, APPROVED, REJECTED, (v2) the Manager
assignment changes MANAGER_ASSIGNED and MANAGER_REASSIGNED, (v2.2) the first of two approvals, LEVEL_1_APPROVED, (v2.6)
ORDER_ISSUED, (v2.7) the four correction events ORDER_CORRECTION_REQUESTED, ORDER_CORRECTION_WITHDRAWN, ORDER_CORRECTION_DECLINED and
ORDER_RECORDED_IN_ERROR, and (v2.8, v2.9) the four cancellation events ORDER_CANCELLATION_REQUESTED, ORDER_CANCELLATION_WITHDRAWN,
ORDER_CANCELLATION_DECLINED and ORDER_CANCELLED.**
Draft edits, supplier changes, quotation create/edit/delete, login/logout and refused attempts create none. Budget changes
are not request events either: they have their own append-only record, `budget_changes` (§2.7).

| Endpoint | Transition | AC | Audit |
|---|---|---|---|
| `POST /api/requests` | → DRAFT | AC0.1, AC0.2 | CREATED |
| `PUT /api/requests/{id}` | draft edit | AC0.3, AC0.4, AC1.3 | none |
| `POST /api/requests/{id}/submit` | DRAFT → SUBMITTED | AC1.1, AC1.2 | SUBMITTED |
| supplier create/edit | — | matrix | none |
| quotation create/edit/delete | — | AC2.0a–c, AC2.3 | none (revision +1) |
| `POST …/forward` | SUBMITTED → PENDING_APPROVAL | AC2.1–2.3 | FORWARDED |
| `POST …/approve` at the last level | → APPROVED | AC3.1, AC3.2 | APPROVED |
| `POST …/approve` at level 1 of 2 | PENDING_APPROVAL (unchanged), level 1 → 2 | v2.2 | LEVEL_1_APPROVED |
| `POST …/reject` at any level | → REJECTED | AC4.1, AC4.2 | REJECTED |
| `POST …/assignment` | PENDING_APPROVAL (unchanged) | v2 | MANAGER_ASSIGNED (no previous Manager) / MANAGER_REASSIGNED |
| `POST …/order` | APPROVED (unchanged) | v2.6 | ORDER_ISSUED |
| `POST …/order/correction` | APPROVED (unchanged) | v2.7 | ORDER_CORRECTION_REQUESTED |
| `POST …/order/correction/withdraw` | APPROVED (unchanged) | v2.7 | ORDER_CORRECTION_WITHDRAWN |
| `POST …/order/correction/decline` | APPROVED (unchanged) | v2.7 | ORDER_CORRECTION_DECLINED |
| `POST …/order/correction/confirm` | APPROVED (unchanged) | v2.7 | ORDER_RECORDED_IN_ERROR |
| `POST …/order/cancellation` | APPROVED (unchanged) | v2.8 | ORDER_CANCELLATION_REQUESTED |
| `POST …/order/cancellation/withdraw` | APPROVED (unchanged) | v2.8 | ORDER_CANCELLATION_WITHDRAWN |
| `POST …/order/cancellation/decline` | APPROVED (unchanged) | v2.8 | ORDER_CANCELLATION_DECLINED |
| `POST …/order/cancellation/confirm` | APPROVED (unchanged) | v2.9 | ORDER_CANCELLED |
| `POST /api/budgets`, `PATCH /api/budgets/{id}` | — | v2.4 | none (one `budget_changes` entry) |
| login/logout | — | N7 | none |

Each audit entry is written in the same transaction as its state change (AC5.2).
Primary guard: the row lock plus the state and level checks inside the transaction (one transition per state and level).

Lock order (v2.5), everywhere: the request, then its quotations, then the budget. A transaction locks at most one request and one
budget, and whoever holds the budget locks no other request or budget, so these actions cannot wait for each other in a circle.
Two forwards against one budget take turns: the second reads the figures the first one left.

| Action | Locks, in order |
|---|---|
| Forward | request, quotations, budget |
| Rejection; final approval; confirming a cancellation | request, budget |
| First of two approvals; Manager assignment; recording an order; the four correction actions; asking for, withdrawing or declining a cancellation | request |
| Finance changes the amount | budget |

No action retries: a conflict, lock timeout or deadlock fails the call and stores nothing.
Database backstop: `step` is a stored generated column derived from `event`
(CREATED=0, SUBMITTED=1, FORWARDED=2, APPROVED=3, REJECTED=3; for orders see below) with `UNIQUE(purchase_request_id, step)`.
So no workflow step repeats for a request, and a request cannot hold both APPROVED and REJECTED.
The backstop does **not** enforce event order, `from_status`/`to_status` consistency, or agreement with
`purchase_requests.status`; those rely on the row lock and the actions.

Forwarding backstops (MySQL):

- The FORWARDED entry, and only it, carries the staff-only snapshot (`restricted_details`: selected quotation id,
  supplier name, amount, currency, recommendation reason, quotation revision, since v2.2 both Managers, the number of levels
  and the applied threshold, and since v2.5 the budget's id, department and year) — a CHECK requires it there. The same column holds the
  details of Manager assignment and order events (below); on every other event a CHECK forbids it.
- `purchase_requests(selected_quotation_id, id)` references `quotations(id, purchase_request_id)`, so the selection is
  always one of the request's own quotations, and a selected quotation cannot be deleted or moved.
- A CHECK ties the columns to the status: DRAFT/SUBMITTED have no selection and no reason; PENDING_APPROVAL/APPROVED/REJECTED
  have both, with a reason containing a non-whitespace character. It is written so that no forbidden row can evaluate to
  SQL UNKNOWN (which MySQL would accept). It does not enforce transitions, e.g. which status may follow which.

Decision backstops (MySQL):

- `UNIQUE(purchase_request_id, step)` (above): at most one APPROVED **or** REJECTED entry per request.
- A CHECK on the decision entry's shape: an APPROVED/REJECTED entry has `from_status` PENDING_APPROVAL, `to_status` equal to its
  event, `actor_role` MANAGER, and a REJECTED entry has a note containing a non-whitespace character. It also covers
  LEVEL_1_APPROVED (below). Other events are not constrained by it.
- Not enforced by the database: that `purchase_requests.status` agrees with the decision entry (a CHECK cannot read another table),
  or that a final status never changes again. Both rely on the row lock and the state check in the action.

Manager assignment backstops (MySQL, v2):

- `purchase_requests.assigned_manager_id` references `users` (restrict). A CHECK forbids it on DRAFT/SUBMITTED; it may be NULL
  on PENDING_APPROVAL/APPROVED/REJECTED because requests forwarded before v2 have none.
- Both assignment events get `step` NULL (the generated CASE has no ELSE). A unique index allows many NULLs, so they may
  repeat while the one-per-step guarantee above is unchanged; a CHECK allows a NULL step only for these two events,
  LEVEL_1_APPROVED and eight order events (below).
- `audit_entries.previous_manager_id` / `assigned_manager_id` (FK `users`) are set only on these events: MANAGER_ASSIGNED has no
  previous Manager, MANAGER_REASSIGNED has one that differs from the new one. A CHECK also requires PENDING_APPROVAL →
  PENDING_APPROVAL, `actor_role` PROCUREMENT, `note` NULL (the note is Employee-visible) and `restricted_details.reason`
  a non-blank JSON string. `restricted_details` is required on FORWARDED, the two assignment events and the order events, forbidden elsewhere.
- At most one MANAGER_ASSIGNED per request: a generated `first_assignment` column with `UNIQUE(purchase_request_id, first_assignment)`.
- Not enforced by the database: that an assigned user has the MANAGER role, or that the decider is the current level's
  Manager (other tables). Both are checked by the actions under the request row lock.

Approval-level backstops (MySQL; the schema shipped before the workflow, which uses it since v2.2):

- `purchase_requests` gains `approval_levels` (1|2), `current_approval_level`, `approval_threshold` (DECIMAL(12,2), in the
  request's own currency) and `second_manager_id` (FK `users`, restrict). A CHECK requires: all four NULL on DRAFT/SUBMITTED;
  on PENDING_APPROVAL/APPROVED/REJECTED, `approval_levels` and `current_approval_level` set; one level means current level 1 and
  no second Manager; two levels mean current level 1 or 2, a threshold, a level-1 and a level-2 Manager who differ; a threshold,
  when set, is positive; APPROVED only at the last level.
- `approval_threshold` NULL means no threshold policy applied: the request was forwarded under the one-level rule and stays one
  level (grandfathered). Every request forwarded before v2.2, including all requests at the schema change (backfilled to
  one level, level 1), is such a request. Since v2.2 `forward` always stores the applied threshold, also for one level.
- Audit event LEVEL_1_APPROVED: PENDING_APPROVAL → PENDING_APPROVAL by a MANAGER, `approval_level` 1, step
  NULL, no restricted details or Managers. `audit_entries.approval_level` (1|2) is allowed only on LEVEL_1_APPROVED, APPROVED,
  REJECTED and the assignment events (MANAGER_ASSIGNED only at level 1). Decisions and assignments are written with their
  level; entries written before the schema change keep NULL, which means level 1 (audit entries are never rewritten).
- At most one decision per level: a generated `decision_level` (the level of a LEVEL_1_APPROVED/APPROVED/REJECTED entry,
  NULL counting as 1) with `UNIQUE(purchase_request_id, decision_level)`. The single final decision is still
  `UNIQUE(purchase_request_id, step)`.
- Not enforced by the database: that `approval_levels` matches the selected amount and threshold, that a level-2 decision follows
  a LEVEL_1_APPROVED, that the decider is that level's Manager, and that the level-1 Manager stays unchanged after approving
  (other tables or rows, or a previous value). The actions check all of these under the request row lock.

Department backstops (MySQL, v2.3):

- `users.department_id` and `purchase_requests.department_id` reference `departments` (restrict), so a department in use cannot
  be deleted. Department names are unique.
- A CHECK on `users`: an EMPLOYEE has a department. Other roles may have none.
- A CHECK on `purchase_requests`: DRAFT has no department, SUBMITTED has one; PENDING_APPROVAL/APPROVED/REJECTED may have none,
  because requests forwarded before v2.3 have none. Since v2.5 the same CHECK covers the budget (below).
- Not enforced by the database: that the department was the owner's at submission, and that it never changes afterwards. Only
  the submit action writes it, under the request row lock.

Budget backstops (MySQL, v2.4):

- `budgets`: `UNIQUE(department_id, budget_year, currency)`; `department_id` references `departments` (restrict). A CHECK
  requires `amount` above zero, `reserved_amount` and `approved_amount` at least zero, and their sum at most `amount`.
- `budget_changes`: `budget_id` and `actor_id` reference `budgets` and `users` (restrict). CHECKs require a reason with a
  non-whitespace character, and a `previous_amount` that is NULL (creation) or differs from `new_amount`.
- `audit_entries.actor_role` does not accept FINANCE: Finance never acts on a request.
- Not enforced by the database: that the actor has the FINANCE role, that every amount change has its `budget_changes` entry, and
  that entries are never edited. The actions write both in one transaction, and the model refuses updates and deletes.

Backstops for budgets on requests (MySQL, v2.5):

- `purchase_requests(budget_id, department_id, currency)` references `budgets(id, department_id, currency)` (restrict): a request
  can only use a budget of its own department and currency, and a budget in use cannot be deleted or moved to another.
- The CHECK on `purchase_requests`: DRAFT and SUBMITTED have no budget; PENDING_APPROVAL/APPROVED/REJECTED may have one, only
  together with a department and a currency (MySQL skips the foreign key when one of its columns is NULL). They may have none,
  because requests forwarded before v2.5 have none.
- The CHECK on `budgets` (v2.4) refuses reserving or approving more than `amount`, and a release below zero.
- Not enforced by the database: that `reserved_amount` and `approved_amount` equal the sums of the selected quotations of the
  PENDING_APPROVAL and APPROVED requests that use the budget (v2.9: without those whose order is CANCELLED), that a newly
  forwarded request has a budget, and that the budget's year is that of the forwarding. One class (`BudgetReservation`) writes both
  totals, in the transaction that changes the status of the request or, for a cancellation, of its order.

Order backstops (MySQL, v2.6). The schema already lists eight order statuses and ten order events. No endpoint writes
CLOSED or ORDER_CLOSED yet:

- `purchase_orders`: a generated `current_for_request_id` (the request, or NULL when the status is RECORDED_IN_ERROR) with a UNIQUE key, so
  a request has at most one order that counts, in any of the other seven statuses.
- `purchase_orders(purchase_request_id, quotation_id)` references `purchase_requests(id, selected_quotation_id)`: only the selected quotation.
  `(quotation_id, supplier_id, currency, total_amount)` references the same columns of `quotations`: supplier, currency and amount
  cannot differ from it, and it cannot be changed afterwards. Every foreign key is restrict, so nothing an order points to can be deleted.
- `purchase_order_items`: `UNIQUE(purchase_order_id, requested_item_id)`. A CHECK requires `quantity` of at least 1 and a
  `received_quantity` that is NULL or at most `quantity`.
- `purchase_requests.approved_before_orders`: a CHECK allows it only on APPROVED.
- Order events: a CHECK requires APPROVED → APPROVED, the `actor_role` that belongs to the event (MANAGER on a decline or confirmation, otherwise
  PROCUREMENT), `note` NULL (the note is Employee-visible) and a numeric `restricted_details.order_id`; where the event has them also a
  non-blank `reason` and the numeric id of the request it answers (`correction_request_id` or `cancellation_request_id`). ORDER_CLOSED and ORDER_CANCELLED have step 4, the other eight step NULL.
  ORDER_CANCELLED also stores `released_amount` and `budget_id`, both null without a budget. The CHECK does not require them, and the API returns only the first.
- Not enforced by the database: that the request is APPROVED and not marked, that the supplier name and the lines match their source,
  the rules for `placed_on`, which order status may follow which, that a declining or confirming Manager gave the final approval, that
  the ids in an audit entry are the right ones, and that the order agrees with its audit entries. The actions see to these under the
  request row lock.
- The schema change cannot be rolled back once an order event exists.

## 8. Open ambiguities

1. N8/N9 vs N6: staff acting on a DRAFT get 404 (not "Request has not been submitted").
2. Resolved: `ALREADY_DECIDED` for decision endpoints on APPROVED/REJECTED, `NOT_PENDING_APPROVAL` on SUBMITTED; `REQUEST_FINAL` for other actions on final requests. The order actions are the exception: `REQUEST_NOT_APPROVED` when recording (§2.8), `NOT_ORDERED` for a correction or cancellation (§2.8.1, §2.8.2).
3. N26 resolved as 409 `REQUEST_NOT_DRAFT`.
4. Resolved: approval `comment` is optional; missing, empty or whitespace-only is stored as null.
5. Wrong password → 422 (keeps 401 meaning "no session").
6. Concurrent draft edits and concurrent quotation edits are last-write-wins.
7. Managers see supplier names via quotation snapshots, not the supplier list.
8. Employee history shows actor role, not name.
9. Proposed limits: title 200, description 500, justification/reasons 2000, max 50 items, page size 25.
10. Resolved: a selected quotation that is not the request's (or does not exist) is 422 `VALIDATION_FAILED` on `selected_quotation_id`; no separate code.
11. Resolved: `forward` is advertised only with at least one quotation. `update_quotation`/`delete_quotation` are still advertised on a SUBMITTED request with none (unchanged; open for review).
12. Resolved: forwarding does not change `quotation_revision`; the snapshot records the revision that was forwarded.
13. Decided: the decision note stays employee-visible (approval comment and rejection reason alike). Managers must not put staff-only detail (supplier, amount, recommendation) in it. There is no server-side text filter: a filter cannot reliably recognise such detail and would block legitimate reasons. The safeguard is the UI warning required by §5.1.
14. Decided for v2.2: one or two approval levels by amount, one responsible Manager per level, changed only by Procurement with
    an audited reason. No more than two levels, no delegation, no undo of a first approval, no reopening of a decided request.
15. Not in v2.2: a real (non-demo) approval policy and a UI to change it, Manager availability/active flag, notifications,
    hiding unassigned requests from other Managers, and making `assigned_manager_id` NOT NULL for PENDING_APPROVAL once no legacy request remains.
