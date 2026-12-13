<?php
/**
 * Factur-X CII (CrossIndustryInvoice) XML Builder.
 *
 * Produces strict UTF-8 XML documents via native PHP DOMDocument conforming to
 * UN/CEFACT SCRDM CII D16B and European Standard EN 16931 (profiles EN16931
 * and BASIC), supporting both Commercial Invoices (380) and Credit Notes (381).
 *
 * @package CertiBill
 */

namespace CertiBill\Generator;

use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use DOMDocument;
use DOMElement;
use WC_Abstract_Order;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extracts normalized financial data from WooCommerce orders/refunds and builds Factur-X CII XML.
 */
final class XmlBuilder {

	/**
	 * Official UN/CEFACT CII D16B XML namespaces.
	 */
	public const NS_RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
	public const NS_RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
	public const NS_QDT = 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100';
	public const NS_UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';

	/**
	 * Official Factur-X 1.0 Guideline URNs.
	 */
	public const URN_EN16931 = 'urn:cen.eu:en16931:2017';
	public const URN_BASIC   = 'urn:cen.eu:en16931:2017#compliant#urn:factur-x.eu:1p0:basic';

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
	 * Builds the complete Factur-X CII XML string for an order or refund.
	 *
	 * @param WC_Abstract_Order    $order   WooCommerce order or refund.
	 * @param array<string, mixed> $context Optional overrides: document_number, document_type, issue_date, profile.
	 * @return string Formatted UTF-8 XML string.
	 */
	public function build( WC_Abstract_Order $order, array $context = array() ): string {
		$data       = $this->extract_invoice_data( $order, $context );
		$is_en16931 = ( 'EN16931' === $data['document']['profile'] );

		$dom = new DOMDocument( '1.0', 'UTF-8' );
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native PHP DOMDocument properties.
		$dom->formatOutput       = true;
		$dom->preserveWhiteSpace = false;
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$root = $dom->createElementNS( self::NS_RSM, 'rsm:CrossIndustryInvoice' );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:ram', self::NS_RAM );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:qdt', self::NS_QDT );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:udt', self::NS_UDT );
		$dom->appendChild( $root );

		// 1. rsm:ExchangedDocumentContext.
		$ctx       = $this->add_el( $dom, $root, self::NS_RSM, 'rsm:ExchangedDocumentContext' );
		$guideline = $this->add_el( $dom, $ctx, self::NS_RAM, 'ram:GuidelineSpecifiedDocumentContextParameter' );
		$this->add_el(
			$dom,
			$guideline,
			self::NS_RAM,
			'ram:ID',
			$is_en16931 ? self::URN_EN16931 : self::URN_BASIC
		);

		// 2. rsm:ExchangedDocument.
		$exchanged = $this->add_el( $dom, $root, self::NS_RSM, 'rsm:ExchangedDocument' );
		$this->add_el( $dom, $exchanged, self::NS_RAM, 'ram:ID', $data['document']['number'] );
		$this->add_el( $dom, $exchanged, self::NS_RAM, 'ram:TypeCode', $data['document']['type_code'] );

		$issue_dt  = $this->add_el( $dom, $exchanged, self::NS_RAM, 'ram:IssueDateTime' );
		$issue_str = $this->add_el( $dom, $issue_dt, self::NS_UDT, 'udt:DateTimeString', $this->format_cii_date( $data['document']['issue_date'] ) );
		$issue_str->setAttribute( 'format', '102' );

		foreach ( $data['document']['notes'] as $note ) {
			if ( '' === trim( $note['content'] ) ) {
				continue;
			}
			$note_el = $this->add_el( $dom, $exchanged, self::NS_RAM, 'ram:IncludedNote' );
			$this->add_el( $dom, $note_el, self::NS_RAM, 'ram:Content', $note['content'] );
			if ( '' !== ( $note['subject_code'] ?? '' ) ) {
				$this->add_el( $dom, $note_el, self::NS_RAM, 'ram:SubjectCode', $note['subject_code'] );
			}
		}

		// 3. rsm:SupplyChainTradeTransaction.
		$tx = $this->add_el( $dom, $root, self::NS_RSM, 'rsm:SupplyChainTradeTransaction' );

		// 3a. Line Items (ram:IncludedSupplyChainTradeLineItem).
		foreach ( $data['lines'] as $line ) {
			$li = $this->add_el( $dom, $tx, self::NS_RAM, 'ram:IncludedSupplyChainTradeLineItem' );

			$assoc = $this->add_el( $dom, $li, self::NS_RAM, 'ram:AssociatedDocumentLineDocument' );
			$this->add_el( $dom, $assoc, self::NS_RAM, 'ram:LineID', (string) $line['line_id'] );

			$prod = $this->add_el( $dom, $li, self::NS_RAM, 'ram:SpecifiedTradeProduct' );
			if ( $is_en16931 && '' !== $line['sku'] ) {
				$this->add_el( $dom, $prod, self::NS_RAM, 'ram:SellerAssignedID', $line['sku'] );
			}
			$this->add_el( $dom, $prod, self::NS_RAM, 'ram:Name', $line['name'] );

			$line_agr  = $this->add_el( $dom, $li, self::NS_RAM, 'ram:SpecifiedLineTradeAgreement' );
			$net_price = $this->add_el( $dom, $line_agr, self::NS_RAM, 'ram:NetPriceProductTradePrice' );
			$this->add_el( $dom, $net_price, self::NS_RAM, 'ram:ChargeAmount', $this->format_price( (float) $line['unit_net_price'] ) );

			$line_del = $this->add_el( $dom, $li, self::NS_RAM, 'ram:SpecifiedLineTradeDelivery' );
			$qty_el   = $this->add_el( $dom, $line_del, self::NS_RAM, 'ram:BilledQuantity', $this->format_quantity( (float) $line['quantity'] ) );
			$qty_el->setAttribute( 'unitCode', $line['unit_code'] );

			$line_set = $this->add_el( $dom, $li, self::NS_RAM, 'ram:SpecifiedLineTradeSettlement' );
			$line_tax = $this->add_el( $dom, $line_set, self::NS_RAM, 'ram:ApplicableTradeTax' );
			$this->add_el( $dom, $line_tax, self::NS_RAM, 'ram:TypeCode', 'VAT' );
			$this->add_el( $dom, $line_tax, self::NS_RAM, 'ram:CategoryCode', $line['tax_category'] );
			if ( 'O' !== $line['tax_category'] ) {
				$this->add_el( $dom, $line_tax, self::NS_RAM, 'ram:RateApplicablePercent', $this->format_amount( (float) $line['tax_rate'] ) );
			}

			$line_sum = $this->add_el( $dom, $line_set, self::NS_RAM, 'ram:SpecifiedTradeSettlementLineMonetarySummation' );
			$this->add_el( $dom, $line_sum, self::NS_RAM, 'ram:LineTotalAmount', $this->format_amount( (float) $line['line_net_total'] ) );
		}

