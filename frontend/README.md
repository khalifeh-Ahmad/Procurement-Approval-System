# Procurement & Approval System — Next.js frontend

- Employee (slice 5, `/requests`): login/logout, session restoration, request list and detail, draft
  create/edit with items, submit, status and Employee-visible history.
- Overview (`/procurement` and `/manager`): where staff land after login. What is waiting for the caller, submitted
  and decided requests per month, approved value per currency, and the status mix, all from `GET /api/overview`.
- Procurement (slice 6, `/procurement/requests` and `/procurement/suppliers`): submitted requests with staff
  details, supplier search/add/edit, quotation add/edit/delete, the quotation revision, and forwarding to the
  Manager.
- Manager (slice 7, `/manager/requests`): requests awaiting a decision (other statuses through the filter), the request
  with its quotations and Procurement's recommendation, approve with an optional comment or reject with a
  required reason, and the final decision read-only.
- Manager assignment (slice 8): Procurement chooses the responsible Manager when forwarding, and can assign or
  change it later with an internal reason. Managers can read every request, but only the assigned Manager is
  offered approve/reject. The requester sees only "Approver changed".
- Two-level approval (slice 10): when the chosen quotation reaches the threshold (a demo policy, set in the API),
  Procurement chooses two different Managers when forwarding, and can change either until that level has approved.
  The first approval passes the request on, the second is final, and a rejection at either level is final. The
  Manager list starts on "Awaiting my decision"; the requester sees "First approval" with its comment.
- Budget control (slice 11, `/finance`): Finance lists and creates budgets, changes an amount with a reason, and reads the
  change history. Procurement and Managers see the budget inside the request; the requester sees nothing about it.

The API is the Laravel app in `../backend`; its contract is `../docs/api-contract.md`.

## Local setup

Requirements: Node 24 (or 22.22.2+; the test tooling needs it) and the Laravel API running on `http://localhost:8000`
(see `../backend/README.md`; its `.env` must have `FRONTEND_URL=http://localhost:3000` and
`SANCTUM_STATEFUL_DOMAINS=localhost:3000`, as in `.env.example`).

```bash
npm install
cp .env.example .env.local   # NEXT_PUBLIC_API_URL=http://localhost:8000
npm run dev                  # http://localhost:3000
```

Open `http://localhost:3000`, not `127.0.0.1:3000`: the session and XSRF cookies are per host.
Log in with a development account from `../backend/README.md` (Employee: `employee@procurement.test`,
Procurement: `procurement@procurement.test`, Managers: `manager@procurement.test`, `manager2@procurement.test`).
Employees land on their own requests; Procurement and Managers land on their Overview. Finance
(`finance@procurement.test`) lands on the budgets at `/finance`. Create one there for Operations, the current year and the currency
before forwarding a request: without a budget the API refuses (`NO_BUDGET`).

## Checks

| Purpose | Command |
|---|---|
| Lint | `npm run lint` |
| Type check | `npm run typecheck` |
| Unit/component tests (Vitest, jsdom) | `npm test` |
| Browser tests (Playwright, real API) | `npm run test:e2e` |
| Production build | `npm run build` |

## Continuous integration

`.github/workflows/frontend-ci.yml` runs on every push and pull request that changes `frontend/` (or the
workflow). It uses Node 24 and needs no backend, database or secrets: the unit tests mock the API, and the build
only inlines `NEXT_PUBLIC_API_URL`. The same checks, locally from `frontend/`:

```bash
npm ci
npm run lint
npm run typecheck
npm test
npm run build
```

`npm ci` installs exactly what `package-lock.json` pins and fails if it disagrees with `package.json`, so commit
the lockfile with every dependency change.

`.github/workflows/e2e-ci.yml` runs the Playwright tests, with one retry, on every push and pull request that changes
`backend/`, `frontend/` or the workflow. It is a separate workflow, on its own machine with its own throwaway `mysql:8.4`,
so it never shares a database with the PHPUnit run. It needs no secrets: the job itself holds the settings that
`backend/.env.testing` holds locally, and `e2e:serve` checks the database and account as it does there. If a journey
fails, its trace is on the run's page for 7 days as `playwright-traces`; unzip it and open each one with
`npx playwright show-trace <trace.zip>`.

## Browser tests (Playwright)

`npm run test:e2e` needs PHP, MySQL and the backend's isolated test database set up once
(`../backend/README.md`, Testing: `procurement_test` and `backend/.env.testing`). First time only:
`npx playwright install chromium`. Playwright then starts its own servers and never reuses running ones:

