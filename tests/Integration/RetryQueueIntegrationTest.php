<?php
/**
 * Integration tests for the retry queue, alert emails, resend, and pruning.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\FakeGoogle;
use WPSUS\Tests\Support\TestCase;
use WPSUS_Retry_Queue;
use WPSUS_Settings;

class RetryQueueIntegrationTest extends TestCase {

	const SID_B = 'OTHER_Sheet_ID_1234567890';

	public function setUp(): void {
		parent::setUp();
		$this->setRules( array() );
		$this->connectOAuth();
		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', '_wpsus_id' ) ) ) );
	}

	private function makeDue( $id = null ) {
		global $wpdb;
		if ( null === $id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$this->queue_table} SET next_attempt_at = %s WHERE status = 'pending' AND id > %d", '2020-01-01 00:00:00', $this->max_queue_id ) );
			return;
		}
		$wpdb->update( $this->queue_table, array( 'next_attempt_at' => '2020-01-01 00:00:00' ), array( 'id' => (int) $id ), array( '%s' ), array( '%d' ) );
	}

	private function setQueueRow( $id, array $data ) {
		global $wpdb;
		$formats = array();
		foreach ( $data as $key => $value ) {
			$formats[] = in_array( $key, array( 'attempts', 'max_attempts' ), true ) ? '%d' : '%s';
		}
		$wpdb->update( $this->queue_table, $data, array( 'id' => (int) $id ), $formats, array( '%d' ) );
	}

	private function rawQueueRow( $payload, $status = 'pending', $attempts = 0, $next = '2020-01-01 00:00:00', $updated_at = null ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			$this->queue_table,
			array(
				'provider'        => 'cf7',
				'form_id'         => '42',
				'form_title'      => 'Contact form',
				'spreadsheet_id'  => self::SID,
				'sheet_name'      => 'Sheet1',
				'payload'         => is_string( $payload ) ? $payload : wp_json_encode( $payload ),
				'status'          => $status,
				'attempts'        => (int) $attempts,
				'max_attempts'    => 4,
				'next_attempt_at' => $next,
				'last_error'      => '',
				'created_at'      => $now,
				'updated_at'      => null !== $updated_at ? $updated_at : $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	public function test_enqueue_stores_rule_submission_and_job_type() {
		$rule = $this->makeRule();
		$sub  = $this->makeSubmission( array( 'entry_id' => '7' ) );
		$id   = WPSUS_Retry_Queue::enqueue( $rule, $sub, 'Write failed', 'Sheet1', 'delete' );

		$this->assertGreaterThan( 0, $id );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'cf7', $row['provider'] );
		$this->assertSame( '42', $row['form_id'] );
		$this->assertSame( 'Contact form', $row['form_title'] );
		$this->assertSame( self::SID, $row['spreadsheet_id'] );
		$this->assertSame( 'Sheet1', $row['sheet_name'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '1', (string) $row['attempts'] );
		$this->assertSame( '4', (string) $row['max_attempts'] );
		$this->assertSame( 'Write failed', $row['last_error'] );
		$payload = json_decode( $row['payload'], true );
		$this->assertSame( 'delete', $payload['op'] );
		$this->assertSame( 'cf7', $payload['rule']['provider'] );
		$this->assertSame( '7', $payload['submission']['entry_id'] );
		$next = strtotime( $row['next_attempt_at'] . ' UTC' );
		$this->assertEqualsWithDelta( time() + 300, $next, 10 );
	}

	public function test_enqueue_sanitizes_inputs_and_rejects_non_arrays() {
		$this->assertSame( 0, WPSUS_Retry_Queue::enqueue( 'bad', array() ) );
		$this->assertSame( 0, WPSUS_Retry_Queue::enqueue( array(), 'bad' ) );

		$rule = $this->makeRule();
		$sub  = $this->makeSubmission(
			array(
				'form_title' => str_repeat( 'T', 300 ),
				'form_id'    => str_repeat( '9', 130 ),
				'entry_id'   => '7',
			)
		);
		unset( $sub['form_provider'] );
		$long_error = str_repeat( 'E', 2500 );
		$id = WPSUS_Retry_Queue::enqueue( $rule, $sub, $long_error, str_repeat( 'S', 300 ), 'drop-everything' );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'cf7', $row['provider'], 'Provider falls back to the rule provider.' );
		$this->assertSame( 100, strlen( $row['form_id'] ) );
		$this->assertSame( 255, strlen( $row['form_title'] ) );
		$this->assertSame( 255, strlen( $row['sheet_name'] ) );
		$this->assertSame( 2000, strlen( $row['last_error'] ) );
		$payload = json_decode( $row['payload'], true );
		$this->assertSame( 'sync', $payload['op'], 'Unknown job types become sync.' );
	}

	public function test_get_row_and_get_statuses() {
		$id1 = WPSUS_Retry_Queue::enqueue( $this->makeRule(), $this->makeSubmission( array( 'entry_id' => '1' ) ), 'err1' );
		$id2 = WPSUS_Retry_Queue::enqueue( $this->makeRule(), $this->makeSubmission( array( 'entry_id' => '2' ) ), 'err2', 'Sheet1', 'update' );

		$this->assertNull( WPSUS_Retry_Queue::get_row( 0 ) );
		$this->assertNull( WPSUS_Retry_Queue::get_row( 999999999 ) );
		$this->assertSame( 'err2', WPSUS_Retry_Queue::get_row( $id2 )['last_error'] );

		$statuses = WPSUS_Retry_Queue::get_statuses( array( $id1, $id2, 0, 'abc', 999999999 ) );
		$this->assertSame(
			array(
				$id1 => 'pending',
				$id2 => 'pending',
			),
			$statuses
		);
		$this->assertSame( array(), WPSUS_Retry_Queue::get_statuses( array( 0, 'bad' ) ) );
	}

	public function test_process_due_runs_only_due_rows_in_order_with_limit() {
		$rule = $this->makeRule();
		$id1  = WPSUS_Retry_Queue::enqueue( $rule, $this->makeSubmission( array( 'entry_id' => '1' ) ), 'err1' );
		$id2  = WPSUS_Retry_Queue::enqueue( $rule, $this->makeSubmission( array( 'entry_id' => '2' ) ), 'err2' );
		$id3  = WPSUS_Retry_Queue::enqueue( $rule, $this->makeSubmission( array( 'entry_id' => '3' ) ), 'err3' );
		$id4  = WPSUS_Retry_Queue::enqueue( $rule, $this->makeSubmission( array( 'entry_id' => '4' ) ), 'err4' );

		$this->setQueueRow( $id1, array( 'next_attempt_at' => '2020-01-01 00:00:00' ) );
		$this->setQueueRow( $id2, array( 'next_attempt_at' => '2020-01-02 00:00:00' ) );
		$this->setQueueRow( $id3, array( 'next_attempt_at' => '2020-01-03 00:00:00' ) );
		$this->setQueueRow( $id4, array( 'next_attempt_at' => '2099-01-01 00:00:00' ) );

		$this->assertSame( 1, WPSUS_Retry_Queue::process_due( 1 ) );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $id1 )['status'] );
		$this->assertSame( 'pending', WPSUS_Retry_Queue::get_row( $id2 )['status'] );

		$this->assertSame( 2, WPSUS_Retry_Queue::process_due() );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $id2 )['status'] );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $id3 )['status'] );
		$this->assertSame( 'pending', WPSUS_Retry_Queue::get_row( $id4 )['status'] );
		$this->assertSame( 0, WPSUS_Retry_Queue::process_due() );
	}

	public function test_retry_timeline_waits_30_minutes_then_2_hours_then_marks_failed() {
		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', '_wpsus_id' ) ) ) );
		FakeGoogle::fail( 'append', 500, '{"error":{"message":"Still down"}}', false, 99 );
		$id = WPSUS_Retry_Queue::enqueue( $this->makeRule(), $this->makeSubmission( array( 'entry_id' => '7' ) ), 'Initial failure' );

		// Retry 1 (attempts becomes 2) fails; next wait is 30 minutes.
		$this->makeDue( $id );
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '2', (string) $row['attempts'] );
		$this->assertEqualsWithDelta( time() + 1800, strtotime( $row['next_attempt_at'] . ' UTC' ), 10 );
		$log = $this->lastLog();
		$this->assertSame( 'failed', $log->status );
		$this->assertStringContainsString( 'Retry 1 of 3 failed: ', $log->message );
		$this->assertStringContainsString( 'Next retry at ', $log->message );
		$this->assertStringContainsString( 'Still down', $log->message );

		// Retry 2 (attempts becomes 3) fails; next wait is 2 hours.
		$this->makeDue( $id );
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '3', (string) $row['attempts'] );
		$this->assertEqualsWithDelta( time() + 7200, strtotime( $row['next_attempt_at'] . ' UTC' ), 10 );
		$this->assertStringContainsString( 'Retry 2 of 3 failed: ', $this->lastLog()->message );

		// Retry 3 (attempts becomes 4) is the last one; the row is marked failed.
		$this->makeDue( $id );
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( '4', (string) $row['attempts'] );
		$this->assertSame( 'Google Sheets API is busy or the quota is reached (HTTP 500: Still down).', $row['last_error'] );
		$log = $this->lastLog();
		$this->assertSame( 'failed', $log->status );
		$this->assertStringContainsString( 'Retry 3 of 3 failed:', $log->message );
		$this->assertStringContainsString( 'No more automatic retries. Fix the problem, then click Resend on this row.', $log->message );

		// A failed row is not tried again by cron.
		$this->assertSame( 0, WPSUS_Retry_Queue::process_due() );
		$this->assertCount( 0, FakeGoogle::data_rows() );
	}

	public function test_resend_missing_done_and_successful_paths() {
		$rule = $this->makeRule();
		$sub  = $this->makeSubmission( array( 'entry_id' => '7' ) );

		$missing = WPSUS_Retry_Queue::resend( 999999999 );
		$this->assertSame( 'wpsus_queue_missing', $missing->get_error_code() );

		$id = WPSUS_Retry_Queue::enqueue( $rule, $sub, 'Earlier failure' );
		$this->setQueueRow( $id, array( 'status' => 'failed', 'attempts' => 4 ) );
		$result = WPSUS_Retry_Queue::resend( $id );
		$this->assertTrue( $result );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'done', $row['status'] );
		$this->assertSame( '1', (string) $row['attempts'] );
		$this->assertSame( '', $row['payload'], 'Completed jobs remove the form payload.' );
		$this->assertCount( 1, FakeGoogle::data_rows() );
		$this->assertSame( array( 'Asha Patil', 'cf7-42-7', 'asha@example.test' ), FakeGoogle::data_rows()[0] );
		$log = $this->lastLog();
		$this->assertSame( 'success', $log->status );
		$this->assertSame( 'Row appended successfully.', $log->message );

		$done = WPSUS_Retry_Queue::resend( $id );
		$this->assertSame( 'wpsus_queue_done', $done->get_error_code() );
	}

	public function test_resend_failure_returns_pending_and_restarts_retry_window() {
		FakeGoogle::fail( 'append', 500, '{"error":{"message":"Down"}}', false, 1 );
		$id = WPSUS_Retry_Queue::enqueue( $this->makeRule(), $this->makeSubmission( array( 'entry_id' => '7' ) ), 'Earlier failure' );
		$this->setQueueRow( $id, array( 'status' => 'failed', 'attempts' => 4 ) );

		$result = WPSUS_Retry_Queue::resend( $id );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wpsus_retry_pending', $result->get_error_code() );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '1', (string) $row['attempts'] );
		$this->assertEqualsWithDelta( time() + 300, strtotime( $row['next_attempt_at'] . ' UTC' ), 10 );
		$log = $this->lastLog();
		$this->assertStringStartsWith( 'Manual resend failed: ', $log->message );
		$this->assertStringContainsString( 'Next retry at ', $log->message );
	}

	public function test_resend_update_delete_and_not_found_messages() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Asha', 'gravityforms-7-55' ),
					array( 'Bharat', 'gravityforms-7-56' ),
				),
			)
		);
		$rule = $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) );
		$sub  = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
				'fields'        => array( 'name' => 'Asha Edited', 'email' => 'new@example.test' ),
			)
		);

		$update_id = WPSUS_Retry_Queue::enqueue( $rule, $sub, 'err', 'Sheet1', 'update' );
		$this->setQueueRow( $update_id, array( 'status' => 'failed', 'attempts' => 4 ) );
		$this->assertTrue( WPSUS_Retry_Queue::resend( $update_id ) );
		$this->assertSame( 'Row updated in the sheet after the entry was edited.', $this->lastLog()->message );
		$this->assertStringContainsString( 'Asha Edited', implode( ',', FakeGoogle::data_rows()[0] ) );

		$update_missing = $sub;
		$update_missing['entry_id'] = '99';
		$update_missing_id = WPSUS_Retry_Queue::enqueue( $rule, $update_missing, 'err', 'Sheet1', 'update' );
		$this->setQueueRow( $update_missing_id, array( 'status' => 'failed', 'attempts' => 4 ) );
		$this->assertTrue( WPSUS_Retry_Queue::resend( $update_missing_id ) );
		$this->assertSame( 'No sheet row matched this entry. Nothing changed.', $this->lastLog()->message );

		$delete_id = WPSUS_Retry_Queue::enqueue( $rule, $sub, 'err', 'Sheet1', 'delete' );
		$this->setQueueRow( $delete_id, array( 'status' => 'failed', 'attempts' => 4 ) );
		$this->assertTrue( WPSUS_Retry_Queue::resend( $delete_id ) );
		$this->assertSame( 'Row deleted from the sheet.', $this->lastLog()->message );
		$this->assertCount( 1, FakeGoogle::data_rows() );

		$delete_missing = $sub;
		$delete_missing['entry_id'] = '99';
		$delete_missing_id = WPSUS_Retry_Queue::enqueue( $rule, $delete_missing, 'err', 'Sheet1', 'delete' );
		$this->setQueueRow( $delete_missing_id, array( 'status' => 'failed', 'attempts' => 4 ) );
		$this->assertTrue( WPSUS_Retry_Queue::resend( $delete_missing_id ) );
		$this->assertSame( 'No sheet row matched this entry. Nothing to delete.', $this->lastLog()->message );
	}

	public function test_bad_payload_marks_row_failed_and_logs_clear_error() {
		$id = $this->rawQueueRow( 'not-json-at-all' );

		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$row = WPSUS_Retry_Queue::get_row( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( '1', (string) $row['attempts'] );
		$this->assertSame( 'The saved retry data is not valid. Submit the form again.', $row['last_error'] );
		$log = $this->lastLog();
		$this->assertSame( 'failed', $log->status );
		$this->assertSame( 'The saved retry data is not valid. Submit the form again.', $log->message );
		$this->assertSame( (string) $id, (string) $log->queue_id );
	}

	public function test_old_payload_without_op_or_with_unknown_op_runs_as_sync() {
		$rule = $this->makeRule();
		$sub  = $this->makeSubmission( array( 'entry_id' => '7' ) );

		$old_id = $this->rawQueueRow(
			array(
				'rule'       => $rule,
				'submission' => $sub,
			)
		);
		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $old_id )['status'] );
		$this->assertSame( 'Row appended successfully.', $this->lastLog()->message );
		$this->assertCount( 1, FakeGoogle::data_rows() );

		$weird_id = $this->rawQueueRow(
			array(
				'rule'       => $rule,
				'submission' => array_merge( $sub, array( 'entry_id' => '8' ) ),
				'op'         => 'something-else',
			)
		);
		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $weird_id )['status'] );
		$this->assertCount( 2, FakeGoogle::data_rows() );
	}

	public function test_resolve_rule_keeps_each_rule_when_two_rules_share_form_and_tab() {
		$rule_a = $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7', 'spreadsheet_id' => self::SID, 'sheet_name' => 'Sheet1' ) );
		$rule_b = $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7', 'spreadsheet_id' => self::SID_B, 'sheet_name' => 'Sheet1' ) );

		FakeGoogle::reset( array( 'Sheet1' => array( array( 'Name', '_wpsus_id' ) ) ), self::SID );
		FakeGoogle::add_tab( 'Sheet1', array( array( 'Name', '_wpsus_id' ) ), self::SID_B );

		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
				'fields'        => array( 'name' => 'Asha' ),
				'field_labels'  => array( 'name' => 'Name' ),
			)
		);
		// The failed row belonged to rule B (the second destination).
		$id = WPSUS_Retry_Queue::enqueue( $rule_b, $sub, 'Temporary failure', 'Sheet1', 'sync' );
		$this->setRules( array( $rule_a, $rule_b ) );
		$this->makeDue( $id );

		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$this->assertCount( 0, FakeGoogle::data_rows( 'Sheet1', self::SID ), 'Rule A must not get rule B\'s retry row.' );
		$this->assertCount( 1, FakeGoogle::data_rows( 'Sheet1', self::SID_B ) );
		$this->assertSame( array( 'Asha', 'gravityforms-7-55' ), FakeGoogle::data_rows( 'Sheet1', self::SID_B )[0] );
		$this->assertSame( self::SID_B, $this->lastLog()->spreadsheet_id );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $id )['status'] );
	}

	public function test_resolve_rule_uses_current_rule_when_spreadsheet_id_is_fixed() {
		$old_rule   = $this->makeRule( array( 'spreadsheet_id' => 'WRONG_Sheet_ID_123456789' ) );
		$fixed_rule = $this->makeRule( array( 'spreadsheet_id' => self::SID ) );
		$sub        = $this->makeSubmission( array( 'entry_id' => '7' ) );

		$id = WPSUS_Retry_Queue::enqueue( $old_rule, $sub, 'Bad spreadsheet ID', 'Sheet1', 'sync' );
		$this->setRules( array( $fixed_rule ) );
		$this->makeDue( $id );

		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$this->assertCount( 1, FakeGoogle::data_rows( 'Sheet1', self::SID ) );
		$this->assertSame( self::SID, $this->lastLog()->spreadsheet_id );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $id )['status'] );
	}

	public function test_resolve_rule_prefers_current_rule_with_same_destination_for_mapping_fix() {
		$old_rule = $this->makeRule(
			array(
				'mapping' => array(
					array( 'source' => 'name', 'target' => 'Name' ),
					array( 'source' => 'email', 'target' => 'Email' ),
				),
			)
		);
		$new_rule = $this->makeRule(
			array(
				'mapping' => array(
					array( 'source' => 'name', 'target' => 'Student Name' ),
					array( 'source' => 'email', 'target' => 'Student Email' ),
				),
			)
		);
		FakeGoogle::reset( array( 'Sheet1' => array() ) );
		$sub = $this->makeSubmission( array( 'entry_id' => '7' ) );
		$id  = WPSUS_Retry_Queue::enqueue( $old_rule, $sub, 'Old mapping', 'Sheet1', 'sync' );
		$this->setRules( array( $new_rule ) );
		$this->makeDue( $id );

		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$rows = FakeGoogle::rows();
		$this->assertSame( array( 'Student Name', 'Student Email', '_wpsus_id' ), $rows[0] );
		$this->assertSame( array( 'Asha Patil', 'asha@example.test', 'cf7-42-7' ), $rows[1] );
	}

	public function test_resolve_rule_falls_back_to_snapshot_when_no_current_rule_matches() {
		$snapshot = $this->makeRule( array( 'provider' => 'wpforms', 'form_id' => '5', 'sheet_name' => 'Leads' ) );
		FakeGoogle::reset( array( 'Sheet1' => array() ) );
		FakeGoogle::add_tab( 'Leads', array( array( 'Name', '_wpsus_id' ) ) );
		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'wpforms',
				'form_id'       => '5',
				'entry_id'      => '88',
				'fields'        => array( 'name' => 'Asha' ),
				'field_labels'  => array( 'name' => 'Name' ),
			)
		);
		$id = WPSUS_Retry_Queue::enqueue( $snapshot, $sub, 'err', 'Leads', 'sync' );

		// Different form, different sheet pattern: none match the failed row.
		$this->setRules(
			array(
				$this->makeRule( array( 'provider' => 'cf7', 'form_id' => '99', 'sheet_name' => 'Leads' ) ),
				$this->makeRule( array( 'provider' => 'wpforms', 'form_id' => '6', 'sheet_name' => 'Leads' ) ),
				$this->makeRule( array( 'provider' => 'wpforms', 'form_id' => '5', 'sheet_name' => 'Other' ) ),
			)
		);
		$this->makeDue( $id );

		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$this->assertCount( 1, FakeGoogle::data_rows( 'Leads' ) );
		$this->assertSame( array( 'Asha', 'wpforms-5-88' ), FakeGoogle::data_rows( 'Leads' )[0] );
		$this->assertSame( 'done', WPSUS_Retry_Queue::get_row( $id )['status'] );
	}

	public function test_maybe_send_alert_respects_settings_throttle_and_filter_callback() {
		update_option( 'wpsus_settings', array_merge( WPSUS_Settings::defaults(), array( 'email_alerts' => 0 ) ), false );
		$this->fakeMail();
		$this->assertFalse( WPSUS_Retry_Queue::maybe_send_alert( array( 'message' => 'x' ) ) );
		$this->assertCount( 0, $this->mails );

		update_option(
			'wpsus_settings',
			array_merge(
				WPSUS_Settings::defaults(),
				array(
					'email_alerts' => 1,
					'alert_email'  => 'ops@example.test',
				)
			),
			false
		);
		$context = array(
			'form_title'      => 'Admission Form',
			'form_provider'   => 'cf7',
			'form_id'         => '42',
			'spreadsheet_id'  => self::SID,
			'sheet_name'      => 'Sheet1',
			'message'         => 'Google is down',
			'attempts'        => 1,
			'max_attempts'    => 4,
			'next_attempt_at' => time() + 300,
			'final'           => false,
		);
		$this->assertTrue( WPSUS_Retry_Queue::maybe_send_alert( $context ) );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'ops@example.test', $this->mails[0]['to'] );
		$this->assertStringContainsString( 'Sync to Google Sheets failed: Admission Form', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Form: Admission Form (ID 42, cf7)', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Tab: Sheet1', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Spreadsheet ID: ' . self::SID, $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Error: Google is down', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'The plugin will retry automatically at ', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'page=wpsus-logs&status=failed', $this->mails[0]['message'] );

		// Throttle: a second alert goes out only after the transient is gone.
		$this->assertFalse( WPSUS_Retry_Queue::maybe_send_alert( $context ) );
		$this->assertCount( 1, $this->mails );
		delete_transient( 'wpsus_alert_t_' . md5( 'ops@example.test' ) );

		$final = array_merge( $context, array( 'attempts' => 4, 'max_attempts' => 4, 'final' => true, 'next_attempt_at' => 0 ) );
		$this->assertTrue( WPSUS_Retry_Queue::maybe_send_alert( $final ) );
		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( 'All 4 of 4 attempts failed. No more automatic retries.', $this->mails[1]['message'] );
	}

	public function test_maybe_send_alert_uses_admin_email_fallback_and_retries_after_mail_failure() {
		update_option( 'admin_email', 'admin@example.test' );
		update_option(
			'wpsus_settings',
			array_merge(
				WPSUS_Settings::defaults(),
				array(
					'email_alerts' => 1,
					'alert_email'  => '',
				)
			),
			false
		);
		$this->fakeMail(
			static function () {
				return false;
			}
		);
		$context = array(
			'form_title'     => '',
			'spreadsheet_id' => self::SID,
			'sheet_name'     => 'Sheet1',
			'message'        => 'Error',
			'attempts'       => 1,
			'max_attempts'   => 4,
		);
		$this->assertFalse( WPSUS_Retry_Queue::maybe_send_alert( $context ) );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'admin@example.test', $this->mails[0]['to'] );
		$this->assertStringContainsString( 'Sync to Google Sheets failed: Form submission', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Form: Form submission (ID -, -)', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Tab: Sheet1', $this->mails[0]['message'] );

		// Mail failed, so no throttle was saved: the next call tries again.
		$this->fakeMail();
		$this->assertTrue( WPSUS_Retry_Queue::maybe_send_alert( $context ) );
		$this->assertCount( 1, $this->mails );

		// Invalid fallback address: no mail, no exception.
		update_option( 'admin_email', 'not-an-email' );
		delete_transient( 'wpsus_alert_t_' . md5( 'not-an-email' ) );
		$bad = WPSUS_Retry_Queue::maybe_send_alert( $context );
		$this->assertFalse( $bad );
	}

	public function test_prune_removes_only_old_finished_rows_and_keeps_pending_rows() {
		$old     = gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS );
		$recent  = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$old_done    = $this->rawQueueRow( '{}', 'done', 1, $old, $old );
		$old_failed  = $this->rawQueueRow( '{}', 'failed', 4, $old, $old );
		$old_pending = $this->rawQueueRow( '{}', 'pending', 1, $old, $old );
		$new_done    = $this->rawQueueRow( '{}', 'done', 1, $recent, $recent );

		$ref = new \ReflectionMethod( WPSUS_Retry_Queue::class, 'prune' );
		$ref->setAccessible( true );
		$ref->invoke( null );

		$this->assertNull( WPSUS_Retry_Queue::get_row( $old_done ) );
		$this->assertNull( WPSUS_Retry_Queue::get_row( $old_failed ) );
		$this->assertNotNull( WPSUS_Retry_Queue::get_row( $old_pending ) );
		$this->assertNotNull( WPSUS_Retry_Queue::get_row( $new_done ) );
	}
}
