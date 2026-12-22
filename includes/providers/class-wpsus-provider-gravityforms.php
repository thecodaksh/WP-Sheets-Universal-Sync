<?php
/**
 * Gravity Forms adapter.
 *
 * Hooks:
 * - gform_after_submission: new entry -> append or update sheet row.
 * - gform_post_update_entry (GFAPI update) and gform_after_update_entry (admin
 *   entry edit): entry edited -> update the matching sheet row through the rule
 *   lookup column. Never appends.
 * - gform_delete_entry: entry deleted -> delete the matching sheet row.
 *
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
	 * Build one normalized submission from a Gravity Forms entry and form.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 * @return array
	 */
	private function entry_submission( array $entry, array $form ) {
		$skip_types  = array( 'html', 'section', 'page', 'captcha', 'spam' );
		$fields      = array();
		$labels      = array();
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

		$form_id  = isset( $form['id'] ) ? (string) $form['id'] : '';
		$title    = isset( $form['title'] ) && '' !== $form['title']
			? (string) $form['title']
			/* translators: %s: Gravity Forms form ID. */
			: sprintf( __( 'Gravity Form #%s', 'wp-sheets-universal-sync' ), $form_id );
		$entry_id = isset( $entry['id'] ) ? (string) $entry['id'] : '';

		return $this->normalize( $form_id, $title, $fields, '', $labels, $entry_id );
	}

	/**
	 * Register the Gravity Forms hooks.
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
					$manager->handle_submission( $this->get_slug(), $this->entry_submission( $entry, $form ) );
				} catch ( Throwable $e ) {
					// Never break the form submission for the visitor.
					unset( $e );
				}
			},
			10,
			2
		);

		// Both edit hooks can fire in the same request for one edit. Run once.
		$seen = array();

		$handle_update = function ( $entry, $form = array() ) use ( $manager, &$seen ) {
			try {
				if ( ! is_array( $entry ) ) {
					return;
				}
				$form_id = isset( $form['id'] )
					? (string) $form['id']
					: ( isset( $entry['form_id'] ) ? (string) $entry['form_id'] : '' );

				if ( ( ! is_array( $form ) || empty( $form['id'] ) ) && class_exists( 'GFAPI' ) && method_exists( 'GFAPI', 'get_form' ) ) {
					$form = GFAPI::get_form( (int) $form_id );
				}
				if ( ! is_array( $form ) || empty( $form['id'] ) ) {
					return;
				}

				$submission = $this->entry_submission( $entry, $form );
				$key        = $submission['form_id'] . '|' . (string) $submission['entry_id'] . '|' . md5( (string) wp_json_encode( $submission['fields'] ) );
				if ( isset( $seen[ $key ] ) ) {
					return;
				}
				$seen[ $key ] = true;

				$manager->handle_update( $this->get_slug(), $submission );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		};

		// Entry updated with GFAPI::update_entry(): $entry, $original_entry.
		add_action(
			'gform_post_update_entry',
			function ( $entry, $original_entry = array() ) use ( $handle_update ) {
				unset( $original_entry );
				$handle_update( $entry );
			},
			10,
			2
		);

		// Entry updated on the entry detail page: $form, $entry_id, $original_entry.
		add_action(
			'gform_after_update_entry',
			function ( $form, $entry_id = 0, $original_entry = array() ) use ( $handle_update ) {
				unset( $original_entry );
				if ( ! class_exists( 'GFAPI' ) || ! method_exists( 'GFAPI', 'get_entry' ) ) {
					return;
				}
				$entry = GFAPI::get_entry( (int) $entry_id );
				if ( is_wp_error( $entry ) || ! is_array( $entry ) ) {
					return;
				}
				$handle_update( $entry, is_array( $form ) ? $form : array() );
			},
			10,
			3
		);

		// Entry deleted: $entry_id. Fires before the entry is removed.
		add_action(
			'gform_delete_entry',
			function ( $entry_id ) use ( $manager ) {
				try {
					if ( ! class_exists( 'GFAPI' ) || ! method_exists( 'GFAPI', 'get_entry' ) ) {
						return;
					}
					$entry = GFAPI::get_entry( (int) $entry_id );
					if ( is_wp_error( $entry ) || ! is_array( $entry ) ) {
						return;
					}
					$form_id = isset( $entry['form_id'] ) ? (string) $entry['form_id'] : '';
					if ( '' === $form_id ) {
						return;
					}
					$form  = method_exists( 'GFAPI', 'get_form' ) ? GFAPI::get_form( (int) $form_id ) : array();
					$title = ( is_array( $form ) && ! empty( $form['title'] ) )
						? (string) $form['title']
						/* translators: %s: Gravity Forms form ID. */
						: sprintf( __( 'Gravity Form #%s', 'wp-sheets-universal-sync' ), $form_id );
					$entry_id   = isset( $entry['id'] ) ? (string) $entry['id'] : (string) $entry_id;
					$submission = $this->normalize( $form_id, $title, array(), '', array(), $entry_id );
					$manager->handle_delete( $this->get_slug(), $submission );
				} catch ( Throwable $e ) {
					unset( $e );
				}
			},
			10,
			1
		);
	}
}
