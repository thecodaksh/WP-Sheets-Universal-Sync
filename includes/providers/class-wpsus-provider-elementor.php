<?php
/**
 * Elementor Pro Forms adapter.
 *
 * Hook: elementor_pro/forms/new_record.
 * Form ID is the Elementor widget ID when available, otherwise the post ID.
 * Field keys are Elementor field custom IDs.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Provider_Elementor extends WPSUS_Abstract_Provider {

	/**
	 * @return string
	 */
	public function get_slug() {
		return 'elementor';
	}

	/**
	 * @return string
	 */
	public function get_label() {
		return __( 'Elementor Pro Forms', 'wp-sheets-universal-sync' );
	}

	/**
	 * @return bool
	 */
	public function is_available() {
		return defined( 'ELEMENTOR_PRO_VERSION' ) || class_exists( '\ElementorPro\Plugin' );
	}

	/**
	 * Register the Elementor Pro Forms hook.
	 *
	 * @param WPSUS_Form_Manager $manager Manager.
	 * @return void
	 */
	public function register_hooks( $manager ) {
		add_action(
			'elementor_pro/forms/new_record',
			function ( $record, $handler ) use ( $manager ) {
				try {
					if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
						return;
					}

					$raw_fields = $record->get( 'fields' );
					if ( ! is_array( $raw_fields ) ) {
						return;
					}

					$fields = array();
					foreach ( $raw_fields as $field_id => $field ) {
						if ( is_array( $field ) ) {
							$value = isset( $field['value'] ) ? $field['value'] : ( isset( $field['raw_value'] ) ? $field['raw_value'] : '' );
							if ( is_array( $value ) && isset( $value['url'] ) ) {
								$value = (string) $value['url'];
							}
							$fields[ (string) $field_id ] = $value;
						} else {
							$fields[ (string) $field_id ] = $field;
						}
					}

					$title   = __( 'Elementor Form', 'wp-sheets-universal-sync' );
					$form_id = '';
					if ( method_exists( $record, 'get_form_settings' ) ) {
						$form_name = $record->get_form_settings( 'form_name' );
						if ( ! empty( $form_name ) ) {
							$title = (string) $form_name;
						}
						$settings_id = $record->get_form_settings( 'id' );
						if ( ! empty( $settings_id ) ) {
							$form_id = (string) $settings_id;
						}
					}

					if ( '' === $form_id && is_object( $handler ) && method_exists( $handler, 'get_post_id' ) ) {
						$post_id = $handler->get_post_id();
						if ( ! empty( $post_id ) ) {
							$form_id = (string) $post_id;
						}
					}
					if ( '' === $form_id ) {
						$form_id = 'elementor';
					}

					$manager->handle_submission( $this->get_slug(), $this->normalize( $form_id, $title, $fields ) );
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