		// 3b. Header Trade Agreement (Seller, Buyer, BuyerReference, Order Reference).
		$hdr_agr = $this->add_el( $dom, $tx, self::NS_RAM, 'ram:ApplicableHeaderTradeAgreement' );
		if ( '' !== $data['document']['buyer_reference'] ) {
			$this->add_el( $dom, $hdr_agr, self::NS_RAM, 'ram:BuyerReference', $data['document']['buyer_reference'] );
		}

		$this->append_trade_party( $dom, $hdr_agr, 'ram:SellerTradeParty', $data['seller'] );
		$this->append_trade_party( $dom, $hdr_agr, 'ram:BuyerTradeParty', $data['buyer'] );

		if ( '' !== $data['document']['order_reference'] ) {
			$buyer_order = $this->add_el( $dom, $hdr_agr, self::NS_RAM, 'ram:BuyerOrderReferencedDocument' );
			$this->add_el( $dom, $buyer_order, self::NS_RAM, 'ram:IssuerAssignedID', $data['document']['order_reference'] );
		}

		// 3c. Header Trade Delivery.
		$hdr_del = $this->add_el( $dom, $tx, self::NS_RAM, 'ram:ApplicableHeaderTradeDelivery' );
		if ( '' !== $data['document']['delivery_date'] ) {
			$event   = $this->add_el( $dom, $hdr_del, self::NS_RAM, 'ram:ActualDeliverySupplyChainEvent' );
			$occ_dt  = $this->add_el( $dom, $event, self::NS_RAM, 'ram:OccurrenceDateTime' );
			$occ_str = $this->add_el( $dom, $occ_dt, self::NS_UDT, 'udt:DateTimeString', $this->format_cii_date( $data['document']['delivery_date'] ) );
			$occ_str->setAttribute( 'format', '102' );
		}

		// 3d. Header Trade Settlement.
		$hdr_set = $this->add_el( $dom, $tx, self::NS_RAM, 'ram:ApplicableHeaderTradeSettlement' );
		$this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:PaymentReference', $data['document']['number'] );
		$this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:InvoiceCurrencyCode', $data['document']['currency'] );

		// Payment means (BG-16).
		$pm = $this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:SpecifiedTradeSettlementPaymentMeans' );
		$this->add_el( $dom, $pm, self::NS_RAM, 'ram:TypeCode', $data['payment']['means_code'] );
		if ( $is_en16931 && '' !== $data['payment']['means_label'] ) {
			$this->add_el( $dom, $pm, self::NS_RAM, 'ram:Information', $data['payment']['means_label'] );
		}
		if ( '' !== $data['payment']['iban'] ) {
			$acct = $this->add_el( $dom, $pm, self::NS_RAM, 'ram:PayeePartyCreditorFinancialAccount' );
			$this->add_el( $dom, $acct, self::NS_RAM, 'ram:IBANID', $data['payment']['iban'] );
			if ( $is_en16931 && '' !== $data['payment']['bic'] ) {
				$inst = $this->add_el( $dom, $pm, self::NS_RAM, 'ram:PayeeSpecifiedCreditorFinancialInstitution' );
				$this->add_el( $dom, $inst, self::NS_RAM, 'ram:BICID', $data['payment']['bic'] );
			}
		}

		// VAT Breakdown (BG-23) - exact CII D16B element sequence.
		foreach ( $data['tax_breakdown'] as $tax ) {
			$tax_el = $this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:ApplicableTradeTax' );
			$this->add_el( $dom, $tax_el, self::NS_RAM, 'ram:CalculatedAmount', $this->format_amount( (float) $tax['calculated_amount'] ) );
			$this->add_el( $dom, $tax_el, self::NS_RAM, 'ram:TypeCode', 'VAT' );
			if ( '' !== (string) ( $tax['exemption_reason'] ?? '' ) ) {
				$this->add_el( $dom, $tax_el, self::NS_RAM, 'ram:ExemptionReason', (string) $tax['exemption_reason'] );
			}
			$this->add_el( $dom, $tax_el, self::NS_RAM, 'ram:BasisAmount', $this->format_amount( (float) $tax['basis_amount'] ) );
			$this->add_el( $dom, $tax_el, self::NS_RAM, 'ram:CategoryCode', (string) $tax['category_code'] );
			if ( '' !== (string) ( $tax['exemption_reason_code'] ?? '' ) ) {
				$this->add_el( $dom, $tax_el, self::NS_RAM, 'ram:ExemptionReasonCode', (string) $tax['exemption_reason_code'] );
			}
			if ( 'O' !== (string) $tax['category_code'] ) {
				$this->add_el( $dom, $tax_el, self::NS_RAM, 'ram:RateApplicablePercent', $this->format_amount( (float) $tax['rate_percent'] ) );
			}
		}

		// Document-level Allowances / Charges (BG-20 / BG-21).
		foreach ( $data['allowances'] as $allowance ) {
			$ac  = $this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:SpecifiedTradeAllowanceCharge' );
			$ind = $this->add_el( $dom, $ac, self::NS_RAM, 'ram:ChargeIndicator' );
			$this->add_el( $dom, $ind, self::NS_UDT, 'udt:Indicator', 'false' );
			$this->add_el( $dom, $ac, self::NS_RAM, 'ram:ActualAmount', $this->format_amount( (float) $allowance['amount'] ) );
			$this->add_el( $dom, $ac, self::NS_RAM, 'ram:Reason', $allowance['reason'] );

			$cat_tax = $this->add_el( $dom, $ac, self::NS_RAM, 'ram:CategoryTradeTax' );
			$this->add_el( $dom, $cat_tax, self::NS_RAM, 'ram:TypeCode', 'VAT' );
			$this->add_el( $dom, $cat_tax, self::NS_RAM, 'ram:CategoryCode', $allowance['tax_category'] );
			if ( 'O' !== $allowance['tax_category'] ) {
				$this->add_el( $dom, $cat_tax, self::NS_RAM, 'ram:RateApplicablePercent', $this->format_amount( (float) $allowance['tax_rate'] ) );
			}
		}

		// Payment terms (BT-9 / BT-20).
		if ( '' !== $data['payment']['terms_text'] || '' !== $data['payment']['due_date'] ) {
			$terms = $this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:SpecifiedTradePaymentTerms' );
			if ( '' !== $data['payment']['terms_text'] ) {
				$this->add_el( $dom, $terms, self::NS_RAM, 'ram:Description', $data['payment']['terms_text'] );
			}
			if ( '' !== $data['payment']['due_date'] ) {
				$due_dt  = $this->add_el( $dom, $terms, self::NS_RAM, 'ram:DueDateDateTime' );
				$due_str = $this->add_el( $dom, $due_dt, self::NS_UDT, 'udt:DateTimeString', $this->format_cii_date( $data['payment']['due_date'] ) );
				$due_str->setAttribute( 'format', '102' );
			}
		}

