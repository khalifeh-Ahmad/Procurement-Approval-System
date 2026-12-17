# Procurement & Approval System — Laravel API

Slice 1: session auth, Employee drafts and submission. Slice 2: Procurement suppliers and quotations on SUBMITTED requests. Slice 3: forwarding to the Manager. Slice 4: Manager approve/reject (one decision level). Slice 8: one responsible Manager per forwarded request (chosen when forwarding, reassigned only by Procurement, audited). See `../docs/api-contract.md`.

## Local setup

Requirements: PHP 8.4.1+, Composer, MySQL 8.0.16+ (CHECK constraints are relied on).

```bash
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
-- The development account should not reach the test database either:
REVOKE ALL PRIVILEGES ON `procurement_test`.* FROM 'procurement'@'%';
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

### Safe commands (from `backend/`)

| Purpose | Command |
|---|---|
| Run the suite | `php artisan test` (or `vendor/bin/phpunit`) |
| Reset the test database | `php artisan migrate:fresh --env=testing` |
| Test database migration status | `php artisan migrate:status --env=testing` |
| Apply new migrations to development (non-destructive) | `php artisan migrate` |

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
4. MySQL itself: the test account has no privileges outside `procurement_test`.

Consequence: the development database cannot be reset through Artisan. To reset it deliberately, drop and
recreate `procurement` as a MySQL administrator, then run `php artisan migrate --seed`.

## CI

`.github/workflows/backend-ci.yml` runs on every push and pull request. It uses PHP 8.4, the minimum the project supports (`composer.json` requires `^8.4.1`), and a throwaway `mysql:8.4` service. The same checks can be run locally from `backend/`:

| CI step | Local command |
|---|---|
| Install from the lockfile | `composer install` |
| Formatting | `vendor/bin/pint --test` (drop `--test` to fix) |
| Migrations | `php artisan migrate --env=testing` (optional; the tests migrate `procurement_test` themselves) |
| Test suite | `php artisan test` |

## Development accounts

Seeded by `DevUserSeeder` only when `APP_ENV` is `local` or `testing`. Fictional, not for production.

| Role | Email | Password |
|---|---|---|
| EMPLOYEE | employee@procurement.test | password |
| PROCUREMENT | procurement@procurement.test | password |
| MANAGER | manager@procurement.test | password |
| MANAGER | manager2@procurement.test | password |

The second Manager ("Dev Manager Two") exists so that assignment can be tried locally. To add only that account
to an existing development database, leaving every other user and request as it is (idempotent):
`php artisan db:seed --class=DevSecondManagerSeeder`.

To fill the staff Overview locally, `php artisan db:seed --class=DemoDataSeeder` adds about a year of fictional
requests and six suppliers through the real actions. It changes nothing already there, and a second run adds nothing.
There is no undo (audit entries are immutable), so back up the database first if you may want it back.

## Where things live

| Concern | Location |
|---|---|
| Who may call a route (role → 403) | `routes/api.php` + `app/Http/Middleware/EnsureRole.php` |
| What a user may see (→ 404) | `PurchaseRequest::scopeVisibleTo()` / `resolveRouteBinding()` |
| Input shape (→ 422) | `app/Http/Requests/*` |
| State rules (→ 409), submit completeness and currency match (→ 422), audit, `quotation_revision` | `app/Actions/*` (one transaction, row lock) |
| Role-specific response shapes | `app/Http/Resources/Employee/*`, `app/Http/Resources/Staff/*` |
| Error envelope | `app/Exceptions/ApiErrorRenderer.php` |

## Frontend auth (Sanctum SPA)

1. `GET /sanctum/csrf-cookie` with `credentials: 'include'`.
2. Send `X-XSRF-TOKEN` (the decoded `XSRF-TOKEN` cookie) on every POST/PUT/PATCH/DELETE.
3. Use `localhost` consistently (never mix with `127.0.0.1`). Stateful origin: `SANCTUM_STATEFUL_DOMAINS`.
