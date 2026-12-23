<?php
/**
 * Entries data layer: stores form submissions in WordPress.
 *
 * The sync engine saves each matched submission here before it sends the row.
 * A later Entries page can list, search, and export these rows. Nothing in the
 * Free plugin is locked; this class only stores and reads data.
 *
 * Stored fields are cleaned and capped to keep the table small and safe.
 * Rows are kept on this site only and are removed on uninstall.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Entries {

	const DB_VERSION       = '1.0.0';
	const DB_OPTION        = 'wpsus_entries_db_version';
	const MAX_ROWS         = 5000;
	const MAX_FIELDS       = 200;
	const MAX_FIELD_LENGTH = 5000;
	const MAX_LABEL_LENGTH = 255;
	const MAX_KEY_LENGTH   = 100;

	/**
	 * Status slugs.
	 *
	 * @return string[]
	 */
	public static function statuses() {
		return array( 'pending', 'synced', 'failed' );
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'wpsus_entries';
	}

	/**
	 * Create or update the entries table.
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
			provider varchar(50) NOT NULL DEFAULT '',
			form_id varchar(100) NOT NULL DEFAULT '',
			form_title varchar(255) NOT NULL DEFAULT '',
			entry_id varchar(100) NOT NULL DEFAULT '',
			row_key varchar(120) NOT NULL DEFAULT '',
			page_url varchar(1000) NOT NULL DEFAULT '',
			fields longtext NOT NULL,
			field_labels longtext NOT NULL,
			submitted_at datetime NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			message text NOT NULL,
			rules_total int(11) unsigned NOT NULL DEFAULT 0,
			rules_failed int(11) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY provider_form (provider,form_id),
			KEY row_key (row_key),
			KEY submitted_at (submitted_at),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Create the table once when the entries version changes.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		self::create_table();
	}

	/**
	 * Cut a text value to a maximum length.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 * @return string
	 */
	private static function cut( $text, $max ) {
		$text = (string) $text;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, (int) $max );
		}
		return substr( $text, 0, (int) $max );
	}

	/**
	 * Clean one field map (values or labels) and encode it as JSON.
	 *
	 * @param mixed $values  Field values or labels.
	 * @param int   $max_len Maximum characters for each value.
	 * @param bool  $labels  True for field labels (single line text).
	 * @return string JSON object, or '{}' when empty.
	 */
	private static function encode_map( $values, $max_len, $labels = false ) {
		if ( ! is_array( $values ) ) {
			return '{}';
		}

		$out   = array();
		$count = 0;
		foreach ( $values as $key => $value ) {
			if ( $count >= self::MAX_FIELDS ) {
				break;
			}
			$key = self::cut( trim( sanitize_text_field( (string) $key ) ), self::MAX_KEY_LENGTH );
			if ( '' === $key ) {
				continue;
			}
			if ( is_scalar( $value ) ) {
				$value = (string) $value;
			} else {
				$value = wp_json_encode( $value );
				if ( ! is_string( $value ) ) {
					$value = '';
				}
			}
			$value = $labels ? sanitize_text_field( $value ) : sanitize_textarea_field( $value );
			$out[ $key ] = self::cut( $value, $max_len );
			$count++;
		}

		if ( empty( $out ) ) {
			return '{}';
		}
		$json = wp_json_encode( $out );
		return is_string( $json ) ? $json : '{}';
	}

	/**
	 * Decode one JSON field map.
	 *
	 * @param mixed $json JSON text.
	 * @return array
	 */
	private static function decode_map( $json ) {
		$decoded = json_decode( (string) $json, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Convert a submitted date (ISO or any strtotime value) to a UTC MySQL date.
	 * Falls back to the current UTC time.
	 *
	 * @param string $value Date text.
	 * @return string
	 */
	private static function normalize_datetime( $value ) {
		$value = trim( (string) $value );
		if ( '' !== $value ) {
			$ts = strtotime( $value );
			if ( false !== $ts ) {
				return gmdate( 'Y-m-d H:i:s', $ts );
			}
		}
		return current_time( 'mysql', true );
	}

	/**
	 * Save one submission. Never throws; returns 0 when the row cannot be saved.
	 *
	 * @param array $submission Normalized submission.
	 * @param array $args       Optional: status (pending), message, submitted_at, rules_total, rules_failed.
	 * @return int Entry row ID, or 0 on failure.
	 */
	public static function add( array $submission, array $args = array() ) {
		global $wpdb;

		try {
			$args = wp_parse_args(
				$args,
				array(
					'status'       => 'pending',
					'message'      => '',
					'submitted_at' => '',
					'rules_total'  => 0,
					'rules_failed' => 0,
				)
			);

			$status = sanitize_key( (string) $args['status'] );
			if ( ! in_array( $status, self::statuses(), true ) ) {
				$status = 'pending';
			}

			$fields = isset( $submission['fields'] ) && is_array( $submission['fields'] ) ? $submission['fields'] : array();
			$labels = isset( $submission['field_labels'] ) && is_array( $submission['field_labels'] ) ? $submission['field_labels'] : array();

			$row_key = isset( $submission['row_id'] ) ? (string) $submission['row_id'] : '';
			$row_key = trim( (string) preg_replace( '/[^A-Za-z0-9_.-]/', '', $row_key ) );

			$submitted = '' !== trim( (string) $args['submitted_at'] )
				? (string) $args['submitted_at']
				: ( isset( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : '' );

			$now = current_time( 'mysql', true );

			$row = array(
				'provider'     => self::cut( sanitize_key( isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '' ), 50 ),
				'form_id'      => self::cut( sanitize_text_field( isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '' ), 100 ),
				'form_title'   => self::cut( sanitize_text_field( isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '' ), 255 ),
				'entry_id'     => self::cut( sanitize_text_field( isset( $submission['entry_id'] ) ? (string) $submission['entry_id'] : '' ), 100 ),
				'row_key'      => self::cut( $row_key, 120 ),
				'page_url'     => self::cut( esc_url_raw( isset( $submission['page_url'] ) ? (string) $submission['page_url'] : '' ), 1000 ),
				'fields'       => self::encode_map( $fields, self::MAX_FIELD_LENGTH, false ),
				'field_labels' => self::encode_map( $labels, self::MAX_LABEL_LENGTH, true ),
				'submitted_at' => self::normalize_datetime( $submitted ),
				'status'       => $status,
				'message'      => self::cut( sanitize_textarea_field( (string) $args['message'] ), 2000 ),
				'rules_total'  => absint( $args['rules_total'] ),
				'rules_failed' => absint( $args['rules_failed'] ),
				'created_at'   => $now,
				'updated_at'   => $now,
			);

			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
				self::table_name(),
				$row,
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
			);

			if ( ! $ok || ! $wpdb->insert_id ) {
				return 0;
			}

			if ( 0 === wp_rand( 0, 49 ) ) {
				self::prune();
			}

			return (int) $wpdb->insert_id;
		} catch ( Throwable $e ) {
			// Entries must never break form submission or sync.
			unset( $e );
			return 0;
		}
	}

	/**
	 * Record the result of the first sync try for the matched rules.
	 *
	 * @param int    $id           Entry row ID.
	 * @param int    $rules_total  Number of matched rules.
	 * @param int    $rules_failed Number of rules that failed.
	 * @param string $message      First error message, if any.
	 * @return void
	 */
	public static function record_sync( $id, $rules_total, $rules_failed, $message = '' ) {
		$id = absint( $id );
		if ( ! $id ) {
			return;
		}
		$total  = absint( $rules_total );
		$failed = min( absint( $rules_failed ), $total );

		self::update(
			$id,
			array(
				'status'       => $failed > 0 ? 'failed' : 'synced',
				'message'      => self::cut( sanitize_textarea_field( (string) $message ), 2000 ),
				'rules_total'  => $total,
				'rules_failed' => $failed,
			)
		);
	}

	/**
	 * Mark one failed rule as sent after a retry or Resend succeeds.
	 * The entry becomes synced when no failed rules remain.
	 *
	 * @param int $id Entry row ID.
	 * @return void
	 */
	public static function record_retry_success( $id ) {
		$row = self::get_raw( $id );
		if ( null === $row ) {
			return;
		}
		$failed = max( 0, (int) $row['rules_failed'] - 1 );

		self::update(
			(int) $row['id'],
			array(
				'status'       => $failed > 0 ? 'failed' : 'synced',
				'rules_failed' => $failed,
				'message'      => 0 === $failed ? '' : (string) $row['message'],
			)
		);
	}

	/**
	 * Read one raw row.
	 *
	 * @param int $id Entry row ID.
	 * @return array|null
	 */
	private static function get_raw( $id ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! $id ) {
			return null;
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table read with prepared ID.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Read one entry with decoded fields and labels.
	 *
	 * @param int $id Entry row ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		$row = self::get_raw( $id );
		return null === $row ? null : self::prepare_row( $row );
	}

	/**
	 * Cast numbers and decode JSON for one row.
	 *
	 * @param array $row Raw row.
	 * @return array
	 */
	private static function prepare_row( array $row ) {
		$row['id']           = (int) ( isset( $row['id'] ) ? $row['id'] : 0 );
		$row['rules_total']  = (int) ( isset( $row['rules_total'] ) ? $row['rules_total'] : 0 );
		$row['rules_failed'] = (int) ( isset( $row['rules_failed'] ) ? $row['rules_failed'] : 0 );
		$row['fields']       = self::decode_map( isset( $row['fields'] ) ? $row['fields'] : '' );
		$row['field_labels'] = self::decode_map( isset( $row['field_labels'] ) ? $row['field_labels'] : '' );
		return $row;
	}

	/**
	 * Update one entry row. Never throws.
	 *
	 * @param int   $id   Entry row ID.
	 * @param array $data Column => value.
	 * @return void
	 */
	private static function update( $id, array $data ) {
		global $wpdb;

		$id = absint( $id );
		if ( ! $id ) {
			return;
		}

		try {
			$data['updated_at'] = current_time( 'mysql', true );
			$formats            = array();
			foreach ( $data as $key => $value ) {
				if ( in_array( $key, array( 'rules_total', 'rules_failed' ), true ) ) {
					$data[ $key ] = (int) $value;
					$formats[]    = '%d';
				} else {
					$data[ $key ] = (string) $value;
					$formats[]    = '%s';
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
			$wpdb->update( self::table_name(), $data, array( 'id' => $id ), $formats, array( '%d' ) );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Turn a date filter value into a UTC MySQL date bound.
	 * Accepts Y-m-d or Y-m-d H:i or Y-m-d H:i:s. Anything else is ignored.
	 *
	 * @param string $value       Filter value.
	 * @param bool   $end_of_day  Use 23:59:59 for a plain date.
	 * @return string
	 */
	private static function date_bound( $value, $end_of_day ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$check = DateTime::createFromFormat( 'Y-m-d', $value, new DateTimeZone( 'UTC' ) );
			if ( ! $check || $check->format( 'Y-m-d' ) !== $value ) {
				return '';
			}
			return $value . ( $end_of_day ? ' 23:59:59' : ' 00:00:00' );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $value ) ) {
			if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value ) ) {
				$value .= ':00';
			}
			return $value;
		}
		return '';
	}

	/**
	 * Build the WHERE clause and values for entry list queries.
	 *
	 * @param array $args Filters: provider, form_id, status, search, date_from, date_to.
	 * @return array{0:string,1:array}
	 */
	private static function build_where( array $args ) {
		global $wpdb;

		$where  = array();
		$values = array();

		$provider = isset( $args['provider'] ) ? sanitize_key( (string) $args['provider'] ) : '';
		if ( '' !== $provider ) {
			$where[]  = 'provider = %s';
			$values[] = $provider;
		}

		$form_id = isset( $args['form_id'] ) ? trim( sanitize_text_field( (string) $args['form_id'] ) ) : '';
		if ( '' !== $form_id ) {
			$where[]  = 'form_id = %s';
			$values[] = $form_id;
		}

		$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		if ( in_array( $status, self::statuses(), true ) ) {
			$where[]  = 'status = %s';
			$values[] = $status;
		}

		$search = isset( $args['search'] ) ? self::cut( trim( (string) $args['search'] ), 100 ) : '';
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$or   = array();
			foreach ( array( 'form_title', 'form_id', 'provider', 'entry_id', 'row_key', 'fields', 'message' ) as $column ) {
				$or[]     = "{$column} LIKE %s";
				$values[] = $like;
			}
			$where[] = '(' . implode( ' OR ', $or ) . ')';
		}

		$from = self::date_bound( isset( $args['date_from'] ) ? (string) $args['date_from'] : '', false );
		if ( '' !== $from ) {
			$where[]  = 'submitted_at >= %s';
			$values[] = $from;
		}

		$to = self::date_bound( isset( $args['date_to'] ) ? (string) $args['date_to'] : '', true );
		if ( '' !== $to ) {
			$where[]  = 'submitted_at <= %s';
			$values[] = $to;
		}

		return array( $where ? ' WHERE ' . implode( ' AND ', $where ) : '', $values );
	}

	/**
	 * List entries, newest first by default.
	 *
	 * @param array $args Filters plus limit (25, max 200), offset, orderby, order (DESC|ASC).
	 * @return array[]
	 */
	public static function get_entries( array $args = array() ) {
		global $wpdb;

		$limit = isset( $args['limit'] ) ? (int) $args['limit'] : 25;
		if ( $limit < 1 ) {
			$limit = 25;
		}
		$limit  = min( 200, $limit );
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;

		$orderby = isset( $args['orderby'] ) ? (string) $args['orderby'] : 'id';
		$allowed = array( 'id', 'submitted_at', 'created_at', 'form_title', 'status', 'provider' );
		if ( ! in_array( $orderby, $allowed, true ) ) {
			$orderby = 'id';
		}
		$order = isset( $args['order'] ) ? strtoupper( (string) $args['order'] ) : 'DESC';
		$order = 'ASC' === $order ? 'ASC' : 'DESC';

		$table                  = self::table_name();
		list( $where, $values ) = self::build_where( $args );
		$values[]               = $limit;
		$values[]               = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- custom table query; orderby and order are whitelisted, values are prepared.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table}{$where} ORDER BY {$orderby} {$order}, id {$order} LIMIT %d OFFSET %d", $values ), ARRAY_A );

		return array_map( array( __CLASS__, 'prepare_row' ), $rows );
	}

	/**
	 * Count entries that match the filters. Ignores limit, offset, and order.
	 *
	 * @param array $args Filters.
	 * @return int
	 */
	public static function count_entries( array $args = array() ) {
		global $wpdb;

		$table                  = self::table_name();
		list( $where, $values ) = self::build_where( $args );
		$sql                    = "SELECT COUNT(*) FROM {$table}{$where}";
		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- custom table count; values are prepared.
			$sql = $wpdb->prepare( $sql, $values );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- custom table count.
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * List the forms that have stored entries, newest activity first.
	 *
	 * @param int $limit Maximum forms. Default 200, max 500.
	 * @return array[] Each row: provider, form_id, form_title, total.
	 */
	public static function get_forms( $limit = 200 ) {
		global $wpdb;

		$limit = max( 1, min( 500, (int) $limit ) );
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table aggregate with integer limit.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT provider, form_id, MAX(form_title) AS form_title, COUNT(*) AS total, MAX(submitted_at) AS last_at FROM {$table} GROUP BY provider, form_id ORDER BY last_at DESC LIMIT %d", $limit ), ARRAY_A );

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'provider'   => isset( $row['provider'] ) ? (string) $row['provider'] : '',
				'form_id'    => isset( $row['form_id'] ) ? (string) $row['form_id'] : '',
				'form_title' => isset( $row['form_title'] ) ? (string) $row['form_title'] : '',
				'total'      => isset( $row['total'] ) ? (int) $row['total'] : 0,
			);
		}

		return $out;
	}

	/**
	 * Count entries per status.
	 *
	 * @return array<string,int>
	 */
	public static function count_by_status() {
		global $wpdb;

		$table = self::table_name();
		$out   = array_fill_keys( self::statuses(), 0 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table aggregate.
		$rows = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A );
		foreach ( $rows as $row ) {
			$status = isset( $row['status'] ) ? (string) $row['status'] : '';
			if ( isset( $out[ $status ] ) ) {
				$out[ $status ] = (int) $row['total'];
			}
		}

		return $out;
	}

	/**
	 * Keep the table small: remove rows older than the newest max rows.
	 * The cap can be changed with the wpsus_entries_max_rows filter.
	 *
	 * @return void
	 */
	private static function prune() {
		global $wpdb;

		$max = (int) apply_filters( 'wpsus_entries_max_rows', self::MAX_ROWS );
		if ( $max < 1 ) {
			$max = 1;
		}

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table cleanup.
		$max_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		$cutoff = $max_id - $max;

		if ( $cutoff > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table cleanup.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $cutoff ) );
		}
	}
}
