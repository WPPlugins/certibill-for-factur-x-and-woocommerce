<?php
/**
 * HPOS-safe order & refund metadata manager and atomic sequential numbering.
 *
 * Strictly uses WooCommerce CRUD methods (`$order->get_meta()`,
 * `$order->update_meta_data()`, `$order->delete_meta_data()`, `$order->save()`).
 * Compatible with High-Performance Order Storage (HPOS).
 *
 * @package CertiBill
 */

namespace CertiBill\Core;

use WC_Abstract_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages Factur-X metadata on WooCommerce orders and refunds (HPOS compatible).
 */
final class OrderMeta {

	/**
	 * Document & Factur-X meta keys.
	 */
	public const META_DOC_NUMBER   = '_certibill_document_number';
	public const META_DOC_TYPE     = '_certibill_document_type';
	public const META_ISSUE_DATE   = '_certibill_issue_date';
	public const META_PROFILE      = '_certibill_profile';
	public const META_XML_PATH     = '_certibill_xml_path';
	public const META_PDF_PATH     = '_certibill_pdf_path';
	public const META_XML_HASH     = '_certibill_xml_sha256';
	public const META_GENERATED_AT = '_certibill_generated_at';

	/**
	 * Compliance audit meta keys.
	 */
	public const META_COMPLIANCE_STATUS   = '_certibill_compliance_status';
	public const META_COMPLIANCE_ERRORS   = '_certibill_compliance_errors';
	public const META_COMPLIANCE_WARNINGS = '_certibill_compliance_warnings';
	public const META_COMPLIANCE_CHECKED  = '_certibill_compliance_checked_at';

	/**
	 * B2B Checkout meta keys.
	 */
	public const META_CUSTOMER_TYPE = '_certibill_customer_type';
	public const META_SIREN         = '_certibill_siren';
	public const META_SIRET         = '_certibill_siret';
	public const META_VAT_NUMBER    = '_certibill_vat_number';
	public const META_ROUTING_CODE  = '_certibill_routing_code';

	/**
	 * Webhook delivery tracking meta keys.
	 */
	public const META_WEBHOOK_STATUS  = '_certibill_webhook_last_status';
	public const META_WEBHOOK_SENT_AT = '_certibill_webhook_last_sent_at';
	public const META_WEBHOOK_ERROR   = '_certibill_webhook_last_error';

	/**
	 * Option name storing annual sequential counters.
	 */
	public const SEQUENCE_OPTION = 'certibill_sequence_counters';

	/**
	 * Compliance statuses.
	 */
	public const STATUS_COMPLIANT = 'compliant';
	public const STATUS_WARNING   = 'warning';
	public const STATUS_ERROR     = 'error';
	public const STATUS_PENDING   = 'pending';

	/**
	 * Document type codes (UN/CEFACT UNTDID 1001).
	 */
	public const TYPE_INVOICE     = '380';
	public const TYPE_CREDIT_NOTE = '381';

