<?php
/**
 * Plugin Name: PHLOOP cart API
 * Description: Answers Shopify's storefront cart endpoints from the WooCommerce cart, so the
 *              theme's cart drawer, add-to-cart buttons and cart page work unchanged.
 *
 *   GET  /cart.js            cart as JSON
 *   POST /cart/add.js        add (form, JSON, or items[]); returns the added line(s)
 *   POST /cart/change.js     set a line's quantity (by key, line number or variant id); returns the cart
 *   POST /cart/update.js     set quantities from updates[] (adds variants not yet in the cart); returns the cart
 *   POST /cart/clear.js      empty the cart; returns the cart
 *   POST /cart/add           form post (article / repair-page buy boxes): add, then go to /cart
 *   POST /cart               form post from a Shopify-style cart form: update, and go to checkout if asked
 *   GET  /products.json      minimal product list (the theme's fallback add-to-cart reads it)
 *
 * Shapes and error bodies follow shopify.dev/docs/api/ajax/reference/cart:
 *   add.js     unknown variant      422 {status:422, message:"Cart Error", description:"Cannot find variant"}
 *              sold out             422 "The product 'X' is already sold out."
 *              over the line limit  422 "You can't add more X to the cart." (adds what fits, as Shopify does)
 *   change.js  line not in cart     400 {status:"bad_request", message/description:"no valid id or line parameter"}
 *   update.js  unknown variant      404 "Cannot find variant"
 *
 * Money is in paise, as Shopify's API returns it. Variant ids may be the WooCommerce
 * variation id or the old Shopify variant id (kept in _shopify_variant_id). Prices always
 * come from WooCommerce: any price sent by the browser is ignored.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_loaded', 'phloop_cart_api_route', 20 );

function phloop_cart_api_route() {
	if ( is_admin() || ! function_exists( 'WC' ) ) {
		return;
	}
	$path   = rtrim( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
	$method = strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
	$routes = array( '/cart.js', '/cart/add.js', '/cart/change.js', '/cart/update.js', '/cart/clear.js', '/cart/add', '/cart/clear', '/products.json' );
	if ( ! in_array( $path, $routes, true ) && ! ( $path === '/cart' && $method === 'POST' ) ) {
		return;
	}
	if ( null === WC()->cart ) {
		wc_load_cart();
	}
	// Endpoints that change the cart only take POST (Shopify's /cart/add also takes a GET link).
	if ( in_array( $path, array( '/cart/change.js', '/cart/update.js', '/cart/clear.js', '/cart/clear' ), true ) && 'POST' !== $method ) {
		phloop_json( array( 'status' => 405, 'message' => 'Method Not Allowed', 'description' => 'Use POST.' ), 405 );
	}
	$in = phloop_cart_input();

	switch ( $path ) {
		case '/cart.js':
			phloop_json( phloop_cart_json() );

		case '/products.json':
			phloop_json( phloop_products_json() );

		case '/cart/add.js':
			$result = phloop_cart_add_items( $in );
			if ( is_wp_error( $result ) ) {
				phloop_cart_error( $result );
			}
			$items = phloop_cart_json()['items'];
			$lines = array();
			foreach ( $result as $key ) { // in request order, one entry per added line
				foreach ( $items as $l ) {
					if ( $l['key'] === $key ) {
						$lines[] = $l;
					}
				}
			}
			phloop_json( empty( $in['items'] ) && 1 === count( $lines ) ? $lines[0] : array( 'items' => $lines ) );

		case '/cart/change.js':
			$result = phloop_cart_change( $in );
			if ( is_wp_error( $result ) ) {
				phloop_cart_error( $result );
			}
			phloop_json( phloop_cart_json() );

		case '/cart/update.js':
			$result = phloop_cart_updates( $in['updates'] ?? array() );
			if ( is_wp_error( $result ) ) {
				phloop_cart_error( $result );
			}
			phloop_json( phloop_cart_json() );

		case '/cart/clear.js':
			WC()->cart->empty_cart();
			phloop_json( phloop_cart_json() );

		case '/cart/clear':
			WC()->cart->empty_cart();
			wp_safe_redirect( wc_get_cart_url() );
			exit;

		case '/cart/add':
			$result = phloop_cart_add_items( $in );
			if ( is_wp_error( $result ) ) {
				wc_add_notice( esc_html( phloop_cart_message( $result ) ), 'error' );
			}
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

function phloop_cart_message( WP_Error $e ) {
	return html_entity_decode( wp_strip_all_tags( $e->get_error_message() ), ENT_QUOTES, 'UTF-8' );
}

/** A WP_Error from the cart functions, as Shopify's error body. */
function phloop_cart_error( WP_Error $e ) {
	$data   = $e->get_error_data();
	$status = (int) ( is_array( $data ) && isset( $data['status'] ) ? $data['status'] : 422 );
	$msg    = phloop_cart_message( $e );
	if ( 400 === $status ) {
		phloop_json( array( 'status' => 'bad_request', 'message' => $msg, 'description' => $msg ), 400 );
	}
	phloop_json( array( 'status' => $status, 'message' => 'Cart Error', 'description' => $msg ), $status );
}

