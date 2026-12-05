#!/bin/bash
# Menyusun folder unggah bersih (deploy-build/): kode tanpa vendor/, tes, file dev, dan semua .env*;
# lalu .env.<env> dipasang sebagai .env. vendor/ dibangun di server oleh post-deploy.sh.
set -euo pipefail
cd "$(dirname "$0")/.."

env="${1:?usage: build.sh <production>}"
ENV_FILE=".env.$env"
[ -f "$ENV_FILE" ] || { echo "$ENV_FILE tidak ada (salin dari .env.example, isi APP_KEY/JWT_SECRET/DB_*)" >&2; exit 1; }

rsync -a --delete --delete-excluded --exclude-from=deploy/exclude.txt ./ deploy-build/
cp "$ENV_FILE" deploy-build/.env
echo "Build siap: deploy-build/"
