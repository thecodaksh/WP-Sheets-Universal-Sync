<?php
/**
 * Google Sheets connection layer.
 *
 * Supports three modes:
 * 1. Apps Script Web App webhook URL (JSON POST).
 * 2. Google Sheets API v4 with a Service Account JSON key (JWT OAuth flow).
 * 3. Google Sheets API v4 with a Google account (OAuth 2.0 refresh token).
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Google_Sheets {

	const SHEETS_SCOPE      = 'https://www.googleapis.com/auth/spreadsheets';
	const DRIVE_SCOPE       = 'https://www.googleapis.com/auth/drive.metadata.readonly';
	const TOKEN_TRANSIENT   = 'wpsus_sa_token_';
	const HEADER_TRANSIENT  = 'wpsus_headers_';
	const HEADER_TTL        = 600;
	const DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';
	const PREVIEW_ROWS      = 500;

	/**
	 * Check whether a URL is a valid Google Apps Script web app URL.
	 *
	 * Only https://script.google.com/macros/s/<deployment>/exec is allowed.
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	public static function is_valid_webhook_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return false;
		}
		if ( ! preg_match( '#^https://script\.google\.com/macros/s/[A-Za-z0-9_-]+/exec$#', $url ) ) {
			return false;
		}
		return (bool) wp_http_validate_url( $url );
	}

	/**
	 * Whether a spreadsheet cell needs a leading apostrophe to stay text.
	 * Covers formula characters after leading spaces or control characters,
	 * and cells that start with tab, line feed, or carriage return.
	 *
	 * @param mixed $value Cell value.
	 * @return bool
	 */
	public static function needs_formula_escape( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( '' === $value ) {
			return false;
		}
		return (bool) preg_match( '/^(?:[\s\x00-\x1F]*[=+\-@]|[\t\r\n])/', $value );
	}

	/**
	 * Stop form data from becoming a formula in the sheet.
	 * Apps Script appendRow() and setValues() can parse formula-like text.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private static function escape_formula_value( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( self::needs_formula_escape( $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Append one row to a sheet using the configured connection mode.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID or URL fragment.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $values         Ordered row values.
	 * @param array  $extra          Optional metadata (form_provider, form_title, form_id).
	 * @param bool   $create_missing Create the tab when it does not exist (API modes).
	 * @return true|WP_Error
	 */
	public function append_row( $spreadsheet_id, $sheet_name, array $values, array $extra = array(), $create_missing = false ) {
		$settings = WPSUS_Settings::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';

		if ( 'service_account' === $mode || 'oauth' === $mode ) {
			return $this->append_row_api( $spreadsheet_id, $sheet_name, $values, (bool) $create_missing );
		}

		return $this->append_row_webhook( $spreadsheet_id, $sheet_name, $values, $extra );
	}

	/**
	 * Append one row and keep row 1 headers in sync with the form field headers.
	 *
	 * API modes (OAuth or Service Account): read row 1, add missing headers at the end,
	 * and place each value under the column with the same header.
	 * Webhook mode: append the values only. Apps Script cannot read row 1.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $headers        Column headers, in order.
	 * @param array  $values         Values that match the headers.
	 * @param array  $extra          Optional metadata for webhook mode.
	 * @param bool   $create_missing Create the tab when it does not exist (API modes).
	 * @return true|WP_Error
	 */
	public function append_aligned_row( $spreadsheet_id, $sheet_name, array $headers, array $values, array $extra = array(), $create_missing = false ) {
		$settings = WPSUS_Settings::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';

		if ( 'service_account' !== $mode && 'oauth' !== $mode ) {
			return $this->append_row_webhook( $spreadsheet_id, $sheet_name, $values, $extra );
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		if ( '' === $spreadsheet_id || '' === $sheet_name ) {
			return new WP_Error( 'wpsus_missing_target', __( 'Spreadsheet ID and Sheet name are required.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			return new WP_Error( 'wpsus_bad_spreadsheet_id', __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) );
		}

		$headers = array_values( array_map( 'strval', $headers ) );
		$values  = array_values( $values );

		if ( $create_missing ) {
			$ensured = $this->ensure_sheet( $spreadsheet_id, $sheet_name );
			if ( is_wp_error( $ensured ) ) {
				return $ensured;
			}
		}

		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = $this->aligned_append_step( $token, $spreadsheet_id, $sheet_name, $headers, $values );

		// On expired token, force a token refresh and retry once.
		if ( is_wp_error( $result ) && 'wpsus_api_unauthorized' === $result->get_error_code() ) {
			$token = $this->get_access_token( true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$result = $this->aligned_append_step( $token, $spreadsheet_id, $sheet_name, $headers, $values );
		}

		return $result;
	}

	/**
	 * Read row 1, write missing headers, then append the aligned row.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $headers        Column headers.
	 * @param array  $values         Values that match the headers.
	 * @return true|WP_Error
	 */
	private function aligned_append_step( $token, $spreadsheet_id, $sheet_name, array $headers, array $values ) {
		$row_map = array();
		foreach ( $headers as $i => $header ) {
			$key = $this->normalize_header( $header );
			if ( '' === $key || array_key_exists( $key, $row_map ) ) {
				continue;
			}
			$row_map[ $key ] = isset( $values[ $i ] ) && is_scalar( $values[ $i ] ) ? (string) $values[ $i ] : '';
		}

		$existing = $this->get_header_row( $token, $spreadsheet_id, $sheet_name, true );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$final_headers = $existing;
		$known_keys    = array();
		foreach ( $final_headers as $header ) {
			$known_keys[ $this->normalize_header( $header ) ] = true;
		}

		$headers_changed = false;
		foreach ( $headers as $header ) {
			$header = trim( (string) $header );
			if ( '' === $header ) {
				continue;
			}
			$key = $this->normalize_header( $header );
			if ( isset( $known_keys[ $key ] ) ) {
				continue;
			}
			$final_headers[]       = $header;
			$known_keys[ $key ]    = true;
			$headers_changed       = true;
		}

		if ( $headers_changed && ! empty( $final_headers ) ) {
			$written = $this->write_header_row( $token, $spreadsheet_id, $sheet_name, $final_headers );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
			set_transient( self::header_cache_key( $spreadsheet_id, $sheet_name ), array_values( $final_headers ), self::HEADER_TTL );
		}

		$row = array();
		foreach ( $final_headers as $header ) {
			$key   = $this->normalize_header( $header );
			$row[] = ( '' !== $key && isset( $row_map[ $key ] ) ) ? $row_map[ $key ] : '';
		}

		return $this->send_append_request( $token, $spreadsheet_id, $sheet_name, $row );
	}

	/**
	 * Cache key for the row 1 headers of one tab.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return string
	 */
	private static function header_cache_key( $spreadsheet_id, $sheet_name ) {
		return self::HEADER_TRANSIENT . md5( strtolower( trim( (string) $spreadsheet_id ) ) . '|' . trim( (string) $sheet_name ) );
	}

	/**
	 * Remove the cached row 1 headers of one tab.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return void
	 */
	public static function forget_header_cache( $spreadsheet_id, $sheet_name ) {
		delete_transient( self::header_cache_key( $spreadsheet_id, $sheet_name ) );
	}

	/**
	 * Add a row, or update the row that already has the same key in the lookup column.
	 *
	 * API modes only. The lookup column header is added to row 1 when missing.
	 * A retried submission finds its first row by the row key and updates it,
	 * so the same submission never appends twice.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $headers        Column headers that match the values.
	 * @param array  $values         Values that match the headers.
	 * @param string $row_key        Unique row key value for this submission.
	 * @param string $lookup_column  Header name of the lookup column.
	 * @param bool   $create_missing Create the tab when it does not exist.
	 * @return array{action:string,row?:int}|WP_Error
	 */
	public function upsert_aligned_row( $spreadsheet_id, $sheet_name, array $headers, array $values, $row_key, $lookup_column, $create_missing = false ) {
		return $this->sync_lookup_row( $spreadsheet_id, $sheet_name, $headers, $values, $row_key, $lookup_column, $create_missing, false );
	}

	/**
	 * Update the row with the same key in the lookup column. Never appends.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param string $lookup_column  Header name of the lookup column.
	 * @param string $row_key        Unique row key value for this submission.
	 * @param array  $headers        Column headers that match the values.
	 * @param array  $values         Values that match the headers.
	 * @return array{action:string,row?:int}|WP_Error action is "updated" or "not_found".
	 */
	public function update_row_by_key( $spreadsheet_id, $sheet_name, $lookup_column, $row_key, array $headers, array $values ) {
		return $this->sync_lookup_row( $spreadsheet_id, $sheet_name, $headers, $values, $row_key, $lookup_column, false, true );
	}

	/**
	 * Delete the row with the same key in the lookup column.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param string $lookup_column  Header name of the lookup column.
	 * @param string $row_key        Unique row key value.
	 * @return array{action:string,row?:int}|WP_Error action is "deleted" or "not_found".
	 */
	public function delete_row_by_key( $spreadsheet_id, $sheet_name, $lookup_column, $row_key ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$lookup_column = trim( (string) $lookup_column );
		$row_key       = trim( (string) $row_key );
		if ( '' === $lookup_column || '' === $row_key ) {
			return new WP_Error( 'wpsus_missing_lookup', __( 'Row delete needs a lookup column name and a row key.', 'wp-sheets-universal-sync' ) );
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		return $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name, $lookup_column, $row_key ) {
				$tab_values = $this->fetch_tab_values( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $tab_values ) ) {
					return $tab_values;
				}

				$found = $this->locate_lookup_row( $tab_values, $lookup_column, $row_key );
				if ( null === $found['row'] ) {
					return array( 'action' => 'not_found' );
				}

				$row_number = (int) $found['row'];
				$sheet_id   = $this->get_sheet_id( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $sheet_id ) ) {
					return $sheet_id;
				}

				$url  = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . ':batchUpdate';
				$body = array(
					'requests' => array(
						array(
							'deleteDimension' => array(
								'range' => array(
									'sheetId'    => (int) $sheet_id,
									'dimension'  => 'ROWS',
									'startIndex' => $row_number - 1,
									'endIndex'   => $row_number,
								),
							),
						),
					),
				);

				$deleted = $this->sheets_request( $token, 'POST', $url, $body );
				if ( is_wp_error( $deleted ) ) {
					return $deleted;
				}

				return array(
					'action' => 'deleted',
					'row'    => $row_number,
				);
			}
		);
	}

	/**
	 * Shared lookup-row flow for upsert and update-only.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $headers        Incoming column headers.
	 * @param array  $values         Incoming values.
	 * @param string $row_key        Row key value.
	 * @param string $lookup_column  Lookup column header.
	 * @param bool   $create_missing Create missing tab (upsert only).
	 * @param bool   $update_only    Do not append when no row matches.
	 * @return array{action:string,row?:int}|WP_Error
	 */
	private function sync_lookup_row( $spreadsheet_id, $sheet_name, array $headers, array $values, $row_key, $lookup_column, $create_missing, $update_only ) {
		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );
		$lookup_column  = trim( (string) $lookup_column );
		$row_key        = trim( (string) $row_key );

		if ( '' === $spreadsheet_id || '' === $sheet_name ) {
			return new WP_Error( 'wpsus_missing_target', __( 'Spreadsheet ID and Sheet name are required.', 'wp-sheets-universal-sync' ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			return new WP_Error( 'wpsus_bad_spreadsheet_id', __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) );
		}
		if ( '' === $lookup_column || '' === $row_key ) {
			return new WP_Error( 'wpsus_missing_lookup', __( 'Row update mode needs a lookup column name and a row key.', 'wp-sheets-universal-sync' ) );
		}

		if ( $create_missing && ! $update_only ) {
			$ensured = $this->ensure_sheet( $spreadsheet_id, $sheet_name );
			if ( is_wp_error( $ensured ) ) {
				return $ensured;
			}
		}

		$headers = array_values( array_map( 'strval', $headers ) );
		$values  = array_values( $values );

		return $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name, $headers, $values, $row_key, $lookup_column, $update_only ) {
				$tab_values = $this->fetch_tab_values( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $tab_values ) ) {
					return $tab_values;
				}

				$existing = isset( $tab_values[0] ) && is_array( $tab_values[0] ) ? $tab_values[0] : array();
				$final    = array();
				$known    = array();
				foreach ( $existing as $header ) {
					$header = trim( (string) $header );
					$final[] = $header;
					if ( '' !== $header ) {
						$known[ $this->normalize_header( $header ) ] = true;
					}
				}

				$changed = false;
				foreach ( $headers as $header ) {
					$header = trim( (string) $header );
					if ( '' === $header ) {
						continue;
					}
					$key = $this->normalize_header( $header );
					if ( isset( $known[ $key ] ) ) {
						continue;
					}
					$final[]          = $header;
					$known[ $key ]    = true;
					$changed          = true;
				}
				$lookup_key = $this->normalize_header( $lookup_column );
				if ( ! isset( $known[ $lookup_key ] ) ) {
					$final[]            = $lookup_column;
					$known[ $lookup_key ] = true;
					$changed            = true;
				}

				$row_map = array();
				foreach ( $headers as $i => $header ) {
					$key = $this->normalize_header( $header );
					if ( '' === $key || array_key_exists( $key, $row_map ) ) {
						continue;
					}
					$row_map[ $key ] = isset( $values[ $i ] ) && is_scalar( $values[ $i ] ) ? (string) $values[ $i ] : '';
				}
				// The lookup column always holds the row key.
				$row_map[ $lookup_key ] = $row_key;

				$row = array();
				foreach ( $final as $header ) {
					$key   = $this->normalize_header( $header );
					$row[] = ( '' !== $key && isset( $row_map[ $key ] ) ) ? $row_map[ $key ] : '';
				}

				$found = $this->locate_lookup_row( $tab_values, $lookup_column, $row_key );

				// Update-only must not change row 1 when the row does not exist.
				if ( $update_only && null === $found['row'] ) {
					return array( 'action' => 'not_found' );
				}

				if ( $changed ) {
					$written = $this->write_header_row( $token, $spreadsheet_id, $sheet_name, $final );
					if ( is_wp_error( $written ) ) {
						return $written;
					}
					set_transient( self::header_cache_key( $spreadsheet_id, $sheet_name ), array_values( $final ), self::HEADER_TTL );
				}

				if ( null !== $found['row'] ) {
					$row_number = (int) $found['row'];
					$updated    = $this->write_row_at( $token, $spreadsheet_id, $sheet_name, $row_number, $row );
					if ( is_wp_error( $updated ) ) {
						return $updated;
					}
					return array(
						'action' => 'updated',
						'row'    => $row_number,
					);
				}

				if ( $update_only ) {
					return array( 'action' => 'not_found' );
				}

				$appended = $this->send_append_request( $token, $spreadsheet_id, $sheet_name, $row );
				if ( is_wp_error( $appended ) ) {
					return $appended;
				}

				return array( 'action' => 'appended' );
			}
		);
	}

	/**
	 * Read all used values of one tab (A1:ZZ).
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return array|WP_Error List of rows.
	 */
	private function fetch_tab_values( $token, $spreadsheet_id, $sheet_name ) {
		$safe_tab = str_replace( "'", "''", $sheet_name );
		$range    = "'" . $safe_tab . "'!A1:ZZ";
		$url      = 'https://sheets.googleapis.com/v4/spreadsheets/'
			. rawurlencode( $spreadsheet_id )
			. '/values/'
			. rawurlencode( $range );

		$data = $this->sheets_request( $token, 'GET', $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$rows = ( isset( $data['values'] ) && is_array( $data['values'] ) ) ? $data['values'] : array();
		$out  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cells = array();
			foreach ( $row as $cell ) {
				$cells[] = is_scalar( $cell ) ? trim( (string) $cell ) : '';
			}
			$out[] = $cells;
		}
		return $out;
	}

	/**
	 * Find the header column and the row (1-based sheet row) of one row key.
	 *
	 * @param array  $tab_values    Rows from fetch_tab_values().
	 * @param string $lookup_column Lookup column header.
	 * @param string $row_key       Row key value.
	 * @return array{column:?int,row:?int}
	 */
	private function locate_lookup_row( array $tab_values, $lookup_column, $row_key ) {
		$wanted = $this->normalize_header( $lookup_column );
		$column = null;
		$header = isset( $tab_values[0] ) && is_array( $tab_values[0] ) ? $tab_values[0] : array();
		foreach ( $header as $index => $name ) {
			if ( $this->normalize_header( $name ) === $wanted ) {
				$column = (int) $index;
				break;
			}
		}
		if ( null === $column ) {
			return array( 'column' => null, 'row' => null );
		}

		$key = trim( (string) $row_key );
		$count = count( $tab_values );
		for ( $i = 1; $i < $count; $i++ ) {
			$cell = isset( $tab_values[ $i ][ $column ] ) ? trim( (string) $tab_values[ $i ][ $column ] ) : '';
			if ( '' !== $key && $cell === $key ) {
				return array( 'column' => $column, 'row' => $i + 1 );
			}
		}

		return array( 'column' => $column, 'row' => null );
	}

	/**
	 * Replace the full row at a 1-based sheet row number.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param int    $row_number     1-based sheet row number.
	 * @param array  $values         Row values.
	 * @return true|WP_Error
	 */
	private function write_row_at( $token, $spreadsheet_id, $sheet_name, $row_number, array $values ) {
		$safe_tab = str_replace( "'", "''", $sheet_name );
		$range    = "'" . $safe_tab . "'!A" . absint( $row_number );
		$url      = 'https://sheets.googleapis.com/v4/spreadsheets/'
			. rawurlencode( $spreadsheet_id )
			. '/values/'
			. rawurlencode( $range )
			. '?valueInputOption=RAW';

		$row_values = array_map(
			static function ( $value ) {
				return is_scalar( $value ) ? (string) $value : '';
			},
			array_values( $values )
		);

		$result = $this->sheets_request( $token, 'PUT', $url, array( 'values' => array( $row_values ) ) );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Lower-case header text for matching.
	 *
	 * @param string $header Header text.
	 * @return string
	 */
	private function normalize_header( $header ) {
		return strtolower( trim( (string) $header ) );
	}

	/**
	 * Read row 1 (A1:ZZ1) of a tab.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param bool   $use_cache      Use the short-lived header cache (for sync writes).
	 * @return array|WP_Error
	 */
	private function get_header_row( $token, $spreadsheet_id, $sheet_name, $use_cache = false ) {
		if ( $use_cache ) {
			$cached = get_transient( self::header_cache_key( $spreadsheet_id, $sheet_name ) );
			if ( is_array( $cached ) ) {
				return array_values( array_map( 'strval', $cached ) );
			}
		}

		$safe_tab = str_replace( "'", "''", $sheet_name );
		$range    = "'" . $safe_tab . "'!A1:ZZ1";
		$url      = 'https://sheets.googleapis.com/v4/spreadsheets/'
			. rawurlencode( $spreadsheet_id )
			. '/values/'
			. rawurlencode( $range );

		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 25,
				'sslverify' => true,
				'headers'   => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_sheets_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code ) {
			return new WP_Error( 'wpsus_api_unauthorized', __( 'Google access token was rejected.', 'wp-sheets-universal-sync' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			return $this->sheets_api_error( $code, $body );
		}

		$decoded = json_decode( $body, true );
		$first   = ( is_array( $decoded ) && ! empty( $decoded['values'][0] ) && is_array( $decoded['values'][0] ) ) ? $decoded['values'][0] : array();
		$row     = array();
		foreach ( $first as $cell ) {
			$row[] = is_scalar( $cell ) ? trim( (string) $cell ) : '';
		}
		while ( ! empty( $row ) && '' === $row[ count( $row ) - 1 ] ) {
			array_pop( $row );
		}

		if ( $use_cache ) {
			set_transient( self::header_cache_key( $spreadsheet_id, $sheet_name ), $row, self::HEADER_TTL );
		}

		return $row;
	}

	/**
	 * Write the full header row into row 1.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $headers        Header texts.
	 * @return true|WP_Error
	 */
	private function write_header_row( $token, $spreadsheet_id, $sheet_name, array $headers ) {
		$safe_tab = str_replace( "'", "''", $sheet_name );
		$range    = "'" . $safe_tab . "'!A1";
		$url      = 'https://sheets.googleapis.com/v4/spreadsheets/'
			. rawurlencode( $spreadsheet_id )
			. '/values/'
			. rawurlencode( $range )
			. '?valueInputOption=RAW';

		$header_values = array_map(
			static function ( $value ) {
				return is_scalar( $value ) ? (string) $value : '';
			},
			array_values( $headers )
		);

		$response = wp_remote_request(
			$url,
			array(
				'method'    => 'PUT',
				'timeout'   => 25,
				'sslverify' => true,
				'headers'   => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'      => wp_json_encode( array( 'values' => array( $header_values ) ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_sheets_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code ) {
			return new WP_Error( 'wpsus_api_unauthorized', __( 'Google access token was rejected.', 'wp-sheets-universal-sync' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			return $this->sheets_api_error( $code, $body );
		}

		return true;
	}

	/**
	 * Build a WP_Error from a Google Sheets API error reply.
	 *
	 * Rate-limit (429) and server (5xx) errors get their own code so callers can
	 * tell the user the row will be retried.
	 *
	 * @param int    $code HTTP status code.
	 * @param string $body Response body.
	 * @return WP_Error
	 */
	private function sheets_api_error( $code, $body ) {
		$decoded = json_decode( $body, true );
		$message = is_array( $decoded ) && isset( $decoded['error']['message'] ) ? (string) $decoded['error']['message'] : substr( wp_strip_all_tags( $body ), 0, 300 );

		if ( 429 === (int) $code || (int) $code >= 500 || ( 403 === (int) $code && preg_match( '/(rateLimitExceeded|userRateLimitExceeded|quotaExceeded)/i', $body ) ) ) {
			/* translators: 1: HTTP status code, 2: Google API error message. */
			return new WP_Error( 'wpsus_api_busy', sprintf( __( 'Google Sheets API is busy or the quota is reached (HTTP %1$d: %2$s).', 'wp-sheets-universal-sync' ), $code, $message ) );
		}

		/* translators: 1: HTTP status code, 2: Google API error message. */
		return new WP_Error( 'wpsus_sheets_api', sprintf( __( 'Google Sheets API returned HTTP %1$d: %2$s', 'wp-sheets-universal-sync' ), $code, $message ) );
	}

	/**
	 * Create a new Google Spreadsheet with one tab.
	 *
	 * Only the OAuth mode can do this. In Service Account mode the new file belongs
	 * to the service account and the user cannot open it in Google Drive.
	 *
	 * @param string $title      Spreadsheet title.
	 * @param string $sheet_name First tab name.
	 * @return array|WP_Error
	 */
	public function create_spreadsheet( $title, $sheet_name ) {
		$settings = WPSUS_Settings::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';

		if ( 'oauth' !== $mode ) {
			return new WP_Error( 'wpsus_create_needs_oauth', __( 'Creating a new spreadsheet needs the Google account (OAuth 2.0) connection. In Service Account mode the new file belongs to the service account and you cannot open it. Connect your Google account first.', 'wp-sheets-universal-sync' ) );
		}

		$title      = trim( sanitize_text_field( (string) $title ) );
		$sheet_name = trim( sanitize_text_field( (string) $sheet_name ) );

		if ( '' === $title ) {
			return new WP_Error( 'wpsus_missing_title', __( 'Enter a name for the new spreadsheet.', 'wp-sheets-universal-sync' ) );
		}
		if ( '' === $sheet_name ) {
			$sheet_name = 'Sheet1';
		}
		if ( strlen( $title ) > 200 ) {
			return new WP_Error( 'wpsus_long_title', __( 'The spreadsheet name is too long. Use 200 characters or fewer.', 'wp-sheets-universal-sync' ) );
		}
		if ( strlen( $sheet_name ) > 100 ) {
			return new WP_Error( 'wpsus_long_sheet_name', __( 'The tab name is too long. Use 100 characters or fewer.', 'wp-sheets-universal-sync' ) );
		}

		$url  = 'https://sheets.googleapis.com/v4/spreadsheets';
		$body = array(
			'properties' => array( 'title' => $title ),
			'sheets'     => array(
				array( 'properties' => array( 'title' => $sheet_name ) ),
			),
		);

		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = $this->sheets_request( $token, 'POST', $url, $body );

		if ( is_wp_error( $result ) && 'wpsus_api_unauthorized' === $result->get_error_code() ) {
			$token = $this->get_access_token( true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$result = $this->sheets_request( $token, 'POST', $url, $body );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( empty( $result['spreadsheetId'] ) ) {
			return new WP_Error( 'wpsus_create_failed', __( 'Google did not return the new spreadsheet. Try again.', 'wp-sheets-universal-sync' ) );
		}

		return array(
			'spreadsheet_id'  => (string) $result['spreadsheetId'],
			'spreadsheet_url' => isset( $result['spreadsheetUrl'] ) ? (string) $result['spreadsheetUrl'] : 'https://docs.google.com/spreadsheets/d/' . (string) $result['spreadsheetId'] . '/edit',
			'sheet_name'      => $sheet_name,
		);
	}

	/**
	 * Add a new tab to an existing spreadsheet.
	 *
	 * Works with OAuth and Service Account modes when the account can edit the sheet.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     New tab name.
	 * @return array|WP_Error
	 */
	public function add_sheet( $spreadsheet_id, $sheet_name ) {
		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( sanitize_text_field( (string) $sheet_name ) );

		if ( '' === $spreadsheet_id || '' === $sheet_name ) {
			return new WP_Error( 'wpsus_missing_target', __( 'Enter the Spreadsheet ID and the new tab name.', 'wp-sheets-universal-sync' ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			return new WP_Error( 'wpsus_bad_spreadsheet_id', __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) );
		}
		if ( strlen( $sheet_name ) > 100 ) {
			return new WP_Error( 'wpsus_long_sheet_name', __( 'The tab name is too long. Use 100 characters or fewer.', 'wp-sheets-universal-sync' ) );
		}

		$base = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id );
		$url  = $base . '?fields=spreadsheetUrl,sheets.properties.title';

		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$info = $this->sheets_request( $token, 'GET', $url );
		if ( is_wp_error( $info ) && 'wpsus_api_unauthorized' === $info->get_error_code() ) {
			$token = $this->get_access_token( true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$info = $this->sheets_request( $token, 'GET', $url );
		}
		if ( is_wp_error( $info ) ) {
			return $info;
		}

		$sheet_url = isset( $info['spreadsheetUrl'] ) ? (string) $info['spreadsheetUrl'] : 'https://docs.google.com/spreadsheets/d/' . $spreadsheet_id . '/edit';
		$wanted    = strtolower( $sheet_name );

		if ( ! empty( $info['sheets'] ) && is_array( $info['sheets'] ) ) {
			foreach ( $info['sheets'] as $sheet ) {
				$title = isset( $sheet['properties']['title'] ) ? (string) $sheet['properties']['title'] : '';
				if ( strtolower( trim( $title ) ) === $wanted ) {
					return array(
						'spreadsheet_id'  => $spreadsheet_id,
						'spreadsheet_url' => $sheet_url,
						'sheet_name'      => $title,
						'already_exists'  => true,
					);
				}
			}
		}

		$result = $this->sheets_request(
			$token,
			'POST',
			$base . ':batchUpdate',
			array(
				'requests' => array(
					array( 'addSheet' => array( 'properties' => array( 'title' => $sheet_name ) ) ),
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'spreadsheet_id'  => $spreadsheet_id,
			'spreadsheet_url' => $sheet_url,
			'sheet_name'      => $sheet_name,
			'already_exists'  => false,
		);
	}

	/**
	 * Create a tab when it does not exist yet.
	 *
	 * Safe when the tab already exists. Safe when two requests try at the same time:
	 * an "already exists" error from Google is treated as success.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return true|WP_Error
	 */
	private function ensure_sheet( $spreadsheet_id, $sheet_name ) {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = $this->ensure_sheet_step( $token, $spreadsheet_id, $sheet_name );

		if ( is_wp_error( $result ) && 'wpsus_api_unauthorized' === $result->get_error_code() ) {
			$token = $this->get_access_token( true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$result = $this->ensure_sheet_step( $token, $spreadsheet_id, $sheet_name );
		}

		return $result;
	}

	/**
	 * Read the tab list and add the tab when it is missing.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return true|WP_Error
	 */
	private function ensure_sheet_step( $token, $spreadsheet_id, $sheet_name ) {
		$base = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id );
		$info = $this->sheets_request( $token, 'GET', $base . '?fields=' . rawurlencode( 'sheets.properties.title' ) );
		if ( is_wp_error( $info ) ) {
			return $info;
		}

		$wanted = strtolower( trim( (string) $sheet_name ) );
		if ( ! empty( $info['sheets'] ) && is_array( $info['sheets'] ) ) {
			foreach ( $info['sheets'] as $sheet ) {
				$title = isset( $sheet['properties']['title'] ) ? strtolower( trim( (string) $sheet['properties']['title'] ) ) : '';
				if ( $title === $wanted ) {
					return true;
				}
			}
		}

		$result = $this->sheets_request(
			$token,
			'POST',
			$base . ':batchUpdate',
			array(
				'requests' => array(
					array( 'addSheet' => array( 'properties' => array( 'title' => $sheet_name ) ) ),
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			// Another request may have created the same tab at the same time.
			if ( false !== stripos( $result->get_error_message(), 'already exists' ) ) {
				return true;
			}
			return $result;
		}

		return true;
	}

	/**
	 * Send one JSON request to the Google Sheets API.
	 *
	 * @param string     $token  OAuth access token.
	 * @param string     $method HTTP method.
	 * @param string     $url    Full URL.
	 * @param array|null $body   Optional JSON body.
	 * @return array|WP_Error Decoded reply.
	 */
	private function sheets_request( $token, $method, $url, $body = null ) {
		$args = array(
			'method'    => $method,
			'timeout'   => 25,
			'sslverify' => true,
			'headers'   => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_sheets_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code ) {
			return new WP_Error( 'wpsus_api_unauthorized', __( 'Google access token was rejected.', 'wp-sheets-universal-sync' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			return $this->sheets_api_error( $code, $raw );
		}

		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * List the header row (row 1) of a tab.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return array|WP_Error
	 */
	public function get_columns( $spreadsheet_id, $sheet_name ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		return $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name ) {
				return $this->get_header_row( $token, $spreadsheet_id, $sheet_name );
			}
		);
	}

	/**
	 * Add a new header column at the end of row 1.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param string $header         New column header.
	 * @return array|WP_Error New header list.
	 */
	public function add_column( $spreadsheet_id, $sheet_name, $header ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$header = trim( sanitize_text_field( (string) $header ) );
		if ( '' === $header ) {
			return new WP_Error( 'wpsus_missing_header', __( 'Enter a name for the new column.', 'wp-sheets-universal-sync' ) );
		}
		if ( strlen( $header ) > 100 ) {
			return new WP_Error( 'wpsus_long_header', __( 'The column name is too long. Use 100 characters or fewer.', 'wp-sheets-universal-sync' ) );
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		$result = $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name, $header ) {
				$headers = $this->get_header_row( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $headers ) ) {
					return $headers;
				}
				foreach ( $headers as $existing ) {
					if ( $this->normalize_header( $existing ) === $this->normalize_header( $header ) ) {
						/* translators: %s: column name. */
						return new WP_Error( 'wpsus_column_exists', sprintf( __( 'A column named "%s" already exists.', 'wp-sheets-universal-sync' ), $header ) );
					}
				}
				$written = $this->write_cell( $token, $spreadsheet_id, $sheet_name, $this->column_letter( count( $headers ) ) . '1', $header );
				if ( is_wp_error( $written ) ) {
					return $written;
				}
				$headers[] = $header;
				return $headers;
			}
		);

		if ( ! is_wp_error( $result ) ) {
			self::forget_header_cache( $spreadsheet_id, $sheet_name );
		}

		return $result;
	}

	/**
	 * Rename one header cell in row 1.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param int    $index          Zero-based column index.
	 * @param string $header         New column header.
	 * @return array|WP_Error New header list.
	 */
	public function rename_column( $spreadsheet_id, $sheet_name, $index, $header ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$index  = (int) $index;
		$header = trim( sanitize_text_field( (string) $header ) );
		if ( $index < 0 ) {
			return new WP_Error( 'wpsus_bad_index', __( 'Column index is not valid.', 'wp-sheets-universal-sync' ) );
		}
		if ( '' === $header ) {
			return new WP_Error( 'wpsus_missing_header', __( 'Enter a name for the column.', 'wp-sheets-universal-sync' ) );
		}
		if ( strlen( $header ) > 100 ) {
			return new WP_Error( 'wpsus_long_header', __( 'The column name is too long. Use 100 characters or fewer.', 'wp-sheets-universal-sync' ) );
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		$result = $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name, $index, $header ) {
				$headers = $this->get_header_row( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $headers ) ) {
					return $headers;
				}
				if ( ! isset( $headers[ $index ] ) ) {
					return new WP_Error( 'wpsus_column_missing', __( 'That column was not found. Load the columns again.', 'wp-sheets-universal-sync' ) );
				}
				foreach ( $headers as $i => $existing ) {
					if ( (int) $i !== $index && $this->normalize_header( $existing ) === $this->normalize_header( $header ) ) {
						/* translators: %s: column name. */
						return new WP_Error( 'wpsus_column_exists', sprintf( __( 'A column named "%s" already exists.', 'wp-sheets-universal-sync' ), $header ) );
					}
				}
				$written = $this->write_cell( $token, $spreadsheet_id, $sheet_name, $this->column_letter( $index ) . '1', $header );
				if ( is_wp_error( $written ) ) {
					return $written;
				}
				$headers[ $index ] = $header;
				return array_values( $headers );
			}
		);

		if ( ! is_wp_error( $result ) ) {
			self::forget_header_cache( $spreadsheet_id, $sheet_name );
		}

		return $result;
	}

	/**
	 * Delete one column and all of its data.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param int    $index          Zero-based column index.
	 * @return array|WP_Error New header list.
	 */
	public function delete_column( $spreadsheet_id, $sheet_name, $index ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$index = (int) $index;
		if ( $index < 0 ) {
			return new WP_Error( 'wpsus_bad_index', __( 'Column index is not valid.', 'wp-sheets-universal-sync' ) );
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		$result = $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name, $index ) {
				$headers = $this->get_header_row( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $headers ) ) {
					return $headers;
				}
				if ( ! isset( $headers[ $index ] ) ) {
					return new WP_Error( 'wpsus_column_missing', __( 'That column was not found. Load the columns again.', 'wp-sheets-universal-sync' ) );
				}
				$sheet_id = $this->get_sheet_id( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $sheet_id ) ) {
					return $sheet_id;
				}
				$result = $this->sheets_request(
					$token,
					'POST',
					'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . ':batchUpdate',
					array(
						'requests' => array(
							array(
								'deleteDimension' => array(
									'range' => array(
										'sheetId'    => $sheet_id,
										'dimension'  => 'COLUMNS',
										'startIndex' => $index,
										'endIndex'   => $index + 1,
									),
								),
							),
						),
					)
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				array_splice( $headers, $index, 1 );
				return array_values( $headers );
			}
		);

		if ( ! is_wp_error( $result ) ) {
			self::forget_header_cache( $spreadsheet_id, $sheet_name );
		}

		return $result;
	}

	/**
	 * Move one column left or right.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param int    $index          Zero-based column index.
	 * @param string $direction      up or down.
	 * @return array|WP_Error New header list.
	 */
	public function move_column( $spreadsheet_id, $sheet_name, $index, $direction ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$index     = (int) $index;
		$direction = 'up' === $direction ? 'up' : 'down';
		if ( $index < 0 ) {
			return new WP_Error( 'wpsus_bad_index', __( 'Column index is not valid.', 'wp-sheets-universal-sync' ) );
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		$result = $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name, $index, $direction ) {
				$headers = $this->get_header_row( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $headers ) ) {
					return $headers;
				}
				if ( ! isset( $headers[ $index ] ) ) {
					return new WP_Error( 'wpsus_column_missing', __( 'That column was not found. Load the columns again.', 'wp-sheets-universal-sync' ) );
				}
				$target = 'up' === $direction ? $index - 1 : $index + 1;
				if ( $target < 0 || $target >= count( $headers ) ) {
					return array_values( $headers );
				}
				$sheet_id = $this->get_sheet_id( $token, $spreadsheet_id, $sheet_name );
				if ( is_wp_error( $sheet_id ) ) {
					return $sheet_id;
				}
				$destination = 'up' === $direction ? $index - 1 : $index + 2;
				$result      = $this->sheets_request(
					$token,
					'POST',
					'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . ':batchUpdate',
					array(
						'requests' => array(
							array(
								'moveDimension' => array(
									'source'           => array(
										'sheetId'    => (int) $sheet_id,
										'dimension'  => 'COLUMNS',
										'startIndex' => $index,
										'endIndex'   => $index + 1,
									),
									'destinationIndex' => $destination,
								),
							),
						),
					)
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$moved = $headers[ $index ];
				array_splice( $headers, $index, 1 );
				array_splice( $headers, $target, 0, array( $moved ) );
				return array_values( $headers );
			}
		);

		if ( ! is_wp_error( $result ) ) {
			self::forget_header_cache( $spreadsheet_id, $sheet_name );
		}

		return $result;
	}

	/**
	 * Read the values of a tab, up to PREVIEW_ROWS rows.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return array|WP_Error { rows: string[][], truncated: bool }
	 */
	public function get_values( $spreadsheet_id, $sheet_name ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		return $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name ) {
				$safe_tab = str_replace( "'", "''", $sheet_name );
				$range    = "'" . $safe_tab . "'!A1:ZZ" . ( self::PREVIEW_ROWS + 1 );
				$url      = 'https://sheets.googleapis.com/v4/spreadsheets/'
					. rawurlencode( $spreadsheet_id )
					. '/values/'
					. rawurlencode( $range )
					. '?valueRenderOption=FORMATTED_VALUE&majorDimension=ROWS';

				$result = $this->sheets_request( $token, 'GET', $url );
				if ( is_wp_error( $result ) ) {
					return $result;
				}

				$rows = array();
				if ( ! empty( $result['values'] ) && is_array( $result['values'] ) ) {
					foreach ( $result['values'] as $raw_row ) {
						if ( ! is_array( $raw_row ) ) {
							continue;
						}
						$row = array();
						foreach ( $raw_row as $cell ) {
							$row[] = is_scalar( $cell ) ? (string) $cell : '';
						}
						while ( ! empty( $row ) && '' === $row[ count( $row ) - 1 ] ) {
							array_pop( $row );
						}
						if ( ! empty( $row ) ) {
							$rows[] = $row;
						}
					}
				}

				$truncated = count( $rows ) > self::PREVIEW_ROWS;
				if ( $truncated ) {
					$rows = array_slice( $rows, 0, self::PREVIEW_ROWS );
				}

				return array(
					'rows'      => $rows,
					'truncated' => $truncated,
				);
			}
		);
	}

	/**
	 * Clear the values in a tab. Keep row 1 when $keep_header is true.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param bool   $keep_header    Keep the header row (row 1).
	 * @return true|WP_Error
	 */
	public function clear_sheet( $spreadsheet_id, $sheet_name, $keep_header = true ) {
		$check = $this->validate_target( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );
		$keep_header    = (bool) $keep_header;

		$result = $this->run_with_token(
			function ( $token ) use ( $spreadsheet_id, $sheet_name, $keep_header ) {
				$safe_tab = str_replace( "'", "''", $sheet_name );
				$range    = "'" . $safe_tab . "'!" . ( $keep_header ? 'A2:ZZ' : 'A1:ZZ' );
				$url      = 'https://sheets.googleapis.com/v4/spreadsheets/'
					. rawurlencode( $spreadsheet_id )
					. '/values/'
					. rawurlencode( $range )
					. ':clear';

				$result = $this->sheets_request( $token, 'POST', $url );

				return is_wp_error( $result ) ? $result : true;
			}
		);

		if ( true === $result ) {
			self::forget_header_cache( $spreadsheet_id, $sheet_name );
		}

		return $result;
	}

	/**
	 * Check the Spreadsheet ID and tab name before an API call.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return true|WP_Error
	 */
	private function validate_target( $spreadsheet_id, $sheet_name ) {
		$settings = WPSUS_Settings::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';

		if ( 'service_account' !== $mode && 'oauth' !== $mode ) {
			return new WP_Error( 'wpsus_columns_need_api', __( 'Sheet tools need the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read or change the sheet.', 'wp-sheets-universal-sync' ) );
		}

		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		if ( '' === $spreadsheet_id || '' === $sheet_name ) {
			return new WP_Error( 'wpsus_missing_target', __( 'Spreadsheet ID and Sheet name are required.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			return new WP_Error( 'wpsus_bad_spreadsheet_id', __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) );
		}

		return true;
	}

	/**
	 * Run an API step with the saved token. Retry once after a token refresh.
	 *
	 * @param callable $callback Receives the access token.
	 * @return mixed
	 */
	private function run_with_token( $callback ) {
		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = $callback( $token );

		if ( is_wp_error( $result ) && 'wpsus_api_unauthorized' === $result->get_error_code() ) {
			$token = $this->get_access_token( true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$result = $callback( $token );
		}

		return $result;
	}

	/**
	 * Find the numeric sheetId of a tab by its name.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @return int|WP_Error
	 */
	private function get_sheet_id( $token, $spreadsheet_id, $sheet_name ) {
		$url  = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . '?fields=' . rawurlencode( 'sheets.properties(sheetId,title)' );
		$info = $this->sheets_request( $token, 'GET', $url );
		if ( is_wp_error( $info ) ) {
			return $info;
		}

		$wanted = strtolower( trim( (string) $sheet_name ) );
		if ( ! empty( $info['sheets'] ) && is_array( $info['sheets'] ) ) {
			foreach ( $info['sheets'] as $sheet ) {
				$title = isset( $sheet['properties']['title'] ) ? strtolower( trim( (string) $sheet['properties']['title'] ) ) : '';
				if ( $title === $wanted && isset( $sheet['properties']['sheetId'] ) ) {
					return (int) $sheet['properties']['sheetId'];
				}
			}
		}

		return new WP_Error( 'wpsus_tab_missing', __( 'The tab was not found in that spreadsheet. Check the Spreadsheet ID and tab name.', 'wp-sheets-universal-sync' ) );
	}

	/**
	 * Write one cell in row 1 of a tab.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param string $a1             Cell address, for example C1.
	 * @param string $value          Cell text.
	 * @return true|WP_Error
	 */
	private function write_cell( $token, $spreadsheet_id, $sheet_name, $a1, $value ) {
		$safe_tab = str_replace( "'", "''", $sheet_name );
		$range    = "'" . $safe_tab . "'!" . $a1;
		$url      = 'https://sheets.googleapis.com/v4/spreadsheets/'
			. rawurlencode( $spreadsheet_id )
			. '/values/'
			. rawurlencode( $range )
			. '?valueInputOption=RAW';

		$result = $this->sheets_request( $token, 'PUT', $url, array( 'values' => array( array( (string) $value ) ) ) );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Column letter for a zero-based column index. 0 = A, 25 = Z, 26 = AA.
	 *
	 * @param int $index Zero-based column index.
	 * @return string
	 */
	private function column_letter( $index ) {
		$index  = (int) $index;
		$letter = '';
		do {
			$letter = chr( 65 + ( $index % 26 ) ) . $letter;
			$index  = intdiv( $index, 26 ) - 1;
		} while ( $index >= 0 );
		return $letter;
	}

	/**
	 * Mode 1: POST the row as JSON to a Google Apps Script web app URL.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $values         Ordered row values.
	 * @param array  $extra          Optional metadata.
	 * @return true|WP_Error
	 */
	private function append_row_webhook( $spreadsheet_id, $sheet_name, array $values, array $extra ) {
		$settings = WPSUS_Settings::get_settings();
		$url      = isset( $settings['webhook_url'] ) ? trim( (string) $settings['webhook_url'] ) : '';

		if ( '' === $url ) {
			return new WP_Error( 'wpsus_no_webhook', __( 'Google Apps Script webhook URL is not configured.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! self::is_valid_webhook_url( $url ) ) {
			return new WP_Error( 'wpsus_bad_webhook', __( 'Google Apps Script webhook URL is not valid. It must start with https://script.google.com/macros/s/ and end with /exec.', 'wp-sheets-universal-sync' ) );
		}

		$secret = isset( $settings['webhook_secret'] ) ? trim( (string) $settings['webhook_secret'] ) : '';
		if ( '' === $secret ) {
			return new WP_Error( 'wpsus_no_webhook_secret', __( 'The Apps Script webhook shared secret is not configured. Save Settings to generate it, then paste it into the Apps Script SHARED_SECRET value.', 'wp-sheets-universal-sync' ) );
		}

		$payload = array(
			'spreadsheet_id' => (string) $spreadsheet_id,
			'sheet_name'     => (string) $sheet_name,
			'values'         => array_map( array( __CLASS__, 'escape_formula_value' ), array_values( $values ) ),
			'submitted_at'   => gmdate( 'c' ),
			'source'         => isset( $extra['form_title'] ) ? (string) $extra['form_title'] : '',
		);

		$body      = (string) wp_json_encode( $payload );
		$signature = hash_hmac( 'sha256', $body, $secret );

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'sslverify'   => true,
				'redirection' => 3,
				'headers'     => array(
					'Content-Type'      => 'application/json; charset=utf-8',
					'Accept'            => 'application/json',
					'X-WPSUS-Signature' => $signature,
				),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_webhook_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		$plain = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES, 'UTF-8' ) ) );

		if ( $code < 200 || $code >= 300 ) {
			if ( preg_match( '/(unable to open the file|DriveSorry|Page not found)/i', $plain ) ) {
				return new WP_Error( 'wpsus_webhook_open', __( 'Apps Script could not open the spreadsheet. Check three things: 1) The Spreadsheet ID is correct (it is the text in the sheet URL between /d/ and /edit). 2) The Google account that deployed the script can edit the sheet. If the sheet belongs to another account, share it with Editor access. 3) The tab name exists in that sheet, for example Sheet1. Then run the test again.', 'wp-sheets-universal-sync' ) );
			}
			if ( 401 === $code || 403 === $code ) {
				return new WP_Error( 'wpsus_webhook_access', __( 'Apps Script refused the request. Open the Apps Script deployment, set "Execute as: Me" and "Who has access: Anyone", deploy again, then paste the new URL that ends with /exec.', 'wp-sheets-universal-sync' ) );
			}
			/* translators: 1: HTTP status code, 2: response body snippet. */
			return new WP_Error( 'wpsus_webhook_status', sprintf( __( 'Apps Script returned HTTP %1$d: %2$s', 'wp-sheets-universal-sync' ), $code, substr( $plain, 0, 300 ) ) );
		}

		$decoded = json_decode( $body, true );

		// A web page instead of JSON means the deployment does not allow public access.
		if ( ! is_array( $decoded ) && preg_match( '/<(html|!doctype)/i', $body ) ) {
			return new WP_Error( 'wpsus_webhook_html', __( 'Apps Script returned a web page, not a JSON reply. Deploy the web app again with "Execute as: Me" and "Who has access: Anyone", then paste the URL that ends with /exec.', 'wp-sheets-universal-sync' ) );
		}

		// Apps Script returns JSON. Treat an explicit "success": false as an error.
		if ( is_array( $decoded ) && array_key_exists( 'success', $decoded ) && ! $decoded['success'] ) {
			$message = isset( $decoded['message'] ) ? (string) $decoded['message'] : __( 'Apps Script reported a failure.', 'wp-sheets-universal-sync' );
			return new WP_Error( 'wpsus_webhook_failed', $message );
		}

		return true;
	}

	/**
	 * Mode 2: Append one row with the Google Sheets API v4.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $values         Ordered row values.
	 * @param bool   $create_missing Create the tab when it does not exist.
	 * @return true|WP_Error
	 */
	private function append_row_api( $spreadsheet_id, $sheet_name, array $values, $create_missing = false ) {
		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		if ( '' === $spreadsheet_id || '' === $sheet_name ) {
			return new WP_Error( 'wpsus_missing_target', __( 'Spreadsheet ID and Sheet name are required.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			return new WP_Error( 'wpsus_bad_spreadsheet_id', __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) );
		}

		if ( $create_missing ) {
			$ensured = $this->ensure_sheet( $spreadsheet_id, $sheet_name );
			if ( is_wp_error( $ensured ) ) {
				return $ensured;
			}
		}

		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = $this->send_append_request( $token, $spreadsheet_id, $sheet_name, $values );

		// On expired token, force a token refresh and retry once.
		if ( is_wp_error( $result ) && 'wpsus_api_unauthorized' === $result->get_error_code() ) {
			$token = $this->get_access_token( true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$result = $this->send_append_request( $token, $spreadsheet_id, $sheet_name, $values );
		}

		return $result;
	}

	/**
	 * Send the actual sheets.values.append request.
	 *
	 * @param string $token          OAuth access token.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $values         Row values.
	 * @return true|WP_Error
	 */
	private function send_append_request( $token, $spreadsheet_id, $sheet_name, array $values ) {
		// Quote the tab name so tabs with spaces or special characters work.
		$safe_tab = str_replace( "'", "''", $sheet_name );
		$range    = "'" . $safe_tab . "'!A1";

		$url = 'https://sheets.googleapis.com/v4/spreadsheets/'
			. rawurlencode( $spreadsheet_id )
			. '/values/'
			. rawurlencode( $range )
			. ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS';

		$row_values = array_map(
			static function ( $value ) {
				return is_scalar( $value ) ? (string) $value : '';
			},
			array_values( $values )
		);

		$response = wp_remote_post(
			$url,
			array(
				'timeout'   => 25,
				'sslverify' => true,
				'headers'   => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'      => wp_json_encode( array( 'values' => array( $row_values ) ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_sheets_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code ) {
			return new WP_Error( 'wpsus_api_unauthorized', __( 'Google access token was rejected.', 'wp-sheets-universal-sync' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			return $this->sheets_api_error( $code, $body );
		}

		return true;
	}

	/**
	 * List the Google Sheets files that the connected account can open.
	 *
	 * @return array|WP_Error List of array{id:string,name:string}.
	 */
	public function list_spreadsheets() {
		$settings = WPSUS_Settings::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';

		if ( 'service_account' !== $mode && 'oauth' !== $mode ) {
			return new WP_Error( 'wpsus_list_needs_api', __( 'Listing your spreadsheets needs the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot list sheets. Type the Spreadsheet ID manually.', 'wp-sheets-universal-sync' ) );
		}

		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = $this->fetch_spreadsheets( $token );
		if ( is_wp_error( $result ) && 'wpsus_api_unauthorized' === $result->get_error_code() ) {
			$token = $this->get_access_token( true );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$result = $this->fetch_spreadsheets( $token );
		}

		return $result;
	}

	/**
	 * Read one page of spreadsheets from the Google Drive API.
	 *
	 * @param string $token OAuth access token.
	 * @return array|WP_Error
	 */
	private function fetch_spreadsheets( $token ) {
		$query = array(
			'q'                         => "mimeType='application/vnd.google-apps.spreadsheet' and trashed=false",
			'orderBy'                   => 'modifiedTime desc',
			'pageSize'                  => 50,
			'fields'                    => 'files(id,name)',
			'supportsAllDrives'         => 'true',
			'includeItemsFromAllDrives' => 'true',
		);
		$url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );

		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 20,
				'sslverify' => true,
				'headers'   => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_drive_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code ) {
			return new WP_Error( 'wpsus_api_unauthorized', __( 'Google access token was rejected.', 'wp-sheets-universal-sync' ) );
		}

		if ( $code < 200 || $code >= 300 ) {
			if ( false !== stripos( $raw, 'accessNotConfigured' ) || false !== stripos( $raw, 'has not been used in project' ) ) {
				return new WP_Error( 'wpsus_drive_disabled', __( 'The Google Drive API is not enabled in your Google Cloud project. Enable the Google Drive API and reload this page, or type the Spreadsheet ID manually.', 'wp-sheets-universal-sync' ) );
			}
			if ( 403 === $code && ( false !== stripos( $raw, 'insufficient' ) || false !== stripos( $raw, 'scope' ) ) ) {
				return new WP_Error( 'wpsus_drive_scope', __( 'The Google connection cannot list spreadsheets yet. Disconnect and reconnect your Google account in Settings, then reload this page, or type the Spreadsheet ID manually.', 'wp-sheets-universal-sync' ) );
			}
			$decoded = json_decode( $raw, true );
			$detail  = is_array( $decoded ) && isset( $decoded['error']['message'] ) ? (string) $decoded['error']['message'] : substr( wp_strip_all_tags( $raw ), 0, 300 );
			/* translators: 1: HTTP status code, 2: Google API error message. */
			return new WP_Error( 'wpsus_drive_api', sprintf( __( 'Google Drive API returned HTTP %1$d: %2$s', 'wp-sheets-universal-sync' ), $code, $detail ) );
		}

		$decoded = json_decode( $raw, true );
		$files   = ( is_array( $decoded ) && ! empty( $decoded['files'] ) && is_array( $decoded['files'] ) ) ? $decoded['files'] : array();
		$list    = array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || empty( $file['id'] ) ) {
				continue;
			}
			$id = (string) $file['id'];
			if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $id ) ) {
				continue;
			}
			$list[] = array(
				'id'   => $id,
				'name' => isset( $file['name'] ) && '' !== (string) $file['name'] ? (string) $file['name'] : $id,
			);
		}

		return $list;
	}

	/**
	 * List the tab names of one spreadsheet.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @return array|WP_Error List of tab names.
	 */
	public function list_tabs( $spreadsheet_id ) {
		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$settings       = WPSUS_Settings::get_settings();
		$mode           = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';

		if ( 'service_account' !== $mode && 'oauth' !== $mode ) {
			return new WP_Error( 'wpsus_list_needs_api', __( 'Listing tabs needs the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read tabs. Type the tab name manually.', 'wp-sheets-universal-sync' ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			return new WP_Error( 'wpsus_bad_spreadsheet_id', __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) );
		}

		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . '?fields=' . rawurlencode( 'sheets.properties.title' );

		return $this->run_with_token(
			function ( $token ) use ( $url ) {
				$info = $this->sheets_request( $token, 'GET', $url );
				if ( is_wp_error( $info ) ) {
					return $info;
				}
				$titles = array();
				if ( ! empty( $info['sheets'] ) && is_array( $info['sheets'] ) ) {
					foreach ( $info['sheets'] as $sheet ) {
						$title = isset( $sheet['properties']['title'] ) ? trim( (string) $sheet['properties']['title'] ) : '';
						if ( '' !== $title ) {
							$titles[] = $title;
						}
					}
				}
				return array_values( array_unique( $titles ) );
			}
		);
	}

	/**
	 * Get an OAuth2 access token. Uses the connected Google account in OAuth mode,
	 * or the service account JWT in Service Account mode.
	 *
	 * @param bool $force_refresh Skip cached token.
	 * @return string|WP_Error
	 */
	private function get_access_token( $force_refresh = false ) {
		$settings = WPSUS_Settings::get_settings();

		if ( 'oauth' === $settings['connection_mode'] ) {
			return WPSUS_Google_OAuth::get_access_token( $force_refresh );
		}

		$json     = isset( $settings['service_account_json'] ) ? trim( (string) $settings['service_account_json'] ) : '';

		if ( '' === $json ) {
			return new WP_Error( 'wpsus_no_credentials', __( 'Google Service Account JSON is not configured.', 'wp-sheets-universal-sync' ) );
		}

		$credentials = json_decode( $json, true );
		if ( ! is_array( $credentials ) || empty( $credentials['client_email'] ) || empty( $credentials['private_key'] ) ) {
			return new WP_Error( 'wpsus_bad_credentials', __( 'Service Account JSON is missing client_email or private_key.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'wpsus_no_openssl', __( 'PHP OpenSSL extension is required for the Service Account connection.', 'wp-sheets-universal-sync' ) );
		}

		$cache_key = self::TOKEN_TRANSIENT . md5( $json . '|' . self::SHEETS_SCOPE . '|' . self::DRIVE_SCOPE );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$token_uri = ! empty( $credentials['token_uri'] ) ? esc_url_raw( (string) $credentials['token_uri'] ) : self::DEFAULT_TOKEN_URI;
		$host      = wp_parse_url( $token_uri, PHP_URL_HOST );
		$allowed   = array( 'oauth2.googleapis.com', 'www.googleapis.com', 'accounts.google.com' );
		if ( 'https' !== wp_parse_url( $token_uri, PHP_URL_SCHEME ) || ! in_array( $host, $allowed, true ) ) {
			return new WP_Error( 'wpsus_bad_token_uri', __( 'Service Account JSON contains an unexpected token_uri.', 'wp-sheets-universal-sync' ) );
		}

		$now    = time();
		$header = array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		);
		$claims = array(
			'iss'   => (string) $credentials['client_email'],
			'scope' => self::SHEETS_SCOPE . ' ' . self::DRIVE_SCOPE,
			'aud'   => $token_uri,
			'iat'   => $now - 30,
			'exp'   => $now + 3600,
		);

		$encode = static function ( $data ) {
			return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT requires base64url encoding.
		};

		$unsigned  = $encode( wp_json_encode( $header ) ) . '.' . $encode( wp_json_encode( $claims ) );
		$signature = '';

		$signed = openssl_sign( $unsigned, $signature, (string) $credentials['private_key'], OPENSSL_ALGO_SHA256 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.openssl_public_encrypt -- RS256 JWT signature.
		if ( ! $signed ) {
			return new WP_Error( 'wpsus_jwt_sign', __( 'Could not sign the Google Service Account request.', 'wp-sheets-universal-sync' ) );
		}

		$jwt = $unsigned . '.' . $encode( $signature );

		$response = wp_remote_post(
			$token_uri,
			array(
				'timeout'   => 20,
				'sslverify' => true,
				'body'      => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_token_http', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$message = __( 'Google did not return an access token.', 'wp-sheets-universal-sync' );
			if ( is_array( $body ) ) {
				if ( ! empty( $body['error_description'] ) ) {
					$message = (string) $body['error_description'];
				} elseif ( ! empty( $body['error'] ) ) {
					$message = is_string( $body['error'] ) ? $body['error'] : wp_json_encode( $body['error'] );
				}
			}
			/* translators: 1: HTTP status code, 2: error message. */
			return new WP_Error( 'wpsus_token_failed', sprintf( __( 'Google token request failed (HTTP %1$d): %2$s', 'wp-sheets-universal-sync' ), $code, $message ) );
		}

		$expires = isset( $body['expires_in'] ) ? absint( $body['expires_in'] ) : 3600;
		$ttl     = max( 60, min( 3500, $expires - 60 ) );
		set_transient( $cache_key, (string) $body['access_token'], $ttl );

		return (string) $body['access_token'];
	}
}
