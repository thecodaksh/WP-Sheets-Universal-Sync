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
		delete_option( 'wpsus_queue_db_version' );
		delete_option( 'wpsus_entries_db_version' );

		wp_clear_scheduled_hook( 'wpsus_retry_event' );

		// Cached Google access tokens (key uses an md5 hash, so delete by prefix pattern).
		$wpsus_options_table = $wpdb->options;
		$wpsus_transients    = array( 'wpsus_sa_token_', 'wpsus_oauth_state_', 'wpsus_oauth_notice_', 'wpsus_log_t_', 'wpsus_syslog_t_', 'wpsus_login_fail_t_', 'wpsus_wizard_err_', 'wpsus_headers_', 'wpsus_alert_t_', 'wpsus_resend_msg_' );
		$wpsus_placeholders  = array();
		$wpsus_like_args     = array();
		foreach ( $wpsus_transients as $wpsus_prefix ) {
			$wpsus_placeholders[] = 'option_name LIKE %s';
			$wpsus_like_args[]    = $wpdb->esc_like( '_transient_' . $wpsus_prefix ) . '%';
			$wpsus_placeholders[] = 'option_name LIKE %s';
			$wpsus_like_args[]    = $wpdb->esc_like( '_transient_timeout_' . $wpsus_prefix ) . '%';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- uninstall cleanup; placeholders are built above.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpsus_options_table} WHERE " . implode( ' OR ', $wpsus_placeholders ), $wpsus_like_args ) );

		// Log table.
		$wpsus_log_table = $wpdb->prefix . 'wpsus_logs';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall table removal.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpsus_log_table}" );

		// Retry queue table.
		$wpsus_queue_table = $wpdb->prefix . 'wpsus_queue';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall table removal.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpsus_queue_table}" );

		// Entries table.
		$wpsus_entries_table = $wpdb->prefix . 'wpsus_entries';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall table removal.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpsus_entries_table}" );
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
