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

## Conventions

- Base path `/api`, JSON only. Timestamps ISO-8601 UTC. Money is a decimal **string** (`"2950.00"`) in requests and responses; input may have up to 2 decimals (`"7"`, `"7.5"`), responses always have 2. JSON numbers are refused (422).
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
| | `POST /api/requests/{id}/forward` | T2 (atomic), chooses the Manager |
| | `GET /api/managers` | Managers to choose from |
| | `POST /api/requests/{id}/assignment` | Assign or reassign the Manager (PENDING_APPROVAL) |
| Manager | `POST /api/requests/{id}/approve` | T3 |
| | `POST /api/requests/{id}/reject` | T4 |

No endpoint edits/deletes audit entries, deletes drafts, cancels, or sends back.

## 2. Error precedence (logical contract)

When more than one failure condition applies to a call, the response reflects the **first** in this list:

1. 401 — no authenticated session
2. 403 — the caller's role may never use this endpoint (decided without loading the resource). One exception:
   403 `NOT_ASSIGNED_MANAGER` depends on the request, so it is decided under the row lock **after** the 409 state
   checks (§2.4.1): a Manager who is not assigned sees the same 409 as anyone else once the request has moved on.
3. 404 — resource does not exist or is not visible to the caller
4. 422 — malformed input (shape, types, lengths, whitespace-only required text)
5. 409 — current state or quotation revision conflicts (checked under the row lock)
6. 422 — data-dependent rules (submission completeness, quotation belongs to request, zero quotations, currency mismatch)

> This describes **which outcome a client observes**, not the order in which framework middleware,
> form requests or services physically execute. Implementations may evaluate checks in any order
> as long as the observable result follows this precedence. (Exception: CSRF, see §4 — Laravel
> verifies it in the session middleware stack, so a 419 can be returned before authentication is considered.)

Visibility: an Employee sees only their own requests (including drafts). Procurement and Managers see every non-DRAFT request.
Visibility is not permission: every Manager can read every non-draft request, but only its assigned Manager may decide it.

### 2.1 Auth & shared reads

| Endpoint | Role | Body | Success | Failures |
|---|---|---|---|---|
| `GET /sanctum/csrf-cookie` | any | — | 204 + cookie | — |
| `POST /api/login` | any | `{ email, password }` | 200 `{ data: { id, name, email, role } }`, session regenerated | 422 `VALIDATION_FAILED` (wrong credentials reported on `errors.email`), 429 throttled (5/min per email+IP), 419 CSRF, 403 `STATEFUL_ORIGIN_REQUIRED` |
| `POST /api/logout` | authenticated | — | 204, session invalidated | 401, 419 |
| `GET /api/me` | authenticated | — | 200 `{ data: { id, name, email, role } }` | 401 |
| `GET /api/currencies` | authenticated | — | 200 `{ data: ["EUR","USD","GBP"] }` | 401 |
| `GET /api/requests?status=&assigned_to=&page=` | all | — | 200 role-shaped summaries; staff rows include `assigned_manager` (`{id,name}` or null). `assigned_to=me` (Managers only): current Manager is the caller. `assigned_to=none` (staff): no Manager (with `status=PENDING_APPROVAL`: legacy requests to assign) | 401, 422 `VALIDATION_FAILED` on bad filter, or `assigned_to` from a role that may not use that value |
| `GET /api/requests/{id}` | all | — | 200 role-shaped detail | 401, 404 |

### 2.2 Employee

| Endpoint | State | Body | Success | Failures |
|---|---|---|---|---|
| `POST /api/requests` | → DRAFT | optional, same shape as PUT | 201 Employee detail | 403 `FORBIDDEN_ROLE` (AC0.2), 422 |
| `PUT /api/requests/{id}` | DRAFT | `{ title, justification, currency, items: [ { description, quantity } ] }` — all keys present, values may be null, `items` fully replaces and may be empty | 200 Employee detail | 403, 404 (not owner / N1), 422, 409 `REQUEST_NOT_DRAFT` |
| `POST /api/requests/{id}/submit` | DRAFT → SUBMITTED | — | 200 Employee detail | 403, 404, 409 `REQUEST_NOT_DRAFT` (N10, N26), 422 `SUBMISSION_INCOMPLETE` listing every problem (AC1.2) |

