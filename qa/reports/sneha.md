# Content & Data Integrity: Sneha Iyer

Scope: data/*.json against WordPress (counts and fields), media, Shopify/localhost references, importer idempotency, the owner's experience in wp-admin, and text quality.
Scripts are in `/tmp/claude-0/s/301904680759/scratchpad/sneha/`:
- `dump.php`: WP state dump, run through `wp eval-file`.
- `compare.py`: field-by-field comparison with data/*.json.
- `scan.py`: read-only SQLite scan of every column for patterns.
- `crawl.py`: fetches every URL in data/urls.json plus extras and scans the HTML.
- `counts.py`: row and file counts.
- `admin.js`, `editsave.js`, `classic.js`, `blockseo.js`: Playwright in wp-admin.

## Result

| Check | Result |
|---|---|
| 69 posts: title, slug, publish date, modified date (sitemap lastmod), excerpt, tags (exact case), featured image and alt, SEO title and description, summary points, CTA (3 fields), snapshot | All match: `compare.py` reports 0 issues |
| Product: variable, 8 variations, SKU, price, regular price (MRP), sale price, attributes, `_shopify_variant_id`, variation image, 16 images in Shopify order with alt, `_shopify_product_id` | All match |
| 12 repair brands (pages) and 106 repair models (title, brand, panel, new price, detail, 6 cost fields, order) | All match |
| 25 pages, 4 policies, 2 collections (SEO and snapshot), home | All present, published, SEO equal |
| Attachments (124) | Every file exists, every intermediate size exists, no duplicate source, every alt filled (after the fixes below) |
| `cdn.shopify.com` / `/cdn/shop/` in the database (all tables and columns, revisions included) | **0** after the fixes (there were 246 + 30 + 141 revision rows + 1 snapshot + 1 option) |
| `cdn.shopify.com` / `/cdn/shop/` in rendered HTML | 0, except the theme's fallback JSON-LD logo (see "Left for others") |
| `http://localhost` stored in content | None in imported content. The remaining rows are listed under "Portability" |
| Importer idempotency | Ran the importer 2× twice in a row (with the fixes in place): posts, postmeta, terms, term relationships and termmeta counts are identical, and post/attachment ids are unchanged |
| Parity | `parity.py` 107/108; `--sitemaps` 99/99 |
| Mojibake (â€™, Ã, Â, U+FFFD), control characters | None in posts, postmeta, termmeta or terms |
| ₹ | Stored as UTF-8 everywhere. WooCommerce prints `&#8377;` in the cart, which is correct |

## Issues found and fixed (my files)

1. **Major: one article snapshot contained the whole live footer, cart drawer and scripts** (`/blogs/drops/delivery-mobile-girne-se-kaise-bachaye`, 87,648 characters instead of 55,783). The live page has an unclosed `<div>` inside `<main>`. lxml then carried `<main>` past `</main>`. The local page therefore had:
   - a second cart drawer (duplicate `id="cartDrawer"`),
   - `theme.js` loaded twice (I did not test the effect on clicks),
   - `https://cdn.shopify.com/storefront/standard-actions.js` loaded from Shopify.

   Fix: `tools/export/snapshots.py` now parses `<main>` cut at the server's own `</main>`, which is how a browser closes it. I regenerated `data/snapshots.json` (offline, from export/raw). Only that one path changed; the other 102 snapshots are byte-identical. This was a proven export error.
   (`tools/test/parity.py` had the same parser blind spot, so it briefly showed 106/108. Someone has since applied the same cut to parity.py, and it is 107/108.)
2. **Major: the importer created about 200 revisions per run.** There were 401 revisions before my run and 599 after one run. Each held the raw Shopify body with `/cdn/shop/` URLs, so the importer was not idempotent.
   - Fix: revisions are switched off while importing.
   - Fix: the article body is no longer written un-localized first.
   - Fix: new step `cleanup` (in the default run) deletes revisions authored by WP-CLI (`post_author = 0`). Revisions saved by a person are kept. 599 were removed.
3. **Major: `_phloop_og_image` held `https://www.phloop.com/cdn/shop/t/4/assets/…` on 30 pages.** These are og:image values on pages, policies, home, shop and blog. The theme-asset regex needed a quote after the URL, and a bare og:image URL ends the string. Fix: the lookahead also accepts end-of-string. og:image now points at the theme copy of the image. The option `phloop_repair_brands` (og_image and JSON-LD) is localized the same way.
4. **Minor: Shopify CDN addresses kept as provenance meta.** These were `_phloop_source` (123) and WordPress's `_source_url` (122). Now `_phloop_source` stores the path inside the shop's file store (e.g. `files/Sanjay_Gupta.png`), and old records are migrated on the next run. `_source_url` is deleted. Matching still works: no image was downloaded again.
5. **Minor: "Uncategorized" in two places.**
   - The product sat in WooCommerce's "Uncategorized" product category, and `/collections/uncategorized` returned 200 (not a Shopify URL). Now the product has exactly its Shopify collection, `default_product_cat` is "Bracelet Phone Holder", and the empty "Uncategorized" product category is removed. `/collections/uncategorized` now returns 404.
   - The posts' default category is renamed from "Uncategorized" to "Drops" (slug `drops`).
6. **Minor: 37 content images (testimonial photos, brand logos, founder photo) had no alt text in the media library.** The alt is now taken from the `<img alt>` in the imported markup.
7. **Minor (live bug, deliberately fixed): HTML entities inside JSON-LD text.** Examples: `Buyer&#39;s Guide`, `iPhone &amp; Android`, `Settings &gt; General`, and `&quot;PHLOOP&quot;` on anti-copying-policy. There were 71 entity occurrences across the export, and search engines show them literally. JSON-LD string values are now entity-decoded on import, and the structure is unchanged. This is a deliberate change from the live markup. Parity only compares @types and is unaffected.
8. **Minor: settings and order.**
   - `wp_page_for_privacy_policy` was empty and `woocommerce_refund_returns_page_id` pointed at a deleted page. They are now set to `/policies/privacy-policy` and `/policies/refund-policy`.
   - Variations are now in Shopify's order in wp-admin (menu_order = Shopify position). `/products.json` order is unchanged.
   - Imported posts have comments and pings closed (the Shopify blog has no comments), and import no longer queues pingback or enclosure jobs.

## Owner experience in wp-admin (Playwright, logged in as admin)

What I saw:
- No admin notices on the dashboard, posts, pages, media, settings, WooCommerce home or plugins.
- No "Hello world", Sample Page, Shop or My Account sample pages, and no comments.
- Tagline: "The bracelet phone holder that keeps your phone on your wrist".
- Posts list: 69 items.
- Article editor: shows the title, the body (as one "Classic" block), the featured image, the excerpt, the date in IST, the author "Nagendra R" and the tags.
- Product edit: shows 8 variations with SKU, regular price and sale price (for example PH-BPH-SIL, 999 / 499), 15 gallery images plus the featured image, and the category "Bracelet Phone Holder".
- Form entries: 1 entry (`Newsletter - test@example.com`, a team test).
- Repair models: 106.

Added in `wp-content/mu-plugins/phloop-content.php`, all tested in the browser:
- **Notice on every edit screen** saying what an edit there changes on the site. It covers articles, the product, stored-HTML pages, the llms text pages, the generated pages and repair models. In the block editor it appears as an editor notice; elsewhere as an admin notice.
- **Stored-HTML pages open in the plain HTML editor** (no block editor, no Visual tab). I tested on a throwaway copy of /pages/faq:
  - Saving the page unchanged from the block editor kept it byte-identical.
  - **One small text edit in the Classic block's visual editor removed all 24 inline SVG icons and all 96 `itemprop`, 48 `itemscope` and 48 `itemtype` attributes** (the FAQ structured data).
  - In the HTML editor the saved content was identical apart from the edit itself.

  I deleted the copy afterwards.
- **"PHLOOP SEO" box** (browser title and search description) on posts, pages and the product. Before this, these fields were not editable anywhere. They show in `<head>` straight away. Tested saving from both the classic and the block editor (on throwaway drafts, deleted afterwards). All 100 existing values pass the field sanitizers unchanged.
- **Repair models list** columns: Brand, Panel, New price, Screen cost.

### What an edit in wp-admin changes on the site today

From reading the theme code (functions.php, home.php, index.php) and the tests above:

| Edit | Shows on the site? |
|---|---|
| Article text, headings, images in the body | **No.** The article page shows the stored live markup (`_phloop_snapshot`) |
| Article title, excerpt, featured image (and its alt), date, tags | **Yes, on the blog list `/blogs/drops`, `?page=N` and tag pages.** **No** on the article page itself. Tags also change `article:tag` in the head |
| Article summary points, CTA | No (stored, not editable in the UI, not rendered) |
| Article/page/product SEO title and description ("PHLOOP SEO" box) | **Yes**, in `<title>`, description, og: and twitter: tags |
| Slug of anything | Yes, and it **breaks the Shopify URL**: do not change |
| Page body (pages, policies, home) | **Yes, exactly as saved** (the content is the stored HTML). Safe only in the HTML editor |
| Page title | No (the visible heading is inside the HTML) |
| Product price, sale price, SKU, stock, variations | **Cart, checkout, orders, `/cart.js`, `/products.json`: yes. The product page: no.** It still shows ₹499 / ₹599… and the Product JSON-LD `price` from the stored layout. **A price change creates a mismatch between the page and the cart.** |
| Product title, description, images | No on the product page; the title shows in cart and order lines |
| Repair models (costs, prices) | **No.** Nothing on the site reads them; the brand pages are stored HTML |
| Collections / shop page content | No (stored layout) |
| Media alt text | Only where WordPress renders the image (blog list cards) |

**Safest plan (proposal):**
1. **Until launch:** treat the stored layouts as frozen. Change prices only together with the product page, and only after asking the developer. Use the SEO box freely. Edit pages only as HTML.
2. **Before the first price change after launch:** switch the product page (or at least its price block and the Product JSON-LD offers) to WooCommerce data. This is the highest-risk mismatch.
3. **Next:** render articles from `post_content` with the PHP article template (the body_html is already imported and localized), then repair pages from the repair-model records. After each switch, the notice for that type should be removed.
4. **Do not re-run the importer after the owner starts editing.** It overwrites titles, bodies, SEO and prices from data/*.json.

## Left for others (not my files)

- **Theme (minor):** `wp-content/themes/phloop/parts/home-ld.json` line 13 still has the logo URL `https:\/\/www.phloop.com\/cdn\/shop\/t\/4\/assets\/logo-black.png?v=…`. It is used as the fallback JSON-LD on pages without their own (cart, checkout, tag pages, 404). After the domain moves, that URL will 404. Proposed: `https:\/\/www.phloop.com\/wp-content\/themes\/phloop\/assets\/logo-black.png`, which `phloop_here()` then rewrites per host. Alternatively, fix `tools/theme/extract_shell.py`.
- **URLs (information only):** `/blogs/drops/category/drops` 301-redirects to `/blogs/drops`, which is fine.
- **`/agents.md`:** returned 404 when I first crawled; it returns 200 now (fixed by someone else).
- **Before launch, delete test records:**
  - the Form entry `Newsletter - test@example.com` (id 755),
  - the test order(s) in `wc_orders_meta`,
  - `post:auto-draft` items left from editor sessions.

## Portability (move to Hostinger)

- **Imported content contains no absolute localhost URLs.** Uploads are root-relative (`/wp-content/uploads/…`), and JSON-LD and og:image use `https://www.phloop.com`, swapped at render time. Note: root-relative links assume WordPress runs at the domain root, so staging must be on a (sub)domain, not in a subfolder.
- `wp search-replace 'http://localhost:8080' 'https://www.phloop.com' --dry-run --all-tables` finds 394 replacements:
  - 352 attachment/post GUIDs,
  - 4 options (siteurl, home, a WooCommerce transient),
  - 33 WooCommerce admin-note actions,
  - 1 download directory, 1 user URL,
  - the test form entry and the test order.

  Run it for real on the move. The site was never public on localhost, so including GUIDs is safe.
- Uploads: `uploads/2026` (64 MB, 1,008 files) must be copied. `uploads/phloop-img` (23 MB) is another team member's image cache.

## Needs the owner's decision

1. **Privacy policy (`/policies/privacy-policy`) describes Shopify** (privacy.shopify.com, Shopify as processor). It must be rewritten for WordPress/WooCommerce, Razorpay and Hostinger before launch (legal text, so the owner's call).
2. **`/pages/llms-full`** says `ECommerceBackend: hfkvmn-ge.myshopify.com`, and the llms pages describe the Shopify stack. Update after the move.
3. **Product page prices vs WooCommerce prices:** accept "prices frozen until the product template is switched", or prioritise the switch (see the plan above).
4. **"Rs 499" / "Rs 100"** appear in FAQ text and JSON-LD (home, /pages/faq, what-is-phloop, product) while the rest of the site uses ₹. This is the same as live; normalise or keep.
5. **Two articles use the same image file under two names** (`phone-stolen-what-to-do-india.jpg` and `block-stolen-phone-imei-ceir.jpg`, identical bytes, two Shopify uploads). Harmless; keep or swap one.
6. **`data-brand="Xiaomi &amp;amp; Redmi"`** on `/pages/phone-screen-repair-cost` (13 rows) is double-escaped on live too. It sits inside stored HTML; fix only if the brand filter needs it.

## Files changed

- `tools/import/import.php`: fixes 2–8; new `cleanup` step; `phloop_source_key`, `phloop_img_alts`, `phloop_ld_clean`, `phloop_ld_json`.
- `tools/export/snapshots.py`: fix 1.
- `data/snapshots.json`: regenerated; one path changed (fix 1).
- `wp-content/mu-plugins/phloop-content.php`: edit notices, HTML-only editor for stored pages, SEO box, repair columns.
