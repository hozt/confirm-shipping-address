<?php
/**
 * Order meta helper — all reads/writes for CSA meta keys go through here.
 *
 * Uses WooCommerce CRUD exclusively (HPOS-safe).
 */

defined( 'ABSPATH' ) || exit;

class Csa_Order_Meta {

	// -------------------------------------------------------------------------
	// Meta key constants.
	// -------------------------------------------------------------------------

	const NEEDS_CONFIRMATION   = '_csa_needs_confirmation';
	const ADDRESS_VERIFIED     = '_csa_address_verified';
	const VERIFIED_AT          = '_csa_verified_at';
	const VERIFICATION_METHOD  = '_csa_verification_method';
	const FLAGGED_INCORRECT    = '_csa_flagged_incorrect';
	const CONFIRMATION_TOKEN   = '_csa_confirmation_token';

	// Verification method values.
	const METHOD_CONFIRMED_AS_IS         = 'confirmed_as_is';
	const METHOD_EDITED_BY_CUSTOMER      = 'edited_by_customer';
	const METHOD_FLAGGED_INCORRECT       = 'flagged_incorrect';
	const METHOD_MANUALLY_VERIFIED       = 'manually_verified_by_staff';

	const TOKEN_CREATED_AT = '_csa_token_created_at';
	const TOKEN_TTL_DAYS   = 30;
	const EMAIL_SENT       = '_csa_email_sent';

	// -------------------------------------------------------------------------
	// Getters.
	// -------------------------------------------------------------------------

	/**
	 * Customer-facing explanation of why the address needs confirming.
	 * Wallet orders mention express payment; others get neutral wording.
	 *
	 * @param WC_Order $order
	 * @param string   $context `short` (one sentence) or `long` (adds why it matters).
	 */
	public static function get_reason_text( WC_Order $order, string $context = 'short' ): string {
		$is_wallet = function_exists( 'CSA' ) && isset( CSA()->detection ) && CSA()->detection->is_wallet_payment( $order );

		if ( $is_wallet ) {
			$text = __( 'This order was placed with express payment, which may have used a saved wallet address.', 'confirm-shipping-address' );
		} else {
			$text = __( 'We\'d like to double-check the shipping address for this order.', 'confirm-shipping-address' );
		}

		if ( 'long' === $context ) {
			$text .= ' ' . __( 'Please confirm where you want your order shipped:', 'confirm-shipping-address' );
		}

		/**
		 * Filters the customer-facing reason text.
		 *
		 * @param string   $text
		 * @param WC_Order $order
		 * @param string   $context
		 * @param bool     $is_wallet
		 */
		return (string) apply_filters( 'csa_reason_text', $text, $order, $context, $is_wallet );
	}

	/**
	 * Returns `yes` or `no` (or empty string if not set).
	 */
	public static function get_needs_confirmation( WC_Order $order ): string {
		return (string) $order->get_meta( self::NEEDS_CONFIRMATION, true );
	}

	public static function get_address_verified( WC_Order $order ): string {
		return (string) $order->get_meta( self::ADDRESS_VERIFIED, true );
	}

	public static function get_verified_at( WC_Order $order ): string {
		return (string) $order->get_meta( self::VERIFIED_AT, true );
	}

	public static function get_verification_method( WC_Order $order ): string {
		return (string) $order->get_meta( self::VERIFICATION_METHOD, true );
	}

	public static function get_flagged_incorrect( WC_Order $order ): string {
		return (string) $order->get_meta( self::FLAGGED_INCORRECT, true );
	}

	public static function get_confirmation_token( WC_Order $order ): string {
		return (string) $order->get_meta( self::CONFIRMATION_TOKEN, true );
	}

	// -------------------------------------------------------------------------
	// Setters.
	// -------------------------------------------------------------------------

	public static function set_needs_confirmation( WC_Order $order, string $value ): void {
		$order->update_meta_data( self::NEEDS_CONFIRMATION, $value === 'yes' ? 'yes' : 'no' );
		$order->save();
	}

	public static function set_address_verified( WC_Order $order, string $value ): void {
		$order->update_meta_data( self::ADDRESS_VERIFIED, $value === 'yes' ? 'yes' : 'no' );
		$order->save();
	}

	public static function set_verified_at( WC_Order $order, string $datetime ): void {
		$order->update_meta_data( self::VERIFIED_AT, sanitize_text_field( $datetime ) );
		$order->save();
	}

	public static function set_verification_method( WC_Order $order, string $method ): void {
		$allowed = [
			self::METHOD_CONFIRMED_AS_IS,
			self::METHOD_EDITED_BY_CUSTOMER,
			self::METHOD_FLAGGED_INCORRECT,
			self::METHOD_MANUALLY_VERIFIED,
		];
		if ( in_array( $method, $allowed, true ) ) {
			$order->update_meta_data( self::VERIFICATION_METHOD, $method );
			$order->save();
		}
	}

