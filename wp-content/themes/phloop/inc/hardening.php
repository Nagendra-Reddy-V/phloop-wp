<?php
/**
 * QA fixes: hardening. Loaded by functions.php.
 *
 * What a public shop does not need from WordPress, switched off, plus the
 * response headers and login limits a site taking payments should have.
 * Settings that only exist outside PHP (wp-config.php constants, .htaccess,
 * hosting panel) are in qa/reports/rahul.md under "Launch checklist".
 */

defined( 'ABSPATH' ) || exit;

/** Theme and plugin editors in wp-admin: off (code changes go through git). */
if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
	define( 'DISALLOW_FILE_EDIT', true );
}

function phloop_hardening_ip() {
	return function_exists( 'phloop_client_ip' ) ? phloop_client_ip() : (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
}

/* ------------------------------------------------- response headers */

add_action( 'init', function () {
	if ( headers_sent() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	header_remove( 'X-Powered-By' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Frame-Options: SAMEORIGIN' );
	header( 'Referrer-Policy: strict-origin-when-cross-origin' );
	header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), usb=()' );
	// No script/style rules (the snapshots carry inline scripts): only what is safe everywhere.
	header( "Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'" );
	if ( is_ssl() ) {
		header( 'Strict-Transport-Security: max-age=31536000' );
	}
}, 0 );

/* --------------------------------------------- version and user leaks */

add_filter( 'the_generator', '__return_empty_string' );

/** ?ver= on core/WooCommerce assets: keep the cache-busting, drop the readable version. */
function phloop_hide_asset_version( $src ) {
	if ( ! is_string( $src ) || ! str_contains( $src, 'ver=' ) ) {
		return $src;
	}
	parse_str( (string) wp_parse_url( $src, PHP_URL_QUERY ), $q );
	$ver = isset( $q['ver'] ) && is_string( $q['ver'] ) ? $q['ver'] : '';
	foreach ( array_filter( array( get_bloginfo( 'version' ), defined( 'WC_VERSION' ) ? WC_VERSION : '' ) ) as $v ) {
		if ( '' !== $ver && str_contains( $ver, $v ) ) {
			return add_query_arg( 'ver', substr( md5( $ver . wp_salt( 'nonce' ) ), 0, 10 ), $src );
		}
	}
	return $src;
}
add_filter( 'style_loader_src', 'phloop_hide_asset_version', 99 );
add_filter( 'script_loader_src', 'phloop_hide_asset_version', 99 );

/** /wp-json/wp/v2/users listed every author's login slug to anyone. */
add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {
	if ( null === $result && ! is_user_logged_in() && preg_match( '#^/wp/v2/users(/|$)#', $request->get_route() ) ) {
		return new WP_Error( 'rest_user_cannot_view', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
	}
	return $result;
}, 10, 3 );

/** oEmbed responses carry the author's name and archive URL (with the login slug). */
add_filter( 'oembed_response_data', function ( $data ) {
	unset( $data['author_name'], $data['author_url'] );
	return $data;
} );

/**
 * /?author=1 redirected to /blogs/drops/author/admin (the login name) before the
 * URL plugin's own author redirect ran. Author URLs never existed on Shopify.
 */
add_action( 'template_redirect', function () {
	if ( isset( $_GET['author'] ) || get_query_var( 'author_name' ) || get_query_var( 'author' ) ) {
		wp_safe_redirect( home_url( '/blogs/drops' ), 301 );
		exit;
	}
}, 0 );

/* --------------------------------------------------------------- login */

/** One message for a wrong username or a wrong password (wp-login.php and My account). */
add_filter( 'authenticate', function ( $user ) {
	if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
		return new WP_Error( 'phloop_invalid_login', '<strong>Error:</strong> The username, email address or password is incorrect.' );
	}
	return $user;
}, 90 );

/**
 * Brute-force brake: 5 failed logins from one address lock that address out for
 * 15 minutes. Keyed on the address only, so nobody elsewhere can lock the owner
 * out by guessing at the owner's username.
 */
function phloop_login_key() {
	return 'phloop_login_' . md5( phloop_hardening_ip() );
}

add_filter( 'authenticate', function ( $user, $username ) {
	if ( '' !== (string) $username && (int) get_transient( phloop_login_key() ) >= 5 ) {
		return new WP_Error( 'phloop_login_locked', '<strong>Error:</strong> Too many failed login attempts. Please try again in 15 minutes.' );
	}
	return $user;
}, 99, 2 );

add_action( 'wp_login_failed', function () {
	$key = phloop_login_key();
	set_transient( $key, (int) get_transient( $key ) + 1, 15 * MINUTE_IN_SECONDS );
} );

add_action( 'wp_login', function () {
	delete_transient( phloop_login_key() );
} );

/** Application passwords (REST basic auth) are not used, and would bypass the brake above. */
add_filter( 'wp_is_application_passwords_available', '__return_false' );

/* ------------------------------------------ XML-RPC, pingbacks, comments */

add_filter( 'xmlrpc_enabled', '__return_false' );
add_filter( 'xmlrpc_methods', '__return_empty_array' );
add_action( 'init', function () {
	if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
		status_header( 403 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		exit( 'XML-RPC is disabled.' );
	}
}, 1 );
add_filter( 'wp_headers', function ( $headers ) {
	unset( $headers['X-Pingback'] );
	return $headers;
} );

/**
 * Shopify had no comments and the theme shows none, so nothing may accept them
 * (wp-comments-post.php, trackbacks, REST comments, WooCommerce reviews). New
 * posts default to closed without touching the stored options.
 */
add_filter( 'comments_open', '__return_false', 99 );
add_filter( 'pings_open', '__return_false', 99 );
add_filter( 'pre_option_default_comment_status', fn() => 'closed' );
add_filter( 'pre_option_default_ping_status', fn() => 'closed' );
add_filter( 'pre_option_default_pingback_flag', fn() => '0' );

/* -------------------------------------------------- cart endpoints, CSRF */

/**
 * The Shopify-style cart endpoints carry no token (as on Shopify). Refuse POSTs
 * that a browser marks as coming from another site, so a third-party page cannot
 * fill or empty a visitor's cart. Same-site fetches and non-browser clients pass.
 * (POST /contact does the same check in mu-plugins/phloop-forms.php.)
 */
add_action( 'wp_loaded', function () {
	if ( ! function_exists( 'phloop_is_cross_site_post' ) || ! phloop_is_cross_site_post() ) {
		return;
	}
	$path = rtrim( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
	if ( in_array( $path, array( '/cart', '/cart/add', '/cart/add.js', '/cart/change.js', '/cart/update.js', '/cart/clear.js', '/cart/clear' ), true ) ) {
		nocache_headers();
		wp_send_json( array( 'status' => 403, 'message' => 'Forbidden', 'description' => 'Cross-site request refused.' ), 403 );
	}
}, 0 );

/**
 * Razorpay registers its Magic Checkout (1cc) REST routes even when that feature
 * is off, and some answer anonymous calls with internal error text. Keep them
 * only while Magic Checkout is switched on in the Razorpay settings.
 */
add_filter( 'rest_endpoints', function ( $endpoints ) {
	if ( function_exists( 'is1ccEnabled' ) && is1ccEnabled() ) {
		return $endpoints;
	}
	foreach ( array_keys( $endpoints ) as $route ) {
		if ( str_starts_with( $route, '/1cc/' ) ) {
			unset( $endpoints[ $route ] );
		}
	}
	return $endpoints;
} );

/*
 * Outgoing pings. The imported posts are queued to ping every site they link
 * to (and to fetch enclosures); the first WP-Cron run would do it. Never send them.
 */
remove_action( 'do_pings', 'do_all_pings', 10 );
add_filter( 'pre_option_ping_sites', '__return_empty_string' );
add_filter( 'enclosure_links', '__return_empty_array' );
