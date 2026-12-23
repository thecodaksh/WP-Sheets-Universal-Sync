<?php
/**
 * Integration tests for the Entries data layer and its sync engine hooks.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\FakeGoogle;
use WPSUS\Tests\Support\TestCase;
use WPSUS_Entries;
use WPSUS_Retry_Queue;
use WPSUS_Sync_Engine;

class EntriesIntegrationTest extends TestCase {

	/**
	 * Sync engine.
	 *
	 * @var WPSUS_Sync_Engine
	 */
	private $engine;

	/**
	 * Entry rows created in item 8, removed after the prune filter test.
	 *
	 * @var int[]
	 */
	private $prune_created = array();

	public function setUp(): void {
		parent::setUp();
		$this->connectOAuth();
		$this->engine = new WPSUS_Sync_Engine();
		$this->setRules( array() );
		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', '_wpsus_id' ) ) ) );
	}

	public function tearDown(): void {
		remove_all_filters( 'wpsus_entries_max_rows' );
		parent::tearDown();
	}

	/**
	 * Unique form ID for one test, so shared live rows never mix in.
	 *
	 * @return string
	 */
	private function mark() {
		return 'ut' . strtolower( wp_generate_password( 8, false, false ) );
	}

	private function makeDue() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->queue_table} SET next_attempt_at = %s WHERE status = 'pending' AND id > %d", '2020-01-01 00:00:00', $this->max_queue_id ) );
	}

	public function test_table_schema_and_db_version() {
		WPSUS_Entries::maybe_upgrade();
		$this->assertSame( WPSUS_Entries::DB_VERSION, get_option( WPSUS_Entries::DB_OPTION ) );

		global $wpdb;
		$table   = WPSUS_Entries::table_name();
		$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( array( 'id', 'provider', 'form_id', 'form_title', 'entry_id', 'row_key', 'page_url', 'fields', 'field_labels', 'submitted_at', 'status', 'message', 'rules_total', 'rules_failed', 'created_at', 'updated_at' ) as $column ) {
			$this->assertContains( $column, $columns, $column );
		}
	}

	public function test_add_stores_clean_entry_and_get_decodes_fields() {
		$marker = $this->mark();
		$id     = WPSUS_Entries::add(
			$this->makeSubmission(
				array(
					'form_id'      => $marker,
					'form_title'   => '<b>Admission</b> Form',
					'entry_id'     => '55',
					'row_id'       => 'cf7-' . $marker . '-55',
					'page_url'     => 'https://example.test/admission/?a=1',
					'fields'       => array(
						'name'   => 'Asha Patil',
						'email'  => 'asha@example.test',
						'bio'    => 'Hi <b>there</b>',
						'note'   => "Line1\nLine2",
						'nested' => array( 'a' => 1 ),
					),
					'field_labels' => array(
						'name'  => 'Name',
						'email' => 'Email',
					),
				)
			)
		);

		$this->assertGreaterThan( 0, $id );
		$row = WPSUS_Entries::get( $id );
		$this->assertIsArray( $row );
		$this->assertSame( 'cf7', $row['provider'] );
		$this->assertSame( $marker, $row['form_id'] );
		$this->assertSame( 'Admission Form', $row['form_title'] );
		$this->assertSame( '55', $row['entry_id'] );
		$this->assertSame( 'cf7-' . $marker . '-55', $row['row_key'] );
		$this->assertSame( 'https://example.test/admission/?a=1', $row['page_url'] );
		$this->assertSame( '2026-12-22 10:00:00', $row['submitted_at'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '', $row['message'] );
		$this->assertSame( 0, $row['rules_total'] );
		$this->assertSame( 0, $row['rules_failed'] );
		$this->assertSame( 'Asha Patil', $row['fields']['name'] );
		$this->assertSame( 'Hi there', $row['fields']['bio'] );
		$this->assertSame( "Line1\nLine2", $row['fields']['note'] );
		$this->assertSame( '{"a":1}', $row['fields']['nested'] );
		$this->assertSame( array( 'name' => 'Name', 'email' => 'Email' ), $row['field_labels'] );
	}

	public function test_add_truncates_and_survives_bad_input() {
		$marker = $this->mark();
		$many   = array();
		for ( $i = 0; $i < 250; $i++ ) {
			$many[ 'f' . $i ] = 'v' . $i;
		}
		$long = str_repeat( 'x', 6000 );

		$id = WPSUS_Entries::add(
			array(
				'form_provider' => ' CF7 ',
				'form_id'       => $marker,
				'form_title'    => str_repeat( 'T', 300 ),
				'entry_id'      => str_repeat( '9', 150 ),
				'row_id'        => 'bad key/with spaces!',
				'submitted_at'  => 'not-a-date',
				'fields'        => array_merge( $many, array( 'long' => $long, '' => 'empty-key' ) ),
				'field_labels'  => 'not-an-array',
			)
		);

		$this->assertGreaterThan( 0, $id );
		$row = WPSUS_Entries::get( $id );
		$this->assertSame( 'cf7', $row['provider'] );
		$this->assertSame( 255, strlen( $row['form_title'] ) );
		$this->assertSame( 100, strlen( $row['entry_id'] ) );
		$this->assertSame( 'badkeywithspaces', $row['row_key'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['submitted_at'] );
		$this->assertCount( 200, $row['fields'] );
		$this->assertSame( 'v0', $row['fields']['f0'] );
		$this->assertSame( 'v199', $row['fields']['f199'] );
		$this->assertArrayNotHasKey( 'f200', $row['fields'], 'Fields past the 200 cap are dropped.' );
		$this->assertArrayNotHasKey( 'long', $row['fields'] );
		$this->assertArrayNotHasKey( '', $row['fields'] );
		$this->assertSame( array(), $row['field_labels'] );

		// Long field value is cut to 5000 characters.
		$id2 = WPSUS_Entries::add(
			$this->makeSubmission(
				array(
					'form_id' => $marker,
					'fields'  => array( 'long' => $long ),
				)
			)
		);
		$row2 = WPSUS_Entries::get( $id2 );
		$this->assertSame( 5000, strlen( $row2['fields']['long'] ) );

		// Empty submission still saves, with empty maps and a bad status fixed to pending.
		$id3 = WPSUS_Entries::add( array(), array( 'status' => 'hacked', 'submitted_at' => '' ) );
		$this->assertGreaterThan( 0, $id3 );
		$row3 = WPSUS_Entries::get( $id3 );
		$this->assertSame( '', $row3['provider'] );
		$this->assertSame( 'pending', $row3['status'] );
		$this->assertSame( array(), $row3['fields'] );
		$this->assertSame( array(), $row3['field_labels'] );
		$this->assertNotSame( '', $row3['submitted_at'] );
	}

	public function test_get_missing_returns_null() {
		$this->assertNull( WPSUS_Entries::get( 0 ) );
		$this->assertNull( WPSUS_Entries::get( 999999999 ) );
		$this->assertNull( WPSUS_Entries::get( 'abc' ) );
	}

	public function test_record_sync_sets_status_counts_and_message() {
		$marker = $this->mark();
		$id     = WPSUS_Entries::add( $this->makeSubmission( array( 'form_id' => $marker ) ) );

		WPSUS_Entries::record_sync( $id, 2, 1, 'Google is down' );
		$row = WPSUS_Entries::get( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 2, $row['rules_total'] );
		$this->assertSame( 1, $row['rules_failed'] );
		$this->assertSame( 'Google is down', $row['message'] );

		WPSUS_Entries::record_sync( $id, 2, 0, '' );
		$row = WPSUS_Entries::get( $id );
		$this->assertSame( 'synced', $row['status'] );
		$this->assertSame( 0, $row['rules_failed'] );
		$this->assertSame( '', $row['message'] );

		// Failed count is capped at the rule total.
		WPSUS_Entries::record_sync( $id, 2, 5, str_repeat( 'E', 3000 ) );
		$row = WPSUS_Entries::get( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 2, $row['rules_failed'] );
		$this->assertSame( 2000, strlen( $row['message'] ) );

		// Bad IDs do nothing and never throw.
		WPSUS_Entries::record_sync( 0, 1, 1, 'x' );
		WPSUS_Entries::record_sync( 999999999, 1, 1, 'x' );
		$this->assertNull( WPSUS_Entries::get( 999999999 ) );
	}

	public function test_record_retry_success_decrements_failed_rules() {
		$marker = $this->mark();
		$id     = WPSUS_Entries::add( $this->makeSubmission( array( 'form_id' => $marker ) ) );

		WPSUS_Entries::record_sync( $id, 2, 2, 'Down' );
		WPSUS_Entries::record_retry_success( $id );
		$row = WPSUS_Entries::get( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 1, $row['rules_failed'] );
		$this->assertSame( 'Down', $row['message'] );

		WPSUS_Entries::record_retry_success( $id );
		$row = WPSUS_Entries::get( $id );
		$this->assertSame( 'synced', $row['status'] );
		$this->assertSame( 0, $row['rules_failed'] );
		$this->assertSame( '', $row['message'] );

		// Extra retry success never goes below zero.
		WPSUS_Entries::record_retry_success( $id );
		$row = WPSUS_Entries::get( $id );
		$this->assertSame( 'synced', $row['status'] );
		$this->assertSame( 0, $row['rules_failed'] );

		WPSUS_Entries::record_retry_success( 0 );
		WPSUS_Entries::record_retry_success( 999999999 );
	}

	public function test_get_entries_filters_search_paging_order_and_dates() {
		$marker = $this->mark();
		$base   = array( 'form_id' => $marker, 'entry_id' => '1' );

		$id1 = WPSUS_Entries::add( $this->makeSubmission( array_merge( $base, array( 'form_title' => 'Admission Form', 'submitted_at' => '2026-12-18T08:00:00+00:00', 'fields' => array( 'name' => 'Asha', 'note' => 'wants scholarship' ) ) ) ), array( 'status' => 'synced' ) );
		$id2 = WPSUS_Entries::add( $this->makeSubmission( array_merge( $base, array( 'form_title' => 'Contact Form', 'entry_id' => '2', 'submitted_at' => '2026-12-20T09:00:00+00:00', 'fields' => array( 'name' => 'Bharat' ) ) ) ), array( 'status' => 'failed', 'message' => 'HTTP 500' ) );
		$id3 = WPSUS_Entries::add( $this->makeSubmission( array_merge( $base, array( 'form_title' => 'Admission Form', 'entry_id' => '3', 'submitted_at' => '2026-12-22T10:00:00+00:00', 'fields' => array( 'name' => 'Chetan' ) ) ) ) );

		$filter = array( 'form_id' => $marker );
		$this->assertSame( 3, WPSUS_Entries::count_entries( $filter ) );
		$all = WPSUS_Entries::get_entries( $filter );
		$this->assertCount( 3, $all );
		$this->assertSame( array( $id3, $id2, $id1 ), array_column( $all, 'id' ), 'Newest first by default.' );

		// Provider + form filter.
		$this->assertSame( 3, WPSUS_Entries::count_entries( array( 'provider' => 'cf7', 'form_id' => $marker ) ) );
		$this->assertSame( 0, WPSUS_Entries::count_entries( array( 'provider' => 'wpforms', 'form_id' => $marker ) ) );

		// Status filter; unknown status is ignored.
		$this->assertSame( array( $id2 ), array_column( WPSUS_Entries::get_entries( $filter + array( 'status' => 'failed' ) ), 'id' ) );
		$this->assertSame( 3, WPSUS_Entries::count_entries( $filter + array( 'status' => 'bogus' ) ) );

		// Search in fields, form title, and message.
		$search = WPSUS_Entries::get_entries( $filter + array( 'search' => 'scholarship' ) );
		$this->assertSame( array( $id1 ), array_column( $search, 'id' ) );
		$this->assertSame( 2, WPSUS_Entries::count_entries( $filter + array( 'search' => 'Admission' ) ) );
		$this->assertSame( array( $id2 ), array_column( WPSUS_Entries::get_entries( $filter + array( 'search' => 'HTTP 500' ) ), 'id' ) );
		$this->assertSame( 0, WPSUS_Entries::count_entries( $filter + array( 'search' => 'no such text' ) ) );

		// Paging and order.
		$page = WPSUS_Entries::get_entries( $filter + array( 'orderby' => 'submitted_at', 'order' => 'ASC', 'limit' => 1, 'offset' => 1 ) );
		$this->assertSame( array( $id2 ), array_column( $page, 'id' ) );
		$bad_order = WPSUS_Entries::get_entries( $filter + array( 'orderby' => 'id; DROP TABLE x', 'order' => 'sideways', 'limit' => 1 ) );
		$this->assertSame( array( $id3 ), array_column( $bad_order, 'id' ) );
		$this->assertCount( 3, WPSUS_Entries::get_entries( $filter + array( 'limit' => 0 ) ), 'Zero limit falls back to the default.' );

		// Date range filters.
		$day = WPSUS_Entries::get_entries( $filter + array( 'date_from' => '2026-12-20', 'date_to' => '2026-12-20' ) );
		$this->assertSame( array( $id2 ), array_column( $day, 'id' ) );
		$from = WPSUS_Entries::get_entries( $filter + array( 'date_from' => '2026-12-21' ) );
		$this->assertSame( array( $id3 ), array_column( $from, 'id' ) );
		$datetime = WPSUS_Entries::get_entries( $filter + array( 'date_to' => '2026-12-18 08:00' ) );
		$this->assertSame( array( $id1 ), array_column( $datetime, 'id' ) );
		$this->assertSame( 3, WPSUS_Entries::count_entries( $filter + array( 'date_from' => 'not-a-date', 'date_to' => '2026-13-40' ) ) );

		// Status counts include every status key.
		$counts = WPSUS_Entries::count_by_status();
		$this->assertSame( array( 'pending', 'synced', 'failed' ), array_keys( $counts ) );
		foreach ( $counts as $count ) {
			$this->assertIsInt( $count );
		}
	}

	public function test_get_forms_groups_entries_by_provider_and_form() {
		$marker_a = $this->mark();
		$marker_b = $this->mark();

		WPSUS_Entries::add( $this->makeSubmission( array( 'form_id' => $marker_a, 'form_title' => 'Admission Form', 'submitted_at' => '2026-12-18T08:00:00+00:00' ) ) );
		WPSUS_Entries::add( $this->makeSubmission( array( 'form_id' => $marker_a, 'form_title' => 'Admission Form', 'submitted_at' => '2026-12-22T10:00:00+00:00' ) ) );
		WPSUS_Entries::add( $this->makeSubmission( array( 'form_provider' => 'wpforms', 'form_id' => $marker_b, 'form_title' => 'Contact Form', 'submitted_at' => '2026-12-20T09:00:00+00:00' ) ) );

		$forms = WPSUS_Entries::get_forms( 500 );
		$found = array();
		foreach ( $forms as $form ) {
			if ( $form['form_id'] === $marker_a || $form['form_id'] === $marker_b ) {
				$found[ $form['form_id'] ] = $form;
			}
		}

		$this->assertCount( 2, $found );
		$this->assertSame( 'cf7', $found[ $marker_a ]['provider'] );
		$this->assertSame( 'Admission Form', $found[ $marker_a ]['form_title'] );
		$this->assertSame( 2, $found[ $marker_a ]['total'] );
		$this->assertSame( 'wpforms', $found[ $marker_b ]['provider'] );
		$this->assertSame( 'Contact Form', $found[ $marker_b ]['form_title'] );
		$this->assertSame( 1, $found[ $marker_b ]['total'] );

		// Newer activity comes first.
		$ids = array_column( $forms, 'form_id' );
		$this->assertLessThan( array_search( $marker_b, $ids, true ), array_search( $marker_a, $ids, true ) );
		$this->assertIsArray( WPSUS_Entries::get_forms( 0 ) );
	}

	public function test_prune_keeps_newest_rows_with_filter() {
		if ( WPSUS_Entries::count_entries() > 0 ) {
			$this->markTestSkipped( 'Live entries exist; prune is not run on shared data.' );
		}

		$marker = $this->mark();
		$ids    = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$ids[] = WPSUS_Entries::add( $this->makeSubmission( array( 'form_id' => $marker, 'entry_id' => (string) $i ) ) );
		}

		add_filter(
			'wpsus_entries_max_rows',
			static function () {
				return 2;
			}
		);
		$ref = new \ReflectionMethod( WPSUS_Entries::class, 'prune' );
		$ref->setAccessible( true );
		$ref->invoke( null );

		$this->assertNull( WPSUS_Entries::get( $ids[0] ) );
		$this->assertNotNull( WPSUS_Entries::get( $ids[1] ) );
		$this->assertNotNull( WPSUS_Entries::get( $ids[2] ) );
	}

	public function test_process_stores_synced_entry_and_keeps_sheet_values_clean() {
		$marker = $this->mark();
		$this->setRules( array( $this->makeRule( array( 'form_id' => $marker ) ) ) );

		$this->engine->process(
			'cf7',
			$this->makeSubmission(
				array(
					'form_id'  => $marker,
					'entry_id' => '88',
					'fields'   => array( 'name' => 'Asha Patil', 'email' => 'asha@example.test' ),
				)
			)
		);

		$this->assertSame( array( 'Asha Patil', 'cf7-' . $marker . '-88', 'asha@example.test' ), FakeGoogle::data_rows()[0] );
		$this->assertNotContains( 'entry_db_id', FakeGoogle::rows()[0] );
		$this->assertNotContains( 'entry_db_id', FakeGoogle::data_rows()[0] );

		$entries = WPSUS_Entries::get_entries( array( 'form_id' => $marker ) );
		$this->assertCount( 1, $entries );
		$entry = $entries[0];
		$this->assertSame( 'synced', $entry['status'] );
		$this->assertSame( 1, $entry['rules_total'] );
		$this->assertSame( 0, $entry['rules_failed'] );
		$this->assertSame( '', $entry['message'] );
		$this->assertSame( 'cf7-' . $marker . '-88', $entry['row_key'] );
		$this->assertSame( '88', $entry['entry_id'] );
		$this->assertSame( 'Asha Patil', $entry['fields']['name'] );
		$this->assertSame( 'Email', $entry['field_labels']['email'] );
	}

	public function test_process_marks_entry_failed_and_retry_success_marks_synced() {
		$marker = $this->mark();
		$this->setRules( array( $this->makeRule( array( 'form_id' => $marker ) ) ) );
		FakeGoogle::fail( 'append', 500, '{"error":{"message":"Temporary"}}', false, 1 );

		$this->engine->process( 'cf7', $this->makeSubmission( array( 'form_id' => $marker, 'entry_id' => '89' ) ) );

		$entries = WPSUS_Entries::get_entries( array( 'form_id' => $marker ) );
		$this->assertCount( 1, $entries );
		$entry = $entries[0];
		$this->assertSame( 'failed', $entry['status'] );
		$this->assertSame( 1, $entry['rules_total'] );
		$this->assertSame( 1, $entry['rules_failed'] );
		$this->assertStringContainsString( 'HTTP 500', $entry['message'] );

		// The queued retry payload remembers the entry row.
		$queue = $this->newQueueRows();
		$this->assertCount( 1, $queue );
		$payload = json_decode( $queue[0]['payload'], true );
		$this->assertSame( $entry['id'], (int) $payload['submission']['entry_db_id'] );

		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );

		$entry2 = WPSUS_Entries::get( $entry['id'] );
		$this->assertSame( 'synced', $entry2['status'] );
		$this->assertSame( 0, $entry2['rules_failed'] );
		$this->assertSame( '', $entry2['message'] );
		$this->assertCount( 1, FakeGoogle::data_rows() );
	}

	public function test_two_rules_record_failure_count_and_single_retry_recovery() {
		$marker = $this->mark();
		$this->setRules(
			array(
				$this->makeRule( array( 'form_id' => $marker ) ),
				$this->makeRule( array( 'form_id' => $marker ) ),
			)
		);
		FakeGoogle::fail( 'append', 500, '{"error":{"message":"Temporary"}}', false, 1 );

		$this->engine->process( 'cf7', $this->makeSubmission( array( 'form_id' => $marker, 'entry_id' => '90' ) ) );

		$entries = WPSUS_Entries::get_entries( array( 'form_id' => $marker ) );
		$this->assertCount( 1, $entries );
		$entry = $entries[0];
		$this->assertSame( 2, $entry['rules_total'] );
		$this->assertSame( 1, $entry['rules_failed'] );
		$this->assertSame( 'failed', $entry['status'] );

		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );

		$entry2 = WPSUS_Entries::get( $entry['id'] );
		$this->assertSame( 'synced', $entry2['status'] );
		$this->assertSame( 0, $entry2['rules_failed'] );
		$this->assertSame( '', $entry2['message'] );
	}

	public function test_process_stores_nothing_when_no_rule_matches() {
		$marker = $this->mark();
		$this->setRules( array( $this->makeRule( array( 'form_id' => 'some-other-form' ) ) ) );

		$this->engine->process( 'cf7', $this->makeSubmission( array( 'form_id' => $marker ) ) );

		$this->assertSame( 0, WPSUS_Entries::count_entries( array( 'form_id' => $marker ) ) );
		$this->assertSame( 0, count( FakeGoogle::$requests ) );
		$this->assertCount( 0, $this->newQueueRows() );
	}
}