function phloop_cart_err( $msg, $status = 422 ) {
	return new WP_Error( 'phloop_cart', $msg, array( 'status' => $status ) );
}

function phloop_paise( $amount ) {
	return (int) round( (float) $amount * 100 );
}

/** Most of one variant a single cart line may hold (limit set in the theme's inc/commerce.php). 0 = no limit. */
function phloop_line_max( $product ) {
	$max = function_exists( 'phloop_max_line_qty' ) ? (int) phloop_max_line_qty( $product ) : 0;
	if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
		$stock = max( 0, (int) $product->get_stock_quantity() );
		$max   = $max ? min( $max, $stock ) : $stock;
	}
	return $max;
}

/** WooCommerce product/variation id for a Shopify-style variant id. */
function phloop_resolve_variant( $id ) {
	$id = is_scalar( $id ) && ctype_digit( (string) $id ) ? absint( $id ) : 0;
	if ( ! $id ) {
		return 0;
	}
	if ( function_exists( 'phloop_variation_from_shopify_id' ) ) {
		$mapped = phloop_variation_from_shopify_id( $id );
		if ( $mapped ) {
			return $mapped;
		}
	}
	return in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ? $id : 0;
}

/** A buyable variant for a Shopify-style id, or WP_Error. */
function phloop_cart_product( $id ) {
	$vid     = phloop_resolve_variant( $id );
	$product = $vid ? wc_get_product( $vid ) : null;
	// A variable product's own id is not a variant (Shopify ids never pointed at one).
	if ( ! $product || $product->is_type( 'variable' ) || ! $product->is_purchasable()
		|| 'publish' !== get_post_status( $product->get_parent_id() ?: $product->get_id() ) ) {
		return phloop_cart_err( 'Cannot find variant' );
	}
	if ( ! $product->is_in_stock() ) {
		return phloop_cart_err( sprintf( "The product '%s' is already sold out.", phloop_line_title( $product ) ) );
	}
	return $product;
}

function phloop_line_title( $product ) {
	$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
	$attrs  = $product->is_type( 'variation' ) ? array_values( array_filter( $product->get_variation_attributes() ) ) : array();
	return $parent->get_name() . ( $attrs ? ' - ' . implode( ' / ', $attrs ) : '' );
}

/** Cart key of the line holding this WooCommerce product/variation id, or ''. */
function phloop_cart_key_for( $wc_id ) {
	foreach ( WC()->cart->get_cart() as $k => $line ) {
		if ( (int) ( $line['variation_id'] ?: $line['product_id'] ) === (int) $wc_id ) {
			return $k;
		}
	}
	return '';
}

/** Quantity as sent: missing means 1; anything that is not a whole number >= $min is rejected. */
function phloop_cart_qty( $raw, $min = 1 ) {
	if ( null === $raw || '' === $raw ) {
		return 1;
	}
	if ( ! is_scalar( $raw ) || ! preg_match( '/^\s*-?\d+\s*$/', (string) $raw ) || (int) $raw < $min ) {
		return phloop_cart_err( 'Quantity must be a whole number of at least ' . $min . '.' );
	}
	return (int) $raw;
}

