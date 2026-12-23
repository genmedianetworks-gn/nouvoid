#!/usr/bin/env bash
# Deploy satu rilis. Dijalankan di server sebagai user `nouvoid`:
#   DB_OWNER=nouvoid DB_OWNER_PASSWORD=... ./deploy.sh <tag> <arsip.tar.gz>
# Susunan: /srv/nouvoid/{releases/<tag>,shared/{api.env,web.env,storage},current -> releases/<tag>}
# Arsip dibuat dengan: git archive --format=tar.gz -o <tag>.tar.gz <tag>
set -euo pipefail

tag=${1:?tag rilis}
archive=${2:?arsip rilis}
: "${DB_OWNER:?akun pemilik tabel untuk migrasi}" "${DB_OWNER_PASSWORD:?}"
base=${NOUVOID_BASE:-/srv/nouvoid}
release="$base/releases/$tag"

[ -e "$release" ] && { echo "Rilis $tag sudah ada."; exit 1; }
mkdir -p "$release" "$base/shared/storage"
tar -xzf "$archive" -C "$release"

cd "$release/apps/api"
[ -d "$base/shared/storage/framework" ] || cp -r storage/. "$base/shared/storage/"
rm -rf storage
ln -s "$base/shared/storage" storage
ln -s "$base/shared/api.env" .env
composer install --no-dev --optimize-autoloader --no-interaction

cd "$release/apps/web"
ln -s "$base/shared/web.env" .env.production.local
npm ci
npm run build

cd "$release/apps/api"
# Cadangan sebelum dan sesudah migrasi. Gagal cadangan = deploy berhenti.
if [ -e "$base/current" ]; then
    (cd "$base/current/apps/api" && php artisan ops:backup && php artisan down --retry=60)
fi
DB_USERNAME="$DB_OWNER" DB_PASSWORD="$DB_OWNER_PASSWORD" php artisan migrate --force
php artisan config:cache
php artisan route:cache
previous=$(readlink -f "$base/current" || true)
ln -sfn "$release" "$base/current"
[ -n "$previous" ] && echo "$previous" > "$base/previous"
php artisan up
sudo systemctl reload php8.6-fpm
sudo supervisorctl restart nouvoid-queue nouvoid-web
php artisan ops:backup
curl --fail --silent --show-error "$(grep '^APP_URL=' .env | cut -d= -f2- | tr -d '"\r')/api/v1/health"
echo
echo "Rilis $tag aktif."
