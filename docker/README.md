# Local development with Docker Compose

Runs the Laravel API, the Next.js frontend and MySQL without installing PHP, Composer, Node.js or MySQL. It is for local
development only, not a deployment. [`compose.yaml`](../compose.yaml) defines everything.

```
Browser ── http://localhost:3000 ──► web    Next.js development server
   │
   └────── http://localhost:8000 ──► api    php artisan serve
           session cookie + CSRF     │      account procurement
                                     ▼
                                     db     MySQL 8.4, in its own volume
                                     │      databases procurement and procurement_test
                                     ▲
                                     test   PHPUnit, account procurement_test; started only on request
```

The browser calls the API directly, as it does without Docker, so the cookies and CSRF work the same way.
Use `localhost`, never `127.0.0.1`.

## What it is not connected to

- **A MySQL server on your computer.** The containers use their own server, at `db`, and nothing gives them another
  address or its password. That server is not published on your computer either.
- **Your `.env` files.** `backend/.env`, `backend/.env.testing`, `frontend/.env.local` and any cached Laravel config are kept
  out of the images. The source is copied in, not mounted, so the containers never write to your folders.

Nothing migrates or seeds when the containers start, not even their own database. You run that yourself.

## First run

You need Docker with Compose (tested with 5.7). Stop `npm run dev` and `php artisan serve` first, because the containers use
the same ports, 3000 and 8000. If a server already has one of them on `localhost`, Docker reports it and does not start
that container. Run everything from the repository root, in a POSIX shell.

1. Create `.env` with random passwords. Git ignores the file, and the command leaves an existing one alone:

   ```bash
   test -e .env || (umask 077; sed \
     -e "s|^DOCKER_APP_KEY=.*|DOCKER_APP_KEY=base64:$(openssl rand -base64 32)|" \
     -e "s|^DOCKER_MYSQL_ROOT_PASSWORD=.*|DOCKER_MYSQL_ROOT_PASSWORD=$(openssl rand -hex 16)|" \
     -e "s|^DOCKER_DB_PASSWORD=.*|DOCKER_DB_PASSWORD=$(openssl rand -hex 16)|" \
     -e "s|^DOCKER_DB_TEST_PASSWORD=.*|DOCKER_DB_TEST_PASSWORD=$(openssl rand -hex 16)|" \
     .env.example > .env)
   ```

2. Build and start:

   ```bash
   docker compose up -d --build --wait
   ```

3. Create the tables and the [development accounts](../backend/README.md#development-accounts), in the container's database:

   ```bash
   docker compose exec api php artisan migrate --seed
   ```

4. Open `http://localhost:3000` and log in.

## Every day

| Purpose | Command |
|---|---|
| Start, and copy your edits into the containers as you save | `docker compose up --build --watch` (Ctrl+C stops it) |
| Start in the background, with the code as it is now | `docker compose up -d --build --wait` |
| Stop, keeping the data | `docker compose stop` |
| Restart everything | `docker compose stop`, then `docker compose up -d --wait` |
| Restart the API only | `docker compose restart api` |
| Remove the containers, keeping the data | `docker compose down` |
| Logs | `docker compose logs -f api web` |

`docker compose restart` without a service also works, but requests fail for a few seconds until MySQL is ready again.

## Migrations

| Purpose | Command |
|---|---|
| Apply new migrations (non-destructive) | `docker compose exec api php artisan migrate` |
| See which have run | `docker compose exec api php artisan migrate:status` |
| Seed the development accounts again | `docker compose exec api php artisan db:seed` |

Without `--watch`, a new migration file is in the container only after `docker compose up -d --build --wait`.

`migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` and `db:wipe` are refused here too. The only way to start
over is to delete the containers' database. This cannot be undone:

```bash
docker compose down --volumes
```

Then repeat the first run from step 2.

## Tests

| Purpose | Command |
|---|---|
| Backend tests | `docker compose run --rm --build test` |
| Backend format | `docker compose run --rm --build test vendor/bin/pint --test` |
| Frontend lint | `docker compose run --rm --build --no-deps web npm run lint` |
| Frontend types | `docker compose run --rm --build --no-deps web npm run typecheck` |
| Frontend unit tests | `docker compose run --rm --build --no-deps web npm test` |
| Frontend production build | `docker compose run --rm --build --no-deps web npm run build` |

The `test` container knows only the password of `procurement_test`, an account that reaches no other database, and
[the guard](../backend/README.md#testing) checks the live connection before any test, as it does without Docker. Run the
tests there, not with `docker compose exec api php artisan test`: the `api` container does not have that password, so every
database test fails there.

The Playwright tests do not run in the containers. They start their own API and frontend and still need PHP, Node.js
and MySQL on your computer ([frontend README](../frontend/README.md#browser-tests-playwright)).

## What this shows, and what it does not

It shows that the project runs from a clean checkout with the versions CI uses: PHP 8.4, Node.js 24 and MySQL 8.4. It also shows
that login, cookies and CSRF work between two `localhost` ports, and that the test database rules hold on that server.

It says nothing about a production deployment. Still open are:

- HTTPS, `Secure` cookies and real domains; [the frontend README](../frontend/README.md#production-domains-required-for-login-to-work)
  lists what login needs there;
- a real web server: `php artisan serve` handles one request at a time, and `next dev` is not the production build;
- production images: these contain development dependencies and run with debug mode on;
- secrets management, backups, upgrades, monitoring, load, and creating real users.
