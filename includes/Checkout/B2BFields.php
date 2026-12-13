<?php
/**
 * B2B Checkout Fields for WooCommerce Classic Checkout AND WooCommerce Blocks.
 *
 * Adds Customer Type (Individual / Business), SIREN/SIRET, EU VAT Number,
 * and optional Routing / Service Code (Chorus Pro / PDP) to checkout,
 * validates them strictly, persists them via HPOS-safe CRUD, and exposes
 * them on the admin order editor.
 *
 * @package CertiBill
 */

namespace CertiBill\Checkout;

use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use CertiBill\Generator\ComplianceValidator;
use WC_Order;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages B2B checkout fields (Classic + Blocks) and admin order B2B metadata editing.
 */
final class B2BFields {

	/**
	 * Plugin orchestrator.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * HPOS order meta helper.
	 *
	 * @var OrderMeta
	 */
	private OrderMeta $order_meta;

	/**
	 * Constructor.
	 *
	 * @param Plugin    $plugin     Plugin orchestrator.
	 * @param OrderMeta $order_meta Order meta service.
	 */
	public function __construct( Plugin $plugin, OrderMeta $order_meta ) {
		$this->plugin     = $plugin;
		$this->order_meta = $order_meta;
	}

	/**
	 * Registers Classic Checkout, WooCommerce Blocks, and Admin Order hooks.
	 */
	public function register(): void {
		// Always register admin order B2B display & save so existing orders remain editable.
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_order_b2b_fields' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_admin_order_b2b_fields' ), 45, 2 );

		if ( 'yes' !== (string) $this->plugin->get_setting( 'b2b_enabled', 'yes' ) ) {
			return;
		}

		// Classic Checkout hooks.
		add_filter( 'woocommerce_billing_fields', array( $this, 'add_classic_billing_fields' ), 20 );
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_classic_checkout' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_classic_checkout_fields' ), 20, 2 );

		// WooCommerce Checkout Blocks (Additional Checkout Fields API, WC 8.9+).
		add_action( 'woocommerce_init', array( $this, 'register_blocks_checkout_fields' ), 20 );
		add_action( 'woocommerce_validate_additional_field', array( $this, 'validate_blocks_additional_field' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'sync_blocks_fields_to_order_meta' ), 20 );

		// Frontend JavaScript for dynamic B2B toggle & opt-in SIREN/SIRET auto-completion.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_assets' ) );
	}

	/**
	 * Adds B2B fields to the Classic WooCommerce billing checkout form.
	 *
	 * @param array<string, array<string, mixed>> $fields Billing fields.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_classic_billing_fields( array $fields ): array {
		$autocomplete_on = ( 'yes' === (string) $this->plugin->get_setting( 'b2b_siren_autocomplete', 'no' ) );

		$fields['billing_certibill_customer_type'] = array(
			'type'     => 'select',
			'label'    => __( 'Customer type', 'certibill-for-factur-x-and-woocommerce' ),
			'required' => true,
			'priority' => 25,
			'default'  => 'individual',
			'class'    => array( 'form-row-wide', 'certibill-customer-type-field' ),
			'options'  => array(
				'individual' => __( 'Individual (B2C)', 'certibill-for-factur-x-and-woocommerce' ),
				'business'   => __( 'Business / Organization (B2B)', 'certibill-for-factur-x-and-woocommerce' ),
			),
		);

		$fields['billing_certibill_siren_siret'] = array(
			'type'              => 'text',
			'label'             => __( 'SIREN / SIRET number', 'certibill-for-factur-x-and-woocommerce' ),
			'placeholder'       => $autocomplete_on
				? __( '9-digit SIREN or 14-digit SIRET (auto-fills company)', 'certibill-for-factur-x-and-woocommerce' )
				: __( '9-digit SIREN or 14-digit SIRET', 'certibill-for-factur-x-and-woocommerce' ),
			'required'          => false,
			'priority'          => 26,
			'class'             => array( 'form-row-wide', 'certibill-b2b-only', 'certibill-siren-field' ),
			'custom_attributes' => array(
				'maxlength'    => '18',
				'autocomplete' => 'off',
				'inputmode'    => 'numeric',
			),
		);

		$fields['billing_certibill_vat_number'] = array(
			'type'              => 'text',
			'label'             => __( 'EU VAT number', 'certibill-for-factur-x-and-woocommerce' ),
			'placeholder'       => __( 'e.g. FRXX123456789', 'certibill-for-factur-x-and-woocommerce' ),
			'required'          => false,
			'priority'          => 28,
			'class'             => array( 'form-row-wide', 'certibill-b2b-only', 'certibill-vat-field' ),
			'custom_attributes' => array(
				'maxlength' => '20',
			),
		);

		if ( 'yes' === (string) $this->plugin->get_setting( 'b2b_show_routing_code', 'yes' ) ) {
			$fields['billing_certibill_routing_code'] = array(
				'type'              => 'text',
				'label'             => __( 'Service / Routing code (Chorus Pro / PDP)', 'certibill-for-factur-x-and-woocommerce' ),
				'placeholder'       => __( 'Optional buyer reference or department code (BT-10)', 'certibill-for-factur-x-and-woocommerce' ),
				'required'          => false,
				'priority'          => 29,
				'class'             => array( 'form-row-wide', 'certibill-b2b-only', 'certibill-routing-field' ),
				'custom_attributes' => array(
					'maxlength' => '64',
				),
			);
		}

		return $fields;
	}

	/**
	 * Validates Classic Checkout B2B inputs before order creation.
	 */
	public function validate_classic_checkout(): void {
		// WooCommerce already verified its checkout nonce before firing `woocommerce_checkout_process`.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$customer_type = isset( $_POST['billing_certibill_customer_type'] )
			? sanitize_key( (string) wp_unslash( $_POST['billing_certibill_customer_type'] ) )
			: 'individual';
		$raw_siren     = isset( $_POST['billing_certibill_siren_siret'] )
			? sanitize_text_field( (string) wp_unslash( $_POST['billing_certibill_siren_siret'] ) )
			: '';
		$raw_vat       = isset( $_POST['billing_certibill_vat_number'] )
			? sanitize_text_field( (string) wp_unslash( $_POST['billing_certibill_vat_number'] ) )
			: '';
		$company       = isset( $_POST['billing_company'] )
			? trim( sanitize_text_field( (string) wp_unslash( $_POST['billing_company'] ) ) )
			: '';
		$country       = isset( $_POST['billing_country'] )
			? strtoupper( sanitize_text_field( (string) wp_unslash( $_POST['billing_country'] ) ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( 'business' !== $customer_type ) {
			return;
		}

		if ( '' === $company ) {
			wc_add_notice( __( 'Please enter your company name for a business invoice.', 'certibill-for-factur-x-and-woocommerce' ), 'error' );
		}

		$digits        = preg_replace( '/\D+/', '', $raw_siren ) ?? '';
		$require_siren = ( 'yes' === (string) $this->plugin->get_setting( 'b2b_require_siren_for_b2b', 'yes' ) );

		if ( 'FR' === $country && $require_siren && '' === $digits ) {
			wc_add_notice( __( 'A valid 9-digit SIREN or 14-digit SIRET number is required for French business orders.', 'certibill-for-factur-x-and-woocommerce' ), 'error' );
		} elseif ( '' !== $digits ) {
			$valid_len = ( 9 === strlen( $digits ) && ComplianceValidator::is_valid_siren( $digits ) )
				|| ( 14 === strlen( $digits ) && ComplianceValidator::is_valid_siret( $digits ) );
			if ( ! $valid_len ) {
				wc_add_notice( __( 'The entered SIREN/SIRET number is invalid. Please check the 9 or 14 digits.', 'certibill-for-factur-x-and-woocommerce' ), 'error' );
			}
		}

		$clean_vat = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $raw_vat ) ?? '' );
		if ( '' !== $clean_vat ) {
			if ( ! ComplianceValidator::is_valid_eu_vat_format( $clean_vat ) ) {
				wc_add_notice( __( 'The entered EU VAT number format is invalid (e.g. FRXX123456789).', 'certibill-for-factur-x-and-woocommerce' ), 'error' );
			} else {
				/**
				 * Extension filter allowing custom live EU VAT validation (e.g. VIES) during checkout.
				 *
				 * @param bool|null $vies_valid Null if not checked, true if valid, false if rejected.
				 * @param string    $clean_vat  Sanitized EU VAT number.
				 * @param string    $country    Billing ISO country code.
				 * @param null      $order      Null during pre-order checkout validation.
				 */
				$vies_valid = apply_filters( 'certibill_validate_vat_number', null, $clean_vat, $country, null );
				if ( false === $vies_valid ) {
					wc_add_notice( __( 'Your EU VAT number could not be verified via the VAT registry.', 'certibill-for-factur-x-and-woocommerce' ), 'error' );
				}
			}
		}
	}

	/**
	 * Saves Classic Checkout B2B fields directly onto the HPOS order object.
	 *
	 * @param WC_Order             $order Order object being created.
	 * @param array<string, mixed> $data  Posted checkout data.
	 */
	public function save_classic_checkout_fields( WC_Order $order, array $data ): void {
		$this->order_meta->save_b2b_fields(
			$order,
			array(
				'customer_type' => $data['billing_certibill_customer_type'] ?? 'individual',
				'siren_siret'   => $data['billing_certibill_siren_siret'] ?? '',
				'vat_number'    => $data['billing_certibill_vat_number'] ?? '',
				'routing_code'  => $data['billing_certibill_routing_code'] ?? '',
			),
			false
		);
	}

	/**
	 * Registers B2B fields for WooCommerce Checkout Blocks via the Additional Checkout Fields API.
	 */
	public function register_blocks_checkout_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'certibill/customer-type',
				'label'    => __( 'Customer type', 'certibill-for-factur-x-and-woocommerce' ),
				'location' => 'address',
				'type'     => 'select',
				'required' => false,
				'options'  => array(
					array(
						'value' => 'individual',
						'label' => __( 'Individual (B2C)', 'certibill-for-factur-x-and-woocommerce' ),
					),
					array(
						'value' => 'business',
						'label' => __( 'Business / Organization (B2B)', 'certibill-for-factur-x-and-woocommerce' ),
					),
				),
			)
		);

		woocommerce_register_additional_checkout_field(
			array(
				'id'            => 'certibill/siren-siret',
				'label'         => __( 'SIREN / SIRET number (B2B)', 'certibill-for-factur-x-and-woocommerce' ),
				'optionalLabel' => __( 'SIREN / SIRET (B2B, optional)', 'certibill-for-factur-x-and-woocommerce' ),
				'location'      => 'address',
				'type'          => 'text',
				'required'      => false,
				'attributes'    => array(
					'maxLength'    => 18,
					'autocomplete' => 'off',
				),
			)
		);

		woocommerce_register_additional_checkout_field(
			array(
				'id'            => 'certibill/vat-number',
				'label'         => __( 'EU VAT number (B2B)', 'certibill-for-factur-x-and-woocommerce' ),
				'optionalLabel' => __( 'EU VAT number (optional)', 'certibill-for-factur-x-and-woocommerce' ),
				'location'      => 'address',
				'type'          => 'text',
				'required'      => false,
				'attributes'    => array(
					'maxLength' => 20,
				),
			)
		);

		if ( 'yes' === (string) $this->plugin->get_setting( 'b2b_show_routing_code', 'yes' ) ) {
			woocommerce_register_additional_checkout_field(
				array(
					'id'            => 'certibill/routing-code',
					'label'         => __( 'Service / Routing code (Chorus Pro / PDP)', 'certibill-for-factur-x-and-woocommerce' ),
					'optionalLabel' => __( 'Service / Routing code (optional)', 'certibill-for-factur-x-and-woocommerce' ),
					'location'      => 'address',
					'type'          => 'text',
					'required'      => false,
					'attributes'    => array(
						'maxLength' => 64,
					),
				)
			);
		}
	}

	/**
	 * Validates WooCommerce Blocks additional B2B checkout fields.
	 *
	 * @param WP_Error $errors      Validation error collector.
	 * @param string   $field_key   Registered field ID.
	 * @param mixed    $field_value Submitted field value.
	 */
	public function validate_blocks_additional_field( WP_Error $errors, string $field_key, mixed $field_value ): void {
		$value = trim( (string) $field_value );
		if ( '' === $value ) {
			return;
		}

		if ( 'certibill/siren-siret' === $field_key ) {
			$digits = preg_replace( '/\D+/', '', $value ) ?? '';
			$valid  = ( 9 === strlen( $digits ) && ComplianceValidator::is_valid_siren( $digits ) )
				|| ( 14 === strlen( $digits ) && ComplianceValidator::is_valid_siret( $digits ) );
			if ( ! $valid ) {
				$errors->add( 'certibill_invalid_siren', __( 'Please enter a valid 9-digit SIREN or 14-digit SIRET number.', 'certibill-for-factur-x-and-woocommerce' ) );
			}
		}

		if ( 'certibill/vat-number' === $field_key ) {
			$vat = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $value ) ?? '' );
			if ( ! ComplianceValidator::is_valid_eu_vat_format( $vat ) ) {
				$errors->add( 'certibill_invalid_vat', __( 'Please enter a valid EU VAT number (e.g. FRXX123456789).', 'certibill-for-factur-x-and-woocommerce' ) );
			}
		}
	}

	/**
	 * Synchronizes Checkout Blocks additional fields into canonical HPOS `_certibill_*` order metadata.
	 *
	 * @param WC_Order $order Order created by Store API.
	 */
	public function sync_blocks_fields_to_order_meta( WC_Order $order ): void {
		$customer_type = (string) $order->get_meta( '_wc_billing/certibill/customer-type', true );
		$siren_siret   = (string) $order->get_meta( '_wc_billing/certibill/siren-siret', true );
		$vat_number    = (string) $order->get_meta( '_wc_billing/certibill/vat-number', true );
		$routing_code  = (string) $order->get_meta( '_wc_billing/certibill/routing-code', true );

		if ( '' === $customer_type && '' === $siren_siret && '' === $vat_number && '' === $routing_code ) {
			return;
		}

		if ( '' === $customer_type ) {
			$customer_type = ( '' !== $siren_siret || '' !== $vat_number ) ? 'business' : 'individual';
		}

		$this->order_meta->save_b2b_fields(
			$order,
			array(
				'customer_type' => $customer_type,
				'siren_siret'   => $siren_siret,
				'vat_number'    => $vat_number,
				'routing_code'  => $routing_code,
			),
			true
		);
	}

	/**
	 * Enqueues B2B checkout JavaScript on the WooCommerce Checkout page (Classic + Blocks).
	 */
	public function enqueue_checkout_assets(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		wp_enqueue_script(
			'certibill-checkout-b2b',
			CERTIBILL_PLUGIN_URL . 'assets/js/checkout-b2b.js',
			array(),
			CERTIBILL_VERSION,
			true
		);

		wp_localize_script(
			'certibill-checkout-b2b',
			'certibillCheckout',
			array(
				'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
				'nonce'               => wp_create_nonce( CompanyLookupAjax::NONCE_ACTION ),
				'autocompleteEnabled' => ( 'yes' === (string) $this->plugin->get_setting( 'b2b_siren_autocomplete', 'no' ) ),
				'i18n'                => array(
					'searching'   => __( 'Looking up French company registry…', 'certibill-for-factur-x-and-woocommerce' ),
					'found'       => __( 'Company details auto-filled from official French registry.', 'certibill-for-factur-x-and-woocommerce' ),
					'closedWarn'  => __( 'Company found, but marked as ceased in the INSEE registry.', 'certibill-for-factur-x-and-woocommerce' ),
					'notFound'    => __( 'No company found for this SIREN/SIRET.', 'certibill-for-factur-x-and-woocommerce' ),
					'invalidLuhn' => __( 'Invalid SIREN/SIRET checksum (9 or 14 digits expected).', 'certibill-for-factur-x-and-woocommerce' ),
					'lookupError' => __( 'Unable to query company registry right now. You can fill fields manually.', 'certibill-for-factur-x-and-woocommerce' ),
				),
			)
		);

		$inline_css = '.certibill-b2b-hidden{display:none!important;}'
			. '.certibill-lookup-status{display:block;margin-top:6px;font-size:12px;line-height:1.4;}'
			. '.certibill-lookup-status--loading{color:#4b5563;}'
			. '.certibill-lookup-status--success{color:#0f766e;font-weight:600;}'
			. '.certibill-lookup-status--warning{color:#b45309;font-weight:600;}'
			. '.certibill-lookup-status--error{color:#b91c1c;}';

		wp_register_style( 'certibill-checkout-b2b-inline', false, array(), CERTIBILL_VERSION );
		wp_enqueue_style( 'certibill-checkout-b2b-inline' );
		wp_add_inline_style( 'certibill-checkout-b2b-inline', $inline_css );
	}

	/**
	 * Displays and allows editing of B2B Factur-X metadata on the WooCommerce Admin Order screen.
	 *
	 * @param WC_Order $order Order being viewed in admin.
	 */
	public function render_admin_order_b2b_fields( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$b2b = $this->order_meta->get_b2b_fields( $order );
		wp_nonce_field( 'certibill_save_order_b2b', 'certibill_order_b2b_nonce' );
		?>
		<div class="certibill-admin-order-b2b" style="margin-top:12px;padding-top:10px;border-top:1px solid #e2e8f0;">
			<h4 style="margin:0 0 8px;"><?php esc_html_e( 'Factur-X B2B Identification', 'certibill-for-factur-x-and-woocommerce' ); ?></h4>
			<p class="form-field form-field-wide">
				<label for="certibill_admin_customer_type"><?php esc_html_e( 'Customer type:', 'certibill-for-factur-x-and-woocommerce' ); ?></label>
				<select id="certibill_admin_customer_type" name="certibill_customer_type" class="short">
					<option value="individual" <?php selected( $b2b['customer_type'], 'individual' ); ?>><?php esc_html_e( 'Individual (B2C)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
					<option value="business" <?php selected( $b2b['customer_type'], 'business' ); ?>><?php esc_html_e( 'Business (B2B)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
				</select>
			</p>
			<p class="form-field form-field-wide">
				<label for="certibill_admin_siren_siret"><?php esc_html_e( 'SIREN / SIRET:', 'certibill-for-factur-x-and-woocommerce' ); ?></label>
				<input type="text" id="certibill_admin_siren_siret" name="certibill_siren_siret" value="<?php echo esc_attr( '' !== $b2b['siret'] ? $b2b['siret'] : $b2b['siren'] ); ?>" maxlength="18" class="short" />
			</p>
			<p class="form-field form-field-wide">
				<label for="certibill_admin_vat_number"><?php esc_html_e( 'EU VAT Number:', 'certibill-for-factur-x-and-woocommerce' ); ?></label>
				<input type="text" id="certibill_admin_vat_number" name="certibill_vat_number" value="<?php echo esc_attr( $b2b['vat_number'] ); ?>" maxlength="20" class="short" />
			</p>
			<p class="form-field form-field-wide">
				<label for="certibill_admin_routing_code"><?php esc_html_e( 'Routing / Service Code (BT-10):', 'certibill-for-factur-x-and-woocommerce' ); ?></label>
				<input type="text" id="certibill_admin_routing_code" name="certibill_routing_code" value="<?php echo esc_attr( $b2b['routing_code'] ); ?>" maxlength="64" class="short" />
			</p>
		</div>
		<?php
	}

	/**
	 * Saves B2B fields edited on the Admin Order screen using HPOS-safe CRUD.
	 *
	 * @param int            $order_id Order ID.
	 * @param WC_Order|mixed $order    Order object (in HPOS) or WP_Post (in legacy).
	 */
	public function save_admin_order_b2b_fields( int $order_id, mixed $order = null ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( ! isset( $_POST['certibill_order_b2b_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( (string) wp_unslash( $_POST['certibill_order_b2b_nonce'] ) ), 'certibill_save_order_b2b' ) ) {
			return;
		}

		$wc_order = ( $order instanceof WC_Order ) ? $order : wc_get_order( $order_id );
		if ( ! $wc_order instanceof WC_Order ) {
			return;
		}

		$this->order_meta->save_b2b_fields(
			$wc_order,
			array(
				'customer_type' => isset( $_POST['certibill_customer_type'] ) ? sanitize_key( (string) wp_unslash( $_POST['certibill_customer_type'] ) ) : 'individual',
				'siren_siret'   => isset( $_POST['certibill_siren_siret'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['certibill_siren_siret'] ) ) : '',
				'vat_number'    => isset( $_POST['certibill_vat_number'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['certibill_vat_number'] ) ) : '',
				'routing_code'  => isset( $_POST['certibill_routing_code'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['certibill_routing_code'] ) ) : '',
			),
			true
		);
	}
}
