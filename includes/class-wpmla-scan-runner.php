<?php
/**
 * Scan orchestration: stage machine, batching, pause/resume/cancel.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Drives a scan through its stages, one AJAX batch at a time.
 */
class WPMLA_Scan_Runner {

	/**
	 * Ordered pipeline stages.
	 *
	 * @var string[]
	 */
	const STAGES = array(
		'index_attachments',
		'counting',
		'fs',
		'verify_missing',
		'refs_posts',
		'refs_meta',
		'refs_options',
		'refs_extra',
		'refs_theme',
		'classify',
		'finalize',
	);

	/**
	 * Progress weight per stage (sums to 1).
	 *
	 * @var array
	 */
	const WEIGHTS = array(
		'index_attachments' => 0.05,
		'counting'          => 0.05,
		'fs'                => 0.27,
		'verify_missing'    => 0.10,
		'refs_posts'        => 0.13,
		'refs_meta'         => 0.12,
		'refs_options'      => 0.04,
		'refs_extra'        => 0.05,
		'refs_theme'        => 0.06,
		'classify'          => 0.10,
		'finalize'          => 0.03,
	);

	/**
	 * Starts a new scan.
	 *
	 * @param string $trigger manual|auto.
	 * @return array|WP_Error State array or error.
	 */
	public static function start( $trigger = 'manual' ) {
		$store = WPMLA_Store::instance();
		$store->fail_stale_scans();

		$running = $store->get_running_scan();
		if ( $running ) {
			return new WP_Error(
				'wpmla_scan_running',
				__( 'A scan is already in progress. Pause or cancel it first.', 'wpmla' )
			);
		}

		$scan_id = $store->create_scan( $trigger );
		if ( ! $scan_id ) {
			return new WP_Error( 'wpmla_scan_failed', __( 'Could not create the scan record.', 'wpmla' ) );
		}

		$store->prune_old_scans();

		return self::state();
	}

