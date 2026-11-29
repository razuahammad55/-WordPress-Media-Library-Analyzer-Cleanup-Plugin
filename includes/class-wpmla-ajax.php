<?php
/**
 * AJAX endpoints (admin-ajax.php actions).
 *
 * Every handler verifies the nonce and the manage_options capability.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and handles all wpmla_* AJAX actions.
 */
class WPMLA_Ajax {

	/**
	 * Singleton.
	 *
	 * @var WPMLA_Ajax|null
	 */
	private static $instance = null;

	/**
	 * Returns the singleton.
	 *
	 * @return WPMLA_Ajax
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hooks all endpoints.
	 *
	 * @return void
	 */
	public function register() {
		$actions = array(
			'wpmla_scan_start',
			'wpmla_scan_step',
			'wpmla_scan_status',
			'wpmla_scan_pause',
			'wpmla_scan_resume',
			'wpmla_scan_cancel',
			'wpmla_items_list',
			'wpmla_item_detail',
			'wpmla_item_rescan',
			'wpmla_item_exclude',
			'wpmla_delete_preview',
			'wpmla_delete_execute',
		);

		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, 'handle_' . substr( $action, strlen( 'wpmla_' ) ) ) );
		}
	}

	/**
	 * Nonce + capability guard.
	 *
	 * @return void
	 */
	private function guard() {
		check_ajax_referer( 'wpmla_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do that.', 'wpmla' ) ) );
		}
	}

	/**
	 * Sends a success payload.
	 *
	 * @param array $data Data.
	 * @return void
	 */
	private function ok( $data = array() ) {
		wp_send_json_success( $data );
	}

	/**
	 * Sends an error payload.
	 *
	 * @param string $message Message.
	 * @param array  $extra   Extra data.
	 * @return void
	 */
	private function fail( $message, $extra = array() ) {
		wp_send_json_error( array_merge( array( 'message' => $message ), $extra ) );
	}

	/* ---------------------------------------------------------------------
	 * Scan control
	 * ------------------------------------------------------------------- */

	/**
	 * wp_ajax_wpmla_scan_start
	 *
	 * @return void
	 */
	public function handle_scan_start() {
		$this->guard();

		$result = WPMLA_Scan_Runner::start( 'manual' );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result->get_error_message() );
		}
		$this->ok( $result );
	}

	/**
	 * wp_ajax_wpmla_scan_step
	 *
	 * @return void
	 */
	public function handle_scan_step() {
		$this->guard();

		$state = WPMLA_Scan_Runner::step();
		$this->ok( $state );
	}

	/**
	 * wp_ajax_wpmla_scan_status
	 *
	 * @return void
	 */
	public function handle_scan_status() {
		$this->guard();
		$this->ok( WPMLA_Scan_Runner::state() );
	}

	/**
	 * wp_ajax_wpmla_scan_pause
	 *
	 * @return void
	 */
	public function handle_scan_pause() {
		$this->guard();

		$result = WPMLA_Scan_Runner::pause();
		if ( is_wp_error( $result ) ) {
			$this->fail( $result->get_error_message() );
		}
		$this->ok( $result );
	}

	/**
	 * wp_ajax_wpmla_scan_resume
	 *
	 * @return void
	 */
	public function handle_scan_resume() {
		$this->guard();

		$result = WPMLA_Scan_Runner::resume();
		if ( is_wp_error( $result ) ) {
			$this->fail( $result->get_error_message() );
		}
		$this->ok( $result );
	}

	/**
	 * wp_ajax_wpmla_scan_cancel
	 *
	 * @return void
	 */
	public function handle_scan_cancel() {
		$this->guard();

		$result = WPMLA_Scan_Runner::cancel();
		if ( is_wp_error( $result ) ) {
			$this->fail( $result->get_error_message() );
		}
		$this->ok( $result );
	}

	/* ---------------------------------------------------------------------
	 * Items
	 * ------------------------------------------------------------------- */

	/**
	 * wp_ajax_wpmla_items_list
	 *
	 * @return void
	 */
	public function handle_items_list() {
		$this->guard();

		$tab     = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'unused';
		$scan_id = isset( $_POST['scan_id'] ) ? (int) $_POST['scan_id'] : 0;
		$store   = WPMLA_Store::instance();

		$scan = $scan_id ? $store->get_scan( $scan_id ) : $store->get_latest_scan();
		if ( ! $scan ) {
			$this->ok(
				array(
					'items'  => array(),
					'total'  => 0,
					'paged'  => 1,
					'pages'  => 0,
					'notice' => __( 'No scan data yet — run a scan first.', 'wpmla' ),
				)
			);
		}

		$filters = array(
			'search'    => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
			'media_type'=> isset( $_POST['media_type'] ) ? sanitize_key( wp_unslash( $_POST['media_type'] ) ) : '',
			'confidence'=> isset( $_POST['confidence'] ) ? sanitize_key( wp_unslash( $_POST['confidence'] ) ) : '',
			'sort'      => isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : 'size',
			'order'     => ( isset( $_POST['order'] ) && 'asc' === $_POST['order'] ) ? 'asc' : 'desc',
			'paged'     => isset( $_POST['paged'] ) ? max( 1, (int) $_POST['paged'] ) : 1,
			'per_page'  => isset( $_POST['per_page'] ) ? (int) $_POST['per_page'] : 50,
		);

		$min_kb = isset( $_POST['min_size_kb'] ) ? (int) $_POST['min_size_kb'] : 0;
		$max_kb = isset( $_POST['max_size_kb'] ) ? (int) $_POST['max_size_kb'] : 0;
		if ( $min_kb > 0 ) {
			$filters['min_size'] = $min_kb * 1024;
		}
		if ( $max_kb > 0 ) {
			$filters['max_size'] = $max_kb * 1024;
		}

		if ( isset( $_POST['include_deleted'] ) && $_POST['include_deleted'] ) {
			$filters['include_deleted'] = true;
		}
		if ( isset( $_POST['only_excluded'] ) && $_POST['only_excluded'] ) {
			$filters['only_excluded'] = true;
		}

		// Tab presets.
		switch ( $tab ) {
			case 'oversized':
				$filters['oversized'] = 1;
				break;

			case 'orphan':
				$filters['status'] = 'orphan';
				break;

			case 'missing':
				$filters['status'] = 'missing';
				break;

			case 'used':
				$filters['status'] = 'used';
				break;

			case 'unused':
			default:
				$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'unused';
				$allowed = array( 'unused', 'used', 'orphan', 'excluded', 'missing', 'pending' );
				$filters['status'] = in_array( $status, $allowed, true ) ? $status : 'unused';
				break;
		}

		list( $rows, $total ) = $store->list_items( (int) $scan->id, $filters );

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::item_to_array( $row );
		}

		$per_page = max( 1, (int) $filters['per_page'] );

		$this->ok(
			array(
				'items'    => $items,
				'total'    => $total,
				'paged'    => (int) $filters['paged'],
				'pages'    => (int) ceil( $total / $per_page ),
				'scan_id'  => (int) $scan->id,
				'scan_status' => (string) $scan->status,
			)
		);
	}

	/**
	 * wp_ajax_wpmla_item_detail
	 *
	 * @return void
	 */
	public function handle_item_detail() {
		$this->guard();

		$id    = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$store = WPMLA_Store::instance();
		$item  = $store->get_item( $id );

		if ( ! $item ) {
			$this->fail( __( 'Item not found.', 'wpmla' ) );
		}

		$data = self::item_to_array( $item );

		// References found during the scan.
		$refs  = $store->refs_for_file( $item->scan_id, $item->file_name );
		$ref_out = array();
		foreach ( array_slice( $refs, 0, 20 ) as $ref ) {
			$ref_out[] = array(
				'type'   => isset( $ref['ref_type'] ) ? $ref['ref_type'] : '',
				'source' => isset( $ref['ref_source'] ) ? $ref['ref_source'] : '',
				'kind'   => isset( $ref['ref_kind'] ) ? $ref['ref_kind'] : '',
			);
		}
		$data['refs'] = $ref_out;

		// Checks performed (from scan stats).
		$data['checks'] = self::checks_for_scan( $item->scan_id );

		// Related files in the same directory (thumbnails / base).
		$related = array();
		$dir     = WPMLA_Paths::split( $item->rel_path )[0];
		$like    = $item->is_derivative && $item->base_name ? $item->base_name : $item->file_name;
		list( $rows ) = $store->list_items(
			$item->scan_id,
			array(
				'search'          => substr( (string) pathinfo( $like, PATHINFO_FILENAME ), 0, 60 ),
				'include_deleted' => true,
				'include_excluded'=> true,
				'per_page'        => 8,
				'sort'            => 'name',
				'order'           => 'asc',
			)
		);
		foreach ( $rows as $row ) {
			if ( (int) $row->id === (int) $item->id ) {
				continue;
			}
			$row_dir = WPMLA_Paths::split( $row->rel_path )[0];
			if ( $row_dir === $dir ) {
				$related[] = array(
					'id'        => (int) $row->id,
					'file_name' => $row->file_name,
					'status'    => $row->usage_status,
				);
			}
		}
		$data['related'] = $related;

		$this->ok( $data );
	}

	/**
	 * wp_ajax_wpmla_item_rescan
	 *
	 * @return void
	 */
	public function handle_item_rescan() {
		$this->guard();

		$id    = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$store = WPMLA_Store::instance();
		$item  = $store->get_item( $id );

		if ( ! $item ) {
			$this->fail( __( 'Item not found.', 'wpmla' ) );
		}

		$classifier = new WPMLA_Classifier();
		$fields     = $classifier->rescan_item( $item );

		if ( $fields ) {
			$store->update_item( $id, $fields );
		}

		$fresh = $store->get_item( $id );
		$this->ok( self::item_to_array( $fresh ) );
	}

	/**
	 * wp_ajax_wpmla_item_exclude
	 *
	 * @return void
	 */
	public function handle_item_exclude() {
		$this->guard();

		$ids     = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$exclude = empty( $_POST['exclude'] ) ? 0 : 1;
		$store   = WPMLA_Store::instance();

		if ( ! $ids ) {
			$this->fail( __( 'No items selected.', 'wpmla' ) );
		}

		$paths = array();
		foreach ( $ids as $id ) {
			$item = $store->get_item( $id );
			if ( $item ) {
				$paths[ $id ] = $item->rel_path;
			}
		}

		if ( $exclude ) {
			$store->add_exclusions( array_values( $paths ) );

			foreach ( $ids as $id ) {
				$item = $store->get_item( $id );
				if ( ! $item ) {
					continue;
				}
				$fields = array( 'excluded' => 1 );
				if ( 'pending' === $item->usage_status ) {
					$fields['usage_status'] = 'excluded';
					$fields['reasons']      = array( array( 'code' => 'excluded', 'params' => array() ) );
				}
				$store->update_item( $id, $fields );
			}

			$this->ok(
				array(
					'count'   => count( $ids ),
					'message' => sprintf(
						/* translators: %d: number of files */
						_n( '%d file excluded from future recommendations.', '%d files excluded from future recommendations.', count( $ids ), 'wpmla' ),
						count( $ids )
					),
				)
			);
		}

		// Un-exclude: remove the persistent exclusion and re-analyse.
		$store->remove_exclusions( array_values( $paths ) );
		$classifier = new WPMLA_Classifier();

		foreach ( $ids as $id ) {
			$item = $store->get_item( $id );
			if ( ! $item ) {
				continue;
			}

			if ( 'excluded' === $item->usage_status ) {
				$fields = $classifier->rescan_item( $item );
				$fields['excluded'] = 0;
				$store->update_item( $id, $fields );
			} else {
				$store->update_item( $id, array( 'excluded' => 0 ) );
			}
		}

		$this->ok(
			array(
				'count'   => count( $ids ),
				'message' => sprintf(
					/* translators: %d: number of files */
					_n( '%d file re-included.', '%d files re-included.', count( $ids ), 'wpmla' ),
					count( $ids )
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Deletion
	 * ------------------------------------------------------------------- */

	/**
	 * wp_ajax_wpmla_delete_preview
	 *
	 * @return void
	 */
	public function handle_delete_preview() {
		$this->guard();

		$ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( ! $ids ) {
			$this->fail( __( 'No items selected.', 'wpmla' ) );
		}

		$plan = WPMLA_Cleanup::instance()->preview( $ids );

		// Translate codes for the UI.
		foreach ( $plan['items'] as &$entry ) {
			foreach ( $entry['blockers'] as &$blocker ) {
				$blocker['text'] = WPMLA_Text::blocker( $blocker['code'], $blocker['params'] );
			}
			unset( $blocker );
			foreach ( $entry['warnings'] as &$warning ) {
				$warning['text'] = WPMLA_Text::warning( $warning['code'], $warning['params'] );
			}
			unset( $warning );
		}
		unset( $entry );

		$this->ok( $plan );
	}

	/**
	 * wp_ajax_wpmla_delete_execute
	 *
	 * @return void
	 */
	public function handle_delete_execute() {
		$this->guard();

		$ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( ! $ids ) {
			$this->fail( __( 'No items selected.', 'wpmla' ) );
		}

		$backup     = ! isset( $_POST['backup'] ) || ! empty( $_POST['backup'] );
		$confirmed  = isset( $_POST['confirmed'] ) ? (array) wp_unslash( $_POST['confirmed'] ) : array();
		$confirmed  = array_values( array_unique( array_filter( array_map( 'intval', $confirmed ) ) ) );
		$understood = ! empty( $_POST['understood'] );

		if ( ! $understood ) {
			$this->fail( __( 'Please confirm the deletion dialog first.', 'wpmla' ) );
		}

		$result = WPMLA_Cleanup::instance()->execute( $ids, $backup, $confirmed );

		foreach ( $result['results'] as &$entry ) {
			if ( empty( $entry['success'] ) ) {
				if ( ! empty( $entry['blockers'] ) ) {
					foreach ( $entry['blockers'] as &$blocker ) {
						$blocker['text'] = WPMLA_Text::blocker( $blocker['code'], $blocker['params'] );
					}
					unset( $blocker );
				} elseif ( empty( $entry['message'] ) && ! empty( $entry['error'] ) ) {
					$entry['message'] = WPMLA_Text::blocker( $entry['error'] );
				}
			}
		}
		unset( $entry );

		$this->ok( $result );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Serialises an item row for JSON.
	 *
	 * @param object $item Item row.
	 * @return array
	 */
	public static function item_to_array( $item ) {
		$url = '';
		if ( $item->in_library && $item->attachment_id && ! $item->is_derivative ) {
			$url = (string) wp_get_attachment_url( (int) $item->attachment_id );
		}
		if ( '' === $url ) {
			$url = WPMLA_Paths::content_url( $item->rel_path );
		}

		$rec_params = json_decode( (string) $item->rec_params, true );
		$rec_params = is_array( $rec_params ) ? $rec_params : array();

		return array(
			'id'             => (int) $item->id,
			'file_name'      => (string) $item->file_name,
			'rel_path'       => (string) $item->rel_path,
			'url'            => esc_url_raw( $url ),
			'file_size'      => (int) $item->file_size,
			'file_size_text' => WPMLA_Paths::format_size( $item->file_size ),
			'width'          => $item->width ? (int) $item->width : null,
			'height'         => $item->height ? (int) $item->height : null,
			'format'         => (string) $item->format,
			'media_type'     => (string) $item->media_type,
			'in_library'     => (bool) $item->in_library,
			'attachment_id'  => $item->attachment_id ? (int) $item->attachment_id : 0,
			'is_derivative'  => (bool) $item->is_derivative,
			'base_name'      => (string) $item->base_name,
			'is_oversized'   => (bool) $item->is_oversized,
			'usage_status'   => (string) $item->usage_status,
			'status_text'    => WPMLA_Text::status( $item->usage_status ),
			'confidence'     => (string) $item->confidence,
			'confidence_text'=> WPMLA_Text::confidence( $item->confidence ),
			'reasons'        => WPMLA_Text::reasons_from_json( $item->reasons ),
			'recommendation' => array(
				'code' => (string) $item->recommendation,
				'text' => WPMLA_Text::recommendation( $item->recommendation, $rec_params ),
			),
			'excluded'       => (bool) $item->excluded,
			'deleted'        => (bool) $item->deleted,
			'mtime'          => (int) $item->mtime,
			'deletable'      => WPMLA_Paths::is_removable_path( $item->rel_path ),
		);
	}

	/**
	 * Describes which analysis passes ran for a scan.
	 *
	 * @param int $scan_id Scan ID.
	 * @return array
	 */
	public static function checks_for_scan( $scan_id ) {
		$scan = WPMLA_Store::instance()->get_scan( $scan_id );
		if ( ! $scan ) {
			return array();
		}

		$stats = json_decode( (string) $scan->stats, true );
		$stats = is_array( $stats ) ? $stats : array();

		$done = function ( $key ) use ( $stats ) {
			return ! empty( $stats[ $key ] );
		};

		return array(
			array(
				'label' => __( 'Post content, titles, excerpts and GUIDs', 'wpmla' ),
				'done'  => $done( 'posts_done' ),
				'detail'=> ! empty( $stats['max_post_id'] ) ? sprintf(
					/* translators: %s: number of posts */
					__( '%s posts checked', 'wpmla' ),
					number_format_i18n( (int) $stats['max_post_id'] )
				) : '',
			),
			array(
				'label' => __( 'Post metadata (Elementor, galleries, custom fields)', 'wpmla' ),
				'done'  => $done( 'meta_done' ),
				'detail'=> ! empty( $stats['max_meta_id'] ) ? sprintf(
					/* translators: %s: number of meta rows */
					__( '%s meta rows checked', 'wpmla' ),
					number_format_i18n( (int) $stats['max_meta_id'] )
				) : '',
			),
			array(
				'label' => __( 'Options, widgets and theme mods', 'wpmla' ),
				'done'  => $done( 'options_done' ),
				'detail'=> ! empty( $stats['max_option_id'] ) ? sprintf(
					/* translators: %s: number of options */
					__( '%s options checked', 'wpmla' ),
					number_format_i18n( (int) $stats['max_option_id'] )
				) : '',
			),
			array(
				'label' => __( 'Theme files (CSS, PHP, JS)', 'wpmla' ),
				'done'  => $done( 'theme_done' ),
				'detail'=> ! empty( $stats['theme_total'] ) ? sprintf(
					/* translators: %s: number of files */
					__( '%s files checked', 'wpmla' ),
					number_format_i18n( (int) $stats['theme_total'] )
				) : ( ! empty( $stats['theme_truncated'] ) ? __( 'Scan truncated', 'wpmla' ) : '' ),
			),
			array(
				'label' => __( 'Featured images and attachment relationships', 'wpmla' ),
				'done'  => $done( 'classify_done' ),
				'detail'=> ! empty( $stats['index_total'] ) ? sprintf(
					/* translators: %s: number of attachments */
					__( '%s attachments indexed', 'wpmla' ),
					number_format_i18n( (int) $stats['index_total'] )
				) : '',
			),
		);
	}
}
