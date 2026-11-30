<?php
/**
 * Classification stage: turns pending items into used/unused/orphan
 * verdicts with confidence levels, and finalises scan statistics.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classifies scan items against the reference index.
 */
class WPMLA_Classifier {

	use WPMLA_Batch_Budget;

	/**
	 * Reference types that identify an exact attachment (bypass path conflicts).
	 *
	 * @var string[]
	 */
	private $exact_types = array( 'featured', 'meta_id', 'parent', 'attachment_link', 'content_block', 'meta_json', 'usermeta_id' );

	/**
	 * Classifies a batch of pending items.
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function classify_batch( $scan, $stats ) {
		$store = WPMLA_Store::instance();
		$items = $store->pending_items_batch( $scan->id, max( 10, min( 500, (int) WPMLA_Settings::get( 'batch_size' ) ) ) );

		$this->start_budget();

		if ( ! isset( $stats['classify_total'] ) ) {
			$stats['classify_total'] = $store->pending_count( $scan->id ) + count( $items );
		}

		if ( ! $items ) {
			return array(
				'done'     => true,
				'cursor'   => array(),
				'stats'    => $stats,
				'progress' => 1.0,
			);
		}

		$remaining_total = max( 1, (int) $stats['classify_total'] );

		foreach ( $items as $item ) {
			if ( $this->budget_exceeded() ) {
				break;
			}

			// Defer derivatives whose base item is still pending.
			if ( $item->is_derivative && $item->base_name ) {
				$base = $store->find_item_by_name( $scan->id, $item->base_name );
				if ( $base && (int) $base->id !== (int) $item->id && 'pending' === $base->usage_status ) {
					continue;
				}
			}

			$fields = $this->classify_item( $scan, $item );
			if ( $fields ) {
				$store->update_item( $item->id, $fields );
			}
		}

		$left = $store->pending_count( $scan->id );
		$done = ( 0 === $left );

		return array(
			'done'     => $done,
			'cursor'   => array(),
			'stats'    => $stats,
			'progress' => $done ? 1.0 : max( 0.0, 1.0 - ( $left / $remaining_total ) ),
		);
	}

	/**
	 * Computes classification fields for one item.
	 *
	 * @param object $scan  Scan row.
	 * @param object $item  Item row.
	 * @return array Fields for update_item() (empty when nothing to change).
	 */
	private function classify_item( $scan, $item ) {
		$store   = WPMLA_Store::instance();
		$reasons = json_decode( (string) $item->reasons, true );
		$reasons = is_array( $reasons ) ? $reasons : array();

		// ---- Generated derivatives follow their base file. ----------------.
		if ( $item->is_derivative && $item->base_name ) {
			$base = $store->find_item_by_name( $scan->id, $item->base_name );

			// A directly-referenced thumbnail keeps its base alive too:
			// srcset URLs point at the derivative, but deleting the original
			// would break the media record and regeneration.
			$own_refs    = $store->refs_for_file( $scan->id, $item->file_name );
			$own_verdict = $this->resolve_refs( $item, $own_refs );

			if ( $own_verdict['used'] ) {
				if ( $base && (int) $base->id !== (int) $item->id && 'used' !== $base->usage_status ) {
					$base_reasons = json_decode( (string) $base->reasons, true );
					$base_reasons = is_array( $base_reasons ) ? $base_reasons : array();
					$base_reasons[] = array(
						'code'   => 'used_via_derivative',
						'params' => array( 'derivative' => $item->file_name ),
					);
					$store->update_item(
						$base->id,
						array(
							'usage_status' => 'used',
							'confidence'   => '',
							'reasons'      => array_slice( $base_reasons, 0, 8 ),
						)
					);
				}

				$reasons   = array_merge( $reasons, $own_verdict['reasons'] );
				$reasons[] = array(
					'code'   => 'derivative',
					'params' => array( 'base' => $item->base_name ),
				);

				return array(
					'usage_status' => 'used',
					'confidence'   => '',
					'reasons'      => array_slice( $reasons, 0, 8 ),
					'is_oversized' => (int) $item->is_oversized,
				);
			}

			if ( $base && (int) $base->id !== (int) $item->id && 'pending' !== $base->usage_status ) {
				$reasons[] = array(
					'code'   => 'derivative',
					'params' => array( 'base' => $item->base_name ),
				);
				return array(
					'usage_status'  => $base->usage_status,
					'confidence'    => ( 'used' === $base->usage_status ) ? '' : $this->lower_confidence( $base->confidence ),
					'reasons'       => $reasons,
					'is_oversized'  => (int) $item->is_oversized,
				);
			}

			// Base still queued: stay pending so the batch retries us later.
			if ( $base && (int) $base->id !== (int) $item->id ) {
				return null;
			}

			// Base not present in the results: it was excluded, disabled or missing.
			$reasons[] = array(
				'code'   => 'derivative_unverified',
				'params' => array( 'base' => $item->base_name ),
				);
			return array(
				'usage_status' => 'orphan',
				'confidence'   => 'medium',
				'reasons'      => $reasons,
			);
		}

		// ---- Look up references for this file. ----------------------------.
		$refs         = $store->refs_for_file( $scan->id, $item->file_name );
		$verdict      = $this->resolve_refs( $item, $refs );

		$used         = $verdict['used'];
		$used_reasons = $verdict['reasons'];
		$cap_medium   = $verdict['cap_medium'];

		// A used derivative keeps its base file (srcset originals, regeneration).
		if ( ! $used && ! $item->is_derivative ) {
			$used_deriv = $store->find_used_derivative( $scan->id, $item->file_name );
			if ( $used_deriv ) {
				$used         = true;
				$used_reasons = array(
					array(
						'code'   => 'used_via_derivative',
						'params' => array( 'derivative' => $used_deriv ),
					),
				);
			}
		}

		// Display heuristic: known usage + far wider than the content column.
		$this->maybe_flag_display( $item, $used, $reasons );

		if ( $used ) {
			$reasons = array_merge( $reasons, $used_reasons );
			$fields  = array(
				'usage_status' => 'used',
				'confidence'   => '',
				'reasons'      => array_slice( $reasons, 0, 8 ),
			);
			// The display heuristic may have flagged the image as oversized.
			if ( ! empty( $item->is_oversized ) ) {
				$fields['is_oversized']   = 1;
				$fields['recommendation'] = $item->recommendation;
				$fields['rec_params']     = $item->rec_params;
			}
			return $fields;
		}

		if ( $cap_medium ) {
			$reasons[] = array(
				'code'   => 'same_name_ref',
				'params' => array(),
			);
		}

		// ---- Not referenced: decide orphan vs unused + confidence. --------.
		$flags = json_decode( (string) $scan->stats, true );
		$flags = is_array( $flags ) ? $flags : array();

		if ( ! $item->in_library ) {
			$reasons[] = array(
				'code'   => 'not_registered',
				'params' => array(),
			);

			$deletable = WPMLA_Paths::is_deletable_path( $item->rel_path );
			$confidence = 'high';

			if ( ! $deletable ) {
				$confidence = 'low';
				$reasons[]  = array(
					'code'   => 'outside_uploads',
					'params' => array(),
				);
			} elseif ( empty( $flags['theme_done'] ) || ! empty( $flags['theme_truncated'] ) ) {
				$confidence = 'medium';
				$reasons[]  = array(
					'code'   => 'theme_incomplete',
					'params' => array(),
				);
			} elseif ( $item->is_derivative ) {
				$confidence = 'medium';
			}

			return array(
				'usage_status' => 'orphan',
				'confidence'   => $confidence,
				'reasons'      => $reasons,
			);
		}

		// Registered attachment with no known references.
		$reasons[] = array(
			'code'   => 'registered_no_refs',
			'params' => array(),
		);

		$confidence = 'high';
		$index_row  = $item->attachment_id ? $this->index_row( $scan->id, (int) $item->attachment_id ) : null;

		if ( empty( $flags['theme_done'] ) || ! empty( $flags['theme_truncated'] ) ) {
			$confidence = 'medium';
			$reasons[]  = array(
				'code'   => 'theme_incomplete',
				'params' => array(),
			);
		}

		if ( $index_row && (int) $index_row['post_parent'] > 0 ) {
			$confidence = 'medium';
			$reasons[]  = array(
				'code'   => 'parent_attach',
				'params' => array(),
			);
		}

		if ( $item->attachment_id && $store->count_children( $scan->id, (int) $item->attachment_id ) > 0 ) {
			$confidence = 'medium';
			$reasons[]  = array(
				'code'   => 'has_children',
				'params' => array(),
			);
		}

		if ( $index_row && ! empty( $index_row['post_date'] ) ) {
			$uploaded = strtotime( $index_row['post_date'] );
			$scanned  = strtotime( (string) $scan->started_at );
			if ( $uploaded && $scanned && ( $scanned - $uploaded ) < ( 7 * DAY_IN_SECONDS ) ) {
				$confidence = 'medium';
				$reasons[]  = array(
					'code'   => 'recent',
					'params' => array( 'date' => date_i18n( get_option( 'date_format' ), $uploaded ) ),
				);
			}
		}

		if ( $cap_medium && 'high' === $confidence ) {
			$confidence = 'medium';
		}

		return array(
			'usage_status' => 'unused',
			'confidence'   => $confidence,
			'reasons'      => $reasons,
		);
	}

