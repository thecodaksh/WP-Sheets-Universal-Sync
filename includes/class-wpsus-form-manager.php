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
			$this->engine->process( $provider_slug, $submission );
		} catch ( Throwable $e ) {
			WPSUS_Sync_Log::add(
				array(
					'form_provider' => $provider_slug,
					'form_id'       => isset( $submission['form_id'] ) ? $submission['form_id'] : '',
					'form_title'    => isset( $submission['form_title'] ) ? $submission['form_title'] : '',
					'status'        => 'failed',
					'message'       => $e->getMessage(),
				)
			);
		}
	}
}