		// Document Monetary Summation (BG-22).
		$totals = $data['totals'];
		$sum_el = $this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:SpecifiedTradeSettlementHeaderMonetarySummation' );
		$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:LineTotalAmount', $this->format_amount( (float) $totals['line_total_amount'] ) );
		if ( (float) $totals['charge_total_amount'] > 0.0 ) {
			$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:ChargeTotalAmount', $this->format_amount( (float) $totals['charge_total_amount'] ) );
		}
		if ( (float) $totals['allowance_total_amount'] > 0.0 ) {
			$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:AllowanceTotalAmount', $this->format_amount( (float) $totals['allowance_total_amount'] ) );
		}
		$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:TaxBasisTotalAmount', $this->format_amount( (float) $totals['tax_basis_total_amount'] ) );

		$tax_tot_el = $this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:TaxTotalAmount', $this->format_amount( (float) $totals['tax_total_amount'] ) );
		$tax_tot_el->setAttribute( 'currencyID', $data['document']['currency'] );

		if ( $is_en16931 && abs( (float) $totals['rounding_amount'] ) >= 0.01 ) {
			$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:RoundingAmount', $this->format_amount( (float) $totals['rounding_amount'] ) );
		}

		$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:GrandTotalAmount', $this->format_amount( (float) $totals['grand_total_amount'] ) );
		if ( (float) $totals['total_prepaid_amount'] > 0.0 ) {
			$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:TotalPrepaidAmount', $this->format_amount( (float) $totals['total_prepaid_amount'] ) );
		}
		$this->add_el( $dom, $sum_el, self::NS_RAM, 'ram:DuePayableAmount', $this->format_amount( (float) $totals['due_payable_amount'] ) );

		// Preceding Invoice Reference (BG-3) for Credit Notes (TypeCode 381).
		if ( OrderMeta::TYPE_CREDIT_NOTE === $data['document']['type_code'] && '' !== $data['document']['preceding_invoice_number'] ) {
			$ref_el = $this->add_el( $dom, $hdr_set, self::NS_RAM, 'ram:InvoiceReferencedDocument' );
			$this->add_el( $dom, $ref_el, self::NS_RAM, 'ram:IssuerAssignedID', $data['document']['preceding_invoice_number'] );
			if ( '' !== $data['document']['preceding_invoice_date'] ) {
				$ref_dt  = $this->add_el( $dom, $ref_el, self::NS_RAM, 'ram:FormattedIssueDateTime' );
				$ref_str = $this->add_el( $dom, $ref_dt, self::NS_QDT, 'qdt:DateTimeString', $this->format_cii_date( $data['document']['preceding_invoice_date'] ) );
				$ref_str->setAttribute( 'format', '102' );
			}
		}

		/**
		 * Allows developers to inspect or enrich the CII DOMDocument before serialization.
		 *
		 * @param DOMDocument       $dom   CII DOMDocument.
		 * @param WC_Abstract_Order $order Order or refund.
		 * @param array             $data  Extracted invoice dataset.
		 */
		do_action( 'certibill_invoice_xml_dom', $dom, $order, $data );

		$xml = $dom->saveXML();
		if ( false === $xml ) {
			throw new \RuntimeException( esc_html__( 'Failed to serialize Factur-X CII XML document.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		return $xml;
	}

	/**
	 * Extracts the canonical EN 16931 invoice/credit-note dataset from an order or refund.
	 *
	 * Shared across ComplianceValidator, XmlBuilder, PdfEmbedder, and WebhookDispatcher
	 * so that XML, PDF, audit checks, and webhooks always reflect identical figures.
	 *
	 * @param WC_Abstract_Order    $order   WooCommerce order or refund.
	 * @param array<string, mixed> $context Optional overrides: document_number, document_type, issue_date, profile.
	 * @return array<string, mixed>
	 */
	public function extract_invoice_data( WC_Abstract_Order $order, array $context = array() ): array {
		$settings     = $this->plugin->get_settings();
		$is_refund    = ( $order instanceof WC_Order_Refund );
		$parent_order = $is_refund ? wc_get_order( $order->get_parent_id() ) : null;
		$billing_src  = ( $is_refund && $parent_order instanceof WC_Order ) ? $parent_order : $order;

		$doc_type = (string) ( $context['document_type'] ?? ( $is_refund ? OrderMeta::TYPE_CREDIT_NOTE : OrderMeta::TYPE_INVOICE ) );
		$doc_num  = (string) ( $context['document_number'] ?? $this->order_meta->get_document_number( $order ) );
		if ( '' === $doc_num ) {
			$doc_num = ( $is_refund ? 'AV-PREVIEW-' : 'FA-PREVIEW-' ) . $order->get_id();
		}

		$issue_date = (string) ( $context['issue_date'] ?? $this->order_meta->get_issue_date( $order ) );
		if ( '' === $issue_date ) {
			$date_obj   = $order->get_date_created();
			$issue_date = $date_obj ? $date_obj->date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		}

		$profile = strtoupper( (string) ( $context['profile'] ?? $settings['facturx_profile'] ?? 'EN16931' ) );
		if ( ! in_array( $profile, array( 'EN16931', 'BASIC' ), true ) ) {
			$profile = 'EN16931';
		}

		$currency = strtoupper( (string) $order->get_currency() );
		if ( '' === $currency ) {
			$currency = 'EUR';
		}

		// Seller details.
		$seller_siren = preg_replace( '/\D+/', '', (string) ( $settings['seller_siren'] ?? '' ) ) ?? '';
		$seller_siret = preg_replace( '/\D+/', '', (string) ( $settings['seller_siret'] ?? '' ) ) ?? '';
		if ( '' === $seller_siren && 14 === strlen( $seller_siret ) ) {
			$seller_siren = substr( $seller_siret, 0, 9 );
		}

		$seller = array(
			'name'              => trim( (string) ( $settings['seller_name'] ?? '' ) ),
			'legal_form'        => trim( (string) ( $settings['seller_legal_form'] ?? '' ) ),
			'capital'           => trim( (string) ( $settings['seller_capital'] ?? '' ) ),
			'rcs'               => trim( (string) ( $settings['seller_rcs'] ?? '' ) ),
			'siren'             => $seller_siren,
			'siret'             => $seller_siret,
			'vat_number'        => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $settings['seller_vat_number'] ?? '' ) ) ?? '' ),
			'vat_exempt'        => ( 'yes' === (string) ( $settings['seller_vat_exempt'] ?? 'no' ) ),
			'vat_exempt_reason' => trim( (string) ( $settings['seller_vat_exempt_reason'] ?? '' ) ),
			'address_1'         => trim( (string) ( $settings['seller_address_1'] ?? '' ) ),
			'address_2'         => trim( (string) ( $settings['seller_address_2'] ?? '' ) ),
			'postcode'          => trim( (string) ( $settings['seller_postcode'] ?? '' ) ),
			'city'              => trim( (string) ( $settings['seller_city'] ?? '' ) ),
			'country'           => strtoupper( trim( (string) ( $settings['seller_country'] ?? 'FR' ) ) ),
			'email'             => trim( (string) ( $settings['seller_email'] ?? '' ) ),
			'phone'             => trim( (string) ( $settings['seller_phone'] ?? '' ) ),
		);

