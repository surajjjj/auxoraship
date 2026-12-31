#!/bin/bash
# Makes deploy/.env with fresh secrets. Use: ./setup.sh ship.example.com
# On a server that already runs other sites: ./setup.sh ship.example.com --behind 8090
# Auxoraship then listens only on this machine, and the web server that is there (nginx, CloudPanel) passes visitors on.
set -euo pipefail
cd "$(dirname "$0")"
domain=${1:?Give the domain, for example: ./setup.sh ship.example.com}
[ -e .env ] && { echo ".env exists already. It holds the keys of your data, so it is not replaced."; exit 1; }
s() { openssl rand -hex 24; }; k() { openssl rand -base64 32; }
site=$domain http=80 https=443 front=127.0.0.1/32
if [ "${2:-}" = --behind ]; then
  port=${3:?Give a free port, for example 8090}
  site=:80 http=127.0.0.1:$port https=127.0.0.1:$((port + 1)) front="172.16.0.0/12 192.168.0.0/16 10.0.0.0/8"
fi
# A small server, or one with other sites, keeps memory free for them.
mem=$(awk '/MemTotal/ {print int($2 / 1048576)}' /proc/meminfo 2>/dev/null || echo 8)
if [ "$mem" -lt 7 ]; then buffers=192MB cache=640MB; else buffers=512MB cache=1536MB; fi
umask 077
cat > .env <<EOF
# Keep a copy of this file in a password manager. Without CREDENTIAL_KEYS and APP_KEY the saved courier logins cannot be read.
SITE_ADDRESS=$site
HTTP_PORT=$http
HTTPS_PORT=$https
FRONT_PROXY="$front"
DB_SHARED_BUFFERS=$buffers
DB_CACHE=$cache
APP_NAME=Auxoraship
APP_ENV=production
APP_DEBUG=false
APP_URL=https://$domain
PANEL_URL=https://$domain
PUBLIC_API_URL=https://$domain
APP_KEY=base64:$(k)
CREDENTIAL_KEYS=k1:$(k)
HASH_KEY=$(k)

DB_CONNECTION=pgsql
DB_HOST=db
DB_PORT=5432
DB_DATABASE=auxoraship
DB_USERNAME=auxoraship_web
DB_PASSWORD=$(s)

SESSION_DRIVER=database
SESSION_LIFETIME=480
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PASSWORD=$(s)
TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16
LOG_CHANNEL=stderr
LOG_LEVEL=info

# Files on this server. For S3 or Cloudflare R2 write s3 and fill in the AWS_ lines.
FILESYSTEM_DISK=local
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=ap-south-1
AWS_BUCKET=
AWS_ENDPOINT=

# "log" means that no email goes out. For real mail write smtp and fill in the rest.
MAIL_MAILER=log
MAIL_HOST=
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=no-reply@$domain
MAIL_FROM_NAME=Auxoraship

# Closed: only you make companies, with ./ax.sh auxoraship:company. Write true to let anyone sign up.
SIGNUP_ENABLED=false
TEST_COURIER_ENABLED=true
ALLOW_PRIVATE_URLS=false
BACKUP_DAYS=14
EOF
cat > .env.db <<EOF
# Only the database and the migration use these. They stay out of the running app.
DB_OWNER_PASSWORD=$(s)
DB_ADMIN_PASSWORD=$(s)
# Backups are encrypted with this. Without it nobody can read them, you neither.
BACKUP_KEY=$(s)
EOF
echo "Made .env and .env.db for $domain. Next: ./deploy.sh"
