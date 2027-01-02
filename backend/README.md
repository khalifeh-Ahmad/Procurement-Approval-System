# Procurement & Approval System — Laravel API

Slice 1: session auth, Employee drafts and submission. Slice 2: Procurement suppliers and quotations on SUBMITTED requests. Slice 3: forwarding to the Manager. Slice 4: Manager approve/reject (one decision level). Slice 8: one responsible Manager per forwarded request (chosen when forwarding, reassigned only by Procurement, audited). Slice 10: two approvals, by two different Managers, when the selected amount reaches a demo threshold. Slice 11: every Employee has a department, copied to the request at submission; Finance maintains one budget per department, year and currency; forwarding reserves the selected amount in it, a rejection releases it and the final approval keeps it as approved. Slice 12 (in progress): Procurement records the order it has placed for an approved request; a record of an order that was never placed is corrected once the Manager who gave the final approval confirms it; a cancellation with the supplier can be reported, declined and withdrawn, and once that Manager confirms it, the approved amount is released. See `../docs/api-contract.md`.

## Local setup

Requirements: PHP 8.4.1+, Composer, MySQL 8.0.16+ (CHECK constraints are relied on).

```bash
composer install
cp .env.example .env          # set DB_* for your MySQL
php artisan key:generate
php artisan migrate --seed    # seeds dev-only users (local/testing environments only)
php artisan serve --host=localhost --port=8000
```

