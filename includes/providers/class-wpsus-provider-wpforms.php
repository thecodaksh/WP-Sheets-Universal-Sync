<?php
/**
 * WPForms adapter.
 *
 * Hook: wpforms_process_complete.
 * Form ID is the WPForms form ID. Field keys are WPForms field IDs
 * (the "name" property of each field, usually a number).
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Provider_WPForms extends WPSUS_Abstract_Provider {

	/**
	 * @return string
	 */
	public function get_slug() {
		return 'wpforms';
	}

	/**
	 * @return string
	 */
	public function get_label() {
		return __( 'WPForms', 'wp-sheets-universal-sync' );
	}

	/**
	 * @return bool
	 */
	public function is_available() {
		return defined( 'WPFORMS_VERSION' ) || function_exists( 'wpforms' );
	}

	/**
	 * List saved WPForms forms.
	 *
	 * @return array<int,array{id:string,title:string}>
	 */
	public function get_forms() {
		$forms = array();
		if ( ! post_type_exists( 'wpforms' ) ) {
			return $forms;
		}
		$posts = get_posts(
			array(
				'post_type'   => 'wpforms',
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
	 * List the fields of one WPForms form.
	 *
	 * @param string $form_id WPForms post ID.
	 * @return array<int,array{key:string,label:string}>
	 */
	public function get_form_fields( $form_id ) {
		$post = get_post( (int) $form_id );
		if ( ! $post || 'wpforms' !== $post->post_type ) {
			return array();
		}
		$data = json_decode( (string) $post->post_content, true );
		if ( ! is_array( $data ) || empty( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
			return array();
		}
		$skip = array( 'divider', 'html', 'pagebreak', 'section', 'captcha', 'entry-preview' );
		$rows = array();
		foreach ( $data['fields'] as $field ) {
			if ( ! is_array( $field ) || empty( $field['id'] ) ) {
				continue;
			}
			$type = isset( $field['type'] ) ? strtolower( (string) $field['type'] ) : '';
			if ( in_array( $type, $skip, true ) ) {
				continue;
			}
			$rows[] = array(
				'key'   => (string) $field['id'],
				'label' => isset( $field['label'] ) ? (string) $field['label'] : (string) $field['id'],
			);
		}
		return $this->clean_field_list( $rows );
	}

	/**
	 * Register the WPForms hook.
	 *
	 * @param WPSUS_Form_Manager $manager Manager.
	 * @return void
	 */
	public function register_hooks( $manager ) {
		add_action(
			'wpforms_process_complete',
			function ( $fields, $entry, $form_data, $entry_id ) use ( $manager ) {
				try {
					if ( ! is_array( $fields ) ) {
						return;
					}

					$skip_types = array( 'divider', 'html', 'pagebreak', 'section', 'captcha', 'entry-preview' );
					$clean      = array();
					$labels     = array();
					$config     = isset( $form_data['fields'] ) && is_array( $form_data['fields'] ) ? $form_data['fields'] : array();

					foreach ( $fields as $field ) {
						if ( ! is_array( $field ) ) {
							continue;
						}
						$type = isset( $field['type'] ) ? strtolower( (string) $field['type'] ) : '';
						if ( in_array( $type, $skip_types, true ) ) {
							continue;
						}

						$name = isset( $field['name'] ) ? trim( (string) $field['name'] ) : '';
						if ( '' === $name ) {
							$name = isset( $field['id'] ) ? 'field_' . (string) $field['id'] : '';
						}
						if ( '' === $name || 'submit' === $name ) {
							continue;
						}

						$value          = isset( $field['value'] ) ? $field['value'] : '';
						$clean[ $name ] = $value;
						$field_id       = isset( $field['id'] ) ? (string) $field['id'] : $name;
						if ( isset( $config[ $field_id ]['label'] ) && '' !== (string) $config[ $field_id ]['label'] ) {
							$labels[ $name ] = (string) $config[ $field_id ]['label'];
						}
					}

					$form_id = isset( $form_data['id'] ) ? (string) $form_data['id'] : '';
					$title   = isset( $form_data['settings']['form_title'] ) && '' !== $form_data['settings']['form_title']
						? (string) $form_data['settings']['form_title']
						/* translators: %s: WPForms form ID. */
						: sprintf( __( 'WPForms #%s', 'wp-sheets-universal-sync' ), $form_id );

					$manager->handle_submission( $this->get_slug(), $this->normalize( $form_id, $title, $clean, '', $labels, (string) $entry_id ) );
				} catch ( Throwable $e ) {
					// Never break the form submission for the visitor.
					unset( $e );
				}
			},
			10,
			4
		);
	}
}
