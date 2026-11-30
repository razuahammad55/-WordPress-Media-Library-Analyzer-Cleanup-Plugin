<?php
/**
 * Data access layer for scans, items, reference and index tables.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around $wpdb for all plugin tables.
 */
class WPMLA_Store {

	/**
	 * Singleton.
	 *
	 * @var WPMLA_Store|null
	 */
	private static $instance = null;

	/**
	 * Cached exclusion map (rel_path => true).
	 *
	 * @var array|null
	 */
	private $exclusions = null;

	/**
	 * Returns the singleton.
	 *
	 * @return WPMLA_Store
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Table name for a short name.
	 *
	 * @param string $name scans|items|refs|index|exclusions.
	 * @return string
	 */
	public function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'wpmla_' . $name;
	}

	/**
	 * Escapes LIKE wildcards in a user search term.
	 *
	 * @param string $term Raw term.
	 * @return string
	 */
	public function escape_like( $term ) {
		return addcslashes( (string) $term, '%_\\' );
	}

	/* ---------------------------------------------------------------------
	 * Scans
	 * ------------------------------------------------------------------- */

	/**
	 * Creates a new scan row.
	 *
	 * @param string $trigger manual|auto.
	 * @return int Scan ID.
	 */
	public function create_scan( $trigger = 'manual' ) {
		global $wpdb;

		$now = current_time( 'mysql' );

		$wpdb->insert(
			$this->table( 'scans' ),
			array(
				'status'       => 'running',
				'stage'        => 'index_attachments',
				'scan_cursor'  => '',
				'stats'        => wp_json_encode( array() ),
				'trigger_type' => in_array( $trigger, array( 'manual', 'auto' ), true ) ? $trigger : 'manual',
				'started_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetches one scan.
	 *
	 * @param int $id Scan ID.
	 * @return object|null
	 */
	public function get_scan( $id ) {
		global $wpdb;

		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$this->table( 'scans' )} WHERE id = %d", $id )
		);
	}

	/**
	 * Most recent scan.
	 *
	 * @return object|null
	 */
	public function get_latest_scan() {
		global $wpdb;

		return $wpdb->get_row( "SELECT * FROM {$this->table( 'scans' )} ORDER BY id DESC LIMIT 1" );
	}

	/**
	 * A scan that is currently running (and not stale).
	 *
	 * @param int $stale_minutes Minutes after which a running scan counts as stale.
	 * @return object|null
	 */
	public function get_running_scan( $stale_minutes = 15 ) {
		global $wpdb;

		$row = $wpdb->get_row(
			"SELECT * FROM {$this->table( 'scans' )} WHERE status = 'running' ORDER BY id DESC LIMIT 1"
		);

		if ( ! $row ) {
			return null;
		}

		$updated = strtotime( $row->updated_at );
		$now     = current_time( 'timestamp' );
		if ( $updated && ( $now - $updated ) > ( $stale_minutes * MINUTE_IN_SECONDS ) ) {
			return null; // Stale — caller may fail it and start a new one.
		}

		return $row;
	}

	/**
	 * Marks a stale running scan as failed.
	 *
	 * @return void
	 */
	public function fail_stale_scans() {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT id, updated_at FROM {$this->table( 'scans' )} WHERE status = 'running'"
		);

		$now = current_time( 'timestamp' );
		foreach ( (array) $rows as $row ) {
			$updated = strtotime( $row->updated_at );
			if ( $updated && ( $now - $updated ) > ( 15 * MINUTE_IN_SECONDS ) ) {
				$this->update_scan(
					(int) $row->id,
					array(
						'status'       => 'failed',
						'error_message' => __( 'Scan timed out or the server stopped responding.', 'wpmla' ),
						'finished_at'  => current_time( 'mysql' ),
					)
				);
			}
		}
	}

	/**
	 * Updates scan columns.
	 *
	 * @param int   $id   Scan ID.
	 * @param array $data Columns.
	 * @return void
	 */
	public function update_scan( $id, $data ) {
		global $wpdb;

		$id = (int) $id;
		if ( $id <= 0 || empty( $data ) ) {
			return;
		}

		$allowed = array( 'status', 'stage', 'scan_cursor', 'stats', 'files_scanned', 'media_scanned', 'oversized_count', 'unused_count', 'orphan_count', 'missing_count', 'used_count', 'recoverable_bytes', 'duration_ms', 'trigger_type', 'error_message', 'updated_at', 'finished_at' );
		$data    = array_intersect_key( $data, array_flip( $allowed ) );

		if ( isset( $data['stats'] ) && is_array( $data['stats'] ) ) {
			$data['stats'] = wp_json_encode( $data['stats'] );
		}
		if ( isset( $data['scan_cursor'] ) && is_array( $data['scan_cursor'] ) ) {
			$data['scan_cursor'] = wp_json_encode( $data['scan_cursor'] );
		}

		$data['updated_at'] = current_time( 'mysql' );

		$wpdb->update( $this->table( 'scans' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Finishes a scan.
	 *
	 * @param int         $id     Scan ID.
	 * @param string      $status completed|cancelled|failed.
	 * @param string|null $error  Optional error message.
	 * @return void
	 */
	public function finish_scan( $id, $status, $error = null ) {
		$scan = $this->get_scan( $id );
		if ( ! $scan ) {
			return;
		}

		$data = array(
			'status'      => $status,
			'finished_at' => current_time( 'mysql' ),
		);

		if ( null !== $error ) {
			$data['error_message'] = $error;
		}

		if ( 'completed' === $status || 'cancelled' === $status ) {
			$started = strtotime( $scan->started_at );
			if ( $started ) {
				$data['duration_ms'] = max( 0, (int) ( ( current_time( 'timestamp' ) - $started ) * 1000 ) );
			}
		}

		$this->update_scan( $id, $data );
	}

	/**
	 * Prunes scan data: keeps items/refs/index for the two newest scans
	 * and scan summary rows for the newest 50.
	 *
	 * @return void
	 */
	public function prune_old_scans() {
		global $wpdb;

		$ids = $wpdb->get_col( "SELECT id FROM {$this->table( 'scans' )} ORDER BY id DESC LIMIT 1000 OFFSET 50" );
		if ( $ids ) {
			$ids    = array_map( 'intval', $ids );
			$idlist = implode( ',', $ids );
			$wpdb->query( "DELETE FROM {$this->table( 'scans' )} WHERE id IN ({$idlist})" );
		}

		$keep = $wpdb->get_col( "SELECT id FROM {$this->table( 'scans' )} ORDER BY id DESC LIMIT 2" );
		if ( ! $keep ) {
			return;
		}

		$keep    = array_map( 'intval', $keep );
		$idlist  = implode( ',', $keep );
		$tables  = array( 'items', 'refs', 'index' );

		foreach ( $tables as $table ) {
			$wpdb->query( "DELETE FROM {$this->table( $table )} WHERE scan_id NOT IN ({$idlist})" );
		}
	}

	/* ---------------------------------------------------------------------
	 * Attachment index
	 * ------------------------------------------------------------------- */

	/**
	 * Inserts attachment index rows.
	 *
	 * @param int   $scan_id Scan ID.
	 * @param array $rows    Rows with attachment_id, path_key, file_name, dir, post_parent, post_date.
	 * @return void
	 */
	public function insert_index_rows( $scan_id, $rows ) {
		global $wpdb;

		if ( empty( $rows ) ) {
			return;
		}

		$table  = $this->table( 'index' );
		$values = array();

		foreach ( $rows as $row ) {
			$values[] = $wpdb->prepare(
				'(%d, %d, %s, %s, %s, %d, %s, 0)',
				(int) $scan_id,
				(int) $row['attachment_id'],
				mb_substr( (string) $row['path_key'], 0, 600 ),
				mb_substr( (string) $row['file_name'], 0, 255 ),
				mb_substr( (string) $row['dir'], 0, 300 ),
				(int) $row['post_parent'],
				! empty( $row['post_date'] ) ? (string) $row['post_date'] : '1970-01-01 00:00:00'
			);
		}

		foreach ( array_chunk( $values, 100 ) as $chunk ) {
			$wpdb->query(
				"INSERT IGNORE INTO {$table} (scan_id, attachment_id, path_key, file_name, dir, post_parent, post_date, found)
				VALUES " . implode( ',', $chunk )
			);
		}
	}

	/**
	 * Attachment index page for building the index.
	 *
	 * @param int $scan_id  Scan ID.
	 * @param int $after_id Last attachment ID processed.
	 * @param int $limit    Batch size.
	 * @return array
	 */
	public function index_batch( $scan_id, $after_id, $limit ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, p.post_date, pm.meta_value
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
				WHERE p.post_type = 'attachment' AND p.ID > %d
				ORDER BY p.ID ASC
				LIMIT %d",
				(int) $after_id,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Index rows for one directory (dir key '' means wp-content root).
	 *
	 * @param int    $scan_id Scan ID.
	 * @param string $dir     Directory relative to wp-content ('' for root).
	 * @return array
	 */
	public function get_index_for_dir( $scan_id, $dir ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attachment_id, path_key, file_name, post_parent, post_date
				FROM {$this->table( 'index' )}
				WHERE scan_id = %d AND dir = %s",
				(int) $scan_id,
				(string) $dir
			),
			ARRAY_A
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ strtolower( $row['file_name'] ) ] = $row;
		}
		return $map;
	}

	/**
	 * Marks index rows as found on disk.
	 *
	 * @param int   $scan_id       Scan ID.
	 * @param array $attachment_ids Attachment IDs.
	 * @return void
	 */
	public function mark_found( $scan_id, $attachment_ids ) {
		global $wpdb;

		if ( empty( $attachment_ids ) ) {
			return;
		}

		$ids = implode( ',', array_map( 'intval', array_unique( $attachment_ids ) ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table( 'index' )} SET found = 1 WHERE scan_id = %d AND attachment_id IN ({$ids})",
				(int) $scan_id
			)
		);
	}

	/**
	 * Total indexed attachments for a scan.
	 *
	 * @param int $scan_id Scan ID.
	 * @return int
	 */
	public function index_total( $scan_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( 'index' )} WHERE scan_id = %d", (int) $scan_id )
		);
	}

	/**
	 * Index entries not yet confirmed on disk (for the missing-files stage).
	 *
	 * @param int $scan_id  Scan ID.
	 * @param int $after_id Last attachment ID processed.
	 * @param int $limit    Batch size.
	 * @return array
	 */
	public function index_missing_batch( $scan_id, $after_id, $limit ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attachment_id, path_key, file_name, post_date
				FROM {$this->table( 'index' )}
				WHERE scan_id = %d AND found = 0 AND attachment_id > %d
				ORDER BY attachment_id ASC
				LIMIT %d",
				(int) $scan_id,
				(int) $after_id,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Number of child attachments of a given attachment (edited images, etc.).
	 *
	 * @param int $scan_id       Scan ID.
	 * @param int $attachment_id Parent attachment ID.
	 * @return int
	 */
	public function count_children( $scan_id, $attachment_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table( 'index' )} WHERE scan_id = %d AND post_parent = %d",
				(int) $scan_id,
				(int) $attachment_id
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Items
	 * ------------------------------------------------------------------- */

	/**
	 * Inserts one scan item.
	 *
	 * @param array $row Item data.
	 * @return int Item ID (0 on failure).
	 */
	public function insert_item( $row ) {
		global $wpdb;

		$now = current_time( 'mysql' );

		$defaults = array(
			'attachment_id' => null,
			'width'         => null,
			'height'        => null,
			'format'        => '',
			'mime'          => '',
			'in_library'    => 0,
			'is_derivative' => 0,
			'base_name'     => null,
			'is_oversized'  => 0,
			'usage_status'  => 'pending',
			'confidence'    => '',
			'reasons'       => '[]',
			'recommendation'=> '',
			'rec_params'    => null,
			'excluded'      => 0,
			'deleted'       => 0,
			'mtime'         => 0,
			'media_type'    => 'image',
			'file_size'     => 0,
		);

		$row = array_merge( $defaults, $row );
		$row['scan_id']    = (int) $row['scan_id'];
		$row['created_at'] = $now;
		$row['updated_at'] = $now;

		if ( isset( $row['reasons'] ) && is_array( $row['reasons'] ) ) {
			$row['reasons'] = wp_json_encode( $row['reasons'] );
		}
		if ( isset( $row['rec_params'] ) && is_array( $row['rec_params'] ) ) {
			$row['rec_params'] = wp_json_encode( $row['rec_params'] );
		}

		// Normalize nullable values: drop NULLs so wpdb omits them
		// (avoids '' being forced into INT/NULL columns under strict SQL modes).
		foreach ( array( 'width', 'height', 'attachment_id', 'base_name', 'rec_params' ) as $nullable ) {
			if ( array_key_exists( $nullable, $row ) ) {
				if ( '' === $row[ $nullable ] || null === $row[ $nullable ] || array() === $row[ $nullable ] ) {
					unset( $row[ $nullable ] );
				}
			}
		}

		$ok = $wpdb->insert( $this->table( 'items' ), $row );
		if ( false === $ok ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates an item.
	 *
	 * @param int   $id   Item ID.
	 * @param array $data Columns.
	 * @return void
	 */
	public function update_item( $id, $data ) {
		global $wpdb;

		$id = (int) $id;
		if ( $id <= 0 || empty( $data ) ) {
			return;
		}

		$allowed = array( 'rel_path', 'file_name', 'file_size', 'mtime', 'media_type', 'format', 'mime', 'width', 'height', 'in_library', 'attachment_id', 'is_derivative', 'base_name', 'is_oversized', 'usage_status', 'confidence', 'reasons', 'recommendation', 'rec_params', 'excluded', 'deleted', 'updated_at' );
		$data    = array_intersect_key( $data, array_flip( $allowed ) );

		if ( isset( $data['reasons'] ) && is_array( $data['reasons'] ) ) {
			$data['reasons'] = wp_json_encode( $data['reasons'] );
		}
		if ( isset( $data['rec_params'] ) && is_array( $data['rec_params'] ) ) {
			$data['rec_params'] = wp_json_encode( $data['rec_params'] );
		}

		// Drop NULLs so wpdb never forces '' into numeric/NULL columns.
		foreach ( array_keys( $data ) as $key ) {
			if ( null === $data[ $key ] || array() === $data[ $key ] ) {
				unset( $data[ $key ] );
			}
		}

		$data['updated_at'] = current_time( 'mysql' );

		$wpdb->update( $this->table( 'items' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Fetches one item.
	 *
	 * @param int $id Item ID.
	 * @return object|null
	 */
	public function get_item( $id ) {
		global $wpdb;

		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$this->table( 'items' )} WHERE id = %d", $id )
		);
	}

	/**
	 * Items pending classification.
	 *
	 * @param int $scan_id Scan ID.
	 * @param int $limit   Batch size.
	 * @return array
	 */
	public function pending_items_batch( $scan_id, $limit ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table( 'items' )}
				WHERE scan_id = %d AND usage_status = 'pending'
				ORDER BY is_derivative ASC, id ASC
				LIMIT %d",
				(int) $scan_id,
				(int) $limit
			)
		);
	}

	/**
	 * Count of pending items.
	 *
	 * @param int $scan_id Scan ID.
	 * @return int
	 */
	public function pending_count( $scan_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table( 'items' )} WHERE scan_id = %d AND usage_status = 'pending'",
				(int) $scan_id
			)
		);
	}

	/**
	 * Finds an item by exact file name within a scan.
	 *
	 * @param int    $scan_id   Scan ID.
	 * @param string $file_name File name.
	 * @return object|null
	 */
	/**
	 * Any derivative of this base file already marked used?
	 *
	 * @param int    $scan_id    Scan ID.
	 * @param string $base_name  Base file name.
	 * @return string|null Derivative file name, or null.
	 */
	public function find_used_derivative( $scan_id, $base_name ) {
		global $wpdb;

		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT file_name FROM {$wpdb->prefix}wpmla_items
				WHERE scan_id = %d AND is_derivative = 1 AND base_name = %s AND usage_status = 'used'
				LIMIT 1",
				(int) $scan_id,
				(string) $base_name
			)
		);
	}

	public function find_item_by_name( $scan_id, $file_name ) {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->table( 'items' )}
				WHERE scan_id = %d AND file_name = %s
				ORDER BY in_library DESC
				LIMIT 1",
				(int) $scan_id,
				(string) $file_name
			)
		);
	}

	/**
	 * Grouped counts for a scan.
	 *
	 * @param int $scan_id Scan ID.
	 * @return array
	 */
	public function count_items_grouped( $scan_id ) {
		global $wpdb;

		$stats = array(
			'total'           => 0,
			'images'          => 0,
			'in_library'      => 0,
			'library_bytes'   => 0,
			'oversized'       => 0,
			'used'            => 0,
			'unused'          => 0,
			'orphan'          => 0,
			'missing'         => 0,
			'excluded'        => 0,
			'deleted'         => 0,
			'high_unused'     => 0,
			'recoverable'     => 0,
		);

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total,
					COALESCE(SUM(media_type = 'image'), 0) AS images,
					COALESCE(SUM(in_library = 1), 0) AS in_library,
					COALESCE(SUM(CASE WHEN in_library = 1 AND deleted = 0 THEN file_size ELSE 0 END), 0) AS library_bytes,
					COALESCE(SUM(is_oversized = 1 AND deleted = 0), 0) AS oversized,
					COALESCE(SUM(usage_status = 'used' AND deleted = 0), 0) AS used,
					COALESCE(SUM(usage_status = 'unused' AND deleted = 0), 0) AS unused,
					COALESCE(SUM(usage_status = 'orphan' AND deleted = 0), 0) AS orphan,
					COALESCE(SUM(usage_status = 'missing' AND deleted = 0), 0) AS missing,
					COALESCE(SUM(excluded = 1), 0) AS excluded,
					COALESCE(SUM(deleted = 1), 0) AS deleted,
					COALESCE(SUM(usage_status IN ('unused','orphan') AND confidence = 'high' AND excluded = 0 AND deleted = 0), 0) AS high_unused,
					COALESCE(SUM(CASE WHEN usage_status IN ('unused','orphan') AND confidence = 'high' AND excluded = 0 AND deleted = 0 THEN file_size ELSE 0 END), 0) AS recoverable
				FROM {$this->table( 'items' )}
				WHERE scan_id = %d",
				(int) $scan_id
			)
		);

		if ( $row ) {
			foreach ( get_object_vars( $row ) as $key => $value ) {
				$stats[ $key ] = (int) $value;
			}
		}

		return $stats;
	}

	/**
	 * Lists items with filters, sorting and pagination.
	 *
	 * @param int   $scan_id Scan ID.
	 * @param array $filters Filter array.
	 * @return array{0:array,1:int} [rows, total]
	 */
	public function list_items( $scan_id, $filters = array() ) {
		global $wpdb;

		$scan_id = (int) $scan_id;
		$where   = array( 'i.scan_id = %d' );
		$params  = array( $scan_id );

		if ( ! empty( $filters['search'] ) ) {
			$like = '%' . $this->escape_like( $filters['search'] ) . '%';
			$where[] = '(i.file_name LIKE %s OR i.rel_path LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		if ( ! empty( $filters['media_type'] ) ) {
			$where[]  = 'i.media_type = %s';
			$params[] = $filters['media_type'];
		}

		if ( ! empty( $filters['status'] ) ) {
			$statuses = array_filter( explode( ',', (string) $filters['status'] ), 'sanitize_key' );
			$statuses = array_values( array_intersect( $statuses, array( 'pending', 'used', 'unused', 'orphan', 'missing', 'excluded' ) ) );
			if ( $statuses ) {
				$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
				$where[]      = "i.usage_status IN ({$placeholders})";
				$params       = array_merge( $params, $statuses );
			}
		}

		if ( ! empty( $filters['confidence'] ) && in_array( $filters['confidence'], array( 'high', 'medium', 'low' ), true ) ) {
			$where[]  = 'i.confidence = %s';
			$params[] = $filters['confidence'];
		}

		if ( isset( $filters['oversized'] ) && '' !== $filters['oversized'] && null !== $filters['oversized'] ) {
			$where[]  = 'i.is_oversized = %d';
			$params[] = empty( $filters['oversized'] ) ? 0 : 1;
		}

		if ( ! empty( $filters['min_size'] ) ) {
			$where[]  = 'i.file_size >= %d';
			$params[] = (int) $filters['min_size'];
		}
		if ( ! empty( $filters['max_size'] ) ) {
			$where[]  = 'i.file_size <= %d';
			$params[] = (int) $filters['max_size'];
		}

		if ( empty( $filters['include_deleted'] ) ) {
			$where[] = 'i.deleted = 0';
		}
		if ( ! empty( $filters['only_excluded'] ) ) {
			$where[] = 'i.excluded = 1';
		} elseif ( empty( $filters['include_excluded'] ) ) {
			$where[] = 'i.excluded = 0';
		}

		$where_sql = implode( ' AND ', $where );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( 'items' )} i WHERE {$where_sql}", $params )
		);

		$sortable = array(
			'size'       => 'i.file_size',
			'name'       => 'i.file_name',
			'width'      => 'i.width',
			'height'     => 'i.height',
			'date'       => 'i.mtime',
			'status'     => 'i.usage_status',
			'confidence' => 'i.confidence',
		);

		$sort  = isset( $filters['sort'] ) && isset( $sortable[ $filters['sort'] ] ) ? $sortable[ $filters['sort'] ] : 'i.file_size';
		$order = ( isset( $filters['order'] ) && 'asc' === strtolower( $filters['order'] ) ) ? 'ASC' : 'DESC';

		$per_page = isset( $filters['per_page'] ) ? max( 1, min( 200, (int) $filters['per_page'] ) ) : 50;
		$paged    = isset( $filters['paged'] ) ? max( 1, (int) $filters['paged'] ) : 1;
		$offset   = ( $paged - 1 ) * $per_page;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.* FROM {$this->table( 'items' )} i
				WHERE {$where_sql}
				ORDER BY {$sort} {$order}, i.id ASC
				LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, $offset ) )
			)
		);

		return array( is_array( $rows ) ? $rows : array(), $total );
	}

	/**
	 * CSV export batches.
	 *
	 * @param int   $scan_id Scan ID.
	 * @param array $filters Filters (same as list_items).
	 * @param int   $offset  Offset.
	 * @param int   $limit   Limit.
	 * @return array
	 */
	public function export_batch( $scan_id, $filters, $offset, $limit ) {
		$filters['per_page'] = $limit;
		$filters['paged']    = max( 1, (int) floor( $offset / $limit ) + 1 );
		$filters['include_deleted'] = true;
		$filters['include_excluded'] = true;

		list( $rows ) = $this->list_items( $scan_id, $filters );
		return $rows;
	}

	/* ---------------------------------------------------------------------
	 * Reference index
	 * ------------------------------------------------------------------- */

	/**
	 * Inserts reference rows (ignored when duplicated).
	 *
	 * @param array $rows Rows with ref_kind, ref_value, ref_type, ref_source.
	 * @return void
	 */
	public function insert_refs( $rows ) {
		global $wpdb;

		if ( empty( $rows ) ) {
			return;
		}

		$table  = $this->table( 'refs' );
		$scan_id = 0;
		$values  = array();
		$format  = array();

		foreach ( $rows as $row ) {
			if ( empty( $row['scan_id'] ) ) {
				continue;
			}
			$scan_id = (int) $row['scan_id'];
			$kind    = ( 'path' === $row['ref_kind'] ) ? 'path' : 'file';
			$value   = mb_strtolower( (string) $row['ref_value'] );
			$value   = mb_substr( $value, 0, 300 );
			$base    = mb_strtolower( basename( str_replace( '\\', '/', (string) $row['ref_value'] ) ) );
			$base    = mb_substr( $base, 0, 255 );

			$values[] = $wpdb->prepare(
				'(%d, %s, %s, %s, %s, %s)',
				$scan_id,
				$kind,
				$value,
				$base,
				mb_substr( (string) $row['ref_type'], 0, 40 ),
				mb_substr( (string) $row['ref_source'], 0, 255 )
			);
		}

		if ( ! $values ) {
			return;
		}

		// Chunk to keep queries under packet limits.
		foreach ( array_chunk( $values, 100 ) as $chunk ) {
			$wpdb->query( "INSERT IGNORE INTO {$table} (scan_id, ref_kind, ref_value, ref_basename, ref_type, ref_source) VALUES " . implode( ',', $chunk ) );
		}
	}

	/**
	 * References matching a file name (both full-path and file kinds).
	 *
	 * @param int    $scan_id   Scan ID.
	 * @param string $file_name File name.
	 * @return array
	 */
	public function refs_for_file( $scan_id, $file_name ) {
		global $wpdb;

		$basename = mb_strtolower( (string) $file_name );

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ref_kind, ref_value, ref_type, ref_source
				FROM {$this->table( 'refs' )}
				WHERE scan_id = %d AND ref_basename = %s
				ORDER BY ref_kind ASC",
				(int) $scan_id,
				$basename
			),
			ARRAY_A
		);
	}

	/* ---------------------------------------------------------------------
	 * Exclusions
	 * ------------------------------------------------------------------- */

	/**
	 * Loads all excluded paths (cached).
	 *
	 * @return array rel_path => true
	 */
	public function load_exclusions() {
		global $wpdb;

		if ( null !== $this->exclusions ) {
			return $this->exclusions;
		}

		$paths = $wpdb->get_col( "SELECT path FROM {$this->table( 'exclusions' )}" );
		$map   = array();
		foreach ( (array) $paths as $path ) {
			$map[ $path ] = true;
		}

		$this->exclusions = $map;
		return $map;
	}

	/**
	 * Whether a path is excluded from recommendations.
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return bool
	 */
	public function is_excluded( $rel_path ) {
		$map = $this->load_exclusions();
		return isset( $map[ $rel_path ] );
	}

	/**
	 * Adds excluded paths.
	 *
	 * @param array $paths Paths relative to wp-content.
	 * @return int Number added.
	 */
	public function add_exclusions( $paths ) {
		global $wpdb;

		$added = 0;
		$now   = current_time( 'mysql' );
		$table = $this->table( 'exclusions' );

		foreach ( (array) $paths as $path ) {
			$path = trim( str_replace( '\\', '/', (string) $path ), '/' );
			if ( '' === $path || ! WPMLA_Paths::is_safe_rel_path( $path ) ) {
				continue;
			}
			$hash = md5( $path );
			$res  = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (path_hash, path, created_at) VALUES (%s, %s, %s)",
					$hash,
					$path,
					$now
				)
			);
			if ( $res ) {
				$added++;
			}
		}

		$this->exclusions = null;
		return $added;
	}

	/**
	 * Removes excluded paths.
	 *
	 * @param array $paths Paths relative to wp-content.
	 * @return int Number removed.
	 */
	public function remove_exclusions( $paths ) {
		global $wpdb;

		$removed = 0;
		$table   = $this->table( 'exclusions' );

		foreach ( (array) $paths as $path ) {
			$path = trim( str_replace( '\\', '/', (string) $path ), '/' );
			$hash = md5( $path );
			$res  = $wpdb->query(
				$wpdb->prepare( "DELETE FROM {$table} WHERE path_hash = %s", $hash )
			);
			if ( $res ) {
				$removed += (int) $res;
			}
		}

		$this->exclusions = null;
		return $removed;
	}

	/**
	 * All exclusions as rows (settings screen).
	 *
	 * @return array
	 */
	public function get_exclusions() {
		global $wpdb;

		return (array) $wpdb->get_results( "SELECT path, created_at FROM {$this->table( 'exclusions' )} ORDER BY created_at DESC LIMIT 500", ARRAY_A );
	}

	/**
	 * Recent scans (history screen).
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public function get_scans( $limit = 20 ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table( 'scans' )} ORDER BY id DESC LIMIT %d",
				max( 1, min( 100, (int) $limit ) )
			)
		);
	}
}