/**
 * Add one or more lines. Every line is checked before any is added, so a bad
 * id in items[] leaves the cart as it was. Returns the cart keys added, or WP_Error.
 */
function phloop_cart_add_items( $in ) {
	if ( ! empty( $in['items'] ) && is_array( $in['items'] ) ) {
		$items = array_values( $in['items'] );
	} elseif ( isset( $in['id'] ) && '' !== $in['id'] ) {
		$items = array( array( 'id' => $in['id'], 'quantity' => $in['quantity'] ?? null ) );
	} else {
		return phloop_cart_err( 'Required parameter missing or invalid: items', 400 );
	}

	$todo = array();
	foreach ( $items as $item ) {
		if ( ! is_array( $item ) ) {
			return phloop_cart_err( 'Required parameter missing or invalid: items', 400 );
		}
		$product = phloop_cart_product( $item['id'] ?? 0 );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$qty = phloop_cart_qty( $item['quantity'] ?? null );
		if ( is_wp_error( $qty ) ) {
			return $qty;
		}
		$todo[] = array( $product, $qty );
	}

	$keys  = array();
	$error = null;
	foreach ( $todo as list( $product, $qty ) ) {
		$max = phloop_line_max( $product );
		if ( $max ) {
			$key  = phloop_cart_key_for( $product->get_id() );
			$have = $key ? (int) WC()->cart->get_cart()[ $key ]['quantity'] : 0;
			if ( $have + $qty > $max ) {
				$error = phloop_cart_err( sprintf( "You can't add more %s to the cart.", phloop_line_title( $product ) ) );
				$qty   = $max - $have; // Shopify adds what fits and reports the rest
				if ( $qty < 1 ) {
					continue;
				}
			}
		}
		if ( $product->is_type( 'variation' ) ) {
			$key = WC()->cart->add_to_cart( $product->get_parent_id(), $qty, $product->get_id(), $product->get_variation_attributes() );
		} else {
			$key = WC()->cart->add_to_cart( $product->get_id(), $qty );
		}
		if ( ! $key ) {
			$notices = wc_get_notices( 'error' );
			wc_clear_notices();
			return phloop_cart_err( $notices ? $notices[0]['notice'] : 'Could not add to cart.' );
		}
		$keys[] = $key;
	}
	return $error ?: $keys;
}

/** Set a line's quantity, clamped to the line limit; 0 removes it. */
function phloop_cart_set_qty( $key, $qty ) {
	$line = WC()->cart->get_cart()[ $key ] ?? null;
	if ( ! $line ) {
		return;
	}
	$max = phloop_line_max( $line['data'] );
	if ( $max ) {
		$qty = min( $qty, $max );
	}
	$qty > 0 ? WC()->cart->set_quantity( $key, $qty ) : WC()->cart->remove_cart_item( $key );
}

/** /cart/change.js: id = line key or variant id, or line = 1-based position. */
function phloop_cart_change( $in ) {
	$qty = phloop_cart_qty( $in['quantity'] ?? null, 0 );
	if ( is_wp_error( $qty ) ) {
		return $qty;
	}
	$cart = WC()->cart->get_cart();
	$key  = '';
	$id   = is_scalar( $in['id'] ?? null ) ? (string) $in['id'] : '';
	if ( $id !== '' && isset( $cart[ $id ] ) ) {
		$key = $id;
	} elseif ( ! empty( $in['line'] ) && is_scalar( $in['line'] ) && ctype_digit( (string) $in['line'] ) ) {
		$key = array_keys( $cart )[ (int) $in['line'] - 1 ] ?? '';
	} elseif ( $id !== '' ) {
		$vid = phloop_resolve_variant( $id );
		$key = $vid ? phloop_cart_key_for( $vid ) : '';
	}
	if ( ! $key ) {
		return phloop_cart_err( 'no valid id or line parameter', 400 );
	}
	phloop_cart_set_qty( $key, $qty );
	return true;
}

