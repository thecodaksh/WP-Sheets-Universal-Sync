<?php
/**
 * Admin pages: Summary, Sync Rules, Settings, Help, Sync Logs and the Setup Wizard.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Admin_UI {

	const WIZARD_STEPS = 6;

	/**
	 * Settings handler (sanitizers and AJAX).
	 *
	 * @var WPSUS_Settings
	 */
	private $settings;

	/**
	 * Form manager.
	 *
	 * @var WPSUS_Form_Manager
	 */
	private $manager;

	/**
	 * Screen hooks of this plugin's admin pages.
	 *
	 * @var string[]
	 */
	private $page_hooks = array();

	/**
	 * Constructor.
	 *
	 * @param WPSUS_Settings     $settings Settings handler.
	 * @param WPSUS_Form_Manager $manager  Form manager.
	 */
	public function __construct( $settings, $manager ) {
		$this->settings = $settings;
		$this->manager  = $manager;

		add_action( 'admin_menu', array( $this, 'add_menu_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_wizard_post' ) );
		add_action( 'admin_init', array( $this, 'handle_oauth_actions' ) );
		add_action( 'admin_init', array( $this, 'handle_relaunch' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_wizard' ), 30 );
		add_action( 'wp_ajax_wpsus_get_forms', array( $this, 'ajax_get_forms' ) );
		add_action( 'wp_ajax_wpsus_get_fields', array( $this, 'ajax_get_fields' ) );
		add_action( 'wp_ajax_wpsus_get_spreadsheets', array( $this, 'ajax_get_spreadsheets' ) );
		add_action( 'wp_ajax_wpsus_get_sheet_tabs', array( $this, 'ajax_get_sheet_tabs' ) );
	}

	/* ---------------------------------------------------------------------
	 * Menu and assets
	 * ----------------------------------------------------------------- */

	/**
	 * Register menu pages.
	 *
	 * @return void
	 */
	public function add_menu_pages() {
		$cap  = 'manage_options';
		$main = add_menu_page(
			__( 'Sheets Sync Summary', 'wp-sheets-universal-sync' ),
			__( 'Sheets Sync', 'wp-sheets-universal-sync' ),
			$cap,
			WPSUS_Settings::DASHBOARD_SLUG,
			array( $this, 'render_summary_page' ),
			'dashicons-editor-table',
			80
		);

		$pages = array(
			$main,
			add_submenu_page( WPSUS_Settings::DASHBOARD_SLUG, __( 'Summary', 'wp-sheets-universal-sync' ), __( 'Summary', 'wp-sheets-universal-sync' ), $cap, WPSUS_Settings::DASHBOARD_SLUG, array( $this, 'render_summary_page' ) ),
			add_submenu_page( WPSUS_Settings::DASHBOARD_SLUG, __( 'Sync Rules', 'wp-sheets-universal-sync' ), __( 'Sync Rules', 'wp-sheets-universal-sync' ), $cap, WPSUS_Settings::RULES_SLUG, array( $this, 'render_rules_page' ) ),
			add_submenu_page( WPSUS_Settings::DASHBOARD_SLUG, __( 'Settings', 'wp-sheets-universal-sync' ), __( 'Settings', 'wp-sheets-universal-sync' ), $cap, WPSUS_Settings::PAGE_SLUG, array( $this, 'render_settings_page' ) ),
			add_submenu_page( WPSUS_Settings::DASHBOARD_SLUG, __( 'Help', 'wp-sheets-universal-sync' ), __( 'Help', 'wp-sheets-universal-sync' ), $cap, WPSUS_Settings::HELP_SLUG, array( $this, 'render_help_page' ) ),
			add_submenu_page( WPSUS_Settings::DASHBOARD_SLUG, __( 'Sync Logs', 'wp-sheets-universal-sync' ), __( 'Sync Logs', 'wp-sheets-universal-sync' ), $cap, WPSUS_Settings::LOGS_SLUG, array( $this, 'render_logs_page' ) ),
		);

		// Hidden setup wizard page.
		$wizard = add_submenu_page( '', __( 'Setup Wizard', 'wp-sheets-universal-sync' ), '', $cap, WPSUS_Settings::WIZARD_SLUG, array( $this, 'render_wizard_page' ) );

		// Hidden Google OAuth callback page (redirect URI for the Google Cloud OAuth client).
		add_submenu_page( '', __( 'Google OAuth', 'wp-sheets-universal-sync' ), '', $cap, WPSUS_Google_OAuth::OAUTH_SLUG, array( $this, 'render_oauth_callback_page' ) );

		foreach ( $pages as $hook ) {
			if ( is_string( $hook ) && '' !== $hook ) {
				$this->page_hooks[] = $hook;
			}
		}
		if ( is_string( $wizard ) && '' !== $wizard ) {
			$this->page_hooks[] = $wizard;
		}
	}

	/**
	 * Enqueue admin CSS and JS only on plugin pages.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( ! in_array( $hook, $this->page_hooks, true ) ) {
			return;
		}

		wp_enqueue_style( 'wpsus-admin', WPSUS_PLUGIN_URL . 'assets/css/admin.css', array(), WPSUS_VERSION );
		wp_enqueue_script( 'wpsus-admin', WPSUS_PLUGIN_URL . 'assets/js/admin.js', array(), WPSUS_VERSION, true );
		wp_localize_script(
			'wpsus-admin',
			'wpsusAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wpsus_admin_nonce' ),
				'i18n'    => array(
					'sending'      => __( 'Sending test row…', 'wp-sheets-universal-sync' ),
					'success'      => __( 'Test row sent. Check your Google Sheet.', 'wp-sheets-universal-sync' ),
					'error'        => __( 'Test failed. See Sync Logs for the full error.', 'wp-sheets-universal-sync' ),
					'emptyFields'  => __( 'Enter the Spreadsheet ID and Sheet name first.', 'wp-sheets-universal-sync' ),
					'confirmClear' => __( 'Delete all log entries? This also removes their signatures.', 'wp-sheets-universal-sync' ),
					'copied'       => __( 'Copied!', 'wp-sheets-universal-sync' ),
					'creating'     => __( 'Working on your Google Sheet…', 'wp-sheets-universal-sync' ),
					'createEmpty'  => __( 'Enter a name for the new spreadsheet first.', 'wp-sheets-universal-sync' ),
					'addEmpty'     => __( 'Enter the Spreadsheet ID and the new tab name first.', 'wp-sheets-universal-sync' ),
					'openSheet'    => __( 'Open spreadsheet', 'wp-sheets-universal-sync' ),
					'createError'  => __( 'Could not create the sheet. See Sync Logs for the full error.', 'wp-sheets-universal-sync' ),
					'loadingCols'  => __( 'Loading columns…', 'wp-sheets-universal-sync' ),
					'noHeaders'    => __( 'No headers found in row 1 of this tab. Add a column to start.', 'wp-sheets-universal-sync' ),
					'confirmDeleteColumn' => __( 'Delete this column and all of its data?', 'wp-sheets-universal-sync' ),
					'columnsError' => __( 'Column action failed. See the error above.', 'wp-sheets-universal-sync' ),
					'loadingData'  => __( 'Loading sheet data…', 'wp-sheets-universal-sync' ),
					'noData'       => __( 'This tab has no data yet.', 'wp-sheets-universal-sync' ),
					'confirmClearSheet' => __( 'Clear the data in this sheet? This cannot be undone.', 'wp-sheets-universal-sync' ),
					'dataError'    => __( 'Sheet data action failed. See the error above.', 'wp-sheets-universal-sync' ),
					'pickProvider' => __( 'Select a form plugin and form first', 'wp-sheets-universal-sync' ),
					'loadingFields' => __( 'Loading form fields…', 'wp-sheets-universal-sync' ),
					'selectField'  => __( '— Select form field —', 'wp-sheets-universal-sync' ),
					'noFields'     => __( 'No fields found for this form. Pick another form.', 'wp-sheets-universal-sync' ),
					'savedField'   => __( 'Saved field', 'wp-sheets-universal-sync' ),
					'loadingSheets' => __( 'Loading spreadsheets…', 'wp-sheets-universal-sync' ),
					'pickSheet'    => __( '— Pick a spreadsheet —', 'wp-sheets-universal-sync' ),
					'noSheets'     => __( 'No spreadsheets found. Paste the ID above.', 'wp-sheets-universal-sync' ),
					'sheetsError'  => __( 'Could not load spreadsheets. Paste the ID above.', 'wp-sheets-universal-sync' ),
					'pickSheetFirst' => __( 'Pick a spreadsheet first', 'wp-sheets-universal-sync' ),
					'badSheetId'   => __( 'Spreadsheet ID is not valid', 'wp-sheets-universal-sync' ),
					'loadingTabs'  => __( 'Loading tabs…', 'wp-sheets-universal-sync' ),
					'pickTab'      => __( '— Pick a tab —', 'wp-sheets-universal-sync' ),
					'noTabs'       => __( 'No tabs found. Type the tab name above.', 'wp-sheets-universal-sync' ),
					'tabsError'    => __( 'Could not load tabs. Type the tab name above.', 'wp-sheets-universal-sync' ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Wizard state and URL helpers
	 * ----------------------------------------------------------------- */

	/**
	 * Current wizard state. Existing installs with rules count as complete.
	 *
	 * @return array{completed:int,step:int}
	 */
	public static function wizard_state() {
		$state = get_option( WPSUS_Settings::WIZARD_OPTION, null );
		if ( is_array( $state ) ) {
			return wp_parse_args(
				$state,
				array(
					'completed' => 0,
					'step'      => 1,
				)
			);
		}

		$rules = get_option( WPSUS_Settings::RULES_OPTION, array() );
		return array(
			'completed' => ! empty( $rules ) ? 1 : 0,
			'step'      => 1,
		);
	}

	/**
	 * Mark the wizard as done.
	 *
	 * @return void
	 */
	private function complete_wizard() {
		delete_transient( $this->errors_key() );
		update_option( WPSUS_Settings::WIZARD_OPTION, array( 'completed' => 1, 'step' => 1 ), false );
	}

	/**
	 * Save the current wizard step.
	 *
	 * @param int $step Step number.
	 * @return void
	 */
	private function set_wizard_step( $step ) {
		$step = max( 1, min( self::WIZARD_STEPS, absint( $step ) ) );
		update_option( WPSUS_Settings::WIZARD_OPTION, array( 'completed' => 0, 'step' => $step ), false );
	}

	/**
	 * URL of one admin page.
	 *
	 * @param string $slug Page slug.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	private function page_url( $slug, $args = array() ) {
		$args = array_merge( array( 'page' => $slug ), $args );
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Transient key for wizard error messages of the current user.
	 *
	 * @return string
	 */
	private function errors_key() {
		return 'wpsus_wizard_err_' . get_current_user_id();
	}

	/**
	 * Store wizard error messages for the next request.
	 *
	 * @param string[] $messages Messages.
	 * @return void
	 */
	private function set_wizard_errors( $messages ) {
		set_transient( $this->errors_key(), array_values( array_map( 'strval', $messages ) ), 120 );
	}

	/**
	 * Read and remove wizard error messages.
	 *
	 * @return string[]
	 */
	private function pull_wizard_errors() {
		$messages = get_transient( $this->errors_key() );
		delete_transient( $this->errors_key() );
		return is_array( $messages ) ? $messages : array();
	}

	/**
	 * Stop and redirect safely.
	 *
	 * @param string $url Target URL.
	 * @return void
	 */
	private function redirect( $url ) {
		wp_safe_redirect( $url );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Wizard POST handling and first-run redirect
	 * ----------------------------------------------------------------- */

	/**
	 * Process wizard form posts (nonce + capability checked).
	 *
	 * @return void
	 */
	public function handle_wizard_post() {
		if ( empty( $_POST['wpsus_wizard_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked below.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'wpsus_wizard', 'wpsus_wizard_nonce' );

		$action = sanitize_key( wp_unslash( $_POST['wpsus_wizard_action'] ) );
		$step   = isset( $_POST['wpsus_wizard_step'] ) ? absint( $_POST['wpsus_wizard_step'] ) : 1;
		$step   = max( 1, min( self::WIZARD_STEPS, $step ) );
		$skip   = ! empty( $_POST['wpsus_wizard_skip'] );

		if ( 'skip_all' === $action || 'finish' === $action ) {
			$this->complete_wizard();
			$this->redirect( $this->page_url( WPSUS_Settings::DASHBOARD_SLUG ) );
		}

		if ( 'step' !== $action ) {
			return;
		}

		if ( $skip ) {
			if ( 1 === $step || self::WIZARD_STEPS === $step ) {
				$this->complete_wizard();
				$this->redirect( $this->page_url( WPSUS_Settings::DASHBOARD_SLUG ) );
			}
			$next_step = min( self::WIZARD_STEPS, $step + 1 );
			$this->set_wizard_step( $next_step );
			$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => $next_step ) ) );
		}

		$next = min( self::WIZARD_STEPS, $step + 1 );

		switch ( $step ) {
			case 2:
				$connect = ! empty( $_POST['wpsus_wizard_oauth_connect'] );
				$raw     = isset( $_POST['wpsus_settings'] ) && is_array( $_POST['wpsus_settings'] ) ? wp_unslash( $_POST['wpsus_settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_settings().
				if ( $connect ) {
					$raw['connection_mode'] = 'oauth';
				}
				$clean = $this->settings->sanitize_settings( $raw );
				update_option( WPSUS_Settings::OPTION, $clean, false );

				$errors = get_settings_errors( WPSUS_Settings::OPTION );
				if ( ! empty( $errors ) ) {
					$messages = array();
					foreach ( $errors as $error ) {
						$messages[] = isset( $error['message'] ) ? (string) $error['message'] : '';
					}
					$this->set_wizard_errors( $messages );
					$this->set_wizard_step( 2 );
					$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 2 ) ) );
				}

				if ( $connect ) {
					if ( ! WPSUS_Google_OAuth::is_client_configured() ) {
						$this->set_wizard_errors( array( __( 'Enter the Google Client ID and Client Secret first, then click Connect with Google.', 'wp-sheets-universal-sync' ) ) );
						$this->set_wizard_step( 2 );
						$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 2 ) ) );
					}
					$auth_url = WPSUS_Google_OAuth::authorize_url( 'wizard' );
					if ( is_wp_error( $auth_url ) ) {
						$this->set_wizard_errors( array( $auth_url->get_error_message() ) );
						$this->set_wizard_step( 2 );
						$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 2 ) ) );
					}
					$this->set_wizard_step( 2 );
					wp_redirect( $auth_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed Google OAuth endpoint.
					exit;
				}

				if ( ! WPSUS_Settings::is_connection_ready( $clean ) ) {
					$message = ( 'oauth' === $clean['connection_mode'] )
						? __( 'Click Connect with Google to finish the sign-in for OAuth mode.', 'wp-sheets-universal-sync' )
						: __( 'Add the Apps Script URL or the Service Account JSON for the selected mode.', 'wp-sheets-universal-sync' );
					$this->set_wizard_errors( array( $message ) );
					$this->set_wizard_step( 2 );
					$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 2 ) ) );
				}
				break;

			case 4:
				$posted = isset( $_POST['wpsus_rules'] ) && is_array( $_POST['wpsus_rules'] ) ? wp_unslash( $_POST['wpsus_rules'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_rules().
				$clean  = $this->settings->sanitize_rules( $posted );

				if ( empty( $clean ) ) {
					$this->set_wizard_errors( array( __( 'Fill the Form provider, Spreadsheet ID and Sheet / Tab name. The rule was not saved.', 'wp-sheets-universal-sync' ) ) );
					$this->set_wizard_step( 4 );
					$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 4 ) ) );
				}

				$existing = get_option( WPSUS_Settings::RULES_OPTION, array() );
				$existing = is_array( $existing ) ? $existing : array();
				$existing[] = $clean[0];
				update_option( WPSUS_Settings::RULES_OPTION, array_values( $existing ), false );
				break;

			case 5:
				$raw   = isset( $_POST['wpsus_ai'] ) && is_array( $_POST['wpsus_ai'] ) ? wp_unslash( $_POST['wpsus_ai'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in WPSUS_AI::sanitize_settings().
				$clean = WPSUS_AI::sanitize_settings( $raw );
				update_option( WPSUS_AI::OPTION, $clean, false );

				$errors = get_settings_errors( WPSUS_AI::OPTION );
				if ( ! empty( $errors ) ) {
					$messages = array();
					foreach ( $errors as $error ) {
						$messages[] = isset( $error['message'] ) ? (string) $error['message'] : '';
					}
					$this->set_wizard_errors( $messages );
					$this->set_wizard_step( 5 );
					$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 5 ) ) );
				}
				break;

			case 6:
				$this->complete_wizard();
				$this->redirect( $this->page_url( WPSUS_Settings::DASHBOARD_SLUG ) );
				break;
		}

		$this->set_wizard_step( $next );
		$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => $next ) ) );
	}

	/**
	 * "Relaunch wizard" button handler.
	 *
	 * @return void
	 */
	public function handle_relaunch() {
		if ( empty( $_POST['wpsus_relaunch_wizard'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked below.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'wpsus_relaunch_wizard', 'wpsus_relaunch_nonce' );
		$this->set_wizard_step( 1 );
		$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 1 ) ) );
	}

	/**
	 * Start or stop the Google OAuth connection from the wizard or Settings.
	 *
	 * @return void
	 */
	public function handle_oauth_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_POST['wpsus_oauth_start'] ) && isset( $_POST['wpsus_oauth_nonce'] ) ) {
			check_admin_referer( 'wpsus_oauth_start', 'wpsus_oauth_nonce' );

			$return = isset( $_POST['wpsus_oauth_return'] ) ? sanitize_key( wp_unslash( $_POST['wpsus_oauth_return'] ) ) : 'settings';
			$return = in_array( $return, array( 'wizard', 'settings' ), true ) ? $return : 'settings';

			$raw   = WPSUS_Settings::get_settings();
			$raw['connection_mode'] = 'oauth';
			if ( isset( $_POST['wpsus_oauth_client_id'] ) ) {
				$raw['oauth_client_id'] = sanitize_text_field( wp_unslash( $_POST['wpsus_oauth_client_id'] ) );
			}
			if ( isset( $_POST['wpsus_oauth_client_secret'] ) ) {
				$raw['oauth_client_secret'] = sanitize_text_field( wp_unslash( $_POST['wpsus_oauth_client_secret'] ) );
			}
			if ( ! empty( $_POST['wpsus_oauth_clear_secret'] ) ) {
				$raw['clear_oauth_client_secret'] = '1';
			}

			$clean = $this->settings->sanitize_settings( $raw );
			update_option( WPSUS_Settings::OPTION, $clean, false );

			$errors = get_settings_errors( WPSUS_Settings::OPTION );
			if ( ! empty( $errors ) ) {
				$message = isset( $errors[0]['message'] ) ? (string) $errors[0]['message'] : __( 'Check the Google Client ID and Client Secret.', 'wp-sheets-universal-sync' );
				WPSUS_Google_OAuth::set_notice( 'error', $message );
				$this->redirect_oauth_target( $return );
			}

			$auth_url = WPSUS_Google_OAuth::authorize_url( $return );
			if ( is_wp_error( $auth_url ) ) {
				WPSUS_Google_OAuth::set_notice( 'error', $auth_url->get_error_message() );
				$this->redirect_oauth_target( $return );
			}

			wp_redirect( $auth_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed Google OAuth endpoint.
			exit;
		}

		if ( isset( $_POST['wpsus_oauth_disconnect'] ) && isset( $_POST['wpsus_oauth_disconnect_nonce'] ) ) {
			check_admin_referer( 'wpsus_oauth_disconnect', 'wpsus_oauth_disconnect_nonce' );

			$return = isset( $_POST['wpsus_oauth_return'] ) ? sanitize_key( wp_unslash( $_POST['wpsus_oauth_return'] ) ) : 'settings';
			$return = in_array( $return, array( 'wizard', 'settings' ), true ) ? $return : 'settings';

			WPSUS_Google_OAuth::disconnect();
			WPSUS_Google_OAuth::set_notice( 'success', __( 'Google account disconnected.', 'wp-sheets-universal-sync' ) );
			$this->redirect_oauth_target( $return );
		}
	}

	/**
	 * AJAX: list the forms of one provider for the Form ID picker.
	 *
	 * @return void
	 */
	public function ajax_get_forms() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$slug      = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		$providers = $this->manager->get_providers();
		if ( '' === $slug || ! isset( $providers[ $slug ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown form provider.', 'wp-sheets-universal-sync' ) ) );
		}

		$forms = array();
		try {
			$forms = $providers[ $slug ]->get_forms();
		} catch ( Throwable $e ) {
			unset( $e );
		}

		$clean = array();
		foreach ( (array) $forms as $form ) {
			if ( ! is_array( $form ) || empty( $form['id'] ) ) {
				continue;
			}
			$id    = (string) $form['id'];
			$title = isset( $form['title'] ) && '' !== (string) $form['title'] ? (string) $form['title'] : $id;
			$clean[] = array(
				'id'    => $id,
				'title' => $title,
			);
		}

		wp_send_json_success( array( 'forms' => $clean ) );
	}

	/**
	 * AJAX: list the fields of one form (or all forms) for the mapping field picker.
	 *
	 * @return void
	 */
	public function ajax_get_fields() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$slug      = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		$raw_ids   = isset( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : '';
		$providers = $this->manager->get_providers();
		if ( '' === $slug || ! isset( $providers[ $slug ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown form provider.', 'wp-sheets-universal-sync' ) ) );
		}

		$provider = $providers[ $slug ];
		if ( ! method_exists( $provider, 'get_form_fields' ) ) {
			wp_send_json_success( array( 'fields' => array() ) );
		}

		$ids = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $raw_ids ) ),
				static function ( $id ) {
					return '' !== $id && '*' !== $id;
				}
			)
		);

		if ( empty( $ids ) ) {
			// "*" or empty: collect the fields of every form, up to 50 forms.
			try {
				$forms = $provider->get_forms();
			} catch ( Throwable $e ) {
				$forms = array();
			}
			foreach ( array_slice( (array) $forms, 0, 50 ) as $form ) {
				if ( is_array( $form ) && ! empty( $form['id'] ) ) {
					$ids[] = (string) $form['id'];
				}
			}
		}

		$fields = array();
		$seen   = array();
		foreach ( array_slice( $ids, 0, 50 ) as $id ) {
			try {
				$list = $provider->get_form_fields( (string) $id );
			} catch ( Throwable $e ) {
				$list = array();
			}
			foreach ( (array) $list as $field ) {
				if ( ! is_array( $field ) || empty( $field['key'] ) ) {
					continue;
				}
				$key = (string) $field['key'];
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$fields[]     = array(
					'key'   => $key,
					'label' => isset( $field['label'] ) && '' !== (string) $field['label'] ? (string) $field['label'] : $key,
				);
			}
		}

		wp_send_json_success( array( 'fields' => $fields ) );
	}

	/**
	 * AJAX: list the spreadsheets in the connected Google account for the rule picker.
	 *
	 * @return void
	 */
	public function ajax_get_spreadsheets() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$sheets = new WPSUS_Google_Sheets();
		$list   = $sheets->list_spreadsheets();
		if ( is_wp_error( $list ) ) {
			wp_send_json_error( array( 'message' => $list->get_error_message() ) );
		}

		wp_send_json_success( array( 'spreadsheets' => $list ) );
	}

	/**
	 * AJAX: list the tab names of one spreadsheet for the rule picker.
	 *
	 * @return void
	 */
	public function ajax_get_sheet_tabs() {
		if ( ! check_ajax_referer( 'wpsus_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Reload the page and try again.', 'wp-sheets-universal-sync' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-sheets-universal-sync' ) ), 403 );
		}

		$spreadsheet_id = isset( $_POST['spreadsheet_id'] ) ? sanitize_text_field( wp_unslash( $_POST['spreadsheet_id'] ) ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $spreadsheet_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Spreadsheet ID format is not valid.', 'wp-sheets-universal-sync' ) ) );
		}

		$sheets = new WPSUS_Google_Sheets();
		$tabs   = $sheets->list_tabs( $spreadsheet_id );
		if ( is_wp_error( $tabs ) ) {
			wp_send_json_error( array( 'message' => $tabs->get_error_message() ) );
		}

		wp_send_json_success( array( 'tabs' => $tabs ) );
	}

	/**
	 * Redirect back to the wizard connection step or the Settings OAuth card.
	 *
	 * @param string $return wizard or settings.
	 * @return void
	 */
	private function redirect_oauth_target( $return ) {
		if ( 'wizard' === $return ) {
			$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 2 ) ) );
		}
		$this->redirect( $this->page_url( WPSUS_Settings::PAGE_SLUG ) . '#wpsus-oauth' );
	}

	/**
	 * Fallback body for the hidden OAuth callback page. The admin_init handler
	 * usually redirects before this runs.
	 *
	 * @return void
	 */
	public function render_oauth_callback_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap wpsus-app">
			<div class="wpsus-card">
				<h1><?php esc_html_e( 'Google sign-in', 'wp-sheets-universal-sync' ); ?></h1>
				<p><?php esc_html_e( 'The Google sign-in result was not processed. Go back and click Connect with Google again.', 'wp-sheets-universal-sync' ); ?></p>
				<p><a class="wpsus-btn wpsus-btn--primary" href="<?php echo esc_url( $this->page_url( WPSUS_Settings::PAGE_SLUG ) . '#wpsus-oauth' ); ?>"><?php esc_html_e( 'Open Settings', 'wp-sheets-universal-sync' ); ?></a></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Human label for one connection mode.
	 *
	 * @param string $mode Connection mode slug.
	 * @return string
	 */
	private function mode_label( $mode ) {
		if ( 'service_account' === $mode ) {
			return __( 'Service Account JSON', 'wp-sheets-universal-sync' );
		}
		if ( 'oauth' === $mode ) {
			return __( 'Google account (OAuth 2.0)', 'wp-sheets-universal-sync' );
		}
		return __( 'Apps Script Webhook', 'wp-sheets-universal-sync' );
	}

	/**
	 * Render the Google OAuth status box (connected email, or a hint).
	 *
	 * @return void
	 */
	private function render_oauth_status_box() {
		$connected = WPSUS_Google_OAuth::is_connected();
		$email     = WPSUS_Google_OAuth::get_email();
		if ( $connected ) :
			?>
			<div class="wpsus-oauth-box wpsus-oauth-box--ok">
				<span class="wpsus-oauth-box__icon"><?php $this->icon( 'check' ); ?></span>
				<div>
					<strong><?php esc_html_e( 'Google account connected', 'wp-sheets-universal-sync' ); ?></strong>
					<?php if ( '' !== $email ) : ?>
						<span class="wpsus-oauth-email"><?php echo esc_html( $email ); ?></span>
					<?php endif; ?>
					<p><?php esc_html_e( 'Rows go to the Google Sheets API with this account. Share each target sheet with this account (Editor access).', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>
			<?php
		else :
			?>
			<div class="wpsus-oauth-box">
				<span class="wpsus-oauth-box__icon"><?php $this->icon( 'shield' ); ?></span>
				<div>
					<strong><?php esc_html_e( 'Not connected', 'wp-sheets-universal-sync' ); ?></strong>
					<p><?php esc_html_e( 'Add the Client ID and Client Secret from your Google Cloud OAuth client (Web application type), then click Connect with Google.', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>
			<?php
		endif;
	}

	/**
	 * Warning shown when the site is not on HTTPS, which Google OAuth blocks.
	 *
	 * @return void
	 */
	private function render_oauth_https_warning() {
		if ( WPSUS_Google_OAuth::redirect_is_secure() ) {
			return;
		}
		?>
		<div class="wpsus-alert wpsus-alert--warning" role="alert">
			<p><?php esc_html_e( 'Google blocks sign-in from an http:// site. Open this site with https:// first (for example, enable SSL in Local or in your hosting panel), then try again. You can also use a manual connection mode below.', 'wp-sheets-universal-sync' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Google Cloud pages used in the setup checklists.
	 *
	 * @return array<string,string>
	 */
	private function google_cloud_links() {
		return array(
			'sheets_api'       => 'https://console.cloud.google.com/apis/library/sheets.googleapis.com',
			'drive_api'        => 'https://console.cloud.google.com/apis/library/drive.googleapis.com',
			'service_accounts' => 'https://console.cloud.google.com/iam-admin/serviceaccounts',
			'credentials'      => 'https://console.cloud.google.com/apis/credentials',
			'consent'          => 'https://console.cloud.google.com/apis/credentials/consent',
			'apps_script'      => 'https://script.google.com/home',
		);
	}

	/**
	 * Step-by-step Google Cloud checklist for Service Account JSON mode.
	 * Also shows the saved service account email with a copy button.
	 *
	 * @param bool $open Show the checklist expanded.
	 * @return void
	 */
	private function render_service_account_help_steps( $open = false ) {
		$settings = WPSUS_Settings::get_settings();
		$email    = WPSUS_Settings::get_service_account_email( $settings );
		$links    = $this->google_cloud_links();
		?>
		<details class="wpsus-oauth-help"<?php echo $open ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Google Cloud checklist: Service Account JSON (6 steps)', 'wp-sheets-universal-sync' ); ?></summary>
			<ol>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: Google Sheets API link. */
							__( 'Open %s and click Enable.', 'wp-sheets-universal-sync' ),
							'<a href="' . esc_url( $links['sheets_api'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Sheets API', 'wp-sheets-universal-sync' ) . '</a>'
						)
					);
					?>
				</li>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: Google Drive API link. */
							__( 'Optional: open %s and click Enable. The spreadsheet picker list needs it.', 'wp-sheets-universal-sync' ),
							'<a href="' . esc_url( $links['drive_api'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Drive API', 'wp-sheets-universal-sync' ) . '</a>'
						)
					);
					?>
				</li>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: Google Cloud service accounts link. */
							__( 'Open %s → Create service account. Give it a name, click Create and continue, then Done. You do not need to add a role.', 'wp-sheets-universal-sync' ),
							'<a href="' . esc_url( $links['service_accounts'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Service Accounts', 'wp-sheets-universal-sync' ) . '</a>'
						)
					);
					?>
				</li>
				<li><?php esc_html_e( 'Open the new service account → Keys → Add key → Create new key → JSON → Create. The key file downloads to your computer.', 'wp-sheets-universal-sync' ); ?></li>
				<li><?php esc_html_e( 'Paste the whole JSON file in the field above and save. The plugin shows the service account email below so you can copy it.', 'wp-sheets-universal-sync' ); ?></li>
				<li><?php esc_html_e( 'Open your Google Sheet → Share → paste the service account email → Editor → Send.', 'wp-sheets-universal-sync' ); ?></li>
			</ol>
			<?php if ( '' !== $email ) : ?>
				<div class="wpsus-tip">
					<?php $this->icon( 'check' ); ?>
					<span><?php esc_html_e( 'Share your target sheets with this service account email as Editor:', 'wp-sheets-universal-sync' ); ?></span>
				</div>
				<div class="wpsus-code">
					<button type="button" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm wpsus-copy" data-target="wpsus-sa-email"><?php esc_html_e( 'Copy email', 'wp-sheets-universal-sync' ); ?></button>
					<pre id="wpsus-sa-email"><?php echo esc_html( $email ); ?></pre>
				</div>
			<?php endif; ?>
			<div class="wpsus-tip">
				<?php $this->icon( 'shield' ); ?>
				<span><?php esc_html_e( 'Service accounts skip app verification and the "Google hasn\'t verified this app" screen. The key stays on your site and goes only to Google.', 'wp-sheets-universal-sync' ); ?></span>
			</div>
		</details>
		<?php
	}

	/**
	 * Setup instructions for the Google Cloud OAuth client.
	 *
	 * @param string $code_id Element ID for the redirect URI code block.
	 * @param bool   $open    Show the checklist expanded.
	 * @return void
	 */
	private function render_oauth_help_steps( $code_id = 'wpsus-oauth-redirect', $open = false ) {
		$links = $this->google_cloud_links();
		?>
		<details class="wpsus-oauth-help"<?php echo $open ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Google Cloud checklist: how to get the Client ID and Client Secret', 'wp-sheets-universal-sync' ); ?></summary>
			<?php $this->render_oauth_https_warning(); ?>
			<ol>
				<li><?php esc_html_e( 'Open console.cloud.google.com and select your project.', 'wp-sheets-universal-sync' ); ?></li>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: Google Sheets API link. */
							__( 'Open %s and click Enable.', 'wp-sheets-universal-sync' ),
							'<a href="' . esc_url( $links['sheets_api'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Sheets API', 'wp-sheets-universal-sync' ) . '</a>'
						)
					);
					?>
				</li>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: Google Drive API link. */
							__( 'Optional: open %s and click Enable. The spreadsheet picker list needs it.', 'wp-sheets-universal-sync' ),
							'<a href="' . esc_url( $links['drive_api'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Drive API', 'wp-sheets-universal-sync' ) . '</a>'
						)
					);
					?>
				</li>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: OAuth consent screen link. */
							__( 'Open %s. Pick External (or Internal for Workspace). Add your Google account as a test user while the app is in Testing.', 'wp-sheets-universal-sync' ),
							'<a href="' . esc_url( $links['consent'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'OAuth consent screen', 'wp-sheets-universal-sync' ) . '</a>'
						)
					);
					?>
				</li>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: Google Cloud credentials link. */
							__( 'Open %s → Create credentials → OAuth client ID → Web application.', 'wp-sheets-universal-sync' ),
							'<a href="' . esc_url( $links['credentials'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Credentials', 'wp-sheets-universal-sync' ) . '</a>'
						)
					);
					?>
				</li>
				<li>
					<?php esc_html_e( 'Add this Authorized redirect URI:', 'wp-sheets-universal-sync' ); ?>
					<div class="wpsus-code">
						<button type="button" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm wpsus-copy" data-target="<?php echo esc_attr( $code_id ); ?>"><?php esc_html_e( 'Copy URI', 'wp-sheets-universal-sync' ); ?></button>
						<pre id="<?php echo esc_attr( $code_id ); ?>"><?php echo esc_html( WPSUS_Google_OAuth::redirect_uri() ); ?></pre>
					</div>
				</li>
				<li><?php esc_html_e( 'Copy the Client ID and Client Secret into the fields above.', 'wp-sheets-universal-sync' ); ?></li>
			</ol>
			<div class="wpsus-tip">
				<?php $this->icon( 'alert' ); ?>
				<span><?php esc_html_e( 'Testing apps expire refresh tokens after 7 days. Publish the OAuth app to Production for a lasting connection.', 'wp-sheets-universal-sync' ); ?></span>
			</div>
		</details>
		<?php
	}

	/**
	 * Settings card: Google Cloud setup checklists for every connection mode.
	 *
	 * @return void
	 */
	private function render_cloud_checklist_card() {
		$settings = WPSUS_Settings::get_settings();
		$mode     = (string) $settings['connection_mode'];
		$links    = $this->google_cloud_links();
		?>
		<div class="wpsus-card" id="wpsus-cloud-checklist">
			<div class="wpsus-card__head">
				<div>
					<h2><?php esc_html_e( 'Google Cloud Setup Checklist', 'wp-sheets-universal-sync' ); ?></h2>
					<p><?php esc_html_e( 'Use the checklist for your connection mode. Each step opens the exact Google Cloud page.', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>
			<?php $this->render_service_account_help_steps( 'service_account' === $mode ); ?>
			<?php $this->render_oauth_help_steps( 'wpsus-cloud-oauth-uri', 'oauth' === $mode ); ?>
			<details class="wpsus-oauth-help"<?php echo 'webhook' === $mode ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Google Cloud checklist: Apps Script Webhook (3 steps)', 'wp-sheets-universal-sync' ); ?></summary>
				<ol>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: Google Apps Script link. */
								__( 'Open %s and click New project.', 'wp-sheets-universal-sync' ),
								'<a href="' . esc_url( $links['apps_script'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Apps Script', 'wp-sheets-universal-sync' ) . '</a>'
							)
						);
						?>
					</li>
					<li>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: Help page link. */
								__( 'Open the %s → Mode A and copy the ready script. Paste it in Code.gs, then click Deploy → New deployment → Web app. Use "Execute as: Me" and "Who has access: Anyone".', 'wp-sheets-universal-sync' ),
								'<a href="' . esc_url( $this->page_url( WPSUS_Settings::HELP_SLUG ) ) . '">' . esc_html__( 'Help page', 'wp-sheets-universal-sync' ) . '</a>'
							)
						);
						?>
					</li>
					<li><?php esc_html_e( 'Copy the Web App URL (ends with /exec) into the Apps Script Web App URL field above and save. Copy the Webhook shared secret into SHARED_SECRET in the script, list allowed Spreadsheet IDs, then deploy again. Share your sheet with the account that deployed the script (Editor).', 'wp-sheets-universal-sync' ); ?></li>
				</ol>
			</details>
		</div>
		<?php
	}

	/**
	 * Settings card: connect or disconnect the Google account (OAuth 2.0).
	 *
	 * @return void
	 */
	private function render_oauth_card() {
		$settings  = WPSUS_Settings::get_settings();
		$connected = WPSUS_Google_OAuth::is_connected();
		$notice    = WPSUS_Google_OAuth::pull_notice();
		$has_id    = '' !== trim( (string) $settings['oauth_client_id'] );
		$has_secret = '' !== trim( (string) $settings['oauth_client_secret'] );
		?>
		<div class="wpsus-card" id="wpsus-oauth">
			<div class="wpsus-card__head">
				<div>
					<h2><?php esc_html_e( 'Google Account (OAuth 2.0)', 'wp-sheets-universal-sync' ); ?></h2>
					<p><?php esc_html_e( 'One-click connect with your own Google Cloud OAuth client. No Service Account key needed. This card switches the connection mode to OAuth when the sign-in succeeds.', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>

			<?php if ( $notice ) : ?>
				<div class="wpsus-alert wpsus-alert--<?php echo esc_attr( $notice['type'] ); ?>" role="status"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>

			<?php $this->render_oauth_status_box(); ?>
			<?php $this->render_oauth_https_warning(); ?>

			<?php if ( $connected ) : ?>
				<form method="post" action="<?php echo esc_url( $this->page_url( WPSUS_Settings::PAGE_SLUG ) ); ?>" class="wpsus-form-actions">
					<?php wp_nonce_field( 'wpsus_oauth_disconnect', 'wpsus_oauth_disconnect_nonce' ); ?>
					<input type="hidden" name="wpsus_oauth_return" value="settings" />
					<button type="submit" name="wpsus_oauth_disconnect" value="1" class="wpsus-btn wpsus-btn--danger"><?php esc_html_e( 'Disconnect Google account', 'wp-sheets-universal-sync' ); ?></button>
				</form>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( $this->page_url( WPSUS_Settings::PAGE_SLUG ) ); ?>">
					<?php wp_nonce_field( 'wpsus_oauth_start', 'wpsus_oauth_nonce' ); ?>
					<input type="hidden" name="wpsus_oauth_return" value="settings" />
					<div class="wpsus-field">
						<label for="wpsus-oauth-client-id"><?php esc_html_e( 'Google Client ID', 'wp-sheets-universal-sync' ); ?></label>
						<input type="text" id="wpsus-oauth-client-id" class="code" name="wpsus_oauth_client_id" value="<?php echo esc_attr( (string) $settings['oauth_client_id'] ); ?>" placeholder="1234567890-abc.apps.googleusercontent.com" autocomplete="off" spellcheck="false" />
						<p class="description"><?php echo $has_id ? esc_html__( 'A Client ID is saved. Edit it if you use another Google Cloud project.', 'wp-sheets-universal-sync' ) : esc_html__( 'From Google Cloud Console → APIs & Services → Credentials.', 'wp-sheets-universal-sync' ); ?></p>
					</div>
					<div class="wpsus-field">
						<label for="wpsus-oauth-client-secret"><?php esc_html_e( 'Google Client Secret', 'wp-sheets-universal-sync' ); ?></label>
						<input type="password" id="wpsus-oauth-client-secret" name="wpsus_oauth_client_secret" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo $has_secret ? esc_attr__( 'Saved. Leave blank to keep it.', 'wp-sheets-universal-sync' ) : esc_attr__( 'GOCSPX-...', 'wp-sheets-universal-sync' ); ?>" />
						<p class="description"><?php esc_html_e( 'The saved secret is hidden and never shown on this page.', 'wp-sheets-universal-sync' ); ?></p>
						<?php if ( $has_secret ) : ?>
							<p>
								<label>
									<input type="checkbox" name="wpsus_oauth_clear_secret" value="1" />
									<?php esc_html_e( 'Remove the saved Google Client Secret', 'wp-sheets-universal-sync' ); ?>
								</label>
							</p>
						<?php endif; ?>
					</div>
					<div class="wpsus-form-actions">
						<button type="submit" name="wpsus_oauth_start" value="1" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Connect with Google', 'wp-sheets-universal-sync' ); ?></button>
					</div>
				</form>
			<?php endif; ?>

			<?php $this->render_oauth_help_steps(); ?>
		</div>
		<?php
	}

	/**
	 * Send first-time users to the wizard, and send new activations to it.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_wizard() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$global_page = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';

		// Right after activation, WordPress opens plugins.php?activated=true.
		if ( 'plugins.php' === $global_page && isset( $_GET['activated'] ) && ( ! isset( $_GET['activate-multi'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display redirect only.
			$state = self::wizard_state();
			if ( empty( $state['completed'] ) ) {
				$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 1 ) ) );
			}
			return;
		}

		if ( ! isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display redirect only.
			return;
		}

		$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display redirect only.
		$ours = array(
			WPSUS_Settings::DASHBOARD_SLUG,
			WPSUS_Settings::RULES_SLUG,
			WPSUS_Settings::PAGE_SLUG,
			WPSUS_Settings::HELP_SLUG,
			WPSUS_Settings::LOGS_SLUG,
		);

		if ( ! in_array( $page, $ours, true ) ) {
			return;
		}

		$state = self::wizard_state();
		if ( ! empty( $state['completed'] ) ) {
			return;
		}

		$this->redirect( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 1 ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Shared UI helpers
	 * ----------------------------------------------------------------- */

	/**
	 * Output an inline SVG icon.
	 *
	 * @param string $name Icon name.
	 * @return void
	 */
	private function icon( $name ) {
		$paths = array(
			'sheet'    => '<rect x="3" y="3" width="18" height="18" rx="3"/><path d="M3 9h18M9 9v12"/>',
			'grid'     => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
			'list'     => '<path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>',
			'sliders'  => '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>',
			'help'     => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.3a2.6 2.6 0 1 1 4.1 2.1c-.9.6-1.6 1.1-1.6 2.1"/><path d="M12 16.8h.01"/>',
			'activity' => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
			'refresh'  => '<path d="M20 11a8 8 0 0 0-14.9-3M4 4v4h4M4 13a8 8 0 0 0 14.9 3M20 20v-4h-4"/>',
			'check'    => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16 9.5"/>',
			'alert'    => '<path d="M12 3.5L2.5 20h19L12 3.5z"/><path d="M12 9.5v4.5M12 17h.01"/>',
			'wand'     => '<path d="M4 20L16 8M14 4l1 2 2 1-2 1-1 2-1-2-2-1 2-1 1-2zM19 12l.7 1.3L21 14l-1.3.7L19 16l-.7-1.3L17 14l1.3-.7L19 12z"/>',
			'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
			'spark'    => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8L12 3z"/>',
			'plug'     => '<path d="M9 3v5M15 3v5M6 8h12v3a6 6 0 0 1-12 0V8zM12 17v4"/>',
			'shield'   => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z"/><path d="M8.5 12l2.3 2.3 4.7-4.8"/>',
			'lock'     => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
		);
		$path = isset( $paths[ $name ] ) ? $paths[ $name ] : $paths['sheet'];
		echo '<svg class="wpsus-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $path . '</svg>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG markup.
	}

	/**
	 * Print a custom button or link button.
	 *
	 * @param string $label Label text.
	 * @param string $href  Optional link URL. Empty = button element.
	 * @param string $style Style variant: primary, ghost, danger, soft.
	 * @param array  $attrs Extra HTML attributes (name, value, type, id, aria-label).
	 * @return void
	 */
	private function button( $label, $href = '', $style = 'primary', $attrs = array() ) {
		$class = 'wpsus-btn wpsus-btn--' . sanitize_key( $style );

		if ( '' !== $href ) {
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $href ) . '">' . esc_html( $label ) . '</a>';
			return;
		}

		$html = '';
		foreach ( $attrs as $key => $value ) {
			$html .= ' ' . sanitize_key( $key ) . '="' . esc_attr( (string) $value ) . '"';
		}
		echo '<button type="' . esc_attr( isset( $attrs['type'] ) ? $attrs['type'] : 'submit' ) . '" class="' . esc_attr( $class ) . '"' . $html . '>' . esc_html( $label ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped above.
	}

	/**
	 * Render the admin notices from GET after a redirect.
	 *
	 * @param string $notice Notice key.
	 * @return void
	 */
	private function render_notices( $notice ) {
		if ( 'rules_saved' === $notice ) {
			echo '<div class="wpsus-alert wpsus-alert--success" role="status"><p>' . esc_html__( 'Sync rules saved.', 'wp-sheets-universal-sync' ) . '</p></div>';
		}
	}

	/**
	 * Render the top bar with brand, nav tabs and "Relaunch the wizard".
	 *
	 * @param string $active Active page slug.
	 * @return void
	 */
	private function render_topbar( $active ) {
		$tabs = array(
			WPSUS_Settings::DASHBOARD_SLUG => array( __( 'Summary', 'wp-sheets-universal-sync' ), 'grid' ),
			WPSUS_Settings::RULES_SLUG     => array( __( 'Sync Rules', 'wp-sheets-universal-sync' ), 'list' ),
			WPSUS_Settings::PAGE_SLUG      => array( __( 'Settings', 'wp-sheets-universal-sync' ), 'sliders' ),
			WPSUS_Settings::HELP_SLUG      => array( __( 'Help', 'wp-sheets-universal-sync' ), 'help' ),
			WPSUS_Settings::LOGS_SLUG      => array( __( 'Logs', 'wp-sheets-universal-sync' ), 'activity' ),
		);
		?>
		<div class="wpsus-topbar">
			<a class="wpsus-brand" href="<?php echo esc_url( $this->page_url( WPSUS_Settings::DASHBOARD_SLUG ) ); ?>">
				<span class="wpsus-brand__logo" aria-hidden="true"><?php $this->icon( 'sheet' ); ?></span>
				<span class="wpsus-brand__text">
					<span class="wpsus-brand__name"><?php esc_html_e( 'Sheets Universal Sync', 'wp-sheets-universal-sync' ); ?></span>
					<span class="wpsus-brand__meta"><?php echo esc_html( sprintf( /* translators: %s: plugin version. */ __( 'Version %s', 'wp-sheets-universal-sync' ), WPSUS_VERSION ) ); ?></span>
				</span>
			</a>

			<nav class="wpsus-nav" aria-label="<?php esc_attr_e( 'Plugin pages', 'wp-sheets-universal-sync' ); ?>">
				<?php foreach ( $tabs as $slug => $tab ) : ?>
					<a class="wpsus-nav__item <?php echo $slug === $active ? 'is-active' : ''; ?>" href="<?php echo esc_url( $this->page_url( $slug ) ); ?>" <?php echo $slug === $active ? 'aria-current="page"' : ''; ?>>
						<?php $this->icon( $tab[1] ); ?>
						<span><?php echo esc_html( $tab[0] ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="wpsus-topbar__actions">
				<form method="post" action="<?php echo esc_url( $this->page_url( $active ) ); ?>">
					<?php wp_nonce_field( 'wpsus_relaunch_wizard', 'wpsus_relaunch_nonce' ); ?>
					<button type="submit" name="wpsus_relaunch_wizard" value="1" class="wpsus-btn wpsus-btn--ghost">
						<?php $this->icon( 'refresh' ); ?>
						<span><?php esc_html_e( 'Relaunch the wizard', 'wp-sheets-universal-sync' ); ?></span>
					</button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Page heading block.
	 *
	 * @param string $title    Title.
	 * @param string $subtitle Subtitle.
	 * @param array  $actions  Optional list of actions: array(label, href, style).
	 * @return void
	 */
	private function page_head( $title, $subtitle, $actions = array() ) {
		?>
		<div class="wpsus-pagehead">
			<div>
				<h1><?php echo esc_html( $title ); ?></h1>
				<p><?php echo esc_html( $subtitle ); ?></p>
			</div>
			<?php if ( ! empty( $actions ) ) : ?>
				<div class="wpsus-pagehead__actions">
					<?php foreach ( $actions as $action ) : ?>
						<?php $this->button( $action[0], isset( $action[1] ) ? $action[1] : '', isset( $action[2] ) ? $action[2] : 'primary' ); ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Summary page
	 * ----------------------------------------------------------------- */

	/**
	 * Render the summary page.
	 *
	 * @return void
	 */
	public function render_summary_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$rules = get_option( WPSUS_Settings::RULES_OPTION, array() );
		$rules = is_array( $rules ) ? $rules : array();

		$active_rules = 0;
		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && ! empty( $rule['enabled'] ) ) {
				$active_rules++;
			}
		}

		$settings   = WPSUS_Settings::get_settings();
		$ready      = WPSUS_Settings::is_connection_ready( $settings );
		$mode_label = $this->mode_label( (string) $settings['connection_mode'] );
		$ai_ready   = WPSUS_AI::is_ready();
		$counts     = WPSUS_Sync_Log::get_summary_counts();
		$recent     = WPSUS_Sync_Log::get_logs( 5 );

		$rules_url   = $this->page_url( WPSUS_Settings::RULES_SLUG );
		$logs_url    = $this->page_url( WPSUS_Settings::LOGS_SLUG );
		$settings_url = $this->page_url( WPSUS_Settings::PAGE_SLUG );
		$wizard_url  = $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 1 ) );
		$help_url    = $this->page_url( WPSUS_Settings::HELP_SLUG );
		?>
		<div class="wrap wpsus-app">
			<?php $this->render_topbar( WPSUS_Settings::DASHBOARD_SLUG ); ?>

			<?php $this->page_head( __( 'Summary', 'wp-sheets-universal-sync' ), __( 'A quick view of your Google Sheets sync health.', 'wp-sheets-universal-sync' ) ); ?>

			<?php if ( ! $ready ) : ?>
				<div class="wpsus-banner wpsus-banner--warn">
					<span class="wpsus-banner__icon"><?php $this->icon( 'alert' ); ?></span>
					<div class="wpsus-banner__text">
						<strong><?php esc_html_e( 'Setup is not finished.', 'wp-sheets-universal-sync' ); ?></strong>
						<span><?php esc_html_e( 'Add your Google Sheets connection first. The wizard guides you step by step.', 'wp-sheets-universal-sync' ); ?></span>
					</div>
					<?php $this->button( __( 'Open Setup Wizard', 'wp-sheets-universal-sync' ), $wizard_url, 'primary' ); ?>
				</div>
			<?php elseif ( 0 === $active_rules ) : ?>
				<div class="wpsus-banner wpsus-banner--warn">
					<span class="wpsus-banner__icon"><?php $this->icon( 'alert' ); ?></span>
					<div class="wpsus-banner__text">
						<strong><?php esc_html_e( 'Connection saved. Add a sync rule next.', 'wp-sheets-universal-sync' ); ?></strong>
						<span><?php esc_html_e( 'A sync rule tells the plugin which form sends data to which sheet.', 'wp-sheets-universal-sync' ); ?></span>
					</div>
					<?php $this->button( __( 'Add Sync Rule', 'wp-sheets-universal-sync' ), $rules_url, 'primary' ); ?>
				</div>
			<?php else : ?>
				<div class="wpsus-banner wpsus-banner--success">
					<span class="wpsus-banner__icon"><?php $this->icon( 'check' ); ?></span>
					<div class="wpsus-banner__text">
						<strong><?php esc_html_e( 'Your sheets sync is configured!', 'wp-sheets-universal-sync' ); ?></strong>
						<span>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: active rules, 2: connection mode. */
									__( '%1$d active sync rule(s) using %2$s.', 'wp-sheets-universal-sync' ),
									$active_rules,
									$mode_label
								)
							);
							?>
						</span>
					</div>
					<?php $this->button( __( 'Send a test row', 'wp-sheets-universal-sync' ), $settings_url . '#wpsus-test', 'primary' ); ?>
				</div>
			<?php endif; ?>

			<div class="wpsus-stats">
				<div class="wpsus-stat wpsus-stat--blue">
					<span class="wpsus-stat__icon"><?php $this->icon( 'list' ); ?></span>
					<div class="wpsus-stat__body">
						<span class="wpsus-stat__num"><?php echo esc_html( (string) $active_rules ); ?></span>
						<span class="wpsus-stat__label"><?php esc_html_e( 'Active Rules', 'wp-sheets-universal-sync' ); ?></span>
						<span class="wpsus-stat__sub">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: total rules. */
									__( '%d rule(s) saved', 'wp-sheets-universal-sync' ),
									count( $rules )
								)
							);
							?>
						</span>
					</div>
				</div>

				<div class="wpsus-stat wpsus-stat--green">
					<span class="wpsus-stat__icon"><?php $this->icon( 'check' ); ?></span>
					<div class="wpsus-stat__body">
						<span class="wpsus-stat__num"><?php echo esc_html( (string) $counts['success'] ); ?></span>
						<span class="wpsus-stat__label"><?php esc_html_e( 'Successful Rows', 'wp-sheets-universal-sync' ); ?></span>
						<span class="wpsus-stat__sub"><?php esc_html_e( 'Logged as success', 'wp-sheets-universal-sync' ); ?></span>
					</div>
				</div>

				<div class="wpsus-stat wpsus-stat--red">
					<span class="wpsus-stat__icon"><?php $this->icon( 'alert' ); ?></span>
					<div class="wpsus-stat__body">
						<span class="wpsus-stat__num"><?php echo esc_html( (string) $counts['failed'] ); ?></span>
						<span class="wpsus-stat__label"><?php esc_html_e( 'Errors', 'wp-sheets-universal-sync' ); ?></span>
						<span class="wpsus-stat__sub"><?php esc_html_e( 'Check Sync Logs', 'wp-sheets-universal-sync' ); ?></span>
					</div>
				</div>

				<div class="wpsus-stat wpsus-stat--violet">
					<span class="wpsus-stat__icon"><?php $this->icon( 'wand' ); ?></span>
					<div class="wpsus-stat__body">
						<span class="wpsus-stat__num wpsus-stat__num--text"><?php echo $ai_ready ? esc_html__( 'Ready', 'wp-sheets-universal-sync' ) : esc_html__( 'Off', 'wp-sheets-universal-sync' ); ?></span>
						<span class="wpsus-stat__label"><?php esc_html_e( 'AI Summary', 'wp-sheets-universal-sync' ); ?></span>
						<span class="wpsus-stat__sub"><?php esc_html_e( 'Optional feature', 'wp-sheets-universal-sync' ); ?></span>
					</div>
				</div>
			</div>

			<div class="wpsus-columns">
				<div class="wpsus-card wpsus-card--flush">
					<div class="wpsus-card__head">
						<h2><?php esc_html_e( 'Recent Logs', 'wp-sheets-universal-sync' ); ?></h2>
						<a class="wpsus-link" href="<?php echo esc_url( $logs_url ); ?>"><?php esc_html_e( 'View All', 'wp-sheets-universal-sync' ); ?> &rarr;</a>
					</div>

					<?php if ( empty( $recent ) ) : ?>
						<div class="wpsus-empty-state">
							<span class="wpsus-empty-state__icon"><?php $this->icon( 'activity' ); ?></span>
							<strong><?php esc_html_e( 'No log entries yet.', 'wp-sheets-universal-sync' ); ?></strong>
							<span><?php esc_html_e( 'Send a test row or submit a form to see entries here.', 'wp-sheets-universal-sync' ); ?></span>
						</div>
					<?php else : ?>
						<div class="wpsus-table-wrap">
							<table class="wpsus-table wpsus-table--compact">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Time', 'wp-sheets-universal-sync' ); ?></th>
										<th><?php esc_html_e( 'Source', 'wp-sheets-universal-sync' ); ?></th>
										<th><?php esc_html_e( 'Event', 'wp-sheets-universal-sync' ); ?></th>
										<th><?php esc_html_e( 'Status', 'wp-sheets-universal-sync' ); ?></th>
										<th><?php esc_html_e( 'Message', 'wp-sheets-universal-sync' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $recent as $log ) : ?>
										<?php
										$log_source = isset( $log->source ) ? (string) $log->source : 'sheets';
										$log_msg    = isset( $log->message ) ? (string) $log->message : '';
										if ( function_exists( 'mb_strimwidth' ) ) {
											$log_msg = mb_strimwidth( $log_msg, 0, 90, '…' );
										} elseif ( strlen( $log_msg ) > 90 ) {
											$log_msg = substr( $log_msg, 0, 89 ) . '…';
										}
										$event = (string) $log->form_title;
										if ( '' !== (string) $log->form_id ) {
											$event .= ' (#' . (string) $log->form_id . ')';
										}
										?>
										<tr>
											<td class="wpsus-nowrap"><?php echo esc_html( get_date_from_gmt( (string) $log->created_at, 'M j, Y H:i' ) ); ?></td>
											<td><span class="wpsus-source wpsus-source--<?php echo esc_attr( $log_source ); ?>"><?php echo esc_html( WPSUS_Sync_Log::source_label( $log_source ) ); ?></span></td>
											<td><?php echo esc_html( $event ); ?></td>
											<td><span class="wpsus-status wpsus-status--<?php echo esc_attr( (string) $log->status ); ?>"><?php echo esc_html( 'success' === $log->status ? __( 'Success', 'wp-sheets-universal-sync' ) : __( 'Failed', 'wp-sheets-universal-sync' ) ); ?></span></td>
											<td class="wpsus-log-message"><?php echo esc_html( $log_msg ); ?></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					<?php endif; ?>
				</div>

				<div class="wpsus-card wpsus-card--side">
					<h2><?php esc_html_e( 'Quick Actions', 'wp-sheets-universal-sync' ); ?></h2>
					<a class="wpsus-linkrow" href="<?php echo esc_url( $settings_url ); ?>">
						<span class="wpsus-linkrow__icon"><?php $this->icon( 'plug' ); ?></span>
						<span><strong><?php esc_html_e( 'Connection & Test', 'wp-sheets-universal-sync' ); ?></strong><small><?php esc_html_e( 'Change mode or send a test row', 'wp-sheets-universal-sync' ); ?></small></span>
					</a>
					<a class="wpsus-linkrow" href="<?php echo esc_url( $rules_url ); ?>">
						<span class="wpsus-linkrow__icon"><?php $this->icon( 'list' ); ?></span>
						<span><strong><?php esc_html_e( 'Sync Rules', 'wp-sheets-universal-sync' ); ?></strong><small><?php esc_html_e( 'Map forms to sheets', 'wp-sheets-universal-sync' ); ?></small></span>
					</a>
					<a class="wpsus-linkrow" href="<?php echo esc_url( $logs_url ); ?>">
						<span class="wpsus-linkrow__icon"><?php $this->icon( 'activity' ); ?></span>
						<span><strong><?php esc_html_e( 'Sync Logs', 'wp-sheets-universal-sync' ); ?></strong><small><?php esc_html_e( 'Errors from every source', 'wp-sheets-universal-sync' ); ?></small></span>
					</a>
					<a class="wpsus-linkrow" href="<?php echo esc_url( $help_url ); ?>">
						<span class="wpsus-linkrow__icon"><?php $this->icon( 'help' ); ?></span>
						<span><strong><?php esc_html_e( 'Setup Help', 'wp-sheets-universal-sync' ); ?></strong><small><?php esc_html_e( 'Step-by-step guides and field keys', 'wp-sheets-universal-sync' ); ?></small></span>
					</a>
					<a class="wpsus-linkrow" href="<?php echo esc_url( $wizard_url ); ?>">
						<span class="wpsus-linkrow__icon"><?php $this->icon( 'wand' ); ?></span>
						<span><strong><?php esc_html_e( 'Setup Wizard', 'wp-sheets-universal-sync' ); ?></strong><small><?php esc_html_e( 'Run the guided setup again', 'wp-sheets-universal-sync' ); ?></small></span>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Sync Rules page
	 * ----------------------------------------------------------------- */

	/**
	 * Render the rules page.
	 *
	 * @return void
	 */
	public function render_rules_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$rules  = get_option( WPSUS_Settings::RULES_OPTION, array() );
		$rules  = is_array( $rules ) ? $rules : array();
		$notice = isset( $_GET['wpsus_notice'] ) ? sanitize_key( wp_unslash( $_GET['wpsus_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		?>
		<div class="wrap wpsus-app">
			<?php $this->render_topbar( WPSUS_Settings::RULES_SLUG ); ?>
			<?php $this->page_head( __( 'Sync Rules', 'wp-sheets-universal-sync' ), __( 'When a form sends a submission, append one row to this sheet.', 'wp-sheets-universal-sync' ) ); ?>
			<?php $this->render_notices( $notice ); ?>

			<div class="wpsus-card">
				<div class="wpsus-tip">
					<?php $this->icon( 'help' ); ?>
					<span>
						<?php esc_html_e( 'Use * in Form ID to match every form from the provider, or separate IDs with commas. With Automatic field mapping on, the plugin adds new form fields as headers in row 1 of the sheet and puts each value under its header. This needs the Google Sheets API connection (OAuth or Service Account).', 'wp-sheets-universal-sync' ); ?>
						<a href="<?php echo esc_url( $this->page_url( WPSUS_Settings::HELP_SLUG ) ); ?>"><?php esc_html_e( 'See field keys in Help', 'wp-sheets-universal-sync' ); ?></a>
					</span>
				</div>

				<?php $active_forms = $this->manager->get_active_providers(); ?>
				<?php if ( empty( $rules ) ) : ?>
					<?php if ( ! empty( $active_forms ) ) : ?>
						<div class="wpsus-tip">
							<?php $this->icon( 'check' ); ?>
							<span>
								<?php
								$detected = $this->manager->detect_provider();
								if ( '' !== $detected && isset( $active_forms[ $detected ] ) ) {
									echo esc_html(
										sprintf(
											/* translators: %s: form plugin name. */
											__( 'Detected form plugin: %s. New rules select it for you.', 'wp-sheets-universal-sync' ),
											$active_forms[ $detected ]
										)
									);
								} else {
									echo esc_html(
										sprintf(
											/* translators: %s: comma-separated form plugin names. */
											__( 'Active form plugins: %s. Pick the one you use in each rule.', 'wp-sheets-universal-sync' ),
											implode( ', ', $active_forms )
										)
									);
								}
								?>
							</span>
						</div>
					<?php else : ?>
						<div class="wpsus-tip">
							<?php $this->icon( 'alert' ); ?>
							<span><?php esc_html_e( 'No supported form plugin is active yet. Activate Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms, or Ninja Forms.', 'wp-sheets-universal-sync' ); ?></span>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<form method="post" action="">
					<?php wp_nonce_field( 'wpsus_save_rules', 'wpsus_rules_nonce' ); ?>
					<div id="wpsus-rules-container">
						<?php
						if ( empty( $rules ) ) {
							echo '<div class="wpsus-empty-state"><span class="wpsus-empty-state__icon">' . $this->icon( 'list' ) . '</span><strong>' . esc_html__( 'No rules yet.', 'wp-sheets-universal-sync' ) . '</strong><span>' . esc_html__( 'Click "Add Rule" to create your first sync rule.', 'wp-sheets-universal-sync' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon markup is a fixed SVG.
						}
						foreach ( $rules as $index => $rule ) {
							if ( is_array( $rule ) ) {
								$this->render_rule( $rule, $index );
							}
						}
						?>
					</div>
					<div class="wpsus-form-actions">
						<button type="button" class="wpsus-btn wpsus-btn--soft" id="wpsus-add-rule"><?php esc_html_e( '+ Add Rule', 'wp-sheets-universal-sync' ); ?></button>
						<button type="submit" name="wpsus_save_rules" value="1" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Save Sync Rules', 'wp-sheets-universal-sync' ); ?></button>
					</div>
				</form>

				<template id="wpsus-rule-template">
					<?php $this->render_rule( array( 'enabled' => 1, 'auto_map' => 1, 'include_timestamp' => 1, 'include_page_url' => 1, 'include_form_source' => 1 ), '__RULE__' ); ?>
				</template>
				<template id="wpsus-map-template">
					<?php $this->render_map_row( '__RULE__', '__MAP__', '', '' ); ?>
				</template>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one rule block.
	 *
	 * @param array      $rule  Rule data.
	 * @param string|int $index Rule index (or template placeholder).
	 * @return void
	 */
	private function render_rule( array $rule, $index ) {
		$provider  = isset( $rule['provider'] ) ? (string) $rule['provider'] : '';
		if ( '' === $provider && '__RULE__' === (string) $index ) {
			// New rule added with "+ Add Rule": preselect the detected form plugin.
			$provider = $this->manager->detect_provider();
		}
		$form_id   = isset( $rule['form_id'] ) ? (string) $rule['form_id'] : '';
		$sheet_id  = isset( $rule['spreadsheet_id'] ) ? (string) $rule['spreadsheet_id'] : '';
		$sheet     = isset( $rule['sheet_name'] ) ? (string) $rule['sheet_name'] : '';
		$mapping   = isset( $rule['mapping'] ) && is_array( $rule['mapping'] ) ? $rule['mapping'] : array();
		$lookup    = array_key_exists( 'lookup_column', $rule ) ? (string) $rule['lookup_column'] : '_wpsus_id';
		$base_name = 'wpsus_rules[rules][' . $index . ']';
		// One blank mapping row is rendered when the rule has no mapping yet.
		$next_map = empty( $mapping ) ? 1 : count( $mapping );
		$choices  = $this->manager->get_rule_provider_choices();
		$rule_no  = is_numeric( $index ) ? (int) $index + 1 : 1;
		$summary  = array(
			( '' !== $provider && isset( $choices[ $provider ] ) ) ? $choices[ $provider ] : __( 'No provider', 'wp-sheets-universal-sync' ),
			( '' === $form_id || '*' === $form_id ) ? __( 'All forms', 'wp-sheets-universal-sync' ) : $form_id,
			'' !== $sheet ? $sheet : __( 'No tab', 'wp-sheets-universal-sync' ),
		);
		?>
		<div class="wpsus-rule" data-rule-index="<?php echo esc_attr( (string) $index ); ?>">
			<div class="wpsus-rule__head">
				<span class="wpsus-rule__badge"><?php $this->icon( 'list' ); ?><?php esc_html_e( 'Rule', 'wp-sheets-universal-sync' ); ?> <span class="wpsus-rule__num"><?php echo esc_html( (string) $rule_no ); ?></span></span>
				<label class="wpsus-switch">
					<input type="checkbox" name="<?php echo esc_attr( $base_name ); ?>[enabled]" value="1" <?php checked( ! empty( $rule['enabled'] ) ); ?> />
					<span class="wpsus-switch__track" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Enabled', 'wp-sheets-universal-sync' ); ?></span>
				</label>
				<span class="wpsus-rule__summary"><?php echo esc_html( implode( ' · ', $summary ) ); ?></span>
				<button type="button" class="wpsus-remove-rule" aria-label="<?php esc_attr_e( 'Remove rule', 'wp-sheets-universal-sync' ); ?>"><?php esc_html_e( 'Remove rule', 'wp-sheets-universal-sync' ); ?></button>
			</div>

			<div class="wpsus-grid">
				<label>
					<span><?php esc_html_e( 'Form provider', 'wp-sheets-universal-sync' ); ?></span>
					<select name="<?php echo esc_attr( $base_name ); ?>[provider]" class="wpsus-provider-select">
						<option value=""><?php esc_html_e( '— Select provider —', 'wp-sheets-universal-sync' ); ?></option>
						<?php foreach ( $this->manager->get_rule_provider_choices() as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $provider, $slug ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>

				<label>
					<span><?php esc_html_e( 'Form ID (* = all forms)', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" class="wpsus-form-id-input" name="<?php echo esc_attr( $base_name ); ?>[form_id]" value="<?php echo esc_attr( $form_id ); ?>" placeholder="*" />
					<select multiple size="4" class="wpsus-form-picker" aria-label="<?php esc_attr_e( 'Pick one or more forms from the selected plugin', 'wp-sheets-universal-sync' ); ?>">
						<option value="*"><?php esc_html_e( 'All forms (*)', 'wp-sheets-universal-sync' ); ?></option>
					</select>
					<small class="description"><?php esc_html_e( 'Hold Ctrl (Cmd on Mac) to pick more than one form. The picked IDs are written to the box above.', 'wp-sheets-universal-sync' ); ?></small>
				</label>

				<label>
					<span><?php esc_html_e( 'Google Spreadsheet ID', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" class="code wpsus-spreadsheet-id-input" name="<?php echo esc_attr( $base_name ); ?>[spreadsheet_id]" value="<?php echo esc_attr( $sheet_id ); ?>" />
					<select class="wpsus-spreadsheet-picker" aria-label="<?php esc_attr_e( 'Pick a spreadsheet from your Google account', 'wp-sheets-universal-sync' ); ?>">
						<option value=""><?php esc_html_e( '— Pick a spreadsheet —', 'wp-sheets-universal-sync' ); ?></option>
					</select>
					<small class="description"><?php esc_html_e( 'Pick from your Google account list or paste the ID from the sheet URL. The box above stays editable.', 'wp-sheets-universal-sync' ); ?></small>
				</label>

				<label>
					<span><?php esc_html_e( 'Sheet / Tab name', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" class="wpsus-sheet-name-input" name="<?php echo esc_attr( $base_name ); ?>[sheet_name]" value="<?php echo esc_attr( $sheet ); ?>" placeholder="Sheet1" />
					<select class="wpsus-tab-picker" aria-label="<?php esc_attr_e( 'Pick a tab from the spreadsheet', 'wp-sheets-universal-sync' ); ?>">
						<option value=""><?php esc_html_e( '— Pick a tab —', 'wp-sheets-universal-sync' ); ?></option>
					</select>
					<small class="description"><?php esc_html_e( 'Pick a tab from the list or type it above. Use {form_title} and {form_id} to make one tab for each form. For example: {form_title} ({form_id}) gives admission-form (2faaceed).', 'wp-sheets-universal-sync' ); ?></small>
				</label>
				<label>
					<span><?php esc_html_e( 'Lookup column (row update, delete and duplicate protection)', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" name="<?php echo esc_attr( $base_name ); ?>[lookup_column]" value="<?php echo esc_attr( $lookup ); ?>" placeholder="_wpsus_id" />
					<small class="description"><?php esc_html_e( 'OAuth and Service Account modes only. The plugin writes a row key in this column, updates the same row on resend or entry edit, and deletes the row on entry delete. Leave blank to always append. The column header is added for you.', 'wp-sheets-universal-sync' ); ?></small>
				</label>
			</div>

			<div class="wpsus-checkboxes">
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $base_name ); ?>[auto_map]" value="1" <?php checked( ! isset( $rule['auto_map'] ) || ! empty( $rule['auto_map'] ) ); ?> />
					<?php esc_html_e( 'Automatic field mapping (create headers in the sheet from the form field labels and match values by column header)', 'wp-sheets-universal-sync' ); ?>
				</label>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $base_name ); ?>[auto_create_tab]" value="1" <?php checked( ! empty( $rule['auto_create_tab'] ) ); ?> />
					<?php esc_html_e( 'Create a new tab for each form when the tab is missing (uses {form_title} and {form_id} in the tab name)', 'wp-sheets-universal-sync' ); ?>
				</label>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $base_name ); ?>[include_timestamp]" value="1" <?php checked( ! empty( $rule['include_timestamp'] ) ); ?> />
					<?php esc_html_e( 'Add Timestamp column', 'wp-sheets-universal-sync' ); ?>
				</label>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $base_name ); ?>[include_page_url]" value="1" <?php checked( ! empty( $rule['include_page_url'] ) ); ?> />
					<?php esc_html_e( 'Add Page URL column', 'wp-sheets-universal-sync' ); ?>
				</label>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $base_name ); ?>[include_form_source]" value="1" <?php checked( ! empty( $rule['include_form_source'] ) ); ?> />
					<?php esc_html_e( 'Add Form Source column', 'wp-sheets-universal-sync' ); ?>
				</label>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $base_name ); ?>[include_ai_summary]" value="1" <?php checked( ! empty( $rule['include_ai_summary'] ) ); ?> />
					<?php esc_html_e( 'Add AI Summary column (needs AI settings)', 'wp-sheets-universal-sync' ); ?>
				</label>
			</div>

			<div class="wpsus-mapping">
				<div class="wpsus-mapping__title"><?php esc_html_e( 'Field Mapping (Form Field → Google Sheet Column Header)', 'wp-sheets-universal-sync' ); ?></div>
				<p class="description"><?php esc_html_e( 'Pick a form field from the list. The column header fills in with the field label. You can edit the header text. Leave the mapping empty to use every form field label as its own column header.', 'wp-sheets-universal-sync' ); ?></p>
				<div class="wpsus-mapping-rows" data-next-map="<?php echo esc_attr( (string) $next_map ); ?>">
					<?php
					if ( empty( $mapping ) ) {
						$this->render_map_row( $index, 0, '', '' );
					} else {
						foreach ( $mapping as $map_index => $map ) {
							$this->render_map_row( $index, $map_index, isset( $map['source'] ) ? $map['source'] : '', isset( $map['target'] ) ? $map['target'] : '' );
						}
					}
					?>
				</div>
				<button type="button" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm wpsus-add-map"><?php esc_html_e( '+ Add Mapping', 'wp-sheets-universal-sync' ); ?></button>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one mapping row.
	 *
	 * @param string|int $rule_index Rule index or placeholder.
	 * @param string|int $map_index  Map index or placeholder.
	 * @param string     $source     Source field key.
	 * @param string     $target     Target column header.
	 * @return void
	 */
	private function render_map_row( $rule_index, $map_index, $source, $target ) {
		$name   = 'wpsus_rules[rules][' . $rule_index . '][mapping][' . $map_index . ']';
		$source = (string) $source;
		$target = (string) $target;
		?>
		<div class="wpsus-map-row">
			<select class="wpsus-map-source" name="<?php echo esc_attr( $name ); ?>[source]" aria-label="<?php esc_attr_e( 'Form field', 'wp-sheets-universal-sync' ); ?>">
				<option value=""><?php esc_html_e( '— Select form field —', 'wp-sheets-universal-sync' ); ?></option>
				<?php if ( '' !== $source ) : ?>
					<option value="<?php echo esc_attr( $source ); ?>" data-label="<?php echo esc_attr( $target ); ?>" selected><?php echo esc_html( $source ); ?></option>
				<?php endif; ?>
			</select>
			<span class="wpsus-arrow" aria-hidden="true">&rarr;</span>
			<input type="text" class="wpsus-map-target" name="<?php echo esc_attr( $name ); ?>[target]" value="<?php echo esc_attr( $target ); ?>" placeholder="Name of Student" aria-label="<?php esc_attr_e( 'Column header', 'wp-sheets-universal-sync' ); ?>" />
			<button type="button" class="wpsus-remove-map" aria-label="<?php esc_attr_e( 'Remove mapping row', 'wp-sheets-universal-sync' ); ?>">&times;</button>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Settings page
	 * ----------------------------------------------------------------- */

	/**
	 * Render the settings page (connection, test and AI).
	 *
	 * @return void
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$rules         = get_option( WPSUS_Settings::RULES_OPTION, array() );
		$rules         = is_array( $rules ) ? $rules : array();
		$first_test_id = ! empty( $rules[0]['spreadsheet_id'] ) ? (string) $rules[0]['spreadsheet_id'] : '';
		$first_test_tab = ! empty( $rules[0]['sheet_name'] ) ? (string) $rules[0]['sheet_name'] : '';
		$logs_url      = $this->page_url( WPSUS_Settings::LOGS_SLUG );
		?>
		<div class="wrap wpsus-app">
			<?php $this->render_topbar( WPSUS_Settings::PAGE_SLUG ); ?>
			<?php $this->page_head( __( 'Settings', 'wp-sheets-universal-sync' ), __( 'Connect your Google Sheets account and optional AI summary.', 'wp-sheets-universal-sync' ) ); ?>

				<?php if ( is_multisite() ) : ?>
				<div class="wpsus-tip">
					<?php $this->icon( 'check' ); ?>
					<span><?php esc_html_e( 'Multisite: each site keeps its own connection, rules, and Sync Logs. These settings belong to the site you are viewing now. Network activation sets up the defaults on every existing site, and each new site gets them automatically.', 'wp-sheets-universal-sync' ); ?></span>
				</div>
			<?php endif; ?>

			<?php settings_errors(); ?>

			<div class="wpsus-card" id="wpsus-connection">
				<div class="wpsus-card__head">
					<div>
						<h2><?php esc_html_e( 'Google Sheets Connection', 'wp-sheets-universal-sync' ); ?></h2>
						<p><?php esc_html_e( 'Choose one mode. The plugin uses only the selected mode.', 'wp-sheets-universal-sync' ); ?></p>
					</div>
				</div>
				<form method="post" action="options.php">
					<?php
					settings_fields( WPSUS_Settings::GROUP );
					do_settings_sections( WPSUS_Settings::PAGE_SLUG );
					?>
					<div class="wpsus-form-actions">
						<?php submit_button( __( 'Save Connection Settings', 'wp-sheets-universal-sync' ), 'primary wpsus-wpbutton', 'submit', false ); ?>
					</div>
									</form>
				</div>

				<?php $this->render_cloud_checklist_card(); ?>

				<?php $this->render_oauth_card(); ?>

			<?php $this->render_create_card( $first_test_id ); ?>

			<div class="wpsus-card" id="wpsus-test">
				<div class="wpsus-card__head">
					<div>
						<h2><?php esc_html_e( 'Test Connection', 'wp-sheets-universal-sync' ); ?></h2>
						<p><?php esc_html_e( 'Send one test row with the saved connection settings. The tab must already exist. This writes one row to the sheet and one entry under "Test" in Sync Logs.', 'wp-sheets-universal-sync' ); ?></p>
					</div>
				</div>
				<div class="wpsus-test-row">
					<label>
						<span><?php esc_html_e( 'Spreadsheet ID', 'wp-sheets-universal-sync' ); ?></span>
						<input type="text" id="wpsus-test-spreadsheet-id" class="code" value="<?php echo esc_attr( $first_test_id ); ?>" placeholder="<?php esc_attr_e( 'From your first rule', 'wp-sheets-universal-sync' ); ?>" />
					</label>
					<label>
						<span><?php esc_html_e( 'Sheet / Tab name', 'wp-sheets-universal-sync' ); ?></span>
						<input type="text" id="wpsus-test-sheet-name" value="<?php echo esc_attr( $first_test_tab ); ?>" placeholder="Sheet1" />
					</label>
					<button type="button" class="wpsus-btn wpsus-btn--primary" id="wpsus-test-button"><?php esc_html_e( 'Send Test Row', 'wp-sheets-universal-sync' ); ?></button>
				</div>
				<div id="wpsus-test-result" class="wpsus-test-result" role="status" aria-live="polite"></div>
				<p class="description">
					<a href="<?php echo esc_url( $logs_url ); ?>"><?php esc_html_e( 'Open Sync Logs after the test', 'wp-sheets-universal-sync' ); ?></a>
				</p>
			</div>

			<?php $this->render_columns_card( $first_test_id, $first_test_tab ); ?>

			<?php $this->render_sheet_data_card( $first_test_id, $first_test_tab ); ?>

			<?php $this->render_ai_card(); ?>
		</div>
		<?php
	}

	/**
	 * Render the "Create Spreadsheet & Sheet" card.
	 *
	 * @param string $default_id Spreadsheet ID to prefill for adding a tab.
	 * @return void
	 */
	private function render_create_card( $default_id ) {
		?>
		<div class="wpsus-card" id="wpsus-create-sheet">
			<div class="wpsus-card__head">
				<div>
					<h2><?php esc_html_e( 'Create Spreadsheet & Sheet', 'wp-sheets-universal-sync' ); ?></h2>
					<p><?php esc_html_e( 'Create a new Google Spreadsheet with its first tab, or add a new tab to an existing spreadsheet. Creating a new spreadsheet needs the Google account (OAuth 2.0) connection. The file goes to your Google Drive. Adding a tab works with OAuth and Service Account when the account can edit the sheet. Webhook mode cannot create sheets.', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>
			<div class="wpsus-test-row">
				<label>
					<span><?php esc_html_e( 'New spreadsheet name', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-new-spreadsheet-title" value="" placeholder="<?php esc_attr_e( 'Form Leads', 'wp-sheets-universal-sync' ); ?>" />
				</label>
				<label>
					<span><?php esc_html_e( 'First tab name', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-new-spreadsheet-tab" value="Sheet1" placeholder="Sheet1" />
				</label>
				<button type="button" class="wpsus-btn wpsus-btn--primary" id="wpsus-create-spreadsheet-button"><?php esc_html_e( 'Create Spreadsheet', 'wp-sheets-universal-sync' ); ?></button>
			</div>
			<div class="wpsus-test-row">
				<label>
					<span><?php esc_html_e( 'Spreadsheet ID (existing sheet)', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-add-sheet-spreadsheet-id" class="code" value="<?php echo esc_attr( $default_id ); ?>" />
				</label>
				<label>
					<span><?php esc_html_e( 'New tab name', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-add-sheet-tab" value="" placeholder="Sheet2" />
				</label>
				<button type="button" class="wpsus-btn wpsus-btn--soft" id="wpsus-add-sheet-button"><?php esc_html_e( 'Add Tab', 'wp-sheets-universal-sync' ); ?></button>
			</div>
			<div id="wpsus-create-result" class="wpsus-test-result" role="status" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Render the "Sheet Columns" card: add, edit, delete, reorder row 1 headers.
	 *
	 * @param string $default_id   Spreadsheet ID to prefill.
	 * @param string $default_tab  Tab name to prefill.
	 * @return void
	 */
	private function render_columns_card( $default_id, $default_tab ) {
		?>
		<div class="wpsus-card" id="wpsus-columns">
			<div class="wpsus-card__head">
				<div>
					<h2><?php esc_html_e( 'Sheet Columns (Add / Edit / Delete / Reorder)', 'wp-sheets-universal-sync' ); ?></h2>
					<p><?php esc_html_e( 'Load row 1 (the headers) of a tab, then add, rename, delete, or move a column. Works with the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read or change columns. Delete removes the whole column and its data.', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>
			<div class="wpsus-test-row">
				<label>
					<span><?php esc_html_e( 'Spreadsheet ID', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-col-spreadsheet-id" class="code" value="<?php echo esc_attr( $default_id ); ?>" placeholder="<?php esc_attr_e( 'From your first rule', 'wp-sheets-universal-sync' ); ?>" />
				</label>
				<label>
					<span><?php esc_html_e( 'Sheet / Tab name', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-col-sheet-name" value="<?php echo esc_attr( $default_tab ); ?>" placeholder="Sheet1" />
				</label>
				<button type="button" class="wpsus-btn wpsus-btn--primary" id="wpsus-columns-load"><?php esc_html_e( 'Load Columns', 'wp-sheets-universal-sync' ); ?></button>
			</div>
			<div id="wpsus-columns-list" class="wpsus-columns-list"></div>
			<div class="wpsus-test-row">
				<label>
					<span><?php esc_html_e( 'New column header', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-column-new" value="" placeholder="<?php esc_attr_e( 'For example: Phone', 'wp-sheets-universal-sync' ); ?>" />
				</label>
				<button type="button" class="wpsus-btn wpsus-btn--soft" id="wpsus-column-add"><?php esc_html_e( 'Add Column', 'wp-sheets-universal-sync' ); ?></button>
			</div>
			<div id="wpsus-columns-result" class="wpsus-test-result" role="status" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Render the "View / Clear / Download Sheet" card.
	 *
	 * @param string $default_id  Spreadsheet ID to prefill.
	 * @param string $default_tab Tab name to prefill.
	 * @return void
	 */
	private function render_sheet_data_card( $default_id, $default_tab ) {
		?>
		<div class="wpsus-card" id="wpsus-sheet-data">
			<div class="wpsus-card__head">
				<div>
					<h2><?php esc_html_e( 'View / Clear / Download Sheet', 'wp-sheets-universal-sync' ); ?></h2>
					<p><?php esc_html_e( 'View the data in a tab, clear the data, or download it as a CSV file. Works with the Google account (OAuth 2.0) or Service Account connection. Webhook mode cannot read or change the sheet. View shows the first 500 rows.', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>
			<div class="wpsus-test-row">
				<label>
					<span><?php esc_html_e( 'Spreadsheet ID', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-data-spreadsheet-id" class="code" value="<?php echo esc_attr( $default_id ); ?>" placeholder="<?php esc_attr_e( 'From your first rule', 'wp-sheets-universal-sync' ); ?>" />
				</label>
				<label>
					<span><?php esc_html_e( 'Sheet / Tab name', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" id="wpsus-data-sheet-name" value="<?php echo esc_attr( $default_tab ); ?>" placeholder="Sheet1" />
				</label>
				<button type="button" class="wpsus-btn wpsus-btn--primary" id="wpsus-data-view"><?php esc_html_e( 'View Sheet', 'wp-sheets-universal-sync' ); ?></button>
				<button type="button" class="wpsus-btn wpsus-btn--soft" id="wpsus-data-download"><?php esc_html_e( 'Download CSV', 'wp-sheets-universal-sync' ); ?></button>
				<button type="button" class="wpsus-btn wpsus-btn--danger" id="wpsus-data-clear"><?php esc_html_e( 'Clear Data', 'wp-sheets-universal-sync' ); ?></button>
			</div>
			<p class="description">
				<label>
					<input type="checkbox" id="wpsus-data-keep-header" value="1" checked="checked" />
					<?php esc_html_e( 'Keep the header row (row 1) when clearing', 'wp-sheets-universal-sync' ); ?>
				</label>
			</p>
			<div id="wpsus-data-table" class="wpsus-data-table"></div>
			<div id="wpsus-data-result" class="wpsus-test-result" role="status" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Render the AI settings card (separate options group, manual fields).
	 *
	 * @return void
	 */
	private function render_ai_card() {
		$ai       = WPSUS_AI::get_settings();
		$has_key  = '' !== trim( (string) $ai['api_key'] );
		$endpoint = (string) $ai['endpoint'];
		$model    = (string) $ai['model'];
		?>
		<div class="wpsus-card" id="wpsus-ai">
			<div class="wpsus-card__head">
				<div>
					<h2><?php esc_html_e( 'AI Summary (Optional)', 'wp-sheets-universal-sync' ); ?></h2>
					<p><?php esc_html_e( 'Turn this on to add a short AI summary column to synced rows. Enter a rule, tick "Add AI Summary column", and save the rule. The AI feature is off by default. When it is on, the form field values of that submission are sent to the AI provider you configure here.', 'wp-sheets-universal-sync' ); ?></p>
				</div>
			</div>
			<div class="wpsus-tip">
				<?php $this->icon( 'shield' ); ?>
				<span><?php esc_html_e( 'Use any OpenAI-compatible chat completions endpoint. If the AI call fails, the plugin logs the error under "AI" and still sends the row without a summary. The API key is never written to the logs.', 'wp-sheets-universal-sync' ); ?></span>
			</div>
			<form method="post" action="options.php">
				<?php settings_fields( WPSUS_AI::GROUP ); ?>
				<table class="form-table wpsus-formtable" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'AI summary', 'wp-sheets-universal-sync' ); ?></th>
						<td>
							<label class="wpsus-switch">
								<input type="checkbox" name="<?php echo esc_attr( WPSUS_AI::OPTION ); ?>[enabled]" value="1" <?php checked( ! empty( $ai['enabled'] ) ); ?> />
								<span class="wpsus-switch__track" aria-hidden="true"></span>
								<span><?php esc_html_e( 'Enable AI summary for rules that ask for it', 'wp-sheets-universal-sync' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpsus-ai-endpoint"><?php esc_html_e( 'API endpoint', 'wp-sheets-universal-sync' ); ?></label></th>
						<td>
							<input type="url" id="wpsus-ai-endpoint" class="regular-text code" name="<?php echo esc_attr( WPSUS_AI::OPTION ); ?>[endpoint]" value="<?php echo esc_attr( $endpoint ); ?>" placeholder="https://api.openai.com/v1/chat/completions" />
							<p class="description"><?php esc_html_e( 'Full https URL of the chat completions endpoint.', 'wp-sheets-universal-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpsus-ai-model"><?php esc_html_e( 'Model', 'wp-sheets-universal-sync' ); ?></label></th>
						<td>
							<input type="text" id="wpsus-ai-model" class="regular-text" name="<?php echo esc_attr( WPSUS_AI::OPTION ); ?>[model]" value="<?php echo esc_attr( $model ); ?>" placeholder="gpt-4o-mini" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpsus-ai-key"><?php esc_html_e( 'API key', 'wp-sheets-universal-sync' ); ?></label></th>
						<td>
							<input type="password" id="wpsus-ai-key" class="regular-text" name="<?php echo esc_attr( WPSUS_AI::OPTION ); ?>[api_key]" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo $has_key ? esc_attr__( 'A key is saved. Leave blank to keep it.', 'wp-sheets-universal-sync' ) : esc_attr__( 'Paste your AI API key', 'wp-sheets-universal-sync' ); ?>" />
							<?php if ( $has_key ) : ?>
								<p>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( WPSUS_AI::OPTION ); ?>[clear_key]" value="1" />
										<?php esc_html_e( 'Remove the saved API key', 'wp-sheets-universal-sync' ); ?>
									</label>
								</p>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'The saved key is hidden. Leave the field blank to keep it.', 'wp-sheets-universal-sync' ); ?></p>
						</td>
					</tr>
				</table>
				<div class="wpsus-form-actions">
					<?php submit_button( __( 'Save AI Settings', 'wp-sheets-universal-sync' ), 'primary wpsus-wpbutton', 'submit', false ); ?>
				</div>
			</form>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Help page
	 * ----------------------------------------------------------------- */

	/**
	 * Render the help page.
	 *
	 * @return void
	 */
	public function render_help_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$script = "var SHARED_SECRET = 'PASTE_WEBHOOK_SECRET_FROM_SETTINGS';\n"
			. "var ALLOWED_SPREADSHEET_IDS = ['PASTE_SPREADSHEET_ID'];\n"
			. "function doPost(e) {\n"
			. "  try {\n"
			. "    if (!e || !e.postData || !e.postData.contents) { throw new Error('Empty request.'); }\n"
			. "    var raw = e.postData.contents;\n"
			. "    var headers = e.headers || {};\n"
			. "    var signature = '';\n"
			. "    for (var key in headers) {\n"
			. "      if (key.toLowerCase() === 'x-wpsus-signature') { signature = String(headers[key] || '').toLowerCase(); }\n"
			. "    }\n"
			. "    var bytes = Utilities.computeHmacSha256Signature(raw, SHARED_SECRET);\n"
			. "    var expected = bytes.map(function (b) { var v = b < 0 ? b + 256 : b; return ('0' + v.toString(16)).slice(-2); }).join('');\n"
			. "    var diff = signature.length ^ expected.length;\n"
			. "    for (var i = 0; i < expected.length; i++) { diff |= (signature.charCodeAt(i) || 0) ^ expected.charCodeAt(i); }\n"
			. "    if (!SHARED_SECRET || SHARED_SECRET.indexOf('PASTE_') === 0 || diff !== 0) { throw new Error('Invalid signature. Check SHARED_SECRET.'); }\n"
			. "    var data = JSON.parse(raw);\n"
			. "    if (!Array.isArray(data.values)) { throw new Error('Missing row values.'); }\n"
			. "    if (!Array.isArray(ALLOWED_SPREADSHEET_IDS) || ALLOWED_SPREADSHEET_IDS.indexOf(data.spreadsheet_id) === -1) { throw new Error('Spreadsheet is not allowed. Add its ID to ALLOWED_SPREADSHEET_IDS.'); }\n"
			. "    var ss = SpreadsheetApp.openById(data.spreadsheet_id);\n"
			. "    var sheet = ss.getSheetByName(data.sheet_name);\n"
			. "    if (!sheet) { sheet = ss.insertSheet(data.sheet_name); }\n"
			. "    var row = sheet.getLastRow() + 1;\n"
			. "    var width = Math.max(1, data.values.length);\n"
			. "    var range = sheet.getRange(row, 1, 1, width);\n"
			. "    range.setNumberFormat('@');\n"
			. "    range.setValues([data.values]);\n"
			. "    return ContentService.createTextOutput(JSON.stringify({ success: true }))\n"
			. "      .setMimeType(ContentService.MimeType.JSON);\n"
			. "  } catch (err) {\n"
			. "    return ContentService.createTextOutput(JSON.stringify({ success: false, message: err.message }))\n"
			. "      .setMimeType(ContentService.MimeType.JSON);\n"
			. "  }\n"
			. "}";
		?>
		<div class="wrap wpsus-app">
			<?php $this->render_topbar( WPSUS_Settings::HELP_SLUG ); ?>
			<?php
			$this->page_head(
				__( 'Help', 'wp-sheets-universal-sync' ),
				__( 'Setup guides, test option help, field keys and logs info.', 'wp-sheets-universal-sync' ),
				array(
					array( __( 'Run Setup Wizard', 'wp-sheets-universal-sync' ), $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 1 ) ), 'primary' ),
				)
			);
			?>

			<div class="wpsus-card wpsus-help-card">
				<details class="wpsus-help" open>
					<summary><?php esc_html_e( 'Quick start (5 steps)', 'wp-sheets-universal-sync' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Open Settings. Click Connect with Google (Mode C, recommended), or pick the Apps Script Webhook or Service Account JSON mode. Save it.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Open Sync Rules and add a rule: choose the form plugin, form ID, Spreadsheet ID and tab name.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Optional: add field mapping rows (form field key → column header). Leave mapping empty to send every field.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Click "Send Test Row" to write one test row to your sheet.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Submit a real form, then open Sync Logs to see the result and any errors.', 'wp-sheets-universal-sync' ); ?></li>
					</ol>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'Mode A: Apps Script Webhook URL', 'wp-sheets-universal-sync' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Open script.google.com and create a new project.', 'wp-sheets-universal-sync' ); ?></li>
						<li>
							<?php esc_html_e( 'Paste this script in Code.gs:', 'wp-sheets-universal-sync' ); ?>
							<div class="wpsus-code">
								<button type="button" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm wpsus-copy" data-target="wpsus-apps-script"><?php esc_html_e( 'Copy script', 'wp-sheets-universal-sync' ); ?></button>
								<pre id="wpsus-apps-script"><?php echo esc_html( $script ); ?></pre>
							</div>
						</li>
						<li><?php esc_html_e( 'Replace PASTE_WEBHOOK_SECRET_FROM_SETTINGS with the Webhook shared secret from Settings. Replace PASTE_SPREADSHEET_ID with each allowed Spreadsheet ID.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Click Deploy → New deployment → Web app. Set "Execute as: Me" and "Who has access: Anyone". Deploy.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Copy the Web App URL (ends with /exec), paste it in Settings, choose "Apps Script Webhook URL", and save. Then paste the Webhook shared secret from Settings into the script and deploy again.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'The Google account that deployed the script must be able to edit the sheet. If the sheet belongs to another account, share it with your account as Editor.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'The Spreadsheet ID is the text in the sheet URL between /d/ and /edit. Copy it from the sheet address bar. Check that the tab name exists in that sheet.', 'wp-sheets-universal-sync' ); ?></li>
					</ol>
					<div class="wpsus-tip">
						<?php $this->icon( 'alert' ); ?>
						<span><?php esc_html_e( 'If the test returns "could not open the spreadsheet", the sheet is not shared with the account that deployed the script, the Spreadsheet ID is wrong, or the tab name does not exist.', 'wp-sheets-universal-sync' ); ?></span>
					</div>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'Mode B: Service Account JSON (quick start)', 'wp-sheets-universal-sync' ); ?></summary>
					<ol>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: Google Sheets API link. */
									__( 'Open %s and click Enable.', 'wp-sheets-universal-sync' ),
									'<a href="https://console.cloud.google.com/apis/library/sheets.googleapis.com" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Sheets API', 'wp-sheets-universal-sync' ) . '</a>'
								)
							);
							?>
						</li>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: Google Drive API link. */
									__( 'Optional: open %s and click Enable. The spreadsheet picker list needs it.', 'wp-sheets-universal-sync' ),
									'<a href="https://console.cloud.google.com/apis/library/drive.googleapis.com" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Drive API', 'wp-sheets-universal-sync' ) . '</a>'
								)
							);
							?>
						</li>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: Google Cloud service accounts link. */
									__( 'Open %s → Create service account. Open it: Keys → Add key → Create new key → JSON.', 'wp-sheets-universal-sync' ),
									'<a href="https://console.cloud.google.com/iam-admin/serviceaccounts" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Service Accounts', 'wp-sheets-universal-sync' ) . '</a>'
								)
							);
							?>
						</li>
						<li><?php esc_html_e( 'Paste the whole JSON in Settings, choose "Service Account JSON", and save. The plugin then shows the service account email with a copy button.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Open your Google Sheet, click Share, and add the service account email (client_email in the JSON) as Editor.', 'wp-sheets-universal-sync' ); ?></li>
					</ol>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'Mode C: Google account (OAuth 2.0 — direct connect)', 'wp-sheets-universal-sync' ); ?></summary>
					<ol>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: Google Sheets API link. */
									__( 'Open %s and click Enable.', 'wp-sheets-universal-sync' ),
									'<a href="https://console.cloud.google.com/apis/library/sheets.googleapis.com" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Sheets API', 'wp-sheets-universal-sync' ) . '</a>'
								)
							);
							?>
						</li>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: OAuth consent screen link. */
									__( 'Open %s. Choose External (or Internal), and add your Google account as a test user while the app is in Testing.', 'wp-sheets-universal-sync' ),
									'<a href="https://console.cloud.google.com/apis/credentials/consent" target="_blank" rel="noopener noreferrer">' . esc_html__( 'OAuth consent screen', 'wp-sheets-universal-sync' ) . '</a>'
								)
							);
							?>
						</li>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: Google Cloud credentials link. */
									__( 'Open %s → Create credentials → OAuth client ID → Web application.', 'wp-sheets-universal-sync' ),
									'<a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Credentials', 'wp-sheets-universal-sync' ) . '</a>'
								)
							);
							?>
						</li>
						<li>
							<?php esc_html_e( 'Add this Authorized redirect URI:', 'wp-sheets-universal-sync' ); ?>
							<div class="wpsus-code">
								<button type="button" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm wpsus-copy" data-target="wpsus-help-oauth-uri"><?php esc_html_e( 'Copy URI', 'wp-sheets-universal-sync' ); ?></button>
								<pre id="wpsus-help-oauth-uri"><?php echo esc_html( WPSUS_Google_OAuth::redirect_uri() ); ?></pre>
							</div>
						</li>
						<li><?php esc_html_e( 'Open Sheets Sync → Settings → Google Account (OAuth 2.0), paste the Client ID and Client Secret, and click Connect with Google.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'If the refresh token stops working after 7 days, your OAuth app is in Testing status. Publish it to Production to keep the connection.', 'wp-sheets-universal-sync' ); ?></li>
					</ol>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'How to use the test option', 'wp-sheets-universal-sync' ); ?></summary>
					<ul>
						<li><?php esc_html_e( 'Save the connection settings first. The test uses the saved settings.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'The test panel fills the Spreadsheet ID and tab from your first rule. You can change them.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Click "Send Test Row". The plugin writes one row ("WPSUS Test Row", time, "Connection OK", site URL) and adds a "Test" entry in Sync Logs.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'If the test fails, the error message shows here and in Sync Logs. Fix the cause and test again.', 'wp-sheets-universal-sync' ); ?></li>
					</ul>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'Field keys and mapping', 'wp-sheets-universal-sync' ); ?></summary>
					<ul>
						<li><?php esc_html_e( 'Contact Form 7: use the field tag name, for example your-name.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Elementor Pro Forms: use the field custom ID.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'WPForms: use the field ID number. Gravity Forms: use the field ID number. Ninja Forms: use the field key.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Use * in Form ID to match every form from that provider, or separate IDs with commas.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Leave the mapping empty to send every field in its own column.', 'wp-sheets-universal-sync' ); ?></li>
					</ul>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'Logs, error sources and signatures', 'wp-sheets-universal-sync' ); ?></summary>
					<ul>
						<li><?php esc_html_e( 'Sync Logs shows errors from Google Sheets, forms, Email / SMTP, the plugin, AI, security and WordPress.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Each log row has a SHA-256 signature (HMAC) made with a secret site key. Click "Verify signatures" to check that nobody changed the log rows.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'For stronger protection, add define( "WPSUS_LOG_KEY", "your long random secret" ) in wp-config.php before you collect logs. The key then stays outside the database. Do not change it later, because old rows will fail the signature check.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'A failed sync or email never stops the visitor from submitting a form.', 'wp-sheets-universal-sync' ); ?></li>
					</ul>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'AI summary option', 'wp-sheets-universal-sync' ); ?></summary>
					<ul>
						<li><?php esc_html_e( 'Open Settings → AI Summary. Add the endpoint, model and API key. Turn it on.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'In a Sync Rule, tick "Add AI Summary column" and save.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'The last column of each synced row then holds a short AI text about that submission.', 'wp-sheets-universal-sync' ); ?></li>
					</ul>
				</details>

				<details class="wpsus-help">
					<summary><?php esc_html_e( 'Developer and support', 'wp-sheets-universal-sync' ); ?></summary>
					<ul>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: developer website link. */
									__( 'Plugin developer: %s.', 'wp-sheets-universal-sync' ),
									'<a href="https://codaksh.com/" target="_blank" rel="noopener noreferrer">The Codaksh Dev</a>'
								)
							);
							?>
						</li>
						<li>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: support email link. */
									__( 'Support: %s.', 'wp-sheets-universal-sync' ),
									'<a href="mailto:info@codaksh.com">info@codaksh.com</a>'
								)
							);
							?>
						</li>
						<li><?php esc_html_e( 'The Codaksh Dev is a web and mobile app development agency in Mumbai and Thane, India. The team builds websites, WordPress plugins, mobile apps, custom software, AI agents and automation, and SEO.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Services: custom WordPress themes and plugins, e-commerce and web apps, iOS and Android apps, API integration, business automation, AI chatbots and smart search.', 'wp-sheets-universal-sync' ); ?></li>
						<li><?php esc_html_e( 'Send an email to info@codaksh.com for plugin support, bug reports, or custom development.', 'wp-sheets-universal-sync' ); ?></li>
					</ul>
				</details>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Logs page
	 * ----------------------------------------------------------------- */

	/**
	 * Render the log viewer page.
	 *
	 * @return void
	 */
	public function render_logs_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$labels = WPSUS_Sync_Log::get_source_labels();
		$filter = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display filter only.
		$filter = isset( $labels[ $filter ] ) ? $filter : '';
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display filter only.
		$status = in_array( $status, array( 'success', 'failed' ), true ) ? $status : '';
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display filter only.
		if ( function_exists( 'mb_substr' ) ) {
			$search = mb_substr( $search, 0, 100 );
		} else {
			$search = substr( $search, 0, 100 );
		}
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display filter only.
		$per_page = 25;
		$total    = WPSUS_Sync_Log::count_logs( $filter, $status, $search );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$paged    = min( $paged, $pages );
		$offset   = ( $paged - 1 ) * $per_page;
		$logs     = $total > 0 ? WPSUS_Sync_Log::get_logs( $per_page, $filter, $status, $search, $offset ) : array();
		$counts   = WPSUS_Sync_Log::count_by_source();

		/**
		 * Queue rows that can be resent from this page (failed sheet rows that are
		 * still in the retry queue). One query for the whole page.
		 */
		$queue_ids = array();
		foreach ( $logs as $log_row ) {
			if ( isset( $log_row->queue_id ) && absint( $log_row->queue_id ) > 0 && isset( $log_row->status ) && 'failed' === (string) $log_row->status ) {
				$queue_ids[] = absint( $log_row->queue_id );
			}
		}
		$queue_statuses = ! empty( $queue_ids ) ? WPSUS_Retry_Queue::get_statuses( $queue_ids ) : array();
		$notice   = isset( $_GET['wpsus_notice'] ) ? sanitize_key( wp_unslash( $_GET['wpsus_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$base     = $this->page_url( WPSUS_Settings::LOGS_SLUG );

		$status_counts = array(
			'all'     => WPSUS_Sync_Log::count_logs( $filter ),
			'success' => WPSUS_Sync_Log::count_logs( $filter, 'success' ),
			'failed'  => WPSUS_Sync_Log::count_logs( $filter, 'failed' ),
		);

		$active_args = array();
		if ( '' !== $filter ) {
			$active_args['source'] = $filter;
		}
		if ( '' !== $status ) {
			$active_args['status'] = $status;
		}
		if ( '' !== $search ) {
			$active_args['s'] = $search;
		}
		$has_filters = ! empty( $active_args );

		$list_url = static function ( $overrides = array() ) use ( $base, $active_args ) {
			$merged = array_merge( $active_args, $overrides );
			foreach ( $merged as $key => $value ) {
				if ( '' === $value || null === $value ) {
					unset( $merged[ $key ] );
				}
			}
			return add_query_arg( $merged, $base );
		};

		$shown_from = $total > 0 ? $offset + 1 : 0;
		$shown_to   = min( $total, $offset + $per_page );
		?>
		<div class="wrap wpsus-app">
			<?php $this->render_topbar( WPSUS_Settings::LOGS_SLUG ); ?>
			<?php $this->page_head( __( 'Sync Logs', 'wp-sheets-universal-sync' ), __( 'Errors from Google Sheets, forms, Email / SMTP, the plugin, AI, security and WordPress.', 'wp-sheets-universal-sync' ) ); ?>

			<?php if ( ! defined( 'WPSUS_LOG_KEY' ) ) : ?>
				<div class="wpsus-alert wpsus-alert--error" role="alert"><p><?php esc_html_e( 'The log signing key is stored in the database. For stronger protection, add define( "WPSUS_LOG_KEY", "a long random secret" ) in wp-config.php before you collect logs.', 'wp-sheets-universal-sync' ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'resend' === $notice ) : ?>
				<?php
				$resend_notice = get_transient( 'wpsus_resend_msg_' . get_current_user_id() );
				if ( is_array( $resend_notice ) && ! empty( $resend_notice['text'] ) ) :
					delete_transient( 'wpsus_resend_msg_' . get_current_user_id() );
					$resend_type = ( isset( $resend_notice['type'] ) && 'success' === $resend_notice['type'] ) ? 'success' : 'error';
					?>
					<div class="wpsus-alert wpsus-alert--<?php echo esc_attr( $resend_type ); ?>" role="<?php echo 'success' === $resend_type ? 'status' : 'alert'; ?>"><p><?php echo esc_html( (string) $resend_notice['text'] ); ?></p></div>
				<?php endif; ?>
			<?php elseif ( 'logs_cleared' === $notice ) : ?>
				<div class="wpsus-alert wpsus-alert--success" role="status"><p><?php esc_html_e( 'Logs cleared.', 'wp-sheets-universal-sync' ); ?></p></div>
			<?php elseif ( 'logs_verified' === $notice ) : ?>
				<?php
				$total   = isset( $_GET['wpsus_total'] ) ? absint( $_GET['wpsus_total'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
				$valid   = isset( $_GET['wpsus_valid'] ) ? absint( $_GET['wpsus_valid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
				$invalid = isset( $_GET['wpsus_invalid'] ) ? absint( $_GET['wpsus_invalid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
				$bad_ids = isset( $_GET['wpsus_bad'] ) ? preg_replace( '/[^0-9,]/', '', wp_unslash( $_GET['wpsus_bad'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- digits and commas only.
				?>
				<?php if ( 0 === $invalid ) : ?>
					<div class="wpsus-alert wpsus-alert--success" role="status">
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: valid rows, 2: total rows. */
									__( 'All %2$d log entries passed the signature check. Valid: %1$d.', 'wp-sheets-universal-sync' ),
									$valid,
									$total
								)
							);
							?>
						</p>
					</div>
				<?php else : ?>
					<div class="wpsus-alert wpsus-alert--error" role="alert">
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: invalid rows, 2: total rows. */
									__( 'Warning: %1$d of %2$d log entries failed the signature check. They were changed outside the plugin.', 'wp-sheets-universal-sync' ),
									$invalid,
									$total
								)
							);
							if ( '' !== $bad_ids ) {
								echo ' ' . esc_html( sprintf( /* translators: %s: comma separated log IDs. */ __( 'Log IDs: %s', 'wp-sheets-universal-sync' ), $bad_ids ) );
							}
							?>
						</p>
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<div class="wpsus-card wpsus-card--flush wpsus-list-card">
				<div class="wpsus-list-head">
					<div>
						<h2><?php esc_html_e( 'Log entries', 'wp-sheets-universal-sync' ); ?></h2>
						<p><?php esc_html_e( 'Failed rows show the reason. A failed sheet row is retried automatically 3 times (after 5 minutes, after 30 minutes, and after 2 hours). Click "Resend" on a failed row to try again now. Each row has a SHA-256 signature (HMAC) made with a secret site key. "Verify signatures" checks every saved row for changes.', 'wp-sheets-universal-sync' ); ?></p>
					</div>
					<div class="wpsus-list-actions">
						<form method="post" action="">
							<?php wp_nonce_field( 'wpsus_verify_logs', 'wpsus_verify_logs_nonce' ); ?>
							<button type="submit" name="wpsus_verify_logs" value="1" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm">
								<?php $this->icon( 'shield' ); ?>
								<span><?php esc_html_e( 'Verify signatures', 'wp-sheets-universal-sync' ); ?></span>
							</button>
						</form>
						<form method="post" action="">
							<?php wp_nonce_field( 'wpsus_clear_logs', 'wpsus_clear_logs_nonce' ); ?>
							<button type="submit" name="wpsus_clear_logs" value="1" id="wpsus_clear_logs" class="wpsus-btn wpsus-btn--danger wpsus-btn--sm">
								<?php esc_html_e( 'Clear Logs', 'wp-sheets-universal-sync' ); ?>
							</button>
						</form>
						<?php do_action( 'wpsus_logs_page_actions' ); ?>
					</div>
				</div>

				<div class="wpsus-list-filters">
					<div class="wpsus-filters" role="navigation" aria-label="<?php esc_attr_e( 'Filter logs by source', 'wp-sheets-universal-sync' ); ?>">
						<a class="wpsus-filter <?php echo '' === $filter ? 'is-active' : ''; ?>" href="<?php echo esc_url( $list_url( array( 'source' => '', 'paged' => '' ) ) ); ?>">
							<?php esc_html_e( 'All', 'wp-sheets-universal-sync' ); ?>
						</a>
						<?php foreach ( $labels as $slug => $label ) : ?>
							<a class="wpsus-filter <?php echo $filter === $slug ? 'is-active' : ''; ?>" href="<?php echo esc_url( $list_url( array( 'source' => $slug, 'paged' => '' ) ) ); ?>">
								<?php echo esc_html( $label ); ?>
								<span class="wpsus-count"><?php echo esc_html( (string) ( isset( $counts[ $slug ] ) ? $counts[ $slug ] : 0 ) ); ?></span>
							</a>
						<?php endforeach; ?>
					</div>

					<div class="wpsus-list-filters__row">
						<div class="wpsus-status-tabs" role="navigation" aria-label="<?php esc_attr_e( 'Filter logs by status', 'wp-sheets-universal-sync' ); ?>">
							<a class="wpsus-status-tab <?php echo '' === $status ? 'is-active' : ''; ?>" href="<?php echo esc_url( $list_url( array( 'status' => '', 'paged' => '' ) ) ); ?>">
								<?php esc_html_e( 'All statuses', 'wp-sheets-universal-sync' ); ?>
								<span class="wpsus-count"><?php echo esc_html( (string) $status_counts['all'] ); ?></span>
							</a>
							<a class="wpsus-status-tab wpsus-status-tab--success <?php echo 'success' === $status ? 'is-active' : ''; ?>" href="<?php echo esc_url( $list_url( array( 'status' => 'success', 'paged' => '' ) ) ); ?>">
								<?php esc_html_e( 'Success', 'wp-sheets-universal-sync' ); ?>
								<span class="wpsus-count"><?php echo esc_html( (string) $status_counts['success'] ); ?></span>
							</a>
							<a class="wpsus-status-tab wpsus-status-tab--failed <?php echo 'failed' === $status ? 'is-active' : ''; ?>" href="<?php echo esc_url( $list_url( array( 'status' => 'failed', 'paged' => '' ) ) ); ?>">
								<?php esc_html_e( 'Failed', 'wp-sheets-universal-sync' ); ?>
								<span class="wpsus-count"><?php echo esc_html( (string) $status_counts['failed'] ); ?></span>
							</a>
						</div>

						<form class="wpsus-log-search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" role="search">
							<input type="hidden" name="page" value="<?php echo esc_attr( WPSUS_Settings::LOGS_SLUG ); ?>" />
							<?php if ( '' !== $filter ) : ?>
								<input type="hidden" name="source" value="<?php echo esc_attr( $filter ); ?>" />
							<?php endif; ?>
							<?php if ( '' !== $status ) : ?>
								<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>" />
							<?php endif; ?>
							<label class="screen-reader-text" for="wpsus-log-search-input"><?php esc_html_e( 'Search logs', 'wp-sheets-universal-sync' ); ?></label>
							<input type="search" id="wpsus-log-search-input" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search form, sheet, message…', 'wp-sheets-universal-sync' ); ?>" />
							<button type="submit" class="wpsus-btn wpsus-btn--primary wpsus-btn--sm"><?php esc_html_e( 'Search', 'wp-sheets-universal-sync' ); ?></button>
							<?php if ( $has_filters ) : ?>
								<a class="wpsus-btn wpsus-btn--ghost wpsus-btn--sm" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Reset', 'wp-sheets-universal-sync' ); ?></a>
							<?php endif; ?>
						</form>
					</div>
				</div>

				<?php if ( empty( $logs ) ) : ?>
					<div class="wpsus-empty-state">
						<span class="wpsus-empty-state__icon"><?php $this->icon( 'activity' ); ?></span>
						<strong><?php esc_html_e( 'No log entries found.', 'wp-sheets-universal-sync' ); ?></strong>
						<span>
							<?php
							if ( $has_filters ) {
								esc_html_e( 'No entry matches these filters. Change the filters or reset them.', 'wp-sheets-universal-sync' );
							} else {
								esc_html_e( 'Send a test row or submit a form to see entries here.', 'wp-sheets-universal-sync' );
							}
							?>
						</span>
						<?php if ( $has_filters ) : ?>
							<a class="wpsus-btn wpsus-btn--ghost wpsus-btn--sm" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Reset filters', 'wp-sheets-universal-sync' ); ?></a>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<div class="wpsus-table-wrap wpsus-table-scroll">
						<table class="wpsus-table wpsus-logs-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Time (site)', 'wp-sheets-universal-sync' ); ?></th>
									<th><?php esc_html_e( 'Source', 'wp-sheets-universal-sync' ); ?></th>
									<th><?php esc_html_e( 'Status', 'wp-sheets-universal-sync' ); ?></th>
									<th class="wpsus-col-provider"><?php esc_html_e( 'Provider', 'wp-sheets-universal-sync' ); ?></th>
									<th><?php esc_html_e( 'Form / Event', 'wp-sheets-universal-sync' ); ?></th>
									<th><?php esc_html_e( 'Sheet', 'wp-sheets-universal-sync' ); ?></th>
									<th><?php esc_html_e( 'Message', 'wp-sheets-universal-sync' ); ?></th>
									<th class="wpsus-col-sig"><?php esc_html_e( 'Signature', 'wp-sheets-universal-sync' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $logs as $log ) : ?>
									<?php
									$log_source = isset( $log->source ) ? (string) $log->source : 'sheets';
									$log_hash   = isset( $log->hash ) ? (string) $log->hash : '';
									$log_msg    = isset( $log->message ) ? (string) $log->message : '';
									$provider   = $this->provider_label( isset( $log->form_provider ) ? (string) $log->form_provider : '' );
									$sheet_name = isset( $log->sheet_name ) ? (string) $log->sheet_name : '';
									$sheet_id   = isset( $log->spreadsheet_id ) ? (string) $log->spreadsheet_id : '';
									$msg_len    = function_exists( 'mb_strlen' ) ? mb_strlen( $log_msg ) : strlen( $log_msg );
									$is_long    = $msg_len > 160;
									$msg_short  = function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $log_msg, 0, 160, '…' ) : substr( $log_msg, 0, 159 ) . '…';
									$queue_id   = isset( $log->queue_id ) ? absint( $log->queue_id ) : 0;
									$can_resend = ( 'failed' === (string) $log->status && $queue_id > 0 && isset( $queue_statuses[ $queue_id ] ) && 'done' !== $queue_statuses[ $queue_id ] );
									?>
									<tr>
										<td class="wpsus-nowrap"><?php echo esc_html( get_date_from_gmt( (string) $log->created_at, 'Y-m-d H:i:s' ) ); ?></td>
										<td>
											<span class="wpsus-source wpsus-source--<?php echo esc_attr( $log_source ); ?>">
												<?php echo esc_html( WPSUS_Sync_Log::source_label( $log_source ) ); ?>
											</span>
										</td>
										<td>
											<span class="wpsus-status wpsus-status--<?php echo esc_attr( (string) $log->status ); ?>">
												<?php echo esc_html( 'success' === $log->status ? __( 'Success', 'wp-sheets-universal-sync' ) : __( 'Failed', 'wp-sheets-universal-sync' ) ); ?>
											</span>
											<?php if ( $can_resend ) : ?>
												<form method="post" action="" class="wpsus-resend-form">
													<?php wp_nonce_field( 'wpsus_resend_row', 'wpsus_resend_row_nonce' ); ?>
													<button type="submit" name="wpsus_resend_row" value="<?php echo esc_attr( (string) $queue_id ); ?>" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm"><?php esc_html_e( 'Resend', 'wp-sheets-universal-sync' ); ?></button>
												</form>
											<?php endif; ?>
										</td>
										<td class="wpsus-col-provider wpsus-nowrap">
											<?php if ( '' !== $provider ) : ?>
												<?php echo esc_html( $provider ); ?>
											<?php else : ?>
												<span class="wpsus-muted">—</span>
											<?php endif; ?>
										</td>
										<td>
											<?php
											echo esc_html( (string) $log->form_title );
											if ( '' !== (string) $log->form_id ) {
												echo ' <span class="wpsus-muted">(#' . esc_html( (string) $log->form_id ) . ')</span>';
											}
											?>
										</td>
										<td>
											<div class="wpsus-sheet-cell">
												<?php if ( '' !== $sheet_name ) : ?>
													<strong><?php echo esc_html( $sheet_name ); ?></strong>
												<?php else : ?>
													<span class="wpsus-muted">—</span>
												<?php endif; ?>
												<?php if ( '' !== $sheet_id ) : ?>
													<code class="wpsus-id-code" title="<?php echo esc_attr( $sheet_id ); ?>"><?php echo esc_html( $this->format_spreadsheet_id( $sheet_id ) ); ?></code>
												<?php endif; ?>
											</div>
										</td>
										<td class="wpsus-log-message">
											<?php if ( '' === $log_msg ) : ?>
												<span class="wpsus-muted">—</span>
											<?php elseif ( $is_long ) : ?>
												<details class="wpsus-log-details">
													<summary><?php echo esc_html( $msg_short ); ?></summary>
													<div class="wpsus-log-full"><?php echo nl2br( esc_html( $log_msg ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped with esc_html before nl2br. ?></div>
												</details>
											<?php else : ?>
												<?php echo nl2br( esc_html( $log_msg ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped with esc_html before nl2br. ?>
											<?php endif; ?>
										</td>
										<td class="wpsus-col-sig">
											<?php if ( '' !== $log_hash ) : ?>
												<code class="wpsus-hash" title="<?php echo esc_attr( $log_hash ); ?>"><?php echo esc_html( substr( $log_hash, 0, 12 ) ); ?>…</code>
											<?php else : ?>
												<span class="wpsus-muted"><?php esc_html_e( 'Unsigned', 'wp-sheets-universal-sync' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>

					<div class="wpsus-list-foot">
						<span class="wpsus-list-count">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: first row number, 2: last row number, 3: total rows. */
									__( 'Showing %1$d–%2$d of %3$d entries', 'wp-sheets-universal-sync' ),
									$shown_from,
									$shown_to,
									$total
								)
							);
							?>
						</span>
						<?php
						$this->render_pagination(
							$pages,
							$paged,
							static function ( $page_number ) use ( $list_url ) {
								return $list_url( array( 'paged' => $page_number ) );
							},
							__( 'Log pages', 'wp-sheets-universal-sync' )
						);
						?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Human label for a form provider slug found in log rows.
	 *
	 * @param string $slug Provider slug.
	 * @return string
	 */
	private function provider_label( $slug ) {
		$slug = strtolower( trim( (string) $slug ) );
		if ( '' === $slug ) {
			return '';
		}
		$map = array(
			'cf7'            => 'Contact Form 7',
			'contact-form-7' => 'Contact Form 7',
			'elementor'      => 'Elementor Pro',
			'wpforms'        => 'WPForms',
			'gravityforms'   => 'Gravity Forms',
			'gravity'        => 'Gravity Forms',
			'ninjaforms'     => 'Ninja Forms',
			'test'           => 'Test',
			'plugin'         => 'Plugin',
			'wordpress'      => 'WordPress',
			'google_sheets'  => 'Google Sheets',
			'smtp'           => 'Email / SMTP',
			'security'       => 'Security',
		);
		return isset( $map[ $slug ] ) ? $map[ $slug ] : $slug;
	}

	/**
	 * Shorten a Google Spreadsheet ID for table cells. The full ID goes in the title.
	 *
	 * @param string $id Spreadsheet ID.
	 * @return string
	 */
	private function format_spreadsheet_id( $id ) {
		$id = (string) $id;
		if ( strlen( $id ) <= 14 ) {
			return $id;
		}
		return substr( $id, 0, 6 ) . '…' . substr( $id, -4 );
	}

	/**
	 * Render numbered pagination links with Prev / Next buttons.
	 *
	 * @param int      $total_pages  Total pages.
	 * @param int      $current      Current page number.
	 * @param callable $url_callback Returns the URL of one page number.
	 * @param string   $label        Accessible navigation label.
	 * @return void
	 */
	private function render_pagination( $total_pages, $current, $url_callback, $label ) {
		if ( $total_pages <= 1 ) {
			return;
		}

		$items = array( 1, $total_pages );
		for ( $i = max( 1, $current - 1 ); $i <= min( $total_pages, $current + 1 ); $i++ ) {
			$items[] = $i;
		}
		$items = array_values( array_unique( $items ) );
		sort( $items );
		?>
		<nav class="wpsus-pagination" aria-label="<?php echo esc_attr( $label ); ?>">
			<?php if ( $current > 1 ) : ?>
				<a class="wpsus-page-link" href="<?php echo esc_url( call_user_func( $url_callback, $current - 1 ) ); ?>"><?php esc_html_e( '← Prev', 'wp-sheets-universal-sync' ); ?></a>
			<?php else : ?>
				<span class="wpsus-page-link is-disabled" aria-disabled="true"><?php esc_html_e( '← Prev', 'wp-sheets-universal-sync' ); ?></span>
			<?php endif; ?>
			<?php
			$previous = 0;
			foreach ( $items as $number ) :
				if ( $number - $previous > 1 ) :
					?>
					<span class="wpsus-page-dots" aria-hidden="true">…</span>
					<?php
				endif;
				if ( $number === $current ) :
					?>
					<span class="wpsus-page-link is-active" aria-current="page"><?php echo esc_html( (string) $number ); ?></span>
					<?php
				else :
					?>
					<a class="wpsus-page-link" href="<?php echo esc_url( call_user_func( $url_callback, $number ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: page number. */ __( 'Page %d', 'wp-sheets-universal-sync' ), $number ) ); ?>"><?php echo esc_html( (string) $number ); ?></a>
					<?php
				endif;
				$previous = $number;
			endforeach;
			?>
			<?php if ( $current < $total_pages ) : ?>
				<a class="wpsus-page-link" href="<?php echo esc_url( call_user_func( $url_callback, $current + 1 ) ); ?>"><?php esc_html_e( 'Next →', 'wp-sheets-universal-sync' ); ?></a>
			<?php else : ?>
				<span class="wpsus-page-link is-disabled" aria-disabled="true"><?php esc_html_e( 'Next →', 'wp-sheets-universal-sync' ); ?></span>
			<?php endif; ?>
		</nav>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Setup Wizard page
	 * ----------------------------------------------------------------- */

	/**
	 * Wizard step labels.
	 *
	 * @return array<int,string>
	 */
	private function wizard_step_labels() {
		return array(
			1 => __( 'Welcome', 'wp-sheets-universal-sync' ),
			2 => __( 'Connection', 'wp-sheets-universal-sync' ),
			3 => __( 'Test', 'wp-sheets-universal-sync' ),
			4 => __( 'First rule', 'wp-sheets-universal-sync' ),
			5 => __( 'AI', 'wp-sheets-universal-sync' ),
			6 => __( 'Finish', 'wp-sheets-universal-sync' ),
		);
	}

	/**
	 * Render the setup wizard page.
	 *
	 * @return void
	 */
	public function render_wizard_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$requested = isset( $_GET['step'] ) ? absint( $_GET['step'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- step navigation only.
		if ( $requested < 1 || $requested > self::WIZARD_STEPS ) {
			$state     = self::wizard_state();
			$requested = ! empty( $state['completed'] ) ? 1 : (int) $state['step'];
			$requested = max( 1, min( self::WIZARD_STEPS, $requested ) );
		}
		$step   = $requested;
		$errors = $this->pull_wizard_errors();
		$labels = $this->wizard_step_labels();
		?>
		<div class="wrap wpsus-app wpsus-wizard">
			<div class="wpsus-wizard__bar">
				<div class="wpsus-brand">
					<span class="wpsus-brand__logo" aria-hidden="true"><?php $this->icon( 'sheet' ); ?></span>
					<span class="wpsus-brand__text">
						<span class="wpsus-brand__name"><?php esc_html_e( 'Sheets Universal Sync Setup', 'wp-sheets-universal-sync' ); ?></span>
						<span class="wpsus-brand__meta"><?php echo esc_html( sprintf( /* translators: 1: current step, 2: total steps. */ __( 'Step %1$d of %2$d', 'wp-sheets-universal-sync' ), $step, self::WIZARD_STEPS ) ); ?></span>
					</span>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<?php wp_nonce_field( 'wpsus_wizard', 'wpsus_wizard_nonce' ); ?>
					<input type="hidden" name="wpsus_wizard_action" value="skip_all" />
					<button type="submit" class="wpsus-btn wpsus-btn--ghost"><?php esc_html_e( 'Skip setup', 'wp-sheets-universal-sync' ); ?></button>
				</form>
			</div>

			<ol class="wpsus-stepper" aria-label="<?php esc_attr_e( 'Setup steps', 'wp-sheets-universal-sync' ); ?>">
				<?php foreach ( $labels as $number => $label ) : ?>
					<li class="wpsus-stepper__item <?php echo $number === $step ? 'is-current' : ( $number < $step ? 'is-done' : '' ); ?>" <?php echo $number === $step ? 'aria-current="step"' : ''; ?>>
						<span class="wpsus-stepper__dot"><?php echo $number < $step ? '&#10003;' : esc_html( (string) $number ); ?></span>
						<span class="wpsus-stepper__label"><?php echo esc_html( $label ); ?></span>
					</li>
				<?php endforeach; ?>
			</ol>

			<div class="wpsus-wizard__card">
				<?php if ( ! empty( $errors ) ) : ?>
					<div class="wpsus-alert wpsus-alert--error" role="alert">
						<?php foreach ( $errors as $error ) : ?>
							<p><?php echo esc_html( $error ); ?></p>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php
				switch ( $step ) {
					case 1:
						$this->render_wizard_step_welcome();
						break;
					case 2:
						$this->render_wizard_step_connection();
						break;
					case 3:
						$this->render_wizard_step_test();
						break;
					case 4:
						$this->render_wizard_step_rule();
						break;
					case 5:
						$this->render_wizard_step_ai();
						break;
					default:
						$this->render_wizard_step_finish();
						break;
				}
				?>
			</div>

			<p class="wpsus-wizard__foot">
				<?php esc_html_e( 'You can change all settings later from the plugin pages.', 'wp-sheets-universal-sync' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Wizard form open with hidden fields.
	 *
	 * @param int   $step  Step number.
	 * @param array $extra Extra hidden fields.
	 * @return void
	 */
	private function wizard_form_open( $step, $extra = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="wpsus-wizard__form">';
		wp_nonce_field( 'wpsus_wizard', 'wpsus_wizard_nonce' );
		echo '<input type="hidden" name="wpsus_wizard_action" value="step" />';
		echo '<input type="hidden" name="wpsus_wizard_step" value="' . esc_attr( (string) $step ) . '" />';
		foreach ( $extra as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" />';
		}
	}

	/**
	 * Wizard step 1: welcome.
	 *
	 * @return void
	 */
	private function render_wizard_step_welcome() {
		?>
		<div class="wpsus-wizard__head">
			<span class="wpsus-wizard__badge"><?php $this->icon( 'wand' ); ?></span>
			<h1><?php esc_html_e( 'Welcome to Sheets Universal Sync', 'wp-sheets-universal-sync' ); ?></h1>
			<p><?php esc_html_e( 'This wizard helps you connect Google Sheets and sync your form submissions. It takes about 2 minutes.', 'wp-sheets-universal-sync' ); ?></p>
		</div>

		<ul class="wpsus-checklist">
			<li><?php $this->icon( 'plug' ); ?><span><?php esc_html_e( 'Connect Google Sheets with your Google account (OAuth 2.0), Apps Script, or a Service Account.', 'wp-sheets-universal-sync' ); ?></span></li>
			<li><?php $this->icon( 'check' ); ?><span><?php esc_html_e( 'Send a test row to check the connection.', 'wp-sheets-universal-sync' ); ?></span></li>
			<li><?php $this->icon( 'list' ); ?><span><?php esc_html_e( 'Create your first sync rule for a form.', 'wp-sheets-universal-sync' ); ?></span></li>
			<li><?php $this->icon( 'shield' ); ?><span><?php esc_html_e( 'Optional: turn on AI summary and signed logs.', 'wp-sheets-universal-sync' ); ?></span></li>
		</ul>

		<?php $this->wizard_form_open( 1 ); ?>
			<div class="wpsus-wizard__actions">
				<button type="submit" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Start Setup', 'wp-sheets-universal-sync' ); ?> &rarr;</button>
				<button type="submit" name="wpsus_wizard_skip" value="1" class="wpsus-btn wpsus-btn--ghost"><?php esc_html_e( 'Skip wizard', 'wp-sheets-universal-sync' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Wizard step 2: connection.
	 *
	 * @return void
	 */
	private function render_wizard_step_connection() {
		$settings   = WPSUS_Settings::get_settings();
		$mode       = (string) $settings['connection_mode'];
		$mode       = in_array( $mode, array( 'webhook', 'service_account', 'oauth' ), true ) ? $mode : 'webhook';
		// Quick start: on a fresh setup, preselect Service Account JSON.
		if ( ! WPSUS_Settings::is_connection_ready( $settings ) && '' === trim( (string) $settings['webhook_url'] ) && '' === trim( (string) $settings['oauth_client_id'] ) ) {
			$mode = 'service_account';
		}
		$connected  = WPSUS_Google_OAuth::is_connected();
		$notice     = WPSUS_Google_OAuth::pull_notice();
		$has_secret = '' !== trim( (string) $settings['oauth_client_secret'] );
		$has_json   = '' !== trim( (string) $settings['service_account_json'] );
		$back_url   = $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 1 ) );
		?>
		<div class="wpsus-wizard__head">
			<h1><?php esc_html_e( 'Connect Google Sheets', 'wp-sheets-universal-sync' ); ?></h1>
			<p><?php esc_html_e( 'Pick one method. The plugin uses only the selected method. You can change it later.', 'wp-sheets-universal-sync' ); ?></p>
		</div>

		<?php if ( $notice ) : ?>
			<div class="wpsus-alert wpsus-alert--<?php echo esc_attr( $notice['type'] ); ?>" role="status"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
		<?php endif; ?>

		<?php $this->wizard_form_open( 2 ); ?>
			<div class="wpsus-methods" data-wpsus-methods data-wpsus-oauth-connected="<?php echo $connected ? '1' : '0'; ?>">
				<div class="wpsus-mode-grid wpsus-mode-grid--3" role="radiogroup" aria-label="<?php esc_attr_e( 'Connection method', 'wp-sheets-universal-sync' ); ?>">
					<label class="wpsus-mode">
						<input type="radio" name="wpsus_settings[connection_mode]" value="service_account" <?php checked( 'service_account', $mode ); ?> />
						<span class="wpsus-mode__body">
							<span class="wpsus-mode__title"><?php esc_html_e( 'Service Account', 'wp-sheets-universal-sync' ); ?> <span class="wpsus-mode__badge"><?php esc_html_e( 'Quick start', 'wp-sheets-universal-sync' ); ?></span></span>
							<span class="wpsus-mode__desc"><?php esc_html_e( 'Paste a JSON key and share the sheet with its email. No app verification screen.', 'wp-sheets-universal-sync' ); ?></span>
						</span>
					</label>
					<label class="wpsus-mode">
						<input type="radio" name="wpsus_settings[connection_mode]" value="oauth" <?php checked( 'oauth', $mode ); ?> />
						<span class="wpsus-mode__body">
							<span class="wpsus-mode__title"><?php esc_html_e( 'Google account', 'wp-sheets-universal-sync' ); ?></span>
							<span class="wpsus-mode__desc"><?php esc_html_e( 'Sign in with Google. Your site needs HTTPS.', 'wp-sheets-universal-sync' ); ?></span>
						</span>
					</label>
					<label class="wpsus-mode">
						<input type="radio" name="wpsus_settings[connection_mode]" value="webhook" <?php checked( 'webhook', $mode ); ?> />
						<span class="wpsus-mode__body">
							<span class="wpsus-mode__title"><?php esc_html_e( 'Apps Script Webhook', 'wp-sheets-universal-sync' ); ?></span>
							<span class="wpsus-mode__desc"><?php esc_html_e( 'Paste a Google Apps Script Web App URL.', 'wp-sheets-universal-sync' ); ?></span>
						</span>
					</label>
				</div>

				<div class="wpsus-method-panel" data-panel="oauth" <?php echo 'oauth' === $mode ? '' : 'hidden'; ?>>
					<?php if ( $connected ) : ?>
						<?php $this->render_oauth_status_box(); ?>
					<?php else : ?>
						<h2 class="wpsus-method-panel__title"><?php esc_html_e( 'Connect with Google', 'wp-sheets-universal-sync' ); ?></h2>
						<p class="wpsus-method-lead"><?php esc_html_e( 'Paste the Client ID and Client Secret from your Google Cloud OAuth client (Web application type). Then click Connect with Google.', 'wp-sheets-universal-sync' ); ?></p>
						<?php $this->render_oauth_https_warning(); ?>
						<div class="wpsus-field">
							<label for="wpsus-wiz-client-id"><?php esc_html_e( 'Google Client ID', 'wp-sheets-universal-sync' ); ?></label>
							<input type="text" id="wpsus-wiz-client-id" class="code" name="wpsus_settings[oauth_client_id]" value="<?php echo esc_attr( (string) $settings['oauth_client_id'] ); ?>" placeholder="1234567890-abc.apps.googleusercontent.com" autocomplete="off" spellcheck="false" />
						</div>
						<div class="wpsus-field">
							<label for="wpsus-wiz-client-secret"><?php esc_html_e( 'Google Client Secret', 'wp-sheets-universal-sync' ); ?></label>
							<input type="password" id="wpsus-wiz-client-secret" name="wpsus_settings[oauth_client_secret]" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo $has_secret ? esc_attr__( 'Saved. Leave blank to keep it.', 'wp-sheets-universal-sync' ) : esc_attr__( 'GOCSPX-...', 'wp-sheets-universal-sync' ); ?>" />
							<p class="description"><?php echo $has_secret ? esc_html__( 'A Client Secret is saved. It stays hidden.', 'wp-sheets-universal-sync' ) : esc_html__( 'Found next to the Client ID in Google Cloud Console.', 'wp-sheets-universal-sync' ); ?></p>
						</div>
						<div class="wpsus-method-actions">
							<button type="submit" name="wpsus_wizard_oauth_connect" value="1" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Connect with Google', 'wp-sheets-universal-sync' ); ?> &rarr;</button>
						</div>
						<?php $this->render_oauth_help_steps( 'wpsus-wiz-oauth-redirect', true ); ?>
					<?php endif; ?>
				</div>

				<div class="wpsus-method-panel" data-panel="webhook" <?php echo 'webhook' === $mode ? '' : 'hidden'; ?>>
					<h2 class="wpsus-method-panel__title"><?php esc_html_e( 'Apps Script Webhook', 'wp-sheets-universal-sync' ); ?></h2>
					<p class="wpsus-method-lead"><?php esc_html_e( 'Paste the Web App URL of your Apps Script deployment. The URL must end with /exec. Need the script? Open Help → Mode A.', 'wp-sheets-universal-sync' ); ?></p>
					<div class="wpsus-field">
						<label for="wpsus-wiz-webhook"><?php esc_html_e( 'Apps Script Web App URL', 'wp-sheets-universal-sync' ); ?></label>
						<input type="url" id="wpsus-wiz-webhook" class="code" name="wpsus_settings[webhook_url]" value="<?php echo esc_attr( (string) $settings['webhook_url'] ); ?>" placeholder="https://script.google.com/macros/s/.../exec" />
					</div>
					<div class="wpsus-field">
						<label for="wpsus-wiz-webhook-secret"><?php esc_html_e( 'Webhook shared secret', 'wp-sheets-universal-sync' ); ?></label>
						<input type="text" id="wpsus-wiz-webhook-secret" class="code" name="wpsus_settings[webhook_secret]" value="<?php echo esc_attr( isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '' ); ?>" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e( 'Generated on save', 'wp-sheets-universal-sync' ); ?>" />
						<p class="description"><?php esc_html_e( 'Copy this value into SHARED_SECRET in the Apps Script code. Leave blank to keep it.', 'wp-sheets-universal-sync' ); ?></p>
					</div>
				</div>

				<div class="wpsus-method-panel" data-panel="service_account" <?php echo 'service_account' === $mode ? '' : 'hidden'; ?>>
					<h2 class="wpsus-method-panel__title"><?php esc_html_e( 'Service Account JSON (quick start)', 'wp-sheets-universal-sync' ); ?></h2>
					<p class="wpsus-method-lead"><?php esc_html_e( 'Paste the full JSON key file. After you save, the plugin shows the service account email: share each target sheet with that email as Editor.', 'wp-sheets-universal-sync' ); ?></p>
					<div class="wpsus-field">
						<label for="wpsus-wiz-json"><?php esc_html_e( 'Service Account JSON key', 'wp-sheets-universal-sync' ); ?></label>
						<textarea id="wpsus-wiz-json" class="code" rows="5" name="wpsus_settings[service_account_json]" autocomplete="off" spellcheck="false" placeholder="<?php echo $has_json ? esc_attr__( 'A Service Account JSON is saved. Leave blank to keep it, or paste a new JSON to replace it.', 'wp-sheets-universal-sync' ) : esc_attr( '{"type":"service_account", ...}', 'wp-sheets-universal-sync' ); ?>"></textarea>
						<?php if ( $has_json ) : ?>
							<p class="description"><?php esc_html_e( 'The saved JSON key is hidden and not printed on this page.', 'wp-sheets-universal-sync' ); ?></p>
						<?php endif; ?>
					</div>
					<?php $this->render_service_account_help_steps( true ); ?>
				</div>
			</div>

			<div class="wpsus-wizard__actions">
				<a class="wpsus-btn wpsus-btn--ghost" href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Back', 'wp-sheets-universal-sync' ); ?></a>
				<button type="submit" class="wpsus-btn wpsus-btn--primary" data-wpsus-continue <?php echo ( 'oauth' === $mode && ! $connected ) ? 'hidden' : ''; ?>><?php esc_html_e( 'Save & Continue', 'wp-sheets-universal-sync' ); ?> &rarr;</button>
			</div>
		</form>

		<?php if ( $connected ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wpsus-oauth-disconnect wpsus-oauth-disconnect--center">
				<?php wp_nonce_field( 'wpsus_oauth_disconnect', 'wpsus_oauth_disconnect_nonce' ); ?>
				<input type="hidden" name="wpsus_oauth_return" value="wizard" />
				<button type="submit" name="wpsus_oauth_disconnect" value="1" class="wpsus-btn wpsus-btn--soft wpsus-btn--sm"><?php esc_html_e( 'Disconnect Google account', 'wp-sheets-universal-sync' ); ?></button>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Wizard step 3: test row.
	 *
	 * @return void
	 */
	private function render_wizard_step_test() {
		$rules          = get_option( WPSUS_Settings::RULES_OPTION, array() );
		$rules          = is_array( $rules ) ? $rules : array();
		$first_id       = ! empty( $rules[0]['spreadsheet_id'] ) ? (string) $rules[0]['spreadsheet_id'] : '';
		$first_tab      = ! empty( $rules[0]['sheet_name'] ) ? (string) $rules[0]['sheet_name'] : '';
		$settings       = WPSUS_Settings::get_settings();
		$mode_label     = $this->mode_label( (string) $settings['connection_mode'] );
		$connection_ok  = WPSUS_Settings::is_connection_ready( $settings );
		?>
		<div class="wpsus-wizard__head">
			<h1><?php esc_html_e( 'Test the connection', 'wp-sheets-universal-sync' ); ?></h1>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: connection mode. */
						__( 'Saved mode: %s. Send one test row to check that the plugin can write to your sheet.', 'wp-sheets-universal-sync' ),
						$mode_label
					)
				);
				?>
			</p>
		</div>

		<?php if ( ! $connection_ok ) : ?>
			<div class="wpsus-alert wpsus-alert--error" role="alert"><p><?php esc_html_e( 'The saved connection is incomplete. Go back and add the URL or JSON.', 'wp-sheets-universal-sync' ); ?></p></div>
		<?php endif; ?>

		<div class="wpsus-test-row">
			<label>
				<span><?php esc_html_e( 'Spreadsheet ID', 'wp-sheets-universal-sync' ); ?></span>
				<input type="text" id="wpsus-test-spreadsheet-id" class="code" value="<?php echo esc_attr( $first_id ); ?>" placeholder="<?php esc_attr_e( 'From your Google Sheet URL', 'wp-sheets-universal-sync' ); ?>" />
			</label>
			<label>
				<span><?php esc_html_e( 'Sheet / Tab name', 'wp-sheets-universal-sync' ); ?></span>
				<input type="text" id="wpsus-test-sheet-name" value="<?php echo esc_attr( $first_tab ); ?>" placeholder="Sheet1" />
			</label>
			<button type="button" class="wpsus-btn wpsus-btn--primary" id="wpsus-test-button"><?php esc_html_e( 'Send Test Row', 'wp-sheets-universal-sync' ); ?></button>
		</div>
		<div id="wpsus-test-result" class="wpsus-test-result" role="status" aria-live="polite"></div>
		<p class="description"><?php esc_html_e( 'The tab must already exist in the sheet. The test writes one row and one "Test" entry in Sync Logs.', 'wp-sheets-universal-sync' ); ?></p>

		<?php $this->wizard_form_open( 3 ); ?>
			<div class="wpsus-wizard__actions">
				<a class="wpsus-btn wpsus-btn--ghost" href="<?php echo esc_url( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 2 ) ) ); ?>">&larr; <?php esc_html_e( 'Back', 'wp-sheets-universal-sync' ); ?></a>
				<button type="submit" name="wpsus_wizard_skip" value="1" class="wpsus-btn wpsus-btn--ghost"><?php esc_html_e( 'Skip test', 'wp-sheets-universal-sync' ); ?></button>
				<button type="submit" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Continue', 'wp-sheets-universal-sync' ); ?> &rarr;</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Wizard step 4: first sync rule.
	 *
	 * @return void
	 */
	private function render_wizard_step_rule() {
		$rules     = get_option( WPSUS_Settings::RULES_OPTION, array() );
		$rules     = is_array( $rules ) ? $rules : array();
		$first_id  = ! empty( $rules[0]['spreadsheet_id'] ) ? (string) $rules[0]['spreadsheet_id'] : '';
		$first_tab = ! empty( $rules[0]['sheet_name'] ) ? (string) $rules[0]['sheet_name'] : '';
		$base      = 'wpsus_rules[rules][0]';
		$detected  = $this->manager->detect_provider();
		$active_forms = $this->manager->get_active_providers();
		?>
		<div class="wpsus-wizard__head">
			<h1><?php esc_html_e( 'Create your first sync rule', 'wp-sheets-universal-sync' ); ?></h1>
			<p><?php esc_html_e( 'A rule sends each new form submission to one sheet tab.', 'wp-sheets-universal-sync' ); ?></p>
			<?php if ( ! empty( $rules ) ) : ?>
				<p class="wpsus-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: rule count. */
							__( 'You already have %d saved rule(s). This step adds one more rule. You can skip it.', 'wp-sheets-universal-sync' ),
							count( $rules )
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>

		<?php $this->wizard_form_open( 4 ); ?>
			<input type="hidden" name="<?php echo esc_attr( $base ); ?>[enabled]" value="1" />
			<div class="wpsus-grid">
				<label>
					<span><?php esc_html_e( 'Form provider', 'wp-sheets-universal-sync' ); ?></span>
					<select name="<?php echo esc_attr( $base ); ?>[provider]" class="wpsus-provider-select">
						<option value=""><?php esc_html_e( '— Select provider —', 'wp-sheets-universal-sync' ); ?></option>
						<?php foreach ( $this->manager->get_rule_provider_choices() as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $detected, $slug ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php if ( '' !== $detected && isset( $active_forms[ $detected ] ) ) : ?>
						<small class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: form plugin name. */
									__( 'Detected from your active plugins: %s. You can change it.', 'wp-sheets-universal-sync' ),
									$active_forms[ $detected ]
								)
							);
							?>
						</small>
					<?php elseif ( count( $active_forms ) > 1 ) : ?>
						<small class="description"><?php esc_html_e( 'Several form plugins are active. Pick the one this rule is for.', 'wp-sheets-universal-sync' ); ?></small>
					<?php elseif ( empty( $active_forms ) ) : ?>
						<small class="description"><?php esc_html_e( 'No supported form plugin is active yet.', 'wp-sheets-universal-sync' ); ?></small>
					<?php endif; ?>
				</label>
				<label>
					<span><?php esc_html_e( 'Form ID (* = all forms)', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" class="wpsus-form-id-input" name="<?php echo esc_attr( $base ); ?>[form_id]" value="*" placeholder="*" />
					<select multiple size="4" class="wpsus-form-picker" aria-label="<?php esc_attr_e( 'Pick one or more forms from the selected plugin', 'wp-sheets-universal-sync' ); ?>">
						<option value="*"><?php esc_html_e( 'All forms (*)', 'wp-sheets-universal-sync' ); ?></option>
					</select>
					<small class="description"><?php esc_html_e( 'Hold Ctrl (Cmd on Mac) to pick more than one form. The picked IDs are written to the box above.', 'wp-sheets-universal-sync' ); ?></small>
				</label>
				<label>
					<span><?php esc_html_e( 'Google Spreadsheet ID', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" class="code" name="<?php echo esc_attr( $base ); ?>[spreadsheet_id]" value="<?php echo esc_attr( $first_id ); ?>" />
				</label>
				<label>
					<span><?php esc_html_e( 'Sheet / Tab name', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" name="<?php echo esc_attr( $base ); ?>[sheet_name]" value="<?php echo esc_attr( $first_tab ); ?>" placeholder="Sheet1" />
				</label>
				<label>
					<span><?php esc_html_e( 'Lookup column (optional)', 'wp-sheets-universal-sync' ); ?></span>
					<input type="text" name="<?php echo esc_attr( $base ); ?>[lookup_column]" value="_wpsus_id" placeholder="_wpsus_id" />
					<small class="description"><?php esc_html_e( 'Adds a row key column. The plugin updates the same row on resend and entry edit, deletes it on entry delete, and never appends a duplicate. Leave blank to only append. OAuth and Service Account modes only.', 'wp-sheets-universal-sync' ); ?></small>
				</label>
			</div>

			<div class="wpsus-checkboxes">
				<label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[auto_map]" value="1" checked /> <?php esc_html_e( 'Automatic field mapping (create headers in the sheet)', 'wp-sheets-universal-sync' ); ?></label>
				<label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[include_timestamp]" value="1" checked /> <?php esc_html_e( 'Add Timestamp column', 'wp-sheets-universal-sync' ); ?></label>
				<label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[include_page_url]" value="1" checked /> <?php esc_html_e( 'Add Page URL column', 'wp-sheets-universal-sync' ); ?></label>
				<label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[include_form_source]" value="1" checked /> <?php esc_html_e( 'Add Form Source column', 'wp-sheets-universal-sync' ); ?></label>
			</div>
			<p class="description"><?php esc_html_e( 'You can add field mapping later on the Sync Rules page. Automatic field mapping adds form fields as headers in row 1 of the sheet. It needs the Google Sheets API connection (OAuth or Service Account).', 'wp-sheets-universal-sync' ); ?></p>

			<div class="wpsus-wizard__actions">
				<a class="wpsus-btn wpsus-btn--ghost" href="<?php echo esc_url( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 3 ) ) ); ?>">&larr; <?php esc_html_e( 'Back', 'wp-sheets-universal-sync' ); ?></a>
				<button type="submit" name="wpsus_wizard_skip" value="1" class="wpsus-btn wpsus-btn--ghost"><?php esc_html_e( 'Skip for now', 'wp-sheets-universal-sync' ); ?></button>
				<button type="submit" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Save Rule & Continue', 'wp-sheets-universal-sync' ); ?> &rarr;</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Wizard step 5: AI (optional).
	 *
	 * @return void
	 */
	private function render_wizard_step_ai() {
		$ai      = WPSUS_AI::get_settings();
		$has_key = '' !== trim( (string) $ai['api_key'] );
		?>
		<div class="wpsus-wizard__head">
			<h1><?php esc_html_e( 'AI Summary (optional)', 'wp-sheets-universal-sync' ); ?></h1>
			<p><?php esc_html_e( 'AI can add a short summary column to synced rows. This step is optional. You can skip it and turn it on later in Settings.', 'wp-sheets-universal-sync' ); ?></p>
		</div>

		<?php $this->wizard_form_open( 5 ); ?>
			<div class="wpsus-field">
				<label class="wpsus-switch">
					<input type="checkbox" name="wpsus_ai[enabled]" value="1" <?php checked( ! empty( $ai['enabled'] ) ); ?> />
					<span class="wpsus-switch__track" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Enable AI summary', 'wp-sheets-universal-sync' ); ?></span>
				</label>
			</div>

			<div class="wpsus-field">
				<label for="wpsus-wiz-ai-endpoint"><?php esc_html_e( 'API endpoint', 'wp-sheets-universal-sync' ); ?></label>
				<input type="url" id="wpsus-wiz-ai-endpoint" class="code" name="wpsus_ai[endpoint]" value="<?php echo esc_attr( (string) $ai['endpoint'] ); ?>" placeholder="https://api.openai.com/v1/chat/completions" />
				<p class="description"><?php esc_html_e( 'Use any OpenAI-compatible chat completions endpoint.', 'wp-sheets-universal-sync' ); ?></p>
			</div>

			<div class="wpsus-field">
				<label for="wpsus-wiz-ai-model"><?php esc_html_e( 'Model', 'wp-sheets-universal-sync' ); ?></label>
				<input type="text" id="wpsus-wiz-ai-model" name="wpsus_ai[model]" value="<?php echo esc_attr( (string) $ai['model'] ); ?>" placeholder="gpt-4o-mini" />
			</div>

			<div class="wpsus-field">
				<label for="wpsus-wiz-ai-key"><?php esc_html_e( 'API key', 'wp-sheets-universal-sync' ); ?></label>
				<input type="password" id="wpsus-wiz-ai-key" name="wpsus_ai[api_key]" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo $has_key ? esc_attr__( 'A key is saved. Leave blank to keep it.', 'wp-sheets-universal-sync' ) : esc_attr__( 'Paste your AI API key', 'wp-sheets-universal-sync' ); ?>" />
				<p class="description"><?php esc_html_e( 'The key is stored in the database and never shown in logs.', 'wp-sheets-universal-sync' ); ?></p>
			</div>

			<div class="wpsus-wizard__actions">
				<a class="wpsus-btn wpsus-btn--ghost" href="<?php echo esc_url( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 4 ) ) ); ?>">&larr; <?php esc_html_e( 'Back', 'wp-sheets-universal-sync' ); ?></a>
				<button type="submit" name="wpsus_wizard_skip" value="1" class="wpsus-btn wpsus-btn--ghost"><?php esc_html_e( 'Skip AI', 'wp-sheets-universal-sync' ); ?></button>
				<button type="submit" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Save & Continue', 'wp-sheets-universal-sync' ); ?> &rarr;</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Wizard step 6: finish.
	 *
	 * @return void
	 */
	private function render_wizard_step_finish() {
		$settings = WPSUS_Settings::get_settings();
		$rules    = get_option( WPSUS_Settings::RULES_OPTION, array() );
		$rules    = is_array( $rules ) ? $rules : array();
		$active   = 0;
		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && ! empty( $rule['enabled'] ) ) {
				$active++;
			}
		}
		$mode_label = $this->mode_label( (string) $settings['connection_mode'] );
		?>
		<div class="wpsus-wizard__head">
			<span class="wpsus-wizard__badge wpsus-wizard__badge--ok"><?php $this->icon( 'check' ); ?></span>
			<h1><?php esc_html_e( 'Setup complete!', 'wp-sheets-universal-sync' ); ?></h1>
			<p><?php esc_html_e( 'Review your setup below, then open the Summary page.', 'wp-sheets-universal-sync' ); ?></p>
		</div>

		<ul class="wpsus-review">
			<li>
				<span class="wpsus-review__label"><?php esc_html_e( 'Connection', 'wp-sheets-universal-sync' ); ?></span>
				<span class="wpsus-review__value">
					<?php echo esc_html( $mode_label ); ?> —
					<?php echo WPSUS_Settings::is_connection_ready( $settings ) ? '<span class="wpsus-ok">' . esc_html__( 'Saved', 'wp-sheets-universal-sync' ) . '</span>' : '<span class="wpsus-bad">' . esc_html__( 'Not ready', 'wp-sheets-universal-sync' ) . '</span>'; ?>
				</span>
			</li>
			<li>
				<span class="wpsus-review__label"><?php esc_html_e( 'Sync rules', 'wp-sheets-universal-sync' ); ?></span>
				<span class="wpsus-review__value">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: active rules, 2: total rules. */
							__( '%1$d active of %2$d saved', 'wp-sheets-universal-sync' ),
							$active,
							count( $rules )
						)
					);
					?>
				</span>
			</li>
			<li>
				<span class="wpsus-review__label"><?php esc_html_e( 'AI summary', 'wp-sheets-universal-sync' ); ?></span>
				<span class="wpsus-review__value"><?php echo WPSUS_AI::is_ready() ? esc_html__( 'Ready', 'wp-sheets-universal-sync' ) : esc_html__( 'Off (optional)', 'wp-sheets-universal-sync' ); ?></span>
			</li>
		</ul>

		<?php $this->wizard_form_open( 6 ); ?>
			<div class="wpsus-wizard__actions">
				<a class="wpsus-btn wpsus-btn--ghost" href="<?php echo esc_url( $this->page_url( WPSUS_Settings::WIZARD_SLUG, array( 'step' => 5 ) ) ); ?>">&larr; <?php esc_html_e( 'Back', 'wp-sheets-universal-sync' ); ?></a>
				<button type="submit" class="wpsus-btn wpsus-btn--primary"><?php esc_html_e( 'Go to Summary', 'wp-sheets-universal-sync' ); ?> &rarr;</button>
			</div>
		</form>
		<?php
	}
}
