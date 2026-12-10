# Technical SEO QA: Priya Sharma

Scope: confirm that the WordPress copy at http://localhost:8080 keeps all of the live Shopify site's SEO, end to end, and fix what falls inside my files.
All checks used real requests to localhost, compared against the cached live data in `export/raw/`. I did not load the live site.

## Result

**No open blocker in my area.** Every live sitemap URL (100, including `/agents.md`) answers 200 at the same path, with a self canonical. All URL variants either 301 to the canonical URL, serve it with a canonical to the bare URL, or return 404 or noindex. The 10 Shopify redirects work. JSON-LD block counts now match live on every page. Product offers match WooCommerce. Every og:image resolves.

One major item is left, and it belongs to someone else: stored page content still references Shopify's CDN in 5 places (C1 below). My `/cdn/shop/` redirect means those URLs still work after the domain switch, so it is not a blocker.

Final runs:

| Command | Result |
|---|---|
| `python3 tools/test/parity.py` | 108 pages, 1 difference (the known, deliberate `&quot;` fix): **107/108** |
| `python3 tools/test/parity.py --sitemaps` | live 99 URLs, local 99, no missing, extra or lastmod differences |
| `python3 tools/test/seo_e2e.py` (new) | 122 individual variant, redirect and HTTP checks OK, 100/100 sitemap URLs OK, 110 pages head-checked, 693 linked URLs crawled, 0 stored `localhost` URLs. **5 FAIL**, all C1 (stored Shopify CDN URLs) |

## How I tested

- `tools/test/seo_e2e.py` (new, rerunnable; `--only=urls,variants,redirects,head,crawl,http`). It does the following:
  - **urls**: every `<loc>` in `export/raw/seo/sitemap_*.xml` must give 200, with no redirect and canonical = own path.
  - **variants**: about 120 expectations: trailing slash, uppercase, `/index`, `?variant=`, `?page=N`, `/page/N`, `/collections/*/products/*`, `.json`/`.js`/`.oembed`, Atom feeds, WP feeds, tag pages, `/search`, `/account/*`, cart and checkout, `/pages/assistant-data`, `/llms.txt`, `/agents.md`, the sitemaps, `/?p=`, `/?page_id=`, `/?attachment_id=` (including real attachment ids from REST), `/category/…`, `/author/…`, `/?author=1`, date archives, `/embed`, `/amp`, `?replytocom`, `?utm_*`, `/index.php/…`, `/?feed=`, `/cdn/shop/…`.
  - **redirects**: `data/redirects.json` must give a 301 to the exact target, and each target must give 200.
  - **head**, per page:
    - exactly 1 title, description, canonical and robots;
    - the JSON-LD parses;
    - at most 1 Product, Organization and WebSite;
    - the count of top-level JSON-LD entities per type equals live;
    - BreadcrumbList is present wherever live has it;
    - every Offer's price and availability equal WooCommerce (read via WP-CLI);
    - og:image gives 200;
    - no `Link: wp-json`/shortlink or `X-Pingback` header, and no `X-Robots-Tag: noindex` on indexable pages.
  - **crawl**: a BFS over all reachable pages, checking every `a[href]`, `img[src|srcset]`, `source`, `script[src]`, `link[href]`, og:image/og:url/twitter:image and every URL inside JSON-LD. It reports 404s, Shopify CDN references and internal links to redirects. It also reads the SQLite database (read-only) for this host's absolute URLs in stored content.
  - **http**: the 404 status and the live 404 `<main>`, plus noindex (meta or header) on cart, checkout, account, search and the JSON endpoints.
- I compared `/blogs/drops.atom` with `export/raw/blog/feed.atom` entry by entry. Ids, dates, titles, authors and summaries are identical for all 30 entries. Content matches apart from image `src` (local files instead of `cdn.shopify.com`).
- I simulated a WooCommerce price and stock change with filters in `wp eval` (no database write). The JSON-LD offers followed it (₹499 became ₹549; the steel variant became OutOfStock).

## Issues found

