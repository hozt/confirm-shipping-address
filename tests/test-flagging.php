<?php
/**
 * Scenario tests: flagging rules, emails, wording, "Confirm All Orders" setting.
 *
 * Run from the site root:  wp eval-file wp-content/plugins/confirm-shipping-address/tests/test-flagging.php
 *
 * Creates throwaway orders, captures all mail instead of sending it, then deletes
 * the orders and restores options. Never run on a live store: it refuses unless
 * the environment type is local, development or staging.
 */

defined( 'WP_CLI' ) && WP_CLI || exit; // WP-CLI only; also blocks direct web access.

if ( ! in_array( wp_get_environment_type(), [ 'local', 'development', 'staging' ], true ) ) {
	WP_CLI::error( 'Refusing to run: environment type is "' . wp_get_environment_type() . '". Set WP_ENVIRONMENT_TYPE to local, development or staging.' );
}

if ( ! function_exists( 'CSA' ) || ! isset( CSA()->detection ) ) {
	WP_CLI::error( 'Confirm Shipping Address is not active.' );
}

$mails = [];
add_filter( 'pre_wp_mail', function ( $null, $atts ) use ( &$mails ) {
	$mails[] = $atts;
	return true; // short-circuit: nothing is sent
}, 10, 2 );

$orig_flag_all = get_option( 'csa_flag_all_orders' );
$orig_since    = get_option( 'csa_flag_all_orders_since' );
$orig_email    = get_option( 'csa_send_confirmation_email' );
update_option( 'csa_send_confirmation_email', 'yes' );

$created = [];
$pass = 0; $fail = 0;
$det = CSA()->detection;

function csa_t_check( $label, $cond, &$pass, &$fail ) {
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label\n"; }
}

function csa_t_order( array $o, array &$created ): WC_Order {
	$order = wc_create_order( [ 'created_via' => $o['via'] ?? 'checkout' ] );
	$created[] = $order->get_id();
	$order->set_billing_email( 'csa-test@example.invalid' );
	$order->set_billing_first_name( 'Test' );
	$order->set_payment_method( $o['pm'] ?? 'stripe' );
	$order->set_payment_method_title( $o['pm_title'] ?? 'Credit / Debit Card' );
	if ( $o['ship_addr'] ?? true ) {
		$order->set_shipping_address_1( '1 Test St' );
		$order->set_shipping_city( 'Baltimore' );
		$order->set_shipping_state( 'MD' );
		$order->set_shipping_postcode( '21201' );
		$order->set_shipping_country( 'US' );
	}
	if ( null !== ( $o['method'] ?? 'flat_rate' ) ) {
		$item = new WC_Order_Item_Shipping();
		$item->set_method_id( $o['method'] ?? 'flat_rate' );
		$item->set_method_title( 'Test shipping' );
		$item->set_total( 0 );
		$order->add_item( $item );
	}
	if ( isset( $o['created_ts'] ) ) {
		$order->set_date_created( $o['created_ts'] );
	}
	if ( ! empty( $o['renewal'] ) ) {
		$order->update_meta_data( '_subscription_renewal', 999999 );
	}
	$order->save();
	return wc_get_order( $order->get_id() );
}

function csa_t_state( int $id ): array {
	$o = wc_get_order( $id );
	return [ $o->get_meta( '_csa_needs_confirmation' ), $o->get_meta( '_csa_email_sent' ) ];
}

function csa_t_mails_for( array $mails, int $since_count ): int {
	$n = 0;
	foreach ( array_slice( $mails, $since_count ) as $m ) {
		if ( str_contains( (string) $m['subject'], 'confirm your shipping address' ) ) { $n++; }
	}
	return $n;
}

