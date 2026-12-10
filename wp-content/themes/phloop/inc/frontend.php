<?php
/**
 * QA fixes: frontend. Loaded by functions.php.
 *
 * Small CSS additions printed after the snapshot base.css, so the snapshot
 * parts stay byte-for-byte what tools/theme/extract_shell.py produces:
 *
 * - Policy pages: Shopify adds its own policy stylesheet (policy-*.css from
 *   /cdn/shopifycloud/) to /policies/*. Without it the text column ran
 *   wider than on live. Same rules, inlined.
 * - Phones: four pages scrolled sideways at 390 px on live and locally
 *   (home specs grid, /pages/about and /pages/why-phloop CTA buttons,
 *   /pages/delivery-partners pack tags). Fixed on purpose (bug on live too).
 * - Skip link target: <main> takes focus without a focus ring.
 * - Headings on the WooCommerce and search pages (index.php prints them).
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_head', function () {
	$css = '#main-content:focus{outline:none}'
		// Cart drawer line: the global 44px button minimum squeezed the -/+ pill so
		// "+" was clipped (fully hidden from qty 10 or a 5-digit price). Same on live.
		. '.cart-item__row{flex-wrap:wrap}'
		. '.cart-item__qty{flex-shrink:0}'
		. '.cart-item__qty button{min-width:32px;min-height:32px}'
		. '.cart-item__trash{flex-shrink:0}'
		// Phones: stop horizontal scrolling (see above).
		. '@media (max-width:480px){'
		. '.about-cta .btn,.why-cta .btn{white-space:normal;max-width:100%}'
		. '.specs__grid{grid-template-columns:repeat(2,minmax(0,1fr))}'
		. '.specs__item{min-width:0;padding:var(--space-lg);overflow-wrap:break-word;hyphens:auto}'
		. '.specs__item-value{font-size:var(--font-size-md,1.1rem)}'
		. '.dlp__pack .fcase-tag{white-space:normal;max-width:100%;justify-content:center;text-align:center}'
		. '}';

	if ( 'policy' === phloop_page_type() ) {
		// Shopify's storefront policy.css (policy-0e156355.css), as served on live.
		$css .= '.shopify-policy__container{max-width:560px;max-width:65ch;margin:0 auto;padding-left:20px;padding-right:20px}'
			. '.shopify-policy__title{text-align:center}'
			. '.shopify-policy__remote-policy-heading-wrapper{text-align:center}'
			. '.shopify-policy__remote-policy-heading-wrapper h1{margin-bottom:20px}'
			. '.shopify-policy__remote-policy-body{margin-bottom:20px}';
	}

	if ( is_search() || ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) ) {
		// Same look as the Shopify cart page title (.phcart__title).
		$css .= '.phwp-title{font-family:var(--font-display);font-size:clamp(1.9rem,4vw,2.6rem);font-weight:var(--fw-heading);letter-spacing:-0.02em;line-height:1.15;text-align:center;margin:0 0 var(--space-2xl)}'
			. '.phwp-title em{font-family:var(--font-accent);font-style:italic;font-weight:var(--fw-accent);color:var(--color-primary)}'
			. '.phwp-result{max-width:760px;margin:0 auto var(--space-xl);padding-bottom:var(--space-lg);border-bottom:1px solid var(--hairline-soft,#eee)}'
			. '.phwp-result h2{font-size:var(--font-size-xl);margin:0 0 var(--space-sm)}'
			. '.phwp-result h2 a{color:var(--color-text-dark)}'
			. '.phwp-result p a{color:var(--color-primary);font-weight:var(--fw-semibold)}';
	}

	echo '<style id="phloop-frontend">' . $css . "</style>\n"; // phpcs:ignore -- static CSS
}, 99 );
