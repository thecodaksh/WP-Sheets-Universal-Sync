<?php
/**
 * Main plugin bootstrap.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WPSUS_Plugin {

	/**
	 * Single instance.
	 *
	 * @var WPSUS_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Settings screen handler.
	 *
	 * @var WPSUS_Settings
	 */
	private $settings;

	/**
	 * Admin UI handler.
	 *
	 * @var WPSUS_Admin_UI
	 */
	private $admin_ui;

	/**
	 * Sync engine.
	 *
	 * @var WPSUS_Sync_Engine
	 */
	private $engine;

	/**
	 * Form manager.
	 *
	 * @var WPSUS_Form_Manager
	 */
	private $manager;

	/**
	 * Get the instance.
	 *
	 * @return WPSUS_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		new WPSUS_Google_OAuth();
		$this->engine   = new WPSUS_Sync_Engine();
		$this->manager  = new WPSUS_Form_Manager( $this->engine );
		$this->settings = new WPSUS_Settings( $this->manager );
		$this->admin_ui = new WPSUS_Admin_UI( $this->settings, $this->manager );

		$this->manager->register_default_providers();
		$this->manager->init();
	}

	/**
	 * Get the form manager.
	 *
	 * @return WPSUS_Form_Manager
	 */
	public function get_manager() {
		return $this->manager;
	}

	/**
	 * Activation: create the log table and default options.
	 *
	 * On a multisite network activation, run the setup once for every existing site.
	 *
	 * @param bool $network_wide True when the plugin is activated for the whole network.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			if ( is_array( $site_ids ) && ! empty( $site_ids ) ) {
				foreach ( $site_ids as $site_id ) {
					switch_to_blog( (int) $site_id );
					self::activate_site();
					restore_current_blog();
				}
				return;
			}
		}

		self::activate_site();
	}

	/**
	 * Activation setup for the current site: signing key, log table, default options.
	 *
	 * @return void
	 */
	private static function activate_site() {
		WPSUS_Sync_Log::ensure_key();
		WPSUS_Sync_Log::create_table();
		WPSUS_Settings::set_defaults();
		update_option( WPSUS_Settings::WIZARD_OPTION, array( 'completed' => 0, 'step' => 1 ), false );

		WPSUS_Retry_Queue::init();
		WPSUS_Retry_Queue::create_table();
		update_option( WPSUS_Retry_Queue::DB_OPTION, WPSUS_Retry_Queue::DB_VERSION, false );
		WPSUS_Retry_Queue::schedule();

		WPSUS_Entries::create_table();
	}

	/**
	 * Multisite: set up a new site when it is created after network activation.
	 *
	 * @param WP_Site $site New site object.
	 * @return void
	 */
	public static function activate_new_site( $site ) {
		if ( ! is_multisite() || ! is_object( $site ) || empty( $site->id ) ) {
			return;
		}

		switch_to_blog( (int) $site->id );
		self::activate_site();
		restore_current_blog();
	}

	/**
	 * Upgrade the log table and register system error listeners.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		WPSUS_Sync_Log::maybe_upgrade();
		WPSUS_Retry_Queue::init();
		WPSUS_Retry_Queue::maybe_upgrade();
		WPSUS_Entries::maybe_upgrade();
		WPSUS_System_Log::init();
	}

	/**
	 * Deactivation: nothing stored is removed here. Data is removed on uninstall.
	 *
	 * @return void
	 */
	public static function deactivate() {
		WPSUS_Retry_Queue::unschedule();
	}
}
