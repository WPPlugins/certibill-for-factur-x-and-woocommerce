<?php
/**
 * CertiBill Admin Settings Page under WooCommerce.
 *
 * Provides 6 structured tabs:
 * 1. Company (Seller EN 16931 identity)
 * 2. Checkout B2B (B2B fields & opt-in SIREN auto-completion)
 * 3. Factur-X & Validation (Profile, numbering, triggers & paginated retroactive batch tool)
 * 4. Webhooks & API (Opt-in HMAC-SHA256 webhook config & live test sender)
 * 5. E-reporting (B2C / multi-VAT / OSS CSV & structured XML exporter)
 * 6. Support & Hooks (Included features, developer hooks reference & support link)
 *
 * @package CertiBill
 */

namespace CertiBill\Admin;

use CertiBill\Automation\EReportingExporter;
use CertiBill\Automation\WebhookDispatcher;
use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use CertiBill\Generator\ComplianceValidator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and persists CertiBill administration settings.
 */
final class AdminMenu {

	/**
	 * Admin submenu page slug under WooCommerce.
	 */
	public const PAGE_SLUG = 'certibill';

	/**
	 * Admin-post save settings action & nonce.
	 */
	public const SAVE_ACTION = 'certibill_save_settings';
	public const SAVE_NONCE  = 'certibill_save_settings_nonce';

	/**
	 * Plugin orchestrator.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Webhook dispatcher.
	 *
	 * @var WebhookDispatcher
	 */
	private WebhookDispatcher $webhooks;

	/**
	 * E-reporting exporter.
	 *
	 * @var EReportingExporter
	 */
	private EReportingExporter $ereporting;

	/**
	 * Constructor.
	 *
	 * @param Plugin             $plugin     Plugin orchestrator.
	 * @param WebhookDispatcher  $webhooks   Webhook dispatcher.
	 * @param EReportingExporter $ereporting E-reporting exporter.
	 */
	public function __construct(
		Plugin $plugin,
		WebhookDispatcher $webhooks,
		EReportingExporter $ereporting
	) {
		$this->plugin     = $plugin;
		$this->webhooks   = $webhooks;
		$this->ereporting = $ereporting;
	}

	/**
	 * Registers admin menu, save handler, and admin assets.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_submenu_page' ), 60 );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Registers the CertiBill submenu under WooCommerce.
	 */
	public function add_submenu_page(): void {
		add_submenu_page(
			'woocommerce',
			__( 'CertiBill', 'certibill-for-factur-x-and-woocommerce' ),
			__( 'CertiBill', 'certibill-for-factur-x-and-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueues admin CSS and JS strictly on CertiBill settings and WooCommerce order screens.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = $screen ? $screen->id : '';

		$is_plugin_page = str_contains( $hook_suffix, self::PAGE_SLUG ) || str_contains( $screen_id, self::PAGE_SLUG );
		$is_order_page  = in_array( $screen_id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );

		if ( ! $is_plugin_page && ! $is_order_page ) {
			return;
		}

		wp_enqueue_style(
			'certibill-admin-style',
			CERTIBILL_PLUGIN_URL . 'assets/css/admin-style.css',
			array(),
			CERTIBILL_VERSION
		);

		if ( $is_plugin_page ) {
			wp_enqueue_script(
				'certibill-admin-batch',
				CERTIBILL_PLUGIN_URL . 'assets/js/admin-batch.js',
				array(),
				CERTIBILL_VERSION,
				true
			);

			wp_localize_script(
				'certibill-admin-batch',
				'certibillAdmin',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'certibill_admin_nonce' ),
					'i18n'    => array(
						'batchStarting'  => __( 'Scanning matching WooCommerce orders…', 'certibill-for-factur-x-and-woocommerce' ),
						'batchNoOrders'  => __( 'No orders matched the selected date range and status filters.', 'certibill-for-factur-x-and-woocommerce' ),
						'batchComplete'  => __( 'Batch processing finished.', 'certibill-for-factur-x-and-woocommerce' ),
						'batchCancelled' => __( 'Batch cancelled by user.', 'certibill-for-factur-x-and-woocommerce' ),
						'batchError'     => __( 'An unexpected AJAX error occurred during batch processing.', 'certibill-for-factur-x-and-woocommerce' ),
						'webhookSending' => __( 'Sending signed test webhook…', 'certibill-for-factur-x-and-woocommerce' ),
						'webhookError'   => __( 'Webhook test request failed.', 'certibill-for-factur-x-and-woocommerce' ),
						'copied'         => __( 'Copied!', 'certibill-for-factur-x-and-woocommerce' ),
						'sirenValid'     => __( 'Valid 9-digit SIREN (Luhn OK)', 'certibill-for-factur-x-and-woocommerce' ),
						'sirenInvalid'   => __( 'Invalid SIREN checksum (expected 9 digits passing Luhn)', 'certibill-for-factur-x-and-woocommerce' ),
					),
				)
			);
		}
	}

	/**
	 * Returns the ordered list of settings tabs.
	 *
	 * @return array<string, string>
	 */
	private function get_tabs(): array {
		$tabs = array(
			'company'    => __( 'Company', 'certibill-for-factur-x-and-woocommerce' ),
			'checkout'   => __( 'Checkout B2B', 'certibill-for-factur-x-and-woocommerce' ),
			'facturx'    => __( 'Factur-X & Validation', 'certibill-for-factur-x-and-woocommerce' ),
			'webhooks'   => __( 'Webhooks & API', 'certibill-for-factur-x-and-woocommerce' ),
			'ereporting' => __( 'E-reporting', 'certibill-for-factur-x-and-woocommerce' ),
			'support'    => __( 'Support & Hooks', 'certibill-for-factur-x-and-woocommerce' ),
		);

		/**
		 * Allows developers to register additional settings tabs.
		 *
		 * @param array<string, string> $tabs Tab slug => label map.
		 */
		return (array) apply_filters( 'certibill_admin_tabs', $tabs );
	}

