#!/usr/bin/env bash
# Builds a local WordPress + WooCommerce copy of PHLOOP in local/site,
# using SQLite so no database server is needed. Safe to re-run.
#
#   bash tools/local/setup.sh          # install / update
#   bash tools/local/serve.sh          # run it at http://localhost:8080
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
LOCAL="$ROOT/local"
SITE="$LOCAL/site"
URL="${PHLOOP_URL:-http://localhost:8080}"
mkdir -p "$LOCAL"

CLI="$LOCAL/wp-cli.phar"
[ -f "$CLI" ] || curl -sSL -o "$CLI" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
wp() { php -d memory_limit=512M "$CLI" --allow-root --path="$SITE" "$@"; }

if [ ! -f "$SITE/wp-load.php" ]; then
  mkdir -p "$SITE"
  wp core download --locale=en_US
fi

# SQLite drop-in (the official WordPress "SQLite Database Integration" plugin).
SQLITE="$SITE/wp-content/plugins/sqlite-database-integration"
if [ ! -d "$SQLITE" ]; then
  curl -sSL -o "$LOCAL/sqlite.zip" https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip
  unzip -q -o "$LOCAL/sqlite.zip" -d "$SITE/wp-content/plugins/"
  rm "$LOCAL/sqlite.zip"
fi
sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$SQLITE#" -e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" \
  "$SQLITE/db.copy" > "$SITE/wp-content/db.php"

if [ ! -f "$SITE/wp-config.php" ]; then
  wp config create --dbname=phloop --dbuser=x --dbpass=x --dbhost=localhost --skip-check
  wp config set WP_DEBUG true --raw
  wp config set WP_DEBUG_LOG true --raw
  wp config set WP_DEBUG_DISPLAY false --raw
  wp config set WP_ENVIRONMENT_TYPE local
fi

if ! wp core is-installed 2>/dev/null; then
  wp core install --url="$URL" --title="PHLOOP" --admin_user=admin \
    --admin_password="${PHLOOP_ADMIN_PASS:-phloop-local}" --admin_email=admin@phloop.local --skip-email
fi

wp option update home "$URL" >/dev/null
wp option update siteurl "$URL" >/dev/null

# Theme and site plugin live in this repo; link them into the install.
bash "$ROOT/tools/local/link.sh"

# Plugin zips are fetched with curl (it honours the system proxy/CA settings
# that PHP's own HTTP client may not), then installed from the local file.
plugin() {
  local slug="$1" zip="$LOCAL/$1.zip"
  [ -f "$zip" ] || curl -sSL -o "$zip" "https://downloads.wordpress.org/plugin/$slug.latest-stable.zip"
  wp plugin install "$zip" --activate --force
}
plugin woocommerce
plugin woo-razorpay || echo "Razorpay plugin not installed (configure test keys later)"
plugin woocommerce-pdf-invoices-packing-slips   # PDF invoices on order emails and in My Account
plugin fluent-smtp                              # sends mail through a real SMTP account (set up at launch)
wp plugin delete hello akismet 2>/dev/null || true
wp theme activate phloop || true

# Store basics to match Shopify: India, INR, prices include no tax line yet.
wp option update woocommerce_default_country "IN:TG"
wp option update woocommerce_currency INR
wp option update woocommerce_currency_pos left
wp option update woocommerce_price_num_decimals 0
wp option update timezone_string "Asia/Kolkata"
wp option update woocommerce_coming_soon no   # WooCommerce hides the store behind "coming soon" by default
wp option update woocommerce_store_pages_only no
wp option update blogdescription "The bracelet phone holder that keeps your phone on your wrist"

echo "After the import, apply the owner's store settings (prepaid only, stock, invoices):"
echo "  php local/wp-cli.phar --allow-root --path=local/site eval-file tools/store/settings.php stock"
echo "WordPress ready in $SITE  (admin: $URL/wp-admin  user: admin)"
