<?php
/**
 * Opt-In AJAX Company Lookup Endpoint via French Official Public API
 * (recherche-entreprises.api.gouv.fr).
 *
 * Disabled by default; only executes when explicitly opted in by the store
 * administrator under WooCommerce -> CertiBill -> Checkout B2B.
 *
 * Auto-completes company legal name, street address, postcode, city, and
 * derived French EU VAT number from a validated 9-digit SIREN or 14-digit SIRET.
 *
 * @package CertiBill
 */

namespace CertiBill\Checkout;

use CertiBill\Core\Plugin;
use CertiBill\Generator\ComplianceValidator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles opt-in checkout AJAX lookups against recherche-entreprises.api.gouv.fr.
 */
final class CompanyLookupAjax {

	/**
	 * AJAX action & nonce name.
	 */
	public const AJAX_ACTION  = 'certibill_lookup_company';
	public const NONCE_ACTION = 'certibill_company_lookup';

	/**
	 * Official free French public API endpoint (DINUM / INSEE).
	 */
	public const API_ENDPOINT = 'https://recherche-entreprises.api.gouv.fr/search';

	/**
	 * Plugin orchestrator.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin orchestrator.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Registers authenticated and guest checkout AJAX endpoints.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_lookup' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'handle_lookup' ) );
	}

	/**
	 * Processes an AJAX SIREN/SIRET lookup request (only if admin opted in).
	 */
	public function handle_lookup(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( 'yes' !== (string) $this->plugin->get_setting( 'b2b_siren_autocomplete', 'no' ) ) {
			wp_send_json_error( array( 'message' => __( 'Company auto-completion is disabled.', 'certibill-for-factur-x-and-woocommerce' ) ), 403 );
		}

		if ( $this->is_rate_limited() ) {
			wp_send_json_error( array( 'message' => __( 'Too many lookup requests. Please wait a moment and try again.', 'certibill-for-factur-x-and-woocommerce' ) ), 429 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified via check_ajax_referer() above.
		$raw    = isset( $_POST['identifier'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['identifier'] ) ) : '';
		$digits = preg_replace( '/\D+/', '', $raw ) ?? '';

		$is_valid_siren = ( 9 === strlen( $digits ) && ComplianceValidator::is_valid_siren( $digits ) );
		$is_valid_siret = ( 14 === strlen( $digits ) && ComplianceValidator::is_valid_siret( $digits ) );

		if ( ! $is_valid_siren && ! $is_valid_siret ) {
			wp_send_json_error(
				array(
					'code'    => 'invalid_identifier',
					'message' => __( 'Please enter a valid 9-digit SIREN or 14-digit SIRET.', 'certibill-for-factur-x-and-woocommerce' ),
				),
				400
			);
		}

		$cache_key = 'certibill_comp_' . md5( $digits );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			wp_send_json_success( $cached );
		}

		$result = $this->fetch_from_api( $digits );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				404 === (int) ( $result->get_error_data()['status'] ?? 0 ) ? 404 : 502
			);
		}

