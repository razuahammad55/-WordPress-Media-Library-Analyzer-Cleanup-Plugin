<?php
/**
 * Filesystem scanning stages: counting, main scan, missing-file verification.
 *
 * Every stage method follows the runner contract:
 *   ['done' => bool, 'cursor' => array, 'stats' => array, 'progress' => float|null]
 * The runner persists cursor/stats/stage transitions in a single write.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Walks wp-content in resumable batches. Read-only: never modifies files.
 */
class WPMLA_Filesystem_Scanner {

	use WPMLA_Batch_Budget;

	/**
	 * Directory counting stage.
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function count_batch( $scan, $stats ) {
		$cursor = $this->decode_cursor( $scan, array( 'stack' => array( '' ), 'dir' => null, 'offset' => 0 ) );
		$limit  = max( 100, (int) WPMLA_Settings::get( 'batch_size' ) * 5 );

		$this->start_budget();

		$done = false;

		for ( $n = 0; $n < $limit; $n++ ) {
			if ( $this->budget_exceeded() ) {
				break;
			}

			$entry = $this->next_entry( $cursor );
			if ( null === $entry ) {
				$done = true;
				break;
			}

			if ( 'dir' === $entry['type'] ) {
				$cursor['stack'][] = $entry['rel'];
				continue;
			}

			$ext = $this->extension_of( $entry['name'] );
			if ( '' === $ext || ! $this->is_enabled_ext( $ext ) ) {
				continue;
			}

			$abs  = WPMLA_Paths::absolute_path( $entry['rel'] );
			$size = @filesize( $abs );

			$stats['total_media'] = (int) ( isset( $stats['total_media'] ) ? $stats['total_media'] : 0 ) + 1;
			$stats['total_bytes'] = (int) ( isset( $stats['total_bytes'] ) ? $stats['total_bytes'] : 0 ) + ( $size ? (int) $size : 0 );
		}

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => $done ? 1.0 : null,
		);
	}

	/**
	 * Main filesystem scan stage.
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function scan_batch( $scan, $stats ) {
		$cursor = $this->decode_cursor( $scan, array( 'stack' => array( '' ), 'dir' => null, 'offset' => 0 ) );
		$limit  = max( 10, min( 1000, (int) WPMLA_Settings::get( 'batch_size' ) ) );

		$this->start_budget();

		$store       = WPMLA_Store::instance();
		$exclusions  = $store->load_exclusions();
		$dir_map     = array();
		$dir_map_for = null;
		$found_flush = array();
		$files_seen  = 0;
		$media_seen  = 0;
		$done        = false;
		$processed   = 0;

		while ( $processed < $limit ) {
			if ( $this->budget_exceeded() ) {
				break;
			}

			$entry = $this->next_entry( $cursor );
			if ( null === $entry ) {
				$done = true;
				break;
			}
			$processed++;

			if ( 'dir' === $entry['type'] ) {
				$cursor['stack'][] = $entry['rel'];
				continue;
			}

			$files_seen++;

			$dir  = $entry['dir'];
			$name = $entry['name'];
			$rel  = $entry['rel'];

			$ext = $this->extension_of( $name );
			if ( '' === $ext || ! $this->is_enabled_ext( $ext ) ) {
				continue;
			}

			// Attachment index map for the current directory (loaded once).
			if ( $dir_map_for !== $dir ) {
				$dir_map     = $store->get_index_for_dir( $scan->id, $dir );
				$dir_map_for = $dir;
			}

			$abs   = WPMLA_Paths::absolute_path( $rel );
			$size  = @filesize( $abs );
			$size  = ( false === $size ) ? 0 : (int) $size;
			$mtime = @filemtime( $abs );
			$mtime = ( false === $mtime ) ? 0 : (int) $mtime;

			$lower       = strtolower( $name );
			$attachment  = isset( $dir_map[ $lower ] ) ? $dir_map[ $lower ] : null;
			$attach_id   = $attachment ? (int) $attachment['attachment_id'] : null;
			$in_library  = $attachment ? 1 : 0;
			$is_derivative = 0;
			$base_name   = null;

			// Generated thumbnails / -scaled versions of a registered image.
			if ( ! $attachment ) {
				$parsed = WPMLA_Paths::parse_derivative( $name );
				if ( $parsed ) {
					$is_derivative = 1;
					$base_name    = $parsed[0];
					$base_lower   = strtolower( $parsed[0] );
					if ( isset( $dir_map[ $base_lower ] ) ) {
						$in_library = 1;
						$attach_id  = (int) $dir_map[ $base_lower ]['attachment_id'];
					}
				}
			}

			$is_image = WPMLA_Paths::is_image_ext( $ext );
			$width    = null;
			$height   = null;
			$format   = strtoupper( ( 'jpeg' === $ext ) ? 'jpg' : $ext );
			$mime     = '';

			if ( $is_image ) {
				list( $width, $height ) = WPMLA_Paths::image_dimensions( $abs, $ext );
				$mime = $this->mime_for_ext( $ext );
			}

			$reasons      = array();
			$rec          = 'none';
			$rec_params   = null;
			$is_oversized = 0;

			if ( $is_image ) {
				$is_oversized = $this->analyze_oversized( $ext, $size, $width, $height, $reasons, $rec, $rec_params );
			}

			// Files excluded by the user or the exclude setting are recorded
			// but never analysed or recommended.
			$excluded = ( isset( $exclusions[ $rel ] ) || $this->is_excluded_rel( $rel ) ) ? 1 : 0;

			$item = array(
				'scan_id'        => $scan->id,
				'rel_path'       => $rel,
				'file_name'      => $name,
				'file_size'      => $size,
				'mtime'          => $mtime,
				'media_type'     => WPMLA_Paths::media_type_for_ext( $ext ),
				'format'         => $format,
				'mime'           => $mime,
				'width'          => $width,
				'height'         => $height,
				'in_library'     => $in_library,
				'attachment_id'  => $attach_id,
				'is_derivative'  => $is_derivative,
				'base_name'      => $base_name,
				'is_oversized'   => $is_oversized,
				'reasons'        => $reasons,
				'recommendation' => $rec,
				'rec_params'     => $rec_params,
				'excluded'       => $excluded,
				'usage_status'   => $excluded ? 'excluded' : 'pending',
			);

			if ( $excluded ) {
				$item['reasons'] = array( array( 'code' => 'excluded', 'params' => array() ) );
			}

			$store->insert_item( $item );

			if ( $attach_id ) {
				$found_flush[] = $attach_id;
				if ( count( $found_flush ) >= 50 ) {
					$store->mark_found( $scan->id, $found_flush );
					$found_flush = array();
				}
			}

			$media_seen++;
		}

		if ( $found_flush ) {
			$store->mark_found( $scan->id, $found_flush );
		}

		$stats['files_scanned'] = (int) ( isset( $stats['files_scanned'] ) ? $stats['files_scanned'] : 0 ) + $files_seen;
		$stats['media_scanned'] = (int) ( isset( $stats['media_scanned'] ) ? $stats['media_scanned'] : 0 ) + $media_seen;

		$progress = null;
		if ( ! empty( $stats['total_media'] ) ) {
			$progress = min( 1.0, ( $stats['media_scanned'] ) / max( 1, (int) $stats['total_media'] ) );
		}

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => $done ? 1.0 : $progress,
		);
	}

	/**
	 * Verifies indexed attachments still exist; creates "missing" items.
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function verify_missing_batch( $scan, $stats ) {
		$cursor = $this->decode_cursor( $scan, array( 'after' => 0 ) );
		$limit  = max( 10, min( 500, (int) WPMLA_Settings::get( 'batch_size' ) ) );

		$this->start_budget();

		$store = WPMLA_Store::instance();
		$rows  = $store->index_missing_batch( $scan->id, (int) $cursor['after'], $limit );

		if ( ! $rows ) {
			return array(
				'done'     => true,
				'cursor'   => $cursor,
				'stats'    => $stats,
				'progress' => 1.0,
			);
		}

		global $wpdb;

		// Preload attachment metadata for this batch (dimensions, filesize).
		$ids    = array_map( 'intval', wp_list_pluck( $rows, 'attachment_id' ) );
		$idlist = implode( ',', $ids );
		$meta_rows = $wpdb->get_results(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta}
			WHERE meta_key = '_wp_attachment_metadata' AND post_id IN ({$idlist})",
			ARRAY_A
		);
		$meta_map = array();
		foreach ( (array) $meta_rows as $meta_row ) {
			$meta_map[ (int) $meta_row['post_id'] ] = maybe_unserialize( $meta_row['meta_value'] );
		}

		$found_ids = array();

		foreach ( $rows as $row ) {
			$cursor['after'] = (int) $row['attachment_id'];
			$path_key        = (string) $row['path_key'];

			// External URLs are not "missing local files".
			if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $path_key ) ) {
				$found_ids[] = (int) $row['attachment_id'];
				continue;
			}

			if ( ! WPMLA_Paths::is_safe_rel_path( $path_key ) ) {
				continue;
			}

			$abs = WPMLA_Paths::absolute_path( $path_key );
			if ( @file_exists( $abs ) ) {
				$found_ids[] = (int) $row['attachment_id'];
				continue;
			}

			$meta   = isset( $meta_map[ (int) $row['attachment_id'] ] ) ? $meta_map[ (int) $row['attachment_id'] ] : null;
			$width  = ( is_array( $meta ) && isset( $meta['width'] ) ) ? (int) $meta['width'] : null;
			$height = ( is_array( $meta ) && isset( $meta['height'] ) ) ? (int) $meta['height'] : null;
			$fsize  = ( is_array( $meta ) && isset( $meta['filesize'] ) ) ? (int) $meta['filesize'] : 0;
			$ext    = $this->extension_of( $row['file_name'] );

			$store->insert_item(
				array(
					'scan_id'        => $scan->id,
					'rel_path'       => $path_key,
					'file_name'      => $row['file_name'],
					'file_size'      => $fsize,
					'mtime'          => 0,
					'media_type'     => WPMLA_Paths::media_type_for_ext( $ext ),
					'format'         => strtoupper( ( 'jpeg' === $ext ) ? 'jpg' : $ext ),
					'width'          => $width,
					'height'         => $height,
					'in_library'     => 1,
					'attachment_id'  => (int) $row['attachment_id'],
					'usage_status'   => 'missing',
					'reasons'        => array( array( 'code' => 'missing_file', 'params' => array() ) ),
					'recommendation' => 'missing_record',
				)
			);
		}

		if ( $found_ids ) {
			$store->mark_found( $scan->id, $found_ids );
		}

		$total = max( 1, (int) ( isset( $stats['index_total'] ) ? $stats['index_total'] : 1 ) );
		$done  = count( $rows ) < $limit;

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => $done ? 1.0 : min( 1.0, $cursor['after'] / $total ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Directory walking
	 * ------------------------------------------------------------------- */

