# phloop-wp

WordPress + WooCommerce rebuild of [phloop.com](https://www.phloop.com), built and tested
locally before anything moves to Hostinger. The Shopify store stays live and untouched
until the new site is signed off.

## Layout

| Path | What it is |
|---|---|
| `wp-content/themes/phloop/` | The PHLOOP theme, ported from the Shopify theme (`phloop-theme` repo) |
| `wp-content/mu-plugins/` | Site behaviour that must not be switched off: Shopify-style URLs, redirects, schema |
| `data/` | Read-only export of the live store (posts, pages, product, repair-cost data, redirects) |
| `tools/export/` | The exporter that produced `data/` (public pages and feeds only) |
| `tools/local/` | Scripts that build and serve the local copy |
| `local/` | The local WordPress install (not committed) |

## Run it locally

Needs PHP 8.1+ with the `pdo_sqlite`, `gd`, `zip` and `intl` extensions, plus `curl` and `unzip`.
No database server: the local copy uses SQLite.

```bash
bash tools/local/setup.sh     # downloads WordPress, WooCommerce, Razorpay; links the theme
bash tools/local/serve.sh     # http://localhost:8080  (admin: /wp-admin, user: admin)
```

The admin password defaults to `phloop-local`; set `PHLOOP_ADMIN_PASS` before the first
setup to choose another. This copy is for local testing only.

## URL rule

Every URL on the live Shopify site keeps exactly the same path here
(`/products/…`, `/collections/…`, `/blogs/drops/…`, `/pages/…`, `/policies/…`), so
Google rankings carry over when the domain moves. `data/urls.json` is the checklist.

## Plan

1. Export (read-only) - product, ~70 blog posts, pages, policies, repair-cost data, redirects.
2. Local WordPress + WooCommerce with Shopify-identical URLs.
3. Port the theme: header, footer, home, product page, blog, repair-cost pages, schema, llms.txt.
4. Test: every URL returns 200 at the same path, side-by-side screenshots, Razorpay test orders.
5. Owner reviews the local copy (LocalWP package).
6. Only after sign-off: Hostinger staging, then the domain switch.