| # | Severity | Issue | Status |
|---|---|---|---|
| 1 | **major** | **Duplicate JSON-LD on 99 of the 105 sitemap and blog pages.** `_phloop_json_ld` stores every live block, both the `<head>` @graph and the blocks inside `<main>`. `phloop_head()` printed them all in `<head>`, and the snapshot (or `home.php`) printed the `<main>` ones again. The result was 2× FAQPage on 68 articles and 4× on `/blogs/drops/what-is-phloop`; 2× HowTo and 4× FAQPage on the product; 2× Blog on the blog index and pages; 2× Article and BreadcrumbList on the 14 repair-cost pages; plus `/`, `/pages/about`, `/pages/compare`, `/pages/specifications` and `/pages/how-it-works`. Search Console reports duplicate FAQ markup as an error. `parity.py` missed it because it compares only the *set* of types. | Fixed (seo-extra.php) |
| 2 | **major** | **og:image 404 on 30 pages** (all pages, policies, `/`, `/collections/all`, `/blogs/drops`). The captured value `https://www.phloop.com/cdn/shop/t/4/assets/product-on-hand-tether1.jpeg?v=…` became `http://localhost:8080/cdn/shop/…`. Cause: the importer's localize regex needed a quote or space after the URL, and a bare og:image value has none. | Fixed at runtime (seo-extra.php). The Content analyst has also fixed the importer regex; it takes effect on the next import. |
| 3 | **major** | **`/blogs/drops.atom` gave 404.** Live serves it, and every live blog page advertises it with `<link rel="alternate">`. Tag feeds `/blogs/drops/tagged/{tag}.atom` also gave 404. | Fixed (phloop-seo.php + alternate link in seo-extra.php) |
| 4 | **major** | **`/agents.md` gave 404**, although it is in the live sitemaps. `/sitemap_agentic_discovery.xml` gave 404 and was missing from the sitemap index. | Fixed (phloop-seo.php). **The content is generated; see Owner decisions.** |
| 5 | **major** | **WordPress feeds exposed duplicate content**: `/feed`, `/feed/atom`, `/rss`, `/blogs/drops/feed`, `/comments/feed`, per-post `/feed`, tag feeds, `/?feed=rss2` all gave 200. | Fixed: 301 to the Atom feed (or to the post) |
| 6 | **major** | **`/blogs/drops/page/2` gave 200** with the broken canonical `/blogs/drops/page/2?page=2`, duplicating `/blogs/drops?page=2`. `/page/2` gave 200 with a self canonical, duplicating `/`. | Fixed: 301 to `?page=N` and to `/` |
| 7 | **major** | **Uppercase URLs**: `/pages/FAQ`, `/blogs/Drops`, `/COLLECTIONS/ALL`, `/policies/REFUND-POLICY` and `/blogs/drops/tagged/CEIR` gave 200 with an *uppercase self canonical* (duplicates). `/PRODUCTS/…` and uppercase articles gave 404. | Fixed: 301 to lowercase |
| 8 | **major** | **`/collections/all/products/<handle>` and `/collections/bracelet-phone-holder/products/<handle>` gave 404.** Shopify serves these, and old links and Google know them. | Fixed: 301 to `/products/<handle>`, keeping `?variant=` |
| 9 | minor | `/blogs/drops/category/uncategorized` gave 200 with a self canonical (an indexable copy of all posts). `/?author=1` redirected first to `/blogs/drops/author/admin`, which revealed the admin user name, then redirected again. | Fixed: one 301 to `/blogs/drops` |
| 10 | minor | `/blogs/drops/<post>/embed` gave 200 (the WP oEmbed page). | Fixed: 301 to the post |
| 11 | minor | `/search` and `/search?q=` gave 404; Shopify serves a search page there. | Fixed: WP search, noindex, compact results |
| 12 | minor | `/account/login`, `/account/register`, `/account/recover`, `/account/addresses` and `/account/logout` (Shopify customer URLs) gave 404. | Fixed: 301 to the WooCommerce account and its endpoints |
| 13 | minor | `/products/<handle>.json` and `.js` gave 404 (Shopify public product JSON). | Fixed: Shopify-shaped JSON with `X-Robots-Tag: noindex` |
| 14 | minor | `?page=N` on an article, page or product gave 404 (WordPress read it as part N of a multi-page post). Shopify ignores it there. | Fixed: same page, canonical without the query |
| 15 | minor | `X-Pingback` header on every article. | Fixed: header removed, `pings_open` false |
| 16 | minor | JSON-LD Product offers were the captured copy, so a WooCommerce price or stock change would not show in structured data. That risks a Merchant Center or rich-result price mismatch. Prices are consistent today (₹499 to ₹1,919, all InStock). | Fixed: offers read from WooCommerce at request time |
| 17 | minor | Search Console, Google Images and old links know Shopify on-domain CDN URLs (`/cdn/shop/t/4/assets/…`, `/cdn/shop/files/…`). After the domain switch they would 404. | Fixed: 301 to the same file (theme asset or attachment by file name) |
| 18 | minor (test bug) | `parity.py` parsed live `<main>` with lxml, which carries an unclosed tag past `</main>` and counts the footer ticker as page text. After the Content analyst's correct snapshot fix, `/blogs/drops/delivery-mobile-girne-se-kaise-bachaye` "failed" at 0.81. | Fixed: `parity.py` cuts `<main>` at `</main>`, as `snapshots.py` does. Back to 107/108. |

