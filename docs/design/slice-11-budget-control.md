# Slice 11 design: budget control for purchase requests

Status: **decisions confirmed on 2026-12-28; all six slices implemented (contract v2.3 to v2.5)**. Builds on contract v2.2. `docs/api-contract.md` is the
source of truth for whatever has shipped.

## 1. Confirmed decisions

| # | Question | Decision | Alternative not chosen |
|---|---|---|---|
| B1 | A quotation does not fit the available budget. Block or warn? | **Block** forwarding | Forward with an "over budget" flag and let the Managers decide |
| B2 | Who maintains budgets? | **New FINANCE role** | Procurement, with an audited reason (no new role, but the team that needs the money also sets the limit) |
| B3 | Where does a request's department come from? | **The Employee's own department, copied at submission** | The Employee chooses it on the draft (allows charging another department) |
| B4 | Which period? | **Calendar year (UTC) of the forwarding date**, fixed from then on | Calendar quarters (tighter control, four times the upkeep) |
| B5 | No budget exists for the department, year and currency? | **Block** forwarding | Treat as uncontrolled (a missing row silently switches control off) |
| B6 | Requests already PENDING_APPROVAL at release? | **Leave them outside budget control** | Reserve for them once budgets exist |
| B7 | Who supplies the departments and which Employee belongs where? | **Sample departments from a seeder: Operations, Marketing, IT.** The development Employee belongs to Operations | A department and user administration screen (much larger) |

B1 has a consequence to accept. Only a Manager can reject, and only after forwarding. A request that never fits therefore
stays SUBMITTED until a cheaper quotation arrives, Finance raises the budget, or another request is rejected. Nobody can
close it, because the system has no cancel or send-back. Accepted for this version.

## 2. The business problem

Operations has a 2027 budget of EUR 50,000.00.

| | EUR |
|---|---:|
| Allocated | 50,000.00 |
| Already approved | 30,000.00 |
| Waiting for a Manager | 7,500.00 |
| **Still available** | **12,500.00** |

On the same morning, Procurement forwards request A (laptops, 8,400.00) and request B (forklift service, 9,800.00). Each is
below the 10,000.00 threshold, so each needs one Manager, and they can be different people. Each request fits the 12,500.00.
Together they need 18,200.00.

Today both are approved and Operations is 5,700.00 over. Nobody made a mistake: no screen shows a budget, and the existing
row lock protects one request at a time, so it cannot see a conflict between two.

## 3. First version

### Scope

One budget is one **department + calendar year + currency**, for example *Operations / 2027 / EUR*. The three currencies are
separate budgets. They are never added, converted or used to cover each other.

### What the figures mean

| Figure | Meaning |
|---|---|
| Allocated | The limit Finance set |
| Reserved | Selected quotations of requests in PENDING_APPROVAL |
| Approved | Selected quotations of APPROVED requests: **permission to buy, not money spent** |
| Available | `allocated - reserved - approved`: what new requests can still reserve |

Available is not a bank balance or "money left". The system has no purchase orders, invoices or payments, so no screen,
field or document may say "spent". Quotations on SUBMITTED requests are not counted.

### What happens at each step

| Step | Budget effect |
|---|---|
| Draft, submit, record quotations | None. Submitting copies the Employee's department to the request |
| **Forward** (the quotation is selected) | **Reserves its full amount**, or refuses and stores nothing |
| First of two approvals; Manager reassigned | None, the reservation stays |
| **Rejection at either level** | Releases the full amount |
| **Final approval** | Moves the amount from reserved to approved. Available does not change |

Forwarding is the right moment because it is the first point with one definite amount, and the quotations are locked from
then on. Before it there may be several offers; after it a Manager could approve money already promised elsewhere. It also
means an approval can never fail for budget reasons.

A request forwarded on 30 December and approved on 4 January stays in the old year's budget. Approved amounts are not
released in this version.

### Who does what

| Role | Budgets |
|---|---|
| Finance | Creates a budget (current or next year) and changes its amount, always with a reason. Cannot see requests |
| Procurement, Manager | See the budget that applies, inside the request |
| Employee | Sees nothing about budgets: the figures would reveal amounts |