### 2.3 Procurement

| Endpoint | State | Body | Success | Failures |
|---|---|---|---|---|
| `GET /api/suppliers?search=&page=` | — | — | 200 suppliers ordered by name, paginated; `search` filters to names containing it (case-insensitive, `%`/`_` literal; blank = no filter) | 403, 422 `VALIDATION_FAILED` on bad `search`/`page` |
| `POST/PATCH /api/suppliers…` | — | `{ name, contact_details? }` | 200/201 supplier | 403, 404, 422 |
| `POST /api/requests/{id}/quotations` | SUBMITTED | `{ supplier_id, total_amount, currency }` | 201 staff detail, revision +1 | 403, 404, 422, 409 `QUOTATIONS_LOCKED` (PENDING_APPROVAL) / `REQUEST_FINAL` (APPROVED, REJECTED), 422 `CURRENCY_MISMATCH` |
| `PATCH …/quotations/{qid}` | SUBMITTED | subset of create; `supplier_name` snapshot is retaken only if `supplier_id` changes | 200 staff detail, revision +1 | as above + 404 if qid not in request |
| `DELETE …/quotations/{qid}` | SUBMITTED | — | 200 staff detail, revision +1 | 403, 404, 409 `QUOTATIONS_LOCKED` / `REQUEST_FINAL` |
| `POST /api/requests/{id}/forward` | SUBMITTED → PENDING_APPROVAL | `{ selected_quotation_id, recommendation_reason, expected_quotation_revision, assigned_manager_id }` — see §2.3.1 | 200 staff detail, revision unchanged | 403, 404, 422 `VALIDATION_FAILED` (shape), 409 `ALREADY_FORWARDED` (PENDING_APPROVAL) / `REQUEST_FINAL` (APPROVED, REJECTED) / `QUOTATIONS_CHANGED`, 422 `NO_QUOTATIONS` / `VALIDATION_FAILED` (quotation not in request; user not a Manager). Any failure stores nothing. |
| `GET /api/managers` | — | — | 200 `{ data: [ { id, name } ] }`, every MANAGER user, by name | 403 |
| `POST /api/requests/{id}/assignment` | PENDING_APPROVAL (unchanged) | `{ assigned_manager_id, expected_assigned_manager_id, reason }` — see §2.5 | 200 staff detail | 403, 404, 422 `VALIDATION_FAILED`, 409 `NOT_PENDING_APPROVAL` (SUBMITTED) / `REQUEST_FINAL` / `ASSIGNMENT_CHANGED`. Any failure stores nothing. |

#### 2.3.1 Forwarding rules

Input (422 `VALIDATION_FAILED`, before the resource state is considered):

- `selected_quotation_id`: required integer ≥ 1.
- `recommendation_reason`: required string, at most 2000 characters, trimmed; empty or whitespace-only is refused.
- `expected_quotation_revision`: required integer ≥ 0 — the `quotation_revision` the caller last saw.
- `assigned_manager_id`: required integer ≥ 1 — the responsible Manager.

Under the request row lock, in this order (first failure wins):

1. Status not SUBMITTED → 409 `ALREADY_FORWARDED` (PENDING_APPROVAL) or `REQUEST_FINAL` (APPROVED, REJECTED). The state conflict wins over a stale revision.
2. `expected_quotation_revision` ≠ current `quotation_revision` → 409 `QUOTATIONS_CHANGED`.
3. The request has no quotations → 422 `NO_QUOTATIONS` (`errors.selected_quotation_id`).
4. `selected_quotation_id` is not one of this request's quotations (another request's, or unknown) → 422 `VALIDATION_FAILED`, `errors.selected_quotation_id: ["The selected quotation does not belong to this request."]`.
5. `assigned_manager_id` is not a user with the MANAGER role (unknown, Employee, Procurement) → 422 `VALIDATION_FAILED`, `errors.assigned_manager_id: ["The selected user is not a Manager."]`.

