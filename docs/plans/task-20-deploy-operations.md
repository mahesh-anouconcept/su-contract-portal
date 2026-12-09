# Task 20: Deploy and operations

**Goal:** a safe, repeatable release to cPanel, backups that are tested, health alerts that reach the super admin, and a rehearsed go-live with a rollback. Live by 10 January 2027.

**Who uses it:** the lead and the super admin. Clients see only a site that stays up.

**Packages (approved):** `spatie/laravel-backup`, `spatie/laravel-health`. Load test: k6 (free, open source, not a PHP package; it runs on the owner's Mac, never on the server).

## Release script (AGENTS.md)

Run by hand in order, never `composer setup` or `key:generate`:
1. Take a backup or Neon branch first.
2. `composer install --no-dev --optimize-autoloader`
3. `php artisan migrate --force`
4. `php artisan config:cache route:cache view:cache event:cache`
5. `php artisan queue:restart`

Held in the repo as `docs/runbooks/release.md`, with the rollback steps. Production sets `APP_DEBUG=false` and `BOOST_ENABLED=false`. The domain points at `public/`; `.env` and `storage/` stay outside the web root.

## Cron, no workers

- `* * * * * php artisan schedule:run`.
- The schedule runs `queue:work --stop-when-empty --max-time=50` with `withoutOverlapping()`. The job timeout stays below the queue's `retry_after`.
- Also scheduled: the Stripe sweep and refund sender (14), backups, health checks.

## Backups

- `spatie/laravel-backup`: database and files (logos, images, invoices), nightly, kept 30 daily and 12 monthly.
- A second copy goes to **Cloudflare R2** (S3-compatible disk). R2 keys live in `.env`.
- Backup success and failure emails the super admin. Backups are encrypted.
- **Restore drill:** one full restore to a scratch environment before go-live, then monthly. Written runbook with who, steps and time.

## Health and alerts

- `spatie/laravel-health` checks: cron ran (schedule heartbeat), queue backlog, failed jobs, disk space, database connection, backup age.
- A failed check emails the super admin. A staff "System status" page shows the results (super admin only).

## Staging and go-live

- **Staging:** a second cPanel site and database, test Stripe keys, a mail log driver, synthetic data only.
- **Rehearsal (by 7 January):** deploy to staging with the release script, run an order end to end, then **roll back** (restore the backup, previous release) and time it.
- **Load test:** k6 against staging, a realistic mix (browse, cart, checkout with Stripe test mode) at the expected peak plus margin. Pass bars are set before the run (for example the 95th percentile under 2 seconds, no errors). Never against production.
- **Go-live:** 9 January, live Stripe keys set by the owner, backup taken first, then the release script.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| Cron stops and nobody notices | Heartbeat check; an external uptime ping (free service, owner choice) |
| A backup is bad | Monthly restore drill; the backup package's own checks |
| Backup holds customer data in a bad place | R2 bucket private; encrypted archives; keys outside the repo |
| A migration breaks production | Backup first, rehearsal on staging, a written rollback |
| Dev tools or debug mode reach production | `--no-dev`, `APP_DEBUG=false`, `BOOST_ENABLED=false`, a release check script that fails if set otherwise |
| Shared hosting too slow or limited (no CLI, short limits) | Confirm hosting before 20 December; the load test proves it |

## Tests

- A scheduled-tasks test lists every expected schedule entry and overlap rule.
- The health page and checks are visible to the super admin only. **Must be refused:** every other staff role and every client role (403 or 404).
- A failing check sends the alert mail (fake mailer). A backup failure alerts.
- No contract data is involved in these screens, so no two-client test; the backup config test proves R2 and the local disk are both used.
- The release check fails if `APP_DEBUG` is true or dev packages are present.

## Depends on

- 17 (alert mail), 14 (sweeps), everything else for the rehearsal.

## Owner actions

- **cPanel access and details by 20 December:** PHP version (needs 8.3+), cron support, shared hosting or own server, SSH, database (Neon or MySQL).
- **Mail settings** (the open question from task 17) by 28 December.
- **Cloudflare R2 account and keys** by 28 December.
- Live Stripe keys on 9 January.

## Revision 1 (interim plan review, accepted)

1. **Backups never contain secrets:**
   - File backups include **only** the media and invoice folders in storage. `.env` and the code are excluded explicitly.
   - A test checks the backup configuration.
   - R2 keys are **write-only**, with bucket versioning or object lock, so someone who takes over the server can't delete the backups.
2. **Database dumps:** the hosting check (by 20 December) confirms a `pg_dump` matching Neon's PostgreSQL major version. If there isn't one, Neon's own branches and point-in-time restore are the database backup, and `spatie/laravel-backup` covers files only.
3. **The release script gains:**
   - `php artisan down` before `migrate`, and `up` after the caches are rebuilt;
   - clearing `bootstrap/cache` before `migrate`.
4. **The restore drill's copy of real data** runs in a locked-down environment. It is destroyed afterwards, and Boost is never pointed at it.
