<?php
/**
 * Admin UI — order list column and order edit screen notice.
 *
 * Implements both classic post-table hooks and HPOS (High-Performance Order Storage) hooks.
 */

defined( 'ABSPATH' ) || exit;

class Csa_Admin {

	public function __construct() {
		// Enqueue admin styles.
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// ----------------------------------------------------------------
		// Classic (post-meta) order list table hooks.
		// ----------------------------------------------------------------
		add_filter( 'manage_edit-shop_order_columns', [ $this, 'add_column' ] );
		add_action( 'manage_shop_order_posts_custom_column', [ $this, 'render_column' ], 10, 2 );

		// ----------------------------------------------------------------
		// HPOS order list table hooks (WooCommerce 7.1+).
		// ----------------------------------------------------------------
		add_filter( 'woocommerce_shop_order_list_table_columns', [ $this, 'add_column' ] );
		add_action( 'woocommerce_shop_order_list_table_custom_column', [ $this, 'render_column_hpos' ], 10, 2 );

		// ----------------------------------------------------------------
		// Order edit screen.
		// ----------------------------------------------------------------
		add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'render_order_edit_notice' ], 10, 1 );

		// HPOS order edit — same hook works for both classic and HPOS in WC 8+.
		// Also hook into the order details metabox area.
		add_action( 'add_meta_boxes', [ $this, 'add_order_meta_box' ] );

		// Handle "mark as verified" action from admin.
		add_action( 'admin_post_csa_mark_verified', [ $this, 'handle_mark_verified' ] );

		// Handle "force flag for testing" action from admin.
		add_action( 'admin_post_csa_force_flag', [ $this, 'handle_force_flag' ] );
	}

	// -------------------------------------------------------------------------
	// Assets.
	// -------------------------------------------------------------------------

	public function enqueue_assets( string $hook ): void {
		global $post, $theorder;

		$is_order_screen = false;

		// Classic orders edit screen.
		if ( in_array( $hook, [ 'post.php', 'post-new.php' ], true ) && isset( $post ) && 'shop_order' === $post->post_type ) {
			$is_order_screen = true;
		}

		// HPOS order edit screen.
		if ( str_contains( $hook, 'wc-orders' ) ) {
			$is_order_screen = true;
		}

		// Order list screens.
		$is_order_list = in_array( $hook, [ 'edit.php', 'woocommerce_page_wc-orders' ], true );

		if ( $is_order_screen || $is_order_list ) {
			wp_enqueue_style(
				'csa-admin',
				CSA_PLUGIN_URL . 'assets/css/csa-admin.css',
				[],
				CSA_VERSION
			);
		}
	}

	// -------------------------------------------------------------------------
	// Order list column.
	// -------------------------------------------------------------------------

	/**
	 * Add "Shipping Confirm" column to order list table.
	 *
	 * @param array $columns
	 * @return array
	 */
	public function add_column( array $columns ): array {
		// Insert column before the "actions" column if it exists.
		$new_columns = [];
		foreach ( $columns as $key => $label ) {
			if ( 'wc_actions' === $key || 'order_actions' === $key ) {
				$new_columns['csa_shipping_confirm'] = __( 'Shipping Confirm', 'confirm-shipping-address' );
			}
			$new_columns[ $key ] = $label;
		}
		// Fallback: append if actions column not found.
		if ( ! isset( $new_columns['csa_shipping_confirm'] ) ) {
			$new_columns['csa_shipping_confirm'] = __( 'Shipping Confirm', 'confirm-shipping-address' );
		}
		return $new_columns;
	}

	/**
	 * Render the column for classic (post-meta) order list.
	 *
	 * @param string $column   Column key.
	 * @param int    $post_id  Post/order ID.
	 */
	public function render_column( string $column, int $post_id ): void {
		if ( 'csa_shipping_confirm' !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( ! $order ) {
			return;
		}
		echo $this->get_status_pill_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Render the column for HPOS order list.
	 *
	 * @param string   $column  Column key.
	 * @param WC_Order $order   Order object.
	 */
	public function render_column_hpos( string $column, WC_Order $order ): void {
		if ( 'csa_shipping_confirm' !== $column ) {
			return;
		}
		echo $this->get_status_pill_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Build the HTML for the status pill.
	 */
	private function get_status_pill_html( WC_Order $order ): string {
		$needs_confirmation = Csa_Order_Meta::get_needs_confirmation( $order );

		if ( 'yes' !== $needs_confirmation ) {
			return '<span class="csa-pill csa-pill--none">&mdash;</span>';
		}

		$flagged  = Csa_Order_Meta::get_flagged_incorrect( $order );
		$verified = Csa_Order_Meta::get_address_verified( $order );

		if ( 'yes' === $flagged ) {
			return '<span class="csa-pill csa-pill--flagged">' . esc_html__( 'Flagged', 'confirm-shipping-address' ) . '</span>';
		}

		if ( 'yes' === $verified ) {
			return '<span class="csa-pill csa-pill--verified">' . esc_html__( 'Verified', 'confirm-shipping-address' ) . '</span>';
		}

		return '<span class="csa-pill csa-pill--unverified">' . esc_html__( 'Unverified', 'confirm-shipping-address' ) . '</span>';
	}

	// -------------------------------------------------------------------------
	// Order edit screen notice.
	// -------------------------------------------------------------------------

	/**
	 * Render the notice inside the shipping address metabox on the order edit screen.
	 *
	 * @param WC_Order $order
	 */
	public function render_order_edit_notice( WC_Order $order ): void {
		if ( 'yes' !== Csa_Order_Meta::get_needs_confirmation( $order ) ) {
			return;
		}
		if ( 'yes' === Csa_Order_Meta::get_address_verified( $order ) ) {
			return;
		}

		$flagged = Csa_Order_Meta::get_flagged_incorrect( $order );

		$mark_verified_url = wp_nonce_url(
			add_query_arg(
				[
					'action'   => 'csa_mark_verified',
					'order_id' => $order->get_id(),
				],
				admin_url( 'admin-post.php' )
			),
			'csa_mark_verified_' . $order->get_id()
		);

		?>
		<div class="csa-admin-notice csa-admin-notice--unverified">
			<p>
				<strong>⚠ <?php esc_html_e( 'Shipping address not yet confirmed by customer', 'confirm-shipping-address' ); ?></strong>
				<?php if ( 'yes' === $flagged ) : ?>
					&nbsp;&mdash;&nbsp;<span class="csa-flag-label"><?php esc_html_e( 'Customer flagged this address as incorrect.', 'confirm-shipping-address' ); ?></span>
				<?php endif; ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $mark_verified_url ); ?>" class="button button-secondary csa-btn-verify">
					<?php esc_html_e( 'Mark as Verified', 'confirm-shipping-address' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Meta box (HPOS order edit uses action hook, not post meta boxes, but
	// we add a meta box for classic post-based orders too).
	// -------------------------------------------------------------------------

	public function add_order_meta_box(): void {
		$screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
			&& wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';

		add_meta_box(
			'csa-order-status',
			__( 'Shipping Address Confirmation', 'confirm-shipping-address' ),
			[ $this, 'render_meta_box' ],
			$screen,
			'side',
			'high'
		);
	}

	/**
	 * Render the meta box on the order edit screen.
	 *
	 * @param WP_Post|WC_Order $post_or_order
	 */
	public function render_meta_box( $post_or_order ): void {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}

		$needs  = Csa_Order_Meta::get_needs_confirmation( $order );
		$verified = Csa_Order_Meta::get_address_verified( $order );
		$flagged  = Csa_Order_Meta::get_flagged_incorrect( $order );
		$method   = Csa_Order_Meta::get_verification_method( $order );
		$at       = Csa_Order_Meta::get_verified_at( $order );

		if ( 'yes' !== $needs ) {
			echo '<p class="description">' . esc_html__( 'This order was not flagged for address confirmation.', 'confirm-shipping-address' ) . '</p>';

			$force_flag_url = wp_nonce_url(
				add_query_arg(
					[
						'action'   => 'csa_force_flag',
						'order_id' => $order->get_id(),
					],
					admin_url( 'admin-post.php' )
				),
				'csa_force_flag_' . $order->get_id()
			);

			echo '<p><a href="' . esc_url( $force_flag_url ) . '" class="button">' . esc_html__( 'Force flag for testing', 'confirm-shipping-address' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'Sets this order as needing address confirmation so you can test the customer flow.', 'confirm-shipping-address' ) . '</p>';
			return;
		}

		echo '<p><strong>' . esc_html__( 'Status:', 'confirm-shipping-address' ) . '</strong> ';
		echo $this->get_status_pill_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</p>';

		if ( 'yes' === $verified ) {
			echo '<p>' . esc_html__( 'Verified at:', 'confirm-shipping-address' ) . ' ' . esc_html( $at ) . '</p>';
			echo '<p>' . esc_html__( 'Method:', 'confirm-shipping-address' ) . ' ' . esc_html( $method ) . '</p>';
			return;
		}

		$mark_verified_url = wp_nonce_url(
			add_query_arg(
				[
					'action'   => 'csa_mark_verified',
					'order_id' => $order->get_id(),
				],
				admin_url( 'admin-post.php' )
			),
			'csa_mark_verified_' . $order->get_id()
		);

		if ( 'yes' === $flagged ) {
			echo '<p class="csa-flag-label"><strong>' . esc_html__( 'Customer flagged address as incorrect.', 'confirm-shipping-address' ) . '</strong></p>';
		}

		echo '<p><a href="' . esc_url( $mark_verified_url ) . '" class="button button-primary">' . esc_html__( 'Mark as Manually Verified', 'confirm-shipping-address' ) . '</a></p>';

		// Show confirmation link for copying.
		$confirm_url = Csa_Order_Meta::get_confirmation_url( $order );
		if ( $confirm_url ) {
			echo '<p class="description">' . esc_html__( 'Confirmation link:', 'confirm-shipping-address' ) . '<br><input type="text" class="widefat" readonly value="' . esc_attr( $confirm_url ) . '"></p>';
		}
	}

	// -------------------------------------------------------------------------
	// Mark verified handler.
	// -------------------------------------------------------------------------

	/**
	 * Handle the "Mark as Verified" admin-post action.
	 */
	public function handle_mark_verified(): void {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;

		if ( ! $order_id ) {
			wp_die( esc_html__( 'Invalid order.', 'confirm-shipping-address' ) );
		}

		check_admin_referer( 'csa_mark_verified_' . $order_id );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'confirm-shipping-address' ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'confirm-shipping-address' ) );
		}

		Csa_Order_Meta::mark_verified( $order, Csa_Order_Meta::METHOD_MANUALLY_VERIFIED );

		$order->add_order_note(
			__( 'Shipping address manually marked as verified by staff via Confirm Shipping Address plugin.', 'confirm-shipping-address' )
		);

		// Redirect back to the order edit screen.
		$redirect = wp_get_referer() ?: admin_url( 'edit.php?post_type=shop_order' );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle the "Force flag for testing" admin-post action.
	 * Sets _csa_needs_confirmation on an order that wasn't automatically detected.
	 */
	public function handle_force_flag(): void {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;

		if ( ! $order_id ) {
			wp_die( esc_html__( 'Invalid order.', 'confirm-shipping-address' ) );
		}

		check_admin_referer( 'csa_force_flag_' . $order_id );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'confirm-shipping-address' ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'confirm-shipping-address' ) );
		}

		// Always reset all CSA meta so re-testing works even on already-confirmed orders.
		$order->update_meta_data( Csa_Order_Meta::NEEDS_CONFIRMATION, 'yes' );
		$order->update_meta_data( Csa_Order_Meta::ADDRESS_VERIFIED, 'no' );
		$order->update_meta_data( Csa_Order_Meta::FLAGGED_INCORRECT, 'no' );
		$order->update_meta_data( Csa_Order_Meta::CONFIRMATION_TOKEN, wp_generate_password( 32, false ) );
		$order->update_meta_data( Csa_Order_Meta::TOKEN_CREATED_AT, wp_date( 'Y-m-d H:i:s' ) );
		$order->update_meta_data( Csa_Order_Meta::EMAIL_SENT, 'no' );
		$order->save();

		$order->add_order_note(
			__( 'Order manually flagged for shipping address confirmation by staff (force flag for testing).', 'confirm-shipping-address' )
		);

		$redirect = wp_get_referer() ?: admin_url( 'edit.php?post_type=shop_order' );
		wp_safe_redirect( $redirect );
		exit;
	}
}
