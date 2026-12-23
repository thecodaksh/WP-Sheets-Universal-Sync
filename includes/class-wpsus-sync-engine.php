<?php
/**
 * Sync engine: matches submissions to rules, builds rows and sends them.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Sync_Engine {

	/**
	 * Google Sheets connection.
	 *
	 * @var WPSUS_Google_Sheets
	 */
	private $sheets;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->sheets = new WPSUS_Google_Sheets();
	}

	/**
	 * Process one normalized submission.
	 *
	 * This method never throws to the caller; all failures go to the sync log.
	 * The submission is also saved in the Entries table for matched rules.
	 *
	 * @param string $provider_slug Provider slug, e.g. "cf7".
	 * @param array  $submission    Normalized submission.
	 * @return void
	 */
	public function process( $provider_slug, array $submission ) {
		$provider_slug = sanitize_key( $provider_slug );
		$rules         = get_option( 'wpsus_rules', array() );

		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return;
		}

		if ( empty( $submission['row_id'] ) ) {
			$submission['row_id'] = self::build_row_key( $submission );
		}

		$matched = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
				continue;
			}
			if ( ! isset( $rule['provider'] ) || $provider_slug !== $rule['provider'] ) {
				continue;
			}
			if ( ! $this->form_matches( $rule, $submission ) ) {
				continue;
			}
			$matched[] = $rule;
		}

		if ( empty( $matched ) ) {
			return;
		}

		// Save the entry for the Entries list. A failed save never blocks sync.
		$entry_db_id = WPSUS_Entries::add( $submission );
		if ( $entry_db_id > 0 ) {
			$submission['entry_db_id'] = $entry_db_id;
		}

		$failed      = 0;
		$first_error = '';
		foreach ( $matched as $rule ) {
			$result = $this->sync_to_rule( $rule, $submission );
			if ( true !== $result ) {
				$failed++;
				if ( '' === $first_error ) {
					$first_error = (string) $result;
				}
			}
		}

		if ( $entry_db_id > 0 ) {
			WPSUS_Entries::record_sync( $entry_db_id, count( $matched ), $failed, $first_error );
		}
	}

	/**
	 * Stable row key for one submission. Uses the form entry ID when the provider
	 * gives one, else a short hash of the submit time and field values.
	 *
	 * @param array $submission Normalized submission.
	 * @return string
	 */
	public static function build_row_key( array $submission ) {
		if ( ! empty( $submission['row_id'] ) ) {
			return (string) $submission['row_id'];
		}

		$clean = static function ( $value ) {
			return trim( (string) preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) $value ) );
		};

		$provider = isset( $submission['form_provider'] ) ? $clean( sanitize_key( (string) $submission['form_provider'] ) ) : '';
		$form_id  = isset( $submission['form_id'] ) ? $clean( $submission['form_id'] ) : '';
		$entry_id = isset( $submission['entry_id'] ) ? $clean( $submission['entry_id'] ) : '';

		if ( '' !== $entry_id ) {
			$key = $provider . '-' . $form_id . '-' . $entry_id;
		} else {
			$fields = isset( $submission['fields'] ) && is_array( $submission['fields'] ) ? $submission['fields'] : array();
			$seed   = ( isset( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : '' ) . '|' . wp_json_encode( $fields );
			$key    = $provider . '-' . $form_id . '-' . substr( md5( (string) $seed ), 0, 16 );
		}

		if ( strlen( $key ) > 120 ) {
			$key = substr( $key, 0, 120 );
		}
		return $key;
	}

	/**
	 * Whether a rule applies to the given form.
	 *
	 * @param array $rule       Rule settings.
	 * @param array $submission Normalized submission.
	 * @return bool
	 */
	private function form_matches( array $rule, array $submission ) {
		$rule_form_id = isset( $rule['form_id'] ) ? trim( (string) $rule['form_id'] ) : '';

		if ( '' === $rule_form_id || '*' === $rule_form_id ) {
			return true;
		}

		$incoming = isset( $submission['form_id'] ) ? trim( (string) $submission['form_id'] ) : '';
		if ( $rule_form_id === $incoming ) {
			return true;
		}

		// Allow a comma separated list of form IDs: "12,15,20".
		$ids = array_map( 'trim', explode( ',', $rule_form_id ) );
		return in_array( $incoming, $ids, true );
	}

	/**
	 * Build the row and send it to one rule destination.
	 *
	 * On failure the row is saved in the retry queue, a failure log row is
	 * written, and an alert email is sent when it is enabled.
	 *
	 * @param array $rule       Rule settings.
	 * @param array $submission Normalized submission.
	 * @return true|string True on success, or the error message on failure.
	 */
	private function sync_to_rule( array $rule, array $submission ) {
		$spreadsheet_id = isset( $rule['spreadsheet_id'] ) ? trim( (string) $rule['spreadsheet_id'] ) : '';
		$sheet_pattern  = isset( $rule['sheet_name'] ) ? trim( (string) $rule['sheet_name'] ) : '';
		$sheet_name     = $this->resolve_sheet_name( $sheet_pattern, $submission );
		$provider       = isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '';
		$form_title     = isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '';
		$form_id        = isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '';

		try {
			$result = $this->apply_rule( $rule, $submission );

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			$action = is_array( $result ) && isset( $result['action'] ) ? (string) $result['action'] : 'appended';

			WPSUS_Sync_Log::add(
				array(
					'form_provider'  => $provider,
					'form_id'        => $form_id,
					'form_title'     => $form_title,
					'spreadsheet_id' => $spreadsheet_id,
					'sheet_name'     => $sheet_name,
					'status'         => 'success',
					'message'        => 'updated' === $action
						? __( 'Row updated in the sheet (existing row kept, no duplicate).', 'wp-sheets-universal-sync' )
						: __( 'Row appended successfully.', 'wp-sheets-universal-sync' ),
				)
			);

			return true;
		} catch ( Throwable $e ) {
			$error    = $e->getMessage();
			$queue_id = WPSUS_Retry_Queue::enqueue( $rule, $submission, $error, $sheet_name );
			$message  = $error;

			if ( $queue_id > 0 ) {
				$next_ts = time() + WPSUS_Retry_Queue::backoff( 1 );
				$message .= ' ' . sprintf(
					/* translators: 1: retry number, 2: total retries, 3: next retry date and time (site time). */
					__( 'Retry %1$d of %2$d is scheduled at %3$s.', 'wp-sheets-universal-sync' ),
					1,
					WPSUS_Retry_Queue::MAX_ATTEMPTS - 1,
					get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_ts ), 'Y-m-d H:i:s' )
				);
			}

			WPSUS_Sync_Log::add(
				array(
					'form_provider'  => $provider,
					'form_id'        => $form_id,
					'form_title'     => $form_title,
					'spreadsheet_id' => $spreadsheet_id,
					'sheet_name'     => $sheet_name,
					'status'         => 'failed',
					'message'        => $message,
					'queue_id'       => $queue_id,
				)
			);

			if ( $queue_id > 0 ) {
				WPSUS_Retry_Queue::maybe_send_alert(
					array(
						'form_title'      => $form_title,
						'form_provider'   => $provider,
						'form_id'         => $form_id,
						'spreadsheet_id'  => $spreadsheet_id,
						'sheet_name'      => $sheet_name,
						'message'         => $error,
						'attempts'        => 1,
						'max_attempts'    => WPSUS_Retry_Queue::MAX_ATTEMPTS,
						'next_attempt_at' => time() + WPSUS_Retry_Queue::backoff( 1 ),
						'final'           => false,
						'queue_id'        => $queue_id,
					)
				);
			}

			return $error;
		}
	}

	/**
	 * Build the row for one rule and send it. Used by process(), entry change
	 * handlers and the retry queue.
	 *
	 * In API modes with a lookup column, the plugin writes the row key in that
	 * column and updates the existing row when the key is already there. With
	 * $update_only true, it updates an existing row and never appends.
	 *
	 * This method does not write log rows and never throws.
	 *
	 * @param array $rule        Rule settings.
	 * @param array $submission  Normalized submission.
	 * @param bool  $update_only Update an existing row only; never append.
	 * @return array{action:string,row?:int}|WP_Error
	 */
	public function apply_rule( array $rule, array $submission, $update_only = false ) {
		try {
			$spreadsheet_id = isset( $rule['spreadsheet_id'] ) ? trim( (string) $rule['spreadsheet_id'] ) : '';
			$sheet_pattern  = isset( $rule['sheet_name'] ) ? trim( (string) $rule['sheet_name'] ) : '';
			$sheet_name     = $this->resolve_sheet_name( $sheet_pattern, $submission );
			$settings       = WPSUS_Settings::get_settings();
			$mode           = isset( $settings['connection_mode'] ) ? (string) $settings['connection_mode'] : 'webhook';
			$is_api         = in_array( $mode, array( 'service_account', 'oauth' ), true );
			$lookup         = WPSUS_Settings::rule_lookup_column( $rule );

			if ( '' === $spreadsheet_id || '' === $sheet_name ) {
				return new WP_Error( 'wpsus_rule_incomplete', __( 'Rule is missing Spreadsheet ID or Sheet name.', 'wp-sheets-universal-sync' ) );
			}

			if ( $update_only ) {
				if ( ! $is_api ) {
					return new WP_Error( 'wpsus_update_needs_api', __( 'Row updates need the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot update rows.', 'wp-sheets-universal-sync' ) );
				}
				if ( '' === $lookup ) {
					return new WP_Error( 'wpsus_no_lookup', __( 'This rule has no lookup column, so the plugin cannot find the row to update.', 'wp-sheets-universal-sync' ) );
				}
			}

			$columns  = $this->build_columns( $rule, $submission );
			$auto_map = ! isset( $rule['auto_map'] ) || ! empty( $rule['auto_map'] );
			$extra    = array(
				'form_provider' => isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '',
				'form_title'    => isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '',
				'form_id'       => isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '',
			);

			if ( $is_api && '' !== $lookup ) {
				$row_key = self::build_row_key( $submission );
				$headers = $columns['headers'];
				$values  = $columns['values'];
				$wanted  = strtolower( $lookup );
				$found   = null;
				foreach ( $headers as $i => $header ) {
					if ( strtolower( trim( (string) $header ) ) === $wanted ) {
						$found = (int) $i;
						break;
					}
				}
				if ( null === $found ) {
					$headers[] = $lookup;
					$values[]  = $row_key;
				} else {
					$values[ $found ] = $row_key;
				}

				if ( $update_only ) {
					return $this->sheets->update_row_by_key( $spreadsheet_id, $sheet_name, $lookup, $row_key, $headers, $values );
				}

				return $this->sheets->upsert_aligned_row(
					$spreadsheet_id,
					$sheet_name,
					$headers,
					$values,
					$row_key,
					$lookup,
					! empty( $rule['auto_create_tab'] )
				);
			}

			if ( $auto_map ) {
				return $this->sheets->append_aligned_row(
					$spreadsheet_id,
					$sheet_name,
					$columns['headers'],
					$columns['values'],
					$extra,
					! empty( $rule['auto_create_tab'] )
				);
			}

			return $this->sheets->append_row(
				$spreadsheet_id,
				$sheet_name,
				$columns['values'],
				$extra,
				! empty( $rule['auto_create_tab'] )
			);
		} catch ( Throwable $e ) {
			return new WP_Error( 'wpsus_sync_error', $e->getMessage() );
		}
	}

	/**
	 * Update sheet rows after a form entry is edited. Uses the rule lookup column
	 * and updates only existing rows. It never appends a new row.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $submission    Normalized submission with entry_id or row_id.
	 * @return void
	 */
	public function process_update( $provider_slug, array $submission ) {
		$this->process_change( $provider_slug, $submission, 'update' );
	}

	/**
	 * Delete sheet rows after a form entry is deleted. Uses the rule lookup column.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $submission    Normalized submission with entry_id or row_id.
	 * @return void
	 */
	public function process_delete( $provider_slug, array $submission ) {
		$this->process_change( $provider_slug, $submission, 'delete' );
	}

	/**
	 * Update or delete the sheet rows that match one entry. Failures go to the
	 * retry queue and Sync Logs. Rules without a lookup column are skipped.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $submission    Submission.
	 * @param string $op            update or delete.
	 * @return void
	 */
	private function process_change( $provider_slug, array $submission, $op ) {
		$op            = 'delete' === $op ? 'delete' : 'update';
		$provider_slug = sanitize_key( $provider_slug );
		$rules         = get_option( 'wpsus_rules', array() );

		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return;
		}

		// Webhook mode cannot find or change rows. Skip edits/deletes without queuing retries that can never work.
		$settings = WPSUS_Settings::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? (string) $settings['connection_mode'] : 'webhook';
		if ( ! in_array( $mode, array( 'service_account', 'oauth' ), true ) ) {
			return;
		}
		if ( empty( $submission['row_id'] ) ) {
			$submission['row_id'] = self::build_row_key( $submission );
		}

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
				continue;
			}
			if ( ! isset( $rule['provider'] ) || $provider_slug !== $rule['provider'] ) {
				continue;
			}
			if ( ! $this->form_matches( $rule, $submission ) ) {
				continue;
			}
			if ( '' === WPSUS_Settings::rule_lookup_column( $rule ) ) {
				continue;
			}

			$spreadsheet_id = isset( $rule['spreadsheet_id'] ) ? trim( (string) $rule['spreadsheet_id'] ) : '';
			$sheet_pattern  = isset( $rule['sheet_name'] ) ? trim( (string) $rule['sheet_name'] ) : '';
			$sheet_name     = $this->resolve_sheet_name( $sheet_pattern, $submission );
			$provider       = isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '';
			$form_title     = isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '';
			$form_id        = isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '';

			try {
				$result = ( 'delete' === $op )
					? $this->apply_delete( $rule, $submission )
					: $this->apply_rule( $rule, $submission, true );

				if ( is_wp_error( $result ) ) {
					throw new Exception( $result->get_error_message() );
				}

				$action = is_array( $result ) && isset( $result['action'] ) ? (string) $result['action'] : '';

				WPSUS_Sync_Log::add(
					array(
						'form_provider'  => $provider,
						'form_id'        => $form_id,
						'form_title'     => $form_title,
						'spreadsheet_id' => $spreadsheet_id,
						'sheet_name'     => $sheet_name,
						'status'         => 'success',
						'message'        => $this->change_message( $op, $action ),
					)
				);
			} catch ( Throwable $e ) {
				$error    = $e->getMessage();
				$queue_id = WPSUS_Retry_Queue::enqueue( $rule, $submission, $error, $sheet_name, $op );
				$message  = ( 'delete' === $op )
					/* translators: %s: error message. */
					? sprintf( __( 'Row delete failed: %s', 'wp-sheets-universal-sync' ), $error )
					/* translators: %s: error message. */
					: sprintf( __( 'Row update failed: %s', 'wp-sheets-universal-sync' ), $error );

				if ( $queue_id > 0 ) {
					$next_ts = time() + WPSUS_Retry_Queue::backoff( 1 );
					$message .= ' ' . sprintf(
						/* translators: 1: retry number, 2: total retries, 3: next retry date and time (site time). */
						__( 'Retry %1$d of %2$d is scheduled at %3$s.', 'wp-sheets-universal-sync' ),
						1,
						WPSUS_Retry_Queue::MAX_ATTEMPTS - 1,
						get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_ts ), 'Y-m-d H:i:s' )
					);
				}

				WPSUS_Sync_Log::add(
					array(
						'form_provider'  => $provider,
						'form_id'        => $form_id,
						'form_title'     => $form_title,
						'spreadsheet_id' => $spreadsheet_id,
						'sheet_name'     => $sheet_name,
						'status'         => 'failed',
						'message'        => $message,
						'queue_id'       => $queue_id,
					)
				);

				if ( $queue_id > 0 ) {
					WPSUS_Retry_Queue::maybe_send_alert(
						array(
							'form_title'      => $form_title,
							'form_provider'   => $provider,
							'form_id'         => $form_id,
							'spreadsheet_id'  => $spreadsheet_id,
							'sheet_name'      => $sheet_name,
							'message'         => $error,
							'attempts'        => 1,
							'max_attempts'    => WPSUS_Retry_Queue::MAX_ATTEMPTS,
							'next_attempt_at' => time() + WPSUS_Retry_Queue::backoff( 1 ),
							'final'           => false,
							'queue_id'        => $queue_id,
						)
					);
				}
			}
		}
	}

	/**
	 * Log message for an entry update or delete.
	 *
	 * @param string $op     update or delete.
	 * @param string $action updated, deleted, or not_found.
	 * @return string
	 */
	private function change_message( $op, $action ) {
		if ( 'delete' === $op ) {
			return 'deleted' === $action
				? __( 'Row deleted from the sheet after the entry was deleted.', 'wp-sheets-universal-sync' )
				: __( 'No sheet row matched this deleted entry. Nothing to delete.', 'wp-sheets-universal-sync' );
		}
		return 'updated' === $action
			? __( 'Row updated in the sheet after the entry was edited.', 'wp-sheets-universal-sync' )
			: __( 'No sheet row matched this edited entry. Nothing changed.', 'wp-sheets-universal-sync' );
	}

	/**
	 * Delete the sheet row for one rule and submission. Used by process_delete()
	 * and by the retry queue.
	 *
	 * This method does not write log rows and never throws.
	 *
	 * @param array $rule       Rule settings.
	 * @param array $submission Normalized submission with entry_id or row_id.
	 * @return array{action:string,row?:int}|WP_Error
	 */
	public function apply_delete( array $rule, array $submission ) {
		try {
			$spreadsheet_id = isset( $rule['spreadsheet_id'] ) ? trim( (string) $rule['spreadsheet_id'] ) : '';
			$sheet_pattern  = isset( $rule['sheet_name'] ) ? trim( (string) $rule['sheet_name'] ) : '';
			$sheet_name     = $this->resolve_sheet_name( $sheet_pattern, $submission );
			$settings       = WPSUS_Settings::get_settings();
			$mode           = isset( $settings['connection_mode'] ) ? (string) $settings['connection_mode'] : 'webhook';
			$is_api         = in_array( $mode, array( 'service_account', 'oauth' ), true );
			$lookup         = WPSUS_Settings::rule_lookup_column( $rule );

			if ( '' === $spreadsheet_id || '' === $sheet_name ) {
				return new WP_Error( 'wpsus_rule_incomplete', __( 'Rule is missing Spreadsheet ID or Sheet name.', 'wp-sheets-universal-sync' ) );
			}
			if ( ! $is_api ) {
				return new WP_Error( 'wpsus_delete_needs_api', __( 'Row delete needs the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot delete rows.', 'wp-sheets-universal-sync' ) );
			}
			if ( '' === $lookup ) {
				return new WP_Error( 'wpsus_no_lookup', __( 'This rule has no lookup column, so the plugin cannot find the row to delete.', 'wp-sheets-universal-sync' ) );
			}

			return $this->sheets->delete_row_by_key( $spreadsheet_id, $sheet_name, $lookup, self::build_row_key( $submission ) );
		} catch ( Throwable $e ) {
			return new WP_Error( 'wpsus_sync_error', $e->getMessage() );
		}
	}

	/**
	 * Resolve the tab name from the rule pattern.
	 *
	 * Supports {form_title} and {form_id}, for example "{form_title} ({form_id})"
	 * becomes "admission-form (2faaceed)". Characters that Google does not allow in
	 * a tab name (: \ / ? * [ ]) become a hyphen. The result is limited to 100 characters.
	 *
	 * @param string $pattern    Rule Sheet / Tab name pattern.
	 * @param array  $submission Normalized submission.
	 * @return string
	 */
	private function resolve_sheet_name( $pattern, array $submission ) {
		$pattern = trim( (string) $pattern );
		if ( '' === $pattern || false === stripos( $pattern, '{' ) ) {
			return $pattern;
		}

		$form_title = isset( $submission['form_title'] ) ? trim( (string) $submission['form_title'] ) : '';
		$form_id    = isset( $submission['form_id'] ) ? trim( (string) $submission['form_id'] ) : '';

		$name = str_ireplace(
			array( '{form_title}', '{form_id}' ),
			array( $form_title, $form_id ),
			$pattern
		);

		// Any other {placeholder} is not supported in a tab name.
		$name = preg_replace( '/\{[a-z_]+\}/i', '', $name );

		// Google does not allow these characters in tab names.
		$name = str_replace( array( ':', '\\', '/', '?', '*', '[', ']' ), '-', (string) $name );
		$name = trim( preg_replace( '/\s+/', ' ', (string) $name ) );

		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, 100 );
		} else {
			$name = substr( $name, 0, 100 );
		}
		$name = trim( $name );

		if ( '' === $name || ! preg_match( '/[\p{L}\p{N}]/u', $name ) ) {
			$name = '' !== $form_id ? 'Form ' . $form_id : 'Form';
		}

		return $name;
	}

	/**
	 * Build the ordered column headers and row values from a rule and submission.
	 *
	 * @param array $rule       Rule settings.
	 * @param array $submission Normalized submission.
	 * @return array{headers:array,values:array}
	 */
	private function build_columns( array $rule, array $submission ) {
		$fields  = isset( $submission['fields'] ) && is_array( $submission['fields'] ) ? $submission['fields'] : array();
		$headers = array();
		$values  = array();
		$mapping = isset( $rule['mapping'] ) && is_array( $rule['mapping'] ) ? $rule['mapping'] : array();

		// Automatic columns.
		if ( ! empty( $rule['include_timestamp'] ) ) {
			$headers[] = 'Submitted At';
			$values[]  = isset( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : gmdate( 'c' );
		}
		if ( ! empty( $rule['include_page_url'] ) ) {
			$headers[] = 'Page URL';
			$values[]  = isset( $submission['page_url'] ) ? (string) $submission['page_url'] : '';
		}
		if ( ! empty( $rule['include_form_source'] ) ) {
			$headers[] = 'Form Source';
			$provider  = isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '';
			$source    = isset( $submission['form_title'] ) && '' !== $submission['form_title'] ? $submission['form_title'] : $provider;
			$values[]  = trim( (string) $source . ' (' . ( isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '' ) . ')' );
		}

		$added = 0;
		foreach ( $mapping as $map ) {
			if ( ! is_array( $map ) || empty( $map['target'] ) ) {
				continue;
			}
			$source = isset( $map['source'] ) ? trim( (string) $map['source'] ) : '';
			if ( '' === $source ) {
				continue;
			}
			$headers[] = trim( (string) $map['target'] );
			$values[]  = $this->resolve_value( $source, $fields, $submission );
			$added++;
		}

		// No mapping configured: send every field in its own column.
		// Use the form field label as the header when the provider gives one.
		if ( 0 === $added ) {
			$labels = isset( $submission['field_labels'] ) && is_array( $submission['field_labels'] ) ? $submission['field_labels'] : array();
			foreach ( $fields as $key => $value ) {
				$key    = trim( (string) $key );
				$header = isset( $labels[ $key ] ) && '' !== trim( (string) $labels[ $key ] ) ? trim( (string) $labels[ $key ] ) : $key;
				// Two fields can share a label. Keep the second one separate.
				if ( in_array( $header, $headers, true ) ) {
					$header = $header . ' (' . $key . ')';
				}
				$headers[] = $header;
				$values[]  = (string) $value;
			}
		}

		// Optional AI summary column. A failure never stops the row; the cell stays empty.
		if ( ! empty( $rule['include_ai_summary'] ) ) {
			$summary = '';
			if ( WPSUS_AI::is_ready() ) {
				$result = WPSUS_AI::summarize( $fields, isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '' );
				if ( ! is_wp_error( $result ) ) {
					$summary = (string) $result;
				}
			}
			$headers[] = 'AI Summary';
			$values[]  = $summary;
		}

		return array(
			'headers' => $headers,
			'values'  => $values,
		);
	}

	/**
	 * Resolve one mapped value. Supports {placeholders} and field keys.
	 *
	 * @param string $source     Field key or {placeholder}.
	 * @param array  $fields     Submission fields.
	 * @param array  $submission Normalized submission.
	 * @return string
	 */
	private function resolve_value( $source, array $fields, array $submission ) {
		if ( preg_match( '/^\{([a-z_]+)\}$/', $source, $matches ) ) {
			switch ( $matches[1] ) {
				case 'timestamp':
					return isset( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : '';
				case 'page_url':
					return isset( $submission['page_url'] ) ? (string) $submission['page_url'] : '';
				case 'form_title':
					return isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '';
				case 'form_provider':
					return isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '';
				case 'form_id':
					return isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '';
				case 'site_url':
					return home_url( '/' );
				default:
					return '';
			}
		}

		if ( array_key_exists( $source, $fields ) ) {
			return (string) $fields[ $source ];
		}

		return '';
	}
}