Tests run against a separate MySQL database and account, both named `procurement_test`. Set them up once (see [Testing](#testing)), then:

```bash
php artisan test
```

## Testing

The test suite and every table-dropping Artisan command run only against database `procurement_test`
as MySQL account `procurement_test`, an account that can reach no other database. The environment
name alone (`--env=testing`, `.env.testing`) is **not** trusted: it only chooses which settings load.

### One-time setup (local)

As a MySQL administrator (never with the application's own account):

```sql
CREATE DATABASE procurement_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'procurement_test'@'localhost' IDENTIFIED BY '<a random local password>';
-- `\_` makes the underscore literal (unescaped, `_` is a wildcard in grants).
GRANT ALL PRIVILEGES ON `procurement\_test`.* TO 'procurement_test'@'localhost';
```

The development account should not reach the test database either. An account granted only `procurement.*` does not.
If `SHOW GRANTS` for yours lists `procurement_test`, revoke that grant, with the account's own host and the database
name exactly as listed:

```sql
REVOKE ALL PRIVILEGES ON `procurement_test`.* FROM 'procurement'@'localhost';
```

Then create `backend/.env.testing` (gitignored): a copy of `.env` with

```dotenv
APP_ENV=testing
DB_DATABASE=procurement_test
DB_USERNAME=procurement_test
DB_PASSWORD=<the password above>
```

Check the account reaches only the test database (read-only):

```sql
SHOW GRANTS FOR 'procurement_test'@'localhost';
-- expect exactly: USAGE ON *.*  and  ALL PRIVILEGES ON `procurement\_test`.*
```

### Commands (from `backend/`)

**Guarded: they refuse any database but `procurement_test`.**

| Purpose | Command |
|---|---|
| Run the suite | `php artisan test` (or `vendor/bin/phpunit`) |
| API for the browser tests: migrate, seed and serve | `php artisan e2e:serve --env=testing` (started by `npm run test:e2e`; rarely run by hand) |
| Reset the test database | `php artisan migrate:fresh --env=testing` |

**Manual: they use whatever database the loaded settings name, and check nothing.**

| Purpose | Command |
|---|---|
| Apply new migrations to development (non-destructive) | `php artisan migrate` |
| Seed the development accounts | `php artisan db:seed` |
| Serve the development API | `php artisan serve --host=localhost --port=8000` |
| Test database migration status (read-only) | `php artisan migrate:status --env=testing` |

Do not add `--env=testing` to `migrate`, `db:seed` or `serve`: it does not make them guarded, and without a correct
`.env.testing` they use the development database. The guarded commands do all three for the test database.

### What fails closed

1. `phpunit.xml` forces `DB_CONNECTION`, `DB_DATABASE`, `DB_USERNAME` and `DB_URL` in both `$_ENV` and `$_SERVER`,
   so variables exported in the shell cannot redirect the suite. The password comes only from `.env.testing`
   (or the CI job); without it, the test account cannot log in and the suite stops.
2. `tests/TestCase.php` runs `App\Support\TestDatabaseGuard::assertSafe()` before any trait migrates or truncates.
   It checks the configured database/account, the live `DATABASE()` and `CURRENT_USER()`, and that
   `SHOW GRANTS` reaches no database but `procurement_test`. Otherwise every test errors before touching data.
3. `db:wipe`, `migrate:fresh`, `migrate:refresh`, `migrate:reset` and `migrate:rollback` are prohibited
   (`DB::prohibitDestructiveCommands`, in `AppServiceProvider`) unless **every** configured connection points at
   `procurement_test` as `procurement_test`, so `--database=` cannot pick another target. They print
   "This command is prohibited from running in this environment." and exit 1.
4. `npm run test:e2e` starts its API with `php artisan e2e:serve --env=testing` (`routes/console.php`). It runs the
   same live check as the tests (point 2) before it migrates and seeds, on that one connection. If `.env.testing` is
   missing, Laravel falls back to `.env`, the development settings; the command then refuses and exits 1.
   It also refuses a cached development config: run `php artisan config:clear`.
5. The API it serves keeps that connection for as long as it runs. PHP's server boots Laravel again on every request,
   so the checked settings are fixed in its process environment, where no `.env` file can replace them, and its
   config cache path is one that cannot exist, so `php artisan config:cache` or `optimize` in this folder does not
   reach it. `npm run test:e2e` asks the running API for its live `DATABASE()` and `CURRENT_USER()` before the first
   test and after the last (`GET /api/testing/database`, a route that exists only in the testing environment).
6. MySQL itself: the test account has no privileges outside `procurement_test`.

Consequence: the development database cannot be reset through Artisan. To reset it deliberately, drop and
recreate `procurement` as a MySQL administrator, then run `php artisan migrate --seed`.

## CI

`.github/workflows/backend-ci.yml` runs on every push and pull request. It uses PHP 8.4, the minimum the project supports (`composer.json` requires `^8.4.1`), and a throwaway `mysql:8.4` service. The same checks can be run locally from `backend/`:

| CI step | Local command |
|---|---|
| Install from the lockfile | `composer install` |
| Formatting | `vendor/bin/pint --test` (drop `--test` to fix) |
| Migrations | Not needed: the tests migrate `procurement_test` themselves |
| Test suite | `php artisan test` |

## Development accounts

Seeded by `DevUserSeeder` only when `APP_ENV` is `local` or `testing`. Fictional, not for production.

| Role | Email | Password | Department |
|---|---|---|---|
| EMPLOYEE | employee@procurement.test | password | Operations |
| PROCUREMENT | procurement@procurement.test | password | — |
| MANAGER | manager@procurement.test | password | — |
| MANAGER | manager2@procurement.test | password | — |
| FINANCE | finance@procurement.test | password | — |

`DevUserSeeder` first runs `DepartmentSeeder`, which adds the sample departments Operations, Marketing and IT if they are
missing. On a database that already had Employees, the migration puts them in a department "General"; `php artisan db:seed`
then moves the dev Employee to Operations. Requests already SUBMITTED stay on General.

**No seeder above creates a budget, and without one nothing can be forwarded** (422 `NO_BUDGET`). Log in as Finance and create one
for the department, the current UTC year and the request's currency:

- the dev Employee's requests need a budget of Operations;
- requests that were already SUBMITTED when departments were added may be in General, which needs its own;
- a budget is for one calendar year: create next year's before 1 January, or forwarding stops that day.

Requests forwarded before budgets were used have none, and are decided as before.

The second Manager ("Dev Manager Two") exists so that assignment can be tried locally. To add only that account
to an existing development database, leaving every other user and request as it is (idempotent):
`php artisan db:seed --class=DevSecondManagerSeeder`.

To fill the staff Overview locally, `php artisan db:seed --class=DemoDataSeeder` adds about a year of fictional
requests and six suppliers through the real actions, and the budgets they need. It changes nothing already there, except that
its requests use up an existing budget of the dev Employee's department; if that budget is too small, the whole run fails and
adds nothing. A second run adds nothing.
There is no undo (audit entries are immutable), so back up the database first if you may want it back.

## Approval threshold (demo policy)

`approval_thresholds` in `config/procurement.php` holds one amount per supported currency, today `10000.00` each. It is a
demo policy, not a business rule, and the equal figures are not an exchange rate. A selected quotation **at or above** the
threshold of its own currency needs two approvals, below it one. The comparison (`app/Support/ApprovalPolicy.php`) is exact,
in integer cents, and never converts between currencies.

- To try another value, change it there (a string with two decimals) and run `php artisan config:clear` if the config is cached.
- The threshold and the number of levels are frozen on the request at forwarding, so a change affects only later forwards.
- Requests forwarded before the policy have no threshold and stay one level.
- A missing or malformed threshold fails loudly (500) when a SUBMITTED request is shown or forwarded.

## Where things live

| Concern | Location |
|---|---|
| Who may call a route (role → 403) | `routes/api.php` + `app/Http/Middleware/EnsureRole.php` |
| What a user may see (→ 404) | `PurchaseRequest::scopeVisibleTo()` / `resolveRouteBinding()` |
| Input shape (→ 422) | `app/Http/Requests/*` |
| The department a request belongs to | `app/Actions/SubmitRequest.php` (copied from the owner), `database/seeders/DepartmentSeeder.php` |
| State rules (→ 409), submit completeness and currency match (→ 422), audit, `quotation_revision` | `app/Actions/*` (one transaction, row lock) |
| Role-specific response shapes | `app/Http/Resources/Employee/*`, `app/Http/Resources/Staff/*` |
| Budgets: create, change the amount, record who and why | `app/Actions/CreateBudget.php`, `ChangeBudgetAmount.php` (one transaction, budget row lock), `app/Models/BudgetChange.php` |
| Budgets: reserve, release, approve (the only code that changes both totals) | `app/Support/BudgetReservation.php`, called last by `ForwardRequest`, `DecideRequest` and, for a confirmed cancellation, `AnswerAboutOrder`: lock order request, quotations, budget |
| Orders: record one that was placed with the supplier (changes neither the request nor a budget) | `app/Actions/RecordOrder.php`, `app/Models/PurchaseOrder.php` |
| Orders: correct one that was never placed, report one cancelled with the supplier (changes only the order's status; a confirmed cancellation also releases the approved amount in the budget) | `app/Actions/AskAboutOrder.php` (ask, for both), `AnswerAboutOrder.php` (withdraw, decline, confirm, for both) |
| Which history events an Employee may see | `AuditEvent::VISIBLE_TO_EMPLOYEE`, applied in `PurchaseRequestController::detail()` |
| Money input rule, comparing and subtracting in integer cents | `app/Support/Money.php` |
| How many approvals an amount needs | `config/procurement.php` (`approval_thresholds`) + `app/Support/ApprovalPolicy.php` |
| Who may decide now, and who answers a correction or cancellation after the approval | `PurchaseRequest::currentApproverId()`; the first also as a query, `scopeActionableFor()` |
| Error envelope | `app/Exceptions/ApiErrorRenderer.php` |

## Frontend auth (Sanctum SPA)

1. `GET /sanctum/csrf-cookie` with `credentials: 'include'`.
2. Send `X-XSRF-TOKEN` (the decoded `XSRF-TOKEN` cookie) on every POST/PUT/PATCH/DELETE.
3. Use `localhost` consistently (never mix with `127.0.0.1`). Stateful origin: `SANCTUM_STATEFUL_DOMAINS`.
