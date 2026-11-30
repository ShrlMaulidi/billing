#!/usr/bin/env bash
# Update aplikasi di server (Ubuntu 24.04 + Nginx + PHP 8.4-FPM).
# Jalankan dari folder aplikasi:  sudo bash deploy.sh
set -euo pipefail
cd "$(dirname "$0")"
export COMPOSER_ALLOW_SUPERUSER=1

echo "→ Cek konfigurasi keamanan .env"
# APP_DEBUG=true menampilkan detail error (termasuk isi .env) ke pengunjung
grep -qE '^APP_ENV=production$' .env || { echo "✗ APP_ENV di .env harus production"; exit 1; }
grep -qE '^APP_DEBUG=false$' .env || { echo "✗ APP_DEBUG di .env harus false"; exit 1; }
grep -qE '^SESSION_SECURE_COOKIE=true$' .env || echo "! Peringatan: set SESSION_SECURE_COOKIE=true bila situs diakses lewat HTTPS"

echo "→ Ambil kode terbaru"
git -c safe.directory="$PWD" pull --ff-only origin main

echo "→ Ekstensi PHP"
# Import Excel pelanggan (openspout) butuh zip & xmlreader; tanpa ini composer install menolak memasang dependency
if ! php -m | grep -qix zip || ! php -m | grep -qix xmlreader; then
    echo "  memasang php8.4-zip & php8.4-xml"
    apt-get update -qq
    apt-get install -y -qq php8.4-zip php8.4-xml
fi

echo "→ Dependency PHP & build frontend"
composer install --no-dev --optimize-autoloader --no-interaction
npm ci --no-audit --no-fund
npm run build
rm -f public/hot

echo "→ WhatsApp gateway"
npm ci --omit=dev --no-audit --no-fund --prefix wa-gateway
mkdir -p storage/app/private/wa-gateway
grep -qE '^WA_GATEWAY_KEY=.{32,}' .env || echo "! Peringatan: WA_GATEWAY_KEY di .env belum diisi (minimal 32 karakter), fitur WhatsApp tidak aktif"

echo "→ Database & cache"
php artisan migrate --force
# Daftar permission & role bawaan (role yang sudah diatur di menu Hak Akses tidak ditimpa)
php artisan db:seed --class=HakAksesSeeder --force
php artisan optimize:clear
php artisan optimize

echo "→ Penjadwal (cron Laravel: auto isolir & pembersihan Logs)"
# Dijalankan sebagai www-data agar file cache/log yang dibuat tetap bisa ditulis aplikasi
CRON_BARIS="* * * * * www-data cd $PWD && php artisan schedule:run >> /dev/null 2>&1"
if [ "$(cat /etc/cron.d/mss-billing 2>/dev/null)" != "$CRON_BARIS" ]; then
    echo "$CRON_BARIS" > /etc/cron.d/mss-billing
    chmod 644 /etc/cron.d/mss-billing
    echo "  cron dipasang di /etc/cron.d/mss-billing"
fi

echo "→ Hak akses file & reload PHP"
chown -R www-data:www-data .
chmod -R 775 storage bootstrap/cache database
# .env berisi APP_KEY (kunci enkripsi password router) & password database: jangan bisa dibaca user lain
chmod 640 .env
# Data login WhatsApp cabang: hanya bisa dibaca user web
chmod -R u=rwX,go= storage/app/private/wa-gateway
systemctl reload php8.4-fpm
# Sesi WhatsApp tersimpan di disk, jadi restart hanya memutus beberapa detik lalu tersambung lagi otomatis
if systemctl is-enabled --quiet mss-wa-gateway 2>/dev/null; then
    systemctl restart mss-wa-gateway
else
    echo "! Service mss-wa-gateway belum dipasang (lihat deploy/mss-wa-gateway.service)"
fi

echo "✓ Deploy selesai"
