<?php
/**
 * Store settings the owner decided (Dec 2026). Safe to re-run.
 *   php local/wp-cli.phar --path=local/site eval-file tools/store/settings.php [stock]
 *
 * - Prepaid only: Razorpay; cash on delivery off.
 * - Stock tracked per variant, no overselling (as on Shopify). Quantities from
 *   data/stock.json only when "stock" is passed, so a re-run never overwrites
 *   live stock by accident.
 * - Invoices: PDF invoice attached to the customer's order emails and in
 *   My Account. No GST lines: the business has no GSTIN yet.
 */

defined( 'ABSPATH' ) || exit;
$root = dirname( __DIR__, 2 );

/* Payments: prepaid only. */
$cod            = (array) get_option( 'woocommerce_cod_settings', array() );
$cod['enabled'] = 'no';
update_option( 'woocommerce_cod_settings', $cod );
foreach ( array( 'bacs', 'cheque' ) as $g ) {
	$s            = (array) get_option( "woocommerce_{$g}_settings", array() );
	$s['enabled'] = 'no';
	update_option( "woocommerce_{$g}_settings", $s );
}
// Razorpay: everything except the keys, which the owner enters in
// WooCommerce > Settings > Payments > Razorpay (test keys on staging, live keys at launch).
$rzp = array_merge( (array) get_option( 'woocommerce_razorpay_settings', array() ), array(
	'enabled'               => 'yes',
	'title'                 => 'UPI, Cards, NetBanking',
	'description'           => 'Pay securely via UPI, Credit/Debit Card, or Internet Banking through Razorpay.',
	'payment_action'        => 'capture',
	'order_success_message' => 'Thank you for shopping with PHLOOP. Your payment was successful and your order is confirmed. We will dispatch it soon.',
	'enable_1cc_debug_mode' => 'no',
	'route_enable'          => 'no',
) );
update_option( 'woocommerce_razorpay_settings', $rzp );
WP_CLI::log( 'Payments: cash on delivery, bank transfer and cheque off. Razorpay on (shows at checkout once its keys are saved).' );

/* Stock, as Shopify: tracked per variant, deny when out of stock. */
update_option( 'woocommerce_manage_stock', 'yes' );
update_option( 'woocommerce_hold_stock_minutes', '60' );
update_option( 'woocommerce_notify_low_stock', 'yes' );
update_option( 'woocommerce_notify_no_stock', 'yes' );
update_option( 'woocommerce_notify_low_stock_amount', '5' );
update_option( 'woocommerce_notify_no_stock_amount', '0' );
update_option( 'woocommerce_stock_email_recipient', 'phloopsupport@gmail.com' );
update_option( 'woocommerce_hide_out_of_stock_items', 'no' );
update_option( 'woocommerce_stock_format', 'no_amounts' );

$stock = in_array( 'stock', $args ?? array(), true )
	? json_decode( file_get_contents( "$root/data/stock.json" ), true )
	: null;
$ids = get_posts( array( 'post_type' => 'product_variation', 'numberposts' => -1, 'post_status' => 'any', 'fields' => 'ids' ) );
foreach ( $ids as $id ) {
	$v   = wc_get_product( $id );
	$sid = (string) get_post_meta( $id, '_shopify_variant_id', true );
	$v->set_manage_stock( true );
	$v->set_backorders( 'no' );
	if ( $stock && isset( $stock[ $sid ] ) ) {
		$v->set_stock_quantity( (int) $stock[ $sid ] );
	}
	$v->save();
	WP_CLI::log( sprintf( 'Stock: %-40s %s', $v->get_name(), $v->get_stock_quantity() ) );
}
foreach ( get_posts( array( 'post_type' => 'product', 'numberposts' => -1, 'fields' => 'ids' ) ) as $pid ) {
	$p = wc_get_product( $pid );
	$p->set_manage_stock( false ); // stock lives on the variants
	$p->save();
}

/* Invoices (PDF Invoices & Packing Slips for WooCommerce). */
$d = function ( $v ) { return array( 'default' => $v ); };
$general = array_merge( (array) get_option( 'wpo_wcpdf_settings_general', array() ), array(
	'download_display'      => 'display',
	'paper_size'            => 'a4',
	'currency_font'         => 1,
	'shop_name'             => $d( 'Phloop Innovations' ),
	'shop_address_line_1'   => $d( 'HB Colony, Moula Ali' ),
	'shop_address_city'     => $d( 'Hyderabad' ),
	'shop_address_postcode' => $d( '500040' ),
	'shop_address_state'    => $d( 'Telangana' ),
	'shop_address_country'  => $d( 'IN' ),
	'shop_email_address'    => $d( 'phloopsupport@gmail.com' ),
	'footer'                => $d( 'Thank you for shopping with PHLOOP. Questions? phloopsupport@gmail.com - www.phloop.com' ),
) );
update_option( 'wpo_wcpdf_settings_general', $general );

$invoice = array_merge( (array) get_option( 'wpo_wcpdf_documents_settings_invoice', array() ), array(
	'enabled'                  => 1,
	'attach_to_email_ids'      => array( 'customer_processing_order' => 1, 'customer_completed_order' => 1, 'new_order' => 1 ),
	'disable_for_statuses'     => array( 'wc-pending', 'wc-failed', 'wc-cancelled' ),
	'display_shipping_address' => 'when_different',
	'display_email'            => 1,
	'display_phone'            => 1,
	'display_date'             => 'document_date',
	'display_number'           => 'invoice_number',
	'number_format'            => array( 'prefix' => 'PHL-[invoice_year]-', 'suffix' => '', 'padding' => 4 ),
	'reset_number_yearly'      => 1,
	'my_account_buttons'       => 'available',
) );
update_option( 'wpo_wcpdf_documents_settings_invoice', $invoice );
WP_CLI::log( 'Invoices: on, attached to processing/completed emails and the new-order email, numbered PHL-YYYY-0001.' );
