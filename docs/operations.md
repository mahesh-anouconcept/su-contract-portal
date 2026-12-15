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
   - At the end it runs `artisan down` with the old code. If that fails, the script stops. Fix it before the code changes.
1. Put the new code on the server (git pull or upload).
2. Run `BACKUP_CONFIRMED=1 bash scripts/release.sh`.
3. Set `PHP=` and `COMPOSER=` if the host needs full paths.

The full run does these steps in order:
1. Refuse unless `BACKUP_CONFIRMED=1`.
2. `artisan down` again (a repeat; it never fails the run).
3. Clear `bootstrap/cache`.
4. `composer install --no-dev --optimize-autoloader`.
5. `ops:check-backup-plan`, then `migrate --force`.
6. `staff:seed-roles` (new staff permissions reach `super_admin` only after this step).
7. `config:cache route:cache view:cache event:cache`.
8. `ops:check-production` (fails on debug, Boost, an empty `BACKUP_ARCHIVE_PASSWORD`, or dev packages).
9. `queue:restart`.
10. `artisan up`.

After any change to `app/Features/*.php`, run `config:cache` again, because the Shield exclusions are fixed when the config is cached. The release script already does this.

If a step fails, the site stays in maintenance mode. Fix the cause. Run step 2 again.

Production `.env` must hold `APP_ENV=production`, `APP_DEBUG=false`, `BOOST_ENABLED=false`. The domain points at `public/`. `.env` and `storage/` stay outside the web root.

### Rollback

1. Run `php artisan down`.
2. Restore the previous code.
3. Run `composer install --no-dev --optimize-autoloader`.
4. Restore the database from the pre-release backup or Neon branch if the migration changed data.
5. Rebuild the caches. Run `queue:restart`. Run `php artisan up`.

## 3. Backups

- Nightly 01:00: `backup:run`. Files: media (`storage/app/public`), invoices (`storage/app/private/invoices`) and contract logos (`storage/app/private/brand`) only. `.env` and the code are never included.
- Database: dumped when `BACKUP_DATABASE_CONNECTION` is set and `pg_dump` matches Neon's major version. Otherwise Neon branches and point-in-time restore are the database backup.
- Archives are encrypted with `BACKUP_ARCHIVE_PASSWORD`. Keep that password outside the server too.
- Copies go to the local disk. Set `BACKUP_DISKS=local,r2` once `league/flysystem-aws-s3-v3` is installed, to add Cloudflare R2.
- R2 token: **Object Read & Write, limited to the one bucket**. R2 has no write-only token, and backups need to list.
  - Protect against deletion with an R2 **bucket lock rule** (retention of at least 30 days).
  - `backup:clean` and `backup:monitor` use the same disks as `backup:run`.
- Retention: all backups for 30 days (the R2 lock period, so cleanup never tries to delete a locked object), then monthly for 12 months. Age rules only.
- **No size cap.** `delete_oldest_backups_when_using_more_megabytes_than` is `null`. A size cap could delete archives younger than the 30-day R2 lock. With the age rules, `backup:clean` never touches an archive younger than 30 days.
- Sizing: expect about 30 daily plus 12 monthly archives. Multiply one archive's size by 42. `backup:monitor` warns above 10000 MB (`MaximumStorageInMegabytes` in `config/backup.php`). Raise it if the media grows.
- 01:30 `backup:clean`. 03:00 `backup:monitor` (max age 1 day). Backup and clean run at 01:00 and 01:30, before the 02:00-03:00 daylight-saving change in Sydney, so no run falls in the skipped hour.
- Failure and success emails go to every active super admin, sent at once.

## 4. Health and alerts

- `health:check` runs every five minutes. Checks: cron heartbeat, queue backlog, failed jobs, disk, database, debug mode.
- A failed check emails every active super admin immediately (not queued). Repeat alerts wait 30 minutes.
- If no active super admin exists, mail goes to `OPS_ALERT_EMAIL`.
- **If cron stops, the app cannot email.** Point `SCHEDULE_HEARTBEAT_URL` in `.env` at a dead-man's-switch (heartbeat monitoring) service. Choose any free one. The app pings the URL each time the cron heartbeat check passes. The service emails the owner when pings stop. Set the service's grace period to about 10 minutes.
- Also add an external uptime ping (free service, the owner chooses one).

## 5. Restore drill

Run once before go-live, then monthly. Who: the lead and the super admin. Time it.

1. Make a locked-down scratch environment (private, no public URL, no Boost).
2. Copy the latest backup archive there. Install `7z` (p7zip, `p7zip-full`). Stock `unzip` cannot open AES-256 archives. Extract it:
   ```
   7z x -p"$BACKUP_ARCHIVE_PASSWORD" -o./restore-scratch su-portal-backup.zip
   ```
   Type the password at the prompt (`7z x archive.zip`) if you do not want it in shell history.
3. Restore the files. Copy `restore-scratch/**/storage/app/public` and `.../private/invoices` and `.../private/brand` into the scratch project's `storage/app/`.
4. Restore the database. The dump is in `restore-scratch/db-dumps/`. A plain-SQL dump (the one file in that folder) restores with `psql`. If the file is a custom-format dump, use `pg_restore`. Check with `file`.
   - Use Neon's **direct** host (no `-pooler` in the name), from Neon's connection details with "Connection pooling" turned off. The pooler breaks `pg_dump` and restore.
   - Use the owner role that created the schema, not a read-only role. Restore into a new scratch branch or an empty database, never production.
   ```
   psql "postgresql://OWNER_ROLE:PASSWORD@ep-xxxx.REGION.aws.neon.tech/DBNAME?sslmode=require" \
        --single-transaction -v ON_ERROR_STOP=1 -f restore-scratch/db-dumps/DUMPFILE
   # custom format instead:
   pg_restore --no-owner --no-privileges --exit-on-error \
        -d "postgresql://OWNER_ROLE:PASSWORD@ep-xxxx.REGION.aws.neon.tech/DBNAME?sslmode=require" restore-scratch/db-dumps/DUMPFILE
   ```
5. Check the restore:
   - Run `php artisan migrate:status`. Every migration shows Ran.
   - Run `psql "<same URL>" -c "select count(*) from lunar_orders; select count(*) from audits;"`. Compare with the live counts.
   - Run `php artisan audit:verify`. Open the portal. Check an order and a logo.
6. Record the time taken and any problem.
7. Destroy the scratch environment and every copy of the data. Never point Boost at it.

## 6. Load test

- Script outline: `tests/load/checkout.k6.js`. k6 runs on the owner's Mac.
- Run it against staging only. Staging uses Stripe test mode and synthetic data.
- Set pass bars before the run (95th percentile under 2 s, errors under 1%).

## 7. Owner actions

- By 20 December: cPanel details (PHP 8.3+, cron, SSH, shared or own server), `pg_dump` availability matching Neon's version, `pcntl` extension (queue timeouts need it), Neon plan (branch and restore window).
- By 28 December: mail settings, Cloudflare R2 account, bucket, one-bucket Read & Write token and bucket lock rule (`R2_*`), `BACKUP_ARCHIVE_PASSWORD`.
- 9 January: live Stripe keys.
