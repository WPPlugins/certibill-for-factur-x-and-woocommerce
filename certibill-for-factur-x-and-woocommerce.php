<?php
/**
 * Plugin Name:          CertiBill – E-Invoicing for Factur-X and WooCommerce
 * Description:          French & European 2026/2027 e-invoicing compliance for WooCommerce: Factur-X hybrid invoices (PDF/A-3 + CII XML EN 16931), credit notes, compliance validator, B2B checkout with opt-in SIREN/SIRET lookup, HMAC-signed webhooks (n8n, Make, Zapier, ERP) and B2C CSV/XML e-reporting export.
 * Version:              1.0.0
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               DeepFix
 * Author URI:           https://deepfix.fr/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          certibill-for-factur-x-and-woocommerce
 * WC requires at least: 8.9
 * WC tested up to:      10.3
 *
 * @package CertiBill
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CERTIBILL_VERSION', '1.0.0' );
define( 'CERTIBILL_PLUGIN_FILE', __FILE__ );
define( 'CERTIBILL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CERTIBILL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CERTIBILL_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'CERTIBILL_MIN_PHP', '8.1' );
define( 'CERTIBILL_MIN_WC', '8.9' );

$certibill_autoloader = CERTIBILL_PLUGIN_DIR . 'vendor/autoload.php';

if ( version_compare( PHP_VERSION, CERTIBILL_MIN_PHP, '<' ) || ! is_readable( $certibill_autoloader ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			if ( version_compare( PHP_VERSION, CERTIBILL_MIN_PHP, '<' ) ) {
				$message = sprintf(
					/* translators: 1: minimum PHP version, 2: current PHP version. */
					__( 'CertiBill requires PHP %1$s or higher. Your server is currently running PHP %2$s.', 'certibill-for-factur-x-and-woocommerce' ),
					CERTIBILL_MIN_PHP,
					PHP_VERSION
				);
			} else {
				$message = __( 'CertiBill is missing its Composer dependencies. Please run "composer install --no-dev" in the plugin directory or install the official release ZIP.', 'certibill-for-factur-x-and-woocommerce' );
			}

			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
		}
	);
	return;
}

require_once $certibill_autoloader;

/*
 * Declare official compatibility with WooCommerce High-Performance Order Storage (HPOS)
 * and WooCommerce Cart & Checkout Blocks.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_activation_hook( __FILE__, array( \CertiBill\Core\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \CertiBill\Core\Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\CertiBill\Core\Plugin::instance()->boot();
	},
	20
);

/**
 * Global accessor for the CertiBill orchestrator.
 *
 * Allows developers and custom integrations to interact with plugin services cleanly.
 *
 * @return \CertiBill\Core\Plugin
 */
function certibill_e_invoicing(): \CertiBill\Core\Plugin {
	return \CertiBill\Core\Plugin::instance();
}
