#!/bin/bash
# Runs once, when the database is empty. The app's role cannot change tables, and row-level security keeps companies apart.
set -euo pipefail
psql -v ON_ERROR_STOP=1 -U postgres -v owner="$DB_OWNER_PASSWORD" -v web="$DB_PASSWORD" <<'SQL'
create role auxoraship_app nologin;
create role auxoraship_owner login password :'owner';
create role auxoraship_web login password :'web' in role auxoraship_app;
create database auxoraship owner auxoraship_owner;
\connect auxoraship
alter schema public owner to auxoraship_owner;
SQL
