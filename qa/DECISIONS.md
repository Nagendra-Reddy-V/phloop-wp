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

**Email and DNS (public DNS and the owner's Namecheap account, 10 Dec 2026).** phloop.com is registered at Namecheap and its DNS is at Namecheap (`dns1/dns2.registrar-servers.com`). The MX/SPF records point at Namecheap Private Email (`mx1/mx2.privateemail.com`, `include:spf.privateemail.com`), DMARC `p=none`, but **there is no Private Email mailbox** on the account, so mail sent to any @phloop.com address has nowhere to go. The site itself shows only phloopsupport@gmail.com (checked on every page). The website points at Shopify (`www` CNAME `shops.myshopify.com`, apex A `23.227.38.65`).

Plan (owner to confirm):
- Hosting is the Hostinger **Unlimited** plan, which lists "Unlimited mailboxes per website - free for 1 year". After that it auto-renews at ₹39 per mailbox per month (12-month term), so create **one** mailbox (`orders@phloop.com`, about ₹468/year from year 2). Make `support@phloop.com` an alias or forwarder to Gmail, not a second mailbox (check in hPanel that aliases are free on the plan). - FluentSMTP sends through that mailbox with Hostinger's SMTP settings (port 465 SSL), and the reply-to is phloopsupport@gmail.com.
- At launch, in Namecheap Advanced DNS: point the apex A and `www` records at Hostinger, replace the Private Email MX and SPF records with the ones hPanel shows, and add hPanel's DKIM record. Keep DMARC. Nothing is lost, because no Private Email mailbox exists. Keep the Namecheap nameservers.
- Hostinger's limit: its support page lists 300 emails a day per mailbox on the free tiers; check the exact figure in hPanel.
- Before switching DNS, check how Search Console verifies phloop.com, so the verification survives the change.