		set_transient( $cache_key, $result, DAY_IN_SECONDS );
		wp_send_json_success( $result );
	}

	/**
	 * Queries the French public API and normalizes the company payload.
	 *
	 * @param string $digits Validated 9-digit SIREN or 14-digit SIRET.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fetch_from_api( string $digits ): array|\WP_Error {
		$query_url = add_query_arg(
			array(
				'q'        => $digits,
				'page'     => 1,
				'per_page' => 1,
			),
			self::API_ENDPOINT
		);

		/**
		 * Filter the company lookup API URL.
		 *
		 * @param string $query_url Full API request URL.
		 * @param string $digits    Validated SIREN or SIRET.
		 */
		$query_url = (string) apply_filters( 'certibill_company_lookup_api_url', $query_url, $digits );

		$response = wp_safe_remote_get(
			$query_url,
			array(
				'timeout' => 8,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'CertiBill/' . ( defined( 'CERTIBILL_VERSION' ) ? CERTIBILL_VERSION : '1.0.0' ) . ' (WordPress WooCommerce)',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'api_unreachable',
				__( 'Unable to reach the French company registry API.', 'certibill-for-factur-x-and-woocommerce' ),
				array( 'status' => 502 )
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body        = (string) wp_remote_retrieve_body( $response );

		if ( 200 !== $status_code || '' === $body ) {
			return new \WP_Error(
				'api_error',
				__( 'The French company registry returned an unexpected error.', 'certibill-for-factur-x-and-woocommerce' ),
				array( 'status' => 502 )
			);
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) || empty( $decoded['results'][0] ) || ! is_array( $decoded['results'][0] ) ) {
			return new \WP_Error(
				'not_found',
				__( 'No company matched this SIREN/SIRET in the INSEE registry.', 'certibill-for-factur-x-and-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		$entry = $decoded['results'][0];
		$siren = preg_replace( '/\D+/', '', (string) ( $entry['siren'] ?? substr( $digits, 0, 9 ) ) ) ?? '';

		// Ensure the returned company actually matches the queried SIREN.
		if ( substr( $digits, 0, 9 ) !== $siren ) {
			return new \WP_Error(
				'not_found',
				__( 'No exact match found for this SIREN/SIRET.', 'certibill-for-factur-x-and-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		// Pick the exact matching establishment when a 14-digit SIRET was supplied, otherwise the head office (siege).
		$establishment = is_array( $entry['siege'] ?? null ) ? $entry['siege'] : array();
		if ( 14 === strlen( $digits ) && ! empty( $entry['matching_etablissements'] ) && is_array( $entry['matching_etablissements'] ) ) {
			foreach ( $entry['matching_etablissements'] as $etab ) {
				if ( is_array( $etab ) && (string) ( $etab['siret'] ?? '' ) === $digits ) {
					$establishment = $etab;
					break;
				}
			}
		}

		$company_name = trim( (string) ( $entry['nom_raison_sociale'] ?? '' ) );
		if ( '' === $company_name ) {
			$company_name = trim( (string) ( $entry['nom_complet'] ?? '' ) );
		}

		$siret    = preg_replace( '/\D+/', '', (string) ( $establishment['siret'] ?? ( 14 === strlen( $digits ) ? $digits : '' ) ) ) ?? '';
		$postcode = trim( (string) ( $establishment['code_postal'] ?? '' ) );
		$city     = trim( (string) ( $establishment['libelle_commune'] ?? '' ) );

		// Build clean street line 1 without duplicating postcode & city.
		$street_parts = array_filter(
			array(
				trim( (string) ( $establishment['numero_voie'] ?? '' ) ),
				trim( (string) ( $establishment['indice_repetition'] ?? '' ) ),
				trim( (string) ( $establishment['type_voie'] ?? '' ) ),
				trim( (string) ( $establishment['libelle_voie'] ?? '' ) ),
			)
		);
		$address_1    = trim( implode( ' ', $street_parts ) );
		if ( '' === $address_1 ) {
			$raw_addr = trim( (string) ( $establishment['adresse'] ?? '' ) );
			if ( '' !== $postcode && str_contains( $raw_addr, $postcode ) ) {
				$address_1 = trim( (string) strstr( $raw_addr, $postcode, true ) );
			} else {
				$address_1 = $raw_addr;
			}
		}

		$address_2 = trim( (string) ( $establishment['complement_adresse'] ?? '' ) );
		$status    = strtoupper( trim( (string) ( $establishment['etat_administratif'] ?? $entry['etat_administratif'] ?? 'A' ) ) );

		return array(
			'company_name' => sanitize_text_field( $company_name ),
			'siren'        => $siren,
			'siret'        => $siret,
			'address_1'    => sanitize_text_field( $address_1 ),
			'address_2'    => sanitize_text_field( $address_2 ),
			'postcode'     => sanitize_text_field( $postcode ),
			'city'         => sanitize_text_field( $city ),
			'country'      => 'FR',
			'vat_number'   => ComplianceValidator::compute_french_vat( $siren ),
			'is_active'    => ( 'A' === $status ),
			'status_code'  => $status,
		);
	}

	/**
	 * Lightweight per-IP rate limiting (max 30 requests per 60 seconds).
	 *
	 * @return bool True if client exceeded rate limit.
	 */
	private function is_rate_limited(): bool {
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key  = 'certibill_rl_' . md5( $ip );
		$hits = (int) get_transient( $key );

		if ( $hits >= 30 ) {
			return true;
		}

		set_transient( $key, $hits + 1, MINUTE_IN_SECONDS );
		return false;
	}
}
