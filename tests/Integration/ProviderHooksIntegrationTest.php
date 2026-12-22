<?php
/**
 * Integration tests for the form provider hooks and the form manager.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Integration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPSUS\Tests\Support\FakeGoogle;
use WPSUS\Tests\Support\TestCase;
use WPSUS_Form_Manager;
use WPSUS_Provider_CF7;
use WPSUS_Provider_Elementor;
use WPSUS_Provider_GravityForms;
use WPSUS_Provider_NinjaForms;
use WPSUS_Provider_WPForms;
use WPSUS_Sync_Engine;

/**
 * Records manager calls instead of sending data to Google.
 */
class Recording_Manager {
	public $submissions = array();
	public $updates     = array();
	public $deletes     = array();

	public function handle_submission( $provider_slug, array $submission ) {
		$this->submissions[] = array(
			'provider'   => $provider_slug,
			'submission' => $submission,
		);
	}

	public function handle_update( $provider_slug, array $submission ) {
		$this->updates[] = array(
			'provider'   => $provider_slug,
			'submission' => $submission,
		);
	}

	public function handle_delete( $provider_slug, array $submission ) {
		$this->deletes[] = array(
			'provider'   => $provider_slug,
			'submission' => $submission,
		);
	}
}

class ProviderHooksIntegrationTest extends TestCase {

	private $created_posts = array();

	private $hooks = array(
		'wpcf7_mail_sent',
		'wpforms_process_complete',
		'ninja_forms_after_submission',
		'elementor_pro/forms/new_record',
		'gform_after_submission',
		'gform_post_update_entry',
		'gform_after_update_entry',
		'gform_delete_entry',
	);

	public function setUp(): void {
		parent::setUp();
		$this->setRules( array() );
		$this->connectOAuth();
		\GFAPI::$forms   = array();
		\GFAPI::$entries = array();
		$this->set_cf7_submission( null );
		$this->clear_cf7_fake_instances();
	}

