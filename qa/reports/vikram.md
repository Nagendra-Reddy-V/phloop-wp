# Performance QA: Vikram Nair (Web Performance)

Scope: the local copy (http://localhost:8080) should be at least as fast as live Shopify. I measured 7 pages on mobile and desktop and compared them with the cached live HTML (`export/raw/html`, `export/raw/blog`). I fixed what belongs in my file and wrote down the production setup for Hostinger.

Files I changed: `wp-content/themes/phloop/inc/performance.php` (new code). New tools: `tools/perf/measure.js` and `tools/perf/image_audit.py`. I changed nothing else. Nothing is committed.

## Result

All numbers come from the same harness with fixes off and on, run back to back. Each figure is the median of 3 runs. The harness gzips text, as LiteSpeed will in production. "Initial" means the page load without scrolling, as Lighthouse measures it. "Scrolled" adds what a reader downloads by scrolling to the end of the page.

**Mobile** (390 px @2x, 4x CPU slowdown, 150 ms RTT, 1.6 Mbps)

| Page | Initial KB (img) before → after | Scrolled KB before → after | LCP ms before → after | Render-blocking |
|---|---|---|---|---|
| `/` | 507 (370) → **212 (75)** | 3561 → **1111** | 2828 → **1284** | 0 → 0 |
| `/products/phloop-bracelet-phone-holder` | 637 (455) → **325 (183)** | 3249 → **1030** | main image never shown without the live CDN (see B2) → **~1781** (image) | 2 (jQuery, jquery-migrate) → **0** |
| `/blogs/drops/how-to-stop-dropping-your-phone` | 384 (274) → **169 (58)** | 571 → **310** | 1832 → **1072** | 0 → 0 |
| `/blogs/drops` | 458 (357) → **253 (152)** | 965 → **581** | 2272 → **1488** | 0 → 0 |
| `/pages/phone-screen-repair-cost` | 314 (199) → **129 (13)** | 399 → **162** | 660 → 600 (text) | 0 → 0 |
| `/pages/iphone-screen-repair-cost` | 309 (203) → **121 (15)** | 309 → **140** | 576 → 592 (text) | 0 → 0 |
| `/collections/all` | 364 (257) → **181 (73)** | 434 → **191** | 1708 → **1088** | 0 → 0 |

**Desktop** (1350 px @1x, 40 ms RTT, 10 Mbps)

| Page | Initial KB before → after | LCP ms before → after |
|---|---|---|
| `/` | 944 → **292** | 776 → **316** |
| product | 684 → **353** | ~569 → **~308** |
| article | 384 → **164** | 364 → **272** |
| `/blogs/drops` | 831 → **490** | 492 → **308** |
| phone repair cost | 314 → **124** | 296 → 260 |
| iPhone repair cost | 309 → **116** | 276 → 264 |
| `/collections/all` | 434 → **185** | 524 → **288** |

CLS is 0 to 0.001 everywhere, before and after: width and height attributes are kept. Request counts are unchanged except on the product page (25 → 22: no jQuery or WooCommerce JS). On the home page, mobile, the 10th request is the hero preload. FCP did not change (500–660 ms mobile): CSS is inlined, as on live, and nothing is render-blocking.

How this compares with live: the local pages now ask for the same widths as the live Liquid did (for example `_1000x`/`_760x`, `width=640/700/1100`), and they get WebP, as Shopify's CDN sent to Chrome. The image bytes should therefore be about the same as live. I could not measure live bytes: the rules allow no live loads for my role, so **live numbers are not verified**. The HTML is 80 KB gzipped for the home page, about the size of live's 486 KB raw HTML compressed.

Commands:
```
node tools/perf/measure.js --runs 3 --out /tmp/claude-0/s/301904680759/scratchpad/vikram/ab-on.json      # all 7 pages, both profiles
python3 tools/perf/image_audit.py [paths]                    # local image widths vs the widths live asked for
python3 tools/test/parity.py                                 # 108 compared, 1 with differences (the known anti-copying &quot;)
python3 tools/test/parity.py --sitemaps                      # live 99 URLs, local 99 URLs
```
The "before" column comes from the same harness. For that run only, I turned `performance.php` off for about 15 minutes with an early `return;`, then restored it. I checked that it is restored: the marker is gone and the pages show `phloop-img` URLs. My very first baseline, taken before any fix, was slightly worse again, because 7–9 theme images were still missing then (see B3).

## Issues found

| # | Sev | Issue | Status |
|---|---|---|---|
| B1 | **blocker (perf)** | **Every image was the full-size original.** The importer stripped Shopify's `_1000x`/`&width=` and pointed theme assets at the originals. Library images went to the nearest WordPress size, often 2–4x too big. srcsets listed the *same* full file under 520w/760w/1000w/1400w. Examples: the header logo is 147 KB PNG (724 px) on **every page**, shown at 99 px (live: `_200x`). Gallery thumbnails at 64 px were 960–1289 px JPEGs, 100–130 KB each. Avatars at 34 px were 240–300 px files. Step images were 1200 px (live 600). The home hero was 1448 px for every srcset entry. | **Fixed** (performance.php), see "Fixes" |
| B2 | **blocker** | **The product page's main image came from the live store.** `#pdpData` (variant JSON in the product snapshot) still held JSON-escaped `\/\/www.phloop.com\/cdn\/shop\/files\/…png?width=1100`. On load, the variant script compares that URL with `#pdpMain`, sets the image to `opacity:0` and waits for the live URL to load. Locally, with live blocked, the main product image **stays invisible**. With live reachable, it is a cross-origin dependency on Shopify. After the domain switch it depends on Priya's `/cdn/shop` 301 (an extra hop, and the image stays hidden until then). Note: my first measurement runs did load this one image URL from the live CDN before I noticed. The measure tool now blocks all phloop.com/Shopify requests. | **Fixed at output** (rewrites those URLs to the local WebP). The stored data is still wrong, see "For others" |
| M1 | major | jQuery + jquery-migrate were render-blocking on the product page. WooCommerce enqueued `wc-single-product` for its gallery, tabs and reviews, but the page is the live snapshot and uses none of them. | **Fixed**: dequeued on the snapshot product page. Checked: gallery, thumbnails, material/pack switch and lightbox still work, with no console errors |
| M2 | major | The LCP image was not preloaded with its srcset (home: plain full-size href). The product, article and blog pages had no preload, and live preloaded the product image. On `/collections/all` the LCP image (first card) is `loading="lazy"` (also on live). | **Fixed**: the home preload has resized `href` + `imagesrcset`/`imagesizes`, as live. A preload is added for the first `fetchpriority="high"` image in `<main>`. The first collection card is eager + `fetchpriority="high"`. Deliberate change from live; invisible to the visitor |
| M3 | major | A missing file under `/wp-content/` was answered by a full WordPress 404 page, 165 KB HTML each. At my first baseline the home page had 7 of these (missing `scenario-*.jpg`, `product-bracelet-worn-steel.jpeg`, …). | **Fixed**: a missing static file under `/wp-content/` or `/wp-includes/` now gets a 9-byte 404 (`/cart.js`, `/products.json` are unaffected, checked). Someone else has since added the 10 missing theme images (untracked files in `assets/`, 15:55) |
| m1 | minor | Speculative prefetch (WordPress 6.8+) could prefetch `/cart`, `/checkout`, `/account/*` on pointer-down. | **Fixed**: excluded, with `/*.js` and `/*.json` |
| m2 | minor | WooCommerce's `<noscript>` gallery style was printed on every page. | **Fixed**: removed outside cart/checkout/account |
| m3 | minor | The cart API (`/cart.js`) returns a 300x300 JPEG for a 68 px cart-drawer thumbnail (~15 KB). | Open, Arjun's file (see below) |

Checked and fine: no emoji script, no oEmbed discovery, no `wp-embed`, no block-library or WooCommerce CSS on normal pages. Cart fragments are dequeued. `theme.js` is loaded once (defer). No render-blocking resource on any of the 7 pages after the fix. CLS is 0. The inline CSS (89 KB) matches live. jQuery and the full WooCommerce blocks stack load only on `/cart`, `/checkout` and `/account`, which is expected.

## Fixes (performance.php)

- **Right-sized images at output time.** Front-end HTML except cart, checkout and account goes through one output buffer. Every `<img>` src/srcset, image preload and product `data-full` that points at a theme asset or an upload is rewritten to a resized **WebP** copy. The copy is made once with the WordPress image editor (GD) from the original file and stored in `uploads/phloop-img/` (about 20 MB, 447 files for the whole site). Its name carries a hash of the source, e.g. `scenario-creators-760w-a0d97797.webp`, so it can be cached for a year and changes when the source changes. Widths:
  - `Nw` srcset entry: an N px copy
  - `2x` entry: 2 × the width attribute
  - `src`: the width attribute ×2 below 150 px, ×1.5 below 400 px, else ×1
  - These match the widths live asked for: logo 99 → 198, avatar 36 → 72, related post 320 → 480, blog card 640, collection card 700, product image 1100. Never upscaled.
  - width, height, alt, sizes, loading, decoding and fetchpriority are unchanged, and the srcset descriptors are kept as on live.
  - A resize budget per request (80 images or 10 s) keeps a cold cache from stalling a page. Anything left is made on the next view. Any error falls back to the original URL.
  - Switches: `phloop_perf_images` (all of it) and `phloop_perf_webp` (keep JPEG/PNG).
- **LCP preload** as described in M2.
- **`#pdpData` live-CDN URLs → local copy** (B2), matched by the importer's `_phloop_source` key. Both the new `files/x.png` form and the old full-URL form are matched.
- **No jQuery on the product page** (M1). **Tiny 404 for missing static files** (M3). **Speculation-rules exclusions** (m1).
- Checked on all 104 URLs from `data/urls.json`: no `<img>` still points at an original theme asset or upload, and no request goes to phloop.com or Shopify (the measure tool blocks and counts them: 0).
- Interaction with teammates' code: Rahul's headers (`hardening.php`, sent at `init`) and Priya's JSON-LD and og:image handling (`seo-extra.php`, metadata filters and `wp_head`) do not touch what my buffer changes. My buffer touches `<img>`, image preloads, `data-full` and the `#pdpData` script only, and never `ld+json`, meta tags or headers. The headers are still present after my change (checked with `curl -I`), and parity is unchanged.

## For others (not my files)

1. **Content (Sneha), `tools/import/import.php` `phloop_localize()`**: JSON-escaped URLs (`\/\/www.phloop.com\/cdn\/shop\/…`, `&`) are not localised. The DB scan in sneha.md reports 0 `/cdn/shop/`, but the product `_phloop_snapshot` still holds them in `#pdpData`, as do the inline JSON-LD on `/`, `/pages/how-it-works`, `/pages/about` and `/pages/specifications` (Priya's C1). Proposed fix: before the two regexes, run a callback over `<script …>(.*?)</script>` blocks whose body is JSON (`#pdpData`, `ld+json`). In it, `json_decode` the body, run the same regexes on every string value, and re-encode with `JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE`. Once this is done, my `#pdpData` rewrite does nothing and can stay as a safety net.
2. **Commerce (Arjun), `mu-plugins/phloop-cart-api.php` ~line 369**: `wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' )` gives 300x300 for a 68 px drawer image. `'thumbnail'` (150x150) would be enough. Minor.
3. **Program lead, `functions.php` `phloop_gtm_head()` (production only)**: the dataLayer push prints `cart_total`, `cart_items` and `logged_in` into the HTML. With page caching (below), the first visitor's values are cached and served to everyone. The theme already fetches `/cart.js`, so push the cart values from JS after that fetch, or vary the cache on the WooCommerce cart cookie. **Needs a decision before going live with LSCache.**
4. **Uploads backup / migration (Sneha's migration notes)**: `uploads/phloop-img/` is a cache. It can be copied or left behind; the pages rebuild it on first view, and one crawl of the sitemap warms it (about 1 minute here).

## Production setup for Hostinger (recommendation, not tested here)

There is no LiteSpeed here, so none of this was verified locally.

- **Compression, HTTP/2/3**: LiteSpeed does gzip/brotli and HTTP/3 itself. Do not add PHP compression.
- **LiteSpeed Cache plugin**
  - *Cache*: on. Cache logged-in users: off. Cache REST API: off. Cache mobile (separate mobile cache): **off**, because the HTML is the same for every device. Public TTL 604800 (a week). Content changes rarely and purges handle edits.
  - *Purge*: on product or post update, **Purge All**. Every page carries the product price (sticky bar, `PHLOOP_MRP`, buy boxes). Purge All after each importer run or theme change.
  - *Excludes* (Do Not Cache URIs): `/cart`, `/cart/`, `/cart.js`, `/cart/add`, `/cart/add.js`, `/cart/change.js`, `/cart/update.js`, `/cart/clear.js`, `/checkout`, `/account`, `/products.json`, `/contact` (POST anyway), `/wp-json/`, `/?wc-ajax=`. Do-not-cache query string: `wc-ajax`, `add-to-cart`. LSCache's WooCommerce module already skips cart, checkout and my-account and sets the cart vary cookie. Keep that on. See item 3 above before enabling the page cache.
  - *Browser cache*: on, TTL 31536000. Resized images have hashed names, and `theme.js`/favicons carry `?v=`. Fonts carry no version: if a font file is ever replaced, rename it.
  - *Page Optimization*: leave **off**. That covers CSS/JS minify and combine, "Load CSS Async", UCSS/CCSS, JS defer/delay, Guest Mode and **Lazy Load Images**. The CSS is already inline, `theme.js` is already deferred, and LSCache lazy-load would swap `src` for `data-src` and undo the eager, high-priority LCP image and its preload. HTML minify brings little after gzip. Optional.
  - *Image Optimization*: not needed for page images (already WebP and resized). "WebP replacement" can stay off. If turned on, it only affects images WordPress renders (cart and checkout thumbnails).
  - *Object cache*: on, with Hostinger's Memcached or Redis (hPanel, Business plan or higher). Settings: LSCache → Cache → Object. Helps WooCommerce, cart, checkout and admin, which page cache cannot serve.
  - *Heartbeat*: off on the front end, 60 s in the backend.
- **WP-Cron**: set `DISABLE_WP_CRON` and add an hPanel cron every 5 minutes (`wget -q -O - https://www.phloop.com/wp-cron.php`), so Action Scheduler does not run inside visitor requests.
- **.htaccess** (optional, saves the WordPress boot that my 404 short-circuit still needs): before the WordPress block,
  ```
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteRule ^wp-(content|includes)/.+\.(jpe?g|png|gif|webp|avif|svg|ico|css|js|woff2?|mp3|mp4|pdf)$ - [R=404,L,NC]
  ```
- **After deploy**: Purge All, then crawl the sitemap once (warms both the page cache and `phloop-img`). Then run `node tools/perf/measure.js --base https://staging-host` against staging. It works against any host, and the live store stays blocked.
- **CDN**: Hostinger CDN or QUIC.cloud is optional. If enabled, it must honour the same no-cache rules for `/cart*`, `/checkout`, `/account*` and `*.js` cart endpoints.

## Owner decisions

- **WebP everywhere.** Page images are now always WebP, as Shopify's CDN sent to modern browsers. This drops support for browsers without WebP (Safari before 14, about 2020). Revert with the `phloop_perf_webp` filter if needed.
- **First collection card eager.** It is now eager + high priority (live lazy-loaded it). This is invisible to visitors and improves mobile LCP by about 0.6 s.
- **GTM dataLayer vs page cache** (item 3 above).

## Open / not verified

- Live byte counts and live LCP were not measured (no live loads for my role), so "at least as fast as live" rests on matching widths, WebP and the same markup.
- Product-page LCP on mobile is an estimate (`~`). Chrome reports no LCP entry there, most likely because the gallery script scrolls the thumbnail strip on load, which ends LCP recording. The tool then takes the later of FCP and the time the largest image in the first viewport finished downloading. A trace without throttling showed `#pdpMain` as the LCP element.
- Timings are lab numbers on a shared dev box: TTFB ~150 ms from PHP's built-in server, with other team members' tests running at the same time. Bytes, request counts and render-blocking counts are reliable; milliseconds are for comparison only.
- WebP quality is 80 for photos and 88 for PNG artwork. I checked it visually on the home hero, logo and product image only.
