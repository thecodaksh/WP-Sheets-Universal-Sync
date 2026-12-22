<?php
/**
 * Integration tests for the sync engine: rule matching, upsert, retries, update/delete.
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
use WPSUS_Sync_Engine;

class SyncEngineIntegrationTest extends TestCase {

	/**
	 * Engine.
	 *
	 * @var WPSUS_Sync_Engine
	 */
	private $engine;

	public function setUp(): void {
		parent::setUp();
		$this->connectOAuth();
		$this->engine = new WPSUS_Sync_Engine();
		FakeGoogle::reset( array( 'Sheet1' => array(), 'Sheet2' => array() ) );
	}

	private function makeDue() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->queue_table} SET next_attempt_at = %s WHERE status = 'pending' AND id > %d", '2020-01-01 00:00:00', $this->max_queue_id ) );
	}

	private function queueRow( $id ) {
		return WPSUS_Retry_Queue::get_row( $id );
	}

	public function test_process_returns_early_with_no_rules() {
		$this->setRules( array() );
		$this->engine->process( 'cf7', $this->makeSubmission() );
		$this->assertSame( 0, count( FakeGoogle::$requests ) );
		$this->assertCount( 0, $this->newLogs() );
		$this->assertCount( 0, $this->newQueueRows() );
	}

	public function test_process_skips_disabled_wrong_provider_and_other_form_rules() {
		$this->setRules(
			array(
				$this->makeRule( array( 'enabled' => 0, 'sheet_name' => 'Sheet1' ) ),
				$this->makeRule( array( 'provider' => 'wpforms', 'sheet_name' => 'Sheet1' ) ),
				$this->makeRule( array( 'form_id' => '99', 'sheet_name' => 'Sheet2' ) ),
				'not-a-rule',
			)
		);
		$this->engine->process( 'cf7', $this->makeSubmission( array( 'form_id' => '42' ) ) );
		$this->assertSame( 0, count( FakeGoogle::$requests ) );
		$this->assertCount( 0, $this->newLogs() );
		$this->assertCount( 0, $this->newQueueRows() );
	}

	public function test_process_matches_multiple_rules_and_comma_form_list() {
		$this->setRules(
			array(
				$this->makeRule( array( 'sheet_name' => 'Sheet1', 'form_id' => '42, 43' ) ),
				$this->makeRule( array( 'sheet_name' => 'Sheet2', 'form_id' => '*' ) ),
			)
		);
		$sub = $this->makeSubmission( array( 'entry_id' => '7' ) );
		$this->engine->process( 'cf7', $sub );

		$this->assertCount( 1, FakeGoogle::data_rows( 'Sheet1' ) );
		$this->assertCount( 1, FakeGoogle::data_rows( 'Sheet2' ) );
		$this->assertSame( 'cf7-42-7', FakeGoogle::data_rows( 'Sheet1' )[0][2] );
		$this->assertSame( 'cf7-42-7', FakeGoogle::data_rows( 'Sheet2' )[0][2] );
		$this->assertCount( 2, $this->newLogs() );
		foreach ( $this->newLogs() as $log ) {
			$this->assertSame( 'success', $log->status );
			$this->assertSame( 'Row appended successfully.', $log->message );
			$this->assertSame( 'cf7', $log->form_provider );
			$this->assertSame( '42', $log->form_id );
			$this->assertSame( 'Sheet1' === $log->sheet_name ? self::SID : self::SID, $log->spreadsheet_id );
		}
	}

	public function test_process_writes_row_key_lookup_column_and_logs_success() {
		$this->setRules( array( $this->makeRule() ) );
		$sub = $this->makeSubmission(
			array(
				'entry_id' => '7',
				'fields'   => array( 'name' => 'Asha Patil', 'email' => 'asha@example.test' ),
			)
		);
		$this->engine->process( 'cf7', $sub );

		$this->assertSame( array( 'Name', 'Email', '_wpsus_id' ), FakeGoogle::rows()[0] );
		$this->assertSame( array( 'Asha Patil', 'asha@example.test', 'cf7-42-7' ), FakeGoogle::data_rows()[0] );
		$log = $this->lastLog();
		$this->assertSame( 'success', $log->status );
		$this->assertSame( 'Row appended successfully.', $log->message );
		$this->assertSame( '0', (string) $log->queue_id );
		$this->assertSame( 'Sheet1', $log->sheet_name );
		$this->assertSame( self::SID, $log->spreadsheet_id );
		$this->assertNotSame( '', (string) $log->hash );
	}

	public function test_process_same_submission_twice_updates_instead_of_duplicate() {
		$this->setRules( array( $this->makeRule() ) );
		$sub = $this->makeSubmission( array( 'entry_id' => '7' ) );
		$this->engine->process( 'cf7', $sub );
		$sub2 = $sub;
		$sub2['fields']['name'] = 'Asha Updated';
		$this->engine->process( 'cf7', $sub2 );

		$this->assertCount( 1, FakeGoogle::data_rows() );
		$this->assertSame( array( 'Asha Updated', 'asha@example.test', 'cf7-42-7' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 1, FakeGoogle::count( 'append' ) );
		$this->assertSame( 1, FakeGoogle::count( 'update' ) );
		$logs = $this->newLogs();
		$this->assertCount( 2, $logs );
		$this->assertSame( 'Row appended successfully.', $logs[0]->message );
		$this->assertSame( 'Row updated in the sheet (existing row kept, no duplicate).', $logs[1]->message );
	}

	public function test_process_with_blank_lookup_is_append_only_and_adds_no_key_column() {
		$this->setRules( array( $this->makeRule( array( 'lookup_column' => '' ) ) ) );
		$sub = $this->makeSubmission( array( 'entry_id' => '7' ) );
		$this->engine->process( 'cf7', $sub );
		$sub2 = $sub;
		$sub2['fields']['name'] = 'Asha Again';
		$this->engine->process( 'cf7', $sub2 );

		$this->assertSame( array( 'Name', 'Email' ), FakeGoogle::rows()[0] );
		$this->assertCount( 2, FakeGoogle::data_rows() );
		$this->assertSame( 2, FakeGoogle::count( 'append' ) );
		$this->assertSame( 0, FakeGoogle::count( 'update' ) );
		$this->assertCount( 2, $this->newLogs() );
	}

	public function test_process_lookup_header_mapped_by_user_gets_row_key_not_field_value() {
		$this->setRules(
			array(
				$this->makeRule(
					array(
						'mapping' => array(
							array( 'source' => 'name', 'target' => '_WPSUS_ID' ),
							array( 'source' => 'email', 'target' => 'Email' ),
						),
					)
				),
			)
		);
		$this->engine->process( 'cf7', $this->makeSubmission( array( 'entry_id' => '7' ) ) );

		$this->assertSame( array( '_WPSUS_ID', 'Email' ), FakeGoogle::rows()[0] );
		$this->assertSame( array( 'cf7-42-7', 'asha@example.test' ), FakeGoogle::data_rows()[0] );
	}

	public function test_process_uses_placeholder_tab_name_and_auto_creates_it() {
		FakeGoogle::reset( array( 'Other' => array() ) );
		$this->setRules(
			array(
				$this->makeRule(
					array(
						'sheet_name'      => '{form_title} ({form_id})',
						'auto_create_tab' => 1,
					)
				)
			)
		);
		$sub = $this->makeSubmission( array( 'form_title' => 'Admissions', 'form_id' => '42', 'entry_id' => '7' ) );
		$this->engine->process( 'cf7', $sub );

		$this->assertSame( 1, FakeGoogle::count( 'add_sheet' ) );
		$this->assertSame( array( 'Name', 'Email', '_wpsus_id' ), FakeGoogle::rows( 'Admissions (42)' )[0] );
		$this->assertSame( array( 'Asha Patil', 'asha@example.test', 'cf7-42-7' ), FakeGoogle::data_rows( 'Admissions (42)' )[0] );
		$log = $this->lastLog();
		$this->assertSame( 'Admissions (42)', $log->sheet_name );
		$this->assertSame( 'success', $log->status );
	}

	public function test_process_failure_queues_row_logs_retry_schedule_and_sends_one_alert() {
		$this->setMode( 'oauth', array( 'email_alerts' => 1, 'alert_email' => 'ops@example.test', 'oauth_client_id' => 'test-client-id.apps.googleusercontent.com', 'oauth_client_secret' => 'test-secret' ) );
		FakeGoogle::fail( 'append', 500, '{"error":{"message":"Backend down"}}' );
		$this->setRules( array( $this->makeRule() ) );
		$this->fakeMail();

		$this->engine->process( 'cf7', $this->makeSubmission( array( 'entry_id' => '7', 'form_title' => 'Admission Form' ) ) );

		$rows = $this->newQueueRows();
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$payload = json_decode( $row['payload'], true );
		$this->assertSame( 'sync', $payload['op'] );
		$this->assertSame( 'cf7-42-7', $payload['submission']['row_id'] );
		$this->assertSame( 'cf7', $payload['rule']['provider'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '1', (string) $row['attempts'] );
		$this->assertSame( '4', (string) $row['max_attempts'] );
		$this->assertSame( 'Sheet1', $row['sheet_name'] );
		$this->assertStringContainsString( 'Backend down', $row['last_error'] );
		$next = strtotime( $row['next_attempt_at'] . ' UTC' );
		$this->assertEqualsWithDelta( time() + 300, $next, 10 );

		$log = $this->lastLog();
		$this->assertSame( 'failed', $log->status );
		$this->assertSame( (string) $row['id'], (string) $log->queue_id );
		$this->assertStringContainsString( 'Backend down', $log->message );
		$this->assertStringContainsString( 'Retry 1 of 3 is scheduled at', $log->message );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'ops@example.test', $this->mails[0]['to'] );
		$this->assertStringContainsString( 'Sync to Google Sheets failed: Admission Form', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Spreadsheet ID: ' . self::SID, $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Backend down', $this->mails[0]['message'] );
	}

	public function test_lost_reply_then_retry_updates_same_row_instead_of_appending_twice() {
		FakeGoogle::fail( 'append', 500, '{"error":{"message":"Connection reset"}}', true, 1 );
		$this->setRules( array( $this->makeRule() ) );

		$this->engine->process( 'cf7', $this->makeSubmission( array( 'entry_id' => '7' ) ) );
		// The sheet row was written before the failed reply.
		$this->assertCount( 1, FakeGoogle::data_rows() );
		$queue_rows = $this->newQueueRows();
		$this->assertCount( 1, $queue_rows );
		$this->assertSame( 'failed', $this->lastLog()->status );

		// The retry is due after 5 minutes; make it due now and run cron.
		$this->makeDue();
		$tried = WPSUS_Retry_Queue::process_due();

		$this->assertSame( 1, $tried );
		$this->assertCount( 1, FakeGoogle::data_rows() );
		$this->assertSame( array( 'Asha Patil', 'asha@example.test', 'cf7-42-7' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 1, FakeGoogle::count( 'append' ) );
		$this->assertSame( 1, FakeGoogle::count( 'update' ) );

		$row = $this->queueRow( $queue_rows[0]['id'] );
		$this->assertSame( 'done', $row['status'] );
		$this->assertSame( '2', (string) $row['attempts'] );
		$log = $this->lastLog();
		$this->assertSame( 'success', $log->status );
		$this->assertSame( 'Row updated in the sheet instead of appending a duplicate (retry 1 of 3).', $log->message );
	}

	public function test_update_only_and_delete_are_skipped_in_webhook_mode_without_failures() {
		// This is the default lookup_column of rules saved before 1.9.0.
		$rule = $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) );
		unset( $rule['lookup_column'] );
		$this->setRules( array( $rule ) );
		$this->setMode( 'webhook' );
		$this->fakeMail();

		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
				'fields'        => array( '1' => 'Asha' ),
			)
		);
		$this->engine->process_update( 'gravityforms', $sub );
		$this->engine->process_delete( 'gravityforms', $sub );

		$this->assertCount( 0, $this->newLogs(), 'Webhook mode has no row update/delete, so it must not log failures.' );
		$this->assertCount( 0, $this->newQueueRows(), 'Webhook mode must not queue update/delete retries that can never work.' );
		$this->assertCount( 0, $this->mails );
	}

	public function test_update_only_in_api_mode_updates_existing_row_and_never_appends_missing() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id', 'Email' ),
					array( 'Asha', 'gravityforms-7-55', 'old@example.test' ),
				),
			)
		);
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) ) ) );

		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
				'form_title'    => 'Gravity Form',
				'fields'        => array( '1' => 'Asha Edited', '2' => 'new@example.test' ),
				'field_labels'  => array( '1' => 'Name', '2' => 'Email' ),
			)
		);
		$this->engine->process_update( 'gravityforms', $sub );

		$this->assertSame( array( 'Asha Edited', 'gravityforms-7-55', 'new@example.test' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$log = $this->lastLog();
		$this->assertSame( 'success', $log->status );
		$this->assertSame( 'Row updated in the sheet after the entry was edited.', $log->message );

		$missing = $sub;
		$missing['entry_id'] = '56';
		$this->engine->process_update( 'gravityforms', $missing );
		$this->assertCount( 1, FakeGoogle::data_rows() );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$log2 = $this->lastLog();
		$this->assertSame( 'success', $log2->status );
		$this->assertSame( 'No sheet row matched this edited entry. Nothing changed.', $log2->message );
	}

	public function test_delete_in_api_mode_deletes_matching_row_and_missing_row_logs_info() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Asha', 'gravityforms-7-55' ),
					array( 'Bharat', 'gravityforms-7-56' ),
				),
			)
		);
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) ) ) );

		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
				'fields'        => array(),
			)
		);
		$this->engine->process_delete( 'gravityforms', $sub );

		$this->assertSame( array( array( 'Name', '_wpsus_id' ), array( 'Bharat', 'gravityforms-7-56' ) ), FakeGoogle::rows() );
		$log = $this->lastLog();
		$this->assertSame( 'success', $log->status );
		$this->assertSame( 'Row deleted from the sheet after the entry was deleted.', $log->message );

		$missing = $sub;
		$missing['entry_id'] = '99';
		$this->engine->process_delete( 'gravityforms', $missing );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$this->assertSame( 0, FakeGoogle::count( 'update' ) );
		$log2 = $this->lastLog();
		$this->assertSame( 'success', $log2->status );
		$this->assertSame( 'No sheet row matched this deleted entry. Nothing to delete.', $log2->message );
	}

	public function test_update_failure_queues_update_job_and_retry_finishes_it() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Asha', 'gravityforms-7-55' ),
				),
			)
		);
		FakeGoogle::fail( 'update', 500 );
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) ) ) );
		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
				'fields'        => array( 'name' => 'Asha Edited', 'email' => 'new@example.test' ),
			)
		);
		$this->engine->process_update( 'gravityforms', $sub );

		$rows = $this->newQueueRows();
		$this->assertCount( 1, $rows );
		$payload = json_decode( $rows[0]['payload'], true );
		$this->assertSame( 'update', $payload['op'] );
		$log = $this->lastLog();
		$this->assertSame( 'failed', $log->status );
		$this->assertStringStartsWith( 'Row update failed:', $log->message );
		$this->assertStringContainsString( 'Retry 1 of 3 is scheduled at', $log->message );

		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$this->assertSame( array( 'Asha Edited', 'gravityforms-7-55', 'new@example.test' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( array( 'Name', '_wpsus_id', 'Email' ), FakeGoogle::rows()[0] );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$this->assertSame( 2, FakeGoogle::count( 'update' ) );
		$row = $this->queueRow( $rows[0]['id'] );
		$this->assertSame( 'done', $row['status'] );
		$log2 = $this->lastLog();
		$this->assertSame( 'success', $log2->status );
		$this->assertSame( 'Row updated in the sheet (retry 1 of 3).', $log2->message );
	}

	public function test_delete_failure_queues_delete_job_and_retry_finishes_it() {
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Name', '_wpsus_id' ),
					array( 'Asha', 'gravityforms-7-55' ),
					array( 'Bharat', 'gravityforms-7-56' ),
				),
			)
		);
		FakeGoogle::fail( 'delete', 500, '{"error":{"message":"Backend down"}}', false, 1 );
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) ) ) );
		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
				'fields'        => array(),
			)
		);
		$this->engine->process_delete( 'gravityforms', $sub );

		$rows = $this->newQueueRows();
		$this->assertCount( 1, $rows );
		$payload = json_decode( $rows[0]['payload'], true );
		$this->assertSame( 'delete', $payload['op'] );
		$log = $this->lastLog();
		$this->assertSame( 'failed', $log->status );
		$this->assertStringStartsWith( 'Row delete failed:', $log->message );

		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$this->assertSame( array( array( 'Name', '_wpsus_id' ), array( 'Bharat', 'gravityforms-7-56' ) ), FakeGoogle::rows() );
		$this->assertSame( 0, FakeGoogle::count( 'append' ) );
		$this->assertSame( 0, FakeGoogle::count( 'update' ) );
		$row = $this->queueRow( $rows[0]['id'] );
		$this->assertSame( 'done', $row['status'] );
		$log2 = $this->lastLog();
		$this->assertSame( 'success', $log2->status );
		$this->assertSame( 'Row deleted from the sheet (retry 1 of 3).', $log2->message );
	}

	public function test_update_and_delete_skip_rules_with_blank_lookup_column() {
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7', 'lookup_column' => '' ) ) ) );
		$this->fakeMail();
		$sub = $this->makeSubmission(
			array(
				'form_provider' => 'gravityforms',
				'form_id'       => '7',
				'entry_id'      => '55',
			)
		);
		$this->engine->process_update( 'gravityforms', $sub );
		$this->engine->process_delete( 'gravityforms', $sub );
		$this->assertSame( 0, count( FakeGoogle::$requests ) );
		$this->assertCount( 0, $this->newLogs() );
		$this->assertCount( 0, $this->newQueueRows() );
		$this->assertCount( 0, $this->mails );
	}

	public function test_apply_rule_and_apply_delete_validate_rule_state() {
		$sub = $this->makeSubmission();
		$incomplete = $this->engine->apply_rule( $this->makeRule( array( 'spreadsheet_id' => '' ) ), $sub );
		$this->assertSame( 'wpsus_rule_incomplete', $incomplete->get_error_code() );
		$no_sheet = $this->engine->apply_rule( $this->makeRule( array( 'sheet_name' => '' ) ), $sub );
		$this->assertSame( 'wpsus_rule_incomplete', $no_sheet->get_error_code() );

		$this->setMode( 'webhook' );
		$update = $this->engine->apply_rule( $this->makeRule(), $sub, true );
		$this->assertSame( 'wpsus_update_needs_api', $update->get_error_code() );
		$delete = $this->engine->apply_delete( $this->makeRule(), $sub );
		$this->assertSame( 'wpsus_delete_needs_api', $delete->get_error_code() );
		$this->assertSame( 'wpsus_rule_incomplete', $this->engine->apply_delete( $this->makeRule( array( 'sheet_name' => '' ) ), $sub )->get_error_code() );

		$this->connectOAuth();
		$no_lookup = $this->engine->apply_rule( $this->makeRule( array( 'lookup_column' => '' ) ), $sub, true );
		$this->assertSame( 'wpsus_no_lookup', $no_lookup->get_error_code() );
		$no_lookup_delete = $this->engine->apply_delete( $this->makeRule( array( 'lookup_column' => '' ) ), $sub );
		$this->assertSame( 'wpsus_no_lookup', $no_lookup_delete->get_error_code() );
	}

	public function test_webhook_failure_is_queued_and_retry_appends_row() {
		$this->setMode( 'webhook' );
		$state = 0;
		$this->interceptHttp(
			static function ( $pre, $args, $url ) use ( &$state ) {
				if ( false !== $pre ) {
					return $pre;
				}
				$state++;
				if ( 1 === $state ) {
					return array(
						'headers'  => array(),
						'body'     => 'Temporary outage',
						'response' => array( 'code' => 503, 'message' => 'Unavailable' ),
						'cookies'  => array(),
						'filename' => null,
					);
				}
				return array(
					'headers'  => array(),
					'body'     => '{"success":true}',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
		$this->setRules( array( $this->makeRule( array( 'lookup_column' => '' ) ) ) );

		$this->engine->process( 'cf7', $this->makeSubmission() );
		$this->assertCount( 1, $this->newQueueRows() );
		$this->assertSame( 'failed', $this->lastLog()->status );

		$this->makeDue();
		$this->assertSame( 1, WPSUS_Retry_Queue::process_due() );
		$log = $this->lastLog();
		$this->assertSame( 'success', $log->status );
		$this->assertSame( 'Row appended successfully (retry 1 of 3).', $log->message );
		$this->assertSame( 2, $state );
	}
}
