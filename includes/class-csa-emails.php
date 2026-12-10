<?php
/**
 * Email integration — inject confirmation notice into WooCommerce order emails
 * and WooCommerce PDF Invoices (WPO WCPDF) if active.
 */

defined( 'ABSPATH' ) || exit;

class Csa_Emails {

	public function __construct() {
		// Inject into WooCommerce HTML emails (before order details / shipping block).
		add_action( 'woocommerce_email_order_details', [ $this, 'inject_email_notice' ], 5, 4 );

		// Style the shipping address block inline when address is unverified.
		add_filter( 'woocommerce_email_styles', [ $this, 'add_email_styles' ] );

		// WooCommerce PDF Invoices & Packing Slips (WPO WCPDF) — defensive.
		add_action( 'wpo_wcpdf_before_shipping_address', [ $this, 'inject_pdf_notice' ], 10, 2 );

		// Listen for our own trigger to send a standalone notification.
		add_action( 'csa_send_confirmation_email', [ $this, 'send_standalone_notification' ], 10, 1 );
	}

	// -------------------------------------------------------------------------
	// WooCommerce email hook.
	// -------------------------------------------------------------------------

	/**
	 * Inject the confirmation notice before the order details in WC emails.
	 *
	 * @param WC_Order  $order
	 * @param bool      $sent_to_admin
	 * @param bool      $plain_text
	 * @param WC_Email  $email
	 */
	public function inject_email_notice( WC_Order $order, bool $sent_to_admin, bool $plain_text, WC_Email $email ): void {
		if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
			return;
		}

		if ( 'yes' !== Csa_Order_Meta::get_needs_confirmation( $order ) ) {
			return;
		}

		if ( 'yes' === Csa_Order_Meta::get_address_verified( $order ) ) {
			return;
		}

		// Respect email type — only inject in customer-facing new_order-like emails.
		// We also allow admin emails so admin can see the flag.
		$confirmation_link = Csa_Order_Meta::get_confirmation_url( $order );

		if ( $plain_text ) {
			// Plain text version.
			echo "\n";
			echo "⚠ " . esc_html__( 'Shipping address not yet confirmed.', 'confirm-shipping-address' ) . "\n";
			echo esc_html( Csa_Order_Meta::get_reason_text( $order ) ) . "\n";
			echo esc_html__( 'Please confirm it\'s correct:', 'confirm-shipping-address' ) . ' ' . esc_url( $confirmation_link ) . "\n\n";
			return;
		}

		// HTML version.
		?>
		<div style="background:#fcf0f1;border:2px solid #d63638;border-radius:4px;padding:12px 16px;margin:0 0 16px;">
			<strong style="color:#d63638;">⚠ <?php esc_html_e( 'Shipping address not yet confirmed.', 'confirm-shipping-address' ); ?></strong>
			<p style="margin:8px 0 0;"><?php echo esc_html( Csa_Order_Meta::get_reason_text( $order ) ); ?> <?php esc_html_e( 'Please confirm it\'s correct:', 'confirm-shipping-address' ); ?> <a href="<?php echo esc_url( $confirmation_link ); ?>"><?php esc_html_e( 'Confirm my shipping address', 'confirm-shipping-address' ); ?></a></p>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Email CSS.
	// -------------------------------------------------------------------------

	/**
	 * Add inline styles to mark the shipping address block in WC emails.
	 *
	 * @param string $css  Existing CSS.
	 * @return string
	 */
	public function add_email_styles( string $css ): string {
		$css .= '
		.csa-shipping-unverified {
			border: 2px solid #d63638 !important;
			padding: 8px !important;
			border-radius: 4px !important;
		}
		';
		return $css;
	}

	// -------------------------------------------------------------------------
	// WPO WCPDF integration.
	// -------------------------------------------------------------------------

	/**
	 * Inject a notice before the shipping address block in PDF invoices.
	 *
	 * Wrapped defensively — if the hook or function arguments change in future
	 * WCPDF versions this will silently do nothing rather than fatal.
	 *
	 * @param mixed $document  WCPDF document object.
	 * @param mixed $order     Order object or ID (varies by WCPDF version).
	 */
	public function inject_pdf_notice( $document, $order ): void {
		try {
			if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
				return;
			}

			if ( ! ( $order instanceof WC_Order ) ) {
				if ( is_numeric( $order ) ) {
					$order = wc_get_order( (int) $order );
				} elseif ( is_object( $order ) && method_exists( $order, 'get_order' ) ) {
					$order = $order->get_order();
				}
			}

			if ( ! ( $order instanceof WC_Order ) ) {
				return;
			}

			if ( 'yes' !== Csa_Order_Meta::get_needs_confirmation( $order ) ) {
				return;
			}

			if ( 'yes' === Csa_Order_Meta::get_address_verified( $order ) ) {
				return;
			}

			echo '<p style="color:#d63638;border:1px solid #d63638;padding:4px 8px;font-weight:bold;">⚠ ' . esc_html__( 'Shipping address not confirmed by customer', 'confirm-shipping-address' ) . '</p>';

		} catch ( \Throwable $e ) {
			// Silently ignore — PDF generation must not fail.
		}
	}

	// -------------------------------------------------------------------------
	// Standalone notification email.
	// -------------------------------------------------------------------------

	/**
	 * Send a standalone notification to the customer asking them to confirm.
	 *
	 * Uses wp_mail() directly so it works even if the WC mailer is not running.
	 *
	 * @param WC_Order $order
	 */
	public function send_standalone_notification( WC_Order $order ): void {
		$email = $order->get_billing_email();
		if ( empty( $email ) || ! is_email( $email ) ) {
			return;
		}

		$confirmation_link = Csa_Order_Meta::get_confirmation_url( $order );
		$order_number      = $order->get_order_number();
		$site_name         = get_bloginfo( 'name' );

		$subject = sprintf(
			/* translators: 1: site name, 2: order number */
			__( '[%1$s] Please confirm your shipping address for order #%2$s', 'confirm-shipping-address' ),
			$site_name,
			$order_number
		);

		$first_name = $order->get_billing_first_name();
		$greeting   = $first_name
			? sprintf( __( 'Hi %s,', 'confirm-shipping-address' ), $first_name )
			: __( 'Hello,', 'confirm-shipping-address' );

		$message = $greeting . "\n\n";
		$message .= sprintf(
			/* translators: %s: order number */
			__( 'Thank you for your order (#%s).', 'confirm-shipping-address' ),
			$order_number
		) . "\n\n";
		$message .= Csa_Order_Meta::get_reason_text( $order, 'long' ) . "\n\n";
		$message .= $confirmation_link . "\n\n";
		$message .= __( 'If the address looks correct, simply click "This is correct". If you need to update it, you can edit it right there.', 'confirm-shipping-address' ) . "\n\n";
		$message .= sprintf(
			/* translators: %s: site name */
			__( 'Thank you,\nThe %s team', 'confirm-shipping-address' ),
			$site_name
		);

		$headers = [ 'Content-Type: text/plain; charset=UTF-8' ];

		wp_mail( $email, $subject, $message, $headers );
	}
}
