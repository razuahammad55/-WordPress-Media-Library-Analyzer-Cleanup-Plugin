<?php
/**
 * Path, extension and formatting helpers.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Static helpers shared across scanners, safety checks and the UI.
 */
class WPMLA_Paths {

	/**
	 * Derivative suffix patterns: "-300x200", "-300x200-cropped", "-scaled".
	 *
	 * @var string
	 */
	const DERIVATIVE_REGEX = '/^(.+)-(\d+)x(\d+)(-cropped)?(\.[A-Za-z0-9]+)$/';
	const SCALED_REGEX     = '/^(.+)-scaled(\.[A-Za-z0-9]+)$/';
	const EDITED_REGEX     = '/^(.+)-e\d{10,}(\.[A-Za-z0-9]+)$/';

	/**
	 * Media type => human label.
	 *
	 * @return array
	 */
	public static function media_type_labels() {
		return array(
			'image'    => __( 'Image', 'wpmla' ),
			'video'    => __( 'Video', 'wpmla' ),
			'audio'    => __( 'Audio', 'wpmla' ),
			'document' => __( 'Document', 'wpmla' ),
			'other'    => __( 'Other', 'wpmla' ),
		);
	}

	/**
	 * Returns the media type for a file extension.
	 *
	 * @param string $ext Lowercase extension without dot.
	 * @return string
	 */
	public static function media_type_for_ext( $ext ) {
		foreach ( WPMLA_Settings::file_type_groups() as $group => $exts ) {
			if ( in_array( $ext, $exts, true ) ) {
				// Singular labels are used everywhere in storage/UI.
				if ( 'images' === $group ) {
					return 'image';
				}
				if ( 'documents' === $group ) {
					return 'document';
				}
				return $group;
			}
		}
		return 'other';
	}

	/**
	 * Whether the extension is a raster/vector image.
	 *
	 * @param string $ext Lowercase extension without dot.
	 * @return bool
	 */
	public static function is_image_ext( $ext ) {
		return in_array( $ext, WPMLA_Settings::file_type_groups()['images'], true );
	}

	/**
	 * Normalizes a stored attachment path to a wp-content relative path.
	 *
	 * Handles values like "./2024/05/a.jpg", "/wp-content/uploads/a.jpg",
	 * full URLs, and Windows separators.
	 *
	 * @param string $raw Raw value from _wp_attached_file (or similar).
	 * @return string Normalized path relative to wp-content (no leading slash).
	 */
	public static function normalize_attached_path( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}

		$raw = str_replace( '\\', '/', $raw );

		if ( preg_match( '#^https?://#i', $raw ) ) {
			$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
			$raw  = $path ? $path : $raw;
		}

		// Strip query/fragment leftovers.
		$raw = preg_replace( '/[?#].*$/', '', $raw );

		$raw = ltrim( $raw, '/' );
		$raw = preg_replace( '#^\./#', '', $raw );

		// Values may be relative to wp-content or to the uploads dir.
		$lower = strtolower( $raw );
		$pos   = strpos( $lower, 'wp-content/' );
		if ( false !== $pos ) {
			$raw = substr( $raw, $pos + strlen( 'wp-content/' ) );
		}

