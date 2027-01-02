# Procurement & Approval System

A purchase request workflow. An Employee asks for something, Procurement collects quotations and recommends one, and
one or two Managers decide, depending on the amount. Finance sets a budget for each department, and a request can only
go to the Managers if that budget covers it.

It is a portfolio project: a Next.js frontend, a Laravel API and a MySQL database. It runs locally with fictional
accounts; there is no hosted demo.

## The problem

When purchases are agreed by email and spreadsheet, simple questions become hard to answer. Which offers were compared?
Why was this supplier recommended? Who approved it, and did the offer change after they looked at it?

Here each request has one status, a named Manager for each approval, and a history of every workflow step. Requesters
follow their own requests without seeing suppliers or prices.

## Roles

Each user has exactly one role.

| Role | Does | Sees |
|---|---|---|
| **Employee** | Creates, edits and submits their own requests | Only their own requests: status, history and the Managers' comments. The API never sends them quotations, amounts, the recommendation or staff names |
| **Procurement** | Maintains suppliers, records quotations, recommends one and forwards the request to the Managers. Can replace a Manager who has not decided yet | Every request that is no longer a draft |
| **Manager** | Approves or rejects a request when it is their turn | The same requests, read-only unless it is their turn |
| **Finance** | Sets one budget per department, year and currency, always with a reason. A quotation that does not fit the budget cannot be forwarded | Budgets and their changes, no requests |

Procurement and Managers start on an overview of what is waiting for them, monthly activity and approved value per currency.

## Workflow

```mermaid
stateDiagram-v2
    [*] --> DRAFT: Employee creates
    DRAFT --> SUBMITTED: Employee submits
    SUBMITTED --> PENDING_APPROVAL: Procurement forwards
    PENDING_APPROVAL --> APPROVED: Last required approval
    PENDING_APPROVAL --> REJECTED: Any rejection
    note right of PENDING_APPROVAL
        One or two approvals.
        After the first of two,
        the request stays here.
    end note
    APPROVED --> [*]
    REJECTED --> [*]
```

1. **Draft.** A draft may be incomplete. Submitting it checks everything at once and lists every problem.
2. **Quotations.** Procurement adds quotations to the submitted request, in the request's currency.
3. **Forwarding.** Procurement selects one quotation, gives a reason and chooses the responsible Manager or Managers.
   The quotations are locked from then on, and the amount is reserved in the department's budget.
4. **Decision.** Approving takes an optional comment, rejecting needs a reason. The Employee can read both.
   A rejection releases the reserved amount; the final approval keeps it as approved.

### Budgets

A budget belongs to one department, calendar year and currency. What is available is the allocated amount minus what is
reserved and approved. Take two requests, for 8,400.00 and 9,800.00, when 12,500.00 is available. Each fits, but not both:

| Step | Available |
|---|---:|
| | 12,500.00 |
| Procurement forwards A (8,400.00): the amount is reserved | 4,100.00 |
| Procurement forwards B (9,800.00): refused, nothing is stored | 4,100.00 |
| The Manager rejects A: the amount is released | 12,500.00 |
| Procurement forwards B again: reserved | 2,700.00 |
| The Manager approves B: reserved becomes approved | 2,700.00 |

Approved means permission to buy, not money paid: the system has no invoices or payments. Procurement and Managers
see the budget inside the request. Employees see nothing about it. The [design](docs/design/slice-11-budget-control.md)
explains the choices and their alternatives.

### One or two approvals

| Selected quotation | Approvals |
|---|---|
| Below 10,000.00 | One Manager. Their decision is final |
| 10,000.00 or more | Two different Managers, in order. The first approval passes the request to the second Manager, whose decision is final. A rejection by either ends the request |

> **The threshold is a demo policy**, not a real business rule. It is 10,000.00 in each supported currency (EUR, USD
> and GBP). Amounts are compared within their own currency and never converted, so the equal figures are not an exchange rate.

The API decides how many approvals are needed. It stores that number and the threshold on the request when it is
forwarded, so a later policy change affects only later requests.

## Architecture

```mermaid
flowchart LR
    next["Next.js 16<br/>serves the screens"] --> browser["Browser<br/>React 19"]
    browser -- "JSON, session cookie,<br/>CSRF header" --> checks
    subgraph api["Laravel 13 API"]
        checks["Session, role,<br/>visibility, input"] --> action["Action<br/>transaction and<br/>request row lock"]
        action --> shape["Response shaped<br/>for the role"]
    end
    action <--> db[("MySQL 8<br/>data, audit trail,<br/>sessions")]
```

- **Frontend.** The browser calls the API directly; the Next.js server never does. The screens offer the actions the API
  lists for the current user and do not decide permissions themselves.
- **API.** Each write that changes a request goes through one class in [`backend/app/Actions`](backend/app/Actions). The
  [API contract](docs/api-contract.md) is the source of truth for its behaviour.
- **Login.** Laravel Sanctum with session cookies. The session cookie is HttpOnly, every change needs a CSRF token, and no
  bearer tokens are issued.

## Key engineering decisions

**Permissions are enforced only in the API.** The role is checked first. The request is then looked up among those the
user may see, so someone else's request gives the same 404 as one that does not exist. Employees and staff get separate
response shapes, and the queries for Employees do not load quotations or select staff-only columns.
See [`routes/api.php`](backend/routes/api.php) and [`PurchaseRequest.php`](backend/app/Models/PurchaseRequest.php).

**State only moves forward.** Each transition is an explicit action that checks the current status before it writes.
MySQL `CHECK` constraints and foreign keys back this up. For example, a request cannot be stored as approved before its
last level, and a selected quotation must belong to the request.