	/**
	 * Handles saving settings for the submitted tab with strict capability, nonce & sanitization checks.
	 */
	public function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to modify CertiBill settings.', 'certibill-for-factur-x-and-woocommerce' ), 403 );
		}

		check_admin_referer( self::SAVE_NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified via check_admin_referer() above.
		$tab = isset( $_POST['certibill_tab'] ) ? sanitize_key( (string) wp_unslash( $_POST['certibill_tab'] ) ) : 'company';
		$raw = ( isset( $_POST['certibill'] ) && is_array( $_POST['certibill'] ) )
			? map_deep( wp_unslash( $_POST['certibill'] ), 'sanitize_textarea_field' )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$allowed_tabs = array( 'company', 'checkout', 'facturx', 'webhooks' );
		if ( ! in_array( $tab, $allowed_tabs, true ) ) {
			$tab = 'company';
		}

		$settings = $this->plugin->get_settings();

		switch ( $tab ) {
			case 'company':
				$settings['seller_name']              = sanitize_text_field( (string) ( $raw['seller_name'] ?? '' ) );
				$settings['seller_legal_form']        = sanitize_text_field( (string) ( $raw['seller_legal_form'] ?? '' ) );
				$settings['seller_capital']           = sanitize_text_field( (string) ( $raw['seller_capital'] ?? '' ) );
				$settings['seller_rcs']               = sanitize_text_field( (string) ( $raw['seller_rcs'] ?? '' ) );
				$settings['seller_siren']             = preg_replace( '/\D+/', '', (string) ( $raw['seller_siren'] ?? '' ) ) ?? '';
				$settings['seller_siret']             = preg_replace( '/\D+/', '', (string) ( $raw['seller_siret'] ?? '' ) ) ?? '';
				$settings['seller_vat_number']        = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $raw['seller_vat_number'] ?? '' ) ) ?? '' );
				$settings['seller_vat_exempt']        = ! empty( $raw['seller_vat_exempt'] ) ? 'yes' : 'no';
				$settings['seller_vat_exempt_reason'] = sanitize_text_field( (string) ( $raw['seller_vat_exempt_reason'] ?? '' ) );
				$settings['seller_address_1']         = sanitize_text_field( (string) ( $raw['seller_address_1'] ?? '' ) );
				$settings['seller_address_2']         = sanitize_text_field( (string) ( $raw['seller_address_2'] ?? '' ) );
				$settings['seller_postcode']          = sanitize_text_field( (string) ( $raw['seller_postcode'] ?? '' ) );
				$settings['seller_city']              = sanitize_text_field( (string) ( $raw['seller_city'] ?? '' ) );
				$country                              = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) ( $raw['seller_country'] ?? 'FR' ) ) ?? 'FR', 0, 2 ) );
				$settings['seller_country']           = '' !== $country ? $country : 'FR';
				$settings['seller_email']             = sanitize_email( (string) ( $raw['seller_email'] ?? '' ) );
				$settings['seller_phone']             = sanitize_text_field( (string) ( $raw['seller_phone'] ?? '' ) );
				$settings['seller_iban']              = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $raw['seller_iban'] ?? '' ) ) ?? '' );
				$settings['seller_bic']               = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $raw['seller_bic'] ?? '' ) ) ?? '' );

				if ( '' === $settings['seller_siren'] && 14 === strlen( $settings['seller_siret'] ) ) {
					$settings['seller_siren'] = substr( $settings['seller_siret'], 0, 9 );
				}
				if ( 'yes' === $settings['seller_vat_exempt'] && '' === $settings['seller_vat_exempt_reason'] ) {
					$settings['seller_vat_exempt_reason'] = Plugin::get_default_vat_exempt_reason();
				}
				break;

			case 'checkout':
				$settings['b2b_enabled']               = ! empty( $raw['b2b_enabled'] ) ? 'yes' : 'no';
				$settings['b2b_siren_autocomplete']    = ! empty( $raw['b2b_siren_autocomplete'] ) ? 'yes' : 'no';
				$settings['b2b_require_siren_for_b2b'] = ! empty( $raw['b2b_require_siren_for_b2b'] ) ? 'yes' : 'no';
				$settings['b2b_show_routing_code']     = ! empty( $raw['b2b_show_routing_code'] ) ? 'yes' : 'no';
				break;

			case 'facturx':
				$profile                                = strtoupper( sanitize_text_field( (string) ( $raw['facturx_profile'] ?? 'EN16931' ) ) );
				$settings['facturx_profile']            = in_array( $profile, array( 'EN16931', 'BASIC' ), true ) ? $profile : 'EN16931';
				$raw_statuses                           = isset( $raw['auto_generate_statuses'] ) && is_array( $raw['auto_generate_statuses'] ) ? $raw['auto_generate_statuses'] : array();
				$settings['auto_generate_statuses']     = array_values( array_filter( array_map( 'sanitize_key', $raw_statuses ) ) );
				$settings['auto_generate_credit_notes'] = ! empty( $raw['auto_generate_credit_notes'] ) ? 'yes' : 'no';
				$settings['attach_pdf_to_emails']       = ! empty( $raw['attach_pdf_to_emails'] ) ? 'yes' : 'no';
				$settings['block_non_compliant']        = ! empty( $raw['block_non_compliant'] ) ? 'yes' : 'no';
				$inv_prefix                             = strtoupper( preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) ( $raw['invoice_prefix'] ?? 'FA' ) ) ?? 'FA' );
				$cn_prefix                              = strtoupper( preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) ( $raw['credit_note_prefix'] ?? 'AV' ) ) ?? 'AV' );
				$settings['invoice_prefix']             = '' !== $inv_prefix ? $inv_prefix : 'FA';
				$settings['credit_note_prefix']         = '' !== $cn_prefix ? $cn_prefix : 'AV';
				$settings['number_padding']             = max( 3, min( 10, absint( $raw['number_padding'] ?? 5 ) ) );
				$settings['invoice_next_number']        = max( 1, absint( $raw['invoice_next_number'] ?? 1 ) );
				$settings['credit_note_next_number']    = max( 1, absint( $raw['credit_note_next_number'] ?? 1 ) );
				$settings['payment_due_days']           = min( 365, absint( $raw['payment_due_days'] ?? 0 ) );
				$settings['payment_terms_text']         = sanitize_textarea_field( (string) ( $raw['payment_terms_text'] ?? '' ) );
				$settings['footer_legal_notice']        = sanitize_textarea_field( (string) ( $raw['footer_legal_notice'] ?? '' ) );
				$settings['delete_data_on_uninstall']   = ! empty( $raw['delete_data_on_uninstall'] ) ? 'yes' : 'no';
				break;

			case 'webhooks':
				$settings['webhook_enabled']        = ! empty( $raw['webhook_enabled'] ) ? 'yes' : 'no';
				$settings['webhook_url']            = esc_url_raw( trim( (string) ( $raw['webhook_url'] ?? '' ) ) );
				$settings['webhook_secret']         = sanitize_text_field( (string) ( $raw['webhook_secret'] ?? '' ) );
				$settings['webhook_include_base64'] = ! empty( $raw['webhook_include_base64'] ) ? 'yes' : 'no';
				$allowed_events                     = array( 'invoice.generated', 'credit_note.generated' );
				$raw_events                         = isset( $raw['webhook_events'] ) && is_array( $raw['webhook_events'] ) ? $raw['webhook_events'] : array();
				$settings['webhook_events']         = array_values( array_intersect( $allowed_events, array_map( 'sanitize_text_field', $raw_events ) ) );
				break;
		}

		/**
		 * Allows developers to review or filter the sanitized settings array before persistence.
		 *
		 * @param array<string, mixed> $settings Sanitized settings array.
		 * @param string               $tab      Saved tab slug.
		 */
		$settings = (array) apply_filters( 'certibill_sanitize_settings', $settings, $tab );

		update_option( Plugin::SETTINGS_OPTION, $settings, false );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::PAGE_SLUG,
					'tab'     => $tab,
					'updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Renders the full CertiBill settings interface.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Access denied.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		$tabs = $this->get_tabs();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only tab navigation query parameter.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'company';
		$updated    = isset( $_GET['updated'] ) && '1' === sanitize_key( (string) wp_unslash( $_GET['updated'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! array_key_exists( $active_tab, $tabs ) ) {
			$active_tab = 'company';
		}

		$settings = $this->plugin->get_settings();
		?>
		<div class="wrap certibill-admin-wrap">
			<div class="certibill-header">
				<div class="certibill-header__brand">
					<h1 class="certibill-header__title">
						<?php esc_html_e( 'CertiBill', 'certibill-for-factur-x-and-woocommerce' ); ?>
						<span class="certibill-version-pill">v<?php echo esc_html( CERTIBILL_VERSION ); ?></span>
						<span class="certibill-status-pill"><?php esc_html_e( 'EN 16931 / Factur-X', 'certibill-for-factur-x-and-woocommerce' ); ?></span>
					</h1>
					<p class="certibill-header__subtitle">
						<?php esc_html_e( 'Factur-X PDF/A-3 + CII XML e-Invoicing (2026/2027), B2B SIREN Checkout, Signed Webhooks & B2C CSV/XML E-Reporting for WooCommerce.', 'certibill-for-factur-x-and-woocommerce' ); ?>
					</p>
				</div>
				<div class="certibill-header__status">
					<?php $this->render_seller_readiness_pill( $settings ); ?>
				</div>
			</div>

			<?php if ( $updated ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'CertiBill settings saved successfully.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>
				</div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper certibill-nav-tabs" aria-label="<?php esc_attr_e( 'CertiBill Settings Tabs', 'certibill-for-factur-x-and-woocommerce' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<?php
					$tab_url = add_query_arg(
						array(
							'page' => self::PAGE_SLUG,
							'tab'  => $slug,
						),
						admin_url( 'admin.php' )
					);
					$classes = 'nav-tab' . ( $active_tab === $slug ? ' nav-tab-active' : '' );
					?>
					<a href="<?php echo esc_url( $tab_url ); ?>" class="<?php echo esc_attr( $classes ); ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="certibill-tab-content">
				<?php
				switch ( $active_tab ) {
					case 'company':
						$this->render_company_tab( $settings );
						break;
					case 'checkout':
						$this->render_checkout_tab( $settings );
						break;
					case 'facturx':
						$this->render_facturx_tab( $settings );
						break;
					case 'webhooks':
						$this->render_webhooks_tab( $settings );
						break;
					case 'ereporting':
						$this->render_ereporting_tab();
						break;
					case 'support':
						$this->render_support_tab();
						break;
					default:
						/**
						 * Allows developers to render custom tabs registered via `certibill_admin_tabs`.
						 *
						 * @param array<string, mixed> $settings Current settings.
						 */
						do_action( 'certibill_render_admin_tab_' . $active_tab, $settings );
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders a concise Seller EN 16931 configuration readiness indicator in the header.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 */
	private function render_seller_readiness_pill( array $settings ): void {
		$siren   = preg_replace( '/\D+/', '', (string) ( $settings['seller_siren'] ?? '' ) ) ?? '';
		$country = strtoupper( (string) ( $settings['seller_country'] ?? 'FR' ) );
		$ready   = '' !== trim( (string) ( $settings['seller_name'] ?? '' ) )
			&& '' !== trim( (string) ( $settings['seller_address_1'] ?? '' ) )
			&& '' !== trim( (string) ( $settings['seller_postcode'] ?? '' ) )
			&& '' !== trim( (string) ( $settings['seller_city'] ?? '' ) )
			&& ( 'FR' !== $country || ComplianceValidator::is_valid_siren( $siren ) );

		if ( $ready ) {
			echo '<span class="certibill-badge certibill-badge--compliant">' . esc_html__( 'Seller Profile Ready (EN 16931)', 'certibill-for-factur-x-and-woocommerce' ) . '</span>';
		} else {
			echo '<span class="certibill-badge certibill-badge--error">' . esc_html__( 'Incomplete Seller Profile', 'certibill-for-factur-x-and-woocommerce' ) . '</span>';
		}
	}

	/**
	 * Tab 1: Company (Seller EN 16931 Legal Identity).
	 *
	 * @param array<string, mixed> $settings Current settings.
	 */
	private function render_company_tab( array $settings ): void {
		$default_exempt_reason = Plugin::get_default_vat_exempt_reason();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="certibill-card">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
			<input type="hidden" name="certibill_tab" value="company" />
			<?php wp_nonce_field( self::SAVE_NONCE ); ?>

			<h2><?php esc_html_e( 'Seller Legal Identity (EN 16931 / BG-4)', 'certibill-for-factur-x-and-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'These mandatory details are embedded in every Factur-X CII XML and PDF/A-3b document.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="certibill_seller_name"><?php esc_html_e( 'Legal Company Name (BT-27)', 'certibill-for-factur-x-and-woocommerce' ); ?> *</label></th>
					<td><input type="text" id="certibill_seller_name" name="certibill[seller_name]" value="<?php echo esc_attr( (string) $settings['seller_name'] ); ?>" class="regular-text" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_seller_siren"><?php esc_html_e( 'SIREN (9 digits, BT-30)', 'certibill-for-factur-x-and-woocommerce' ); ?> *</label></th>
					<td>
						<input type="text" id="certibill_seller_siren" name="certibill[seller_siren]" value="<?php echo esc_attr( (string) $settings['seller_siren'] ); ?>" class="regular-text" maxlength="12" placeholder="552032534" />
						<button type="button" class="button button-secondary" id="certibill-compute-vat-btn"><?php esc_html_e( 'Compute French VAT', 'certibill-for-factur-x-and-woocommerce' ); ?></button>
						<p class="description" id="certibill-siren-feedback"><?php esc_html_e( 'Validated using the official Luhn algorithm. Mandatory for French e-invoicing.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_seller_siret"><?php esc_html_e( 'SIRET (14 digits, optional)', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td><input type="text" id="certibill_seller_siret" name="certibill[seller_siret]" value="<?php echo esc_attr( (string) $settings['seller_siret'] ); ?>" class="regular-text" maxlength="18" placeholder="55203253400646" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_seller_vat_number"><?php esc_html_e( 'EU VAT Number (BT-31)', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<input type="text" id="certibill_seller_vat_number" name="certibill[seller_vat_number]" value="<?php echo esc_attr( (string) $settings['seller_vat_number'] ); ?>" class="regular-text" placeholder="FRXX123456789" />
						<p class="description"><?php esc_html_e( 'Required when charging VAT. Leave empty only if you operate under a VAT exemption regime.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'VAT Exemption (Franchise en base)', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[seller_vat_exempt]" value="1" <?php checked( $settings['seller_vat_exempt'], 'yes' ); ?> />
							<?php esc_html_e( 'Company is VAT-exempt (e.g. Micro-entreprise / Art. 293 B CGI)', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
						<div style="margin-top:8px;">
							<input type="text" name="certibill[seller_vat_exempt_reason]" value="<?php echo esc_attr( (string) $settings['seller_vat_exempt_reason'] ); ?>" class="large-text" placeholder="<?php echo esc_attr( $default_exempt_reason ); ?>" />
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_seller_legal_form"><?php esc_html_e( 'Legal Form, Capital & RCS', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<div class="certibill-inline-grid">
							<input type="text" id="certibill_seller_legal_form" name="certibill[seller_legal_form]" value="<?php echo esc_attr( (string) $settings['seller_legal_form'] ); ?>" placeholder="<?php esc_attr_e( 'SAS, SARL, EI…', 'certibill-for-factur-x-and-woocommerce' ); ?>" />
							<input type="text" name="certibill[seller_capital]" value="<?php echo esc_attr( (string) $settings['seller_capital'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. 10 000 €', 'certibill-for-factur-x-and-woocommerce' ); ?>" />
							<input type="text" name="certibill[seller_rcs]" value="<?php echo esc_attr( (string) $settings['seller_rcs'] ); ?>" placeholder="<?php esc_attr_e( 'RCS Paris B 123 456 789', 'certibill-for-factur-x-and-woocommerce' ); ?>" />
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_seller_address_1"><?php esc_html_e( 'Postal Address (BT-35..BT-40)', 'certibill-for-factur-x-and-woocommerce' ); ?> *</label></th>
					<td>
						<input type="text" id="certibill_seller_address_1" name="certibill[seller_address_1]" value="<?php echo esc_attr( (string) $settings['seller_address_1'] ); ?>" class="large-text" placeholder="<?php esc_attr_e( 'Street address', 'certibill-for-factur-x-and-woocommerce' ); ?>" required />
						<input type="text" name="certibill[seller_address_2]" value="<?php echo esc_attr( (string) $settings['seller_address_2'] ); ?>" class="large-text" style="margin-top:6px;" placeholder="<?php esc_attr_e( 'Building, suite, floor (optional)', 'certibill-for-factur-x-and-woocommerce' ); ?>" />
						<div class="certibill-inline-grid" style="margin-top:6px;">
							<input type="text" name="certibill[seller_postcode]" value="<?php echo esc_attr( (string) $settings['seller_postcode'] ); ?>" placeholder="<?php esc_attr_e( 'Postcode', 'certibill-for-factur-x-and-woocommerce' ); ?>" required />
							<input type="text" name="certibill[seller_city]" value="<?php echo esc_attr( (string) $settings['seller_city'] ); ?>" placeholder="<?php esc_attr_e( 'City', 'certibill-for-factur-x-and-woocommerce' ); ?>" required />
							<input type="text" name="certibill[seller_country]" value="<?php echo esc_attr( (string) $settings['seller_country'] ); ?>" maxlength="2" placeholder="FR" required />
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_seller_email"><?php esc_html_e( 'Electronic Address & Phone', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<div class="certibill-inline-grid">
							<input type="email" id="certibill_seller_email" name="certibill[seller_email]" value="<?php echo esc_attr( (string) $settings['seller_email'] ); ?>" placeholder="facturation@entreprise.fr" />
							<input type="text" name="certibill[seller_phone]" value="<?php echo esc_attr( (string) $settings['seller_phone'] ); ?>" placeholder="+33 1 23 45 67 89" />
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_seller_iban"><?php esc_html_e( 'Bank Details (IBAN / BIC)', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<div class="certibill-inline-grid">
							<input type="text" id="certibill_seller_iban" name="certibill[seller_iban]" value="<?php echo esc_attr( (string) $settings['seller_iban'] ); ?>" placeholder="FR76 XXXX XXXX XXXX XXXX XXXX XXX" />
							<input type="text" name="certibill[seller_bic]" value="<?php echo esc_attr( (string) $settings['seller_bic'] ); ?>" placeholder="BNPAFRPPXXX" />
						</div>
						<p class="description"><?php esc_html_e( 'Embedded in CII PayeePartyCreditorFinancialAccount and printed on invoices.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Company Settings', 'certibill-for-factur-x-and-woocommerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Tab 2: Checkout B2B settings.
	 *
	 * @param array<string, mixed> $settings Current settings.
	 */
	private function render_checkout_tab( array $settings ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="certibill-card">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
			<input type="hidden" name="certibill_tab" value="checkout" />
			<?php wp_nonce_field( self::SAVE_NONCE ); ?>

			<h2><?php esc_html_e( 'Smart B2B Checkout (Classic & WooCommerce Blocks)', 'certibill-for-factur-x-and-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Collect legal B2B identifiers required by the 2026/2027 French & European e-invoicing reform without friction.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable B2B Checkout Fields', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[b2b_enabled]" value="1" <?php checked( $settings['b2b_enabled'], 'yes' ); ?> />
							<?php esc_html_e( 'Add Customer Type (Individual / Business), SIREN/SIRET, and EU VAT Number fields to WooCommerce Checkout (Classic + Blocks).', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'SIREN / SIRET Auto-Completion (Optional External API)', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[b2b_siren_autocomplete]" value="1" <?php checked( $settings['b2b_siren_autocomplete'], 'yes' ); ?> />
							<?php esc_html_e( 'Opt in to external company lookup via the official French public API (recherche-entreprises.api.gouv.fr) to auto-fill legal name, address, and French VAT number.', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Disabled by default. When explicitly enabled, only the numeric 9-digit SIREN or 14-digit SIRET typed at checkout is sent to recherche-entreprises.api.gouv.fr (DINUM / INSEE). Responses are cached for 24 hours and rate-limited per IP.', 'certibill-for-factur-x-and-woocommerce' ); ?>
							<br />
							<a href="https://recherche-entreprises.api.gouv.fr/docs/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'API Documentation', 'certibill-for-factur-x-and-woocommerce' ); ?></a> ·
							<a href="https://www.data.gouv.fr/fr/terms/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Use', 'certibill-for-factur-x-and-woocommerce' ); ?></a> ·
							<a href="https://www.data.gouv.fr/fr/suivi/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'certibill-for-factur-x-and-woocommerce' ); ?></a>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Mandatory SIREN for French B2B', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[b2b_require_siren_for_b2b]" value="1" <?php checked( $settings['b2b_require_siren_for_b2b'], 'yes' ); ?> />
							<?php esc_html_e( 'Require a valid Luhn-checked 9-digit SIREN or 14-digit SIRET when a French buyer selects "Business".', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Chorus Pro / PDP Routing Code', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[b2b_show_routing_code]" value="1" <?php checked( $settings['b2b_show_routing_code'], 'yes' ); ?> />
							<?php esc_html_e( 'Display an optional "Service / Routing Code" field mapped to EN 16931 BuyerReference (BT-10).', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Checkout Settings', 'certibill-for-factur-x-and-woocommerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Tab 3: Factur-X Generation, Numbering, Compliance Validation & Retroactive Batch Tool.
	 *
	 * @param array<string, mixed> $settings Current settings.
	 */
	private function render_facturx_tab( array $settings ): void {
		$wc_statuses       = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array(
			'wc-processing' => __( 'Processing', 'certibill-for-factur-x-and-woocommerce' ),
			'wc-completed'  => __( 'Completed', 'certibill-for-factur-x-and-woocommerce' ),
		);
		$selected_statuses = (array) $settings['auto_generate_statuses'];
		$inv_counter       = $this->plugin->order_meta()->get_current_counter( OrderMeta::TYPE_INVOICE );
		$cn_counter        = $this->plugin->order_meta()->get_current_counter( OrderMeta::TYPE_CREDIT_NOTE );
		$default_terms     = Plugin::get_default_payment_terms_text();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="certibill-card">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
			<input type="hidden" name="certibill_tab" value="facturx" />
			<?php wp_nonce_field( self::SAVE_NONCE ); ?>

			<h2><?php esc_html_e( 'Factur-X Generation & Sequential Numbering', 'certibill-for-factur-x-and-woocommerce' ); ?></h2>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="certibill_profile"><?php esc_html_e( 'Factur-X Profile', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<select id="certibill_profile" name="certibill[facturx_profile]">
							<option value="EN16931" <?php selected( $settings['facturx_profile'], 'EN16931' ); ?>><?php esc_html_e( 'EN 16931 (COMFORT — Recommended for 2026/2027)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
							<option value="BASIC" <?php selected( $settings['facturx_profile'], 'BASIC' ); ?>><?php esc_html_e( 'BASIC (Simplified EN 16931 subset)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Auto-Generate Invoices On Status', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<fieldset>
							<?php foreach ( $wc_statuses as $status_key => $status_label ) : ?>
								<?php $clean = str_replace( 'wc-', '', $status_key ); ?>
								<label style="display:inline-block;margin-right:14px;margin-bottom:4px;">
									<input type="checkbox" name="certibill[auto_generate_statuses][]" value="<?php echo esc_attr( $clean ); ?>" <?php checked( in_array( $clean, $selected_statuses, true ) ); ?> />
									<?php echo esc_html( $status_label ); ?>
								</label>
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Credit Notes & Emails', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<p>
							<label>
								<input type="checkbox" name="certibill[auto_generate_credit_notes]" value="1" <?php checked( $settings['auto_generate_credit_notes'], 'yes' ); ?> />
								<?php esc_html_e( 'Automatically generate Factur-X Credit Notes (CII TypeCode 381) when a WooCommerce refund is created.', 'certibill-for-factur-x-and-woocommerce' ); ?>
							</label>
						</p>
						<p>
							<label>
								<input type="checkbox" name="certibill[attach_pdf_to_emails]" value="1" <?php checked( $settings['attach_pdf_to_emails'], 'yes' ); ?> />
								<?php esc_html_e( 'Attach the hybrid Factur-X PDF/A-3 document to WooCommerce customer order & refund emails.', 'certibill-for-factur-x-and-woocommerce' ); ?>
							</label>
						</p>
						<p>
							<label>
								<input type="checkbox" name="certibill[block_non_compliant]" value="1" <?php checked( $settings['block_non_compliant'], 'yes' ); ?> />
								<?php esc_html_e( 'Block generation when EN 16931 Compliance Validator reports blocking errors (recommended).', 'certibill-for-factur-x-and-woocommerce' ); ?>
							</label>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Immutable Sequential Numbering', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<div class="certibill-inline-grid">
							<div>
								<label for="certibill_inv_prefix"><strong><?php esc_html_e( 'Invoice Prefix (380)', 'certibill-for-factur-x-and-woocommerce' ); ?></strong></label><br />
								<input type="text" id="certibill_inv_prefix" name="certibill[invoice_prefix]" value="<?php echo esc_attr( (string) $settings['invoice_prefix'] ); ?>" maxlength="12" />
								<p class="description">
									<?php
									printf(
										/* translators: 1: current year, 2: current sequence count. */
										esc_html__( '%1$s counter: %2$d', 'certibill-for-factur-x-and-woocommerce' ),
										esc_html( gmdate( 'Y' ) ),
										(int) $inv_counter
									);
									?>
								</p>
							</div>
							<div>
								<label for="certibill_cn_prefix"><strong><?php esc_html_e( 'Credit Note Prefix (381)', 'certibill-for-factur-x-and-woocommerce' ); ?></strong></label><br />
								<input type="text" id="certibill_cn_prefix" name="certibill[credit_note_prefix]" value="<?php echo esc_attr( (string) $settings['credit_note_prefix'] ); ?>" maxlength="12" />
								<p class="description">
									<?php
									printf(
										/* translators: 1: current year, 2: current credit note sequence count. */
										esc_html__( '%1$s counter: %2$d', 'certibill-for-factur-x-and-woocommerce' ),
										esc_html( gmdate( 'Y' ) ),
										(int) $cn_counter
									);
									?>
								</p>
							</div>
							<div>
								<label for="certibill_padding"><strong><?php esc_html_e( 'Zero Padding', 'certibill-for-factur-x-and-woocommerce' ); ?></strong></label><br />
								<input type="number" id="certibill_padding" name="certibill[number_padding]" value="<?php echo esc_attr( (string) $settings['number_padding'] ); ?>" min="3" max="10" style="width:80px;" />
								<p class="description"><?php esc_html_e( 'e.g. FA-2026-00001', 'certibill-for-factur-x-and-woocommerce' ); ?></p>
							</div>
						</div>
						<div class="certibill-inline-grid" style="margin-top:8px;">
							<div>
								<label for="certibill_inv_next"><?php esc_html_e( 'Minimum Next Invoice #', 'certibill-for-factur-x-and-woocommerce' ); ?></label><br />
								<input type="number" id="certibill_inv_next" name="certibill[invoice_next_number]" value="<?php echo esc_attr( (string) $settings['invoice_next_number'] ); ?>" min="1" style="width:110px;" />
							</div>
							<div>
								<label for="certibill_cn_next"><?php esc_html_e( 'Minimum Next Credit Note #', 'certibill-for-factur-x-and-woocommerce' ); ?></label><br />
								<input type="number" id="certibill_cn_next" name="certibill[credit_note_next_number]" value="<?php echo esc_attr( (string) $settings['credit_note_next_number'] ); ?>" min="1" style="width:110px;" />
							</div>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_due_days"><?php esc_html_e( 'Payment Due Days & Legal Terms', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<input type="number" id="certibill_due_days" name="certibill[payment_due_days]" value="<?php echo esc_attr( (string) $settings['payment_due_days'] ); ?>" min="0" max="365" style="width:90px;" />
						<span class="description"><?php esc_html_e( 'days after issue date (0 = payable upon receipt).', 'certibill-for-factur-x-and-woocommerce' ); ?></span>
						<textarea name="certibill[payment_terms_text]" rows="3" class="large-text" style="margin-top:8px;" placeholder="<?php echo esc_attr( $default_terms ); ?>"><?php echo esc_textarea( (string) $settings['payment_terms_text'] ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_footer_notice"><?php esc_html_e( 'Additional Legal Footer Notice', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<textarea id="certibill_footer_notice" name="certibill[footer_legal_notice]" rows="2" class="large-text"><?php echo esc_textarea( (string) $settings['footer_legal_notice'] ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Uninstall Data Cleanup', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[delete_data_on_uninstall]" value="1" <?php checked( $settings['delete_data_on_uninstall'], 'yes' ); ?> />
							<?php esc_html_e( 'Delete plugin options and transients when uninstalling CertiBill (invoice PDF/XML files and legal order metadata are preserved by default unless removed manually).', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Factur-X Settings', 'certibill-for-factur-x-and-woocommerce' ) ); ?>
		</form>

		<!-- Retroactive AJAX Batch Audit & Generation Panel -->
		<div class="certibill-card certibill-batch-panel" id="certibill-batch-panel">
			<h2><?php esc_html_e( 'Retroactive Batch Audit & Factur-X Generation', 'certibill-for-factur-x-and-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Audit past WooCommerce orders for EN 16931 readiness or retroactively generate missing Factur-X PDF/A-3 + XML documents in paginated AJAX batches.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>

			<div class="certibill-batch-controls">
				<label>
					<span><?php esc_html_e( 'Action', 'certibill-for-factur-x-and-woocommerce' ); ?></span>
					<select id="certibill-batch-mode">
						<option value="audit"><?php esc_html_e( 'Compliance Audit Only (EN 16931)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
						<option value="generate"><?php esc_html_e( 'Audit & Generate Factur-X PDF/XML', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
					</select>
				</label>
				<label>
					<span><?php esc_html_e( 'From Date', 'certibill-for-factur-x-and-woocommerce' ); ?></span>
					<input type="date" id="certibill-batch-start" value="<?php echo esc_attr( gmdate( 'Y-m-01' ) ); ?>" />
				</label>
				<label>
					<span><?php esc_html_e( 'To Date', 'certibill-for-factur-x-and-woocommerce' ); ?></span>
					<input type="date" id="certibill-batch-end" value="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>" />
				</label>
				<label>
					<span><?php esc_html_e( 'Order Status', 'certibill-for-factur-x-and-woocommerce' ); ?></span>
					<select id="certibill-batch-status">
						<option value="completed,processing"><?php esc_html_e( 'Completed & Processing', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
						<option value="completed"><?php esc_html_e( 'Completed only', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
						<option value="processing"><?php esc_html_e( 'Processing only', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
						<option value="all"><?php esc_html_e( 'All paid/active statuses', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
					</select>
				</label>
				<label class="certibill-batch-checkbox">
					<input type="checkbox" id="certibill-batch-skip-existing" checked />
					<?php esc_html_e( 'Skip orders already invoiced', 'certibill-for-factur-x-and-woocommerce' ); ?>
				</label>
			</div>

			<div class="certibill-batch-actions">
				<button type="button" class="button button-primary" id="certibill-batch-start-btn"><?php esc_html_e( 'Start Batch Processing', 'certibill-for-factur-x-and-woocommerce' ); ?></button>
				<button type="button" class="button button-secondary" id="certibill-batch-cancel-btn" hidden><?php esc_html_e( 'Stop', 'certibill-for-factur-x-and-woocommerce' ); ?></button>
			</div>

			<div class="certibill-progress-wrap" id="certibill-progress-wrap" hidden>
				<div class="certibill-progress-bar">
					<div class="certibill-progress-bar__fill" id="certibill-progress-fill" style="width:0%;"></div>
				</div>
				<div class="certibill-progress-stats">
					<span id="certibill-progress-text">0%</span>
					<span id="certibill-progress-counters"></span>
				</div>
				<pre class="certibill-batch-log" id="certibill-batch-log"></pre>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab 4: Webhooks & API (HMAC-SHA256) + Live Test Sender.
	 *
	 * @param array<string, mixed> $settings Current settings.
	 */
	private function render_webhooks_tab( array $settings ): void {
		$selected_events = (array) $settings['webhook_events'];
		$webhook_secret  = (string) ( $settings['webhook_secret'] ?? '' );
		if ( '' === $webhook_secret ) {
			$webhook_secret = Plugin::generate_signing_secret();
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="certibill-card">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
			<input type="hidden" name="certibill_tab" value="webhooks" />
			<?php wp_nonce_field( self::SAVE_NONCE ); ?>

			<h2><?php esc_html_e( 'Universal Outgoing Webhook (n8n, Make, Zapier, ERP)', 'certibill-for-factur-x-and-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Disabled by default. Once explicitly enabled with a destination URL, pushes structured JSON invoice payloads with Base64 XML/PDF and HMAC-SHA256 signatures upon document validation.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Outgoing Webhook', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[webhook_enabled]" value="1" <?php checked( $settings['webhook_enabled'], 'yes' ); ?> />
							<?php esc_html_e( 'Dispatch signed HTTP POST JSON requests whenever a Factur-X document is generated.', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_webhook_url"><?php esc_html_e( 'Destination Endpoint URL', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<input type="url" id="certibill_webhook_url" name="certibill[webhook_url]" value="<?php echo esc_attr( (string) $settings['webhook_url'] ); ?>" class="large-text" placeholder="https://n8n.yourdomain.com/webhook/certibill-for-factur-x-and-woocommerce" />
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="certibill_webhook_secret"><?php esc_html_e( 'HMAC-SHA256 Signing Secret', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
					<td>
						<div class="certibill-secret-row">
							<input type="text" id="certibill_webhook_secret" name="certibill[webhook_secret]" value="<?php echo esc_attr( $webhook_secret ); ?>" class="regular-text code" />
							<button type="button" class="button button-secondary" id="certibill-copy-secret-btn"><?php esc_html_e( 'Copy', 'certibill-for-factur-x-and-woocommerce' ); ?></button>
							<button type="button" class="button button-secondary" id="certibill-regen-secret-btn"><?php esc_html_e( 'Regenerate', 'certibill-for-factur-x-and-woocommerce' ); ?></button>
						</div>
						<p class="description">
							<?php esc_html_e( 'Requests include header X-CertiBill-Signature: sha256=<hex> computed over the raw JSON body, plus X-CertiBill-Event and X-CertiBill-Timestamp.', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Events', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label style="display:block;margin-bottom:4px;">
							<input type="checkbox" name="certibill[webhook_events][]" value="invoice.generated" <?php checked( in_array( 'invoice.generated', $selected_events, true ) ); ?> />
							<code>invoice.generated</code> — <?php esc_html_e( 'Commercial Invoice (TypeCode 380)', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
						<label style="display:block;">
							<input type="checkbox" name="certibill[webhook_events][]" value="credit_note.generated" <?php checked( in_array( 'credit_note.generated', $selected_events, true ) ); ?> />
							<code>credit_note.generated</code> — <?php esc_html_e( 'Credit Note / Refund (TypeCode 381)', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'File Payload Mode', 'certibill-for-factur-x-and-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="certibill[webhook_include_base64]" value="1" <?php checked( $settings['webhook_include_base64'], 'yes' ); ?> />
							<?php esc_html_e( 'Include Base64-encoded XML and PDF/A-3b files directly inside the JSON payload (ideal for n8n, Make & Zapier).', 'certibill-for-factur-x-and-woocommerce' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<div class="certibill-webhook-actions">
				<?php submit_button( __( 'Save Webhook Settings', 'certibill-for-factur-x-and-woocommerce' ), 'primary', 'submit', false ); ?>
				<button type="button" class="button button-secondary" id="certibill-test-webhook-btn">
					<?php esc_html_e( 'Send Test Webhook', 'certibill-for-factur-x-and-woocommerce' ); ?>
				</button>
			</div>

			<div id="certibill-webhook-test-result" class="certibill-webhook-result" hidden></div>
		</form>

		<div class="certibill-card">
			<h3><?php esc_html_e( 'Signature Verification Example (Node.js / n8n)', 'certibill-for-factur-x-and-woocommerce' ); ?></h3>
			<pre class="certibill-code-block">const crypto = require('crypto');
const expected = 'sha256=' + crypto
	.createHmac('sha256', process.env.CERTIBILL_WEBHOOK_SECRET)
	.update(rawBodyString, 'utf8')
	.digest('hex');
const isValid = crypto.timingSafeEqual(
	Buffer.from(req.headers['x-certibill-signature'] || ''),
	Buffer.from(expected)
);</pre>
		</div>
		<?php
	}

	/**
	 * Tab 5: B2C / Multi-VAT / OSS E-Reporting Exporter (CSV & Structured XML — 100% included).
	 */
	private function render_ereporting_tab(): void {
		?>
		<div class="certibill-card">
			<h2><?php esc_html_e( 'B2C & Multi-VAT / OSS E-Reporting Export', 'certibill-for-factur-x-and-woocommerce' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Generate a consolidated accounting & e-reporting summary of your B2C sales broken down by period, destination country, tax regime (Domestic FR / EU OSS / Export), VAT rate, and payment method.', 'certibill-for-factur-x-and-woocommerce' ); ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="certibill-ereporting-form">
				<input type="hidden" name="action" value="<?php echo esc_attr( EReportingExporter::EXPORT_ACTION ); ?>" />
				<?php wp_nonce_field( EReportingExporter::NONCE_ACTION ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="certibill_er_start"><?php esc_html_e( 'Reporting Period', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
						<td>
							<div class="certibill-inline-grid">
								<input type="date" id="certibill_er_start" name="start_date" value="<?php echo esc_attr( gmdate( 'Y-m-01' ) ); ?>" required />
								<input type="date" id="certibill_er_end" name="end_date" value="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>" required />
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="certibill_er_scope"><?php esc_html_e( 'Transaction Scope', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
						<td>
							<select id="certibill_er_scope" name="scope">
								<option value="b2c_only"><?php esc_html_e( 'B2C Transactions Only (Domestic FR, EU OSS & Non-EU Exports)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
								<option value="all_sales"><?php esc_html_e( 'All Sales (B2C + B2B combined summary)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="certibill_er_format"><?php esc_html_e( 'Export Format', 'certibill-for-factur-x-and-woocommerce' ); ?></label></th>
						<td>
							<select id="certibill_er_format" name="export_format">
								<option value="csv"><?php esc_html_e( 'CSV (UTF-8 Excel / Accounting ready)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
								<option value="xml"><?php esc_html_e( 'Structured E-Reporting XML (UTF-8)', 'certibill-for-factur-x-and-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Download E-Reporting Summary', 'certibill-for-factur-x-and-woocommerce' ), 'primary', 'submit', true ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Tab 6: Support & Developer Extensibility Hooks.
	 */
	private function render_support_tab(): void {
		$support_url = (string) apply_filters( 'certibill_support_url', 'https://deepfix.fr/' );
		?>
		<div class="certibill-card">
			<h2><?php esc_html_e( 'Support & Developer Extensibility', 'certibill-for-factur-x-and-woocommerce' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'All features of CertiBill – E-Invoicing for Factur-X and WooCommerce are fully included and unlocked: hybrid PDF/A-3b + EN 16931 / BASIC CII XML invoices and credit notes, compliance auditing, Classic & Blocks B2B checkout, opt-in French SIREN lookup, HMAC-SHA256 webhooks, and CSV/XML B2C e-reporting.', 'certibill-for-factur-x-and-woocommerce' ); ?>
			</p>

			<div class="certibill-support-box" style="margin-top:16px;">
				<div>
					<h3><?php esc_html_e( 'Need Custom ERP, PDP or WooCommerce Integration Assistance?', 'certibill-for-factur-x-and-woocommerce' ); ?></h3>
					<p><?php esc_html_e( 'DeepFix provides WordPress & e-invoicing engineering services to connect WooCommerce to accredited PDPs, Pennylane, Odoo, Sage, or custom ERPs.', 'certibill-for-factur-x-and-woocommerce' ); ?></p>
				</div>
				<div class="certibill-support-box__actions">
					<a href="<?php echo esc_url( $support_url ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Visit DeepFix Support', 'certibill-for-factur-x-and-woocommerce' ); ?>
					</a>
				</div>
			</div>

			<div class="certibill-hooks-ref">
				<h3><?php esc_html_e( 'Developer Extensibility Hooks', 'certibill-for-factur-x-and-woocommerce' ); ?></h3>
				<ul>
					<li><code>do_action( 'certibill_after_invoice_generated', $order, $xml_path, $pdf_path )</code> — <?php esc_html_e( 'Fires after every Factur-X PDF/A-3 + XML invoice or credit note creation.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
					<li><code>do_action( 'certibill_after_credit_note_generated', $refund, $xml_path, $pdf_path )</code> — <?php esc_html_e( 'Fires specifically after a Credit Note (TypeCode 381) is generated.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
					<li><code>apply_filters( 'certibill_validate_vat_number', null, $vat, $country, $order )</code> — <?php esc_html_e( 'Plugs custom live EU VAT validation into Checkout & Compliance Audit.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
					<li><code>do_action( 'certibill_invoice_xml_dom', $dom, $order, $data )</code> — <?php esc_html_e( 'Customizes CII XML nodes before PDF embedding.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
					<li><code>do_action( 'certibill_ereporting_xml_dom', $dom, $report )</code> — <?php esc_html_e( 'Customizes structured e-reporting XML nodes.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
					<li><code>apply_filters( 'certibill_pdf_theme_colors', $colors, $order, $data )</code> — <?php esc_html_e( 'Customizes invoice PDF colors while keeping PDF/A-3b compliance.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
					<li><code>apply_filters( 'certibill_pdf_logo_path', '', $order, $data )</code> — <?php esc_html_e( 'Supplies a local image path to print your company logo on invoices.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
					<li><code>apply_filters( 'certibill_webhook_payload', $payload, $order, $event )</code> — <?php esc_html_e( 'Enriches outgoing JSON webhook payloads before HMAC signing.', 'certibill-for-factur-x-and-woocommerce' ); ?></li>
				</ul>
			</div>
		</div>
		<?php
	}
}
