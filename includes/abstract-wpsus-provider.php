<?php
/**
 * Shared helpers for form providers.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class WPSUS_Abstract_Provider implements WPSUS_Form_Provider_Interface {

	/**
	 * List the forms of this plugin for the admin form picker.
	 *
	 * @return array<int,array{id:string,title:string}>
	 */
	public function get_forms() {
		return array();
	}

	/**
	 * List the fields of one form for the admin field picker.
	 *
	 * Each item has the field key (used as the submission key) and the field
	 * label (shown to the user and used as the sheet header).
	 *
	 * @param string $form_id Form identifier in the source plugin.
	 * @return array<int,array{key:string,label:string}>
	 */
	public function get_form_fields( $form_id ) {
		return array();
	}

	/**
	 * Clean a raw field list: drop empty keys, clean labels, remove duplicates.
	 *
	 * @param array $fields Raw rows with key and label.
	 * @return array<int,array{key:string,label:string}>
	 */
	protected function clean_field_list( array $fields ) {
		$clean = array();
		$seen  = array();
		foreach ( $fields as $field ) {
			$key = isset( $field['key'] ) ? trim( (string) $field['key'] ) : '';
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$label        = isset( $field['label'] ) ? trim( wp_strip_all_tags( (string) $field['label'] ) ) : '';
			if ( '' === $label ) {
				$label = $key;
			}
			$clean[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}
		return $clean;
	}

	/**
	 * Build the normalized submission array.
	 *
	 * Standard shape:
	 * [
	 *   'form_provider' => 'cf7',
	 *   'form_id'       => '12',
	 *   'form_title'    => 'Contact form 1',
	 *   'submitted_at'  => '2026-12-15T10:00:00+00:00',
	 *   'page_url'      => 'https://example.com/contact/',
	 *   'fields'        => [ 'your-name' => 'Jane' ],
	 *   'field_labels'  => [ 'your-name' => 'Your Name' ],
	 *   'entry_id'      => '123',
	 * ]
	 *
	 * @param string|int $form_id    Form identifier in the source plugin.
	 * @param string     $form_title Form title.
	 * @param array      $fields     Raw field key => value pairs.
	 * @param string     $page_url   Page URL, optional.
	 * @param array      $labels     Field key => field label, optional.
	 * @param string     $entry_id   Form plugin entry ID, optional. Used for the row key.
	 * @return array
	 */
	protected function normalize( $form_id, $form_title, $fields, $page_url = '', $labels = array(), $entry_id = '' ) {
		$clean_fields = array();
		$clean_labels = array();

		foreach ( (array) $fields as $key => $value ) {
			$key = trim( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			$clean_fields[ $key ] = $this->stringify_value( $value );
			if ( isset( $labels[ $key ] ) ) {
				$label = trim( wp_strip_all_tags( (string) $labels[ $key ] ) );
				if ( '' !== $label ) {
					$clean_labels[ $key ] = $label;
				}
			}
		}

		if ( '' === $page_url ) {
			$page_url = $this->current_page_url();
		}

		return array(
			'form_provider' => $this->get_slug(),
			'form_id'       => (string) $form_id,
			'form_title'    => (string) $form_title,
			'submitted_at'  => gmdate( 'c' ),
			'page_url'      => esc_url_raw( $page_url ),
			'fields'        => $clean_fields,
			'field_labels'  => $clean_labels,
			'entry_id'      => (string) $entry_id,
		);
	}

	/**
	 * Convert any field value (string, number, array, nested array) to a safe string.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	protected function stringify_value( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			$flat = array();
			$this->flatten_values( $value, $flat );
			return trim( wp_strip_all_tags( implode( ', ', $flat ) ) );
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		return trim( wp_strip_all_tags( (string) $value ) );
	}

	/**
	 * Flatten nested arrays and objects into a list of scalar strings.
	 *
	 * @param mixed $value Value to walk.
	 * @param array $flat  Output list (by reference).
	 * @return void
	 */
	private function flatten_values( $value, array &$flat ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( $value as $item ) {
				$this->flatten_values( $item, $flat );
			}
			return;
		}

		if ( is_scalar( $value ) ) {
			$flat[] = (string) $value;
		}
	}

	/**
	 * Best-effort URL of the page that sent the request.
	 *
	 * @return string
	 */
	protected function current_page_url() {
		if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$referer = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
			if ( '' !== $referer ) {
				return $referer;
			}
		}

		if ( ! empty( $_SERVER['REQUEST_URI'] ) ) {
			return esc_url_raw( home_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		}

		return '';
	}
}
