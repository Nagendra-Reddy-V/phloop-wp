#!/usr/bin/env bash
# Serves the local copy at http://localhost:8080 with pretty permalinks.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PORT="${PORT:-8080}"
exec php -d memory_limit=512M -S "127.0.0.1:$PORT" -t "$ROOT/local/site" "$ROOT/tools/local/router.php"
