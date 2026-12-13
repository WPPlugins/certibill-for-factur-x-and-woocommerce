<?php
/**
 * Main plugin orchestrator, settings repository, storage manager,
 * document generation pipeline, and secure file download controller.
 *
 * @package CertiBill
 */

namespace CertiBill\Core;

use CertiBill\Admin\AdminMenu;
use CertiBill\Admin\BatchProcessor;
use CertiBill\Admin\OrderColumn;
use CertiBill\Automation\EReportingExporter;
use CertiBill\Automation\WebhookDispatcher;
use CertiBill\Checkout\B2BFields;
use CertiBill\Checkout\CompanyLookupAjax;
use CertiBill\Generator\ComplianceValidator;
use CertiBill\Generator\PdfEmbedder;
use CertiBill\Generator\XmlBuilder;
use Throwable;
use WC_Abstract_Order;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CertiBill core orchestrator singleton.
 */
final class Plugin {

	/**
	 * Option name for plugin settings.
	 */
	public const SETTINGS_OPTION = 'certibill_settings';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Service container.
	 *
	 * @var array<string, object>
	 */
	private array $services = array();

	/**
	 * Missing required PHP extensions detected on boot.
	 *
	 * @var array<int, string>
	 */
	private array $missing_extensions = array();

	/**
	 * Returns the singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Plugin activation callback.
	 *
	 * Performs only lightweight option initialization (no filesystem I/O, no remote calls,
	 * and no pre-init translation loading) so activation completes immediately in any environment.
	 */
	public static function activate(): void {
		$defaults = self::get_default_settings();
		$existing = get_option( self::SETTINGS_OPTION, null );

		if ( null === $existing || ! is_array( $existing ) ) {
			$defaults['webhook_secret'] = self::generate_signing_secret();
			add_option( self::SETTINGS_OPTION, $defaults, '', false );
		} else {
			$merged = array_merge( $defaults, $existing );
			if ( '' === (string) ( $merged['webhook_secret'] ?? '' ) ) {
				$merged['webhook_secret'] = self::generate_signing_secret();
			}
			update_option( self::SETTINGS_OPTION, $merged, false );
		}
	}

	/**
	 * Generates a random 48-character hex signing secret for optional webhooks.
	 *
	 * @return string
	 */
	public static function generate_signing_secret(): string {
		try {
			return bin2hex( random_bytes( 24 ) );
		} catch ( Throwable $e ) {
			return wp_generate_password( 48, false, false );
		}
	}

	/**
	 * Plugin deactivation callback.
	 */
	public static function deactivate(): void {
		// Intentionally preserve invoice numbering sequences and stored legal documents on deactivation.
		// Cleanup happens exclusively via uninstall.php when the user opts in.
	}

