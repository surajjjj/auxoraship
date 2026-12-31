# Work on the code

Needs PHP 8.3 or newer (pdo_pgsql, redis, intl, gd, zip, bcmath), Composer, Node 22, PostgreSQL 16, Redis.

```bash
cd backend && composer install
PGHOST=localhost PGUSER=postgres PGPASSWORD=... tools/test-db.sh   # roles, both databases, .env
php artisan serve &  php artisan horizon &  php artisan schedule:work &
cd ../web && npm ci && npm run dev                                 # http://localhost:3000
python3 tools/demo.py http://localhost:8000 demo@example.com demo-password-1   # from the main folder
```

## Checks

| Check | Command |
|---|---|
| Backend tests (real PostgreSQL, no real courier) | `cd backend && vendor/bin/phpunit` |
| Style | `vendor/bin/pint` |
| Types and build of the panel | `cd web && npx tsc --noEmit && npm run build` |
| Every screen on desktop and phone | `node tests/smoke.cjs http://localhost:3000 demo@example.com demo-password-1` |
| New company from sign-up to delivery | `node tests/journey.cjs http://localhost:3000` |
| Daily work, money and returns | `node tests/journey2.cjs http://localhost:3000 demo@example.com demo-password-1` |
| API against `docs/openapi.yaml` | `python3 tools/contract.py http://localhost:8000 demo@example.com demo-password-1` |

The browser checks need `npm i -g playwright` and Chrome (`CHROME=/path`).

PHP 8.3.6 can crash in tests when a job throws inside the sync queue. That is a bug of that PHP version. The Docker image uses a newer PHP.

## How it is built

- `backend/app/Modules/<Area>` holds the work of one area, its controllers are in `Http/`. Tables have one model each in `app/Models`.
- `routes/api.php` is served twice: at `/v1` with an API key and at `/panel/v1` with the panel's session. `routes/panel.php` adds calls that only people need.
- `Tenancy::run($id, …)` chooses the company. PostgreSQL row-level security enforces it, so a forgotten `where` shows nothing instead of someone else's data.
- Every change writes an event to `outbox_events` in the same transaction. Webhooks, automation and store syncs read from there, so none is lost.
- Money is whole paise, weight is grams, size is millimetres, time is UTC.
- Tables: `database/schema/001_auxoraship.sql` and `002_runtime.sql`. New changes go into new migrations. Run them with `php artisan migrate --database=owner`, then `php artisan auxoraship:setup`.
- In `web/`, `src/screens` has the pages, `src/ui` the shared parts, `src/lib/api.ts` the calls. A change refreshes every open list.

Pincodes come from the All India Pincode Directory of India Post on data.gov.in, under the Government Open Data License – India (GODL-India).
