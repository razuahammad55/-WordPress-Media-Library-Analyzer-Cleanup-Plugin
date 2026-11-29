<?php
/**
 * Pre-deletion backups.
 *
 * Copies the exact files (and attachment DB rows) that are about to be
 * deleted into wp-content/uploads/wpmla-backups/ before anything is removed.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and prunes deletion backups.
 */
class WPMLA_Backup {

	/**
	 * Backup root relative to wp-content.
	 *
	 * @return string
	 */
	public function root_rel() {
		return 'uploads/wpmla-backups';
	}

	/**
	 * Absolute backup root path.
	 *
	 * @return string
	 */
	public function root_abs() {
		return WPMLA_Paths::absolute_path( $this->root_rel() );
	}

	/**
	 * Creates the backup root with deny-all web access.
	 *
	 * @return bool
	 */
	public function ensure_root() {
		$root = $this->root_abs();

		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			return false;
		}

		$htaccess = $root . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			@file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
		}

		$index = $root . '/index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php // Silence is golden.\n" );
		}

		return true;
	}

	/**
	 * Creates a backup of files and attachment records.
	 *
	 * @param array $files         Relative paths (relative to wp-content).
	 * @param array $attachment_ids Attachment IDs whose DB rows are exported.
	 * @param string $label        Short label for the folder name.
	 * @return array|WP_Error {dir_rel, files_copied, files_missing, bytes, attachments}
	 */
	public function create( $files, $attachment_ids, $label = 'delete' ) {
		if ( ! $this->ensure_root() ) {
			return new WP_Error( 'wpmla_backup_dir', __( 'Could not create the backup directory.', 'wpmla' ) );
		}

		$label    = preg_replace( '/[^a-z0-9_-]/i', '', (string) $label );
		$label    = substr( $label ? $label : 'delete', 0, 20 );
		$stamp    = gmdate( 'Ymd-His' );
		$random   = wp_generate_password( 6, false, false );
		$dir_rel  = $this->root_rel() . '/backup-' . $stamp . '-' . $random;
		$dir_abs  = WPMLA_Paths::absolute_path( $dir_rel );

		if ( ! wp_mkdir_p( $dir_abs ) ) {
			return new WP_Error( 'wpmla_backup_dir', __( 'Could not create the backup folder.', 'wpmla' ) );
		}

		$copied   = 0;
		$missing  = 0;
		$bytes    = 0;
		$copied_list = array();

		foreach ( array_unique( array_map( 'strval', (array) $files ) ) as $rel ) {
			if ( ! WPMLA_Paths::is_safe_rel_path( $rel ) ) {
				$missing++;
				continue;
			}

			$src = WPMLA_Paths::absolute_path( $rel );
			if ( ! is_file( $src ) ) {
				$missing++;
				continue;
			}

			$dest = $dir_abs . '/' . $rel;
			$dest_dir = dirname( $dest );

			if ( ! is_dir( $dest_dir ) && ! wp_mkdir_p( $dest_dir ) ) {
				$missing++;
				continue;
			}

			if ( @copy( $src, $dest ) ) {
				$copied++;
				$size           = @filesize( $src );
				$bytes         += ( false === $size ) ? 0 : (int) $size;
				$copied_list[]  = $rel;
			} else {
				$missing++;
			}
		}

		$attachment_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $attachment_ids ) ) ) );

		if ( $attachment_ids ) {
			$this->export_attachment_rows( $attachment_ids, $dir_abs . '/attachments.json' );
		}

		$manifest = array(
			'created'      => current_time( 'mysql' ),
			'label'        => $label,
			'files'        => $copied_list,
			'files_missing'=> $missing,
			'bytes'        => $bytes,
			'attachments'  => $attachment_ids,
			'plugin'       => WPMLA_VERSION,
		);
		@file_put_contents( $dir_abs . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );

		if ( 0 === $copied && ! $attachment_ids ) {
			return new WP_Error( 'wpmla_backup_empty', __( 'Backup failed: no files could be copied.', 'wpmla' ) );
		}

		$this->prune();

		return array(
			'dir_rel'       => $dir_rel,
			'files_copied'  => $copied,
			'files_missing' => $missing,
			'bytes'         => $bytes,
			'attachments'   => count( $attachment_ids ),
		);
	}

	/**
	 * Exports attachment post + meta rows as JSON.
	 *
	 * @param array  $ids Attachment IDs.
	 * @param string $dest Destination file.
	 * @return void
	 */
	private function export_attachment_rows( $ids, $dest ) {
		global $wpdb;

		$idlist = implode( ',', array_map( 'intval', $ids ) );
		$posts  = $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE ID IN ({$idlist})", ARRAY_A );
		$metas  = $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ({$idlist})", ARRAY_A );

		@file_put_contents(
			$dest,
			wp_json_encode(
				array(
					'created'  => current_time( 'mysql' ),
					'posts'    => $posts ? $posts : array(),
					'postmeta' => $metas ? $metas : array(),
				),
				JSON_PRETTY_PRINT
			)
		);
	}

	/**
	 * Keeps only the newest backup folders.
	 *
	 * @return void
	 */
	public function prune() {
		$keep  = max( 1, (int) WPMLA_Settings::get( 'backup_keep' ) );
		$root  = $this->root_abs();

		$entries = @scandir( $root );
		if ( false === $entries ) {
			return;
		}

		$dirs = array();
		foreach ( $entries as $entry ) {
			if ( 0 === strpos( $entry, 'backup-' ) && is_dir( $root . '/' . $entry ) ) {
				$dirs[] = $entry;
			}
		}

		// Folder names start with a UTC timestamp — sort descending.
		rsort( $dirs, SORT_STRING );

		foreach ( array_slice( $dirs, $keep ) as $old ) {
			self::rrmdir( $root . '/' . $old );
		}
	}

	/**
	 * Recursively deletes a directory (used only for our own backups).
	 *
	 * @param string $dir Absolute directory path.
	 * @return void
	 */
	private static function rrmdir( $dir ) {
		$real = realpath( $dir );
		$root = realpath( WP_CONTENT_DIR );

		if ( false === $real || false === $root ) {
			return;
		}
		if ( 0 !== strpos( str_replace( '\\', '/', $real ), rtrim( str_replace( '\\', '/', $root ), '/' ) . '/' ) ) {
			return; // Never escape wp-content.
		}
		if ( false === strpos( str_replace( '\\', '/', $real ), '/wpmla-backups/' ) ) {
			return; // Only our backup folders.
		}

		$items = @scandir( $real );
		if ( false === $items ) {
			return;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $real . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::rrmdir( $path );
			} else {
				@unlink( $path );
			}
		}

		@rmdir( $real );
	}
}