	/**
	 * Returns default plugin settings, pre-populated from WooCommerce store address when available.
	 *
	 * Deliberately avoids gettext calls (`__()`) because this method may run during plugin
	 * activation or `plugins_loaded` before the `init` hook (WordPress 6.7+ i18n rule).
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings(): array {
		$wc_country_raw = (string) get_option( 'woocommerce_default_country', 'FR' );
		$wc_country     = strtoupper( substr( $wc_country_raw, 0, 2 ) );
		if ( '' === $wc_country ) {
			$wc_country = 'FR';
		}

		return array(
			// Seller / Company identity (EN 16931 BG-4).
			'seller_name'                => (string) get_bloginfo( 'name' ),
			'seller_legal_form'          => '',
			'seller_capital'             => '',
			'seller_rcs'                 => '',
			'seller_siren'               => '',
			'seller_siret'               => '',
			'seller_vat_number'          => '',
			'seller_vat_exempt'          => 'no',
			'seller_vat_exempt_reason'   => '',
			'seller_address_1'           => (string) get_option( 'woocommerce_store_address', '' ),
			'seller_address_2'           => (string) get_option( 'woocommerce_store_address_2', '' ),
			'seller_postcode'            => (string) get_option( 'woocommerce_store_postcode', '' ),
			'seller_city'                => (string) get_option( 'woocommerce_store_city', '' ),
			'seller_country'             => $wc_country,
			'seller_email'               => (string) get_option( 'admin_email', '' ),
			'seller_phone'               => '',
			'seller_iban'                => '',
			'seller_bic'                 => '',

			// B2B Checkout settings (external SIREN lookup is strictly opt-in, disabled by default).
			'b2b_enabled'                => 'yes',
			'b2b_siren_autocomplete'     => 'no',
			'b2b_require_siren_for_b2b'  => 'yes',
			'b2b_show_routing_code'      => 'yes',

			// Factur-X & Validation settings.
			'facturx_profile'            => 'EN16931',
			'auto_generate_statuses'     => array( 'completed' ),
			'auto_generate_credit_notes' => 'yes',
			'attach_pdf_to_emails'       => 'yes',
			'block_non_compliant'        => 'yes',
			'invoice_prefix'             => 'FA',
			'credit_note_prefix'         => 'AV',
			'number_padding'             => 5,
			'invoice_next_number'        => 1,
			'credit_note_next_number'    => 1,
			'payment_terms_text'         => '',
			'payment_due_days'           => 0,
			'footer_legal_notice'        => '',

			// Webhooks & API settings (strictly opt-in, disabled by default).
			'webhook_enabled'            => 'no',
			'webhook_url'                => '',
			'webhook_secret'             => '',
			'webhook_include_base64'     => 'yes',
			'webhook_events'             => array( 'invoice.generated', 'credit_note.generated' ),

			// E-Reporting settings.
			'ereporting_default_channel' => 'B2C_DOMESTIC_AND_EU',

			// Data retention / Uninstall.
			'delete_data_on_uninstall'   => 'no',
		);
	}

	/**
	 * Returns the localized default VAT exemption mention (safe to call on/after `init`).
	 *
	 * @return string
	 */
	public static function get_default_vat_exempt_reason(): string {
		return __( 'VAT not applicable, art. 293 B of CGI', 'certibill-for-factur-x-and-woocommerce' );
	}

	/**
	 * Returns the localized default payment terms legal text (safe to call on/after `init`).
	 *
	 * @return string
	 */
	public static function get_default_payment_terms_text(): string {
		return __( 'Payable upon receipt. Late payment penalty: 3 times the legal interest rate + €40 fixed recovery indemnity (Art. L441-10 French Commercial Code).', 'certibill-for-factur-x-and-woocommerce' );
	}

	/**
	 * Returns all merged plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		$saved = get_option( self::SETTINGS_OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return array_merge( self::get_default_settings(), $saved );
	}

	/**
	 * Returns a single setting value.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Fallback value.
	 * @return mixed
	 */
	public function get_setting( string $key, mixed $fallback = null ): mixed {
		$settings = $this->get_settings();
		return array_key_exists( $key, $settings ) ? $settings[ $key ] : $fallback;
	}