/**
 * updates[key or variant id] = qty, or updates[] = qty by position (when the list
 * is as long as the cart). A variant that is not in the cart yet is added, as on Shopify.
 */
function phloop_cart_updates( $updates ) {
	if ( ! is_array( $updates ) ) {
		return true;
	}
	$cart = WC()->cart->get_cart();
	$keys = array_keys( $cart );
	$list = $updates && array_is_list( $updates ) && count( $updates ) === count( $keys );
	foreach ( $updates as $k => $raw ) {
		$qty = phloop_cart_qty( $raw, 0 );
		if ( is_wp_error( $qty ) ) {
			return $qty;
		}
		if ( $list ) {
			$key = $keys[ $k ];
		} elseif ( isset( $cart[ (string) $k ] ) ) {
			$key = (string) $k;
		} else {
			$product = phloop_cart_product( $k );
			if ( is_wp_error( $product ) ) {
				return 'Cannot find variant' === $product->get_error_message() ? phloop_cart_err( 'Cannot find variant', 404 ) : $product;
			}
			$key = phloop_cart_key_for( $product->get_id() );
			if ( ! $key ) {
				if ( $qty > 0 ) {
					$added = phloop_cart_add_items( array( 'id' => $k, 'quantity' => $qty ) );
					if ( is_wp_error( $added ) ) {
						return $added;
					}
				}
				continue;
			}
		}
		phloop_cart_set_qty( $key, $qty );
	}
	return true;
}

function phloop_cart_json() {
	WC()->cart->calculate_totals();
	$items = array();
	foreach ( WC()->cart->get_cart() as $key => $line ) {
		$product    = $line['data'];
		$vid        = phloop_public_variant_id( $line['variation_id'] ?: $line['product_id'] );
		$parent     = wc_get_product( $line['product_id'] );
		$attrs      = $line['variation'] ? array_values( array_filter( $line['variation'] ) ) : array();
		$qty        = (int) $line['quantity'];
		$unit       = phloop_paise( wc_get_price_including_tax( $product ) );
		$line_total = phloop_paise( $line['line_total'] + $line['line_tax'] );
		$line_orig  = phloop_paise( $line['line_subtotal'] + $line['line_subtotal_tax'] );
		$image_id   = $product->get_image_id() ?: $parent->get_image_id();
		$image      = $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : null;
		$shop_pid   = (int) ( get_post_meta( $line['product_id'], '_shopify_product_id', true ) ?: $line['product_id'] );
		$options    = array();
		foreach ( $product->is_type( 'variation' ) ? $product->get_variation_attributes( false ) : array() as $tax => $value ) {
			$options[] = array( 'name' => wc_attribute_label( $tax, $parent ), 'value' => $value );
		}
		$items[] = array(
			'id'                               => $vid,
			'properties'                       => new stdClass(),
			'quantity'                         => $qty,
			'variant_id'                       => $vid,
			'key'                              => $key,
			'title'                            => $parent->get_name() . ( $attrs ? ' - ' . implode( ' / ', $attrs ) : '' ),
			'price'                            => $unit,
			'original_price'                   => $unit,
			'discounted_price'                 => (int) round( $line_total / max( 1, $qty ) ),
			'line_price'                       => $line_total,
			'original_line_price'              => $line_orig,
			'total_discount'                   => max( 0, $line_orig - $line_total ),
			'discounts'                        => array(),
			'sku'                              => $product->get_sku(),
			'grams'                            => 0,
			'vendor'                           => 'PHLOOP',
			'taxable'                          => $product->is_taxable(),
			'product_id'                       => $shop_pid,
			'product_has_only_default_variant' => ! $product->is_type( 'variation' ),
			'gift_card'                        => false,
			'final_price'                      => (int) round( $line_total / max( 1, $qty ) ),
			'final_line_price'                 => $line_total,
			'url'                              => wp_make_link_relative( add_query_arg( 'variant', $vid, get_permalink( $line['product_id'] ) ) ),
			'featured_image'                   => $image ? array( 'url' => $image, 'alt' => get_post_meta( $image_id, '_wp_attachment_image_alt', true ) ?: $parent->get_name() ) : null,
			'image'                            => $image,
			'handle'                           => $parent->get_slug(),
			'requires_shipping'                => $product->needs_shipping(),
			'product_type'                     => '',
			'product_title'                    => $parent->get_name(),
			'variant_title'                    => $attrs ? implode( ' / ', $attrs ) : null,
			'variant_options'                  => $attrs ?: array( 'Default Title' ),
			'options_with_values'              => $options,
			'compare_at_price'                 => $product->is_on_sale() ? phloop_paise( $product->get_regular_price() ) : null,
			'line_level_discount_allocations'  => array(),
			'line_level_total_discount'        => 0,
			'quantity_rule'                    => array( 'min' => 1, 'max' => phloop_line_max( $product ) ?: null, 'increment' => 1 ),
		);
	}
	$subtotal = phloop_paise( WC()->cart->get_subtotal() + WC()->cart->get_subtotal_tax() );
	return array(
		'token'                            => WC()->session ? (string) WC()->session->get_customer_id() : '',
		'note'                             => null,
		'attributes'                       => new stdClass(),
		'original_total_price'             => $subtotal,
		'total_price'                      => phloop_paise( WC()->cart->get_total( 'edit' ) ),
		'total_discount'                   => phloop_paise( WC()->cart->get_discount_total() + WC()->cart->get_discount_tax() ),
		'total_weight'                     => 0,
		'item_count'                       => WC()->cart->get_cart_contents_count(),
		'items'                            => $items,
		'requires_shipping'                => WC()->cart->needs_shipping(),
		'currency'                         => get_woocommerce_currency(),
		'items_subtotal_price'             => $subtotal,
		'cart_level_discount_applications' => array(),
	);
}

