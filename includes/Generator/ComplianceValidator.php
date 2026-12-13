<?php
/**
 * EN 16931 / Factur-X compliance audit engine.
 *
 * Verifies mandatory seller, buyer, tax, address, and HT/TVA/TTC arithmetic
 * rules before Factur-X XML & PDF/A-3 generation.
 *
 * @package CertiBill
 */

namespace CertiBill\Generator;

use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use WC_Abstract_Order;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates WooCommerce orders and refunds against EN 16931 & French 2026/2027 rules.
 */
final class ComplianceValidator {

	/**
	 * European Union ISO 3166-1 alpha-2 country codes.
	 *
	 * @var array<int, string>
	 */
	public const EU_COUNTRIES = array(
		'AT',
		'BE',
		'BG',
		'CY',
		'CZ',
		'DE',
		'DK',
		'EE',
		'ES',
		'FI',
		'FR',
		'GR',
		'HR',
		'HU',
		'IE',
		'IT',
		'LT',
		'LU',
		'LV',
		'MT',
		'NL',
		'PL',
		'PT',
		'RO',
		'SE',
		'SI',
		'SK',
	);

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
	 * Audits an order or refund against EN 16931 mandatory business rules.
	 *
	 * @param WC_Abstract_Order $order Order or refund instance.
	 * @return array{
	 *     status: string,
	 *     is_valid: bool,
	 *     errors: array<int, array{code: string, field: string, message: string}>,
	 *     warnings: array<int, array{code: string, field: string, message: string}>,
	 *     checked_at: string
	 * }
	 */
	public function validate( WC_Abstract_Order $order ): array {
		$settings = $this->plugin->get_settings();
		$errors   = array();
		$warnings = array();

		$add_error = static function ( string $code, string $field, string $message ) use ( &$errors ): void {
			$errors[] = array(
				'code'    => $code,
				'field'   => $field,
				'message' => $message,
			);
		};

		$add_warning = static function ( string $code, string $field, string $message ) use ( &$warnings ): void {
			$warnings[] = array(
				'code'    => $code,
				'field'   => $field,
				'message' => $message,
			);
		};

		$is_refund    = ( $order instanceof WC_Order_Refund );
		$billing_src  = $order;
		$parent_order = null;

		if ( $is_refund ) {
			$parent_order = wc_get_order( $order->get_parent_id() );
			if ( $parent_order instanceof WC_Order ) {
				$billing_src = $parent_order;
			} else {
				$add_error( 'DOC-04', 'parent_order', __( 'Parent order not found for this refund.', 'certibill-for-factur-x-and-woocommerce' ) );
			}
		}

		// =====================================================================
		// 1. SELLER RULES (EN 16931 BG-4 / French e-invoicing mandatory fields)
		// =====================================================================
		$seller_name    = trim( (string) ( $settings['seller_name'] ?? '' ) );
		$seller_siren   = preg_replace( '/\D+/', '', (string) ( $settings['seller_siren'] ?? '' ) ) ?? '';
		$seller_siret   = preg_replace( '/\D+/', '', (string) ( $settings['seller_siret'] ?? '' ) ) ?? '';
		$seller_vat     = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $settings['seller_vat_number'] ?? '' ) ) ?? '' );
		$seller_exempt  = ( 'yes' === (string) ( $settings['seller_vat_exempt'] ?? 'no' ) );
		$seller_addr1   = trim( (string) ( $settings['seller_address_1'] ?? '' ) );
		$seller_zip     = trim( (string) ( $settings['seller_postcode'] ?? '' ) );
		$seller_city    = trim( (string) ( $settings['seller_city'] ?? '' ) );
		$seller_country = strtoupper( trim( (string) ( $settings['seller_country'] ?? '' ) ) );
		$seller_email   = trim( (string) ( $settings['seller_email'] ?? '' ) );

		if ( '' === $seller_siren && 14 === strlen( $seller_siret ) ) {
			$seller_siren = substr( $seller_siret, 0, 9 );
		}

		if ( '' === $seller_name ) {
			$add_error( 'BR-06', 'seller_name', __( 'Seller legal name (BT-27) is missing in plugin settings.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( ! self::is_valid_iso_country( $seller_country ) ) {
			$add_error( 'BR-09', 'seller_country', __( 'Seller ISO country code (BT-40) is missing or invalid.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( '' === $seller_addr1 || '' === $seller_zip || '' === $seller_city ) {
			$add_error( 'BR-08', 'seller_address', __( 'Seller complete postal address (street, postcode, city) is required.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( 'FR' === $seller_country ) {
			if ( '' === $seller_siren ) {
				$add_error( 'FR-SEL-SIREN', 'seller_siren', __( 'Seller 9-digit SIREN (BT-30) is mandatory for French companies.', 'certibill-for-factur-x-and-woocommerce' ) );
			} elseif ( ! self::is_valid_siren( $seller_siren ) ) {
				$add_error( 'FR-SEL-SIREN-LUHN', 'seller_siren', __( 'Seller SIREN is invalid (must be 9 digits passing the Luhn check).', 'certibill-for-factur-x-and-woocommerce' ) );
			}

			if ( '' !== $seller_siret ) {
				if ( ! self::is_valid_siret( $seller_siret ) ) {
					$add_error( 'FR-SEL-SIRET-LUHN', 'seller_siret', __( 'Seller SIRET is invalid (must be 14 digits passing Luhn verification).', 'certibill-for-factur-x-and-woocommerce' ) );
				} elseif ( '' !== $seller_siren && 0 !== strpos( $seller_siret, $seller_siren ) ) {
					$add_error( 'FR-SEL-SIRET-MATCH', 'seller_siret', __( 'Seller SIRET does not match the configured 9-digit SIREN.', 'certibill-for-factur-x-and-woocommerce' ) );
				}
			}
		} elseif ( '' !== $seller_siren && ! self::is_valid_siren( $seller_siren ) ) {
			$add_warning( 'SEL-SIREN-FMT', 'seller_siren', __( 'Seller SIREN does not match the 9-digit Luhn format.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		$order_tax_abs = abs( (float) $order->get_total_tax() );
		if ( ! $seller_exempt ) {
			if ( '' === $seller_vat && $order_tax_abs > 0.0 ) {
				$add_error( 'BR-S-02', 'seller_vat_number', __( 'Seller EU VAT number (BT-31) is mandatory when VAT is charged.', 'certibill-for-factur-x-and-woocommerce' ) );
			} elseif ( '' !== $seller_vat ) {
				if ( ! self::is_valid_eu_vat_format( $seller_vat ) ) {
					$add_error( 'SEL-VAT-FMT', 'seller_vat_number', __( 'Seller VAT number format is invalid (expected ISO prefix + alphanumeric identifier, e.g. FRXX123456789).', 'certibill-for-factur-x-and-woocommerce' ) );
				} elseif ( 'FR' === $seller_country && '' !== $seller_siren && self::is_valid_siren( $seller_siren ) ) {
					$expected_fr_vat = self::compute_french_vat( $seller_siren );
					if ( '' !== $expected_fr_vat && 0 === strpos( $seller_vat, 'FR' ) && $seller_vat !== $expected_fr_vat ) {
						$add_warning(
							'SEL-VAT-KEY',
							'seller_vat_number',
							sprintf(
								/* translators: %s: expected French VAT number. */
								__( 'Seller French VAT number does not match the SIREN control key (expected %s).', 'certibill-for-factur-x-and-woocommerce' ),
								$expected_fr_vat
							)
						);
					}
				}
			}
		} else {
			if ( '' === trim( (string) ( $settings['seller_vat_exempt_reason'] ?? '' ) ) ) {
				$add_error( 'BR-E-10', 'seller_vat_exempt_reason', __( 'A VAT exemption legal mention (BT-120) is mandatory when VAT exemption is enabled.', 'certibill-for-factur-x-and-woocommerce' ) );
			}
			if ( $order_tax_abs > 0.0 ) {
				$add_warning( 'SEL-VAT-EXEMPT-MISMATCH', 'seller_vat_exempt', __( 'Seller is configured as VAT-exempt, yet this order contains positive tax amounts.', 'certibill-for-factur-x-and-woocommerce' ) );
			}
		}

		if ( '' === $seller_email || ! is_email( $seller_email ) ) {
			$add_warning( 'BT-34', 'seller_email', __( 'Seller electronic address (email, BT-34) is recommended for EN 16931 / PDP routing.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		// =====================================================================
		// 2. BUYER RULES (EN 16931 BG-7 + B2B SIREN / VAT)
		// =====================================================================
		$b2b           = $this->order_meta->get_b2b_fields( $order );
		$is_b2b        = ( 'business' === $b2b['customer_type'] );
		$buyer_company = method_exists( $billing_src, 'get_billing_company' ) ? trim( (string) $billing_src->get_billing_company() ) : '';
		$buyer_person  = method_exists( $billing_src, 'get_formatted_billing_full_name' ) ? trim( (string) $billing_src->get_formatted_billing_full_name() ) : '';
		$buyer_name    = '' !== $buyer_company ? $buyer_company : $buyer_person;
		$buyer_addr1   = method_exists( $billing_src, 'get_billing_address_1' ) ? trim( (string) $billing_src->get_billing_address_1() ) : '';
		$buyer_zip     = method_exists( $billing_src, 'get_billing_postcode' ) ? trim( (string) $billing_src->get_billing_postcode() ) : '';
		$buyer_city    = method_exists( $billing_src, 'get_billing_city' ) ? trim( (string) $billing_src->get_billing_city() ) : '';
		$buyer_country = method_exists( $billing_src, 'get_billing_country' ) ? strtoupper( trim( (string) $billing_src->get_billing_country() ) ) : '';
		$buyer_siren   = $b2b['siren'];
		$buyer_siret   = $b2b['siret'];
		$buyer_vat     = $b2b['vat_number'];

		if ( '' === $buyer_name ) {
			$add_error( 'BR-07', 'buyer_name', __( 'Buyer name or company name (BT-44) is missing on the order.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( ! self::is_valid_iso_country( $buyer_country ) ) {
			$add_error( 'BR-11', 'buyer_country', __( 'Buyer billing ISO country code (BT-55) is missing or invalid.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( '' === $buyer_addr1 || '' === $buyer_zip || '' === $buyer_city ) {
			$add_error( 'BR-10', 'buyer_address', __( 'Buyer billing postal address (street, postcode, city) is incomplete.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( $is_b2b && 'FR' === $buyer_country ) {
			if ( '' === $buyer_siren ) {
				$add_error( 'FR-BUY-SIREN', 'buyer_siren', __( 'Buyer 9-digit SIREN (BT-47) is required for French B2B invoices (2026/2027 mandate).', 'certibill-for-factur-x-and-woocommerce' ) );
			} elseif ( ! self::is_valid_siren( $buyer_siren ) ) {
				$add_error( 'FR-BUY-SIREN-LUHN', 'buyer_siren', __( 'Buyer SIREN failed 9-digit Luhn checksum validation.', 'certibill-for-factur-x-and-woocommerce' ) );
			}

			if ( '' !== $buyer_siret && ! self::is_valid_siret( $buyer_siret ) ) {
				$add_error( 'FR-BUY-SIRET-LUHN', 'buyer_siret', __( 'Buyer SIRET failed 14-digit Luhn checksum validation.', 'certibill-for-factur-x-and-woocommerce' ) );
			}
		} elseif ( '' !== $buyer_siren && ! self::is_valid_siren( $buyer_siren ) ) {
			$add_warning( 'BUY-SIREN-FMT', 'buyer_siren', __( 'Buyer SIREN does not pass Luhn validation.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( '' !== $buyer_vat ) {
			if ( ! self::is_valid_eu_vat_format( $buyer_vat ) ) {
				$add_error( 'BUY-VAT-FMT', 'buyer_vat_number', __( 'Buyer EU VAT number format is invalid.', 'certibill-for-factur-x-and-woocommerce' ) );
			} else {
				/**
				 * Extension point for live EU VAT validation (e.g. VIES API).
				 * Return true if verified, false if invalid, or null if not checked.
				 *
				 * @param bool|null         $vies_valid    Default null.
				 * @param string            $buyer_vat     Sanitized EU VAT number.
				 * @param string            $buyer_country ISO alpha-2 country code.
				 * @param WC_Abstract_Order $order         Order or refund.
				 */
				$vies_valid = apply_filters( 'certibill_validate_vat_number', null, $buyer_vat, $buyer_country, $order );
				if ( false === $vies_valid ) {
					$add_error( 'BUY-VAT-VIES', 'buyer_vat_number', __( 'Buyer EU VAT number was rejected by live VAT validation.', 'certibill-for-factur-x-and-woocommerce' ) );
				}
			}
		}

		// =====================================================================
		// 3. DOCUMENT & FINANCIAL COHERENCE (EN 16931 BR-16 / BR-CO-10..15)
		// =====================================================================
		$currency = strtoupper( (string) $order->get_currency() );
		if ( ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$add_error( 'BR-05', 'currency', __( 'Order currency must be a valid 3-letter ISO 4217 code.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		if ( $is_refund && $parent_order instanceof WC_Order ) {
			if ( '' === $this->order_meta->get_document_number( $parent_order ) ) {
				$add_warning( 'BR-CREDIT-REF', 'parent_invoice', __( 'Parent order does not yet have a Factur-X invoice number (BT-25).', 'certibill-for-factur-x-and-woocommerce' ) );
			}
		}

		$data = $this->plugin->xml_builder()->extract_invoice_data( $order );

		if ( empty( $data['lines'] ) ) {
			$add_error( 'BR-16', 'lines', __( 'Invoice must contain at least one line item (EN 16931 BR-16).', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		foreach ( $data['lines'] as $index => $line ) {
			if ( (float) $line['unit_net_price'] < 0.0 ) {
				$add_error(
					'BR-27',
					'line_' . ( $index + 1 ),
					sprintf(
						/* translators: %d: 1-based line item index. */
						__( 'Line item #%d has a negative net unit price (forbidden by EN 16931 BR-27).', 'certibill-for-factur-x-and-woocommerce' ),
						$index + 1
					)
				);
			}
		}

		$totals          = $data['totals'];
		$line_sum        = (float) $totals['line_total_amount'];
		$charge_sum      = (float) $totals['charge_total_amount'];
		$allowance_sum   = (float) $totals['allowance_total_amount'];
		$tax_basis_total = (float) $totals['tax_basis_total_amount'];
		$tax_total       = (float) $totals['tax_total_amount'];
		$rounding_amount = (float) $totals['rounding_amount'];
		$grand_total     = (float) $totals['grand_total_amount'];
		$wc_total        = round( abs( (float) $order->get_total() ), 2 );

		// BR-CO-13: TaxBasisTotalAmount = LineTotalAmount - AllowanceTotalAmount + ChargeTotalAmount.
		$expected_basis = round( $line_sum - $allowance_sum + $charge_sum, 2 );
		if ( abs( $expected_basis - $tax_basis_total ) > 0.02 ) {
			$add_error( 'BR-CO-13', 'totals', __( 'Sum of line net amounts does not match the invoice HT (tax basis) total.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		// BR-CO-15: GrandTotalAmount = TaxBasisTotalAmount + TaxTotalAmount + RoundingAmount.
		$expected_grand = round( $tax_basis_total + $tax_total + $rounding_amount, 2 );
		if ( abs( $expected_grand - $grand_total ) > 0.02 ) {
			$add_error( 'BR-CO-15', 'totals', __( 'HT + VAT does not match the invoice TTC grand total.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		// WooCommerce order grand total parity check.
		if ( abs( $grand_total - $wc_total ) > 0.02 ) {
			$add_error(
				'WC-TOTAL-MISMATCH',
				'totals',
				sprintf(
					/* translators: 1: Factur-X calculated total, 2: WooCommerce order total, 3: currency code. */
					__( 'Calculated Factur-X TTC total (%1$s %3$s) differs from WooCommerce order total (%2$s %3$s).', 'certibill-for-factur-x-and-woocommerce' ),
					number_format( $grand_total, 2, '.', '' ),
					number_format( $wc_total, 2, '.', '' ),
					$currency
				)
			);
		}

		if ( $wc_total <= 0.0 ) {
			$add_warning( 'DOC-ZERO-TOTAL', 'totals', __( 'Order total is 0.00. Verify whether a commercial invoice is required.', 'certibill-for-factur-x-and-woocommerce' ) );
		}

		// Intra-EU B2B zero-VAT check (Category K requires both Seller and Buyer VAT IDs).
		foreach ( $data['tax_breakdown'] as $tax_row ) {
			if ( 'K' === $tax_row['category_code'] && '' === $buyer_vat ) {
				$add_error( 'BR-IC-02', 'buyer_vat_number', __( 'Buyer EU VAT number is mandatory for intra-community VAT-exempt supplies (category K).', 'certibill-for-factur-x-and-woocommerce' ) );
			}
		}

		$status = OrderMeta::STATUS_COMPLIANT;
		if ( ! empty( $errors ) ) {
			$status = OrderMeta::STATUS_ERROR;
		} elseif ( ! empty( $warnings ) ) {
			$status = OrderMeta::STATUS_WARNING;
		}

		$result = array(
			'status'     => $status,
			'is_valid'   => empty( $errors ),
			'errors'     => $errors,
			'warnings'   => $warnings,
			'checked_at' => gmdate( 'c' ),
		);

		/**
		 * Filter the compliance validation result before it is returned or stored.
		 *
		 * @param array             $result Compliance validation result.
		 * @param WC_Abstract_Order $order  Order or refund.
		 */
		return (array) apply_filters( 'certibill_compliance_validation_result', $result, $order );
	}

	/**
	 * Performs standard Luhn checksum verification on a numeric string.
	 *
	 * @param string $digits Pure digit string.
	 * @return bool
	 */
	public static function is_valid_luhn( string $digits ): bool {
		if ( '' === $digits || ! ctype_digit( $digits ) ) {
			return false;
		}

		$sum    = 0;
		$length = strlen( $digits );
		$parity = $length % 2;

		for ( $i = 0; $i < $length; $i++ ) {
			$digit = (int) $digits[ $i ];
			if ( ( $i % 2 ) === $parity ) {
				$digit *= 2;
				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}
			$sum += $digit;
		}

		return ( 0 === ( $sum % 10 ) );
	}

	/**
	 * Validates a French 9-digit SIREN number using the Luhn algorithm.
	 *
	 * @param string $siren Raw or cleaned SIREN.
	 * @return bool
	 */
	public static function is_valid_siren( string $siren ): bool {
		$digits = preg_replace( '/\D+/', '', $siren ) ?? '';
		if ( 9 !== strlen( $digits ) || '000000000' === $digits ) {
			return false;
		}
		return self::is_valid_luhn( $digits );
	}

	/**
	 * Validates a French 14-digit SIRET number (including the official INSEE La Poste rule).
	 *
	 * @param string $siret Raw or cleaned SIRET.
	 * @return bool
	 */
	public static function is_valid_siret( string $siret ): bool {
		$digits = preg_replace( '/\D+/', '', $siret ) ?? '';
		if ( 14 !== strlen( $digits ) ) {
			return false;
		}

		$siren = substr( $digits, 0, 9 );
		if ( ! self::is_valid_siren( $siren ) ) {
			return false;
		}

		// Official INSEE rule for La Poste (SIREN 356000000): valid if standard Luhn passes OR digit sum is divisible by 5.
		if ( '356000000' === $siren ) {
			if ( self::is_valid_luhn( $digits ) ) {
				return true;
			}
			$digit_sum = array_sum( array_map( 'intval', str_split( $digits ) ) );
			return ( 0 === ( $digit_sum % 5 ) );
		}

		return self::is_valid_luhn( $digits );
	}

	/**
	 * Computes the French EU VAT number from a valid 9-digit SIREN.
	 *
	 * Formula: FR + two-digit key `(12 + 3 * (SIREN % 97)) % 97` + SIREN.
	 *
	 * @param string $siren 9-digit SIREN.
	 * @return string Computed VAT number or empty string if invalid.
	 */
	public static function compute_french_vat( string $siren ): string {
		$digits = preg_replace( '/\D+/', '', $siren ) ?? '';
		if ( ! self::is_valid_siren( $digits ) ) {
			return '';
		}

		$key = ( 12 + 3 * ( (int) $digits % 97 ) ) % 97;
		return sprintf( 'FR%02d%s', $key, $digits );
	}

	/**
	 * Validates European Union VAT number syntax against country-specific regexes.
	 *
	 * @param string $vat_number Raw VAT number.
	 * @return bool
	 */
	public static function is_valid_eu_vat_format( string $vat_number ): bool {
		$vat = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $vat_number ) ?? '' );
		if ( strlen( $vat ) < 4 ) {
			return false;
		}

		$patterns = array(
			'AT' => '/^ATU[0-9]{8}$/',
			'BE' => '/^BE[01][0-9]{9}$/',
			'BG' => '/^BG[0-9]{9,10}$/',
			'CY' => '/^CY[0-9]{8}[A-Z]$/',
			'CZ' => '/^CZ[0-9]{8,10}$/',
			'DE' => '/^DE[0-9]{9}$/',
			'DK' => '/^DK[0-9]{8}$/',
			'EE' => '/^EE[0-9]{9}$/',
			'EL' => '/^EL[0-9]{9}$/',
			'ES' => '/^ES[A-Z0-9][0-9]{7}[A-Z0-9]$/',
			'FI' => '/^FI[0-9]{8}$/',
			'FR' => '/^FR[A-HJ-NP-Z0-9]{2}[0-9]{9}$/',
			'GB' => '/^GB([0-9]{9}|[0-9]{12}|GD[0-9]{3}|HA[0-9]{3})$/',
			'HR' => '/^HR[0-9]{11}$/',
			'HU' => '/^HU[0-9]{8}$/',
			'IE' => '/^IE([0-9]{7}[A-Z]{1,2}|[0-9][A-Z+*][0-9]{5}[A-Z])$/',
			'IT' => '/^IT[0-9]{11}$/',
			'LT' => '/^LT([0-9]{9}|[0-9]{12})$/',
			'LU' => '/^LU[0-9]{8}$/',
			'LV' => '/^LV[0-9]{11}$/',
			'MT' => '/^MT[0-9]{8}$/',
			'NL' => '/^NL[0-9]{9}B[0-9]{2}$/',
			'PL' => '/^PL[0-9]{10}$/',
			'PT' => '/^PT[0-9]{9}$/',
			'RO' => '/^RO[0-9]{2,10}$/',
			'SE' => '/^SE[0-9]{12}$/',
			'SI' => '/^SI[0-9]{8}$/',
			'SK' => '/^SK[0-9]{10}$/',
			'XI' => '/^XI([0-9]{9}|[0-9]{12}|GD[0-9]{3}|HA[0-9]{3})$/',
		);

		$prefix = substr( $vat, 0, 2 );
		if ( isset( $patterns[ $prefix ] ) ) {
			return 1 === preg_match( $patterns[ $prefix ], $vat );
		}

		// Non-EU fallback (e.g. CH, NO, MC): 2-letter country prefix + 5 to 15 alphanumeric chars containing at least 4 digits.
		return 1 === preg_match( '/^[A-Z]{2}(?=(?:.*\d){4,})[A-Z0-9]{5,15}$/', $vat );
	}

	/**
	 * Validates an ISO 3166-1 alpha-2 country code.
	 *
	 * @param string $code 2-letter country code.
	 * @return bool
	 */
	public static function is_valid_iso_country( string $code ): bool {
		return 1 === preg_match( '/^[A-Z]{2}$/', strtoupper( trim( $code ) ) );
	}

	/**
	 * Checks whether a country code belongs to the European Union.
	 *
	 * @param string $country_code ISO 3166-1 alpha-2 code.
	 * @return bool
	 */
	public static function is_eu_country( string $country_code ): bool {
		return in_array( strtoupper( trim( $country_code ) ), self::EU_COUNTRIES, true );
	}
}