	public static function set_flagged_incorrect( WC_Order $order, string $value ): void {
		$order->update_meta_data( self::FLAGGED_INCORRECT, $value === 'yes' ? 'yes' : 'no' );
		$order->save();
	}

	public static function set_confirmation_token( WC_Order $order, string $token ): void {
		$order->update_meta_data( self::CONFIRMATION_TOKEN, sanitize_text_field( $token ) );
		$order->update_meta_data( self::TOKEN_CREATED_AT, empty( $token ) ? '' : wp_date( 'Y-m-d H:i:s' ) );
		$order->save();
	}

	// -------------------------------------------------------------------------
	// Compound helpers.
	// -------------------------------------------------------------------------

	/**
	 * Mark an order as needing confirmation and generate a token.
	 * Only writes if not already set.
	 */
	public static function init_needs_confirmation( WC_Order $order ): void {
		$already_set = self::get_needs_confirmation( $order );
		if ( '' !== $already_set ) {
			return; // Already initialised — do not overwrite.
		}

		$token = wp_generate_password( 32, false );

		$order->update_meta_data( self::NEEDS_CONFIRMATION, 'yes' );
		$order->update_meta_data( self::ADDRESS_VERIFIED, 'no' );
		$order->update_meta_data( self::FLAGGED_INCORRECT, 'no' );
		$order->update_meta_data( self::CONFIRMATION_TOKEN, $token );
		$order->update_meta_data( self::TOKEN_CREATED_AT, wp_date( 'Y-m-d H:i:s' ) );
		$order->save();
	}

	/**
	 * Mark the address as verified.
	 *
	 * @param WC_Order $order
	 * @param string   $method  One of the METHOD_* constants.
	 */
	public static function mark_verified( WC_Order $order, string $method ): void {
		$now = wp_date( 'Y-m-d H:i:s' );

		$order->update_meta_data( self::ADDRESS_VERIFIED, 'yes' );
		$order->update_meta_data( self::VERIFIED_AT, $now );
		$order->update_meta_data( self::VERIFICATION_METHOD, $method );
		// A confirmed address resolves any earlier flag.
		$order->update_meta_data( self::FLAGGED_INCORRECT, 'no' );
		// Invalidate token.
		$order->update_meta_data( self::CONFIRMATION_TOKEN, '' );
		$order->update_meta_data( self::TOKEN_CREATED_AT, '' );
		$order->save();
	}

	/**
	 * Mark the address as flagged incorrect (does NOT set verified = yes).
	 * The token is kept so the customer can still confirm or edit the address later.
	 */
	public static function mark_flagged( WC_Order $order ): void {
		$order->update_meta_data( self::FLAGGED_INCORRECT, 'yes' );
		$order->update_meta_data( self::VERIFICATION_METHOD, self::METHOD_FLAGGED_INCORRECT );
		$order->save();
	}

	/**
	 * Validate a confirmation token against an order.
	 *
	 * @param WC_Order $order
	 * @param string   $token  Token from query string.
	 * @return bool
	 */
	public static function validate_token( WC_Order $order, string $token ): bool {
		if ( '' === $token ) {
			return false;
		}
		$stored = self::get_confirmation_token( $order );
		if ( '' === $stored ) {
			return false; // Already used / invalidated.
		}
		if ( ! hash_equals( $stored, $token ) ) {
			return false;
		}
		// Check token age.
		$created_at = (string) $order->get_meta( self::TOKEN_CREATED_AT, true );
		if ( ! empty( $created_at ) ) {
			$age_days = ( time() - strtotime( $created_at ) ) / DAY_IN_SECONDS;
			if ( $age_days > self::TOKEN_TTL_DAYS ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Build the confirmation URL for an order.
	 *
	 * @param WC_Order $order
	 * @return string
	 */
	public static function get_confirmation_url( WC_Order $order ): string {
		$page_id = (int) get_option( 'csa_confirmation_page_id', 0 );
		$permalink = $page_id ? get_permalink( $page_id ) : false;
		$base      = $permalink ?: home_url( '/confirm-shipping-address/' );

		return add_query_arg(
			[
				'order_id'  => $order->get_id(),
				'csa_token' => rawurlencode( self::get_confirmation_token( $order ) ),
			],
			$base
		);
	}

	public static function get_contact_url(): string {
		$url = (string) get_option( 'csa_contact_us_url', '' );
		if ( ! empty( $url ) ) {
			return esc_url_raw( $url );
		}
		return home_url( '/help/contact/' );
	}

	/**
	 * Returns true when the order needs human attention (flagged or unverified wallet order).
	 */
	public static function needs_attention( WC_Order $order ): bool {
		if ( 'yes' !== self::get_needs_confirmation( $order ) ) {
			return false;
		}
		if ( 'yes' === self::get_flagged_incorrect( $order ) ) {
			return true;
		}
		if ( 'yes' !== self::get_address_verified( $order ) ) {
			return true;
		}
		return false;
	}
}
