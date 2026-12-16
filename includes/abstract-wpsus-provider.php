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
	 * ]
	 *
	 * @param string|int $form_id    Form identifier in the source plugin.
	 * @param string     $form_title Form title.
	 * @param array      $fields     Raw field key => value pairs.
	 * @param string     $page_url   Page URL, optional.
	 * @return array
	 */
	protected function normalize( $form_id, $form_title, $fields, $page_url = '' ) {
		$clean_fields = array();

		foreach ( (array) $fields as $key => $value ) {
			$key = trim( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			$clean_fields[ $key ] = $this->stringify_value( $value );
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
			array_walk_recursive(
				$value,
				static function ( $item ) use ( &$flat ) {
					if ( is_scalar( $item ) ) {
						$flat[] = (string) $item;
					}
				}
			);
			return trim( wp_strip_all_tags( implode( ', ', $flat ) ) );
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		return trim( wp_strip_all_tags( (string) $value ) );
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
