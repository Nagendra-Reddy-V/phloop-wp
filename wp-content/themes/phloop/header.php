<?php defined( 'ABSPATH' ) || exit; ?><!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<?php phloop_gtm_head(); ?>
	<?php wp_head(); ?>
</head>
<?php
// Shopify's body carried no classes; WooCommerce's own pages need theirs.
$phloop_woo = function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() );
?>
<body<?php echo $phloop_woo ? ' class="' . esc_attr( implode( ' ', get_body_class() ) ) . '"' : ''; ?>>
	<?php phloop_gtm_body(); ?>
	<?php wp_body_open(); ?>
	<a class="skip-link" href="#main-content">Skip to content</a>
	<?php echo phloop_part( 'announcement.html' ); // phpcs:ignore -- snapshot markup ?>
	<?php echo phloop_part( 'header.html' ); // phpcs:ignore ?>
	<main id="main-content" role="main" tabindex="-1">