		return trim( $raw, '/' );
	}

	/**
	 * Splits a normalized path into directory and filename parts.
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return array{0:string,1:string} [dir, file] — dir is '' for the root.
	 */
	public static function split( $rel_path ) {
		$rel_path = trim( str_replace( '\\', '/', (string) $rel_path ), '/' );
		$pos      = strrpos( $rel_path, '/' );

		if ( false === $pos ) {
			return array( '', $rel_path );
		}
		return array( substr( $rel_path, 0, $pos ), substr( $rel_path, $pos + 1 ) );
	}

	/**
	 * Absolute filesystem path for a wp-content relative path.
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return string
	 */
	public static function absolute_path( $rel_path ) {
		return rtrim( WP_CONTENT_DIR, '/\\' ) . '/' . ltrim( str_replace( '\\', '/', $rel_path ), '/' );
	}

	/**
	 * Converts an absolute path inside wp-content to a relative one.
	 *
	 * @param string $absolute Absolute path.
	 * @return string|null Null when the path is outside wp-content.
	 */
	public static function relative_path( $absolute ) {
		$base     = rtrim( str_replace( '\\', '/', (string) WP_CONTENT_DIR ), '/' );
		$absolute = rtrim( str_replace( '\\', '/', (string) $absolute ), '/' );

		if ( 0 !== stripos( $absolute, $base . '/' ) && strtolower( $absolute ) !== strtolower( $base ) ) {
			return null;
		}

		return ltrim( substr( $absolute, strlen( $base ) ), '/' );
	}

	/**
	 * Validates a relative path before any filesystem operation.
	 *
	 * Rejects traversal, absolute paths, null bytes and streams.
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return bool
	 */
	public static function is_safe_rel_path( $rel_path ) {
		$rel_path = (string) $rel_path;

		if ( '' === $rel_path || false !== strpos( $rel_path, "\0" ) ) {
			return false;
		}
		if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $rel_path ) ) { // stream wrappers / URLs.
			return false;
		}
		if ( false !== strpos( $rel_path, '..' ) ) {
			return false;
		}
		if ( 0 === strpos( $rel_path, '/' ) || preg_match( '#^[a-z]:#i', $rel_path ) ) {
			return false;
		}

		$normalized = str_replace( '\\', '/', $rel_path );
		if ( '' === $normalized || 0 === strpos( $normalized, '/' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a validated relative path resolves inside wp-content.
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return bool
	 */
	public static function resolves_inside_content( $rel_path ) {
		if ( ! self::is_safe_rel_path( $rel_path ) ) {
			return false;
		}

		$absolute = self::absolute_path( $rel_path );
		$real     = realpath( $absolute );
		$base     = realpath( WP_CONTENT_DIR );

		if ( false === $real || false === $base ) {
			return false;
		}

		$real = str_replace( '\\', '/', $real );
		$base = rtrim( str_replace( '\\', '/', $base ), '/' );

		return 0 === strpos( $real, $base . '/' );
	}

	/**
	 * Security-only removal check: the path resolves inside wp-content and
	 * is not the plugin's own backup folder. Theme/plugin locations are
	 * allowed here — they only lower the confidence rating (the admin can
	 * still delete them after an explicit confirmation).
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return bool
	 */
	public static function is_removable_path( $rel_path ) {
		if ( ! self::resolves_inside_content( $rel_path ) ) {
			return false;
		}

		$normalized = strtolower( str_replace( '\\', '/', trim( $rel_path, '/' ) ) );
		if ( 0 === strpos( $normalized, 'uploads/wpmla-backups' ) ) {
			return false;
		}
		if ( false !== strpos( '/' . $normalized . '/', '/wpmla-backups/' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a file lives in a standard, high-confidence location
	 * (i.e. not a theme, plugin directory or the backup folder).
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return bool
	 */
	public static function is_deletable_path( $rel_path ) {
		if ( ! self::resolves_inside_content( $rel_path ) ) {
			return false;
		}

		$normalized = strtolower( str_replace( '\\', '/', trim( $rel_path, '/' ) ) );

		if ( 0 === strpos( $normalized, 'uploads/wpmla-backups' ) ) {
			return false;
		}

		$segments = explode( '/', $normalized );
		foreach ( $segments as $segment ) {
			if ( in_array( $segment, array( 'themes', 'plugins', 'mu-plugins' ), true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Detects generated thumbnail / scaled siblings of a filename.
	 *
	 * @param string $file_name File name, e.g. photo-300x200.jpg.
	 * @return array{0:?string,1:string}|null [base file name, kind] or null.
	 */
	public static function parse_derivative( $file_name ) {
		if ( preg_match( self::DERIVATIVE_REGEX, $file_name, $m ) ) {
			return array( $m[1] . $m[5], 'dimension' );
		}
		if ( preg_match( self::SCALED_REGEX, $file_name, $m ) ) {
			return array( $m[1] . $m[2], 'scaled' );
		}
		return null;
	}

	/**
	 * Finds sibling files of a base name in the same directory (thumbnails etc.).
	 *
	 * @param string $dir  Directory relative to wp-content.
	 * @param string $base Full base file name with extension, e.g. photo.jpg.
	 * @param string $ext  Extension with dot, e.g. ".jpg".
	 * @return array List of sibling file names (excluding the base itself).
	 */
	public static function find_siblings( $dir, $base, $ext ) {
		$abs_dir = self::absolute_path( $dir );
		$found   = array();

		if ( ! is_dir( $abs_dir ) || ! is_readable( $abs_dir ) ) {
			return $found;
		}

		$ext = (string) $ext;
		if ( '' === $ext ) {
			return $found;
		}

		$base_no_ext = substr( $base, 0, -strlen( $ext ) );
		$dh          = @opendir( $abs_dir );
		if ( ! $dh ) {
			return $found;
		}

		$pattern = '/^' . preg_quote( $base_no_ext, '/' ) . '-(\d+x\d+(-cropped)?|scaled|e\d{10,})' . preg_quote( $ext, '/' ) . '$/i';

		while ( false !== ( $entry = readdir( $dh ) ) ) {
			if ( $entry === $base ) {
				continue;
			}
			if ( preg_match( $pattern, $entry ) ) {
				$found[] = $entry;
			}
		}
		closedir( $dh );

		return $found;
	}

	/**
	 * Formats a byte size for display.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	public static function format_size( $bytes ) {
		$bytes = (float) $bytes;
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i     = 0;

		while ( abs( $bytes ) >= 1024 && $i < count( $units ) - 1 ) {
			$bytes /= 1024;
			$i++;
		}

		$decimals = ( $i < 2 ) ? 0 : 1;
		return round( $bytes, $decimals ) . ' ' . $units[ $i ];
	}

	/**
	 * Builds a public URL for a file under wp-content/uploads.
	 *
	 * @param string $rel_path Path relative to wp-content.
	 * @return string Empty string when the file is not under uploads.
	 */
	public static function content_url( $rel_path ) {
		$rel_path = trim( str_replace( '\\', '/', (string) $rel_path ), '/' );

		if ( 0 !== strpos( $rel_path, 'uploads/' ) ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) ) {
			return '';
		}

		$relative_to_uploads = substr( $rel_path, strlen( 'uploads/' ) );
		return rtrim( $uploads['baseurl'], '/' ) . '/' . ltrim( self::encode_url_path( $relative_to_uploads ), '/' );
	}

	/**
	 * URL-encodes each segment of a path while keeping slashes.
	 *
	 * @param string $path Path with slashes.
	 * @return string
	 */
	public static function encode_url_path( $path ) {
		$parts = explode( '/', (string) $path );
		return implode( '/', array_map( 'rawurlencode', $parts ) );
	}

	/**
	 * Image dimensions with graceful fallbacks (incl. SVG).
	 *
	 * @param string $absolute Absolute file path.
	 * @param string $ext      Lowercase extension.
	 * @return array{0:?int,1:?int} [width, height]
	 */
	public static function image_dimensions( $absolute, $ext ) {
		$info = false;

		if ( function_exists( 'wp_getimagesize' ) ) {
			$info = @wp_getimagesize( $absolute );
		}
		if ( ! is_array( $info ) ) {
			$info = @getimagesize( $absolute );
		}

		if ( is_array( $info ) && ! empty( $info[0] ) && ! empty( $info[1] ) ) {
			return array( (int) $info[0], (int) $info[1] );
		}

		if ( 'svg' === $ext ) {
			return self::svg_dimensions( $absolute );
		}

		return array( null, null );
	}

	/**
	 * Reads width/height or viewBox from an SVG header.
	 *
	 * @param string $absolute Absolute file path.
	 * @return array{0:?int,1:?int}
	 */
	private static function svg_dimensions( $absolute ) {
		$handle = @fopen( $absolute, 'rb' );
		if ( ! $handle ) {
			return array( null, null );
		}

		$head = (string) fread( $handle, 8192 );
		fclose( $handle );

		$w = null;
		$h = null;

		if ( preg_match( '/\bwidth=["\']?\s*([\d.]+)/i', $head, $m ) ) {
			$w = (int) floatval( $m[1] );
		}
		if ( preg_match( '/\bheight=["\']?\s*([\d.]+)/i', $head, $m ) ) {
			$h = (int) floatval( $m[1] );
		}

		if ( ( null === $w || null === $h ) && preg_match( '/\bviewBox=["\']?\s*([-\d.]+)[\s,]+([-\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $head, $m ) ) {
			$w = $w ? $w : (int) floatval( $m[3] );
			$h = $h ? $h : (int) floatval( $m[4] );
		}

		return array( $w ? $w : null, $h ? $h : null );
	}
}
