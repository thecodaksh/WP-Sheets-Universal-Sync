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
	const TOKEN_TRANSIENT   = 'wpsus_sa_token_';
	const DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';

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
		if ( ! preg_match( '#^https://script\.google\.com/macros/s/[A-Za-z0-9_-]+/exec(\?[^\s]*)?$#', $url ) ) {
			return false;
		}
		return (bool) wp_http_validate_url( $url );
	}

	/**
	 * Append one row to a sheet using the configured connection mode.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID or URL fragment.
	 * @param string $sheet_name     Sheet tab name.
	 * @param array  $values         Ordered row values.
	 * @param array  $extra          Optional metadata (form_provider, form_title, form_id).
	 * @return true|WP_Error
	 */
	public function append_row( $spreadsheet_id, $sheet_name, array $values, array $extra = array() ) {
		$settings = WPSUS_Settings::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';

		if ( 'service_account' === $mode || 'oauth' === $mode ) {
			return $this->append_row_api( $spreadsheet_id, $sheet_name, $values );
		}

		return $this->append_row_webhook( $spreadsheet_id, $sheet_name, $values, $extra );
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

		$payload = array(
			'spreadsheet_id' => (string) $spreadsheet_id,
			'sheet_name'     => (string) $sheet_name,
			'values'         => array_values( $values ),
			'submitted_at'   => gmdate( 'c' ),
			'source'         => isset( $extra['form_title'] ) ? (string) $extra['form_title'] : '',
		);

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'sslverify'   => true,
				'redirection' => 3,
				'headers'     => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode( $payload ),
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
	 * @return true|WP_Error
	 */
	private function append_row_api( $spreadsheet_id, $sheet_name, array $values ) {
		$spreadsheet_id = trim( (string) $spreadsheet_id );
		$sheet_name     = trim( (string) $sheet_name );

		if ( '' === $spreadsheet_id || '' === $sheet_name ) {
			return new WP_Error( 'wpsus_missing_target', __( 'Spreadsheet ID and Sheet name are required.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			return new WP_Error( 'wpsus_bad_spreadsheet_id', __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) );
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
			$decoded = json_decode( $body, true );
			$message = is_array( $decoded ) && isset( $decoded['error']['message'] ) ? (string) $decoded['error']['message'] : substr( wp_strip_all_tags( $body ), 0, 300 );
			/* translators: 1: HTTP status code, 2: Google API error message. */
			return new WP_Error( 'wpsus_sheets_api', sprintf( __( 'Google Sheets API returned HTTP %1$d: %2$s', 'wp-sheets-universal-sync' ), $code, $message ) );
		}

		return true;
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

		$cache_key = self::TOKEN_TRANSIENT . md5( $json );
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
			'scope' => self::SHEETS_SCOPE,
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
