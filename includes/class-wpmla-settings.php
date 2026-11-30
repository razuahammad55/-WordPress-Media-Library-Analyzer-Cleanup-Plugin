<?php
/**
 * Plugin settings: defaults, access, Settings API registration.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages the wpmla_settings option.
 */
class WPMLA_Settings {

	const OPTION = 'wpmla_settings';

	/**
	 * Singleton instance.
	 *
	 * @var WPMLA_Settings|null
	 */
	private static $instance = null;

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private $settings = null;

	/**
	 * Returns the singleton.
	 *
	 * @return WPMLA_Settings
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Oversized detection.
			'size_threshold_kb' => 500,
			'max_dimension'     => 1920,
			'min_dimension'     => 128,
			'check_high_res'    => 1,
			'check_display'     => 0,
			'content_width'     => 720,

			// What to scan. Default: images only (jpg/png/…) for a fast scan
			// of the Media Library + wp-content; more types can be enabled.
			'file_types'        => array( 'images' ),
			'exclude_dirs'      => "cache\nwpmla-backups\nupgrade\nnode_modules\nlanguages",
			'scan_plugins'      => 1,

			// Engine. Larger batches = fewer round trips = faster scans.
			'batch_size'        => 500,

			// Cleanup safety.
			'bulk_confidence'   => 'high',
			'backup_before_delete' => 1,
			'backup_keep'       => 10,

			// Automation.
			'auto_scan'         => 0,
			'scan_frequency'    => 'daily',
		);
	}

	/**
	 * Media type groups mapped to file extensions.
	 *
	 * @return array
	 */
	public static function file_type_groups() {
		return array(
			'images'    => array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico', 'tif', 'tiff' ),
			'video'     => array( 'mp4', 'mov', 'avi', 'webm', 'ogv', 'mkv', 'm4v' ),
			'audio'     => array( 'mp3', 'ogg', 'oga', 'wav', 'm4a', 'flac', 'aac' ),
			'documents' => array( 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv' ),
		);
	}

	/**
	 * All extensions that can ever be scanned.
	 *
	 * @return array
	 */
	public static function all_extensions() {
		$all = array();
		foreach ( self::file_type_groups() as $exts ) {
			$all = array_merge( $all, $exts );
		}
		return array_unique( $all );
	}

	/**
	 * Extensions enabled by current settings.
	 *
	 * @return array
	 */
	public static function enabled_extensions() {
		$groups = self::get( 'file_types' );
		if ( ! is_array( $groups ) ) {
			$groups = array( 'images' );
		}

		$map     = self::file_type_groups();
		$enabled = array();
		foreach ( $groups as $group ) {
			if ( isset( $map[ $group ] ) ) {
				$enabled = array_merge( $enabled, $map[ $group ] );
			}
		}
		return array_values( array_unique( $enabled ) );
	}

	/**
	 * Reads one setting (or all settings) merged with defaults.
	 *
	 * @param string|null $key Optional setting key.
	 * @return mixed
	 */
	public static function get( $key = null ) {
		$settings = self::instance()->load();

		if ( null === $key ) {
			return $settings;
		}

		return array_key_exists( $key, $settings ) ? $settings[ $key ] : null;
	}

	/**
	 * Loads settings from the database (cached per request).
	 *
	 * @return array
	 */
	private function load() {
		if ( null !== $this->settings ) {
			return $this->settings;
		}

		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$this->settings = wp_parse_args( $stored, self::defaults() );
		return $this->settings;
	}

	/**
	 * Replaces the cached settings (used right after saving).
	 *
	 * @param array $settings New settings.
	 * @return void
	 */
	public function hydrate( $settings ) {
		$this->settings = wp_parse_args( is_array( $settings ) ? $settings : array(), self::defaults() );
	}

	/**
	 * Registers the option with the Settings API.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'register_setting' ) );
	}

	/**
	 * register_setting() call.
	 *
	 * @return void
	 */
	public function register_setting() {
		register_setting(
			'wpmla_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitizes and validates submitted settings.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public function sanitize( $input ) {
		$clean  = self::defaults();
		$input  = is_array( $input ) ? $input : array();
		$groups = array_keys( self::file_type_groups() );

		$clean['size_threshold_kb'] = isset( $input['size_threshold_kb'] ) ? max( 1, min( 102400, (int) $input['size_threshold_kb'] ) ) : $clean['size_threshold_kb'];
		$clean['max_dimension']     = isset( $input['max_dimension'] ) ? max( 100, min( 20000, (int) $input['max_dimension'] ) ) : $clean['max_dimension'];
		$clean['min_dimension']     = isset( $input['min_dimension'] ) ? max( 0, min( 5000, (int) $input['min_dimension'] ) ) : $clean['min_dimension'];
		$clean['content_width']     = isset( $input['content_width'] ) ? max( 200, min( 4000, (int) $input['content_width'] ) ) : $clean['content_width'];
		$clean['check_high_res']    = empty( $input['check_high_res'] ) ? 0 : 1;
		$clean['check_display']     = empty( $input['check_display'] ) ? 0 : 1;

		$types = array();
		if ( isset( $input['file_types'] ) && is_array( $input['file_types'] ) ) {
			foreach ( $input['file_types'] as $type ) {
				$type = sanitize_key( $type );
				if ( in_array( $type, $groups, true ) ) {
					$types[] = $type;
				}
			}
		}
		$clean['file_types'] = $types ? array_values( array_unique( $types ) ) : array( 'images' );

		if ( isset( $input['exclude_dirs'] ) ) {
			$lines   = preg_split( '/[\r\n]+/', (string) $input['exclude_dirs'] );
			$lines   = is_array( $lines ) ? $lines : array();
			$clean_d = array();
			foreach ( $lines as $line ) {
				$line = trim( str_replace( '\\', '/', $line ), "/ \t" );
				if ( '' === $line || false !== strpos( $line, '..' ) || 0 === strpos( $line, '/' ) ) {
					continue;
				}
				$clean_d[] = sanitize_text_field( $line );
			}
			$clean['exclude_dirs'] = implode( "\n", array_slice( $clean_d, 0, 200 ) );
		}

		$clean['scan_plugins'] = empty( $input['scan_plugins'] ) ? 0 : 1;

		$batch                = isset( $input['batch_size'] ) ? (int) $input['batch_size'] : $clean['batch_size'];
		$clean['batch_size']  = max( 25, min( 1000, $batch ) );

		$clean['bulk_confidence'] = ( isset( $input['bulk_confidence'] ) && 'medium' === $input['bulk_confidence'] ) ? 'medium' : 'high';

		$clean['backup_before_delete'] = empty( $input['backup_before_delete'] ) ? 0 : 1;
		$keep                          = isset( $input['backup_keep'] ) ? (int) $input['backup_keep'] : $clean['backup_keep'];
		$clean['backup_keep']          = max( 1, min( 100, $keep ) );

		$clean['auto_scan'] = empty( $input['auto_scan'] ) ? 0 : 1;

		$frequencies = array( 'hourly', 'twice_daily', 'daily', 'weekly' );
		$freq        = isset( $input['scan_frequency'] ) ? (string) $input['scan_frequency'] : $clean['scan_frequency'];
		$clean['scan_frequency'] = in_array( $freq, $frequencies, true ) ? $freq : 'daily';

		// Refresh cache and keep the cron schedule in sync.
		$this->hydrate( $clean );
		$this->maybe_schedule_cron();

		return $clean;
	}

	/**
	 * Schedules the automatic scan cron event when enabled.
	 *
	 * @return void
	 */
	public function maybe_schedule_cron() {
		$this->unschedule_cron();

		if ( self::get( 'auto_scan' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, (string) self::get( 'scan_frequency' ), 'wpmla_auto_scan' );
		}
	}

	/**
	 * Removes any scheduled automatic scan.
	 *
	 * @return void
	 */
	public function unschedule_cron() {
		wp_clear_scheduled_hook( 'wpmla_auto_scan' );
	}
}
