<?php
/**
 * Deletion executor: preview, backup, verified removal.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Executes verified deletions of unused/orphaned media.
 */
class WPMLA_Cleanup {

	/**
	 * Singleton.
	 *
	 * @var WPMLA_Cleanup|null
	 */
	private static $instance = null;

	/**
	 * Returns the singleton.
	 *
	 * @return WPMLA_Cleanup
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Builds a preview plan (shown in the confirmation dialog).
	 *
	 * @param array $item_ids Item IDs.
	 * @return array Plan from WPMLA_Safety::build_plan().
	 */
	public function preview( $item_ids ) {
		return WPMLA_Safety::instance()->build_plan( $item_ids );
	}

	/**
	 * Executes a deletion after re-verification.
	 *
	 * @param array $item_ids     Item IDs.
	 * @param bool  $backup       Whether to back files up first.
	 * @param array $confirmed_ids Items the user explicitly confirmed.
	 * @return array {results: array, bytes_freed: int, backup: array|null}
	 */
	public function execute( $item_ids, $backup = true, $confirmed_ids = array() ) {
		$safety  = WPMLA_Safety::instance();
		$store   = WPMLA_Store::instance();
		$plan    = $safety->build_plan( $item_ids, $confirmed_ids );

		$results      = array();
		$to_delete    = array();
		$backup_files = array();
		$attach_ids   = array();

		// Pass 1: decide what can be deleted right now.
		foreach ( $plan['items'] as $entry ) {
			if ( ! $entry['eligible'] ) {
				$has_blockers = ! empty( $entry['blockers'] );
				$results[ $entry['id'] ] = array(
					'id'       => $entry['id'],
					'success'  => false,
					'error'    => $has_blockers ? 'blocked' : 'needs_confirmation',
					'blockers' => $entry['blockers'],
				);
				continue;
			}

			$to_delete[] = $entry;
			$backup_files = array_merge( $backup_files, $entry['files'] );
			if ( $entry['attachment_id'] ) {
				$attach_ids[] = $entry['attachment_id'];
			}
		}

		if ( ! $to_delete ) {
			return array(
				'results'     => $results,
				'bytes_freed' => 0,
				'backup'      => null,
			);
		}

		// Pass 2: optional backup of every file + record that will go away.
		$backup_info = null;
		if ( $backup ) {
			$backup_engine = new WPMLA_Backup();
			$backup_result = $backup_engine->create( $backup_files, $attach_ids, 'media-cleanup' );

			if ( is_wp_error( $backup_result ) ) {
				foreach ( $to_delete as $entry ) {
					$results[ $entry['id'] ] = array(
						'id'      => $entry['id'],
						'success' => false,
						'error'   => 'backup_failed',
						'message' => $backup_result->get_error_message(),
					);
				}
				return array(
					'results'     => $results,
					'bytes_freed' => 0,
					'backup'      => null,
				);
			}

			$backup_info = $backup_result;
		}

		// Pass 3: delete.
		$bytes_freed = 0;

		foreach ( $to_delete as $entry ) {
			$ok    = false;
			$freed = 0;

			if ( 'file' === $entry['type'] || 'attachment' === $entry['type'] ) {
				// Attachment records go through the WordPress API so DB rows,
				// metadata and generated sizes stay consistent.
				if ( 'attachment' === $entry['type'] && $entry['attachment_id'] ) {
					$deleted_post = wp_delete_attachment( $entry['attachment_id'], true );
					$ok           = ( false !== $deleted_post );
					$freed        = (int) $entry['bytes'];

					// Sweep group files the API may have missed (e.g. when
					// attachment metadata lacks the generated sizes list).
					if ( $ok ) {
						foreach ( $entry['files'] as $rel ) {
							if ( file_exists( WPMLA_Paths::absolute_path( $rel ) ) ) {
								$this->unlink_validated( $rel );
							}
						}
					}
				} else {
					$removed = 0;
					foreach ( $entry['files'] as $rel ) {
						if ( $this->unlink_validated( $rel ) ) {
							$removed++;
						}
					}
					$ok    = ( $removed > 0 );
					$freed = (int) $entry['bytes'];
				}

				// Mark related scan rows as deleted.
				$store->update_item(
					$entry['id'],
					array( 'deleted' => $ok ? 1 : 0 )
				);
				$this->mark_related_deleted( $entry, $ok );
			} elseif ( 'record' === $entry['type'] && $entry['attachment_id'] ) {
				$deleted_post = wp_delete_attachment( $entry['attachment_id'], true );
				$ok           = ( false !== $deleted_post );
				$freed        = 0;

				$store->update_item(
					$entry['id'],
					array( 'deleted' => $ok ? 1 : 0 )
				);
				$this->mark_related_deleted( $entry, $ok );
			}

			$results[ $entry['id'] ] = array(
				'id'       => $entry['id'],
				'success'  => $ok,
				'error'    => $ok ? '' : 'delete_failed',
				'bytes'    => $freed,
				'files'    => count( $entry['files'] ),
			);

			if ( $ok ) {
				$bytes_freed += $freed;
			}
		}

		return array(
			'results'     => $results,
			'bytes_freed' => $bytes_freed,
			'backup'      => $backup_info,
		);
	}

	/**
	 * Deletes a file after full path validation.
	 *
	 * @param string $rel Relative path (relative to wp-content).
	 * @return bool
	 */
	private function unlink_validated( $rel ) {
		if ( ! WPMLA_Paths::is_safe_rel_path( $rel ) ) {
			return false;
		}
		// Security only: inside wp-content, never the backup folder.
		// Theme/plugin locations are deletable after explicit confirmation.
		if ( ! WPMLA_Paths::is_removable_path( $rel ) ) {
			return false;
		}

		$abs  = WPMLA_Paths::absolute_path( $rel );
		$real = realpath( $abs );
		if ( false === $real || ! is_file( $real ) ) {
			return false;
		}

		// Realpath must still be inside wp-content.
		$base = realpath( WP_CONTENT_DIR );
		if ( false === $base ) {
			return false;
		}
		$base   = rtrim( str_replace( '\\', '/', $base ), '/' );
		$real_n = str_replace( '\\', '/', $real );
		if ( 0 !== strpos( $real_n, $base . '/' ) ) {
			return false;
		}
		if ( false !== strpos( $real_n, '/wpmla-backups/' ) ) {
			return false;
		}

		return @unlink( $real );
	}

	/**
	 * Marks derivative/attachment-related items as deleted in the results.
	 *
	 * @param array $entry Plan entry.
	 * @param bool  $ok    Whether deletion succeeded.
	 * @return void
	 */
	private function mark_related_deleted( $entry, $ok ) {
		if ( ! $ok ) {
			return;
		}

		global $wpdb;
		$store = WPMLA_Store::instance();

		$item    = $store->get_item( $entry['id'] );
		$scan_id = $item ? (int) $item->scan_id : 0;

		// Any other items whose files were removed as part of this entry.
		if ( $scan_id && $entry['files'] ) {
			foreach ( $entry['files'] as $rel ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$store->table( 'items' )} SET deleted = 1 WHERE scan_id = %d AND rel_path = %s AND deleted = 0",
						$scan_id,
						(string) $rel
					)
				);
			}
		}

		// Items pointing at the same attachment record.
		if ( $entry['attachment_id'] ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$store->table( 'items' )} SET deleted = 1 WHERE attachment_id = %d AND deleted = 0",
					(int) $entry['attachment_id']
				)
			);
		}
	}
}
