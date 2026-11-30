<?php
/**
 * Pre-deletion safety verification.
 *
 * Nothing is deleted without a fresh, server-side verification that
 * re-checks references at execution time (never trusting the client).
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds deletion plans and verifies items immediately before deletion.
 */
class WPMLA_Safety {

	/**
	 * Singleton.
	 *
	 * @var WPMLA_Safety|null
	 */
	private static $instance = null;

	/**
	 * Returns the singleton.
	 *
	 * @return WPMLA_Safety
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Builds a deletion plan for a set of items.
	 *
	 * @param array $item_ids   Item IDs.
	 * @param array $confirmed_ids Items the user explicitly confirmed.
	 * @return array {items: array, total_bytes: int, eligible: int, blocked: int}
	 */
	public function build_plan( $item_ids, $confirmed_ids = array() ) {
		$store  = WPMLA_Store::instance();
		$plan   = array(
			'items'       => array(),
			'total_bytes' => 0,
			'eligible'    => 0,
			'blocked'     => 0,
		);
		$confirmed_ids = array_map( 'intval', $confirmed_ids );

		foreach ( array_unique( array_map( 'intval', $item_ids ) ) as $id ) {
			$item = $store->get_item( $id );
			if ( ! $item ) {
				continue;
			}

			$entry = $this->verify_item( $item, in_array( $id, $confirmed_ids, true ) );
			$plan['items'][] = $entry;

			if ( $entry['eligible'] ) {
				$plan['eligible']++;
				$plan['total_bytes'] += $entry['bytes'];
			} else {
				$plan['blocked']++;
			}
		}

		return $plan;
	}

	/**
	 * Verifies one item for deletion.
	 *
	 * @param object $item     Item row.
	 * @param bool   $confirmed Whether the user confirmed this specific item.
	 * @return array
	 */
	public function verify_item( $item, $confirmed = false ) {
		$store      = WPMLA_Store::instance();
		$blockers   = array();
		$warnings   = array();
		$files      = array();
		$needs_confirm = false;
		$type       = 'file';

		$status = (string) $item->usage_status;

		// ---- Basic eligibility. ------------------------------------------.
		if ( $item->deleted ) {
			$blockers[] = array( 'code' => 'already_deleted', 'params' => array() );
		}
		if ( $item->excluded ) {
			$blockers[] = array( 'code' => 'excluded', 'params' => array() );
		}

		if ( 'used' === $status ) {
			// Full delete power with a warning: the admin explicitly confirms
			// deleting an in-use file (frontend risk is spelled out in UI).
			$needs_confirm = true;
			$warnings[]    = array( 'code' => 'status_used', 'params' => array() );
			if ( ! $item->is_derivative && $item->in_library ) {
				$type = 'attachment';
			}
		} elseif ( 'pending' === $status || 'excluded' === $status ) {
			$blockers[] = array( 'code' => 'status_pending', 'params' => array() );
		} elseif ( 'missing' === $status ) {
			$type          = 'record';
			$needs_confirm = true; // Only removes the DB record; the file is already gone.
		} else {
			// unused | orphan.
			// Hard security block only: path must resolve inside wp-content
			// and never be the plugin's own backup folder.
			if ( ! WPMLA_Paths::is_removable_path( $item->rel_path ) ) {
				$blockers[] = array( 'code' => 'unsafe_path', 'params' => array() );
			}

			$abs = WPMLA_Paths::absolute_path( $item->rel_path );
			if ( ! @file_exists( $abs ) ) {
				$blockers[] = array( 'code' => 'file_gone', 'params' => array() );
			}

			// Never delete a base file while its generated thumbnails exist
			// as registered attachments — delete the attachment instead.
			if ( ! $item->is_derivative && $item->in_library ) {
				$type = 'attachment';
			}

			// Theme/plugin/backup-adjacent locations: warn + confirm, never
			// hard-block — the plugin has full permission to delete.
			if ( ! WPMLA_Paths::is_deletable_path( $item->rel_path ) ) {
				$needs_confirm = true;
				$warnings[]    = array( 'code' => 'not_deletable', 'params' => array() );
			}

			if ( 'high' !== $item->confidence ) {
				$needs_confirm = true;
				$warnings[]    = array(
					'code'   => 'medium' === $item->confidence ? 'medium_confidence' : 'low_confidence',
					'params' => array(),
				);
			}

			// Fresh references (executed now, not from the cached scan):
			// surfaced as a warning with the exact source — confirm to proceed.
			$fresh = $this->fresh_reference_check( $item );
			foreach ( $fresh as $hit ) {
				$needs_confirm = true;
				$warnings[]    = array(
					'code'   => 'fresh_refs',
					'params' => array( 'source' => $hit ),
				);
			}
		}

		// Deleting a large file: show an informational warning.
		if ( $item->is_oversized && 'record' !== $type && ! $blockers ) {
			$warnings[] = array(
				'code'   => 'large_file',
				'params' => array( 'size' => WPMLA_Paths::format_size( (int) $item->file_size ) ),
			);
		}

		// Scan-cached references (theme files etc.): warn + confirm instead
		// of blocking — the source is shown so the admin can judge.
		if ( ! $blockers ) {
			$refs = $store->refs_for_file( $item->scan_id, $item->file_name );
			if ( $refs ) {
				$first        = $refs[0];
				$needs_confirm = true;
				$warnings[]   = array(
					'code'   => 'cached_refs',
					'params' => array( 'source' => isset( $first['ref_source'] ) ? $first['ref_source'] : '' ),
				);
			}
		}

		// ---- File list for backup + deletion. ----------------------------.
		if ( 'file' === $type || 'attachment' === $type ) {
			$files = $this->files_for_item( $item, $type, $warnings );
		}

		// Items needing confirmation (medium confidence, missing records)
		// become eligible only when explicitly confirmed per item.
		$eligible = empty( $blockers ) && ( ! $needs_confirm || $confirmed );

		$bytes = 0;
		foreach ( $files as $rel ) {
			$abs  = WPMLA_Paths::absolute_path( $rel );
			$size = @filesize( $abs );
			$bytes += ( false === $size ) ? 0 : (int) $size;
		}
		if ( 'record' === $type ) {
			$bytes = (int) $item->file_size;
		}

		return array(
			'id'             => (int) $item->id,
			'file_name'      => (string) $item->file_name,
			'rel_path'       => (string) $item->rel_path,
			'type'           => $type,
			'attachment_id'  => $item->attachment_id ? (int) $item->attachment_id : 0,
			'confidence'     => (string) $item->confidence,
			'status'         => $status,
			'files'          => array_values( array_unique( $files ) ),
			'bytes'          => $bytes,
			'eligible'       => (bool) $eligible,
			'needs_confirm'  => (bool) $needs_confirm,
			'blockers'       => $blockers,
			'warnings'       => $warnings,
		);
	}

