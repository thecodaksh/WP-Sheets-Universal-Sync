<?php
/**
 * Retry queue for failed sync rows.
 *
 * When a row does not reach Google Sheets, the plugin saves the rule and the
 * submission here. A WP-Cron event tries again after 5 minutes, 30 minutes and
 * 2 hours. After the last retry, the row is marked failed, a failure alert email
 * is sent (when enabled), and the admin can click "Resend" in Sync Logs.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Retry_Queue {

	const DB_VERSION    = '1.0.0';
	const DB_OPTION     = 'wpsus_queue_db_version';
	const CRON_HOOK     = 'wpsus_retry_event';
	const CRON_SCHEDULE = 'wpsus_five_minutes';
	const MAX_ATTEMPTS  = 4; // 1 first try + 3 retries.
	const MAX_ROWS      = 2000;
	const MAX_PENDING   = 500;
	const BATCH         = 20;

	/**
	 * Whether hooks are already added.
	 *
	 * @var bool
	 */
	private static $initialized = false;

	/**
	 * Register the cron schedule, cron action and hooks. Safe to call more than once.
	 *
	 * @return void
	 */
	public static function init() {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 5-minute retry window is intentional.
		add_action( self::CRON_HOOK, array( __CLASS__, 'process_due' ) );
	}

	/**
	 * Add a 5-minute cron schedule.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 300,
				'display'  => __( 'Every 5 minutes (WP Sheets Universal Sync retry)', 'wp-sheets-universal-sync' ),
			);
		}
		return $schedules;
	}

	/**
	 * Queue table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'wpsus_queue';
	}

	/**
	 * Create or update the queue table.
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
			spreadsheet_id varchar(255) NOT NULL DEFAULT '',
			sheet_name varchar(255) NOT NULL DEFAULT '',
			payload longtext NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			attempts int(11) unsigned NOT NULL DEFAULT 0,
			max_attempts int(11) unsigned NOT NULL DEFAULT 4,
			next_attempt_at datetime NOT NULL,
			last_error text NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_next (status,next_attempt_at),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create the table when the queue version changes, and make sure the cron event exists.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			self::create_table();
			update_option( self::DB_OPTION, self::DB_VERSION, false );
		}
		self::schedule();
	}

	/**
	 * Schedule the retry event when it is not scheduled yet.
	 *
	 * @return void
	 */
	public static function schedule() {
		self::init();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Remove the retry event (on deactivation).
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Seconds to wait after the given number of failed attempts.
	 *
	 * 1 failed attempt (the first try): 5 minutes.
	 * 2 failed attempts (retry 1): 30 minutes.
	 * 3 failed attempts (retry 2): 2 hours.
	 *
	 * @param int $failed_attempts Number of attempts that failed so far.
	 * @return int Seconds.
	 */
	public static function backoff( $failed_attempts ) {
		$map = array(
			1 => 300,
			2 => 1800,
			3 => 7200,
		);
		$failed_attempts = (int) $failed_attempts;
		return isset( $map[ $failed_attempts ] ) ? $map[ $failed_attempts ] : 7200;
	}

	/**
	 * Save a failed row for later retry.
	 *
	 * @param array  $rule            Matched rule at the time of the failure.
	 * @param array  $submission      Normalized submission.
	 * @param string $error           Error message from the first failure.
	 * @param string $resolved_sheet  Resolved tab name for display.
	 * @param string $op              Queue job type: sync (append/update), update, or delete.
	 * @return int Queue row ID, or 0 when the row could not be saved.
	 */
	public static function enqueue( $rule, $submission, $error = '', $resolved_sheet = '', $op = 'sync' ) {
		global $wpdb;

		try {
			if ( ! is_array( $rule ) || ! is_array( $submission ) ) {
				return 0;
			}

			$table = self::table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table read.
			$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" );
			if ( $pending >= self::MAX_PENDING ) {
				return 0;
			}

			$provider   = isset( $submission['form_provider'] ) ? sanitize_key( (string) $submission['form_provider'] ) : ( isset( $rule['provider'] ) ? sanitize_key( (string) $rule['provider'] ) : '' );
			$form_id    = isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '';
			$form_title = isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '';
			$spreadsheet = isset( $rule['spreadsheet_id'] ) ? trim( (string) $rule['spreadsheet_id'] ) : '';
			$sheet_name  = trim( (string) $resolved_sheet );

			$op      = in_array( (string) $op, array( 'sync', 'update', 'delete' ), true ) ? (string) $op : 'sync';
			$payload = wp_json_encode(
				array(
					'rule'       => $rule,
					'submission' => $submission,
					'op'         => $op,
				)
			);
			if ( ! is_string( $payload ) || '' === $payload ) {
				return 0;
			}

			$now = time();

			$data = array(
				'provider'        => substr( $provider, 0, 50 ),
				'form_id'         => substr( sanitize_text_field( $form_id ), 0, 100 ),
				'form_title'      => substr( sanitize_text_field( $form_title ), 0, 255 ),
				'spreadsheet_id'  => substr( sanitize_text_field( $spreadsheet ), 0, 255 ),
				'sheet_name'      => substr( sanitize_text_field( $sheet_name ), 0, 255 ),
				'payload'         => $payload,
				'status'          => 'pending',
				'attempts'        => 1,
				'max_attempts'    => self::MAX_ATTEMPTS,
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $now + self::backoff( 1 ) ),
				'last_error'      => substr( sanitize_textarea_field( (string) $error ), 0, 2000 ),
				'created_at'      => gmdate( 'Y-m-d H:i:s', $now ),
				'updated_at'      => gmdate( 'Y-m-d H:i:s', $now ),
			);

			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
				self::table_name(),
				$data,
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
			);

			if ( ! $ok || ! $wpdb->insert_id ) {
				return 0;
			}

			if ( 0 === wp_rand( 0, 49 ) ) {
				self::prune();
			}

			return (int) $wpdb->insert_id;
		} catch ( Throwable $e ) {
			unset( $e );
			return 0;
		}
	}

	/**
	 * Read one queue row.
	 *
	 * @param int $id Queue row ID.
	 * @return array|null
	 */
	public static function get_row( $id ) {
		global $wpdb;

		$id    = absint( $id );
		$table = self::table_name();
		if ( ! $id ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table read with prepared ID.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Read the status of several queue rows at once (one query for the logs table).
	 *
	 * @param int[] $ids Queue row IDs.
	 * @return array<int,string> Map of queue ID => status.
	 */
	public static function get_statuses( array $ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$table        = self::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- custom table read; placeholders are built above and values are prepared.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE id IN ({$placeholders})", $ids ), ARRAY_A );

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['status'];
		}
		return $out;
	}

	/**
	 * Process the queue rows that are due now. Cron callback.
	 *
	 * @param int $limit Maximum rows to try in one run.
	 * @return int Number of rows tried.
	 */
	public static function process_due( $limit = self::BATCH ) {
		global $wpdb;

		$limit = max( 1, min( 100, absint( $limit ) ) );
		$table = self::table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table read; values are prepared.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND next_attempt_at <= %s ORDER BY next_attempt_at ASC, id ASC LIMIT %d", $now, $limit ), ARRAY_A );

		$tried = 0;
		foreach ( $rows as $row ) {
			self::process_row( $row );
			$tried++;
		}

		return $tried;
	}

	/**
	 * Try a failed row again right now (the "Resend" button in Sync Logs).
	 *
	 * The attempt counter starts again, so the row gets a full new set of retries
	 * if it fails again.
	 *
	 * @param int $queue_id Queue row ID.
	 * @return true|WP_Error
	 */
	public static function resend( $queue_id ) {
		global $wpdb;

		$row = self::get_row( $queue_id );
		if ( ! $row ) {
			return new WP_Error( 'wpsus_queue_missing', __( 'This failed row is not in the retry queue any more. Open Sync Logs and check the latest rows.', 'wp-sheets-universal-sync' ) );
		}
		if ( 'done' === $row['status'] ) {
			return new WP_Error( 'wpsus_queue_done', __( 'This row was already sent to the sheet.', 'wp-sheets-universal-sync' ) );
		}

		$table = self::table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
		$wpdb->update(
			$table,
			array(
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt_at' => $now,
				'updated_at'      => $now,
			),
			array( 'id' => (int) $row['id'] ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);

		$row = self::get_row( $row['id'] );
		if ( ! $row ) {
			return new WP_Error( 'wpsus_queue_missing', __( 'This failed row is not in the retry queue any more. Open Sync Logs and check the latest rows.', 'wp-sheets-universal-sync' ) );
		}

		$result = self::process_row( $row );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Try one queue row and update it, the log and the alert state.
	 *
	 * @param array $row Queue row.
	 * @return true|WP_Error
	 */
	private static function process_row( array $row ) {
		$id      = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
		$payload = isset( $row['payload'] ) ? json_decode( (string) $row['payload'], true ) : null;

		$provider   = isset( $row['provider'] ) ? (string) $row['provider'] : '';
		$form_id    = isset( $row['form_id'] ) ? (string) $row['form_id'] : '';
		$form_title = isset( $row['form_title'] ) ? (string) $row['form_title'] : '';
		$sheet_id   = isset( $row['spreadsheet_id'] ) ? (string) $row['spreadsheet_id'] : '';
		$sheet_name = isset( $row['sheet_name'] ) ? (string) $row['sheet_name'] : '';

		$max      = max( 2, isset( $row['max_attempts'] ) ? (int) $row['max_attempts'] : self::MAX_ATTEMPTS );
		$attempts = max( 0, isset( $row['attempts'] ) ? (int) $row['attempts'] : 0 ) + 1;
		$now      = time();

		$log_base = array(
			'source'         => 'sheets',
			'form_provider'  => $provider,
			'form_id'        => $form_id,
			'form_title'     => $form_title,
			'spreadsheet_id' => $sheet_id,
			'sheet_name'     => $sheet_name,
			'queue_id'       => $id,
		);

		if ( ! is_array( $payload ) || ! isset( $payload['rule'] ) || ! isset( $payload['submission'] ) || ! is_array( $payload['rule'] ) || ! is_array( $payload['submission'] ) ) {
			$error = __( 'The saved retry data is not valid. Submit the form again.', 'wp-sheets-universal-sync' );
			self::update_row(
				$id,
				array(
					'status'          => 'failed',
					'attempts'        => $attempts,
					'last_error'      => $error,
					'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $now ),
					'updated_at'      => gmdate( 'Y-m-d H:i:s', $now ),
				)
			);
			WPSUS_Sync_Log::add( array_merge( $log_base, array( 'status' => 'failed', 'message' => $error ) ) );
			return new WP_Error( 'wpsus_queue_bad_payload', $error );
		}

		$rule       = self::resolve_rule( $row, $payload );
		$submission = $payload['submission'];

		// Log and alert with the destination actually used after rule resolution.
		if ( ! empty( $rule['spreadsheet_id'] ) ) {
			$sheet_id                   = trim( (string) $rule['spreadsheet_id'] );
			$log_base['spreadsheet_id'] = $sheet_id;
		}
		$op         = isset( $payload['op'] ) && in_array( (string) $payload['op'], array( 'sync', 'update', 'delete' ), true ) ? (string) $payload['op'] : 'sync';

		$engine = new WPSUS_Sync_Engine();
		if ( 'delete' === $op ) {
			$result = $engine->apply_delete( $rule, $submission );
		} elseif ( 'update' === $op ) {
			$result = $engine->apply_rule( $rule, $submission, true );
		} else {
			$result = $engine->apply_rule( $rule, $submission );
		}

		if ( ! is_wp_error( $result ) ) {
			self::update_row(
				$id,
				array(
					'status'          => 'done',
					'attempts'        => $attempts,
					'last_error'      => '',
					'payload'         => '',
					'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $now ),
					'updated_at'      => gmdate( 'Y-m-d H:i:s', $now ),
				)
			);

			if ( ! empty( $submission['entry_db_id'] ) ) {
				WPSUS_Entries::record_retry_success( (int) $submission['entry_db_id'] );
			}

			$action  = is_array( $result ) && isset( $result['action'] ) ? (string) $result['action'] : 'appended';
			$message = self::success_message( $op, $action, $attempts, $max );

			WPSUS_Sync_Log::add( array_merge( $log_base, array( 'status' => 'success', 'message' => $message ) ) );
			return true;
		}

		$error = is_wp_error( $result ) ? $result->get_error_message() : __( 'Unknown sync error.', 'wp-sheets-universal-sync' );

		if ( $attempts >= $max ) {
			self::update_row(
				$id,
				array(
					'status'          => 'failed',
					'attempts'        => $attempts,
					'last_error'      => $error,
					'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $now ),
					'updated_at'      => gmdate( 'Y-m-d H:i:s', $now ),
				)
			);

			$message = sprintf(
				/* translators: 1: retry number, 2: total retries, 3: error message. */
				__( 'Retry %1$d of %2$d failed: %3$s No more automatic retries. Fix the problem, then click Resend on this row.', 'wp-sheets-universal-sync' ),
				$max - 1,
				$max - 1,
				$error
			);

			WPSUS_Sync_Log::add( array_merge( $log_base, array( 'status' => 'failed', 'message' => $message ) ) );

			self::maybe_send_alert(
				array(
					'form_title'     => $form_title,
					'form_provider'  => $provider,
					'form_id'        => $form_id,
					'spreadsheet_id' => $sheet_id,
					'sheet_name'     => $sheet_name,
					'message'        => $error,
					'attempts'       => $attempts,
					'max_attempts'   => $max,
					'next_attempt_at' => 0,
					'final'          => true,
					'queue_id'       => $id,
				)
			);

			return new WP_Error( 'wpsus_retry_failed', $error );
		}

		$next_ts = $now + self::backoff( $attempts );
		self::update_row(
			$id,
			array(
				'status'          => 'pending',
				'attempts'        => $attempts,
				'last_error'      => $error,
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $next_ts ),
				'updated_at'      => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);

		$next_label = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_ts ), 'Y-m-d H:i:s' );

		if ( 1 === $attempts ) {
			$message = sprintf(
				/* translators: 1: error message, 2: next retry date and time. */
				__( 'Manual resend failed: %1$s Next retry at %2$s.', 'wp-sheets-universal-sync' ),
				$error,
				$next_label
			);
		} else {
			$message = sprintf(
				/* translators: 1: retry number, 2: total retries, 3: error message, 4: next retry date and time. */
				__( 'Retry %1$d of %2$d failed: %3$s Next retry at %4$s.', 'wp-sheets-universal-sync' ),
				$attempts - 1,
				$max - 1,
				$error,
				$next_label
			);
		}

		WPSUS_Sync_Log::add( array_merge( $log_base, array( 'status' => 'failed', 'message' => $message ) ) );

		return new WP_Error( 'wpsus_retry_pending', $error );
	}

	/**
	 * Success log message for one retry job.
	 *
	 * @param string $op       Job type: sync, update, delete.
	 * @param string $action   Result action: appended, updated, deleted, not_found.
	 * @param int    $attempts Attempt count.
	 * @param int    $max      Max attempts.
	 * @return string
	 */
	private static function success_message( $op, $action, $attempts, $max ) {
		$retry = $attempts > 1 ? (int) $attempts - 1 : 0;
		$total = max( 1, (int) $max - 1 );

		if ( 'delete' === $op ) {
			if ( 'deleted' !== $action ) {
				return __( 'No sheet row matched this entry. Nothing to delete.', 'wp-sheets-universal-sync' );
			}
			return $retry > 0
				/* translators: 1: retry number, 2: total retries. */
				? sprintf( __( 'Row deleted from the sheet (retry %1$d of %2$d).', 'wp-sheets-universal-sync' ), $retry, $total )
				: __( 'Row deleted from the sheet.', 'wp-sheets-universal-sync' );
		}

		if ( 'update' === $op ) {
			if ( 'not_found' === $action ) {
				return __( 'No sheet row matched this entry. Nothing changed.', 'wp-sheets-universal-sync' );
			}
			return $retry > 0
				/* translators: 1: retry number, 2: total retries. */
				? sprintf( __( 'Row updated in the sheet (retry %1$d of %2$d).', 'wp-sheets-universal-sync' ), $retry, $total )
				: __( 'Row updated in the sheet after the entry was edited.', 'wp-sheets-universal-sync' );
		}

		if ( 'updated' === $action ) {
			return $retry > 0
				/* translators: 1: retry number, 2: total retries. */
				? sprintf( __( 'Row updated in the sheet instead of appending a duplicate (retry %1$d of %2$d).', 'wp-sheets-universal-sync' ), $retry, $total )
				: __( 'Row updated in the sheet (existing row kept, no duplicate).', 'wp-sheets-universal-sync' );
		}

		return $retry > 0
			/* translators: 1: retry number, 2: total retries. */
			? sprintf( __( 'Row appended successfully (retry %1$d of %2$d).', 'wp-sheets-universal-sync' ), $retry, $total )
			: __( 'Row appended successfully.', 'wp-sheets-universal-sync' );
	}

	/**
	 * Use the current rule when it still matches the failed row, so a fixed
	 * Spreadsheet ID, tab pattern or mapping is used on retry. Fall back to the
	 * saved rule snapshot when the rule was removed or changed to another form.
	 *
	 * @param array $row     Queue row.
	 * @param array $payload Decoded payload (rule snapshot + submission).
	 * @return array
	 */
	private static function resolve_rule( array $row, array $payload ) {
		$snapshot = isset( $payload['rule'] ) && is_array( $payload['rule'] ) ? $payload['rule'] : array();
		$rules    = get_option( 'wpsus_rules', array() );

		$provider   = isset( $row['provider'] ) ? (string) $row['provider'] : '';
		$form_id    = isset( $row['form_id'] ) ? (string) $row['form_id'] : '';
		$pattern    = isset( $snapshot['sheet_name'] ) ? trim( (string) $snapshot['sheet_name'] ) : '';

		$matches = array();
		if ( is_array( $rules ) ) {
			foreach ( $rules as $rule ) {
				if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
					continue;
				}
				if ( ! isset( $rule['provider'], $rule['sheet_name'] ) || (string) $rule['provider'] !== $provider ) {
					continue;
				}
				if ( trim( (string) $rule['sheet_name'] ) !== $pattern ) {
					continue;
				}
				if ( ! self::rule_matches_form( $rule, $form_id ) ) {
					continue;
				}
				$matches[] = $rule;
			}
		}

		if ( empty( $matches ) ) {
			return $snapshot;
		}

		$snapshot_sid     = isset( $snapshot['spreadsheet_id'] ) ? trim( (string) $snapshot['spreadsheet_id'] ) : '';
		$snapshot_form_id = isset( $snapshot['form_id'] ) ? trim( (string) $snapshot['form_id'] ) : '';

		// Prefer the rule that still writes to the same spreadsheet as the failed row.
		$same_destination = array();
		foreach ( $matches as $rule ) {
			$rule_sid = isset( $rule['spreadsheet_id'] ) ? trim( (string) $rule['spreadsheet_id'] ) : '';
			if ( '' !== $snapshot_sid && $rule_sid === $snapshot_sid ) {
				$same_destination[] = $rule;
			}
		}
		if ( ! empty( $same_destination ) ) {
			foreach ( $same_destination as $rule ) {
				$rule_form_id = isset( $rule['form_id'] ) ? trim( (string) $rule['form_id'] ) : '';
				if ( '' !== $snapshot_form_id && $rule_form_id === $snapshot_form_id ) {
					return $rule;
				}
			}
			return $same_destination[0];
		}

		// No rule writes to the old spreadsheet. Use the only matching rule, so a
		// fixed Spreadsheet ID takes effect. With several matches, keep the snapshot
		// instead of guessing and writing to the wrong sheet.
		if ( 1 === count( $matches ) ) {
			return $matches[0];
		}

		return $snapshot;
	}

	/**
	 * Whether a rule form ID (*, one ID, or a comma list) matches a form ID.
	 *
	 * @param array  $rule    Rule.
	 * @param string $form_id Form ID.
	 * @return bool
	 */
	private static function rule_matches_form( array $rule, $form_id ) {
		$rule_form_id = isset( $rule['form_id'] ) ? trim( (string) $rule['form_id'] ) : '';
		if ( '' === $rule_form_id || '*' === $rule_form_id ) {
			return true;
		}
		$form_id = trim( (string) $form_id );
		if ( $rule_form_id === $form_id ) {
			return true;
		}
		$ids = array_map( 'trim', explode( ',', $rule_form_id ) );
		return in_array( $form_id, $ids, true );
	}

	/**
	 * Update one queue row.
	 *
	 * @param int   $id   Queue row ID.
	 * @param array $data Column => value.
	 * @return void
	 */
	private static function update_row( $id, array $data ) {
		global $wpdb;

		$formats = array();
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, array( 'attempts', 'max_attempts' ), true ) ) {
				$data[ $key ] = (int) $value;
				$formats[]    = '%d';
			} else {
				$data[ $key ] = (string) $value;
				$formats[]    = '%s';
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table write.
		$wpdb->update( self::table_name(), $data, array( 'id' => absint( $id ) ), $formats, array( '%d' ) );
	}

	/**
	 * Send one failure alert email. At most one email per hour per site.
	 *
	 * The alert goes to the "Alert email" setting, or the site admin email when
	 * that is blank. Alerts are sent only when "Email alerts" is on.
	 *
	 * @param array $context Failure details.
	 * @return bool True when an email was sent.
	 */
	public static function maybe_send_alert( array $context ) {
		try {
			$settings = WPSUS_Settings::get_settings();
			if ( empty( $settings['email_alerts'] ) ) {
				return false;
			}

			$to = isset( $settings['alert_email'] ) ? trim( (string) $settings['alert_email'] ) : '';
			if ( '' === $to || ! is_email( $to ) ) {
				$to = (string) get_option( 'admin_email' );
			}
			if ( '' === $to || ! is_email( $to ) ) {
				return false;
			}

			$throttle_key = 'wpsus_alert_t_' . md5( $to );
			if ( false !== get_transient( $throttle_key ) ) {
				return false;
			}

			$form_title     = isset( $context['form_title'] ) ? (string) $context['form_title'] : '';
			$form_provider  = isset( $context['form_provider'] ) ? (string) $context['form_provider'] : '';
			$form_id        = isset( $context['form_id'] ) ? (string) $context['form_id'] : '';
			$spreadsheet_id = isset( $context['spreadsheet_id'] ) ? (string) $context['spreadsheet_id'] : '';
			$sheet_name     = isset( $context['sheet_name'] ) ? (string) $context['sheet_name'] : '';
			$message        = isset( $context['message'] ) ? (string) $context['message'] : '';
			$attempts       = isset( $context['attempts'] ) ? (int) $context['attempts'] : 1;
			$max_attempts   = isset( $context['max_attempts'] ) ? (int) $context['max_attempts'] : self::MAX_ATTEMPTS;
			$final          = ! empty( $context['final'] );
			$next_ts        = isset( $context['next_attempt_at'] ) ? (int) $context['next_attempt_at'] : 0;

			$site_name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
			if ( '' === $form_title ) {
				$form_title = __( 'Form submission', 'wp-sheets-universal-sync' );
			}

			/* translators: 1: site name, 2: form title. */
			$subject = sprintf( __( '[%1$s] Sync to Google Sheets failed: %2$s', 'wp-sheets-universal-sync' ), $site_name, $form_title );

			if ( $final ) {
				$status_line = sprintf(
					/* translators: 1: attempts made, 2: total attempts. */
					__( 'All %1$d of %2$d attempts failed. No more automatic retries.', 'wp-sheets-universal-sync' ),
					$attempts,
					$max_attempts
				);
			} elseif ( $next_ts > 0 ) {
				$status_line = sprintf(
					/* translators: %s: next retry date and time (site time). */
					__( 'The plugin will retry automatically at %s.', 'wp-sheets-universal-sync' ),
					get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_ts ), 'Y-m-d H:i:s' )
				);
			} else {
				$status_line = __( 'The plugin will retry automatically.', 'wp-sheets-universal-sync' );
			}

			$logs_url = add_query_arg(
				array(
					'page'   => WPSUS_Settings::LOGS_SLUG,
					'status' => 'failed',
				),
				admin_url( 'admin.php' )
			);

			$lines = array(
				__( 'Hello,', 'wp-sheets-universal-sync' ),
				'',
				__( 'A form submission did not reach Google Sheets.', 'wp-sheets-universal-sync' ),
				'',
				/* translators: %s: site name. */
				sprintf( __( 'Site: %s', 'wp-sheets-universal-sync' ), $site_name . ' (' . home_url( '/' ) . ')' ),
				/* translators: 1: form title, 2: form ID, 3: provider slug. */
				sprintf( __( 'Form: %1$s (ID %2$s, %3$s)', 'wp-sheets-universal-sync' ), $form_title, '' !== $form_id ? $form_id : '-', '' !== $form_provider ? $form_provider : '-' ),
				/* translators: %s: tab name. */
				sprintf( __( 'Tab: %s', 'wp-sheets-universal-sync' ), '' !== $sheet_name ? $sheet_name : '-' ),
				/* translators: %s: spreadsheet ID. */
				sprintf( __( 'Spreadsheet ID: %s', 'wp-sheets-universal-sync' ), '' !== $spreadsheet_id ? $spreadsheet_id : '-' ),
				/* translators: %s: error message. */
				sprintf( __( 'Error: %s', 'wp-sheets-universal-sync' ), $message ),
				/* translators: %s: retry status text. */
				sprintf( __( 'Status: %s', 'wp-sheets-universal-sync' ), $status_line ),
				/* translators: %s: date and time (site time). */
				sprintf( __( 'Time: %s', 'wp-sheets-universal-sync' ), current_time( 'Y-m-d H:i:s' ) ),
				'',
				/* translators: %s: Sync Logs URL. */
				sprintf( __( 'Open Sync Logs: %s', 'wp-sheets-universal-sync' ), $logs_url ),
				'',
				__( 'You get this email because "Email alerts" is on in Sheets Sync > Settings. At most one alert email is sent per hour.', 'wp-sheets-universal-sync' ),
			);

			$sent = false;
			try {
				$sent = (bool) wp_mail( $to, $subject, implode( "\n", $lines ) );
			} catch ( Throwable $e ) {
				$sent = false;
			}

			if ( $sent ) {
				set_transient( $throttle_key, 1, HOUR_IN_SECONDS );
			}

			return $sent;
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Keep the queue small: expire old pending rows, remove finished rows older
	 * than 7 days, and remove the oldest finished rows above MAX_ROWS.
	 *
	 * @return void
	 */
	private static function prune() {
		global $wpdb;

		$table = self::table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$old   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );

		// Stop retrying rows that stayed pending for more than 7 days. Keep them for manual resend.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table cleanup.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', last_error = %s, updated_at = %s WHERE status = 'pending' AND created_at < %s", __( 'Retry expired after 7 days. Submit the form again or click Resend from Sync Logs.', 'wp-sheets-universal-sync' ), $now, $old ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table cleanup.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status <> 'pending' AND updated_at < %s", $old ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table cleanup.
		$max_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		$cutoff = $max_id - self::MAX_ROWS;
		if ( $cutoff > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table cleanup.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d AND status <> 'pending'", $cutoff ) );
		}
	}
}
