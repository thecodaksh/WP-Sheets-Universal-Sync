<?php
/**
 * Google OAuth 2.0 connection (user's own Google Cloud OAuth client).
 *
 * Flow: Connect with Google -> Google consent -> callback with code ->
 * token exchange -> refresh token saved in a non-autoload option.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Google_OAuth {

	const OPTION        = 'wpsus_oauth';
	const OAUTH_SLUG    = 'wpsus-oauth-callback';
	const AUTH_URL      = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL     = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL    = 'https://oauth2.googleapis.com/revoke';
	const SCOPES        = 'https://www.googleapis.com/auth/spreadsheets https://www.googleapis.com/auth/drive.metadata.readonly openid email';
	const STATE_PREFIX  = 'wpsus_oauth_state_';
	const NOTICE_PREFIX = 'wpsus_oauth_notice_';

	/**
	 * Hook the callback handler.
	 */
	public function __construct() {
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'handle_callback' ) );
		}
	}

	/**
	 * Fixed redirect URI. Add this exact URL to the Google Cloud OAuth client.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin.php?page=' . self::OAUTH_SLUG );
	}

	/**
	 * Saved tokens.
	 *
	 * @return array{access_token:string,expires_at:int,refresh_token:string,email:string,connected_at:int}
	 */
	public static function get_tokens() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args(
			$saved,
			array(
				'access_token'  => '',
				'expires_at'    => 0,
				'refresh_token' => '',
				'email'         => '',
				'connected_at'  => 0,
			)
		);
	}

	/**
	 * Whether a refresh token is saved.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$tokens = self::get_tokens();
		return '' !== trim( (string) $tokens['refresh_token'] );
	}

	/**
	 * Connected Google account email, if known.
	 *
	 * @return string
	 */
	public static function get_email() {
		$tokens = self::get_tokens();
		return (string) $tokens['email'];
	}

	/**
	 * OAuth client id and secret from settings.
	 *
	 * @return array{client_id:string,client_secret:string}
	 */
	public static function get_client() {
		$settings = WPSUS_Settings::get_settings();
		return array(
			'client_id'     => isset( $settings['oauth_client_id'] ) ? trim( (string) $settings['oauth_client_id'] ) : '',
			'client_secret' => isset( $settings['oauth_client_secret'] ) ? trim( (string) $settings['oauth_client_secret'] ) : '',
		);
	}

	/**
	 * Whether Client ID and Client Secret are both saved.
	 *
	 * @return bool
	 */
	public static function is_client_configured() {
		$client = self::get_client();
		return '' !== $client['client_id'] && '' !== $client['client_secret'];
	}

	/**
	 * Google accepts only https:// redirect URIs, plus http://localhost and http://127.0.0.1.
	 *
	 * @return bool
	 */
	public static function redirect_is_secure() {
		$parts  = wp_parse_url( self::redirect_uri() );
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		if ( 'https' === $scheme ) {
			return true;
		}
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/**
	 * Build the Google consent URL and store a one-time state value.
	 *
	 * @param string $return Where to go after the callback: wizard or settings.
	 * @return string|WP_Error
	 */
	public static function authorize_url( $return = 'settings' ) {
		$client = self::get_client();
		if ( '' === $client['client_id'] || '' === $client['client_secret'] ) {
			return new WP_Error( 'wpsus_oauth_no_client', __( 'Enter the Google Client ID and Client Secret first.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! self::redirect_is_secure() ) {
			return new WP_Error( 'wpsus_oauth_https', __( 'Google OAuth needs the site address to start with https:// (localhost is also allowed). Your site uses http://, so Google blocks the sign-in. Open the site with HTTPS, then click Connect with Google again.', 'wp-sheets-universal-sync' ) );
		}

		$return = in_array( $return, array( 'wizard', 'settings' ), true ) ? $return : 'settings';
		$state  = function_exists( 'random_bytes' ) ? bin2hex( random_bytes( 16 ) ) : wp_generate_password( 32, false, false );

		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'user'   => get_current_user_id(),
				'return' => $return,
			),
			600
		);

		$args = array(
			'client_id'             => $client['client_id'],
			'redirect_uri'          => self::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => self::SCOPES,
			'access_type'           => 'offline',
			'prompt'                => 'consent',
			'include_granted_scopes' => 'true',
			'state'                 => $state,
		);

		return self::AUTH_URL . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Handle the Google redirect (admin.php?page=wpsus-oauth-callback&code=...&state=...).
	 *
	 * @return void
	 */
	public function handle_callback() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth redirect; state is verified below.
		if ( self::OAUTH_SLUG !== $page ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to connect Google Sheets.', 'wp-sheets-universal-sync' ), '', array( 'response' => 403 ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth redirect; state is verified below.
		$state = isset( $_GET['state'] ) ? preg_replace( '/[^a-f0-9]/', '', strtolower( (string) wp_unslash( $_GET['state'] ) ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$saved_state = '' !== $state ? get_transient( self::STATE_PREFIX . $state ) : false;
		if ( '' !== $state ) {
			delete_transient( self::STATE_PREFIX . $state );
		}

		$return = is_array( $saved_state ) && ! empty( $saved_state['return'] ) ? sanitize_key( (string) $saved_state['return'] ) : 'settings';
		$return = in_array( $return, array( 'wizard', 'settings' ), true ) ? $return : 'settings';

		if ( ! is_array( $saved_state ) || (int) $saved_state['user'] !== get_current_user_id() ) {
			$this->log( 'failed', __( 'Google OAuth callback rejected: missing or invalid state value.', 'wp-sheets-universal-sync' ), 'security' );
			$this->redirect_with_notice( 'settings', 'error', __( 'The Google sign-in session expired or is not valid. Click Connect with Google again.', 'wp-sheets-universal-sync' ) );
		}

		if ( '' !== $error ) {
			$message = ( 'access_denied' === $error )
				? __( 'Google sign-in was cancelled.', 'wp-sheets-universal-sync' )
				/* translators: %s: Google error code. */
				: sprintf( __( 'Google sign-in failed: %s', 'wp-sheets-universal-sync' ), str_replace( '_', ' ', $error ) );
			$this->log( 'failed', $message, 'google' );
			$this->redirect_with_notice( $return, 'error', $message );
		}

		if ( '' === $code ) {
			$this->log( 'failed', __( 'Google OAuth callback did not include an authorization code.', 'wp-sheets-universal-sync' ), 'google' );
			$this->redirect_with_notice( $return, 'error', __( 'Google did not send an authorization code. Try again.', 'wp-sheets-universal-sync' ) );
		}

		$result = self::exchange_code( $code );
		if ( is_wp_error( $result ) ) {
			$this->log( 'failed', $result->get_error_message(), 'google' );
			$this->redirect_with_notice( $return, 'error', $result->get_error_message() );
		}

		// Switch the plugin to OAuth mode.
		$settings                     = WPSUS_Settings::get_settings();
		$settings['connection_mode']  = 'oauth';
		update_option( WPSUS_Settings::OPTION, $settings, false );

		$message = '' !== $result['email']
			/* translators: %s: Google account email. */
			? sprintf( __( 'Google account connected: %s', 'wp-sheets-universal-sync' ), $result['email'] )
			: __( 'Google account connected.', 'wp-sheets-universal-sync' );
		$this->log( 'success', $message, 'google' );
		$this->redirect_with_notice( $return, 'success', $message );
	}

	/**
	 * Swap an authorization code for tokens and save them.
	 *
	 * @param string $code Authorization code.
	 * @return array{email:string}|WP_Error
	 */
	private static function exchange_code( $code ) {
		$client = self::get_client();
		if ( '' === $client['client_id'] || '' === $client['client_secret'] ) {
			return new WP_Error( 'wpsus_oauth_no_client', __( 'Enter the Google Client ID and Client Secret first.', 'wp-sheets-universal-sync' ) );
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout'   => 20,
				'sslverify' => true,
				'body'      => array(
					'code'          => $code,
					'client_id'     => $client['client_id'],
					'client_secret' => $client['client_secret'],
					'redirect_uri'  => self::redirect_uri(),
					'grant_type'    => 'authorization_code',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_oauth_http', $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $status < 200 || $status >= 300 || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$detail = '';
			if ( is_array( $body ) ) {
				if ( ! empty( $body['error_description'] ) ) {
					$detail = (string) $body['error_description'];
				} elseif ( ! empty( $body['error'] ) ) {
					$detail = is_string( $body['error'] ) ? $body['error'] : wp_json_encode( $body['error'] );
				}
			}
			if ( false !== strpos( $detail, 'redirect_uri_mismatch' ) || ( is_array( $body ) && isset( $body['error'] ) && 'redirect_uri_mismatch' === $body['error'] ) ) {
				$detail = __( 'The redirect URI does not match the one in your Google Cloud OAuth client.', 'wp-sheets-universal-sync' );
			} elseif ( '' === $detail ) {
				$detail = __( 'Google did not return an access token.', 'wp-sheets-universal-sync' );
			}
			/* translators: 1: HTTP status code, 2: detail message. */
			return new WP_Error( 'wpsus_oauth_exchange', sprintf( __( 'Google sign-in failed (HTTP %1$d): %2$s', 'wp-sheets-universal-sync' ), $status, $detail ) );
		}

		$previous = self::get_tokens();
		$refresh  = ! empty( $body['refresh_token'] ) ? (string) $body['refresh_token'] : (string) $previous['refresh_token'];
		if ( '' === $refresh ) {
			return new WP_Error( 'wpsus_oauth_no_refresh', __( 'Google did not return a refresh token. Remove this app from your Google Account permissions and connect again.', 'wp-sheets-universal-sync' ) );
		}

		$email = self::fetch_email( (string) $body['access_token'] );
		if ( '' === $email ) {
			$email = (string) $previous['email'];
		}

		$tokens = array(
			'access_token'  => (string) $body['access_token'],
			'expires_at'    => time() + ( isset( $body['expires_in'] ) ? absint( $body['expires_in'] ) : 3600 ),
			'refresh_token' => $refresh,
			'email'         => $email,
			'connected_at'  => time(),
		);

		update_option( self::OPTION, $tokens, false );

		return array( 'email' => $email );
	}

	/**
	 * Read the Google account email from the userinfo endpoint with the new access token.
	 * The answer comes over TLS from Google and is not decoded from an unverified token.
	 *
	 * @param string $access_token Google access token.
	 * @return string
	 */
	private static function fetch_email( $access_token ) {
		$access_token = trim( (string) $access_token );
		if ( '' === $access_token ) {
			return '';
		}
		$response = wp_remote_get(
			'https://openidconnect.googleapis.com/v1/userinfo',
			array(
				'timeout'     => 10,
				'sslverify'   => true,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Accept'        => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		$claims = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $claims ) || empty( $claims['email'] ) || ! is_email( (string) $claims['email'] ) ) {
			return '';
		}
		if ( isset( $claims['email_verified'] ) && ! $claims['email_verified'] ) {
			return '';
		}
		return (string) $claims['email'];
	}

	/**
	 * Get a valid access token. Refresh it with the saved refresh token when needed.
	 *
	 * @param bool $force_refresh Skip the cached token.
	 * @return string|WP_Error
	 */
	public static function get_access_token( $force_refresh = false ) {
		$tokens = self::get_tokens();
		if ( '' === trim( (string) $tokens['refresh_token'] ) ) {
			return new WP_Error( 'wpsus_oauth_not_connected', __( 'Google account is not connected. Open Settings or the setup wizard and click Connect with Google.', 'wp-sheets-universal-sync' ) );
		}

		if ( ! $force_refresh && '' !== (string) $tokens['access_token'] && (int) $tokens['expires_at'] > time() + 60 ) {
			return (string) $tokens['access_token'];
		}

		$client = self::get_client();
		if ( '' === $client['client_id'] || '' === $client['client_secret'] ) {
			return new WP_Error( 'wpsus_oauth_no_client', __( 'Google OAuth Client ID or Client Secret is missing. Add them in Settings or run the setup wizard.', 'wp-sheets-universal-sync' ) );
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout'   => 20,
				'sslverify' => true,
				'body'      => array(
					'grant_type'    => 'refresh_token',
					'client_id'     => $client['client_id'],
					'client_secret' => $client['client_secret'],
					'refresh_token' => (string) $tokens['refresh_token'],
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpsus_oauth_http', $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $status < 200 || $status >= 300 || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$code    = is_array( $body ) && ! empty( $body['error'] ) && is_string( $body['error'] ) ? (string) $body['error'] : '';
			$detail  = is_array( $body ) && ! empty( $body['error_description'] ) ? (string) $body['error_description'] : $code;

			if ( 'invalid_grant' === $code || false !== strpos( $detail, 'invalid_grant' ) ) {
				// Refresh token was revoked or expired. Remove the dead tokens so the UI asks to reconnect.
				delete_option( self::OPTION );
				return new WP_Error( 'wpsus_oauth_expired', __( 'Google connection expired or was removed. Click Connect with Google again to reconnect. Note: Google expires refresh tokens after 7 days while the OAuth app is in "Testing" status.', 'wp-sheets-universal-sync' ) );
			}

			/* translators: 1: HTTP status code, 2: error detail. */
			return new WP_Error( 'wpsus_oauth_refresh_failed', sprintf( __( 'Google token refresh failed (HTTP %1$d): %2$s', 'wp-sheets-universal-sync' ), $status, '' !== $detail ? $detail : __( 'unknown error', 'wp-sheets-universal-sync' ) ) );
		}

		$tokens['access_token'] = (string) $body['access_token'];
		$tokens['expires_at']   = time() + ( isset( $body['expires_in'] ) ? absint( $body['expires_in'] ) : 3600 );
		if ( ! empty( $body['refresh_token'] ) ) {
			$tokens['refresh_token'] = (string) $body['refresh_token'];
		}
		update_option( self::OPTION, $tokens, false );

		return (string) $body['access_token'];
	}

	/**
	 * Disconnect: revoke the token at Google (best effort) and delete saved tokens.
	 *
	 * @return void
	 */
	public static function disconnect() {
		$tokens = self::get_tokens();
		if ( '' !== trim( (string) $tokens['refresh_token'] ) ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout'   => 10,
					'sslverify' => true,
					'body'      => array( 'token' => (string) $tokens['refresh_token'] ),
				)
			);
		}
		delete_option( self::OPTION );
	}

	/**
	 * Store a one-time notice for the current user.
	 *
	 * @param string $type    success or error.
	 * @param string $message Message text.
	 * @return void
	 */
	public static function set_notice( $type, $message ) {
		set_transient(
			self::NOTICE_PREFIX . get_current_user_id(),
			array(
				'type'    => 'success' === $type ? 'success' : 'error',
				'message' => (string) $message,
			),
			120
		);
	}

	/**
	 * Read and remove the notice for the current user.
	 *
	 * @return array{type:string,message:string}|null
	 */
	public static function pull_notice() {
		$key    = self::NOTICE_PREFIX . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return null;
		}
		return array(
			'type'    => 'success' === $notice['type'] ? 'success' : 'error',
			'message' => (string) $notice['message'],
		);
	}

	/**
	 * Save a notice and redirect back to the wizard step or the settings card.
	 *
	 * @param string $return  wizard or settings.
	 * @param string $type    success or error.
	 * @param string $message Message text.
	 * @return void
	 */
	private function redirect_with_notice( $return, $type, $message ) {
		self::set_notice( $type, $message );
		$url = ( 'wizard' === $return )
			? add_query_arg( array( 'page' => WPSUS_Settings::WIZARD_SLUG, 'step' => 2 ), admin_url( 'admin.php' ) )
			: add_query_arg( array( 'page' => WPSUS_Settings::PAGE_SLUG ), admin_url( 'admin.php' ) ) . '#wpsus-oauth';
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Write one Sync Logs entry for a Google OAuth event.
	 *
	 * @param string $status  success or failed.
	 * @param string $message Message.
	 * @param string $source  Log source: google or security.
	 * @return void
	 */
	private function log( $status, $message, $source = 'google' ) {
		WPSUS_Sync_Log::add(
			array(
				'source'        => in_array( $source, array( 'google', 'security' ), true ) ? $source : 'google',
				'form_provider' => 'google_oauth',
				'form_title'    => 'Google OAuth',
				'status'        => 'success' === $status ? 'success' : 'failed',
				'message'       => $message,
			)
		);
	}
}
