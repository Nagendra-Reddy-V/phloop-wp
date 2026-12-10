# Owner decisions (10 Dec 2026) and where they live

| Decision | Done in |
|---|---|
| Prepaid only (Razorpay). No cash on delivery. | `tools/store/settings.php` (COD, bank transfer, cheque off). Checkout shows Razorpay once its keys are saved; until then it shows "no payment methods". |
| Stock tracked per variant, no overselling, as on Shopify | `tools/store/settings.php stock` with `data/stock.json` (Shopify Admin read, 10 Dec). **Re-read Shopify stock right before launch.** Low-stock email at 5 to phloopsupport@gmail.com. |
| Invoices without a GSTIN: a normal invoice | Plugin *PDF Invoices & Packing Slips for WooCommerce*. Invoice attached to the customer's processing/completed emails and the new-order email, downloadable in My Account, numbered `PHL-YYYY-0001`. No GST lines (see note). |
| Email | Plugin *FluentSMTP* installed, not configured (local sends nothing). Configure at launch. |
| No mention of Shopify | `data/content_fixes.json` (importer step `fixes`): privacy policy rewritten in four places, llms-full platform line removed, source comments. `phloop_unbrand_html()` in `functions.php` renames the old section/policy class names and drops comments that name it, on every page. |
| Blog tag pages hidden from search | `noindex, follow` in `phloop_head()`. Tag pages are not in the sitemaps. |
| Old collection-product URLs | Served as the product itself, with the canonical naming `/products/{handle}` (how Shopify does it): `phloop_internal_path()` in `mu-plugins/phloop-urls.php`. |
| Uppercase URLs | 301 to the lowercase URL, query string kept (best practice: one URL per page). `parse_request` in `mu-plugins/phloop-urls.php`. |
| Reviews as on Shopify | Unchanged (the product page is the live render; WooCommerce reviews off). |
| ₹ everywhere | `data/content_fixes.json`: "Rs 499" etc. in FAQ text and FAQ schema, and "INR 499" in /pages/llms. |
| Article buy box as on Shopify | Unchanged (hidden by the live CSS). |
| Cart page like Shopify | `parts/cart.php`: a PHP port of the live theme's `sections/main-cart.liquid` (same markup, CSS and script). |
| Xiaomi & Redmi label | Double escaping fixed (`data/content_fixes.json`). |
| Duplicate article image | Left as is (same as live). |

**GST note.** A business without GST registration should not show or collect GST on its invoices, so the invoice has no GST line. When a GSTIN is issued: enter it in the invoice settings, set up tax rates in WooCommerce, and title the document "Tax Invoice". Confirm the details with a CA.

**Email and DNS (public DNS, 10 Dec 2026).** phloop.com is registered at Namecheap and its DNS is at Namecheap (`dns1/dns2.registrar-servers.com`). Mail for @phloop.com already goes to **Namecheap Private Email** (MX `mx1/mx2.privateemail.com`, SPF `include:spf.privateemail.com`, DMARC `p=none`); no DKIM record was found at the `default` selector. The website points at Shopify (`www` CNAME `shops.myshopify.com`, apex A `23.227.38.65`).
- At launch, change only the website records (apex A and `www`) to Hostinger. Do not change the nameservers or the MX/SPF records, or @phloop.com mail stops arriving.
- Site email: FluentSMTP through the existing Private Email mailbox (`mail.privateemail.com`, port 465 SSL), if that mailbox is active. Turn on DKIM for it in Namecheap. Do not set up Hostinger email for phloop.com as well: two providers cannot both receive the domain's mail.
- Before switching DNS, check how Search Console verifies phloop.com, so the verification survives the change.
