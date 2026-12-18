#!/usr/bin/env bash
# Runs ON THE HOSTINGER SERVER after GitHub Actions has uploaded the new code.
#   bash deploy/remote-deploy.sh /home/USERNAME/shaheen-app
# Optional env: PUBLIC_HTML_PATH=/home/USERNAME/public_html   (option B only)
#               PHP_BIN=php
#
# If any step fails the site stays in maintenance mode, so visitors never see a
# half-updated app. Fix the problem, then re-run the deploy (or `php artisan up`).
set -euo pipefail

APP="${1:?Usage: remote-deploy.sh /path/to/shaheen-app}"
PHP="${PHP_BIN:-php}"
cd "$APP"

if [ ! -f .env ]; then
    echo "ERROR: $APP/.env is missing. Do the first-time setup in deploy/README.md (steps 4-6) first." >&2
    exit 1
fi

echo "→ Making sure storage folders exist"
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs bootstrap/cache

# Only the file-based config cache first: the app cache lives in the database,
# and on a first deploy its table doesn't exist until migrate has run.
echo "→ Clearing the config cache"
"$PHP" artisan config:clear

echo "→ Migrating the database"
"$PHP" artisan migrate --force

echo "→ Clearing old caches"
"$PHP" artisan optimize:clear

echo "→ Adding any new permissions"
"$PHP" artisan db:seed --class=PermissionSeeder --force

# Hostinger disables exec(), which `artisan storage:link` may need, so link by hand.
[ -L public/storage ] || ln -s "$(pwd)/storage/app/public" public/storage

if [ -n "${PUBLIC_HTML_PATH:-}" ]; then
    echo "→ Option B: copying public/ to $PUBLIC_HTML_PATH"
    rsync -a --exclude 'index.php' --exclude 'storage' --exclude 'hot' public/ "$PUBLIC_HTML_PATH/"
    rsync -a --delete public/build/ "$PUBLIC_HTML_PATH/build/"   # drop old hashed assets
    cp deploy/public_html/index.php "$PUBLIC_HTML_PATH/index.php"
    [ -e "$PUBLIC_HTML_PATH/storage" ] || ln -s "$APP/storage/app/public" "$PUBLIC_HTML_PATH/storage"
fi

echo "→ Caching config, routes and views"
"$PHP" artisan optimize

# Emails queued before the deploy are picked up by the cron's queue:work on its next run.
"$PHP" artisan queue:restart

"$PHP" artisan up
echo "✓ Deployed $(date '+%Y-%m-%d %H:%M:%S')"
