# Task 20 build notes

- Packages added: `spatie/laravel-backup` 10.x, `spatie/laravel-health` 1.x (owner-approved).
- `league/flysystem-aws-s3-v3`: the owner approved it (per the lead, 10 Dec 2026), but the install command was refused by the agent's permission system. The package is NOT installed. The lead must run `composer require league/flysystem-aws-s3-v3` (php83) before backups can copy to R2. The `r2` disk is already configured (`use_path_style_endpoint` true, `R2_ENDPOINT`, `R2_REGION`). Tests never contact R2.
- Backups hold only `storage/app/public` and `storage/app/private/invoices`. `.env` and the code are excluded.
- R2 token is Object Read & Write on one bucket (no write-only token exists). A bucket lock rule blocks deletion. Clean and monitor use the same disks as backup:run. `BACKUP_DISKS` defaults to `local`.
- Release is two runs: `release.sh backup` before the code changes, then `BACKUP_CONFIRMED=1 release.sh`. `ops:check-backup-plan` stops a release with no database backup unless `NEON_BRANCH_CONFIRMED=1`.
- `ops:check-production` also fails on an empty backup password.
- A separate backup-age health check is not added.
- Alerts reach active super admins (fallback `OPS_ALERT_EMAIL`). Notifications are not queued.
- `ops:check-production` fails on debug, Boost or dev packages. It always fails under test because dev packages exist there.
- Health results live in `health_check_result_history_items` (new migration).
- Not done here: staff "System status" page (plan item), no staging rehearsal.
