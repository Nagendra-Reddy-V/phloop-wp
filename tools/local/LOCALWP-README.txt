PHLOOP on WordPress - LocalWP copy
==================================

This is a private copy of the new PHLOOP website that runs only on your own
computer. Nothing here is public, and it never touches the live Shopify store.

1. Install LocalWP (free): https://localwp.com
2. Open Local and drag this zip file onto the Local window
   (or use the menu: File > Import site, then choose the zip).
3. Site name: phloop        (so the address is http://phloop.local)
4. Environment: choose "Custom" and pick
      PHP 8.2 or newer, Web server: Apache, Database: MySQL 8
5. When the import finishes, click "Open site". For the admin, click "WP Admin".
      Username: admin
      Password: (given in the chat with this file)

Things to try
- Shop, add to cart, change quantities, check out.
- Payments are Razorpay TEST mode: no real money moves. Pick Netbanking,
  any bank, then click "Success" on Razorpay's test bank page.
- Order emails and the PDF invoice: in Local, open the site's "Tools" tab >
  Mailpit. Every email the site sends is caught there; none reach real inboxes.
- Admin: WooCommerce > Orders, Products, Settings; Posts (the blog); Pages.

If the drag-and-drop import does not work
1. In Local, create a new site named "phloop" (Custom: PHP 8.2+, Apache, MySQL 8).
2. Right-click the site > "Reveal in Finder/Explorer", open app/public and
   replace everything in it with the contents of this zip.
3. In Local, open the "Database" tab > "Open Adminer", choose Import, and
   upload phloop.sql from this zip.
4. Open the site.
