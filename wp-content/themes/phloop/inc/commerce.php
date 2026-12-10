<?php
/**
 * QA fixes: commerce. Loaded by functions.php.
 *
 * - Razorpay is offered at checkout only once its API keys are saved.
 * - The /account page shows WooCommerce's account (login / register / orders) even
 *   though the imported page has no content.
 * - Cash-on-delivery orders get an honest thank-you text (not Razorpay's "charged").
 * - Brand styling for WooCommerce's own cart / checkout / account markup.
 * - One cart line holds at most PHLOOP_MAX_LINE_QTY of a variant, everywhere
 *   (Shopify cart API, cart and checkout blocks, classic forms).
 */

defined( 'ABSPATH' ) || exit;

/** Most of one variant per cart line. Shopify capped lines at stock; WooCommerce stock is not tracked. */
const PHLOOP_MAX_LINE_QTY = 10;

function phloop_max_line_qty( $product = null ) {
	return (int) apply_filters( 'phloop_max_line_qty', PHLOOP_MAX_LINE_QTY, $product );
}

/* ------------------------------------------------------------ payments */

/** Razorpay has no keys until the owner adds them; without keys it can only fail. */
function phloop_razorpay_ready() {
	$s = get_option( 'woocommerce_razorpay_settings', array() );
	return is_array( $s ) && ! empty( $s['key_id'] ) && ! empty( $s['key_secret'] );
}

add_filter( 'woocommerce_available_payment_gateways', function ( $gateways ) {
	if ( isset( $gateways['razorpay'] ) && ! phloop_razorpay_ready() ) {
		unset( $gateways['razorpay'] );
	}
	return $gateways;
}, 20 );

/* The checkout block lists registered methods from its own registry: drop Razorpay there too. */
add_action( 'woocommerce_blocks_payment_method_type_registration', function ( $registry ) {
	if ( ! phloop_razorpay_ready() && $registry->is_registered( 'razorpay' ) ) {
		$registry->unregister( 'razorpay' );
	}
}, 99 );

/*
 * The Razorpay plugin replaces the thank-you text on every order with "Your account has
 * been charged and your transaction is successful" - wrong for cash on delivery.
 */
add_filter( 'woocommerce_thankyou_order_received_text', function ( $text, $order ) {
	if ( $order instanceof WC_Order && 'razorpay' !== $order->get_payment_method() ) {
		return 'cod' === $order->get_payment_method()
			? 'Thank you. Your order has been received. Please keep the amount ready in cash for when your PHLOOP is delivered.'
			: __( 'Thank you. Your order has been received.', 'woocommerce' );
	}
	return $text;
}, 30, 2 );

/* ------------------------------------------------------------- account */

/** The account page was imported empty: render WooCommerce's account there. */
add_filter( 'the_content', function ( $content ) {
	if ( function_exists( 'is_account_page' ) && is_account_page() && in_the_loop() && is_main_query()
		&& '' === trim( wp_strip_all_tags( $content ) ) && ! has_shortcode( $content, 'woocommerce_my_account' ) ) {
		return do_shortcode( '[woocommerce_my_account]' );
	}
	return $content;
}, 5 );

/* Shopify customer URLs (/account/login, /register, /addresses, /logout, /recover) are
   redirected in mu-plugins/phloop-urls.php (SEO lead), not here. */

/** A physical product only: no "Downloads" tab in the account. */
add_filter( 'woocommerce_account_menu_items', function ( $items ) {
	unset( $items['downloads'] );
	return $items;
} );

/* -------------------------------------------------- WooCommerce page look */

