<?php
/**
 * Settings registration, sanitization, rule sanitization, POST actions and test-row AJAX.
 *
 * The admin screens are rendered by WPSUS_Admin_UI.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Settings {

	const OPTION         = 'wpsus_settings';
	const RULES_OPTION   = 'wpsus_rules';
	const WIZARD_OPTION  = 'wpsus_wizard';
	const DASHBOARD_SLUG = 'wpsus-summary';
	const RULES_SLUG     = 'wpsus-rules';
	const PAGE_SLUG      = 'wpsus-settings';
	const HELP_SLUG      = 'wpsus-help';
	const LOGS_SLUG      = 'wpsus-logs';
	const WIZARD_SLUG    = 'wpsus-setup';
	const GROUP          = 'wpsus_settings_group';

	/**
	 * Form manager (for provider choices).
	 *
	 * @var WPSUS_Form_Manager
	 */
	private $manager;

	/**
	 * Constructor.
	 *
	 * @param WPSUS_Form_Manager $manager Form manager.
	 */
	public function __construct( $manager ) {
		$this->manager = $manager;

		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_action( 'admin_init', array( $this, 'handle_post_actions' ) );
		}

		add_action( 'wp_ajax_wpsus_send_test', array( $this, 'ajax_send_test' ) );
		add_action( 'wp_ajax_wpsus_create_sheet', array( $this, 'ajax_create_sheet' ) );
		add_action( 'wp_ajax_wpsus_columns', array( $this, 'ajax_columns' ) );
		add_action( 'wp_ajax_wpsus_sheet_data', array( $this, 'ajax_sheet_data' ) );
	}

	/**
	 * Default connection settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'connection_mode'      => 'webhook',
			'webhook_url'          => '',
			'webhook_secret'       => '',
			'service_account_json' => '',
			'oauth_client_id'      => '',
			'oauth_client_secret'  => '',
			'email_alerts'         => 0,
			'alert_email'          => '',
		);
	}

	/**
	 * Current connection settings merged with defaults.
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
	 * Store default options on activation when they do not exist yet.
	 *
	 * @return void
	 */
	public static function set_defaults() {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
		if ( false === get_option( self::RULES_OPTION, false ) ) {
			add_option( self::RULES_OPTION, array(), '', false );
		}
		if ( false === get_option( self::WIZARD_OPTION, false ) ) {
			add_option( self::WIZARD_OPTION, array( 'completed' => 0, 'step' => 1 ), '', false );
		}
	}

	/**
	 * Whether the saved connection has enough data to send rows.
	 *
	 * @param array|null $settings Optional settings.
	 * @return bool
	 */
	public static function is_connection_ready( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::get_settings();
		}
		if ( 'service_account' === $settings['connection_mode'] ) {
			return '' !== trim( (string) $settings['service_account_json'] );
		}
		if ( 'oauth' === $settings['connection_mode'] ) {
			return WPSUS_Google_OAuth::is_connected();
		}
		return '' !== trim( (string) $settings['webhook_url'] ) && '' !== trim( (string) ( isset( $settings['webhook_secret'] ) ? $settings['webhook_secret'] : '' ) );
	}

	/**
	 * Generate a shared secret for Apps Script webhook signing.
	 *
	 * @return string
	 */
	private static function generate_webhook_secret() {
		try {
			return bin2hex( random_bytes( 32 ) );
		} catch ( Throwable $e ) {
			return wp_generate_password( 64, true, true );
		}
	}

	/**
	 * Lookup column of a rule. Rules saved before 1.9.0 have no lookup_column
	 * key; they use the default "_wpsus_id" column. An empty string turns it off.
	 *
	 * @param array $rule Rule settings.
	 * @return string
	 */
	public static function rule_lookup_column( array $rule ) {
		if ( ! array_key_exists( 'lookup_column', $rule ) ) {
			return '_wpsus_id';
		}
		return trim( (string) $rule['lookup_column'] );
	}

	/**
	 * Service account email (client_email) from the saved JSON key, if valid.
	 *
	 * @param array|null $settings Optional settings.
	 * @return string
	 */
	public static function get_service_account_email( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::get_settings();
		}
		$json = isset( $settings['service_account_json'] ) ? trim( (string) $settings['service_account_json'] ) : '';
		if ( '' === $json ) {
			return '';
		}
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) || empty( $decoded['client_email'] ) || ! is_email( (string) $decoded['client_email'] ) ) {
			return '';
		}
		return (string) $decoded['client_email'];
	}

	/**
	 * Register the Settings API fields for connection settings and AI settings.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => self::defaults(),
			)
		);

		register_setting(
			WPSUS_AI::GROUP,
			WPSUS_AI::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'WPSUS_AI', 'sanitize_settings' ),
				'default'           => WPSUS_AI::defaults(),
			)
		);

		add_settings_section(
			'wpsus_connection_section',
			__( 'Google Sheets Connection', 'wp-sheets-universal-sync' ),
			array( $this, 'render_connection_section' ),
			self::PAGE_SLUG
		);

		add_settings_field(
			'connection_mode',
			__( 'Connection mode', 'wp-sheets-universal-sync' ),
			array( $this, 'render_connection_mode_field' ),
			self::PAGE_SLUG,
			'wpsus_connection_section'
		);

		add_settings_field(
			'webhook_url',
			__( 'Apps Script Web App URL', 'wp-sheets-universal-sync' ),
			array( $this, 'render_webhook_field' ),
			self::PAGE_SLUG,
			'wpsus_connection_section'
		);

		add_settings_field(
			'webhook_secret',
			__( 'Webhook shared secret', 'wp-sheets-universal-sync' ),
			array( $this, 'render_webhook_secret_field' ),
			self::PAGE_SLUG,
			'wpsus_connection_section'
		);

		add_settings_field(
			'service_account_json',
			__( 'Service Account JSON', 'wp-sheets-universal-sync' ),
			array( $this, 'render_service_account_field' ),
			self::PAGE_SLUG,
			'wpsus_connection_section'
		);

		add_settings_section(
			'wpsus_alerts_section',
			__( 'Failure Alerts', 'wp-sheets-universal-sync' ),
			array( $this, 'render_alerts_section' ),
			self::PAGE_SLUG
		);

		add_settings_field(
			'email_alerts',
			__( 'Email alerts', 'wp-sheets-universal-sync' ),
			array( $this, 'render_email_alerts_field' ),
			self::PAGE_SLUG,
			'wpsus_alerts_section'
		);

		add_settings_field(
			'alert_email',
			__( 'Alert email', 'wp-sheets-universal-sync' ),
			array( $this, 'render_alert_email_field' ),
			self::PAGE_SLUG,
			'wpsus_alerts_section'
		);
	}

	/**
	 * Sanitize connection settings. Invalid values never replace valid saved values.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$previous = self::get_settings();

		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$mode = isset( $input['connection_mode'] ) ? sanitize_key( (string) $input['connection_mode'] ) : 'webhook';
		if ( ! in_array( $mode, array( 'webhook', 'service_account', 'oauth' ), true ) ) {
			$mode = 'webhook';
		}

		$previous_id     = isset( $previous['oauth_client_id'] ) ? (string) $previous['oauth_client_id'] : '';
		$previous_secret = isset( $previous['oauth_client_secret'] ) ? (string) $previous['oauth_client_secret'] : '';

		$oauth_client_id = isset( $input['oauth_client_id'] ) ? trim( sanitize_text_field( (string) $input['oauth_client_id'] ) ) : $previous_id;
		if ( '' !== $oauth_client_id && ! preg_match( '/^[A-Za-z0-9._-]{8,250}$/', $oauth_client_id ) ) {
			add_settings_error( self::OPTION, 'wpsus_oauth_client_id', __( 'The Google Client ID format is not valid. It usually ends with .apps.googleusercontent.com. The previous value was kept.', 'wp-sheets-universal-sync' ) );
			$oauth_client_id = $previous_id;
		}

		$oauth_secret_input = isset( $input['oauth_client_secret'] ) ? trim( sanitize_text_field( (string) $input['oauth_client_secret'] ) ) : '';
		$oauth_client_secret = '' !== $oauth_secret_input ? $oauth_secret_input : $previous_secret;
		if ( ! empty( $input['clear_oauth_client_secret'] ) ) {
			$oauth_client_secret = '';
		} elseif ( '' !== $oauth_secret_input && ( strlen( $oauth_secret_input ) > 250 || preg_match( '/\s/', $oauth_secret_input ) ) ) {
			add_settings_error( self::OPTION, 'wpsus_oauth_client_secret', __( 'The Google Client Secret format is not valid. The previous value was kept.', 'wp-sheets-universal-sync' ) );
			$oauth_client_secret = $previous_secret;
		}

		$webhook_url = isset( $input['webhook_url'] ) ? esc_url_raw( trim( (string) $input['webhook_url'] ) ) : '';
		if ( '' !== $webhook_url && ! WPSUS_Google_Sheets::is_valid_webhook_url( $webhook_url ) ) {
			add_settings_error( self::OPTION, 'wpsus_webhook_url', __( 'The Apps Script URL must look like https://script.google.com/macros/s/…/exec. The previous URL was kept.', 'wp-sheets-universal-sync' ) );
			$webhook_url = (string) $previous['webhook_url'];
		}

		$previous_webhook_secret = isset( $previous['webhook_secret'] ) ? (string) $previous['webhook_secret'] : '';
		$webhook_secret_input    = isset( $input['webhook_secret'] ) ? trim( sanitize_text_field( (string) $input['webhook_secret'] ) ) : '';
		$webhook_secret          = '' !== $webhook_secret_input ? $webhook_secret_input : $previous_webhook_secret;
		if ( '' !== $webhook_secret_input && ! preg_match( '/^[A-Za-z0-9._~+\/-]{32,128}$/', $webhook_secret_input ) ) {
			add_settings_error( self::OPTION, 'wpsus_webhook_secret', __( 'The Webhook shared secret must be 32 to 128 characters using letters, numbers, or . _ ~ + / -. The previous value was kept.', 'wp-sheets-universal-sync' ) );
			$webhook_secret = $previous_webhook_secret;
		}
		if ( '' === $webhook_secret && '' !== $webhook_url ) {
			$webhook_secret = self::generate_webhook_secret();
		}
		$json_input = isset( $input['service_account_json'] ) ? trim( sanitize_textarea_field( (string) $input['service_account_json'] ) ) : '';
		$json       = $json_input;
		if ( ! empty( $input['clear_service_account_json'] ) ) {
			$json = '';
		} elseif ( '' === $json_input ) {
			// The saved key is not printed back into the form, so a blank field keeps it.
			$json = (string) $previous['service_account_json'];
		} else {
			$decoded = json_decode( $json, true );
			$valid   = is_array( $decoded )
				&& ! empty( $decoded['client_email'] )
				&& ! empty( $decoded['private_key'] )
				&& is_email( (string) $decoded['client_email'] )
				&& false !== strpos( (string) $decoded['private_key'], 'PRIVATE KEY-----' );

			if ( $valid && isset( $decoded['type'] ) && 'service_account' !== $decoded['type'] ) {
				$valid = false;
			}
			if ( $valid && function_exists( 'openssl_pkey_get_private' ) ) {
				$key = @openssl_pkey_get_private( (string) $decoded['private_key'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid key text must not print a warning.
				if ( false === $key ) {
					$valid = false;
				}
			}

			if ( ! $valid ) {
				add_settings_error( self::OPTION, 'wpsus_bad_json', __( 'Service Account JSON is not valid. It must be a service_account key with client_email and a readable private_key. The previous value was kept.', 'wp-sheets-universal-sync' ) );
				$json = (string) $previous['service_account_json'];
			}
		}

		$email_alerts = ! empty( $input['email_alerts'] ) ? 1 : 0;

		$previous_alert_email = isset( $previous['alert_email'] ) ? (string) $previous['alert_email'] : '';
		$alert_email_input    = isset( $input['alert_email'] ) ? trim( (string) $input['alert_email'] ) : '';
		$alert_email          = '' !== $alert_email_input ? sanitize_email( $alert_email_input ) : '';
		if ( '' !== $alert_email_input && ! is_email( $alert_email ) ) {
			add_settings_error( self::OPTION, 'wpsus_alert_email', __( 'The alert email address is not valid. The previous value was kept.', 'wp-sheets-universal-sync' ) );
			$alert_email = $previous_alert_email;
		}

		return array(
			'connection_mode'      => $mode,
			'webhook_url'          => $webhook_url,
			'webhook_secret'       => $webhook_secret,
			'service_account_json' => $json,
			'oauth_client_id'      => $oauth_client_id,
			'oauth_client_secret'  => $oauth_client_secret,
			'email_alerts'         => $email_alerts,
			'alert_email'          => $alert_email,
		);
	}

	/**
	 * Section description.
	 *
	 * @return void
	 */
	public function render_connection_section() {
		echo '<p>' . esc_html__( 'Choose one mode. The plugin uses only the selected mode. Service Account JSON is the quick start: it skips app verification. Use the Google account (OAuth 2.0) card below for one-click connect with your own OAuth client. Open the Google Cloud Setup Checklist below for step-by-step links.', 'wp-sheets-universal-sync' ) . '</p>';
	}

	/**
	 * Connection mode field.
	 *
	 * @return void
	 */
	public function render_connection_mode_field() {
		$settings = self::get_settings();
		$mode     = isset( $settings['connection_mode'] ) ? $settings['connection_mode'] : 'webhook';
		?>
		<fieldset class="wpsus-radio-list">
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION ); ?>[connection_mode]" value="service_account" <?php checked( 'service_account', $mode ); ?> />
				<?php esc_html_e( 'Service Account JSON (quick start — no app verification)', 'wp-sheets-universal-sync' ); ?>
			</label>
			<br />
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION ); ?>[connection_mode]" value="oauth" <?php checked( 'oauth', $mode ); ?> />
				<?php esc_html_e( 'Google account (OAuth 2.0) — connect with the Google Account card below', 'wp-sheets-universal-sync' ); ?>
			</label>
			<br />
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION ); ?>[connection_mode]" value="webhook" <?php checked( 'webhook', $mode ); ?> />
				<?php esc_html_e( 'Google Apps Script Webhook URL', 'wp-sheets-universal-sync' ); ?>
			</label>
		</fieldset>
		<?php
	}

	/**
	 * Webhook URL field.
	 *
	 * @return void
	 */
	public function render_webhook_field() {
		$settings = self::get_settings();
		?>
		<input type="url" class="regular-text code" name="<?php echo esc_attr( self::OPTION ); ?>[webhook_url]" value="<?php echo esc_attr( $settings['webhook_url'] ); ?>" placeholder="https://script.google.com/macros/s/.../exec" />
		<p class="description"><?php esc_html_e( 'Use the /exec URL of your Apps Script Web App deployment. The deployment must have "Who has access: Anyone". Only https://script.google.com URLs are accepted. Query strings are not allowed.', 'wp-sheets-universal-sync' ); ?></p>
		<?php
	}

	/**
	 * Webhook shared secret field.
	 *
	 * @return void
	 */
	public function render_webhook_secret_field() {
		$settings = self::get_settings();
		$secret   = isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '';
		?>
		<input type="text" class="regular-text code" name="<?php echo esc_attr( self::OPTION ); ?>[webhook_secret]" value="<?php echo esc_attr( $secret ); ?>" placeholder="<?php esc_attr_e( 'Generated when you save a webhook URL', 'wp-sheets-universal-sync' ); ?>" autocomplete="off" spellcheck="false" />
		<p class="description"><?php esc_html_e( 'Copy this value into SHARED_SECRET in the Apps Script code. The plugin signs each webhook request with it. Keep it private. Saving a webhook URL without a secret generates one automatically.', 'wp-sheets-universal-sync' ); ?></p>
		<?php
	}

	/**
	 * Service Account JSON field.
	 *
	 * @return void
	 */
	public function render_service_account_field() {
		$settings = self::get_settings();
		$has_json = '' !== trim( (string) $settings['service_account_json'] );
		?>
		<textarea class="large-text code" rows="8" name="<?php echo esc_attr( self::OPTION ); ?>[service_account_json]" autocomplete="off" spellcheck="false" placeholder="<?php echo $has_json ? esc_attr__( 'A Service Account JSON is saved. Leave blank to keep it, or paste a new JSON to replace it.', 'wp-sheets-universal-sync' ) : esc_attr( '{"type":"service_account", ...}', 'wp-sheets-universal-sync' ); ?>"></textarea>
		<p class="description"><?php esc_html_e( 'Paste the full JSON key file of a Google Cloud service account. Share each target spreadsheet with the service account email (Editor access). Keep this key private. The saved key is hidden and not printed on this page.', 'wp-sheets-universal-sync' ); ?></p>
		<?php
		$service_email = self::get_service_account_email( $settings );
		if ( $has_json && '' !== $service_email ) :
			?>
			<p class="description">
				<?php esc_html_e( 'Service account email:', 'wp-sheets-universal-sync' ); ?>
				<code><?php echo esc_html( $service_email ); ?></code>
				<?php esc_html_e( '— share your target sheets with this email as Editor. Copy button is in the checklist below.', 'wp-sheets-universal-sync' ); ?>
			</p>
		<?php endif; ?>
		<?php if ( $has_json ) : ?>
			<p>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_service_account_json]" value="1" />
					<?php esc_html_e( 'Remove the saved Service Account JSON', 'wp-sheets-universal-sync' ); ?>
				</label>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Failure alerts section description.
	 *
	 * @return void
	 */
	public function render_alerts_section() {
		echo '<p>' . esc_html__( 'Failed sheet rows are saved and retried automatically 3 times: after 5 minutes, after 30 minutes, and after 2 hours. You can also click "Resend" on a failed row in Sync Logs at any time.', 'wp-sheets-universal-sync' ) . '</p>';
	}

	/**
	 * Email alerts checkbox.
	 *
	 * @return void
	 */
	public function render_email_alerts_field() {
		$settings = self::get_settings();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[email_alerts]" value="1" <?php checked( ! empty( $settings['email_alerts'] ) ); ?> />
			<?php esc_html_e( 'Send an email when a row fails to reach Google Sheets', 'wp-sheets-universal-sync' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'At most one alert email is sent per hour per site. The email shows the form, the tab, the error, and whether a retry is scheduled.', 'wp-sheets-universal-sync' ); ?></p>
		<?php
	}

	/**
	 * Alert email address field.
	 *
	 * @return void
	 */
	public function render_alert_email_field() {
		$settings = self::get_settings();
		$admin    = (string) get_option( 'admin_email' );
		?>
		<input type="email" class="regular-text" name="<?php echo esc_attr( self::OPTION ); ?>[alert_email]" value="<?php echo esc_attr( (string) $settings['alert_email'] ); ?>" placeholder="<?php echo esc_attr( $admin ); ?>" />
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: site admin email address. */
					__( 'Leave blank to use the site admin email (%s).', 'wp-sheets-universal-sync' ),
					$admin
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * Handle log clearing, log signature check and failed-row resend (POST, nonce + capability checked).
	 * Rule saving is handled by the rules page form below.
	 *
	 * @return void
	 */
	public function handle_post_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_POST['wpsus_save_rules'] ) && isset( $_POST['wpsus_rules_nonce'] ) ) {
			check_admin_referer( 'wpsus_save_rules', 'wpsus_rules_nonce' );
			$raw = isset( $_POST['wpsus_rules'] ) ? wp_unslash( $_POST['wpsus_rules'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_rules().
			update_option( self::RULES_OPTION, $this->sanitize_rules( $raw ), false );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => self::RULES_SLUG,
						'wpsus_notice' => 'rules_saved',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		if ( isset( $_POST['wpsus_clear_logs'] ) ) {
			check_admin_referer( 'wpsus_clear_logs', 'wpsus_clear_logs_nonce' );
			WPSUS_Sync_Log::clear_logs();
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => self::LOGS_SLUG,
						'wpsus_notice' => 'logs_cleared',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		if ( isset( $_POST['wpsus_resend_row'] ) ) {
			check_admin_referer( 'wpsus_resend_row', 'wpsus_resend_row_nonce' );
			$queue_id = absint( $_POST['wpsus_resend_row'] );
			if ( ! $queue_id ) {
				$result = new WP_Error( 'wpsus_queue_missing', __( 'This failed row is not in the retry queue any more. Open Sync Logs and check the latest rows.', 'wp-sheets-universal-sync' ) );
			} else {
				$result = WPSUS_Retry_Queue::resend( $queue_id );
			}

			if ( is_wp_error( $result ) ) {
				$notice = array(
					'type' => 'error',
					/* translators: %s: error message. */
					'text' => sprintf( __( 'Resend failed: %s', 'wp-sheets-universal-sync' ), $result->get_error_message() ),
				);
			} else {
				$notice = array(
					'type' => 'success',
					'text' => __( 'The row was sent to the sheet again. The result is in the log below.', 'wp-sheets-universal-sync' ),
				);
			}

			set_transient( 'wpsus_resend_msg_' . get_current_user_id(), $notice, 60 );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => self::LOGS_SLUG,
						'wpsus_notice' => 'resend',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		if ( isset( $_POST['wpsus_verify_logs'] ) ) {
			check_admin_referer( 'wpsus_verify_logs', 'wpsus_verify_logs_nonce' );
			$result = WPSUS_Sync_Log::verify_logs();
			$args   = array(
				'page'          => self::LOGS_SLUG,
				'wpsus_notice'  => 'logs_verified',
				'wpsus_valid'   => (int) $result['valid'],
				'wpsus_total'   => (int) $result['total'],
				'wpsus_invalid' => (int) $result['invalid'],
			);
			if ( ! empty( $result['invalid_ids'] ) ) {
				$args['wpsus_bad'] = implode( ',', array_map( 'intval', $result['invalid_ids'] ) );
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/**
	 * Sanitize the rules array.
	 *
	 * @param mixed $raw Raw rules input.
	 * @return array
	 */
	public function sanitize_rules( $raw ) {
		$clean = array();

		if ( ! is_array( $raw ) || empty( $raw['rules'] ) || ! is_array( $raw['rules'] ) ) {
			return $clean;
		}

		$choices = $this->manager->get_provider_choices();

		foreach ( $raw['rules'] as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$provider       = isset( $rule['provider'] ) ? sanitize_key( (string) $rule['provider'] ) : '';
			$form_id        = isset( $rule['form_id'] ) ? trim( sanitize_text_field( (string) $rule['form_id'] ) ) : '';
			$spreadsheet_id = isset( $rule['spreadsheet_id'] ) ? trim( sanitize_text_field( (string) $rule['spreadsheet_id'] ) ) : '';
			$sheet_name     = isset( $rule['sheet_name'] ) ? trim( sanitize_text_field( (string) $rule['sheet_name'] ) ) : '';

			if ( '' === $provider || ! isset( $choices[ $provider ] ) ) {
				continue;
			}
			if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
				continue;
			}
			if ( '' === $sheet_name ) {
				continue;
			}
			if ( '' === $form_id ) {
				$form_id = '*';
			}
			$form_id    = substr( preg_replace( '/[^A-Za-z0-9_*, \-]/', '', $form_id ), 0, 100 );
			$sheet_name = substr( $sheet_name, 0, 100 );

			$lookup_column = isset( $rule['lookup_column'] ) ? trim( sanitize_text_field( (string) $rule['lookup_column'] ) ) : '_wpsus_id';
			if ( strlen( $lookup_column ) > 100 ) {
				$lookup_column = substr( $lookup_column, 0, 100 );
			}

			$mapping = array();
			if ( ! empty( $rule['mapping'] ) && is_array( $rule['mapping'] ) ) {
				foreach ( $rule['mapping'] as $map ) {
					if ( ! is_array( $map ) || count( $mapping ) >= 100 ) {
						continue;
					}
					$source = isset( $map['source'] ) ? trim( sanitize_text_field( (string) $map['source'] ) ) : '';
					$target = isset( $map['target'] ) ? trim( sanitize_text_field( (string) $map['target'] ) ) : '';
					if ( '' === $source || '' === $target ) {
						continue;
					}
					$mapping[] = array(
						'source' => substr( $source, 0, 100 ),
						'target' => substr( $target, 0, 100 ),
					);
				}
			}

			$clean[] = array(
				'enabled'             => ! empty( $rule['enabled'] ) ? 1 : 0,
				'provider'            => $provider,
				'form_id'             => $form_id,
				'spreadsheet_id'      => $spreadsheet_id,
				'sheet_name'          => $sheet_name,
				'mapping'             => $mapping,
				'auto_map'            => ! empty( $rule['auto_map'] ) ? 1 : 0,
				'lookup_column'       => $lookup_column,
				'auto_create_tab'     => ! empty( $rule['auto_create_tab'] ) ? 1 : 0,
				'include_timestamp'   => ! empty( $rule['include_timestamp'] ) ? 1 : 0,
				'include_page_url'    => ! empty( $rule['include_page_url'] ) ? 1 : 0,
				'include_form_source' => ! empty( $rule['include_form_source'] ) ? 1 : 0,
				'include_ai_summary'  => ! empty( $rule['include_ai_summary'] ) ? 1 : 0,
			);
		}

		return $clean;
	}

	/**
	 * AJAX: create a new spreadsheet, or add a new tab to an existing spreadsheet.
	 *
	 * @return void
	 */
	public function ajax_create_sheet() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			// Only admins may add security log rows. Other users must not fill the log.
			if ( current_user_can( 'manage_options' ) ) {
				WPSUS_Sync_Log::add(
					array(
						'source'        => 'security',
						'form_provider' => 'security',
						'form_title'    => 'Create sheet request',
						'status'        => 'failed',
						'message'       => __( 'Blocked create-sheet request: missing or invalid security token (nonce).', 'wp-sheets-universal-sync' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$mode           = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'create';
		$title          = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$sheet_name     = isset( $_POST['sheet_name'] ) ? sanitize_text_field( wp_unslash( $_POST['sheet_name'] ) ) : '';
		$spreadsheet_id = isset( $_POST['spreadsheet_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['spreadsheet_id'] ) ) ) : '';

		$sheets = new WPSUS_Google_Sheets();

		if ( 'add' === $mode ) {
			$result     = $sheets->add_sheet( $spreadsheet_id, $sheet_name );
			$log_title  = 'Add Sheet Tab';
			$log_source = 'google';
		} else {
			$result     = $sheets->create_spreadsheet( $title, $sheet_name );
			$log_title  = 'Create Spreadsheet';
			$log_source = 'google';
		}

		if ( is_wp_error( $result ) ) {
			WPSUS_Sync_Log::add(
				array(
					'source'         => $log_source,
					'form_provider'  => 'google_sheets',
					'form_title'     => $log_title,
					'spreadsheet_id' => $spreadsheet_id,
					'sheet_name'     => $sheet_name,
					'status'         => 'failed',
					'message'        => $result->get_error_message(),
				)
			);
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$already = ! empty( $result['already_exists'] );
		if ( 'add' === $mode ) {
			$message = $already
				/* translators: %s: tab name. */
				? sprintf( __( 'The tab "%s" already exists in this spreadsheet. Use it in your rule.', 'wp-sheets-universal-sync' ), $result['sheet_name'] )
				/* translators: %s: tab name. */
				: sprintf( __( 'Tab "%s" added to the spreadsheet.', 'wp-sheets-universal-sync' ), $result['sheet_name'] );
		} else {
			$message = __( 'Spreadsheet created with one tab. The Spreadsheet ID is filled in the Test Connection box below.', 'wp-sheets-universal-sync' );
		}

		WPSUS_Sync_Log::add(
			array(
				'source'         => $log_source,
				'form_provider'  => 'google_sheets',
				'form_title'     => $log_title,
				'spreadsheet_id' => $result['spreadsheet_id'],
				'sheet_name'     => $result['sheet_name'],
				'status'         => 'success',
				'message'        => $message,
			)
		);

		wp_send_json_success(
			array(
				'message'         => $message,
				'spreadsheet_id'  => $result['spreadsheet_id'],
				'spreadsheet_url' => $result['spreadsheet_url'],
				'sheet_name'      => $result['sheet_name'],
				'already_exists'  => $already,
			)
		);
	}

	/**
	 * AJAX: list, add, rename, delete, or move sheet columns (row 1 headers).
	 *
	 * @return void
	 */
	public function ajax_columns() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				WPSUS_Sync_Log::add(
					array(
						'source'        => 'security',
						'form_provider' => 'security',
						'form_title'    => 'Column request',
						'status'        => 'failed',
						'message'       => __( 'Blocked column request: missing or invalid security token (nonce).', 'wp-sheets-universal-sync' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$op             = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'list';
		$spreadsheet_id = isset( $_POST['spreadsheet_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['spreadsheet_id'] ) ) ) : '';
		$sheet_name     = isset( $_POST['sheet_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['sheet_name'] ) ) ) : '';
		$index          = isset( $_POST['index'] ) ? intval( $_POST['index'] ) : 0;
		$header         = isset( $_POST['header'] ) ? sanitize_text_field( wp_unslash( $_POST['header'] ) ) : '';
		$direction      = isset( $_POST['direction'] ) ? sanitize_key( wp_unslash( $_POST['direction'] ) ) : 'down';

		$sheets  = new WPSUS_Google_Sheets();
		$message = '';

		switch ( $op ) {
			case 'add':
				$result  = $sheets->add_column( $spreadsheet_id, $sheet_name, $header );
				/* translators: %s: column name. */
				$message = sprintf( __( 'Column "%s" added.', 'wp-sheets-universal-sync' ), trim( $header ) );
				break;
			case 'edit':
				$result  = $sheets->rename_column( $spreadsheet_id, $sheet_name, $index, $header );
				/* translators: %s: column name. */
				$message = sprintf( __( 'Column renamed to "%s".', 'wp-sheets-universal-sync' ), trim( $header ) );
				break;
			case 'delete':
				$result  = $sheets->delete_column( $spreadsheet_id, $sheet_name, $index );
				$message = __( 'Column deleted.', 'wp-sheets-universal-sync' );
				break;
			case 'move':
				$result  = $sheets->move_column( $spreadsheet_id, $sheet_name, $index, $direction );
				$message = 'up' === $direction ? __( 'Column moved left.', 'wp-sheets-universal-sync' ) : __( 'Column moved right.', 'wp-sheets-universal-sync' );
				break;
			case 'list':
			default:
				$result  = $sheets->get_columns( $spreadsheet_id, $sheet_name );
				$message = '';
				break;
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => $message,
				'headers' => array_values( array_map( 'strval', (array) $result ) ),
			)
		);
	}

	/**
	 * AJAX: view, clear, or download the data of a sheet tab.
	 *
	 * @return void
	 */
	public function ajax_sheet_data() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				WPSUS_Sync_Log::add(
					array(
						'source'        => 'security',
						'form_provider' => 'security',
						'form_title'    => 'Sheet data request',
						'status'        => 'failed',
						'message'       => __( 'Blocked sheet data request: missing or invalid security token (nonce).', 'wp-sheets-universal-sync' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$op             = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'view';
		$spreadsheet_id = isset( $_POST['spreadsheet_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['spreadsheet_id'] ) ) ) : '';
		$sheet_name     = isset( $_POST['sheet_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['sheet_name'] ) ) ) : '';
		$keep_header    = isset( $_POST['keep_header'] ) && '1' === (string) sanitize_key( wp_unslash( $_POST['keep_header'] ) );

		$sheets = new WPSUS_Google_Sheets();

		if ( 'clear' === $op ) {
			$result = $sheets->clear_sheet( $spreadsheet_id, $sheet_name, $keep_header );

			if ( is_wp_error( $result ) ) {
				WPSUS_Sync_Log::add(
					array(
						'source'         => 'google',
						'form_provider'  => 'google_sheets',
						'form_title'     => 'Clear Sheet',
						'spreadsheet_id' => $spreadsheet_id,
						'sheet_name'     => $sheet_name,
						'status'         => 'failed',
						'message'        => $result->get_error_message(),
					)
				);
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}

			$message = $keep_header
				? __( 'Sheet data cleared. The header row (row 1) is kept.', 'wp-sheets-universal-sync' )
				: __( 'Sheet data cleared. The whole tab is now empty.', 'wp-sheets-universal-sync' );

			WPSUS_Sync_Log::add(
				array(
					'source'         => 'google',
					'form_provider'  => 'google_sheets',
					'form_title'     => 'Clear Sheet',
					'spreadsheet_id' => $spreadsheet_id,
					'sheet_name'     => $sheet_name,
					'status'         => 'success',
					'message'        => $message,
				)
			);

			wp_send_json_success( array( 'message' => $message ) );
		}

		$result = $sheets->get_values( $spreadsheet_id, $sheet_name );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$rows      = $result['rows'];
		$truncated = ! empty( $result['truncated'] );

		if ( 'download' === $op ) {
			$filename = sanitize_file_name( $sheet_name . '.csv' );
			if ( '' === $filename || '.csv' === $filename ) {
				$filename = 'sheet.csv';
			}

			/* translators: %d: number of rows. */
			$message = sprintf( __( 'Downloaded %d rows as a CSV file.', 'wp-sheets-universal-sync' ), count( $rows ) );

			wp_send_json_success(
				array(
					'message'  => $message,
					'filename' => $filename,
					'csv'      => $this->rows_to_csv( $rows ),
				)
			);
		}

		if ( $truncated ) {
			/* translators: %d: maximum number of rows shown. */
			$message = sprintf( __( 'Showing the first %d rows. This tab has more rows.', 'wp-sheets-universal-sync' ), count( $rows ) );
		} else {
			/* translators: %d: number of rows. */
			$message = sprintf( __( '%d rows loaded.', 'wp-sheets-universal-sync' ), count( $rows ) );
		}

		wp_send_json_success(
			array(
				'message'   => $message,
				'rows'      => $rows,
				'truncated' => $truncated,
			)
		);
	}

	/**
	 * Build CSV text from sheet rows. Short rows are padded to the widest row.
	 *
	 * @param array $rows Sheet rows.
	 * @return string
	 */
	private function rows_to_csv( array $rows ) {
		if ( empty( $rows ) ) {
			return '';
		}

		$width = 0;
		foreach ( $rows as $row ) {
			$width = max( $width, count( $row ) );
		}

		$handle = fopen( 'php://temp', 'r+' );
		if ( false === $handle ) {
			return '';
		}

				foreach ( $rows as $row ) {
			$row = array_values( $row );
			while ( count( $row ) < $width ) {
				$row[] = '';
			}
			$cells = array();
			foreach ( $row as $cell ) {
				$cells[] = $this->escape_csv_cell( (string) $cell );
			}
			fputcsv( $handle, $cells, ',', '"', '\\' );
		}


		rewind( $handle );
		$csv = stream_get_contents( $handle );
		fclose( $handle );

		return false === $csv ? '' : $csv;
	}

	/**
	 * Stop spreadsheet tools from running formulas in downloaded CSV files.
	 * A cell that starts with =, +, -, @, tab, or carriage return gets a leading apostrophe.
	 *
	 * @param string $cell Cell text.
	 * @return string
	 */
	private function escape_csv_cell( $cell ) {
		if ( WPSUS_Google_Sheets::needs_formula_escape( $cell ) ) {
			return "'" . $cell;
		}
		return $cell;
	}

	/**
	 * AJAX: send one test row to verify the connection.
	 *
	 * @return void
	 */
	public function ajax_send_test() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			// Only admins may add security log rows. A bad nonce can be sent by any logged-in user.
			if ( current_user_can( 'manage_options' ) ) {
				WPSUS_Sync_Log::add(
					array(
						'source'        => 'security',
						'form_provider' => 'security',
						'form_title'    => 'Test row request',
						'status'        => 'failed',
						'message'       => __( 'Blocked test-row request: missing or invalid security token (nonce).', 'wp-sheets-universal-sync' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$spreadsheet_id = isset( $_POST['spreadsheet_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['spreadsheet_id'] ) ) ) : '';
		$sheet_name     = isset( $_POST['sheet_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['sheet_name'] ) ) ) : '';

		if ( '' === $spreadsheet_id || '' === $sheet_name ) {
			wp_send_json_error( array( 'message' => __( 'Enter the Spreadsheet ID and Sheet name first.', 'wp-sheets-universal-sync' ) ), 400 );
		}

		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) ), 400 );
		}

		$sheets = new WPSUS_Google_Sheets();
		$values = array(
			'WPSUS Test Row',
			current_time( 'mysql', true ),
			'Connection OK',
			home_url( '/' ),
		);

		$result = $sheets->append_row(
			$spreadsheet_id,
			$sheet_name,
			$values,
			array(
				'form_provider' => 'test',
				'form_id'       => 'test',
				'form_title'    => 'Test Row',
			)
		);

		if ( is_wp_error( $result ) ) {
			WPSUS_Sync_Log::add(
				array(
					'source'         => 'test',
					'form_provider'  => 'test',
					'form_id'        => 'test',
					'form_title'     => 'Test Row',
					'spreadsheet_id' => $spreadsheet_id,
					'sheet_name'     => $sheet_name,
					'status'         => 'failed',
					'message'        => $result->get_error_message(),
				)
			);
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		WPSUS_Sync_Log::add(
			array(
				'source'         => 'test',
				'form_provider'  => 'test',
				'form_id'        => 'test',
				'form_title'     => 'Test Row',
				'spreadsheet_id' => $spreadsheet_id,
				'sheet_name'     => $sheet_name,
				'status'         => 'success',
				'message'        => __( 'Test row appended successfully.', 'wp-sheets-universal-sync' ),
			)
		);

		wp_send_json_success( array( 'message' => __( 'Test row sent. Check your Google Sheet.', 'wp-sheets-universal-sync' ) ) );
	}
}
