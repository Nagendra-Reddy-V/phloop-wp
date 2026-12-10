# Commerce QA: cart, checkout, orders (Arjun Mehta)

Scope: buying on http://localhost:8080 the same way as on the live Shopify store, and the owner receiving a correct order.
Date: 2026-12-10. All results below are from runs I made; anything I did not verify is marked **unverified**.

## Summary

After the fixes and settings below, a shopper can buy at 390px and 1440px: pick a variant, add to cart (from the product page, home CTAs, repair-brand pages, article buy-box form posts and collection links), change the cart, check out with **Cash on delivery** and free shipping across India, and see a thank-you page. The order shows up in admin with the right lines, SKUs, prices and address. The new-order email renders correctly. It goes to phloopsupport@gmail.com, but sending is switched off locally, so delivery is **unverified**.

Before the fixes, 4 problems stopped the purchase or the account flow. All 4 are fixed: the blank `/account` page, no payment method that worked, Razorpay offered with no keys, and no shipping set up.

## How I tested

Scripts are in `/tmp/claude-0/s/301904680759/scratchpad/arjun/`:

| Script | What it does |
|---|---|
| `api_test.sh` | curl checks for `/cart.js`, `/cart/add.js` (single, form, `items[]` JSON and form), `/cart/change.js` (by key, line and Shopify variant id), `/cart/update.js` (map, list, adding a variant), `/cart/clear.js`, `/cart/add` form post and GET link, `/products.json`, and every error case. 36 checks. |
| `pdp.js` | Playwright at 390 and 1440: all 8 material × pack variants (price, MRP, ATC id, URL), `?variant=` preselect, AJAX add, drawer line, qty +/−, qty limit, remove, savings line from `window.PHLOOP_MRP`, sticky mobile "Add to cart". JS errors are collected. |
| `other.js` | Home CTAs, article buy box (`/blogs/drops/phone-bracelet`, switched to Steel), repair-brand buy box (`/pages/samsung-screen-repair-cost`), and collection link to the product page with the variant preselected. Both widths. |
| `checkout.js m\|d` | Empty-cart redirect, `/cart` block, `/checkout` block (countries, states, shipping, payment methods), COD order placed, thank-you page, cart emptied, no horizontal scroll, no JS errors. |
| `account.js` | `/account/login`, `/register`, `/addresses` and `/logout`; login and register forms; bad login; register, then orders tab, then logout. |
| `twotabs.js` | Stale cart drawer in two tabs. |
| `look.js`, `admin.js`, `terms.js` | Screenshots in `shots/`, the admin order screen, and the terms/privacy links on checkout. |

I also called the Store API directly with curl: quantity over the limit, a tampered `price` in add-item, an over-limit update-item, and checkout with Razorpay, bank transfer and a US address. I rendered the new-order email for the test order through WP-CLI.

The formats were compared with Shopify's docs (shopify.dev Ajax Cart API reference, fetched through the Shopify docs search tool).

The parity check (`python3 tools/test/parity.py`) after my changes: **107/108**, unchanged (only the known anti-copying `&quot;` difference). I did not re-run `--sitemaps`, because my changes do not touch sitemap output.

Final results: `api_test.sh` behaved as intended on all checks; `pdp.js`, `other.js` and `account.js` ALL PASS at both widths; `checkout.js` passed at both widths except one check (see the note below).

`checkout.js` note: one assertion, "order summary total ₹2,917", failed at both widths. The cause is my selector reading the sidebar text. The total itself is right: ₹2,917 shows in the checkout screenshots, on the thank-you page and in the admin order.

## Issues found

### Blockers (all fixed)

