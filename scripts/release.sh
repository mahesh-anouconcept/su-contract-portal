#!/usr/bin/env bash
#
# Production release for the Southern Uniforms contract portal (cPanel, no workers).
# Run by hand over SSH from the project root, after the new code is in place (git pull or upload).
#
# Two runs, in this order:
#   0. BEFORE the code changes (old code, old vendor/):   bash scripts/release.sh backup
#   1. Put the new code in place (git pull or upload), then:
#        BACKUP_CONFIRMED=1 bash scripts/release.sh
#
# Set PHP=/path/to/php83 and COMPOSER=/path/to/composer if the host needs full paths.
# With no database dump configured, a Neon branch must be taken by hand and NEON_BRANCH_CONFIRMED=1 set.
#
# Never run: composer setup, key:generate, or migrations by hand (AGENTS.md).
#
# Safe to run again after a failure: every step can repeat. If a step fails, the script stops and
# the site STAYS in maintenance mode, so visitors never see a half-migrated site. Fix the cause,
# then run the script again. Rollback steps are in docs/operations.md.

set -euo pipefail

PHP="${PHP:-php}"
COMPOSER="${COMPOSER:-composer}"

cd "$(dirname "$0")/.."

# Step 0: backup mode. Runs on the OLD code and OLD vendor/, so the backup tool is the one that is installed.
if [ "${1:-}" = "backup" ]; then
    echo "== Pre-release backup =="
    "$PHP" artisan ops:check-backup-plan   # stops unless a database dump is set up or NEON_BRANCH_CONFIRMED=1
    "$PHP" artisan backup:run --disable-notifications
    # Maintenance mode on now, with the OLD code, so the site is already down while the code is replaced.
    # No "|| true": if this fails, stop and fix it before the code changes.
    "$PHP" artisan down --retry=60
    echo "Backup done. The site is in maintenance mode. Now put the new code in place, then run: BACKUP_CONFIRMED=1 bash scripts/release.sh"
    exit 0
fi

echo "== Release started $(date -u +%Y-%m-%dT%H:%M:%SZ) =="

# Refuse to run anywhere but production. The check also catches a missing .env.
if ! grep -qE '^APP_ENV=production' .env; then
    echo "Stop: APP_ENV is not production in .env." >&2
    exit 1
fi

# 1. The backup must already exist (step 0 ran before the code changed).
if [ "${BACKUP_CONFIRMED:-0}" != "1" ]; then
    echo "Stop: take the backup first (bash scripts/release.sh backup), then set BACKUP_CONFIRMED=1." >&2
    exit 1
fi

# 2. Maintenance mode on again (a repeat of the "backup" run, with the new code). "|| true" keeps the script repeatable.
echo "-- 2. Maintenance mode on"
"$PHP" artisan down --retry=60 || true

# 3. Clear cached bootstrap files. Cache files built with dev packages break artisan once they
#    are removed by --no-dev. Keeps .gitignore.
echo "-- 3. Clear bootstrap/cache"
find bootstrap/cache -type f ! -name '.gitignore' -delete

# 4. Install production dependencies only. This keeps Boost, Pest and Larastan off the server.
echo "-- 4. composer install --no-dev"
"$COMPOSER" install --no-dev --optimize-autoloader --no-interaction

# 5. Never change the database without a database backup (a dump, or a confirmed Neon branch).
echo "-- 5. Backup plan check, migrate, then staff roles"
"$PHP" artisan ops:check-backup-plan
"$PHP" artisan migrate --force
"$PHP" artisan staff:seed-roles   # gives new staff permissions to super_admin

# 6. Rebuild the caches.
echo "-- 6. Caches"
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan view:cache
"$PHP" artisan event:cache

# 7. Gate: fails when APP_DEBUG is true, BOOST_ENABLED is on, backups are unencrypted, or dev
#    packages are present. Runs after config:cache, so it checks the values the site will really use.
echo "-- 7. Production safety check"
"$PHP" artisan ops:check-production

# 8. Tell any running queue worker to restart on its next loop (picks up the new code).
echo "-- 8. queue:restart"
"$PHP" artisan queue:restart

# 9. Maintenance mode off, last, after the caches are rebuilt and the check has passed.
echo "-- 9. Maintenance mode off"
"$PHP" artisan up

echo "== Release finished $(date -u +%Y-%m-%dT%H:%M:%SZ) =="
