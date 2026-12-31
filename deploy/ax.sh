#!/bin/bash
# Runs an artisan command as the owner, for example: ./ax.sh auxoraship:platform-admin you@example.com
set -euo pipefail
cd "$(dirname "$0")"
exec docker compose --env-file .env --env-file .env.db run --rm migrate php artisan "$@"
