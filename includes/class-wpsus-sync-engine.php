<?php
/**
 * Sync engine: matches submissions to rules, builds rows and sends them.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Sync_Engine {

	/**
	 * Google Sheets connection.
	 *
	 * @var WPSUS_Google_Sheets
	 */
	private $sheets;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->sheets = new WPSUS_Google_Sheets();
	}

	/**
	 * Process one normalized submission.
	 *
	 * This method never throws to the caller; all failures go to the sync log.
	 *
	 * @param string $provider_slug Provider slug, e.g. "cf7".
	 * @param array  $submission    Normalized submission.
	 * @return void
	 */
	public function process( $provider_slug, array $submission ) {
		$provider_slug = sanitize_key( $provider_slug );
		$rules         = get_option( 'wpsus_rules', array() );

		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return;
		}

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
				continue;
			}
			if ( ! isset( $rule['provider'] ) || $provider_slug !== $rule['provider'] ) {
				continue;
			}
			if ( ! $this->form_matches( $rule, $submission ) ) {
				continue;
			}

			$this->sync_to_rule( $rule, $submission );
		}
	}

	/**
	 * Whether a rule applies to the given form.
	 *
	 * @param array $rule       Rule settings.
	 * @param array $submission Normalized submission.
	 * @return bool
	 */
	private function form_matches( array $rule, array $submission ) {
		$rule_form_id = isset( $rule['form_id'] ) ? trim( (string) $rule['form_id'] ) : '';

		if ( '' === $rule_form_id || '*' === $rule_form_id ) {
			return true;
		}

		$incoming = isset( $submission['form_id'] ) ? trim( (string) $submission['form_id'] ) : '';
		if ( $rule_form_id === $incoming ) {
			return true;
		}

		// Allow a comma separated list of form IDs: "12,15,20".
		$ids = array_map( 'trim', explode( ',', $rule_form_id ) );
		return in_array( $incoming, $ids, true );
	}

	/**
	 * Build the row and send it to one rule destination.
	 *
	 * @param array $rule       Rule settings.
	 * @param array $submission Normalized submission.
	 * @return void
	 */
	private function sync_to_rule( array $rule, array $submission ) {
		$spreadsheet_id = isset( $rule['spreadsheet_id'] ) ? trim( (string) $rule['spreadsheet_id'] ) : '';
		$sheet_pattern  = isset( $rule['sheet_name'] ) ? trim( (string) $rule['sheet_name'] ) : '';
		$sheet_name     = $this->resolve_sheet_name( $sheet_pattern, $submission );
		$provider       = isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '';
		$form_title     = isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '';
		$form_id        = isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '';
		$create_missing = ! empty( $rule['auto_create_tab'] );

		try {
			if ( '' === $spreadsheet_id || '' === $sheet_name ) {
				throw new Exception( __( 'Rule is missing Spreadsheet ID or Sheet name.', 'wp-sheets-universal-sync' ) );
			}

			$columns  = $this->build_columns( $rule, $submission );
			$auto_map = ! isset( $rule['auto_map'] ) || ! empty( $rule['auto_map'] );
			$extra    = array(
				'form_provider' => $provider,
				'form_title'    => $form_title,
				'form_id'       => $form_id,
			);

			if ( $auto_map ) {
				$result = $this->sheets->append_aligned_row(
					$spreadsheet_id,
					$sheet_name,
					$columns['headers'],
					$columns['values'],
					$extra,
					$create_missing
				);
			} else {
				$result = $this->sheets->append_row( $spreadsheet_id, $sheet_name, $columns['values'], $extra, $create_missing );
			}

			if ( is_wp_error( $result ) ) {
				throw new Exception( $result->get_error_message() );
			}

			WPSUS_Sync_Log::add(
				array(
					'form_provider'  => $provider,
					'form_id'        => $form_id,
					'form_title'     => $form_title,
					'spreadsheet_id' => $spreadsheet_id,
					'sheet_name'     => $sheet_name,
					'status'         => 'success',
					'message'        => __( 'Row appended successfully.', 'wp-sheets-universal-sync' ),
				)
			);
		} catch ( Throwable $e ) {
			WPSUS_Sync_Log::add(
				array(
					'form_provider'  => $provider,
					'form_id'        => $form_id,
					'form_title'     => $form_title,
					'spreadsheet_id' => $spreadsheet_id,
					'sheet_name'     => $sheet_name,
					'status'         => 'failed',
					'message'        => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Resolve the tab name from the rule pattern.
	 *
	 * Supports {form_title} and {form_id}, for example "{form_title} ({form_id})"
	 * becomes "admission-form (2faaceed)". Characters that Google does not allow in
	 * a tab name (: \ / ? * [ ]) become a hyphen. The result is limited to 100 characters.
	 *
	 * @param string $pattern    Rule Sheet / Tab name pattern.
	 * @param array  $submission Normalized submission.
	 * @return string
	 */
	private function resolve_sheet_name( $pattern, array $submission ) {
		$pattern = trim( (string) $pattern );
		if ( '' === $pattern || false === stripos( $pattern, '{' ) ) {
			return $pattern;
		}

		$form_title = isset( $submission['form_title'] ) ? trim( (string) $submission['form_title'] ) : '';
		$form_id    = isset( $submission['form_id'] ) ? trim( (string) $submission['form_id'] ) : '';

		$name = str_ireplace(
			array( '{form_title}', '{form_id}' ),
			array( $form_title, $form_id ),
			$pattern
		);

		// Any other {placeholder} is not supported in a tab name.
		$name = preg_replace( '/\{[a-z_]+\}/i', '', $name );

		// Google does not allow these characters in tab names.
		$name = str_replace( array( ':', '\\', '/', '?', '*', '[', ']' ), '-', (string) $name );
		$name = trim( preg_replace( '/\s+/', ' ', (string) $name ) );

		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, 100 );
		} else {
			$name = substr( $name, 0, 100 );
		}
		$name = trim( $name );

		if ( '' === $name || ! preg_match( '/[\p{L}\p{N}]/u', $name ) ) {
			$name = '' !== $form_id ? 'Form ' . $form_id : 'Form';
		}

		return $name;
	}

	/**
	 * Build the ordered column headers and row values from a rule and submission.
	 *
	 * @param array $rule       Rule settings.
	 * @param array $submission Normalized submission.
	 * @return array{headers:array,values:array}
	 */
	private function build_columns( array $rule, array $submission ) {
		$fields  = isset( $submission['fields'] ) && is_array( $submission['fields'] ) ? $submission['fields'] : array();
		$headers = array();
		$values  = array();
		$mapping = isset( $rule['mapping'] ) && is_array( $rule['mapping'] ) ? $rule['mapping'] : array();

		// Automatic columns.
		if ( ! empty( $rule['include_timestamp'] ) ) {
			$headers[] = 'Submitted At';
			$values[]  = isset( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : gmdate( 'c' );
		}
		if ( ! empty( $rule['include_page_url'] ) ) {
			$headers[] = 'Page URL';
			$values[]  = isset( $submission['page_url'] ) ? (string) $submission['page_url'] : '';
		}
		if ( ! empty( $rule['include_form_source'] ) ) {
			$headers[] = 'Form Source';
			$provider  = isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '';
			$source    = isset( $submission['form_title'] ) && '' !== $submission['form_title'] ? $submission['form_title'] : $provider;
			$values[]  = trim( (string) $source . ' (' . ( isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '' ) . ')' );
		}

		$added = 0;
		foreach ( $mapping as $map ) {
			if ( ! is_array( $map ) || empty( $map['target'] ) ) {
				continue;
			}
			$source = isset( $map['source'] ) ? trim( (string) $map['source'] ) : '';
			if ( '' === $source ) {
				continue;
			}
			$headers[] = trim( (string) $map['target'] );
			$values[]  = $this->resolve_value( $source, $fields, $submission );
			$added++;
		}

		// No mapping configured: send every field in its own column.
		// Use the form field label as the header when the provider gives one.
		if ( 0 === $added ) {
			$labels = isset( $submission['field_labels'] ) && is_array( $submission['field_labels'] ) ? $submission['field_labels'] : array();
			foreach ( $fields as $key => $value ) {
				$key    = trim( (string) $key );
				$header = isset( $labels[ $key ] ) && '' !== trim( (string) $labels[ $key ] ) ? trim( (string) $labels[ $key ] ) : $key;
				// Two fields can share a label. Keep the second one separate.
				if ( in_array( $header, $headers, true ) ) {
					$header = $header . ' (' . $key . ')';
				}
				$headers[] = $header;
				$values[]  = (string) $value;
			}
		}

		// Optional AI summary column. A failure never stops the row; the cell stays empty.
		if ( ! empty( $rule['include_ai_summary'] ) ) {
			$summary = '';
			if ( WPSUS_AI::is_ready() ) {
				$result = WPSUS_AI::summarize( $fields, isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '' );
				if ( ! is_wp_error( $result ) ) {
					$summary = (string) $result;
				}
			}
			$headers[] = 'AI Summary';
			$values[]  = $summary;
		}

		return array(
			'headers' => $headers,
			'values'  => $values,
		);
	}

	/**
	 * Resolve one mapped value. Supports {placeholders} and field keys.
	 *
	 * @param string $source     Field key or {placeholder}.
	 * @param array  $fields     Submission fields.
	 * @param array  $submission Normalized submission.
	 * @return string
	 */
	private function resolve_value( $source, array $fields, array $submission ) {
		if ( preg_match( '/^\{([a-z_]+)\}$/', $source, $matches ) ) {
			switch ( $matches[1] ) {
				case 'timestamp':
					return isset( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : '';
				case 'page_url':
					return isset( $submission['page_url'] ) ? (string) $submission['page_url'] : '';
				case 'form_title':
					return isset( $submission['form_title'] ) ? (string) $submission['form_title'] : '';
				case 'form_provider':
					return isset( $submission['form_provider'] ) ? (string) $submission['form_provider'] : '';
				case 'form_id':
					return isset( $submission['form_id'] ) ? (string) $submission['form_id'] : '';
				case 'site_url':
					return home_url( '/' );
				default:
					return '';
			}
		}

		if ( array_key_exists( $source, $fields ) ) {
			return (string) $fields[ $source ];
		}

		return '';
	}
}
