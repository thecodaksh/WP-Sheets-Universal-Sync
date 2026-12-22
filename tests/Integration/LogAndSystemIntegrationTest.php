<?php
/**
 * Integration tests for signed sync logs and system error listeners.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_Sync_Log;
use WPSUS_System_Log;

class LogAndSystemIntegrationTest extends TestCase {

	private $old_remote_addr = null;

	public function setUp(): void {
		parent::setUp();
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$this->old_remote_addr = $_SERVER['REMOTE_ADDR'];
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		if ( ! has_action( 'wp_mail_failed', array( WPSUS_System_Log::class, 'on_mail_failed' ) ) ) {
			WPSUS_System_Log::init();
		}
		$this->clear_throttles( '203.0.113.10' );
	}

	public function tearDown(): void {
		if ( null === $this->old_remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->old_remote_addr;
		}
		parent::tearDown();
	}

	private function clear_throttles( $ip ) {
		delete_transient( 'wpsus_login_fail_t_' . md5( $ip ) );
		foreach ( array( 'smtp|smtp', 'security|wordpress', 'forms|cf7', 'forms|elementor', 'forms|wpforms', 'forms|gravityforms', 'plugin|myprovider', 'plugin|' ) as $pair ) {
			delete_transient( 'wpsus_syslog_t_' . md5( $pair . '|' . $ip ) );
		}
	}

	private function useIp( $ip ) {
		$_SERVER['REMOTE_ADDR'] = $ip;
		$this->clear_throttles( $ip );
	}

	private function count_new_logs() {
		return count( $this->newLogs() );
	}

	/* ---------------------------------------------------------------------
	 * Sync log storage and signing
	 * ----------------------------------------------------------------- */

	public function test_add_stores_clean_signed_row_with_defaults_and_length_limits() {
		WPSUS_Sync_Log::add( array() );
		$row = $this->lastLog();
		$this->assertSame( 'sheets', $row->source );
		$this->assertSame( '', $row->form_provider );
		$this->assertSame( '', $row->message );
		$this->assertSame( 'failed', $row->status );
		$this->assertSame( '0', (string) $row->queue_id );
		$this->assertSame( 64, strlen( $row->hash ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $row->hash );
		$this->assertNotSame( '', $row->created_at );

		WPSUS_Sync_Log::add(
			array(
				'source'         => 'Not A Real Source!',
				'form_provider'  => 'CF7 Provider!!',
				'form_id'        => str_repeat( '9', 130 ),
				'form_title'     => str_repeat( 'T', 300 ),
				'spreadsheet_id' => str_repeat( 'S', 300 ),
				'sheet_name'     => str_repeat( 'H', 300 ),
				'status'         => 'unknown',
				'message'        => '  <b>Hello</b> ' . str_repeat( 'M', 2100 ),
				'queue_id'       => '7',
			)
		);
		$row2 = $this->lastLog();
		$this->assertSame( 'plugin', $row2->source, 'Unknown sources become plugin.' );
		$this->assertSame( 'cf7provider', $row2->form_provider );
		$this->assertSame( 100, strlen( $row2->form_id ) );
		$this->assertSame( 255, strlen( $row2->form_title ) );
		$this->assertSame( 255, strlen( $row2->spreadsheet_id ) );
		$this->assertSame( 255, strlen( $row2->sheet_name ) );
		$this->assertSame( 'failed', $row2->status );
		$this->assertStringStartsWith( 'Hello MMMM', $row2->message );
		$this->assertSame( 2000, strlen( $row2->message ) );
		$this->assertSame( '7', (string) $row2->queue_id );
		$this->assertNotSame( $row->hash, $row2->hash );

		WPSUS_Sync_Log::add( array( 'source' => 'google', 'status' => 'success', 'message' => 'OAuth ok' ) );
		$row3 = $this->lastLog();
		$this->assertSame( 'google', $row3->source );
		$this->assertSame( 'success', $row3->status );
	}

	public function test_verify_logs_detects_tampering_of_any_signed_field() {
		$id = 0;
		WPSUS_Sync_Log::add(
			array(
				'source'         => 'test',
				'form_provider'  => 'cf7',
				'form_id'        => '42',
				'form_title'     => 'Signed row',
				'spreadsheet_id' => self::SID,
				'sheet_name'     => 'Sheet1',
				'status'         => 'success',
				'message'        => 'Original message',
			)
		);
		$row = $this->lastLog();
		$id  = (int) $row->id;

		$result = WPSUS_Sync_Log::verify_logs( 5000 );
		$this->assertSame( 0, $result['invalid'] );
		$this->assertSame( array(), $result['invalid_ids'] );
		$this->assertGreaterThanOrEqual( $result['total'], $result['valid'] );

		// Limit checks only the newest row.
		$limited = WPSUS_Sync_Log::verify_logs( 1 );
		$this->assertSame( 1, $limited['total'] );
		$this->assertSame( 1, $limited['valid'] );
		$this->assertSame( 0, $limited['invalid'] );

		$original = $row->message;
		$this->wpdb->update( $this->log_table, array( 'message' => 'Tampered message' ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		$tampered = WPSUS_Sync_Log::verify_logs( 1 );
		$this->assertSame( 1, $tampered['total'] );
		$this->assertSame( 0, $tampered['valid'] );
		$this->assertSame( 1, $tampered['invalid'] );
		$this->assertSame( array( $id ), $tampered['invalid_ids'] );

		// Put the old message back: the stored signature becomes valid again.
		$this->wpdb->update( $this->log_table, array( 'message' => $original ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		$this->assertSame( 0, WPSUS_Sync_Log::verify_logs( 1 )['invalid'] );

		// Changing the status also breaks the signature.
		$this->wpdb->update( $this->log_table, array( 'status' => 'failed' ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		$this->assertSame( array( $id ), WPSUS_Sync_Log::verify_logs( 1 )['invalid_ids'] );

		// Changing the queue ID also breaks the signature.
		$this->wpdb->update( $this->log_table, array( 'status' => 'success' ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		$this->wpdb->update( $this->log_table, array( 'queue_id' => 99 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
		$this->assertSame( array( $id ), WPSUS_Sync_Log::verify_logs( 1 )['invalid_ids'] );
	}

	public function test_security_logs_are_throttled_for_repeated_events() {
		$entry = array(
			'source'        => 'security',
			'form_provider' => 'wordpress',
			'form_title'    => 'Login failed',
			'status'        => 'failed',
			'message'       => 'Failed login for "admin".',
		);
		WPSUS_Sync_Log::add( $entry );
		WPSUS_Sync_Log::add( $entry );
		$this->assertSame( 1, $this->count_new_logs(), 'Same security event is logged once per minute.' );

		WPSUS_Sync_Log::add( array_merge( $entry, array( 'message' => 'Failed login for "editor".' ) ) );
		$this->assertSame( 2, $this->count_new_logs() );
	}

	public function test_search_filters_and_pagination_are_safe_and_accurate() {
		$token = 'WpsusFilterToken';
		WPSUS_Sync_Log::add( array( 'source' => 'forms', 'form_title' => 'TokTitleA', 'form_id' => 'TokIdB', 'form_provider' => 'myprov', 'sheet_name' => 'TokSheetD', 'spreadsheet_id' => 'TokSheetID', 'message' => 'Hit ' . $token, 'status' => 'success' ) );
		WPSUS_Sync_Log::add( array( 'source' => 'test', 'message' => 'Hit ' . $token, 'status' => 'failed' ) );
		WPSUS_Sync_Log::add( array( 'source' => 'forms', 'message' => 'Discount 50%_off now', 'status' => 'failed' ) );
		WPSUS_Sync_Log::add( array( 'source' => 'forms', 'message' => 'Discount 50Xoff now', 'status' => 'failed' ) );

		foreach ( array( 'TokTitleA', 'TokIdB', 'myprov', 'TokSheetD', 'TokSheetID' ) as $column_token ) {
			$this->assertSame( 1, WPSUS_Sync_Log::count_logs( '', '', $column_token ), 'Search must match ' . $column_token );
		}
		$this->assertSame( 2, WPSUS_Sync_Log::count_logs( '', '', $token ), 'Two rows contain the shared token.' );
		$this->assertSame( 1, WPSUS_Sync_Log::count_logs( 'forms', '', $token ) );
		$this->assertSame( 1, WPSUS_Sync_Log::count_logs( 'test', '', $token ) );
		$this->assertSame( 0, WPSUS_Sync_Log::count_logs( 'sheets', '', $token ) );
		$this->assertSame( 0, WPSUS_Sync_Log::count_logs( 'forms', 'failed', $token ) );
		$this->assertSame( 1, WPSUS_Sync_Log::count_logs( 'forms', 'success', $token ) );
		$this->assertSame( 1, WPSUS_Sync_Log::count_logs( 'forms', '', $token ), 'Unknown status filter is ignored.' );
		$this->assertSame( 1, WPSUS_Sync_Log::count_logs( 'forms', 'bogus', $token ) );
		$this->assertSame( 1, WPSUS_Sync_Log::count_logs( '', '', '50%_off' ), 'LIKE wildcards in search are escaped.' );
		$this->assertSame( 0, WPSUS_Sync_Log::count_logs( '', '', '50%Xoff' ) );
		$this->assertSame( 0, WPSUS_Sync_Log::count_logs( '', '', "' OR 1=1 --" ) );

		$rows = WPSUS_Sync_Log::get_logs( 2, '', '', $token );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'test', $rows[0]->source, 'Newest row comes first.' );
		$page2 = WPSUS_Sync_Log::get_logs( 2, '', '', $token, 2 );
		$this->assertCount( 0, $page2 );
		$this->assertCount( 1, WPSUS_Sync_Log::get_logs( 2, 'test', '', $token ) );

		for ( $i = 1; $i <= 3; $i++ ) {
			WPSUS_Sync_Log::add( array( 'source' => 'test', 'message' => 'PageToken123 row ' . $i, 'status' => 'success' ) );
		}
		$first  = WPSUS_Sync_Log::get_logs( 2, '', '', 'PageToken123' );
		$second = WPSUS_Sync_Log::get_logs( 2, '', '', 'PageToken123', 2 );
		$third  = WPSUS_Sync_Log::get_logs( 2, '', '', 'PageToken123', 4 );
		$this->assertSame( array( 'PageToken123 row 3', 'PageToken123 row 2' ), wp_list_pluck( $first, 'message' ) );
		$this->assertSame( array( 'PageToken123 row 1' ), wp_list_pluck( $second, 'message' ) );
		$this->assertSame( array(), $third );
		$this->assertCount( 1, WPSUS_Sync_Log::get_logs( 0, '', '', 'PageToken123', -5 ), 'Limit and offset are clamped.' );
	}

	public function test_counts_by_source_and_summary_include_new_rows() {
		$labels = WPSUS_Sync_Log::get_source_labels();
		$by     = WPSUS_Sync_Log::count_by_source();
		$this->assertSame( array_keys( $labels ), array_keys( $by ) );
		foreach ( $by as $count ) {
			$this->assertIsInt( $count );
		}
		$before_summary = WPSUS_Sync_Log::get_summary_counts();
		$this->assertSame( $before_summary['success'] + $before_summary['failed'], $before_summary['total'] );

		$before_test = $by['test'];
		WPSUS_Sync_Log::add( array( 'source' => 'test', 'status' => 'success', 'message' => 'Summary plus one' ) );
		WPSUS_Sync_Log::add( array( 'source' => 'test', 'status' => 'failed', 'message' => 'Summary plus two' ) );

		$after_by = WPSUS_Sync_Log::count_by_source();
		$this->assertSame( $before_test + 2, $after_by['test'] );
		$after_summary = WPSUS_Sync_Log::get_summary_counts();
		$this->assertSame( $before_summary['success'] + 1, $after_summary['success'] );
		$this->assertSame( $before_summary['failed'] + 1, $after_summary['failed'] );
		$this->assertSame( $before_summary['total'] + 2, $after_summary['total'] );

		$this->assertSame( 'Google Sheets', WPSUS_Sync_Log::source_label( 'sheets' ) );
		$this->assertSame( $labels['plugin'], WPSUS_Sync_Log::source_label( 'does-not-exist' ) );
	}

	public function test_clear_logs_removes_all_rows_and_database_is_restored() {
		$backup = $this->wpdb->get_results( "SELECT * FROM {$this->log_table} ORDER BY id ASC", ARRAY_A );
		$this->assertNotEmpty( $backup );
		try {
			WPSUS_Sync_Log::clear_logs();
			$this->assertSame( 0, WPSUS_Sync_Log::count_logs() );
			$this->assertSame( array(), WPSUS_Sync_Log::get_logs() );
		} finally {
			foreach ( $backup as $row ) {
				$this->wpdb->insert( $this->log_table, $row );
			}
		}
		$this->assertSame( count( $backup ), WPSUS_Sync_Log::count_logs() );
		$verify = WPSUS_Sync_Log::verify_logs( 5000 );
		$this->assertSame( array(), $verify['invalid_ids'], 'Restored log signatures must still verify.' );
	}

	/* ---------------------------------------------------------------------
	 * System log listeners
	 * ----------------------------------------------------------------- */

	public function test_mail_failed_listener_logs_details_and_throttles_per_ip() {
		do_action( 'wp_mail_failed', new \WP_Error( 'smtp_error', 'SMTP connect failed' ) );
		$log = $this->lastLog();
		$this->assertSame( 'smtp', $log->source );
		$this->assertSame( 'smtp', $log->form_provider );
		$this->assertSame( 'Email delivery failed', $log->form_title );
		$this->assertSame( '[smtp_error] SMTP connect failed', $log->message );
		$this->assertSame( 'failed', $log->status );

		// Second mail error from the same IP in one minute is dropped.
		do_action( 'wp_mail_failed', new \WP_Error( 'smtp_error', 'Second error' ) );
		$this->assertSame( 1, $this->count_new_logs() );

		// A different IP is logged.
		$this->useIp( '203.0.113.11' );
		do_action( 'wp_mail_failed', new \WP_Error( 'mail_failed', 'Second message' ) );
		$this->assertSame( 2, $this->count_new_logs() );
		$this->assertSame( '[mail_failed] Second message', $this->lastLog()->message );

		do_action( 'wp_mail_failed', 'not an error object' );
		$this->assertSame( 2, $this->count_new_logs() );
	}

	public function test_login_failed_listener_throttles_per_ip_and_handles_empty_values() {
		do_action( 'wp_login_failed', 'admin' );
		$log = $this->lastLog();
		$this->assertSame( 'security', $log->source );
		$this->assertSame( 'wordpress', $log->form_provider );
		$this->assertSame( 'Login failed', $log->form_title );
		$this->assertSame( 'Failed login for "admin" from IP 203.0.113.10.', $log->message );

		do_action( 'wp_login_failed', 'editor' );
		$this->assertSame( 1, $this->count_new_logs(), 'Same IP is logged once per minute.' );

		$this->useIp( '203.0.113.12' );
		do_action( 'wp_login_failed', '' );
		$this->assertSame( 2, $this->count_new_logs() );
		$this->assertSame( 'Failed login for "(empty)" from IP 203.0.113.12.', $this->lastLog()->message );

		// No IP address at all.
		unset( $_SERVER['REMOTE_ADDR'] );
		delete_transient( 'wpsus_login_fail_t_' . md5( '' ) );
		delete_transient( 'wpsus_syslog_t_' . md5( 'security|wordpress|' ) );
		do_action( 'wp_login_failed', '<b>bad</b> user' );
		$this->assertSame( 3, $this->count_new_logs() );
		$this->assertSame( 'Failed login for "bad user".', $this->lastLog()->message );
	}

	public function test_cf7_submit_listener_logs_validation_failures_and_skips_mail_sent() {
		$this->assertNotFalse( has_action( 'wpcf7_submit', array( WPSUS_System_Log::class, 'on_cf7_submit' ) ) );
		$form = new class() {
			public function id() {
				return 12;
			}
			public function title() {
				return 'Contact form';
			}
		};

		WPSUS_System_Log::on_cf7_submit( $form, array( 'status' => 'mail_sent' ) );
		WPSUS_System_Log::on_cf7_submit( $form, array( 'status' => '' ) );
		WPSUS_System_Log::on_cf7_submit( $form, 'bad result' );
		WPSUS_System_Log::on_cf7_submit( $form, array( 'status' => 'validation_failed' ) );
		$this->assertSame( 1, $this->count_new_logs() );
		$log = $this->lastLog();
		$this->assertSame( 'forms', $log->source );
		$this->assertSame( 'cf7', $log->form_provider );
		$this->assertSame( 'Contact form (#12)', $log->form_title );
		$this->assertSame( 'Contact Form 7 did not send the form. Status: validation_failed.', $log->message );

		$this->useIp( '203.0.113.13' );
		$invalid = array(
			'your-name' => array( 'reason' => 'Please fill <b>this</b> field' ),
			'email'     => array(),
		);
		for ( $i = 1; $i <= 12; $i++ ) {
			$invalid[ 'f' . $i ] = array( 'reason' => 'bad ' . $i );
		}
		WPSUS_System_Log::on_cf7_submit(
			new class() {},
			array(
				'status'         => 'spam',
				'invalid_fields' => $invalid,
			)
		);
		$log = $this->lastLog();
		$this->assertSame( 'Contact Form 7', $log->form_title );
		$this->assertStringContainsString( 'your-name: Please fill this field; email: invalid value', $log->message );
		$this->assertStringContainsString( 'f8: bad 8', $log->message );
		$this->assertStringNotContainsString( 'f9: bad 9', $log->message, 'Only the first 10 field details are logged.' );
	}

	public function test_cf7_mail_failed_listener_logs_title_fallback() {
		$form = new class() {
			public function title() {
				return 'Mail Form';
			}
		};
		do_action( 'wpcf7_mail_failed', $form );
		$this->assertSame( 'Contact Form 7 could not send the email. Check the Email / SMTP log entry for the mail error.', $this->lastLog()->message );
		$this->assertSame( 'Mail Form', $this->lastLog()->form_title );
		$this->assertSame( 'forms', $this->lastLog()->source );
		$this->assertSame( 'cf7', $this->lastLog()->form_provider );

		$this->useIp( '203.0.113.14' );
		do_action( 'wpcf7_mail_failed', new class() {} );
		$this->assertSame( 'Contact Form 7', $this->lastLog()->form_title );
	}

	public function test_elementor_validation_listener_reads_errors_and_form_name() {
		$this->useIp( '203.0.113.15' );
		$record = new class() {
			public function get_form_settings( $key ) {
				return 'form_name' === $key ? 'Elementor Contact' : '';
			}
		};
		$handler = new class() {
			public $errors = array( 'email' => 'Email is required' );
		};
		do_action( 'elementor_pro/forms/validation', $record, $handler );
		$log = $this->lastLog();
		$this->assertSame( 'forms', $log->source );
		$this->assertSame( 'elementor', $log->form_provider );
		$this->assertSame( 'Elementor Contact', $log->form_title );
		$this->assertSame( 'Elementor form validation failed: {"email":"Email is required"}', $log->message );

		// Handler without errors does nothing.
		$this->useIp( '203.0.113.16' );
		do_action( 'elementor_pro/forms/validation', $record, new class() {
			public function get_errors() {
				return array();
			}
		} );
		$this->assertSame( 1, $this->count_new_logs() );

		// get_errors() takes priority; missing record settings gives the default title.
		$handler2 = new class() {
			public $errors = array( 'ignored' => 'property' );
			public function get_errors() {
				return array( 'phone' => 'Bad phone' );
			}
		};
		do_action( 'elementor_pro/forms/validation', new class() {}, $handler2 );
		$log2 = $this->lastLog();
		$this->assertSame( 'Elementor Form', $log2->form_title );
		$this->assertSame( 'Elementor form validation failed: {"phone":"Bad phone"}', $log2->message );
	}

	public function test_wpforms_errors_listener_formats_messages_and_ignores_empty_errors() {
		do_action( 'wpforms_process_errors', array(), array( 'settings' => array( 'form_title' => 'Empty' ) ) );
		do_action( 'wpforms_process_errors', array( '1' => array( '' ) ), array() );
		do_action( 'wpforms_process_errors', 'not an array', array() );
		$this->assertSame( 0, $this->count_new_logs() );

		$errors = array(
			'1' => array( 'Name is required', '<b>Fix it</b>' ),
			'2' => 'Email is invalid',
			'3' => array( '' ),
			'4' => array( '   ' ),
		);
		for ( $i = 5; $i <= 16; $i++ ) {
			$errors[ $i ] = 'Problem ' . $i;
		}
		do_action( 'wpforms_process_errors', $errors, array( 'settings' => array( 'form_title' => 'Admission' ) ) );
		$log = $this->lastLog();
		$this->assertSame( 'forms', $log->source );
		$this->assertSame( 'wpforms', $log->form_provider );
		$this->assertSame( 'Admission', $log->form_title );
		$this->assertStringStartsWith( 'WPForms validation failed: 1: Name is required Fix it; 2: Email is invalid', $log->message );
		$this->assertStringContainsString( '12: Problem 12', $log->message );
		$this->assertStringNotContainsString( '13: Problem 13', $log->message );

		$this->useIp( '203.0.113.17' );
		do_action( 'wpforms_process_errors', array( '1' => 'Bad value' ), array() );
		$this->assertSame( 'WPForms', $this->lastLog()->form_title );
		$this->assertSame( 'WPForms validation failed: 1: Bad value', $this->lastLog()->message );
	}

	public function test_gravity_validation_filter_logs_failure_and_returns_result_unchanged() {
		$valid = array( 'is_valid' => true, 'form' => array( 'title' => 'Admission' ) );
		$out   = apply_filters( 'gform_validation', $valid );
		$this->assertSame( $valid, $out );
		$this->assertSame( 0, $this->count_new_logs() );

		$invalid = array(
			'is_valid'     => false,
			'form'         => array( 'title' => 'Admission Form' ),
			'field_errors' => array(
				'1' => array( 'message' => 'Name is required' ),
				'2' => array(),
			),
		);
		$out = apply_filters( 'gform_validation', $invalid );
		$this->assertSame( $invalid, $out, 'The filter must not change the validation result.' );
		$log = $this->lastLog();
		$this->assertSame( 'forms', $log->source );
		$this->assertSame( 'gravityforms', $log->form_provider );
		$this->assertSame( 'Admission Form', $log->form_title );
		$this->assertSame( 'Gravity Forms validation failed. field 1: Name is required; field 2: invalid value', $log->message );

		$this->useIp( '203.0.113.18' );
		$out = apply_filters( 'gform_validation', array( 'is_valid' => false ) );
		$this->assertSame( array( 'is_valid' => false ), $out );
		$this->assertSame( 'Gravity Forms', $this->lastLog()->form_title );
		$this->assertSame( 'Gravity Forms validation failed.', $this->lastLog()->message );

		$this->assertSame( 'not an array', apply_filters( 'gform_validation', 'not an array' ) );
	}

	public function test_external_system_error_action_sanitizes_and_truncates() {
		do_action( 'wpsus_log_system_error', 'External <b>problem</b>', 'Plugin!', 'My Provider!', 'Custom title' );
		$log = $this->lastLog();
		$this->assertSame( 'plugin', $log->source );
		$this->assertSame( 'myprovider', $log->form_provider );
		$this->assertSame( 'Custom title', $log->form_title );
		$this->assertSame( 'External problem', $log->message );

		$this->useIp( '203.0.113.19' );
		do_action( 'wpsus_log_system_error', 'No extras' );
		$log = $this->lastLog();
		$this->assertSame( 'plugin', $log->source );
		$this->assertSame( '', $log->form_provider );
		$this->assertSame( 'External error', $log->form_title );
		$this->assertSame( 'No extras', $log->message );

		$this->useIp( '203.0.113.20' );
		do_action( 'wpsus_log_system_error', '<b>  </b>', 'plugin', 'myprovider', '' );
		$this->assertSame( 'Unknown error.', $this->lastLog()->message );

		$this->useIp( '203.0.113.21' );
		do_action( 'wpsus_log_system_error', str_repeat( 'L', 2500 ), 'plugin', 'myprovider', '' );
		$this->assertSame( 1900, strlen( $this->lastLog()->message ) );
	}

	public function test_system_log_throttle_is_per_source_provider_and_ip() {
		WPSUS_System_Log::log_external( 'First error', 'plugin', 'myprovider', 'Title' );
		WPSUS_System_Log::log_external( 'Second error same minute', 'plugin', 'myprovider', 'Title' );
		$this->assertSame( 1, $this->count_new_logs() );

		WPSUS_System_Log::log_external( 'Different provider', 'plugin', 'otherprovider', 'Title' );
		$this->assertSame( 2, $this->count_new_logs() );

		$this->useIp( '203.0.113.22' );
		WPSUS_System_Log::log_external( 'Different IP', 'plugin', 'myprovider', 'Title' );
		$this->assertSame( 3, $this->count_new_logs() );

		delete_transient( 'wpsus_syslog_t_' . md5( 'plugin|myprovider|203.0.113.22' ) );
		WPSUS_System_Log::log_external( 'After throttle window', 'plugin', 'myprovider', 'Title' );
		$this->assertSame( 4, $this->count_new_logs() );
	}
}
