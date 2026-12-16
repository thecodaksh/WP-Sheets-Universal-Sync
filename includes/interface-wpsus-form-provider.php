<?php
/**
 * Form provider contract.
 *
 * Every form plugin integration implements this interface. A provider is
 * responsible for three things:
 * 1. Telling the manager whether the form plugin is active.
 * 2. Registering its own WordPress action hooks.
 * 3. Converting the plugin's raw submission data into the normalized array.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface WPSUS_Form_Provider_Interface {

	/**
	 * Unique provider slug, e.g. "cf7".
	 *
	 * @return string
	 */
	public function get_slug();

	/**
	 * Human readable provider name, e.g. "Contact Form 7".
	 *
	 * @return string
	 */
	public function get_label();

	/**
	 * Whether the form plugin is installed and active.
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * Register the WordPress hooks that listen for form submissions.
	 *
	 * @param WPSUS_Form_Manager $manager Manager that receives normalized submissions.
	 * @return void
	 */
	public function register_hooks( $manager );

	/**
	 * List the forms of this plugin for the admin form picker.
	 *
	 * @return array<int,array{id:string,title:string}>
	 */
	public function get_forms();
}
