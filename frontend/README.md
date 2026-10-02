# Procurement & Approval System — Next.js frontend

Slice 5: the Employee journey only (login/logout, session restoration, request list and detail,
draft create/edit with items, submit, status and Employee-visible history). No Procurement or
Manager screens yet. The API is the Laravel app in `../backend`; its contract is `../docs/api-contract.md`.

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
Log in with a development account from `../backend/README.md` (Employee: `employee@procurement.test`).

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
the lockfile with every dependency change. The Playwright tests are not part of CI, because they need PHP, MySQL
and the backend; run them locally before merging a change to the Employee journey.

## Browser tests (Playwright)

`npm run test:e2e` needs PHP, MySQL and the backend's isolated test database set up once
(`../backend/README.md`, Testing: `procurement_test` and `backend/.env.testing`). First time only:
`npx playwright install chromium`. Playwright then starts its own servers and never reuses running ones:

- the API with `php artisan serve --env=testing` on `localhost:8101`, after a non-destructive
  `migrate` and `db:seed` of `procurement_test` — never the development database;
- this app built into `.next-e2e/` and served on `localhost:3101`.

Do not run it at the same time as `php artisan test`: both use `procurement_test`, and the PHPUnit
suite rebuilds it.

## How it works

| Concern | Where |
|---|---|
| Every API call, CSRF, error envelope | `src/lib/api/client.ts` |
| Typed endpoints and contract shapes | `src/lib/api/endpoints.ts`, `src/lib/api/types.ts` |
| Who is logged in (mirror of `/api/me`) | `src/lib/session/SessionProvider.tsx` |
| Redirect to login, role gate | `src/features/auth/AuthGate.tsx` |
| Screens | `src/features/requests/*`, routes in `src/app/` |
| Showing 401/403/404/409/419/422/429 | `src/components/ProblemNotice.tsx` |

- **Session.** Sanctum SPA cookies only. The browser calls the API directly with `credentials: 'include'`. The
  session cookie is HttpOnly, so this code can never read it; no bearer or other authentication token is used,
  and nothing about the login is kept in localStorage. On load, `/api/me` decides whether the user is logged in.
  Next.js renders the pages but never calls the API on the server.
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
- **Decision note.** Shown in full as plain text (React escapes it), never as HTML (contract §5.1).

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
