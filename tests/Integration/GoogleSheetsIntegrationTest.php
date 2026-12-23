<?php
/**
 * Integration tests for the Google Sheets layer against an in-memory backend.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\FakeGoogle;
use WPSUS\Tests\Support\TestCase;
use WPSUS_Google_OAuth;
use WPSUS_Google_Sheets;
use WPSUS_Settings;

class GoogleSheetsIntegrationTest extends TestCase {

	/**
	 * Sheets layer.
	 *
	 * @var WPSUS_Google_Sheets
	 */
	private $sheets;

	const SID_B = 'OTHER_Sheet_ID_1234567890';

	public function setUp(): void {
		parent::setUp();
		$this->connectOAuth();
		$this->sheets = new WPSUS_Google_Sheets();
		FakeGoogle::reset( array( 'Sheet1' => array() ) );
	}

	private function headerCacheKey( $tab = 'Sheet1', $sid = self::SID ) {
		return WPSUS_Google_Sheets::HEADER_TRANSIENT . md5( strtolower( trim( $sid ) ) . '|' . $tab );
	}

	public function test_first_upsert_writes_lookup_header_and_appends_row() {
		$result = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email' ), array( 'Asha', 'asha@example.test' ), 'cf7-42-1', '_wpsus_id' );

		$this->assertSame( array( 'action' => 'appended' ), $result );
		$this->assertSame( array( 'Name', 'Email', '_wpsus_id' ), FakeGoogle::rows() [0] );
		$this->assertSame( array( 'Asha', 'asha@example.test', 'cf7-42-1' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 1, FakeGoogle::count( 'header' ) );
		$this->assertSame( 1, FakeGoogle::count( 'append' ) );
		$this->assertSame( 0, FakeGoogle::count( 'update' ) );
		$requests = FakeGoogle::requests_for( 'append' );
		$this->assertSame( 'Bearer test-access-token', $requests[0]['auth'] );
		$this->assertSame( array( 'Name', 'Email', '_wpsus_id' ), get_transient( $this->headerCacheKey() ) );
	}

	public function test_second_upsert_with_same_key_updates_row_without_appending() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id', 'Email' ),
					array( 'Asha', 'cf7-42-1', 'old@example.test' ),
				),
			)
		);

		$result = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email' ), array( 'Asha Patil', 'new@example.test' ), 'cf7-42-1', '_wpsus_id' );

		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $result );
		$this->assertCount( 1, FakeGoogle::data_rows() );
		$this->assertSame( array( 'Asha Patil', 'cf7-42-1', 'new@example.test' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$this->assertSame( 0, FakeGoogle::count( 'header' ) );
		$this->assertSame( 1, FakeGoogle::count( 'update' ) );
		$update = FakeGoogle::requests_for( 'update' )[0];
		$this->assertStringContainsString( 'valueInputOption=RAW', $update['url'] );
		$this->assertStringContainsString( rawurlencode( "'Sheet1'!A2" ), $update['url'] );
		$this->assertSame( array( array( 'Asha Patil', 'cf7-42-1', 'new@example.test' ) ), $update['body']['values'] );
	}

	public function test_new_key_appends_and_keeps_column_alignment() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id', 'Email' ),
					array( 'Asha', 'cf7-42-1', 'asha@example.test' ),
				),
			)
		);

		$result = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Email', 'Name' ), array( 'bharat@example.test', 'Bharat' ), 'cf7-42-2', '_wpsus_id' );

		$this->assertSame( array( 'action' => 'appended' ), $result );
		$this->assertCount( 2, FakeGoogle::data_rows() );
		$this->assertSame( array( 'Bharat', 'cf7-42-2', 'bharat@example.test' ), FakeGoogle::data_rows()[1] );
		$this->assertSame( array( 'Asha', 'cf7-42-1', 'asha@example.test' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 0, FakeGoogle::count( 'update' ) );
		$this->assertSame( 1, FakeGoogle::count( 'append' ) );
	}

	public function test_upsert_adds_new_headers_and_updates_existing_row() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Asha', 'cf7-42-1' ),
				),
			)
		);

		$result = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email', 'Phone' ), array( 'Asha', 'a@example.test', '12345' ), 'cf7-42-1', '_wpsus_id' );

		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $result );
		$this->assertSame( array( 'Name', '_wpsus_id', 'Email', 'Phone' ), FakeGoogle::rows()[0] );
		$this->assertSame( array( 'Asha', 'cf7-42-1', 'a@example.test', '12345' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 1, FakeGoogle::count( 'header' ) );
		$this->assertSame( 1, FakeGoogle::count( 'update' ) );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
	}

	public function test_lookup_header_match_is_case_insensitive_and_mapped_value_is_replaced() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', ' _WPSUS_ID ' ),
					array( 'Old', 'cf7-42-1' ),
				),
			)
		);

		$result = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name', '_wpsus_id' ), array( 'Asha', 'SHOULD_NOT_WIN' ), 'cf7-42-1', '_wpsus_id' );

		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $result );
		$this->assertSame( array( 'Name', ' _WPSUS_ID ' ), FakeGoogle::rows()[0] );
		$this->assertSame( array( 'Asha', 'cf7-42-1' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 0, FakeGoogle::count( 'header' ) );
	}

	public function test_custom_lookup_and_duplicate_keys_update_first_row_only() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', 'RowKey', 'Email' ),
					array( 'First', 'dup-key', 'first@example.test' ),
					array( 'Second', 'dup-key', 'second@example.test' ),
				),
			)
		);

		$result = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email' ), array( 'Updated', 'updated@example.test' ), 'dup-key', 'RowKey' );

		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $result );
		$this->assertSame( array( 'Updated', 'dup-key', 'updated@example.test' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( array( 'Second', 'dup-key', 'second@example.test' ), FakeGoogle::data_rows()[1] );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
	}

	public function test_update_only_updates_existing_and_never_appends_when_missing() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id', 'Email' ),
					array( 'Asha', 'key-1', 'old@example.test' ),
				),
			)
		);

		$updated = $this->sheets->update_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-1', array( 'Name', 'Email' ), array( 'Asha New', 'new@example.test' ) );
		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $updated );
		$this->assertSame( array( 'Asha New', 'key-1', 'new@example.test' ), FakeGoogle::data_rows()[0] );

		$missing = $this->sheets->update_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-missing', array( 'Name', 'Email' ), array( 'Nobody', 'no@example.test' ) );
		$this->assertSame( array( 'action' => 'not_found' ), $missing );
		$this->assertCount( 1, FakeGoogle::data_rows() );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
	}

	public function test_upsert_and_update_validate_targets_and_lookup_values() {
		$cases = array(
			array( $this->sheets->upsert_aligned_row( 'short', 'Sheet1', array(), array(), 'k', '_wpsus_id' ), 'wpsus_bad_spreadsheet_id' ),
			array( $this->sheets->upsert_aligned_row( self::SID, '   ', array(), array(), 'k', '_wpsus_id' ), 'wpsus_missing_target' ),
			array( $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array(), array(), 'k', '   ' ), 'wpsus_missing_lookup' ),
			array( $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array(), array(), '  ', '_wpsus_id' ), 'wpsus_missing_lookup' ),
			array( $this->sheets->update_row_by_key( 'bad', 'Sheet1', '_wpsus_id', 'k', array(), array() ), 'wpsus_bad_spreadsheet_id' ),
			array( $this->sheets->update_row_by_key( self::SID, 'Sheet1', '', 'k', array(), array() ), 'wpsus_missing_lookup' ),
		);
		foreach ( $cases as $case ) {
			$this->assertInstanceOf( \WP_Error::class, $case[0] );
			$this->assertSame( $case[1], $case[0]->get_error_code() );
		}
		$this->assertSame( 0, count( FakeGoogle::$requests ) );
	}

	public function test_update_only_returns_not_found_when_lookup_header_is_missing_and_does_not_append() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', 'Email' ),
					array( 'Asha', 'a@example.test' ),
				),
			)
		);
		$result = $this->sheets->update_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-1', array( 'Name' ), array( 'Asha' ) );
		$this->assertSame( array( 'action' => 'not_found' ), $result );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$this->assertSame( 0, FakeGoogle::count( 'header' ) );
	}

	public function test_delete_row_removes_matching_row_and_keeps_header_and_others() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'First', 'key-1' ),
					array( 'Second', 'key-2' ),
					array( 'Third', 'key-3' ),
				),
			)
		);

		$result = $this->sheets->delete_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-2' );

		$this->assertSame( array( 'action' => 'deleted', 'row' => 3 ), $result );
		$this->assertSame( array( array( 'Name', '_wpsus_id' ), array( 'First', 'key-1' ), array( 'Third', 'key-3' ) ), FakeGoogle::rows() );
		$batch = FakeGoogle::requests_for( 'delete' )[0];
		$this->assertSame( 'ROWS', $batch['body']['requests'][0]['deleteDimension']['range']['dimension'] );
		$this->assertSame( 0, $batch['body']['requests'][0]['deleteDimension']['range']['sheetId'] );
		$this->assertSame( 2, $batch['body']['requests'][0]['deleteDimension']['range']['startIndex'] );
		$this->assertSame( 3, $batch['body']['requests'][0]['deleteDimension']['range']['endIndex'] );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$this->assertSame( 0, FakeGoogle::count( 'update' ) );
	}

	public function test_delete_row_uses_matching_sheet_id_for_second_tab() {
		FakeGoogle::reset(
			array(
				'First'  => array( array( 'Name', '_wpsus_id' ), array( 'A', 'key-a' ) ),
				'Second' => array( array( 'Name', '_wpsus_id' ), array( 'B', 'key-b' ) ),
			)
		);

		$result = $this->sheets->delete_row_by_key( self::SID, 'Second', '_wpsus_id', 'key-b' );

		$this->assertSame( array( 'action' => 'deleted', 'row' => 2 ), $result );
		$batch = FakeGoogle::requests_for( 'delete' )[0];
		$this->assertSame( 1, $batch['body']['requests'][0]['deleteDimension']['range']['sheetId'] );
		$this->assertSame( 1, $batch['body']['requests'][0]['deleteDimension']['range']['startIndex'] );
		$this->assertSame( 2, $batch['body']['requests'][0]['deleteDimension']['range']['endIndex'] );
		$this->assertCount( 1, FakeGoogle::data_rows( 'First' ) );
		$this->assertCount( 0, FakeGoogle::data_rows( 'Second' ) );
	}

	public function test_delete_returns_not_found_without_extra_calls_when_key_or_header_missing() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Asha', 'key-1' ),
				),
			)
		);

		$missing_key = $this->sheets->delete_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'nope' );
		$this->assertSame( array( 'action' => 'not_found' ), $missing_key );
		$this->assertSame( 0, FakeGoogle::count( 'delete' ) );
		$this->assertSame( 0, FakeGoogle::count( 'metadata' ) );

		$missing_header = $this->sheets->delete_row_by_key( self::SID, 'Sheet1', 'OtherKey', 'key-1' );
		$this->assertSame( array( 'action' => 'not_found' ), $missing_header );
		$this->assertSame( 0, FakeGoogle::count( 'delete' ) );
		$this->assertSame( 0, FakeGoogle::count( 'metadata' ) );

		$errors = array(
			array( $this->sheets->delete_row_by_key( 'short', 'Sheet1', '_wpsus_id', 'k' ), 'wpsus_bad_spreadsheet_id' ),
			array( $this->sheets->delete_row_by_key( self::SID, '', '_wpsus_id', 'k' ), 'wpsus_missing_target' ),
			array( $this->sheets->delete_row_by_key( self::SID, 'Sheet1', '', 'k' ), 'wpsus_missing_lookup' ),
			array( $this->sheets->delete_row_by_key( self::SID, 'Sheet1', '_wpsus_id', '  ' ), 'wpsus_missing_lookup' ),
		);
		foreach ( $errors as $error ) {
			$this->assertInstanceOf( \WP_Error::class, $error[0] );
			$this->assertSame( $error[1], $error[0]->get_error_code() );
		}
	}

	public function test_delete_propagates_metadata_failure_and_keeps_row() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Asha', 'key-1' ),
				),
			)
		);
		FakeGoogle::fail( 'metadata', 500 );
		$result = $this->sheets->delete_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-1' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpsus_api_busy', $result->get_error_code() );
		$this->assertCount( 1, FakeGoogle::data_rows() );
		$this->assertSame( 0, FakeGoogle::count( 'delete' ) );
	}

	public function test_expired_access_token_is_refreshed_once_and_the_call_is_retried() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Old', 'key-1' ),
				),
			)
		);
		FakeGoogle::fail( 'read', 401, '{"error":{"message":"Invalid Credentials"}}', false, 1 );

		$result = $this->sheets->update_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-1', array( 'Name' ), array( 'New' ) );

		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $result );
		$this->assertSame( 1, FakeGoogle::count( 'token' ) );
		$this->assertSame( 'refresh_token', FakeGoogle::$token_request['grant_type'] );
		$this->assertSame( 'test-refresh-token', FakeGoogle::$token_request['refresh_token'] );
		$this->assertSame( 'test-client-id.apps.googleusercontent.com', FakeGoogle::$token_request['client_id'] );
		$this->assertSame( 'fake-access-token', WPSUS_Google_OAuth::get_tokens()['access_token'] );
		$reads = FakeGoogle::requests_for( 'read' );
		$this->assertCount( 2, $reads );
		$this->assertSame( 'Bearer test-access-token', $reads[0]['auth'] );
		$this->assertSame( 'Bearer fake-access-token', $reads[1]['auth'] );
	}

	public function test_invalid_grant_refresh_clears_tokens_and_returns_expired_error() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Old', 'key-1' ),
				),
			)
		);
		FakeGoogle::fail( 'read', 401, '{"error":{"message":"Invalid Credentials"}}', false, 1 );
		FakeGoogle::$token_reply = array(
			'error'             => 'invalid_grant',
			'error_description' => 'Token has been expired or revoked.',
		);

		$result = $this->sheets->delete_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-1' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpsus_oauth_expired', $result->get_error_code() );
		$this->assertFalse( get_option( 'wpsus_oauth' ) );
		$this->assertCount( 1, FakeGoogle::data_rows() );
	}

	public function test_busy_and_quota_replies_map_to_busy_error_code() {
		$statuses = array( 429, 500, 503 );
		foreach ( $statuses as $status ) {
			FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', '_wpsus_id' ) ) ) );
			FakeGoogle::fail( 'append', $status );
			$result = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name' ), array( 'Asha' ), 'k-' . $status, '_wpsus_id' );
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'wpsus_api_busy', $result->get_error_code(), 'HTTP ' . $status );
		}

		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Old', 'k' ),
				),
			)
		);
		FakeGoogle::fail( 'update', 403, '{"error":{"message":"Quota exceeded","errors":[{"reason":"quotaExceeded"}]}}' );
		$busy = $this->sheets->update_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'k', array( 'Name' ), array( 'Asha' ) );
		$this->assertSame( 'wpsus_api_busy', $busy->get_error_code() );
		// Fresh fake with a header already present, then an append failure with HTTP 400.
		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', '_wpsus_id' ) ) ) );
		FakeGoogle::fail( 'append', 400, '{"error":{"message":"Invalid value"}}' );
		$bad  = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name' ), array( 'Asha' ), 'k2', '_wpsus_id' );
		$this->assertSame( 'wpsus_sheets_api', $bad->get_error_code() );
	}

	public function test_service_account_json_signs_jwt_gets_token_and_caches_it() {
		$openssl_args = array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA );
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
		$json = wp_json_encode(
			array(
				'type'         => 'service_account',
				'client_email' => 'sync@example-project.iam.gserviceaccount.com',
				'private_key'  => $pem,
				'token_uri'    => 'https://oauth2.googleapis.com/token',
			)
		);
		$this->setMode( 'service_account', array( 'service_account_json' => $json ) );
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Old', 'key-1' ),
				),
			)
		);
		FakeGoogle::$token_reply = array( 'access_token' => 'sa-access-token', 'expires_in' => 3600 );

		$result = $this->sheets->update_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-1', array( 'Name' ), array( 'Asha' ) );
		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $result );
		$this->assertSame( 1, FakeGoogle::count( 'token' ) );
		$this->assertSame( 'urn:ietf:params:oauth:grant-type:jwt-bearer', FakeGoogle::$token_request['grant_type'] );
		$jwt_parts = explode( '.', (string) FakeGoogle::$token_request['assertion'] );
		$this->assertCount( 3, $jwt_parts );
		$claims = json_decode( base64_decode( strtr( $jwt_parts[1], '-_', '+/' ) ), true );
		$this->assertSame( 'sync@example-project.iam.gserviceaccount.com', $claims['iss'] );
		$this->assertStringContainsString( 'spreadsheets', $claims['scope'] );
		$update = FakeGoogle::requests_for( 'update' )[0];
		$this->assertSame( 'Bearer sa-access-token', $update['auth'] );

		// The second call uses the cached token.
		$second = $this->sheets->update_row_by_key( self::SID, 'Sheet1', '_wpsus_id', 'key-1', array( 'Name' ), array( 'Asha 2' ) );
		$this->assertSame( array( 'action' => 'updated', 'row' => 2 ), $second );
		$this->assertSame( 1, FakeGoogle::count( 'token' ) );
	}

	public function test_service_account_errors_for_missing_or_bad_credentials() {
		$this->setMode( 'service_account', array( 'service_account_json' => '' ) );
		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', '_wpsus_id' ) ) ) );
		$none = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name' ), array( 'Asha' ), 'k', '_wpsus_id' );
		$this->assertSame( 'wpsus_no_credentials', $none->get_error_code() );

		$this->setMode( 'service_account', array( 'service_account_json' => '{"client_email":"sync@example.test"}' ) );
		$bad = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name' ), array( 'Asha' ), 'k', '_wpsus_id' );
		$this->assertSame( 'wpsus_bad_credentials', $bad->get_error_code() );

		$this->setMode(
			'service_account',
			array(
				'service_account_json' => wp_json_encode(
					array(
						'client_email' => 'sync@example.test',
						'private_key'  => 'not-a-real-key',
						'token_uri'    => 'https://evil.example/token',
					)
				),
			)
		);
		$uri = $this->sheets->upsert_aligned_row( self::SID, 'Sheet1', array( 'Name' ), array( 'Asha' ), 'k', '_wpsus_id' );
		$this->assertSame( 'wpsus_bad_token_uri', $uri->get_error_code() );
	}

	public function test_auto_create_tab_creates_missing_sheet_then_appends() {
		FakeGoogle::reset( array( 'Other' => array() ) );

		$result = $this->sheets->upsert_aligned_row( self::SID, 'Admissions (42)', array( 'Name' ), array( 'Asha' ), 'cf7-42-1', '_wpsus_id', true );

		$this->assertSame( array( 'action' => 'appended' ), $result );
		$this->assertSame( 1, FakeGoogle::count( 'add_sheet' ) );
		$this->assertSame( array( 'Name', '_wpsus_id' ), FakeGoogle::rows( 'Admissions (42)' )[0] );
		$this->assertSame( array( 'Asha', 'cf7-42-1' ), FakeGoogle::data_rows( 'Admissions (42)' )[0] );
	}

	public function test_missing_tab_without_auto_create_returns_api_error() {
		FakeGoogle::reset( array( 'Other' => array() ) );
		$result = $this->sheets->upsert_aligned_row( self::SID, 'MissingTab', array( 'Name' ), array( 'Asha' ), 'k', '_wpsus_id', false );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpsus_sheets_api', $result->get_error_code() );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
	}

	public function test_header_cache_avoids_repeated_header_reads_until_forgotten() {
		FakeGoogle::reset();
		$first = $this->sheets->append_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email' ), array( 'Asha', 'a@example.test' ) );
		$this->assertTrue( $first );
		$reads_after_first = FakeGoogle::count( 'read' );
		$headers_written   = FakeGoogle::count( 'header' );
		$this->assertSame( 1, $reads_after_first );
		$this->assertSame( 1, $headers_written );
		$this->assertSame( array( 'Name', 'Email' ), get_transient( $this->headerCacheKey() ) );

		$second = $this->sheets->append_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email' ), array( 'Bharat', 'b@example.test' ) );
		$this->assertTrue( $second );
		$this->assertSame( 1, FakeGoogle::count( 'read' ), 'Second write should use the cached header row.' );
		$this->assertSame( 1, FakeGoogle::count( 'header' ) );

		WPSUS_Google_Sheets::forget_header_cache( self::SID, 'Sheet1' );
		$this->assertFalse( get_transient( $this->headerCacheKey() ) );
		$third = $this->sheets->append_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email', 'Phone' ), array( 'Chitra', 'c@example.test', '999' ) );
		$this->assertTrue( $third );
		$this->assertSame( 2, FakeGoogle::count( 'read' ) );
		$this->assertSame( 2, FakeGoogle::count( 'header' ) );
		$this->assertSame( array( 'Name', 'Email', 'Phone' ), FakeGoogle::rows()[0] );
		$this->assertSame( array( 'Chitra', 'c@example.test', '999' ), FakeGoogle::data_rows()[2] );
	}

	public function test_column_tools_add_rename_move_delete_and_validation() {
		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', 'Email', 'Phone' ), array( 'Asha', 'a@example.test', '123' ) ) ) );

		$columns = $this->sheets->get_columns( self::SID, 'Sheet1' );
		$this->assertSame( array( 'Name', 'Email', 'Phone' ), $columns );

		$added = $this->sheets->add_column( self::SID, 'Sheet1', 'City' );
		$this->assertSame( array( 'Name', 'Email', 'Phone', 'City' ), $added );
		$this->assertSame( array( 'Name', 'Email', 'Phone', 'City' ), FakeGoogle::rows()[0] );
		$this->assertFalse( get_transient( $this->headerCacheKey() ) );

		$dup = $this->sheets->add_column( self::SID, 'Sheet1', ' name ' );
		$this->assertSame( 'wpsus_column_exists', $dup->get_error_code() );
		$empty = $this->sheets->add_column( self::SID, 'Sheet1', '  ' );
		$this->assertSame( 'wpsus_missing_header', $empty->get_error_code() );
		$long = $this->sheets->add_column( self::SID, 'Sheet1', str_repeat( 'x', 101 ) );
		$this->assertSame( 'wpsus_long_header', $long->get_error_code() );

		$renamed = $this->sheets->rename_column( self::SID, 'Sheet1', 1, 'E-mail' );
		$this->assertSame( array( 'Name', 'E-mail', 'Phone', 'City' ), $renamed );
		$this->assertSame( 'E-mail', FakeGoogle::rows()[0][1] );
		$rename_dup = $this->sheets->rename_column( self::SID, 'Sheet1', 1, 'Phone' );
		$this->assertSame( 'wpsus_column_exists', $rename_dup->get_error_code() );
		$rename_missing = $this->sheets->rename_column( self::SID, 'Sheet1', 99, 'Other' );
		$this->assertSame( 'wpsus_column_missing', $rename_missing->get_error_code() );
		$rename_bad = $this->sheets->rename_column( self::SID, 'Sheet1', -1, 'Other' );
		$this->assertSame( 'wpsus_bad_index', $rename_bad->get_error_code() );

		$before_moves = FakeGoogle::count( 'move' );
		$edge         = $this->sheets->move_column( self::SID, 'Sheet1', 0, 'up' );
		$this->assertSame( array( 'Name', 'E-mail', 'Phone', 'City' ), $edge );
		$this->assertSame( $before_moves, FakeGoogle::count( 'move' ) );

		$moved = $this->sheets->move_column( self::SID, 'Sheet1', 0, 'down' );
		$this->assertSame( array( 'E-mail', 'Name', 'Phone', 'City' ), $moved );
		$this->assertSame( 1, FakeGoogle::count( 'move' ) );
		$move_body = FakeGoogle::requests_for( 'move' )[0]['body']['requests'][0]['moveDimension'];
		$this->assertSame( 'COLUMNS', $move_body['source']['dimension'] );
		$this->assertSame( 0, $move_body['source']['sheetId'], 'Move must target the sheet ID of the selected tab.' );
		$this->assertSame( 0, $move_body['source']['startIndex'] );
		$this->assertSame( 1, $move_body['source']['endIndex'] );
		$this->assertSame( 2, $move_body['destinationIndex'] );

		$deleted = $this->sheets->delete_column( self::SID, 'Sheet1', 2 );
		$this->assertSame( array( 'E-mail', 'Name', 'City' ), $deleted );
		$del_body = FakeGoogle::requests_for( 'delete' )[0]['body']['requests'][0]['deleteDimension']['range'];
		$this->assertSame( 'COLUMNS', $del_body['dimension'] );
		$this->assertSame( 2, $del_body['startIndex'] );
		$this->assertSame( 3, $del_body['endIndex'] );
		$del_missing = $this->sheets->delete_column( self::SID, 'Sheet1', 99 );
		$this->assertSame( 'wpsus_column_missing', $del_missing->get_error_code() );
	}

	public function test_sheet_data_tools_read_limit_trim_and_clear() {
		$rows   = array( array( 'Name', 'Email' ) );
		$rows[] = array( 'Asha', 'a@example.test', '' );
		for ( $i = 1; $i <= 600; $i++ ) {
			$rows[] = array( 'Row ' . $i, 'r' . $i . '@example.test' );
		}
		FakeGoogle::reset( array( 'Sheet1' => $rows ) );

		$result = $this->sheets->get_values( self::SID, 'Sheet1' );
		$this->assertTrue( $result['truncated'] );
		$this->assertCount( 500, $result['rows'] );
		$this->assertSame( array( 'Name', 'Email' ), $result['rows'][0] );
		$this->assertSame( array( 'Asha', 'a@example.test' ), $result['rows'][1] );
		$this->assertSame( array( 'Row 1', 'r1@example.test' ), $result['rows'][2] );

		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name' ), array( 'Asha', '', '' ), array( '', '' ) ) ) );
		$normal = $this->sheets->get_values( self::SID, 'Sheet1' );
		$this->assertFalse( $normal['truncated'] );
		$this->assertSame( array( array( 'Name' ), array( 'Asha' ) ), $normal['rows'] );

		$keep = $this->sheets->clear_sheet( self::SID, 'Sheet1', true );
		$this->assertTrue( $keep );
		$this->assertSame( array( array( 'Name' ) ), FakeGoogle::rows() );
		$clear_req = FakeGoogle::requests_for( 'clear' )[0];
		$this->assertStringContainsString( rawurlencode( "'Sheet1'!A2:ZZ" ), $clear_req['url'] );

		$all_clear = $this->sheets->clear_sheet( self::SID, 'Sheet1', false );
		$this->assertTrue( $all_clear );
		$this->assertSame( array(), FakeGoogle::rows() );
		$clear_req2 = FakeGoogle::requests_for( 'clear' )[1];
		$this->assertStringContainsString( rawurlencode( "'Sheet1'!A1:ZZ" ), $clear_req2['url'] );
	}

	public function test_webhook_mode_restrictions_and_validation() {
		FakeGoogle::reset();
		$this->setMode( 'webhook' );

		$columns = $this->sheets->get_columns( self::SID, 'Sheet1' );
		$this->assertSame( 'wpsus_columns_need_api', $columns->get_error_code() );
		$values = $this->sheets->get_values( self::SID, 'Sheet1' );
		$this->assertSame( 'wpsus_columns_need_api', $values->get_error_code() );
		$create = $this->sheets->create_spreadsheet( 'Title', 'Sheet1' );
		$this->assertSame( 'wpsus_create_needs_oauth', $create->get_error_code() );
		$list = $this->sheets->list_spreadsheets();
		$this->assertSame( 'wpsus_list_needs_api', $list->get_error_code() );
		$tabs = $this->sheets->list_tabs( self::SID );
		$this->assertSame( 'wpsus_list_needs_api', $tabs->get_error_code() );
		$bad = $this->sheets->get_columns( 'short', '' );
		$this->assertSame( 'wpsus_columns_need_api', $bad->get_error_code() );
	}

	public function test_oauth_sheet_listing_tabs_and_create_spreadsheet() {
		FakeGoogle::$drive_files = array(
			array( 'id' => self::SID, 'name' => 'Admissions' ),
			array( 'id' => 'bad id', 'name' => 'Ignored' ),
			array( 'id' => self::SID_B, 'name' => '' ),
		);
		$list = $this->sheets->list_spreadsheets();
		$this->assertSame(
			array(
				array( 'id' => self::SID, 'name' => 'Admissions' ),
				array( 'id' => self::SID_B, 'name' => self::SID_B ),
			),
			$list
		);

		$tabs = $this->sheets->list_tabs( self::SID );
		$this->assertSame( array( 'Sheet1' ), $tabs );
		$bad_tabs = $this->sheets->list_tabs( 'short' );
		$this->assertSame( 'wpsus_bad_spreadsheet_id', $bad_tabs->get_error_code() );

		$empty_title = $this->sheets->create_spreadsheet( '   ', 'Sheet1' );
		$this->assertSame( 'wpsus_missing_title', $empty_title->get_error_code() );
		$long_title = $this->sheets->create_spreadsheet( str_repeat( 't', 201 ), 'Sheet1' );
		$this->assertSame( 'wpsus_long_title', $long_title->get_error_code() );
		$long_tab = $this->sheets->create_spreadsheet( 'Title', str_repeat( 's', 101 ) );
		$this->assertSame( 'wpsus_long_sheet_name', $long_tab->get_error_code() );

		$created = $this->sheets->create_spreadsheet( 'New Sheet', 'Leads' );
		$this->assertIsArray( $created );
		$this->assertSame( 'Leads', $created['sheet_name'] );
		$this->assertStringContainsString( 'docs.google.com/spreadsheets/d/', $created['spreadsheet_url'] );
		$this->assertArrayHasKey( 'spreadsheet_id', $created );

		$existing = $this->sheets->add_sheet( self::SID, 'Sheet1' );
		$this->assertTrue( $existing['already_exists'] );
		$new_tab = $this->sheets->add_sheet( self::SID, 'Sheet2' );
		$this->assertFalse( $new_tab['already_exists'] );
		$this->assertSame( 'Sheet2', $new_tab['sheet_name'] );
		$bad_add = $this->sheets->add_sheet( 'short', 'Sheet2' );
		$this->assertSame( 'wpsus_bad_spreadsheet_id', $bad_add->get_error_code() );
		$empty_add = $this->sheets->add_sheet( self::SID, '   ' );
		$this->assertSame( 'wpsus_missing_target', $empty_add->get_error_code() );
	}

	public function test_drive_api_errors_are_mapped() {
		FakeGoogle::fail( 'drive_list', 403, '{"error":{"message":"accessNotConfigured"}}' );
		$result = $this->sheets->list_spreadsheets();
		$this->assertSame( 'wpsus_drive_disabled', $result->get_error_code() );

		FakeGoogle::reset();
		FakeGoogle::fail( 'drive_list', 403, '{"error":{"message":"Request had insufficient authentication scopes."}}' );
		$scope = $this->sheets->list_spreadsheets();
		$this->assertSame( 'wpsus_drive_scope', $scope->get_error_code() );

		FakeGoogle::reset();
		FakeGoogle::fail( 'drive_list', 500, 'oops' );
		$api = $this->sheets->list_spreadsheets();
		$this->assertSame( 'wpsus_drive_api', $api->get_error_code() );
	}

	public function test_webhook_append_escapes_formulas_and_sends_expected_payload() {
		$captured = null;
		$this->interceptHttp(
			static function ( $pre, $args, $url ) use ( &$captured ) {
				if ( false !== $pre ) {
					return $pre;
				}
				$captured = array( 'url' => $url, 'args' => $args );
				return array(
					'headers'  => array(),
					'body'     => '{"success":true}',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);

		$this->setMode( 'webhook', array( 'webhook_url' => 'https://script.google.com/macros/s/AKfycbx_123-abc/exec' ) );
		$result = $this->sheets->append_row(
			self::SID,
			'Sheet1',
			array( '=SUM(A1)', '+1', '-2', '@cmd', "a\tb", 'safe' ),
			array( 'form_title' => 'Admissions' )
		);

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'script.google.com/macros/s/AKfycbx_123-abc/exec', $captured['url'] );
		$payload = json_decode( $captured['args']['body'], true );
		$this->assertSame( self::SID, $payload['spreadsheet_id'] );
		$this->assertSame( 'Sheet1', $payload['sheet_name'] );
		$this->assertSame( array( "'=SUM(A1)", "'+1", "'-2", "'@cmd", "a\tb", 'safe' ), $payload['values'] );
		$this->assertSame( 'Admissions', $payload['source'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T/', $payload['submitted_at'] );
		$this->assertArrayHasKey( 'X-WPSUS-Signature', $captured['args']['headers'] );
		$this->assertSame( hash_hmac( 'sha256', $captured['args']['body'], 'test-webhook-secret-0123456789abcdef' ), $captured['args']['headers']['X-WPSUS-Signature'] );

		// Auto-map in webhook mode falls back to plain values (headers are ignored).
		$result2 = $this->sheets->append_aligned_row( self::SID, 'Sheet1', array( 'Name', 'Email' ), array( 'Asha', 'a@example.test' ) );
		$this->assertTrue( $result2 );
	}

	public function test_webhook_error_replies_become_clear_errors() {
		$this->setMode( 'webhook' );
		$cases = array(
			array( 403, 'Forbidden', 'wpsus_webhook_access' ),
			array( 404, 'Unable to open the file', 'wpsus_webhook_open' ),
			array( 500, 'Server exploded', 'wpsus_webhook_status' ),
			array( 200, '<!DOCTYPE html><html><body>Sign in</body></html>', 'wpsus_webhook_html' ),
			array( 200, '{"success":false,"message":"Quota reached"}', 'wpsus_webhook_failed' ),
		);
		$current = $cases[0];
		$this->interceptHttp(
			static function ( $pre, $args, $url ) use ( &$current ) {
				if ( false !== $pre ) {
					return $pre;
				}
				return array(
					'headers'  => array(),
					'body'     => $current[1],
					'response' => array( 'code' => $current[0], 'message' => 'Reply' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
		foreach ( $cases as $case ) {
			$current = $case;
			$result  = $this->sheets->append_row( self::SID, 'Sheet1', array( 'Asha' ) );
			$this->assertInstanceOf( \WP_Error::class, $result, 'HTTP ' . $case[0] );
			$this->assertSame( $case[2], $result->get_error_code(), 'HTTP ' . $case[0] . ' ' . $case[1] );
		}
	}

	public function test_webhook_misconfiguration_returns_clear_errors() {
		$this->setMode( 'webhook' );
		update_option( 'wpsus_settings', array_merge( WPSUS_Settings::defaults(), array( 'connection_mode' => 'webhook', 'webhook_url' => '' ) ), false );
		$none = $this->sheets->append_row( self::SID, 'Sheet1', array( 'Asha' ) );
		$this->assertSame( 'wpsus_no_webhook', $none->get_error_code() );

		update_option( 'wpsus_settings', array_merge( WPSUS_Settings::defaults(), array( 'connection_mode' => 'webhook', 'webhook_url' => 'https://evil.example/exec' ) ), false );
		$bad = $this->sheets->append_row( self::SID, 'Sheet1', array( 'Asha' ) );
		$this->assertSame( 'wpsus_bad_webhook', $bad->get_error_code() );

		update_option( 'wpsus_settings', array_merge( WPSUS_Settings::defaults(), array( 'connection_mode' => 'webhook', 'webhook_url' => 'https://script.google.com/macros/s/OK_DEPLOYMENT/exec', 'webhook_secret' => '' ) ), false );
		$no_secret = $this->sheets->append_row( self::SID, 'Sheet1', array( 'Asha' ) );
		$this->assertSame( 'wpsus_no_webhook_secret', $no_secret->get_error_code() );
	}
}
