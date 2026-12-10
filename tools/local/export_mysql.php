<?php
/**
 * Writes the local (SQLite) site as a MySQL dump, for a copy of the site that
 * runs on MySQL: LocalWP, staging, the live host.
 *
 *   wp eval-file tools/local/export_mysql.php <out.sql> <new-url> [admin-password]
 *
 * - Table definitions come from SHOW CREATE TABLE (the SQLite driver answers it
 *   in MySQL syntax); rows are written as INSERTs, 200 to a statement.
 * - Every http://localhost:8080 becomes <new-url>, also inside serialized PHP
 *   values (lengths recomputed) and JSON-escaped strings.
 * - Left out: sessions, logs, rate limits, stock holds, transients.
 * - With [admin-password], the admin user's password hash in the dump is
 *   replaced (the local database is not touched).
 */

defined( 'ABSPATH' ) || exit;
global $wpdb;

list( $out, $new_url ) = array( $args[0] ?? '', rtrim( $args[1] ?? '', '/' ) );
$admin_pass            = $args[2] ?? '';
if ( '' === $out || ! preg_match( '#^https?://#', $new_url ) ) {
	WP_CLI::error( 'usage: export_mysql.php <out.sql> <new-url> [admin-password]' );
}
$old_url = untrailingslashit( get_option( 'siteurl' ) );

$no_data = array( 'woocommerce_sessions', 'woocommerce_log', 'fsmpt_email_logs', 'wc_rate_limits', 'wc_reserved_stock', 'actionscheduler_logs', 'rzp_webhook_requests' );

$swap = function ( $v ) use ( &$swap, $old_url, $new_url ) {
	if ( is_string( $v ) ) {
		if ( is_serialized( $v ) && false !== ( $u = @unserialize( $v, array( 'allowed_classes' => false ) ) ) ) {
			return serialize( $swap( $u ) );
		}
		return str_replace( array( $old_url, str_replace( '/', '\/', $old_url ) ), array( $new_url, str_replace( '/', '\/', $new_url ) ), $v );
	}
	if ( is_array( $v ) ) {
		foreach ( $v as $k => $x ) {
			$v[ $k ] = $swap( $x );
		}
	}
	return $v;
};

$q = function ( $v ) {
	if ( null === $v ) {
		return 'NULL';
	}
	return "'" . strtr( (string) $v, array( '\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z' ) ) . "'";
};

$fh = fopen( $out, 'w' );
fwrite( $fh, "-- PHLOOP site database (MySQL), exported " . gmdate( 'c' ) . "\n-- URL: $new_url\n\n" );
fwrite( $fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\n\n" );

$rows_total = 0;
foreach ( $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
	$create = $wpdb->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N )[1] ?? '';
	if ( '' === $create ) {
		WP_CLI::error( "no CREATE TABLE for $table" );
	}
	$create = rtrim( $create, "; \n" );
	if ( ! preg_match( '/\)\s*ENGINE=/i', $create ) ) {
		$create = preg_replace( '/\)\s*$/', ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci', $create );
	}
	fwrite( $fh, "DROP TABLE IF EXISTS `$table`;\n$create;\n" );

	$short = substr( $table, strlen( $wpdb->prefix ) );
	if ( in_array( $short, $no_data, true ) ) {
		fwrite( $fh, "\n" );
		continue;
	}
	$where = '';
	if ( 'options' === $short ) {
		$where = " WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%'";
	}
	$cols   = null;
	$batch  = array();
	$offset = 0;
	do {
		$rows = $wpdb->get_results( "SELECT * FROM `$table`$where LIMIT 500 OFFSET $offset", ARRAY_A );
		foreach ( $rows as $row ) {
			if ( 'users' === $short && 'admin' === $row['user_login'] && '' !== $admin_pass ) {
				$row['user_pass'] = wp_hash_password( $admin_pass );
			}
			$cols    = $cols ?? '(`' . implode( '`,`', array_keys( $row ) ) . '`)';
			$batch[] = '(' . implode( ',', array_map( $q, array_map( $swap, array_values( $row ) ) ) ) . ')';
			if ( count( $batch ) >= 200 ) {
				fwrite( $fh, "INSERT INTO `$table` $cols VALUES\n" . implode( ",\n", $batch ) . ";\n" );
				$batch = array();
			}
			++$rows_total;
		}
		$offset += 500;
	} while ( count( $rows ) === 500 );
	if ( $batch ) {
		fwrite( $fh, "INSERT INTO `$table` $cols VALUES\n" . implode( ",\n", $batch ) . ";\n" );
	}
	fwrite( $fh, "\n" );
}
fwrite( $fh, "SET FOREIGN_KEY_CHECKS=1;\n" );
fclose( $fh );
WP_CLI::success( sprintf( '%d rows, %s -> %s, %s', $rows_total, $old_url, $new_url, size_format( filesize( $out ) ) ) );
