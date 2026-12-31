# Run it day to day

Commands are for `deploy/`. Write `docker compose --env-file .env --env-file .env.db` where this page says `dc`.

## Is it healthy?

- **Platform, Server health** shows the worker, waiting work, failed jobs, disk space and the last backup. The server checks them every five minutes. Write there who gets an email or a chat message when something is wrong. Email needs the `MAIL_` lines in `.env`.
- **A server that is down cannot warn you.** On the same page, paste the ping address of an outside uptime service. It is called every five minutes while all is well, and that service warns you when the calls stop.
- `GET /up` answers 200 when Laravel works. Let a monitor (for example Uptime Kuma) call it each minute.
- `dc ps` shows every service. `dc logs -f worker` shows the background work.
- In the panel: Overview shows broken connections, unclear bookings and late answers. Settings, API and connections shows each call to a courier and its answer.
- Staff see all companies with failing connections under Companies.

| Sign | Look at |
|---|---|
| Bookings stay "booking" | `dc logs worker`; `./ax.sh horizon:status` |
| Many "check with the courier" | the courier was slow or down; use "Ask the courier again" in the shipment |
| Tracking is old | `dc logs scheduler`; the connection's calls in the panel |
| Webhooks do not arrive | Settings, Webhooks, Deliveries: answer and tries. After 8 tries a message stops and can be sent again. |

## Backup

Every night `backup` writes `db-….dump.enc` and `files-….tar.gz.enc` to `deploy/backups/`, encrypted with `BACKUP_KEY` from `.env.db`, and checks that the dump can be read. **Copy that folder to another place each day**, for example `rclone copy backups remote:auxoraship`. A backup on the same server does not help when the server is lost.

- Now: `dc exec backup bash /backup.sh once`
- Put back: `./restore.sh db-2027-01-05-0215.dump.enc files-2027-01-05-0215.tar.gz.enc`. The site is off for that time. The old database is kept under a new name.
- New server after a loss: install, copy `.env` and `.env.db` back, `./deploy.sh`, copy the backups in, `./restore.sh …`.
- You can lose at most one day this way. For less, use managed PostgreSQL with point-in-time recovery.
- Try a restore on a second machine every three months.

## Change keys

- **Saved logins:** make a key with `openssl rand -base64 32`, put it first: `CREDENTIAL_KEYS=k2:NEW,k1:OLD`, run `./deploy.sh`, then `./ax.sh auxoraship:rewrap`. After that remove `k1`. Old backups still need it, so keep it in the password manager.
- **API keys and webhook secrets:** in the panel. An old webhook secret works 24 more hours.
- **Database password:** `alter role auxoraship_web password '…'`, then `.env` and `./deploy.sh`.

## Old data

- Expired reports, uploads and keys are removed every night.
- Technical logs of courier calls: `./ax.sh auxoraship:retain --days=90`. Calls that prove a booking stay.
- A buyer who asks for deletion: Settings, Privacy. Invoices and amounts stay because of tax law.

## Speed

Measured on 4 CPU cores that also ran the database and the test, with 100,000 orders, 68,000 shipments and 182,000 scans in one company: lists 0.05 to 0.16 s, search 0.12 to 0.18 s, overview 0.24 s for 30 days. With 24 users who click without a pause: 36 calls each second, 95% under 0.9 s. To repeat it on a copy of the database: `tools/load-data.sql`, then `tools/speed.py`.
