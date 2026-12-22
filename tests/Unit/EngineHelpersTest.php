<?php
/**
 * Unit tests for private sync engine helpers (tab names, columns, values).
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_AI;
use WPSUS_Sync_Engine;

class EngineHelpersTest extends TestCase {

	/**
	 * Engine.
	 *
	 * @var WPSUS_Sync_Engine
	 */
	private $engine;

	public function setUp(): void {
		parent::setUp();
		$this->engine = new WPSUS_Sync_Engine();
	}

	private function callPrivate( $method, array $args = array() ) {
		$ref = new \ReflectionMethod( WPSUS_Sync_Engine::class, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( $this->engine, $args );
	}

	public function test_resolve_sheet_name_plain_and_placeholders() {
		$sub = $this->makeSubmission( array( 'form_title' => 'Admission Form', 'form_id' => '42' ) );
		$this->assertSame( 'Sheet1', $this->callPrivate( 'resolve_sheet_name', array( 'Sheet1', $sub ) ) );
		$this->assertSame( 'Admission Form (42)', $this->callPrivate( 'resolve_sheet_name', array( '{form_title} ({form_id})', $sub ) ) );
		$this->assertSame( 'Admission Form', $this->callPrivate( 'resolve_sheet_name', array( '{FORM_TITLE}', $sub ) ) );
	}

	public function test_resolve_sheet_name_replaces_forbidden_characters_and_unknown_placeholders() {
		$sub = $this->makeSubmission( array( 'form_title' => 'A: B\\C/D?E*F[G]  {unknown}  end', 'form_id' => '9' ) );
		$name = $this->callPrivate( 'resolve_sheet_name', array( '{form_title}', $sub ) );
		$this->assertSame( 'A- B-C-D-E-F-G- end', $name );
	}

	public function test_resolve_sheet_name_collapses_spaces_and_limits_length() {
		$sub = $this->makeSubmission( array( 'form_title' => 'A    B', 'form_id' => '9' ) );
		$this->assertSame( 'A B', $this->callPrivate( 'resolve_sheet_name', array( '{form_title}', $sub ) ) );

		$long = $this->makeSubmission( array( 'form_title' => str_repeat( 'X', 150 ), 'form_id' => '9' ) );
		$this->assertSame( 100, strlen( $this->callPrivate( 'resolve_sheet_name', array( '{form_title}', $long ) ) ) );
	}

	public function test_resolve_sheet_name_falls_back_when_no_letters_or_numbers() {
		$sub = $this->makeSubmission( array( 'form_title' => '---', 'form_id' => '42' ) );
		$this->assertSame( 'Form 42', $this->callPrivate( 'resolve_sheet_name', array( '{form_title}', $sub ) ) );
		$this->assertSame( 'Form 42', $this->callPrivate( 'resolve_sheet_name', array( '{unknown}', $sub ) ) );
		$this->assertSame( 'Form', $this->callPrivate( 'resolve_sheet_name', array( '{unknown}', $this->makeSubmission( array( 'form_id' => '' ) ) ) ) );
		// Plain patterns without placeholders are returned as typed.
		$this->assertSame( '---', $this->callPrivate( 'resolve_sheet_name', array( '---', $sub ) ) );
	}

	public function test_resolve_sheet_name_keeps_unicode_letters() {
		$sub = $this->makeSubmission( array( 'form_title' => 'प्रवेश अर्ज', 'form_id' => '3' ) );
		$this->assertSame( 'प्रवेश अर्ज', $this->callPrivate( 'resolve_sheet_name', array( '{form_title}', $sub ) ) );
	}

	public function test_build_columns_with_flags_and_placeholders() {
		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'wpforms',
				'form_title'    => 'Admission',
				'form_id'       => '42',
				'fields'        => array( 'name' => 'Asha', 'email' => 'asha@example.test', 'empty' => '' ),
			)
		);
		$rule = $this->makeRule(
			array(
				'include_timestamp'   => 1,
				'include_page_url'    => 1,
				'include_form_source' => 1,
				'mapping'             => array(
					array( 'source' => 'name', 'target' => 'Student' ),
					array( 'source' => '{form_title}', 'target' => 'Form' ),
					array( 'source' => '{form_provider}', 'target' => 'Provider' ),
					array( 'source' => '{form_id}', 'target' => 'Form ID' ),
					array( 'source' => '{timestamp}', 'target' => 'When' ),
					array( 'source' => '{page_url}', 'target' => 'Page' ),
					array( 'source' => '{site_url}', 'target' => 'Site' ),
					array( 'source' => '{unknown}', 'target' => 'Unknown' ),
					array( 'source' => 'missing_field', 'target' => 'Missing' ),
				),
			)
		);
		$cols = $this->callPrivate( 'build_columns', array( $rule, $sub ) );
		$this->assertSame(
			array( 'Submitted At', 'Page URL', 'Form Source', 'Student', 'Form', 'Provider', 'Form ID', 'When', 'Page', 'Site', 'Unknown', 'Missing' ),
			$cols['headers']
		);
		$this->assertSame(
			array(
				'2026-12-22T10:00:00+00:00',
				'http://example.test/contact/',
				'Admission (42)',
				'Asha',
				'Admission',
				'wpforms',
				'42',
				'2026-12-22T10:00:00+00:00',
				'http://example.test/contact/',
				home_url( '/' ),
				'',
				'',
			),
			$cols['values']
		);
	}

	public function test_build_columns_form_source_falls_back_to_provider() {
		$sub = $this->makeSubmission( array( 'form_provider' => 'cf7', 'form_title' => '', 'form_id' => '5' ) );
		$rule = $this->makeRule( array( 'include_form_source' => 1 ) );
		$cols = $this->callPrivate( 'build_columns', array( $rule, $sub ) );
		$this->assertSame( array( 'Form Source', 'Name', 'Email' ), $cols['headers'] );
		$this->assertSame( array( 'cf7 (5)', 'Asha Patil', 'asha@example.test' ), $cols['values'] );
	}

	public function test_build_columns_without_mapping_uses_labels_and_separates_duplicate_labels() {
		$sub = $this->makeSubmission(
			array(
				'fields'       => array( 'name' => 'Asha', 'alt_name' => 'A. Patil', 'plain' => 'X' ),
				'field_labels' => array( 'name' => 'Name', 'alt_name' => 'Name' ),
			)
		);
		$rule = $this->makeRule( array( 'mapping' => array() ) );
		$cols = $this->callPrivate( 'build_columns', array( $rule, $sub ) );
		$this->assertSame( array( 'Name', 'Name (alt_name)', 'plain' ), $cols['headers'] );
		$this->assertSame( array( 'Asha', 'A. Patil', 'X' ), $cols['values'] );
	}

	public function test_build_columns_mapping_skips_unmapped_fields() {
		$sub = $this->makeSubmission( array( 'fields' => array( 'name' => 'Asha', 'secret' => 'hidden' ) ) );
		$rule = $this->makeRule( array( 'mapping' => array( array( 'source' => 'name', 'target' => 'Name' ) ) ) );
		$cols = $this->callPrivate( 'build_columns', array( $rule, $sub ) );
		$this->assertSame( array( 'Name' ), $cols['headers'] );
		$this->assertSame( array( 'Asha' ), $cols['values'] );
	}

	public function test_build_columns_ai_summary_column_is_empty_when_ai_not_ready() {
		update_option( 'wpsus_ai', WPSUS_AI::defaults(), false );
		$rule = $this->makeRule( array( 'include_ai_summary' => 1 ) );
		$cols = $this->callPrivate( 'build_columns', array( $rule, $this->makeSubmission() ) );
		$this->assertSame( array( 'Name', 'Email', 'AI Summary' ), $cols['headers'] );
		$this->assertSame( '', $cols['values'][2] );
	}

	public function test_build_columns_ai_summary_uses_result_when_ready() {
		update_option(
			'wpsus_ai',
			array(
				'enabled'  => 1,
				'endpoint' => 'https://1.1.1.1/v1/chat/completions',
				'model'    => 'test-model',
				'api_key'  => 'sk-test',
			),
			false
		);
		$this->interceptHttp(
			static function ( $pre, $args, $url ) {
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => '<b>Asha asked about fees.</b>' ) ) ) ) ),
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
		$rule = $this->makeRule( array( 'include_ai_summary' => 1 ) );
		$cols = $this->callPrivate( 'build_columns', array( $rule, $this->makeSubmission() ) );
		$this->assertSame( array( 'Name', 'Email', 'AI Summary' ), $cols['headers'] );
		$this->assertSame( 'Asha asked about fees.', $cols['values'][2] );
	}

	public function test_resolve_value_handles_field_keys_and_unknown_placeholders() {
		$fields = array( 'name' => 'Asha', 'count' => '3' );
		$sub    = $this->makeSubmission(
			array(
				'form_provider' => 'cf7',
				'form_title'    => 'Contact',
				'form_id'       => '9',
				'submitted_at'  => '2026-01-01T00:00:00+00:00',
				'page_url'      => 'https://example.test/page/',
			)
		);
		$this->assertSame( 'Asha', $this->callPrivate( 'resolve_value', array( 'name', $fields, $sub ) ) );
		$this->assertSame( '', $this->callPrivate( 'resolve_value', array( 'nope', $fields, $sub ) ) );
		$this->assertSame( 'Contact', $this->callPrivate( 'resolve_value', array( '{form_title}', $fields, $sub ) ) );
		$this->assertSame( 'cf7', $this->callPrivate( 'resolve_value', array( '{form_provider}', $fields, $sub ) ) );
		$this->assertSame( '9', $this->callPrivate( 'resolve_value', array( '{form_id}', $fields, $sub ) ) );
		$this->assertSame( '2026-01-01T00:00:00+00:00', $this->callPrivate( 'resolve_value', array( '{timestamp}', $fields, $sub ) ) );
		$this->assertSame( 'https://example.test/page/', $this->callPrivate( 'resolve_value', array( '{page_url}', $fields, $sub ) ) );
		$this->assertSame( home_url( '/' ), $this->callPrivate( 'resolve_value', array( '{site_url}', $fields, $sub ) ) );
		$this->assertSame( '', $this->callPrivate( 'resolve_value', array( '{other_placeholder}', $fields, $sub ) ) );
	}

	public function test_form_matches_supports_wildcard_single_and_comma_list() {
		$ref = new \ReflectionMethod( WPSUS_Sync_Engine::class, 'form_matches' );
		$ref->setAccessible( true );
		$sub = $this->makeSubmission( array( 'form_id' => '15' ) );

		$this->assertTrue( $ref->invoke( $this->engine, $this->makeRule( array( 'form_id' => '*' ) ), $sub ) );
		$this->assertTrue( $ref->invoke( $this->engine, $this->makeRule( array( 'form_id' => '' ) ), $sub ) );
		$this->assertTrue( $ref->invoke( $this->engine, $this->makeRule( array( 'form_id' => '15' ) ), $sub ) );
		$this->assertTrue( $ref->invoke( $this->engine, $this->makeRule( array( 'form_id' => '12, 15, 20' ) ), $sub ) );
		$this->assertFalse( $ref->invoke( $this->engine, $this->makeRule( array( 'form_id' => '12, 20' ) ), $sub ) );
		$this->assertFalse( $ref->invoke( $this->engine, $this->makeRule( array( 'form_id' => '1' ) ), $sub ) );
	}
}