	/**
	 * Collects every file that belongs to an item (incl. thumbnails).
	 *
	 * @param object $item     Item row.
	 * @param string $type     attachment|file.
	 * @param array  $warnings Warnings (by reference).
	 * @return array Relative paths.
	 */
	private function files_for_item( $item, $type, &$warnings ) {
		$files = array( $item->rel_path );

		if ( 'attachment' === $type && $item->attachment_id ) {
			$meta = wp_get_attachment_metadata( (int) $item->attachment_id );
			if ( is_array( $meta ) && ! empty( $meta['file'] ) ) {
				$uploads_rel = WPMLA_Paths::relative_path( wp_get_upload_dir()['basedir'] );
				if ( ! is_string( $uploads_rel ) || '' === $uploads_rel ) {
					$uploads_rel = 'uploads';
				}
				$base_rel = $uploads_rel . '/' . ltrim( str_replace( '\\', '/', (string) $meta['file'] ), '/' );
				$files[]  = $base_rel;
				$dir      = dirname( $base_rel );

				if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
					foreach ( $meta['sizes'] as $size ) {
						if ( ! empty( $size['file'] ) ) {
							$files[] = $dir . '/' . $size['file'];
						}
					}
				}
				if ( ! empty( $meta['original_image'] ) ) {
					$files[] = $dir . '/' . $meta['original_image'];
				}
			}
		}

		if ( ! $item->is_derivative ) {
			// Include generated thumbnails found on disk (registration state
			// independent) so the whole group disappears together. Metadata
			// "sizes" added above are de-duplicated below.
			$ext  = (string) pathinfo( $item->file_name, PATHINFO_EXTENSION );
			$dir  = WPMLA_Paths::split( $item->rel_path )[0];
			foreach ( WPMLA_Paths::find_siblings( $dir, $item->file_name, '.' . strtolower( $ext ) ) as $sibling ) {
				$sibling_rel = ( '' === $dir ) ? $sibling : $dir . '/' . $sibling;

				if ( ! WPMLA_Paths::is_removable_path( $sibling_rel ) ) {
					continue;
				}

				// Skip siblings that are registered attachments themselves
				// (e.g. separately edited images).
				if ( $this->is_registered_file( $item->scan_id, $sibling_rel ) ) {
					$warnings[] = array(
						'code'   => 'sibling_registered',
						'params' => array( 'file' => $sibling ),
					);
					continue;
				}

				$files[] = $sibling_rel;
				$warnings[] = array(
					'code'   => 'sibling_included',
					'params' => array( 'file' => $sibling ),
				);
			}
		}

