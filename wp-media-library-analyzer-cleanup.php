<?php
/**
 * Plugin Name:       WP Media Library Analyzer & Cleanup
 * Plugin URI:        https://github.com/razuahammad55/-WordPress-Media-Library-Analyzer-Cleanup-Plugin
 * Description:       Scans the whole wp-content directory to find oversized images, unused media, orphaned files and missing attachments — with a safe, verified cleanup workflow.
 * Version:           1.0.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            razuahammad55
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wpmla
 * Domain Path:       /languages
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

define( 'WPMLA_VERSION', '1.0.1' );
define( 'WPMLA_PLUGIN_FILE', __FILE__ );
define( 'WPMLA_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPMLA_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoloads WPMLA_* classes from the includes/ directory.
 *
 * WPMLA_Scan_Runner -> includes/class-wpmla-scan-runner.php
 *
 * @param string $class Class name.
 * @return void
 */
function wpmla_autoload( $class ) {
	if ( 0 !== strpos( $class, 'WPMLA_' ) ) {
		return;
	}

	$file = 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
	$path = WPMLA_DIR . 'includes/' . $file;

	if ( is_readable( $path ) ) {
		require_once $path;
	}
}
spl_autoload_register( 'wpmla_autoload' );

/**
 * Returns the plugin settings merged with defaults.
 *
 * @param string|null $key Optional. Setting key.
 * @return mixed|array Setting value or the full settings array.
 */
function wpmla_get_setting( $key = null ) {
	return WPMLA_Settings::get( $key );
}

/**
 * Fires on plugin activation: creates tables, defaults and cron.
 */
register_activation_hook( __FILE__, array( 'WPMLA_Activator', 'activate' ) );

/**
 * Fires on plugin deactivation: removes the scheduled scan.
 */
register_deactivation_hook( __FILE__, array( 'WPMLA_Activator', 'deactivate' ) );

/**
 * Bootstraps the plugin once WordPress is loaded.
 *
 * @return void
 */
function wpmla_bootstrap() {
	// Create/upgrade tables when needed (activation does not run on update).
	WPMLA_Activator::maybe_upgrade();

	WPMLA_Settings::instance()->register();

	if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
		WPMLA_Ajax::instance()->register();
	}

	if ( is_admin() ) {
		WPMLA_Admin::instance()->register();
		WPMLA_Ajax::instance()->register();
	}

	// Scheduled (automatic) scans.
	add_action( 'wpmla_auto_scan', array( 'WPMLA_Scan_Runner', 'run_scheduled_scan' ) );
}
add_action( 'plugins_loaded', 'wpmla_bootstrap' );