try {
	// ---- Setting toggle records / clears the enable time ----
	echo "Setting toggle\n";
	update_option( 'csa_flag_all_orders', 'no' );
	csa_t_check( 'turning off clears enable time', false === get_option( 'csa_flag_all_orders_since' ), $pass, $fail );
	$before = time();
	update_option( 'csa_flag_all_orders', 'yes' );
	$since = (int) get_option( 'csa_flag_all_orders_since' );
	csa_t_check( 'turning on records enable time', $since >= $before, $pass, $fail );
	sleep( 1 ); // orders below must be created after the enable time

	// ---- A: card order via checkout ----
	echo "A. Card order, Confirm All Orders on\n";
	$m0 = count( $mails );
	$o = csa_t_order( [], $created );
	do_action( 'woocommerce_checkout_order_processed', $o->get_id(), [], $o );
	csa_t_check( 'not flagged at checkout (before payment)', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	$o = wc_get_order( $o->get_id() ); $o->update_status( 'processing' );
	csa_t_check( 'flagged when it reaches Processing', 'yes' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	csa_t_check( 'exactly one confirmation email', 1 === csa_t_mails_for( $mails, $m0 ), $pass, $fail );
	$o = wc_get_order( $o->get_id() ); $o->update_status( 'completed' );
	csa_t_check( 'no second email on Completed', 1 === csa_t_mails_for( $mails, $m0 ), $pass, $fail );
	$body = end( $mails )['message'] ?? '';
	$o = wc_get_order( $o->get_id() );
	csa_t_check( 'neutral wording (no "express payment")', ! str_contains( Csa_Order_Meta::get_reason_text( $o, 'long' ), 'express payment' ), $pass, $fail );

	// ---- B: declined payment ----
	echo "B. Declined card\n";
	$m0 = count( $mails );
	$o = csa_t_order( [], $created );
	do_action( 'woocommerce_checkout_order_processed', $o->get_id(), [], $o );
	$o = wc_get_order( $o->get_id() ); $o->update_status( 'failed' );
	csa_t_check( 'not flagged', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	csa_t_check( 'no email', 0 === csa_t_mails_for( $mails, $m0 ), $pass, $fail );

	// ---- C: order created before the setting was on ----
	echo "C. Old order completed after setting turned on\n";
	$m0 = count( $mails );
	$o = csa_t_order( [ 'created_ts' => $since - 3600 ], $created );
	$o->update_status( 'processing' );
	$o = wc_get_order( $o->get_id() ); $o->update_status( 'completed' );
	csa_t_check( 'not flagged', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	csa_t_check( 'no email', 0 === csa_t_mails_for( $mails, $m0 ), $pass, $fail );

	// ---- D: local pickup ----
	echo "D. Local pickup\n";
	$o = csa_t_order( [ 'method' => 'pickup_location' ], $created );
	$o->update_status( 'processing' );
	csa_t_check( 'not flagged (block pickup)', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	$o = csa_t_order( [ 'method' => 'local_pickup' ], $created );
	$o->update_status( 'processing' );
	csa_t_check( 'not flagged (classic local_pickup)', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );

	// ---- E: virtual / no shipping ----
	echo "E. No shipping (virtual)\n";
	$o = csa_t_order( [ 'method' => null, 'ship_addr' => false ], $created );
	$o->update_status( 'processing' );
	csa_t_check( 'not flagged', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );

	// ---- F: admin-created ----
	echo "F. Admin-created order\n";
	$m0 = count( $mails );
	$o = csa_t_order( [ 'via' => 'admin' ], $created );
	$o->update_status( 'processing' );
	csa_t_check( 'not flagged', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	$o = csa_t_order( [ 'via' => 'admin', 'pm_title' => 'Google Pay (Stripe)' ], $created );
	$o->update_status( 'processing' );
	csa_t_check( 'not flagged even with wallet title', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	csa_t_check( 'no email', 0 === csa_t_mails_for( $mails, $m0 ), $pass, $fail );

	// ---- G: wallet order via checkout ----
	echo "G. Wallet order (unchanged behavior)\n";
	$m0 = count( $mails );
	$o = csa_t_order( [ 'pm_title' => 'Google Pay (Stripe)' ], $created );
	do_action( 'woocommerce_checkout_order_processed', $o->get_id(), [], $o );
	csa_t_check( 'flagged at checkout', 'yes' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	$o = wc_get_order( $o->get_id() ); $o->update_status( 'processing' );
	csa_t_check( 'exactly one email', 1 === csa_t_mails_for( $mails, $m0 ), $pass, $fail );
	csa_t_check( 'wallet wording', str_contains( Csa_Order_Meta::get_reason_text( wc_get_order( $o->get_id() ) ), 'express payment' ), $pass, $fail );

	// H: subscription renewals are tested with a real subscription in csa-renewal.php.

	// ---- I: on-hold (bank transfer) ----
	echo "I. Bank transfer (On hold)\n";
	$o = csa_t_order( [ 'pm' => 'bacs', 'pm_title' => 'Direct bank transfer' ], $created );
	$o->update_status( 'on-hold' );
	csa_t_check( 'flagged at On hold', 'yes' === csa_t_state( $o->get_id() )[0], $pass, $fail );

	// ---- J: setting off ----
	echo "J. Confirm All Orders off\n";
	update_option( 'csa_flag_all_orders', 'no' );
	$o = csa_t_order( [], $created );
	$o->update_status( 'processing' );
	csa_t_check( 'card order not flagged', '' === csa_t_state( $o->get_id() )[0], $pass, $fail );
	$o = csa_t_order( [ 'pm_title' => 'Google Pay (Stripe)' ], $created );
	do_action( 'woocommerce_checkout_order_processed', $o->get_id(), [], $o );
	csa_t_check( 'wallet order still flagged', 'yes' === csa_t_state( $o->get_id() )[0], $pass, $fail );

	// ---- K: enable time missing while setting is on (the CR-009 case) ----
	echo "K. Enable time missing (first request after update)\n";
	update_option( 'csa_flag_all_orders', 'yes' );
	delete_option( 'csa_flag_all_orders_since' );
	( new ReflectionMethod( $det, 'maybe_init_flag_all_since' ) )->invoke( $det ); // what plugin load does
	csa_t_check( 'enable time recorded at load', (int) get_option( 'csa_flag_all_orders_since' ) > 0, $pass, $fail );
	sleep( 1 );
	$o = csa_t_order( [], $created ); // created after init, like a real checkout request
	$o->update_status( 'processing' );
	csa_t_check( 'next order is flagged', 'yes' === csa_t_state( $o->get_id() )[0], $pass, $fail );

} catch ( Throwable $e ) {
	$fail++;
	echo "  ERROR " . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
	foreach ( $created as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) { $o->delete( true ); }
	}
	update_option( 'csa_flag_all_orders', $orig_flag_all );
	if ( false === $orig_since ) { delete_option( 'csa_flag_all_orders_since' ); } else { update_option( 'csa_flag_all_orders_since', $orig_since ); }
	update_option( 'csa_send_confirmation_email', $orig_email );
	echo "\nDeleted " . count( $created ) . " test orders; options restored.\n";
	echo "Result: $pass passed, $fail failed. Emails captured (not sent): " . count( $mails ) . "\n";
}

if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
