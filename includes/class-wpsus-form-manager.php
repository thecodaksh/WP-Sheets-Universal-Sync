<?php
/**
 * Form manager: holds providers and routes submissions to the sync engine.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSUS_Form_Manager {

	/**
	 * Registered providers keyed by slug.
	 *
	 * @var WPSUS_Form_Provider_Interface[]
	 */
	private $providers = array();

	/**
	 * Sync engine.
	 *
	 * @var WPSUS_Sync_Engine
	 */
	private $engine;

	/**
	 * Constructor.
	 *
	 * @param WPSUS_Sync_Engine $engine Sync engine.
	 */
	public function __construct( WPSUS_Sync_Engine $engine ) {
		$this->engine = $engine;
	}

	/**
	 * Register the built-in providers. Add-ons can add more with the
	 * "wpsus_register_providers" action (receive this manager).
	 *
	 * @return void
	 */
	public function register_default_providers() {
		$classes = array(
			'WPSUS_Provider_CF7',
			'WPSUS_Provider_Elementor',
			'WPSUS_Provider_WPForms',
			'WPSUS_Provider_GravityForms',
			'WPSUS_Provider_NinjaForms',
		);

		foreach ( $classes as $class_name ) {
			if ( class_exists( $class_name ) ) {
				$this->add_provider( new $class_name() );
			}
		}

		do_action( 'wpsus_register_providers', $this );
	}

	/**
	 * Add one provider.
	 *
	 * @param WPSUS_Form_Provider_Interface $provider Provider instance.
	 * @return void
	 */
	public function add_provider( WPSUS_Form_Provider_Interface $provider ) {
		$this->providers[ $provider->get_slug() ] = $provider;
	}

	/**
	 * All providers.
	 *
	 * @return WPSUS_Form_Provider_Interface[]
	 */
	public function get_providers() {
		return $this->providers;
	}

	/**
	 * Provider slug => label list for the admin select box.
	 *
	 * @return array<string,string>
	 */
	public function get_provider_choices() {
		$choices = array();
		foreach ( $this->providers as $slug => $provider ) {
			$choices[ $slug ] = $provider->get_label();
		}
		return $choices;
	}

	/**
	 * Providers whose form plugin is active on this site.
	 *
	 * @return array<string,string> Slug => label.
	 */
	public function get_active_providers() {
		$active = array();
		foreach ( $this->providers as $slug => $provider ) {
			try {
				if ( $provider->is_available() ) {
					$active[ $slug ] = $provider->get_label();
				}
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
		return $active;
	}

	/**
	 * Pick the form provider to preselect in a new rule.
	 *
	 * One active plugin: use it. Several active plugins: use the provider from
	 * the latest sync log entry when it is still active. Otherwise return ''.
	 *
	 * @return string Provider slug or empty string.
	 */
	public function detect_provider() {
		$active = $this->get_active_providers();
		if ( empty( $active ) ) {
			return '';
		}
		if ( 1 === count( $active ) ) {
			return (string) key( $active );
		}

		$logs = WPSUS_Sync_Log::get_logs( 15 );
		foreach ( (array) $logs as $log ) {
			$slug = isset( $log->form_provider ) ? (string) $log->form_provider : '';
			if ( '' !== $slug && isset( $active[ $slug ] ) ) {
				return $slug;
			}
		}
		return '';
	}

	/**
	 * Provider choices for rule forms. Active plugins come first and are marked.
	 *
	 * @return array<string,string>
	 */
	public function get_rule_provider_choices() {
		$active  = $this->get_active_providers();
		$choices = array();
		$others  = array();
		foreach ( $this->get_provider_choices() as $slug => $label ) {
			if ( isset( $active[ $slug ] ) ) {
				/* translators: %s: form plugin name. */
				$choices[ $slug ] = sprintf( __( '%s (active)', 'wp-sheets-universal-sync' ), $label );
			} else {
				$others[ $slug ] = $label;
			}
		}
		return $choices + $others;
	}

	/**
	 * Hook only the providers whose form plugin is active.
	 *
	 * @return void
	 */
	public function init() {
		foreach ( $this->providers as $provider ) {
			try {
				if ( $provider->is_available() ) {
					$provider->register_hooks( $this );
				}
			} catch ( Throwable $e ) {
				// A broken provider must not stop the rest of the site.
				unset( $e );
			}
		}
	}

	/**
	 * Receives normalized submissions from providers.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $submission    Normalized submission.
	 * @return void
	 */
	public function handle_submission( $provider_slug, array $submission ) {
		try {
			if ( $this->is_rate_limited( $provider_slug ) ) {
				return;
			}
			$this->engine->process( $provider_slug, $submission );
		} catch ( Throwable $e ) {
			$this->log_failure( $provider_slug, $submission, $e->getMessage() );
		}
	}

	/**
	 * Limit public form submissions per IP and provider. The form itself still
	 * submits. Extra events are skipped before they reach the API or retry queue.
	 *
	 * @param string $provider_slug Provider slug.
	 * @return bool True when the request must be skipped.
	 */
	private function is_rate_limited( $provider_slug ) {
		$limit = (int) apply_filters( 'wpsus_submission_rate_limit', 100 );
		if ( $limit <= 0 ) {
			return false;
		}
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$window = 5 * MINUTE_IN_SECONDS;
		$key    = 'wpsus_rl_' . md5( sanitize_key( (string) $provider_slug ) . '|' . $ip );
		$count  = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, $window );
		return false;
	}

	/**
	 * Receives an edited entry from a provider. Updates the matching sheet row
	 * through the rule lookup column. Never appends a new row.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $submission    Normalized submission with entry_id.
	 * @return void
	 */
	public function handle_update( $provider_slug, array $submission ) {
		try {
			$this->engine->process_update( $provider_slug, $submission );
		} catch ( Throwable $e ) {
			$this->log_failure( $provider_slug, $submission, $e->getMessage() );
		}
	}

	/**
	 * Receives a deleted entry from a provider. Deletes the matching sheet row
	 * through the rule lookup column.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $submission    Normalized submission with entry_id.
	 * @return void
	 */
	public function handle_delete( $provider_slug, array $submission ) {
		try {
			$this->engine->process_delete( $provider_slug, $submission );
		} catch ( Throwable $e ) {
			$this->log_failure( $provider_slug, $submission, $e->getMessage() );
		}
	}

	/**
	 * Write one failed log row when an engine call throws.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $submission    Submission.
	 * @param string $message       Error message.
	 * @return void
	 */
	private function log_failure( $provider_slug, array $submission, $message ) {
		WPSUS_Sync_Log::add(
			array(
				'form_provider' => $provider_slug,
				'form_id'       => isset( $submission['form_id'] ) ? $submission['form_id'] : '',
				'form_title'    => isset( $submission['form_title'] ) ? $submission['form_title'] : '',
				'status'        => 'failed',
				'message'       => $message,
			)
		);
	}
}
