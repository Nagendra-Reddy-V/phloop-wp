#!/usr/bin/env bash
# Import data/*.json into the local site:  bash tools/import/run.sh [step ...]
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PHLOOP_ROOT="$ROOT" php -d memory_limit=1G "$ROOT/local/wp-cli.phar" --allow-root --path="$ROOT/local/site" \
  eval-file "$ROOT/tools/import/import.php" "$@"
