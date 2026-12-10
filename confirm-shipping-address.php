<?php
/**
 * Plugin Name: Confirm Shipping Address
 * Plugin URI: https://hozt.com
 * Description: Flags WooCommerce orders paid via Google Pay / Apple Pay / PayPal Express Checkout for shipping-address confirmation, highlights unverified addresses in admin and customer-facing views, and lets customers confirm or flag their address post-purchase.
 * Version: 1.3.2
 * Author: Jeffrey Haug
 * Author URI: https://hozt.com
 * Text Domain: confirm-shipping-address
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * WC requires at least: 8.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'CSA_VERSION', '1.3.2' );
define( 'CSA_PLUGIN_FILE', __FILE__ );
define( 'CSA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CSA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Main plugin class.
 */
final class Confirm_Shipping_Address {

	/** @var Confirm_Shipping_Address|null Singleton instance. */
	private static ?Confirm_Shipping_Address $instance = null;

	/** @var Csa_Order_Detection */
	public Csa_Order_Detection $detection;

	/** @var Csa_Order_Meta */
	public Csa_Order_Meta $order_meta;

	/** @var Csa_Admin */
	public Csa_Admin $admin;

	/** @var Csa_Emails */
	public Csa_Emails $emails;

	/** @var Csa_Confirmation_Page */
	public Csa_Confirmation_Page $confirmation_page;

	/** @var Csa_Ajax */
	public Csa_Ajax $ajax;

/**
	 * Get singleton instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — register plugins_loaded hook only.
	 * Includes are loaded inside init() so WC_Settings_Page and other WC
	 * admin classes are guaranteed to exist before we extend them.
	 */
	private function __construct() {
		add_action( 'plugins_loaded', [ $this, 'init' ], 10 );
	}

	/**
	 * Require all class files.
	 * Called from init() after plugins_loaded, not from the constructor.
	 */
	private function load_includes(): void {
		require_once CSA_PLUGIN_DIR . 'includes/class-csa-order-meta.php';
		require_once CSA_PLUGIN_DIR . 'includes/class-csa-order-detection.php';
		require_once CSA_PLUGIN_DIR . 'includes/class-csa-admin.php';
		require_once CSA_PLUGIN_DIR . 'includes/class-csa-emails.php';
		require_once CSA_PLUGIN_DIR . 'includes/class-csa-confirmation-page.php';
		require_once CSA_PLUGIN_DIR . 'includes/class-csa-ajax.php';
		// class-csa-settings.php is loaded via woocommerce_get_settings_pages filter
		// because WC_Settings_Page is only available after WC loads its admin files.
	}

	/**
	 * Initialise plugin after plugins_loaded so WooCommerce is available.
	 */
	public function init(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', [ $this, 'notice_wc_missing' ] );
			return;
		}

		$this->load_includes();

		load_plugin_textdomain( 'confirm-shipping-address', false, dirname( plugin_basename( CSA_PLUGIN_FILE ) ) . '/languages' );

		$this->order_meta        = new Csa_Order_Meta();
		$this->detection         = new Csa_Order_Detection();
		$this->confirmation_page = new Csa_Confirmation_Page();
		$this->ajax              = new Csa_Ajax();
		$this->emails            = new Csa_Emails();

		if ( is_admin() ) {
			$this->admin = new Csa_Admin();
		}

		// Register the settings page via WC's own filter, which fires after
		// WC has loaded its admin classes (including WC_Settings_Page).
		add_filter( 'woocommerce_get_settings_pages', [ $this, 'register_settings_page' ] );
	}

	/**
	 * Instantiate and return the settings page object.
	 * Hooked to woocommerce_get_settings_pages, which fires after WC admin
	 * classes are available.
	 *
	 * @param array $pages Existing settings pages.
	 * @return array
	 */
	public function register_settings_page( array $pages ): array {
		require_once CSA_PLUGIN_DIR . 'includes/class-csa-settings.php';
		$pages[] = new Csa_Settings();
		return $pages;
	}

	/**
	 * Admin notice when WooCommerce is missing.
	 */
	public function notice_wc_missing(): void {
		echo '<div class="notice notice-error"><p>' .
			esc_html__( 'Confirm Shipping Address requires WooCommerce to be active.', 'confirm-shipping-address' ) .
			'</p></div>';
	}
}

/**
 * Returns the main plugin instance.
 */
function CSA(): Confirm_Shipping_Address {
	return Confirm_Shipping_Address::instance();
}

// Activation / deactivation hooks.
register_activation_hook( __FILE__, 'csa_activate' );
register_deactivation_hook( __FILE__, 'csa_deactivate' );

/**
 * Plugin activation callback.
 */
function csa_activate(): void {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-csa-order-meta.php';
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-csa-confirmation-page.php';

	// Create confirmation page idempotently.
	Csa_Confirmation_Page::create_page();

	// Set default options if not already set.
	if ( false === get_option( 'csa_enabled' ) ) {
		update_option( 'csa_enabled', 'yes' );
	}
	if ( false === get_option( 'csa_send_confirmation_email' ) ) {
		update_option( 'csa_send_confirmation_email', 'yes' );
	}
	if ( false === get_option( 'csa_auto_verify_days' ) ) {
		update_option( 'csa_auto_verify_days', '0' );
	}
	if ( false === get_option( 'csa_delete_data_on_uninstall' ) ) {
		update_option( 'csa_delete_data_on_uninstall', 'no' );
	}
}

/**
 * Plugin deactivation callback.
 */
function csa_deactivate(): void {
	// Nothing to clean up on deactivation.
}

// Declare HPOS and Cart/Checkout Blocks compatibility.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

// Boot the plugin.
CSA();
