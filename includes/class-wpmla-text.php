<?php
/**
 * Translation of stored reason/recommendation codes into human text.
 *
 * Codes are stored in the database; display strings are translated at
 * render time so the UI stays localisation-friendly.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders reason codes, recommendation codes and status labels.
 */
class WPMLA_Text {

	/**
	 * Renders a reason entry.
	 *
	 * @param string $code   Reason code.
	 * @param array  $params Params.
	 * @return string
	 */
	public static function reason( $code, $params = array() ) {
		$params = is_array( $params ) ? $params : array();

		switch ( $code ) {
			case 'size':
				return sprintf(
					/* translators: 1: file size, 2: threshold */
					__( 'File size %1$s exceeds the %2$s threshold.', 'wpmla' ),
					isset( $params['size'] ) ? $params['size'] : '',
					isset( $params['limit'] ) ? $params['limit'] : ''
				);

			case 'high_res':
				return sprintf(
					/* translators: 1: width, 2: height, 3: max pixels */
					__( 'Dimensions %1$dx%2$d exceed the %3$s px limit.', 'wpmla' ),
					(int) ( isset( $params['w'] ) ? $params['w'] : 0 ),
					(int) ( isset( $params['h'] ) ? $params['h'] : 0 ),
					(int) ( isset( $params['max'] ) ? $params['max'] : 0 )
				);

			case 'display':
				return sprintf(
					/* translators: 1: width, 2: content width */
					__( 'Width %1$d px is far larger than the %2$d px content area.', 'wpmla' ),
					(int) ( isset( $params['w'] ) ? $params['w'] : 0 ),
					(int) ( isset( $params['width'] ) ? $params['width'] : 0 )
				);

			case 'derivative':
				return sprintf(
					/* translators: %s: base file name */
					__( 'Generated thumbnail of %s — removed together with the original.', 'wpmla' ),
					isset( $params['base'] ) ? $params['base'] : ''
				);

			case 'derivative_unverified':
				return sprintf(
					/* translators: %s: base file name */
					__( 'Looks like a generated thumbnail of %s, which was not found.', 'wpmla' ),
					isset( $params['base'] ) ? $params['base'] : ''
				);

			case 'excluded':
				return __( 'Excluded from cleanup recommendations by an administrator.', 'wpmla' );

			case 'not_registered':
				return __( 'File exists on disk but is not registered in the Media Library.', 'wpmla' );

			case 'outside_uploads':
				return __( 'Located outside the uploads directory — manual review only.', 'wpmla' );

			case 'theme_incomplete':
				return __( 'Theme file scan was incomplete — confidence limited.', 'wpmla' );

			case 'registered_no_refs':
				return __( 'Registered attachment with no references found in any checked location.', 'wpmla' );

			case 'parent_attach':
				return __( 'Has a parent attachment — possibly an edited image.', 'wpmla' );

			case 'has_children':
				return __( 'Has child attachments (edited or generated variants).', 'wpmla' );

			case 'recent':
				return sprintf(
					/* translators: %s: upload date */
					__( 'Recently uploaded (%s) — kept for review.', 'wpmla' ),
					isset( $params['date'] ) ? $params['date'] : ''
				);

			case 'same_name_ref':
				return __( 'A file with the same name is referenced elsewhere — confidence limited.', 'wpmla' );

			case 'missing_file':
				return __( 'The Media Library record exists but the file is missing on disk.', 'wpmla' );

			case 'used_featured':
				return sprintf(
					/* translators: %s: source, e.g. "post #12" */
					__( 'Used as a featured image on %s.', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'used_meta':
				return sprintf(
					/* translators: %s: source */
					__( 'Referenced in metadata (%s).', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'used_parent':
				return __( 'Attached to a parent post or attachment.', 'wpmla' );

			case 'used_link':
				return __( 'Linked from another attachment.', 'wpmla' );

			case 'used_content':
				return sprintf(
					/* translators: %s: source */
					__( 'Referenced in content (%s).', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'used_options':
				return sprintf(
					/* translators: %s: source */
					__( 'Referenced in site options (%s).', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'used_theme':
				return sprintf(
					/* translators: %s: source */
					__( 'Referenced in theme files (%s).', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);
		}

		return $code;
	}

	/**
	 * Renders a recommendation code.
	 *
	 * @param string $code   Recommendation code.
	 * @param array  $params Params.
	 * @return string
	 */
	public static function recommendation( $code, $params = array() ) {
		$params = is_array( $params ) ? $params : array();

		switch ( $code ) {
			case 'compress_webp':
				return __( 'Recompress and convert to WebP/AVIF.', 'wpmla' );

			case 'png_webp':
				return __( 'Optimize and convert PNG to WebP.', 'wpmla' );

			case 'resize':
				return sprintf(
					/* translators: %s: max pixels */
					__( 'Resize to a maximum of %s px wide.', 'wpmla' ),
					isset( $params['max'] ) ? $params['max'] : ''
				);

			case 'resize_convert':
				return sprintf(
					/* translators: %s: max pixels */
					__( 'Resize below %s px and convert to WebP.', 'wpmla' ),
					isset( $params['max'] ) ? $params['max'] : ''
				);

			case 'compress':
				return __( 'Further compress this file.', 'wpmla' );

			case 'optimize_svg':
				return __( 'Optimize and sanitize this SVG.', 'wpmla' );

			case 'gif_convert':
				return __( 'Convert to animated WebP/MP4 or reduce frames.', 'wpmla' );

			case 'missing_record':
				return __( 'Restore the original file, or delete the attachment record.', 'wpmla' );

			case 'none':
				return __( 'No action needed.', 'wpmla' );
		}

		return $code;
	}

	/**
	 * Usage status label.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	public static function status( $status ) {
		$map = array(
			'pending'  => __( 'Pending', 'wpmla' ),
			'used'     => __( 'Likely used', 'wpmla' ),
			'unused'   => __( 'Potentially unused', 'wpmla' ),
			'orphan'   => __( 'Orphaned', 'wpmla' ),
			'missing'  => __( 'Missing file', 'wpmla' ),
			'excluded' => __( 'Excluded', 'wpmla' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : $status;
	}

	/**
	 * Confidence label.
	 *
	 * @param string $confidence Confidence key.
	 * @return string
	 */
	public static function confidence( $confidence ) {
		$map = array(
			'high'   => __( 'High', 'wpmla' ),
			'medium' => __( 'Medium', 'wpmla' ),
			'low'    => __( 'Low', 'wpmla' ),
		);
		return isset( $map[ $confidence ] ) ? $map[ $confidence ] : '';
	}

	/**
	 * Scan status label.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	public static function scan_status( $status ) {
		$map = array(
			'running'   => __( 'Running', 'wpmla' ),
			'paused'    => __( 'Paused', 'wpmla' ),
			'completed' => __( 'Completed', 'wpmla' ),
			'cancelled' => __( 'Cancelled', 'wpmla' ),
			'failed'    => __( 'Failed', 'wpmla' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : $status;
	}

	/**
	 * Renders a deletion blocker code.
	 *
	 * @param string $code   Blocker code.
	 * @param array  $params Params.
	 * @return string
	 */
	public static function blocker( $code, $params = array() ) {
		$params = is_array( $params ) ? $params : array();

		switch ( $code ) {
			case 'already_deleted':
				return __( 'This item was already deleted.', 'wpmla' );

			case 'excluded':
				return __( 'Excluded from cleanup — remove the exclusion first.', 'wpmla' );

			case 'status_used':
				return __( 'The file is referenced somewhere and cannot be deleted.', 'wpmla' );

			case 'status_pending':
				return __( 'Analysis is not finished for this file yet.', 'wpmla' );

			case 'not_deletable':
				return __( 'This location is protected (theme, plugin or backup folder).', 'wpmla' );

			case 'file_gone':
				return __( 'The file no longer exists on disk.', 'wpmla' );

			case 'low_confidence':
				return __( 'Confidence is too low for automatic deletion — review manually.', 'wpmla' );

			case 'fresh_refs':
				return sprintf(
					/* translators: %s: source of the reference */
					__( 'A reference was found while re-checking: %s.', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'cached_refs':
				return sprintf(
					/* translators: %s: source of the reference */
					__( 'A reference was recorded during the scan: %s.', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'backup_failed':
				return __( 'Backup failed — nothing was deleted.', 'wpmla' );

			case 'delete_failed':
				return __( 'The server could not delete this file.', 'wpmla' );

			case 'unsafe_path':
				return __( 'This path is outside the safe area of wp-content and can never be deleted.', 'wpmla' );

			case 'needs_confirmation':
				return __( 'Not deleted: tick the confirmation box for this file in the dialog.', 'wpmla' );

			case 'blocked':
				return __( 'Blocked by a safety check.', 'wpmla' );
		}

		return $code;
	}

	/**
	 * Renders a deletion warning code.
	 *
	 * @param string $code   Warning code.
	 * @param array  $params Params.
	 * @return string
	 */
	public static function warning( $code, $params = array() ) {
		$params = is_array( $params ) ? $params : array();

		switch ( $code ) {
			case 'status_used':
				return __( 'In use: this image is referenced on your site. Deleting it may cause missing images on the frontend — confirm to delete anyway.', 'wpmla' );

			case 'medium_confidence':
				return __( 'Medium confidence: only delete after checking this file yourself.', 'wpmla' );

			case 'low_confidence':
				return __( 'Low confidence: usage could not be fully verified — review and confirm to delete.', 'wpmla' );

			case 'not_deletable':
				return __( 'Located in a theme or plugin folder — deleting may affect site appearance. Confirm to delete anyway.', 'wpmla' );

			case 'fresh_refs':
				return sprintf(
					/* translators: %s: source of the reference */
					__( 'Re-check found a reference: %s. Deleting may break the frontend — confirm to delete anyway.', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'cached_refs':
				return sprintf(
					/* translators: %s: source of the reference */
					__( 'Referenced by: %s. Deleting may break the frontend — confirm to delete anyway.', 'wpmla' ),
					isset( $params['source'] ) ? $params['source'] : ''
				);

			case 'large_file':
				return sprintf(
					/* translators: %s: formatted file size */
					__( 'Large file (%s): you are about to permanently delete a big file.', 'wpmla' ),
					isset( $params['size'] ) ? $params['size'] : ''
				);

			case 'sibling_included':
				return sprintf(
					/* translators: %s: file name */
					__( 'Related generated file %s will be removed too.', 'wpmla' ),
					isset( $params['file'] ) ? $params['file'] : ''
				);

			case 'sibling_registered':
				return sprintf(
					/* translators: %s: file name */
					__( 'Related file %s is registered in the Media Library and is kept.', 'wpmla' ),
					isset( $params['file'] ) ? $params['file'] : ''
				);
		}

		return $code;
	}

	/**
	 * Decodes an item's stored reasons into display text.
	 *
	 * @param string $json JSON blob.
	 * @return array List of {code, text}
	 */
	public static function reasons_from_json( $json ) {
		$decoded = json_decode( (string) $json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$out = array();
		foreach ( $decoded as $entry ) {
			$code   = isset( $entry['code'] ) ? (string) $entry['code'] : '';
			$params = isset( $entry['params'] ) && is_array( $entry['params'] ) ? $entry['params'] : array();
			if ( '' === $code ) {
				continue;
			}
			$out[] = array(
				'code' => $code,
				'text' => self::reason( $code, $params ),
			);
		}
		return $out;
	}
}
