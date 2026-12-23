<?php
/**
 * A-to-Z journey test: one real WordPress install, one real Contact Form 7 form,
 * and every main plugin page and feature in user order.
 *
 * Google HTTP calls go to the in-memory FakeGoogle backend, mail is captured,
 * and the base TestCase restores all options, logs, queue rows and transients.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\FakeGoogle;
use WPSUS\Tests\Support\TestCase;
use WPSUS_Admin_UI;
use WPSUS_AI;
use WPSUS_Form_Manager;
use WPSUS_Google_Sheets;
use WPSUS_Provider_CF7;
use WPSUS_Retry_Queue;
use WPSUS_Settings;
use WPSUS_Sync_Engine;
use WPSUS_Sync_Log;

class EndToEndJourneyTest extends TestCase {

	const FORM_TITLE = 'A to Z Journey Form';

	/** @var WPSUS_Settings */
	private $settings;

	/** @var WPSUS_Form_Manager */
	private $manager;

	/** @var WPSUS_Admin_UI */
	private $admin;

	/** @var WPSUS_Google_Sheets */
	private $sheets;

	/** @var WPSUS_Sync_Engine */
	private $engine;

	/** @var callable */
	private $die_handler;

	/** @var string[] */
	private $die_handler_filters = array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xml_handler', 'wp_die_xmlrpc_handler' );

	/** @var bool */
	private $own_cf7_hook = false;

	/** @var int */
	private $form_id = 0;

	/** @var string */
	private $service_account_json = '';

	/** @var string */
	private $service_account_email = 'sync@example-project.iam.gserviceaccount.com';

	/** @var string */
	private $private_key_body = '';

	/** @var array<string,mixed> */
	private $saved_server = array();

	private $get_keys = array( 'step', 'wpsus_notice', 'wpsus_total', 'wpsus_valid', 'wpsus_invalid', 'wpsus_bad', 'source', 'status', 's', 'paged' );

	public function setUp(): void {
		parent::setUp();

		foreach ( array( 'HTTP_USER_AGENT', 'REQUEST_METHOD', 'REQUEST_URI', 'HTTP_REFERER', 'REMOTE_ADDR' ) as $key ) {
			$this->saved_server[ $key ] = isset( $_SERVER[ $key ] ) ? $_SERVER[ $key ] : null;
		}
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (A to Z PHPUnit test)';
		$_SERVER['REQUEST_METHOD']  = 'POST';
		$_SERVER['REQUEST_URI']     = '/contact/';
		$_SERVER['HTTP_REFERER']    = home_url( '/contact/' );
		$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
		$_GET                       = array();
		$_POST                      = array();

		$this->engine   = new WPSUS_Sync_Engine();
		$this->manager  = new WPSUS_Form_Manager( $this->engine );
		$this->manager->register_default_providers();
		$this->settings = new WPSUS_Settings( $this->manager );
		$this->admin    = new WPSUS_Admin_UI( $this->settings, $this->manager );
		$this->sheets   = new WPSUS_Google_Sheets();

		// The plugin normally registers the CF7 hook on plugins_loaded. Earlier
		// tests may remove it, so add our own only when it is missing.
		if ( ! has_action( 'wpcf7_mail_sent' ) ) {
			$provider = new WPSUS_Provider_CF7();
			$provider->register_hooks( $this->manager );
			$this->own_cf7_hook = true;
		}

		// Let in-process AJAX handlers end through wp_die() without killing PHPUnit.
		$this->die_handler = static function () {
			return static function ( $message = '', $title = '', $args = array() ) {
				throw new \RuntimeException( 'wp_die' );
			};
		};
		foreach ( $this->die_handler_filters as $filter ) {
			add_filter( $filter, $this->die_handler );
		}

		delete_transient( 'wpsus_resend_msg_' . get_current_user_id() );
		delete_transient( 'wpsus_alert_t_' . md5( 'alerts@example.test' ) );
		$this->resetCf7Submission();
		$this->fakeMail();
	}

	public function tearDown(): void {
		foreach ( $this->die_handler_filters as $filter ) {
			remove_filter( $filter, $this->die_handler );
		}
		if ( $this->own_cf7_hook ) {
			remove_all_actions( 'wpcf7_mail_sent' );
		}
		unregister_setting( WPSUS_Settings::GROUP, WPSUS_Settings::OPTION );
		unregister_setting( WPSUS_AI::GROUP, WPSUS_AI::OPTION );
		$this->resetCf7Submission();

		if ( $this->form_id > 0 ) {
			wp_delete_post( $this->form_id, true );
		}
		$_GET  = array();
		$_POST = array();
		foreach ( $this->saved_server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		delete_transient( 'wpsus_resend_msg_' . get_current_user_id() );

		parent::tearDown();
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ----------------------------------------------------------------- */

	private function render( $method ) {
		ob_start();
		try {
			$this->admin->$method();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		return (string) ob_get_clean();
	}

	/**
	 * Call an AJAX handler in-process and decode the JSON reply.
	 *
	 * @param callable $callback Handler.
	 * @param array    $post     $_POST data.
	 * @return array
	 */
	private function ajax( callable $callback, array $post = array() ) {
		$_POST    = $post;
		$_REQUEST = $post;
		ob_start();
		try {
			call_user_func( $callback );
		} catch ( \RuntimeException $e ) {
			// wp_send_json() ends in wp_die(); our die handler throws.
		}
		$out      = (string) ob_get_clean();
		$_POST    = array();
		$_REQUEST = array();

		$decoded = json_decode( $out, true );
		$this->assertIsArray( $decoded, 'AJAX handler must return JSON. Output: ' . $out );
		return $decoded;
	}

	private function ajaxNonce() {
		return wp_create_nonce( 'wpsus_admin_nonce' );
	}

	/**
	 * Create a real RSA service-account key so OAuth JWT signing is exercised.
	 *
	 * @return void
	 */
	private function buildServiceAccount() {
		$openssl_args = array(
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		);
		$config_path  = dirname( PHP_BINARY ) . '/extras/openssl/openssl.cnf';
		if ( is_file( $config_path ) ) {
			$openssl_args['config'] = $config_path;
		}
		$key = @openssl_pkey_new( $openssl_args );
		if ( false === $key ) {
			$this->markTestSkipped( 'OpenSSL key generation is not available in this PHP build.' );
		}
		if ( ! openssl_pkey_export( $key, $pem, null, $openssl_args ) ) {
			$this->markTestSkipped( 'OpenSSL could not export the test key.' );
		}
		$lines                   = preg_split( '/\r?\n/', (string) $pem );
		$this->private_key_body  = isset( $lines[1] ) ? trim( (string) $lines[1] ) : '';
		$this->service_account_json = wp_json_encode(
			array(
				'type'         => 'service_account',
				'client_email' => $this->service_account_email,
				'private_key'  => $pem,
				'token_uri'    => 'https://oauth2.googleapis.com/token',
			)
		);
	}

	/**
	 * Save Service Account settings through the real sanitizer.
	 *
	 * @param array $extra Extra raw fields.
	 * @return array Saved settings.
	 */
	private function saveServiceAccountSettings( array $extra = array() ) {
		$this->resetSettingsErrors();
		$raw = array_merge(
			array(
				'connection_mode'      => 'service_account',
				'service_account_json' => $this->service_account_json,
				'webhook_url'          => '',
				'oauth_client_id'      => '',
				'oauth_client_secret'  => '',
				'email_alerts'         => '1',
				'alert_email'          => 'alerts@example.test',
			),
			$extra
		);
		$clean = $this->settings->sanitize_settings( $raw );
		$this->assertSame( array(), $this->settingsErrorCodes(), 'Valid Service Account settings must save without errors.' );
		update_option( WPSUS_Settings::OPTION, $clean, false );
		return $clean;
	}

	/**
	 * Create a real Contact Form 7 form and return its post ID.
	 *
	 * @return int
	 */
	private function createCf7Form() {
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			$this->markTestSkipped( 'Contact Form 7 is not active on this site.' );
		}
		$template = \WPCF7_ContactForm::get_template( array( 'title' => self::FORM_TITLE ) );
		$props    = $template->get_properties();
		$props['form']               = "[text* your-name]\n[email* your-email]\n[text your-subject]\n[textarea your-message]\n[submit \"Send\"]";
		$props['mail']['recipient']  = 'owner@example.test';
		$props['mail']['subject']    = 'A to Z test notification';
		$props['mail']['body']       = "Name: [your-name]\nEmail: [your-email]\nSubject: [your-subject]\nMessage: [your-message]";
		$props['mail']['additional_headers'] = 'Reply-To: [your-email]';
		$template->set_properties( $props );
		$form_id = (int) $template->save();
		$this->assertGreaterThan( 0, $form_id, 'The real CF7 form must be saved.' );
		return $form_id;
	}

	private function resetCf7Submission() {
		if ( class_exists( 'WPCF7_Submission' ) ) {
			$property = new \ReflectionProperty( 'WPCF7_Submission', 'instance' );
			$property->setAccessible( true );
			$property->setValue( null, null );
		}
	}

	/**
	 * Submit the real CF7 form in-process. Fake mail is on and Google HTTP is faked.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $fields  Field key => value.
	 * @return array CF7 submit result.
	 */
	private function submitCf7( $form_id, array $fields ) {
		$this->resetCf7Submission();
		$this->fakeMail();
		$_POST = array_merge(
			$fields,
			array(
				'_wpcf7'                  => (string) $form_id,
				'_wpcf7_version'          => \WPCF7_VERSION,
				'_wpcf7_locale'           => 'en_US',
				'_wpcf7_unit_tag'         => 'wpcf7-f' . $form_id . '-o1',
				'_wpcf7_container_post'   => '0',
				'_wpcf7_posted_data_hash' => '',
				'_wpnonce'                => wp_create_nonce( 'wp_rest' ),
			)
		);
		$form   = \WPCF7_ContactForm::get_instance( $form_id );
		$this->assertNotNull( $form, 'The CF7 form must load.' );
		$result = $form->submit();
		$this->assertSame( 'mail_sent', isset( $result['status'] ) ? $result['status'] : '', 'CF7 must send the form. ' . wp_json_encode( $result ) );
		$_POST = array();
		return $result;
	}

	/**
	 * Find a data row by row key in a fake tab.
	 *
	 * @param string $tab Tab name.
	 * @param string $key Row key.
	 * @return array{row:array,row_number:int,headers:array}|null
	 */
	private function findRowByKey( $tab, $key ) {
		$rows = FakeGoogle::rows( $tab );
		if ( empty( $rows ) ) {
			return null;
		}
		$headers = array_values( $rows[0] );
		$lookup  = null;
		foreach ( $headers as $index => $header ) {
			if ( '_wpsus_id' === strtolower( trim( (string) $header ) ) ) {
				$lookup = $index;
				break;
			}
		}
		if ( null === $lookup ) {
			return null;
		}
		foreach ( $rows as $row_number => $row ) {
			if ( 0 === $row_number ) {
				continue;
			}
			if ( isset( $row[ $lookup ] ) && $key === (string) $row[ $lookup ] ) {
				return array(
					'row'        => array_values( $row ),
					'row_number' => (int) $row_number + 1,
					'headers'    => $headers,
				);
			}
		}
		return null;
	}

	/**
	 * Value of one header in one row.
	 *
	 * @param array  $row     Row values.
	 * @param array  $headers Header values.
	 * @param string $header  Header name.
	 * @return string|null
	 */
	private function cell( array $row, array $headers, $header ) {
		foreach ( $headers as $index => $name ) {
			if ( strtolower( trim( (string) $name ) ) === strtolower( trim( (string) $header ) ) ) {
				return isset( $row[ $index ] ) ? (string) $row[ $index ] : '';
			}
		}
		return null;
	}

	private function makeDue() {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->queue_table} SET next_attempt_at = %s WHERE status = 'pending' AND id > %d",
				'2020-01-01 00:00:00',
				$this->max_queue_id
			)
		);
	}

	private function clearQueryFlags() {
		foreach ( $this->get_keys as $key ) {
			unset( $_GET[ $key ] );
		}
	}

	/* ---------------------------------------------------------------------
	 * The A to Z journey
	 * ----------------------------------------------------------------- */

	public function test_a_to_z_full_plugin_journey() {
		global $wpdb;

		// wp_send_json() ends in wp_die() only during AJAX requests; the test
		// die handler turns that wp_die() into an exception so PHPUnit continues.
		if ( ! defined( 'DOING_AJAX' ) ) {
			define( 'DOING_AJAX', true );
		}

		/* -----------------------------------------------------------------
		 * A. Install and activation state
		 * ----------------------------------------------------------------- */
		$this->assertTrue( class_exists( 'WPSUS_Plugin' ), 'Plugin bootstrap class must load.' );
		$this->assertSame( '1.9.0', WPSUS_VERSION, 'Plugin version must be 1.9.0.' );
		$this->assertSame( $this->log_table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->log_table ) ), 'Sync Logs table must exist.' );
		$this->assertSame( $this->queue_table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->queue_table ) ), 'Retry queue table must exist.' );
		$this->assertNotFalse( get_option( WPSUS_Settings::OPTION, false ), 'Connection settings option must exist.' );
		$this->assertNotFalse( get_option( WPSUS_Settings::RULES_OPTION, false ), 'Sync rules option must exist.' );
		$this->assertNotFalse( get_option( WPSUS_Settings::WIZARD_OPTION, false ), 'Wizard option must exist.' );
		$this->assertSame( WPSUS_Retry_Queue::DB_VERSION, (string) get_option( WPSUS_Retry_Queue::DB_OPTION ), 'Retry queue DB version must be current.' );
		$this->assertTrue( (bool) wp_next_scheduled( WPSUS_Retry_Queue::CRON_HOOK ), 'Retry cron event must be scheduled.' );

		$providers = $this->manager->get_providers();
		$this->assertArrayHasKey( 'cf7', $providers, 'Contact Form 7 provider must be registered.' );
		$this->assertArrayHasKey( 'elementor', $providers, 'Elementor provider must be registered.' );
		$this->assertArrayHasKey( 'wpforms', $providers, 'WPForms provider must be registered.' );
		$this->assertArrayHasKey( 'gravityforms', $providers, 'Gravity Forms provider must be registered.' );
		$this->assertArrayHasKey( 'ninjaforms', $providers, 'Ninja Forms provider must be registered.' );
		$this->assertTrue( $providers['cf7']->is_available(), 'Contact Form 7 must be detected as active on this site.' );
		$this->assertContains( $this->manager->detect_provider(), array( 'cf7', 'elementor' ), 'An active form provider must be detected.' );

		/* -----------------------------------------------------------------
		 * B. Fresh install: setup wizard steps 1 to 6 render
		 * ----------------------------------------------------------------- */
		update_option( WPSUS_Settings::OPTION, WPSUS_Settings::defaults(), false );
		update_option( WPSUS_Settings::RULES_OPTION, array(), false );
		update_option( WPSUS_Settings::WIZARD_OPTION, array( 'completed' => 0, 'step' => 1 ), false );
		delete_option( 'wpsus_oauth' );

		$state = WPSUS_Admin_UI::wizard_state();
		$this->assertSame( 0, (int) $state['completed'], 'Wizard must start as not completed.' );
		$this->assertSame( 1, (int) $state['step'], 'Wizard must start at step 1.' );

		$_GET['step'] = '1';
		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 1 of 6', $out );
		$this->assertStringContainsString( 'Welcome to Sheets Universal Sync', $out );
		$this->assertStringContainsString( 'Start Setup', $out );
		$this->assertStringContainsString( 'name="wpsus_wizard_nonce"', $out );

		$_GET['step'] = '2';
		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 2 of 6', $out );
		$this->assertStringContainsString( 'Connect Google Sheets', $out );
		$this->assertStringContainsString( 'Service Account JSON (quick start)', $out );
		$this->assertStringContainsString( 'Quick start', $out );
		$this->assertStringContainsString( 'Save &amp; Continue', $out );
		$this->assertStringContainsString( 'Google Sheets API', $out );

		$_GET['step'] = '3';
		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 3 of 6', $out );
		$this->assertStringContainsString( 'Test the connection', $out );
		$this->assertStringContainsString( 'Send Test Row', $out );

		$_GET['step'] = '4';
		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 4 of 6', $out );
		$this->assertStringContainsString( 'Create your first sync rule', $out );
		$this->assertStringContainsString( 'name="wpsus_rules[rules][0][lookup_column]" value="_wpsus_id"', $out );
		$this->assertStringContainsString( 'Save Rule &amp; Continue', $out );

		$_GET['step'] = '5';
		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 5 of 6', $out );
		$this->assertStringContainsString( 'AI Summary (optional)', $out );
		$this->assertStringContainsString( 'Skip AI', $out );

		$_GET['step'] = '6';
		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 6 of 6', $out );
		$this->assertStringContainsString( 'Setup complete!', $out );
		$this->assertStringContainsString( 'Not ready', $out, 'Fresh install has no saved connection yet.' );
		$this->clearQueryFlags();

		$summary_empty = $this->render( 'render_summary_page' );
		$this->assertStringContainsString( 'Setup is not finished.', $summary_empty );
		$this->assertStringContainsString( 'Open Setup Wizard', $summary_empty );

		/* -----------------------------------------------------------------
		 * C. Connect Google with a Service Account JSON key
		 * ----------------------------------------------------------------- */
		$this->buildServiceAccount();
		$clean = $this->saveServiceAccountSettings();
		$this->assertSame( 'service_account', $clean['connection_mode'] );
		$this->assertSame( 1, $clean['email_alerts'] );
		$this->assertSame( 'alerts@example.test', $clean['alert_email'] );
		$this->assertTrue( WPSUS_Settings::is_connection_ready(), 'Connection must be ready after saving a valid key.' );
		$this->assertSame( $this->service_account_email, WPSUS_Settings::get_service_account_email(), 'Service account email must be read from the saved key.' );

		// Bad JSON must be rejected and must not replace the saved key.
		$this->resetSettingsErrors();
		$bad = $this->settings->sanitize_settings(
			array(
				'connection_mode'      => 'service_account',
				'service_account_json' => wp_json_encode(
					array(
						'type'         => 'service_account',
						'client_email' => 'bad@example.test',
						'private_key'  => 'not-a-key',
					)
				),
				'email_alerts'         => '1',
				'alert_email'          => 'alerts@example.test',
			)
		);
		$this->assertContains( 'wpsus_bad_json', $this->settingsErrorCodes(), 'Invalid Service Account JSON must add an error.' );
		$this->assertSame( $this->service_account_json, $bad['service_account_json'], 'Invalid JSON must keep the previous valid key.' );
		update_option( WPSUS_Settings::OPTION, $clean, false );

		$this->settings->register_settings();
		$out = $this->render( 'render_settings_page' );
		$this->assertStringContainsString( 'Google Sheets Connection', $out );
		$this->assertStringContainsString( 'Save Connection Settings', $out );
		$this->assertStringContainsString( 'Failure Alerts', $out );
		$this->assertStringContainsString( 'Test Connection', $out );
		$this->assertStringContainsString( 'Create Spreadsheet &amp; Sheet', $out );
		$this->assertStringContainsString( 'Sheet Columns', $out );
		$this->assertStringContainsString( 'View / Clear / Download Sheet', $out );
		$this->assertStringContainsString( 'AI Summary', $out );
		$this->assertStringContainsString( $this->service_account_email, $out, 'Saved service account email must show on Settings.' );
		$this->assertStringContainsString( 'wpsus-sa-email', $out );
		$this->assertStringNotContainsString( 'PRIVATE KEY-----', $out, 'Private key must never be printed.' );
		if ( '' !== $this->private_key_body ) {
			$this->assertStringNotContainsString( $this->private_key_body, $out, 'Private key body must never be printed.' );
		}

		/* -----------------------------------------------------------------
		 * D. Create a real CF7 form and test the form/field pickers
		 * ----------------------------------------------------------------- */
		$this->form_id = $this->createCf7Form();
		$this->assertSame( self::FORM_TITLE, get_the_title( $this->form_id ) );

		$reply = $this->ajax(
			array( $this->admin, 'ajax_get_forms' ),
			array(
				'nonce'    => $this->ajaxNonce(),
				'provider' => 'cf7',
			)
		);
		$this->assertTrue( $reply['success'], 'Form list AJAX must succeed: ' . wp_json_encode( $reply ) );
		$form_ids = wp_list_pluck( $reply['data']['forms'], 'id' );
		$this->assertContains( (string) $this->form_id, $form_ids, 'The new CF7 form must appear in the form picker.' );

		$reply = $this->ajax(
			array( $this->admin, 'ajax_get_fields' ),
			array(
				'nonce'    => $this->ajaxNonce(),
				'provider' => 'cf7',
				'form_id'  => (string) $this->form_id,
			)
		);
		$this->assertTrue( $reply['success'], 'Field list AJAX must succeed.' );
		$field_keys = wp_list_pluck( $reply['data']['fields'], 'key' );
		foreach ( array( 'your-name', 'your-email', 'your-subject', 'your-message' ) as $expected_key ) {
			$this->assertContains( $expected_key, $field_keys, 'Field picker must list ' . $expected_key . '.' );
		}

		// Bad nonce must be blocked.
		$reply = $this->ajax(
			array( $this->admin, 'ajax_get_forms' ),
			array(
				'nonce'    => 'bad-nonce',
				'provider' => 'cf7',
			)
		);
		$this->assertFalse( $reply['success'] );
		$this->assertStringContainsString( 'Security check failed', $reply['data']['message'] );

		/* -----------------------------------------------------------------
		 * E. Test row and sheet tools (create, tabs, columns, view, CSV, clear)
		 * ----------------------------------------------------------------- */
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', 'Email' ),
					array( 'Existing', 'existing@example.test' ),
				),
			)
		);
		FakeGoogle::$drive_files = array(
			array(
				'id'   => self::SID,
				'name' => 'A to Z Workbook',
			),
		);

		$reply = $this->ajax(
			array( $this->settings, 'ajax_send_test' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Sheet1',
			)
		);
		$this->assertTrue( $reply['success'], 'Test row AJAX must succeed: ' . wp_json_encode( $reply ) );
		$this->assertStringContainsString( 'Test row sent', $reply['data']['message'] );
		$this->assertCount( 3, FakeGoogle::rows( 'Sheet1' ), 'Header, existing row and test row must be in the sheet.' );
		$this->assertSame( 'WPSUS Test Row', FakeGoogle::rows( 'Sheet1' )[2][0] );
		$this->assertSame( 'test', $this->lastLog()->source );
		$this->assertSame( 'success', $this->lastLog()->status );
		$this->assertSame( 'Test row appended successfully.', $this->lastLog()->message );

		// Add a tab to the existing spreadsheet.
		$reply = $this->ajax(
			array( $this->settings, 'ajax_create_sheet' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'mode'           => 'add',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Tools Tab',
			)
		);
		$this->assertTrue( $reply['success'], 'Add tab AJAX must succeed: ' . wp_json_encode( $reply ) );
		$this->assertSame( 'Tools Tab', $reply['data']['sheet_name'] );
		$this->assertSame( array(), FakeGoogle::rows( 'Tools Tab' ) );
		$this->assertSame( 'success', $this->lastLog()->status );

		// Columns: add, rename, move, delete.
		$reply = $this->ajax(
			array( $this->settings, 'ajax_columns' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'add',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Tools Tab',
				'header'         => 'Name',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertSame( array( 'Name' ), $reply['data']['headers'] );

		$reply = $this->ajax(
			array( $this->settings, 'ajax_columns' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'add',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Tools Tab',
				'header'         => 'Email',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertSame( array( 'Name', 'Email' ), $reply['data']['headers'] );

		$reply = $this->ajax(
			array( $this->settings, 'ajax_columns' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'edit',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Tools Tab',
				'index'          => 1,
				'header'         => 'Email Address',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertSame( array( 'Name', 'Email Address' ), $reply['data']['headers'] );

		$reply = $this->ajax(
			array( $this->settings, 'ajax_columns' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'move',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Tools Tab',
				'index'          => 1,
				'direction'      => 'up',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertSame( array( 'Email Address', 'Name' ), $reply['data']['headers'] );

		$reply = $this->ajax(
			array( $this->settings, 'ajax_columns' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'delete',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Tools Tab',
				'index'          => 0,
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertSame( array( 'Name' ), $reply['data']['headers'] );

		$reply = $this->ajax(
			array( $this->settings, 'ajax_columns' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'list',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Tools Tab',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertSame( array( 'Name' ), $reply['data']['headers'] );

		// View sheet data.
		$reply = $this->ajax(
			array( $this->settings, 'ajax_sheet_data' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'view',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Sheet1',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertCount( 3, $reply['data']['rows'] );
		$this->assertSame( array( 'Name', 'Email' ), $reply['data']['rows'][0] );
		$this->assertStringContainsString( 'rows loaded', $reply['data']['message'] );

		// CSV download must neutralize spreadsheet formulas.
		FakeGoogle::add_tab(
			'CsvTab',
			array(
				array( 'Col A', 'Col B' ),
				array( '=SUM(A1)', '+1' ),
				array( '-2', '@cmd' ),
			)
		);
		$reply = $this->ajax(
			array( $this->settings, 'ajax_sheet_data' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'download',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'CsvTab',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertSame( 'CsvTab.csv', $reply['data']['filename'] );
		$this->assertStringContainsString( "'=SUM(A1)", $reply['data']['csv'] );
		$this->assertStringContainsString( "'+1", $reply['data']['csv'] );
		$this->assertStringContainsString( "'-2", $reply['data']['csv'] );
		$this->assertStringContainsString( "'@cmd", $reply['data']['csv'] );

		// Clear data and keep the header row.
		FakeGoogle::add_tab(
			'DataTab',
			array(
				array( 'Name', 'Email' ),
				array( 'Old 1', 'one@example.test' ),
				array( 'Old 2', 'two@example.test' ),
			)
		);
		$reply = $this->ajax(
			array( $this->settings, 'ajax_sheet_data' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'op'             => 'clear',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'DataTab',
				'keep_header'    => '1',
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertStringContainsString( 'header row (row 1) is kept', $reply['data']['message'] );
		$this->assertSame( array( array( 'Name', 'Email' ) ), FakeGoogle::rows( 'DataTab' ) );

		// Spreadsheet list and tab picker.
		$reply = $this->ajax(
			array( $this->admin, 'ajax_get_spreadsheets' ),
			array( 'nonce' => $this->ajaxNonce() )
		);
		$this->assertTrue( $reply['success'], 'Spreadsheet list AJAX must succeed: ' . wp_json_encode( $reply ) );
		$this->assertSame( array( array( 'id' => self::SID, 'name' => 'A to Z Workbook' ) ), $reply['data']['spreadsheets'] );

		$reply = $this->ajax(
			array( $this->admin, 'ajax_get_sheet_tabs' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'spreadsheet_id' => self::SID,
			)
		);
		$this->assertTrue( $reply['success'] );
		$this->assertContains( 'Sheet1', $reply['data']['tabs'] );

		// Create a new spreadsheet needs OAuth mode.
		$this->connectOAuth();
		$reply = $this->ajax(
			array( $this->settings, 'ajax_create_sheet' ),
			array(
				'nonce'      => $this->ajaxNonce(),
				'mode'       => 'create',
				'title'      => 'A to Z New Sheet',
				'sheet_name' => 'Leads',
			)
		);
		$this->assertTrue( $reply['success'], 'Create spreadsheet AJAX must succeed in OAuth mode: ' . wp_json_encode( $reply ) );
		$this->assertSame( 'NEW_Sheet_ID_1234567890', $reply['data']['spreadsheet_id'] );
		$this->assertStringContainsString( 'docs.google.com/spreadsheets/d/', $reply['data']['spreadsheet_url'] );
		$this->assertSame( 'success', $this->lastLog()->status );
		$this->assertSame( 'Create Spreadsheet', $this->lastLog()->form_title );

		// Back to Service Account mode for the main journey.
		$clean = $this->saveServiceAccountSettings();
		$this->assertSame( 'service_account', WPSUS_Settings::get_settings()['connection_mode'] );

		/* -----------------------------------------------------------------
		 * F. Create the sync rule through the real rule sanitizer
		 * ----------------------------------------------------------------- */
		$this->resetSettingsErrors();
		$rules = $this->settings->sanitize_rules(
			array(
				'rules' => array(
					array(
						'enabled'             => '1',
						'provider'            => 'cf7',
						'form_id'             => (string) $this->form_id,
						'spreadsheet_id'      => self::SID,
						'sheet_name'          => '{form_title} ({form_id})',
						'lookup_column'       => '_wpsus_id',
						'auto_map'            => '1',
						'auto_create_tab'     => '1',
						'include_timestamp'   => '1',
						'include_page_url'    => '1',
						'include_form_source' => '1',
						'mapping'             => array(),
					),
				),
			)
		);
		$this->assertCount( 1, $rules, 'A valid rule must be saved.' );
		$rule = $rules[0];
		$this->assertSame( 'cf7', $rule['provider'] );
		$this->assertSame( (string) $this->form_id, $rule['form_id'] );
		$this->assertSame( '_wpsus_id', $rule['lookup_column'] );
		$this->assertSame( 1, $rule['auto_map'] );
		$this->assertSame( 1, $rule['auto_create_tab'] );
		$this->assertSame( 1, $rule['include_timestamp'] );
		$this->assertSame( 1, $rule['include_page_url'] );
		$this->assertSame( 1, $rule['include_form_source'] );
		update_option( WPSUS_Settings::RULES_OPTION, $rules, false );

		// Invalid rules are rejected.
		$this->assertSame(
			array(),
			$this->settings->sanitize_rules(
				array(
					'rules' => array(
						array( 'provider' => 'unknown', 'spreadsheet_id' => self::SID, 'sheet_name' => 'Sheet1' ),
						array( 'provider' => 'cf7', 'spreadsheet_id' => 'short', 'sheet_name' => 'Sheet1' ),
						array( 'provider' => 'cf7', 'spreadsheet_id' => self::SID, 'sheet_name' => '   ' ),
					),
				)
			),
			'Bad rules must be dropped.'
		);

		$active_providers = $this->manager->get_active_providers();
		$this->assertArrayHasKey( 'cf7', $active_providers );
		$tab            = 'A to Z Journey Form (' . $this->form_id . ')';
		$expected_heads = array(
			'Submitted At',
			'Page URL',
			'Form Source',
			'your-name',
			'your-email',
			'your-subject',
			'your-message',
			'_wpsus_id',
		);

		/* -----------------------------------------------------------------
		 * G. Real CF7 submission -> provider hook -> engine -> fake Google
		 * ----------------------------------------------------------------- */
		// Drop the Service Account token cached by the earlier sheet-tool AJAX calls.
		delete_transient(
			WPSUS_Google_Sheets::TOKEN_TRANSIENT . md5(
				trim( $this->service_account_json ) . '|' . WPSUS_Google_Sheets::SHEETS_SCOPE . '|' . WPSUS_Google_Sheets::DRIVE_SCOPE
			)
		);
		FakeGoogle::reset();
		FakeGoogle::$token_reply = array(
			'access_token' => 'sa-atoz-token',
			'expires_in'   => 3600,
		);

		$this->submitCf7(
			$this->form_id,
			array(
				'your-name'    => 'Asha Patil',
				'your-email'   => 'asha@example.test',
				'your-subject' => 'Admission',
				'your-message' => 'Please share course details',
			)
		);

		$this->assertSame( 1, FakeGoogle::count( 'token' ), 'Service Account JWT token must be requested once.' );
		$this->assertSame( 'urn:ietf:params:oauth:grant-type:jwt-bearer', FakeGoogle::$token_request['grant_type'] );
		$this->assertSame( 1, FakeGoogle::count( 'add_sheet' ), 'Missing tab must be created automatically.' );
		$this->assertSame( $expected_heads, FakeGoogle::rows( $tab )[0], 'Row 1 headers must match the mapped fields and lookup column.' );
		$this->assertCount( 1, FakeGoogle::data_rows( $tab ), 'One real form submission must add one row.' );

		$first = FakeGoogle::data_rows( $tab )[0];
		$this->assertNotSame( '', $first[0], 'Submitted At must be filled.' );
		$this->assertSame( home_url( '/contact/' ), $first[1], 'Page URL must come from the form page.' );
		$this->assertSame( self::FORM_TITLE . ' (' . $this->form_id . ')', $first[2], 'Form Source must show form title and ID.' );
		$this->assertSame( 'Asha Patil', $first[3] );
		$this->assertSame( 'asha@example.test', $first[4] );
		$this->assertSame( 'Admission', $first[5] );
		$this->assertSame( 'Please share course details', $first[6] );
		$this->assertMatchesRegularExpression( '/^cf7-' . $this->form_id . '-[a-f0-9]{16}$/', $first[7], 'Row key must use the CF7 hash fallback.' );
		$first_key = $first[7];

		$log = $this->lastLog();
		$this->assertSame( 'sheets', $log->source );
		$this->assertSame( 'success', $log->status );
		$this->assertSame( 'Row appended successfully.', $log->message );
		$this->assertSame( 'cf7', $log->form_provider );
		$this->assertSame( (string) $this->form_id, $log->form_id );
		$this->assertSame( $tab, $log->sheet_name );
		$this->assertSame( self::SID, $log->spreadsheet_id );
		$this->assertCount( 0, $this->newQueueRows(), 'A successful row must not go to the retry queue.' );

		// The CF7 notification email was captured, not sent.
		$this->assertNotEmpty( $this->mails, 'CF7 should attempt its notification email.' );
		$recipients = array_column( $this->mails, 'to' );
		$this->assertContains( 'owner@example.test', $recipients, 'CF7 notification must be for the form recipient.' );

		$verified = WPSUS_Sync_Log::verify_logs();
		$this->assertSame( 0, $verified['invalid'], 'All log rows must pass signature verification.' );
		$this->assertGreaterThanOrEqual( 1, $verified['valid'] );

		/* -----------------------------------------------------------------
		 * H. Failed submit -> retry queue -> alert email -> retry updates row
		 * ----------------------------------------------------------------- */
		// Lost reply: Google writes the row, then returns HTTP 500.
		FakeGoogle::fail( 'append', 500, '{"error":{"message":"Backend failure"}}', true, 1 );
		$this->submitCf7(
			$this->form_id,
			array(
				'your-name'    => 'Bharat Patil',
				'your-email'   => 'bharat@example.test',
				'your-subject' => 'Fees',
				'your-message' => 'Fee structure please',
			)
		);
		$this->assertCount( 2, FakeGoogle::data_rows( $tab ), 'Google wrote the row even though the reply was lost.' );

		$queue_rows = $this->newQueueRows();
		$this->assertCount( 1, $queue_rows, 'The failed submission must be queued for retry.' );
		$this->assertSame( 'pending', $queue_rows[0]['status'] );
		$this->assertSame( (string) $this->form_id, $queue_rows[0]['form_id'] );
		$this->assertSame( $tab, $queue_rows[0]['sheet_name'] );

		$failed_log = $this->lastLog();
		$this->assertSame( 'failed', $failed_log->status );
		$this->assertSame( (string) $queue_rows[0]['id'], (string) $failed_log->queue_id );
		$this->assertStringContainsString( 'Retry 1 of 3 is scheduled at', $failed_log->message );
		$this->assertStringContainsString( 'HTTP 500', $failed_log->message );

		$alert_mails = array_values(
			array_filter(
				$this->mails,
				static function ( $mail ) {
					return 'alerts@example.test' === $mail['to'];
				}
			)
		);
		$this->assertCount( 1, $alert_mails, 'One failure alert email must go to the alert address.' );
		$this->assertStringContainsString( 'Sync to Google Sheets failed', $alert_mails[0]['subject'] );
		$this->assertStringContainsString( self::FORM_TITLE, $alert_mails[0]['subject'] );

		// Run the retry now.
		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due(), 'The due retry must run once.' );
		$done_row = WPSUS_Retry_Queue::get_row( (int) $queue_rows[0]['id'] );
		$this->assertSame( 'done', $done_row['status'], 'Retry must finish the queued row.' );
		$this->assertCount( 2, FakeGoogle::data_rows( $tab ), 'Retry must not append a duplicate row.' );

		$second = $this->findRowByKey( $tab, $first_key );
		$this->assertNotNull( $second, 'The first submission row must still exist.' );
		$bharat_row = null;
		foreach ( FakeGoogle::data_rows( $tab ) as $row ) {
			if ( 'Bharat Patil' === (string) $row[3] ) {
				$bharat_row = $row;
			}
		}
		$this->assertNotNull( $bharat_row, 'The lost-reply row must be present once.' );
		$this->assertSame( 1, count( array_filter( FakeGoogle::data_rows( $tab ), static function ( $row ) { return 'Bharat Patil' === (string) $row[3]; } ) ), 'Bharat must appear in exactly one row.' );

		$retry_log = WPSUS_Sync_Log::get_logs( 1, '', '', '' )[0];
		$this->assertSame( 'success', $retry_log->status );
		$this->assertStringContainsString( 'instead of appending a duplicate (retry 1 of 3)', $retry_log->message );

		/* -----------------------------------------------------------------
		 * I. Row identity: same entry updates; entry edit updates; delete removes
		 * ----------------------------------------------------------------- */
		$entry_sub = array(
			'form_provider' => 'cf7',
			'form_id'       => (string) $this->form_id,
			'form_title'    => self::FORM_TITLE,
			'submitted_at'  => '2026-12-23T09:00:00+00:00',
			'page_url'      => home_url( '/contact/' ),
			'fields'        => array(
				'your-name'  => 'Chetan',
				'your-email' => 'chetan@example.test',
			),
			'field_labels'  => array(
				'your-name'  => 'your-name',
				'your-email' => 'your-email',
			),
			'entry_id'      => '77',
		);
		$entry_key = 'cf7-' . $this->form_id . '-77';

		$this->engine->process( 'cf7', $entry_sub );
		$this->assertCount( 3, FakeGoogle::data_rows( $tab ), 'New entry appends one row.' );
		$found = $this->findRowByKey( $tab, $entry_key );
		$this->assertNotNull( $found, 'Entry ID must build the row key cf7-form-entry.' );
		$this->assertSame( 'Chetan', $this->cell( $found['row'], $found['headers'], 'your-name' ) );
		$this->assertSame( 'Row appended successfully.', $this->lastLog()->message );

		$entry_sub['fields']['your-name'] = 'Chetan Updated';
		$this->engine->process( 'cf7', $entry_sub );
		$this->assertCount( 3, FakeGoogle::data_rows( $tab ), 'Same entry must update in place, not append.' );
		$found = $this->findRowByKey( $tab, $entry_key );
		$this->assertSame( 'Chetan Updated', $this->cell( $found['row'], $found['headers'], 'your-name' ) );
		$this->assertSame( 'Row updated in the sheet (existing row kept, no duplicate).', $this->lastLog()->message );

		$entry_sub['fields']['your-email'] = 'chetan.updated@example.test';
		$this->engine->process_update( 'cf7', $entry_sub );
		$found = $this->findRowByKey( $tab, $entry_key );
		$this->assertSame( 'chetan.updated@example.test', $this->cell( $found['row'], $found['headers'], 'your-email' ) );
		$this->assertSame( 'Row updated in the sheet after the entry was edited.', $this->lastLog()->message );
		$this->assertCount( 3, FakeGoogle::data_rows( $tab ) );

		$this->engine->process_delete( 'cf7', $entry_sub );
		$this->assertNull( $this->findRowByKey( $tab, $entry_key ), 'Entry delete must remove the sheet row.' );
		$this->assertCount( 2, FakeGoogle::data_rows( $tab ) );
		$this->assertSame( 'Row deleted from the sheet after the entry was deleted.', $this->lastLog()->message );

		$update_missing = $this->findRowByKey( $tab, $first_key );
		$this->assertNotNull( $update_missing, 'Other rows must stay after the delete.' );

		/* -----------------------------------------------------------------
		 * J. Webhook mode: signed payload, formula safety, API-only restrictions
		 * ----------------------------------------------------------------- */
		$captured = null;
		$this->interceptHttp(
			static function ( $pre, $args, $url ) use ( &$captured ) {
				if ( false !== $pre || 0 !== strpos( (string) $url, 'https://script.google.com/' ) ) {
					return $pre;
				}
				$captured = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'headers'  => array(),
					'body'     => '{"success":true}',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);

		$webhook_secret = 'atoz-webhook-secret-0123456789abcdef0123456789';
		$this->resetSettingsErrors();
		$webhook = $this->settings->sanitize_settings(
			array(
				'connection_mode'     => 'webhook',
				'webhook_url'         => 'https://script.google.com/macros/s/AtoZ_Deployment_123/exec',
				'webhook_secret'      => $webhook_secret,
				'email_alerts'        => '1',
				'alert_email'         => 'alerts@example.test',
				'oauth_client_id'     => '',
				'oauth_client_secret' => '',
			)
		);
		$this->assertSame( array(), $this->settingsErrorCodes() );
		$this->assertSame( 'webhook', $webhook['connection_mode'] );
		$this->assertSame( $webhook_secret, $webhook['webhook_secret'] );
		update_option( WPSUS_Settings::OPTION, $webhook, false );

		$webhook_rules = array(
			$this->makeRule(
				array(
					'provider'       => 'cf7',
					'form_id'        => (string) $this->form_id,
					'spreadsheet_id' => self::SID,
					'sheet_name'     => 'Sheet1',
					'lookup_column'  => '_wpsus_id',
					'auto_map'       => 1,
				)
			),
		);
		$this->setRules( $webhook_rules );

		$this->engine->process(
			'cf7',
			array(
				'form_provider' => 'cf7',
				'form_id'       => (string) $this->form_id,
				'form_title'    => self::FORM_TITLE,
				'submitted_at'  => '2026-12-23T10:00:00+00:00',
				'page_url'      => home_url( '/contact/' ),
				'fields'        => array(
					'your-name'  => '=SUM(1,1)',
					'your-email' => 'webhook@example.test',
				),
				'field_labels'  => array(
					'your-name'  => 'your-name',
					'your-email' => 'your-email',
				),
				'entry_id'      => '88',
			)
		);

		$this->assertIsArray( $captured, 'Webhook mode must POST to the Apps Script URL.' );
		$payload = json_decode( (string) $captured['args']['body'], true );
		$this->assertSame( self::SID, $payload['spreadsheet_id'] );
		$this->assertSame( 'Sheet1', $payload['sheet_name'] );
		$this->assertSame( array( "'=SUM(1,1)", 'webhook@example.test' ), $payload['values'], 'Webhook values must neutralize formulas.' );
		$this->assertSame( self::FORM_TITLE, $payload['source'] );
		$this->assertArrayHasKey( 'X-WPSUS-Signature', $captured['args']['headers'] );
		$this->assertSame(
			hash_hmac( 'sha256', (string) $captured['args']['body'], $webhook_secret ),
			$captured['args']['headers']['X-WPSUS-Signature'],
			'Webhook signature must match the saved shared secret.'
		);
		$this->assertSame( 'success', $this->lastLog()->status );
		$this->assertSame( 'Row appended successfully.', $this->lastLog()->message );

		$columns_webhook = $this->sheets->get_columns( self::SID, 'Sheet1' );
		$this->assertInstanceOf( \WP_Error::class, $columns_webhook );
		$this->assertSame( 'wpsus_columns_need_api', $columns_webhook->get_error_code(), 'Webhook mode cannot read columns.' );
		$this->assertSame( 'wpsus_create_needs_oauth', $this->sheets->create_spreadsheet( 'Title', 'Sheet1' )->get_error_code(), 'Webhook mode cannot create spreadsheets.' );

		// Back to Service Account mode and the main rule for the admin screens.
		$this->saveServiceAccountSettings();
		$this->setRules( $rules );

		/* -----------------------------------------------------------------
		 * K. Admin pages with real saved rule and real log rows
		 * ----------------------------------------------------------------- */
		$this->settings->register_settings();
		$this->clearQueryFlags();

		$summary = $this->render( 'render_summary_page' );
		$this->assertStringContainsString( 'Summary', $summary );
		$this->assertStringContainsString( 'Your sheets sync is configured!', $summary );
		$this->assertStringContainsString( '1 active sync rule(s) using Service Account JSON.', $summary );
		$this->assertStringContainsString( 'Successful Rows', $summary );
		$this->assertStringContainsString( 'Recent Logs', $summary );
		$this->assertStringContainsString( self::FORM_TITLE, $summary );

		$rules_out = $this->render( 'render_rules_page' );
		$this->assertStringContainsString( 'Sync Rules', $rules_out );
		$this->assertStringContainsString( 'value="' . $this->form_id . '"', $rules_out );
		$this->assertStringContainsString( 'value="{form_title} ({form_id})"', $rules_out );
		$this->assertStringContainsString( 'name="wpsus_rules[rules][0][lookup_column]" value="_wpsus_id"', $rules_out );
		$this->assertStringContainsString( 'Save Sync Rules', $rules_out );

		$settings_out = $this->render( 'render_settings_page' );
		$this->assertStringContainsString( 'Google Sheets Connection', $settings_out );
		$this->assertStringContainsString( 'Failure Alerts', $settings_out );
		$this->assertStringContainsString( $this->service_account_email, $settings_out );
		$this->assertStringContainsString( 'Google Cloud checklist: Service Account JSON (6 steps)', $settings_out );
		$this->assertStringContainsString( 'Google Drive API', $settings_out );
		$this->assertStringContainsString( 'Google Sheets API', $settings_out );
		$this->assertStringContainsString( 'Service Accounts', $settings_out );
		$this->assertStringNotContainsString( 'PRIVATE KEY-----', $settings_out );

		$help = $this->render( 'render_help_page' );
		$this->assertStringContainsString( 'Help', $help );
		$this->assertStringContainsString( 'doPost', $help );
		$this->assertStringContainsString( 'The Codaksh Dev', $help );
		$this->assertStringContainsString( 'https://codaksh.com/', $help );
		$this->assertStringContainsString( 'info@codaksh.com', $help );
		$this->assertStringContainsString( 'Mode A', $help );

		// Logs page: all rows, then success filter, then empty search state.
		$logs_out = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'Log entries', $logs_out );
		$this->assertStringContainsString( 'Showing', $logs_out );
		$this->assertStringContainsString( self::FORM_TITLE, $logs_out );
		$this->assertStringContainsString( 'Verify signatures', $logs_out );
		$this->assertStringContainsString( 'Clear Logs', $logs_out );

		$_GET['s']      = self::FORM_TITLE;
		$_GET['status'] = 'success';
		$logs_filtered  = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( self::FORM_TITLE, $logs_filtered );
		$this->assertStringContainsString( 'class="wpsus-filter is-active"', $logs_filtered );
		$this->assertStringContainsString( 'value="' . self::FORM_TITLE . '"', $logs_filtered );
		$this->assertStringNotContainsString( 'No log entries found.', $logs_filtered );

		$_GET['s']      = 'NoSuchLogTokenAtoZ';
		$_GET['status'] = '';
		$logs_empty     = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'No log entries found.', $logs_empty );
		$this->assertStringContainsString( 'Reset filters', $logs_empty );
		$this->clearQueryFlags();

		$_GET['wpsus_notice']  = 'logs_verified';
		$_GET['wpsus_total']   = '9';
		$_GET['wpsus_valid']   = '9';
		$_GET['wpsus_invalid'] = '0';
		$logs_verified         = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'All 9 log entries passed the signature check. Valid: 9.', $logs_verified );
		$this->clearQueryFlags();

		// Wizard step 4 now shows the saved rule count.
		$_GET['step'] = '4';
		$wizard_rule  = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 4 of 6', $wizard_rule );
		$this->assertStringContainsString( 'You already have 1 saved rule(s).', $wizard_rule );
		$this->clearQueryFlags();

		$_GET['step'] = '6';
		$wizard_end   = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Setup complete!', $wizard_end );
		$this->assertStringContainsString( 'Service Account JSON', $wizard_end );
		$this->assertStringContainsString( '1 active', $wizard_end );
		$this->clearQueryFlags();

		/* -----------------------------------------------------------------
		 * L. Security: bad nonce, non-admin, invalid input
		 * ----------------------------------------------------------------- */
		$before_security = count( $this->newLogs() );
		$reply           = $this->ajax(
			array( $this->settings, 'ajax_send_test' ),
			array(
				'nonce'          => 'wrong-nonce',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Sheet1',
			)
		);
		$this->assertFalse( $reply['success'] );
		$this->assertStringContainsString( 'Security check failed', $reply['data']['message'] );
		$this->assertGreaterThan( $before_security, count( $this->newLogs() ), 'Blocked admin AJAX must write a security log row.' );
		$blocked = $this->lastLog();
		$this->assertSame( 'security', $blocked->source );
		$this->assertSame( 'failed', $blocked->status );
		$this->assertStringContainsString( 'Blocked test-row request', $blocked->message );

		$reply = $this->ajax(
			array( $this->settings, 'ajax_create_sheet' ),
			array(
				'nonce' => 'wrong-nonce',
				'mode'  => 'create',
			)
		);
		$this->assertFalse( $reply['success'] );
		$this->assertStringContainsString( 'Security check failed', $reply['data']['message'] );

		$reply = $this->ajax(
			array( $this->settings, 'ajax_send_test' ),
			array(
				'nonce'          => $this->ajaxNonce(),
				'spreadsheet_id' => 'bad id!',
				'sheet_name'     => 'Sheet1',
			)
		);
		$this->assertFalse( $reply['success'] );
		$this->assertStringContainsString( 'Spreadsheet ID format is not valid', $reply['data']['message'] );

		// Logged-out visitors get no admin page output.
		wp_set_current_user( 0 );
		foreach ( array( 'render_rules_page', 'render_wizard_page', 'render_logs_page', 'render_summary_page', 'render_settings_page', 'render_help_page' ) as $method ) {
			$this->assertSame( '', $this->render( $method ), $method . ' must not output for a visitor.' );
		}
		wp_set_current_user( 1 );

		// Stored rule is still the valid one after all invalid attempts.
		$stored_rules = get_option( WPSUS_Settings::RULES_OPTION, array() );
		$this->assertCount( 1, $stored_rules );
		$this->assertSame( (string) $this->form_id, $stored_rules[0]['form_id'] );

		/* -----------------------------------------------------------------
		 * M. Final state: logs signed, no queue leftovers
		 * ----------------------------------------------------------------- */
		$verified = WPSUS_Sync_Log::verify_logs();
		$this->assertSame( 0, $verified['invalid'], 'Every log row must remain valid at the end of the journey.' );
		$pending = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->queue_table} WHERE status = 'pending' AND id > " . (int) $this->max_queue_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( '0', (string) $pending, 'No pending retry row may be left after the journey.' );
	}
}
