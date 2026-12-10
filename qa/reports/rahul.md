# Security & code quality: Rahul Verma

Scope: everything a visitor can reach on http://localhost:8080, plus the custom code (`wp-content/mu-plugins/*.php`,
`wp-content/themes/phloop/**/*.php`, `tools/local/router.php`, `tools/import/import.php`).
Date: 2026-12-10. Working tree as it stood (other team members were editing cart-api, urls, seo, import at the same time).

## What I ran
- The `code-review` skill (medium) on the custom code: 10 findings, listed below with what I checked myself.
  `security-review` only reviews the pending changes on a branch, so I did the security review by hand: I read every
  custom PHP file, the theme's JS sinks (`theme.js`, `phloop-assistant.js`) and all `$_GET`/`$_POST`/`$_SERVER` use.
- curl probes of about 50 WordPress, WooCommerce and Razorpay URLs (users, author, xmlrpc, login, readme, debug.log,
  directories, `/wp-json/` index, wc/v3, Store API, 1cc, oEmbed, feeds) and of the response headers and cookies.
- A reflected-XSS sweep (a `"><xss1>'` payload in 15 URL and parameter positions): nothing was reflected unescaped.
- Fuzzing of `/contact` (array fields, a hostile Referer, `_wp_http_referer`, anchor injection, header injection) and of
  the cart API (array, JSON-object, negative and huge quantities, a `price` field, non-product ids, GET versus POST).
- WP-CLI reads only: options (registration, comments, pings, Woo signup), users, plugins.
- After the fixes: the same probes again, a Playwright run (fetch `/cart/add.js` from the product page, newsletter form
  submit, cart page, no CSP or Permissions-Policy console errors), admin login, `users/me` with a valid nonce,
  `python3 tools/test/parity.py` and `--sitemaps`.
- Test writes I made and then removed: 4 form entries (deleted) and the 127.0.0.1 rate-limit and login-lock transients
  (deleted).

Parity after my changes: **106/108**. The two differences are (1) the anti-copying `&quot;` (expected) and
(2) `/blogs/drops/delivery-mobile-girne-se-kaise-bachaye`, where main text matches at 0.81. That one is **not from
my files**: the stored `_phloop_snapshot` of post 93 itself lacks the ticker text ("Wet hands drop phones…") that the
live page has. It comes from the concurrent snapshot/import work (`data/snapshots.json` and `import.php` are modified
in the tree). Sitemaps: 99/99.

## Findings

