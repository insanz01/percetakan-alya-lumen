#!/bin/bash
# Deploy manual backend Alya: build folder bersih -> rsync ke server -> jalankan post-deploy.sh (composer + migrasi).
#   bash deploy/deploy.sh                # deploy produksi
#   DRY_RUN=1 bash deploy/deploy.sh      # hanya tampilkan yang akan diunggah; tidak mengubah apa pun
set -euo pipefail
cd "$(dirname "$0")/.."
source deploy/config.sh

env="${1:-production}"
[ "$env" = "production" ] || { echo "env tidak dikenal: $env (hanya 'production')" >&2; exit 1; }

echo "📦 Membangun paket backend..."
bash deploy/build.sh "$env"

RSYNC_FLAGS=(-rltvz --delete-after --exclude='._*')
[ "${DRY_RUN:-0}" = "1" ] && RSYNC_FLAGS+=(--dry-run) && echo "🔎 DRY RUN: tidak ada yang diubah di server"

echo "🚀 rsync ke $HOST:$REMOTE_PATH..."
for attempt in 1 2 3 4 5; do
  # -rltvz (bukan -a/-p): jangan bawa permission lokal. Filter protect menjaga data yang hanya ada di server
  # agar --delete-after tidak menghapusnya: vendor/, storage/, database SQLite + cadangannya, dan unggahan pelanggan.
  rsync "${RSYNC_FLAGS[@]}" \
    --filter='protect /vendor/***' --filter='protect /storage/***' \
    --filter='protect /database/*.sqlite' --filter='protect /database/backups/***' \
    --filter='protect /public/uploads/***' \
    -e "ssh ${SSH_OPTS[*]}" \
    deploy-build/ "$SSH_USER@$HOST:$REMOTE_PATH/" && break
  [ "$attempt" = "5" ] && { echo "❌ rsync gagal terus" >&2; exit 1; }
  echo "⚠️ rsync percobaan $attempt gagal, ulang 5 detik lagi..."; sleep 5
done

if [ "${DRY_RUN:-0}" = "1" ]; then echo "✅ Dry run selesai."; exit 0; fi

echo "🔒 Menormalkan permission (dir 755, file 644)..."
ssh "${SSH_OPTS[@]}" "$SSH_USER@$HOST" "cd '$REMOTE_PATH' && find . -path ./storage -prune -o -path ./public/uploads -prune -o -type d -exec chmod 755 {} + -o -type f -exec chmod 644 {} +"

echo "⚙️ Menjalankan langkah pasca-deploy di server..."
bash deploy/post-deploy.sh "$env"

echo "🩺 Cek $HEALTH_URL"
code=$(curl -s -o /dev/null -w '%{http_code}' "$HEALTH_URL" || true)
[ "$code" = "200" ] && echo "✅ Deploy backend selesai (health 200)" || { echo "❌ /health membalas $code (cek JWT_SECRET & CACHE_DRIVER di .env.production)" >&2; exit 1; }
