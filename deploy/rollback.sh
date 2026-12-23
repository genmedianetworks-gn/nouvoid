#!/usr/bin/env bash
# Kembali ke kode rilis sebelumnya. Database TIDAK dipulihkan: lihat docs/19-rilis-rollback.md.
set -euo pipefail
base=${NOUVOID_BASE:-/srv/nouvoid}
previous=$(cat "$base/previous")
[ -d "$previous" ] || { echo "Tidak ada rilis sebelumnya."; exit 1; }
ln -sfn "$previous" "$base/current"
cd "$base/current/apps/api"
php artisan config:cache
php artisan route:cache
sudo systemctl reload php8.6-fpm
sudo supervisorctl restart nouvoid-queue nouvoid-web
echo "Kembali ke $(basename "$previous")."
