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
	 * @return void
	 */
	public static function activate() {
		WPSUS_Sync_Log::ensure_key();
		WPSUS_Sync_Log::create_table();
		WPSUS_Settings::set_defaults();
		update_option( WPSUS_Settings::WIZARD_OPTION, array( 'completed' => 0, 'step' => 1 ), false );
	}

	/**
	 * Upgrade the log table and register system error listeners.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		WPSUS_Sync_Log::maybe_upgrade();
		WPSUS_System_Log::init();
	}

	/**
	 * Deactivation: nothing stored is removed here. Data is removed on uninstall.
	 *
	 * @return void
	 */
	public static function deactivate() {
	}
}
