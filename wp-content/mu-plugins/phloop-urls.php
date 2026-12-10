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

/* ------------------------------------------------------------------------
 * SEO QA (Priya): Shopify URL variants and WordPress-only URL kinds.
 * Every URL that Shopify answered keeps answering (redirected to the one
 * canonical URL), and nothing WordPress adds becomes a second indexable copy.
 * --------------------------------------------------------------------- */

/** A 301 to a local path, keeping the query string unless told otherwise. */
function phloop_301( $path, $keep_query = true ) {
	$query = $keep_query ? (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY ) : '';
	wp_redirect( home_url( $path ) . ( '' !== $query ? "?$query" : '' ), 301 );
	exit;
}

/**
 * /collections/{c}/products/{handle} is served as the product itself, with the
 * canonical naming /products/{handle} (keeps ?variant=), as Shopify does
 * (owner decision). The request path is rewritten before WordPress parses it;
 * phloop_canonical() builds the canonical from the page object.
 * Uppercase paths are not served: they get a 301 to lowercase (parse_request below).
 */
function phloop_internal_path( $path ) {
	if ( preg_match( '#^/(?:wp-|cdn/|wc-api|\?)#', $path ) || preg_match( '#\.(?:jpe?g|png|gif|webp|avif|svg|ico|css|js|json|woff2?|pdf|xml|txt|md|atom|mp3|mp4)$#i', $path ) ) {
		return $path;
	}
	if ( preg_match( '#^/collections/[^/]+/products/([^/]+?)/?$#i', $path, $m ) ) {
		return '/products/' . strtolower( $m[1] );
	}
	return $path;
}

if ( ! is_admin() && ! wp_doing_ajax() && isset( $_SERVER['REQUEST_URI'] ) ) {
	$phloop_uri  = (string) $_SERVER['REQUEST_URI'];
	$phloop_cut  = strcspn( $phloop_uri, '?#' );
	$phloop_from = substr( $phloop_uri, 0, $phloop_cut );
	$phloop_to   = phloop_internal_path( $phloop_from );
	if ( $phloop_to !== $phloop_from ) {
		$_SERVER['PHLOOP_REQUESTED_PATH'] = $phloop_from;
		$_SERVER['REQUEST_URI']           = $phloop_to . substr( $phloop_uri, $phloop_cut );
		// Some servers (PHP's built-in one, some CGI setups) also pass the path
		// as PATH_INFO, which WordPress matches first.
		foreach ( array( 'PATH_INFO', 'ORIG_PATH_INFO' ) as $phloop_k ) {
			if ( isset( $_SERVER[ $phloop_k ] ) && rawurldecode( $_SERVER[ $phloop_k ] ) === rawurldecode( $phloop_from ) ) {
				$_SERVER[ $phloop_k ] = rawurldecode( $phloop_to );
			}
		}
	}
	unset( $phloop_uri, $phloop_cut, $phloop_from, $phloop_to );
}

/**
 * Before WordPress parses the request:
 *  - Uppercase paths: 301 to lowercase (owner decision; one URL per page). Files,
 *    /cdn/ and /wc-api/ keep their case.
 *  - /account/login, /register, ...: Shopify customer URLs, to the WooCommerce account pages.
 *  - /cdn/shop/...: Shopify's on-domain CDN. Google Images and old links know these URLs;
 *    after the domain moves they would 404, so send them to the same file here.
 */
add_action( 'parse_request', function () {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( '' === $path || str_starts_with( $path, '/wp-' ) ) {
		return;
	}
	if ( preg_match( '/[A-Z]/', rawurldecode( $path ) ) && phloop_internal_path( $path ) === $path
		&& ! preg_match( '#^/(?:cdn/|wc-api)|\.(?:jpe?g|png|gif|webp|avif|svg|ico|css|js|json|woff2?|pdf|xml|txt|md|atom|mp3|mp4)$#i', $path ) ) {
		phloop_301( strtolower( rawurldecode( $path ) ) );
	}
	$account = array( 'login' => '', 'register' => '', 'recover' => 'lost-password', 'addresses' => 'edit-address', 'logout' => 'customer-logout' );
	if ( preg_match( '#^/account/(login|register|recover|addresses|logout)/?$#', $path, $m ) ) {
		phloop_301( '/account' . ( $account[ $m[1] ] ? '/' . $account[ $m[1] ] : '' ), false );
	}
	if ( preg_match( '#^/cdn/shop/#', $path ) ) {
		$to = phloop_shopify_cdn_target( $path );
		if ( $to ) {
			wp_redirect( $to, 301 );
			exit;
		}
	}
}, 1 );

/**
 * The local URL for a Shopify CDN path (/cdn/shop/t/{n}/assets/{file} or
 * /cdn/shop/{files|products|articles|collections}/{file}), or '' when there is none.
 * Theme assets live in the theme's assets/; uploaded files are attachments with
 * the same file name (the importer re-encoded some .png as .jpg).
 */
