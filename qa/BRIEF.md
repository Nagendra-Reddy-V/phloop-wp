# QA brief: PHLOOP Shopify → WordPress migration (local copy)

## What this is
PHLOOP (phloop.com, a bracelet phone holder brand from Hyderabad) runs on Shopify. We have rebuilt it
on WordPress + WooCommerce, locally only, so it can be tested before anything goes live.
**The live Shopify store must not be touched.** Nothing in this work changes Shopify, DNS, or the live site.

- Repo: `/home/user/phloop-wp` (git, branch main). README.md explains layout.
- Local site: **http://localhost:8080**. Served by PHP's built-in server (already running in the
  background; do not stop or restart it). WordPress files: `local/site` (not in git).
  WP-CLI: `php -d memory_limit=512M local/wp-cli.phar --allow-root --path=local/site <command>`
  (ignore PHP "Deprecated" noise). Admin: http://localhost:8080/wp-admin, user `admin`, password `phloop-local`.
- Database: SQLite (single file). Several of us share it, so keep writes small.
- Browser: Chromium + Playwright are preinstalled (`require('playwright')` works from any dir in Node;
  in Python `from playwright.sync_api import sync_playwright`). Do NOT run `playwright install`.
- Old Shopify theme (reference for how things looked and behaved): `/home/user/phloop-theme`.
- Cached live pages (the "truth" to compare against, already downloaded, no network needed):
  `export/raw/html/<path with / as __>/page.html`, blog pages `export/raw/blog/`, live sitemaps and
  robots.txt `export/raw/seo/`, live 404 `export/raw/404.html`.
- Data exported from Shopify: `data/*.json`. Importer: `bash tools/import/run.sh <steps>`.
- Parity test (live vs local, every page): `python3 tools/test/parity.py` and
  `python3 tools/test/parity.py --sitemaps`. Currently 107/108 pages match; the remaining one is a
  deliberate fix (the live anti-copying meta description contains a literal `&quot;`).

## How it is built (short)
- Every live page's rendered `<main>` is stored and shown unchanged ("snapshot"); header/footer/CSS are
  snapshots too (`wp-content/themes/phloop/parts/`). The `<head>` (title, description, canonical, OG,
  JSON-LD) is rebuilt in `functions.php` from data captured from the live pages.
- The blog index `/blogs/drops` (+ `?page=N`, tag pages) is real PHP (`home.php`).
- URLs are identical to Shopify: `/products/…`, `/collections/…`, `/blogs/drops/…`, `/pages/…`,
  `/policies/…`, no trailing slashes (`mu-plugins/phloop-urls.php`, with the 10 Shopify redirects).
- `mu-plugins/phloop-cart-api.php` answers Shopify's AJAX cart API (`/cart.js`, `/cart/add.js`,
  `/cart/change.js`, `/cart/add`, `/products.json`) from the WooCommerce cart, so the old theme.js works.
  Variant ids exposed are the Shopify ids (e.g. 45138237423731 = Active Silicone Solo ₹499, MRP ₹999).
- `mu-plugins/phloop-seo.php`: robots.txt + Shopify-shaped sitemaps. `mu-plugins/phloop-forms.php`:
  POST /contact (contact, newsletter, moments, repair sign-up forms) → "Form entries" in admin.
- Cart, checkout and account pages are WooCommerce's own (block-based) pages inside our header/footer.
- Payments: Razorpay plugin installed but has no keys (test keys come later). For a test order use a
  WooCommerce offline method (Cash on delivery) and enable it if needed.
- Analytics (GTM) is switched off unless the site runs on www.phloop.com; emails are disabled locally.

## Rules for every team member
1. **Do not commit or push.** Edit files; the program lead reviews and commits. Never run `git reset`,
   `git checkout -- …`, `git stash` or anything that discards others' work.
2. **Fix only inside the files you own** (listed in your assignment). If a fix belongs to someone
   else's file, describe it precisely in your report (file, line, proposed change) instead.
3. Only the Content & Data analyst runs the importer. Others must not bulk-change the database.
4. **The live site**: only the Front-end QA lead may load live phloop.com pages, at most 12 page loads,
   10+ seconds apart, normal browser, and stop immediately on any Cloudflare challenge or 429 — never
   try to get around bot protection. Everyone else uses the cached copies in `export/raw/`.
5. No fake claims: report what you actually ran and saw. Mark anything unverified as unverified.
6. Keep the behaviour, text, URLs and SEO of the live site unless something is clearly a bug; when you
   change behaviour on purpose, say so in the report.
7. Re-run `python3 tools/test/parity.py` after any change that could affect page output; it must stay
   at 107/108 (or better).
8. Use the project's tooling; temporary scripts go in `/tmp/claude-0/s/301904680759/scratchpad/<your-name>/`.
9. Write your final report to `qa/reports/<firstname>.md`: what you tested (with commands/scripts),
   every issue found (severity: blocker / major / minor), what you fixed (file + summary), what is left
   for someone else, and anything that needs the owner's decision. Keep it factual and concise.