On success, in the same transaction: the selection, the reason and the Manager are stored, status becomes PENDING_APPROVAL, and exactly one FORWARDED audit entry is written with its snapshot. `quotation_revision` is not changed. Afterwards quotation create/edit/delete are 409 `QUOTATIONS_LOCKED`.

### 2.4 Manager

| Endpoint | State | Body | Success | Failures |
|---|---|---|---|---|
| `POST /api/requests/{id}/approve` | PENDING_APPROVAL → APPROVED | `{ comment?: string\|null }` — see §2.4.1 | 200 staff detail | 403, 404, 422 `VALIDATION_FAILED`, 409 `NOT_PENDING_APPROVAL` (SUBMITTED) / `ALREADY_DECIDED` (APPROVED, REJECTED) |
| `POST /api/requests/{id}/reject` | PENDING_APPROVAL → REJECTED | `{ reason }` required, non-blank — see §2.4.1 | 200 staff detail | as approve + 422 `VALIDATION_FAILED` on a missing/blank reason |

#### 2.4.1 Decision rules

One decision level: a single Manager approves or rejects. Only MANAGER may call these endpoints (403 `FORBIDDEN_ROLE`
otherwise, before the request or the input is considered). A DRAFT, unknown or malformed id is 404.

Input (422 `VALIDATION_FAILED`, before the resource state is considered):

- Approve `comment`: optional, `null` or a string of at most 2000 characters, trimmed. Missing, empty or whitespace-only is stored as `null` (§8.4).
- Reject `reason`: required string, at most 2000 characters, trimmed; empty or whitespace-only is refused.

Under the request row lock:

1. Status APPROVED or REJECTED → 409 `ALREADY_DECIDED` (`details.current_status` is the outcome). This covers a repeated
   decision, the opposite decision, and a competing Manager who lost the race.
2. Status SUBMITTED → 409 `NOT_PENDING_APPROVAL`.
3. The caller is not the request's current `assigned_manager` → 403 `NOT_ASSIGNED_MANAGER` (no `details`). This includes a
   legacy request with no Manager (§2.5) and a Manager who was replaced while their screen was open. The client should
   reload; retrying will not help.

On success, in the same transaction: status becomes APPROVED or REJECTED, and exactly one APPROVED or REJECTED audit entry
is written (`from_status` PENDING_APPROVAL, actor the Manager, `note` the comment or reason). Nothing else changes: the
selection, the recommendation reason, the quotations and `quotation_revision` stay as forwarded. `decision` in both
role shapes is read from that entry. Any failure stores nothing.

### 2.5 Manager assignment

The request's `assigned_manager` is its **current** responsible Manager: set by `forward`, changed only by
`POST …/assignment`. The FORWARDED entry's `forwarding_snapshot.assigned_manager` keeps who was chosen at forwarding and
never changes; after a reassignment the two differ. Requests forwarded before v2 have no Manager (`null`). Nobody is
assigned to them automatically, and they cannot be decided until Procurement assigns one here.

Only PROCUREMENT may call `assignment` (a Manager cannot hand a request on). Input (422 `VALIDATION_FAILED`):

- `assigned_manager_id`: required integer ≥ 1.
- `expected_assigned_manager_id`: must be present; `null` or integer ≥ 1 — the current Manager the caller last saw
  (`null` for a request without one).
- `reason`: required string, at most 2000 characters, trimmed; whitespace-only is refused. Staff-only.

Under the request row lock, in this order:

1. Status not PENDING_APPROVAL → 409 `NOT_PENDING_APPROVAL` (SUBMITTED: the Manager is chosen when forwarding) or `REQUEST_FINAL`.
2. `expected_assigned_manager_id` ≠ the current Manager → 409 `ASSIGNMENT_CHANGED`.
3. `assigned_manager_id` is not a MANAGER user, or is the current Manager → 422 `VALIDATION_FAILED` on `errors.assigned_manager_id`.

