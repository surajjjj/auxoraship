#!/bin/bash
# Makes the roles and the empty test database, loads the tables and writes backend/.env. Needs PGHOST, PGUSER and PGPASSWORD of an administrator.
set -euo pipefail
cd "$(dirname "$0")/.."
psql -d postgres -v ON_ERROR_STOP=1 <<'SQL'
create role auxoraship_app nologin;
create role auxoraship_owner login password 'owner_dev' createrole;
create role auxoraship_web login password 'web_dev' in role auxoraship_app;
create database auxoraship_test owner auxoraship_owner;
create database auxoraship owner auxoraship_owner;
SQL
for d in auxoraship auxoraship_test; do psql -d $d -c 'alter schema public owner to auxoraship_owner'; done
sed -e 's/^DB_PASSWORD=.*/DB_PASSWORD=web_dev/' -e 's/^DB_OWNER_PASSWORD=.*/DB_OWNER_PASSWORD=owner_dev/' -e "s|^CREDENTIAL_KEYS=.*|CREDENTIAL_KEYS=k1:$(openssl rand -base64 32)|" -e "s|^HASH_KEY=.*|HASH_KEY=$(openssl rand -hex 16)|" .env.example > .env
php artisan key:generate --force
for d in auxoraship auxoraship_test; do DB_DATABASE=$d php artisan migrate --database=owner --force; DB_DATABASE=$d php artisan auxoraship:setup; done