Finance cannot lower a budget below reserved + approved. So available is never negative.

## 4. Two requests competing for the balance

**Lock order, everywhere: the request, then its quotations, then the budget.** A transaction locks at most one request and
one budget.

| | Forward A (8,400.00) | Forward B (9,800.00) |
|---|---|---|
| 1 | Locks request A | Locks request B (another row, so no waiting) |
| 2 | Checks state, revision, quotation, Managers | The same |
| 3 | Locks the budget, reads 12,500.00 available | **Waits for the budget** |
| 4 | Reserves 8,400.00, writes A and its audit entry, commits | |
| 5 | | Gets the lock, reads **4,100.00** available |
| 6 | | 422 `BUDGET_EXCEEDED`; B stays SUBMITTED, nothing stored |

If B gets the lock first, B succeeds and A is refused. Either way the budget holds.

| Action | Locks, in order |
|---|---|
| Forward | request, quotations, budget |
| Reject; final approval | request, budget |
| First approval; reassignment | request |
| Finance changes the amount | budget |

- **No deadlock between these actions:** whoever holds the budget lock never waits for another request or budget, so nobody
  waits in a circle. (Writing the Managers and audit actor still takes shared foreign-key locks on `users`, but no action
  locks a user and then a budget.) The budget is locked last, which also keeps the shared lock short.
- **A rejection racing a forward:** if the 7,500.00 is released first, B sees it. If B comes first it is refused, and
  Procurement can forward again. The server never retries, as today.
- **No "expected budget" from the client:** a forward only needs enough money at that moment, not the exact figure on screen.

### Why the totals are stored on the budget row

