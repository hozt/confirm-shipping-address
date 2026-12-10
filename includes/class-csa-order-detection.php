<?php
/**
 * Detect wallet / express-checkout payment methods and flag orders.
 */

defined( 'ABSPATH' ) || exit;

class Csa_Order_Detection {

	/**
	 * Default list of case-insensitive markers to detect wallet payments.
	 */
	private const DEFAULT_MARKERS = [
		'google pay',
		'apple pay',
		'gpay',
		'express checkout',
		'payment request',
		'paypal',
	];

	/** Option holding the Unix time "Confirm All Orders" was enabled. */
	public const FLAG_ALL_SINCE_OPTION = 'csa_flag_all_orders_since';

	/** Statuses at which an order counts as placed for "Confirm All Orders". */
	private const FLAG_ALL_STATUSES = [ 'processing', 'on-hold' ];

	/**
	 * Stripe-specific meta keys to check as a secondary signal.
	 */
	private const STRIPE_META_KEYS = [
		'_stripe_source_type',
		'_payment_request_type',
	];

	public function __construct() {
		// Primary hook: order created at checkout.
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'maybe_flag_order' ], 10, 3 );
		// Block checkout (Store API) doesn't fire the classic hook.
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'maybe_flag_store_api_order' ] );

		// Safety-net: catch orders that slip through (e.g. created programmatically).
		add_action( 'woocommerce_order_status_changed', [ $this, 'maybe_flag_on_status_change' ], 10, 4 );

		// Address-protection: prevent wallet payment addresses from overwriting the
		// customer's stored shipping profile on subsequent regular-card checkouts.
		add_action( 'woocommerce_checkout_process',  [ $this, 'snapshot_customer_shipping_address' ], 1 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $this, 'snapshot_customer_shipping_address' ], 1 );
		add_action( 'woocommerce_payment_complete',  [ $this, 'maybe_restore_address_on_payment_complete' ], 20 );

		// Track when "Confirm All Orders" was switched on, so orders placed
		// before then are never flagged retroactively.
		add_action( 'add_option_csa_flag_all_orders', [ $this, 'on_flag_all_orders_added' ], 10, 2 );
		add_action( 'update_option_csa_flag_all_orders', [ $this, 'on_flag_all_orders_updated' ], 10, 2 );

		// Setting turned on before the enable time was tracked: record it on
		// the first request, before any order on that request is created.
		$this->maybe_init_flag_all_since();
	}

	// -------------------------------------------------------------------------
	// "Confirm All Orders" enable timestamp.
	// -------------------------------------------------------------------------

	/**
	 * @param string $option
	 * @param mixed  $value
	 */
	public function on_flag_all_orders_added( $option, $value ): void {
		$this->on_flag_all_orders_updated( 'no', $value );
	}

	/**
	 * Record the time the setting turns on; clear it when it turns off.
	 *
	 * @param mixed $old_value
	 * @param mixed $value
	 */
	public function on_flag_all_orders_updated( $old_value, $value ): void {
		if ( 'yes' === $value && 'yes' !== $old_value ) {
			update_option( self::FLAG_ALL_SINCE_OPTION, time() );
		} elseif ( 'yes' !== $value ) {
			delete_option( self::FLAG_ALL_SINCE_OPTION );
		}
	}

	/**
	 * If "Confirm All Orders" is on but no enable time is stored, store now.
	 * Runs at plugin load so the time is always earlier than any order created
	 * later in the same request. (Recording it lazily, at the moment an order
	 * was checked, put the time after that order's creation and skipped it.)
	 */
	private function maybe_init_flag_all_since(): void {
		if ( 'yes' === get_option( 'csa_flag_all_orders', 'no' ) && false === get_option( self::FLAG_ALL_SINCE_OPTION ) ) {
			add_option( self::FLAG_ALL_SINCE_OPTION, time() );
		}
	}

	/**
	 * Unix time "Confirm All Orders" was enabled.
	 */
	private function get_flag_all_since(): int {
		$this->maybe_init_flag_all_since();
		return (int) get_option( self::FLAG_ALL_SINCE_OPTION, 0 );
	}

	// -------------------------------------------------------------------------
	// Hooks.
	// -------------------------------------------------------------------------

	/**
	 * Called immediately after checkout creates the order.
	 *
	 * @param int       $order_id
	 * @param array     $posted_data
	 * @param WC_Order  $order
	 */
	public function maybe_flag_order( int $order_id, array $posted_data, WC_Order $order ): void {
		if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
			return;
		}
		$this->process_order( $order );
	}

	/**
	 * Block checkout (Store API) entry point; the hook passes only the order.
	 *
	 * @param WC_Order $order
	 */
	public function maybe_flag_store_api_order( WC_Order $order ): void {
		$this->maybe_flag_order( $order->get_id(), [], $order );
	}

	/**
	 * Safety-net: when order first moves to processing or completed.
	 *
	 * @param int      $order_id
	 * @param string   $from
	 * @param string   $to
	 * @param WC_Order $order
	 */
	public function maybe_flag_on_status_change( int $order_id, string $from, string $to, WC_Order $order ): void {
		if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
			return;
		}
		// Only act on first transition into processing/on-hold/completed.
		if ( ! in_array( $to, [ 'processing', 'on-hold', 'completed' ], true ) ) {
			return;
		}
		// Skip if already flagged.
		$already = Csa_Order_Meta::get_needs_confirmation( $order );
		if ( '' !== $already ) {
			return;
		}
		$this->process_order( $order );

		// If the order was just flagged (async payment confirmation via webhook),
		// restore the customer's pre-checkout shipping address from the snapshot.
		if ( 'yes' === Csa_Order_Meta::get_needs_confirmation( $order ) && $this->is_wallet_payment( $order ) ) {
			$this->maybe_restore_customer_address( $order );
		}
	}

	// -------------------------------------------------------------------------
	// Detection logic.
	// -------------------------------------------------------------------------

	/**
	 * Analyse one order and set meta if a wallet payment is detected.
	 */
	public function process_order( WC_Order $order ): void {
		// Already processed — bail.
		if ( '' !== Csa_Order_Meta::get_needs_confirmation( $order ) ) {
			return;
		}

		if ( $this->should_flag_order( $order ) ) {
			Csa_Order_Meta::init_needs_confirmation( $order );

			// Optionally send confirmation email immediately.
			// Guard against double-send: both woocommerce_checkout_order_processed
			// and woocommerce_order_status_changed can call process_order() for the
			// same order on synchronous gateways. Set a flag before dispatching so
			// a concurrent call finds it already sent.
			if ( 'yes' === get_option( 'csa_send_confirmation_email', 'yes' ) ) {
				if ( 'yes' !== (string) $order->get_meta( Csa_Order_Meta::EMAIL_SENT, true ) ) {
					$order->update_meta_data( Csa_Order_Meta::EMAIL_SENT, 'yes' );
					$order->save();
					$this->send_confirmation_email( $order );
				}
			}
		}
	}

	/**
	 * Whether an order should be flagged for address confirmation: wallet /
	 * express-checkout payments always; with "Confirm All Orders" on, also any
	 * other order that will ship, once it has been placed. Never flagged:
	 * subscription renewals (they reuse the address already confirmed on the
	 * subscription) and orders created in wp-admin (staff entered the address).
	 */
	public function should_flag_order( WC_Order $order ): bool {
		if ( $this->is_subscription_renewal( $order ) || $order->is_created_via( 'admin' ) ) {
			$flag = false;
		} else {
			$flag = $this->is_wallet_payment( $order ) || $this->qualifies_for_flag_all( $order );
		}

		/**
		 * Filters whether an order should be flagged for address confirmation.
		 *
		 * @param bool     $flag
		 * @param WC_Order $order
		 */
		return (bool) apply_filters( 'csa_should_flag_order', $flag, $order );
	}

	/**
	 * True for WooCommerce Subscriptions renewal orders (automatic or manual).
	 */
	private function is_subscription_renewal( WC_Order $order ): bool {
		return function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order );
	}

	/**
	 * "Confirm All Orders" check for non-wallet orders. The order must:
	 * - be placed (processing / on-hold), so declined or abandoned payments
	 *   at checkout are skipped and orders aren't flagged once completed;
	 * - be created after the setting was enabled;
	 * - actually ship (excludes local pickup and virtual-only orders).
	 */
	private function qualifies_for_flag_all( WC_Order $order ): bool {
		if ( 'yes' !== get_option( 'csa_flag_all_orders', 'no' ) ) {
			return false;
		}
		if ( ! $order->has_status( self::FLAG_ALL_STATUSES ) ) {
			return false;
		}
		$created = $order->get_date_created();
		if ( ! $created || $created->getTimestamp() < $this->get_flag_all_since() ) {
			return false;
		}
		return $order->needs_shipping_address() && $order->has_shipping_address();
	}

	/**
	 * Returns true when the order payment looks like a wallet / express-checkout.
	 */
	public function is_wallet_payment( WC_Order $order ): bool {
		$markers = $this->get_markers();

		$method       = strtolower( (string) $order->get_payment_method() );
		$method_title = strtolower( (string) $order->get_payment_method_title() );

		foreach ( $markers as $marker ) {
			$marker = strtolower( $marker );
			if ( '' !== $marker && ( str_contains( $method, $marker ) || str_contains( $method_title, $marker ) ) ) {
				return true;
			}
		}

		// Stripe-specific meta — check defensively.
		foreach ( self::STRIPE_META_KEYS as $meta_key ) {
			$value = $order->get_meta( $meta_key, true );
			if ( ! empty( $value ) ) {
				$value_lower = strtolower( (string) $value );
				foreach ( [ 'apple_pay', 'google_pay', 'payment_request', 'apple pay', 'google pay' ] as $stripe_marker ) {
					if ( str_contains( $value_lower, $stripe_marker ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Get the filterable list of wallet payment markers.
	 *
	 * @return string[]
	 */
	public function get_markers(): array {
		$saved = get_option( 'csa_wallet_markers', '' );

		if ( ! empty( $saved ) ) {
			$markers = array_map( 'trim', explode( "\n", $saved ) );
			$markers = array_filter( $markers );
		} else {
			$markers = self::DEFAULT_MARKERS;
		}

		/**
		 * Filters the list of payment-method string markers used to detect wallet payments.
		 *
		 * Each marker is matched (case-insensitive, substring) against the order's
		 * payment_method and payment_method_title values.
		 *
		 * @param string[] $markers
		 */
		return (array) apply_filters( 'csa_wallet_payment_method_markers', $markers );
	}

	// -------------------------------------------------------------------------
	// Address protection — prevent wallet address from overwriting stored profile.
	// -------------------------------------------------------------------------

	/**
	 * Snapshot the customer's stored shipping address at the start of checkout,
	 * before WooCommerce overwrites it with the wallet-supplied address.
	 * Stored in a short-lived transient keyed by user ID.
	 */
	public function snapshot_customer_shipping_address(): void {
		if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return; // Guest checkout — no profile to protect.
		}
		$stored_address_1 = (string) get_user_meta( $user_id, 'shipping_address_1', true );
		if ( empty( $stored_address_1 ) ) {
			return; // Customer has no stored address yet — nothing to protect.
		}

		$fields   = [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ];
		$snapshot = [];
		foreach ( $fields as $field ) {
			$snapshot[ $field ] = (string) get_user_meta( $user_id, 'shipping_' . $field, true );
		}

		set_transient( 'csa_snap_' . $user_id, $snapshot, HOUR_IN_SECONDS );
	}

	/**
	 * After synchronous payment completes, restore the customer's stored address
	 * if the order turns out to be a wallet payment.
	 *
	 * @param int $order_id
	 */
	public function maybe_restore_address_on_payment_complete( int $order_id ): void {
		if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->is_wallet_payment( $order ) ) {
			return;
		}
		// Renewals never go through checkout, so any snapshot belongs to some
		// other checkout; restoring it could undo an address change just made.
		if ( $this->is_subscription_renewal( $order ) ) {
			return;
		}
		$this->maybe_restore_customer_address( $order );
	}

	/**
	 * If a pre-checkout address snapshot exists for this order's customer, restore it.
	 * Deletes the transient after use so it can't be replayed.
	 *
	 * @param WC_Order $order
	 */
	private function maybe_restore_customer_address( WC_Order $order ): void {
		$user_id = $order->get_customer_id();
		if ( ! $user_id ) {
			return;
		}

		$snapshot = get_transient( 'csa_snap_' . $user_id );
		if ( ! is_array( $snapshot ) || empty( $snapshot ) ) {
			return;
		}

		delete_transient( 'csa_snap_' . $user_id );

		$allowed = [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ];
		foreach ( $allowed as $field ) {
			if ( array_key_exists( $field, $snapshot ) ) {
				update_user_meta( $user_id, 'shipping_' . $field, $snapshot[ $field ] );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Email trigger.
	// -------------------------------------------------------------------------

	/**
	 * Trigger the confirmation email for an order.
	 * We use WooCommerce's email system via a custom hook rather than WC_Email
	 * directly because the email content is injected via woocommerce_email_order_details.
	 */
	private function send_confirmation_email( WC_Order $order ): void {
		/**
		 * Fires when a confirmation email should be sent for an order.
		 *
		 * @param WC_Order $order
		 */
		do_action( 'csa_send_confirmation_email', $order );
	}
}
