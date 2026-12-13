<?php
/**
 * Factur-X Hybrid PDF/A-3b Generator & XML Embedder.
 *
 * Uses TCPDF (PDF/A-3b mode with embedded sRGB ICC OutputIntent & Unicode
 * TrueType fonts) + FPDI to produce a compliant hybrid Factur-X PDF/A-3b file
 * embedding `factur-x.xml` with `/AFRelationship /Alternative`, `/Names /EmbeddedFiles`,
 * catalog `/AF` array, and official Factur-X 1.0 XMP extension metadata.
 *
 * @package CertiBill
 */

namespace CertiBill\Generator;

use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use setasign\Fpdi\Tcpdf\Fpdi;
use WC_Abstract_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders invoices/credit notes as PDF/A-3b and embeds Factur-X CII XML + XMP metadata.
 */
final class PdfEmbedder {

	/**
	 * Official Factur-X 1.0 XML attachment filename mandated by FNFE-MPE / FeRD.
	 */
	public const XML_FILENAME = 'factur-x.xml';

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
	 * Generates a complete Factur-X hybrid PDF/A-3b binary string for an order or refund.
	 *
	 * @param WC_Abstract_Order    $order       WooCommerce order or refund.
	 * @param string               $xml_content Valid Factur-X CII XML string.
	 * @param array<string, mixed> $context     Document context (document_number, document_type, issue_date, profile).
	 * @return string Raw PDF/A-3b binary bytes.
	 */
	public function generate( WC_Abstract_Order $order, string $xml_content, array $context = array() ): string {
		$data = $this->plugin->xml_builder()->extract_invoice_data( $order, $context );

		/**
		 * Optional hook allowing a custom template to supply a pre-rendered PDF path
		 * that PdfEmbedder will wrap into PDF/A-3b via FPDI.
		 *
		 * @param string            $custom_pdf_path Empty by default.
		 * @param WC_Abstract_Order $order           WooCommerce order or refund.
		 * @param array             $data            Normalized invoice data.
		 */
		$custom_pdf_path = (string) apply_filters( 'certibill_custom_source_pdf_path', '', $order, $data );
		if ( '' !== $custom_pdf_path && is_file( $custom_pdf_path ) ) {
			return $this->embed_xml_into_existing_pdf(
				$custom_pdf_path,
				$xml_content,
				array(
					'profile'      => (string) $data['document']['profile'],
					'title'        => $this->build_document_title( $data ),
					'author'       => (string) $data['seller']['name'],
					'subject'      => $this->build_document_subject( $data ),
					'xml_filename' => (string) apply_filters( 'certibill_xml_attachment_filename', self::XML_FILENAME, $order ),
				)
			);
		}

		$xml_filename = (string) apply_filters( 'certibill_xml_attachment_filename', self::XML_FILENAME, $order );
		$pdf          = $this->create_pdfa3_instance(
			array(
				'profile'      => (string) $data['document']['profile'],
				'title'        => $this->build_document_title( $data ),
				'author'       => (string) $data['seller']['name'],
				'subject'      => $this->build_document_subject( $data ),
				'xml_filename' => $xml_filename,
			)
		);

		$this->render_invoice_layout( $pdf, $data, $order );

		// Embed Factur-X CII XML stream into PDF/A-3b catalog & Names/EmbeddedFiles tree.
		$pdf->EmbedFileFromString( $xml_filename, $xml_content );

		return (string) $pdf->Output( 'facturx.pdf', 'S' );
	}

	/**
	 * Imports pages from an existing PDF via FPDI and outputs a PDF/A-3b hybrid embedding Factur-X XML & XMP.
	 *
	 * @param string               $source_pdf_path Path to an existing readable PDF file.
	 * @param string               $xml_content     Factur-X CII XML string.
	 * @param array<string, mixed> $metadata        Keys: profile, title, author, subject, xml_filename.
	 * @return string Raw PDF/A-3b binary bytes.
	 */
	public function embed_xml_into_existing_pdf( string $source_pdf_path, string $xml_content, array $metadata = array() ): string {
		$xml_filename = (string) ( $metadata['xml_filename'] ?? self::XML_FILENAME );
		$pdf          = $this->create_pdfa3_instance(
			array(
				'profile'      => (string) ( $metadata['profile'] ?? 'EN16931' ),
				'title'        => (string) ( $metadata['title'] ?? 'Factur-X Invoice' ),
				'author'       => (string) ( $metadata['author'] ?? 'CertiBill' ),
				'subject'      => (string) ( $metadata['subject'] ?? 'Factur-X Electronic Invoice' ),
				'xml_filename' => $xml_filename,
			)
		);

		$page_count = $pdf->setSourceFile( $source_pdf_path );
		for ( $page_no = 1; $page_no <= $page_count; $page_no++ ) {
			$tpl_id = $pdf->importPage( $page_no );
			$size   = $pdf->getTemplateSize( $tpl_id );
			$orient = ( $size['width'] > $size['height'] ) ? 'L' : 'P';
			$pdf->AddPage( $orient, array( $size['width'], $size['height'] ) );
			$pdf->useTemplate( $tpl_id );
		}

		$pdf->EmbedFileFromString( $xml_filename, $xml_content );

		return (string) $pdf->Output( 'facturx.pdf', 'S' );
	}