The obvious design stores no totals and adds up the requests under the budget lock. I tried the options with two sessions on a
throwaway MySQL 9.6 (the project's CI uses 8.4, so the real tests must repeat this):

| Option | Result |
|---|---|
| Lock the budget, then a normal `SUM` | **Wrong.** B still read 12,500.00 after A committed. `ForwardRequest` reads the Manager before it would reach the budget; under REPEATABLE READ that fixes the snapshot, so the later sum is old |
| Lock the budget, then a locking `SUM` | Correct sum, but two forwards on **different** empty budgets deadlocked on the shared index gap |
| **Totals on the budget row, read by the lock itself** | Correct (4,100.00), and different budgets did not block each other |

The cost is a second copy of a fact that can drift. Three safeguards: only one class changes the totals, a CHECK refuses
going over the limit, and a test compares the totals with the sum over the requests after every kind of transition.

## 5. Schema

**`departments`**: `id`, `name` (unique). Supplied by a seeder (B7); no screen to edit them.

**`users`**: role gains `FINANCE`; `department_id` (FK). CHECK: an EMPLOYEE has a department.

**`budgets`**

| Column | Notes |
|---|---|
| `department_id`, `budget_year`, `currency` | `UNIQUE` together |
| `amount`, `reserved_amount`, `approved_amount` | `DECIMAL(12,2)`, like quotations |

CHECK: `amount` is above 0, the other two are at least 0, and `reserved_amount + approved_amount <= amount`.
`UNIQUE(id, department_id, currency)` is the target of the foreign key below, and comes with it in slice 4.

**`budget_changes`** (append-only, like `audit_entries`): `budget_id`, `actor_id`, `previous_amount` (NULL on creation),
`new_amount`, `reason` (non-blank), `occurred_at`. Written in the same transaction as the amount.

**`purchase_requests`**: `department_id` and `budget_id`, both nullable. Both join the model's `$hidden` list and stay out of
`EMPLOYEE_COLUMNS`.

- `department_id` has its own foreign key to `departments`: MySQL skips the combined key below while `budget_id` is NULL.
- Foreign key `(budget_id, department_id, currency)` to `budgets`: MySQL itself refuses a budget of another department or
  **another currency**.
- CHECK: DRAFT has neither; SUBMITTED has a department and no budget; later statuses may have a budget only together with a
  department and a currency. Slice 1 adds the department half; slice 4 replaces it with the full rule.

The reserved amount is not copied to the request: it is the selected quotation, which cannot change after forwarding.

In the lab MySQL refused each of these: over-reserving, cutting below use, a negative total, a budget of the wrong currency or
department, and an Employee without a department.

### Audit

- **Requests:** no new events. The FORWARDED, REJECTED and APPROVED entries already mark reserve, release and approve one to
  one. The staff-only FORWARDED snapshot gains a reference to the budget (id, department, year).
- **Budgets:** `audit_entries` belongs to requests (`purchase_request_id` is required), so budget changes get their own table.
- Refused forwards are not audited, as today.

## 6. API (contract v2.4; the request parts v2.5)

| Endpoint | Role | Notes |
|---|---|---|
| `GET /api/departments` | Finance | For the form |
| `GET /api/budgets?year=` | Finance | Paginated, all figures as decimal strings |
| `GET /api/budgets/{id}` | Finance | With its changes |
| `POST /api/budgets` | Finance | `{ department_id, year, currency, amount, reason }`; duplicate is 409 `BUDGET_EXISTS` |
| `PATCH /api/budgets/{id}` | Finance | `{ amount, expected_amount, reason }`; stale is 409 `BUDGET_CHANGED`; below use is 422 on `amount` |

**Input rules:** `amount` and `expected_amount` are decimal strings under the same rule as quotations (greater than zero, at
most two decimals, never a JSON number). They are normalised to two decimals and compared as whole cents under the budget
lock, so `"50000"` equals `"50000.00"`. Currency must be a supported one, the year the current or next UTC year, and the reason
at most 2000 characters.

**`POST /requests/{id}/forward`**: same body. Two checks are added after the existing ones, both on
`errors.selected_quotation_id`:

- 422 `NO_BUDGET`: "Operations has no EUR budget for 2027."
- 422 `BUDGET_EXCEEDED`: "EUR 9800.00 is more than the EUR 4100.00 available to Operations in 2027."

422 rather than 409 because it comes after the other data checks (contract section 2), and because the current form treats a
409 as "this request has changed" and clears the selected quotation. Here the request has not changed.

**Staff request detail** gains:

- `department`
- `budget`: `{ id, department, year, currency, amount, reserved_amount, approved_amount, available_amount }`. While SUBMITTED,
  the budget forwarding would use now; afterwards, the one it did use. `null` means none exists, or an older request.
- `fits_budget_if_selected` on each quotation, so the browser compares no money (as with `approval_levels_if_selected`).
- `forwarding_snapshot.budget`

**Employee responses do not change.** Approve, reject and assignment keep their bodies and error codes.

**Security point:** `Role::isStaff()` is "anything but EMPLOYEE", so a new role would see every request at once. It must
become an explicit Procurement/Manager list in the same commit that adds FINANCE. The two request read routes, open to every
role today, also get a role list, so Finance receives 403 `FORBIDDEN_ROLE` everywhere on requests.

## 7. Screens

| Screen | Change |
|---|---|
| Finance: Budgets (new) | List by year with allocated, reserved, approved, available; create; change amount with a reason; change history |
| Procurement: request | Budget panel by the forwarding form; quotations that do not fit are marked. On `BUDGET_EXCEEDED` the figures reload and typed text stays |
| Manager: request | Read-only panel: "EUR 8,400.00 is reserved for this request and already taken off the available amount. Approving keeps it as an approved commitment. Rejecting releases it." At level 1 of 2: "Approving keeps the reservation and passes the request on." |
| Employee | None |

Managers now see budget figures while writing a note the Employee reads word for word. The warning beside that field must
therefore also name budget figures.

The Overview does not change. Its "approved value" covers all time and every department, so it will not match a budget.

## 8. Existing requests

| Status at release | Treatment |
|---|---|
| DRAFT | Nothing. Gets a department when submitted |
| SUBMITTED | Gets its owner's department; budget control applies when forwarded |
| PENDING_APPROVAL | Both columns NULL. Decided as before, nothing reserved |
| APPROVED, REJECTED | Both columns NULL. No history is rewritten |

This follows the earlier rule that requests forwarded before the threshold stay one level. The migration creates one
department, "General", when there are existing Employees to put in it; re-running the user seeder moves the development one. Requests already SUBMITTED stay on General,
so General needs a budget in each of their currencies before they can be forwarded.

- **Opening amounts:** earlier approvals are not counted, so Finance enters what may *still* be approved, not the full year.
  Older pending requests can also be approved on top of that.
- **Order of release:** budgets must exist before forwarding starts to require them, or every forward is refused. The same
  happens each 1 January: next year's budgets must be created in December.
- **Rollback:** refused once any budget or FINANCE user exists, so no budget history is dropped.

## 9. Slices

Each one can be merged and tested alone, in this order.

| # | Slice | Proves it works |
|---|---|---|
| 1 | Departments: tables, backfill, copy at submission, staff `department` | Moving an Employee later does not move the request; Employee JSON is identical |
| 2 | FINANCE role and budgets API, with a minimal Finance landing page (the frontend would otherwise show a new role the Employee screens) | Role matrix; Finance gets 403 on requests; `"50000"` against `"50000.00"`; duplicate, stale and too-low amounts refused; every change recorded |
| 3 | Finance screens | Vitest: list, create, change, stale amount |
| 4 | Reserve, release and approve in one change | Boundary at exactly the available amount; one and two levels; totals equal the sum over requests; two-session tests for section 4 and for a rejection or a budget cut racing a forward |
| 5 | Budget panel for Procurement and Managers | Vitest: does not fit, no budget, older request, refusal keeps typed text |
| 6 | Playwright journey and READMEs | A and B compete, B is refused, A is rejected, B goes through |

Slice 4 cannot be split: reserving without releasing would leak budget. It is also the one that disturbs existing work:

- Every test that forwards needs a budget: seven feature test files, the shared builders and the browser journeys.
- The browser test database survives between runs and approved amounts are never released. Its setup must therefore set each
  budget to what is already used plus what the test needs.
- The two-session test helper only sends POST and only reports waiting on a request row. It has to learn PATCH and the budget row.
- `DemoDataSeeder` runs real forwards over the past year, so it must first create budgets for both years and three currencies.

Slice 1 also breaks existing fixtures: `UserFactory`, `DevUserSeeder` and `TestCase::requestIn` create Employees or submitted
requests without a department, and `ApprovalLevelsMigrationTest` requires its two migrations to be the newest. Factories and
seeders must create their own departments, because truncating tests delete the migrated "General" row.

The contract changes with slices 1, 2 and 4, in the same commits.

Settled while building slice 4:

- `E2eBudgetSeeder` gives the browser tests at least EUR 1,000,000.00 available in Operations, this year and next, and raises
  the budget when less is left.
- `DemoDataSeeder` creates the missing budgets and uses an existing one as it is. If that one is too small, the whole run is
  rolled back.
- The FORWARDED snapshot stores the budget's id, department (id and name) and year, not its figures.
- The migration that adds `budget_id` refuses to roll back once a request has a budget.

Settled while building slices 5 and 6:

- A quotation that does not fit is marked, but can still be chosen and forwarded: the figures on screen may be old, and only
  the API decides.
- After a budget refusal the latest figures are shown only if the quotation revision and the status are still those on screen.
  Otherwise the next forward gets the usual 409, so nobody forwards quotations they have not reviewed.
- The browser journey sets the budget to what is already used plus EUR 12,500.00, and raises it again afterwards.

## 10. Alternatives not chosen

| Alternative | Why not now |
|---|---|
| Reserve at submission | Employees enter no amounts, so there is nothing to reserve |
| Check only at final approval | Two pending requests can both look fine, and the last Manager finds out too late |
| A reservations table | Most traceable, and right once partial releases or purchase orders exist. Today each request has at most one reservation, already described by its status |
| One budget with converted currencies | Needs rates, dates and rounding rules, and breaks the rule that amounts are never converted |

**Not included:** purchase orders, invoices and actual spending, releasing approved amounts, moving money between budgets,
carry-over, department administration, budget alerts, and a cancel action.
