#!/usr/bin/env bash
# Serveur de développement local — aucun processus permanent en production.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${PORT:-8080}"

export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

if ! command -v php >/dev/null 2>&1; then
    echo "PHP introuvable. Installez-le : brew install php" >&2
    exit 1
fi

echo "Mes vinyles → http://localhost:${PORT}"
echo "Extensions : $(php -r 'echo implode(" ", array_filter(get_loaded_extensions(), fn($e) => in_array(strtolower($e), ["gd","curl","exif","fileinfo","intl","zip","mbstring"], true)));')"
echo

exec php -d upload_max_filesize=12M \
    -d post_max_size=64M \
    -d memory_limit=256M \
    -d max_execution_time=120 \
    -S "localhost:${PORT}" \
    -t "${ROOT}/public" \
    "${ROOT}/public/index.php"
