#!/bin/bash
# Langkah jarak jauh setelah file terunggah: composer, cadangan SQLite, migrasi, permission.
# TIDAK menjalankan db:seed (akan membuat akun contoh berpassword tetap).
set -euo pipefail
cd "$(dirname "$0")/.."
source deploy/config.sh

env="${1:-production}"
[ "$env" = "production" ] || { echo "env tidak dikenal: $env" >&2; exit 1; }

ssh "${SSH_OPTS[@]}" "$SSH_USER@$HOST" "bash -s" -- "$REMOTE_PATH" <<'REMOTE'
set -e
cd "$1"

mkdir -p storage/framework/cache/data storage/framework/views storage/logs public/uploads

# composer.lock memuat paket yang butuh PHP >= 8.2 (Symfony 7); di shared hosting versi PHP tersebar di beberapa lokasi.
PHP_BIN=""
for c in /opt/alt/php8*/usr/bin/php /opt/alt/alt-php8*/usr/bin/php /opt/php8*/bin/php /usr/local/bin/php8* /usr/bin/php8* \
         php8.2 php8.3 php8.4 php8.5 php; do
  p=$(command -v "$c" 2>/dev/null)
  [ -z "$p" ] && [ -x "$c" ] && p="$c"
  [ -z "$p" ] && continue
  if "$p" -r 'exit(version_compare(PHP_VERSION, "8.2", "<") ? 1 : 0);' 2>/dev/null; then PHP_BIN="$p"; break; fi
done
[ -n "$PHP_BIN" ] || { echo "PHP >= 8.2 tidak ditemukan di server." >&2; exit 1; }
export PATH="$(dirname "$PHP_BIN"):$PATH"
echo "Memakai PHP $(php -r 'echo PHP_VERSION;') di $(command -v php)"

composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction

# Cadangan sebelum migrasi bila DB berupa file SQLite (simpan 10 terakhir)
if grep -q '^DB_CONNECTION=sqlite' .env && [ -f database/database.sqlite ]; then
  mkdir -p database/backups
  cp database/database.sqlite "database/backups/database-$(date +%Y%m%d-%H%M%S).sqlite"
  ls -1t database/backups/*.sqlite | tail -n +11 | xargs -r rm -f
fi

# Cadangan sebelum migrasi bila DB MySQL (DDL MySQL tidak bisa di-rollback); simpan 10 terakhir
if grep -q '^DB_CONNECTION=mysql' .env; then
  envv() { grep "^$1=" .env | head -1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'; }
  mkdir -p database/backups
  f="database/backups/mysql-$(date +%Y%m%d-%H%M%S).sql"
  MYSQL_PWD="$(envv DB_PASSWORD)" mysqldump -h"$(envv DB_HOST)" -P"$(envv DB_PORT)" -u"$(envv DB_USERNAME)" --single-transaction --no-tablespaces "$(envv DB_DATABASE)" > "$f"
  [ -s "$f" ] || { echo "Cadangan MySQL kosong/gagal, migrasi dibatalkan." >&2; exit 1; }
  chmod 600 "$f"; echo "Cadangan DB: $f"
  ls -1t database/backups/*.sql | tail -n +11 | xargs -r rm -f
fi

php artisan migrate --force --no-interaction

chmod -R 775 storage public/uploads
chmod 600 .env   # berisi JWT_SECRET/APP_KEY/DB password
echo "Pasca-deploy selesai."
REMOTE