		// Keep only safe, existing paths.
		$valid = array();
		foreach ( array_unique( $files ) as $rel ) {
			if ( WPMLA_Paths::is_safe_rel_path( $rel ) && WPMLA_Paths::resolves_inside_content( $rel ) ) {
				$valid[] = $rel;
			}
		}

		return $valid;
	}

	/**
	 * Whether a relative path is a registered attachment file in this scan.
	 *
	 * @param int    $scan_id  Scan ID.
	 * @param string $rel_path Path relative to wp-content.
	 * @return bool
	 */
	private function is_registered_file( $scan_id, $rel_path ) {
		global $wpdb;

		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT attachment_id FROM {$wpdb->prefix}wpmla_index
				WHERE scan_id = %d AND path_key = %s
				LIMIT 1",
				(int) $scan_id,
				(string) $rel_path
			)
		);

		return ! empty( $found );
	}

	/**
	 * Fresh, targeted reference checks executed at deletion time.
	 *
	 * @param object $item Item row.
	 * @return array Human-readable sources of found references.
	 */
	public function fresh_reference_check( $item ) {
		global $wpdb;

		$store = WPMLA_Store::instance();
		$hits  = array();

		$like = '%' . $store->escape_like( $item->file_name ) . '%';

		// Never count the attachment's own row/metadata as a reference.
		$own_id = $item->attachment_id ? (int) $item->attachment_id : 0;

		$post_id = $wpdb->get_var(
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
		if ( $post_id ) {
			$hits[] = sprintf( __( 'post #%s', 'wpmla' ), $post_id );
		}

		$meta_post = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE post_id <> %d AND meta_value LIKE %s LIMIT 1",
				$own_id,
				$like
			)
		);
		if ( $meta_post ) {
			$hits[] = sprintf( __( 'metadata of post #%s', 'wpmla' ), $meta_post );
		}

		$option = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_value LIKE %s LIMIT 1",
				$like
			)
		);
		if ( $option ) {
			$hits[] = sprintf( __( 'option "%s"', 'wpmla' ), $option );
		}

		$comment_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT comment_ID FROM ' . $wpdb->comments . ' WHERE comment_content LIKE %s LIMIT 1',
				$like
			)
		);
		if ( $comment_id ) {
			$hits[] = sprintf( __( 'comment #%s', 'wpmla' ), $comment_id );
		}

		$term_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT term_taxonomy_id FROM ' . $wpdb->term_taxonomy . ' WHERE description LIKE %s LIMIT 1',
				$like
			)
		);
		if ( $term_id ) {
			$hits[] = sprintf( __( 'term #%s', 'wpmla' ), $term_id );
		}

		$umeta_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT umeta_id FROM ' . $wpdb->usermeta . ' WHERE meta_value LIKE %s LIMIT 1',
				$like
			)
		);
		if ( $umeta_id ) {
			$hits[] = sprintf( __( 'user profile field #%s', 'wpmla' ), $umeta_id );
		}

		if ( $item->attachment_id ) {
			$thumb_post = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %d LIMIT 1",
					(int) $item->attachment_id
				)
			);
			if ( $thumb_post ) {
				$hits[] = sprintf( __( 'featured image on post #%s', 'wpmla' ), $thumb_post );
			}

			// Any *_id / *_ids meta holding this attachment (banner_id, …).
			$id_str = (string) (int) $item->attachment_id;
			$id_post = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta}
					WHERE post_id <> %d AND meta_key <> '_thumbnail_id'
					AND (meta_key LIKE '%%_id' OR meta_key LIKE '%%_ids')
					AND (meta_value = %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s)
					LIMIT 1",
					$own_id,
					$id_str,
					$id_str . ',%',
					'%,' . $id_str,
					'%,' . $id_str . ',%'
				)
			);
			if ( $id_post ) {
				$hits[] = sprintf( __( 'image ID on post #%s', 'wpmla' ), $id_post );
			}
		}

		return $hits;
	}
}
