<?php
/**
 * Usage reference stages: posts, postmeta, options, theme/plugin files.
 *
 * Builds a reference index (wpmla_refs) that answers "is this file
 * referenced anywhere we can detect?" — used later by the classifier.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only reference extraction in resumable batches.
 */
class WPMLA_Usage_Analyzer {

	use WPMLA_Batch_Budget;

	const FILE_PATTERN = 'jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?|mp4|webm|mov|avi|ogv|mkv|m4v|mp3|ogg|oga|wav|m4a|flac|aac|pdf|docx?|xlsx?|pptx?|txt|csv';

	/**
	 * Post content / title / guid / excerpt pass.
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function posts_batch( $scan, $stats ) {
		$cursor = $this->decode_cursor( $scan, array( 'after' => 0 ) );
		$limit  = max( 5, min( 200, (int) ceil( WPMLA_Settings::get( 'batch_size' ) / 4 ) ) );

		$this->start_budget();

		if ( ! isset( $stats['max_post_id'] ) ) {
			global $wpdb;
			$stats['max_post_id'] = (int) $wpdb->get_var( 'SELECT MAX(ID) FROM ' . $wpdb->posts );
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_type, post_content, post_excerpt, post_title, guid
				FROM {$wpdb->posts}
				WHERE ID > %d
				ORDER BY ID ASC
				LIMIT %d",
				(int) $cursor['after'],
				(int) $limit
			),
			ARRAY_A
		);

		$refs   = array();
		$ids    = array();
		$id_map = array();

		foreach ( (array) $rows as $row ) {
			$cursor['after'] = (int) $row['ID'];

			// Attachment rows describe themselves in title/guid — only
			// their description/caption may reference OTHER media.
			if ( 'attachment' === $row['post_type'] ) {
				$this->extract_from_text( (string) $row['post_content'], $scan->id, 'content', 'post:' . $row['ID'], $refs );
				$this->extract_from_text( (string) $row['post_excerpt'], $scan->id, 'content', 'post:' . $row['ID'], $refs );
				continue;
			}

			foreach ( array( 'post_content', 'post_excerpt', 'post_title', 'guid' ) as $field ) {
				$this->extract_from_text( (string) $row[ $field ], $scan->id, 'content', 'post:' . $row['ID'], $refs );
			}

			// Attachment ID references: legacy ids="1,2,3" markup plus JSON
			// block/builder attributes ("ids":[1,2], "id":123 — Gutenberg,
			// Elementor, …). IDs only resolve to real attachments, so noise
			// is harmless; a false "used" is always safer than a false
			// "unused".
			if ( ! empty( $row['post_content'] ) ) {
				$this->extract_id_refs_from_text( (string) $row['post_content'], $ids, $id_map, 'content_block' );
			}
		}

		if ( $ids ) {
			$this->insert_id_refs( $scan->id, array_keys( $ids ), $refs, $id_map );
		}
		WPMLA_Store::instance()->insert_refs( $refs );

		$max  = max( 1, (int) ( isset( $stats['max_post_id'] ) ? $stats['max_post_id'] : 1 ) );
		$done = count( $rows ) < $limit;

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => $done ? 1.0 : min( 1.0, $cursor['after'] / $max ),
		);
	}

	/**
	 * Post meta pass (Elementor data, custom fields, galleries, thumbnails…).
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function meta_batch( $scan, $stats ) {
		$cursor = $this->decode_cursor( $scan, array( 'after' => 0 ) );
		$limit  = max( 10, min( 1000, (int) WPMLA_Settings::get( 'batch_size' ) * 2 ) );

		$this->start_budget();

		global $wpdb;

		if ( ! isset( $stats['max_meta_id'] ) ) {
			$stats['max_meta_id'] = (int) $wpdb->get_var( "SELECT MAX(meta_id) FROM {$wpdb->postmeta}" );
		}

		$conds = array();
		foreach ( WPMLA_Settings::all_extensions() as $ext ) {
			$conds[] = $wpdb->prepare( 'meta_value LIKE %s', '%.' . $ext . '%' );
		}
		$conds[]            = "meta_key = '_thumbnail_id'";
		$conds[]            = "meta_value REGEXP '^[0-9]+(,[0-9]+)*$'";
		$conds_sql          = implode( ' OR ', $conds );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, post_id, meta_key, meta_value
				FROM {$wpdb->postmeta}
				WHERE meta_id > %d AND ({$conds_sql})
				ORDER BY meta_id ASC
				LIMIT %d",
				(int) $cursor['after'],
				(int) $limit
			),
			ARRAY_A
		);

		$refs      = array();
		$ids       = array();
		$id_map    = array(); // attachment id => ref_type wanted.
		$own_cache = array(); // post_id => own file basename (self-reference guard).
		$self_keys = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_attachment_image_src' );

		foreach ( (array) $rows as $row ) {
			$cursor['after'] = (int) $row['meta_id'];

			$meta_key   = (string) $row['meta_key'];
			$meta_value = (string) $row['meta_value'];
			$is_thumb   = ( '_thumbnail_id' === $meta_key );
			// Broad key heuristics + any *_id / *_ids key: builders store
			// attachment IDs under arbitrary names (banner_id, cover_id, …).
			$heuristic  = (bool) preg_match(
				'/thumbnail|image|img|logo|icon|avatar|gallery|photo|pic|media|attachment|featured|file|header|background|banner|cover|hero|slide|wallpaper|brand|screenshot/i',
				$meta_key
			) || (bool) preg_match( '/_ids?$/i', $meta_key );

			// Self-describing attachment metadata would reference its own file.
			if ( in_array( $meta_key, $self_keys, true ) ) {
				continue;
			}

			if ( ( $is_thumb || $heuristic ) && preg_match( '/^\d+(?:,\d+)*$/', trim( $meta_value ) ) ) {
				foreach ( explode( ',', trim( $meta_value ) ) as $one_id ) {
					$one_id = (int) $one_id;
					if ( $one_id > 0 && $one_id !== (int) $row['post_id'] ) {
						$ids[ $one_id ]     = true;
						$id_map[ $one_id ][] = $is_thumb ? 'featured' : 'meta_id';
					}
				}
				continue;
			}

			// JSON block/builder attributes in meta values ("ids":[…],
			// "id":…) — Gutenberg/Elementor galleries etc.
			$json_ids = array();
			$json_map = array();
			$this->extract_id_refs_from_text( $meta_value, $json_ids, $json_map, 'meta_json' );
			foreach ( array_keys( $json_ids ) as $one_id ) {
				$one_id = (int) $one_id;
				if ( $one_id > 0 && $one_id !== (int) $row['post_id'] ) {
					$ids[ $one_id ]      = true;
					$id_map[ $one_id ][] = 'meta_json';
				}
			}

			$row_refs = array();
			$this->extract_from_text( $meta_value, $scan->id, 'meta', 'meta:' . $meta_key, $row_refs );
			if ( ! $row_refs ) {
				continue;
			}

			// Drop references where a post points at its own attachment file.
			$post_id = (int) $row['post_id'];
			if ( ! array_key_exists( $post_id, $own_cache ) ) {
				$own_file = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attached_file' LIMIT 1",
						$post_id
					)
				);
				$own_cache[ $post_id ] = $own_file ? strtolower( basename( WPMLA_Paths::normalize_attached_path( $own_file ) ) ) : '';
			}

			$own_base = $own_cache[ $post_id ];
			foreach ( $row_refs as $row_ref ) {
				$value = strtolower( (string) $row_ref['ref_value'] );
				if ( '' !== $own_base && ( $value === $own_base || basename( $value ) === $own_base ) ) {
					continue;
				}
				$refs[] = $row_ref;
			}
		}

		if ( $ids ) {
			$this->insert_id_refs( $scan->id, array_keys( $ids ), $refs, $id_map );
		}
		WPMLA_Store::instance()->insert_refs( $refs );

		$max  = max( 1, (int) ( isset( $stats['max_meta_id'] ) ? $stats['max_meta_id'] : 1 ) );
		$done = count( $rows ) < $limit;

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => $done ? 1.0 : min( 1.0, $cursor['after'] / $max ),
		);
	}

	/**
	 * Options pass (widgets, theme mods, site icon, settings…).
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	public function options_batch( $scan, $stats ) {
		$cursor = $this->decode_cursor( $scan, array( 'after' => 0 ) );
		$limit  = max( 50, min( 2000, (int) WPMLA_Settings::get( 'batch_size' ) * 5 ) );

		$this->start_budget();

		global $wpdb;

		if ( ! isset( $stats['max_option_id'] ) ) {
			$stats['max_option_id'] = (int) $wpdb->get_var( "SELECT MAX(option_id) FROM {$wpdb->options}" );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_id, option_name, option_value
				FROM {$wpdb->options}
				WHERE option_id > %d
				ORDER BY option_id ASC
				LIMIT %d",
				(int) $cursor['after'],
				(int) $limit
			),
			ARRAY_A
		);

		$refs   = array();
		$ids    = array();
		$id_map = array();
		$name_re = '/icon|logo|image|thumb|avatar|header|background|gallery|photo|media|attachment|featured/i';

		foreach ( (array) $rows as $row ) {
			$cursor['after'] = (int) $row['option_id'];

			$option_name  = (string) $row['option_name'];
			$option_value = (string) $row['option_value'];

			$this->extract_from_text( $option_value, $scan->id, 'options', 'option:' . $option_name, $refs );

			$trimmed = trim( $option_value );
			$is_named = (bool) preg_match( $name_re, $option_name ) || in_array( $option_name, array( 'site_icon' ), true );

			if ( $is_named && preg_match( '/^\d+$/', $trimmed ) ) {
				$one_id = (int) $trimmed;
				if ( $one_id > 0 ) {
					$ids[ $one_id ]     = true;
					$id_map[ $one_id][]  = 'meta_id';
				}
			}
		}

		if ( $ids ) {
			$this->insert_id_refs( $scan->id, array_keys( $ids ), $refs, $id_map );
		}
		WPMLA_Store::instance()->insert_refs( $refs );

		$max  = max( 1, (int) ( isset( $stats['max_option_id'] ) ? $stats['max_option_id'] : 1 ) );
		$done = count( $rows ) < $limit;

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => $done ? 1.0 : min( 1.0, $cursor['after'] / $max ),
		);
	}

	/**
	 * Active theme (and optionally plugins) file pass.
	 *
	 * @param object $scan  Scan row.
	 * @param array  $stats Current scan stats.
	 * @return array
	 */
	/**
	 * Pass 5: comments, term descriptions and user meta.
	 *
	 * The posts/meta/options/theme passes miss comment threads, category
	 * descriptions and user-profile fields — all places where an image URL
	 * can legitimately live (comment attachments, term art, avatars).
	 * Runs as its own stage with a three-part cursor.
	 *
	 * @param array $scan  Scan row.
	 * @param array $stats Scan stats.
	 * @return array Batch result.
	 */
	public function extra_batch( $scan, $stats ) {
		$limit = max( 10, min( 500, (int) WPMLA_Settings::get( 'batch_size' ) ) );
		$cursor = $this->decode_cursor(
			$scan,
			array(
				'part'  => 'comments',
				'after' => 0,
			)
		);
		if ( ! isset( $cursor['part'] ) || ! in_array( $cursor['part'], array( 'comments', 'terms', 'usermeta' ), true ) ) {
			$cursor = array(
				'part'  => 'comments',
				'after' => 0,
			);
		}
		if ( ! isset( $cursor['after'] ) ) {
			$cursor['after'] = 0;
		}

		$this->start_budget();

		global $wpdb;
		$parts    = array( 'comments', 'terms', 'usermeta' );
		$part     = $cursor['part'];
		$part_idx = array_search( $part, $parts, true );
		$max_key  = 'comments' === $part
			? 'max_comment_id'
			: ( 'terms' === $part ? 'max_termtax_id' : 'max_umeta_id' );

		if ( ! isset( $stats[ $max_key ] ) ) {
			if ( 'comments' === $part ) {
				$stats[ $max_key ] = (int) $wpdb->get_var( 'SELECT MAX(comment_ID) FROM ' . $wpdb->comments );
			} elseif ( 'terms' === $part ) {
				$stats[ $max_key ] = (int) $wpdb->get_var( 'SELECT MAX(term_taxonomy_id) FROM ' . $wpdb->term_taxonomy );
			} else {
				$stats[ $max_key ] = (int) $wpdb->get_var( 'SELECT MAX(umeta_id) FROM ' . $wpdb->usermeta );
			}
		}

		$rows = array();
		if ( 'comments' === $part ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT comment_ID, comment_content FROM ' . $wpdb->comments . ' WHERE comment_ID > %d ORDER BY comment_ID ASC LIMIT %d',
					(int) $cursor['after'],
					(int) $limit
				),
				ARRAY_A
			);
		} elseif ( 'terms' === $part ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT term_taxonomy_id, description FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id > %d ORDER BY term_taxonomy_id ASC LIMIT %d',
					(int) $cursor['after'],
					(int) $limit
				),
				ARRAY_A
			);
		} else {
			$conds = array();
			foreach ( WPMLA_Settings::all_extensions() as $ext ) {
				$conds[] = $wpdb->prepare( 'meta_value LIKE %s', '%.' . $ext . '%' );
			}
			$conds[] = $wpdb->prepare( 'meta_value LIKE %s', '%uploads/%' );
			$conds_sql = implode( ' OR ', $conds );
			$rows      = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT umeta_id, meta_key, meta_value FROM ' . $wpdb->usermeta . " WHERE umeta_id > %d AND ({$conds_sql}) ORDER BY umeta_id ASC LIMIT %d",
					(int) $cursor['after'],
					(int) $limit
				),
				ARRAY_A
			);
		}

		$refs   = array();
		$ids    = array();
		$id_map = array();
		$done   = false;

		foreach ( (array) $rows as $row ) {
			if ( 'comments' === $part ) {
				$cursor['after'] = (int) $row['comment_ID'];
				$this->extract_from_text( (string) $row['comment_content'], $scan->id, 'content', 'comment:' . $row['comment_ID'], $refs );
			} elseif ( 'terms' === $part ) {
				$cursor['after'] = (int) $row['term_taxonomy_id'];
				$this->extract_from_text( (string) $row['description'], $scan->id, 'content', 'term:' . $row['term_taxonomy_id'], $refs );
			} else {
				$cursor['after'] = (int) $row['umeta_id'];
				$value           = (string) $row['meta_value'];
				$this->extract_from_text( $value, $scan->id, 'meta', 'usermeta:' . $row['meta_key'], $refs );
				$this->extract_id_refs_from_text( $value, $ids, $id_map, 'usermeta_id' );
			}
		}

		$batch_done = count( $rows ) < $limit;
		$raw_after  = (int) $cursor['after'];
		if ( $batch_done ) {
			$next = isset( $parts[ $part_idx + 1 ] ) ? $parts[ $part_idx + 1 ] : null;
			if ( null === $next ) {
				$done = true;
			} else {
				// Advance to the next part on the following tick.
				$cursor = array(
					'part'  => $next,
					'after' => 0,
				);
			}
		}

		if ( $ids ) {
			$this->insert_id_refs( $scan->id, array_keys( $ids ), $refs, $id_map );
		}
		WPMLA_Store::instance()->insert_refs( $refs );

		$max       = max( 1, (int) $stats[ $max_key ] );
		$part_prog = $done ? 1.0 : min( 1.0, $raw_after / $max );
		// Advancing to the next part completes the current one.
		if ( ! $done && $batch_done ) {
			$part_prog = 1.0;
		}
		$progress = ( $part_idx + $part_prog ) / count( $parts );

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => min( 1.0, $progress ),
		);
	}

	public function theme_batch( $scan, $stats ) {
		$cursor = $this->decode_cursor( $scan, array( 'built' => 0, 'files' => array(), 'idx' => 0, 'truncated' => 0 ) );
		$limit  = max( 5, min( 500, (int) ceil( WPMLA_Settings::get( 'batch_size' ) / 2 ) ) );

		$this->start_budget();

		if ( empty( $cursor['built'] ) ) {
			$cursor['files']     = $this->build_file_list( $cursor['truncated'] );
			$cursor['built']     = 1;
			$cursor['idx']       = 0;
			$stats['theme_total'] = count( $cursor['files'] );
		}

		$refs  = array();
		$files = $cursor['files'];
		$n     = 0;

		while ( $cursor['idx'] < count( $files ) && $n < $limit ) {
			if ( $this->budget_exceeded() ) {
				break;
			}

			$rel  = $files[ $cursor['idx'] ];
			$cursor['idx']++;
			$n++;

			$abs = WPMLA_Paths::absolute_path( $rel );
			$size = @filesize( $abs );
			if ( false === $size || $size <= 0 || $size > ( 2 * MB_IN_BYTES ) ) {
				continue;
			}

			$text = @file_get_contents( $abs, false, null, 0, 1.5 * MB_IN_BYTES );
			if ( ! is_string( $text ) || '' === $text ) {
				continue;
			}

			$this->extract_from_text( $text, $scan->id, 'theme', $rel, $refs );
		}

		WPMLA_Store::instance()->insert_refs( $refs );

		$total = max( 1, count( $files ) );
		$done  = ( $cursor['idx'] >= count( $files ) );

		if ( $cursor['truncated'] ) {
			$stats['theme_truncated'] = 1;
		}
		if ( $done ) {
			$stats['theme_done'] = 1;
		}

		return array(
			'done'     => $done,
			'cursor'   => $cursor,
			'stats'    => $stats,
			'progress' => $done ? 1.0 : min( 1.0, $cursor['idx'] / $total ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Extraction helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Extracts file references from a blob of text.
	 *
	 * Stores both a basename reference ("file:") and, when the text contains
	 * an uploads/ segment, a path reference ("path:") for precision.
	 *
	 * @param string $text    Source text.
	 * @param int    $scan_id Scan ID.
	 * @param string $type    Reference type (content|meta|options|theme).
	 * @param string $source  Human-readable source (post:12, option:foo, theme file).
	 * @param array  $refs    Rows (by reference).
	 * @return void
	 */
	/**
	 * Pull attachment-ID references out of markup and JSON blobs.
	 *
	 * Covers legacy ids="1,2,3" attributes plus JSON block/builder
	 * attributes ("ids":[1,2], "id":123) used by Gutenberg, Elementor and
	 * friends. IDs only ever resolve to real attachments, so over-capture
	 * is harmless — a false "used" beats a false "unused".
	 *
	 * @param string $text   Haystack.
	 * @param array  $ids    Collected IDs (keys) — by reference.
	 * @param array  $id_map ID => list of ref types wanted — by reference.
	 * @param string $source Ref source label.
	 */
	private function extract_id_refs_from_text( $text, &$ids, &$id_map, $source ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return;
		}
		if ( strlen( $text ) > 600000 ) {
			$text = substr( $text, 0, 600000 );
		}

		$patterns = array(
			'/\bids\s*=\s*["\']?([\d,\s]+)["\']?/i',
			'/"ids"\s*:\s*\[([0-9,\s]+)\]/i',
			'/"id"\s*:\s*(\d+)/i',
		);

		foreach ( $patterns as $pattern ) {
			if ( ! preg_match_all( $pattern, $text, $matches ) ) {
				continue;
			}
			foreach ( $matches[1] as $chunk ) {
				foreach ( preg_split( '/[,\s]+/', trim( (string) $chunk ) ) as $one_id ) {
					if ( '' === $one_id || ! ctype_digit( $one_id ) ) {
						continue;
					}
					$one_id = (int) $one_id;
					if ( $one_id > 0 ) {
						$ids[ $one_id ]      = true;
						$id_map[ $one_id ][] = $source;
					}
				}
			}
		}
	}

	private function extract_from_text( $text, $scan_id, $type, $source, &$refs ) {
		if ( '' === $text || null === $text ) {
			return;
		}

		// Un-escape JSON/serialized slashes, then decode percent-encoding.
		$text = str_replace( '\\/', '/', (string) $text );
		$text = rawurldecode( $text );

		if ( strlen( $text ) > 600000 ) {
			$text = substr( $text, 0, 600000 );
		}

		$pattern = '#[^\s"\'<>()\[\]{}\\\\]+?\.(?:' . self::FILE_PATTERN . ')(?![a-z0-9])#i';
		if ( ! preg_match_all( $pattern, $text, $matches ) ) {
			return;
		}

		$seen = array();

		foreach ( $matches[0] as $raw ) {
			$raw = trim( $raw, '.,;:!?)]}\'"' );
			if ( '' === $raw || strlen( $raw ) > 400 ) {
				continue;
			}

			$pos = stripos( $raw, 'uploads/' );
			if ( false !== $pos ) {
				$suffix = substr( $raw, $pos + 8 );
				$suffix = ltrim( str_replace( '\\', '/', $suffix ), '/' );
				if ( '' !== $suffix && false === strpos( $suffix, '..' ) ) {
					$key = 'path:' . strtolower( $suffix );
					if ( ! isset( $seen[ $key ] ) ) {
						$seen[ $key ] = true;
						$refs[]       = array(
							'scan_id'   => $scan_id,
							'ref_kind'  => 'path',
							'ref_value' => $suffix,
							'ref_type'  => $type,
							'ref_source'=> $source,
						);
					}
				}
			}

			$base = basename( str_replace( '\\', '/', $raw ) );
			if ( '' === $base || false === strpos( $base, '.' ) ) {
				continue;
			}

			$key = 'file:' . strtolower( $base );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			// Ignore obvious non-media matches like "style.css.map".
			if ( preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?|mp4|webm|mov|avi|ogv|mkv|m4v|mp3|ogg|oga|wav|m4a|flac|aac|pdf|docx?|xlsx?|pptx?|txt|csv)$/i', $base ) ) {
				$refs[] = array(
					'scan_id'   => $scan_id,
					'ref_kind'  => 'file',
					'ref_value' => $base,
					'ref_type'  => $type,
					'ref_source'=> $source,
				);
			}
		}
	}

	/**
	 * Resolves numeric attachment IDs found in content/meta/options to files.
	 *
	 * @param int      $scan_id Scan ID.
	 * @param array    $ids     Attachment IDs.
	 * @param array    $refs    Rows (by reference).
	 * @param array    $id_map  Optional id => array of ref types.
	 * @return void
	 */
	private function insert_id_refs( $scan_id, $ids, &$refs, $id_map = array() ) {
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return;
		}

		global $wpdb;
		$idlist = implode( ',', array_unique( $ids ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attachment_id, file_name FROM {$wpdb->prefix}wpmla_index
				WHERE scan_id = %d AND attachment_id IN ({$idlist})",
				(int) $scan_id
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$attach_id = (int) $row['attachment_id'];
			$types     = isset( $id_map[ $attach_id ] ) ? array_unique( $id_map[ $attach_id] ) : array( 'meta_id' );
			foreach ( $types as $type ) {
				$refs[] = array(
					'scan_id'    => $scan_id,
					'ref_kind'   => 'file',
					'ref_value'  => $row['file_name'],
					'ref_type'   => $type,
					'ref_source' => $type . ':' . $attach_id,
				);
			}
		}
	}

	/**
	 * Builds the theme/plugin file list for the file-reference pass.
	 *
	 * @param int $truncated Set to 1 when the list hit the safety cap.
	 * @return array Paths relative to wp-content.
	 */
	private function build_file_list( &$truncated ) {
		$truncated = 0;
		$dirs      = array();
		$extensions = array( 'php', 'css', 'js', 'json', 'txt', 'html', 'htm', 'scss', 'less' );

		if ( defined( 'STYLESHEETPATH' ) && STYLESHEETPATH ) {
			$dirs[] = STYLESHEETPATH;
		}
		if ( defined( 'TEMPLATEPATH' ) && TEMPLATEPATH && ( ! defined( 'STYLESHEETPATH' ) || TEMPLATEPATH !== STYLESHEETPATH ) ) {
			$dirs[] = TEMPLATEPATH;
		}
		if ( WPMLA_Settings::get( 'scan_plugins' ) ) {
			$dirs[] = WP_CONTENT_DIR . '/plugins';
			if ( defined( 'WPMU_PLUGIN_DIR' ) && WPMU_PLUGIN_DIR ) {
				$dirs[] = WPMU_PLUGIN_DIR;
			}
		}

		$files    = array();
		$max      = 30000;
		$excluded = $this->excluded_dirs();

		foreach ( array_unique( $dirs ) as $dir ) {
			$base_rel = WPMLA_Paths::relative_path( $dir );
			if ( null === $base_rel ) {
				// Directory outside wp-content (rare): still scan with absolute tracking.
				$base_rel = null;
			}
			$this->walk_files( $dir, $base_rel, $extensions, $files, $max, 0, $excluded );
			if ( count( $files ) >= $max ) {
				$truncated = 1;
				break;
			}
		}

		sort( $files );
		return $files;
	}

	/**
	 * Recursively collects theme/plugin files.
	 *
	 * @param string      $dir        Absolute directory.
	 * @param string|null $base_rel   Base path relative to wp-content (null when outside).
	 * @param array       $extensions Allowed extensions.
	 * @param array       $files      Collected files (by reference).
	 * @param int         $max        Safety cap.
	 * @param int         $depth      Current depth.
	 * @param array       $excluded   Excluded dir names.
	 * @return void
	 */
	private function walk_files( $dir, $base_rel, $extensions, &$files, $max, $depth, $excluded ) {
		if ( $depth > 15 || count( $files ) >= $max || ! is_dir( $dir ) ) {
			return;
		}

		$entries = @scandir( $dir );
		if ( false === $entries ) {
			return;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || '.' === $entry[0] ) {
				continue;
			}
			if ( count( $files ) >= $max ) {
				return;
			}

			$abs = $dir . '/' . $entry;

			if ( is_dir( $abs ) ) {
				if ( $this->in_list( $entry, $excluded ) ) {
					continue;
				}
				if ( is_link( $abs ) ) {
					continue; // No symlinked directories in the reference walk.
				}
				// Extend the wp-content-relative base so nested files keep
				// their real path (plugins/sampleplugin/…, themes/x/…).
				$child_base = ( null !== $base_rel )
					? trim( $base_rel . '/' . $entry, '/' )
					: null;
				$this->walk_files( $abs, $child_base, $extensions, $files, $max, $depth + 1, $excluded );
				continue;
			}

			if ( ! is_file( $abs ) ) {
				continue;
			}

			$pos = strrpos( $entry, '.' );
			if ( false === $pos ) {
				continue;
			}
			$ext = strtolower( substr( $entry, $pos + 1 ) );
			if ( ! in_array( $ext, $extensions, true ) ) {
				continue;
			}

			if ( null !== $base_rel ) {
				$rel = trim( $base_rel . '/' . $entry, '/' );
				$files[] = $rel;
			} else {
				$rel = WPMLA_Paths::relative_path( $abs );
				if ( null !== $rel ) {
					$files[] = $rel;
				}
			}
		}
	}

	/**
	 * Whether a directory name is in the exclude list.
	 *
	 * @param string $name    Directory name.
	 * @param array  $excluded Exclude list.
	 * @return bool
	 */
	private function in_list( $name, $excluded ) {
		return in_array( $name, $excluded, true );
	}

	/**
	 * Excluded directory names (leaf names from the settings list).
	 *
	 * @return array
	 */
	private function excluded_dirs() {
		$names  = array( 'wpmla-backups' );
		$raw    = (string) WPMLA_Settings::get( 'exclude_dirs' );
		foreach ( preg_split( '/[\r\n]+/', $raw ) as $line ) {
			$line = trim( str_replace( '\\', '/', $line ), "/ \t" );
			if ( '' === $line ) {
				continue;
			}
			$parts = explode( '/', $line );
			$names[] = end( $parts );
		}
		return array_values( array_unique( $names ) );
	}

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
