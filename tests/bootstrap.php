<?php
/**
 * PHPUnit bootstrap for WP Sheets Universal Sync.
 *
 * Runs the tests inside a real local WordPress install. The site database is
 * shared with the live site, so every test class restores options, logs, queue
 * rows and transients in tearDown().
 *
 * Set WPSUS_WP_ROOT to the folder that contains wp-load.php when the plugin
 * lives in a different place. Set WPSUS_TEST_HOST to match that site host.
 *
 * @package WP_Sheets_Universal_Sync
 */

if ( 'cli' !== PHP_SAPI && ! defined( 'WP_CLI' ) ) {
	exit;
}

$wp_root = getenv( 'WPSUS_WP_ROOT' );
if ( ! $wp_root ) {
	$wp_root = dirname( __DIR__, 4 );
}
$wp_load = rtrim( (string) $wp_root, '/\\' ) . '/wp-load.php';
if ( ! is_file( $wp_load ) ) {
	fwrite( STDERR, "wp-load.php was not found at {$wp_load}. Set WPSUS_WP_ROOT.\n" );
	exit( 1 );
}

if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
if ( ! defined( 'WP_USE_THEMES' ) ) {
	define( 'WP_USE_THEMES', false );
}

$test_host = getenv( 'WPSUS_TEST_HOST' );
if ( ! $test_host ) {
	$test_host = 'aishabai-college-of-education.local';
}

$_SERVER['HTTP_HOST']       = $test_host;
$_SERVER['SERVER_NAME']     = $test_host;
$_SERVER['REQUEST_URI']     = '/wp-admin/admin.php?page=wpsus-summary';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
$_SERVER['HTTP_REFERER']    = 'http://' . $test_host . '/contact/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

require_once $wp_load;

if ( ! class_exists( 'WPSUS_Sync_Engine' ) ) {
	require_once dirname( __DIR__ ) . '/wp-sheets-universal-sync.php';
}

// Admin helpers used by settings sanitizers (add_settings_error) and dbDelta.
if ( ! function_exists( 'add_settings_error' ) ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
}
if ( ! function_exists( 'wp_send_json_success' ) ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
}
if ( ! function_exists( 'dbDelta' ) ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
}

// Test classes: WPSUS\Tests\Unit\FooTest -> tests/Unit/FooTest.php.
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'WPSUS\\Tests\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) );
		$file     = __DIR__ . '/' . $relative . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

require_once __DIR__ . '/Support/globals.php';

\WPSUS\Tests\Support\FakeGoogle::install();