	/**
	 * Yields the next filesystem entry for a resumable cursor.
	 *
	 * @param array $cursor Cursor by reference: stack, dir, offset.
	 * @return array|null {type: file|dir, rel, dir, name} or null when exhausted.
	 */
	private function next_entry( &$cursor ) {
		$content = rtrim( WP_CONTENT_DIR, '/\\' );

		if ( null === $cursor['dir'] && empty( $cursor['stack'] ) ) {
			return null;
		}

		while ( true ) {
			if ( null === $cursor['dir'] ) {
				if ( empty( $cursor['stack'] ) ) {
					return null;
				}
				$cursor['dir']    = (string) array_pop( $cursor['stack'] );
				$cursor['offset'] = 0;
			}

			$dir_rel = (string) $cursor['dir'];
			$abs_dir = ( '' === $dir_rel ) ? $content : WPMLA_Paths::absolute_path( $dir_rel );

			$entries = @scandir( $abs_dir );
			if ( false === $entries ) {
				$cursor['dir'] = null;
				continue;
			}

			if ( $cursor['offset'] >= count( $entries ) ) {
				$cursor['dir']    = null;
				$cursor['offset'] = 0;
				continue;
			}

			$name = $entries[ $cursor['offset'] ];
			$cursor['offset']++;

			if ( '.' === $name || '..' === $name ) {
				continue;
			}

			$rel = ( '' === $dir_rel ) ? $name : $dir_rel . '/' . $name;
			$abs = $content . '/' . $rel;

			if ( is_dir( $abs ) ) {
				if ( '.' === $name[0] || $this->is_excluded_dir( $rel ) ) {
					continue; // Hidden or excluded directory.
				}
				// Plugin directories are NEVER listed as media candidates:
				// plugin-bundled assets are not Media Library material and
				// must never appear in a delete list. (Plugin CODE is still
				// searched for references — see scan_plugins setting.)
				if ( '' === $dir_rel
					&& in_array( $name, array( 'plugins', 'mu-plugins' ), true ) ) {
					continue;
				}
				if ( ! $this->is_safe_dir( $rel, $abs ) ) {
					continue; // Escaping symlink or excessive depth.
				}
				return array(
					'type' => 'dir',
					'rel'  => $rel,
					'dir'  => $dir_rel,
					'name' => $name,
				);
			}

			if ( ! is_file( $abs ) || '.' === $name[0] ) {
				continue;
			}

			return array(
				'type' => 'file',
				'rel'  => $rel,
				'dir'  => $dir_rel,
				'name' => $name,
			);
		}
	}

