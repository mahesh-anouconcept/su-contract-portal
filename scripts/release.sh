#!/usr/bin/env bash
#
# Production release for the Southern Uniforms contract portal (cPanel, no workers).
# Run by hand over SSH from the project root, after the new code is in place (git pull or upload).
#
#   PHP=/opt/cpanel/ea-php83/root/usr/bin/php COMPOSER=/usr/local/bin/composer bash scripts/release.sh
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

echo "== Release started $(date -u +%Y-%m-%dT%H:%M:%SZ) =="

# Refuse to run anywhere but production. The check also catches a missing .env.
if ! grep -qE '^APP_ENV=production' .env; then
    echo "Stop: APP_ENV is not production in .env." >&2
    exit 1
fi

# 1. Backup first. If this fails, nothing else runs.
#    Database: backup:run includes the dump when BACKUP_DATABASE_CONNECTION is set. Without a
#    matching pg_dump, take a Neon branch by hand before continuing (set SKIP_BACKUP=1 after that).
if [ "${SKIP_BACKUP:-0}" = "1" ]; then
    echo "-- Backup skipped (SKIP_BACKUP=1). Confirm a Neon branch exists."
else
    echo "-- 1. Backup"
    "$PHP" artisan backup:run --disable-notifications
fi

# 2. Maintenance mode on. "|| true" keeps the script repeatable when the site is already down.
echo "-- 2. Maintenance mode on"
"$PHP" artisan down --retry=60 || true

# 3. Clear cached bootstrap files. Cache files built with dev packages break artisan once they
#    are removed by --no-dev. Keeps .gitignore.
echo "-- 3. Clear bootstrap/cache"
find bootstrap/cache -type f ! -name '.gitignore' -delete

# 4. Install production dependencies only. This keeps Boost, Pest and Larastan off the server.
echo "-- 4. composer install --no-dev"
"$COMPOSER" install --no-dev --optimize-autoloader --no-interaction

# 5. Database migrations.
echo "-- 5. migrate"
"$PHP" artisan migrate --force

# 6. Rebuild the caches.
echo "-- 6. Caches"
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan view:cache
"$PHP" artisan event:cache

# 7. Gate: fails when APP_DEBUG is true, BOOST_ENABLED is on, or dev packages are present.
#    Runs after config:cache, so it checks the values the site will really use.
echo "-- 7. Production safety check"
"$PHP" artisan ops:check-production

# 8. Tell any running queue worker to restart on its next loop (picks up the new code).
echo "-- 8. queue:restart"
"$PHP" artisan queue:restart

# 9. Maintenance mode off, last, after the caches are rebuilt and the check has passed.
echo "-- 9. Maintenance mode off"
"$PHP" artisan up

echo "== Release finished $(date -u +%Y-%m-%dT%H:%M:%SZ) =="
