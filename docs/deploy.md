# Put Auxoraship on a server

You need a Linux server (4 CPU, 8 GB memory and 80 GB disk are enough to begin), Docker with the compose plugin, and a domain that points to the server. Open ports 80 and 443.

```bash
git clone <your repository> auxoraship && cd auxoraship/deploy
./setup.sh ship.example.com     # makes .env and .env.db with new secrets
./deploy.sh                     # builds, prepares the database, starts everything
```

`https://ship.example.com` shows the landing page with **Sign in**. The certificate is made by itself. Then:

1. Make your company and your login: `./ax.sh auxoraship:company "Your company" you@example.com --staff`. It prints a link that works for one hour. Choose your password there, sign in, and turn on two-step sign-in.
2. Sign-up is closed, so nobody else can make a company here. Your team joins by invitation. To let anyone sign up, set `SIGNUP_ENABLED=true` in `.env` and run `./deploy.sh` again.
3. Open Platform, Server health, and write who gets told when something is wrong.
4. **Copy `.env` and `.env.db` to a password manager.** Without `CREDENTIAL_KEYS` and `APP_KEY` nobody can read the saved courier logins, not even from a backup.
5. For emails to buyers and invitations, fill in the `MAIL_` lines.

## On a server with CloudPanel

CloudPanel already owns ports 80 and 443, so Auxoraship becomes one more site there. `tools/pack.sh auxoraship-install.sh` makes one file. Point the address to the server in your DNS, copy the file to the server, and run it as root:

```bash
bash auxoraship-install.sh auxoraship.example.com you@example.com "Your company"
```

It asks before it installs Docker, puts everything in `/opt/auxoraship`, listens only on this machine (port 8090 or the next free one), adds a reverse proxy site in CloudPanel and gets its certificate. It stops without a change when the address is already another site. To update, run a newer file with the same address.

With another web server in front, use `./setup.sh ship.example.com --behind 8090` and pass visitors on to `http://127.0.0.1:8090` with the usual `Host`, `X-Forwarded-For` and `X-Forwarded-Proto` headers.

## New version

`git pull && ./deploy.sh`. It makes a backup first, then updates the database, then starts the new version.

## One-click connect

1. Make yourself platform administrator: `php artisan auxoraship:platform-admin you@example.com`, and turn on two-step sign-in.
2. Open Platform, One-click setup. Copy the return address, which is `PANEL_URL` with `/connect/callback`.
3. Register one app at Shopify, Amazon, Flipkart, Wix and BigCommerce. Each card lists the steps and links the official document. Shopify and Amazon review apps that other companies use, so start early.
4. Type the ID and secret into the card. They are encrypted and never shown again.

WooCommerce needs none of this. Its stores must be able to reach `PUBLIC_API_URL` over https.

## What runs

| Service | Work |
|---|---|
| proxy | Caddy: HTTPS, sends `/v1 /panel /hooks /files /public` to Laravel and the rest to the panel |
| web | the panel |
| app | Laravel (PHP-FPM) |
| worker | Horizon: bookings, imports, webhooks, syncs, automation |
| scheduler | tracking every 5 minutes, money checks at night |
| db, redis | PostgreSQL 16, Redis (queues are written to disk) |
| backup | database and files every night at 02:15 |

The running app logs in to the database as `auxoraship_web`, which cannot change tables and sees one company at a time. Only `migrate` gets the owner login.

## Growing

- Move PostgreSQL and Redis to managed services first: change `DB_HOST` and `REDIS_HOST`.
- Then more workers: `docker compose up -d --scale worker=3`. The scheduler stays at one.
- With more than one app server, set `FILESYSTEM_DISK=s3` so that all servers see the same files.

## Settings (`.env`)

| Name | Meaning |
|---|---|
| `SITE_ADDRESS` | domain that Caddy serves |
| `APP_URL`, `PANEL_URL`, `PUBLIC_API_URL` | address of the site; used in links and webhook addresses |
| `CREDENTIAL_KEYS` | `id:base64key` list for saved logins; the first one encrypts |
| `HASH_KEY` | finds a buyer by phone without storing the phone in the index. Never change it. |
| `SIGNUP_ENABLED` | anybody may create a company |
| `TEST_COURIER_ENABLED` | shows the test courier |
| `TRUSTED_PROXIES` | networks that may tell the visitor's address |
| `BACKUP_DAYS` | how long backups stay |
| `DB_SHARED_BUFFERS`, `DB_CACHE` | PostgreSQL memory; about 1/4 and 3/4 of the memory you give it |