### Blocker (must be fixed before go-live)
| # | Issue | Status |
|---|---|---|
| B1 | **Admin account takeover surface.** The admin login is `admin`, and three things leaked it: `/wp-json/wp/v2/users` (logins `admin`, `nagendrar`), `/?author=1` (redirected to `/blogs/drops/author/admin`), and the login page's errors ("password for the username admin is incorrect" / "username X is not registered"). There was no limit on login attempts, and XML-RPC was fully on (`system.multicall`, `pingback.*`), which allows brute force in bulk. | **Fixed in code** (hardening.php): REST users endpoints return 401 when logged out; `?author=` and author archives go to `/blogs/drops`; oEmbed author fields are removed; one generic login error; 5 failures per IP lock that IP out for 15 min (wp-login and the My account login); application passwords off; XML-RPC returns 403 and the X-Pingback header is gone. **Still open:** the production admin must not be called `admin` (launch checklist). |
| B2 | **Debug output and logs public.** Local `wp-config.php` has `WP_DEBUG` + `WP_DEBUG_LOG`, and `/wp-content/debug.log` is downloadable (26 KB, with full server paths, SQL and backtraces). | Config, not code: launch checklist. It must not be carried to Hostinger. |
| B3 | **No security headers** (no nosniff, frame protection, referrer policy or HSTS), and `X-Powered-By: PHP/8.3.6` was sent. | **Fixed** (hardening.php `init`): `X-Content-Type-Options`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` (camera/mic/geolocation/usb off), CSP `frame-ancestors 'self'; base-uri 'self'; object-src 'none'` (no script rules, because the snapshots have inline JS), `Strict-Transport-Security: max-age=31536000` only when `is_ssl()`, and `X-Powered-By` removed. |

### Major
| # | Issue | Status |
|---|---|---|
| M1 | `POST /contact` with `contact[email][]=x` → **HTTP 500** (fatal TypeError in `sanitize_email`, with the path in the log). The same applied to `form_type[]`, `phloop_anchor[]` ("Array" warning) and array field values. | **Fixed** (forms.php): every field is coerced to a string. |
| M2 | The rate limit (10 per hour per IP) **silently dropped real messages** and still showed "thanks". Mobile CGNAT, offices, or a proxy in front of Hostinger put many customers on one IP. | **Fixed**: the first 10 per hour are normal. Posts 11–50 are **saved**, titled `[Check] …`, and not emailed. Beyond 50 per hour they are dropped. The IP comes from `phloop_client_ip()`, which honours `PHLOOP_CLIENT_IP_HEADER` if set in wp-config (e.g. `HTTP_CF_CONNECTING_IP` behind Cloudflare). |
| M3 | **Spam**: the only bot check was a JS-injected honeypot, which a bot that never runs JS skips. | **Fixed**: the theme script also adds `phloop_js=1`. A post without it is saved as `[Check] …` and not emailed. Nothing is lost, and the inbox stays clean. |
| M4 | **CSRF**: any website could POST to `/contact` (spam sent through visitors' browsers) or to the cart endpoints (fill or empty a visitor's cart). Shopify's cart API has no token by design. The real risk is nuisance, not money: prices are always server-side. | **Fixed with an Origin check**: a POST whose `Origin` names another host gets 403 on `/contact`, `/cart`, `/cart/add`, `/cart/add.js`, `/cart/change.js`, `/cart/update.js`, `/cart/clear(.js)`. Requests without an Origin, or with `Origin: null`, are let through on purpose so no real customer is blocked. Same-site fetch and form posts were checked in Chromium and work. |
| M5 | **Comments and pingbacks open**: `default_comment_status=open`, `default_ping_status=open`, 69 posts with pings open, 1 post with comments open. The theme shows no comments, so spam would collect unseen. | **Fixed in code** (no DB writes): `comments_open`/`pings_open` return false, and the defaults read as closed. This also turns off WooCommerce product reviews, which nothing displays. |
| M6 | **Razorpay Magic Checkout (`/wp-json/1cc/v1/*`) routes are public** although Magic Checkout is off. `order/create` returns internal PHP error text ("array_filter(): Argument #1…"). | **Fixed**: the `/1cc/` routes are removed unless Razorpay's `enable_1cc` is on. |
| M7 | **Local server path traversal** (`tools/local/router.php`, not mine): `GET /%2e%2e/%2e%2e/tools/import/import.php` **executes** a PHP file outside the docroot. `serve.sh` binds `0.0.0.0`, so this is reachable from the LAN. Through the router (Apache rules do not apply), `.ht.sqlite` (the whole DB) is downloadable for anyone who knows the hashed folder name, and so is `debug.log`. Local only, never deployed. | **Owner: whoever owns tools/local.** Fix: at the top of router.php add `if (preg_match('#(^|/)\.\.(/|$)#', $path) \|\| preg_match('#/\.ht|\.log$#', $path)) { http_response_code(404); return true; }`, and use `rawurldecode` instead of `urldecode` (`+` in file names). Do not use `realpath` for this check: the theme and mu-plugins are symlinks outside the docroot. In serve.sh, bind `127.0.0.1:$PORT` unless LAN access is wanted. |
| M8 | **Canonical follows the requested case** (functions.php:139, `phloop_canonical`): `/Pages/About` returns 200 with `canonical=/Pages/About`. That creates duplicate URLs for Google. | **Owner: functions.php / SEO.** Build the canonical from the queried object (`get_permalink()` / `get_term_link()` / the posts page), keep `?page=N` for the blog, or 301 any path whose lowercase form differs. |
| M9 | **New pages print raw block markup** (functions.php:107, `phloop_snapshot`): every `is_page()` returns `post_content` unfiltered, so a page made later in wp-admin shows `<!-- wp:… -->` and literal shortcodes, with no title. | **Owner: functions.php.** Return the content only for imported snapshot pages (a marker meta set by the importer). Otherwise return `null` so index.php runs the loop. |

### Minor
| # | Issue | Status / owner |
|---|---|---|
| m1 | Version leaks: `?ver=11.3.1` and `-wc.11.3.1` on WooCommerce assets, and `<generator>…?v=7.2` in `/feed`. | **Fixed**: the generator is removed, and asset `ver` values that contain the WP or WC version are replaced by a salted hash, so cache-busting still works. `readme.html`, `license.txt` and plugin `readme.txt` are static files: see the .htaccess below. |
| m2 | `DISALLOW_FILE_EDIT` not set. | **Fixed** in hardening.php (if wp-config has not defined it): `theme-editor.php` returns 403. Also put it in wp-config (checklist). |
| m3 | Mail subject built from a free-text field (`contact[Form]` kept newlines). It was not exploitable (PHPMailer strips CR/LF and Reply-To is a validated email), but it was untidy. | **Fixed**: `sanitize_text_field`. Field count is capped at 20, key length at 40, and value length at 5000 characters. |
| m4 | Cart quantity: before the commerce rework, `quantity=-5` added 5 and `quantity=1e20` gave a quantity of 9.2e18. | Already fixed by the commerce owner's current `phloop-cart-api.php` (I re-fuzzed it: 422 "Quantity must be a whole number…", and the line maximum is enforced). There is **no price tampering**: a `price` field is ignored and all prices come from WooCommerce. |
| m5 | `/products.json?limit=-1` loaded the whole catalogue. | Already clamped to 1–250 in the current cart-api. |
| m6 | Cart API takes **every** `POST /cart`. If the classic (shortcode) cart were ever used, its coupon and update buttons would do nothing. Today's cart is block-based (Store API), so no current impact. | **Owner: cart-api.** Only handle `POST /cart` when `updates` or `checkout` is present. |
| m7 | Lost-password forms (wp-login and WooCommerce) still reveal whether an account exists. | Accepted (low). A 2FA/security plugin covers it (checklist). |
| m8 | `/?s=…` WordPress search renders the full content of every match (a 700 KB page). Shopify used `/search`. It is noindexed. | **Owner: frontend/SEO.** Redirect `?s=` to `/search?q=` or return a light results template. |
| m9 | Importer (not run in production, but it fills the DB): `import.php:348` sets `regular_price = compare_at ?: price` even when compare_at ≤ price. This is latent: today's data always has compare_at > price. At `import.php:489`, `wp_insert_term(...)['term_id']` fatals on a WP_Error. At `import.php:519`, `/blogs/drops/tagged/{x}` maps to the post with slug `x`. | **Owner: Content & Data.** Use `compare_at > price ? compare_at : price`; check `is_wp_error`; return no object for `/blogs/drops/tagged/` paths. |
| m10 | Cart drawer (`theme.js:426`) inserts `item.url`, `item.image` and `item.key` into `innerHTML` unescaped. The values come from the server (store data, not user input), so there is no XSS today. | Note for the frontend owner: pass them through `cartEsc()` for defence in depth. |

Checked and found OK: no SQL built by hand (all queries go through WP APIs); no reflected XSS; JSON-LD is printed with
`JSON_HEX_TAG`; `/contact` redirects go only to this site (`wp_validate_redirect`, so an off-site or `//evil` Referer
falls back to home, and the anchor is passed through `sanitize_html_class`); `phloop_entry` is not in REST and not
readable by the Author role; Store API checkout needs a nonce; wc/v3 and settings return 401; user registration is
off (WP and WooCommerce); the WooCommerce session cookie is HttpOnly (Secure is added automatically on HTTPS);
`import.php` exits unless it runs under WP-CLI; the assistant widget escapes user input.

## Files I changed
- `wp-content/themes/phloop/inc/hardening.php`: headers, generator and version hiding, REST users, author and oEmbed
  leaks, generic login errors with the IP lockout, application passwords off, XML-RPC off, comments and pings closed,
  the Origin check on cart POSTs, Razorpay 1cc routes, and `DISALLOW_FILE_EDIT`.
- `wp-content/mu-plugins/phloop-forms.php` (security only): `phloop_client_ip()`, `phloop_is_cross_site_post()`, the
  Origin check, scalar coercion (the 500 fix), field caps, the rate limit that saves and flags instead of dropping, the
  JS marker (`phloop_js`) set by the existing footer script, the `[Check]` title, the `suspect` meta, and no email for
  suspect posts.

**Behaviour changes on purpose:** comments and reviews cannot be posted; author URLs redirect to the blog; login errors
are generic; cross-site POSTs to the cart and `/contact` get 403; contact posts without JS or over the limit are saved
but not emailed. Note for the team: **5 wrong admin passwords from 127.0.0.1 lock everyone on this machine out of
wp-admin for 15 min.** To clear it, run
`wp transient delete phloop_login_$(php -r 'echo md5("127.0.0.1");')`.

## Launch checklist (Hostinger) that code cannot do
1. **wp-config.php**: fresh keys and salts (https://api.wordpress.org/secret-key/1.1/salt/, never the local ones);
   `WP_DEBUG false`, `WP_DEBUG_LOG false`, `WP_DEBUG_DISPLAY false`, and `ini_set('display_errors','0')`;
   `define('DISALLOW_FILE_EDIT', true);` `define('WP_ENVIRONMENT_TYPE','production');`
   `define('FORCE_SSL_ADMIN', true);` and a DB table prefix other than `wp_`.
   If the site sits behind Cloudflare: `define('PHLOOP_CLIENT_IP_HEADER','HTTP_CF_CONNECTING_IP');`. Then confirm
   `is_ssl()` is true; if TLS ends at a proxy, add
   `if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') $_SERVER['HTTPS'] = 'on';`.
2. **Admin account**: create a new administrator with a non-guessable login and a unique email, move content to it,
   and delete `admin`. Strong passwords for all accounts. Turn on **2FA** for every admin and shop manager
   (e.g. the Two Factor or Wordfence Login Security plugin).
3. **HTTPS**: SSL on in hPanel, force HTTPS redirect, WooCommerce "force secure checkout". HSTS is sent automatically
   once on HTTPS. Add `includeSubDomains`/preload only after every subdomain is HTTPS (owner decision).
4. **.htaccess** (Hostinger runs LiteSpeed, which honours it), above the WordPress block:
   ```
   Options -Indexes
   <FilesMatch "^(readme\.html|license\.txt|wp-config-sample\.php|debug\.log|.*\.(log|sql|bak|sqlite))$">
     Require all denied
   </FilesMatch>
   <Files xmlrpc.php>
     Require all denied
   </Files>
   RedirectMatch 404 ^/wp-content/(plugins|themes)/.*/readme\.txt$
   ```
   And in `wp-content/uploads/.htaccess`: `<FilesMatch "\.(php|phtml|phar)$">Require all denied</FilesMatch>`.
   Delete `readme.html`, `license.txt` and `wp-config-sample.php` on deploy.
5. **File permissions**: directories 755, files 644, `wp-config.php` 600 (or 640). Do not deploy `tools/`, `local/`,
   `data/`, `export/`, `qa/` or `.git` into public_html.
6. **Backups**: Hostinger daily backups on, plus an off-site weekly DB+files backup (e.g. UpdraftPlus to Google
   Drive). Test one restore before launch.
7. **Updates**: auto-update WordPress minor releases and plugins; remove `sqlite-database-integration` (inactive) and
   any unused plugins and themes.
8. **Razorpay**: live keys only in the plugin settings (never in git); webhook secret set; turn on Magic Checkout
   only if wanted (its REST routes come back automatically).
9. **Email**: SMTP with SPF/DKIM so order and contact mail arrives. The `pre_wp_mail` blocker is local-only
   (tools/local).
10. **Privacy**: form entries and orders hold customer PII. Add a retention policy (WooCommerce → Settings → Accounts
    & Privacy) and limit who has admin and shop-manager roles.
11. Optional: Cloudflare (or Hostinger's) WAF and bot rules in front, with a rate limit on `/wp-login.php`,
    `/contact` and `/cart/*`.

## Needs the owner's decision
- Allow WooCommerce product reviews? They are off now, along with comments; turning them on needs moderation.
- HSTS `includeSubDomains`/`preload` for phloop.com.
- Whether a strict CSP (script-src) is worth the work. It would need every inline script in the snapshots hashed or
  moved.
