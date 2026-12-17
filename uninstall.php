<?php
/**
 * Uninstall cleanup for WP Sheets Universal Sync.
 *
 * Runs only when the plugin is deleted from the Plugins screen. It removes
 * options, transients and the log table. On multisite, it cleans every site.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'wpsus_uninstall_site' ) ) {
	/**
	 * Remove plugin data for the current site.
	 *
	 * @return void
	 */
	function wpsus_uninstall_site() {
		global $wpdb;

		// Options.
		delete_option( 'wpsus_settings' );
		delete_option( 'wpsus_rules' );
		delete_option( 'wpsus_ai' );
		delete_option( 'wpsus_wizard' );
		delete_option( 'wpsus_db_version' );
		delete_option( 'wpsus_log_key' );
		delete_option( 'wpsus_oauth' );

		// Cached Google access tokens (key uses an md5 hash, so delete by prefix pattern).
		$wpsus_options_table = $wpdb->options;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall cleanup.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpsus_options_table} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_wpsus_sa_token_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpsus_sa_token_' ) . '%',
				$wpdb->esc_like( '_transient_wpsus_oauth_state_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpsus_oauth_state_' ) . '%',
				$wpdb->esc_like( '_transient_wpsus_oauth_notice_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpsus_oauth_notice_' ) . '%'
			)
		);

		// Log table.
		$wpsus_log_table = $wpdb->prefix . 'wpsus_logs';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall table removal.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpsus_log_table}" );
	}
}

if ( is_multisite() ) {
	$wpsus_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	if ( is_array( $wpsus_site_ids ) ) {
		foreach ( $wpsus_site_ids as $wpsus_site_id ) {
			switch_to_blog( (int) $wpsus_site_id );
			wpsus_uninstall_site();
			restore_current_blog();
		}
	}
} else {
	wpsus_uninstall_site();
}
