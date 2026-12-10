# Operations runbook

Hosting is cPanel. Cron runs the schedule. No long-running workers exist.

## 1. cPanel cron

Add one cron line. Run it every minute.

```
* * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home/USER/portal/artisan schedule:run >> /dev/null 2>&1
```

- Replace the PHP path and project path with the host's real values.
- The schedule (`routes/console.php`) runs the queue, the heartbeat, health checks, backups and pruning.
- Queue: `queue:work --stop-when-empty --max-time=50 --timeout=60`, no overlap. The job timeout (60 s) stays below `retry_after` (90 s).
- Times are Australia/Sydney.

## 2. Release

Two runs, in this order. Run them over SSH from the project root.

0. **Before the code changes** (old code, old `vendor/`): `bash scripts/release.sh backup`.
   - It stops unless a database dump is configured, or a Neon branch is taken and `NEON_BRANCH_CONFIRMED=1` is set.
1. Put the new code on the server (git pull or upload).
2. Run `BACKUP_CONFIRMED=1 bash scripts/release.sh`.
3. Set `PHP=` and `COMPOSER=` if the host needs full paths.

The full run does these steps in order:
1. Refuse unless `BACKUP_CONFIRMED=1`.
2. `artisan down`.
3. Clear `bootstrap/cache`.
4. `composer install --no-dev --optimize-autoloader`.
5. `ops:check-backup-plan`, then `migrate --force`.
6. `config:cache route:cache view:cache event:cache`.
7. `ops:check-production` (fails on debug, Boost, an empty `BACKUP_ARCHIVE_PASSWORD`, or dev packages).
8. `queue:restart`.
9. `artisan up`.

If a step fails, the site stays in maintenance mode. Fix the cause. Run step 2 again.

Production `.env` must hold `APP_ENV=production`, `APP_DEBUG=false`, `BOOST_ENABLED=false`. The domain points at `public/`. `.env` and `storage/` stay outside the web root.

### Rollback

1. Run `php artisan down`.
2. Restore the previous code.
3. Run `composer install --no-dev --optimize-autoloader`.
4. Restore the database from the pre-release backup or Neon branch if the migration changed data.
5. Rebuild the caches. Run `queue:restart`. Run `php artisan up`.

## 3. Backups

- Nightly 02:00: `backup:run`. Files: media (`storage/app/public`) and invoices (`storage/app/private/invoices`) only. `.env` and the code are never included.
- Database: dumped when `BACKUP_DATABASE_CONNECTION` is set and `pg_dump` matches Neon's major version. Otherwise Neon branches and point-in-time restore are the database backup.
- Archives are encrypted with `BACKUP_ARCHIVE_PASSWORD`. Keep that password outside the server too.
- Copies go to the local disk. Set `BACKUP_DISKS=local,r2` once `league/flysystem-aws-s3-v3` is installed, to add Cloudflare R2.
- R2 token: **Object Read & Write, limited to the one bucket**. R2 has no write-only token, and backups need to list.
  - Protect against deletion with an R2 **bucket lock rule** (retention of at least 30 days).
  - `backup:clean` and `backup:monitor` use the same disks as `backup:run`.
- Retention: 30 daily, 12 monthly.
- 02:45 `backup:clean`. 03:00 `backup:monitor` (max age 1 day).
- Failure and success emails go to every active super admin, sent at once.

## 4. Health and alerts

- `health:check` runs every five minutes. Checks: cron heartbeat, queue backlog, failed jobs, disk, database, debug mode.
- A failed check emails every active super admin immediately (not queued). Repeat alerts wait 30 minutes.
- If no active super admin exists, mail goes to `OPS_ALERT_EMAIL`.
- Also add an external uptime ping (free service, the owner chooses one).

## 5. Restore drill

Run once before go-live, then monthly. Who: the lead and the super admin. Time it.

1. Make a locked-down scratch environment (private, no public URL, no Boost).
2. Copy the latest backup archive there. Decrypt it with the archive password.
3. Restore the files. Restore the database from the dump or a Neon branch.
4. Run `php artisan migrate:status` and open the portal. Check an order and a logo.
5. Record the time taken and any problem.
6. Destroy the scratch environment and every copy of the data. Never point Boost at it.

## 6. Load test

- Script outline: `tests/load/checkout.k6.js`. k6 runs on the owner's Mac.
- Run it against staging only. Staging uses Stripe test mode and synthetic data.
- Set pass bars before the run (95th percentile under 2 s, errors under 1%).

## 7. Owner actions

- By 20 December: cPanel details (PHP 8.3+, cron, SSH, shared or own server), `pg_dump` availability matching Neon's version, `pcntl` extension (queue timeouts need it), Neon plan (branch and restore window).
- By 28 December: mail settings, Cloudflare R2 account, bucket, one-bucket Read & Write token and bucket lock rule (`R2_*`), `BACKUP_ARCHIVE_PASSWORD`.
- 9 January: live Stripe keys.
