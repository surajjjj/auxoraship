# Put Auxoraship on a server

You need a Linux server (4 CPU, 8 GB memory and 80 GB disk are enough to begin), Docker with the compose plugin, and a domain that points to the server. Open ports 80 and 443.

```bash
git clone <your repository> auxoraship && cd auxoraship/deploy
./setup.sh ship.example.com     # makes .env and .env.db with new secrets
./deploy.sh                     # builds, prepares the database, starts everything
```

Open `https://ship.example.com`. The certificate is made by itself. Then:

1. Create your company account.
2. Give yourself the staff page: `./ax.sh auxoraship:platform-admin you@example.com`. Sign in again and turn on two-step sign-in.
3. If nobody else should sign up, set `SIGNUP_ENABLED=false` in `.env` and run `./deploy.sh` again. Invitations still work.
4. **Copy `.env` and `.env.db` to a password manager.** Without `CREDENTIAL_KEYS` and `APP_KEY` nobody can read the saved courier logins, not even from a backup.
5. For emails to buyers and invitations, fill in the `MAIL_` lines.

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
