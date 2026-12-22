<?php
/**
 * Unit tests for retry queue constants and schedule math.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_Retry_Queue;

class RetryQueueUnitTest extends TestCase {

	public function test_backoff_matches_5_minutes_30_minutes_2_hours() {
		$this->assertSame( 300, WPSUS_Retry_Queue::backoff( 1 ) );
		$this->assertSame( 1800, WPSUS_Retry_Queue::backoff( 2 ) );
		$this->assertSame( 7200, WPSUS_Retry_Queue::backoff( 3 ) );
	}

	public function test_backoff_clamps_unknown_attempts_to_max_wait() {
		$this->assertSame( 7200, WPSUS_Retry_Queue::backoff( 0 ) );
		$this->assertSame( 7200, WPSUS_Retry_Queue::backoff( 4 ) );
		$this->assertSame( 7200, WPSUS_Retry_Queue::backoff( -5 ) );
		$this->assertSame( 7200, WPSUS_Retry_Queue::backoff( 'abc' ) );
	}

	public function test_queue_constants_match_documented_limits() {
		$this->assertSame( 4, WPSUS_Retry_Queue::MAX_ATTEMPTS );
		$this->assertSame( 2000, WPSUS_Retry_Queue::MAX_ROWS );
		$this->assertSame( 20, WPSUS_Retry_Queue::BATCH );
		$this->assertSame( 'wpsus_retry_event', WPSUS_Retry_Queue::CRON_HOOK );
	}

	public function test_add_schedule_registers_five_minute_interval() {
		$schedules = WPSUS_Retry_Queue::add_schedule( array( 'hourly' => array( 'interval' => 3600 ) ) );
		$this->assertArrayHasKey( 'hourly', $schedules );
		$this->assertArrayHasKey( WPSUS_Retry_Queue::CRON_SCHEDULE, $schedules );
		$this->assertSame( 300, $schedules[ WPSUS_Retry_Queue::CRON_SCHEDULE ]['interval'] );
		$this->assertNotEmpty( $schedules[ WPSUS_Retry_Queue::CRON_SCHEDULE ]['display'] );
	}

	public function test_add_schedule_does_not_overwrite_existing_entry() {
		$existing  = array( WPSUS_Retry_Queue::CRON_SCHEDULE => array( 'interval' => 999, 'display' => 'Custom' ) );
		$schedules = WPSUS_Retry_Queue::add_schedule( $existing );
		$this->assertSame( 999, $schedules[ WPSUS_Retry_Queue::CRON_SCHEDULE ]['interval'] );
	}

	public function test_table_name_uses_site_prefix() {
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'wpsus_queue', WPSUS_Retry_Queue::table_name() );
	}

	public function test_cron_event_is_scheduled_on_the_local_site() {
		$this->assertNotFalse( wp_next_scheduled( WPSUS_Retry_Queue::CRON_HOOK ) );
	}
}
