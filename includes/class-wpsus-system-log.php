<?php
/**
 * System error logger.
 *
 * Captures errors from other parts of the site and writes them to the signed
 * sync log: email/SMTP failures, form validation failures, plugin fatal errors
 * and failed admin logins. It is read-only: it never changes form behaviour.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_System_Log {

	/**
	 * Register listeners. Safe to call once on every request.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_mail_failed' ), 10, 1 );
		add_action( 'wp_login_failed', array( __CLASS__, 'on_login_failed' ), 10, 1 );
		add_action( 'wpcf7_submit', array( __CLASS__, 'on_cf7_submit' ), 10, 2 );
		add_action( 'wpcf7_mail_failed', array( __CLASS__, 'on_cf7_mail_failed' ), 10, 1 );
		add_action( 'elementor_pro/forms/validation', array( __CLASS__, 'on_elementor_validation' ), 10, 2 );
		add_action( 'wpforms_process_errors', array( __CLASS__, 'on_wpforms_errors' ), 10, 2 );
		add_filter( 'gform_validation', array( __CLASS__, 'on_gform_validation' ), 10, 1 );

		// Other plugins or code can log errors with: do_action( 'wpsus_log_system_error', $message, $source, $provider, $title ).
		add_action( 'wpsus_log_system_error', array( __CLASS__, 'log_external' ), 10, 4 );

		register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
	}

	/**
	 * Write one failed system entry. Never throws.
	 *
	 * @param string $source   Source slug.
	 * @param string $provider Short provider slug.
	 * @param string $title    Short title.
	 * @param string $message  Error message.
	 * @return void
	 */
	private static function add( $source, $provider, $title, $message ) {
		try {
			$source   = sanitize_key( (string) $source );
			$provider = sanitize_key( (string) $provider );

			// One system log row per IP, source, and provider per minute. Stops visitors and bots from flooding the log.
			$ip           = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
			$throttle_key = 'wpsus_syslog_t_' . md5( $source . '|' . $provider . '|' . $ip );
			if ( false !== get_transient( $throttle_key ) ) {
				return;
			}
			set_transient( $throttle_key, 1, 60 );

			$message = trim( wp_strip_all_tags( (string) $message ) );
			if ( '' === $message ) {
				$message = __( 'Unknown error.', 'wp-sheets-universal-sync' );
			}
			$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 1900 ) : substr( $message, 0, 1900 );

			WPSUS_Sync_Log::add(
				array(
					'source'         => $source,
					'form_provider'  => $provider,
					'form_title'     => $title,
					'status'         => 'failed',
					'message'        => $message,
				)
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * External logging helper.
	 *
	 * @param string $message  Error message.
	 * @param string $source   Source slug.
	 * @param string $provider Provider slug.
	 * @param string $title    Title.
	 * @return void
	 */
	public static function log_external( $message, $source = 'plugin', $provider = '', $title = '' ) {
		self::add( $source, $provider, '' !== $title ? $title : __( 'External error', 'wp-sheets-universal-sync' ), $message );
	}

	/**
	 * Any wp_mail() failure, from any plugin (SMTP plugin, CF7, WordPress core).
	 *
	 * @param WP_Error $error Mail error.
	 * @return void
	 */
	public static function on_mail_failed( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return;
		}
		$message = $error->get_error_message();
		$code    = $error->get_error_code();
		if ( '' !== (string) $code ) {
			$message = '[' . $code . '] ' . $message;
		}
		self::add( 'smtp', 'smtp', __( 'Email delivery failed', 'wp-sheets-universal-sync' ), $message );
	}

	/**
	 * Failed WordPress login attempts.
	 *
	 * @param string $username Submitted username.
	 * @return void
	 */
	public static function on_login_failed( $username ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

		// One failed-login log row per IP per minute. Stops log flooding from bots.
		$throttle_key = 'wpsus_login_fail_t_' . md5( $ip );
		if ( false !== get_transient( $throttle_key ) ) {
			return;
		}
		set_transient( $throttle_key, 1, 60 );

		$user = sanitize_text_field( (string) $username );
		$text = sprintf(
			/* translators: 1: username, 2: IP address or empty. */
			__( 'Failed login for "%1$s"%2$s.', 'wp-sheets-universal-sync' ),
			'' !== $user ? $user : __( '(empty)', 'wp-sheets-universal-sync' ),
			'' !== $ip ? ' ' . sprintf( __( 'from IP %s', 'wp-sheets-universal-sync' ), $ip ) : ''
		);
		self::add( 'security', 'wordpress', __( 'Login failed', 'wp-sheets-universal-sync' ), $text );
	}

	/**
	 * Contact Form 7 submit result: log validation and other failures, skip mail_sent.
	 *
	 * @param mixed $contact_form CF7 form object.
	 * @param mixed $result       CF7 result array.
	 * @return void
	 */
	public static function on_cf7_submit( $contact_form, $result ) {
		try {
			if ( ! is_array( $result ) ) {
				return;
			}
			$status = isset( $result['status'] ) ? (string) $result['status'] : '';
			if ( '' === $status || 'mail_sent' === $status ) {
				return;
			}

			$title = ( is_object( $contact_form ) && method_exists( $contact_form, 'title' ) ) ? (string) $contact_form->title() : __( 'Contact Form 7', 'wp-sheets-universal-sync' );
			$id    = ( is_object( $contact_form ) && method_exists( $contact_form, 'id' ) ) ? (string) $contact_form->id() : '';

			$details = array();
			if ( ! empty( $result['invalid_fields'] ) && is_array( $result['invalid_fields'] ) ) {
				foreach ( $result['invalid_fields'] as $field => $data ) {
					$reason    = ( is_array( $data ) && ! empty( $data['reason'] ) ) ? (string) $data['reason'] : __( 'invalid value', 'wp-sheets-universal-sync' );
					$details[] = sanitize_text_field( (string) $field ) . ': ' . sanitize_text_field( $reason );
				}
			}

			$message = sprintf(
				/* translators: %s: CF7 result status. */
				__( 'Contact Form 7 did not send the form. Status: %s.', 'wp-sheets-universal-sync' ),
				$status
			);
			if ( ! empty( $details ) ) {
				$message .= ' ' . implode( '; ', array_slice( $details, 0, 10 ) );
			}

			self::add( 'forms', 'cf7', $title . ( '' !== $id ? ' (#' . $id . ')' : '' ), $message );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Contact Form 7 mail failure.
	 *
	 * @param mixed $contact_form CF7 form object.
	 * @return void
	 */
	public static function on_cf7_mail_failed( $contact_form ) {
		$title = ( is_object( $contact_form ) && method_exists( $contact_form, 'title' ) ) ? (string) $contact_form->title() : __( 'Contact Form 7', 'wp-sheets-universal-sync' );
		self::add( 'forms', 'cf7', $title, __( 'Contact Form 7 could not send the email. Check the Email / SMTP log entry for the mail error.', 'wp-sheets-universal-sync' ) );
	}

	/**
	 * Elementor Pro Forms validation errors.
	 *
	 * @param mixed $record       Elementor form record.
	 * @param mixed $ajax_handler Elementor ajax handler.
	 * @return void
	 */
	public static function on_elementor_validation( $record, $ajax_handler ) {
		try {
			$errors = array();
			if ( is_object( $ajax_handler ) ) {
				if ( method_exists( $ajax_handler, 'get_errors' ) ) {
					$errors = $ajax_handler->get_errors();
				} elseif ( property_exists( $ajax_handler, 'errors' ) ) {
					$errors = $ajax_handler->errors; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- third-party property.
				}
			}
			if ( empty( $errors ) ) {
				return;
			}

			$title = __( 'Elementor Form', 'wp-sheets-universal-sync' );
			if ( is_object( $record ) && method_exists( $record, 'get_form_settings' ) ) {
				$name = $record->get_form_settings( 'form_name' );
				if ( ! empty( $name ) ) {
					$title = (string) $name;
				}
			}

			$text = wp_json_encode( $errors );
			self::add(
				'forms',
				'elementor',
				$title,
				/* translators: %s: validation error details. */
				sprintf( __( 'Elementor form validation failed: %s', 'wp-sheets-universal-sync' ), is_string( $text ) ? $text : '' )
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * WPForms validation errors.
	 *
	 * @param mixed $errors    WPForms field errors.
	 * @param mixed $form_data WPForms form data.
	 * @return void
	 */
	public static function on_wpforms_errors( $errors, $form_data ) {
		try {
			if ( empty( $errors ) || ! is_array( $errors ) ) {
				return;
			}
			$parts = array();
			foreach ( $errors as $field => $messages ) {
				if ( is_array( $messages ) ) {
					$messages = implode( ' ', array_filter( array_map( 'strval', $messages ) ) );
				}
				$text = trim( wp_strip_all_tags( (string) $messages ) );
				if ( '' !== $text ) {
					$parts[] = (string) $field . ': ' . $text;
				}
			}
			if ( empty( $parts ) ) {
				return;
			}

			$title = isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : __( 'WPForms', 'wp-sheets-universal-sync' );
			self::add(
				'forms',
				'wpforms',
				$title,
				/* translators: %s: validation error details. */
				sprintf( __( 'WPForms validation failed: %s', 'wp-sheets-universal-sync' ), implode( '; ', array_slice( $parts, 0, 10 ) ) )
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Gravity Forms validation failure. Filter must return the result unchanged.
	 *
	 * @param mixed $validation_result Validation result array.
	 * @return mixed
	 */
	public static function on_gform_validation( $validation_result ) {
		try {
			if ( is_array( $validation_result ) && isset( $validation_result['is_valid'] ) && ! $validation_result['is_valid'] ) {
				$title = isset( $validation_result['form']['title'] ) ? (string) $validation_result['form']['title'] : __( 'Gravity Forms', 'wp-sheets-universal-sync' );
				$text  = '';
				if ( ! empty( $validation_result['field_errors'] ) && is_array( $validation_result['field_errors'] ) ) {
					$parts = array();
					foreach ( $validation_result['field_errors'] as $field_id => $field_error ) {
						$msg = is_array( $field_error ) && ! empty( $field_error['message'] ) ? (string) $field_error['message'] : __( 'invalid value', 'wp-sheets-universal-sync' );
						$parts[] = 'field ' . $field_id . ': ' . sanitize_text_field( $msg );
					}
					$text = ' ' . implode( '; ', array_slice( $parts, 0, 10 ) );
				}
				self::add( 'forms', 'gravityforms', $title, __( 'Gravity Forms validation failed.', 'wp-sheets-universal-sync' ) . $text );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		return $validation_result;
	}

	/**
	 * Capture fatal PHP errors that point to this plugin.
	 *
	 * @return void
	 */
	public static function on_shutdown() {
		try {
			$error = error_get_last();
			if ( ! is_array( $error ) || ! isset( $error['type'], $error['message'] ) ) {
				return;
			}
			$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
			if ( ! in_array( (int) $error['type'], $fatal_types, true ) ) {
				return;
			}
			$file = isset( $error['file'] ) ? (string) $error['file'] : '';
			if ( false === strpos( $file, 'wp-sheets-universal-sync' ) && false === strpos( (string) $error['message'], 'wp-sheets-universal-sync' ) ) {
				return;
			}
			$where = '' !== $file ? ' (' . basename( $file ) . ( isset( $error['line'] ) ? ':' . (int) $error['line'] : '' ) . ')' : '';
			self::add( 'plugin', 'plugin', __( 'PHP fatal error', 'wp-sheets-universal-sync' ), (string) $error['message'] . $where );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}
}
