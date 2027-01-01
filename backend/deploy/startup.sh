#!/bin/bash
# Dijalankan Azure App Service setiap kali container start.
set -e
cd /home/site/wwwroot/backend

# 1. Pakai konfigurasi nginx kita (root = backend/public)
cp /home/site/wwwroot/backend/deploy/nginx-default.conf /etc/nginx/sites-available/default
service nginx reload || true

# 2. Folder tulis Laravel
mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chmod -R 775 storage bootstrap/cache || true

# 3. Bangun ulang daftar paket (tanpa paket dev), migrasi, cache konfigurasi
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
php artisan package:discover --ansi
php artisan migrate --force

# Isi data contoh hanya bila RUN_SEED=true (seeder berjalan dalam transaksi; gagal = rollback)
if [ "$RUN_SEED" = "true" ]; then
  php artisan db:seed --force || true
fi

php artisan config:cache
php artisan route:cache

# 4. Queue worker (email notifikasi) di latar belakang, auto-restart bila mati
nohup bash -c 'while true; do php artisan queue:work --sleep=3 --tries=3 --max-time=3600; sleep 2; done' \
  > storage/logs/queue.log 2>&1 &
