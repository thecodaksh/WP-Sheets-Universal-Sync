<?php
/**
 * Unit tests for the shared provider helpers.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Unit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\TestCase;

class ProviderBaseTest extends TestCase {

	/**
	 * Provider test double that exposes protected helpers.
	 *
	 * @var object
	 */
	private $provider;

	public function setUp(): void {
		parent::setUp();
		$this->provider = new class() extends \WPSUS_Abstract_Provider {
			public function get_slug() {
				return 'testprovider';
			}
			public function get_label() {
				return 'Test Provider';
			}
			public function is_available() {
				return true;
			}
			public function register_hooks( $manager ) {}

			public function do_normalize( $form_id, $form_title, $fields, $page_url = '', $labels = array(), $entry_id = '' ) {
				return $this->normalize( $form_id, $form_title, $fields, $page_url, $labels, $entry_id );
			}
			public function do_stringify( $value ) {
				return $this->stringify_value( $value );
			}
			public function do_clean_fields( array $fields ) {
				return $this->clean_field_list( $fields );
			}
			public function do_current_page_url() {
				return $this->current_page_url();
			}
		};
	}

	public function test_stringify_value_handles_scalars_bools_arrays_and_objects() {
		$this->assertSame( 'Asha', $this->provider->do_stringify( '  Asha  ' ) );
		$this->assertSame( 'Asha Patil', $this->provider->do_stringify( '<b>Asha</b> Patil' ) );
		$this->assertSame( '42', $this->provider->do_stringify( 42 ) );
		$this->assertSame( '1', $this->provider->do_stringify( true ) );
		$this->assertSame( '0', $this->provider->do_stringify( false ) );
		$this->assertSame( 'a, b, c', $this->provider->do_stringify( array( 'a', array( 'b', 'c' ) ) ) );
		$this->assertSame( 'x, y', $this->provider->do_stringify( array( 'one' => 'x', 'two' => (object) array( 'deep' => 'y' ) ) ) );
		$this->assertSame( 'p, q', $this->provider->do_stringify( (object) array( 'a' => 'p', 'b' => array( 'q' ) ) ) );
		$this->assertSame( '', $this->provider->do_stringify( null ) );
	}

	public function test_normalize_builds_standard_shape_and_cleans_input() {
		$sub = $this->provider->do_normalize(
			' 7 ',
			'Admission <b>Form</b>',
			array(
				'  name ' => ' <b>Asha</b> ',
				''       => 'dropped',
				'age'    => 19,
			),
			'',
			array(
				'name' => ' <i>Your Name</i> ',
				'age'  => '   ',
			),
			' 55 '
		);

		$this->assertSame( 'testprovider', $sub['form_provider'] );
		$this->assertSame( ' 7 ', $sub['form_id'] );
		$this->assertSame( 'Admission <b>Form</b>', $sub['form_title'] );
		$this->assertSame( array( 'name' => 'Asha', 'age' => '19' ), $sub['fields'] );
		$this->assertSame( array( 'name' => 'Your Name' ), $sub['field_labels'] );
		$this->assertSame( ' 55 ', $sub['entry_id'] );
		$this->assertStringContainsString( 'contact', $sub['page_url'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $sub['submitted_at'] );
	}

	public function test_normalize_uses_supplied_page_url_and_escapes_it() {
		$sub = $this->provider->do_normalize( '7', 'Form', array(), 'https://example.test/a?b=1&c=2' );
		$this->assertSame( 'https://example.test/a?b=1&c=2', $sub['page_url'] );

		$bad = $this->provider->do_normalize( '7', 'Form', array(), 'javascript:alert(1)' );
		$this->assertSame( '', $bad['page_url'] );
	}

	public function test_clean_field_list_drops_empty_and_duplicate_keys_and_cleans_labels() {
		$fields = $this->provider->do_clean_fields(
			array(
				array( 'key' => '1', 'label' => ' <b>Name</b> ' ),
				array( 'key' => '1', 'label' => 'Duplicate key' ),
				array( 'key' => '2', 'label' => '   ' ),
				array( 'key' => '', 'label' => 'No key' ),
				array( 'label' => 'Missing key' ),
				array( 'key' => ' 3 ' ),
			)
		);
		$this->assertSame(
			array(
				array( 'key' => '1', 'label' => 'Name' ),
				array( 'key' => '2', 'label' => '2' ),
				array( 'key' => '3', 'label' => '3' ),
			),
			$fields
		);
	}

	public function test_current_page_url_uses_referer_then_request_uri() {
		$_SERVER['HTTP_REFERER'] = 'https://example.test/from/?a=1';
		$this->assertSame( 'https://example.test/from/?a=1', $this->provider->do_current_page_url() );

		unset( $_SERVER['HTTP_REFERER'] );
		$original_uri         = $_SERVER['REQUEST_URI'];
		$_SERVER['REQUEST_URI'] = '/contact/';
		$this->assertSame( home_url( '/contact/' ), $this->provider->do_current_page_url() );
		$_SERVER['REQUEST_URI'] = $original_uri;
	}

	public function test_get_forms_defaults_to_empty_array() {
		$this->assertSame( array(), $this->provider->get_forms() );
		$this->assertSame( array(), $this->provider->get_form_fields( '1' ) );
	}
}