	/**
	 * Decides whether reference rows prove the file is used.
	 *
	 * @param object $item Item row.
	 * @param array  $refs Reference rows (ref_kind, ref_value, ref_type, ref_source).
	 * @return array {used: bool, reasons: array, cap_medium: bool}
	 */
	private function resolve_refs( $item, $refs ) {
		$result = array(
			'used'       => false,
			'reasons'    => array(),
			'cap_medium' => false,
		);

		if ( ! $refs ) {
			return $result;
		}

		$rel_lower    = strtolower( str_replace( '\\', '/', (string) $item->rel_path ) );
		$path_matches = array();
		$path_other   = array();
		$file_refs    = array();
		$exact_refs   = array();

		foreach ( $refs as $ref ) {
			$kind = ( 'path' === $ref['ref_kind'] ) ? 'path' : 'file';

			if ( 'path' === $kind ) {
				$suffix = strtolower( ltrim( (string) $ref['ref_value'], '/' ) );
				if ( '' !== $suffix && ( $rel_lower === $suffix || substr( $rel_lower, -strlen( $suffix ) ) === $suffix ) ) {
					$path_matches[] = $ref;
				} else {
					$path_other[] = $ref;
				}
				continue;
			}

			$file_refs[] = $ref;
			if ( in_array( $ref['ref_type'], $this->exact_types, true ) ) {
				$exact_refs[] = $ref;
			}
		}

		// Exact attachment references (featured image, ID-based meta, parent…).
		if ( $exact_refs ) {
			$result['used']    = true;
			$result['reasons'] = $this->describe_refs( $exact_refs );
			return $result;
		}

		// A matching path reference is conclusive.
		if ( $path_matches ) {
			$result['used']    = true;
			$result['reasons'] = $this->describe_refs( array_slice( $path_matches, 0, 3 ) );
			return $result;
		}

		// Basename reference with no conflicting path references.
		if ( $file_refs && ! $path_other ) {
			$result['used']    = true;
			$result['reasons'] = $this->describe_refs( array_slice( $file_refs, 0, 3 ) );
			return $result;
		}

		// Basename referenced, but other same-named files claim path matches.
		if ( $file_refs && $path_other ) {
			$result['cap_medium'] = true;
		}

		return $result;
	}

