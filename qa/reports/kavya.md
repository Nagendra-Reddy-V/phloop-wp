# Front-end & UX QA: Kavya Reddy

Scope: does the local WordPress copy (http://localhost:8080) look and behave like live phloop.com on phones (390×844) and desktops (1440×900)?

**Result.** All 11 key templates render at the same full-page height as live at both sizes. Pixel differences are under 0.2 % on most pages. The remaining differences come from timing (marquee position, lazy carousels) or are deliberate fixes, listed below. There are no blockers. I found 3 major issues and fixed all 3: missing images, stale images, and a cart badge and drawer that showed an empty cart. The search-result `<h1>` fix also reduced the search page to an excerpt list. One major issue in someone else's file is still open: a performance output filter breaks a script on the repair page (O1).

## How I tested

The scripts are in `tools/theme/qa/` (copies). The working copies are in `/tmp/claude-0/s/301904680759/scratchpad/kavya/`. All runs use Playwright in Node, Chromium headless, deviceScaleFactor 1.

| What | Script | Coverage |
|---|---|---|
| Errors, failed requests, off-site requests, broken images, horizontal overflow, `http://` references | `audit.js` | 107 URLs × 2 sizes: all 99 live-sitemap URLs except `/agents.md` and `/pages/llms*` (text), plus 4 policies, `?page=2`, a tag page, a 404, `/cart`, `/checkout`, `/account` |
| Full-page screenshots | `shoot.js local\|cached\|live` | The 11 key templates × 2 sizes |
| Pixel diff | `compare.py` | Threshold 24/255 per channel; reports differing row bands |
| Interactions | `interact.js local [forms]`, `cart.js` | 49 checks, plus the cart-drawer error paths |
| WooCommerce pages and search | `woo.js` | `/cart` (empty and with an item), `/checkout`, `/account`, `/search?q=` × 2 sizes |

The scripts need two inputs:
- `urls.txt`: the paths from `export/raw/seo/sitemap_*.xml`.
- `srcmap.json`: each attachment's `_phloop_source` mapped to its local file, built with `wp eval`.

The `cached` mode serves `export/raw` HTML offline as `https://www.phloop.com` and maps Shopify CDN images to the same local files. Nothing in this mode leaves the machine.

**Live budget.** I made 11 live page loads, 20 or more seconds apart: `/`, the product, `phone-theft-india`, `/blogs/drops`, both repair pages, `/collections/all`, `/pages/faq`, `/pages/contact`, `/policies/refund-policy` and a 404. Each load was one desktop context; the same page was then resized to 390 px for the mobile shot. All returned 200 or 404, with no challenge and no 429. GTM, analytics and Shopify monorail were blocked on those loads, so my visits are not counted. One load is left unused.

I also made about 45 GET requests to `cdn.shopify.com` theme-asset files (Shopify's file CDN, not the store), to fetch and compare images. `parity.py` and `parity.py --sitemaps` were run after the changes: 107/108 (only the deliberate anti-copying description), and sitemaps 99 = 99.

## Screenshots: `qa/screens/` (76 PNG, about 106 MB)

Pages: `home`, `product`, `article`, `blog`, `phone-repair`, `iphone-repair`, `collection`, `faq`, `contact`, `refund`, `404`.

For each page and each size (`desktop`, `mobile`) there are three files:
- `<page>__<size>__live.png`: live phloop.com today.
- `<page>__<size>__local.png`: the local copy after my fixes.
- `<page>__<size>__diff.png`: the local page faded, with differing pixels in red and any height difference in yellow.

There are also WooCommerce and search pages, local only: `woo-{cart,cart-empty,checkout,account,search}__{desktop,mobile}__local.png`.

What the remaining diffs are:
- **Rows 56–79 on every page.** The announcement marquee, which is at a different position in each shot.
- **Home and product, desktop, scenario cards.** Lazy images that had not painted when the shot was taken. They are blank on some cards on both sides. I checked all 12 load (`complete`, `naturalWidth>0`).
- **Home, mobile.** Live is 414 px wide because of the overflow bug; local is now 390 px (F4). Everything shifts, so this diff is large by design.
- **Live mobile shots** are a resized desktop page, not a mobile emulation. So the hero picture and the "Hi, I'm PHLOOP" bubble can differ.

## Issues found

| # | Sev | Issue | Status |
|---|---|---|---|
| F1 | major | **9 theme images 404 locally**: `scenario-{delivery-rider,signal,hands-full,rain,gym,queue}.jpg`, `case-compatibility-types.jpg`, `product-fidget-swivel.jpeg`, `product-bracelet-worn-steel.jpeg`. They were uploaded to the live theme in the Shopify admin, never committed to `phloop-theme`. They appear as blank cards on `/`, the product page and `/pages/delivery-partners`. | Fixed |
| F2 | major | **2 images differ from live**: `product-step-wear-bracelet.jpeg` and `product-step-phone-tethered.jpeg` (How-it-works steps 1 and 3 on `/`, the product page and `/pages/how-it-works`). They were re-shot on Shopify; the repo copy is old. Found with live load 1. | Fixed |
| F3 | major | **Header cart badge and drawer always showed an empty cart after any page load**, even with items in it. The Liquid-era markup is static (`0`, hidden) and `theme.js` only fetched `/cart.js` after an add. **Live has the same bug.** | Fixed (deliberate behaviour change) |
| F4 | minor | **Mobile sideways scroll at 390 px**, live and local: `/` (specs grid, 414 px), `/pages/about` (448), `/pages/why-phloop` (436), `/pages/delivery-partners` (415). | Fixed (deliberate) |
| F5 | minor | **Policy pages ran wider than live.** Shopify injects `policy-0e156355.css` (`.shopify-policy__container{max-width:65ch…}`). The local refund page was 259 px shorter on mobile. | Fixed; now equal height |
| F6 | minor | **Cart drawer `+` button clipped**, fully hidden at quantity 10 or a 5-digit price. Cause: the global 44 px button minimum squeezes the qty pill. Same on live. | Fixed |
| F7 | minor | **Cart drawer kept `aria-hidden="true"` while open**, and focus did not move into it. Same on live. | Fixed |
| F8 | minor | **Skip link**: `<main>` was not focusable, so focus stayed on `<body>`. | Fixed |
| F9 | minor | **Cart errors** (Arjun M5): a 422 still showed "Added ✓"; a stale line gave a TypeError and a blank badge. | Fixed (Arjun's fix) |
| F10 | minor | **`/cart`, `/checkout`, `/account` had no `<h1>`; search printed one `<h1>` per result** (Priya C4). | Fixed |
| F11 | minor | **`parts/home-ld.json` logo on `/cdn/shop/…`** (Sneha), because `extract_shell.py` missed JSON-escaped `\/` URLs. | Fixed |
| F12 | minor | **Cart drawer HTML** used `item.url`, `item.image` and `item.key` unescaped (Rahul m10). | Fixed |
| O1 | **major** | **The performance HTML filter breaks a script on `/pages/phone-screen-repair-cost`.** See "Left for others" 1 for cause, effect and fix. | Open: performance owner |
| O2 | minor | **`global-styles-inline-css` (9.6 KB of block-editor CSS) still prints in `<head>`** of every snapshot page, despite the dequeue in `functions.php`. No visual effect found. | Open: functions.php / performance owner |
| O3 | minor | **Shopify CDN URLs inside JSON-LD stored in page `<main>`** (Priya C1): still present, 3 each on `/`, the product page and `/pages/how-it-works`, and 1 each on `/pages/about` and `/pages/specifications`. Priya's `/cdn/shop/` 301 covers them after launch. | Open: content owner |
| O4 | info | The old `phloop-theme` repo is not the live theme: the 9 assets in F1 are missing and the 2 in F2 are outdated. | Owner |

**Checked and fine** (the same as or better than live):
- No JavaScript errors on any of the 107 URLs at either size.
- No mixed content and no `http://` references.
- No Shopify CDN requests from local pages: the product `pdpData` was fixed by someone else during my run.
- All 30 header, mobile-menu and footer links return 200.
- The off-site requests are the same as live: the Google "preferred source" widget on articles, and the repair page's Apps Script news feed and favicons.

### Interactions (49/49 pass locally after fixes)

- **Mobile menu:** opens and closes with the button, Escape and a tap on the backdrop. `aria-hidden` toggles, the body scroll locks, and it holds 9 links. On desktop the nav is visible and the toggle hidden.
- **Announcement bar** links to the product and its marquee runs. **Befikar ticker** is present, animated and linked.
- **Sticky mobile bar** appears after scrolling on `/` and on the product page. It hides on articles, blog, cart, checkout and account, as on live.
- **Cart drawer:** opens from the header; closes with the button, the overlay and Escape. Focus moves into it and back.
- **Product page:** next arrow and thumbnails change the image; pack buttons select; `<details>` accordions open.
- **FAQ** (home and `/pages/faq`): opens, closes and works with the keyboard. **Utility tabs** switch panels.
- **Repair pages:** the model search filters the table (106 → 3 rows for "iPhone 15") and shows an empty state. The cost-of-drop calculator works from chips and typed input. The photo carousel advances. The iPhone page model search is present.
- **Keyboard:** the first Tab shows the skip link. A focus ring is visible on the first stops (outline).
- **Forms:** the success state shows after the redirect for:
  - contact (`?contact_posted=true#ContactForm`: "Thanks for reaching out!")
  - moments (`#MomentForm`)
  - blog newsletter (`?customer_posted=true#blog-newsletter`)
  - article newsletter
  - repair sign-up (`#rbrand-capture`: "Done. One note, nothing more.")

**Cart and checkout** (opening only; buying is Arjun's):
- An 11th add over the 10 cap now shows "Could not add - see cart" (the full reason is in the tooltip) and the drawer re-syncs.
- A stale line pressed in a second tab re-syncs without errors.

### WooCommerce pages

On cart, checkout and account, WooCommerce's block markup sits well inside our shell, with Arjun's brand buttons and no sideways scroll at 390 px (screenshots: `woo-*`). My additions:
- the headings "Your *cart*" (the Shopify cart title, same style), "Checkout" and "Account";
- a search page with one `<h1>` and a linked `<h2>` plus excerpt per result.

Cosmetic leftovers for later (not changed):
- the default WooCommerce "Remember me" checkbox;
- the generous top spacing above the title;
- the page title "Account", where Shopify said "Login".

## Fixes made (my files, plus theme.js and assets as noted)

- **`tools/theme/fetch_assets.py` (new):**
  - Finds the theme-asset URLs in the cached live pages and downloads any missing file from `cdn.shopify.com` into `assets/`.
  - `--refresh` also replaces files whose pixels differ from the version live uses.
  - Run once: **added** the 9 files in F1; **replaced** the 2 files in F2.
  - This adds and changes files in `assets/`, which is not in my list. Flagging it for review. The performance image cache picked up the new files (its key uses size and mtime).
- **`tools/theme/extract_shell.py`:** handles JSON-escaped asset URLs. In `parts/home-ld.json` they become `https:\/\/www.phloop.com\/wp-content\/themes\/phloop\/assets\/…`, which `phloop_here()` points at the serving host. In HTML parts they become `{{assets}}`. Re-ran it: the only change is `parts/home-ld.json` line 13 (the logo). All other parts came out byte-identical.
- **`inc/frontend.php`:** CSS printed after `base.css`. The snapshot parts are untouched.
  - F4, phones only: wrap the long About and Why CTA buttons; specs grid `minmax(0,1fr)` with a smaller value font; wrap the delivery-partner pack tags.
  - F5: Shopify's policy CSS, on `/policies/*` only.
  - F6: the cart-drawer qty pill.
  - Styles for the new titles and the search results.
- **`header.php`:** `<main … tabindex="-1">` (F8).
- **`index.php`:** one `<h1>` on cart ("Your *cart*"), checkout and account; the search page gets one `<h1>` and `<h2>` links per result (F10).
- **`assets/theme.js`** (the coordinator allowed Arjun's fix; the rest is in the same file):
  - `cartJson()` for `/cart/add.js` and `/cart/change.js`: an HTTP error re-syncs the cart and rejects with Shopify's description (F9).
  - The cart opens and fills from `/cart.js` when the drawer is opened, and on load when the `woocommerce_items_in_cart=1` cookie is set (F3). A server-printed count was not used because it would be wrong under Hostinger page caching.
  - A MutationObserver keeps `aria-hidden` in step with the drawer and manages focus (F7).
  - `cartEsc()` on the URL, image and key (F12).

## Left for others

1. **Performance owner, `inc/performance.php` (O1).** In `phloop_perf_rewrite()`, the `preg_replace_callback( '/<img\b[^>]*>/i', …)` also matches `<img>` markup inside inline `<script>` strings.
   - **Where it breaks:** the repair page's news-grid template `'<img … src="' + esc(logo) + '">'`. `phloop_perf_set_attr()` rewrites its `src` with `esc_attr()`, which produces `src="&#039; + esc(logo) + &#039;"`.
   - **Effect:** publisher logos in the "in the news" cards are broken images, and each one makes a 404 request to `/pages/'%20+%20esc(logo)%20+%20'`.
   - **Scope:** it is the only page affected; I searched all sitemap pages for `&#039; +`.
   - **Fix:** leave `<script>…</script>` bodies out of the rewrite, or at least return the tag unchanged when its `src` contains `'` or `+`.
2. **Functions or performance owner (O2).** Find why `global-styles` survives the dequeue on snapshot pages.
3. **Content owner (O3).** Finish C1 from Priya's report.
4. **Before launch:** delete Form entry **972** ("Contact - qa-kavya@example.com", my one real test submission). My other form posts filled the hidden honeypot field, so they got the quiet "thanks" and stored nothing. The cart was cleared after the tests.

## Needs the owner's decision

1. **F3, F4, F6 and F7 change behaviour from live** on purpose, because they are bugs there too. Is that OK? Should the same fixes go to the Shopify theme while it is still live?
2. **Article buy box:** hidden by the live CSS on every size (Arjun's minor). Keep it hidden?
3. **`qa/screens/` is about 106 MB of PNG.** Commit it, or keep it out of git?
