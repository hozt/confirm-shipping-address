<?php
/**
 * Uninstall script for Confirm Shipping Address.
 *
 * Only removes data when the `csa_delete_data_on_uninstall` option is `yes`.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$delete_data = get_option( 'csa_delete_data_on_uninstall', 'no' );

if ( 'yes' !== $delete_data ) {
	return;
}

// ------------------------------------------------------------------
// Remove plugin options.
// ------------------------------------------------------------------
$options = [
	'csa_enabled',
	'csa_send_confirmation_email',
	'csa_flag_all_orders',
	'csa_flag_all_orders_since',
	'csa_notification_email',
	'csa_auto_verify_days',
	'csa_delete_data_on_uninstall',
	'csa_contact_us_url',
	'csa_wallet_markers',
	'csa_confirmation_page_id',
];

foreach ( $options as $option ) {
	delete_option( $option );
}

// ------------------------------------------------------------------
// Remove order meta from all orders.
// This is done via direct DB query because iterating every order
// object would be too slow on large stores. We only remove our own
// meta keys — never gateway or Stripe meta.
// ------------------------------------------------------------------
global $wpdb;

$meta_keys = [
	'_csa_needs_confirmation',
	'_csa_address_verified',
	'_csa_verified_at',
	'_csa_verification_method',
	'_csa_flagged_incorrect',
	'_csa_confirmation_token',
	'_csa_token_created_at',
	'_csa_email_sent',
];

// Support both classic post-meta storage and HPOS (wc_orders_meta table).
$tables = [];

// Classic storage.
$tables[] = $wpdb->postmeta;

// HPOS storage (WooCommerce 7.1+).
if ( class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore' ) ) {
	$hpos_table = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos_table ) );
	if ( $table_exists ) {
		$tables[] = $hpos_table;
	}
}

foreach ( $meta_keys as $key ) {
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $table, [ 'meta_key' => $key ], [ '%s' ] );
	}
}

// ------------------------------------------------------------------
// Delete the confirmation page if it still exists.
// ------------------------------------------------------------------
$page_id = get_option( 'csa_confirmation_page_id', 0 );
if ( $page_id ) {
	wp_delete_post( (int) $page_id, true );
}
