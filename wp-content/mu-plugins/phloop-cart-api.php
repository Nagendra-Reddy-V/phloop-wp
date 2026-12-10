<?php
/**
 * Plugin Name: PHLOOP cart API
 * Description: Answers Shopify's storefront cart endpoints from the WooCommerce cart, so the
 *              theme's cart drawer, add-to-cart buttons and cart page work unchanged.
 *
 *   GET  /cart.js            cart as JSON
 *   POST /cart/add.js        add (form, JSON, or items[]); returns the added line
 *   POST /cart/change.js     set a line's quantity (by key, line number or variant id); returns the cart
 *   POST /cart/update.js     set quantities from updates[]; returns the cart
 *   POST /cart/add           form post: add, then go to /cart
 *   POST /cart               form post from the cart page: update, and go to checkout if asked
 *   GET  /products.json      minimal product list (the theme's fallback add-to-cart reads it)
 *
 * Money is in paise, as Shopify's API returns it. Variant ids may be the WooCommerce
 * variation id or the old Shopify variant id (kept in _shopify_variant_id).
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_loaded', 'phloop_cart_api_route', 20 );

function phloop_cart_api_route() {
	if ( is_admin() || ! function_exists( 'WC' ) ) {
		return;
	}
	$path   = rtrim( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
	$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	$routes = array( '/cart.js', '/cart/add.js', '/cart/change.js', '/cart/update.js', '/cart/add', '/products.json' );
	if ( ! in_array( $path, $routes, true ) && ! ( $path === '/cart' && $method === 'POST' ) ) {
		return;
	}
	if ( null === WC()->cart ) {
		wc_load_cart();
	}
	$in = phloop_cart_input();

	switch ( $path ) {
		case '/cart.js':
			phloop_json( phloop_cart_json() );

		case '/products.json':
			phloop_json( phloop_products_json() );

		case '/cart/add.js':
			$keys = phloop_cart_add_items( $in );
			if ( is_wp_error( $keys ) ) {
				phloop_json( array( 'status' => 422, 'message' => 'Cart Error', 'description' => $keys->get_error_message() ), 422 );
			}
			$lines = array_values( array_filter( phloop_cart_json()['items'], fn( $l ) => in_array( $l['key'], $keys, true ) ) );
			phloop_json( count( $lines ) === 1 && empty( $in['items'] ) ? $lines[0] : array( 'items' => $lines ) );

		case '/cart/change.js':
			phloop_cart_change( $in );
			phloop_json( phloop_cart_json() );

		case '/cart/update.js':
			phloop_cart_updates( $in['updates'] ?? array() );
			phloop_json( phloop_cart_json() );

		case '/cart/add':
			phloop_cart_add_items( $in );
			wp_safe_redirect( wc_get_cart_url() );
			exit;

		case '/cart':
			phloop_cart_updates( $in['updates'] ?? array() );
			wp_safe_redirect( isset( $in['checkout'] ) ? wc_get_checkout_url() : wc_get_cart_url() );
			exit;
	}
}

function phloop_cart_input() {
	$in = wp_unslash( $_POST + $_GET );
	$ct = $_SERVER['CONTENT_TYPE'] ?? '';
	if ( stripos( $ct, 'application/json' ) !== false ) {
		$json = json_decode( file_get_contents( 'php://input' ), true );
		if ( is_array( $json ) ) {
			$in = array_merge( $in, $json );
		}
	}
	return $in;
}

function phloop_json( $data, $status = 200 ) {
	nocache_headers();
	wp_send_json( $data, $status );
}

function phloop_paise( $amount ) {
	return (int) round( (float) $amount * 100 );
}

/** WooCommerce product/variation id for a Shopify-style variant id. */
function phloop_resolve_variant( $id ) {
	$id = absint( $id );
	if ( ! $id ) {
		return 0;
	}
	if ( function_exists( 'phloop_variation_from_shopify_id' ) ) {
		$mapped = phloop_variation_from_shopify_id( $id );
		if ( $mapped ) {
			return $mapped;
		}
	}
	return get_post_type( $id ) ? $id : 0;
}

/** Add one or more lines. Returns the cart keys added, or WP_Error. */
function phloop_cart_add_items( $in ) {
	$items = ! empty( $in['items'] ) && is_array( $in['items'] )
		? $in['items']
		: array( array( 'id' => $in['id'] ?? 0, 'quantity' => $in['quantity'] ?? 1 ) );
	$keys = array();
	foreach ( $items as $item ) {
		$vid     = phloop_resolve_variant( $item['id'] ?? 0 );
		$product = $vid ? wc_get_product( $vid ) : null;
		if ( ! $product || ! $product->is_purchasable() ) {
			return new WP_Error( 'phloop_cart', 'This product is not available.' );
		}
		$qty = max( 1, absint( $item['quantity'] ?? 1 ) );
		if ( $product->is_type( 'variation' ) ) {
			$key = WC()->cart->add_to_cart( $product->get_parent_id(), $qty, $vid, $product->get_variation_attributes() );
		} else {
			$key = WC()->cart->add_to_cart( $vid, $qty );
		}
		if ( ! $key ) {
			$notices = wc_get_notices( 'error' );
			wc_clear_notices();
			return new WP_Error( 'phloop_cart', $notices ? wp_strip_all_tags( $notices[0]['notice'] ) : 'Could not add to cart.' );
		}
		$keys[] = $key;
	}
	return $keys;
}