	/**
	 * Instantiates a PDF/A-3b FPDI+TCPDF instance pre-configured with Factur-X 1.0 XMP
	 * extension schemas and strict `/AFRelationship /Alternative` embedded file emission.
	 *
	 * @param array{profile: string, title: string, author: string, subject: string, xml_filename: string} $meta Metadata.
	 * @return Fpdi
	 */
	private function create_pdfa3_instance( array $meta ): Fpdi {
		if ( ! defined( 'TCPDF_SILENCE_DEPRECATION' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Official TCPDF configuration constant to silence PHP 8+ E_USER_DEPRECATED notice.
			define( 'TCPDF_SILENCE_DEPRECATION', true );
		}

		$xml_filename = $meta['xml_filename'];
		$profile      = strtoupper( $meta['profile'] );

		/*
		 * Anonymous subclass of FPDI (which extends TCPDF) initialized in PDF/A-3b mode ($pdfa = 3).
		 * Overrides _putEmbeddedFiles() to emit Factur-X 1.0.07 compliant /Filespec entries
		 * (/AFRelationship /Alternative, /Desc, /UF, /F, /Subtype /text#2Fxml, /Params with /ModDate & /CheckSum).
		 */
		$pdf = new class( 'P', 'mm', 'A4', true, 'UTF-8', false, 3 ) extends Fpdi {
			/**
			 * Override header to remain clean and controlled by layout renderer.
			 */
			public function Header(): void {}

			/**
			 * Override footer to remain clean and controlled by layout renderer.
			 */
			public function Footer(): void {}

			/**
			 * Emits strict PDF/A-3b & Factur-X 1.0.07 embedded file dictionaries.
			 */
			// phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Required override of TCPDF::_putEmbeddedFiles().
			protected function _putEmbeddedFiles(): void {
				if ( $this->pdfa_mode && 3 !== (int) $this->pdfa_version ) {
					return;
				}
				reset( $this->embeddedfiles );
				foreach ( $this->embeddedfiles as $filename => $filedata ) {
					$data = false;
					if ( isset( $filedata['file'] ) && ! empty( $filedata['file'] ) ) {
						$data = $this->getCachedFileContents( $filedata['file'] );
					} elseif ( isset( $filedata['content'] ) && '' !== (string) $filedata['content'] ) {
						$data = (string) $filedata['content'];
					}
					if ( false === $data ) {
						continue;
					}
					$rawsize = strlen( $data );
					if ( $rawsize <= 0 ) {
						continue;
					}

					$checksum = strtoupper( md5( $data ) );
					$mod_date = 'D:' . gmdate( 'YmdHis' ) . "+00'00'";

					// Register in Catalog /AF array and /Names /EmbeddedFiles NameTree.
					$this->efnames[ $filename ] = $filedata['f'] . ' 0 R';

					// Filespec dictionary (PDF/A-3b + Factur-X 1.0.07).
					$out  = $this->_getobj( $filedata['f'] ) . "\n";
					$out .= '<< /Type /Filespec';
					$out .= ' /F ' . $this->_datastring( $filename, $filedata['f'] );
					$out .= ' /UF ' . $this->_datastring( $filename, $filedata['f'] );
					$out .= ' /Desc ' . $this->_textstring( 'Factur-X XML Invoice (EN 16931)', $filedata['f'] );
					$out .= ' /AFRelationship /Alternative';
					$out .= ' /EF << /F ' . $filedata['n'] . ' 0 R /UF ' . $filedata['n'] . ' 0 R >>';
					$out .= " >>\nendobj";
					$this->_out( $out );

					// EmbeddedFile stream dictionary.
					$filter      = ' /Subtype /text#2Fxml';
					$stream_data = $data;
					if ( $this->compress ) {
						$compressed = gzcompress( $data );
						if ( false !== $compressed ) {
							$stream_data = $compressed;
							$filter     .= ' /Filter /FlateDecode';
						}
					}

					$stream = $this->_getrawstream( $stream_data, $filedata['n'] );
					$out    = $this->_getobj( $filedata['n'] ) . "\n";
					$out   .= '<< /Type /EmbeddedFile' . $filter;
					$out   .= ' /Length ' . strlen( $stream );
					$out   .= ' /Params << /Size ' . $rawsize . ' /ModDate (' . $mod_date . ') /CheckSum <' . $checksum . '> >> >>';
					$out   .= " stream\n" . $stream . "\nendstream\nendobj";
					$this->_out( $out );
				}
			}
		};

		$pdf->SetCreator( 'CertiBill ' . ( defined( 'CERTIBILL_VERSION' ) ? CERTIBILL_VERSION : '1.0.0' ) );
		$pdf->SetAuthor( $meta['author'] );
		$pdf->SetTitle( $meta['title'] );
		$pdf->SetSubject( $meta['subject'] );
		$pdf->SetKeywords( 'Factur-X, EN 16931, CII, PDF/A-3b, WooCommerce, e-Invoice' );

		$pdf->setPrintHeader( false );
		$pdf->setPrintFooter( false );
		$pdf->SetMargins( 14, 14, 14 );
		$pdf->SetAutoPageBreak( true, 22 );
		$pdf->SetFont( 'dejavusans', '', 9 );

		// Inject official Factur-X 1.0 PDF/A-3 XMP Extension Schema + Factur-X RDF block.
		$conformance_level = ( 'BASIC' === $profile ) ? 'BASIC' : 'EN 16931';
		$pdf->setExtraXMPPdfaextension( $this->build_facturx_xmp_extension_schema() );
		$pdf->setExtraXMPRDF( $this->build_facturx_xmp_rdf( $xml_filename, $conformance_level ) );

		return $pdf;
	}

	/**
	 * Returns the Factur-X 1.0 PDF/A Extension Schema declaration for the XMP packet.
	 *
	 * Mandated by ISO 19005-3 (PDF/A-3) so PDF/A validators (VeraPDF, Mustangproject)
	 * recognize the custom `fx:` Factur-X namespace properties.
	 *
	 * @return string
	 */
	private function build_facturx_xmp_extension_schema(): string {
		return "\t\t\t\t\t<rdf:li rdf:parseType=\"Resource\">\n"
			. "\t\t\t\t\t\t<pdfaSchema:schema>Factur-X PDFA Extension Schema</pdfaSchema:schema>\n"
			. "\t\t\t\t\t\t<pdfaSchema:namespaceURI>urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#</pdfaSchema:namespaceURI>\n"
			. "\t\t\t\t\t\t<pdfaSchema:prefix>fx</pdfaSchema:prefix>\n"
			. "\t\t\t\t\t\t<pdfaSchema:property>\n"
			. "\t\t\t\t\t\t\t<rdf:Seq>\n"
			. "\t\t\t\t\t\t\t\t<rdf:li rdf:parseType=\"Resource\">\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:name>DocumentFileName</pdfaProperty:name>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:valueType>Text</pdfaProperty:valueType>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:category>external</pdfaProperty:category>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:description>The name of the embedded XML document</pdfaProperty:description>\n"
			. "\t\t\t\t\t\t\t\t</rdf:li>\n"
			. "\t\t\t\t\t\t\t\t<rdf:li rdf:parseType=\"Resource\">\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:name>DocumentType</pdfaProperty:name>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:valueType>Text</pdfaProperty:valueType>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:category>external</pdfaProperty:category>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:description>The type of the hybrid document in capital letters, e.g. INVOICE or ORDER</pdfaProperty:description>\n"
			. "\t\t\t\t\t\t\t\t</rdf:li>\n"
			. "\t\t\t\t\t\t\t\t<rdf:li rdf:parseType=\"Resource\">\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:name>Version</pdfaProperty:name>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:valueType>Text</pdfaProperty:valueType>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:category>external</pdfaProperty:category>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:description>The actual version of the standard applying to the embedded XML document</pdfaProperty:description>\n"
			. "\t\t\t\t\t\t\t\t</rdf:li>\n"
			. "\t\t\t\t\t\t\t\t<rdf:li rdf:parseType=\"Resource\">\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:name>ConformanceLevel</pdfaProperty:name>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:valueType>Text</pdfaProperty:valueType>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:category>external</pdfaProperty:category>\n"
			. "\t\t\t\t\t\t\t\t\t<pdfaProperty:description>The conformance level of the embedded XML document</pdfaProperty:description>\n"
			. "\t\t\t\t\t\t\t\t</rdf:li>\n"
			. "\t\t\t\t\t\t\t</rdf:Seq>\n"
			. "\t\t\t\t\t\t</pdfaSchema:property>\n"
			. "\t\t\t\t\t</rdf:li>\n";
	}

	/**
	 * Returns the Factur-X 1.0 RDF Description XML block for XMP metadata.
	 *
	 * @param string $xml_filename      Embedded XML attachment filename (`factur-x.xml`).
	 * @param string $conformance_level Factur-X conformance level (`EN 16931` or `BASIC`).
	 * @return string
	 */
	private function build_facturx_xmp_rdf( string $xml_filename, string $conformance_level ): string {
		$esc_file  = htmlspecialchars( $xml_filename, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$esc_level = htmlspecialchars( $conformance_level, ENT_XML1 | ENT_QUOTES, 'UTF-8' );

		return "\t\t<rdf:Description rdf:about=\"\" xmlns:fx=\"urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#\">\n"
			. "\t\t\t<fx:DocumentType>INVOICE</fx:DocumentType>\n"
			. "\t\t\t<fx:DocumentFileName>{$esc_file}</fx:DocumentFileName>\n"
			. "\t\t\t<fx:Version>1.0</fx:Version>\n"
			. "\t\t\t<fx:ConformanceLevel>{$esc_level}</fx:ConformanceLevel>\n"
			. "\t\t</rdf:Description>\n";
	}

	/**
	 * Renders a clean, readable, EN 16931 visual invoice or credit note layout into the PDF.
	 *
	 * @param Fpdi                 $pdf   PDF/A-3b TCPDF/FPDI instance.
	 * @param array<string, mixed> $data  Canonical invoice dataset from XmlBuilder::extract_invoice_data().
	 * @param WC_Abstract_Order    $order Order or refund instance.
	 */
	private function render_invoice_layout( Fpdi $pdf, array $data, WC_Abstract_Order $order ): void {
		$theme = (array) apply_filters(
			'certibill_pdf_theme_colors',
			array(
				'primary'  => '#1e3a5f',
				'accent'   => '#0f766e',
				'muted'    => '#4b5563',
				'light_bg' => '#f3f6f9',
				'border'   => '#d1d5db',
			),
			$order,
			$data
		);

		$primary  = $this->sanitize_hex_color( (string) ( $theme['primary'] ?? '#1e3a5f' ), '#1e3a5f' );
		$muted    = $this->sanitize_hex_color( (string) ( $theme['muted'] ?? '#4b5563' ), '#4b5563' );
		$light_bg = $this->sanitize_hex_color( (string) ( $theme['light_bg'] ?? '#f3f6f9' ), '#f3f6f9' );
		$border   = $this->sanitize_hex_color( (string) ( $theme['border'] ?? '#d1d5db' ), '#d1d5db' );

		$doc      = $data['document'];
		$seller   = $data['seller'];
		$buyer    = $data['buyer'];
		$totals   = $data['totals'];
		$payment  = $data['payment'];
		$currency = $this->currency_symbol( (string) $doc['currency'] );

		$doc_heading = $doc['is_credit_note']
			? __( 'CREDIT NOTE', 'certibill-for-factur-x-and-woocommerce' )
			: __( 'INVOICE', 'certibill-for-factur-x-and-woocommerce' );

		$pdf->AddPage();

		// Optional custom logo path supplied via developer filter.
		$logo_path = (string) apply_filters( 'certibill_pdf_logo_path', '', $order, $data );
		if ( '' !== $logo_path && is_file( $logo_path ) ) {
			$pdf->Image( $logo_path, 14, 12, 36, 0, '', '', 'T', false, 300 );
			$pdf->Ln( 16 );
		}

		// Header banner HTML.
		$seller_block = $this->format_party_html( $seller, true );
		$buyer_block  = $this->format_party_html( $buyer, false );

		$meta_rows = array(
			__( 'Document No.', 'certibill-for-factur-x-and-woocommerce' ) => (string) $doc['number'],
			__( 'Issue Date', 'certibill-for-factur-x-and-woocommerce' )   => $this->format_display_date( (string) $doc['issue_date'] ),
			__( 'Order Ref.', 'certibill-for-factur-x-and-woocommerce' )   => '#' . (string) $doc['order_reference'],
			__( 'Factur-X', 'certibill-for-factur-x-and-woocommerce' )     => 'PDF/A-3b · ' . (string) $doc['profile'],
		);
		if ( '' !== (string) $payment['due_date'] && ! $doc['is_credit_note'] ) {
			$meta_rows[ __( 'Due Date', 'certibill-for-factur-x-and-woocommerce' ) ] = $this->format_display_date( (string) $payment['due_date'] );
		}
		if ( $doc['is_credit_note'] && '' !== (string) $doc['preceding_invoice_number'] ) {
			$meta_rows[ __( 'Original Invoice', 'certibill-for-factur-x-and-woocommerce' ) ] = (string) $doc['preceding_invoice_number'];
		}
		if ( '' !== (string) $buyer['routing_code'] ) {
			$meta_rows[ __( 'Routing / Service Code', 'certibill-for-factur-x-and-woocommerce' ) ] = (string) $buyer['routing_code'];
		}

		$meta_html = '';
		foreach ( $meta_rows as $label => $val ) {
			$meta_html .= '<tr><td style="color:' . $muted . ';width:48%;padding:2px 4px;">' . $this->e( $label ) . '</td>'
				. '<td style="text-align:right;font-weight:bold;width:52%;padding:2px 4px;">' . $this->e( $val ) . '</td></tr>';
		}

		$header_html = '
		<table cellpadding="0" cellspacing="0" border="0" style="width:100%;">
			<tr>
				<td style="width:55%;vertical-align:top;">
					<span style="font-size:18pt;font-weight:bold;color:' . $primary . ';">' . $this->e( $doc_heading ) . '</span><br />
					<span style="font-size:10pt;color:' . $muted . ';">' . $this->e( (string) $seller['name'] ) . '</span>
				</td>
				<td style="width:45%;vertical-align:top;">
					<table cellpadding="2" cellspacing="0" border="0" style="width:100%;background-color:' . $light_bg . ';border:1px solid ' . $border . ';">
						' . $meta_html . '
					</table>
				</td>
			</tr>
		</table>
		<br />
		<table cellpadding="6" cellspacing="0" border="0" style="width:100%;">
			<tr>
				<td style="width:49%;vertical-align:top;border:1px solid ' . $border . ';background-color:#ffffff;">
					<div style="font-size:8pt;text-transform:uppercase;color:' . $primary . ';font-weight:bold;margin-bottom:4px;">' . $this->e( __( 'Seller', 'certibill-for-factur-x-and-woocommerce' ) ) . '</div>
					' . $seller_block . '
				</td>
				<td style="width:2%;"></td>
				<td style="width:49%;vertical-align:top;border:1px solid ' . $border . ';background-color:' . $light_bg . ';">
					<div style="font-size:8pt;text-transform:uppercase;color:' . $primary . ';font-weight:bold;margin-bottom:4px;">' . $this->e( __( 'Bill To', 'certibill-for-factur-x-and-woocommerce' ) ) . '</div>
					' . $buyer_block . '
				</td>
			</tr>
		</table>';

		$pdf->writeHTML( $header_html, true, false, true, false, '' );
		$pdf->Ln( 4 );

		// Line items table.
		$rows_html = '';
		foreach ( $data['lines'] as $index => $line ) {
			$row_bg = ( 0 === $index % 2 ) ? '#ffffff' : '#fafbfc';
			$label  = $this->e( (string) $line['name'] );
			if ( '' !== (string) $line['sku'] ) {
				$label .= '<br /><span style="font-size:7.5pt;color:' . $muted . ';">SKU: ' . $this->e( (string) $line['sku'] ) . '</span>';
			}

			$rows_html .= '<tr style="background-color:' . $row_bg . ';">'
				. '<td style="width:42%;border-bottom:1px solid ' . $border . ';">' . $label . '</td>'
				. '<td style="width:10%;text-align:right;border-bottom:1px solid ' . $border . ';">' . $this->e( $this->fmt_qty( (float) $line['quantity'] ) ) . '</td>'
				. '<td style="width:16%;text-align:right;border-bottom:1px solid ' . $border . ';">' . $this->e( $this->fmt_money( (float) $line['unit_net_price'], $currency ) ) . '</td>'
				. '<td style="width:12%;text-align:right;border-bottom:1px solid ' . $border . ';">' . $this->e( number_format( (float) $line['tax_rate'], 2, ',', ' ' ) . ' %' ) . '</td>'
				. '<td style="width:20%;text-align:right;font-weight:bold;border-bottom:1px solid ' . $border . ';">' . $this->e( $this->fmt_money( (float) $line['line_net_total'], $currency ) ) . '</td>'
				. '</tr>';
		}

		foreach ( $data['allowances'] as $allowance ) {
			$rows_html .= '<tr style="background-color:#fff8f8;">'
				. '<td style="width:42%;border-bottom:1px solid ' . $border . ';">' . $this->e( (string) $allowance['reason'] ) . '</td>'
				. '<td style="width:10%;text-align:right;border-bottom:1px solid ' . $border . ';">1</td>'
				. '<td style="width:16%;text-align:right;border-bottom:1px solid ' . $border . ';">-' . $this->e( $this->fmt_money( (float) $allowance['amount'], $currency ) ) . '</td>'
				. '<td style="width:12%;text-align:right;border-bottom:1px solid ' . $border . ';">' . $this->e( number_format( (float) $allowance['tax_rate'], 2, ',', ' ' ) . ' %' ) . '</td>'
				. '<td style="width:20%;text-align:right;font-weight:bold;border-bottom:1px solid ' . $border . ';">-' . $this->e( $this->fmt_money( (float) $allowance['amount'], $currency ) ) . '</td>'
				. '</tr>';
		}

		$items_html = '
		<table cellpadding="5" cellspacing="0" border="0" style="width:100%;font-size:8.5pt;">
			<thead>
				<tr style="background-color:' . $primary . ';color:#ffffff;font-weight:bold;">
					<th style="width:42%;text-align:left;">' . $this->e( __( 'Description', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
					<th style="width:10%;text-align:right;">' . $this->e( __( 'Qty', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
					<th style="width:16%;text-align:right;">' . $this->e( __( 'Unit HT', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
					<th style="width:12%;text-align:right;">' . $this->e( __( 'VAT', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
					<th style="width:20%;text-align:right;">' . $this->e( __( 'Total HT', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
				</tr>
			</thead>
			<tbody>' . $rows_html . '</tbody>
		</table>';

		$pdf->writeHTML( $items_html, true, false, true, false, '' );
		$pdf->Ln( 3 );

		// VAT Breakdown + Monetary Totals side by side.
		$vat_rows   = '';
		$exemptions = array();
		foreach ( $data['tax_breakdown'] as $tax ) {
			$vat_rows .= '<tr>'
				. '<td style="border-bottom:1px solid ' . $border . ';">' . $this->e( (string) $tax['category_code'] . ' · ' . number_format( (float) $tax['rate_percent'], 2, ',', ' ' ) . ' %' ) . '</td>'
				. '<td style="text-align:right;border-bottom:1px solid ' . $border . ';">' . $this->e( $this->fmt_money( (float) $tax['basis_amount'], $currency ) ) . '</td>'
				. '<td style="text-align:right;border-bottom:1px solid ' . $border . ';">' . $this->e( $this->fmt_money( (float) $tax['calculated_amount'], $currency ) ) . '</td>'
				. '</tr>';

			if ( '' !== (string) ( $tax['exemption_reason'] ?? '' ) ) {
				$exemptions[] = (string) $tax['exemption_reason'];
			}
		}

		$totals_rows = '<tr><td style="padding:3px 6px;color:' . $muted . ';">' . $this->e( __( 'Total Excl. VAT (HT)', 'certibill-for-factur-x-and-woocommerce' ) ) . '</td>'
			. '<td style="padding:3px 6px;text-align:right;">' . $this->e( $this->fmt_money( (float) $totals['tax_basis_total_amount'], $currency ) ) . '</td></tr>'
			. '<tr><td style="padding:3px 6px;color:' . $muted . ';">' . $this->e( __( 'Total VAT', 'certibill-for-factur-x-and-woocommerce' ) ) . '</td>'
			. '<td style="padding:3px 6px;text-align:right;">' . $this->e( $this->fmt_money( (float) $totals['tax_total_amount'], $currency ) ) . '</td></tr>';

		if ( abs( (float) $totals['rounding_amount'] ) >= 0.01 ) {
			$totals_rows .= '<tr><td style="padding:3px 6px;color:' . $muted . ';">' . $this->e( __( 'Rounding', 'certibill-for-factur-x-and-woocommerce' ) ) . '</td>'
				. '<td style="padding:3px 6px;text-align:right;">' . $this->e( $this->fmt_money( (float) $totals['rounding_amount'], $currency ) ) . '</td></tr>';
		}

		$totals_rows .= '<tr style="background-color:' . $primary . ';color:#ffffff;font-weight:bold;font-size:10pt;">'
			. '<td style="padding:5px 6px;">' . $this->e( $doc['is_credit_note'] ? __( 'Total Credited (TTC)', 'certibill-for-factur-x-and-woocommerce' ) : __( 'Total Incl. VAT (TTC)', 'certibill-for-factur-x-and-woocommerce' ) ) . '</td>'
			. '<td style="padding:5px 6px;text-align:right;">' . $this->e( $this->fmt_money( (float) $totals['grand_total_amount'], $currency ) ) . '</td></tr>';

		if ( (float) $totals['total_prepaid_amount'] > 0.0 ) {
			$totals_rows .= '<tr><td style="padding:3px 6px;color:' . $muted . ';">' . $this->e( __( 'Amount Paid', 'certibill-for-factur-x-and-woocommerce' ) ) . '</td>'
				. '<td style="padding:3px 6px;text-align:right;">' . $this->e( $this->fmt_money( (float) $totals['total_prepaid_amount'], $currency ) ) . '</td></tr>'
				. '<tr style="font-weight:bold;"><td style="padding:3px 6px;">' . $this->e( __( 'Balance Due', 'certibill-for-factur-x-and-woocommerce' ) ) . '</td>'
				. '<td style="padding:3px 6px;text-align:right;">' . $this->e( $this->fmt_money( (float) $totals['due_payable_amount'], $currency ) ) . '</td></tr>';
		}

		$summary_html = '
		<table cellpadding="0" cellspacing="0" border="0" style="width:100%;">
			<tr>
				<td style="width:53%;vertical-align:top;">
					<table cellpadding="4" cellspacing="0" border="0" style="width:100%;font-size:8pt;border:1px solid ' . $border . ';">
						<thead>
							<tr style="background-color:' . $light_bg . ';font-weight:bold;">
								<th>' . $this->e( __( 'VAT Rate', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
								<th style="text-align:right;">' . $this->e( __( 'Taxable HT', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
								<th style="text-align:right;">' . $this->e( __( 'VAT Amount', 'certibill-for-factur-x-and-woocommerce' ) ) . '</th>
							</tr>
						</thead>
						<tbody>' . $vat_rows . '</tbody>
					</table>
				</td>
				<td style="width:4%;"></td>
				<td style="width:43%;vertical-align:top;">
					<table cellpadding="4" cellspacing="0" border="0" style="width:100%;font-size:8.5pt;border:1px solid ' . $border . ';">
						' . $totals_rows . '
					</table>
				</td>
			</tr>
		</table>';

		$pdf->writeHTML( $summary_html, true, false, true, false, '' );
		$pdf->Ln( 4 );

		// Payment details & mandatory legal notices.
		$footer_lines = array();
		if ( '' !== (string) $payment['means_label'] ) {
			$footer_lines[] = '<strong>' . $this->e( __( 'Payment Method:', 'certibill-for-factur-x-and-woocommerce' ) ) . '</strong> ' . $this->e( (string) $payment['means_label'] );
		}
		if ( '' !== (string) $payment['iban'] ) {
			$bank_line = '<strong>IBAN:</strong> ' . $this->e( (string) $payment['iban'] );
			if ( '' !== (string) $payment['bic'] ) {
				$bank_line .= ' &nbsp;|&nbsp; <strong>BIC:</strong> ' . $this->e( (string) $payment['bic'] );
			}
			$footer_lines[] = $bank_line;
		}
		foreach ( array_unique( $exemptions ) as $exemption_text ) {
			$footer_lines[] = '<strong>' . $this->e( __( 'VAT Mention:', 'certibill-for-factur-x-and-woocommerce' ) ) . '</strong> ' . $this->e( $exemption_text );
		}
		foreach ( $doc['notes'] as $note ) {
			if ( '' !== trim( (string) $note['content'] ) ) {
				$footer_lines[] = $this->e( (string) $note['content'] );
			}
		}

		if ( ! empty( $footer_lines ) ) {
			$legal_html = '<div style="font-size:7.5pt;color:' . $muted . ';border-top:1px solid ' . $border . ';padding-top:6px;line-height:1.45;">'
				. implode( '<br />', $footer_lines )
				. '</div>';
			$pdf->writeHTML( $legal_html, true, false, true, false, '' );
		}
	}

	/**
	 * Formats seller or buyer identity block as clean HTML for TCPDF.
	 *
	 * @param array<string, mixed> $party     Party array.
	 * @param bool                 $is_seller Whether this party is the seller.
	 * @return string
	 */
	private function format_party_html( array $party, bool $is_seller ): string {
		$lines   = array();
		$lines[] = '<strong style="font-size:9.5pt;">' . $this->e( (string) $party['name'] ) . '</strong>';

		if ( ! $is_seller && '' !== (string) ( $party['contact_name'] ?? '' ) && $party['contact_name'] !== $party['name'] ) {
			$lines[] = $this->e( (string) $party['contact_name'] );
		}
		if ( '' !== (string) ( $party['address_1'] ?? '' ) ) {
			$lines[] = $this->e( (string) $party['address_1'] );
		}
		if ( '' !== (string) ( $party['address_2'] ?? '' ) ) {
			$lines[] = $this->e( (string) $party['address_2'] );
		}
		$city_line = trim( (string) ( $party['postcode'] ?? '' ) . ' ' . (string) ( $party['city'] ?? '' ) );
		if ( '' !== $city_line ) {
			$lines[] = $this->e( $city_line . ( '' !== (string) ( $party['country'] ?? '' ) ? ' (' . $party['country'] . ')' : '' ) );
		}
		if ( '' !== (string) ( $party['siret'] ?? '' ) ) {
			$lines[] = 'SIRET : ' . $this->e( (string) $party['siret'] );
		} elseif ( '' !== (string) ( $party['siren'] ?? '' ) ) {
			$lines[] = 'SIREN : ' . $this->e( (string) $party['siren'] );
		}
		if ( '' !== (string) ( $party['vat_number'] ?? '' ) ) {
			$lines[] = __( 'VAT:', 'certibill-for-factur-x-and-woocommerce' ) . ' ' . $this->e( (string) $party['vat_number'] );
		}
		if ( '' !== (string) ( $party['email'] ?? '' ) ) {
			$lines[] = $this->e( (string) $party['email'] );
		}

		return '<span style="font-size:8.5pt;line-height:1.45;">' . implode( '<br />', $lines ) . '</span>';
	}

	/**
	 * Builds PDF document title.
	 *
	 * @param array<string, mixed> $data Invoice dataset.
	 * @return string
	 */
	private function build_document_title( array $data ): string {
		$prefix = $data['document']['is_credit_note']
			? __( 'Credit Note', 'certibill-for-factur-x-and-woocommerce' )
			: __( 'Invoice', 'certibill-for-factur-x-and-woocommerce' );
		return $prefix . ' ' . (string) $data['document']['number'];
	}

	/**
	 * Builds PDF subject string.
	 *
	 * @param array<string, mixed> $data Invoice dataset.
	 * @return string
	 */
	private function build_document_subject( array $data ): string {
		return sprintf(
			'Factur-X %s %s (%s)',
			$data['document']['is_credit_note'] ? 'Credit Note' : 'Invoice',
			(string) $data['document']['number'],
			(string) $data['document']['profile']
		);
	}

	/**
	 * HTML-escapes text safely for TCPDF HTML rendering.
	 *
	 * @param string $value Raw string.
	 * @return string
	 */
	private function e( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Formats an ISO date for human display (DD/MM/YYYY).
	 *
	 * @param string $iso_date YYYY-MM-DD.
	 * @return string
	 */
	private function format_display_date( string $iso_date ): string {
		$ts = strtotime( $iso_date );
		return false !== $ts ? gmdate( 'd/m/Y', $ts ) : $iso_date;
	}

	/**
	 * Formats a monetary value with currency symbol.
	 *
	 * @param float  $amount   Monetary amount.
	 * @param string $currency Currency symbol or code.
	 * @return string
	 */
	private function fmt_money( float $amount, string $currency ): string {
		return number_format( $amount, 2, ',', ' ' ) . ' ' . $currency;
	}

	/**
	 * Formats a quantity cleanly for display.
	 *
	 * @param float $qty Quantity.
	 * @return string
	 */
	private function fmt_qty( float $qty ): string {
		if ( floor( $qty ) === $qty ) {
			return (string) (int) $qty;
		}
		return rtrim( number_format( $qty, 2, ',', ' ' ), '0' );
	}

	/**
	 * Maps common ISO 4217 currency codes to symbols safely supported by DejaVuSans.
	 *
	 * @param string $code ISO 4217 code.
	 * @return string
	 */
	private function currency_symbol( string $code ): string {
		$map = array(
			'EUR' => '€',
			'USD' => '$',
			'GBP' => '£',
			'CHF' => 'CHF',
			'CAD' => 'CA$',
		);
		return $map[ strtoupper( $code ) ] ?? strtoupper( $code );
	}

	/**
	 * Validates a hex color string.
	 *
	 * @param string $color    Candidate hex color.
	 * @param string $fallback Safe fallback hex color.
	 * @return string
	 */
	private function sanitize_hex_color( string $color, string $fallback ): string {
		return ( 1 === preg_match( '/^#[0-9A-Fa-f]{6}$/', $color ) ) ? $color : $fallback;
	}
}
