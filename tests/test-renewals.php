<?php
/**
 * Scenario tests: WooCommerce Subscriptions renewals (flagging, email, address restore).
 *
 * Run from the site root:  wp eval-file wp-content/plugins/confirm-shipping-address/tests/test-renewals.php
 *
 * Creates throwaway orders, captures all mail instead of sending it, then deletes
 * the orders and restores options. Never run on a live store: it refuses unless
 * the environment type is local, development or staging.
 */

defined( 'WP_CLI' ) && WP_CLI || exit; // WP-CLI only; also blocks direct web access.

if ( ! in_array( wp_get_environment_type(), [ 'local', 'development', 'staging' ], true ) ) {
	WP_CLI::error( 'Refusing to run: environment type is "' . wp_get_environment_type() . '". Set WP_ENVIRONMENT_TYPE to local, development or staging.' );
}

if ( ! function_exists( 'wcs_create_subscription' ) ) {
	WP_CLI::error( 'WooCommerce Subscriptions is not active.' );
}

if ( ! function_exists( 'CSA' ) || ! isset( CSA()->detection ) ) {
	WP_CLI::error( 'Confirm Shipping Address is not active.' );
}

$mails = [];
add_filter( 'pre_wp_mail', function ( $n, $a ) use ( &$mails ) { $mails[] = $a; return true; }, 10, 2 );
$cleanup = [];
$pass = 0; $fail = 0;
$check = function ( $l, $c ) use ( &$pass, &$fail ) { if ( $c ) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l\n"; } };
$confirm_mails = function ( $from ) use ( &$mails ) { $n = 0; foreach ( array_slice( $mails, $from ) as $m ) { if ( str_contains( (string) $m['subject'], 'confirm your shipping address' ) ) { $n++; } } return $n; };
$user = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0];
$had_addr  = metadata_exists( 'user', $user, 'shipping_address_1' );
$orig_addr = $had_addr ? get_user_meta( $user, 'shipping_address_1', true ) : false;
$orig_snap = get_transient( 'csa_snap_' . $user );
try {
	foreach ( [ 'Credit / Debit Card', 'Apple Pay (Stripe)' ] as $title ) {
		echo "Renewal paid with: $title\n";
		$parent = wc_create_order( [ 'customer_id' => $user, 'created_via' => 'checkout' ] );
		$cleanup[] = $parent;
		$parent->set_payment_method( 'stripe' );
		$parent->set_payment_method_title( $title );
		$parent->set_billing_email( 'csa-test@example.invalid' );
		$parent->set_shipping_address_1( '1 Test St' ); $parent->set_shipping_city( 'Baltimore' ); $parent->set_shipping_country( 'US' );
		$parent->save();
		$sub = wcs_create_subscription( [ 'order_id' => $parent->get_id(), 'customer_id' => $user, 'billing_period' => 'month', 'billing_interval' => 1 ] );
		if ( is_wp_error( $sub ) ) { throw new Exception( $sub->get_error_message() ); }
		$cleanup[] = $sub;
		$sub->set_payment_method( 'stripe' ); $sub->set_payment_method_title( $title );
		$sub->set_shipping_address_1( '1 Test St' ); $sub->set_shipping_city( 'Baltimore' ); $sub->set_shipping_country( 'US' );
		$ship = new WC_Order_Item_Shipping(); $ship->set_method_id( 'flat_rate' ); $ship->set_method_title( 'Test' ); $ship->set_total( 0 );
		$sub->add_item( $ship );
		$sub->save();

		$m0 = count( $mails );
		$renewal = wcs_create_renewal_order( $sub );
		if ( is_wp_error( $renewal ) ) { throw new Exception( $renewal->get_error_message() ); }
		$cleanup[] = $renewal;
		$check( 'WooCommerce Subscriptions sees it as a renewal', wcs_order_contains_renewal( $renewal ) );
		$check( 'renewal has a shipping address and method', $renewal->has_shipping_address() && $renewal->needs_shipping_address() );
		$renewal->update_status( 'processing' );
		$renewal = wc_get_order( $renewal->get_id() );
		$check( 'renewal not flagged', '' === (string) $renewal->get_meta( '_csa_needs_confirmation' ) );
		$check( 'no confirmation email', 0 === $confirm_mails( $m0 ) );

		// CR-010: renewal payment must not restore an older address snapshot.
		update_user_meta( $user, 'shipping_address_1', 'NEW ADDR (changed at checkout)' );
		set_transient( 'csa_snap_' . $user, [ 'address_1' => 'OLD ADDR (snapshot)' ], HOUR_IN_SECONDS );
		CSA()->detection->maybe_restore_address_on_payment_complete( $renewal->get_id() );
		$check( 'saved address not rolled back by renewal payment', 'NEW ADDR (changed at checkout)' === get_user_meta( $user, 'shipping_address_1', true ) );
		delete_transient( 'csa_snap_' . $user );
	}

	// Control: a wallet checkout order still restores the snapshot (unchanged behavior).
	echo "Wallet checkout order (restore still works)\n";
	$o = wc_create_order( [ 'customer_id' => $user, 'created_via' => 'checkout' ] );
	$cleanup[] = $o;
	$o->set_payment_method( 'stripe' ); $o->set_payment_method_title( 'Google Pay (Stripe)' ); $o->save();
	update_user_meta( $user, 'shipping_address_1', 'WALLET ADDR (overwritten)' );
	set_transient( 'csa_snap_' . $user, [ 'address_1' => 'OLD ADDR (snapshot)' ], HOUR_IN_SECONDS );
	CSA()->detection->maybe_restore_address_on_payment_complete( $o->get_id() );
	$check( 'saved address restored from snapshot', 'OLD ADDR (snapshot)' === get_user_meta( $user, 'shipping_address_1', true ) );
} catch ( Throwable $e ) {
	$fail++; echo "  ERROR " . $e->getMessage() . "\n";
} finally {
	if ( false === $orig_addr ) { delete_user_meta( $user, 'shipping_address_1' ); } else { update_user_meta( $user, 'shipping_address_1', $orig_addr ); }
	delete_transient( 'csa_snap_' . $user );
	if ( false !== $orig_snap ) { set_transient( 'csa_snap_' . $user, $orig_snap, HOUR_IN_SECONDS ); }
	echo "Admin user's saved shipping address restored.\n";
	foreach ( array_reverse( $cleanup ) as $o ) { $o = wc_get_order( $o->get_id() ); if ( $o ) { $o->delete( true ); } }
	echo "\nDeleted " . count( $cleanup ) . " test orders/subscriptions.\nResult: $pass passed, $fail failed.\n";
}

if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