**The audit trail is written with the change it describes.** Creating, submitting, forwarding, deciding, changing a
Manager, and recording or correcting an order each add an entry in the same transaction, so neither exists without the other. Forwarding also stores a copy
of the selected offer. No endpoint edits entries, the model refuses updates and deletes, and unique keys allow only one final
decision per request. Draft and quotation edits are not audited, and nothing stops a database administrator from changing rows.
See [`AuditEntry.php`](backend/app/Models/AuditEntry.php).

**Conflicts are refused, not overwritten.** Submitting, forwarding, deciding and reassigning lock the request row and
check its state under that lock. For the last three, the client also sends what the user was looking at: the quotation
revision, the approval level or the current Manager. If that is out of date, the API answers 409 and stores nothing. The
frontend then shows the latest version and never resends the action by itself. Edits to the same draft or quotation are simpler: the last write wins.

**Two requests cannot reserve the same money.** Locking the request is not enough, because two requests are two rows. Forwarding
therefore also locks the budget, always last, and checks what is available under that lock. If two forwards compete, the
second waits, reads the balance the first one left, and is refused if it no longer fits. A `CHECK` constraint refuses any
total above the budget. See [`BudgetReservation.php`](backend/app/Support/BudgetReservation.php).

**Money is never a floating-point number.** Amounts are decimal strings in JSON, such as `"2950.00"`; JSON numbers are
refused. MySQL stores them as `DECIMAL(12,2)`, the threshold is compared in whole cents, and totals are kept per currency.
See [`ApprovalPolicy.php`](backend/app/Support/ApprovalPolicy.php).

**Tests cannot reach the development database.** They use a separate database and a MySQL account with no access to any
other. Before a test run writes anything, a guard asks the live connection which database, account and grants it has, and stops
if they are wrong. Artisan commands that drop tables are blocked everywhere else. Playwright starts its API through the
same guard. See [Testing in the backend README](backend/README.md#testing).

## Run it locally

**With Docker**, you need nothing else installed: follow [`docker/README.md`](docker/README.md). It uses its own MySQL server.

**Without Docker**, you need PHP 8.4.1+, Composer, MySQL 8.0.16+ and Node.js 24.15+ (or 22.22.2+).

**1. Database.** As a MySQL administrator:

```sql
CREATE DATABASE procurement CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'procurement'@'localhost' IDENTIFIED BY '<a local password>';
GRANT ALL PRIVILEGES ON procurement.* TO 'procurement'@'localhost';
```

**2. API**, on `http://localhost:8000`:

```bash
git clone https://github.com/khalifeh-Ahmad/Procurement-Approval-System.git
cd Procurement-Approval-System/backend
composer install
cp .env.example .env          # then set DB_PASSWORD (and DB_PORT if it is not 3306)
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=localhost --port=8000
```

**3. Frontend**, in a second terminal, from the repository root:

```bash
cd frontend
npm install
cp .env.example .env.local
npm run dev
```

Open `http://localhost:3000`, not `127.0.0.1`: the login cookies belong to `localhost`. Log in with one of the
[development accounts](backend/README.md#development-accounts); there is one for each role, and two Managers so that you
can try a two-level approval. Before Procurement can forward a request, Finance has to create the budget it needs: for
Operations, the current year and the request's currency.

The details are in the [backend README](backend/README.md#local-setup) and the [frontend README](frontend/README.md#local-setup).

## Tests

| | What it checks | When it runs |
|---|---|---|
| [Backend CI](.github/workflows/backend-ci.yml) | Code style (Pint), the migrations, and PHPUnit against a real MySQL 8.4, including competing decisions and forwards from separate database sessions | Every push and pull request |
| [Frontend CI](.github/workflows/frontend-ci.yml) | ESLint, TypeScript, Vitest unit and component tests with a mocked API, and the production build | Pushes and pull requests that change `frontend/` or this workflow |
| [Browser CI](.github/workflows/e2e-ci.yml) | Playwright: whole journeys in Chromium with the built frontend, the real API and the test database: drafting to decision, both approval levels, reassignment, two requests competing for one budget, stale screens and what each role may open | Pushes and pull requests that change `backend/`, `frontend/` or this workflow |

To run them locally, first create the [test database and account](backend/README.md#one-time-setup-local):

```bash
# in backend/
vendor/bin/pint --test
php artisan test
```

```bash
# in frontend/
npm run lint
npm run typecheck
npm test
npm run build

npx playwright install chromium   # first time only
npm run test:e2e
```

Do not run `php artisan test` and `npm run test:e2e` at the same time: they share the test database.

## Not included

Notifications, more than two approval levels, a screen for changing the threshold, user registration, user and
department administration, actual spending (invoices, payments), releasing an approved amount, moving money between
budgets, cancelling a request or sending it back, and deployment configuration.

Orders are only in the API so far. Procurement can record an order it has placed, and a record of an order that was
never placed can be corrected. There are no screens for this yet, and an order cannot be cancelled or closed.

## Documentation

| Document | Covers |
|---|---|
| [API contract](docs/api-contract.md) | Endpoints, error codes, rules and a changelog of every contract decision |
| [Backend README](backend/README.md) | Setup, test database isolation, development accounts, where things live |
| [Frontend README](frontend/README.md) | Setup, how conflicts and errors are shown, what a deployment would need |
| [Docker Compose](docker/README.md) | Running everything in containers: first run, daily commands, tests, and what it does not prove |
| [Lessons](docs/lessons/README.md) (Arabic) | Design rationale for the early stages, up to one-level approval. Where they differ, the contract is current |