On success, in the same transaction: the Manager is stored and one audit entry is written — MANAGER_ASSIGNED when there was
no Manager, MANAGER_REASSIGNED otherwise (the server chooses). Status does not change. `assign_manager` is in
`allowed_actions` for Procurement on every PENDING_APPROVAL request. A decision and an assignment take the same row lock,
so whichever commits first wins: a later decision by the replaced Manager is 403 `NOT_ASSIGNED_MANAGER`; a later
assignment on a decided request is 409 `REQUEST_FINAL`.

Staff history entries gain `assignment`: `null`, or for these two events
`{ "previous_manager": {id,name}|null, "assigned_manager": {id,name}, "reason": "…" }`.

### 2.6 Staff overview

| Endpoint | Role | Body | Success | Failures |
|---|---|---|---|---|
| `GET /api/overview` | PROCUREMENT, MANAGER | — (no parameters) | 200, same shape for both roles (§3.5) | 401, 403 `FORBIDDEN_ROLE` (Employee) |

Read-only. Every figure covers all non-draft requests, for both roles; only `needs_action` is personal. Drafts never
appear, not even as a count.

- `status_counts`: always the four non-draft statuses, zero included. Each equals `meta.total` of `GET /api/requests?status=…`.
- `unassigned_pending`: PENDING_APPROVAL requests without a Manager (legacy, §2.5).
- `monthly`: exactly 12 entries, oldest first, ending with the current month (UTC); months without events are zeros. Counts
  the SUBMITTED, APPROVED and REJECTED audit entries by `occurred_at`, so a request can count in one month as submitted and
  in a later one as decided.
- `approved_value`: the sum of the selected quotations of APPROVED requests, all time, one entry per currency, ordered by
  currency; `[]` when nothing is approved. Amounts are never converted or added across currencies.
- `needs_action`: for Procurement every SUBMITTED request; for a Manager the PENDING_APPROVAL requests whose current
  `assigned_manager` is the caller. `total` counts all of them; `items` holds at most 6, longest waiting first
  (`waiting_since`, then `id`).
  - `waiting_since`: when the request was submitted (Procurement) or forwarded (Manager). A reassignment does not reset it.
  - `selected_amount`: the selected quotation's amount, `null` while none is selected (always on SUBMITTED).

When the two-level approval workflow ships (§7), a Manager's `needs_action` must follow the Manager of the request's
current level, not always `assigned_manager`.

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

