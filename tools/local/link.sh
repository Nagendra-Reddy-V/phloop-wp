#!/usr/bin/env bash
# Link the repo's theme and mu-plugins into the local site. Safe to re-run;
# run it after adding a new mu-plugin (setup.sh runs it too).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SITE="$ROOT/local/site"
ln -sfn "$ROOT/wp-content/themes/phloop" "$SITE/wp-content/themes/phloop"
mkdir -p "$SITE/wp-content/mu-plugins"
find "$SITE/wp-content/mu-plugins" -maxdepth 1 -xtype l -delete   # drop links to removed files
for f in "$ROOT"/wp-content/mu-plugins/*.php "$ROOT"/tools/local/mu-plugins/*.php; do
  [ -e "$f" ] && ln -sfn "$f" "$SITE/wp-content/mu-plugins/$(basename "$f")"
done
echo "linked: $(ls "$SITE/wp-content/mu-plugins" | tr '\n' ' ')"