		// Buyer details.
		$b2b           = $this->order_meta->get_b2b_fields( $order );
		$buyer_company = method_exists( $billing_src, 'get_billing_company' ) ? trim( (string) $billing_src->get_billing_company() ) : '';
		$buyer_person  = method_exists( $billing_src, 'get_formatted_billing_full_name' ) ? trim( (string) $billing_src->get_formatted_billing_full_name() ) : '';
		$buyer_name    = '' !== $buyer_company ? $buyer_company : $buyer_person;

		$buyer = array(
			'customer_type' => $b2b['customer_type'],
			'name'          => $buyer_name,
			'contact_name'  => $buyer_person,
			'siren'         => $b2b['siren'],
			'siret'         => $b2b['siret'],
			'vat_number'    => $b2b['vat_number'],
			'routing_code'  => $b2b['routing_code'],
			'address_1'     => method_exists( $billing_src, 'get_billing_address_1' ) ? trim( (string) $billing_src->get_billing_address_1() ) : '',
			'address_2'     => method_exists( $billing_src, 'get_billing_address_2' ) ? trim( (string) $billing_src->get_billing_address_2() ) : '',
			'postcode'      => method_exists( $billing_src, 'get_billing_postcode' ) ? trim( (string) $billing_src->get_billing_postcode() ) : '',
			'city'          => method_exists( $billing_src, 'get_billing_city' ) ? trim( (string) $billing_src->get_billing_city() ) : '',
			'country'       => method_exists( $billing_src, 'get_billing_country' ) ? strtoupper( trim( (string) $billing_src->get_billing_country() ) ) : '',
			'email'         => method_exists( $billing_src, 'get_billing_email' ) ? trim( (string) $billing_src->get_billing_email() ) : '',
			'phone'         => method_exists( $billing_src, 'get_billing_phone' ) ? trim( (string) $billing_src->get_billing_phone() ) : '',
		);

		// Build rate lookup from order tax items so exact configured percentages are preserved.
		$tax_rate_map = $this->build_tax_rate_map( $order, $parent_order );

		// Extract line items & document-level allowances.
		$lines      = array();
		$allowances = array();
		$line_no    = 1;

		// 1) Product lines.
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$raw_net = (float) $item->get_total();
			$raw_tax = (float) $item->get_total_tax();
			$raw_qty = (float) $item->get_quantity();

			$net_total = $is_refund ? abs( $raw_net ) : $raw_net;
			$tax_total = $is_refund ? abs( $raw_tax ) : $raw_tax;
			$qty       = abs( $raw_qty );
			if ( $qty <= 0.0 ) {
				$qty = 1.0;
			}

			// Skip untouched zero-qty items on partial refunds.
			if ( $is_refund && $net_total <= 0.0 && $tax_total <= 0.0 ) {
				continue;
			}

			$rate     = $this->resolve_item_tax_rate( $item->get_taxes(), $net_total, $tax_total, $tax_rate_map );
			$tax_meta = $this->resolve_tax_category( $rate, $seller, $buyer );
			$product  = $item->get_product();
			$sku      = ( $product && method_exists( $product, 'get_sku' ) ) ? (string) $product->get_sku() : '';

			$net_rounded = round( $net_total, 2 );
			$unit_net    = ( $qty > 0.0 ) ? round( $net_rounded / $qty, 4 ) : $net_rounded;

			// Guard EN 16931 BR-27 (negative item price forbidden): flip quantity sign if net is negative on an invoice.
			if ( $unit_net < 0.0 ) {
				$unit_net = abs( $unit_net );
				$qty      = -$qty;
			}

