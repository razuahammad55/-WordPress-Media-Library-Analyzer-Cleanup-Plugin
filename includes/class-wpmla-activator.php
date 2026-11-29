<?php
/**
 * Plugin activation: database tables, default settings, cron.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles activation / deactivation lifecycle.
 */
class WPMLA_Activator {

	const DB_VERSION = '1.0.1';

	/**
	 * Runs on plugin activation.
	 *
	 * Output buffering guarantees WordPress never sees "unexpected output"
	 * during activation; anything captured is sent to the debug log instead.
	 *
	 * @return void
	 */
	public static function activate() {
		global $wpdb;

		ob_start();

		try {
			self::create_tables();

			if ( false === get_option( WPMLA_Settings::OPTION ) ) {
				add_option( WPMLA_Settings::OPTION, WPMLA_Settings::defaults() );
			}

			add_option( 'wpmla_db_version', self::DB_VERSION );

			WPMLA_Settings::instance()->maybe_schedule_cron();
		} catch ( Throwable $e ) {
			ob_end_clean();
			throw $e;
		}

		$output = ob_get_clean();
		if ( '' !== $output ) {
			error_log( '[WPMLA] Output during activation: ' . $output ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		if ( ! empty( $wpdb->last_error ) ) {
			error_log( '[WPMLA] Database error during activation: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Creates missing tables after a plugin update (activation does not run
	 * on update, and a previously failed activation must self-heal).
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( self::DB_VERSION !== get_option( 'wpmla_db_version' ) ) {
			self::create_tables();
		}
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		WPMLA_Settings::instance()->unschedule_cron();
	}

	/**
	 * Creates or upgrades the custom tables.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$scans   = $wpdb->prefix . 'wpmla_scans';
		$items   = $wpdb->prefix . 'wpmla_items';
		$refs    = $wpdb->prefix . 'wpmla_refs';
		$index   = $wpdb->prefix . 'wpmla_index';
		$excl    = $wpdb->prefix . 'wpmla_exclusions';

		$sql = array();

		$sql[] = "CREATE TABLE {$scans} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			status VARCHAR(20) NOT NULL DEFAULT 'running',
			stage VARCHAR(40) NOT NULL DEFAULT 'pending',
			scan_cursor LONGTEXT NULL,
			stats LONGTEXT NULL,
			files_scanned BIGINT UNSIGNED NOT NULL DEFAULT 0,
			media_scanned BIGINT UNSIGNED NOT NULL DEFAULT 0,
			oversized_count INT UNSIGNED NOT NULL DEFAULT 0,
			unused_count INT UNSIGNED NOT NULL DEFAULT 0,
			orphan_count INT UNSIGNED NOT NULL DEFAULT 0,
			missing_count INT UNSIGNED NOT NULL DEFAULT 0,
			used_count INT UNSIGNED NOT NULL DEFAULT 0,
			recoverable_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
			duration_ms BIGINT UNSIGNED NOT NULL DEFAULT 0,
			trigger_type VARCHAR(20) NOT NULL DEFAULT 'manual',
			error_message TEXT NULL,
			started_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			finished_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY started_at (started_at)
		) {$charset};";

		$sql[] = "CREATE TABLE {$items} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			scan_id BIGINT UNSIGNED NOT NULL,
			rel_path VARCHAR(1024) NOT NULL,
			file_name VARCHAR(255) NOT NULL,
			file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
			mtime BIGINT UNSIGNED NOT NULL DEFAULT 0,
			media_type VARCHAR(20) NOT NULL DEFAULT 'image',
			format VARCHAR(10) NOT NULL DEFAULT '',
			mime VARCHAR(100) NOT NULL DEFAULT '',
			width INT UNSIGNED NULL,
			height INT UNSIGNED NULL,
			in_library TINYINT(1) NOT NULL DEFAULT 0,
			attachment_id BIGINT UNSIGNED NULL,
			is_derivative TINYINT(1) NOT NULL DEFAULT 0,
			base_name VARCHAR(255) NULL,
			is_oversized TINYINT(1) NOT NULL DEFAULT 0,
			usage_status VARCHAR(20) NOT NULL DEFAULT 'pending',
			confidence VARCHAR(10) NOT NULL DEFAULT '',
			reasons LONGTEXT NULL,
			recommendation VARCHAR(40) NOT NULL DEFAULT '',
			rec_params LONGTEXT NULL,
			excluded TINYINT(1) NOT NULL DEFAULT 0,
			deleted TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY scan_path (scan_id, rel_path(300)),
			KEY scan_status (scan_id, usage_status),
			KEY scan_oversized (scan_id, is_oversized),
			KEY scan_size (scan_id, file_size),
			KEY scan_name (scan_id, file_name(191)),
			KEY attachment (attachment_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$refs} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			scan_id BIGINT UNSIGNED NOT NULL,
			ref_kind VARCHAR(10) NOT NULL DEFAULT 'file',
			ref_value VARCHAR(300) NOT NULL,
			ref_basename VARCHAR(255) NOT NULL,
			ref_type VARCHAR(40) NOT NULL DEFAULT 'content',
			ref_source VARCHAR(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY scan_ref (scan_id, ref_kind, ref_value(120), ref_type, ref_source(120)),
			KEY scan_basename (scan_id, ref_basename(191))
		) {$charset};";

		$sql[] = "CREATE TABLE {$index} (
			scan_id BIGINT UNSIGNED NOT NULL,
			attachment_id BIGINT UNSIGNED NOT NULL,
			path_key VARCHAR(600) NOT NULL,
			file_name VARCHAR(255) NOT NULL,
			dir VARCHAR(300) NOT NULL DEFAULT '',
			post_parent BIGINT UNSIGNED NOT NULL DEFAULT 0,
			post_date DATETIME NULL,
			found TINYINT(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (scan_id, attachment_id),
			KEY scan_dir (scan_id, dir(191)),
			KEY scan_found (scan_id, found),
			KEY scan_path (scan_id, path_key(191))
		) {$charset};";

		$sql[] = "CREATE TABLE {$excl} (
			path_hash CHAR(32) NOT NULL,
			path VARCHAR(1024) NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (path_hash)
		) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		update_option( 'wpmla_db_version', self::DB_VERSION );
	}
}