	/**
	 * Runs a single batch of the current stage.
	 *
	 * @return array State for the UI.
	 */
	public static function step() {
		$store = WPMLA_Store::instance();
		$scan  = $store->get_running_scan();

		if ( ! $scan ) {
			return self::state();
		}

		$stats = json_decode( (string) $scan->stats, true );
		$stats = is_array( $stats ) ? $stats : array();

		$stage = (string) $scan->stage;
		$done  = false;
		$result = array(
			'done'     => false,
			'cursor'   => array(),
			'stats'    => $stats,
			'progress' => null,
		);

		try {
			switch ( $stage ) {
				case 'index_attachments':
					$result = self::index_batch( $scan, $stats );
					break;

				case 'counting':
					$result = self::scanner()->count_batch( $scan, $stats );
					break;

				case 'fs':
					$result = self::scanner()->scan_batch( $scan, $stats );
					break;

				case 'verify_missing':
					$result = self::scanner()->verify_missing_batch( $scan, $stats );
					break;

				case 'refs_posts':
					$result = self::usage()->posts_batch( $scan, $stats );
					break;

				case 'refs_meta':
					$result = self::usage()->meta_batch( $scan, $stats );
					break;

				case 'refs_options':
					$result = self::usage()->options_batch( $scan, $stats );
					break;

				case 'refs_extra':
					$result = self::usage()->extra_batch( $scan, $stats );
					break;

				case 'refs_theme':
					$result = self::usage()->theme_batch( $scan, $stats );
					break;

				case 'classify':
					$result = self::classifier()->classify_batch( $scan, $stats );
					break;

				case 'finalize':
					$result = self::classifier()->finalize( $scan, $stats );
					break;

				default:
					// Unknown stage — fail safely.
					$store->finish_scan( $scan->id, 'failed', __( 'Unknown scan stage.', 'wpmla' ) );
					return self::state();
			}
		} catch ( Throwable $e ) {
			$store->finish_scan(
				$scan->id,
				'failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Scan error: %s', 'wpmla' ),
					$e->getMessage()
				)
			);
			return self::state();
		}

		$done   = ! empty( $result['done'] );
		$stats  = is_array( $result['stats'] ) ? $result['stats'] : $stats;
		$update = array( 'stats' => $stats );

		if ( isset( $stats['files_scanned'] ) ) {
			$update['files_scanned'] = (int) $stats['files_scanned'];
		}
		if ( isset( $stats['media_scanned'] ) ) {
			$update['media_scanned'] = (int) $stats['media_scanned'];
		}

		if ( $done && 'finalize' !== $stage ) {
			$next = self::next_stage( $stage );
			if ( $next ) {
				$update['stage']        = $next;
				$update['scan_cursor']  = wp_json_encode( self::fresh_cursor( $next ) );

				$flag_map = array(
					'counting'       => 'count_done',
					'refs_posts'     => 'posts_done',
					'refs_meta'      => 'meta_done',
					'refs_options'   => 'options_done',
					'classify'       => 'classify_done',
				);
				if ( isset( $flag_map[ $stage ] ) ) {
					$stats[ $flag_map[ $stage ] ] = 1;
					$update['stats'] = $stats;
				}
				if ( 'index_attachments' === $stage ) {
					$stats['index_total'] = WPMLA_Store::instance()->index_total( $scan->id );
					$update['stats'] = $stats;
				}
			}
		} elseif ( $done ) {
			// finalize handler already marked the scan completed.
			return self::state();
		} else {
			$update['scan_cursor'] = wp_json_encode( isset( $result['cursor'] ) ? $result['cursor'] : array() );
		}

		$store->update_scan( $scan->id, $update );

		return self::state( $result['progress'], $stage );
	}

	/**
	 * Pauses the running scan.
	 *
	 * @return array|WP_Error
	 */
	public static function pause() {
		$store = WPMLA_Store::instance();
		$scan  = $store->get_running_scan();

		if ( ! $scan ) {
			return new WP_Error( 'wpmla_no_scan', __( 'No scan is running.', 'wpmla' ) );
		}

		$store->update_scan( $scan->id, array( 'status' => 'paused' ) );
		return self::state();
	}

	/**
	 * Resumes a paused scan.
	 *
	 * @return array|WP_Error
	 */
	public static function resume() {
		$store = WPMLA_Store::instance();
		$scan  = $store->get_latest_scan();

		if ( ! $scan || 'paused' !== $scan->status ) {
			return new WP_Error( 'wpmla_no_paused', __( 'No paused scan to resume.', 'wpmla' ) );
		}

		$store->update_scan( $scan->id, array( 'status' => 'running' ) );
		return self::state();
	}

	/**
	 * Cancels the running scan (partial results are kept).
	 *
	 * @return array|WP_Error
	 */
	public static function cancel() {
		$store = WPMLA_Store::instance();
		$scan  = $store->get_running_scan();

		if ( ! $scan ) {
			// Also allow cancelling a paused scan.
			$latest = $store->get_latest_scan();
			if ( $latest && 'paused' === $latest->status ) {
				$store->finish_scan( $latest->id, 'cancelled' );
				return self::state();
			}
			return new WP_Error( 'wpmla_no_scan', __( 'No scan is running.', 'wpmla' ) );
		}

		$store->finish_scan( $scan->id, 'cancelled' );
		return self::state();
	}

	/**
	 * Cron entry point: starts (or continues) an automatic scan.
	 *
	 * @return void
	 */
	public static function run_scheduled_scan() {
		$store = WPMLA_Store::instance();
		$store->fail_stale_scans();

		$scan = $store->get_running_scan();
		if ( ! $scan ) {
			$result = self::start( 'auto' );
			if ( is_wp_error( $result ) ) {
				return;
			}
		}

		// Advance the scan for a bounded amount of time.
		$deadline = microtime( true ) + (float) apply_filters( 'wpmla_auto_scan_seconds', 90 );
		$state    = self::state();

		while ( isset( $state['status'] ) && 'running' === $state['status'] && microtime( true ) < $deadline ) {
			$state = self::step();
			if ( ! empty( $state['done'] ) ) {
				break;
			}
		}

		// Schedule a follow-up when the scan could not finish in this tick.
		if ( isset( $state['status'] ) && 'running' === $state['status'] && ! wp_next_scheduled( 'wpmla_auto_scan' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'wpmla_auto_scan' );
		}
	}

	/* ---------------------------------------------------------------------
	 * State
	 * ------------------------------------------------------------------- */

	/**
	 * Builds the UI state payload.
	 *
	 * @param float|null $progress Optional within-stage progress.
	 * @param string|null $stage   Optional current stage.
	 * @return array
	 */
	public static function state( $progress = null, $stage = null ) {
		$store = WPMLA_Store::instance();

		$running = $store->get_running_scan();
		if ( $running ) {
			$scan = $running;
		} else {
			$scan = $store->get_latest_scan();
		}

		if ( ! $scan ) {
			return array(
				'scan_id'    => 0,
				'status'     => 'none',
				'stage'      => '',
				'progress'   => 0,
				'done'       => false,
				'files'      => 0,
				'media'      => 0,
				'started_at' => '',
				'duration'   => 0,
				'error'      => '',
			);
		}

		$stats = json_decode( (string) $scan->stats, true );
		$stats = is_array( $stats ) ? $stats : array();

		$current_stage = $stage ? $stage : (string) $scan->stage;
		$within        = ( null !== $progress ) ? (float) $progress : 0.0;

		return array(
			'scan_id'     => (int) $scan->id,
			'status'      => (string) $scan->status,
			'stage'       => $current_stage,
			'stage_label' => self::stage_label( $current_stage, (string) $scan->status ),
			'progress'    => (int) round( self::overall_progress( $current_stage, $within, (string) $scan->status ) * 100 ),
			'done'        => in_array( $scan->status, array( 'completed', 'cancelled', 'failed' ), true ),
			'files'       => (int) ( isset( $stats['files_scanned'] ) ? $stats['files_scanned'] : $scan->files_scanned ),
			'media'       => (int) ( isset( $stats['media_scanned'] ) ? $stats['media_scanned'] : $scan->media_scanned ),
			'total_media' => (int) ( isset( $stats['total_media'] ) ? $stats['total_media'] : 0 ),
			'started_at'  => (string) $scan->started_at,
			'duration'    => (int) $scan->duration_ms,
			'error'       => (string) $scan->error_message,
			'trigger'     => (string) $scan->trigger_type,
		);
	}

	/**
	 * Overall progress 0..1.
	 *
	 * @param string      $stage   Current stage.
	 * @param float       $within  Within-stage progress.
	 * @param string      $status  Scan status.
	 * @return float
	 */
	public static function overall_progress( $stage, $within, $status ) {
		if ( in_array( $status, array( 'completed', 'cancelled', 'failed' ), true ) ) {
			return ( 'completed' === $status ) ? 1.0 : max( 0.0, self::stage_base( $stage ) );
		}

		$base   = self::stage_base( $stage );
		$weight = isset( self::WEIGHTS[ $stage ] ) ? self::WEIGHTS[ $stage ] : 0.0;
		$within = max( 0.0, min( 1.0, $within ) );

		return min( 1.0, $base + ( $weight * $within ) );
	}

	/**
	 * Sum of weights of stages before the given stage.
	 *
	 * @param string $stage Stage key.
	 * @return float
	 */
	private static function stage_base( $stage ) {
		$base = 0.0;
		foreach ( self::STAGES as $one_stage ) {
			if ( $one_stage === $stage ) {
				break;
			}
			$base += isset( self::WEIGHTS[ $one_stage ] ) ? self::WEIGHTS[ $one_stage ] : 0.0;
		}
		return $base;
	}

	/**
	 * Human label for a stage.
	 *
	 * @param string $stage  Stage key.
	 * @param string $status Scan status.
	 * @return string
	 */
	public static function stage_label( $stage, $status = 'running' ) {
		if ( in_array( $status, array( 'completed', 'cancelled', 'failed' ), true ) ) {
			$status_labels = array(
				'completed' => __( 'Completed', 'wpmla' ),
				'cancelled' => __( 'Cancelled', 'wpmla' ),
				'failed'    => __( 'Failed', 'wpmla' ),
				'paused'    => __( 'Paused', 'wpmla' ),
			);
			return isset( $status_labels[ $status ] ) ? $status_labels[ $status ] : $status;
		}

		$labels = array(
			'index_attachments' => __( 'Indexing media library…', 'wpmla' ),
			'counting'          => __( 'Counting files…', 'wpmla' ),
			'fs'                => __( 'Scanning wp-content…', 'wpmla' ),
			'verify_missing'    => __( 'Verifying missing files…', 'wpmla' ),
			'refs_posts'        => __( 'Checking posts & pages…', 'wpmla' ),
			'refs_meta'         => __( 'Checking metadata…', 'wpmla' ),
			'refs_options'      => __( 'Checking options & widgets…', 'wpmla' ),
			'refs_extra'        => __( 'Checking comments, terms & users…', 'wpmla' ),
			'refs_theme'        => __( 'Checking theme files…', 'wpmla' ),
			'classify'          => __( 'Classifying results…', 'wpmla' ),
			'finalize'          => __( 'Finalising…', 'wpmla' ),
			'pending'           => __( 'Waiting…', 'wpmla' ),
			'completed'         => __( 'Completed', 'wpmla' ),
		);

		return isset( $labels[ $stage ] ) ? $labels[ $stage ] : $stage;
	}

	/**
	 * Next stage in the pipeline.
	 *
	 * @param string $stage Current stage.
	 * @return string|null
	 */
	private static function next_stage( $stage ) {
		$pos = array_search( $stage, self::STAGES, true );
		if ( false === $pos ) {
			return null;
		}
		return isset( self::STAGES[ $pos + 1 ] ) ? self::STAGES[ $pos + 1 ] : null;
	}

	/**
	 * Fresh cursor for a stage.
	 *
	 * @param string $stage Stage key.
	 * @return array
	 */
	private static function fresh_cursor( $stage ) {
		switch ( $stage ) {
			case 'index_attachments':
			case 'verify_missing':
			case 'refs_posts':
			case 'refs_meta':
			case 'refs_options':
				return array( 'after' => 0 );

			case 'counting':
			case 'fs':
				return array(
					'stack'  => array( '' ),
					'dir'    => null,
					'offset' => 0,
				);

			case 'refs_extra':
				return array(
					'part'  => 'comments',
					'after' => 0,
				);

			case 'refs_theme':
				return array(
					'built'     => 0,
					'files'     => array(),
					'idx'       => 0,
					'truncated' => 0,
				);

			case 'classify':
				return array();

			default:
				return array();
		}
	}

	/* ---------------------------------------------------------------------
	 * Stage helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Attachment index batch (stage 1).
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Stats.
	 * @return array
	 */
	private static function index_batch( $scan, $stats ) {
		$store = WPMLA_Store::instance();
		$cursor = json_decode( (string) $scan->scan_cursor, true );
		if ( ! is_array( $cursor ) ) {
			$cursor = array( 'after' => 0 );
		}
		$limit = max( 20, min( 1000, (int) WPMLA_Settings::get( 'batch_size' ) * 2 ) );

		$rows = $store->index_batch( $scan->id, (int) $cursor['after'], $limit );

		$prepared = array();
		$last_id  = (int) $cursor['after'];

		foreach ( (array) $rows as $row ) {
			$last_id = (int) $row['ID'];

			$path = WPMLA_Paths::normalize_attached_path( $row['meta_value'] );
			if ( '' === $path || false !== strpos( $path, '..' ) ) {
				continue;
			}

			// _wp_attached_file is relative to the uploads directory; make the
			// path relative to wp-content so it matches the filesystem walk.
			$uploads_rel = WPMLA_Paths::relative_path( wp_get_upload_dir()['basedir'] );
			if ( ! is_string( $uploads_rel ) || '' === $uploads_rel ) {
				$uploads_rel = 'uploads';
			}
			if ( 0 !== strpos( $path, $uploads_rel . '/' ) ) {
				$first_segment = explode( '/', $path )[0];
				if ( ! is_dir( WP_CONTENT_DIR . '/' . $first_segment ) ) {
					$path = $uploads_rel . '/' . $path;
				}
			}

			list( $dir, $file ) = WPMLA_Paths::split( $path );
			if ( '' === $file ) {
				continue;
			}

			$prepared[] = array(
				'attachment_id' => (int) $row['ID'],
				'path_key'      => $path,
				'file_name'     => $file,
				'dir'           => $dir,
				'post_parent'   => (int) $row['post_parent'],
				'post_date'     => $row['post_date'],
			);
		}

		$store->insert_index_rows( $scan->id, $prepared );
		$cursor['after'] = $last_id;

		$done = count( (array) $rows ) < $limit;

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => null,
		);
	}

	/**
	 * @return WPMLA_Filesystem_Scanner
	 */
	private static function scanner() {
		return new WPMLA_Filesystem_Scanner();
	}

	/**
	 * @return WPMLA_Usage_Analyzer
	 */
	private static function usage() {
		return new WPMLA_Usage_Analyzer();
	}

	/**
	 * @return WPMLA_Classifier
	 */
	private static function classifier() {
		return new WPMLA_Classifier();
	}
}
