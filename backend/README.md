# Procurement & Approval System — Laravel API

Slice 1: session auth, Employee drafts and submission. Slice 2: Procurement suppliers and quotations on SUBMITTED requests (no forwarding yet). See `../docs/api-contract.md`.

## Local setup

Requirements: PHP 8.4.1+, Composer, MySQL 8.0.16+ (CHECK constraints are relied on).

```bash
cp .env.example .env          # set DB_* for your MySQL
php artisan key:generate
php artisan migrate --seed    # seeds dev-only users (local/testing environments only)
php artisan serve --host=localhost --port=8000
```

Tests run against a separate MySQL database, `procurement_test` (see `phpunit.xml`); create it first:

```bash
php artisan test
```

## CI

`.github/workflows/backend-ci.yml` runs on every push and pull request. It uses PHP 8.4, the minimum the project supports (`composer.json` requires `^8.4.1`), and a throwaway `mysql:8.4` service. The same checks can be run locally from `backend/`:

| CI step | Local command |
|---|---|
| Install from the lockfile | `composer install` |
| Formatting | `vendor/bin/pint --test` (drop `--test` to fix) |
| Migrations | `DB_DATABASE=procurement_test php artisan migrate` (optional; the tests migrate `procurement_test` themselves) |
| Test suite | `php artisan test` |

## Development accounts

Seeded by `DevUserSeeder` only when `APP_ENV` is `local` or `testing`. Fictional, not for production.

| Role | Email | Password |
|---|---|---|
| EMPLOYEE | employee@procurement.test | password |
| PROCUREMENT | procurement@procurement.test | password |
| MANAGER | manager@procurement.test | password |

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
