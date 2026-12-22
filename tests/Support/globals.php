<?php
/**
 * Fake third-party classes used by provider hook tests.
 *
 * Only defined when the real form plugin is not active.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	if ( ! class_exists( 'GFAPI' ) ) {
		class GFAPI {
			public static $forms   = array();
			public static $entries = array();

			public static function get_forms( $args = array() ) {
				return array_values( self::$forms );
			}

			public static function get_form( $id ) {
				$id = (int) $id;
				return isset( self::$forms[ $id ] ) ? self::$forms[ $id ] : false;
			}

			public static function get_entry( $id ) {
				$id = (int) $id;
				if ( ! isset( self::$entries[ $id ] ) ) {
					return new WP_Error( 'not_found', 'Entry not found' );
				}
				return self::$entries[ $id ];
			}
		}
	}

	if ( ! class_exists( 'WPCF7_Submission' ) ) {
		class WPCF7_Submission {
			public static $instance = null;
			public $posted_data     = array();

			public static function get_instance() {
				return self::$instance;
			}

			public function get_posted_data() {
				return $this->posted_data;
			}
		}
	}

	if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
		class WPCF7_ContactForm {
			public static $instances = array();
			public $id              = 0;
			public $title           = '';
			public $tags            = array();

			public static function get_instance( $id ) {
				$id = (int) $id;
				return isset( self::$instances[ $id ] ) ? self::$instances[ $id ] : null;
			}

			public function scan_form_tags() {
				return $this->tags;
			}

			public function id() {
				return $this->id;
			}

			public function title() {
				return $this->title;
			}
		}
	}

	if ( ! class_exists( 'GFForms' ) ) {
		class GFForms {
		}
	}
}