	/**
	 * Reads a string meta value from an order or refund.
	 *
	 * @param WC_Abstract_Order $order Order or refund instance.
	 * @param string            $key   Meta key.
	 * @return string
	 */
	public function get_string( WC_Abstract_Order $order, string $key ): string {
		$value = $order->get_meta( $key, true );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Reads a JSON-decoded array meta value from an order or refund.
	 *
	 * @param WC_Abstract_Order $order Order or refund instance.
	 * @param string            $key   Meta key.
	 * @return array<int|string, mixed>
	 */
	public function get_array( WC_Abstract_Order $order, string $key ): array {
		$value = $order->get_meta( $key, true );
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && '' !== $value ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		return array();
	}

	/**
	 * Returns the assigned Factur-X invoice or credit note number.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return string
	 */
	public function get_document_number( WC_Abstract_Order $order ): string {
		return $this->get_string( $order, self::META_DOC_NUMBER );
	}

	/**
	 * Returns the UNTDID 1001 type code ('380' or '381').
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return string
	 */
	public function get_document_type( WC_Abstract_Order $order ): string {
		$stored = $this->get_string( $order, self::META_DOC_TYPE );
		if ( '' !== $stored ) {
			return $stored;
		}
		return $order instanceof \WC_Order_Refund ? self::TYPE_CREDIT_NOTE : self::TYPE_INVOICE;
	}

	/**
	 * Returns the ISO 8601 issue date (YYYY-MM-DD) for the document.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return string
	 */
	public function get_issue_date( WC_Abstract_Order $order ): string {
		return $this->get_string( $order, self::META_ISSUE_DATE );
	}

	/**
	 * Returns the stored Factur-X profile ('EN16931' or 'BASIC').
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return string
	 */
	public function get_profile( WC_Abstract_Order $order ): string {
		return $this->get_string( $order, self::META_PROFILE );
	}

	/**
	 * Returns the stored relative path (inside the protected storage dir) for the XML file.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return string
	 */
	public function get_xml_relative_path( WC_Abstract_Order $order ): string {
		return $this->get_string( $order, self::META_XML_PATH );
	}

	/**
	 * Returns the stored relative path (inside the protected storage dir) for the PDF/A-3 file.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return string
	 */
	public function get_pdf_relative_path( WC_Abstract_Order $order ): string {
		return $this->get_string( $order, self::META_PDF_PATH );
	}

	/**
	 * Returns the SHA-256 hash of the generated XML.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return string
	 */
	public function get_xml_hash( WC_Abstract_Order $order ): string {
		return $this->get_string( $order, self::META_XML_HASH );
	}

	/**
	 * Returns whether this order/refund already has a generated Factur-X document.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return bool
	 */
	public function has_document( WC_Abstract_Order $order ): bool {
		return '' !== $this->get_document_number( $order ) && '' !== $this->get_pdf_relative_path( $order );
	}

	/**
	 * Persists generated Factur-X document metadata via HPOS CRUD.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @param array{
	 *     number: string,
	 *     type: string,
	 *     issue_date: string,
	 *     profile: string,
	 *     xml_path: string,
	 *     pdf_path: string,
	 *     xml_hash: string
	 * }                        $data Document metadata.
	 */
	public function save_document_meta( WC_Abstract_Order $order, array $data ): void {
		$order->update_meta_data( self::META_DOC_NUMBER, sanitize_text_field( $data['number'] ) );
		$order->update_meta_data( self::META_DOC_TYPE, sanitize_text_field( $data['type'] ) );
		$order->update_meta_data( self::META_ISSUE_DATE, sanitize_text_field( $data['issue_date'] ) );
		$order->update_meta_data( self::META_PROFILE, sanitize_text_field( $data['profile'] ) );
		$order->update_meta_data( self::META_XML_PATH, sanitize_text_field( $data['xml_path'] ) );
		$order->update_meta_data( self::META_PDF_PATH, sanitize_text_field( $data['pdf_path'] ) );
		$order->update_meta_data( self::META_XML_HASH, sanitize_text_field( $data['xml_hash'] ) );
		$order->update_meta_data( self::META_GENERATED_AT, gmdate( 'c' ) );
		$order->save();
	}

	/**
	 * Persists EN 16931 compliance validation results via HPOS CRUD.
	 *
	 * @param WC_Abstract_Order                                                                                  $order  Order or refund.
	 * @param array{status: string, errors: array<int, mixed>, warnings: array<int, mixed>, checked_at?: string} $result Validation result.
	 */
	public function save_compliance_result( WC_Abstract_Order $order, array $result ): void {
		$allowed = array( self::STATUS_COMPLIANT, self::STATUS_WARNING, self::STATUS_ERROR, self::STATUS_PENDING );
		$status  = in_array( $result['status'] ?? '', $allowed, true ) ? $result['status'] : self::STATUS_PENDING;

		$order->update_meta_data( self::META_COMPLIANCE_STATUS, $status );
		$order->update_meta_data( self::META_COMPLIANCE_ERRORS, wp_json_encode( array_values( $result['errors'] ?? array() ) ) );
		$order->update_meta_data( self::META_COMPLIANCE_WARNINGS, wp_json_encode( array_values( $result['warnings'] ?? array() ) ) );
		$order->update_meta_data( self::META_COMPLIANCE_CHECKED, $result['checked_at'] ?? gmdate( 'c' ) );
		$order->save();
	}

	/**
	 * Returns stored compliance status and diagnostic lists.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return array{status: string, errors: array<int, array<string, string>>, warnings: array<int, array<string, string>>, checked_at: string}
	 */
	public function get_compliance_result( WC_Abstract_Order $order ): array {
		$status = $this->get_string( $order, self::META_COMPLIANCE_STATUS );
		if ( '' === $status ) {
			$status = self::STATUS_PENDING;
		}

		return array(
			'status'     => $status,
			'errors'     => $this->get_array( $order, self::META_COMPLIANCE_ERRORS ),
			'warnings'   => $this->get_array( $order, self::META_COMPLIANCE_WARNINGS ),
			'checked_at' => $this->get_string( $order, self::META_COMPLIANCE_CHECKED ),
		);
	}

	/**
	 * Returns customer B2B fields stored on an order (resolving parent order for refunds).
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return array{customer_type: string, siren: string, siret: string, vat_number: string, routing_code: string}
	 */
	public function get_b2b_fields( WC_Abstract_Order $order ): array {
		$target = $order;
		if ( $order instanceof \WC_Order_Refund ) {
			$parent = wc_get_order( $order->get_parent_id() );
			if ( $parent instanceof WC_Abstract_Order ) {
				$target = $parent;
			}
		}

		$customer_type = $this->get_string( $target, self::META_CUSTOMER_TYPE );
		$siren         = $this->get_string( $target, self::META_SIREN );
		$siret         = $this->get_string( $target, self::META_SIRET );
		$vat_number    = $this->get_string( $target, self::META_VAT_NUMBER );
		$routing_code  = $this->get_string( $target, self::META_ROUTING_CODE );

		// Fallback to WooCommerce Additional Checkout Fields API metadata if present.
		if ( '' === $customer_type ) {
			$customer_type = $this->get_string( $target, '_wc_billing/certibill/customer-type' );
		}
		if ( '' === $siret && '' === $siren ) {
			$block_id = preg_replace( '/\D+/', '', $this->get_string( $target, '_wc_billing/certibill/siren-siret' ) ) ?? '';
			if ( 14 === strlen( $block_id ) ) {
				$siret = $block_id;
				$siren = substr( $block_id, 0, 9 );
			} elseif ( 9 === strlen( $block_id ) ) {
				$siren = $block_id;
			}
		}
		if ( '' === $vat_number ) {
			$vat_number = strtoupper( preg_replace( '/\s+/', '', $this->get_string( $target, '_wc_billing/certibill/vat-number' ) ) ?? '' );
		}
		if ( '' === $routing_code ) {
			$routing_code = $this->get_string( $target, '_wc_billing/certibill/routing-code' );
		}

		if ( '' === $customer_type ) {
			$has_b2b_signal = ( '' !== $siren || '' !== $siret || '' !== $vat_number );
			if ( ! $has_b2b_signal && method_exists( $target, 'get_billing_company' ) && '' !== trim( (string) $target->get_billing_company() ) ) {
				$has_b2b_signal = true;
			}
			$customer_type = $has_b2b_signal ? 'business' : 'individual';
		}

		return array(
			'customer_type' => 'business' === $customer_type ? 'business' : 'individual',
			'siren'         => $siren,
			'siret'         => $siret,
			'vat_number'    => $vat_number,
			'routing_code'  => $routing_code,
		);
	}

	/**
	 * Saves sanitized B2B checkout fields to an order using HPOS CRUD.
	 *
	 * @param WC_Abstract_Order    $order  Order instance.
	 * @param array<string, mixed> $fields Raw field values.
	 * @param bool                 $save   Whether to call `$order->save()` immediately.
	 */
	public function save_b2b_fields( WC_Abstract_Order $order, array $fields, bool $save = true ): void {
		$customer_type = ( isset( $fields['customer_type'] ) && 'business' === $fields['customer_type'] ) ? 'business' : 'individual';
		$raw_id        = isset( $fields['siren_siret'] ) ? (string) $fields['siren_siret'] : '';
		$digits        = preg_replace( '/\D+/', '', $raw_id ) ?? '';

		$siren = '';
		$siret = '';

		if ( '' !== $digits ) {
			if ( 14 === strlen( $digits ) ) {
				$siret = $digits;
				$siren = substr( $digits, 0, 9 );
			} elseif ( 9 === strlen( $digits ) ) {
				$siren = $digits;
			} else {
				$siren = substr( $digits, 0, 9 );
			}
		} else {
			$siren = preg_replace( '/\D+/', '', (string) ( $fields['siren'] ?? '' ) ) ?? '';
			$siret = preg_replace( '/\D+/', '', (string) ( $fields['siret'] ?? '' ) ) ?? '';
			if ( 14 === strlen( $siret ) && '' === $siren ) {
				$siren = substr( $siret, 0, 9 );
			}
		}

		$vat_number   = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $fields['vat_number'] ?? '' ) ) ?? '' );
		$routing_code = sanitize_text_field( (string) ( $fields['routing_code'] ?? '' ) );

		$order->update_meta_data( self::META_CUSTOMER_TYPE, $customer_type );
		$order->update_meta_data( self::META_SIREN, $siren );
		$order->update_meta_data( self::META_SIRET, $siret );
		$order->update_meta_data( self::META_VAT_NUMBER, $vat_number );
		$order->update_meta_data( self::META_ROUTING_CODE, $routing_code );

		if ( $save ) {
			$order->save();
		}
	}

	/**
	 * Saves the last webhook delivery attempt status via HPOS CRUD.
	 *
	 * @param WC_Abstract_Order $order  Order or refund.
	 * @param string            $status Status ('sent', 'failed', 'skipped').
	 * @param string            $error  Optional error message.
	 */
	public function save_webhook_status( WC_Abstract_Order $order, string $status, string $error = '' ): void {
		$order->update_meta_data( self::META_WEBHOOK_STATUS, sanitize_key( $status ) );
		$order->update_meta_data( self::META_WEBHOOK_SENT_AT, gmdate( 'c' ) );
		$order->update_meta_data( self::META_WEBHOOK_ERROR, sanitize_text_field( $error ) );
		$order->save();
	}

	/**
	 * Allocates an unalterable sequential invoice or credit note number.
	 *
	 * If the order/refund already has a number assigned, that existing number is
	 * always returned unchanged so legal sequential integrity (anti-fraud law /
	 * French CGI Art. 289) is strictly preserved.
	 *
	 * Uses a MySQL advisory lock (`GET_LOCK`) when available to prevent duplicate
	 * sequence numbers under concurrent requests.
	 *
	 * @param WC_Abstract_Order    $order    Order or refund.
	 * @param string               $doc_type Document type (`380` or `381`).
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return string Allocated number (e.g. `FA-2026-00001`).
	 */
	public function allocate_next_number( WC_Abstract_Order $order, string $doc_type, array $settings ): string {
		$existing = $this->get_document_number( $order );
		if ( '' !== $existing ) {
			return $existing;
		}

		global $wpdb;

		$is_credit = ( self::TYPE_CREDIT_NOTE === $doc_type );
		$prefix    = $is_credit
			? (string) ( $settings['credit_note_prefix'] ?? 'AV' )
			: (string) ( $settings['invoice_prefix'] ?? 'FA' );
		$prefix    = strtoupper( preg_replace( '/[^A-Za-z0-9\-_]/', '', $prefix ) ?? ( $is_credit ? 'AV' : 'FA' ) );
		if ( '' === $prefix ) {
			$prefix = $is_credit ? 'AV' : 'FA';
		}

		$padding   = max( 3, min( 10, absint( $settings['number_padding'] ?? 5 ) ) );
		$year      = gmdate( 'Y' );
		$bucket    = ( $is_credit ? 'credit_note' : 'invoice' ) . '_' . $year;
		$db_prefix = ( isset( $wpdb ) && isset( $wpdb->prefix ) ) ? (string) $wpdb->prefix : 'wp_';
		$lock_name = 'certibill_seq_' . md5( $db_prefix . '_' . $bucket );
		$locked    = false;

		if ( isset( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock guarantees atomic invoice numbering across concurrent PHP workers.
			$lock_result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock_name ) );
			$locked      = ( '1' === (string) $lock_result );
		}

		try {
			// Bypass object cache to read fresh counter value inside the lock.
			wp_cache_delete( self::SEQUENCE_OPTION, 'options' );
			$counters = get_option( self::SEQUENCE_OPTION, array() );
			if ( ! is_array( $counters ) ) {
				$counters = array();
			}

			$start_at = $is_credit
				? max( 1, absint( $settings['credit_note_next_number'] ?? 1 ) )
				: max( 1, absint( $settings['invoice_next_number'] ?? 1 ) );

			$current = isset( $counters[ $bucket ] ) ? absint( $counters[ $bucket ] ) : 0;
			$next    = max( $current + 1, $start_at );

			$counters[ $bucket ] = $next;
			update_option( self::SEQUENCE_OPTION, $counters, false );

			$formatted = sprintf(
				'%s-%s-%s',
				$prefix,
				$year,
				str_pad( (string) $next, $padding, '0', STR_PAD_LEFT )
			);

			/**
			 * Filter the allocated sequential document number before it is persisted.
			 *
			 * @param string            $formatted Formatted number.
			 * @param WC_Abstract_Order $order     Order or refund.
			 * @param string            $doc_type  Document type ('380' or '381').
			 * @param int               $next      Numeric sequence value.
			 * @param string            $year      4-digit year.
			 */
			$formatted = (string) apply_filters( 'certibill_allocated_document_number', $formatted, $order, $doc_type, $next, $year );

			// Persist immediately on the order so even if PDF rendering later retries, the sequence stays intact.
			$order->update_meta_data( self::META_DOC_NUMBER, sanitize_text_field( $formatted ) );
			$order->update_meta_data( self::META_DOC_TYPE, $doc_type );
			$order->save();

			return $formatted;
		} finally {
			if ( $locked && isset( $wpdb ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases advisory lock acquired above.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
			}
		}
	}

	/**
	 * Returns the current annual sequence counter for a document type.
	 *
	 * @param string $doc_type Document type ('380' or '381').
	 * @param string $year     Optional 4-digit year (defaults to current year).
	 * @return int
	 */
	public function get_current_counter( string $doc_type, string $year = '' ): int {
		$year     = '' !== $year ? $year : gmdate( 'Y' );
		$bucket   = ( self::TYPE_CREDIT_NOTE === $doc_type ? 'credit_note' : 'invoice' ) . '_' . $year;
		$counters = get_option( self::SEQUENCE_OPTION, array() );

		return is_array( $counters ) && isset( $counters[ $bucket ] ) ? absint( $counters[ $bucket ] ) : 0;
	}
}