/** /cart/change.js: id = line key or variant id, or line = 1-based position. */
function phloop_cart_change( $in ) {
	$qty   = max( 0, (int) ( $in['quantity'] ?? 0 ) );
	$cart  = WC()->cart->get_cart();
	$key   = '';
	$id    = (string) ( $in['id'] ?? '' );
	if ( $id !== '' && isset( $cart[ $id ] ) ) {
		$key = $id;
	} elseif ( ! empty( $in['line'] ) ) {
		$key = array_keys( $cart )[ (int) $in['line'] - 1 ] ?? '';
	} elseif ( $id !== '' ) {
		$vid = phloop_resolve_variant( $id );
		foreach ( $cart as $k => $line ) {
			if ( (int) ( $line['variation_id'] ?: $line['product_id'] ) === $vid ) {
				$key = $k;
				break;
			}
		}
	}
	if ( $key ) {
		$qty ? WC()->cart->set_quantity( $key, $qty ) : WC()->cart->remove_cart_item( $key );
	}
}

/** updates[key or variant id] = qty, or updates[] = qty by position. */
function phloop_cart_updates( $updates ) {
	if ( ! is_array( $updates ) ) {
		return;
	}
	$keys = array_keys( WC()->cart->get_cart() );
	foreach ( $updates as $k => $qty ) {
		$id   = is_int( $k ) && isset( $keys[ $k ] ) && ! isset( WC()->cart->get_cart()[ $k ] ) ? $keys[ $k ] : (string) $k;
		phloop_cart_change( array( 'id' => $id, 'quantity' => $qty ) );
	}
}

function phloop_cart_json() {
	WC()->cart->calculate_totals();
	$items = array();
	foreach ( WC()->cart->get_cart() as $key => $line ) {
		$product = $line['data'];
		$vid     = phloop_public_variant_id( $line['variation_id'] ?: $line['product_id'] );
		$parent  = wc_get_product( $line['product_id'] );
		$attrs   = $line['variation'] ? array_values( array_filter( $line['variation'] ) ) : array();
		$line_total = $line['line_total'] + $line['line_tax'];
		$image_id   = $product->get_image_id() ?: $parent->get_image_id();
		$items[]    = array(
			'key'                 => $key,
			'id'                  => $vid,
			'variant_id'          => $vid,
			'product_id'          => $line['product_id'],
			'quantity'            => $line['quantity'],
			'title'               => $parent->get_name() . ( $attrs ? ' - ' . implode( ' / ', $attrs ) : '' ),
			'product_title'       => $parent->get_name(),
			'variant_title'       => $attrs ? implode( ' / ', $attrs ) : null,
			'price'               => phloop_paise( wc_get_price_including_tax( $product ) ),
			'original_price'      => phloop_paise( wc_get_price_including_tax( $product ) ),
			'compare_at_price'    => $product->is_on_sale() ? phloop_paise( $product->get_regular_price() ) : null,
			'line_price'          => phloop_paise( $line_total ),
			'original_line_price' => phloop_paise( $line_total ),
			'final_price'         => phloop_paise( $line_total / max( 1, $line['quantity'] ) ),
			'final_line_price'    => phloop_paise( $line_total ),
			'image'               => $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : null,
			'url'                 => add_query_arg( 'variant', $vid, get_permalink( $line['product_id'] ) ),
			'handle'              => $parent->get_slug(),
			'sku'                 => $product->get_sku(),
			'requires_shipping'   => $product->needs_shipping(),
		);
	}
	$total = (float) WC()->cart->get_total( 'edit' );
	return array(
		'token'                => WC()->session ? WC()->session->get_customer_id() : '',
		'note'                 => null,
		'attributes'           => new stdClass(),
		'item_count'           => WC()->cart->get_cart_contents_count(),
		'items'                => $items,
		'items_subtotal_price' => phloop_paise( WC()->cart->get_subtotal() + WC()->cart->get_subtotal_tax() ),
		'original_total_price' => phloop_paise( WC()->cart->get_subtotal() + WC()->cart->get_subtotal_tax() ),
		'total_price'          => phloop_paise( $total ),
		'total_discount'       => phloop_paise( WC()->cart->get_discount_total() ),
		'total_weight'         => 0,
		'currency'             => get_woocommerce_currency(),
		'requires_shipping'    => WC()->cart->needs_shipping(),
	);
}

function phloop_products_json() {
	$out = array();
	foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => (int) ( $_GET['limit'] ?? 30 ) ) ) as $p ) {
		$variants = array();
		foreach ( $p->is_type( 'variable' ) ? $p->get_children() : array( $p->get_id() ) as $vid ) {
			$v          = wc_get_product( $vid );
			$variants[] = array(
				'id'               => phloop_public_variant_id( $vid ),
				'title'            => $v->is_type( 'variation' ) ? implode( ' / ', array_filter( $v->get_variation_attributes() ) ) : 'Default Title',
				'price'            => wc_format_decimal( $v->get_price(), 2 ),
				'compare_at_price' => $v->is_on_sale() ? wc_format_decimal( $v->get_regular_price(), 2 ) : null,
				'available'        => $v->is_in_stock(),
			);
		}
		$out[] = array( 'id' => $p->get_id(), 'title' => $p->get_name(), 'handle' => $p->get_slug(), 'variants' => $variants );
	}
	return array( 'products' => $out );
}
