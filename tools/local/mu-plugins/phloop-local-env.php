<?php
/**
 * Plugin Name: PHLOOP local environment
 * Description: Local-only helpers. Linked in by tools/local/setup.sh; never deployed.
 */
defined( 'ABSPATH' ) || exit;

// Behind an HTTPS-inspecting proxy, WordPress's bundled CA list does not know the
// proxy's certificate. Use the system bundle when one is provided.
add_filter( 'http_request_args', function ( $args ) {
	foreach ( array( getenv( 'SSL_CERT_FILE' ), '/root/.ccr/ca-bundle.crt' ) as $bundle ) {
		if ( $bundle && is_readable( $bundle ) ) {
			$args['sslcertificates'] = $bundle;
			break;
		}
	}
	return $args;
} );

// No outgoing mail from a local copy.
add_filter( 'pre_wp_mail', '__return_false' );
