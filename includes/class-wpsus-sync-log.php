<?php
/**
 * Sync log storage, signed log entries and log viewer data access.
 *
 * Every log entry has a source (Google Sheets, Email/SMTP, Forms, Plugin, AI,
 * Security, WordPress, Test) and a SHA-256 keyed signature (HMAC) so changes
 * to log rows can be detected. The secret key stays in the database and is
 * never printed in the admin screens.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Sync_Log {

	const DB_VERSION = '1.2.1';
	const KEY_OPTION = 'wpsus_log_key';
	const MAX_ROWS   = 2000;

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'wpsus_logs';
	}

	/**
	 * Source slug => label list.
	 *
	 * @return array<string,string>
	 */
	public static function get_source_labels() {
		return array(
			'sheets'    => __( 'Google Sheets', 'wp-sheets-universal-sync' ),
			'forms'     => __( 'Forms', 'wp-sheets-universal-sync' ),
			'smtp'      => __( 'Email / SMTP', 'wp-sheets-universal-sync' ),
			'plugin'    => __( 'Plugin', 'wp-sheets-universal-sync' ),
			'ai'        => __( 'AI', 'wp-sheets-universal-sync' ),
			'google'    => __( 'Google OAuth', 'wp-sheets-universal-sync' ),
			'security'  => __( 'Security', 'wp-sheets-universal-sync' ),
			'wordpress' => __( 'WordPress', 'wp-sheets-universal-sync' ),
			'test'      => __( 'Test', 'wp-sheets-universal-sync' ),
		);
	}

	/**
	 * Label for one source slug.
	 *
	 * @param string $source Source slug.
	 * @return string
	 */
	public static function source_label( $source ) {
		$labels = self::get_source_labels();
		return isset( $labels[ $source ] ) ? $labels[ $source ] : $labels['plugin'];
	}

	/**
	 * Create or update the log table. Runs on activation and upgrade.
	 *
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(20) NOT NULL DEFAULT 'sheets',
			form_provider varchar(50) NOT NULL DEFAULT '',
			form_id varchar(100) NOT NULL DEFAULT '',
			form_title varchar(255) NOT NULL DEFAULT '',
			spreadsheet_id varchar(255) NOT NULL DEFAULT '',
			sheet_name varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'failed',
			message text NOT NULL,
			queue_id bigint(20) unsigned NOT NULL DEFAULT 0,
			hash varchar(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY source (source),
			KEY queue_id (queue_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( 'wpsus_db_version', self::DB_VERSION, false );
	}

	/**
	 * Upgrade the log table once when the plugin version changes.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'wpsus_db_version' ) === self::DB_VERSION ) {
			return;
		}

		self::ensure_key();
		self::create_table();

		global $wpdb;
		$table = self::table_name();

		// Rows written before 1.1.0 have no source. Old test rows come from the test button.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table migration.
		$wpdb->query( "UPDATE {$table} SET source = 'test' WHERE form_provider = 'test' AND source = 'sheets'" );

		// Re-sign all rows because the signed fields changed in 1.2.1 (queue_id added).
		self::backfill_hashes( true );
	}

	/**
	 * Make sure the signing key exists. Never prints or returns it to screens.
	 *
	 * @return void
	 */
	public static function ensure_key() {
		if ( self::get_defined_key() ) {
			return;
		}
		$key = get_option( self::KEY_OPTION );
		if ( is_string( $key ) && strlen( $key ) >= 32 ) {
			return;
		}

		try {
			$key = bin2hex( random_bytes( 32 ) );
		} catch ( Throwable $e ) {
			$key = wp_generate_password( 64, true, true );
		}
		update_option( self::KEY_OPTION, $key, false );
	}

	/**
	 * Optional signing key from wp-config.php. Keeps the key out of the database.
	 * Add: define( 'WPSUS_LOG_KEY', 'a long random string of 32 or more characters' );
	 *
	 * @return string
	 */
	private static function get_defined_key() {
		if ( defined( 'WPSUS_LOG_KEY' ) && is_string( WPSUS_LOG_KEY ) && strlen( WPSUS_LOG_KEY ) >= 32 ) {
			return WPSUS_LOG_KEY;
		}
		return '';
	}

	/**
	 * Sign old rows that have no signature yet.
	 *
	 * @param bool $force Re-sign all rows, not only rows without a hash.
	 * @return void
	 */
	private static function backfill_hashes( $force = false ) {
		global $wpdb;

		$table = self::table_name();
		$where = $force ? '1=1' : "hash = ''";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table migration.
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE {$where} ORDER BY id ASC", ARRAY_A );
		if ( empty( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			$hash = self::sign_row( $row );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table migration.
			$wpdb->update( $table, array( 'hash' => $hash ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
		}
	}

	/**
	 * Build the signed payload for one row.
	 *
	 * @param array $row  Row values (id, created_at, source, ..., message).
	 * @return string
	 */
	private static function sign_row( array $row ) {
		self::ensure_key();
		$key = self::get_defined_key();
		if ( '' === $key ) {
			$key = (string) get_option( self::KEY_OPTION );
		}

		$parts = array(
			(string) ( isset( $row['id'] ) ? $row['id'] : '' ),
			(string) ( isset( $row['created_at'] ) ? $row['created_at'] : '' ),
			(string) ( isset( $row['source'] ) ? $row['source'] : '' ),
			(string) ( isset( $row['form_provider'] ) ? $row['form_provider'] : '' ),
			(string) ( isset( $row['form_id'] ) ? $row['form_id'] : '' ),
			(string) ( isset( $row['form_title'] ) ? $row['form_title'] : '' ),
			(string) ( isset( $row['spreadsheet_id'] ) ? $row['spreadsheet_id'] : '' ),
			(string) ( isset( $row['sheet_name'] ) ? $row['sheet_name'] : '' ),
			(string) ( isset( $row['status'] ) ? $row['status'] : '' ),
			(string) ( isset( $row['message'] ) ? $row['message'] : '' ),
			(string) ( isset( $row['queue_id'] ) ? $row['queue_id'] : '' ),
		);

		return hash_hmac( 'sha256', implode( "\x1f", $parts ), $key );
	}

	/**
	 * Insert a log row. Never throws.
	 *
	 * @param array $entry Log fields.
	 * @return void
	 */
	public static function add( $entry ) {
		global $wpdb;

		try {
			$data = wp_parse_args(
				$entry,
				array(
					'source'         => 'sheets',
					'form_provider'  => '',
					'form_id'        => '',
					'form_title'     => '',
					'spreadsheet_id' => '',
					'sheet_name'     => '',
					'status'         => 'failed',
					'message'        => '',
					'queue_id'       => 0,
				)
			);

			$source  = sanitize_key( (string) $data['source'] );
			$labels  = self::get_source_labels();
			$source  = isset( $labels[ $source ] ) ? $source : 'plugin';
			$created = current_time( 'mysql', true );

			$row = array(
				'source'         => $source,
				'form_provider'  => substr( sanitize_key( (string) $data['form_provider'] ), 0, 50 ),
				'form_id'        => substr( sanitize_text_field( (string) $data['form_id'] ), 0, 100 ),
				'form_title'     => substr( sanitize_text_field( (string) $data['form_title'] ), 0, 255 ),
				'spreadsheet_id' => substr( sanitize_text_field( (string) $data['spreadsheet_id'] ), 0, 255 ),
				'sheet_name'     => substr( sanitize_text_field( (string) $data['sheet_name'] ), 0, 255 ),
				'status'         => ( 'success' === $data['status'] ) ? 'success' : 'failed',
				'message'        => substr( sanitize_textarea_field( (string) $data['message'] ), 0, 2000 ),
				'queue_id'       => absint( $data['queue_id'] ),
				'created_at'     => $created,
			);

			// Keep repeated security events from flooding the log. Same event at most once per minute.
			if ( 'security' === $source ) {
				$throttle_key = 'wpsus_log_t_' . md5( $row['form_provider'] . '|' . $row['form_title'] . '|' . $row['message'] );
				if ( false !== get_transient( $throttle_key ) ) {
					return;
				}
				set_transient( $throttle_key, 1, 60 );
			}

			$insert = array_merge( $row, array( 'hash' => '' ) );

			$ok = $wpdb->insert(
				self::table_name(),
				$insert,
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);

			if ( $ok && $wpdb->insert_id ) {
				$row['id'] = (int) $wpdb->insert_id;
				$hash      = self::sign_row( $row );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
				$wpdb->update(
					self::table_name(),
					array( 'hash' => $hash ),
					array( 'id' => $row['id'] ),
					array( '%s' ),
					array( '%d' )
				);

				if ( 0 === wp_rand( 0, 49 ) ) {
					self::prune();
				}
			}
		} catch ( Throwable $e ) {
			// Logging must never break form submission.
			unset( $e );
		}
	}

	/**
	 * Keep the table small: remove rows older than the newest MAX_ROWS rows.
	 *
	 * @return void
	 */
	private static function prune() {
		global $wpdb;

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table cleanup.
		$max_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		$cutoff = $max_id - self::MAX_ROWS;

		if ( $cutoff > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table cleanup.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $cutoff ) );
		}
	}

	/**
	 * Verify the keyed signature of every stored log row.
	 *
	 * @param int $limit Maximum rows to check.
	 * @return array{total:int,valid:int,invalid:int,invalid_ids:int[]}
	 */
	public static function verify_logs( $limit = 5000 ) {
		global $wpdb;

		$table = self::table_name();
		$limit = max( 1, min( 20000, absint( $limit ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table read with integer limit.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );

		$result = array(
			'total'       => 0,
			'valid'       => 0,
			'invalid'     => 0,
			'invalid_ids' => array(),
		);

		foreach ( $rows as $row ) {
			$result['total']++;
			$hash = isset( $row['hash'] ) ? (string) $row['hash'] : '';
			$calc = self::sign_row( $row );

			if ( '' !== $hash && hash_equals( $calc, $hash ) ) {
				$result['valid']++;
			} else {
				$result['invalid']++;
				if ( count( $result['invalid_ids'] ) < 50 ) {
					$result['invalid_ids'][] = (int) $row['id'];
				}
			}
		}

		return $result;
	}

	/**
	 * Build the WHERE clause and values for log list queries.
	 *
	 * @param string $source Optional source filter.
	 * @param string $status Optional status filter: success or failed.
	 * @param string $search Optional search text.
	 * @return array{0:string,1:array}
	 */
	private static function filter_where( $source = '', $status = '', $search = '' ) {
		global $wpdb;

		$labels = self::get_source_labels();
		$where  = array();
		$values = array();

		if ( '' !== $source && isset( $labels[ $source ] ) ) {
			$where[]  = 'source = %s';
			$values[] = $source;
		}

		if ( in_array( $status, array( 'success', 'failed' ), true ) ) {
			$where[]  = 'status = %s';
			$values[] = $status;
		}

		$search = trim( (string) $search );
		if ( function_exists( 'mb_substr' ) ) {
			$search = mb_substr( $search, 0, 100 );
		} else {
			$search = substr( $search, 0, 100 );
		}
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$or   = array();
			foreach ( array( 'form_title', 'form_id', 'form_provider', 'sheet_name', 'spreadsheet_id', 'message' ) as $column ) {
				$or[]     = "{$column} LIKE %s";
				$values[] = $like;
			}
			$where[] = '(' . implode( ' OR ', $or ) . ')';
		}

		return array( $where ? ' WHERE ' . implode( ' AND ', $where ) : '', $values );
	}

	/**
	 * Fetch latest log rows.
	 *
	 * @param int    $limit  Maximum rows.
	 * @param string $source Optional source filter.
	 * @param string $status Optional status filter: success or failed.
	 * @param string $search Optional search text.
	 * @param int    $offset Optional row offset.
	 * @return array
	 */
	public static function get_logs( $limit = 200, $source = '', $status = '', $search = '', $offset = 0 ) {
		global $wpdb;

		$limit  = max( 1, min( 1000, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		$table  = self::table_name();

		list( $where, $values ) = self::filter_where( $source, $status, $search );

		$values[] = $limit;
		$values[] = $offset;
		$sql      = "SELECT * FROM {$table}{$where} ORDER BY id DESC LIMIT %d OFFSET %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- custom table, values are prepared.
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
	}

	/**
	 * Count log rows that match the filters.
	 *
	 * @param string $source Optional source filter.
	 * @param string $status Optional status filter: success or failed.
	 * @param string $search Optional search text.
	 * @return int
	 */
	public static function count_logs( $source = '', $status = '', $search = '' ) {
		global $wpdb;

		$table = self::table_name();
		list( $where, $values ) = self::filter_where( $source, $status, $search );

		$sql = "SELECT COUNT(*) FROM {$table}{$where}";
		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- custom table, values are prepared.
			$sql = $wpdb->prepare( $sql, $values );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- custom table count.
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Count log rows per source.
	 *
	 * @return array<string,int>
	 */
	public static function count_by_source() {
		global $wpdb;

		$table  = self::table_name();
		$labels = self::get_source_labels();
		$out    = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table aggregate.
		$rows = (array) $wpdb->get_results( "SELECT source, COUNT(*) AS total FROM {$table} GROUP BY source", ARRAY_A );

		foreach ( $labels as $slug => $label ) {
			$out[ $slug ] = 0;
		}
		foreach ( $rows as $row ) {
			if ( isset( $row['source'] ) && isset( $out[ $row['source'] ] ) ) {
				$out[ $row['source'] ] = (int) $row['total'];
			}
		}

		return $out;
	}

	/**
	 * Total success and failed counts for the summary page.
	 *
	 * @return array{success:int,failed:int,total:int}
	 */
	public static function get_summary_counts() {
		global $wpdb;

		$table = self::table_name();
		$out   = array(
			'success' => 0,
			'failed'  => 0,
			'total'   => 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table aggregate.
		$rows = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A );

		foreach ( $rows as $row ) {
			$status = isset( $row['status'] ) ? (string) $row['status'] : '';
			$count  = isset( $row['total'] ) ? (int) $row['total'] : 0;
			if ( isset( $out[ $status ] ) ) {
				$out[ $status ] = $count;
			}
			$out['total'] += $count;
		}

		return $out;
	}

	/**
	 * Remove all log rows.
	 *
	 * @return void
	 */
	public static function clear_logs() {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table cleanup.
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}
}
