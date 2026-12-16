<?php
/**
 * Ninja Forms adapter.
 *
 * Hook: ninja_forms_after_submission.
 * Form ID is the Ninja Forms form ID. Field keys are Ninja Forms field keys
 * (falling back to "field_{id}").
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Provider_NinjaForms extends WPSUS_Abstract_Provider {

	/**
	 * @return string
	 */
	public function get_slug() {
		return 'ninjaforms';
	}

	/**
	 * @return string
	 */
	public function get_label() {
		return __( 'Ninja Forms', 'wp-sheets-universal-sync' );
	}

	/**
	 * @return bool
	 */
	public function is_available() {
		return defined( 'NF_PLUGIN_VERSION' ) || function_exists( 'Ninja_Forms' ) || class_exists( 'Ninja_Forms' );
	}

	/**
	 * List saved Ninja Forms forms.
	 *
	 * @return array<int,array{id:string,title:string}>
	 */
	public function get_forms() {
		global $wpdb;
		$forms = array();
		$table = $wpdb->prefix . 'nf3_forms';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- small admin lookup.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return $forms;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from prefix.
		$rows = $wpdb->get_results( "SELECT id, title FROM {$table} ORDER BY id ASC LIMIT 200" );
		foreach ( (array) $rows as $row ) {
			$forms[] = array(
				'id'    => (string) $row->id,
				'title' => '' !== (string) $row->title ? (string) $row->title : (string) $row->id,
			);
		}
		return $forms;
	}

	/**
	 * Register the Ninja Forms hook.
	 *
	 * @param WPSUS_Form_Manager $manager Manager.
	 * @return void
	 */
	public function register_hooks( $manager ) {
		add_action(
			'ninja_forms_after_submission',
			function ( $form_data ) use ( $manager ) {
				try {
					if ( ! is_array( $form_data ) ) {
						return;
					}

					$form_id = '';
					if ( ! empty( $form_data['form_id'] ) ) {
						$form_id = (string) $form_data['form_id'];
					} elseif ( ! empty( $form_data['id'] ) ) {
						$form_id = (string) $form_data['id'];
					}

					$skip_types = array( 'html', 'submit', 'divider', 'spacer', 'recaptcha', 'honeypot', 'note' );
					$fields     = array();

					if ( ! empty( $form_data['fields'] ) && is_array( $form_data['fields'] ) ) {
						foreach ( $form_data['fields'] as $field ) {
							if ( ! is_array( $field ) ) {
								continue;
							}

							$type = isset( $field['type'] ) ? strtolower( (string) $field['type'] ) : '';
							if ( in_array( $type, $skip_types, true ) ) {
								continue;
							}

							$key = '';
							if ( ! empty( $field['key'] ) ) {
								$key = (string) $field['key'];
							} elseif ( isset( $field['id'] ) ) {
								$key = 'field_' . (string) $field['id'];
							}
							if ( '' === trim( $key ) ) {
								continue;
							}

							$value = isset( $field['value'] ) ? $field['value'] : '';
							// Some field types wrap the value in an array.
							if ( is_array( $value ) && array_key_exists( 'value', $value ) ) {
								$value = $value['value'];
							}

							$fields[ $key ] = $value;
						}
					}

					$title = '';
					if ( ! empty( $form_data['settings']['title'] ) ) {
						$title = (string) $form_data['settings']['title'];
					} elseif ( '' !== $form_id && function_exists( 'get_the_title' ) ) {
						$title = (string) get_the_title( $form_id );
					}
					if ( '' === $title ) {
						/* translators: %s: Ninja Forms form ID. */
						$title = sprintf( __( 'Ninja Form #%s', 'wp-sheets-universal-sync' ), $form_id );
					}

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