	/**
	 * Turns reference rows into reason entries.
	 *
	 * @param array $refs Reference rows.
	 * @return array
	 */
	private function describe_refs( $refs ) {
		$code_map = array(
			'featured'      => 'used_featured',
			'meta_id'       => 'used_meta',
			'parent'        => 'used_parent',
			'attachment_link'=> 'used_link',
			'content_block' => 'used_content',
			'meta_json'     => 'used_meta',
			'usermeta_id'   => 'used_meta',
			'content'       => 'used_content',
			'meta'          => 'used_meta',
			'options'       => 'used_options',
			'theme'         => 'used_theme',
		);

		$out   = array();
		$seen  = array();

		foreach ( $refs as $ref ) {
			$type = isset( $ref['ref_type'] ) ? $ref['ref_type'] : 'content';
			$code = isset( $code_map[ $type ] ) ? $code_map[ $type ] : 'used_content';

			$key = $code . '|' . ( isset( $ref['ref_source'] ) ? $ref['ref_source'] : '' );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$out[] = array(
				'code'   => $code,
				'params' => array(
					'source' => $this->human_source( $type, isset( $ref['ref_source'] ) ? $ref['ref_source'] : '' ),
				),
			);

			if ( count( $out ) >= 5 ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Human readable reference source.
	 *
	 * @param string $type   Reference type.
	 * @param string $source Raw source.
	 * @return string
	 */
	private function human_source( $type, $source ) {
		if ( 'featured' === $type && 0 === strpos( $source, 'featured:' ) ) {
			return sprintf(
				/* translators: %s: post ID */
				__( 'post #%s', 'wpmla' ),
				substr( $source, strlen( 'featured:' ) )
			);
		}
		if ( 'parent' === $type ) {
			return __( 'parent attachment', 'wpmla' );
		}
		if ( 'meta_json' === $type || 'usermeta_id' === $type ) {
			return __( 'image ID reference', 'wpmla' );
		}
		if ( 0 === strpos( $source, 'comment:' ) ) {
			return sprintf(
				/* translators: %s: comment ID */
				__( 'comment #%s', 'wpmla' ),
				substr( $source, strlen( 'comment:' ) )
			);
		}
		if ( 0 === strpos( $source, 'term:' ) ) {
			return sprintf(
				/* translators: %s: term ID */
				__( 'term #%s', 'wpmla' ),
				substr( $source, strlen( 'term:' ) )
			);
		}
		if ( 0 === strpos( $source, 'usermeta:' ) ) {
			return sprintf(
				/* translators: %s: user meta key */
				__( 'user field "%s"', 'wpmla' ),
				substr( $source, strlen( 'usermeta:' ) )
			);
		}
		if ( 0 === strpos( $source, 'post:' ) ) {
			return sprintf(
				/* translators: %s: post ID */
				__( 'post #%s', 'wpmla' ),
				substr( $source, strlen( 'post:' ) )
			);
		}
		if ( 0 === strpos( $source, 'option:' ) ) {
			return sprintf(
				/* translators: %s: option name */
				__( 'option "%s"', 'wpmla' ),
				substr( $source, strlen( 'option:' ) )
			);
		}
		if ( 'theme' === $type ) {
			return sprintf(
				/* translators: %s: theme file path */
				__( 'theme file %s', 'wpmla' ),
				$source
			);
		}
		if ( 0 === strpos( $source, 'meta:' ) ) {
			return sprintf(
				/* translators: %s: meta key */
				__( 'meta field "%s"', 'wpmla' ),
				substr( $source, strlen( 'meta:' ) )
			);
		}
		if ( preg_match( '/^(featured|meta_id|content_block):(\d+)$/', $source, $m ) ) {
			return sprintf(
				/* translators: %s: post ID */
				__( 'post #%s', 'wpmla' ),
				$m[2]
			);
		}
		return $source ? $source : __( 'content', 'wpmla' );
	}

	/**
	 * Optional display-width heuristic for images whose usage is known.
	 *
	 * @param object $item  Item row (by reference — oversized may change).
	 * @param bool   $used  Whether the image is known to be used.
	 * @param array  $reasons Reasons (by reference).
	 * @return void
	 */
	private function maybe_flag_display( $item, $used, &$reasons ) {
		if ( ! $used || ! WPMLA_Settings::get( 'check_display' ) ) {
			return;
		}
		if ( 'image' !== $item->media_type || empty( $item->width ) ) {
			return;
		}

		$content_width = (int) WPMLA_Settings::get( 'content_width' );
		if ( $content_width < 200 ) {
			return;
		}

		if ( (int) $item->width >= ( 2 * $content_width ) ) {
			$item->is_oversized = 1;
			$reasons[]          = array(
				'code'   => 'display',
				'params' => array(
					'w'     => (int) $item->width,
					'width' => $content_width,
				),
			);
			if ( empty( $item->recommendation ) || 'none' === $item->recommendation ) {
				$item->recommendation = 'resize';
				$item->rec_params     = wp_json_encode(
					array(
						'w'   => (int) $item->width,
						'h'   => (int) $item->height,
						'max' => $content_width,
					)
				);
			}
		}
	}

	/**
	 * Returns the index row for an attachment.
	 *
	 * @param int $scan_id       Scan ID.
	 * @param int $attachment_id Attachment ID.
	 * @return array|null
	 */
	private function index_row( $scan_id, $attachment_id ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT post_parent, post_date FROM {$wpdb->prefix}wpmla_index
				WHERE scan_id = %d AND attachment_id = %d",
				(int) $scan_id,
				(int) $attachment_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * One confidence step down (high -> medium -> low).
	 *
	 * @param string $confidence Confidence level.
	 * @return string
	 */
	private function lower_confidence( $confidence ) {
		if ( 'high' === $confidence ) {
			return 'medium';
		}
		return $confidence ? $confidence : 'medium';
	}

	/**
	 * Finalises a scan: aggregates counts and marks it completed.
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function finalize( $scan, $stats ) {
		$store = WPMLA_Store::instance();
		$group = $store->count_items_grouped( $scan->id );

		$stats['final_counts'] = $group;

		$store->update_scan(
			$scan->id,
			array(
				'stats'            => $stats,
				'files_scanned'    => (int) ( isset( $stats['files_scanned'] ) ? $stats['files_scanned'] : 0 ),
				'media_scanned'    => (int) ( isset( $stats['media_scanned'] ) ? $stats['media_scanned'] : 0 ),
				'oversized_count'  => $group['oversized'],
				'unused_count'     => $group['unused'],
				'orphan_count'     => $group['orphan'],
				'missing_count'    => $group['missing'],
				'used_count'       => $group['used'],
				'recoverable_bytes'=> $group['recoverable'],
				'status'           => 'completed',
				'stage'            => 'completed',
				'finished_at'      => current_time( 'mysql' ),
				'duration_ms'      => max( 0, (int) ( ( current_time( 'timestamp' ) - strtotime( (string) $scan->started_at ) ) * 1000 ) ),
			)
		);

		return array(
			'done'     => true,
			'cursor'   => array(),
			'stats'    => $stats,
			'progress' => 1.0,
		);
	}

	/**
	 * Re-analyses a single item with fresh, targeted queries.
	 *
	 * Used by the per-row "Rescan" action.
	 *
	 * @param object $item Item row.
	 * @return array Fields for update_item().
	 */
	public function rescan_item( $item ) {
		global $wpdb;

		$store  = WPMLA_Store::instance();
		$fields = array();
		$abs    = WPMLA_Paths::absolute_path( $item->rel_path );

		// 1. File still present?
		if ( ! @file_exists( $abs ) ) {
			return array(
				'usage_status' => 'missing',
				'confidence'   => '',
				'reasons'      => array( array( 'code' => 'missing_file', 'params' => array() ) ),
			);
		}

		// 2. Refresh size / dimensions.
		$size  = @filesize( $abs );
		$mtime = @filemtime( $abs );
		if ( false !== $size ) {
			$fields['file_size'] = (int) $size;
		}
		if ( false !== $mtime ) {
			$fields['mtime'] = (int) $mtime;
		}

		$ext = strtolower( (string) pathinfo( $item->file_name, PATHINFO_EXTENSION ) );
		if ( WPMLA_Paths::is_image_ext( $ext ) ) {
			list( $w, $h ) = WPMLA_Paths::image_dimensions( $abs, $ext );
			if ( $w ) {
				$fields['width'] = $w;
			}
			if ( $h ) {
				$fields['height'] = $h;
			}
		}

		// 3. Fresh reference checks (targeted, server-side LIKE queries).
		$like     = '%' . $store->escape_like( $item->file_name ) . '%';
		$found    = false;
		$reasons  = array();
		$own_id   = $item->attachment_id ? (int) $item->attachment_id : 0;

		$posts_hit = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE ID <> %d AND (post_content LIKE %s OR post_excerpt LIKE %s OR post_title LIKE %s OR guid LIKE %s)
				LIMIT 1",
				$own_id,
				$like,
				$like,
				$like,
				$like
			)
		);
		if ( $posts_hit ) {
			$found     = true;
			$reasons[] = array(
				'code'   => 'used_content',
				'params' => array( 'source' => sprintf( __( 'post #%s', 'wpmla' ), $posts_hit ) ),
			);
		}

		$meta_hit = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE post_id <> %d AND meta_value LIKE %s LIMIT 1",
				$own_id,
				$like
			)
		);
		if ( $meta_hit ) {
			$found     = true;
			$reasons[] = array(
				'code'   => 'used_meta',
				'params' => array( 'source' => sprintf( __( 'post #%s', 'wpmla' ), $meta_hit ) ),
			);
		}

		$opt_hit = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_value LIKE %s LIMIT 1",
				$like
			)
		);
		if ( $opt_hit ) {
			$found     = true;
			$reasons[] = array(
				'code'   => 'used_options',
				'params' => array( 'source' => sprintf( __( 'option "%s"', 'wpmla' ), $opt_hit ) ),
			);
		}

		// 4. Featured image check.
		if ( $item->attachment_id ) {
			$thumb = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %d LIMIT 1",
					(int) $item->attachment_id
				)
			);
			if ( $thumb ) {
				$found     = true;
				$reasons[] = array(
					'code'   => 'used_featured',
					'params' => array( 'source' => sprintf( __( 'post #%s', 'wpmla' ), $thumb ) ),
				);
			}

			// 5. Parent / children relationships.
			$parent = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_parent FROM {$wpdb->posts} WHERE ID = %d",
					(int) $item->attachment_id
				)
			);
			$children = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment'",
					(int) $item->attachment_id
				)
			);
		} else {
			$parent   = 0;
			$children = 0;
		}

		// 6. Cached theme-file references (not covered by the fresh DB checks
		// above — theme files are only read during a full scan). Database
		// references are intentionally NOT reused here: they may be stale.
		if ( ! $found ) {
			$latest  = $store->get_latest_scan();
			$ref_scan_id = ( $latest && (int) $latest->id !== (int) $item->scan_id ) ? (int) $latest->id : (int) $item->scan_id;
			$refs    = $store->refs_for_file( $ref_scan_id, $item->file_name );
			$refs    = array_filter(
				$refs,
				function ( $ref ) {
					return isset( $ref['ref_type'] ) && 'theme' === $ref['ref_type'];
				}
			);
			if ( $refs ) {
				$verdict = $this->resolve_refs( $item, $refs );
				if ( $verdict['used'] ) {
					$found   = true;
					$reasons = array_merge( $reasons, $verdict['reasons'] );
				}
			}
		}

		if ( $found ) {
			$fields['usage_status'] = 'used';
			$fields['confidence']   = '';
			$fields['reasons']      = $reasons;
			return $fields;
		}

		// 7. Not used — recompute confidence.
		$flags = json_decode( (string) $this->scan_stats( $item->scan_id ), true );
		$flags = is_array( $flags ) ? $flags : array();

		$reasons[] = $item->in_library
			? array( 'code' => 'registered_no_refs', 'params' => array() )
			: array( 'code' => 'not_registered', 'params' => array() );

		$confidence = 'high';

		if ( ! $item->in_library ) {
			$confidence = WPMLA_Paths::is_deletable_path( $item->rel_path ) ? 'high' : 'low';
			$status     = 'orphan';
			if ( 'low' === $confidence ) {
				$reasons[] = array( 'code' => 'outside_uploads', 'params' => array() );
			}
		} else {
			$status = 'unused';
			if ( empty( $flags['theme_done'] ) || ! empty( $flags['theme_truncated'] ) ) {
				$confidence = 'medium';
				$reasons[]  = array( 'code' => 'theme_incomplete', 'params' => array() );
			}
			if ( $parent && (int) $parent > 0 ) {
				$confidence = 'medium';
				$reasons[]  = array( 'code' => 'parent_attach', 'params' => array() );
			}
			if ( (int) $children > 0 ) {
				$confidence = 'medium';
				$reasons[]  = array( 'code' => 'has_children', 'params' => array() );
			}
		}

		$fields['usage_status'] = $status;
		$fields['confidence']   = $confidence;
		$fields['reasons']      = $reasons;

		return $fields;
	}

	/**
	 * Stats blob for a scan.
	 *
	 * @param int $scan_id Scan ID.
	 * @return string
	 */
	private function scan_stats( $scan_id ) {
		$scan = WPMLA_Store::instance()->get_scan( $scan_id );
		return $scan ? (string) $scan->stats : '';
	}
}