	/**
	 * Guards against symlink cycles and runaway nesting.
	 *
	 * @param string $rel Directory path relative to wp-content.
	 * @param string $abs Absolute path.
	 * @return bool
	 */
	private function is_safe_dir( $rel, $abs ) {
		if ( substr_count( $rel, '/' ) >= 20 ) {
			return false;
		}

		if ( is_link( $abs ) ) {
			$real      = realpath( $abs );
			$base_real = realpath( WP_CONTENT_DIR );
			if ( false === $real || false === $base_real ) {
				return false;
			}
			$real      = rtrim( str_replace( '\\', '/', $real ), '/' );
			$base_real = rtrim( str_replace( '\\', '/', $base_real ), '/' );
			if ( 0 !== strpos( $real, $base_real . '/' ) ) {
				return false; // Points outside wp-content.
			}
		}

		return true;
	}

	/**
	 * Whether a directory matches the exclude list.
	 *
	 * @param string $rel_dir Directory relative to wp-content.
	 * @return bool
	 */
	private function is_excluded_dir( $rel_dir ) {
		static $excluded = null;
		if ( null === $excluded ) {
			$excluded = array();
			$raw      = (string) WPMLA_Settings::get( 'exclude_dirs' );
			foreach ( preg_split( '/[\r\n]+/', $raw ) as $line ) {
				$line = trim( str_replace( '\\', '/', $line ), "/ \t" );
				if ( '' !== $line ) {
					$excluded[] = $line;
				}
			}
		}

		$rel_dir = trim( str_replace( '\\', '/', $rel_dir ), '/' );
		foreach ( $excluded as $exclude ) {
			if ( $rel_dir === $exclude || 0 === strpos( $rel_dir, $exclude . '/' ) || false !== strpos( $rel_dir, '/' . $exclude . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a file path matches the exclude list (exact path or parent dir).
	 *
	 * @param string $rel_path File path relative to wp-content.
	 * @return bool
	 */
	private function is_excluded_rel( $rel_path ) {
		$rel_path = trim( str_replace( '\\', '/', (string) $rel_path ), '/' );

		$raw = (string) WPMLA_Settings::get( 'exclude_dirs' );
		foreach ( preg_split( '/[\r\n]+/', $raw ) as $line ) {
			$line = trim( str_replace( '\\', '/', $line ), "/ \t" );
			if ( '' !== $line && $line === $rel_path ) {
				return true;
			}
		}

		$parts = explode( '/', $rel_path );
		array_pop( $parts );
		$dir = implode( '/', $parts );
		return '' !== $dir && $this->is_excluded_dir( $dir );
	}

	/* ---------------------------------------------------------------------
	 * Analysis helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Lowercase extension without the dot.
	 *
	 * @param string $file_name File name.
	 * @return string
	 */
	private function extension_of( $file_name ) {
		$pos = strrpos( (string) $file_name, '.' );
		if ( false === $pos || $pos === strlen( $file_name ) - 1 ) {
			return '';
		}
		return strtolower( substr( $file_name, $pos + 1 ) );
	}

	/**
	 * Whether the extension is enabled in settings.
	 *
	 * @param string $ext Lowercase extension.
	 * @return bool
	 */
	private function is_enabled_ext( $ext ) {
		static $enabled = null;
		if ( null === $enabled ) {
			$enabled = array_flip( WPMLA_Settings::enabled_extensions() );
		}
		return isset( $enabled[ $ext ] );
	}

	/**
	 * MIME type for common image extensions.
	 *
	 * @param string $ext Lowercase extension.
	 * @return string
	 */
	private function mime_for_ext( $ext ) {
		$map = array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'avif' => 'image/avif',
			'svg'  => 'image/svg+xml',
			'bmp'  => 'image/bmp',
			'ico'  => 'image/x-icon',
			'tif'  => 'image/tiff',
			'tiff' => 'image/tiff',
		);
		return isset( $map[ $ext ] ) ? $map[ $ext ] : '';
	}

	/**
	 * Applies the oversized-image rules.
	 *
	 * @param string $ext        Lowercase extension.
	 * @param int    $size       File size in bytes.
	 * @param int|null $width    Width in px.
	 * @param int|null $height   Height in px.
	 * @param array  $reasons    Reasons (by reference).
	 * @param string $rec        Recommendation code (by reference).
	 * @param array|null $rec_params Recommendation params (by reference).
	 * @return int 1 when the image is flagged as oversized.
	 */
	private function analyze_oversized( $ext, $size, $width, $height, &$reasons, &$rec, &$rec_params ) {
		$reasons    = array();
		$rec        = 'none';
		$rec_params = null;
		$threshold  = (int) WPMLA_Settings::get( 'size_threshold_kb' ) * 1024;
		$max_dim    = (int) WPMLA_Settings::get( 'max_dimension' );
		$min_dim    = (int) WPMLA_Settings::get( 'min_dimension' );
		$check_res  = (bool) WPMLA_Settings::get( 'check_high_res' );

		$max_side = ( $width && $height ) ? max( (int) $width, (int) $height ) : 0;
		$guarded  = ( $max_side > 0 && $max_side < $min_dim ); // Tiny images skip size rules.

		$size_hit = false;
		$dim_hit  = false;

		if ( ! $guarded && $size > $threshold ) {
			$size_hit  = true;
			$reasons[] = array(
				'code'   => 'size',
				'params' => array(
					'size'  => WPMLA_Paths::format_size( $size ),
					'limit' => WPMLA_Paths::format_size( $threshold ),
				),
			);
		}

		if ( $check_res && $max_side > $max_dim ) {
			$dim_hit   = true;
			$reasons[] = array(
				'code'   => 'high_res',
				'params' => array(
					'w'   => (int) $width,
					'h'   => (int) $height,
					'max' => $max_dim,
				),
			);
		}

		if ( ! $size_hit && ! $dim_hit ) {
			return 0;
		}

		$rec        = $this->pick_recommendation( $ext, $size_hit, $dim_hit );
		$rec_params = array(
			'w'         => (int) $width,
			'h'         => (int) $height,
			'max'       => $max_dim,
			'threshold' => WPMLA_Paths::format_size( $threshold ),
		);

		return 1;
	}

	/**
	 * Chooses the primary recommendation code for an oversized image.
	 *
	 * @param string $ext      Lowercase extension.
	 * @param bool   $size_hit Size rule triggered.
	 * @param bool   $dim_hit  Dimension rule triggered.
	 * @return string
	 */
	private function pick_recommendation( $ext, $size_hit, $dim_hit ) {
		if ( 'svg' === $ext ) {
			return 'optimize_svg';
		}
		if ( 'gif' === $ext ) {
			return 'gif_convert';
		}

		$modern = in_array( $ext, array( 'webp', 'avif' ), true );

		if ( $dim_hit ) {
			return $modern ? 'resize' : 'resize_convert';
		}
		if ( $size_hit ) {
			if ( $modern ) {
				return 'compress';
			}
			return ( 'png' === $ext ) ? 'png_webp' : 'compress_webp';
		}

		return 'none';
	}

	/* ---------------------------------------------------------------------
	 * Cursor helper
	 * ------------------------------------------------------------------- */

	/**
	 * Decodes a scan cursor.
	 *
	 * @param object $scan     Scan row.
	 * @param array  $fallback Fallback cursor.
	 * @return array
	 */
	private function decode_cursor( $scan, $fallback ) {
		$decoded = json_decode( (string) $scan->scan_cursor, true );
		return is_array( $decoded ) ? array_merge( $fallback, $decoded ) : $fallback;
	}
}
