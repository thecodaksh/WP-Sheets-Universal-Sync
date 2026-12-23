<?php
/**
 * Base test case: safe snapshots, fixtures and fake HTTP/mail helpers.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use WPSUS_Entries;
use WPSUS_Retry_Queue;
use WPSUS_Settings;
use WPSUS_Sync_Log;

abstract class TestCase extends PHPUnitTestCase {

	/**
	 * Test spreadsheet ID (10+ chars, matches the plugin ID rule).
	 */
	const SID = FakeGoogle::SPREADSHEET_ID;

	/**
	 * WordPress database.
	 *
	 * @var \wpdb
	 */
	protected $wpdb;

	/**
	 * Log table name.
	 *
	 * @var string
	 */
	protected $log_table;

	/**
	 * Queue table name.
	 *
	 * @var string
	 */
	protected $queue_table;

	/**
	 * Entries table name.
	 *
	 * @var string
	 */
	protected $entries_table;

	/**
	 * Max log ID before the test.
	 *
	 * @var int
	 */
	protected $max_log_id = 0;

	/**
	 * Max queue ID before the test.
	 *
	 * @var int
	 */
	protected $max_queue_id = 0;

	/**
	 * Max entry ID before the test.
	 *
	 * @var int
	 */
	protected $max_entry_id = 0;

	/**
	 * Snapshot of plugin-related options.
	 *
	 * @var array
	 */
	private $option_snapshot = array();

	/**
	 * Snapshot of existing wpsus transient keys.
	 *
	 * @var string[]
	 */
	private $transient_snapshot = array();

	/**
	 * Previous current user ID.
	 *
	 * @var int
	 */
	private $previous_user = 0;

	/**
	 * Previous settings errors.
	 *
	 * @var array|null
	 */
	private $previous_settings_errors = null;

	/**
	 * HTTP filter callbacks to remove in tearDown.
	 *
	 * @var array
	 */
	private $http_filters = array();

	/**
	 * Mail filter callback to remove in tearDown.
	 *
	 * @var callable|null
	 */
	private $mail_filter = null;

	/**
	 * Options saved and restored for every test.
	 *
	 * @var string[]
	 */
	private $watched_options = array(
		'wpsus_settings',
		'wpsus_rules',
		'wpsus_ai',
		'wpsus_oauth',
		'wpsus_wizard',
		'wpsus_queue_db_version',
		'wpsus_db_version',
		'admin_email',
	);

	public function setUp(): void {
		parent::setUp();
		global $wpdb, $wp_settings_errors;

		$this->wpdb                                      = $wpdb;
		$this->log_table                                 = WPSUS_Sync_Log::table_name();
		$this->queue_table                               = WPSUS_Retry_Queue::table_name();
		$this->entries_table                             = WPSUS_Entries::table_name();
		$this->previous_settings_errors                  = isset( $wp_settings_errors ) ? $wp_settings_errors : null;
		$wp_settings_errors                              = array();
		$this->max_log_id                                = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$this->log_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->max_queue_id                              = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$this->queue_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->max_entry_id                              = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$this->entries_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->previous_user                             = get_current_user_id();
		wp_set_current_user( 1 );
		$this->option_snapshot                          = $this->snapshot_options();
		$this->transient_snapshot                       = $this->current_transient_keys();
		$_SERVER['HTTP_REFERER']                         = home_url( '/contact/' );
		FakeGoogle::deactivate();
	}

	public function tearDown(): void {
		global $wp_settings_errors;

		foreach ( $this->http_filters as $callback ) {
			remove_filter( 'pre_http_request', $callback, 5 );
		}
		if ( null !== $this->mail_filter ) {
			remove_filter( 'pre_wp_mail', $this->mail_filter, 5 );
		}
		FakeGoogle::deactivate();

		// Remove rows created by this test.
		$this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->log_table} WHERE id > %d", $this->max_log_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->queue_table} WHERE id > %d", $this->max_queue_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->entries_table} WHERE id > %d", $this->max_entry_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Remove transients created by this test.
		foreach ( $this->current_transient_keys() as $key ) {
			if ( ! in_array( $key, $this->transient_snapshot, true ) ) {
				delete_transient( $key );
			}
		}

		$this->restore_options();
		wp_set_current_user( $this->previous_user );
		$wp_settings_errors = $this->previous_settings_errors;

		parent::tearDown();
	}

	/**
	 * Snapshot watched options (exists + value).
	 *
	 * @return array
	 */
	private function snapshot_options() {
		$out = array();
		foreach ( $this->watched_options as $name ) {
			$raw = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT option_value FROM {$this->wpdb->options} WHERE option_name = %s", $name ) );
			$out[ $name ] = array(
				'exists' => null !== $raw,
				'value'  => null !== $raw ? maybe_unserialize( $raw ) : null,
			);
		}
		return $out;
	}

	/**
	 * Restore watched options directly in the database.
	 *
	 * This bypasses sanitize filters that tests (or the Settings API) register,
	 * so a test can never change the saved live settings or rules.
	 */
	private function restore_options() {
		foreach ( $this->option_snapshot as $name => $saved ) {
			if ( $saved['exists'] ) {
				$this->wpdb->update(
					$this->wpdb->options,
					array( 'option_value' => maybe_serialize( $saved['value'] ) ),
					array( 'option_name' => $name ),
					array( '%s' ),
					array( '%s' )
				);
			} else {
				$this->wpdb->delete( $this->wpdb->options, array( 'option_name' => $name ), array( '%s' ) );
			}
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Names of current wpsus transients (without the _transient_ prefix).
	 *
	 * @return string[]
	 */
	private function current_transient_keys() {
		$names = (array) $this->wpdb->get_col(
			"SELECT option_name FROM {$this->wpdb->options}
			WHERE option_name LIKE '\_transient\_wpsus\_%' OR option_name LIKE '\_transient\_timeout\_wpsus\_%'"
		);
		$keys = array();
		foreach ( $names as $name ) {
			$key = preg_replace( '/^_transient_(timeout_)?/', '', (string) $name );
			if ( '' !== $key ) {
				$keys[] = $key;
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/* ---------------------------------------------------------------------
	 * Fixtures
	 * ----------------------------------------------------------------- */

	/**
	 * Set connection mode and extra settings.
	 *
	 * @param string $mode     webhook, service_account, or oauth.
	 * @param array  $settings Extra settings.
	 * @return void
	 */
	protected function setMode( $mode, array $settings = array() ) {
		$defaults = WPSUS_Settings::defaults();
		if ( 'webhook' === $mode ) {
			if ( empty( $settings['webhook_url'] ) ) {
				$defaults['webhook_url'] = 'https://script.google.com/macros/s/AKfycbx_123-abc/exec';
			}
			if ( empty( $settings['webhook_secret'] ) ) {
				$defaults['webhook_secret'] = 'test-webhook-secret-0123456789abcdef';
			}
		}
		update_option( WPSUS_Settings::OPTION, array_merge( $defaults, array( 'connection_mode' => $mode ), $settings ), false );
	}

	/**
	 * Save a valid OAuth token so tests never call the token endpoint by accident.
	 *
	 * @param array $overrides Token fields.
	 * @return void
	 */
	protected function connectOAuth( array $overrides = array() ) {
		$tokens = array_merge(
			array(
				'access_token'  => 'test-access-token',
				'expires_at'    => time() + 3600,
				'refresh_token' => 'test-refresh-token',
				'email'         => 'tester@example.test',
				'connected_at'  => time(),
			),
			$overrides
		);
		update_option( 'wpsus_oauth', $tokens, false );
		$this->setMode( 'oauth', array( 'oauth_client_id' => 'test-client-id.apps.googleusercontent.com', 'oauth_client_secret' => 'test-secret' ) );
	}

	/**
	 * Save rules.
	 *
	 * @param array $rules Rules.
	 * @return void
	 */
	protected function setRules( array $rules ) {
		update_option( 'wpsus_rules', array_values( $rules ), false );
	}

	/**
	 * Make one rule with defaults.
	 *
	 * @param array $overrides Values to replace or add.
	 * @return array
	 */
	protected function makeRule( array $overrides = array() ) {
		return array_merge(
			array(
				'enabled'             => 1,
				'provider'            => 'cf7',
				'form_id'             => '*',
				'spreadsheet_id'      => self::SID,
				'sheet_name'          => 'Sheet1',
				'mapping'             => array(),
				'auto_map'            => 1,
				'lookup_column'       => '_wpsus_id',
				'auto_create_tab'     => 0,
				'include_timestamp'   => 0,
				'include_page_url'    => 0,
				'include_form_source' => 0,
				'include_ai_summary'  => 0,
			),
			$overrides
		);
	}

	/**
	 * Make one normalized submission.
	 *
	 * @param array $overrides Values to replace or add.
	 * @return array
	 */
	protected function makeSubmission( array $overrides = array() ) {
		return array_merge(
			array(
				'form_provider' => 'cf7',
				'form_id'       => '42',
				'form_title'    => 'Contact form',
				'submitted_at'  => '2026-12-22T10:00:00+00:00',
				'page_url'      => 'http://example.test/contact/',
				'fields'        => array(
					'name'  => 'Asha Patil',
					'email' => 'asha@example.test',
				),
				'field_labels'  => array(
					'name'  => 'Name',
					'email' => 'Email',
				),
				'entry_id'      => '',
			),
			$overrides
		);
	}

	/**
	 * Latest log row, or null.
	 *
	 * @return object|null
	 */
	protected function lastLog() {
		$rows = $this->wpdb->get_results( "SELECT * FROM {$this->log_table} WHERE id > " . (int) $this->max_log_id . ' ORDER BY id DESC LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return empty( $rows ) ? null : $rows[0];
	}

	/**
	 * New log rows created in this test, newest first.
	 *
	 * @return object[]
	 */
	protected function newLogs() {
		return (array) $this->wpdb->get_results( "SELECT * FROM {$this->log_table} WHERE id > " . (int) $this->max_log_id . ' ORDER BY id ASC' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * New queue rows created in this test, oldest first.
	 *
	 * @return array[]
	 */
	protected function newQueueRows() {
		return (array) $this->wpdb->get_results( "SELECT * FROM {$this->queue_table} WHERE id > " . (int) $this->max_queue_id . ' ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete queue rows created in this test.
	 *
	 * @return void
	 */
	protected function clearNewQueueRows() {
		$this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->queue_table} WHERE id > %d", $this->max_queue_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Intercept HTTP with a test callback. Return false to let the next filter run.
	 *
	 * @param callable $callback Receives ($pre, $args, $url).
	 * @return void
	 */
	protected function interceptHttp( callable $callback ) {
		$wrapped = static function ( $pre, $args, $url ) use ( $callback ) {
			return $callback( $pre, $args, $url );
		};
		$this->http_filters[] = $wrapped;
		add_filter( 'pre_http_request', $wrapped, 5, 3 );
	}

	/**
	 * Capture wp_mail() calls. The callback returns true (sent) or false (failed).
	 *
	 * @param callable|null $callback Receives ($to, $subject, $message). Null = always true.
	 * @return array Reference to captured mails.
	 */
	protected function captureMail( $callback = null ) {
		$mails  = array();
		$always = null === $callback;
		$fn     = function ( $return, $atts ) use ( &$mails, $callback, $always ) {
			$mail = array(
				'to'      => isset( $atts['to'] ) ? $atts['to'] : '',
				'subject' => isset( $atts['subject'] ) ? $atts['subject'] : '',
				'message' => isset( $atts['message'] ) ? $atts['message'] : '',
			);
			$mails[] = $mail;
			if ( $always ) {
				return true;
			}
			return (bool) call_user_func( $callback, $mail['to'], $mail['subject'], $mail['message'] );
		};
		$this->mail_filter = $fn;
		add_filter( 'pre_wp_mail', $fn, 5, 2 );
		// Return by value; tests read the property after the call.
		return $mails;
	}

	/**
	 * Captured mails are stored here for easy assertions.
	 *
	 * @var array
	 */
	protected $mails = array();

	/**
	 * Capture wp_mail() calls into $this->mails.
	 *
	 * @param callable|null $callback Optional result callback. Null = true.
	 * @return void
	 */
	protected function fakeMail( $callback = null ) {
		if ( null !== $this->mail_filter ) {
			remove_filter( 'pre_wp_mail', $this->mail_filter, 5 );
		}
		$this->mails = array();
		$always      = null === $callback;
		$fn          = function ( $return, $atts ) use ( $callback, $always ) {
			$mail = array(
				'to'      => isset( $atts['to'] ) ? $atts['to'] : '',
				'subject' => isset( $atts['subject'] ) ? $atts['subject'] : '',
				'message' => isset( $atts['message'] ) ? $atts['message'] : '',
			);
			$this->mails[] = $mail;
			return $always ? true : (bool) call_user_func( $callback, $mail['to'], $mail['subject'], $mail['message'] );
		};
		$this->mail_filter = $fn;
		add_filter( 'pre_wp_mail', $fn, 5, 2 );
	}

	/**
	 * Clear captured mail.
	 *
	 * @return void
	 */
	protected function resetMails() {
		$this->mails = array();
	}

	/**
	 * Clear settings errors for the next sanitize call.
	 *
	 * @return void
	 */
	protected function resetSettingsErrors() {
		global $wp_settings_errors;
		$wp_settings_errors = array();
	}

	/**
	 * Codes of settings errors added so far.
	 *
	 * @return string[]
	 */
	protected function settingsErrorCodes() {
		global $wp_settings_errors;
		$out = array();
		foreach ( (array) $wp_settings_errors as $error ) {
			if ( isset( $error['code'] ) ) {
				$out[] = (string) $error['code'];
			}
		}
		return $out;
	}
}
