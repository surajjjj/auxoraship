#!/bin/bash
# Puts a backup back: ./restore.sh db-2027-01-05-0215.dump.enc [files-2027-01-05-0215.tar.gz.enc]
# The site is off while it runs. The database from before is kept under a new name.
set -euo pipefail
cd "$(dirname "$0")"
dc() { docker compose --env-file .env --env-file .env.db "$@"; }
[ -f "backups/$(basename "${1:?Give the dump file, see ls backups}")" ] || { echo "backups/$1 is not there"; exit 1; }
trap 'dc up -d app worker scheduler' EXIT
dc stop app worker scheduler
dc run --rm --no-deps backup bash /backup.sh restore "$1"
if [ -n "${2:-}" ]; then dc run --rm --no-deps -T backup bash /backup.sh files "$2" | dc run --rm --no-deps -T --user root --entrypoint sh app -c 'tar -xzf - -C storage/app && chown -R www-data:www-data storage/app'; fi
