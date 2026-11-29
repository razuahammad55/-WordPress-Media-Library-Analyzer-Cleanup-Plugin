<?php
/**
 * Uninstall handler: drops plugin tables, options and cron.
 *
 * Backup folders under wp-content/uploads/wpmla-backups are intentionally
 * left in place — they contain the administrator's own backups.
 *
 * @package WPMLA
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Scheduled scans.
wp_clear_scheduled_hook( 'wpmla_auto_scan' );

// Settings + bookkeeping options.
delete_option( 'wpmla_settings' );
delete_option( 'wpmla_db_version' );

// Custom tables.
$tables = array(
	$wpdb->prefix . 'wpmla_scans',
	$wpdb->prefix . 'wpmla_items',
	$wpdb->prefix . 'wpmla_refs',
	$wpdb->prefix . 'wpmla_index',
	$wpdb->prefix . 'wpmla_exclusions',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from $wpdb->prefix.
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}