| # | Issue | Fix |
|---|---|---|
| B1 | **`/account` rendered an empty page** at both widths. The importer creates page "account" with no content (`tools/import/import.php` `phloop_step_structure`, `phloop_page('account', …)`), so there was no login, register or orders. | `inc/commerce.php` renders `[woocommerce_my_account]` when the account page has no content. Works on a fresh import too. |
| B2 | **No payment method could complete an order.** COD, bank transfer and cheque were disabled. Razorpay was enabled by default but had no keys. | COD enabled (WP-CLI, see the settings list). Razorpay hidden (B3). |
| B3 | **Razorpay was offered at checkout without keys** ("Pay by Razorpay" was the only option). | `inc/commerce.php` removes Razorpay from the available gateways and from the checkout block's registry until `key_id` and `key_secret` are both saved. It comes back on its own once keys are entered. Verified: the Store API also refuses `payment_method=razorpay` ("not available for this order"). |
| B4 | **No shipping zones or methods.** WooCommerce then treats the cart as not needing shipping. Effects: no "Free shipping" shown (the live site promises free shipping across India), no shipping address section, orders with no shipping line, and a country list of about 240 countries starting with Afghanistan. | WP-CLI: zone "India" (IN) with the method "Free shipping"; selling and shipping limited to India; checkout now shows "Shipping address" with "Use same address for billing". |

### Major

| # | Issue | Status |
|---|---|---|
| M1 | The thank-you page for a **COD** order said "Your account has been charged and your transaction is successful". The Razorpay plugin overrides the text for every gateway. | **Fixed** in `inc/commerce.php`: non-Razorpay orders get WooCommerce's text; COD orders also get "please keep the amount ready in cash". |
| M2 | The store base state `IN:TG` is invalid in this WooCommerce version (Telangana is `TS`). The Store API rejected `TG` addresses. | **Fixed**: `woocommerce_default_country` set to `IN:TS`. |
| M3 | **No quantity limit.** `quantity=1000000` was accepted (cart total ₹49.9 crore) through `/cart/add.js` and the cart block. Shopify capped lines at tracked inventory; WooCommerce stock is not tracked. | **Fixed**, and a deliberate behaviour change: at most **10 per variant per line** everywhere (Shopify API, Store API add and update, cart block `max=10`, classic forms). It is the `PHLOOP_MAX_LINE_QTY` constant and the `phloop_max_line_qty` filter in `inc/commerce.php`. **Owner decision:** is 10 the right cap? (Bulk orders go through the delivery-partners and contact pages.) |
| M4 | The cart API did not match Shopify in several ways: | **Fixed** in `mu-plugins/phloop-cart-api.php`. All now follow the Shopify docs. |
| | • `quantity` 0, −5 or "abc" on add.js silently added 1 | → 422 "Quantity must be a whole number of at least 1." |
| | • `items[]` with one bad id added the good lines and then returned an error (partial add) | → every line is checked first; nothing is added on error |
| | • a bad variant gave "This product is not available."; the parent product id gave an HTML-escaped message (`&amp;`) | → 422 `{"status":422,"message":"Cart Error","description":"Cannot find variant"}` |
| | • a missing id gave 422 | → 400 `bad_request` "Required parameter missing or invalid: items" |
| | • change.js with an unknown key or line silently returned 200 and the cart | → 400 `{"status":"bad_request","message":"no valid id or line parameter",…}` |
| | • update.js ignored variants not yet in the cart (Shopify adds them); an unknown variant was ignored | → it now adds them; an unknown variant gives 404 "Cannot find variant" |
| | • `/cart/clear.js` returned an HTML 404 page | → it now empties the cart and returns the cart JSON |
| | • change.js, update.js and clear.js accepted GET | → they now need POST (405 otherwise); `/cart/add?id=` GET links still work, as on Shopify |
| | • Line items lacked Shopify fields | → added: `properties`, `discounted_price`, `total_discount`, `discounts`, `vendor`, `taxable`, `featured_image`, `variant_options`, `options_with_values`, `quantity_rule`, `gift_card`, `product_has_only_default_variant`, … |
| | • `product_id` and `url` were WooCommerce-shaped | → `product_id` is now the Shopify product id (8304371499123) and `url` is relative, as on Shopify |
| | • `/products.json` was minimal | → it now uses the Shopify product id, `option1`/`option2`, `sku`, `position`, `limit` (≤250) and `page` |
| | • `/cart/add` form posts with a bad id failed silently | → they now show a WooCommerce notice on `/cart` |
| | • Over the line limit | → behaves like Shopify: adds what fits, then 422 "You can't add more … to the cart." |
| M5 | **The theme ignores HTTP errors from the cart API** (`wp-content/themes/phloop/assets/theme.js`, same code as on live). | **Open, front-end owner.** See "For other owners" item 1 for the two effects and the exact fix. |
| M6 | **Product page prices are static snapshot data** (`pdpData` JSON, buy-box `data-variant-price`, JSON-LD offers). The cart and checkout use WooCommerce prices. If the owner changes a price in WooCommerce, the product page, article and repair buy boxes and schema keep the old price, while the cart charges the new one. | **Open, owner and content decision.** Today all 8 variants match `data/products.json` exactly (checked in `pdp.js` and `/products.json`). A price change needs a re-snapshot, or a templated product page. |

