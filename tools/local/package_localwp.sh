#!/usr/bin/env bash
# Builds phloop-localwp.zip: the local site as a LocalWP import (WordPress files
# plus a MySQL dump at the zip root), for a site named "phloop" (phloop.local).
#
#   bash tools/local/package_localwp.sh <out-dir> [admin-password]
#
# Left out: the SQLite database and its drop-in/plugin, the local-only
# mu-plugin (LocalWP catches mail itself), logs, the resized-image cache
# (rebuilt on first view), unused default themes.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OUT="${1:?usage: package_localwp.sh <out-dir> [admin-password]}"
PASS="${2:-}"
URL="http://phloop.local"
SITE="$ROOT/local/site"
STAGE="$OUT/phloop-localwp"
WP="php -d memory_limit=1G $ROOT/local/wp-cli.phar --allow-root --path=$SITE"

rm -rf "$STAGE" "$OUT/phloop-localwp.zip"
mkdir -p "$STAGE"

# Files, with the theme and mu-plugin symlinks resolved.
rsync -aL --delete \
  --exclude 'wp-config.php' \
  --exclude 'wp-content/database/' \
  --exclude 'wp-content/db.php' \
  --exclude 'wp-content/debug.log' \
  --exclude 'wp-content/upgrade/*' \
  --exclude 'wp-content/plugins/sqlite-database-integration/' \
  --exclude 'wp-content/mu-plugins/phloop-local-env.php' \
  --exclude 'wp-content/uploads/phloop-img/' \
  --exclude 'wp-content/uploads/wc-logs/*' \
  --exclude 'wp-content/themes/ipsum/' \
  --exclude 'wp-content/themes/twentytwentythree/' \
  --exclude 'wp-content/themes/twentytwentyfour/' \
  "$SITE/" "$STAGE/"

# Database.
$WP eval-file "$ROOT/tools/local/export_mysql.php" "$STAGE/phloop.sql" "$URL" "$PASS" 2>&1 | grep -v Deprecated

# wp-config: LocalWP's default database login (it rewrites these if it needs to).
SALTS="$(php -r 'foreach (["AUTH_KEY","SECURE_AUTH_KEY","LOGGED_IN_KEY","NONCE_KEY","AUTH_SALT","SECURE_AUTH_SALT","LOGGED_IN_SALT","NONCE_SALT"] as $k) printf("define( %s, %s );\n", var_export($k, true), var_export(bin2hex(random_bytes(32)), true));')"
cat > "$STAGE/wp-config.php" <<EOF
<?php
define( 'DB_NAME', 'local' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', 'root' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$SALTS

\$table_prefix = 'wp_';

define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISALLOW_FILE_EDIT', true );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
EOF

cat > "$STAGE/.htaccess" <<'EOF'
# The database dump, notes and logs are not for the browser.
<FilesMatch "(\.(sql|log)|^README-PHLOOP\.txt)$">
Require all denied
</FilesMatch>

# BEGIN WordPress
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteBase /
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
</IfModule>
# END WordPress
EOF

cp "$ROOT/tools/local/LOCALWP-README.txt" "$STAGE/README-PHLOOP.txt"

( cd "$STAGE" && zip -qr -9 "$OUT/phloop-localwp.zip" . )
echo "built $OUT/phloop-localwp.zip ($(du -h "$OUT/phloop-localwp.zip" | cut -f1))"
