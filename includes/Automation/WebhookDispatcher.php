<?php
/**
 * Outgoing HMAC-SHA256 Signed Webhook Dispatcher (n8n, Make, Zapier, ERP).
 *
 * Disabled by default; only sends requests to the administrator-configured URL
 * when explicitly enabled. Signs every JSON payload with `X-CertiBill-Signature: sha256=<hmac>`,
 * includes structured invoice/credit-note data, VAT breakdown, download links,
 * and optional Base64-encoded XML/PDF payloads, plus an admin Test Webhook endpoint.
 *
 * @package CertiBill
 */

namespace CertiBill\Automation;

use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use WC_Abstract_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends signed Factur-X webhooks and handles admin test deliveries.
 */
final class WebhookDispatcher {

	/**
	 * Admin AJAX action for sending a test webhook.
	 */
	public const TEST_AJAX_ACTION = 'certibill_test_webhook';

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
	 * Registers admin AJAX hook for webhook testing.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::TEST_AJAX_ACTION, array( $this, 'handle_test_webhook_ajax' ) );
	}

	/**
	 * Dispatches a signed webhook for a generated invoice or credit note.
	 *
	 * @param WC_Abstract_Order $order        WooCommerce order or refund.
	 * @param string            $event        Event name (`invoice.generated` or `credit_note.generated`).
	 * @param string            $xml_abs_path Absolute path to generated XML file.
	 * @param string            $pdf_abs_path Absolute path to generated PDF/A-3 file.
	 * @param bool              $force        Ignore enabled/event toggle when triggered manually from order box.
	 * @return array{sent: bool, status_code: int, message: string}
	 */
	public function dispatch( WC_Abstract_Order $order, string $event, string $xml_abs_path = '', string $pdf_abs_path = '', bool $force = false ): array {
		$settings = $this->plugin->get_settings();
		$enabled  = ( 'yes' === (string) ( $settings['webhook_enabled'] ?? 'no' ) );
		$url      = esc_url_raw( trim( (string) ( $settings['webhook_url'] ?? '' ) ) );

		if ( ! $force && ! $enabled ) {
			return array(
				'sent'        => false,
				'status_code' => 0,
				'message'     => __( 'Webhooks are disabled.', 'certibill-for-factur-x-and-woocommerce' ),
			);
		}

		$subscribed_events = (array) ( $settings['webhook_events'] ?? array( 'invoice.generated', 'credit_note.generated' ) );
		if ( ! $force && ! in_array( $event, $subscribed_events, true ) ) {
			return array(
				'sent'        => false,
				'status_code' => 0,
				'message'     => __( 'Event not subscribed.', 'certibill-for-factur-x-and-woocommerce' ),
			);
		}

		if ( '' === $url || ! $this->is_valid_webhook_url( $url ) ) {
			$msg = __( 'Invalid or empty webhook destination URL.', 'certibill-for-factur-x-and-woocommerce' );
			$this->order_meta->save_webhook_status( $order, 'failed', $msg );
			return array(
				'sent'        => false,
				'status_code' => 0,
				'message'     => $msg,
			);
		}

		if ( '' === $xml_abs_path ) {
			$xml_abs_path = $this->plugin->resolve_storage_path( $this->order_meta->get_xml_relative_path( $order ) );
		}
		if ( '' === $pdf_abs_path ) {
			$pdf_abs_path = $this->plugin->resolve_storage_path( $this->order_meta->get_pdf_relative_path( $order ) );
		}

		$payload = $this->build_order_payload( $order, $event, $xml_abs_path, $pdf_abs_path, $settings );
		$secret  = (string) ( $settings['webhook_secret'] ?? '' );

		$delivery = $this->send_signed_request( $url, $secret, $event, $payload );

		if ( $delivery['sent'] ) {
			$this->order_meta->save_webhook_status( $order, 'sent', '' );
		} else {
			$this->order_meta->save_webhook_status( $order, 'failed', $delivery['message'] );
		}

		/**
		 * Fires after a webhook delivery attempt.
		 *
		 * @param array             $delivery Delivery result (`sent`, `status_code`, `message`).
		 * @param WC_Abstract_Order $order    Order or refund.
		 * @param string            $event    Event name.
		 * @param array             $payload  Sent payload array.
		 */
		do_action( 'certibill_after_webhook_dispatched', $delivery, $order, $event, $payload );

		return $delivery;
	}

	/**
	 * Builds the structured JSON webhook payload for an invoice or credit note.
	 *
	 * @param WC_Abstract_Order    $order        Order or refund.
	 * @param string               $event        Event name.
	 * @param string               $xml_abs_path XML file path.
	 * @param string               $pdf_abs_path PDF file path.
	 * @param array<string, mixed> $settings     Plugin settings.
	 * @return array<string, mixed>
	 */
	public function build_order_payload( WC_Abstract_Order $order, string $event, string $xml_abs_path, string $pdf_abs_path, array $settings ): array {
		$invoice_data   = $this->plugin->xml_builder()->extract_invoice_data( $order );
		$include_base64 = ( 'yes' === (string) ( $settings['webhook_include_base64'] ?? 'yes' ) );

		$files = array(
			'xml_filename'     => 'factur-x.xml',
			'xml_sha256'       => $this->order_meta->get_xml_hash( $order ),
			'xml_download_url' => $this->plugin->get_download_url( $order->get_id(), 'xml' ),
			'pdf_download_url' => $this->plugin->get_download_url( $order->get_id(), 'pdf' ),
			'xml_base64'       => null,
			'pdf_base64'       => null,
		);

		if ( $include_base64 ) {
			if ( '' !== $xml_abs_path && is_file( $xml_abs_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading verified local plugin storage file.
				$xml_raw = file_get_contents( $xml_abs_path );
				if ( false !== $xml_raw ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by webhook JSON transport for Factur-X XML payload.
					$files['xml_base64'] = base64_encode( $xml_raw );
				}
			}
			if ( '' !== $pdf_abs_path && is_file( $pdf_abs_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading verified local plugin storage file.
				$pdf_raw = file_get_contents( $pdf_abs_path );
				if ( false !== $pdf_raw ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by webhook JSON transport for PDF/A-3 binary payload.
					$files['pdf_base64'] = base64_encode( $pdf_raw );
				}
			}
		}

		$payload = array(
			'schema_version' => '1.0',
			'event'          => $event,
			'sent_at'        => gmdate( 'c' ),
			'site_url'       => home_url( '/' ),
			'document'       => $invoice_data['document'],
			'seller'         => $invoice_data['seller'],
			'buyer'          => $invoice_data['buyer'],
			'lines'          => $invoice_data['lines'],
			'tax_breakdown'  => $invoice_data['tax_breakdown'],
			'totals'         => $invoice_data['totals'],
			'payment'        => $invoice_data['payment'],
			'files'          => $files,
		);

		/**
		 * Filter the outgoing webhook payload before JSON encoding and HMAC signing.
		 *
		 * @param array             $payload Structured payload.
		 * @param WC_Abstract_Order $order   Order or refund.
		 * @param string            $event   Event name.
		 */
		return (array) apply_filters( 'certibill_webhook_payload', $payload, $order, $event );
	}

	/**
	 * Signs and sends a JSON payload via HTTP POST with `X-CertiBill-Signature` (HMAC-SHA256).
	 *
	 * @param string               $url     Destination HTTPS/HTTP URL.
	 * @param string               $secret  HMAC secret key.
	 * @param string               $event   Event name header value.
	 * @param array<string, mixed> $payload Payload array.
	 * @return array{sent: bool, status_code: int, message: string, duration_ms: int, signature: string, response_body: string}
	 */
	public function send_signed_request( string $url, string $secret, string $event, array $payload ): array {
		$json_body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json_body ) {
			return array(
				'sent'          => false,
				'status_code'   => 0,
				'message'       => __( 'Unable to encode webhook JSON payload.', 'certibill-for-factur-x-and-woocommerce' ),
				'duration_ms'   => 0,
				'signature'     => '',
				'response_body' => '',
			);
		}

		$timestamp = (string) time();
		$hmac      = hash_hmac( 'sha256', $json_body, $secret );
		$signature = 'sha256=' . $hmac;

		$args = array(
			'method'      => 'POST',
			'timeout'     => 15,
			'redirection' => 2,
			'httpversion' => '1.1',
			'blocking'    => true,
			'headers'     => array(
				'Content-Type'          => 'application/json; charset=utf-8',
				'Accept'                => 'application/json',
				'User-Agent'            => 'CertiBill/' . ( defined( 'CERTIBILL_VERSION' ) ? CERTIBILL_VERSION : '1.0.0' ),
				'X-CertiBill-Event'     => $event,
				'X-CertiBill-Timestamp' => $timestamp,
				'X-CertiBill-Signature' => $signature,
			),
			'body'        => $json_body,
		);

		$start = microtime( true );

		/**
		 * Allows overriding HTTP transport (e.g., internal self-hosted ERP on a private LAN).
		 * By default uses WordPress SSRF-safe `wp_safe_remote_post()`.
		 *
		 * @param bool   $use_safe_post True by default.
		 * @param string $url           Destination URL.
		 */
		$use_safe = (bool) apply_filters( 'certibill_webhook_use_safe_remote_post', true, $url );
		$response = $use_safe ? wp_safe_remote_post( $url, $args ) : wp_remote_post( $url, $args );

		$duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$error_msg = $response->get_error_message();
			$this->log_message( 'error', sprintf( 'Webhook (%s) to %s failed: %s', $event, $url, $error_msg ) );
			return array(
				'sent'          => false,
				'status_code'   => 0,
				'message'       => $error_msg,
				'duration_ms'   => $duration_ms,
				'signature'     => $signature,
				'response_body' => '',
			);
		}

		$status_code   = (int) wp_remote_retrieve_response_code( $response );
		$response_body = substr( (string) wp_remote_retrieve_body( $response ), 0, 500 );
		$is_success    = ( $status_code >= 200 && $status_code < 300 );

		if ( ! $is_success ) {
			$error_msg = sprintf(
				/* translators: %d: HTTP status code. */
				__( 'Endpoint returned HTTP %d.', 'certibill-for-factur-x-and-woocommerce' ),
				$status_code
			);
			$this->log_message( 'warning', sprintf( 'Webhook (%s) to %s returned HTTP %d: %s', $event, $url, $status_code, $response_body ) );
		} else {
			$error_msg = sprintf(
				/* translators: 1: HTTP status code, 2: duration in milliseconds. */
				__( 'Webhook delivered successfully (HTTP %1$d in %2$d ms).', 'certibill-for-factur-x-and-woocommerce' ),
				$status_code,
				$duration_ms
			);
			$this->log_message( 'info', sprintf( 'Webhook (%s) delivered to %s (HTTP %d, %dms).', $event, $url, $status_code, $duration_ms ) );
		}

		return array(
			'sent'          => $is_success,
			'status_code'   => $status_code,
			'message'       => $error_msg,
			'duration_ms'   => $duration_ms,
			'signature'     => $signature,
			'response_body' => $response_body,
		);
	}

	/**
	 * Admin AJAX handler for the "Send Test Webhook" button.
	 */
	public function handle_test_webhook_ajax(): void {
		check_ajax_referer( 'certibill_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'certibill-for-factur-x-and-woocommerce' ) ), 403 );
		}

		$settings = $this->plugin->get_settings();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() above.
		$posted_url    = isset( $_POST['webhook_url'] ) ? trim( esc_url_raw( wp_unslash( $_POST['webhook_url'] ) ) ) : '';
		$posted_secret = isset( $_POST['webhook_secret'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['webhook_secret'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$url    = '' !== $posted_url ? $posted_url : esc_url_raw( trim( (string) ( $settings['webhook_url'] ?? '' ) ) );
		$secret = '' !== $posted_secret ? $posted_secret : (string) ( $settings['webhook_secret'] ?? '' );

		if ( '' === $url || ! $this->is_valid_webhook_url( $url ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Please enter a valid http(s) webhook URL before testing.', 'certibill-for-factur-x-and-woocommerce' ) ),
				400
			);
		}

		$sample_xml   = '<?xml version="1.0" encoding="UTF-8"?><rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"><rsm:ExchangedDocument><ram:ID xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100">FA-TEST-00001</ram:ID></rsm:ExchangedDocument></rsm:CrossIndustryInvoice>';
		$test_payload = array(
			'schema_version' => '1.0',
			'event'          => 'webhook.test',
			'test'           => true,
			'sent_at'        => gmdate( 'c' ),
			'site_url'       => home_url( '/' ),
			'document'       => array(
				'order_id'       => 0,
				'number'         => 'FA-' . gmdate( 'Y' ) . '-00000',
				'type_code'      => OrderMeta::TYPE_INVOICE,
				'is_credit_note' => false,
				'profile'        => (string) ( $settings['facturx_profile'] ?? 'EN16931' ),
				'issue_date'     => gmdate( 'Y-m-d' ),
				'currency'       => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR',
			),
			'seller'         => array(
				'name'       => (string) ( $settings['seller_name'] ?? get_bloginfo( 'name' ) ),
				'siren'      => (string) ( $settings['seller_siren'] ?? '552032534' ),
				'vat_number' => (string) ( $settings['seller_vat_number'] ?? '' ),
				'country'    => (string) ( $settings['seller_country'] ?? 'FR' ),
			),
			'buyer'          => array(
				'customer_type' => 'business',
				'name'          => 'ACME Test SAS',
				'siren'         => '732829320',
				'country'       => 'FR',
			),
			'tax_breakdown'  => array(
				array(
					'category_code'     => 'S',
					'rate_percent'      => 20.0,
					'basis_amount'      => 100.00,
					'calculated_amount' => 20.00,
				),
			),
			'totals'         => array(
				'tax_basis_total_amount' => 100.00,
				'tax_total_amount'       => 20.00,
				'grand_total_amount'     => 120.00,
			),
			'files'          => array(
				'xml_filename' => 'factur-x.xml',
				'xml_sha256'   => hash( 'sha256', $sample_xml ),
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 encoding of sample XML for webhook test payload.
				'xml_base64'   => base64_encode( $sample_xml ),
				'pdf_base64'   => null,
			),
		);

		$result = $this->send_signed_request( $url, $secret, 'webhook.test', $test_payload );

		if ( $result['sent'] ) {
			wp_send_json_success( $result );
		}

		wp_send_json_error( $result, 502 );
	}

	/**
	 * Validates that a webhook destination uses http or https scheme with a valid host.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private function is_valid_webhook_url( string $url ): bool {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		return in_array( strtolower( (string) $parsed['scheme'] ), array( 'http', 'https' ), true );
	}

	/**
	 * Writes an entry to WooCommerce logger when available.
	 *
	 * @param string $level   Log level (info, warning, error).
	 * @param string $message Log text.
	 */
	private function log_message( string $level, string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'certibill-for-factur-x-and-woocommerce' ) );
		}
	}
}