### Minor

- **Phone is now required at checkout.** This is a deliberate change: the shipping policy promises "tracking updates by email and SMS", and couriers need a phone number for COD. Owner to confirm.
- **Article buy box (`#phart-buy-form`) cannot be seen** at 390px or 1440px. The live CSS has `.phart__rail .phart__buybox { display: none !important; }`, so it is the same on live. The form post itself works (tested by submitting it through the DOM). Front-end or owner to decide whether it should show.
- **Screen-reader text in the checkout block summary** reads "Total price for 2 PHLOOP … &#38; Wrist Tether items". This is a WooCommerce Blocks escaping quirk; the visible text is correct and the stored title is fine.
- **Lakh grouping:** WooCommerce block totals group thousands Western-style. Below ₹1,00,000 this is identical to Indian format. With the 10-per-line cap and 8 variants, a cart tops out at ₹93,920, so it cannot show.
- **Guest orders are not linked to accounts.** A guest order is not attached to an account created later with the same email (Shopify does this). Owner decision; a plugin or a small hook can link them.
- **Footer says "100% secure payments by Razorpay"** while Razorpay is hidden locally. This is correct once keys exist.
- **The account page was plain WooCommerce markup.** I added brand buttons (orange, pill-shaped), the active nav item and the thank-you overview layout, scoped to the cart, checkout and account pages, in `inc/commerce.php`. I also removed the "Downloads" tab (physical product only).
- **Sticky mobile bar** shows the lowest price (₹499 / ₹999), not the selected pack's price. This is the same as live (`snippets/sticky-buy-bar.liquid` uses `price_min`). Its "Add to cart" adds the selected variant correctly.
- **Test orders increased `total_sales`** on variations 45 and 52 and the parent product. This only affects "popularity" sorting.

## Fixes made (files I own)

- `wp-content/mu-plugins/phloop-cart-api.php`: rewritten for Shopify conformance (M4 above). Same routes plus `/cart/clear.js` and `/cart/clear`. Prices only ever come from WooCommerce: posted `price` and `properties[price]` are ignored (tested). Uses `phloop_max_line_qty()` from the theme when it is present.
- `wp-content/themes/phloop/inc/commerce.php` (was empty):
  - Razorpay hidden until keys exist (gateway list and block registry).
  - Correct thank-you text for non-Razorpay orders.
  - The account page renders WooCommerce's account.
  - No Downloads tab.
  - Per-line quantity cap (Store API maximum, classic input max, add-to-cart validation, quantity-update clamp).
  - Small brand CSS on WooCommerce pages.
  - I first added `/account/*` redirects here. Priya added the same redirects in `mu-plugins/phloop-urls.php` (`parse_request`, 301), so I removed mine to avoid duplication. Verified that `/account/login`, `/register`, `/addresses` and `/logout` redirect correctly.

## WooCommerce settings changed (WP-CLI)

