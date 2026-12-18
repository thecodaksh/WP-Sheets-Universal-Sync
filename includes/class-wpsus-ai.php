<?php
/**
 * Optional AI helper: adds a short AI summary column to synced rows.
 *
 * Works with any OpenAI-compatible "chat completions" endpoint. The AI feature
 * is off by default. When it is on, only the form field values of that
 * submission go to the AI provider you configure. The API key is stored in the
 * database and is never shown in the log or in admin messages.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_AI {

	const OPTION = 'wpsus_ai';
	const GROUP  = 'wpsus_ai_group';

	/**
	 * Default AI settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'  => 0,
			'endpoint' => 'https://api.openai.com/v1/chat/completions',
			'model'    => 'gpt-4o-mini',
			'api_key'  => '',
		);
	}

	/**
	 * Saved AI settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Whether AI is on and the needed fields are filled.
	 *
	 * @return bool
	 */
	public static function is_ready() {
		$s = self::get_settings();
		return ! empty( $s['enabled'] ) && '' !== trim( (string) $s['api_key'] ) && '' !== trim( (string) $s['endpoint'] ) && '' !== trim( (string) $s['model'] );
	}

	/**
	 * Whether an AI endpoint URL is https and points to a public address.
	 * Blocks loopback, private, link-local (cloud metadata), and reserved ranges.
	 *
	 * @param string $endpoint URL.
	 * @return bool
	 */
	private static function is_allowed_endpoint( $endpoint ) {
		$endpoint = trim( (string) $endpoint );
		if ( '' === $endpoint || 'https' !== wp_parse_url( $endpoint, PHP_URL_SCHEME ) ) {
			return false;
		}
		if ( ! wp_http_validate_url( $endpoint ) ) {
			return false;
		}
		$host = strtolower( trim( (string) wp_parse_url( $endpoint, PHP_URL_HOST ), '.' ) );
		if ( '' === $host ) {
			return false;
		}
		$is_ip = (bool) filter_var( $host, FILTER_VALIDATE_IP );
		$ip    = $is_ip ? $host : gethostbyname( $host );
		if ( ! $is_ip && $ip === $host ) {
			return false;
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		return 0 !== strpos( $ip, '169.254.' );
	}

	/**
	 * Sanitize AI settings. A blank API key field keeps the saved key.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$previous = self::get_settings();

		$enabled  = ! empty( $input['enabled'] ) ? 1 : 0;
		$endpoint = isset( $input['endpoint'] ) ? esc_url_raw( trim( (string) $input['endpoint'] ) ) : '';
		if ( '' === $endpoint ) {
			$endpoint = (string) $previous['endpoint'];
		}
		if ( ! self::is_allowed_endpoint( $endpoint ) ) {
			add_settings_error( self::OPTION, 'wpsus_ai_endpoint', __( 'AI endpoint must be a valid public https:// URL. The previous endpoint was kept.', 'wp-sheets-universal-sync' ) );
			$endpoint = (string) $previous['endpoint'];
		}

		$model = isset( $input['model'] ) ? sanitize_text_field( trim( (string) $input['model'] ) ) : '';
		if ( '' === $model ) {
			$model = (string) $previous['model'];
		}
		$model = substr( $model, 0, 100 );

		$api_key = isset( $input['api_key'] ) ? trim( sanitize_text_field( (string) $input['api_key'] ) ) : '';
		if ( ! empty( $input['clear_key'] ) ) {
			$api_key = '';
		} elseif ( '' === $api_key ) {
			$api_key = (string) $previous['api_key'];
		}

		return array(
			'enabled'  => $enabled,
			'endpoint' => $endpoint,
			'model'    => $model,
			'api_key'  => $api_key,
		);
	}

	/**
	 * Ask the AI provider for one or two short sentences about a submission.
	 *
	 * @param array  $fields     Submission fields.
	 * @param string $form_title Form title.
	 * @return string|WP_Error Summary text (may be empty) or an error.
	 */
	public static function summarize( array $fields, $form_title = '' ) {
		if ( ! self::is_ready() ) {
			return new WP_Error( 'wpsus_ai_not_ready', __( 'AI is not ready. Turn it on and add an API key in the AI settings.', 'wp-sheets-universal-sync' ) );
		}

		$settings = self::get_settings();
		$endpoint = esc_url_raw( (string) $settings['endpoint'] );
		if ( ! self::is_allowed_endpoint( $endpoint ) ) {
			return new WP_Error( 'wpsus_ai_bad_endpoint', __( 'AI endpoint URL is not valid.', 'wp-sheets-universal-sync' ) );
		}

		$clean_fields = array();
		foreach ( $fields as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$clean_fields[ sanitize_text_field( (string) $key ) ] = sanitize_textarea_field( (string) $value );
			}
		}

		$fields_json = wp_json_encode( $clean_fields );
		if ( ! is_string( $fields_json ) ) {
			$fields_json = '{}';
		}
		$fields_json = substr( $fields_json, 0, 4000 );

		$payload = array(
			'model'       => (string) $settings['model'],
			'temperature' => 0.2,
			'max_tokens'  => 140,
			'messages'    => array(
				array(
					'role'    => 'system',
					'content' => 'You write short summaries of website form submissions for a spreadsheet. Reply with one or two plain sentences in the same language as the submission. Use only facts in the data. Do not use markdown or lists.',
				),
				array(
					'role'    => 'user',
					'content' => 'Form: ' . sanitize_text_field( (string) $form_title ) . "\nSubmission data (JSON): " . $fields_json,
				),
			),
		);

		$response = wp_safe_remote_post(
			$endpoint,
			array(
				'timeout'     => 15,
				'sslverify'   => true,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . (string) $settings['api_key'],
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'      => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::fail( $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
			$message = __( 'AI provider returned an error.', 'wp-sheets-universal-sync' );
			if ( is_array( $body ) && isset( $body['error']['message'] ) ) {
				$message = (string) $body['error']['message'];
			}
			return self::fail( sprintf( 'HTTP %d: %s', $code, $message ) );
		}

		$content = '';
		if ( isset( $body['choices'][0]['message']['content'] ) ) {
			$content = (string) $body['choices'][0]['message']['content'];
		} elseif ( isset( $body['choices'][0]['text'] ) ) {
			$content = (string) $body['choices'][0]['text'];
		}

		$content = wp_strip_all_tags( $content );
		$content = trim( preg_replace( '/\s+/', ' ', $content ) );
		if ( function_exists( 'mb_substr' ) ) {
			$content = mb_substr( $content, 0, 500 );
		} else {
			$content = substr( $content, 0, 500 );
		}

		return $content;
	}

	/**
	 * Log an AI error and return it. Never includes the API key.
	 *
	 * @param string $message Error message.
	 * @return WP_Error
	 */
	private static function fail( $message ) {
		$message = sanitize_text_field( (string) $message );

		try {
			WPSUS_Sync_Log::add(
				array(
					'source'        => 'ai',
					'form_provider' => 'ai',
					'form_title'    => __( 'AI summary', 'wp-sheets-universal-sync' ),
					'status'        => 'failed',
					'message'       => $message,
				)
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return new WP_Error( 'wpsus_ai_failed', $message );
	}
}