function phloop_shopify_cdn_target( $path ) {
	if ( preg_match( '#/cdn/shop/t/\d+/assets/([^/?]+?)(?:_(?:\d+x\d*|x\d+))?(\.[a-z0-9]+)$#i', $path, $m ) ) {
		$file = sanitize_file_name( $m[1] . $m[2] );
		return file_exists( get_theme_file_path( "assets/$file" ) ) ? get_theme_file_uri( "assets/$file" ) : '';
	}
	if ( preg_match( '#/cdn/shop/(?:files|products|articles|collections)/(?:[^?]*/)?([^/?]+?)(?:_(?:\d+x\d*|x\d+))?\.[a-z0-9]+$#i', $path, $m ) ) {
		global $wpdb;
		$stem = $wpdb->esc_like( $m[1] );
		$id   = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND ( meta_value LIKE %s OR meta_value = %s ) LIMIT 1",
			'%/' . $stem . '.%',
			$m[1]
		) );
		return $id ? (string) wp_get_attachment_url( $id ) : '';
	}
	return '';
}

/**
 * After the query is known: WordPress URL kinds that never existed on Shopify.
 * Runs before redirect_canonical (10), which would otherwise send ?author=1 to
 * /blogs/drops/author/admin first (and reveal the user name).
 */
add_action( 'template_redirect', function () {
	$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );

	// Feeds: the blog keeps Shopify's Atom feed (phloop-seo.php); WordPress's RSS feeds point at it.
	if ( is_feed() ) {
		if ( is_singular() ) {
			phloop_301( wp_make_link_relative( untrailingslashit( get_permalink( get_queried_object_id() ) ) ), false );
		}
		if ( is_tag() ) {
			phloop_301( '/blogs/drops/tagged/' . get_queried_object()->slug . '.atom', false );
		}
		phloop_301( '/blogs/drops.atom', false );
	}
	// oEmbed iframes of posts and pages (/embed): the page itself.
	if ( is_embed() ) {
		phloop_301( is_singular() ? wp_make_link_relative( untrailingslashit( get_permalink( get_queried_object_id() ) ) ) : '/', false );
	}
	// WordPress's /page/N pagination: Shopify's ?page=N (blog, tag pages); the home page has no pages.
	if ( preg_match( '#^(.*?)/page/(\d+)/?$#', $path, $m ) && ! is_404() ) {
		if ( is_home() || is_tag() ) {
			$n = (int) $m[2];
			phloop_301( ( '' === $m[1] ? '/blogs/drops' : $m[1] ) . ( $n > 1 ? "?page=$n" : '' ), false );
		}
		if ( is_front_page() ) {
			phloop_301( '/', false );
		}
	}
	// Categories, authors, date archives, attachment pages: no Shopify equivalent.
	if ( is_category() || is_author() || is_date() ) {
		phloop_301( '/blogs/drops', false );
	}
	if ( is_attachment() ) {
		$parent = (int) get_post_field( 'post_parent', get_queried_object_id() );
		phloop_301( $parent ? wp_make_link_relative( untrailingslashit( get_permalink( $parent ) ) ) : '/blogs/drops', false );
	}
}, 2 );

/**
 * Shopify's /search?q= (robots.txt disallows it; the theme prints noindex for
 * search). WordPress's search answers it; an empty q shows an empty result page
 * rather than falling through to the home page.
 */
add_filter( 'query_vars', fn( $v ) => array_merge( $v, array( 'phloop_search' ) ) );
add_filter( 'request', function ( $vars ) {
	if ( '/search' === untrailingslashit( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) ) ) {
		$vars = array(
			's'             => sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ),
			'phloop_search' => 1,
		);
	}
	return $vars;
}, 99 );
add_action( 'pre_get_posts', function ( $q ) {
	if ( $q->is_main_query() && $q->get( 'phloop_search' ) ) {
		$q->is_search = true;
		$q->is_home   = false;
		if ( '' === trim( (string) $q->get( 's' ) ) ) {
			$q->set( 'post__in', array( 0 ) );
		}
		$q->set( 'posts_per_page', 20 );
	}
} );

/** /products/{handle}.json and .js, as Shopify serves them (not indexable). */
add_action( 'wp_loaded', function () {
	$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( ! preg_match( '#^/products/([a-z0-9-]+)\.(json|js)$#', $path, $m ) || ! function_exists( 'phloop_products_json' ) ) {
		return;
	}
	foreach ( phloop_products_json()['products'] ?? array() as $p ) {
		if ( ( $p['handle'] ?? '' ) !== $m[1] ) {
			continue;
		}
		if ( 'js' === $m[2] ) { // the .js form has money in paise, as Shopify's
			foreach ( $p['variants'] as &$v ) {
				$v['price']            = (int) round( (float) $v['price'] * 100 );
				$v['compare_at_price'] = null === $v['compare_at_price'] ? null : (int) round( (float) $v['compare_at_price'] * 100 );
			}
			unset( $v );
		}
		header( 'X-Robots-Tag: noindex' );
		wp_send_json( 'js' === $m[2] ? $p : array( 'product' => $p ) );
	}
}, 6 );

/**
 * Shopify ignored ?page=N on articles, pages and products (same page, canonical
 * without it); WordPress reads it as part N of a multi-page post and 404s.
 * The blog and tag pages keep it (functions.php turns it into their pagination).
 */
add_filter( 'request', function ( $vars ) {
	$blog = ( isset( $vars['pagename'] ) && 'blogs/drops' === $vars['pagename'] ) || isset( $vars['tag'] );
	if ( isset( $_GET['page'], $vars['page'] ) && ! $blog && ( isset( $vars['name'] ) || isset( $vars['pagename'] ) || isset( $vars['product'] ) ) ) {
		unset( $vars['page'] );
	}
	return $vars;
}, 5 );