- the API with `php artisan e2e:serve --env=testing` on `localhost:8101`, which first applies a non-destructive
  `migrate` and `db:seed` to `procurement_test` — never the development database: if `backend/.env.testing` is
  missing or points anywhere else, it refuses before it writes, and no test runs. The API keeps that database for the
  whole run, and is asked for it before the first test and after the last (`e2e/support/database.ts`);
- this app built into `.next-e2e/` and served on `localhost:3101`.

The test API uses `CACHE_STORE=array`, as PHPUnit does, so the login throttle (5 per minute per account)
does not count logins across tests and runs.

Do not run it at the same time as `php artisan test`: both use `procurement_test`, and the PHPUnit
suite rebuilds it.

## How it works

| Concern | Where |
|---|---|
| Every API call, CSRF, error envelope | `src/lib/api/client.ts` |
| Typed endpoints and contract shapes | `src/lib/api/endpoints.ts`, `src/lib/api/types.ts` |
| Who is logged in (mirror of `/api/me`) | `src/lib/session/SessionProvider.tsx` |
| Redirect to login, role gate (each role to its own screens) | `src/features/auth/AuthGate.tsx`, `homes.ts` |
| Employee screens | `src/features/requests/*`, routes in `src/app/(employee)/` |
| Procurement screens | `src/features/procurement/*`, routes in `src/app/procurement/` |
| Manager screens | `src/features/manager/*`, routes in `src/app/manager/` |
| Finance screens | `src/features/finance/*`, routes in `src/app/finance/` |
| Staff Overview and its chart | `src/features/staff/StaffOverview.tsx`, `OverviewChart.tsx` |
| Shared staff list, history, loading | `src/features/staff/*` |
| Budget panel in a request (Procurement, Managers) | `src/features/staff/BudgetPanel.tsx`; its figures are shared with Finance (`src/features/finance/budgetParts.tsx`) |
| Design tokens and every style | `src/app/globals.css` |
| Showing 401/403/404/409/419/422/429 | `src/components/ProblemNotice.tsx` |

- **Session.** Sanctum SPA cookies only. The browser calls the API directly with `credentials: 'include'`. The
  session cookie is HttpOnly, so this code can never read it; no bearer or other authentication token is used,
  and nothing about the login is kept in localStorage. On load, `/api/me` decides whether the user is logged in.
  Next.js renders the pages but never calls the API on the server.
- **Login.** Wrong credentials empty the password field: its dots fall out of it (`passwordDots.ts`), the message appears
  under it and the focus stays there. Correct ones gather into a check mark, and the app opens 850 ms later. With reduced
  motion there are no dots and no wait.
- **CSRF.** This is the one cookie JavaScript reads. Before the first POST/PUT, the client fetches
  `GET /sanctum/csrf-cookie`; Laravel sets the non-HttpOnly `XSRF-TOKEN` cookie, and the client reads it and sends
  its decoded value as the `X-XSRF-TOKEN` header. On 419 it fetches a fresh cookie and retries once; a second 419
  is treated as an ended session.
- **Errors.** 401 (or a repeated 419) anywhere returns to login, keeping the page to come back to. 403 and 404
  show a message; 404 does not distinguish "missing" from "not yours". 409 shows the server's message and offers
  to reload the request. 422 shows each message next to its field (including `items.N.*`) and in a summary.
- **Rules stay in the backend.** Which actions are offered comes from `allowed_actions`. Completeness, lengths,
  the currency list (`GET /api/currencies`), state checks and visibility are the API's. The only client check
  is that a quantity is a whole number, because free text cannot be sent as an integer.
- **Roles are kept apart.** Employee and staff responses have separate types, and Employee screens only use
  the Employee ones. The API decides the shape from the session's role; the screens never filter fields.
- **Money.** Amounts are decimal strings (`"2950.00"`) from input to API to screen; they are never parsed into
  numbers. The API validates the format. The Overview, the Finance screens and the budget panel group thousands on
  the string. The Overview lists one total per currency; it never adds currencies together.