Checked and fine with no change needed:

- `robots.txt`.
- The sitemaps: URLs and lastmod match live; image locs are now local.
- `?variant=<id>` (known and unknown ids): 200 with the bare canonical.
- `?utm_*` and `?replytocom` give the bare canonical.
- `/?p=`, `/?page_id=`, `/?cat=`, `/?tag=`, `/?product_cat=`, `/index.php/…`, `/?attachment_id=` give a 301 to the right URL.
- `/wp-sitemap.xml`, `/category/…`, `/author/admin`, date archives, `/shop`, `/product/…` and `/product-tag/…` give 404.
- Cart, checkout, account and search have exactly one `noindex, nofollow` robots tag.
- `/wp-json/` already sends `X-Robots-Tag: noindex`, and no `Link:` header leaks on pages.
- The 404 page gives a 404 status with the live 404 `<main>`.
- BreadcrumbList is present everywhere live has it, and there is a single Product and Organization per page.
- The 10 Shopify redirects give a 301 to their targets, and each target gives 200.

## Fixes made (my files)

- **`wp-content/themes/phloop/inc/seo-extra.php`** (new content):
  - Front end, for the queried object only: a `get_post_metadata`/`get_term_metadata` filter on `_phloop_json_ld` keeps block [0] (the live `<head>` @graph). It drops later blocks that the rendered `<main>` already prints, matched by a signature with URLs removed and HTML entities decoded. On the blog and tag pages, Blog blocks are dropped because `home.php` prints them.
  - The same filter refreshes Offer price and availability, and AggregateOffer low/high prices, from WooCommerce.
  - `_phloop_og_image` values on `/cdn/shop/` are mapped to the same local file.
  - The Atom `<link rel="alternate">` is printed on the blog, its tag pages and articles (as live does).
  - `X-Pingback` is removed.
  - Search results show an excerpt instead of each full article.
- **`wp-content/mu-plugins/phloop-urls.php`** (appended, existing code untouched):
  - At `parse_request`: 301s for `/collections/*/products/*`, uppercase paths, `/account/{login,register,recover,addresses,logout}` and `/cdn/shop/…`. `phloop_shopify_cdn_target()` does the CDN mapping.
  - At `template_redirect` priority 2 (before `redirect_canonical`): 301s for feeds, `/embed`, `/page/N` (blog and tag pages go to `?page=N`, the home page to `/`), category, author and date archives, and attachments (to the parent post).
  - `/search?q=` goes to WP search (an empty q gives an empty result page, not the home page).
  - `/products/<handle>.json|.js`.
  - `?page=N` is ignored on singular URLs.
  - No rewrite rules were added, so no flush is needed.
- **`wp-content/mu-plugins/phloop-seo.php`** (appended):
  - `/blogs/drops.atom` and `/blogs/drops/tagged/<tag>.atom` in Shopify's format: 30 newest entries, with the in-article product box removed and absolute image URLs.
  - `/agents.md`.
  - `/sitemap_agentic_discovery.xml`, now listed first in `/sitemap.xml` as live does.
- **`tools/test/seo_e2e.py`** (new) and **`tools/test/parity.py`** (`<main>` cut fix only).

