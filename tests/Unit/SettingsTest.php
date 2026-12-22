<?php
/**
 * Unit tests for settings helpers and sanitizers.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_Plugin;
use WPSUS_Settings;

class SettingsTest extends TestCase {

	/**
	 * Settings handler.
	 *
	 * @var WPSUS_Settings
	 */
	private $settings;

	public function setUp(): void {
		parent::setUp();
		$this->settings = new WPSUS_Settings( WPSUS_Plugin::instance()->get_manager() );
	}

	public function test_rule_lookup_column_defaults_when_key_is_absent() {
		$this->assertSame( '_wpsus_id', WPSUS_Settings::rule_lookup_column( array( 'provider' => 'cf7' ) ) );
	}

	public function test_rule_lookup_column_blank_stays_blank() {
		$this->assertSame( '', WPSUS_Settings::rule_lookup_column( array( 'lookup_column' => '' ) ) );
		$this->assertSame( '', WPSUS_Settings::rule_lookup_column( array( 'lookup_column' => '   ' ) ) );
	}

	public function test_rule_lookup_column_custom_value_is_trimmed() {
		$this->assertSame( 'Row Key', WPSUS_Settings::rule_lookup_column( array( 'lookup_column' => '  Row Key  ' ) ) );
	}

	public function test_defaults_have_expected_keys() {
		$defaults = WPSUS_Settings::defaults();
		foreach ( array( 'connection_mode', 'webhook_url', 'webhook_secret', 'service_account_json', 'oauth_client_id', 'oauth_client_secret', 'email_alerts', 'alert_email' ) as $key ) {
			$this->assertArrayHasKey( $key, $defaults );
		}
		$this->assertSame( 'webhook', $defaults['connection_mode'] );
		$this->assertSame( 0, $defaults['email_alerts'] );
	}

	public function test_get_settings_merges_saved_values_with_defaults() {
		update_option( 'wpsus_settings', array( 'connection_mode' => 'oauth', 'alert_email' => 'ops@example.test' ), false );
		$settings = WPSUS_Settings::get_settings();
		$this->assertSame( 'oauth', $settings['connection_mode'] );
		$this->assertSame( 'ops@example.test', $settings['alert_email'] );
		$this->assertArrayHasKey( 'webhook_url', $settings );
	}

	public function test_get_service_account_email_reads_valid_json_only() {
		$valid = wp_json_encode( array( 'client_email' => 'sync@project.iam.gserviceaccount.com', 'private_key' => 'x' ) );
		$this->assertSame( 'sync@project.iam.gserviceaccount.com', WPSUS_Settings::get_service_account_email( array( 'service_account_json' => $valid ) ) );
		$this->assertSame( '', WPSUS_Settings::get_service_account_email( array( 'service_account_json' => 'not json' ) ) );
		$this->assertSame( '', WPSUS_Settings::get_service_account_email( array( 'service_account_json' => '{"client_email":"not-an-email"}' ) ) );
		$this->assertSame( '', WPSUS_Settings::get_service_account_email( array( 'service_account_json' => '' ) ) );
	}

	public function test_is_connection_ready_per_mode() {
		$this->assertTrue( WPSUS_Settings::is_connection_ready( array( 'connection_mode' => 'webhook', 'webhook_url' => 'https://script.google.com/macros/s/X/exec', 'webhook_secret' => str_repeat( 'a', 64 ) ) ) );
		$this->assertFalse( WPSUS_Settings::is_connection_ready( array( 'connection_mode' => 'webhook', 'webhook_url' => 'https://script.google.com/macros/s/X/exec' ) ) );
		$this->assertFalse( WPSUS_Settings::is_connection_ready( array( 'connection_mode' => 'webhook', 'webhook_url' => '   ', 'webhook_secret' => str_repeat( 'a', 64 ) ) ) );
		$this->assertTrue( WPSUS_Settings::is_connection_ready( array( 'connection_mode' => 'service_account', 'service_account_json' => '{"x":1}' ) ) );
		$this->assertFalse( WPSUS_Settings::is_connection_ready( array( 'connection_mode' => 'service_account', 'service_account_json' => '' ) ) );
		$this->assertFalse( WPSUS_Settings::is_connection_ready( array( 'connection_mode' => 'oauth' ) ) );
		$this->connectOAuth();
		$this->assertTrue( WPSUS_Settings::is_connection_ready() );
	}

	public function test_sanitize_settings_invalid_mode_falls_back_to_webhook() {
		$this->resetSettingsErrors();
		$out = $this->settings->sanitize_settings( array( 'connection_mode' => 'drop-table' ) );
		$this->assertSame( 'webhook', $out['connection_mode'] );
	}

	public function test_sanitize_settings_keeps_previous_invalid_values() {
		update_option(
			'wpsus_settings',
			array(
				'connection_mode'      => 'webhook',
				'webhook_url'          => 'https://script.google.com/macros/s/OLD_DEPLOYMENT/exec',
				'oauth_client_id'      => 'old-client-id.apps.googleusercontent.com',
				'oauth_client_secret'  => 'old-secret',
				'alert_email'          => 'old@example.test',
				'service_account_json' => '',
				'email_alerts'         => 0,
			),
			false
		);
		$this->resetSettingsErrors();
		$out = $this->settings->sanitize_settings(
			array(
				'connection_mode'     => 'webhook',
				'webhook_url'         => 'http://evil.example/exec',
				'oauth_client_id'     => 'bad id!',
				'oauth_client_secret' => 'has space',
				'alert_email'         => 'not-an-email',
			)
		);
		$codes = $this->settingsErrorCodes();
		$this->assertContains( 'wpsus_webhook_url', $codes );
		$this->assertContains( 'wpsus_oauth_client_id', $codes );
		$this->assertContains( 'wpsus_oauth_client_secret', $codes );
		$this->assertContains( 'wpsus_alert_email', $codes );
		$this->assertSame( 'https://script.google.com/macros/s/OLD_DEPLOYMENT/exec', $out['webhook_url'] );
		$this->assertSame( 'old-client-id.apps.googleusercontent.com', $out['oauth_client_id'] );
		$this->assertSame( 'old-secret', $out['oauth_client_secret'] );
		$this->assertSame( 'old@example.test', $out['alert_email'] );
	}

	public function test_sanitize_settings_blank_secret_keeps_saved_secret() {
		update_option(
			'wpsus_settings',
			array(
				'connection_mode'     => 'oauth',
				'oauth_client_id'     => 'old-client-id.apps.googleusercontent.com',
				'oauth_client_secret' => 'saved-secret',
			),
			false
		);
		$out = $this->settings->sanitize_settings(
			array(
				'connection_mode'     => 'oauth',
				'oauth_client_id'     => 'old-client-id.apps.googleusercontent.com',
				'oauth_client_secret' => '',
			)
		);
		$this->assertSame( 'saved-secret', $out['oauth_client_secret'] );

		$cleared = $this->settings->sanitize_settings(
			array(
				'connection_mode'             => 'oauth',
				'oauth_client_id'             => 'old-client-id.apps.googleusercontent.com',
				'oauth_client_secret'         => '',
				'clear_oauth_client_secret'   => '1',
			)
		);
		$this->assertSame( '', $cleared['oauth_client_secret'] );
	}

	public function test_sanitize_settings_generates_webhook_secret_and_rejects_short_secret() {
		update_option( 'wpsus_settings', WPSUS_Settings::defaults(), false );
		$out = $this->settings->sanitize_settings(
			array(
				'connection_mode' => 'webhook',
				'webhook_url'     => 'https://script.google.com/macros/s/VALID_DEPLOYMENT_1/exec',
			)
		);
		$this->assertGreaterThanOrEqual( 32, strlen( $out['webhook_secret'] ) );

		$this->resetSettingsErrors();
		update_option( 'wpsus_settings', WPSUS_Settings::defaults(), false );
		$out = $this->settings->sanitize_settings(
			array(
				'connection_mode' => 'webhook',
				'webhook_url'     => 'https://script.google.com/macros/s/VALID_DEPLOYMENT_1/exec',
				'webhook_secret'  => 'too-short',
			)
		);
		$this->assertContains( 'wpsus_webhook_secret', $this->settingsErrorCodes() );
		$this->assertGreaterThanOrEqual( 32, strlen( $out['webhook_secret'] ) );
	}

	public function test_sanitize_settings_valid_values_are_stored() {
		$out = $this->settings->sanitize_settings(
			array(
				'connection_mode'     => 'oauth',
				'webhook_url'         => 'https://script.google.com/macros/s/VALID_DEPLOYMENT_1/exec',
				'oauth_client_id'     => 'abc12345.apps.googleusercontent.com',
				'oauth_client_secret' => 'GOCSPX-abc_123',
				'email_alerts'        => '1',
				'alert_email'         => 'alerts@example.test',
			)
		);
		$this->assertSame( 'oauth', $out['connection_mode'] );
		$this->assertSame( 'https://script.google.com/macros/s/VALID_DEPLOYMENT_1/exec', $out['webhook_url'] );
		$this->assertSame( 'abc12345.apps.googleusercontent.com', $out['oauth_client_id'] );
		$this->assertSame( 'GOCSPX-abc_123', $out['oauth_client_secret'] );
		$this->assertSame( 1, $out['email_alerts'] );
		$this->assertSame( 'alerts@example.test', $out['alert_email'] );
	}

	public function test_sanitize_settings_service_account_json_validation_and_clear() {
		// Start from empty settings so no live key is involved in this test.
		update_option( 'wpsus_settings', WPSUS_Settings::defaults(), false );
		$bad_json = '{"type":"service_account","client_email":"sync@example.test","private_key":"not a key"}';
		$this->resetSettingsErrors();
		$out = $this->settings->sanitize_settings( array( 'service_account_json' => $bad_json ) );
		$this->assertContains( 'wpsus_bad_json', $this->settingsErrorCodes() );
		$this->assertSame( '', $out['service_account_json'] );

		update_option(
			'wpsus_settings',
			array_merge( WPSUS_Settings::defaults(), array( 'service_account_json' => '{"type":"service_account","client_email":"saved@example.test","private_key":"saved"}' ) ),
			false
		);
		// Blank input keeps the saved key.
		$kept = $this->settings->sanitize_settings( array( 'service_account_json' => '   ' ) );
		$this->assertStringContainsString( 'saved@example.test', $kept['service_account_json'] );

		// Checkbox clears it.
		$cleared = $this->settings->sanitize_settings( array( 'clear_service_account_json' => '1' ) );
		$this->assertSame( '', $cleared['service_account_json'] );
	}

	public function test_sanitize_rules_rejects_missing_and_unknown_provider() {
		$out = $this->settings->sanitize_rules(
			array(
				'rules' => array(
					array( 'provider' => '', 'spreadsheet_id' => self::SID, 'sheet_name' => 'Sheet1' ),
					array( 'provider' => 'unknown_provider', 'spreadsheet_id' => self::SID, 'sheet_name' => 'Sheet1' ),
					array( 'provider' => 'cf7', 'spreadsheet_id' => 'short', 'sheet_name' => 'Sheet1' ),
					array( 'provider' => 'cf7', 'spreadsheet_id' => 'bad id with spaces!', 'sheet_name' => 'Sheet1' ),
					array( 'provider' => 'cf7', 'spreadsheet_id' => self::SID, 'sheet_name' => '   ' ),
				),
			)
		);
		$this->assertSame( array(), $out );
	}

	public function test_sanitize_rules_valid_rule_and_lookup_column_rules() {
		$out = $this->settings->sanitize_rules(
			array(
				'rules' => array(
					array(
						'provider'       => 'cf7',
						'form_id'        => ' 12, 15 ',
						'spreadsheet_id' => ' ' . self::SID . ' ',
						'sheet_name'     => ' Sheet1 ',
						'auto_map'       => '1',
						'enabled'        => '1',
						'lookup_column'  => '  <b>Key</b>  ',
					),
					array(
						'provider'       => 'wpforms',
						'form_id'        => '',
						'spreadsheet_id' => self::SID,
						'sheet_name'     => 'Leads',
						'mapping'        => array(
							array( 'source' => '1', 'target' => 'Name' ),
							array( 'source' => '', 'target' => 'Empty source' ),
							array( 'source' => '2', 'target' => '' ),
							array( 'source' => ' 3 ', 'target' => ' Email ' ),
						),
					),
					array(
						'provider'       => 'cf7',
						'form_id'        => '42',
						'spreadsheet_id' => self::SID,
						'sheet_name'     => 'Custom',
						'lookup_column'  => '',
					),
				),
			)
		);
		$this->assertCount( 3, $out );

		$this->assertSame( 'cf7', $out[0]['provider'] );
		$this->assertSame( '12, 15', $out[0]['form_id'] );
		$this->assertSame( self::SID, $out[0]['spreadsheet_id'] );
		$this->assertSame( 'Sheet1', $out[0]['sheet_name'] );
		$this->assertSame( 'Key', $out[0]['lookup_column'] );
		$this->assertSame( 1, $out[0]['auto_map'] );
		$this->assertSame( 0, $out[0]['auto_create_tab'] );

		$this->assertSame( '*', $out[1]['form_id'] );
		$this->assertSame( '_wpsus_id', $out[1]['lookup_column'] );
		$this->assertSame(
			array(
				array( 'source' => '1', 'target' => 'Name' ),
				array( 'source' => '3', 'target' => 'Email' ),
			),
			$out[1]['mapping']
		);

		$this->assertSame( '', $out[2]['lookup_column'] );
	}

	public function test_sanitize_rules_caps_lookup_and_mapping_and_cleans_form_id() {
		$mapping = array();
		for ( $i = 0; $i < 120; $i++ ) {
			$mapping[] = array( 'source' => 's' . $i, 'target' => 't' . $i );
		}
		$out = $this->settings->sanitize_rules(
			array(
				'rules' => array(
					array(
						'provider'       => 'cf7',
						'form_id'        => ' 4 2 /? <script> ' . str_repeat( 'x', 150 ),
						'spreadsheet_id' => self::SID,
						'sheet_name'     => str_repeat( 'S', 150 ),
						'lookup_column'  => str_repeat( 'L', 150 ),
						'mapping'        => $mapping,
						'auto_map'       => '0',
					),
				),
			)
		);
		$this->assertCount( 1, $out );
		$this->assertSame( 100, strlen( $out[0]['lookup_column'] ) );
		$this->assertCount( 100, $out[0]['mapping'] );
		$this->assertSame( 100, strlen( $out[0]['sheet_name'] ) );
		$this->assertLessThanOrEqual( 100, strlen( $out[0]['form_id'] ) );
		$this->assertStringNotContainsString( '/', $out[0]['form_id'] );
		$this->assertStringNotContainsString( '?', $out[0]['form_id'] );
		$this->assertStringNotContainsString( '<', $out[0]['form_id'] );
		$this->assertSame( 0, $out[0]['auto_map'] );
		$this->assertSame( 0, $out[0]['enabled'] );
	}

	public function test_sanitize_rules_non_array_returns_empty() {
		$this->assertSame( array(), $this->settings->sanitize_rules( 'bad' ) );
		$this->assertSame( array(), $this->settings->sanitize_rules( array() ) );
	}
}