- **Look.** Dark only: glass panels over a leaf photo. The font is Urbanist through `next/font/google`; it is
  downloaded when the app is built (so the build needs network access) and then served by the app itself. It has no
  tabular figures, so amounts are right-aligned. The photo, `public/sage-leaves.webp`, is "A close up of a plant"
  by Susie Burleson, from Unsplash (https://unsplash.com/photos/lY5hrd1enZw, Unsplash License). Text contrast
  depends on the scrim over it: recheck it if the photo is replaced.
- **One or two approvals.** The API says how many approvals a quotation would need (`approval_levels_if_selected`)
  and which policy applies (`approval_policy`); the browser never compares amounts. The second Manager is asked for
  only when two are needed, and is dropped when a quotation that needs one is chosen instead.
- **Quotation revision and forwarding.** Every quotation add/edit/delete raises the request's
  `quotation_revision`. Forwarding sends the revision on screen as `expected_quotation_revision`. If it is no
  longer current (409 `QUOTATIONS_CHANGED`), or any other 409 or a 404 hits a quotation change or forward,
  the screen says so, loads the latest request behind the notice, and clears the chosen quotation. It never
  retries by itself with the newer revision: the user reviews the quotations and forwards again.
- **Budget panel.** Procurement and Managers see the request's budget and what forwarding, approving, rejecting or a
  confirmed cancellation of its order does to it.
  The API says which quotations fit (`fits_budget_if_selected`); the browser never compares amounts. One that does not fit is
  marked "Over available budget" but can still be chosen, because the figures on screen may be old. When the API refuses
  (422 `BUDGET_EXCEEDED` or `NO_BUDGET`), the form keeps everything entered and the figures and marks are loaded again.
  They stay as they were if that load fails. They also stay if the quotations or the status changed meanwhile; the next
  forward then gets the usual 409.
- **Decision note.** Shown in full as plain text (React escapes it), never as HTML (contract §5.1). Both the
  approve and the reject field say, before submission, that the requester will see the text; nothing calls
  it a private or internal note.
- **Competing decisions.** Approve/reject appear only when `allowed_actions` lists them. If another Manager
  decided first (409 `ALREADY_DECIDED`), or the request is not awaiting approval (409 `NOT_PENDING_APPROVAL`),
  the screen says the decision was not recorded, loads the latest request, and shows its actual status and
  decision, with the text the Manager typed so it is not lost. It never resends, and never tries the other
  decision instead.
- **Approval level.** Approve/reject send the level on screen as `expected_approval_level`. If level 1 was approved
  meanwhile (409 `APPROVAL_LEVEL_CHANGED`), the status is still "Pending approval", so the screen waits for the
  reloaded request before it says who approved and who decides now. The typed text is kept, and nothing is resent.
- **Manager list.** "Awaiting my decision" (`actionable_for=me`, `?assigned=actionable`) is the default when the URL
  names no filter. Choosing another status, or "All", switches to "Assigned to me (any level)" (`approver=me`,
  `?assigned=approver`), which also lists requests this Manager already decided at either level. "Assigned to me"
  (`assigned_to=me`) is level 1 only; a link that names only a status still means that.
- **Reassigned while open.** If Procurement gave the request to another Manager while the page was open, the
  decision is refused (403 `NOT_ASSIGNED_MANAGER`). The screen handles it like a stale screen: it says who decides
  now, keeps the typed text, and never resends.
- **Changing the Manager.** The assignment form sends the `level`, and the Manager the screen shows for that level as
  `expected_assigned_manager_id`. With two levels there is one form per level, and neither offers the other
  level's Manager. If someone changed it meanwhile (409 `ASSIGNMENT_CHANGED`), the latest request
  is loaded and the user chooses again.

## Production domains (required for login to work)

The local and Playwright setups only prove the `localhost` arrangement, where cookies work because they ignore the
port (`localhost:3000` and `localhost:8000` share them). A deployment must recreate the same two conditions:

1. **Frontend and API on the same site**, over HTTPS — for example `https://app.example.com` and
   `https://api.example.com` (sibling subdomains of one registrable domain). Separate domains such as
   `app.example.com` + `example-api.net` will not work: the `SameSite=Lax` session cookie is not sent on cross-site
   requests, and the frontend cannot read an `XSRF-TOKEN` cookie set for another site. Two subdomains of a shared
   hosting suffix (e.g. two `*.vercel.app` names) also count as different sites.
2. **The `XSRF-TOKEN` cookie readable by the frontend's host.** Laravel sets it on the API's host; on separate
   subdomains it must be scoped to the parent domain, or `document.cookie` on the app host will not see it and
   every mutation fails with 419.

Settings for the example above:

| Where | Setting |
|---|---|
| Frontend build | `NEXT_PUBLIC_API_URL=https://api.example.com` (inlined at build time) |
| Backend `.env` | `FRONTEND_URL=https://app.example.com` (the CORS origin; credentials are already allowed) |
| | `SANCTUM_STATEFUL_DOMAINS=app.example.com` (host and port as the browser sends them in `Origin`) |
| | `SESSION_DOMAIN=.example.com` (so the frontend host can read `XSRF-TOKEN`) |
| | `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax` |

`SESSION_DOMAIN=.example.com` also sends the session cookie to every other `*.example.com` host, so only trusted
services should live under that domain. The alternative is one host for both, with a reverse proxy sending `/api/*`
and `/sanctum/*` to Laravel: then `SESSION_DOMAIN` stays unset and `NEXT_PUBLIC_API_URL` is that same origin.
Which arrangement to use is still an open deployment decision (API contract §6).
