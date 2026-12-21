<?php
/**
 * Contact Form 7 adapter.
 *
 * Hook: wpcf7_mail_sent (fires after the mail is sent successfully).
 * Form ID is the CF7 contact form post ID. Field keys are CF7 tag names,
 * e.g. "your-name", "your-email".
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Provider_CF7 extends WPSUS_Abstract_Provider {

	/**
	 * @return string
	 */
	public function get_slug() {
		return 'cf7';
	}

	/**
	 * @return string
	 */
	public function get_label() {
		return __( 'Contact Form 7', 'wp-sheets-universal-sync' );
	}

	/**
	 * @return bool
	 */
	public function is_available() {
		return defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7_ContactForm' );
	}

	/**
	 * List saved Contact Form 7 forms.
	 *
	 * @return array<int,array{id:string,title:string}>
	 */
	public function get_forms() {
		$forms = array();
		if ( ! post_type_exists( 'wpcf7_contact_form' ) ) {
			return $forms;
		}
		$posts = get_posts(
			array(
				'post_type'   => 'wpcf7_contact_form',
				'post_status' => 'publish',
				'numberposts' => 200,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$forms[] = array(
				'id'    => (string) $post->ID,
				'title' => get_the_title( $post ),
			);
		}
		return $forms;
	}

	/**
	 * List the fields of one Contact Form 7 form.
	 *
	 * @param string $form_id CF7 contact form post ID.
	 * @return array<int,array{key:string,label:string}>
	 */
	public function get_form_fields( $form_id ) {
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			return array();
		}
		$form = WPCF7_ContactForm::get_instance( (int) $form_id );
		if ( ! $form || ! method_exists( $form, 'scan_form_tags' ) ) {
			return array();
		}
		$skip = array( 'submit', 'recaptcha', 'quiz', 'hidden' );
		$rows = array();
		foreach ( (array) $form->scan_form_tags() as $tag ) {
			if ( ! is_object( $tag ) || empty( $tag->name ) ) {
				continue;
			}
			$type = isset( $tag->type ) ? strtolower( (string) $tag->type ) : '';
			if ( in_array( $type, $skip, true ) ) {
				continue;
			}
			$name   = trim( (string) $tag->name );
			$rows[] = array(
				'key'   => $name,
				'label' => $name,
			);
		}
		return $this->clean_field_list( $rows );
	}

	/**
	 * Register the CF7 hook.
	 *
	 * @param WPSUS_Form_Manager $manager Manager.
	 * @return void
	 */
	public function register_hooks( $manager ) {
		add_action(
			'wpcf7_mail_sent',
			function ( $contact_form ) use ( $manager ) {
				try {
					if ( ! class_exists( 'WPCF7_Submission' ) ) {
						return;
					}

					$submission = WPCF7_Submission::get_instance();
					if ( ! $submission || ! method_exists( $submission, 'get_posted_data' ) ) {
						return;
					}

					$posted = $submission->get_posted_data();
					if ( ! is_array( $posted ) ) {
						return;
					}

					$internal = array(
						'_wpcf7',
						'_wpcf7_version',
						'_wpcf7_locale',
						'_wpcf7_unit_tag',
						'_wpcf7_container_post',
						'_wpcf7_posted_data_hash',
						'_wpcf7_recaptcha_response',
					);

					$fields = array();
					foreach ( $posted as $key => $value ) {
						$key = (string) $key;
						if ( '' === $key || in_array( $key, $internal, true ) || 0 === strpos( $key, '_' ) ) {
							continue;
						}
						// File upload fields may be arrays with metadata; flatten to URLs when possible.
						if ( is_array( $value ) && isset( $value['url'] ) ) {
							$value = (string) $value['url'];
						}
						$fields[ $key ] = $value;
					}

					$form_id = ( is_object( $contact_form ) && method_exists( $contact_form, 'id' ) ) ? (string) $contact_form->id() : '';
					$title   = ( is_object( $contact_form ) && method_exists( $contact_form, 'title' ) ) ? (string) $contact_form->title() : __( 'Contact Form 7', 'wp-sheets-universal-sync' );

					$manager->handle_submission( $this->get_slug(), $this->normalize( $form_id, $title, $fields ) );
				} catch ( Throwable $e ) {
					// Never break the form submission for the visitor.
					unset( $e );
				}
			},
			10,
			1
		);
	}
}
