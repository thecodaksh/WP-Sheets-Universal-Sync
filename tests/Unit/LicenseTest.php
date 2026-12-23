<?php
/**
 * Unit tests for the licence wrapper (Free by default, filter ready).
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;
use WPSUS_License;

class LicenseTest extends TestCase {

	/**
	 * Filters added by a test, removed in tearDown.
	 *
	 * @var array
	 */
	private $filters = array();

	public function tearDown(): void {
		$this->clearFilters();
		parent::tearDown();
	}

	/**
	 * Add a filter and remember it for removal.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $args     Accepted args.
	 * @return void
	 */
	private function add( $hook, $callback, $args = 1 ) {
		add_filter( $hook, $callback, 10, $args );
		$this->filters[] = array( $hook, $callback, 10 );
	}

	/**
	 * Remove every filter this test added.
	 *
	 * @return void
	 */
	private function clearFilters() {
		foreach ( $this->filters as $item ) {
			remove_filter( $item[0], $item[1], $item[2] );
		}
		$this->filters = array();
	}

	/**
	 * Replace the licence state filter with one callback.
	 *
	 * @param callable $callback State callback.
	 * @return void
	 */
	private function setState( callable $callback ) {
		$this->clearFilters();
		$this->add( 'wpsus_license_state', $callback );
	}

	public function test_default_state_is_free_and_allows_everything_except_pro_features() {
		$this->assertSame( 'free', WPSUS_License::plan() );
		$this->assertFalse( WPSUS_License::is_pro() );
		$this->assertSame( array(), WPSUS_License::features() );

		$state = WPSUS_License::get_state();
		$this->assertSame( 'free', $state['plan'] );
		$this->assertFalse( $state['is_pro'] );
		$this->assertSame( 0, $state['expires_at'] );
		$this->assertSame( 'free', $state['source'] );

		// Free features and unknown slugs stay allowed: nothing in Free is locked.
		$this->assertTrue( WPSUS_License::can( 'sync' ) );
		$this->assertTrue( WPSUS_License::can( 'webhook' ) );
		$this->assertTrue( WPSUS_License::can( '' ) );

		// Pro features are off without a licence.
		$this->assertTrue( WPSUS_License::is_pro_feature( 'entries_page' ) );
		$this->assertTrue( WPSUS_License::is_pro_feature( 'two_way_sync' ) );
		$this->assertFalse( WPSUS_License::is_pro_feature( 'sync' ) );
		$this->assertFalse( WPSUS_License::can( 'entries_page' ) );
		$this->assertFalse( WPSUS_License::can( 'two_way_sync' ) );
	}

	public function test_plan_filter_enables_pro_and_all_pro_features() {
		$this->setState(
			static function ( $state ) {
				$state['plan']   = 'pro';
				$state['source'] = 'test';
				return $state;
			}
		);

		$this->assertTrue( WPSUS_License::is_pro() );
		$this->assertSame( 'pro', WPSUS_License::plan() );
		$this->assertSame( array(), WPSUS_License::features() );
		foreach ( WPSUS_License::pro_features() as $feature ) {
			$this->assertTrue( WPSUS_License::can( $feature ), $feature );
		}
		$this->assertTrue( WPSUS_License::can( 'sync' ) );
		$this->assertSame( 'test', WPSUS_License::get_state()['source'] );
	}

	public function test_pro_plan_with_feature_list_only_allows_listed_features() {
		$this->setState(
			static function () {
				return array(
					'plan'     => 'pro',
					'features' => array( 'two_way_sync', 'not_a_real_feature', array( 'bad' ), '  entries_page  ' ),
				);
			}
		);

		$this->assertTrue( WPSUS_License::is_pro() );
		$this->assertSame( array( 'two_way_sync', 'entries_page' ), WPSUS_License::features() );
		$this->assertTrue( WPSUS_License::can( 'two_way_sync' ) );
		$this->assertTrue( WPSUS_License::can( 'entries_page' ) );
		$this->assertFalse( WPSUS_License::can( 'woocommerce_sync' ) );
		$this->assertTrue( WPSUS_License::can( 'sync' ) );
	}

	public function test_agency_plan_is_pro_and_is_pro_false_keeps_free() {
		$this->setState(
			static function () {
				return array(
					'plan'   => 'agency',
					'is_pro' => true,
				);
			}
		);
		$this->assertSame( 'agency', WPSUS_License::plan() );
		$this->assertTrue( WPSUS_License::is_pro() );
		$this->assertTrue( WPSUS_License::can( 'entries_page' ) );

		$this->setState(
			static function () {
				return array(
					'plan'   => 'pro',
					'is_pro' => false,
				);
			}
		);
		$this->assertSame( 'free', WPSUS_License::plan() );
		$this->assertFalse( WPSUS_License::is_pro() );
		$this->assertFalse( WPSUS_License::can( 'entries_page' ) );
	}

	public function test_unknown_plan_and_bad_filter_values_fall_back_to_free() {
		$callbacks = array(
			static function () {
				return array( 'plan' => 'enterprise' );
			},
			static function () {
				return 'not-an-array';
			},
			static function () {
				return array(
					'plan'       => array( 'pro' ),
					'is_pro'     => '1',
					'features'   => 'two_way_sync',
					'expires_at' => 'soon',
					'source'     => array( 'x' ),
				);
			},
		);

		foreach ( $callbacks as $callback ) {
			$this->setState( $callback );
			$this->assertSame( 'free', WPSUS_License::plan() );
			$this->assertFalse( WPSUS_License::is_pro() );
			$this->assertSame( array(), WPSUS_License::features() );
			$this->assertSame( 0, WPSUS_License::get_state()['expires_at'] );
			$this->assertFalse( WPSUS_License::can( 'entries_page' ) );
		}
	}

	public function test_expired_licence_falls_back_to_free() {
		$expiry = time() - 60;
		$this->setState(
			static function () use ( $expiry ) {
				return array(
					'plan'       => 'pro',
					'expires_at' => $expiry,
				);
			}
		);

		$state = WPSUS_License::get_state();
		$this->assertSame( 'free', $state['plan'] );
		$this->assertFalse( $state['is_pro'] );
		$this->assertSame( $expiry, $state['expires_at'] );
		$this->assertSame( array(), $state['features'] );
		$this->assertFalse( WPSUS_License::can( 'entries_page' ) );
		$this->assertTrue( WPSUS_License::can( 'sync' ) );
	}

	public function test_future_expiry_stays_pro_and_hides_features_when_free() {
		$this->setState(
			static function () {
				return array(
					'plan'       => 'pro',
					'expires_at' => time() + 3600,
					'features'   => array( 'log_export' ),
				);
			}
		);
		$this->assertTrue( WPSUS_License::is_pro() );
		$this->assertSame( array( 'log_export' ), WPSUS_License::features() );
		$this->assertTrue( WPSUS_License::can( 'log_export' ) );
		$this->assertFalse( WPSUS_License::can( 'entries_page' ) );

		// Features are dropped when the plan is not active.
		$this->setState(
			static function () {
				return array(
					'plan'     => 'free',
					'is_pro'   => true,
					'features' => array( 'log_export' ),
				);
			}
		);
		$this->assertFalse( WPSUS_License::is_pro() );
		$this->assertSame( array(), WPSUS_License::features() );
		$this->assertFalse( WPSUS_License::can( 'log_export' ) );
	}

	public function test_pro_features_filter_adds_a_feature_slug() {
		$this->add(
			'wpsus_license_pro_features',
			static function ( $features ) {
				$features[] = 'custom_pro_tool';
				$features[] = 'custom_pro_tool';
				$features[] = array( 'bad' );
				return $features;
			}
		);

		$this->assertTrue( WPSUS_License::is_pro_feature( 'custom_pro_tool' ) );
		$features = WPSUS_License::pro_features();
		$this->assertSame( 1, count( array_keys( $features, 'custom_pro_tool', true ) ) );
		$this->assertFalse( WPSUS_License::can( 'custom_pro_tool' ) );

		$this->add(
			'wpsus_license_state',
			static function ( $state ) {
				$state['plan'] = 'pro';
				return $state;
			}
		);
		$this->assertTrue( WPSUS_License::can( 'custom_pro_tool' ) );
	}

	public function test_pro_features_filter_bad_value_keeps_default_list() {
		$this->add(
			'wpsus_license_pro_features',
			static function () {
				return 'not-an-array';
			}
		);
		$this->assertSame( WPSUS_License::default_pro_features(), WPSUS_License::pro_features() );
	}

	public function test_can_filter_can_override_one_feature_and_receives_clean_args() {
		$seen = array();
		$this->add(
			'wpsus_license_can',
			static function ( $allowed, $feature, $state ) use ( &$seen ) {
				$seen[] = array( $allowed, $feature, $state['plan'] );
				return 'entries_page' === $feature ? true : $allowed;
			},
			3
		);

		// Unknown slug after cleaning is not a Pro feature, so it stays allowed.
		$this->assertTrue( WPSUS_License::can( '<b>entries_page</b>' ) );
		$this->assertFalse( WPSUS_License::can( 'woocommerce_sync' ) );
		$this->assertSame(
			array(
				array( true, 'bentries_pageb', 'free' ),
				array( false, 'woocommerce_sync', 'free' ),
			),
			$seen
		);
	}
}
