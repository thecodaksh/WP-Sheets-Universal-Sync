<?php
/**
 * Integration tests for the admin screens: rules markup, wizard, logs, summary and settings.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_Admin_UI;
use WPSUS_Form_Manager;
use WPSUS_Retry_Queue;
use WPSUS_Settings;
use WPSUS_Sync_Engine;
use WPSUS_Sync_Log;

class AdminUiIntegrationTest extends TestCase {

	/** @var WPSUS_Settings */
	private $settings;

	/** @var WPSUS_Form_Manager */
	private $manager;

	/** @var WPSUS_Admin_UI */
	private $admin;

	private $get_keys = array( 'step', 'wpsus_notice', 'wpsus_total', 'wpsus_valid', 'wpsus_invalid', 'wpsus_bad', 'source', 'status', 's', 'paged' );

	public function setUp(): void {
		parent::setUp();
		$this->connectOAuth();
		$this->setRules( array() );
		$this->manager = new WPSUS_Form_Manager( new WPSUS_Sync_Engine() );
		$this->manager->register_default_providers();
		$this->settings = new WPSUS_Settings( $this->manager );
		$this->admin    = new WPSUS_Admin_UI( $this->settings, $this->manager );
		foreach ( $this->get_keys as $key ) {
			unset( $_GET[ $key ] );
		}
		delete_transient( 'wpsus_resend_msg_' . get_current_user_id() );
	}

	public function tearDown(): void {
		foreach ( $this->get_keys as $key ) {
			unset( $_GET[ $key ] );
		}
		delete_transient( 'wpsus_resend_msg_' . get_current_user_id() );
		// register_settings() adds sanitize filters for the whole PHP process; remove them after the test.
		unregister_setting( WPSUS_Settings::GROUP, WPSUS_Settings::OPTION );
		unregister_setting( \WPSUS_AI::GROUP, \WPSUS_AI::OPTION );
		parent::tearDown();
	}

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

	/* ---------------------------------------------------------------------
	 * Sync Rules screen
	 * ----------------------------------------------------------------- */

	public function test_rules_page_shows_default_blank_and_custom_lookup_values() {
		$without = $this->makeRule( array( 'form_id' => '42', 'sheet_name' => 'Leads' ) );
		unset( $without['lookup_column'] );
		$blank = $this->makeRule( array( 'form_id' => '43', 'sheet_name' => 'Leads', 'lookup_column' => '' ) );
		$custom = $this->makeRule( array( 'form_id' => '44', 'sheet_name' => 'Leads', 'lookup_column' => 'StudentCode' ) );
		$this->setRules( array( $without, $blank, $custom ) );

		$out = $this->render( 'render_rules_page' );
		$this->assertStringContainsString( 'name="wpsus_rules[rules][0][lookup_column]" value="_wpsus_id"', $out );
		$this->assertStringContainsString( 'name="wpsus_rules[rules][1][lookup_column]" value=""', $out );
		$this->assertStringContainsString( 'name="wpsus_rules[rules][2][lookup_column]" value="StudentCode"', $out );
		$this->assertStringContainsString( 'name="wpsus_rules_nonce"', $out );
		$this->assertStringContainsString( 'Save Sync Rules', $out );
		$this->assertStringNotContainsString( 'No rules yet.', $out );
	}

	public function test_rules_page_escapes_values_and_skips_invalid_entries() {
		$rule = $this->makeRule(
			array(
				'enabled'        => 0,
				'provider'       => 'cf7',
				'form_id'        => '<script>alert("xss")</script>',
				'spreadsheet_id' => '"><script>alert(1)</script>',
				'sheet_name'     => '<b onmouseover="alert(2)">Tab</b>',
				'lookup_column'  => '<svg onload=alert(3)>',
				'mapping'        => array(
					array( 'source' => '"><script>alert(4)</script>', 'target' => '<img src=x onerror=alert(5)>' ),
				),
			)
		);
		$this->setRules( array( $rule, 'not a rule' ) );

		$out = $this->render( 'render_rules_page' );
		$this->assertStringNotContainsString( '<script>alert', $out );
		$this->assertStringNotContainsString( '<img src=x', $out );
		$this->assertStringNotContainsString( '<svg onload=alert', $out );
		$this->assertStringContainsString( '&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $out );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(5)&gt;', $out );
		$this->assertStringNotContainsString( 'data-rule-index="1"', $out, 'Non-array rule is skipped.' );
		$this->assertStringContainsString( '<template id="wpsus-rule-template">', $out );
		$this->assertStringContainsString( 'data-rule-index="__RULE__"', $out );
		$this->assertStringContainsString( 'name="wpsus_rules[rules][__RULE__][mapping][__MAP__][target]"', $out );
	}

	public function test_rules_page_shows_empty_state_template_and_summary_labels() {
		$out = $this->render( 'render_rules_page' );
		$this->assertStringContainsString( 'No rules yet.', $out );
		$this->assertStringContainsString( 'Sync Rules', $out );
		$this->assertStringContainsString( 'data-rule-index="__RULE__"', $out );

		$this->setRules(
			array(
				$this->makeRule(
					array(
						'provider'    => 'cf7',
						'form_id'     => '*',
						'sheet_name'  => '',
						'enabled'     => 1,
						'auto_map'    => 0,
					)
				),
			)
		);
		$out = $this->render( 'render_rules_page' );
		$this->assertStringContainsString( 'All forms', $out );
		$this->assertStringContainsString( 'No tab', $out );
		$this->assertStringContainsString( 'Contact Form 7', $out );
		$this->assertStringContainsString( 'wpsus_rules[rules][0][enabled]', $out );
		$this->assertStringContainsString( 'checked=\'checked\'', $out );
		$this->assertStringNotContainsString( 'No rules yet.', $out );
	}

	/* ---------------------------------------------------------------------
	 * Setup wizard
	 * ----------------------------------------------------------------- */

	public function test_wizard_step_four_prefills_first_rule_and_shows_rule_count() {
		$this->setRules(
			array(
				$this->makeRule(
					array(
						'spreadsheet_id' => self::SID,
						'sheet_name'     => 'Students',
					)
				),
			)
		);
		$_GET['step'] = '4';

		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 4 of 6', $out );
		$this->assertStringContainsString( 'Create your first sync rule', $out );
		$this->assertStringContainsString( 'You already have 1 saved rule(s).', $out );
		$this->assertStringContainsString( 'value="' . self::SID . '"', $out );
		$this->assertStringContainsString( 'value="Students"', $out );
		$this->assertStringContainsString( 'name="wpsus_wizard_nonce"', $out );
		$this->assertStringContainsString( 'name="wpsus_rules[rules][0][lookup_column]" value="_wpsus_id"', $out );
		$this->assertStringContainsString( 'wpsus_wizard_action', $out );
	}

	public function test_wizard_invalid_step_falls_back_to_saved_wizard_state() {
		update_option( 'wpsus_wizard', array( 'completed' => 0, 'step' => 3 ), false );
		$_GET['step'] = '99';

		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 3 of 6', $out );
		$this->assertStringContainsString( 'Test the connection', $out );
		$this->assertStringContainsString( 'Saved mode: Google account (OAuth 2.0)', $out );

		update_option( 'wpsus_wizard', array( 'completed' => 0, 'step' => 1 ), false );
		$_GET['step'] = '0';
		$out = $this->render( 'render_wizard_page' );
		$this->assertStringContainsString( 'Step 1 of 6', $out );
		$this->assertStringContainsString( 'Welcome to Sheets Universal Sync', $out );
	}

	/* ---------------------------------------------------------------------
	 * Sync Logs screen
	 * ----------------------------------------------------------------- */

	public function test_logs_page_shows_resend_only_until_queue_row_is_done() {
		$rule     = $this->makeRule();
		$queue_id = WPSUS_Retry_Queue::enqueue( $rule, $this->makeSubmission( array( 'entry_id' => '7' ) ), 'Queue failure', 'Sheet1' );
		$this->assertGreaterThan( 0, $queue_id );
		WPSUS_Sync_Log::add(
			array(
				'source'         => 'sheets',
				'form_provider'  => 'cf7',
				'form_id'        => '42',
				'form_title'     => 'QueueToken "quoted" & < 3 > 2 <script>alert("title")</script>',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Sheet1',
				'status'         => 'failed',
				'message'        => 'QueueToken raw "quote" & 1 < 2 > 0 <img src=x onerror=alert(1)>',
				'queue_id'       => $queue_id,
			)
		);
		$_GET['source'] = 'sheets';
		$_GET['status'] = 'failed';
		$_GET['s']      = 'QueueToken';

		$out = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'Showing 1–1 of 1 entries', $out );
		$this->assertStringContainsString( 'QueueToken &quot;quoted&quot; &amp; &lt; 3 &gt; 2', $out );
		$this->assertStringContainsString( 'QueueToken raw &quot;quote&quot; &amp; 1 &lt; 2 &gt; 0', $out );
		$this->assertStringNotContainsString( '<img src=x', $out );
		$this->assertStringNotContainsString( '<script>alert', $out );
		$this->assertStringContainsString( 'name="wpsus_resend_row" value="' . $queue_id . '"', $out );
		$this->assertStringContainsString( 'name="wpsus_resend_row_nonce"', $out );
		$this->assertStringContainsString( 'name="wpsus_verify_logs_nonce"', $out );
		$this->assertStringContainsString( 'name="wpsus_clear_logs_nonce"', $out );
		$this->assertStringContainsString( 'class="wpsus-filter is-active"', $out );
		$this->assertStringContainsString( 'value="QueueToken"', $out );

		$this->wpdb->update( $this->queue_table, array( 'status' => 'done' ), array( 'id' => $queue_id ), array( '%s' ), array( '%d' ) );
		$out = $this->render( 'render_logs_page' );
		$this->assertStringNotContainsString( 'name="wpsus_resend_row" value="' . $queue_id . '"', $out );
		$this->assertStringContainsString( 'Showing 1–1 of 1 entries', $out );
	}

	public function test_logs_page_notices_filters_and_empty_state() {
		$_GET['wpsus_notice'] = 'logs_verified';
		$_GET['wpsus_total']  = '5';
		$_GET['wpsus_valid']  = '5';
		$_GET['wpsus_invalid'] = '0';
		$_GET['wpsus_bad']    = '';
		$_GET['s']            = 'NoSuchLogTokenXYZ';
		$out = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'All 5 log entries passed the signature check. Valid: 5.', $out );
		$this->assertStringContainsString( 'No log entries found.', $out );
		$this->assertStringContainsString( 'Reset filters', $out );

		// Invalid filters are ignored and the search text is cleaned and escaped.
		$_GET['wpsus_notice']  = 'logs_verified';
		$_GET['wpsus_total']   = '7';
		$_GET['wpsus_valid']   = '5';
		$_GET['wpsus_invalid'] = '2';
		$_GET['wpsus_bad']     = '12,34<script>alert(1)</script>';
		$_GET['source']        = 'evil<script>';
		$_GET['status']        = 'anything';
		$_GET['s']             = '<b>NoSuchLogTokenXYZ</b>';
		$out = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'Warning: 2 of 7 log entries failed the signature check. They were changed outside the plugin.', $out );
		$this->assertStringContainsString( 'Log IDs: 12,34', $out );
		$this->assertStringNotContainsString( 'alert(1)', $out );
		$this->assertStringNotContainsString( '<b>NoSuchLogTokenXYZ</b>', $out );
		$this->assertStringContainsString( 'value="NoSuchLogTokenXYZ"', $out );
		$this->assertStringContainsString( 'No entry matches these filters.', $out );

		$_GET = array( 'wpsus_notice' => 'logs_cleared' );
		$out = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'Logs cleared.', $out );

		set_transient(
			'wpsus_resend_msg_' . get_current_user_id(),
			array( 'type' => 'success', 'text' => 'Row sent <b>ok</b>' ),
			60
		);
		$_GET = array( 'wpsus_notice' => 'resend' );
		$out = $this->render( 'render_logs_page' );
		$this->assertStringContainsString( 'Row sent &lt;b&gt;ok&lt;/b&gt;', $out );
		$this->assertStringNotContainsString( '<b>ok</b>', $out );
		$this->assertFalse( get_transient( 'wpsus_resend_msg_' . get_current_user_id() ), 'Notice transient is removed after display.' );
	}

	public function test_logs_page_fires_actions_hook_in_action_row() {
		$callback = static function () {
			echo '<a class="wpsus-test-logs-action" href="#export">Test action</a>';
		};
		add_action( 'wpsus_logs_page_actions', $callback );
		$out = $this->render( 'render_logs_page' );
		remove_action( 'wpsus_logs_page_actions', $callback );

		$this->assertStringContainsString( 'wpsus-test-logs-action', $out );
		$clear  = strpos( $out, 'id="wpsus_clear_logs"' );
		$action = strpos( $out, 'wpsus-test-logs-action' );
		$this->assertNotFalse( $clear );
		$this->assertNotFalse( $action );
		$this->assertLessThan( $action, $clear, 'Extra actions come after the Clear Logs button.' );
	}

	/* ---------------------------------------------------------------------
	 * Summary and Settings screens
	 * ----------------------------------------------------------------- */

	public function test_summary_page_renders_connected_state_and_rule_counts() {
		$this->setRules(
			array(
				$this->makeRule( array( 'enabled' => 1 ) ),
				$this->makeRule( array( 'enabled' => 0 ) ),
			)
		);
		$out = $this->render( 'render_summary_page' );
		$this->assertStringContainsString( 'Summary', $out );
		$this->assertStringContainsString( 'A quick view of your Google Sheets sync health.', $out );
		$this->assertStringContainsString( 'Google account (OAuth 2.0)', $out );
		$this->assertStringContainsString( 'Sync Rules', $out );
		$this->assertStringContainsString( 'Sync Logs', $out );
		$this->assertStringNotContainsString( 'Setup is not finished.', $out );
	}

	public function test_settings_page_renders_connection_form_and_smoke_cards() {
		$this->settings->register_settings();
		$out = $this->render( 'render_settings_page' );
		$this->assertStringContainsString( 'Google Sheets Connection', $out );
		$this->assertStringContainsString( 'Save Connection Settings', $out );
		$this->assertStringContainsString( 'Test Connection', $out );
		$this->assertStringContainsString( 'id="wpsus-test-button"', $out );
		$this->assertStringContainsString( 'Create Spreadsheet &amp; Sheet', $out );
		$this->assertStringContainsString( 'id="wpsus-create-spreadsheet-button"', $out );
		$this->assertStringContainsString( 'AI Summary', $out );
		$this->assertStringContainsString( 'option_page', $out );
	}

	public function test_help_page_renders_apps_script_and_setup_notes() {
		$out = $this->render( 'render_help_page' );
		$this->assertStringContainsString( 'Help', $out );
		$this->assertStringContainsString( 'doPost', $out );
		$this->assertStringContainsString( 'wpsus-app', $out );
		$this->assertStringContainsString( 'The Codaksh Dev', $out );
		$this->assertStringContainsString( 'https://codaksh.com/', $out );
		$this->assertStringContainsString( 'info@codaksh.com', $out );
	}

	public function test_pages_render_nothing_for_users_without_manage_options() {
		wp_set_current_user( 0 );
		foreach ( array( 'render_rules_page', 'render_wizard_page', 'render_logs_page', 'render_summary_page', 'render_settings_page', 'render_help_page' ) as $method ) {
			$this->assertSame( '', $this->render( $method ), $method . ' must not output for a visitor.' );
		}
	}
}
