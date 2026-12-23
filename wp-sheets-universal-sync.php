<?php
/**
 * Plugin Name: WP Sheets Universal Sync
 * Plugin URI:  https://codaksh.com/
 * Description: Syncs form submissions from Contact Form 7, Elementor Pro Forms, WPForms, Gravity Forms and Ninja Forms to Google Sheets in real time.
 * Version:     1.9.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:      The Codaksh Dev
 * Author URI:  https://codaksh.com/
 * Support:     info@codaksh.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-sheets-universal-sync
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPSUS_VERSION', '1.9.0' );
define( 'WPSUS_PLUGIN_FILE', __FILE__ );
define( 'WPSUS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPSUS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Core files.
require_once WPSUS_PLUGIN_DIR . 'includes/interface-wpsus-form-provider.php';
require_once WPSUS_PLUGIN_DIR . 'includes/abstract-wpsus-provider.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-license.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-sync-log.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-retry-queue.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-entries.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-system-log.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-ai.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-google-oauth.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-google-sheets.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-sync-engine.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-form-manager.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-settings.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-admin-ui.php';
require_once WPSUS_PLUGIN_DIR . 'includes/class-wpsus-plugin.php';

// Form provider adapters.
require_once WPSUS_PLUGIN_DIR . 'includes/providers/class-wpsus-provider-cf7.php';
require_once WPSUS_PLUGIN_DIR . 'includes/providers/class-wpsus-provider-elementor.php';
require_once WPSUS_PLUGIN_DIR . 'includes/providers/class-wpsus-provider-wpforms.php';
require_once WPSUS_PLUGIN_DIR . 'includes/providers/class-wpsus-provider-gravityforms.php';
require_once WPSUS_PLUGIN_DIR . 'includes/providers/class-wpsus-provider-ninjaforms.php';

register_activation_hook( __FILE__, array( 'WPSUS_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPSUS_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WPSUS_Plugin', 'maybe_upgrade' ), 5 );
add_action( 'plugins_loaded', array( 'WPSUS_Plugin', 'instance' ) );
add_action( 'wp_initialize_site', array( 'WPSUS_Plugin', 'activate_new_site' ), 20 );