			$lines[] = array(
				'line_id'        => $line_no++,
				'type'           => 'product',
				'name'           => $this->clean_text( $item->get_name() ),
				'sku'            => $this->clean_text( $sku ),
				'quantity'       => $qty,
				'unit_code'      => 'C62',
				'unit_net_price' => $unit_net,
				'line_net_total' => $net_rounded,
				'line_tax_total' => round( $tax_total, 2 ),
				'tax_rate'       => $tax_meta['rate_percent'],
				'tax_category'   => $tax_meta['category_code'],
				'exemption'      => $tax_meta['exemption_reason'],
				'exemption_code' => $tax_meta['exemption_reason_code'],
			);
		}

		// 2) Shipping lines.
		foreach ( $order->get_items( 'shipping' ) as $ship ) {
			if ( ! $ship instanceof WC_Order_Item_Shipping ) {
				continue;
			}
			$raw_net   = (float) $ship->get_total();
			$raw_tax   = (float) $ship->get_total_tax();
			$net_total = $is_refund ? abs( $raw_net ) : $raw_net;
			$tax_total = $is_refund ? abs( $raw_tax ) : $raw_tax;

			if ( abs( $net_total ) < 0.005 && abs( $tax_total ) < 0.005 ) {
				continue;
			}

			$rate        = $this->resolve_item_tax_rate( $ship->get_taxes(), $net_total, $tax_total, $tax_rate_map );
			$tax_meta    = $this->resolve_tax_category( $rate, $seller, $buyer );
			$net_rounded = round( $net_total, 2 );

			$lines[] = array(
				'line_id'        => $line_no++,
				'type'           => 'shipping',
				'name'           => $this->clean_text( $ship->get_name() ?: __( 'Shipping', 'certibill-for-factur-x-and-woocommerce' ) ),
				'sku'            => 'SHIPPING',
				'quantity'       => 1.0,
				'unit_code'      => 'C62',
				'unit_net_price' => abs( $net_rounded ),
				'line_net_total' => $net_rounded,
				'line_tax_total' => round( $tax_total, 2 ),
				'tax_rate'       => $tax_meta['rate_percent'],
				'tax_category'   => $tax_meta['category_code'],
				'exemption'      => $tax_meta['exemption_reason'],
				'exemption_code' => $tax_meta['exemption_reason_code'],
			);
		}

		// 3) Fee lines (positive -> line item; negative -> document-level allowance so BT-146 stays >= 0).
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( ! $fee instanceof WC_Order_Item_Fee ) {
				continue;
			}
			$raw_net   = (float) $fee->get_total();
			$raw_tax   = (float) $fee->get_total_tax();
			$net_total = $is_refund ? abs( $raw_net ) : $raw_net;
			$tax_total = $is_refund ? abs( $raw_tax ) : $raw_tax;

			if ( abs( $net_total ) < 0.005 && abs( $tax_total ) < 0.005 ) {
				continue;
			}

			$rate     = $this->resolve_item_tax_rate( $fee->get_taxes(), abs( $net_total ), abs( $tax_total ), $tax_rate_map );
			$tax_meta = $this->resolve_tax_category( $rate, $seller, $buyer );

			if ( $net_total < 0.0 ) {
				$allowances[] = array(
					'reason'         => $this->clean_text( $fee->get_name() ?: __( 'Discount', 'certibill-for-factur-x-and-woocommerce' ) ),
					'amount'         => round( abs( $net_total ), 2 ),
					'tax_amount'     => round( abs( $tax_total ), 2 ),
					'tax_rate'       => $tax_meta['rate_percent'],
					'tax_category'   => $tax_meta['category_code'],
					'exemption'      => $tax_meta['exemption_reason'],
					'exemption_code' => $tax_meta['exemption_reason_code'],
				);
			} else {
				$net_rounded = round( $net_total, 2 );
				$lines[]     = array(
					'line_id'        => $line_no++,
					'type'           => 'fee',
					'name'           => $this->clean_text( $fee->get_name() ?: __( 'Fee', 'certibill-for-factur-x-and-woocommerce' ) ),
					'sku'            => 'FEE',
					'quantity'       => 1.0,
					'unit_code'      => 'C62',
					'unit_net_price' => $net_rounded,
					'line_net_total' => $net_rounded,
					'line_tax_total' => round( $tax_total, 2 ),
					'tax_rate'       => $tax_meta['rate_percent'],
					'tax_category'   => $tax_meta['category_code'],
					'exemption'      => $tax_meta['exemption_reason'],
					'exemption_code' => $tax_meta['exemption_reason_code'],
				);
			}
		}

		// 4) Fallback synthetic line for amount-only WooCommerce refunds without itemized lines.
		if ( $is_refund && empty( $lines ) ) {
			$refund_gross = round( abs( (float) $order->get_total() ), 2 );
			$refund_tax   = round( abs( (float) $order->get_total_tax() ), 2 );
			$refund_net   = round( $refund_gross - $refund_tax, 2 );

			// If merchant refunded a lump sum without splitting VAT, infer blended rate from parent when single-rate.
			$rate = 0.0;
			if ( $refund_tax > 0.0 && $refund_net > 0.0 ) {
				$rate = round( ( $refund_tax / $refund_net ) * 100, 2 );
			} elseif ( $refund_tax <= 0.0 && $parent_order instanceof WC_Order ) {
				$parent_tax = (float) $parent_order->get_total_tax();
				$parent_net = (float) $parent_order->get_total() - $parent_tax;
				if ( $parent_tax > 0.0 && $parent_net > 0.0 && count( $tax_rate_map ) === 1 ) {
					$rate       = (float) reset( $tax_rate_map );
					$refund_net = round( $refund_gross / ( 1 + ( $rate / 100 ) ), 2 );
					$refund_tax = round( $refund_gross - $refund_net, 2 );
				}
			}

			$tax_meta = $this->resolve_tax_category( $rate, $seller, $buyer );
			$reason   = method_exists( $order, 'get_reason' ) ? trim( (string) $order->get_reason() ) : '';
			$label    = '' !== $reason
				? sprintf(
					/* translators: %s: refund reason. */
					__( 'Refund: %s', 'certibill-for-factur-x-and-woocommerce' ),
					$reason
				)
				: sprintf(
					/* translators: %s: parent order number. */
					__( 'Credit note for order #%s', 'certibill-for-factur-x-and-woocommerce' ),
					$parent_order instanceof WC_Order ? $parent_order->get_order_number() : (string) $order->get_parent_id()
				);

			$lines[] = array(
				'line_id'        => 1,
				'type'           => 'refund_lump_sum',
				'name'           => $this->clean_text( $label ),
				'sku'            => 'REFUND',
				'quantity'       => 1.0,
				'unit_code'      => 'C62',
				'unit_net_price' => max( 0.0, $refund_net ),
				'line_net_total' => max( 0.0, $refund_net ),
				'line_tax_total' => max( 0.0, $refund_tax ),
				'tax_rate'       => $tax_meta['rate_percent'],
				'tax_category'   => $tax_meta['category_code'],
				'exemption'      => $tax_meta['exemption_reason'],
				'exemption_code' => $tax_meta['exemption_reason_code'],
			);
		}

		// Group VAT breakdown per (CategoryCode, RateApplicablePercent) per EN 16931 BG-23.
		$tax_groups = array();

		foreach ( $lines as $line ) {
			$key = $line['tax_category'] . '|' . $this->format_amount( (float) $line['tax_rate'] );
			if ( ! isset( $tax_groups[ $key ] ) ) {
				$tax_groups[ $key ] = array(
					'category_code'         => $line['tax_category'],
					'rate_percent'          => (float) $line['tax_rate'],
					'basis_amount'          => 0.0,
					'calculated_amount'     => 0.0,
					'exemption_reason'      => $line['exemption'],
					'exemption_reason_code' => $line['exemption_code'],
				);
			}
			$tax_groups[ $key ]['basis_amount'] += (float) $line['line_net_total'];
		}

		foreach ( $allowances as $allowance ) {
			$key = $allowance['tax_category'] . '|' . $this->format_amount( (float) $allowance['tax_rate'] );
			if ( ! isset( $tax_groups[ $key ] ) ) {
				$tax_groups[ $key ] = array(
					'category_code'         => $allowance['tax_category'],
					'rate_percent'          => (float) $allowance['tax_rate'],
					'basis_amount'          => 0.0,
					'calculated_amount'     => 0.0,
					'exemption_reason'      => $allowance['exemption'],
					'exemption_reason_code' => $allowance['exemption_code'],
				);
			}
			$tax_groups[ $key ]['basis_amount'] -= (float) $allowance['amount'];
		}

		// Ensure at least one tax breakdown row exists for zero-value orders.
		if ( empty( $tax_groups ) ) {
			$fallback_tax = $this->resolve_tax_category( 0.0, $seller, $buyer );
			$tax_groups[] = array(
				'category_code'         => $fallback_tax['category_code'],
				'rate_percent'          => $fallback_tax['rate_percent'],
				'basis_amount'          => 0.0,
				'calculated_amount'     => 0.0,
				'exemption_reason'      => $fallback_tax['exemption_reason'],
				'exemption_reason_code' => $fallback_tax['exemption_reason_code'],
			);
		}

		$tax_breakdown   = array();
		$tax_basis_total = 0.0;
		$tax_total       = 0.0;

		foreach ( $tax_groups as $group ) {
			$basis      = round( (float) $group['basis_amount'], 2 );
			$calculated = round( $basis * ( (float) $group['rate_percent'] / 100.0 ), 2 );

			$group['basis_amount']      = $basis;
			$group['calculated_amount'] = $calculated;
			$tax_breakdown[]            = $group;

			$tax_basis_total += $basis;
			$tax_total       += $calculated;
		}

		$line_total_amount      = round( array_sum( array_column( $lines, 'line_net_total' ) ), 2 );
		$allowance_total_amount = round( array_sum( array_column( $allowances, 'amount' ) ), 2 );
		$charge_total_amount    = 0.0;
		$tax_basis_total        = round( $tax_basis_total, 2 );
		$tax_total              = round( $tax_total, 2 );

		$wc_total       = round( abs( (float) $order->get_total() ), 2 );
		$raw_grand      = round( $tax_basis_total + $tax_total, 2 );
		$rounding_delta = round( $wc_total - $raw_grand, 2 );

		// Apply EN 16931 BT-114 RoundingAmount only for tiny WooCommerce tax-rounding deltas (<= 0.02).
		if ( abs( $rounding_delta ) <= 0.02 && abs( $rounding_delta ) >= 0.01 && 'EN16931' === $profile ) {
			$grand_total = $wc_total;
		} else {
			$rounding_delta = 0.0;
			$grand_total    = $raw_grand;
		}

		// Determine paid vs due amount.
		$is_paid = false;
		if ( ! $is_refund && $order instanceof WC_Order ) {
			$is_paid = ( null !== $order->get_date_paid() || in_array( $order->get_status(), array( 'processing', 'completed' ), true ) );
		}
		$prepaid_amount = ( ! $is_refund && $is_paid ) ? $grand_total : 0.0;
		$due_amount     = round( max( 0.0, $grand_total - $prepaid_amount ), 2 );

		// Payment terms & due date.
		$due_days = absint( $settings['payment_due_days'] ?? 0 );
		$due_date = $issue_date;
		if ( $due_days > 0 ) {
			$ts = strtotime( $issue_date . ' +' . $due_days . ' days' );
			if ( false !== $ts ) {
				$due_date = gmdate( 'Y-m-d', $ts );
			}
		}

		$payment_method_id    = method_exists( $billing_src, 'get_payment_method' ) ? (string) $billing_src->get_payment_method() : '';
		$payment_method_title = method_exists( $billing_src, 'get_payment_method_title' ) ? (string) $billing_src->get_payment_method_title() : '';
		$seller_iban          = strtoupper( preg_replace( '/\s+/', '', (string) ( $settings['seller_iban'] ?? '' ) ) ?? '' );
		$seller_bic           = strtoupper( preg_replace( '/\s+/', '', (string) ( $settings['seller_bic'] ?? '' ) ) ?? '' );
		$means_code           = $this->map_payment_means_code( $payment_method_id, $seller_iban );

		// Document notes (Legal registration info REG, Payment penalties PMD, Custom footer AAI).
		$notes     = array();
		$reg_parts = array_filter(
			array(
				$seller['legal_form'],
				'' !== $seller['capital'] ? sprintf( 'Capital %s', $seller['capital'] ) : '',
				$seller['rcs'],
				'' !== $seller['siret'] ? sprintf( 'SIRET %s', $seller['siret'] ) : ( '' !== $seller['siren'] ? sprintf( 'SIREN %s', $seller['siren'] ) : '' ),
			)
		);
		if ( ! empty( $reg_parts ) ) {
			$notes[] = array(
				'subject_code' => 'REG',
				'content'      => implode( ' - ', $reg_parts ),
			);
		}
		$payment_terms_text = trim( (string) ( $settings['payment_terms_text'] ?? '' ) );
		if ( '' === $payment_terms_text ) {
			$payment_terms_text = Plugin::get_default_payment_terms_text();
		}
		if ( '' !== $payment_terms_text ) {
			$notes[] = array(
				'subject_code' => 'PMD',
				'content'      => $payment_terms_text,
			);
		}
		$footer_notice = trim( (string) ( $settings['footer_legal_notice'] ?? '' ) );
		if ( '' !== $footer_notice ) {
			$notes[] = array(
				'subject_code' => 'AAI',
				'content'      => $footer_notice,
			);
		}

		$order_ref = ( $billing_src instanceof WC_Order ) ? (string) $billing_src->get_order_number() : (string) $order->get_id();
		$buyer_ref = '' !== $buyer['routing_code'] ? $buyer['routing_code'] : $order_ref;

		$preceding_number = '';
		$preceding_date   = '';
		if ( $is_refund && $parent_order instanceof WC_Order ) {
			$preceding_number = $this->order_meta->get_document_number( $parent_order );
			$preceding_date   = $this->order_meta->get_issue_date( $parent_order );
		}

		$delivery_date = $issue_date;
		if ( $billing_src instanceof WC_Order && $billing_src->get_date_completed() ) {
			$delivery_date = $billing_src->get_date_completed()->date( 'Y-m-d' );
		}

		$dataset = array(
			'document'      => array(
				'order_id'                 => $order->get_id(),
				'parent_order_id'          => $is_refund ? $order->get_parent_id() : 0,
				'number'                   => $doc_num,
				'type_code'                => $doc_type,
				'is_credit_note'           => ( OrderMeta::TYPE_CREDIT_NOTE === $doc_type ),
				'profile'                  => $profile,
				'issue_date'               => $issue_date,
				'delivery_date'            => $delivery_date,
				'currency'                 => $currency,
				'order_reference'          => $order_ref,
				'buyer_reference'          => $buyer_ref,
				'preceding_invoice_number' => $preceding_number,
				'preceding_invoice_date'   => $preceding_date,
				'notes'                    => $notes,
			),
			'seller'        => $seller,
			'buyer'         => $buyer,
			'lines'         => $lines,
			'allowances'    => $allowances,
			'tax_breakdown' => $tax_breakdown,
			'totals'        => array(
				'line_total_amount'      => $line_total_amount,
				'charge_total_amount'    => $charge_total_amount,
				'allowance_total_amount' => $allowance_total_amount,
				'tax_basis_total_amount' => $tax_basis_total,
				'tax_total_amount'       => $tax_total,
				'rounding_amount'        => $rounding_delta,
				'grand_total_amount'     => $grand_total,
				'total_prepaid_amount'   => $prepaid_amount,
				'due_payable_amount'     => $due_amount,
			),
			'payment'       => array(
				'method_id'   => $payment_method_id,
				'means_code'  => $means_code,
				'means_label' => $this->clean_text( $payment_method_title ),
				'iban'        => $seller_iban,
				'bic'         => $seller_bic,
				'terms_text'  => $payment_terms_text,
				'due_date'    => $due_date,
				'is_paid'     => $is_paid,
			),
		);

		/**
		 * Filter the canonical invoice dataset before XML/PDF rendering.
		 *
		 * @param array             $dataset Structured invoice data.
		 * @param WC_Abstract_Order $order   Order or refund.
		 */
		return (array) apply_filters( 'certibill_invoice_data', $dataset, $order );
	}

	/**
	 * Appends a SellerTradeParty or BuyerTradeParty node in strict CII D16B element order.
	 *
	 * @param DOMDocument          $dom         DOMDocument instance.
	 * @param DOMElement           $parent_node Parent element.
	 * @param string               $tag_name    Qualified tag name (`ram:SellerTradeParty` or `ram:BuyerTradeParty`).
	 * @param array<string, mixed> $party       Seller or buyer data.
	 */
	private function append_trade_party( DOMDocument $dom, DOMElement $parent_node, string $tag_name, array $party ): void {
		$node = $this->add_el( $dom, $parent_node, self::NS_RAM, $tag_name );
		$this->add_el( $dom, $node, self::NS_RAM, 'ram:Name', (string) $party['name'] );

		// Legal Organization Identifier (SIREN with ISO 6523 ICD schemeID="0002").
		if ( '' !== (string) ( $party['siren'] ?? '' ) ) {
			$org = $this->add_el( $dom, $node, self::NS_RAM, 'ram:SpecifiedLegalOrganization' );
			$id  = $this->add_el( $dom, $org, self::NS_RAM, 'ram:ID', (string) $party['siren'] );
			$id->setAttribute( 'schemeID', '0002' );
		}

		// Postal Trade Address (strict CII sequence: PostcodeCode -> LineOne -> LineTwo -> CityName -> CountryID).
		$addr = $this->add_el( $dom, $node, self::NS_RAM, 'ram:PostalTradeAddress' );
		if ( '' !== (string) ( $party['postcode'] ?? '' ) ) {
			$this->add_el( $dom, $addr, self::NS_RAM, 'ram:PostcodeCode', (string) $party['postcode'] );
		}
		if ( '' !== (string) ( $party['address_1'] ?? '' ) ) {
			$this->add_el( $dom, $addr, self::NS_RAM, 'ram:LineOne', (string) $party['address_1'] );
		}
		if ( '' !== (string) ( $party['address_2'] ?? '' ) ) {
			$this->add_el( $dom, $addr, self::NS_RAM, 'ram:LineTwo', (string) $party['address_2'] );
		}
		if ( '' !== (string) ( $party['city'] ?? '' ) ) {
			$this->add_el( $dom, $addr, self::NS_RAM, 'ram:CityName', (string) $party['city'] );
		}
		$this->add_el( $dom, $addr, self::NS_RAM, 'ram:CountryID', (string) ( $party['country'] ?: 'FR' ) );

		// Electronic address (EAS schemeID="EM" for email).
		if ( '' !== (string) ( $party['email'] ?? '' ) && is_email( (string) $party['email'] ) ) {
			$uri    = $this->add_el( $dom, $node, self::NS_RAM, 'ram:URIUniversalCommunication' );
			$uri_id = $this->add_el( $dom, $uri, self::NS_RAM, 'ram:URIID', (string) $party['email'] );
			$uri_id->setAttribute( 'schemeID', 'EM' );
		}

		// VAT Registration Identifier (schemeID="VA").
		if ( '' !== (string) ( $party['vat_number'] ?? '' ) ) {
			$tax_reg = $this->add_el( $dom, $node, self::NS_RAM, 'ram:SpecifiedTaxRegistration' );
			$va_id   = $this->add_el( $dom, $tax_reg, self::NS_RAM, 'ram:ID', (string) $party['vat_number'] );
			$va_id->setAttribute( 'schemeID', 'VA' );
		}
	}

	/**
	 * Builds a map of WooCommerce tax_rate_id => numeric percentage from order tax items.
	 *
	 * @param WC_Abstract_Order $order        Current order or refund.
	 * @param WC_Order|null     $parent_order Optional parent order for refunds.
	 * @return array<int, float>
	 */
	private function build_tax_rate_map( WC_Abstract_Order $order, ?WC_Order $parent_order ): array {
		$map     = array();
		$sources = array( $order );
		if ( $parent_order instanceof WC_Order ) {
			$sources[] = $parent_order;
		}

		foreach ( $sources as $src ) {
			foreach ( $src->get_taxes() as $tax_item ) {
				$rate_id = (int) $tax_item->get_rate_id();
				if ( $rate_id > 0 && ! isset( $map[ $rate_id ] ) ) {
					$percent = method_exists( $tax_item, 'get_rate_percent' ) ? $tax_item->get_rate_percent() : null;
					if ( is_numeric( $percent ) ) {
						$map[ $rate_id ] = round( (float) $percent, 2 );
					} elseif ( class_exists( 'WC_Tax' ) ) {
						$map[ $rate_id ] = round( (float) \WC_Tax::get_rate_percent_value( $rate_id ), 2 );
					}
				}
			}
		}

		return $map;
	}

	/**
	 * Resolves the exact VAT rate percentage for an order line item.
	 *
	 * @param mixed             $item_taxes   Result of `$item->get_taxes()`.
	 * @param float             $net_total    Line net total (positive).
	 * @param float             $tax_total    Line tax total (positive).
	 * @param array<int, float> $tax_rate_map Map of rate_id => percent.
	 * @return float
	 */
	private function resolve_item_tax_rate( mixed $item_taxes, float $net_total, float $tax_total, array $tax_rate_map ): float {
		if ( is_array( $item_taxes ) && ! empty( $item_taxes['total'] ) && is_array( $item_taxes['total'] ) ) {
			$matched_rates = array();
			foreach ( $item_taxes['total'] as $rate_id => $amount ) {
				if ( '' !== (string) $amount && abs( (float) $amount ) > 0.0 ) {
					$id = (int) $rate_id;
					if ( isset( $tax_rate_map[ $id ] ) ) {
						$matched_rates[] = $tax_rate_map[ $id ];
					}
				}
			}
			if ( 1 === count( $matched_rates ) ) {
				return $matched_rates[0];
			}
			if ( count( $matched_rates ) > 1 ) {
				return round( array_sum( $matched_rates ), 2 );
			}
		}

		if ( abs( $tax_total ) < 0.005 || abs( $net_total ) < 0.005 ) {
			return 0.0;
		}

		return round( ( abs( $tax_total ) / abs( $net_total ) ) * 100.0, 2 );
	}

	/**
	 * Resolves the UNTDID 5305 VAT category code and legal exemption reason.
	 *
	 * @param float                $rate   VAT rate percentage.
	 * @param array<string, mixed> $seller Seller details.
	 * @param array<string, mixed> $buyer  Buyer details.
	 * @return array{category_code: string, rate_percent: float, exemption_reason: string, exemption_reason_code: string}
	 */
	private function resolve_tax_category( float $rate, array $seller, array $buyer ): array {
		if ( $rate > 0.0 ) {
			return array(
				'category_code'         => 'S',
				'rate_percent'          => round( $rate, 2 ),
				'exemption_reason'      => '',
				'exemption_reason_code' => '',
			);
		}

		if ( ! empty( $seller['vat_exempt'] ) ) {
			return array(
				'category_code'         => 'E',
				'rate_percent'          => 0.0,
				'exemption_reason'      => (string) ( $seller['vat_exempt_reason'] ?: Plugin::get_default_vat_exempt_reason() ),
				'exemption_reason_code' => 'VATEX-EU-O',
			);
		}

		$seller_country = (string) ( $seller['country'] ?? 'FR' );
		$buyer_country  = (string) ( $buyer['country'] ?? '' );
		$buyer_vat      = (string) ( $buyer['vat_number'] ?? '' );

		if ( '' !== $buyer_country && $buyer_country !== $seller_country ) {
			if ( ComplianceValidator::is_eu_country( $seller_country ) && ComplianceValidator::is_eu_country( $buyer_country ) ) {
				if ( '' !== $buyer_vat ) {
					return array(
						'category_code'         => 'K',
						'rate_percent'          => 0.0,
						'exemption_reason'      => 'Exoneration de TVA, livraison intracommunautaire (art. 262 ter I du CGI)',
						'exemption_reason_code' => 'VATEX-EU-IC',
					);
				}
			} elseif ( ComplianceValidator::is_eu_country( $seller_country ) && ! ComplianceValidator::is_eu_country( $buyer_country ) ) {
				return array(
					'category_code'         => 'G',
					'rate_percent'          => 0.0,
					'exemption_reason'      => 'Exoneration de TVA, exportation hors UE (art. 262 I du CGI)',
					'exemption_reason_code' => 'VATEX-EU-G',
				);
			}
		}

		return array(
			'category_code'         => 'Z',
			'rate_percent'          => 0.0,
			'exemption_reason'      => '',
			'exemption_reason_code' => '',
		);
	}

	/**
	 * Maps WooCommerce payment gateway slugs to UN/CEFACT UNTDID 4461 payment means codes.
	 *
	 * Per EN 16931 rule BR-61 / CII-SR-470, codes `30` (Credit transfer) and `58`
	 * (SEPA credit transfer) strictly require a Payee IBAN/account identifier (`BT-84`).
	 * When no IBAN is configured in seller settings, we safely fall back to code `1`
	 * (Instrument not defined) so the XML stays 100% Schematron compliant.
	 *
	 * @param string $gateway_id  WooCommerce gateway slug.
	 * @param string $seller_iban Sanitized seller IBAN (may be empty).
	 * @return string
	 */
	private function map_payment_means_code( string $gateway_id, string $seller_iban = '' ): string {
		$id       = strtolower( $gateway_id );
		$has_iban = ( '' !== $seller_iban );

		if ( str_contains( $id, 'bacs' ) || str_contains( $id, 'sepa' ) || str_contains( $id, 'bank' ) || str_contains( $id, 'transfer' ) ) {
			$code = $has_iban ? '58' : '1'; // SEPA Credit Transfer requires IBAN (CII-SR-470 / BR-61).
		} elseif ( str_contains( $id, 'card' ) || str_contains( $id, 'stripe' ) || str_contains( $id, 'mollie' ) || str_contains( $id, 'payplug' ) || str_contains( $id, 'woocommerce_payments' ) || str_contains( $id, 'apple' ) || str_contains( $id, 'google' ) ) {
			$code = '48'; // Bank card.
		} elseif ( str_contains( $id, 'paypal' ) ) {
			$code = '42'; // Payment to bank account / electronic wallet.
		} elseif ( str_contains( $id, 'cheque' ) || str_contains( $id, 'check' ) ) {
			$code = '20'; // Cheque.
		} elseif ( str_contains( $id, 'cod' ) || str_contains( $id, 'cash' ) ) {
			$code = '10'; // In cash.
		} else {
			$code = $has_iban ? '30' : '1'; // Credit transfer when IBAN exists, otherwise Instrument not defined.
		}

		/**
		 * Filter the mapped UNTDID 4461 payment means code.
		 *
		 * @param string $code       Resolved UNTDID 4461 code.
		 * @param string $gateway_id WooCommerce payment method ID.
		 */
		$code = (string) apply_filters( 'certibill_payment_means_code', $code, $gateway_id );

		// Final EN 16931 BR-61 / CII-SR-470 guard: never emit 30 or 58 without BT-84 IBAN.
		if ( ! $has_iban && in_array( $code, array( '30', '58' ), true ) ) {
			$code = '1';
		}

		return $code;
	}

	/**
	 * Helper to create and append a namespaced DOM element with safe text node.
	 *
	 * @param DOMDocument $dom         DOMDocument instance.
	 * @param DOMElement  $parent_node Parent node.
	 * @param string      $ns          Namespace URI.
	 * @param string      $name        Qualified element name.
	 * @param string|null $value       Optional text value.
	 * @return DOMElement
	 */
	private function add_el( DOMDocument $dom, DOMElement $parent_node, string $ns, string $name, ?string $value = null ): DOMElement {
		$el = $dom->createElementNS( $ns, $name );
		if ( null !== $value ) {
			$el->appendChild( $dom->createTextNode( $value ) );
		}
		$parent_node->appendChild( $el );
		return $el;
	}

	/**
	 * Formats an ISO date (`YYYY-MM-DD`) into CII format 102 (`YYYYMMDD`).
	 *
	 * @param string $iso_date ISO date string.
	 * @return string
	 */
	private function format_cii_date( string $iso_date ): string {
		$digits = preg_replace( '/\D+/', '', $iso_date ) ?? '';
		if ( strlen( $digits ) >= 8 ) {
			return substr( $digits, 0, 8 );
		}
		return gmdate( 'Ymd' );
	}

	/**
	 * Formats a monetary total strictly to 2 decimal places without thousands separator.
	 *
	 * @param float $amount Monetary amount.
	 * @return string
	 */
	private function format_amount( float $amount ): string {
		if ( abs( $amount ) < 0.00001 ) {
			$amount = 0.0;
		}
		return number_format( $amount, 2, '.', '' );
	}

	/**
	 * Formats a net unit price (2 to 4 decimals, stripping redundant trailing zeros beyond 2 decimals).
	 *
	 * @param float $price Net unit price.
	 * @return string
	 */
	private function format_price( float $price ): string {
		$formatted = number_format( $price, 4, '.', '' );
		$trimmed   = rtrim( $formatted, '0' );
		$parts     = explode( '.', $trimmed );
		$decimals  = isset( $parts[1] ) ? strlen( $parts[1] ) : 0;
		if ( $decimals < 2 ) {
			return number_format( $price, 2, '.', '' );
		}
		return $trimmed;
	}

	/**
	 * Formats a quantity cleanly for CII XML.
	 *
	 * @param float $qty Quantity.
	 * @return string
	 */
	private function format_quantity( float $qty ): string {
		if ( floor( $qty ) === $qty ) {
			return number_format( $qty, 2, '.', '' );
		}
		return rtrim( number_format( $qty, 4, '.', '' ), '0' );
	}

	/**
	 * Strips HTML tags and invalid XML control characters from strings.
	 *
	 * @param string $text Raw string.
	 * @return string
	 */
	private function clean_text( string $text ): string {
		$decoded = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
		$cleaned = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $decoded ) ?? $decoded;
		return trim( preg_replace( '/\s+/u', ' ', $cleaned ) ?? $cleaned );
	}
}
