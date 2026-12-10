<?php
/**
 * Confirmation page shortcode and page creation logic.
 */

defined( 'ABSPATH' ) || exit;

class Csa_Confirmation_Page {

	public function __construct() {
		// Register shortcode.
		add_shortcode( 'csa_confirm_address', [ $this, 'render_shortcode' ] );

		// Inject thank-you page notice.
		add_action( 'woocommerce_thankyou', [ $this, 'render_thankyou_notice' ], 10, 1 );

		// Enqueue frontend assets on the confirmation page.
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		add_action( 'template_redirect', [ $this, 'maybe_send_nocache_headers' ] );
	}

	public function maybe_send_nocache_headers(): void {
		$page_id = (int) get_option( 'csa_confirmation_page_id', 0 );
		$is_confirmation_page = $page_id && is_page( $page_id );
		$is_thankyou_page     = is_wc_endpoint_url( 'order-received' );

		if ( $is_confirmation_page || $is_thankyou_page ) {
			nocache_headers();
			if ( ! headers_sent() ) {
				header( 'Referrer-Policy: no-referrer' );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Page creation (called on activation).
	// -------------------------------------------------------------------------

	/**
	 * Create the confirmation page if it does not already exist.
	 * Stores the page ID in `csa_confirmation_page_id` option.
	 */
	public static function create_page(): void {
		$existing_id = (int) get_option( 'csa_confirmation_page_id', 0 );

		// Check if stored page still exists and is published.
		if ( $existing_id ) {
			$page = get_post( $existing_id );
			if ( $page && 'publish' === $page->post_status ) {
				return; // Already exists.
			}
		}

		// Check by slug.
		$page_by_slug = get_page_by_path( 'confirm-shipping-address' );
		if ( $page_by_slug ) {
			update_option( 'csa_confirmation_page_id', $page_by_slug->ID );
			return;
		}

		// Create new page.
		$page_id = wp_insert_post( [
			'post_title'     => __( 'Confirm Shipping Address', 'confirm-shipping-address' ),
			'post_name'      => 'confirm-shipping-address',
			'post_content'   => '[csa_confirm_address]',
			'post_status'    => 'publish',
			'post_type'      => 'page',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		] );

		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'csa_confirmation_page_id', $page_id );
		}
	}

	// -------------------------------------------------------------------------
	// Assets.
	// -------------------------------------------------------------------------

	public function enqueue_assets(): void {
		// Only enqueue on the standalone confirmation page.
		// The thank-you page enqueues inline inside render_thankyou_notice()
		// to guarantee assets load even when is_wc_endpoint_url() is unreliable.
		$page_id = (int) get_option( 'csa_confirmation_page_id', 0 );
		if ( ! $page_id || ! is_page( $page_id ) ) {
			return;
		}

		$this->do_enqueue();
	}

	/**
	 * Register and enqueue the frontend CSS/JS.
	 * Called from enqueue_assets() (confirmation page) or directly from
	 * render_thankyou_notice() (thank-you page, mid-template).
	 */
	/**
	 * Enqueue the CSS and JS files.
	 * csaData is output as an inline <script> inside render_thankyou_notice() /
	 * render_shortcode() so its nonce is always in sync with the page HTML.
	 */
	private function do_enqueue(): void {
		wp_enqueue_style(
			'csa-frontend',
			CSA_PLUGIN_URL . 'assets/css/csa-frontend.css',
			[],
			CSA_VERSION
		);

		wp_enqueue_script(
			'csa-frontend',
			CSA_PLUGIN_URL . 'assets/js/csa-frontend.js',
			[ 'jquery' ],
			CSA_VERSION,
			true
		);
	}

	/**
	 * Output csaData as an inline <script> block.
	 * Called immediately before the modal/form HTML so the nonce is guaranteed
	 * to match the nonces embedded in HTML attributes and hidden fields.
	 */
	private function get_inline_data_html( string $nonce ): string {
		return '<script>window.csaData={ajaxUrl:' . wp_json_encode( admin_url( 'admin-ajax.php' ) )
			. ',nonce:' . wp_json_encode( $nonce )
			. ',i18n:{saving:' . wp_json_encode( __( 'Saving…', 'confirm-shipping-address' ) )
			. ',confirming:' . wp_json_encode( __( 'Confirming…', 'confirm-shipping-address' ) )
			. ',flagging:' . wp_json_encode( __( 'Submitting…', 'confirm-shipping-address' ) )
			. ',errorRequired:' . wp_json_encode( __( 'Please fill in all required fields.', 'confirm-shipping-address' ) )
			. ',errorGeneric:' . wp_json_encode( __( 'An error occurred. Please try again.', 'confirm-shipping-address' ) )
			. '}};</script>';
	}

	private function print_inline_data( string $nonce ): void {
		echo $this->get_inline_data_html( $nonce ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	// -------------------------------------------------------------------------
	// Thank-you page notice.
	// -------------------------------------------------------------------------

	/**
	 * Inject a prominent notice on the thank-you page for flagged+unverified orders.
	 *
	 * @param int $order_id
	 */
	public function render_thankyou_notice( int $order_id ): void {
		if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( 'yes' !== Csa_Order_Meta::get_needs_confirmation( $order ) ) {
			return;
		}

		if ( 'yes' === Csa_Order_Meta::get_address_verified( $order ) ) {
			return;
		}

		if ( 'yes' === Csa_Order_Meta::get_flagged_incorrect( $order ) ) {
			?>
			<div class="woocommerce-info" style="border-left-color:#888;">
				<?php esc_html_e( 'We received your concern about the shipping address and will be in touch shortly.', 'confirm-shipping-address' ); ?>
			</div>
			<?php
			return;
		}

		// Enqueue assets and output csaData inline so the nonce is guaranteed to
		// match every nonce embedded in HTML attributes and hidden fields below.
		$nonce = wp_create_nonce( 'csa_nonce' );
		$this->do_enqueue();
		$this->print_inline_data( $nonce );

		$token = Csa_Order_Meta::get_confirmation_token( $order );

		// Token can be empty if a previous action cleared it (mark_verified clears it).
		// Guard: only regenerate if the address is genuinely still unverified.
		if ( empty( $token ) ) {
			if ( 'yes' === Csa_Order_Meta::get_address_verified( $order ) ) {
				return; // Verified while we were loading — nothing to render.
			}
			$token = wp_generate_password( 32, false );
			Csa_Order_Meta::set_confirmation_token( $order, $token );
		}

		// Build formatted address for display panel.
		$address_data = [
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
		$formatted_address = WC()->countries->get_formatted_address( $address_data );

		// Contact URL for "flag" action.
		$contact_url = Csa_Order_Meta::get_contact_url();

		// Hidden fields used by both panels.
		$hidden_fields = sprintf(
			'<input type="hidden" name="order_id" value="%s"><input type="hidden" name="csa_token" value="%s"><input type="hidden" name="security" value="%s">',
			esc_attr( (string) $order->get_id() ),
			esc_attr( $token ),
			esc_attr( $nonce )
		);

		?>
		<div id="csa-modal-overlay" class="csa-modal-overlay" data-auto-open="true" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="csa-modal-title">
			<div class="csa-modal">

				<div id="csa-form-message" class="csa-form-message" style="display:none;"></div>

				<?php /* ---- Panel 1: Display mode ---- */ ?>
				<div id="csa-panel-display" class="csa-panel">
					<div class="csa-modal-header">
						<span class="csa-modal-icon">⚠</span>
						<h2 id="csa-modal-title" class="csa-modal-title"><?php esc_html_e( 'Please confirm your shipping address', 'confirm-shipping-address' ); ?></h2>
					</div>

					<p class="csa-modal-intro"><?php echo esc_html( Csa_Order_Meta::get_reason_text( $order ) ); ?> <?php esc_html_e( 'Please verify the address below is where you want your order shipped.', 'confirm-shipping-address' ); ?></p>

					<div class="csa-address-display">
						<address><?php echo wp_kses( $formatted_address, [ 'br' => [], 'p' => [], 'span' => [ 'class' => [] ] ] ); ?></address>
					</div>

					<div class="csa-panel-actions">
						<button type="button" id="csa-btn-confirm" class="csa-btn csa-btn-primary" data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>" data-token="<?php echo esc_attr( $token ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
							<?php esc_html_e( '✓ Yes, this is correct', 'confirm-shipping-address' ); ?>
						</button>
						<button type="button" id="csa-btn-show-edit" class="csa-btn csa-btn-secondary">
							<?php esc_html_e( 'No, I need to change it', 'confirm-shipping-address' ); ?>
						</button>
					</div>

					<p class="csa-flag-link">
						<a href="<?php echo esc_url( $contact_url ); ?>" id="csa-btn-flag" class="csa-btn-flag" data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>" data-token="<?php echo esc_attr( $token ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
							<?php esc_html_e( "Something else is wrong — contact us", 'confirm-shipping-address' ); ?>
						</a>
					</p>
				</div>

				<?php /* ---- Panel 2: Edit mode ---- */ ?>
				<div id="csa-panel-edit" class="csa-panel" style="display:none;">
					<div class="csa-modal-header">
						<h2 class="csa-modal-title"><?php esc_html_e( 'Edit your shipping address', 'confirm-shipping-address' ); ?></h2>
					</div>

					<form id="csa-address-form" class="csa-form" novalidate>
						<?php echo $hidden_fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped above ?>

						<?php
						$fields = [
							'first_name' => [ 'label' => __( 'First Name', 'confirm-shipping-address' ), 'value' => $order->get_shipping_first_name(), 'required' => true ],
							'last_name'  => [ 'label' => __( 'Last Name', 'confirm-shipping-address' ),  'value' => $order->get_shipping_last_name(),  'required' => true ],
							'company'    => [ 'label' => __( 'Company', 'confirm-shipping-address' ),     'value' => $order->get_shipping_company(),     'required' => false ],
							'address_1'  => [ 'label' => __( 'Address Line 1', 'confirm-shipping-address' ), 'value' => $order->get_shipping_address_1(), 'required' => true ],
							'address_2'  => [ 'label' => __( 'Address Line 2', 'confirm-shipping-address' ), 'value' => $order->get_shipping_address_2(), 'required' => false ],
							'city'       => [ 'label' => __( 'City', 'confirm-shipping-address' ),       'value' => $order->get_shipping_city(),       'required' => true ],
							'state'      => [ 'label' => __( 'State / Province', 'confirm-shipping-address' ), 'value' => $order->get_shipping_state(), 'required' => false ],
							'postcode'   => [ 'label' => __( 'Postcode / ZIP', 'confirm-shipping-address' ), 'value' => $order->get_shipping_postcode(), 'required' => true ],
							'country'    => [ 'label' => __( 'Country', 'confirm-shipping-address' ),    'value' => $order->get_shipping_country(),    'required' => true ],
						];
						foreach ( $fields as $key => $field ) :
						?>
							<div class="csa-field">
								<label for="csa_<?php echo esc_attr( $key ); ?>">
									<?php echo esc_html( $field['label'] ); ?>
									<?php if ( $field['required'] ) : ?><span class="csa-required">*</span><?php endif; ?>
								</label>
								<input type="text"
									id="csa_<?php echo esc_attr( $key ); ?>"
									name="shipping[<?php echo esc_attr( $key ); ?>]"
									value="<?php echo esc_attr( $field['value'] ); ?>"
									class="csa-input"
									<?php echo $field['required'] ? 'required' : ''; ?>>
							</div>
						<?php endforeach; ?>

						<div class="csa-panel-actions">
							<button type="button" id="csa-btn-save" class="csa-btn csa-btn-primary">
								<?php esc_html_e( 'Save & confirm address', 'confirm-shipping-address' ); ?>
							</button>
							<button type="button" id="csa-btn-back" class="csa-btn csa-btn-secondary">
								<?php esc_html_e( '← Back', 'confirm-shipping-address' ); ?>
							</button>
						</div>
					</form>
				</div>

				<?php /* ---- Success state ---- */ ?>
				<div id="csa-confirmed-message" class="csa-confirmed-message" style="display:none;">
					<span class="csa-confirmed-icon">✓</span>
					<strong><?php esc_html_e( 'Thank you! Your shipping address has been confirmed.', 'confirm-shipping-address' ); ?></strong>
				</div>

			</div>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Shortcode.
	// -------------------------------------------------------------------------

	/**
	 * Render the confirmation page shortcode.
	 *
	 * @param array $atts  Shortcode attributes (unused).
	 * @return string      HTML output.
	 */
	public function render_shortcode( array $atts = [] ): string {
		if ( 'yes' !== get_option( 'csa_enabled', 'yes' ) ) {
			return '';
		}

		$order_id  = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$raw_token = isset( $_GET['csa_token'] ) ? sanitize_text_field( wp_unslash( $_GET['csa_token'] ) ) : '';

		if ( ! $order_id || ! $raw_token ) {
			return '<p class="csa-error">' . esc_html__( 'Invalid confirmation link. Please check your email for the correct link.', 'confirm-shipping-address' ) . '</p>';
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return '<p class="csa-error">' . esc_html__( 'Order not found.', 'confirm-shipping-address' ) . '</p>';
		}

		// Validate token.
		if ( ! Csa_Order_Meta::validate_token( $order, $raw_token ) ) {
			// Check if already verified/flagged.
			$verified = Csa_Order_Meta::get_address_verified( $order );
			$flagged  = Csa_Order_Meta::get_flagged_incorrect( $order );

			if ( 'yes' === $verified ) {
				return '<div class="csa-success"><p>' . esc_html__( 'Your shipping address has already been confirmed. Thank you!', 'confirm-shipping-address' ) . '</p></div>';
			}
			if ( 'yes' === $flagged ) {
				return '<div class="csa-success"><p>' . esc_html__( 'Your concern about the shipping address has been received. Our team will be in touch.', 'confirm-shipping-address' ) . '</p></div>';
			}

			return '<p class="csa-error">' . esc_html__( 'This confirmation link has expired or is invalid. Please contact us for assistance.', 'confirm-shipping-address' ) . '</p>';
		}

		// Render the form.
		$nonce = wp_create_nonce( 'csa_nonce' );
		$this->do_enqueue();
		return $this->get_inline_data_html( $nonce ) . $this->render_form( $order, $raw_token, $nonce );
	}

	/**
	 * Build the confirmation form HTML.
	 *
	 * @param WC_Order $order
	 * @param string   $token
	 * @return string
	 */
	private function render_form( WC_Order $order, string $token, string $nonce = '' ): string {
		if ( empty( $nonce ) ) {
			$nonce = wp_create_nonce( 'csa_nonce' );
		}
		$contact_url = Csa_Order_Meta::get_contact_url();

		// Current shipping address fields.
		$fields = [
			'first_name' => [
				'label'    => __( 'First Name', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_first_name(),
				'type'     => 'text',
				'required' => true,
			],
			'last_name'  => [
				'label'    => __( 'Last Name', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_last_name(),
				'type'     => 'text',
				'required' => true,
			],
			'company'    => [
				'label'    => __( 'Company', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_company(),
				'type'     => 'text',
				'required' => false,
			],
			'address_1'  => [
				'label'    => __( 'Address Line 1', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_address_1(),
				'type'     => 'text',
				'required' => true,
			],
			'address_2'  => [
				'label'    => __( 'Address Line 2', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_address_2(),
				'type'     => 'text',
				'required' => false,
			],
			'city'       => [
				'label'    => __( 'City', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_city(),
				'type'     => 'text',
				'required' => true,
			],
			'state'      => [
				'label'    => __( 'State / Province', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_state(),
				'type'     => 'text',
				'required' => false,
			],
			'postcode'   => [
				'label'    => __( 'Postcode / ZIP', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_postcode(),
				'type'     => 'text',
				'required' => true,
			],
			'country'    => [
				'label'    => __( 'Country', 'confirm-shipping-address' ),
				'value'    => $order->get_shipping_country(),
				'type'     => 'text',
				'required' => true,
			],
		];

		ob_start();
		?>
		<div class="csa-confirmation-wrap" id="csa-confirmation-form">
			<div class="csa-header" style="background:#fcf0f1;border:2px solid #d63638;border-radius:4px;padding:16px;margin:0 0 24px;">
				<h2 style="margin:0 0 8px;color:#d63638;">⚠ <?php esc_html_e( 'Please confirm your shipping address', 'confirm-shipping-address' ); ?></h2>
				<p style="margin:0;">
					<?php
					printf(
						/* translators: 1: order number, 2: reason the address needs confirming */
						esc_html__( 'Order #%1$s: %2$s Please verify the address below is where you want your order shipped.', 'confirm-shipping-address' ),
						esc_html( $order->get_order_number() ),
						esc_html( Csa_Order_Meta::get_reason_text( $order ) )
					);
					?>
				</p>
			</div>

			<div id="csa-form-message" class="csa-form-message" style="display:none;"></div>

			<form id="csa-address-form" class="csa-form" novalidate>
				<input type="hidden" name="security" value="<?php echo esc_attr( $nonce ); ?>">
				<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>">
				<input type="hidden" name="csa_token" value="<?php echo esc_attr( $token ); ?>">

				<div class="csa-fields" style="margin:0 0 24px;">
					<?php foreach ( $fields as $field_key => $field ) : ?>
						<div class="csa-field" style="margin:0 0 16px;">
							<label for="csa_<?php echo esc_attr( $field_key ); ?>" style="display:block;font-weight:600;margin:0 0 4px;">
								<?php echo esc_html( $field['label'] ); ?>
								<?php if ( $field['required'] ) : ?>
									<span style="color:#d63638;">*</span>
								<?php endif; ?>
							</label>
							<input
								type="<?php echo esc_attr( $field['type'] ); ?>"
								id="csa_<?php echo esc_attr( $field_key ); ?>"
								name="shipping[<?php echo esc_attr( $field_key ); ?>]"
								value="<?php echo esc_attr( $field['value'] ); ?>"
								class="csa-input"
								<?php echo $field['required'] ? 'required' : ''; ?>
								style="display:block;width:100%;padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;box-sizing:border-box;"
							>
						</div>
					<?php endforeach; ?>
				</div>

				<div class="csa-actions" style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
					<button type="button" id="csa-btn-confirm" class="button button-primary csa-btn-confirm"
						data-action="csa_confirm_address"
						data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>"
						data-token="<?php echo esc_attr( $token ); ?>"
						style="background:#2271b1;color:#fff;border-color:#2271b1;padding:10px 20px;font-size:15px;cursor:pointer;">
						<?php esc_html_e( 'This is correct', 'confirm-shipping-address' ); ?>
					</button>

					<button type="button" id="csa-btn-save" class="button csa-btn-save"
						data-action="csa_save_address"
						style="padding:10px 20px;font-size:15px;cursor:pointer;">
						<?php esc_html_e( 'Save changes', 'confirm-shipping-address' ); ?>
					</button>

					<a href="<?php echo esc_url( $contact_url ); ?>" id="csa-btn-flag" class="csa-btn-flag"
						data-action="csa_flag_incorrect"
						data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>"
						data-token="<?php echo esc_attr( $token ); ?>"
						data-nonce="<?php echo esc_attr( $nonce ); ?>"
						style="color:#d63638;text-decoration:underline;cursor:pointer;font-size:14px;">
						<?php esc_html_e( "This isn't right — contact us", 'confirm-shipping-address' ); ?>
					</a>
				</div>
			</form>

			<div id="csa-confirmed-message" class="csa-confirmed-message" style="display:none;background:#edfaef;border:2px solid #1e7e34;border-radius:4px;padding:16px;margin-top:24px;">
				<strong style="color:#1e7e34;">✓ <?php esc_html_e( 'Thank you! Your shipping address has been confirmed.', 'confirm-shipping-address' ); ?></strong>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}
