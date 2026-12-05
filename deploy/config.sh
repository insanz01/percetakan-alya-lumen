# Dipakai deploy.sh & post-deploy.sh (di-source, bukan dieksekusi).
# Satu akun Hostinger dengan proyek Memofy lain. Bisa dioverride lewat env ALYA_*.
HOST="${ALYA_SSH_HOST:-46.17.172.192}"
PORT="${ALYA_SSH_PORT:-65002}"
SSH_USER="${ALYA_SSH_USER:-u711152355}"
KEY="${ALYA_SSH_KEY:-$HOME/.ssh/id_ed25519}"
REMOTE_PATH="${ALYA_API_PATH:-/home/u711152355/domains/memofy-dev.my.id/public_html/percetakan}"   # https://percetakan.memofy-dev.my.id
HEALTH_URL="${ALYA_API_HEALTH:-https://percetakan.memofy-dev.my.id/health}"

SSH_OPTS=(-i "$KEY" -p "$PORT")
