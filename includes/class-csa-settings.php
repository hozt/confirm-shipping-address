<?php
/**
 * Settings page — registers a tab under WooCommerce → Settings.
 *
 * Extends WC_Settings_Page for full WooCommerce settings integration.
 */

defined( 'ABSPATH' ) || exit;

class Csa_Settings extends WC_Settings_Page {

	/**
	 * Constructor — register the settings page with WooCommerce.
	 */
	public function __construct() {
		$this->id    = 'confirm_shipping_address';
		$this->label = __( 'Confirm Shipping Address', 'confirm-shipping-address' );

		parent::__construct();
	}

	// -------------------------------------------------------------------------
	// Sections.
	// -------------------------------------------------------------------------

	/**
	 * Return the list of sections for this settings page.
	 *
	 * @return array<string, string>
	 */
	public function get_sections(): array {
		return [
			''        => __( 'General', 'confirm-shipping-address' ),
			'markers' => __( 'Payment Method Markers', 'confirm-shipping-address' ),
		];
	}

	// -------------------------------------------------------------------------
	// Settings definitions.
	// -------------------------------------------------------------------------

	/**
	 * Return settings for a given section.
	 *
	 * @param string $current_section
	 * @return array
	 */
	public function get_settings( $current_section = '' ): array {
		if ( 'markers' === $current_section ) {
			return $this->get_marker_settings();
		}
		return $this->get_general_settings();
	}

	/**
	 * General settings.
	 */
	private function get_general_settings(): array {
		return [
			[
				'title' => __( 'General Settings', 'confirm-shipping-address' ),
				'type'  => 'title',
				'desc'  => __( 'Configure the Confirm Shipping Address plugin.', 'confirm-shipping-address' ),
				'id'    => 'csa_general_settings',
			],
			[
				'title'   => __( 'Enable Plugin', 'confirm-shipping-address' ),
				'desc'    => __( 'Enable the Confirm Shipping Address plugin.', 'confirm-shipping-address' ),
				'id'      => 'csa_enabled',
				'type'    => 'checkbox',
				'default' => 'yes',
			],
			[
				'title'   => __( 'Confirm All Orders', 'confirm-shipping-address' ),
				'desc'    => __( 'Require shipping-address confirmation for every order with a shipping address, not just wallet / express-checkout payments.', 'confirm-shipping-address' ),
				'id'      => 'csa_flag_all_orders',
				'type'    => 'checkbox',
				'default' => 'no',
			],
			[
				'title'   => __( 'Send Confirmation Email', 'confirm-shipping-address' ),
				'desc'    => __( 'Automatically send a confirmation email to the customer when an order is flagged for confirmation.', 'confirm-shipping-address' ),
				'id'      => 'csa_send_confirmation_email',
				'type'    => 'checkbox',
				'default' => 'yes',
			],
			[
				'title'             => __( 'Contact Us URL', 'confirm-shipping-address' ),
				'desc'              => __( 'URL to redirect customers who flag their address as incorrect. Leave blank to use /help/contact/.', 'confirm-shipping-address' ),
				'id'                => 'csa_contact_us_url',
				'type'              => 'url',
				'default'           => '',
				'css'               => 'min-width:400px;',
				'desc_tip'          => true,
				'sanitize_callback' => 'esc_url_raw',
			],
			[
				'title'             => __( 'Address Change Notification Email', 'confirm-shipping-address' ),
				'desc'              => __( 'Email address to notify when a customer updates their shipping address. Leave blank to use the main WordPress admin email.', 'confirm-shipping-address' ),
				'id'                => 'csa_notification_email',
				'type'              => 'email',
				'default'           => '',
				'css'               => 'min-width:400px;',
				'desc_tip'          => true,
				'sanitize_callback' => 'sanitize_email',
			],
			[
				'title'   => __( 'Delete Data on Uninstall', 'confirm-shipping-address' ),
				'desc'    => __( 'Remove all plugin data (order meta, options, confirmation page) when the plugin is uninstalled. Default is OFF to protect data.', 'confirm-shipping-address' ),
				'id'      => 'csa_delete_data_on_uninstall',
				'type'    => 'checkbox',
				'default' => 'no',
			],
			[
				'type' => 'sectionend',
				'id'   => 'csa_general_settings',
			],
		];
	}

	/**
	 * Payment method marker settings.
	 */
	private function get_marker_settings(): array {
		return [
			[
				'title' => __( 'Payment Method Markers', 'confirm-shipping-address' ),
				'type'  => 'title',
				'desc'  => __( 'Enter one marker per line. Orders whose payment method ID or title contains any of these strings (case-insensitive) will be flagged for address confirmation. Leave blank to use the built-in defaults (google pay, apple pay, gpay, express checkout, payment request, paypal).', 'confirm-shipping-address' ),
				'id'    => 'csa_markers_section',
			],
			[
				'title'             => __( 'Wallet Payment Markers', 'confirm-shipping-address' ),
				'id'                => 'csa_wallet_markers',
				'type'              => 'textarea',
				'default'           => '',
				'css'               => 'width:400px;height:150px;font-family:monospace;',
				'desc'              => __( 'One marker per line. Case-insensitive substring match.', 'confirm-shipping-address' ),
				'sanitize_callback' => 'sanitize_textarea_field',
			],
			[
				'type' => 'sectionend',
				'id'   => 'csa_markers_section',
			],
		];
	}

	// -------------------------------------------------------------------------
	// Output / Save (WC_Settings_Page handles these via get_settings()).
	// -------------------------------------------------------------------------

	/**
	 * Output the settings form.
	 */
	public function output(): void {
		global $current_section;

		$settings = $this->get_settings( $current_section );
		WC_Admin_Settings::output_fields( $settings );
	}

	/**
	 * Save the settings.
	 */
	public function save(): void {
		global $current_section;

		$settings = $this->get_settings( $current_section );
		WC_Admin_Settings::save_fields( $settings );

		if ( $current_section ) {
			/**
			 * Fires after saving settings for a specific section.
			 *
			 * @param string $current_section
			 */
			do_action( 'woocommerce_update_options_' . $this->id . '_' . $current_section );
		}
	}
}
