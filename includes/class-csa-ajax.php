<?php
/**
 * AJAX handlers for the confirmation form.
 *
 * All handlers are registered for both authenticated (wp_ajax_) and
 * unauthenticated (wp_ajax_nopriv_) users.  The confirmation token
 * is the sole authentication mechanism for unauthenticated requests.
 */

defined( 'ABSPATH' ) || exit;

class Csa_Ajax {

	public function __construct() {
		$actions = [
			'csa_confirm_address',
			'csa_save_address',
			'csa_flag_incorrect',
		];

		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_' . $action,        [ $this, 'handle_' . $action ] );
			add_action( 'wp_ajax_nopriv_' . $action, [ $this, 'handle_' . $action ] );
		}
	}

	// -------------------------------------------------------------------------
	// Shared helpers.
	// -------------------------------------------------------------------------

	/**
	 * Validate the nonce, extract and return the order + token.
	 * Sends a JSON error and exits on failure.
	 *
	 * @return array{order: WC_Order, token: string}
	 */
	private function validate_request(): array {
		$nonce_value = isset( $_POST['security'] ) ? sanitize_text_field( wp_unslash( $_POST['security'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce_value, 'csa_nonce' ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed. Please refresh the page and try again.', 'confirm-shipping-address' ) ] );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$token    = isset( $_POST['csa_token'] ) ? sanitize_text_field( wp_unslash( $_POST['csa_token'] ) ) : '';

		if ( ! $order_id || ! $token ) {
			wp_send_json_error( [ 'message' => __( 'Invalid request — missing order ID or token.', 'confirm-shipping-address' ) ] );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'confirm-shipping-address' ) ], 404 );
		}

		if ( ! Csa_Order_Meta::validate_token( $order, $token ) ) {
			wp_send_json_error( [ 'message' => __( 'This link has already been used or is invalid.', 'confirm-shipping-address' ) ], 403 );
		}

		return [ 'order' => $order, 'token' => $token ];
	}

	/**
	 * Build the "thank you / order received" redirect URL for an order.
	 */
	private function get_order_received_url( WC_Order $order ): string {
		return $order->get_checkout_order_received_url();
	}

	// -------------------------------------------------------------------------
	// Action: Confirm address as-is.
	// -------------------------------------------------------------------------

	public function handle_csa_confirm_address(): void {
		$data  = $this->validate_request();
		$order = $data['order'];

		Csa_Order_Meta::mark_verified( $order, Csa_Order_Meta::METHOD_CONFIRMED_AS_IS );

		$order->add_order_note(
			__( 'Customer confirmed shipping address via Confirm Shipping Address link (no changes made).', 'confirm-shipping-address' )
		);

		wp_send_json_success( [
			'message'  => __( 'Thank you! Your shipping address has been confirmed.', 'confirm-shipping-address' ),
			'redirect' => '',
		] );
	}

	// -------------------------------------------------------------------------
	// Action: Save updated address.
	// -------------------------------------------------------------------------

	public function handle_csa_save_address(): void {
		$data  = $this->validate_request();
		$order = $data['order'];

		// Collect and sanitize shipping fields from POST.
		$raw_shipping = isset( $_POST['shipping'] ) && is_array( $_POST['shipping'] )
			? wp_unslash( $_POST['shipping'] )  // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			: [];

		$allowed_fields = [
			'first_name',
			'last_name',
			'company',
			'address_1',
			'address_2',
			'city',
			'state',
			'postcode',
			'country',
		];

		$sanitized = [];
		foreach ( $allowed_fields as $field ) {
			$value = isset( $raw_shipping[ $field ] ) ? (string) $raw_shipping[ $field ] : '';
			$sanitized[ $field ] = sanitize_text_field( $value );
		}

		// Validate required fields.
		$required = [ 'first_name', 'last_name', 'address_1', 'city', 'postcode', 'country' ];
		foreach ( $required as $field ) {
			if ( empty( $sanitized[ $field ] ) ) {
				wp_send_json_error( [
					'message' => sprintf(
						/* translators: %s: field name */
						__( 'The field "%s" is required.', 'confirm-shipping-address' ),
						$field
					),
				], 422 );
			}
		}

		// Capture before-state for the order note.
		$before = [
			'first_name' => $order->get_shipping_first_name(),
			'last_name'  => $order->get_shipping_last_name(),
			'company'    => $order->get_shipping_company(),
			'address_1'  => $order->get_shipping_address_1(),
			'address_2'  => $order->get_shipping_address_2(),
			'city'       => $order->get_shipping_city(),
			'state'      => $order->get_shipping_state(),
			'postcode'   => $order->get_shipping_postcode(),
			'country'    => $order->get_shipping_country(),
		];

		// Update order shipping fields via WooCommerce CRUD.
		$order->set_shipping_first_name( $sanitized['first_name'] );
		$order->set_shipping_last_name( $sanitized['last_name'] );
		$order->set_shipping_company( $sanitized['company'] );
		$order->set_shipping_address_1( $sanitized['address_1'] );
		$order->set_shipping_address_2( $sanitized['address_2'] );
		$order->set_shipping_city( $sanitized['city'] );
		$order->set_shipping_state( $sanitized['state'] );
		$order->set_shipping_postcode( $sanitized['postcode'] );
		$order->set_shipping_country( $sanitized['country'] );
		$order->save();

		// Build before/after strings (used for both the admin email and order note).
		$before_str = $this->format_address_for_note( $before );
		$after_str  = $this->format_address_for_note( $sanitized );

		// Notify store admin of the address change.
		$notification_email = (string) get_option( 'csa_notification_email' );
		$admin_email        = $notification_email && is_email( $notification_email )
			? $notification_email
			: (string) get_option( 'admin_email' );
		$subject     = sprintf(
			/* translators: %s: order number */
			__( '[%s] Shipping address changed by customer — Order #%s', 'confirm-shipping-address' ),
			get_bloginfo( 'name' ),
			$order->get_order_number()
		);
		$message = sprintf(
			__( "The customer updated the shipping address for Order #%s.\n\nBefore:\n%s\n\nAfter:\n%s\n\nReview the order: %s", 'confirm-shipping-address' ),
			$order->get_order_number(),
			$before_str,
			$after_str,
			$order->get_edit_order_url()
		);
		wp_mail( $admin_email, $subject, $message );

		// Mark verified.
		Csa_Order_Meta::mark_verified( $order, Csa_Order_Meta::METHOD_EDITED_BY_CUSTOMER );

		$note = __( 'Customer updated shipping address via Confirm Shipping Address link.', 'confirm-shipping-address' ) . "\n\n";
		$note .= __( 'Before:', 'confirm-shipping-address' ) . "\n" . $before_str . "\n\n";
		$note .= __( 'After:', 'confirm-shipping-address' ) . "\n" . $after_str;

		$order->add_order_note( $note );

		wp_send_json_success( [
			'message'  => __( 'Your shipping address has been updated and confirmed.', 'confirm-shipping-address' ),
			'redirect' => '',
		] );
	}

	/**
	 * Format an address array into a readable string for order notes.
	 *
	 * @param array $address
	 * @return string
	 */
	private function format_address_for_note( array $address ): string {
		$parts = array_filter( [
			trim( ( $address['first_name'] ?? '' ) . ' ' . ( $address['last_name'] ?? '' ) ),
			$address['company']   ?? '',
			$address['address_1'] ?? '',
			$address['address_2'] ?? '',
			trim( ( $address['city'] ?? '' ) . ', ' . ( $address['state'] ?? '' ) . ' ' . ( $address['postcode'] ?? '' ) ),
			$address['country'] ?? '',
		] );
		return implode( "\n", $parts );
	}

	// -------------------------------------------------------------------------
	// Action: Flag address as incorrect.
	// -------------------------------------------------------------------------

	public function handle_csa_flag_incorrect(): void {
		$data  = $this->validate_request();
		$order = $data['order'];

		$contact_url = Csa_Order_Meta::get_contact_url();

		Csa_Order_Meta::mark_flagged( $order );

		$order->add_order_note(
			__( 'Customer flagged shipping address as incorrect via Confirm Shipping Address link.', 'confirm-shipping-address' )
		);

		wp_send_json_success( [
			'message'  => __( 'We\'ve received your concern. Our team will be in touch shortly.', 'confirm-shipping-address' ),
			'redirect' => $contact_url,
		] );
	}
}
