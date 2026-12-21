<?php
/**
 * Gravity Forms adapter.
 *
 * Hook: gform_after_submission.
 * Form ID is the Gravity Forms form ID. Field keys are Gravity Forms field IDs
 * (e.g. "1", "2.3" for name sub-inputs are flattened under the field ID).
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Provider_GravityForms extends WPSUS_Abstract_Provider {

	/**
	 * @return string
	 */
	public function get_slug() {
		return 'gravityforms';
	}

	/**
	 * @return string
	 */
	public function get_label() {
		return __( 'Gravity Forms', 'wp-sheets-universal-sync' );
	}

	/**
	 * @return bool
	 */
	public function is_available() {
		return class_exists( 'GFForms' ) || class_exists( 'GFFormsModel' );
	}

	/**
	 * List Gravity Forms forms.
	 *
	 * @return array<int,array{id:string,title:string}>
	 */
	public function get_forms() {
		$forms = array();
		if ( ! class_exists( 'GFAPI' ) || ! method_exists( 'GFAPI', 'get_forms' ) ) {
			return $forms;
		}
		$list = GFAPI::get_forms();
		if ( ! is_array( $list ) ) {
			return $forms;
		}
		foreach ( $list as $form ) {
			if ( is_array( $form ) && ! empty( $form['id'] ) ) {
				$forms[] = array(
					'id'    => (string) $form['id'],
					'title' => ! empty( $form['title'] ) ? (string) $form['title'] : (string) $form['id'],
				);
			}
		}
		return $forms;
	}

	/**
	 * List the fields of one Gravity Forms form.
	 *
	 * @param string $form_id Gravity Forms form ID.
	 * @return array<int,array{key:string,label:string}>
	 */
	public function get_form_fields( $form_id ) {
		if ( ! class_exists( 'GFAPI' ) || ! method_exists( 'GFAPI', 'get_form' ) ) {
			return array();
		}
		$form = GFAPI::get_form( (int) $form_id );
		if ( ! is_array( $form ) || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return array();
		}
		$skip = array( 'html', 'section', 'page', 'captcha', 'spam' );
		$rows = array();
		foreach ( $form['fields'] as $field ) {
			$type = isset( $field->type ) ? strtolower( (string) $field->type ) : '';
			if ( in_array( $type, $skip, true ) || empty( $field->id ) ) {
				continue;
			}
			$rows[] = array(
				'key'   => (string) $field->id,
				'label' => isset( $field->label ) ? (string) $field->label : (string) $field->id,
			);
		}
		return $this->clean_field_list( $rows );
	}

	/**
	 * Register the Gravity Forms hook.
	 *
	 * @param WPSUS_Form_Manager $manager Manager.
	 * @return void
	 */
	public function register_hooks( $manager ) {
		add_action(
			'gform_after_submission',
			function ( $entry, $form ) use ( $manager ) {
				try {
					if ( ! is_array( $entry ) || ! is_array( $form ) ) {
						return;
					}

					$skip_types = array( 'html', 'section', 'page', 'captcha', 'spam' );
					$fields     = array();
					$labels     = array();
					$form_fields = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();

					foreach ( $form_fields as $field ) {
						$type = isset( $field->type ) ? strtolower( (string) $field->type ) : '';
						if ( in_array( $type, $skip_types, true ) || empty( $field->id ) ) {
							continue;
						}

						$field_id = (string) $field->id;
						$value    = function_exists( 'rgar' ) ? rgar( $entry, $field_id ) : ( isset( $entry[ $field_id ] ) ? $entry[ $field_id ] : '' );

						// Complex fields (name, address, checkboxes) store values in sub-inputs.
						if ( ( '' === (string) $value || is_array( $value ) ) && ! empty( $field->inputs ) && is_array( $field->inputs ) ) {
							$parts = array();
							foreach ( $field->inputs as $input ) {
								if ( ! isset( $input['id'] ) ) {
									continue;
								}
								$input_id    = (string) $input['id'];
								$input_value = function_exists( 'rgar' ) ? rgar( $entry, $input_id ) : ( isset( $entry[ $input_id ] ) ? $entry[ $input_id ] : '' );
								if ( '' !== (string) $input_value ) {
									$parts[] = $input_value;
								}
							}
							if ( ! empty( $parts ) ) {
								$value = $parts;
							}
						}

						$fields[ $field_id ] = $value;
						if ( isset( $field->label ) && '' !== trim( (string) $field->label ) ) {
							$labels[ $field_id ] = (string) $field->label;
						}
					}

					$form_id = isset( $form['id'] ) ? (string) $form['id'] : '';
					$title   = isset( $form['title'] ) && '' !== $form['title']
						? (string) $form['title']
						/* translators: %s: Gravity Forms form ID. */
						: sprintf( __( 'Gravity Form #%s', 'wp-sheets-universal-sync' ), $form_id );

					$manager->handle_submission( $this->get_slug(), $this->normalize( $form_id, $title, $fields, '', $labels ) );
				} catch ( Throwable $e ) {
					// Never break the form submission for the visitor.
					unset( $e );
				}
			},
			10,
			2
		);
	}
}
