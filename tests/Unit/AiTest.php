<?php
/**
 * Unit tests for AI settings, endpoint safety, and summaries.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_AI;

class AiTest extends TestCase {

	private function allowedEndpoint( $url ) {
		$ref = new \ReflectionMethod( WPSUS_AI::class, 'is_allowed_endpoint' );
		$ref->setAccessible( true );
		return $ref->invoke( null, $url );
	}

	private function setAi( array $overrides = array() ) {
		update_option(
			'wpsus_ai',
			array_merge(
				array(
					'enabled'  => 1,
					'endpoint' => 'https://1.1.1.1/v1/chat/completions',
					'model'    => 'test-model',
					'api_key'  => 'sk-secret-key',
				),
				$overrides
			),
			false
		);
	}

	public function test_defaults_and_is_ready_requires_all_fields_and_enabled() {
		$this->assertSame(
			array(
				'enabled'  => 0,
				'endpoint' => 'https://api.openai.com/v1/chat/completions',
				'model'    => 'gpt-4o-mini',
				'api_key'  => '',
			),
			WPSUS_AI::defaults()
		);
		update_option( 'wpsus_ai', WPSUS_AI::defaults(), false );
		$this->assertFalse( WPSUS_AI::is_ready() );

		$this->setAi();
		$this->assertTrue( WPSUS_AI::is_ready() );

		$this->setAi( array( 'enabled' => 0 ) );
		$this->assertFalse( WPSUS_AI::is_ready() );
		$this->setAi( array( 'api_key' => '  ' ) );
		$this->assertFalse( WPSUS_AI::is_ready() );
		$this->setAi( array( 'endpoint' => '' ) );
		$this->assertFalse( WPSUS_AI::is_ready() );
		$this->setAi( array( 'model' => '' ) );
		$this->assertFalse( WPSUS_AI::is_ready() );
	}

	public function test_endpoint_must_be_public_https() {
		$this->assertTrue( $this->allowedEndpoint( 'https://1.1.1.1/v1/chat/completions' ) );
		$this->assertTrue( $this->allowedEndpoint( 'https://8.8.8.8/v1/chat/completions' ) );
		$this->assertFalse( $this->allowedEndpoint( 'http://1.1.1.1/v1/chat/completions' ) );
		$this->assertFalse( $this->allowedEndpoint( 'https://localhost/v1/chat' ) );
		$this->assertFalse( $this->allowedEndpoint( 'https://127.0.0.1/v1/chat' ) );
		$this->assertFalse( $this->allowedEndpoint( 'https://10.0.0.5/v1/chat' ) );
		$this->assertFalse( $this->allowedEndpoint( 'https://192.168.1.5/v1/chat' ) );
		$this->assertFalse( $this->allowedEndpoint( 'https://172.16.0.5/v1/chat' ) );
		$this->assertFalse( $this->allowedEndpoint( 'https://169.254.169.254/latest/meta-data/' ) );
		$this->assertFalse( $this->allowedEndpoint( 'https://[::1]/v1/chat' ) );
		$this->assertFalse( $this->allowedEndpoint( '' ) );
		$this->assertFalse( $this->allowedEndpoint( 'not a url' ) );
	}

	public function test_sanitize_settings_invalid_endpoint_keeps_previous_and_reports_error() {
		$this->setAi();
		$this->resetSettingsErrors();
		$out = WPSUS_AI::sanitize_settings(
			array(
				'enabled'  => '1',
				'endpoint' => 'http://127.0.0.1/internal',
				'model'    => '  new-model  ',
				'api_key'  => '',
			)
		);
		$this->assertContains( 'wpsus_ai_endpoint', $this->settingsErrorCodes() );
		$this->assertSame( 'https://1.1.1.1/v1/chat/completions', $out['endpoint'] );
		$this->assertSame( 'new-model', $out['model'] );
		$this->assertSame( 'sk-secret-key', $out['api_key'] );
		$this->assertSame( 1, $out['enabled'] );
	}

	public function test_sanitize_settings_clear_key_and_blank_endpoint_and_model_keep_previous() {
		$this->setAi();
		$cleared = WPSUS_AI::sanitize_settings( array( 'enabled' => '1', 'clear_key' => '1', 'endpoint' => '', 'model' => '' ) );
		$this->assertSame( '', $cleared['api_key'] );
		$this->assertSame( 'https://1.1.1.1/v1/chat/completions', $cleared['endpoint'] );
		$this->assertSame( 'test-model', $cleared['model'] );

		$long = WPSUS_AI::sanitize_settings( array( 'enabled' => '1', 'model' => str_repeat( 'm', 150 ) ) );
		$this->assertSame( 100, strlen( $long['model'] ) );
		$off = WPSUS_AI::sanitize_settings( array() );
		$this->assertSame( 0, $off['enabled'] );
	}

	public function test_summarize_returns_not_ready_error_when_ai_is_off() {
		update_option( 'wpsus_ai', WPSUS_AI::defaults(), false );
		$result = WPSUS_AI::summarize( array( 'name' => 'Asha' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpsus_ai_not_ready', $result->get_error_code() );
	}

	public function test_summarize_sends_clean_payload_and_returns_clean_text() {
		$this->setAi();
		$captured = null;
		$this->interceptHttp(
			static function ( $pre, $args, $url ) use ( &$captured ) {
				if ( false !== $pre ) {
					return $pre;
				}
				$captured = array( 'url' => $url, 'args' => $args );
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => "<p>Asha  asked\n\nabout <b>fees</b>.</p>" ) ) ) ) ),
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
		$result = WPSUS_AI::summarize( array( 'name' => 'Asha', 'note' => '<script>alert(1)</script>fees', 'skip' => array( 'x' ) ), 'Admission Form' );
		$this->assertSame( 'Asha asked about fees.', $result );
		$this->assertNotNull( $captured );
		$this->assertSame( 'https://1.1.1.1/v1/chat/completions', $captured['url'] );
		$this->assertSame( 'Bearer sk-secret-key', $captured['args']['headers']['Authorization'] );
		$payload = json_decode( $captured['args']['body'], true );
		$this->assertSame( 'test-model', $payload['model'] );
		$this->assertStringContainsString( 'Admission Form', $payload['messages'][1]['content'] );
		$this->assertStringNotContainsString( '<script>', $payload['messages'][1]['content'] );
		$this->assertStringNotContainsString( 'skip', $payload['messages'][1]['content'] );
	}

	public function test_summarize_truncates_long_content_to_500_characters() {
		$this->setAi();
		$this->interceptHttp(
			static function ( $pre, $args, $url ) {
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => str_repeat( 'a', 700 ) ) ) ) ) ),
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
		$result = WPSUS_AI::summarize( array( 'name' => 'Asha' ) );
		$this->assertSame( 500, strlen( $result ) );
	}

	public function test_summarize_failure_logs_ai_error_without_api_key() {
		$this->setAi();
		$this->interceptHttp(
			static function ( $pre, $args, $url ) {
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Invalid model name' ) ) ),
					'response' => array( 'code' => 400, 'message' => 'Bad Request' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
		$result = WPSUS_AI::summarize( array( 'name' => 'Asha' ), 'Contact' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpsus_ai_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'HTTP 400', $result->get_error_message() );
		$log = $this->lastLog();
		$this->assertNotNull( $log );
		$this->assertSame( 'ai', $log->source );
		$this->assertSame( 'failed', $log->status );
		$this->assertStringContainsString( 'Invalid model name', $log->message );
		$this->assertStringNotContainsString( 'sk-secret-key', $log->message );
	}

	public function test_summarize_network_error_returns_error_and_logs() {
		$this->setAi();
		$this->interceptHttp(
			static function ( $pre, $args, $url ) {
				return new \WP_Error( 'http_request_failed', 'Connection timed out' );
			}
		);
		$result = WPSUS_AI::summarize( array( 'name' => 'Asha' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Connection timed out', $result->get_error_message() );
		$log = $this->lastLog();
		$this->assertSame( 'ai', $log->source );
		$this->assertStringContainsString( 'Connection timed out', $log->message );
	}
}
