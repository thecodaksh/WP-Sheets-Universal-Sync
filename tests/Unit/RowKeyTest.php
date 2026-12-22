<?php
/**
 * Unit tests for the submission row key.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_Sync_Engine;

class RowKeyTest extends TestCase {

	public function test_entry_id_builds_provider_form_entry_key() {
		$key = WPSUS_Sync_Engine::build_row_key(
			$this->makeSubmission(
				array(
					'form_provider' => 'wpforms',
					'form_id'       => '42',
					'entry_id'      => '101',
				)
			)
		);
		$this->assertSame( 'wpforms-42-101', $key );
	}

	public function test_entry_id_key_trims_and_removes_unsafe_characters() {
		$key = WPSUS_Sync_Engine::build_row_key(
			$this->makeSubmission(
				array(
					'form_provider' => 'gravityforms',
					'form_id'       => '7',
					'entry_id'      => '  a/b?c d  ',
				)
			)
		);
		$this->assertSame( 'gravityforms-7-abcd', $key );
	}

	public function test_hash_fallback_is_stable_for_same_submission() {
		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'cf7',
				'form_id'       => '42',
				'entry_id'      => '',
			)
		);
		$key1 = WPSUS_Sync_Engine::build_row_key( $sub );
		$key2 = WPSUS_Sync_Engine::build_row_key( $sub );

		$this->assertSame( $key1, $key2 );
		$this->assertMatchesRegularExpression( '/^cf7-42-[a-f0-9]{16}$/', $key1 );
	}

	public function test_hash_fallback_changes_with_fields_or_time() {
		$base = $this->makeSubmission( array( 'form_provider' => 'cf7', 'form_id' => '42', 'entry_id' => '' ) );
		$other_fields = $base;
		$other_fields['fields']['name'] = 'Other Person';
		$other_time = $base;
		$other_time['submitted_at'] = '2026-12-22T10:00:01+00:00';

		$key = WPSUS_Sync_Engine::build_row_key( $base );
		$this->assertNotSame( $key, WPSUS_Sync_Engine::build_row_key( $other_fields ) );
		$this->assertNotSame( $key, WPSUS_Sync_Engine::build_row_key( $other_time ) );
	}

	public function test_saved_row_id_always_wins() {
		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'cf7',
				'form_id'       => '42',
				'entry_id'      => '101',
				'row_id'        => 'saved-key-1',
			)
		);
		$this->assertSame( 'saved-key-1', WPSUS_Sync_Engine::build_row_key( $sub ) );
	}

	public function test_key_is_limited_to_120_characters() {
		$key = WPSUS_Sync_Engine::build_row_key(
			$this->makeSubmission(
				array(
					'form_provider' => 'wpforms',
					'form_id'       => str_repeat( '9', 130 ),
					'entry_id'      => '101',
				)
			)
		);
		$this->assertSame( 120, strlen( $key ) );
	}

	public function test_missing_provider_and_form_id_still_return_string() {
		$key = WPSUS_Sync_Engine::build_row_key( array( 'entry_id' => '55' ) );
		$this->assertIsString( $key );
		$this->assertStringEndsWith( '-55', $key );
	}
}
