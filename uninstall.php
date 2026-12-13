<?php
/**
 * CertiBill Uninstall Handler.
 *
 * Cleans up plugin options and transients only when the merchant explicitly
 * enabled "Delete plugin options and transients on uninstall" in settings.
 * Stored Factur-X PDF/XML invoices and HPOS order accounting metadata are
 * preserved by default to respect statutory 10-year invoice archiving rules.
 *
 * @package CertiBill
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes CertiBill options and transients for the current site if opted in.
 */
$certibill_cleanup_site = static function (): void {
	$settings = get_option( 'certibill_settings', array() );
	if ( ! is_array( $settings ) || 'yes' !== (string) ( $settings['delete_data_on_uninstall'] ?? 'no' ) ) {
		return;
	}

	delete_option( 'certibill_settings' );
	delete_option( 'certibill_sequence_counters' );

	global $wpdb;
	if ( isset( $wpdb ) ) {
		$like_transient = $wpdb->esc_like( '_transient_certibill_' ) . '%';
		$like_timeout   = $wpdb->esc_like( '_transient_timeout_certibill_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Standard WordPress uninstall cleanup of plugin-prefixed transients.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$like_transient,
				$like_timeout
			)
		);
	}
};

if ( is_multisite() ) {
	$certibill_site_ids = get_sites( array( 'fields' => 'ids' ) );
	foreach ( $certibill_site_ids as $certibill_site_id ) {
		switch_to_blog( (int) $certibill_site_id );
		$certibill_cleanup_site();
		restore_current_blog();
	}
} else {
	$certibill_cleanup_site();
}