Absent by design (not null): `quotations`, `quotation_revision`, `forwarding`, any supplier/amount/reason, `owner`, actor names.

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
    "items": [
      { "id": 500, "description": "Laptop", "quantity": 2 },
      { "id": 501, "description": "Docking station", "quantity": 2 }
    ],
    "quotation_revision": 2,
    "quotations": [
      { "id": 700, "supplier_id": 10, "supplier_name": "Supplier A", "total_amount": "3100.00", "currency": "EUR", "updated_at": "2026-09-30T10:01:00Z" },
      { "id": 701, "supplier_id": 11, "supplier_name": "Supplier B", "total_amount": "2950.00", "currency": "EUR", "updated_at": "2026-09-30T10:07:30Z" }
    ],
    "forwarding": null,
    "decision": null,
    "history": [
      { "event": "CREATED",   "from_status": null,    "to_status": "DRAFT",     "actor": { "id": 1, "name": "Employee E", "role": "EMPLOYEE" }, "occurred_at": "2026-09-28T08:00:00Z", "note": null, "forwarding_snapshot": null },
      { "event": "SUBMITTED", "from_status": "DRAFT", "to_status": "SUBMITTED", "actor": { "id": 1, "name": "Employee E", "role": "EMPLOYEE" }, "occurred_at": "2026-09-28T08:20:11Z", "note": null, "forwarding_snapshot": null }
    ],
    "allowed_actions": ["add_quotation", "update_quotation", "delete_quotation", "forward"],
    "created_at": "2026-09-28T08:00:00Z",
    "updated_at": "2026-09-30T10:07:30Z"
  }
}
```

`forward` appears only while the request has at least one quotation; with none, `allowed_actions` is
`["add_quotation", "update_quotation", "delete_quotation"]`. Managers get `[]` on a SUBMITTED request.

### 3.3 Forwarding

Request body:

```json
{ "selected_quotation_id": 701, "recommendation_reason": "Lowest price, 5-day delivery", "expected_quotation_revision": 2, "assigned_manager_id": 3 }
```

200 — **partial response** (only changed fields shown; the real body is the full staff detail from §3.2):

```json
{
  "data": {
    "id": 100,
    "status": "PENDING_APPROVAL",
    "quotation_revision": 2,
    "assigned_manager": { "id": 3, "name": "Manager M" },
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
    "assigned_manager": { "id": 3, "name": "Manager M" }
  },
  "assignment": null
}
```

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

422 selected quotation not in the request:

```json
{ "code": "VALIDATION_FAILED", "message": "The given data was invalid.", "errors": { "selected_quotation_id": ["The selected quotation does not belong to this request."] } }
```

### 3.4 Manager views pending request and decides

`GET /api/requests/100` → 200 — **partial response** (same staff shape as §3.2; differing fields shown):

```json
{
  "data": {
    "id": 100,
    "status": "PENDING_APPROVAL",
    "assigned_manager": { "id": 3, "name": "Manager M" },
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

`allowed_actions` is `["approve", "reject"]` only for Manager M (the assigned one); any other Manager gets the same body
with `"allowed_actions": []`, and a decision from them is:

```json
{ "code": "NOT_ASSIGNED_MANAGER", "message": "Only the Manager assigned to this request can decide it." }
```

`approve`/`reject` appear only for a Manager on a PENDING_APPROVAL request. Procurement gets `[]` there, and
every role gets `[]` on APPROVED/REJECTED.

`POST /api/requests/100/approve` `{ "comment": "OK for Q4" }` → 200 — **partial response**:

```json
{
  "data": {
    "id": 100,
    "status": "APPROVED",
    "decision": {
      "outcome": "APPROVED", "note": "OK for Q4",
      "decided_by": { "id": 3, "name": "Manager M", "role": "MANAGER" },
      "decided_at": "2026-10-02T09:14:03Z"
    },
    "allowed_actions": []
  }
}
```

`POST /api/requests/100/reject` `{ "reason": "Over budget this quarter" }` → 200 — **partial response**:

```json
{
  "data": {
    "id": 100,
    "status": "REJECTED",
    "decision": {
      "outcome": "REJECTED", "note": "Over budget this quarter",
      "decided_by": { "id": 3, "name": "Manager M", "role": "MANAGER" },
      "decided_at": "2026-10-02T09:14:03Z"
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
  "occurred_at": "2026-10-02T09:14:03Z", "note": "Over budget this quarter", "forwarding_snapshot": null
}
```

The comment/reason is **employee-visible** (`decision.note` and the history `note`). The Employee's `decision` is
`{ outcome, note, decided_at }`, without `decided_by`.

409 lost race, repeated or opposite decision:

```json
{ "code": "ALREADY_DECIDED", "message": "This request has already been decided by another user. Reload to see the outcome.", "details": { "current_status": "APPROVED" } }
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
          "waiting_since": "2026-12-02T13:05:40Z"
        }
      ]
    }
  }
}
```

## 4. Error contract

Error envelope (never wrapped in `data`):

```json
{ "code": "STABLE_CODE", "message": "Safe human-readable text", "errors": { "field": ["…"] }, "details": { "current_status": "…" } }
```

`errors` only on 422; `details` only on 409. Clients branch on `code`.

| Status | Meaning | Codes |
|---|---|---|
| 401 | No valid session | `UNAUTHENTICATED` |
| 403 | Role may never perform this action; login from a non-stateful origin; or a Manager deciding a request not assigned to them | `FORBIDDEN_ROLE`, `STATEFUL_ORIGIN_REQUIRED`, `NOT_ASSIGNED_MANAGER` |
| 404 | Does not exist **or** not visible (indistinguishable) | `NOT_FOUND` |
| 409 | Valid input, but current state/revision forbids it; reload | `REQUEST_NOT_DRAFT`, `QUOTATIONS_LOCKED`, `ALREADY_FORWARDED`, `QUOTATIONS_CHANGED`, `NOT_PENDING_APPROVAL`, `ALREADY_DECIDED`, `REQUEST_FINAL`, `ASSIGNMENT_CHANGED` |
| 419 | CSRF token missing/expired (Laravel default) | `CSRF_TOKEN_MISMATCH` |
| 422 | Fixable input problem | `VALIDATION_FAILED`, `SUBMISSION_INCOMPLETE`, `CURRENCY_MISMATCH`, `NO_QUOTATIONS` |
| 429 | Login throttled | `TOO_MANY_ATTEMPTS` |

419 is Laravel's standard status for `TokenMismatchException`; we keep it rather than inventing a remap.
Client handling: re-fetch `/sanctum/csrf-cookie` and retry once; if it repeats, treat the session as expired.

Refused attempts are never business-audited (AC5.3).

## 5. Authorization & role-specific shapes

1. `auth:sanctum` → 401.
2. Role middleware per route group → 403.
3. Scoped lookup (never bare `find`): Employee `owner_id = me`; staff `status <> DRAFT` → 404.
4. Form request validation → 422.
5. Domain action in one transaction: lock row → state check (409) → data rules (422) → write → audit → commit.

State is checked only under the row lock, never in a policy, to avoid time-of-check/time-of-use races.
Employee resources are explicit allow-lists; employee queries never load quotation data, and select only
employee-safe columns of `purchase_requests` and `audit_entries` (never `selected_quotation_id`,
`recommendation_reason`, `assigned_manager_id` or the audit snapshot, reason and Manager columns). Both Manager
assignment events reach the Employee as one generic `MANAGER_ASSIGNMENT_CHANGED` history entry (`actor_role`, time,
`note: null`), never with Manager names, ids or the reason. Next.js never filters fields.
Authenticated responses are `Cache-Control: no-store, private`.

### 5.1 UI requirements: the decision note is employee-visible

The approval `comment` and the rejection `reason` are stored as the decision's audit `note` and returned **verbatim** to
the request's Employee, as `decision.note` and as `history[].note` on the APPROVED/REJECTED entry. This is intended:
the Employee must be able to read why the request was approved or rejected. The API does not filter, redact or
classify the text, and will not (§8.13). The future frontend must therefore:

1. On the approve and reject forms, state next to the field, before submission, that the requester will see this text.
   Wording to the effect of "Visible to the requester. Do not include supplier names, amounts or the recommendation."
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

**Business audit events: the five workflow steps CREATED, SUBMITTED, FORWARDED, APPROVED, REJECTED, and (v2) the
Manager assignment changes MANAGER_ASSIGNED and MANAGER_REASSIGNED.**
Draft edits, supplier changes, quotation create/edit/delete, login/logout and refused attempts create none.

| Endpoint | Transition | AC | Audit |
|---|---|---|---|
| `POST /api/requests` | → DRAFT | AC0.1, AC0.2 | CREATED |
| `PUT /api/requests/{id}` | draft edit | AC0.3, AC0.4, AC1.3 | none |
| `POST /api/requests/{id}/submit` | DRAFT → SUBMITTED | AC1.1, AC1.2 | SUBMITTED |
| supplier create/edit | — | matrix | none |
| quotation create/edit/delete | — | AC2.0a–c, AC2.3 | none (revision +1) |
| `POST …/forward` | SUBMITTED → PENDING_APPROVAL | AC2.1–2.3 | FORWARDED |
| `POST …/approve` | → APPROVED | AC3.1, AC3.2 | APPROVED |
| `POST …/reject` | → REJECTED | AC4.1, AC4.2 | REJECTED |
| `POST …/assignment` | PENDING_APPROVAL (unchanged) | v2 | MANAGER_ASSIGNED (no previous Manager) / MANAGER_REASSIGNED |
| login/logout | — | N7 | none |

Each audit entry is written in the same transaction as its state change (AC5.2).
Primary guard: the row lock plus state check inside the transaction (one transition per state).
Database backstop: `step` is a stored generated column derived from `event`
(CREATED=0, SUBMITTED=1, FORWARDED=2, APPROVED=3, REJECTED=3) with `UNIQUE(purchase_request_id, step)`.
So no event repeats for a request, and a request cannot hold both APPROVED and REJECTED.
The backstop does **not** enforce event order, `from_status`/`to_status` consistency, or agreement with
`purchase_requests.status`; those rely on the row lock and the actions.

Forwarding backstops (MySQL):

- The FORWARDED entry, and only it, carries the staff-only snapshot (`restricted_details`: selected quotation id,
  supplier name, amount, currency, recommendation reason, quotation revision) — a CHECK requires it there and forbids it elsewhere.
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
  repeat while the one-per-step guarantee above is unchanged; a CHECK allows a NULL step only for these two events and
  LEVEL_1_APPROVED (below).
- `audit_entries.previous_manager_id` / `assigned_manager_id` (FK `users`) are set only on these events: MANAGER_ASSIGNED has no
  previous Manager, MANAGER_REASSIGNED has one that differs from the new one. A CHECK also requires PENDING_APPROVAL →
  PENDING_APPROVAL, `actor_role` PROCUREMENT, `note` NULL (the note is Employee-visible) and `restricted_details.reason`
  a non-blank JSON string. `restricted_details` is required on FORWARDED and the two assignment events, forbidden elsewhere.
- At most one MANAGER_ASSIGNED per request: a generated `first_assignment` column with `UNIQUE(purchase_request_id, first_assignment)`.
- Not enforced by the database: that an assigned user has the MANAGER role, or that the decider is the assigned Manager
  (other tables). Both are checked by the actions under the request row lock.

Approval-level backstops (MySQL, schema only; the API does not use or return them yet):

- `purchase_requests` gains `approval_levels` (1|2), `current_approval_level`, `approval_threshold` (DECIMAL(12,2), in the
  request's own currency) and `second_manager_id` (FK `users`, restrict). A CHECK requires: all four NULL on DRAFT/SUBMITTED;
  on PENDING_APPROVAL/APPROVED/REJECTED, `approval_levels` and `current_approval_level` set; one level means current level 1 and
  no second Manager; two levels mean current level 1 or 2, a threshold, a level-1 and a level-2 Manager who differ; a threshold,
  when set, is positive; APPROVED only at the last level.
- `approval_threshold` NULL means no threshold policy applied: the request was forwarded under the one-level rule and stays one
  level (grandfathered). Every request forwarded before the threshold policy exists, including all requests at this schema
  change (backfilled to one level, level 1), is such a request.
- Audit event LEVEL_1_APPROVED (not yet written): PENDING_APPROVAL → PENDING_APPROVAL by a MANAGER, `approval_level` 1, step
  NULL, no restricted details or Managers. `audit_entries.approval_level` (1|2) is allowed only on LEVEL_1_APPROVED, APPROVED,
  REJECTED and the assignment events (MANAGER_ASSIGNED only at level 1). Decisions and assignments are written with level 1;
  entries written before this change keep NULL, which means level 1 (audit entries are never rewritten).
- At most one decision per level: a generated `decision_level` (the level of a LEVEL_1_APPROVED/APPROVED/REJECTED entry,
  NULL counting as 1) with `UNIQUE(purchase_request_id, decision_level)`. The single final decision is still
  `UNIQUE(purchase_request_id, step)`.
- Not enforced by the database: that `approval_levels` matches the selected amount and threshold, that a level-2 decision follows
  a LEVEL_1_APPROVED, and that the decider is that level's Manager (other tables or rows).

## 8. Open ambiguities

1. N8/N9 vs N6: staff acting on a DRAFT get 404 (not "Request has not been submitted").
2. Resolved: `ALREADY_DECIDED` for decision endpoints on APPROVED/REJECTED, `NOT_PENDING_APPROVAL` on SUBMITTED; `REQUEST_FINAL` for other actions on final requests.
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
14. One decision level only: no delegation, no second approver, no reopening a decided request. (v2: one responsible
    Manager per request; only Procurement may change it, with an audited reason.)
15. Not in v2: Manager availability/active flag, approval limits, notifications, hiding unassigned requests from other
    Managers, and making `assigned_manager_id` NOT NULL for PENDING_APPROVAL once no legacy request remains.
