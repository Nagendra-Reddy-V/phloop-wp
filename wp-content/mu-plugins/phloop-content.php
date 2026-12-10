<?php
/**
 * Plugin Name: PHLOOP content model
 * Description: Repair-cost models, and the SEO/summary/CTA fields that Shopify kept in metafields.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repair-cost data (Shopify metaobject "repair_model"): one record per phone model,
 * edited in wp-admin under "Repair models". Not public on its own; the brand pages
 * (/pages/{brand}-screen-repair-cost) and the all-brands table render it.
 */
add_action( 'init', function () {
	register_post_type( 'repair_model', array(
		'label'        => 'Repair models',
		'labels'       => array( 'singular_name' => 'Repair model', 'add_new_item' => 'Add repair model' ),
		'public'       => false,
		'show_ui'      => true,
		'show_in_rest' => true,
		'menu_icon'    => 'dashicons-smartphone',
		'supports'     => array( 'title', 'thumbnail', 'page-attributes', 'custom-fields' ),
	) );

	$text = array( 'type' => 'string', 'single' => true, 'show_in_rest' => true );
	foreach ( array( 'brand', 'brand_slug', 'model_slug', 'panel', 'new_price', 'detail', 'screen_cost', 'battery_cost',
		'back_glass_cost', 'charging_port_cost', 'camera_cost', 'motherboard_cost' ) as $key ) {
		register_post_meta( 'repair_model', $key, $text );
	}

	// SEO title/description: Shopify's global.title_tag / global.description_tag.
	foreach ( array( 'post', 'page', 'product' ) as $type ) {
		register_post_meta( $type, '_phloop_seo_title', $text );
		register_post_meta( $type, '_phloop_seo_description', $text );
	}
	// Blog post extras: custom.summary (list), custom.cta_heading / cta_heading_accent / cta_text.
	register_post_meta( 'post', '_phloop_summary', array( 'type' => 'array', 'single' => true ) );
	foreach ( array( '_phloop_cta_heading', '_phloop_cta_heading_accent', '_phloop_cta_text' ) as $key ) {
		register_post_meta( 'post', $key, $text );
	}
} );

/** All repair models, in brand order then model order. Cached per request. */
function phloop_repair_models( $brand_slug = '' ) {
	static $all = null;
	if ( null === $all ) {
		$all = array();
		$posts = get_posts( array(
			'post_type'   => 'repair_model',
			'numberposts' => -1,
			'orderby'     => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
		) );
		foreach ( $posts as $p ) {
			$row = array( 'id' => $p->ID, 'model' => $p->post_title );
			foreach ( get_post_meta( $p->ID ) as $k => $v ) {
				if ( $k[0] !== '_' ) {
					$row[ $k ] = $v[0];
				}
			}
			$row['image_id'] = get_post_thumbnail_id( $p );
			$all[]           = $row;
		}
	}
	if ( ! $brand_slug ) {
		return $all;
	}
	return array_values( array_filter( $all, fn( $m ) => ( $m['brand_slug'] ?? '' ) === $brand_slug ) );
}