Intentional behaviour changes (rule 6):

- Uppercase URLs and `/collections/*/products/*` now 301 to the canonical URL. Shopify answered 200 with a canonical; the redirect consolidates the URLs more strongly.
- WordPress-only URL kinds now 301.
- The live `/blogs/drops/tagged/phone-theft` (a tag no article carries; Shopify showed the unfiltered blog) now gives 404.

Database: no writes from my code. During testing I posted one contact form to check that `/contact` still works, then deleted that entry (id 968).

## Left for others (exact fixes)

**C1, major: Content & Data (`tools/import/import.php`, then re-import 5 objects).** Shopify CDN URLs remain *inside JSON-LD `<script>` blocks stored in page markup*. There they are JSON-escaped (`\/\/www.phloop.com\/cdn\/shop\/…`, `&width=`), so `phloop_localize()`'s regexes never match them. The affected pages:

- `/`, `/products/phloop-bracelet-phone-holder` and `/pages/how-it-works`: HowTo step images `//www.phloop.com/cdn/shop/t/4/assets/product-step-{wear-bracelet,tether-tab,phone-tethered}.jpeg`.
- `/pages/about`: Person image `…/cdn/shop/files/Nagendra_R_Phloop_Founder.png`.
- `/pages/specifications`: Product image `…/cdn/shop/files/phloop-bracelet-phone-holder-tab-phone_d3554c52-….png`.

Fix: in `phloop_localize()`, first run a `preg_replace_callback` over `#(<script[^>]*application/ld\+json[^>]*>)(.*?)(</script>)#s`. In the callback, `json_decode` the body, walk every string through the same two regexes (absolute form), and re-encode with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`. Until then my `/cdn/shop/` 301 makes these URLs resolve after the domain switch, and locally they load from live. `seo_e2e.py --only=crawl` turns green when this is done.

**C2, major: Hardening (`inc/hardening.php`).** All 69 posts carry `_pingme` and `_encloseme`, `default_pingback_flag` is 1, and WP-Cron is enabled. On the first cron run (on Hostinger, or locally) WordPress will send outgoing pingbacks to every site the articles link to. I closed *incoming* pings only. Fix: `remove_action( 'do_pings', 'do_all_pings', 10 );` and `add_filter( 'pre_option_default_pingback_flag', '__return_zero' );`. Optionally delete the `_pingme`/`_encloseme` meta in the importer.

**C3, minor: theme lead (`functions.php`).**

- `phloop_seo_title()` gives "PHLOOP | PHLOOP" on search. Add `if ( is_search() ) return 'Search: ' . get_search_query() . ' | PHLOOP';` before the fallback.
- `phloop_canonical()` builds the canonical from the request path, so any future 200 variant self-canonicalizes. Variants now redirect, but building it from `get_permalink()`/`get_term_link()` would be safer.
- Live collection pages advertised `/collections/<c>.atom` and `.oembed`, and the product page `/products/<h>.oembed`. These are not implemented and not printed locally, so nothing is broken. Port them only if wanted.

**C4, minor: Front-end.** `/cart` and `/account` have no `<h1>`. Search results print one `<h1>` per result (from `index.php`). Both pages are noindex.

**C5, info.** `/pages/assistant-data` gives 404. The on-site assistant is switched off on live and not loaded locally, and the URL is disallowed in robots.txt, so there is no SEO impact. The JSON needs porting before the assistant is enabled.

## Needs the owner's decision

1. **`/agents.md` content.** Shopify generates this file and it was not cached, so the local one is generated from the store's own data. It contains the definition line from llms.txt, the product with all 8 variants and their WooCommerce price, MRP, stock and links, and links to the key pages and policies. Please review the wording, or supply the live text.
2. **Tag pages** (`/blogs/drops/tagged/*`, about 105): indexable, as on live, but thin and not in any sitemap. Consider `noindex, follow`. Unchanged for now.
3. **robots.txt** now really blocks `/search` and `/pages/assistant-data`. The live line was merged and broken, so they were not blocked there. This was an existing choice in `phloop-seo.php`, flagged so it is confirmed.
4. **Redirect vs canonical** for `/collections/*/products/*` and uppercase URLs: I chose 301 (see above).