function phloop_products_json() {
	$limit = min( 250, max( 1, (int) ( $_GET['limit'] ?? 30 ) ) );
	$page  = max( 1, (int) ( $_GET['page'] ?? 1 ) );
	$out   = array();
	foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => $limit, 'page' => $page, 'orderby' => 'date', 'order' => 'ASC' ) ) as $p ) {
		$pid      = (int) ( get_post_meta( $p->get_id(), '_shopify_product_id', true ) ?: $p->get_id() );
		$variants = array();
		foreach ( $p->is_type( 'variable' ) ? $p->get_children() : array( $p->get_id() ) as $vid ) {
			$v = wc_get_product( $vid );
			if ( ! $v || 'publish' !== get_post_status( $vid ) ) {
				continue;
			}
			$opts       = $v->is_type( 'variation' ) ? array_values( $v->get_variation_attributes() ) : array( 'Default Title' );
			$variants[] = array(
				'id'                => phloop_public_variant_id( $vid ),
				'title'             => $v->is_type( 'variation' ) ? implode( ' / ', array_filter( $opts ) ) : 'Default Title',
				'option1'           => $opts[0] ?? null,
				'option2'           => $opts[1] ?? null,
				'option3'           => $opts[2] ?? null,
				'sku'               => $v->get_sku(),
				'requires_shipping' => $v->needs_shipping(),
				'taxable'           => $v->is_taxable(),
				'available'         => $v->is_purchasable() && $v->is_in_stock(),
				'price'             => wc_format_decimal( $v->get_price(), 2 ),
				'compare_at_price'  => $v->is_on_sale() ? wc_format_decimal( $v->get_regular_price(), 2 ) : null,
				'position'          => count( $variants ) + 1,
				'product_id'        => $pid,
			);
		}
		$out[] = array(
			'id'       => $pid,
			'title'    => $p->get_name(),
			'handle'   => $p->get_slug(),
			'vendor'   => 'PHLOOP',
			'variants' => $variants,
		);
	}
	return array( 'products' => $out );
}
