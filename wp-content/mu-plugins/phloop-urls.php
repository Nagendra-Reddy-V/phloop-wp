<?php
/**
 * Plugin Name: PHLOOP URLs
 * Description: Keeps every URL exactly as it was on Shopify, and carries the Shopify redirects over.
 *
 * Shopify path            WordPress object
 * /products/{handle}      WooCommerce product         (product base "products")
 * /collections/all        WooCommerce shop page       (page "all" under page "collections")
 * /collections/{handle}   WooCommerce product category (category base "collections")
 * /blogs/drops            posts page                  (page "drops" under page "blogs")
 * /blogs/drops/{handle}   post                        (permalink structure)
 * /blogs/drops/tagged/{t} post tag archive            (tag base)
 * /pages/{handle}         page under parent page "pages"
 * /policies/{handle}      page under parent page "policies"
 * /cart, /checkout, /account  WooCommerce pages
 *
 * No trailing slashes, as on Shopify. The structure itself (permalink options and
 * the parent pages) is created by tools/import; this plugin enforces it at runtime.
 */

defined( 'ABSPATH' ) || exit;

const PHLOOP_PERMALINK = '/blogs/drops/%postname%';

/** Permalink settings, applied once per change so a stray admin edit can't break URLs. */
add_action( 'init', function () {
	if ( get_option( 'permalink_structure' ) !== PHLOOP_PERMALINK ) {
		update_option( 'permalink_structure', PHLOOP_PERMALINK );
		update_option( 'tag_base', 'blogs/drops/tagged' );
		update_option( 'category_base', 'blogs/drops/category' );
		update_option( 'woocommerce_permalinks', array(
			'product_base'           => '/products',
			'category_base'          => 'collections',
			'tag_base'               => 'product-tag',
			'attribute_base'         => '',
			'use_verbose_page_rules' => false,
		) );
		flush_rewrite_rules( false );
	}
}, 1 );

/**
 * Shopify links a variant as /products/{handle}?variant={shopify variant id}.
 * Variations store their old Shopify id in _shopify_variant_id; this lets the
 * product page preselect it, and old links keep working.
 */
function phloop_variation_from_shopify_id( $shopify_id ) {
	$ids = get_posts( array(
		'post_type'   => 'product_variation',
		'post_status' => 'publish',
		'fields'      => 'ids',
		'numberposts' => 1,
		'meta_key'    => '_shopify_variant_id',
		'meta_value'  => (string) $shopify_id,
	) );
	return $ids ? (int) $ids[0] : 0;
}

/**
 * The id the storefront shows for a WooCommerce variation: its Shopify variant
 * id when it came from Shopify, so ?variant= links, the PHLOOP_MRP map and
 * analytics keep the ids they had. New variations fall back to their own id.
 */
function phloop_public_variant_id( $wc_id ) {
	$shopify = get_post_meta( $wc_id, '_shopify_variant_id', true );
	return $shopify ? (int) $shopify : (int) $wc_id;
}

/** The parent pages /pages and /policies, and /blogs, are not pages on Shopify. */
add_action( 'template_redirect', function () {
	if ( is_page( array( 'pages', 'policies', 'blogs', 'collections' ) ) && ! get_post()->post_parent ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
}, 5 );

/** The Shopify URL redirects (data/redirects.json, imported to the phloop_redirects option). */
add_action( 'template_redirect', function () {
	if ( ! is_404() ) {
		return;
	}
	$path = untrailingslashit( wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) );
	foreach ( (array) get_option( 'phloop_redirects', array() ) as $r ) {
		if ( strcasecmp( untrailingslashit( $r['path'] ), $path ) === 0 ) {
			wp_redirect( home_url( $r['target'] ), 301 );
			exit;
		}
	}
}, 1 );

/** Shopify served no trailing slashes; send slashed requests to the bare URL. */
add_action( 'template_redirect', function () {
	$uri  = $_SERVER['REQUEST_URI'] ?? '';
	$path = wp_parse_url( $uri, PHP_URL_PATH );
	if ( $path && $path !== '/' && substr( $path, -1 ) === '/' && ! is_admin() && ! str_starts_with( $path, '/wp-' ) ) {
		$query = wp_parse_url( $uri, PHP_URL_QUERY );
		wp_redirect( home_url( rtrim( $path, '/' ) . ( $query ? "?$query" : '' ) ), 301 );
		exit;
	}
}, 0 );

/** URL kinds WordPress adds that never existed on Shopify: send them somewhere sensible. */
add_action( 'template_redirect', function () {
	if ( is_author() || is_date() || is_attachment() ) {
		wp_redirect( home_url( '/blogs/drops' ), 301 );
		exit;
	}
} );
add_filter( 'redirect_canonical', function ( $redirect ) {
	if ( is_404() ) {
		return false; // a missing page stays a 404, as on Shopify
	}
	// WordPress would otherwise add trailing slashes back.
	return $redirect ? untrailingslashit( $redirect ) : $redirect;
} );

/** Remove WordPress's own sitemap: the theme provides a Shopify-shaped /sitemap.xml. */
add_filter( 'wp_sitemaps_enabled', '__return_false' );

/**
 * /collections/all is the WooCommerce shop page. WooCommerce's category rule
 * (collections/{slug}) would otherwise claim it as a category called "all".
 */
add_action( 'init', function () {
	add_rewrite_rule( '^collections/all/?$', 'index.php?post_type=product', 'top' );
	add_rewrite_rule( '^collections/all/page/([0-9]+)/?$', 'index.php?post_type=product&paged=$matches[1]', 'top' );
}, 20 );

/** Shopify never guessed: an unknown URL is a 404 (or one of the redirects above). */
add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
