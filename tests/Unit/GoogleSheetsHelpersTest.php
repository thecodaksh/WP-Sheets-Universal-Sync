<?php
/**
 * Unit tests for Google Sheets helper logic.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_Google_Sheets;

class GoogleSheetsHelpersTest extends TestCase {

	private function callPrivate( $method, array $args = array() ) {
		$sheets = new WPSUS_Google_Sheets();
		$ref    = new \ReflectionMethod( WPSUS_Google_Sheets::class, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( $sheets, $args );
	}

	public function test_valid_webhook_url_accepts_only_script_google_com_exec() {
		$this->assertTrue( WPSUS_Google_Sheets::is_valid_webhook_url( 'https://script.google.com/macros/s/AKfycbx_123-abc/exec' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( ' https://script.google.com/macros/s/AKfycbx_123-abc/exec?x=1 ' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'https://script.google.com/macros/s/AKfycbx_123-abc/exec?x=http://evil.example' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( '' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'http://script.google.com/macros/s/abc/exec' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'https://evil.example/macros/s/abc/exec' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'https://script.google.com/macros/s/abc/dev' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'https://script.google.com/macros/s/abc/exec/extra' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'https://script.google.com/macros/s/abc/exec evil' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'javascript:alert(1)' ) );
		$this->assertFalse( WPSUS_Google_Sheets::is_valid_webhook_url( 'https://script.google.com/macros/s//exec' ) );
	}

	public function test_formula_escape_prefixes_dangerous_start_characters() {
		$this->assertSame( "'=SUM(A1)", $this->callPrivate( 'escape_formula_value', array( '=SUM(A1)' ) ) );
		$this->assertSame( "'+1", $this->callPrivate( 'escape_formula_value', array( '+1' ) ) );
		$this->assertSame( "'-1", $this->callPrivate( 'escape_formula_value', array( '-1' ) ) );
		$this->assertSame( "'@cmd", $this->callPrivate( 'escape_formula_value', array( '@cmd' ) ) );
		$this->assertSame( "'\tx", $this->callPrivate( 'escape_formula_value', array( "\tx" ) ) );
		$this->assertSame( "'\rx", $this->callPrivate( 'escape_formula_value', array( "\rx" ) ) );
		$this->assertSame( "'\n=SUM(A1)", $this->callPrivate( 'escape_formula_value', array( "\n=SUM(A1)" ) ) );
		$this->assertSame( "' =SUM(A1)", $this->callPrivate( 'escape_formula_value', array( ' =SUM(A1)' ) ) );
		$this->assertSame( "'\n-1", $this->callPrivate( 'escape_formula_value', array( "\n-1" ) ) );
	}

	public function test_formula_escape_keeps_safe_values_and_converts_non_scalars() {
		$this->assertSame( 'Asha', $this->callPrivate( 'escape_formula_value', array( 'Asha' ) ) );
		$this->assertSame( '123', $this->callPrivate( 'escape_formula_value', array( 123 ) ) );
		$this->assertSame( '', $this->callPrivate( 'escape_formula_value', array( array( 'x' ) ) ) );
		$this->assertSame( '', $this->callPrivate( 'escape_formula_value', array( '' ) ) );
	}

	public function test_normalize_header_lowercases_and_trims() {
		$this->assertSame( 'name', $this->callPrivate( 'normalize_header', array( '  NaMe  ' ) ) );
		$this->assertSame( '', $this->callPrivate( 'normalize_header', array( null ) ) );
	}

	public function test_column_letter_converts_zero_based_indexes() {
		$this->assertSame( 'A', $this->callPrivate( 'column_letter', array( 0 ) ) );
		$this->assertSame( 'Z', $this->callPrivate( 'column_letter', array( 25 ) ) );
		$this->assertSame( 'AA', $this->callPrivate( 'column_letter', array( 26 ) ) );
		$this->assertSame( 'AB', $this->callPrivate( 'column_letter', array( 27 ) ) );
		$this->assertSame( 'BA', $this->callPrivate( 'column_letter', array( 52 ) ) );
		$this->assertSame( 'ZZ', $this->callPrivate( 'column_letter', array( 701 ) ) );
		$this->assertSame( 'AAA', $this->callPrivate( 'column_letter', array( 702 ) ) );
	}

	public function test_locate_lookup_row_finds_header_case_insensitively_and_row_number() {
		$rows = array(
			array( 'Name', ' _WPSUS_ID ', 'Email' ),
			array( 'Asha', 'cf7-42-1', 'asha@example.test' ),
			array( 'Bharat', ' cf7-42-2 ', 'bharat@example.test' ),
			array( 'Again', 'cf7-42-1', 'duplicate@example.test' ),
		);
		$found = $this->callPrivate( 'locate_lookup_row', array( $rows, '_wpsus_id', 'cf7-42-2' ) );
		$this->assertSame( array( 'column' => 1, 'row' => 3 ), $found );

		$first = $this->callPrivate( 'locate_lookup_row', array( $rows, '_wpsus_id', 'cf7-42-1' ) );
		$this->assertSame( array( 'column' => 1, 'row' => 2 ), $first );

		$missing = $this->callPrivate( 'locate_lookup_row', array( $rows, '_wpsus_id', 'cf7-42-9' ) );
		$this->assertSame( array( 'column' => 1, 'row' => null ), $missing );

		$no_header = $this->callPrivate( 'locate_lookup_row', array( $rows, 'Other', 'cf7-42-1' ) );
		$this->assertSame( array( 'column' => null, 'row' => null ), $no_header );

		$empty_key = $this->callPrivate( 'locate_lookup_row', array( $rows, '_wpsus_id', '' ) );
		$this->assertSame( array( 'column' => 1, 'row' => null ), $empty_key );
	}

	public function test_sheets_api_error_marks_rate_limit_and_server_errors_as_busy() {
		$e429 = $this->callPrivate( 'sheets_api_error', array( 429, '{"error":{"message":"Too many requests"}}' ) );
		$this->assertSame( 'wpsus_api_busy', $e429->get_error_code() );
		$this->assertStringContainsString( '429', $e429->get_error_message() );
		$this->assertStringContainsString( 'Too many requests', $e429->get_error_message() );

		$e500 = $this->callPrivate( 'sheets_api_error', array( 500, 'oops' ) );
		$this->assertSame( 'wpsus_api_busy', $e500->get_error_code() );

		$e503 = $this->callPrivate( 'sheets_api_error', array( 503, '' ) );
		$this->assertSame( 'wpsus_api_busy', $e503->get_error_code() );

		$e403 = $this->callPrivate( 'sheets_api_error', array( 403, '{"error":{"message":"Quota exceeded","errors":[{"reason":"quotaExceeded"}]}}' ) );
		$this->assertSame( 'wpsus_api_busy', $e403->get_error_code() );

		$e403rate = $this->callPrivate( 'sheets_api_error', array( 403, 'rateLimitExceeded' ) );
		$this->assertSame( 'wpsus_api_busy', $e403rate->get_error_code() );

		$e403plain = $this->callPrivate( 'sheets_api_error', array( 403, '{"error":{"message":"Forbidden"}}' ) );
		$this->assertSame( 'wpsus_sheets_api', $e403plain->get_error_code() );

		$e400 = $this->callPrivate( 'sheets_api_error', array( 400, '{"error":{"message":"Bad range"}}' ) );
		$this->assertSame( 'wpsus_sheets_api', $e400->get_error_code() );
		$this->assertStringContainsString( 'Bad range', $e400->get_error_message() );
	}
}
