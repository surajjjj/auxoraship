#!/bin/bash
# Puts Auxoraship on a server that CloudPanel manages, as one more site. Run as root:
#   bash auxoraship-install.sh auxoraship.example.com you@example.com "Your company"
# Run it again with a newer file to update. Your data, .env and backups stay.
# It adds one CloudPanel site and one folder, /opt/auxoraship. Other sites, their ports and certificates are not touched.
set -euo pipefail
domain=${1:-} email=${2:-} company=${3:-}
to=${AUXORASHIP_DIR:-/opt/auxoraship}
say() { printf '\n== %s\n' "$*"; }
stop() { printf '\nSTOPPED: %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || stop "Run this as root."
[[ $domain =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || stop "Give the address in small letters, for example: bash $0 auxoraship.example.com you@example.com \"Your company\""
command -v clpctl >/dev/null || stop "CloudPanel is not on this server."
new=1; [ -f "$to/deploy/.env" ] && new=
if [ "$email" ]; then
  [[ $email =~ ^[^@\ ]+@[^@\ ]+\.[^@\ ]+$ ]] && [ "$company" ] || stop "Give your email and after it your company name."
fi
grep -qE '(x86_64|aarch64)' <<<"$(uname -m)" || stop "This processor is not supported."
[ "$(df -Pk "$(dirname "$to")" | awk 'NR==2 {print int($4 / 1048576)}')" -ge 15 ] || stop "At least 15 GB of free disk space is needed."
mem=$(awk '/MemTotal|SwapTotal/ {s += $2} END {print int(s / 1048576)}' /proc/meminfo)
[ "$mem" -ge 3 ] || stop "At least 4 GB of memory is needed. This server has about $mem GB."

vhost=/etc/nginx/sites-enabled/$domain.conf
if [ "$new" ]; then
  # An address that already serves something else is never taken over.
  if [ -e "$vhost" ] && ! grep -q 'proxy_pass' "$vhost"; then stop "$domain is already another site in CloudPanel. Nothing was changed."; fi
  port=
  busy=$(ss -Hltn | awk '{print $4}' | sed 's/.*://')
  if [ -e "$vhost" ]; then
    port=$(sed -nE 's#.*(http://127\.0\.0\.1:([0-9]+)).*#\2#p' "$vhost" | head -1)
    [ "$port" ] && ! grep -qx "$port" <<<"$busy" || stop "$domain already leads to another program. Nothing was changed."
  else
    for p in $(seq 8090 2 8190); do grep -qxE "$p|$((p + 1))" <<<"$busy" || { port=$p; break; }; done
    [ "$port" ] || stop "No free port was found between 8090 and 8190."
  fi
else
  # The address and the port of the first time stay.
  [ "$(sed -n 's#^APP_URL=https://##p' "$to/deploy/.env")" = "$domain" ] || stop "Auxoraship is installed here for another address. Nothing was changed."
  port=$(sed -n 's/^HTTP_PORT=127\.0\.0\.1://p' "$to/deploy/.env")
  [ "$port" ] || stop "Auxoraship on this server was not installed for CloudPanel. Nothing was changed."
fi

if ! docker compose version >/dev/null 2>&1; then
  command -v docker >/dev/null && stop "Docker is here, but without the compose plugin. Install docker-compose-plugin and run this again."
  say "Docker is missing. It comes from Docker's own package source."
  read -rp "Install Docker now? Other sites keep running. Write yes: " a </dev/tty
  [ "$a" = yes ] || stop "Docker is needed."
  . /etc/os-release
  case "$ID" in debian | ubuntu) ;; *) stop "Install Docker by hand on $ID, then run this again." ;; esac
  apt-get update -q && apt-get install -yq ca-certificates curl
  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL "https://download.docker.com/linux/$ID/gpg" -o /etc/apt/keyrings/docker.asc && chmod a+r /etc/apt/keyrings/docker.asc
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/$ID $VERSION_CODENAME stable" > /etc/apt/sources.list.d/docker.list
  apt-get update -q && apt-get install -yq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi

say "Copy the files to $to"
mkdir -p "$to"
from=$(mktemp -d); trap 'rm -rf "$from"' EXIT
sed '1,/^__FILES__$/d' "$0" | base64 -d | tar -xz -C "$from" || stop "This file is damaged. Download it again."
for d in backend web docs deploy; do
  mkdir -p "$to/$d"
  # Files of the last version go, except the settings and the backups.
  find "$to/$d" -mindepth 1 -maxdepth 1 ! -name .env ! -name .env.db ! -name backups -exec rm -rf {} +
  cp -a "$from/$d/." "$to/$d/"
done
cd "$to/deploy"
[ -z "$new" ] || ./setup.sh "$domain" --behind "$port"

say "Build and start. The first time this takes 5 to 15 minutes."
./deploy.sh
curl -fsS -o /dev/null "http://127.0.0.1:$port/up" || stop "The app does not answer on port $port. Look at: cd $to/deploy && docker compose --env-file .env --env-file .env.db logs app"

if [ ! -e "$vhost" ]; then
  say "Add the site to CloudPanel"
  user=auxoraship; n=1; while id "$user" >/dev/null 2>&1; do n=$((n + 1)); user=auxoraship$n; done
  clpctl site:add:reverse-proxy --domainName="$domain" --reverseProxyUrl="http://127.0.0.1:$port" --siteUser="$user" --siteUserPassword="$(openssl rand -hex 16)"
fi

# Also when an earlier try stopped halfway.
have=$(docker compose --env-file .env --env-file .env.db exec -T db psql -U postgres -d auxoraship -Atc 'select count(*) from tenants')
if [ "$have" = 0 ] && [ "$email" ] && [ "$company" ]; then
  say "Make your company"
  ./ax.sh auxoraship:company "$company" "$email" --staff
fi

works() { curl -fsS -m 20 -o /dev/null "https://$domain/up" 2>/dev/null; }
say "Certificate for $domain"
if works || { clpctl lets-encrypt:install:certificate --domainName="$domain" && works; }; then
  echo "READY: https://$domain"
else
  echo "The app runs, but https does not work yet. Point $domain to this server in your DNS, wait some minutes, then run:"
  echo "  clpctl lets-encrypt:install:certificate --domainName=$domain"
fi
[ "$have" != 0 ] || [ "$email" ] || echo "Make your company: cd $to/deploy && ./ax.sh auxoraship:company \"Your company\" you@example.com --staff"
echo "Keep a copy of $to/deploy/.env and .env.db in a password manager. Without them a backup cannot be read."
exit 0
__FILES__