| Option | Before | After |
|---|---|---|
| `woocommerce_allowed_countries` | `all` | `specific` |
| `woocommerce_specific_allowed_countries` | empty | `["IN"]` |
| `woocommerce_ship_to_countries` | empty | empty (ship to all countries you sell to) |
| `woocommerce_ship_to_destination` | `billing` | `shipping` (shipping address plus "same for billing", like Shopify) |
| Shipping zone | none | **"India"** (id 1, location IN) with method **Free shipping** (title "Free shipping", no minimum) |
| `woocommerce_cod_settings` | disabled | enabled; title "Cash on delivery"; description and instructions "Pay in cash when your PHLOOP is delivered." |
| `woocommerce_checkout_phone_field` | `optional` | `required` |
| `woocommerce_terms_page_id` | empty | 326 (`/policies/terms-of-service`) |
| `wp_page_for_privacy_policy` | 0 | 323 (`/policies/privacy-policy`) |
| | | The two pages above give the checkout its "Terms and Conditions" and "Privacy Policy" links (verified). |
| `woocommerce_enable_myaccount_registration` | `no` | `yes` |
| `woocommerce_email_from_name` | (unset) | `PHLOOP` |
| `woocommerce_new_order_settings` | default (admin@phloop.local) | enabled, recipient `phloopsupport@gmail.com` |
| `woocommerce_default_country` | `IN:TG` | `IN:TS` |
| `woocommerce_store_address` | empty | `HB Colony, Moula Ali` |
| `woocommerce_store_city` | empty | `Hyderabad` |
| `woocommerce_store_postcode` | empty | `500040` |

The store address uses the live footer address; it appears in email footers.

Not changed: tax (off; prices are GST-inclusive as on Shopify), stock (not tracked), and the Razorpay settings.

## Test data left / cleaned

- **Left: order #957** (processing, COD, ₹2,917; 2× Active Silicone Solo and 1× Elite Steel Family (4)). The name is "QA Test Order (m) - ignore", it has an order note saying it is a QA test, and it is safe to delete. I kept it so the reviewer can see a real order in admin.
- **Deleted:**
  - Order #961 (the desktop duplicate).
  - Two `checkout-draft` orders (#964, #966) from my Store API curl tests.
  - The test customer accounts `qa-customer` (created twice by `account.js`).
  - All carts cleared through `/cart/clear.js`.

## For other owners

1. **`theme.js`, front-end owner (M5).**
   - Effect 1: on a 422 the add-to-cart button still shows "Added ✓".
   - Effect 2: with two tabs open, a +/− on a line already removed in the other tab gets the Shopify 400. `updateCartItem` then reads it as a cart, the header badge goes blank, the drawer stays stale, and the console shows `Cannot read properties of undefined (reading 'filter')`. Reloading fixes it. Verified with `twotabs.js`.
   - Fix in `initAddToCart`, `initFallbackAddToCart` and `window.updateCartItem`: replace `.then(function(res){ return res.json(); })` with
     ```js
     .then(function (res) { return res.json().then(function (d) { if (!res.ok) { refreshCart(); throw new Error(d.description || d.message); } return d; }); })
     ```
   - The `catch` handlers then reset the button or row. For add-to-cart, also show `err.message`, for example in the button text, instead of "Added ✓".
2. **`tools/import/import.php`, content and data owner (optional).** `phloop_step_structure` could give the account page `post_content` `[woocommerce_my_account]` and give the cart and checkout pages their blocks on a fresh install. My `the_content` filter already covers the account page, so this is only for clarity.
3. **Content and data owner and owner (M6).** Product page prices are static snapshot data: any price change in WooCommerce must be followed by a re-snapshot of the product page, buy boxes and JSON-LD.

## Needs the owner

1. **Razorpay test keys** (Key ID and Key Secret, test mode) for WooCommerce → Settings → Payments → Razorpay. Then run a test order with a test card or UPI. The webhook URL and secret must be set in the Razorpay dashboard once the site has a public URL. Razorpay reappears at checkout automatically when both keys are saved. Not tested (no keys).
2. **Cash on delivery:** nothing in the cached live site says COD is offered (the footer says payments are by Razorpay). It is enabled locally only so orders can be tested. Should it go live, or be switched off once Razorpay works?
3. **Quantity cap** of 10 per variant per line: OK, or another number?
4. **Required phone at checkout:** OK?
5. **Order emails:** the recipient is set to phloopsupport@gmail.com. The "from" address (admin@phloop.local) needs a real mailbox on the domain and SMTP on Hostinger. Email delivery is unverified, because mail is switched off locally.
6. **Stock tracking:** Shopify tracked inventory. Give stock numbers if WooCommerce should track stock and show "sold out".
7. **GST invoicing:** taxes are off and prices are shown inclusive. Confirm with your accountant whether invoices need GST lines.