/** Brand buttons and spacing on the cart, checkout and account pages (WooCommerce's own markup). */
add_action( 'wp_head', function () {
	if ( ! function_exists( 'is_cart' ) || ! ( is_cart() || is_checkout() || is_account_page() ) ) {
		return;
	}
	?>
<style id="phloop-commerce">
.phwp-content{padding-top:2rem;padding-bottom:3rem}
.phwp-content .wc-block-components-button:not(.is-link):not(.wc-block-components-chip),
.phwp-content .woocommerce button.button,.phwp-content .woocommerce a.button,.phwp-content .woocommerce .button{background:var(--color-primary,#FF4D2E);color:#fff;border:0;border-radius:999px;font-weight:600}
.phwp-content .wc-block-components-button:not(.is-link):not(.wc-block-components-chip):hover,
.phwp-content .woocommerce button.button:hover,.phwp-content .woocommerce a.button:hover{background:var(--color-primary-hover,#E8431F);color:#fff}
.phwp-content .woocommerce-MyAccount-navigation ul{list-style:none;margin:0;padding:0}
.phwp-content .woocommerce-MyAccount-navigation li.is-active a{color:var(--color-primary,#FF4D2E);font-weight:600}
.phwp-content .woocommerce-order-overview{display:flex;flex-wrap:wrap;gap:.75rem 2rem;padding:0;list-style:none;margin:1rem 0 2rem}
.phwp-content .woocommerce ul.woocommerce-order-overview::before,.phwp-content .woocommerce ul.woocommerce-order-overview::after{display:none}
.phwp-content .woocommerce ul.woocommerce-order-overview li{float:none;margin:0;padding:0 2rem 0 0;border-right:1px dashed #d3ced2}
.phwp-content .woocommerce-order-details,.phwp-content .woocommerce-customer-details{margin-top:2rem}
</style>
	<?php
}, 100 );

/* ------------------------------------------------------ quantity limits */

/* Cart and checkout blocks (Store API). */
add_filter( 'woocommerce_store_api_product_quantity_maximum', function ( $max, $product ) {
	return min( (int) $max, phloop_max_line_qty( $product ) );
}, 10, 2 );

/* Classic quantity inputs. */
add_filter( 'woocommerce_quantity_input_max', function ( $max, $product ) {
	$limit = phloop_max_line_qty( $product );
	return ( $max < 0 || '' === $max ) ? $limit : min( (int) $max, $limit );
}, 10, 2 );

/* Any add to cart (Store API, classic forms): the line may not go over the limit. */
add_filter( 'woocommerce_add_to_cart_validation', function ( $ok, $product_id, $qty, $variation_id = 0 ) {
	if ( ! $ok || ! WC()->cart ) {
		return $ok;
	}
	$id   = $variation_id ?: $product_id;
	$have = 0;
	foreach ( WC()->cart->get_cart() as $line ) {
		if ( (int) ( $line['variation_id'] ?: $line['product_id'] ) === (int) $id ) {
			$have += (int) $line['quantity'];
		}
	}
	$limit = phloop_max_line_qty( wc_get_product( $id ) );
	if ( $have + (int) $qty > $limit ) {
		wc_add_notice( sprintf( 'You can order up to %d of this item at a time. For bulk orders, please contact us.', $limit ), 'error' );
		return false;
	}
	return $ok;
}, 10, 4 );

/* Quantity changes on the cart page (classic form and Store API both end in set_quantity). */
add_action( 'woocommerce_after_cart_item_quantity_update', function ( $key, $qty ) {
	$limit = phloop_max_line_qty( WC()->cart->get_cart()[ $key ]['data'] ?? null );
	if ( $qty > $limit ) {
		WC()->cart->set_quantity( $key, $limit, false );
	}
}, 10, 2 );

/* --------------------------------------------- live prices on the product page */

/** Shopify's money format on this store: "₹{{amount_no_decimals}}" (rounded, Indian grouping as shown). */
function phloop_money_whole( $amount ) {
	return '₹' . phloop_indian_number( round( (float) $amount ), 0 );
}

/**
 * Live WooCommerce figures for every variation, keyed by the public (Shopify)
 * variant id, computed the way main-product.liquid computed them.
 */
function phloop_live_variants( $product ) {
	$out = array();
	foreach ( $product->get_children() as $vid ) {
		$v = wc_get_product( $vid );
		if ( ! $v ) {
			continue;
		}
		$price   = (float) $v->get_price();
		$regular = (float) $v->get_regular_price();
		$pack    = (string) ( array_values( $v->get_variation_attributes() )[1] ?? '' );
		$qty     = preg_match( '/\((\d+)\)/', $pack, $m ) ? max( 1, (int) $m[1] ) : 1;
		$out[ phloop_public_variant_id( $vid ) ] = array(
			'price'     => phloop_money_whole( $price ),
			'compare'   => $regular > $price ? phloop_money_whole( $regular ) : null,
			'save'      => $regular > $price ? intdiv( (int) round( ( $regular - $price ) * 100 ) * 100, (int) round( $regular * 100 ) ) : null,
			'per'       => phloop_money_whole( $price / $qty ),
			'available' => $v->is_in_stock() && $v->is_purchasable(),
		);
	}
	return $out;
}

/**
 * The stored product page was rendered by Shopify with the prices of that day.
 * Its variant data (#pdpData) drives every price the picker shows, so the
 * figures in it - and the first-paint price, MRP, SAVE % and add-to-cart
 * label - are replaced with WooCommerce's current ones. Hand-written text that
 * mentions prices (FAQ answers, comparison copy) stays as written, as it did
 * on Shopify; the admin notice below flags it when prices change.
 */
add_filter( 'phloop_snapshot_html', function ( $html ) {
	if ( ! is_singular( 'product' ) ) {
		return $html;
	}
	$product = wc_get_product( get_queried_object_id() );
	if ( ! $product || ! $product->is_type( 'variable' ) ) {
		return $html;
	}
	$live  = phloop_live_variants( $product );
	$first = null;
	$html  = preg_replace_callback( '#(<script[^>]*\bid="pdpData"[^>]*>)(.*?)(</script>)#s', function ( $m ) use ( $live, &$first ) {
		$json = preg_replace_callback( '#\{[^{}]*"id":\s*(\d+)[^{}]*\}#s', function ( $o ) use ( $live, &$first ) {
			$id = $o[1];
			if ( ! isset( $live[ $id ] ) ) {
				return $o[0];
			}
			$v   = $live[ $id ];
			$obj = $o[0];
			$set = function ( $key, $val ) use ( &$obj ) {
				$enc = null === $val ? 'null' : ( is_bool( $val ) ? ( $val ? 'true' : 'false' ) : ( is_int( $val ) ? (string) $val : wp_json_encode( $val, JSON_UNESCAPED_UNICODE ) ) );
				$obj = preg_replace( '#("' . $key . '":\s*)("(?:[^"\\\\]|\\\\.)*"|null|true|false|-?\d+)#', '${1}' . str_replace( '$', '\$', $enc ), $obj, 1 );
			};
			foreach ( array( 'price', 'compare', 'save', 'per', 'available' ) as $k ) {
				$set( $k, $v[ $k ] );
			}
			if ( null === $first && $v['available'] ) {
				$first = $v;
			}
			return $obj;
		}, $m[2] );
		return $m[1] . $json . $m[3];
	}, $html, 1 );
	if ( $first ) {
		$html = preg_replace( '#(<span class="pdp__price" id="pdpPrice">)[^<]*#', '${1}' . $first['price'], $html, 1 );
		$html = preg_replace( '#(<span class="pdp__compare" id="pdpCompare">)[^<]*#', '${1}' . ( $first['compare'] ?? '' ), $html, 1 );
		$html = preg_replace( '#(<span class="pdp__save" id="pdpSave">)[^<]*#', '${1}SAVE ' . (int) $first['save'] . '%', $html, 1 );
		$html = preg_replace( '#(<button class="pdp__atc hero__btn"[^>]*>\s*Add to cart - )₹[\d,]+#', '${1}' . $first['price'], $html, 1 );
	}
	return $html;
} );

/** Tell the owner when live prices no longer match the prices written into the page copy. */
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'edit_products' ) ) {
		return;
	}
	$post = get_page_by_path( PHLOOP_PRODUCT, OBJECT, 'product' );
	$p    = $post ? wc_get_product( $post->ID ) : null;
	$snap = $post ? (string) get_post_meta( $post->ID, '_phloop_snapshot', true ) : '';
	if ( ! $p || ! $p->is_type( 'variable' ) || ! preg_match( '#<script[^>]*\bid="pdpData"[^>]*>(.*?)</script>#s', $snap, $m ) ) {
		return;
	}
	$changed = array();
	foreach ( phloop_live_variants( $p ) as $id => $v ) {
		if ( preg_match( '#"id":\s*' . $id . '\b[^{}]*?"price":\s*"([^"]*)"[^{}]*?"compare":\s*("([^"]*)"|null)#s', $m[1], $o ) ) {
			if ( $o[1] !== $v['price'] || ( $o[3] ?? '' ) !== (string) $v['compare'] ) {
				$changed[] = esc_html( "{$o[1]} → {$v['price']}" );
			}
		}
	}
	if ( $changed ) {
		echo '<div class="notice notice-warning"><p><strong>PHLOOP prices changed</strong> (' . implode( ', ', $changed ) . '). The product page price, picker and cart already use the new prices. Text written by hand still shows the old ones: the product page FAQ and comparison table, the home page, repair pages, articles and /pages/llms. Update those mentions.</p></div>';
	}
} );