	public function tearDown(): void {
		foreach ( $this->hooks as $hook ) {
			remove_all_actions( $hook );
		}
		$this->set_cf7_submission( null );
		$this->clear_cf7_fake_instances();
		\GFAPI::$forms   = array();
		\GFAPI::$entries = array();
		foreach ( $this->created_posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		parent::tearDown();
	}

	private function set_cf7_submission( $submission ) {
		if ( ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		$property = new \ReflectionProperty( 'WPCF7_Submission', 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $submission );
	}

	private function clear_cf7_fake_instances() {
		if ( class_exists( 'WPCF7_ContactForm' ) && property_exists( 'WPCF7_ContactForm', 'instances' ) ) {
			\WPCF7_ContactForm::$instances = array();
		}
	}

	private function cf7_form( $id = 12, $title = 'Contact form' ) {
		return new class( $id, $title ) {
			private $form_id;
			private $form_title;
			public function __construct( $id, $title ) {
				$this->form_id    = $id;
				$this->form_title = $title;
			}
			public function id() {
				return $this->form_id;
			}
			public function title() {
				return $this->form_title;
			}
		};
	}

	private function create_post( $type, $title, $content = '' ) {
		$post_id = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
		if ( $post_id && ! is_wp_error( $post_id ) ) {
			$this->created_posts[] = (int) $post_id;
			return (int) $post_id;
		}
		return 0;
	}

	/* ---------------------------------------------------------------------
	 * Contact Form 7
	 * ----------------------------------------------------------------- */

	public function test_cf7_hook_filters_internal_keys_and_file_urls_and_flattens_arrays() {
		$manager  = new Recording_Manager();
		$provider = new WPSUS_Provider_CF7();
		$provider->register_hooks( $manager );

		$form = $this->cf7_form();

		$posted = array(
			'your-name'               => 'Asha Patil',
			'your-email'              => 'asha@example.test',
			'your-message'            => 'Hello <b>there</b>',
			'upload'                  => array( 'url' => 'http://example.test/uploads/cv.pdf', 'type' => 'application/pdf' ),
			'tags'                    => array( 'one', array( 'two', 'three' ) ),
			'_wpcf7'                  => '42',
			'_wpcf7_version'          => '5.9',
			'_wpcf7_locale'           => 'en_US',
			'_wpcf7_unit_tag'         => 'wpcf7-f42-p1-o1',
			'_wpcf7_container_post'   => '1',
			'_wpcf7_posted_data_hash' => 'abc',
			'_wpcf7_recaptcha_response' => 'token',
			'_custom_internal'        => 'hidden',
			''                        => 'empty key',
		);
		$submission = new class( $posted ) {
			private $posted;
			public function __construct( $posted ) {
				$this->posted = $posted;
			}
			public function get_posted_data() {
				return $this->posted;
			}
		};
		$this->set_cf7_submission( $submission );

		do_action( 'wpcf7_mail_sent', $form );

		$this->assertCount( 1, $manager->submissions );
		$call = $manager->submissions[0];
		$this->assertSame( 'cf7', $call['provider'] );
		$sub = $call['submission'];
		$this->assertSame( 'cf7', $sub['form_provider'] );
		$this->assertSame( '12', $sub['form_id'] );
		$this->assertSame( 'Contact form', $sub['form_title'] );
		$this->assertSame( esc_url_raw( home_url( '/contact/' ) ), $sub['page_url'] );
		$this->assertNotFalse( strtotime( $sub['submitted_at'] ) );
		$this->assertSame( '', $sub['entry_id'] );
		$this->assertSame(
			array(
				'your-name'    => 'Asha Patil',
				'your-email'   => 'asha@example.test',
				'your-message' => 'Hello there',
				'upload'       => 'http://example.test/uploads/cv.pdf',
				'tags'         => 'one, two, three',
			),
			$sub['fields']
		);
		foreach ( array_keys( $sub['fields'] ) as $key ) {
			$this->assertStringStartsNotWith( '_', $key );
		}
	}

	public function test_cf7_hook_does_nothing_when_submission_is_missing_or_throws() {
		$manager  = new Recording_Manager();
		$provider = new WPSUS_Provider_CF7();
		$provider->register_hooks( $manager );

		do_action( 'wpcf7_mail_sent', $this->cf7_form() );
		$this->assertCount( 0, $manager->submissions );

		$this->set_cf7_submission(
			new class() {
				public function get_posted_data() {
					throw new \RuntimeException( 'Provider broke' );
				}
			}
		);
		do_action( 'wpcf7_mail_sent', $this->cf7_form() );
		$this->assertCount( 0, $manager->submissions );

		$this->set_cf7_submission(
			new class() {
				public function get_posted_data() {
					return 'not an array';
				}
			}
		);
		do_action( 'wpcf7_mail_sent', $this->cf7_form() );
		$this->assertCount( 0, $manager->submissions );
	}

	public function test_cf7_form_fields_skip_special_tags_and_duplicates() {
		$provider = new WPSUS_Provider_CF7();
		$this->assertSame( 'cf7', $provider->get_slug() );
		$this->assertSame( 'Contact Form 7', $provider->get_label() );
		$this->assertTrue( $provider->is_available() );
		$this->assertSame( array(), $provider->get_form_fields( 999999 ) );

		if ( ! post_type_exists( 'wpcf7_contact_form' ) || ! class_exists( 'WPCF7_ContactForm' ) ) {
			$this->markTestSkipped( 'Contact Form 7 post type is not available.' );
		}
		$form_id = $this->create_post( 'wpcf7_contact_form', 'CF7 Test Form' );
		$this->assertGreaterThan( 0, $form_id );
		update_post_meta( $form_id, '_form', '[text your-name] [email* your-email] [submit "Send"] [quiz quiz-123] [hidden secret] [text your-name]' );

		$this->assertSame(
			array(
				array( 'key' => 'your-name', 'label' => 'your-name' ),
				array( 'key' => 'your-email', 'label' => 'your-email' ),
			),
			$provider->get_form_fields( $form_id )
		);
	}

	/* ---------------------------------------------------------------------
	 * WPForms
	 * ----------------------------------------------------------------- */

	public function test_wpforms_hook_skips_layout_fields_builds_labels_and_uses_fallback_title() {
		$manager  = new Recording_Manager();
		$provider = new WPSUS_Provider_WPForms();
		$provider->register_hooks( $manager );

		$fields = array(
			array( 'id' => 1, 'name' => '1', 'type' => 'text', 'value' => 'Asha Patil' ),
			array( 'id' => 2, 'name' => '2', 'type' => 'email', 'value' => 'asha@example.test' ),
			array( 'id' => 3, 'name' => '', 'type' => 'text', 'value' => 'No name field' ),
			array( 'id' => 4, 'name' => '4', 'type' => 'divider', 'value' => '' ),
			array( 'id' => 5, 'name' => '5', 'type' => 'html', 'value' => '<p>Hi</p>' ),
			array( 'id' => 6, 'name' => '6', 'type' => 'pagebreak', 'value' => '' ),
			array( 'id' => 7, 'name' => '7', 'type' => 'section', 'value' => '' ),
			array( 'id' => 8, 'name' => '8', 'type' => 'captcha', 'value' => '' ),
			array( 'id' => 9, 'name' => '9', 'type' => 'entry-preview', 'value' => '' ),
			array( 'id' => 10, 'name' => 'submit', 'type' => 'submit', 'value' => 'Send' ),
			array( 'id' => 11, 'type' => 'text', 'value' => 'No name and no id? has id so field_11' ),
			'not a field',
		);
		$form_data = array(
			'id'     => '5',
			'fields' => array(
				'1' => array( 'label' => 'Full Name' ),
				'2' => array( 'label' => 'Email Address' ),
				'3' => array( 'label' => 'Nickname' ),
				'11' => array( 'label' => '' ),
			),
		);

		do_action( 'wpforms_process_complete', $fields, array(), $form_data, 321 );

		$this->assertCount( 1, $manager->submissions );
		$call = $manager->submissions[0];
		$this->assertSame( 'wpforms', $call['provider'] );
		$sub = $call['submission'];
		$this->assertSame( 'wpforms', $sub['form_provider'] );
		$this->assertSame( '5', $sub['form_id'] );
		$this->assertSame( 'WPForms #5', $sub['form_title'] );
		$this->assertSame( '321', $sub['entry_id'] );
		$this->assertSame(
			array(
				'1'         => 'Asha Patil',
				'2'         => 'asha@example.test',
				'field_3'   => 'No name field',
				'field_11'  => 'No name and no id? has id so field_11',
			),
			$sub['fields']
		);
		$this->assertSame(
			array(
				'1'         => 'Full Name',
				'2'         => 'Email Address',
				'field_3'   => 'Nickname',
			),
			$sub['field_labels']
		);

		do_action( 'wpforms_process_complete', 'bad fields', array(), $form_data, 322 );
		$this->assertCount( 1, $manager->submissions );
	}

	public function test_wpforms_hook_uses_form_title_and_ignores_other_post_types_in_field_picker() {
		$manager  = new Recording_Manager();
		$provider = new WPSUS_Provider_WPForms();
		$provider->register_hooks( $manager );

		do_action(
			'wpforms_process_complete',
			array( array( 'id' => 1, 'name' => '1', 'type' => 'text', 'value' => 'One' ) ),
			array(),
			array(
				'id'       => '8',
				'settings' => array( 'form_title' => 'Admission Enquiry' ),
			),
			99
		);
		$this->assertSame( 'Admission Enquiry', $manager->submissions[0]['submission']['form_title'] );

		if ( ! post_type_exists( 'wpforms' ) ) {
			register_post_type( 'wpforms', array( 'public' => false ) );
		}
		$json = wp_json_encode(
			array(
				'fields' => array(
					'1' => array( 'id' => 1, 'type' => 'text', 'label' => 'Name' ),
					'2' => array( 'id' => 2, 'type' => 'divider', 'label' => 'Divider' ),
					'3' => array( 'id' => 3, 'type' => 'email', 'label' => '' ),
					'4' => array( 'id' => 4, 'type' => 'textarea', 'label' => '<b>Message</b>' ),
					'5' => array( 'id' => 5, 'type' => 'html', 'label' => 'HTML' ),
					'6' => array( 'type' => 'text', 'label' => 'No ID' ),
				),
			)
		);
		$form_id = $this->create_post( 'wpforms', 'WPForms Test Form', $json );
		$this->assertGreaterThan( 0, $form_id );

		$this->assertSame(
			array(
				array( 'key' => '1', 'label' => 'Name' ),
				array( 'key' => '3', 'label' => '3' ),
				array( 'key' => '4', 'label' => 'Message' ),
			),
			$provider->get_form_fields( $form_id )
		);
		$this->assertSame( array(), $provider->get_form_fields( 999999 ) );

		$page_id = $this->create_post( 'page', 'Not a form' );
		$this->assertSame( array(), $provider->get_form_fields( $page_id ) );
	}

	/* ---------------------------------------------------------------------
	 * Ninja Forms
	 * ----------------------------------------------------------------- */

	public function test_ninja_forms_hook_unwraps_values_and_falls_back_to_field_id() {
		$manager  = new Recording_Manager();
		$provider = new WPSUS_Provider_NinjaForms();
		$provider->register_hooks( $manager );

		do_action(
			'ninja_forms_after_submission',
			array(
				'form_id'  => '9',
				'id'       => '77',
				'settings' => array( 'title' => 'Admissions' ),
				'fields'   => array(
					array( 'key' => 'name', 'type' => 'text', 'value' => 'Asha Patil', 'label' => 'Your Name' ),
					array( 'id' => 5, 'type' => 'text', 'value' => array( 'value' => 'Nested Value' ), 'label' => 'Nested Field' ),
					array( 'key' => 'empty', 'type' => 'text' ),
					array( 'key' => 'layout', 'type' => 'html', 'value' => 'ignore' ),
					array( 'key' => 'send', 'type' => 'submit', 'value' => 'Send' ),
					array( 'key' => 'div', 'type' => 'divider' ),
					array( 'key' => 'space', 'type' => 'spacer' ),
					array( 'key' => 'cap', 'type' => 'recaptcha' ),
					array( 'key' => 'trap', 'type' => 'honeypot' ),
					array( 'key' => 'note', 'type' => 'note' ),
					array( 'key' => '   ', 'type' => 'text', 'value' => 'blank key' ),
					'not a field',
				),
			)
		);

		$this->assertCount( 1, $manager->submissions );
		$sub = $manager->submissions[0]['submission'];
		$this->assertSame( 'ninjaforms', $sub['form_provider'] );
		$this->assertSame( '9', $sub['form_id'] );
		$this->assertSame( '77', $sub['entry_id'] );
		$this->assertSame( 'Admissions', $sub['form_title'] );
		$this->assertSame(
			array(
				'name'      => 'Asha Patil',
				'field_5'   => 'Nested Value',
				'empty'     => '',
			),
			$sub['fields']
		);
		$this->assertSame(
			array(
				'name'       => 'Your Name',
				'field_5'    => 'Nested Field',
			),
			$sub['field_labels']
		);
	}

	public function test_ninja_forms_entry_id_needs_both_ids_and_title_has_fallback() {
		$manager  = new Recording_Manager();
		$provider = new WPSUS_Provider_NinjaForms();
		$provider->register_hooks( $manager );

		do_action(
			'ninja_forms_after_submission',
			array(
				'form_id' => '999999',
				'id'      => '78',
				'fields'  => array(
					array( 'key' => 'name', 'type' => 'text', 'value' => 'Only form_id' ),
				),
			)
		);
		$sub = $manager->submissions[0]['submission'];
		$this->assertSame( '78', $sub['entry_id'], 'Both form_id and id set: id is the entry ID.' );
		$this->assertSame( '999999', $sub['form_id'] );
		$this->assertStringStartsWith( 'Ninja Form #999999', $sub['form_title'] );

		// With only id (no form_id) form ID falls back to id, entry ID stays empty.
		do_action(
			'ninja_forms_after_submission',
			array(
				'id'     => '79',
				'fields' => array(),
			)
		);
		$sub = $manager->submissions[1]['submission'];
		$this->assertSame( '79', $sub['form_id'] );
		$this->assertSame( '', $sub['entry_id'] );
		$this->assertSame( array(), $sub['fields'] );

		// With only form_id (no id) entry ID stays empty.
		do_action(
			'ninja_forms_after_submission',
			array(
				'form_id' => '9',
				'fields'  => array(),
			)
		);
		$sub = $manager->submissions[2]['submission'];
		$this->assertSame( '9', $sub['form_id'] );
		$this->assertSame( '', $sub['entry_id'] );

		do_action( 'ninja_forms_after_submission', 'bad form data' );
		$this->assertCount( 3, $manager->submissions );

		$this->assertSame( 'ninjaforms', $provider->get_slug() );
		$this->assertSame( 'Ninja Forms', $provider->get_label() );
		$this->assertIsArray( $provider->get_forms() );
		$this->assertIsArray( $provider->get_form_fields( 9 ) );
	}

	/* ---------------------------------------------------------------------
	 * Elementor Pro Forms
	 * ----------------------------------------------------------------- */

	public function test_elementor_hook_reads_fields_title_form_id_and_handler_fallback() {
		$manager  = new Recording_Manager();
		$provider = new WPSUS_Provider_Elementor();
		$provider->register_hooks( $manager );

		$record = new class() {
			public $settings = array( 'form_name' => 'Contact Form', 'id' => 'contact' );
			public function get( $what ) {
				if ( 'fields' !== $what ) {
					return null;
				}
				return array(
					'name'    => array( 'value' => 'Asha Patil', 'title' => 'Your Name' ),
					'email'   => array( 'raw_value' => 'asha@example.test', 'title' => 'Email' ),
					'upload'  => array( 'value' => array( 'url' => 'http://example.test/file.pdf' ), 'title' => 'File' ),
					'plain'   => 'Raw value',
					'no_title' => array( 'value' => 'No label' ),
				);
			}
			public function get_form_settings( $key ) {
				return isset( $this->settings[ $key ] ) ? $this->settings[ $key ] : '';
			}
		};
		$handler = new class() {
			public function get_post_id() {
				return 555;
			}
		};

		do_action( 'elementor_pro/forms/new_record', $record, $handler );

		$this->assertCount( 1, $manager->submissions );
		$sub = $manager->submissions[0]['submission'];
		$this->assertSame( 'elementor', $sub['form_provider'] );
		$this->assertSame( 'contact', $sub['form_id'] );
		$this->assertSame( 'Contact Form', $sub['form_title'] );
		$this->assertSame(
			array(
				'name'     => 'Asha Patil',
				'email'    => 'asha@example.test',
				'upload'   => 'http://example.test/file.pdf',
				'plain'    => 'Raw value',
				'no_title' => 'No label',
			),
			$sub['fields']
		);
		$this->assertSame(
			array(
				'name'  => 'Your Name',
				'email' => 'Email',
				'upload' => 'File',
			),
			$sub['field_labels']
		);

		// No custom ID and no form name: fall back to post ID and default title.
		$record2 = new class() {
			public function get( $what ) {
				return array( 'one' => array( 'value' => '1' ) );
			}
			public function get_form_settings( $key ) {
				return '';
			}
		};
		do_action( 'elementor_pro/forms/new_record', $record2, $handler );
		$sub2 = $manager->submissions[1]['submission'];
		$this->assertSame( '555', $sub2['form_id'] );
		$this->assertSame( 'Elementor Form', $sub2['form_title'] );

		// No post ID either: form ID becomes "elementor".
		$handler3 = new class() {
			public function get_post_id() {
				return 0;
			}
		};
		do_action( 'elementor_pro/forms/new_record', $record2, $handler3 );
		$this->assertSame( 'elementor', $manager->submissions[2]['submission']['form_id'] );

		do_action( 'elementor_pro/forms/new_record', 'bad record', $handler );
		$this->assertCount( 3, $manager->submissions );
	}

	public function test_elementor_discovers_forms_and_fields_from_editor_data() {
		$provider = new WPSUS_Provider_Elementor();
		$page_id  = $this->create_post( 'page', 'Elementor Form Page Test' );
		$this->assertGreaterThan( 0, $page_id );

		$elements = array(
			array(
				'id'         => 'abc',
				'widgetType' => 'form',
				'settings'   => array(
					'id'          => 'contact-form',
					'form_name'   => 'Contact Us',
					'form_fields' => array(
						array( 'custom_id' => 'name', 'field_type' => 'text', 'field_label' => 'Name', 'placeholder' => '' ),
						array( 'custom_id' => 'email', 'field_type' => 'email', 'field_label' => '', 'placeholder' => 'Email Address' ),
						array( 'custom_id' => '', 'field_type' => 'text', 'field_label' => 'No key' ),
						array( 'custom_id' => 'recaptcha', 'field_type' => 'recaptcha', 'field_label' => 'Captcha' ),
						array( 'custom_id' => 'name', 'field_type' => 'text', 'field_label' => 'Duplicate' ),
					),
				),
				'elements'   => array(),
			),
			array(
				'id'         => 'group',
				'widgetType' => 'section',
				'elements'   => array(
					array(
						'id'         => 'nested',
						'widgetType' => 'form',
						'settings'   => array(
							'id'          => '',
							'form_name'   => '',
							'form_fields' => array(
								array( 'custom_id' => 'phone', 'field_type' => 'tel', 'field_label' => 'Phone' ),
							),
						),
					),
				),
			),
		);
		update_post_meta( $page_id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) );

		$forms = $provider->get_forms();
		$by_id = array();
		foreach ( $forms as $form ) {
			$by_id[ $form['id'] ] = $form['title'];
		}
		$this->assertSame( 'Contact Us', $by_id['contact-form'] );
		$this->assertSame( 'Elementor Form Page Test', $by_id[ (string) $page_id ] );

		$this->assertSame(
			array(
				array( 'key' => 'name', 'label' => 'Name' ),
				array( 'key' => 'email', 'label' => 'Email Address' ),
			),
			$provider->get_form_fields( 'contact-form' )
		);
		$this->assertSame(
			array( array( 'key' => 'phone', 'label' => 'Phone' ) ),
			$provider->get_form_fields( (string) $page_id )
		);
		$this->assertSame( array(), $provider->get_form_fields( 'missing-form' ) );
		$this->assertSame( array(), $provider->get_form_fields( '' ) );
	}

	/* ---------------------------------------------------------------------
	 * Gravity Forms
	 * ----------------------------------------------------------------- */

	private function make_gravity_form( $id = 7, $title = 'Admission Form' ) {
		return array(
			'id'     => $id,
			'title'  => $title,
			'fields' => array(
				(object) array(
					'id'     => 1,
					'type'   => 'name',
					'label'  => 'Student Name',
					'inputs' => array(
						array( 'id' => '1.3' ),
						array( 'id' => '1.6' ),
					),
				),
				(object) array( 'id' => 2, 'type' => 'email', 'label' => 'Email' ),
				(object) array( 'id' => 3, 'type' => 'html', 'label' => 'Intro' ),
				(object) array( 'id' => 4, 'type' => 'section', 'label' => 'Section' ),
				(object) array( 'id' => 5, 'type' => 'text', 'label' => '' ),
			),
		);
	}

	private function make_gravity_entry( $id = 55, $form_id = 7 ) {
		return array(
			'id'      => $id,
			'form_id' => $form_id,
			'1.3'     => 'Asha',
			'1.6'     => 'Patil',
			'2'       => 'asha@example.test',
			'5'       => 'Extra value',
		);
	}

	public function test_gravity_after_submission_flattens_complex_fields_and_syncs_end_to_end() {
		$form  = $this->make_gravity_form();
		$entry = $this->make_gravity_entry();
		\GFAPI::$forms[7]   = $form;
		\GFAPI::$entries[55] = $entry;

		// Recording manager checks the normalized submission shape.
		$recorder = new Recording_Manager();
		$provider = new WPSUS_Provider_GravityForms();
		$provider->register_hooks( $recorder );
		do_action( 'gform_after_submission', $entry, $form );
		$this->assertCount( 1, $recorder->submissions );
		$sub = $recorder->submissions[0]['submission'];
		$this->assertSame( 'gravityforms', $sub['form_provider'] );
		$this->assertSame( '7', $sub['form_id'] );
		$this->assertSame( 'Admission Form', $sub['form_title'] );
		$this->assertSame( '55', $sub['entry_id'] );
		$this->assertSame(
			array(
				'1' => 'Asha, Patil',
				'2' => 'asha@example.test',
				'5' => 'Extra value',
			),
			$sub['fields']
		);
		$this->assertSame(
			array(
				'1' => 'Student Name',
				'2' => 'Email',
			),
			$sub['field_labels']
		);
		remove_all_actions( 'gform_after_submission' );

		// Real manager and engine append one row.
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) ) ) );
		FakeGoogle::reset( array( 'Sheet1' => array() ) );
		$manager  = new WPSUS_Form_Manager( new WPSUS_Sync_Engine() );
		$provider = new WPSUS_Provider_GravityForms();
		$provider->register_hooks( $manager );
		do_action( 'gform_after_submission', $entry, $form );

		$this->assertSame( array( 'Student Name', 'Email', '5', '_wpsus_id' ), FakeGoogle::rows()[0] );
		$this->assertSame( array( 'Asha, Patil', 'asha@example.test', 'Extra value', 'gravityforms-7-55' ), FakeGoogle::data_rows()[0] );
		$this->assertSame( 'Row appended successfully.', $this->lastLog()->message );

		do_action( 'gform_after_submission', 'bad entry', $form );
		$this->assertCount( 1, FakeGoogle::data_rows() );
	}

	public function test_gravity_edit_hooks_run_once_per_identical_edit_and_again_for_new_edit() {
		$form  = $this->make_gravity_form();
		$entry = $this->make_gravity_entry();
		\GFAPI::$forms[7]   = $form;
		\GFAPI::$entries[55] = $entry;
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) ) ) );
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Student Name', 'Email', '_wpsus_id' ),
					array( 'Asha, Patil', 'asha@example.test', 'gravityforms-7-55' ),
				),
			)
		);

		$manager  = new WPSUS_Form_Manager( new WPSUS_Sync_Engine() );
		$provider = new WPSUS_Provider_GravityForms();
		$provider->register_hooks( $manager );

		// Both hooks fire for the same edit payload in one request.
		do_action( 'gform_post_update_entry', $entry, $entry );
		do_action( 'gform_after_update_entry', $form, 55, $entry );

		$this->assertCount( 1, $this->newLogs(), 'Duplicate edit hook must not write twice.' );
		$this->assertSame( 1, FakeGoogle::count( 'update' ) );
		$this->assertSame( 1, FakeGoogle::count( 'header' ), 'Missing column header is added once.' );
		$this->assertSame( '5', FakeGoogle::rows()[0][3] );
		$row = FakeGoogle::data_rows()[0];
		$this->assertSame( 'gravityforms-7-55', $row[2] );
		$this->assertContains( 'Asha, Patil', $row );
		$this->assertContains( 'asha@example.test', $row );

		// A different edit in the same request runs again.
		$edited = $entry;
		$edited['2'] = 'new@example.test';
		\GFAPI::$entries[55] = $edited;
		do_action( 'gform_after_update_entry', $form, 55, $entry );

		$this->assertSame( 2, count( $this->newLogs() ) );
		$this->assertSame( 2, FakeGoogle::count( 'update' ) );
		$this->assertContains( 'new@example.test', FakeGoogle::data_rows()[0] );
		$this->assertSame( 4, count( FakeGoogle::data_rows()[0] ) );
		$this->assertSame( 'Row updated in the sheet after the entry was edited.', $this->lastLog()->message );
	}

	public function test_gravity_delete_hook_and_edit_hook_skip_bad_entries() {
		$form  = $this->make_gravity_form();
		$entry = $this->make_gravity_entry();
		\GFAPI::$forms[7]   = $form;
		\GFAPI::$entries[55] = $entry;
		$this->setRules( array( $this->makeRule( array( 'provider' => 'gravityforms', 'form_id' => '7' ) ) ) );
		FakeGoogle::reset(
			array(
				'Sheet1' => array(
					array( 'Student Name', 'Email', '_wpsus_id' ),
					array( 'Asha, Patil', 'asha@example.test', 'gravityforms-7-55' ),
					array( 'Bharat', 'b@example.test', 'gravityforms-7-56' ),
				),
			)
		);

		$manager  = new WPSUS_Form_Manager( new WPSUS_Sync_Engine() );
		$provider = new WPSUS_Provider_GravityForms();
		$provider->register_hooks( $manager );

		// Missing entry and missing form ID do nothing.
		do_action( 'gform_after_update_entry', $form, 999, array() );
		do_action( 'gform_delete_entry', 999 );
		$this->assertCount( 0, $this->newLogs() );
		$this->assertCount( 2, FakeGoogle::data_rows() );

		do_action( 'gform_delete_entry', 55 );
		$this->assertSame( array( array( 'Bharat', 'b@example.test', 'gravityforms-7-56' ) ), FakeGoogle::data_rows() );
		$this->assertSame( 'Row deleted from the sheet after the entry was deleted.', $this->lastLog()->message );

		// Deleting an entry that has no row in the sheet logs a clear message.
		\GFAPI::$entries[56] = array_merge( $this->make_gravity_entry( 56, 7 ), array( '2' => 'b@example.test', '1.3' => 'Bharat', '1.6' => '', '5' => '' ) );
		\GFAPI::$entries[57] = $this->make_gravity_entry( 57, 7 );
		do_action( 'gform_delete_entry', 57 );
		$this->assertSame( 'No sheet row matched this deleted entry. Nothing to delete.', $this->lastLog()->message );
	}

	public function test_gravity_provider_form_and_field_listing() {
		$provider = new WPSUS_Provider_GravityForms();
		$this->assertSame( 'gravityforms', $provider->get_slug() );
		$this->assertSame( 'Gravity Forms', $provider->get_label() );
		$this->assertTrue( $provider->is_available() );

		\GFAPI::$forms[7] = $this->make_gravity_form();
		\GFAPI::$forms[8] = array(
			'id'     => 8,
			'title'  => '',
			'fields' => array(
				(object) array( 'id' => 1, 'type' => 'text', 'label' => 'First' ),
				(object) array( 'id' => 2, 'type' => 'captcha', 'label' => 'Captcha' ),
				(object) array( 'id' => 3, 'type' => 'spam', 'label' => 'Spam' ),
				(object) array( 'id' => 4, 'type' => 'page', 'label' => 'Page' ),
				(object) array( 'id' => 5, 'type' => 'email', 'label' => '<i>Email</i>' ),
				(object) array( 'id' => 5, 'type' => 'email', 'label' => 'Duplicate' ),
				(object) array( 'id' => 0, 'type' => 'text', 'label' => 'No ID' ),
			),
		);

		$forms = $provider->get_forms();
		$this->assertSame(
			array(
				array( 'id' => '7', 'title' => 'Admission Form' ),
				array( 'id' => '8', 'title' => '8' ),
			),
			$forms
		);
		$this->assertSame(
			array(
				array( 'key' => '1', 'label' => 'Student Name' ),
				array( 'key' => '2', 'label' => 'Email' ),
				array( 'key' => '5', 'label' => '5' ),
			),
			$provider->get_form_fields( 7 )
		);
		$this->assertSame(
			array(
				array( 'key' => '1', 'label' => 'First' ),
				array( 'key' => '5', 'label' => 'Email' ),
			),
			$provider->get_form_fields( 8 )
		);
		$this->assertSame( array(), $provider->get_form_fields( 999 ) );
	}
}
