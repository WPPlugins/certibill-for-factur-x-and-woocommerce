<?php
/**
 * B2C / Multi-VAT / OSS E-Reporting Summary Exporter (CSV & Structured XML).
 *
 * Queries WooCommerce orders and refunds exclusively through HPOS-compatible
 * `wc_get_orders()` API, aggregates B2C transactions by destination country,
 * tax regime (Domestic FR / EU OSS / Non-EU Export), VAT rate, and payment method,
 * and exports both formula-safe UTF-8 CSV and structured XML reports.
 *
 * @package CertiBill
 */

namespace CertiBill\Automation;

use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use CertiBill\Generator\ComplianceValidator;
use DOMDocument;
use DOMElement;
use WC_Abstract_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compiles and exports B2C e-reporting summaries in CSV and XML formats.
 */
final class EReportingExporter {

	/**
	 * Admin-post action for downloading e-reporting exports.
	 */
	public const EXPORT_ACTION = 'certibill_export_ereporting';

	/**
	 * Nonce action name.
	 */
	public const NONCE_ACTION = 'certibill_ereporting_export';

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
	 * Registers admin export endpoint.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( $this, 'handle_export_request' ) );
	}

	/**
	 * Handles the authenticated admin_post export download request.
	 */
	public function handle_export_request(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to export e-reporting data.', 'certibill-for-factur-x-and-woocommerce' ), 403 );
		}

		check_admin_referer( self::NONCE_ACTION );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified via check_admin_referer() above.
		$start_date = isset( $_POST['start_date'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['start_date'] ) ) : gmdate( 'Y-m-01' );
		$end_date   = isset( $_POST['end_date'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['end_date'] ) ) : gmdate( 'Y-m-d' );
		$scope      = isset( $_POST['scope'] ) ? sanitize_key( (string) wp_unslash( $_POST['scope'] ) ) : 'b2c_only';
		$format     = isset( $_POST['export_format'] ) ? sanitize_key( (string) wp_unslash( $_POST['export_format'] ) ) : 'csv';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! in_array( $scope, array( 'b2c_only', 'all_sales' ), true ) ) {
			$scope = 'b2c_only';
		}
		if ( ! in_array( $format, array( 'csv', 'xml' ), true ) ) {
			$format = 'csv';
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ) {
			$start_date = gmdate( 'Y-m-01' );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ) {
			$end_date = gmdate( 'Y-m-d' );
		}
		if ( $start_date > $end_date ) {
			$tmp        = $start_date;
			$start_date = $end_date;
			$end_date   = $tmp;
		}

		$report = $this->compile_report( $start_date, $end_date, $scope );

		if ( 'xml' === $format ) {
			$xml_output = $this->build_structured_xml( $report );
			$this->stream_download(
				$xml_output,
				sprintf( 'certibill-ereporting-%s-to-%s.xml', $start_date, $end_date ),
				'application/xml; charset=UTF-8'
			);
		}

		$csv_output = $this->render_csv( $report );
		$this->stream_download(
			$csv_output,
			sprintf( 'certibill-ereporting-%s-to-%s.csv', $start_date, $end_date ),
			'text/csv; charset=UTF-8'
		);
	}

	/**
	 * Aggregates orders and refunds for the specified period via HPOS-safe `wc_get_orders()`.
	 *
	 * @param string $start_date Period start (`YYYY-MM-DD`).
	 * @param string $end_date   Period end (`YYYY-MM-DD`).
	 * @param string $scope      `b2c_only` (default) or `all_sales`.
	 * @return array{
	 *     period: array{start_date: string, end_date: string, scope: string, generated_at: string},
	 *     seller: array<string, string>,
	 *     rows: array<int, array<string, mixed>>,
	 *     totals: array{documents: int, net_ht: float, vat: float, gross_ttc: float}
	 * }
	 */
	public function compile_report( string $start_date, string $end_date, string $scope = 'b2c_only' ): array {
		$settings       = $this->plugin->get_settings();
		$seller_country = strtoupper( (string) ( $settings['seller_country'] ?? 'FR' ) );
		$statuses       = (array) apply_filters( 'certibill_ereporting_order_statuses', array( 'wc-processing', 'wc-completed', 'wc-refunded' ) );

		$buckets    = array();
		$total_docs = 0;
		$total_ht   = 0.0;
		$total_vat  = 0.0;
		$total_ttc  = 0.0;
		$page       = 1;
		$per_page   = 100;

		do {
			$orders = wc_get_orders(
				array(
					'type'         => array( 'shop_order', 'shop_order_refund' ),
					'status'       => $statuses,
					'date_created' => $start_date . '...' . $end_date,
					'limit'        => $per_page,
					'page'         => $page,
					'orderby'      => 'date',
					'order'        => 'ASC',
					'return'       => 'objects',
				)
			);

			if ( empty( $orders ) ) {
				break;
			}

			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Abstract_Order ) {
					continue;
				}

				$b2b = $this->order_meta->get_b2b_fields( $order );
				if ( 'b2c_only' === $scope && 'business' === $b2b['customer_type'] ) {
					continue;
				}

				$is_refund = ( $order instanceof WC_Order_Refund );
				$sign      = $is_refund ? -1.0 : 1.0;
				$data      = $this->plugin->xml_builder()->extract_invoice_data( $order );

				$buyer_country = strtoupper( (string) ( $data['buyer']['country'] ?: $seller_country ) );
				$regime        = $this->determine_tax_regime( $seller_country, $buyer_country, $b2b['customer_type'] );
				$currency      = (string) $data['document']['currency'];
				$pay_method    = (string) ( $data['payment']['method_id'] ?: 'other' );
				$pay_label     = (string) ( $data['payment']['means_label'] ?: $pay_method );
				$doc_kind      = $is_refund ? 'CREDIT_NOTE_381' : 'INVOICE_380';
				$period_month  = substr( (string) $data['document']['issue_date'], 0, 7 );

				++$total_docs;

				foreach ( $data['tax_breakdown'] as $tax ) {
					$cat  = (string) $tax['category_code'];
					$rate = number_format( (float) $tax['rate_percent'], 2, '.', '' );
					$ht   = round( $sign * (float) $tax['basis_amount'], 2 );
					$vat  = round( $sign * (float) $tax['calculated_amount'], 2 );
					$ttc  = round( $ht + $vat, 2 );

					$key = implode( '|', array( $period_month, $buyer_country, $regime, $doc_kind, $cat, $rate, $pay_method, $currency ) );

					if ( ! isset( $buckets[ $key ] ) ) {
						$buckets[ $key ] = array(
							'period'         => $period_month,
							'country'        => $buyer_country,
							'tax_regime'     => $regime,
							'document_type'  => $doc_kind,
							'vat_category'   => $cat,
							'vat_rate'       => (float) $tax['rate_percent'],
							'payment_method' => $pay_label,
							'payment_code'   => (string) $data['payment']['means_code'],
							'currency'       => $currency,
							'transactions'   => 0,
							'total_ht'       => 0.0,
							'total_vat'      => 0.0,
							'total_ttc'      => 0.0,
						);
					}

					$buckets[ $key ]['transactions'] += 1;
					$buckets[ $key ]['total_ht']      = round( $buckets[ $key ]['total_ht'] + $ht, 2 );
					$buckets[ $key ]['total_vat']     = round( $buckets[ $key ]['total_vat'] + $vat, 2 );
					$buckets[ $key ]['total_ttc']     = round( $buckets[ $key ]['total_ttc'] + $ttc, 2 );

					$total_ht  = round( $total_ht + $ht, 2 );
					$total_vat = round( $total_vat + $vat, 2 );
					$total_ttc = round( $total_ttc + $ttc, 2 );
				}
			}

			$batch_count = count( $orders );
			++$page;
		} while ( $batch_count === $per_page );

		ksort( $buckets );

		return array(
			'period' => array(
				'start_date'   => $start_date,
				'end_date'     => $end_date,
				'scope'        => $scope,
				'generated_at' => gmdate( 'c' ),
			),
			'seller' => array(
				'name'       => (string) ( $settings['seller_name'] ?? '' ),
				'siren'      => (string) ( $settings['seller_siren'] ?? '' ),
				'vat_number' => (string) ( $settings['seller_vat_number'] ?? '' ),
				'country'    => $seller_country,
			),
			'rows'   => array_values( $buckets ),
			'totals' => array(
				'documents' => $total_docs,
				'net_ht'    => $total_ht,
				'vat'       => $total_vat,
				'gross_ttc' => $total_ttc,
			),
		);
	}

	/**
	 * Renders the compiled e-reporting table as an Excel-friendly UTF-8 CSV with BOM
	 * and formula-injection protection.
	 *
	 * @param array<string, mixed> $report Output from `compile_report()`.
	 * @return string CSV contents.
	 */
	public function render_csv( array $report ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory php://temp buffer for CSV formatting via fputcsv().
		$fh = fopen( 'php://temp', 'r+' );
		if ( false === $fh ) {
			return '';
		}

		// UTF-8 BOM for proper French accent display in Excel.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing UTF-8 BOM to in-memory php://temp stream.
		fwrite( $fh, "\xEF\xBB\xBF" );

		$delimiter = (string) apply_filters( 'certibill_ereporting_csv_delimiter', ';' );

		$headers = array(
			'Period',
			'Seller_SIREN',
			'Destination_Country',
			'Tax_Regime',
			'Document_Type',
			'VAT_Category',
			'VAT_Rate_Percent',
			'Payment_Method',
			'Payment_UNTDID_Code',
			'Currency',
			'Transaction_Count',
			'Total_HT',
			'Total_VAT',
			'Total_TTC',
		);

		fputcsv( $fh, $headers, $delimiter );

		$seller_siren = (string) ( $report['seller']['siren'] ?? '' );

		foreach ( $report['rows'] as $row ) {
			$line = array(
				$this->escape_csv_cell( (string) $row['period'] ),
				$this->escape_csv_cell( $seller_siren ),
				$this->escape_csv_cell( (string) $row['country'] ),
				$this->escape_csv_cell( (string) $row['tax_regime'] ),
				$this->escape_csv_cell( (string) $row['document_type'] ),
				$this->escape_csv_cell( (string) $row['vat_category'] ),
				number_format( (float) $row['vat_rate'], 2, '.', '' ),
				$this->escape_csv_cell( (string) $row['payment_method'] ),
				$this->escape_csv_cell( (string) $row['payment_code'] ),
				$this->escape_csv_cell( (string) $row['currency'] ),
				(string) (int) $row['transactions'],
				number_format( (float) $row['total_ht'], 2, '.', '' ),
				number_format( (float) $row['total_vat'], 2, '.', '' ),
				number_format( (float) $row['total_ttc'], 2, '.', '' ),
			);
			fputcsv( $fh, $line, $delimiter );
		}

		rewind( $fh );
		$csv = (string) stream_get_contents( $fh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing in-memory php://temp stream.
		fclose( $fh );

		return $csv;
	}

	/**
	 * Builds a structured e-reporting XML payload.
	 *
	 * @param array<string, mixed> $report Output from `compile_report()`.
	 * @return string UTF-8 XML document.
	 */
	public function build_structured_xml( array $report ): string {
		$dom = new DOMDocument( '1.0', 'UTF-8' );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native PHP DOMDocument property.
		$dom->formatOutput = true;

		$root = $dom->createElement( 'EReportingTransactionSummary' );
		$root->setAttribute( 'schemaVersion', '1.0' );
		$root->setAttribute( 'generatedAt', (string) $report['period']['generated_at'] );
		$dom->appendChild( $root );

		$header = $dom->createElement( 'ReportHeader' );
		$this->append_text_element( $dom, $header, 'SellerName', (string) $report['seller']['name'] );
		$this->append_text_element( $dom, $header, 'SellerSIREN', (string) $report['seller']['siren'] );
		$this->append_text_element( $dom, $header, 'SellerVAT', (string) $report['seller']['vat_number'] );
		$this->append_text_element( $dom, $header, 'PeriodStart', (string) $report['period']['start_date'] );
		$this->append_text_element( $dom, $header, 'PeriodEnd', (string) $report['period']['end_date'] );
		$this->append_text_element( $dom, $header, 'Scope', (string) $report['period']['scope'] );
		$root->appendChild( $header );

		$groups = $dom->createElement( 'AggregatedTransactions' );
		foreach ( $report['rows'] as $row ) {
			$tx = $dom->createElement( 'TransactionGroup' );
			$this->append_text_element( $dom, $tx, 'Period', (string) $row['period'] );
			$this->append_text_element( $dom, $tx, 'CountryCode', (string) $row['country'] );
			$this->append_text_element( $dom, $tx, 'TaxRegime', (string) $row['tax_regime'] );
			$this->append_text_element( $dom, $tx, 'DocumentType', (string) $row['document_type'] );
			$this->append_text_element( $dom, $tx, 'VATCategory', (string) $row['vat_category'] );
			$this->append_text_element( $dom, $tx, 'VATRate', number_format( (float) $row['vat_rate'], 2, '.', '' ) );
			$this->append_text_element( $dom, $tx, 'PaymentMeansCode', (string) $row['payment_code'] );
			$this->append_text_element( $dom, $tx, 'Currency', (string) $row['currency'] );
			$this->append_text_element( $dom, $tx, 'TransactionCount', (string) (int) $row['transactions'] );
			$this->append_text_element( $dom, $tx, 'TaxableAmountHT', number_format( (float) $row['total_ht'], 2, '.', '' ) );
			$this->append_text_element( $dom, $tx, 'TaxAmountVAT', number_format( (float) $row['total_vat'], 2, '.', '' ) );
			$this->append_text_element( $dom, $tx, 'GrossAmountTTC', number_format( (float) $row['total_ttc'], 2, '.', '' ) );
			$groups->appendChild( $tx );
		}
		$root->appendChild( $groups );

		/**
		 * Allows developers to customize the e-reporting XML DOM before serialization.
		 *
		 * @param DOMDocument $dom    XML DOMDocument.
		 * @param array       $report Compiled e-reporting summary.
		 */
		do_action( 'certibill_ereporting_xml_dom', $dom, $report );

		return (string) $dom->saveXML();
	}

	/**
	 * Safely appends a child element with an XML-escaped text node.
	 *
	 * @param DOMDocument $dom         DOMDocument instance.
	 * @param DOMElement  $parent_node Parent element.
	 * @param string      $tag         Element tag name.
	 * @param string      $value       Text content.
	 */
	private function append_text_element( DOMDocument $dom, DOMElement $parent_node, string $tag, string $value ): void {
		$el = $dom->createElement( $tag );
		$el->appendChild( $dom->createTextNode( $value ) );
		$parent_node->appendChild( $el );
	}

	/**
	 * Classifies the transaction tax regime for French/EU e-reporting & OSS.
	 *
	 * @param string $seller_country Seller ISO alpha-2 country.
	 * @param string $buyer_country  Buyer ISO alpha-2 country.
	 * @param string $customer_type  'individual' or 'business'.
	 * @return string
	 */
	private function determine_tax_regime( string $seller_country, string $buyer_country, string $customer_type ): string {
		if ( $buyer_country === $seller_country ) {
			return 'business' === $customer_type ? 'DOMESTIC_B2B' : 'DOMESTIC_B2C';
		}
		if ( ComplianceValidator::is_eu_country( $buyer_country ) ) {
			return 'business' === $customer_type ? 'INTRA_EU_B2B' : 'EU_OSS_B2C';
		}
		return 'EXPORT_NON_EU';
	}

	/**
	 * Neutralizes spreadsheet CSV formula injection characters (=, +, -, @, tab, CR).
	 *
	 * @param string $value Raw cell text.
	 * @return string
	 */
	private function escape_csv_cell( string $value ): string {
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Streams an in-memory file safely to the browser and exits.
	 *
	 * @param string $content      Raw file payload.
	 * @param string $filename     Download filename.
	 * @param string $content_type HTTP Content-Type header.
	 */
	private function stream_download( string $content, string $filename, string $content_type ): void {
		nocache_headers();
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . (string) strlen( $content ) );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw downloadable CSV/XML attachment stream.
		echo $content;
		exit;
	}
}