	/**
	 * Boots the plugin once WooCommerce is loaded.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_order' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, CERTIBILL_MIN_WC, '<' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_outdated_woocommerce' ) );
			return;
		}

		$required_extensions = array( 'dom', 'libxml', 'mbstring', 'zlib' );
		$missing_extensions  = array();
		foreach ( $required_extensions as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				$missing_extensions[] = $ext;
			}
		}
		if ( ! empty( $missing_extensions ) ) {
			$this->missing_extensions = $missing_extensions;
			add_action( 'admin_notices', array( $this, 'notice_missing_php_extensions' ) );
			return;
		}

		$this->init_services();
		$this->register_hooks();

		/**
		 * Fires once CertiBill is fully booted.
		 *
		 * @param Plugin $plugin Plugin orchestrator.
		 */
		do_action( 'certibill_loaded', $this );
	}

	/**
	 * Instantiates modular plugin services.
	 */
	private function init_services(): void {
		$order_meta  = new OrderMeta();
		$validator   = new ComplianceValidator( $this, $order_meta );
		$xml_builder = new XmlBuilder( $this, $order_meta );
		$pdf_embed   = new PdfEmbedder( $this, $order_meta );
		$webhooks    = new WebhookDispatcher( $this, $order_meta );
		$ereporting  = new EReportingExporter( $this, $order_meta );
		$b2b_fields  = new B2BFields( $this, $order_meta );
		$lookup_ajax = new CompanyLookupAjax( $this );

		$this->services = array(
			'order_meta'  => $order_meta,
			'validator'   => $validator,
			'xml_builder' => $xml_builder,
			'pdf_embed'   => $pdf_embed,
			'webhooks'    => $webhooks,
			'ereporting'  => $ereporting,
			'b2b_fields'  => $b2b_fields,
			'lookup_ajax' => $lookup_ajax,
		);

		if ( is_admin() ) {
			$this->services['admin_menu']      = new AdminMenu( $this, $webhooks, $ereporting );
			$this->services['order_column']    = new OrderColumn( $this, $order_meta, $validator, $webhooks );
			$this->services['batch_processor'] = new BatchProcessor( $this, $order_meta );
		}
	}

	/**
	 * Registers module hooks and core generation/download listeners.
	 */
	private function register_hooks(): void {
		foreach ( $this->services as $service ) {
			if ( method_exists( $service, 'register' ) ) {
				$service->register();
			}
		}

		add_filter( 'plugin_action_links_' . CERTIBILL_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );

		// Automatic generation on order status changes and refund creation.
		add_action( 'woocommerce_order_status_changed', array( $this, 'handle_order_status_changed' ), 20, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'handle_order_refunded' ), 20, 2 );

		// Secure download endpoint (authenticated admin or customer order owner).
		add_action( 'admin_post_certibill_download_document', array( $this, 'handle_download_request' ) );
		add_action( 'admin_post_nopriv_certibill_download_document', array( $this, 'handle_download_request' ) );

		// Customer My Account download button.
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'add_my_account_download_action' ), 20, 2 );

		// Attach Factur-X PDF to WooCommerce transactional emails.
		add_filter( 'woocommerce_email_attachments', array( $this, 'attach_pdf_to_wc_emails' ), 20, 4 );
	}

	/**
	 * Service getters.
	 */
	public function order_meta(): OrderMeta {
		return $this->services['order_meta'];
	}

	public function validator(): ComplianceValidator {
		return $this->services['validator'];
	}

	public function xml_builder(): XmlBuilder {
		return $this->services['xml_builder'];
	}

	public function pdf_embedder(): PdfEmbedder {
		return $this->services['pdf_embed'];
	}

	public function webhooks(): WebhookDispatcher {
		return $this->services['webhooks'];
	}

	public function ereporting(): EReportingExporter {
		return $this->services['ereporting'];
	}

	/**
	 * Ensures the protected storage directory exists under wp_upload_dir() using the
	 * plugin slug and blocks direct HTTP access.
	 *
	 * @return string Absolute path to storage root (with trailing slash).
	 */
	public static function ensure_storage_directory(): string {
		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) || empty( $upload_dir['basedir'] ) ) {
			return '';
		}

		$base_dir = str_replace( '\\', '/', trailingslashit( (string) $upload_dir['basedir'] ) ) . 'certibill-for-factur-x-and-woocommerce/';

		if ( ! is_dir( $base_dir ) ) {
			wp_mkdir_p( $base_dir );
		}

		if ( ! is_dir( $base_dir ) ) {
			return '';
		}

		$writable = wp_is_writable( rtrim( $base_dir, '/\\' ) );

		$htaccess = $base_dir . '.htaccess';
		if ( ! file_exists( $htaccess ) && $writable ) {
			$rules  = "# CertiBill - Deny direct public HTTP access to private invoices\n";
			$rules .= "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n";
			$rules .= "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Single static security file written inside plugin uploads folder.
			file_put_contents( $htaccess, $rules );
		}

		$web_config = $base_dir . 'web.config';
		if ( ! file_exists( $web_config ) && $writable ) {
			$iis = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Single static security file for IIS servers.
			file_put_contents( $web_config, $iis );
		}

		$index_php = $base_dir . 'index.php';
		if ( ! file_exists( $index_php ) && $writable ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Directory listing guard.
			file_put_contents( $index_php, "<?php\n// Silence is golden.\n" );
		}

		return $base_dir;
	}

	/**
	 * Resolves a stored relative path into a verified absolute path inside the storage directory.
	 *
	 * @param string $relative_path Relative path stored in HPOS order meta.
	 * @return string Absolute path, or empty string if missing or outside storage root.
	 */
	public function resolve_storage_path( string $relative_path ): string {
		if ( '' === $relative_path ) {
			return '';
		}

		$storage_dir = self::ensure_storage_directory();
		if ( '' === $storage_dir ) {
			return '';
		}

		$base_real = realpath( $storage_dir );
		if ( false === $base_real ) {
			return '';
		}

		$candidate = $base_real . DIRECTORY_SEPARATOR . ltrim( str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $relative_path ), DIRECTORY_SEPARATOR );
		$real      = realpath( $candidate );

		if ( false === $real || ! is_file( $real ) ) {
			return '';
		}

		$normalized_base = rtrim( $base_real, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		if ( 0 !== strpos( $real, $normalized_base ) ) {
			return '';
		}

		return $real;
	}

	/**
	 * Audits an order or refund against EN 16931 rules and optionally persists the status.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @param bool              $save  Whether to save compliance result into HPOS meta.
	 * @return array<string, mixed>
	 */
	public function audit_order( WC_Abstract_Order $order, bool $save = true ): array {
		$result = $this->validator()->validate( $order );
		if ( $save ) {
			$this->order_meta()->save_compliance_result( $order, $result );
		}
		return $result;
	}

	/**
	 * Generates (or regenerates) a Factur-X hybrid PDF/A-3 + CII XML document for an order or refund.
	 *
	 * @param WC_Abstract_Order $order Order or refund instance.
	 * @param bool              $force Whether to regenerate files even if already present (keeps existing legal number).
	 * @return array{
	 *     success: bool,
	 *     message: string,
	 *     number?: string,
	 *     type?: string,
	 *     xml_path?: string,
	 *     pdf_path?: string,
	 *     validation: array<string, mixed>
	 * }
	 */
	public function generate_document( WC_Abstract_Order $order, bool $force = false ): array {
		$settings   = $this->get_settings();
		$order_meta = $this->order_meta();
		$doc_type   = $order instanceof WC_Order_Refund ? OrderMeta::TYPE_CREDIT_NOTE : OrderMeta::TYPE_INVOICE;

		$prev_xml_abs = $this->resolve_storage_path( $order_meta->get_xml_relative_path( $order ) );
		$prev_pdf_abs = $this->resolve_storage_path( $order_meta->get_pdf_relative_path( $order ) );

		// Skip regeneration if already generated and files still exist on disk.
		if ( ! $force && $order_meta->has_document( $order ) ) {
			if ( '' !== $prev_pdf_abs && '' !== $prev_xml_abs ) {
				return array(
					'success'    => true,
					'message'    => __( 'Factur-X document already exists.', 'certibill-for-factur-x-and-woocommerce' ),
					'number'     => $order_meta->get_document_number( $order ),
					'type'       => $doc_type,
					'xml_path'   => $prev_xml_abs,
					'pdf_path'   => $prev_pdf_abs,
					'validation' => $order_meta->get_compliance_result( $order ),
				);
			}
		}

		// Step 1: Run EN 16931 Compliance Audit before generation.
		$validation = $this->audit_order( $order, true );
		$block_mode = ( 'yes' === (string) ( $settings['block_non_compliant'] ?? 'yes' ) );

		/**
		 * Filter allowing generation to proceed even when compliance errors exist.
		 *
		 * @param bool              $allow      Default false when block_non_compliant is enabled.
		 * @param WC_Abstract_Order $order      Order or refund.
		 * @param array             $validation Compliance validation result.
		 */
		$allow_with_errors = (bool) apply_filters( 'certibill_allow_generation_with_errors', ! $block_mode, $order, $validation );

		if ( ! $validation['is_valid'] && ! $allow_with_errors ) {
			$first_error = $validation['errors'][0]['message'] ?? __( 'EN 16931 compliance validation failed.', 'certibill-for-factur-x-and-woocommerce' );
			if ( $order instanceof WC_Order ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: first compliance error message. */
						__( 'CertiBill: Generation blocked due to EN 16931 compliance errors (%s).', 'certibill-for-factur-x-and-woocommerce' ),
						$first_error
					)
				);
			}

			return array(
				'success'    => false,
				'message'    => $first_error,
				'validation' => $validation,
			);
		}

		try {
			// Step 2: Allocate or reuse immutable sequential number.
			$doc_number = $order_meta->allocate_next_number( $order, $doc_type, $settings );
			$issue_date = $order_meta->get_issue_date( $order );
			if ( '' === $issue_date ) {
				$issue_date = gmdate( 'Y-m-d' );
			}

			$profile = strtoupper( (string) ( $settings['facturx_profile'] ?? 'EN16931' ) );
			if ( ! in_array( $profile, array( 'EN16931', 'BASIC' ), true ) ) {
				$profile = 'EN16931';
			}

			$context = array(
				'document_number' => $doc_number,
				'document_type'   => $doc_type,
				'issue_date'      => $issue_date,
				'profile'         => $profile,
			);

			// Step 3: Build strict Factur-X CII XML via DOMDocument.
			$xml_content = $this->xml_builder()->build( $order, $context );
			$xml_hash    = hash( 'sha256', $xml_content );

			// Step 4: Build hybrid PDF/A-3b with embedded factur-x.xml & XMP metadata.
			$pdf_binary = $this->pdf_embedder()->generate( $order, $xml_content, $context );

			// Step 5: Persist files in protected uploads directory using a 160-bit random filename suffix.
			$storage_root = self::ensure_storage_directory();
			if ( '' === $storage_root ) {
				throw new \RuntimeException( esc_html__( 'Unable to initialize the Factur-X uploads storage directory.', 'certibill-for-factur-x-and-woocommerce' ) );
			}
			$sub_dir    = gmdate( 'Y' ) . '/' . gmdate( 'm' );
			$target_dir = $storage_root . $sub_dir;

			if ( ! is_dir( $target_dir ) ) {
				wp_mkdir_p( $target_dir );
			}

			$sub_index = $target_dir . '/index.php';
			if ( ! file_exists( $sub_index ) && wp_is_writable( $target_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Directory listing guard in monthly subfolder.
				file_put_contents( $sub_index, "<?php\n// Silence is golden.\n" );
			}

			$safe_num = preg_replace( '/[^A-Za-z0-9\-_]/', '_', $doc_number ) ?? ( 'doc-' . $order->get_id() );
			try {
				// 20 bytes = 40 hex characters = 160 bits of cryptographic unpredictability.
				$random_token = bin2hex( random_bytes( 20 ) );
			} catch ( Throwable $e ) {
				$random_token = hash_hmac(
					'sha256',
					wp_generate_password( 64, true, true ) . '|' . $doc_number . '|' . $order->get_id(),
					wp_salt( 'auth' )
				);
			}

			$xml_rel_path = $sub_dir . '/' . $safe_num . '-' . $random_token . '.xml';
			$pdf_rel_path = $sub_dir . '/' . $safe_num . '-' . $random_token . '.pdf';
			$xml_abs_path = $storage_root . $xml_rel_path;
			$pdf_abs_path = $storage_root . $pdf_rel_path;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Atomic binary write inside plugin's protected uploads storage.
			$xml_written = file_put_contents( $xml_abs_path, $xml_content, LOCK_EX );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Atomic binary write inside plugin's protected uploads storage.
			$pdf_written = file_put_contents( $pdf_abs_path, $pdf_binary, LOCK_EX );

			if ( false === $xml_written || false === $pdf_written ) {
				throw new \RuntimeException( esc_html__( 'Unable to write Factur-X files to the uploads storage directory.', 'certibill-for-factur-x-and-woocommerce' ) );
			}

			// Step 6: Save HPOS order/refund metadata.
			$order_meta->save_document_meta(
				$order,
				array(
					'number'     => $doc_number,
					'type'       => $doc_type,
					'issue_date' => $issue_date,
					'profile'    => $profile,
					'xml_path'   => $xml_rel_path,
					'pdf_path'   => $pdf_rel_path,
					'xml_hash'   => $xml_hash,
				)
			);

			// Clean up superseded files after successful regeneration.
			$new_xml_real = realpath( $xml_abs_path );
			$new_pdf_real = realpath( $pdf_abs_path );
			if ( '' !== $prev_xml_abs && $prev_xml_abs !== $new_xml_real && is_file( $prev_xml_abs ) ) {
				wp_delete_file( $prev_xml_abs );
			}
			if ( '' !== $prev_pdf_abs && $prev_pdf_abs !== $new_pdf_real && is_file( $prev_pdf_abs ) ) {
				wp_delete_file( $prev_pdf_abs );
			}

			// Add order note on parent order (or current order).
			$note_target = $order instanceof WC_Order_Refund ? wc_get_order( $order->get_parent_id() ) : $order;
			if ( $note_target instanceof WC_Order ) {
				$label = ( OrderMeta::TYPE_CREDIT_NOTE === $doc_type )
					? __( 'Factur-X Credit Note', 'certibill-for-factur-x-and-woocommerce' )
					: __( 'Factur-X Invoice', 'certibill-for-factur-x-and-woocommerce' );

				$note_target->add_order_note(
					sprintf(
						/* translators: 1: document label, 2: document number, 3: Factur-X profile. */
						__( 'CertiBill: %1$s %2$s generated (PDF/A-3b + XML, profile %3$s).', 'certibill-for-factur-x-and-woocommerce' ),
						$label,
						$doc_number,
						$profile
					)
				);
			}

			/**
			 * Fires immediately after a Factur-X invoice or credit note is generated.
			 *
			 * @param WC_Abstract_Order $order        WooCommerce order or refund.
			 * @param string            $xml_abs_path Absolute filesystem path to XML file.
			 * @param string            $pdf_abs_path Absolute filesystem path to hybrid PDF/A-3 file.
			 */
			do_action( 'certibill_after_invoice_generated', $order, $xml_abs_path, $pdf_abs_path );

			if ( OrderMeta::TYPE_CREDIT_NOTE === $doc_type ) {
				/**
				 * Fires specifically after a Factur-X credit note (381) is generated.
				 *
				 * @param WC_Order_Refund $order        WooCommerce refund.
				 * @param string          $xml_abs_path Absolute filesystem path to XML file.
				 * @param string          $pdf_abs_path Absolute filesystem path to PDF/A-3 file.
				 */
				do_action( 'certibill_after_credit_note_generated', $order, $xml_abs_path, $pdf_abs_path );
			}

			// Step 7: Dispatch outgoing signed webhook if explicitly enabled by administrator.
			$event = ( OrderMeta::TYPE_CREDIT_NOTE === $doc_type ) ? 'credit_note.generated' : 'invoice.generated';
			$this->webhooks()->dispatch( $order, $event, $xml_abs_path, $pdf_abs_path );

			return array(
				'success'    => true,
				'message'    => sprintf(
					/* translators: %s: document number. */
					__( 'Factur-X document %s generated successfully.', 'certibill-for-factur-x-and-woocommerce' ),
					$doc_number
				),
				'number'     => $doc_number,
				'type'       => $doc_type,
				'xml_path'   => $xml_abs_path,
				'pdf_path'   => $pdf_abs_path,
				'validation' => $validation,
			);
		} catch ( Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					sprintf( 'CertiBill generation failed for order #%d: %s', $order->get_id(), $e->getMessage() ),
					array( 'source' => 'certibill-for-factur-x-and-woocommerce' )
				);
			}

			return array(
				'success'    => false,
				'message'    => $e->getMessage(),
				'validation' => $validation,
			);
		}
	}

	/**
	 * Automatically generates a Factur-X invoice when an order reaches a configured status.
	 *
	 * @param int      $order_id   Order ID.
	 * @param string   $old_status Previous status slug.
	 * @param string   $new_status New status slug.
	 * @param WC_Order $order      Order object.
	 */
	public function handle_order_status_changed( int $order_id, string $old_status, string $new_status, $order ): void {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$statuses = (array) $this->get_setting( 'auto_generate_statuses', array( 'completed' ) );
		$clean    = array_map(
			static fn( $s ): string => str_replace( 'wc-', '', sanitize_key( (string) $s ) ),
			$statuses
		);

		if ( in_array( sanitize_key( $new_status ), $clean, true ) ) {
			$this->generate_document( $order, false );
		}
	}

	/**
	 * Automatically generates a Factur-X credit note (TypeCode 381) when a refund is created.
	 *
	 * @param int $order_id  Parent order ID.
	 * @param int $refund_id Refund ID.
	 */
	public function handle_order_refunded( int $order_id, int $refund_id ): void {
		if ( 'yes' !== (string) $this->get_setting( 'auto_generate_credit_notes', 'yes' ) ) {
			return;
		}

		$refund = wc_get_order( $refund_id );
		if ( ! $refund instanceof WC_Order_Refund ) {
			return;
		}

		// Generate parent invoice first if not yet generated.
		$parent = wc_get_order( $order_id );
		if ( $parent instanceof WC_Order && ! $this->order_meta()->has_document( $parent ) ) {
			$this->generate_document( $parent, false );
		}

		$this->generate_document( $refund, false );
	}

	/**
	 * Builds a signed, nonce-protected download URL for an order/refund's PDF or XML.
	 *
	 * @param int    $order_id Order or refund ID.
	 * @param string $format   'pdf' or 'xml'.
	 * @return string
	 */
	public function get_download_url( int $order_id, string $format = 'pdf' ): string {
		$format = ( 'xml' === strtolower( $format ) ) ? 'xml' : 'pdf';
		$nonce  = wp_create_nonce( 'certibill_download_' . $order_id . '_' . $format );

		return add_query_arg(
			array(
				'action'   => 'certibill_download_document',
				'order_id' => $order_id,
				'format'   => $format,
				'_wpnonce' => $nonce,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Handles authenticated download requests for Factur-X PDF/A-3 and XML files.
	 */
	public function handle_download_request(): void {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$format   = isset( $_GET['format'] ) ? sanitize_key( (string) wp_unslash( $_GET['format'] ) ) : 'pdf';
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! in_array( $format, array( 'pdf', 'xml' ), true ) ) {
			$format = 'pdf';
		}

		if ( $order_id <= 0 || ! wp_verify_nonce( $nonce, 'certibill_download_' . $order_id . '_' . $format ) ) {
			wp_die( esc_html__( 'Invalid or expired download link.', 'certibill-for-factur-x-and-woocommerce' ), 403 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Abstract_Order ) {
			wp_die( esc_html__( 'Order not found.', 'certibill-for-factur-x-and-woocommerce' ), 404 );
		}

		// Capability check: WooCommerce managers OR authenticated owner of the order.
		$can_access = current_user_can( 'manage_woocommerce' );
		if ( ! $can_access && is_user_logged_in() ) {
			$owner_order = $order instanceof WC_Order_Refund ? wc_get_order( $order->get_parent_id() ) : $order;
			if ( $owner_order instanceof WC_Order && (int) $owner_order->get_customer_id() === get_current_user_id() ) {
				$can_access = true;
			}
		}

		if ( ! $can_access ) {
			wp_die( esc_html__( 'You do not have permission to download this document.', 'certibill-for-factur-x-and-woocommerce' ), 403 );
		}

		$meta = $this->order_meta();
		$rel  = ( 'xml' === $format ) ? $meta->get_xml_relative_path( $order ) : $meta->get_pdf_relative_path( $order );
		$path = $this->resolve_storage_path( $rel );

		if ( '' === $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'Document file not found. Please regenerate the Factur-X document.', 'certibill-for-factur-x-and-woocommerce' ), 404 );
		}

		$doc_number = $meta->get_document_number( $order );
		$safe_base  = preg_replace( '/[^A-Za-z0-9\-_]/', '_', $doc_number ) ?: ( 'facturx-' . $order_id );
		$filename   = sanitize_file_name( ( 'xml' === $format ) ? $safe_base . '-factur-x.xml' : $safe_base . '.pdf' );
		$mime       = ( 'xml' === $format ) ? 'application/xml; charset=UTF-8' : 'application/pdf';

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams binary PDF/XML directly from verified protected storage path.
		readfile( $path );
		exit;
	}

	/**
	 * Adds a "Factur-X PDF" download button on the customer My Account > Orders table.
	 *
	 * @param array<string, array<string, string>> $actions Existing actions.
	 * @param WC_Order                             $order   WooCommerce order.
	 * @return array<string, array<string, string>>
	 */
	public function add_my_account_download_action( array $actions, $order ): array {
		if ( ! $order instanceof WC_Order ) {
			return $actions;
		}

		if ( $this->order_meta()->has_document( $order ) ) {
			$actions['certibill_invoice'] = array(
				'url'  => $this->get_download_url( $order->get_id(), 'pdf' ),
				'name' => __( 'Factur-X PDF', 'certibill-for-factur-x-and-woocommerce' ),
			);
		}

		return $actions;
	}

	/**
	 * Attaches generated Factur-X PDF/A-3 documents to WooCommerce customer emails.
	 *
	 * @param array<int, string> $attachments Existing attachment paths.
	 * @param string             $email_id    WooCommerce email ID.
	 * @param mixed              $order       Order object.
	 * @param mixed              $email       WC_Email instance.
	 * @return array<int, string>
	 */
	public function attach_pdf_to_wc_emails( array $attachments, string $email_id, $order, $email = null ): array {
		if ( 'yes' !== (string) $this->get_setting( 'attach_pdf_to_emails', 'yes' ) ) {
			return $attachments;
		}

		if ( ! $order instanceof WC_Order ) {
			return $attachments;
		}

		$allowed_emails = (array) apply_filters(
			'certibill_email_attachment_ids',
			array(
				'customer_completed_order',
				'customer_invoice',
				'customer_processing_order',
				'customer_refunded_order',
			),
			$order,
			$email
		);

		if ( ! in_array( $email_id, $allowed_emails, true ) ) {
			return $attachments;
		}

		// For refunded emails, attach the latest generated credit note PDF if available.
		if ( 'customer_refunded_order' === $email_id ) {
			$refunds = $order->get_refunds();
			if ( ! empty( $refunds ) ) {
				$latest_refund = reset( $refunds );
				if ( $latest_refund instanceof WC_Order_Refund && $this->order_meta()->has_document( $latest_refund ) ) {
					$refund_pdf = $this->resolve_storage_path( $this->order_meta()->get_pdf_relative_path( $latest_refund ) );
					if ( '' !== $refund_pdf ) {
						$attachments[] = $refund_pdf;
						return $attachments;
					}
				}
			}
		}

		if ( $this->order_meta()->has_document( $order ) ) {
			$pdf_path = $this->resolve_storage_path( $this->order_meta()->get_pdf_relative_path( $order ) );
			if ( '' !== $pdf_path ) {
				$attachments[] = $pdf_path;
			}
		}

		return $attachments;
	}

	/**
	 * Adds a quick "Settings" link on the WordPress Plugins screen.
	 *
	 * @param array<int|string, string> $links Plugin action links.
	 * @return array<int|string, string>
	 */
	public function plugin_action_links( array $links ): array {
		$url = admin_url( 'admin.php?page=' . AdminMenu::PAGE_SLUG );
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Settings', 'certibill-for-factur-x-and-woocommerce' ) )
		);
		return $links;
	}

	/**
	 * Admin notice when WooCommerce is inactive.
	 */
	public function notice_missing_woocommerce(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'CertiBill requires WooCommerce to be installed and active.', 'certibill-for-factur-x-and-woocommerce' )
		);
	}

	/**
	 * Admin notice when WooCommerce is below minimum supported version.
	 */
	public function notice_outdated_woocommerce(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: minimum WooCommerce version. */
					__( 'CertiBill requires WooCommerce %s or higher. Please update WooCommerce.', 'certibill-for-factur-x-and-woocommerce' ),
					CERTIBILL_MIN_WC
				)
			)
		);
	}

	/**
	 * Admin notice when one or more required PHP extensions are unavailable.
	 */
	public function notice_missing_php_extensions(): void {
		if ( ! current_user_can( 'activate_plugins' ) || empty( $this->missing_extensions ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: comma-separated list of missing PHP extensions. */
					__( 'CertiBill requires the following PHP extension(s) to generate Factur-X XML and PDF/A-3 files: %s.', 'certibill-for-factur-x-and-woocommerce' ),
					implode( ', ', $this->missing_extensions )
				)
			)
		);
	}
}
