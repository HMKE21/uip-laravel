#!/usr/bin/env bash
# Run on the server AFTER uploading / pulling the code:   bash deploy.sh
# Rebuilds every cache from what is actually installed, as the web user (so file permissions stay right).
set -euo pipefail
cd "$(dirname "$0")"
# web user = whoever runs the php-fpm workers (www-data on Ubuntu, apache on Amazon Linux); override with WEB_USER=...
WEB="${WEB_USER:-$(ps -eo user:32=,args= | awk '/php-fpm: pool/ && !/awk/ && $1!="root" {print $1; exit}')}"
[ -n "$WEB" ] && id "$WEB" >/dev/null 2>&1 || { echo "Could not detect the web user. Run: WEB_USER=<user> bash deploy.sh"; exit 1; }
echo "Web user: $WEB"
FPM="$(systemctl list-units --type=service --state=running --no-legend --plain | awk '$1 ~ /^php.*fpm.*\.service$/ {print $1; exit}')"
run() { sudo -u "$WEB" env COMPOSER_HOME=/tmp/composer "$@"; }

# 1) caches that came with the upload (or were built on another machine) are never trusted
sudo rm -f bootstrap/cache/*.php
sudo chown -R "$WEB:$WEB" storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
# uploads: logos / stamps / signatures / avatars are written under public/uploads by the web user
sudo mkdir -p public/uploads/branding
sudo chown -R "$WEB:$WEB" public/uploads
sudo chmod -R ug+rwX public/uploads

# 2) production dependencies only (no Pail / dev tools); this also runs package:discover
run composer install --no-dev --optimize-autoloader --no-interaction

# 3) migrations + caches
run php artisan migrate --force
# Bot knowledge base (chat assistant topics + answers). Without this the table stays empty: "Topics" shows nothing and the bot never matches a question.
# --only-new: adds what is missing and never overwrites edits made by an admin. Safe to run on every deploy. It also clears the topics cache.
run php artisan bot:kb-sync --only-new || echo "WARNING: bot:kb-sync failed - the assistant may have no topics (run it by hand and check storage/logs)"
run php artisan config:clear
# Every artisan command boots the app, and a booted app that finds routes-v7.php listed but gone crashes with
# "require(.../routes-v7.php): Failed to open stream". So: event cache first, route cache LAST, then verify the file really exists.
run php artisan event:cache
for i in 1 2 3; do
  run php artisan route:cache
  [ -s bootstrap/cache/routes-v7.php ] && break
  echo "routes-v7.php missing after route:cache (try $i) - retrying"; sleep 2
done
if [ ! -s bootstrap/cache/routes-v7.php ]; then
  run php artisan route:clear   # run uncached rather than crash
  echo "WARNING: route cache could not be kept - running without it. Check: systemctl cat <your worker/scheduler units> | grep -n 'bootstrap/cache'"
fi

# 4) pick up the new PHP files
sudo systemctl reload "${FPM:-php-fpm}"
echo "Deploy done."
