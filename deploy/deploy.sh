#!/bin/bash
# Builds the images, backs up, updates the database and starts everything. Safe to run again for each new version.
set -euo pipefail
cd "$(dirname "$0")"
[ -f .env ] && [ -f .env.db ] || { echo "Run ./setup.sh your-domain first."; exit 1; }
dc() { docker compose --env-file .env --env-file .env.db "$@"; }
mkdir -p backups
dc build
dc up -d --wait db redis
if [ -n "$(dc exec -T db psql -U postgres -d auxoraship -Atc "select to_regclass('public.orders')")" ]; then dc run --rm --no-deps backup bash /backup.sh once; fi
dc run --rm migrate
dc up -d --remove-orphans
dc up -d --no-deps --force-recreate proxy backup # they read a changed Caddyfile and backup.sh
for i in $(seq 40); do dc exec -T web node -e 'fetch("http://proxy/up",{redirect:"manual"}).then(r=>process.exit(r.status<400?0:1),()=>process.exit(1))' && dc exec -T app php artisan migrate:status --database=pgsql >/dev/null 2>&1 && ok=1 && break; sleep 2; done
dc ps --format 'table {{.Service}}\t{{.Status}}'
[ "${ok:-}" ] || { echo "The app does not answer. Look at: docker compose logs app"; exit 1; }
echo "Done. The first time, make your company: ./ax.sh auxoraship:company \"Your company\" you@example.com --staff"
