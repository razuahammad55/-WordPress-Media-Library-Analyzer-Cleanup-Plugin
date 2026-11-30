<?php
/**
 * Admin menu, page rendering, assets and CSV export.
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the plugin admin screens.
 */
class WPMLA_Admin {

	/**
	 * Singleton.
	 *
	 * @var WPMLA_Admin|null
	 */
	private static $instance = null;

	/**
	 * Page slug.
	 *
	 * @var string
	 */
	const SLUG = 'wpmla';

	/**
	 * Returns the singleton.
	 *
	 * @return WPMLA_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_init', array( $this, 'maybe_export_csv' ) );
	}

	/**
	 * Registers the top-level menu page.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Media Library Analyzer', 'wpmla' ),
			__( 'Media Analyzer', 'wpmla' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_page' ),
			'dashicons-chart-bar',
			80
		);
	}

	/* ---------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueues admin CSS/JS on our screen only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'wpmla-admin',
			WPMLA_URL . 'assets/css/wpmla-admin.css',
			array(),
			WPMLA_VERSION
		);

		wp_enqueue_script(
			'wpmla-admin',
			WPMLA_URL . 'assets/js/wpmla-admin.js',
			array(),
			WPMLA_VERSION,
			true
		);

		$store  = WPMLA_Store::instance();
		$scan   = $this->view_scan();
		$state  = WPMLA_Scan_Runner::state();

		wp_localize_script(
			'wpmla-admin',
			'wpmlaConfig',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'wpmla_ajax' ),
				'tab'         => $this->current_tab(),
				'scanId'      => $scan ? (int) $scan->id : 0,
				'scanStatus'  => $scan ? (string) $scan->status : 'none',
				'isLatest'    => $scan ? ( $scan && $store->get_latest_scan() && (int) $store->get_latest_scan()->id === (int) $scan->id ) : false,
				'state'       => $state,
				'exportUrl'   => wp_nonce_url(
					add_query_arg(
						array(
							'page'         => self::SLUG,
							'wpmla_export' => 1,
							'tab'          => $this->current_tab(),
							'scan_id'      => $scan ? (int) $scan->id : 0,
						),
						admin_url( 'admin.php' )
					),
					'wpmla_export'
				),
				'settings'    => array(
					'bulkConfidence' => (string) WPMLA_Settings::get( 'bulk_confidence' ),
					'backupDefault'  => (bool) WPMLA_Settings::get( 'backup_before_delete' ),
					'sizeThresholdKb'=> (int) WPMLA_Settings::get( 'size_threshold_kb' ),
				),
				'i18n'        => $this->i18n_strings(),
			)
		);
	}

	/**
	 * Localised JS strings.
	 *
	 * @return array
	 */
	private function i18n_strings() {
		return array(
			'startScan'        => __( 'Start new scan', 'wpmla' ),
			'pause'            => __( 'Pause', 'wpmla' ),
			'resume'           => __( 'Resume', 'wpmla' ),
			'cancel'           => __( 'Cancel scan', 'wpmla' ),
			'scanning'         => __( 'Scanning…', 'wpmla' ),
			'confirmStart'     => __( 'Start a new read-only scan of wp-content? Scanning never modifies your files.', 'wpmla' ),
			'confirmCancel'    => __( 'Cancel the running scan? Partial results will be kept.', 'wpmla' ),
			'confirmDelete'    => __( 'Delete the selected files? This cannot be undone.', 'wpmla' ),
			'nothingSelected'  => __( 'Select at least one file first.', 'wpmla' ),
			'loading'          => __( 'Loading…', 'wpmla' ),
			'noResults'        => __( 'No files match the current filters.', 'wpmla' ),
			'noScan'           => __( 'No scan data yet. Run your first scan to see results here.', 'wpmla' ),
			'selected'         => __( 'selected', 'wpmla' ),
			'deleteSelected'   => __( 'Delete selected', 'wpmla' ),
			'excludeSelected'  => __( 'Exclude selected', 'wpmla' ),
			'viewDetails'      => __( 'Details', 'wpmla' ),
			'rescan'           => __( 'Rescan', 'wpmla' ),
			'exclude'          => __( 'Exclude', 'wpmla' ),
			'unexclude'        => __( 'Un-exclude', 'wpmla' ),
			'delete'           => __( 'Delete', 'wpmla' ),
			'searchPlaceholder'=> __( 'Search by filename…', 'wpmla' ),
			'allTypes'         => __( 'All file types', 'wpmla' ),
			'allConfidence'    => __( 'All confidence levels', 'wpmla' ),
			'sortSize'         => __( 'Sort: file size', 'wpmla' ),
			'sortName'         => __( 'Sort: filename', 'wpmla' ),
			'sortWidth'        => __( 'Sort: width', 'wpmla' ),
			'sortHeight'       => __( 'Sort: height', 'wpmla' ),
			'sortDate'         => __( 'Sort: date', 'wpmla' ),
			'perPage'          => __( 'Per page', 'wpmla' ),
			'exportCsv'        => __( 'Export CSV', 'wpmla' ),
			'prev'             => __( 'Previous', 'wpmla' ),
			'next'             => __( 'Next', 'wpmla' ),
			'page'             => __( 'Page', 'wpmla' ),
			'of'               => __( 'of', 'wpmla' ),
			'files'            => __( 'files', 'wpmla' ),
			'minSizeKb'        => __( 'Min KB', 'wpmla' ),
			'maxSizeKb'        => __( 'Max KB', 'wpmla' ),
			'showDeleted'      => __( 'Show deleted', 'wpmla' ),
			'allStatuses'      => __( 'All usage statuses', 'wpmla' ),
			'statusUsed'       => __( 'Likely used', 'wpmla' ),
			'statusUnused'     => __( 'Potentially unused', 'wpmla' ),
			'statusExcluded'   => __( 'Excluded', 'wpmla' ),
			'applyFilters'     => __( 'Apply filters', 'wpmla' ),
			'resetFilters'     => __( 'Reset', 'wpmla' ),
			'deleteTitle'      => __( 'Confirm deletion', 'wpmla' ),
			'deleteHeading'    => __( 'The following files will be deleted:', 'wpmla' ),
			'backupLabel'      => __( 'Create a backup before deleting (recommended)', 'wpmla' ),
			'understoodLabel'  => __( 'I understand these files will be permanently deleted.', 'wpmla' ),
			'confirmButton'    => __( 'Delete permanently', 'wpmla' ),
			'cancelButton'     => __( 'Cancel', 'wpmla' ),
			'blockedHeading'   => __( 'Blocked by safety checks:', 'wpmla' ),
			'needsConfirmHeading' => __( 'Requires individual confirmation:', 'wpmla' ),
			'totalRecover'     => __( 'Total space to recover:', 'wpmla' ),
			'backupOn'         => __( 'Backup created', 'wpmla' ),
			'deletedOk'        => __( 'Deleted successfully', 'wpmla' ),
			'deletedBytes'     => __( 'Space freed:', 'wpmla' ),
			'errorsHeading'    => __( 'Not deleted:', 'wpmla' ),
			'excludedOk'       => __( 'Excluded from future recommendations.', 'wpmla' ),
			'unexcludedOk'     => __( 'Re-included in recommendations.', 'wpmla' ),
			'rescanDone'       => __( 'File re-analysed.', 'wpmla' ),
			'detailsTitle'     => __( 'File details', 'wpmla' ),
			'checksTitle'      => __( 'Checks performed', 'wpmla' ),
			'refsTitle'        => __( 'References found', 'wpmla' ),
			'relatedTitle'     => __( 'Related files', 'wpmla' ),
			'noRefs'           => __( 'No references found.', 'wpmla' ),
			'inLibrary'        => __( 'In Media Library', 'wpmla' ),
			'notInLibrary'     => __( 'Not in library', 'wpmla' ),
			'oversizedYes'     => __( 'Oversized', 'wpmla' ),
			'recommendation'   => __( 'Recommended action', 'wpmla' ),
			'reasons'          => __( 'Why', 'wpmla' ),
			'path'             => __( 'Location', 'wpmla' ),
			'notDeletable'     => __( 'Review only', 'wpmla' ),
			'scanComplete'     => __( 'Scan complete.', 'wpmla' ),
			'scanCancelled'    => __( 'Scan cancelled — partial results kept.', 'wpmla' ),
			'scanFailed'       => __( 'Scan failed.', 'wpmla' ),
			'bulkNote'         => __( 'Bulk delete only processes high-confidence files; others need individual review.', 'wpmla' ),
			'mediumConfirm'    => __( 'Medium-confidence files require checking the box in the confirmation dialog.', 'wpmla' ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------- */

	/**
	 * Allowed tabs.
	 *
	 * @return array
	 */
	public function tabs() {
		return array(
			'overview' => __( 'Overview', 'wpmla' ),
			'oversized'=> __( 'Oversized Images', 'wpmla' ),
			'unused'   => __( 'Unused Media', 'wpmla' ),
			'orphan'   => __( 'Orphaned Files', 'wpmla' ),
			'missing'  => __( 'Missing Files', 'wpmla' ),
			'history'  => __( 'Scan History', 'wpmla' ),
			'settings' => __( 'Settings', 'wpmla' ),
		);
	}

	/**
	 * Current tab key.
	 *
	 * @return string
	 */
	private function current_tab() {
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tabs = $this->tabs();
		return isset( $tabs[ $tab ] ) ? $tab : 'overview';
	}

	/**
	 * Scan whose results are displayed.
	 *
	 * @return object|null
	 */
	private function view_scan() {
		$store = WPMLA_Store::instance();

		if ( isset( $_GET['scan_id'] ) ) {
			$scan = $store->get_scan( (int) $_GET['scan_id'] );
			if ( $scan ) {
				return $scan;
			}
		}

		return $store->get_latest_scan();
	}

	/**
	 * Renders the whole admin screen.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpmla' ) );
		}

		$tab     = $this->current_tab();
		$tabs    = $this->tabs();
		$store   = WPMLA_Store::instance();
		$scan    = $this->view_scan();
		$state   = WPMLA_Scan_Runner::state();
		$is_latest = $scan && $store->get_latest_scan() && ( (int) $store->get_latest_scan()->id === (int) $scan->id );

		?>
		<div class="wrap wpmla-wrap">
			<h1 class="wpmla-title">
				<?php esc_html_e( 'Media Library Analyzer & Cleanup', 'wpmla' ); ?>
				<span class="wpmla-version">v<?php echo esc_html( WPMLA_VERSION ); ?></span>
			</h1>

			<?php $this->render_scan_bar( $state, $scan ); ?>

			<nav class="nav-tab-wrapper wpmla-tabs">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a class="nav-tab <?php echo esc_attr( $key === $tab ? 'nav-tab-active' : '' ); ?>"
						href="<?php echo esc_url( $this->tab_url( $key, $scan ) ); ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			switch ( $tab ) {
				case 'settings':
					$this->render_settings();
					break;
				case 'history':
					$this->render_history();
					break;
				case 'overview':
					$this->render_overview( $scan, $is_latest );
					break;
				default:
					$this->render_data_tab( $tab, $scan, $is_latest );
					break;
			}
			?>
		</div>
		<?php
	}

	/**
	 * Tab URL helper.
	 *
	 * @param string      $tab  Tab key.
	 * @param object|null $scan Scan row.
	 * @return string
	 */
	private function tab_url( $tab, $scan = null ) {
		$args = array(
			'page' => self::SLUG,
			'tab'  => $tab,
		);
		if ( $scan && isset( $_GET['scan_id'] ) ) {
			$args['scan_id'] = (int) $scan->id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Scan status / progress bar.
	 *
	 * @param array       $state Runner state.
	 * @param object|null $scan  Viewed scan.
	 * @return void
	 */
	private function render_scan_bar( $state, $scan ) {
		?>
		<div class="wpmla-scan-bar" id="wpmla-scan-bar" data-status="<?php echo esc_attr( $state['status'] ); ?>">
			<div class="wpmla-scan-main">
				<div class="wpmla-scan-statusline">
					<span class="wpmla-status-badge status-<?php echo esc_attr( $state['status'] ); ?>" id="wpmla-status-badge">
						<?php echo esc_html( WPMLA_Text::scan_status( $state['status'] ) ); ?>
					</span>
					<span class="wpmla-stage" id="wpmla-stage-label"><?php echo esc_html( $state['stage_label'] ); ?></span>
					<span class="wpmla-scan-counts" id="wpmla-scan-counts">
						<?php
						printf(
							/* translators: 1: number of files, 2: number of media files */
							esc_html__( '%1$s files seen · %2$s media files', 'wpmla' ),
							esc_html( number_format_i18n( $state['files'] ) ),
							esc_html( number_format_i18n( $state['media'] ) )
						);
						?>
					</span>
					<?php if ( $state['error'] ) : ?>
						<span class="wpmla-scan-error"><?php echo esc_html( $state['error'] ); ?></span>
					<?php endif; ?>
				</div>
				<div class="wpmla-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100">
					<div class="wpmla-progress-fill" id="wpmla-progress-fill" style="width: <?php echo (int) $state['progress']; ?>%"></div>
				</div>
			</div>
			<div class="wpmla-scan-actions">
				<?php if ( in_array( $state['status'], array( 'none', 'completed', 'cancelled', 'failed' ), true ) ) : ?>
					<button type="button" class="button button-primary" id="wpmla-btn-start">
						<?php esc_html_e( 'Start new scan', 'wpmla' ); ?>
					</button>
				<?php endif; ?>
				<?php if ( 'running' === $state['status'] ) : ?>
					<button type="button" class="button" id="wpmla-btn-pause"><?php esc_html_e( 'Pause', 'wpmla' ); ?></button>
					<button type="button" class="button" id="wpmla-btn-cancel"><?php esc_html_e( 'Cancel', 'wpmla' ); ?></button>
				<?php endif; ?>
				<?php if ( 'paused' === $state['status'] ) : ?>
					<button type="button" class="button button-primary" id="wpmla-btn-resume"><?php esc_html_e( 'Resume', 'wpmla' ); ?></button>
					<button type="button" class="button" id="wpmla-btn-cancel"><?php esc_html_e( 'Cancel', 'wpmla' ); ?></button>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Overview
	 * ------------------------------------------------------------------- */

	/**
	 * Overview cards.
	 *
	 * @param object|null $scan      Viewed scan.
	 * @param bool        $is_latest Whether it is the newest scan.
	 * @return void
	 */
	private function render_overview( $scan, $is_latest ) {
		$store = WPMLA_Store::instance();
		$stats = $scan ? $store->count_items_grouped( (int) $scan->id ) : null;
		?>
		<div class="wpmla-panel wpmla-overview">
			<?php if ( ! $scan ) : ?>
				<div class="wpmla-empty">
					<p><?php esc_html_e( 'No scans yet. Start your first scan to analyse the media in wp-content.', 'wpmla' ); ?></p>
				</div>
			<?php else : ?>
				<?php if ( ! $is_latest ) : ?>
					<div class="notice notice-info wpmla-notice">
						<p>
							<?php esc_html_e( 'You are viewing results from an older scan.', 'wpmla' ); ?>
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'overview' ), admin_url( 'admin.php' ) ) ); ?>">
								<?php esc_html_e( 'View latest scan', 'wpmla' ); ?>
							</a>
						</p>
					</div>
				<?php endif; ?>

				<div class="wpmla-cards">
					<div class="wpmla-card">
						<span class="wpmla-card-value"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Media files found', 'wpmla' ); ?></span>
						<span class="wpmla-card-sub">
							<?php
							$scan_stats = json_decode( (string) $scan->stats, true );
							$files_seen = is_array( $scan_stats ) && isset( $scan_stats['files_scanned'] ) ? (int) $scan_stats['files_scanned'] : (int) $scan->files_scanned;
							printf(
								/* translators: %s: number of files */
								esc_html__( '%s total files examined', 'wpmla' ),
								esc_html( number_format_i18n( $files_seen ) )
							);
							?>
						</span>
					</div>

					<div class="wpmla-card">
						<span class="wpmla-card-value"><?php echo esc_html( WPMLA_Paths::format_size( $stats['library_bytes'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Media library storage', 'wpmla' ); ?></span>
						<span class="wpmla-card-sub"><?php printf( /* translators: %s: number */ esc_html__( '%s registered files', 'wpmla' ), esc_html( number_format_i18n( $stats['in_library'] ) ) ); ?></span>
					</div>

					<div class="wpmla-card wpmla-card-warn">
						<span class="wpmla-card-value"><?php echo esc_html( number_format_i18n( $stats['oversized'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Oversized images', 'wpmla' ); ?></span>
						<a class="wpmla-card-link" href="<?php echo esc_url( $this->tab_url( 'oversized', $scan ) ); ?>"><?php esc_html_e( 'Review', 'wpmla' ); ?></a>
					</div>

					<div class="wpmla-card wpmla-card-warn">
						<span class="wpmla-card-value"><?php echo esc_html( number_format_i18n( $stats['unused'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Potentially unused', 'wpmla' ); ?></span>
						<a class="wpmla-card-link" href="<?php echo esc_url( $this->tab_url( 'unused', $scan ) ); ?>"><?php esc_html_e( 'Review', 'wpmla' ); ?></a>
					</div>

					<div class="wpmla-card wpmla-card-warn">
						<span class="wpmla-card-value"><?php echo esc_html( number_format_i18n( $stats['orphan'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Orphaned files', 'wpmla' ); ?></span>
						<a class="wpmla-card-link" href="<?php echo esc_url( $this->tab_url( 'orphan', $scan ) ); ?>"><?php esc_html_e( 'Review', 'wpmla' ); ?></a>
					</div>

					<div class="wpmla-card">
						<span class="wpmla-card-value"><?php echo esc_html( number_format_i18n( $stats['missing'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Missing files', 'wpmla' ); ?></span>
						<a class="wpmla-card-link" href="<?php echo esc_url( $this->tab_url( 'missing', $scan ) ); ?>"><?php esc_html_e( 'Review', 'wpmla' ); ?></a>
					</div>

					<div class="wpmla-card">
						<span class="wpmla-card-value"><?php echo esc_html( number_format_i18n( $stats['used'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Likely used', 'wpmla' ); ?></span>
						<span class="wpmla-card-sub"><?php esc_html_e( 'Confirmed by reference checks', 'wpmla' ); ?></span>
					</div>

					<div class="wpmla-card wpmla-card-success">
						<span class="wpmla-card-value"><?php echo esc_html( WPMLA_Paths::format_size( $stats['recoverable'] ) ); ?></span>
						<span class="wpmla-card-label"><?php esc_html_e( 'Estimated recoverable', 'wpmla' ); ?></span>
						<span class="wpmla-card-sub">
							<?php
							printf(
								/* translators: %s: number of high-confidence candidates */
								esc_html__( '%s high-confidence candidates', 'wpmla' ),
								esc_html( number_format_i18n( $stats['high_unused'] ) )
							);
							?>
						</span>
					</div>
				</div>

				<div class="wpmla-info-grid">
					<div class="wpmla-info-box">
						<h3><?php esc_html_e( 'Latest scan', 'wpmla' ); ?></h3>
						<ul class="wpmla-meta-list">
							<li><strong><?php esc_html_e( 'Status', 'wpmla' ); ?>:</strong> <?php echo esc_html( WPMLA_Text::scan_status( $scan->status ) ); ?></li>
							<li><strong><?php esc_html_e( 'Started', 'wpmla' ); ?>:</strong> <?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $scan->started_at ) ); ?></li>
							<?php if ( $scan->finished_at ) : ?>
								<li><strong><?php esc_html_e( 'Finished', 'wpmla' ); ?>:</strong> <?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $scan->finished_at ) ); ?></li>
							<?php endif; ?>
							<li><strong><?php esc_html_e( 'Duration', 'wpmla' ); ?>:</strong> <?php echo esc_html( $this->format_duration( $scan->duration_ms ) ); ?></li>
							<li><strong><?php esc_html_e( 'Trigger', 'wpmla' ); ?>:</strong> <?php echo 'auto' === $scan->trigger_type ? esc_html__( 'Scheduled', 'wpmla' ) : esc_html__( 'Manual', 'wpmla' ); ?></li>
						</ul>
					</div>

					<div class="wpmla-info-box">
						<h3><?php esc_html_e( 'How it works', 'wpmla' ); ?></h3>
						<ol class="wpmla-steps">
							<li><?php esc_html_e( 'Scan walks wp-content read-only and indexes every media file.', 'wpmla' ); ?></li>
							<li><?php esc_html_e( 'References in posts, metadata, options and theme files are collected.', 'wpmla' ); ?></li>
							<li><?php esc_html_e( 'Each file gets a usage verdict and a confidence level.', 'wpmla' ); ?></li>
							<li><?php esc_html_e( 'Delete only what you have reviewed — backups and re-checks protect you.', 'wpmla' ); ?></li>
						</ol>
						<p class="wpmla-hint">
							<?php esc_html_e( 'Scanning is completely read-only. Nothing is ever deleted automatically.', 'wpmla' ); ?>
						</p>
					</div>

					<div class="wpmla-info-box">
						<h3><?php esc_html_e( 'Recent scans', 'wpmla' ); ?></h3>
						<ul class="wpmla-recent-scans">
							<?php foreach ( array_slice( $store->get_scans( 5 ), 0, 5 ) as $recent ) : ?>
								<li>
									<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'overview', 'scan_id' => (int) $recent->id ), admin_url( 'admin.php' ) ) ); ?>">#<?php echo (int) $recent->id; ?></a>
									<span class="wpmla-status-badge status-<?php echo esc_attr( $recent->status ); ?>"><?php echo esc_html( WPMLA_Text::scan_status( $recent->status ) ); ?></span>
									<span class="wpmla-recent-time"><?php echo esc_html( mysql2date( get_option( 'date_format' ), $recent->started_at ) ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
						<a href="<?php echo esc_url( $this->tab_url( 'history' ) ); ?>"><?php esc_html_e( 'View full history →', 'wpmla' ); ?></a>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Data tabs
	 * ------------------------------------------------------------------- */

	/**
	 * Renders a results tab shell (table is populated by JS).
	 *
	 * @param string      $tab       Tab key.
	 * @param object|null $scan      Viewed scan.
	 * @param bool        $is_latest Whether it is the newest scan.
	 * @return void
	 */
	private function render_data_tab( $tab, $scan, $is_latest ) {
		?>
		<div class="wpmla-panel wpmla-data-panel" id="wpmla-data-panel"
			data-tab="<?php echo esc_attr( $tab ); ?>"
			data-scan="<?php echo $scan ? (int) $scan->id : 0; ?>"
			data-latest="<?php echo $is_latest ? '1' : '0'; ?>">

			<div class="wpmla-filters">
				<div class="wpmla-filter-row">
					<label class="wpmla-search-wrap">
						<span class="screen-reader-text"><?php esc_html_e( 'Search files', 'wpmla' ); ?></span>
						<input type="search" id="wpmla-filter-search" placeholder="<?php esc_attr_e( 'Search by filename…', 'wpmla' ); ?>" />
					</label>

					<select id="wpmla-filter-type">
						<option value=""><?php esc_html_e( 'All file types', 'wpmla' ); ?></option>
						<option value="image"><?php esc_html_e( 'Images', 'wpmla' ); ?></option>
						<option value="video"><?php esc_html_e( 'Video', 'wpmla' ); ?></option>
						<option value="audio"><?php esc_html_e( 'Audio', 'wpmla' ); ?></option>
						<option value="document"><?php esc_html_e( 'Documents', 'wpmla' ); ?></option>
					</select>

					<?php if ( 'unused' === $tab ) : ?>
						<select id="wpmla-filter-status">
							<option value="unused"><?php esc_html_e( 'Potentially unused', 'wpmla' ); ?></option>
							<option value="used"><?php esc_html_e( 'Likely used', 'wpmla' ); ?></option>
							<option value="excluded"><?php esc_html_e( 'Excluded', 'wpmla' ); ?></option>
						</select>
					<?php endif; ?>

					<select id="wpmla-filter-confidence">
						<option value=""><?php esc_html_e( 'All confidence levels', 'wpmla' ); ?></option>
						<option value="high"><?php esc_html_e( 'High', 'wpmla' ); ?></option>
						<option value="medium"><?php esc_html_e( 'Medium', 'wpmla' ); ?></option>
						<option value="low"><?php esc_html_e( 'Low', 'wpmla' ); ?></option>
					</select>

					<label class="wpmla-inline">
						<span><?php esc_html_e( 'Min KB', 'wpmla' ); ?></span>
						<input type="number" min="0" id="wpmla-filter-min" class="small-text" />
					</label>
					<label class="wpmla-inline">
						<span><?php esc_html_e( 'Max KB', 'wpmla' ); ?></span>
						<input type="number" min="0" id="wpmla-filter-max" class="small-text" />
					</label>

					<select id="wpmla-filter-sort">
						<option value="size"><?php esc_html_e( 'Sort: file size', 'wpmla' ); ?></option>
						<option value="name"><?php esc_html_e( 'Sort: filename', 'wpmla' ); ?></option>
						<option value="width"><?php esc_html_e( 'Sort: width', 'wpmla' ); ?></option>
						<option value="height"><?php esc_html_e( 'Sort: height', 'wpmla' ); ?></option>
						<option value="date"><?php esc_html_e( 'Sort: date', 'wpmla' ); ?></option>
					</select>

					<select id="wpmla-filter-dir">
						<option value="desc"><?php esc_html_e( 'Descending', 'wpmla' ); ?></option>
						<option value="asc"><?php esc_html_e( 'Ascending', 'wpmla' ); ?></option>
					</select>

					<label class="wpmla-checkbox-inline">
						<input type="checkbox" id="wpmla-filter-deleted" />
						<span><?php esc_html_e( 'Show deleted', 'wpmla' ); ?></span>
					</label>

					<button type="button" class="button" id="wpmla-filter-reset"><?php esc_html_e( 'Reset', 'wpmla' ); ?></button>
					<a class="button" id="wpmla-export-csv" href="#"><?php esc_html_e( 'Export CSV', 'wpmla' ); ?></a>
				</div>
			</div>

			<?php if ( ! $is_latest ) : ?>
				<div class="notice notice-info wpmla-notice">
					<p><?php esc_html_e( 'Viewing results from an older scan — all safety checks still apply before any deletion.', 'wpmla' ); ?></p>
				</div>
			<?php endif; ?>

			<div class="wpmla-table-wrap">
				<table class="wpmla-table">
					<thead>
						<tr>
							<th class="col-check"><input type="checkbox" id="wpmla-check-all" aria-label="<?php esc_attr_e( 'Select all', 'wpmla' ); ?>" /></th>
							<th class="col-thumb"><?php esc_html_e( 'Preview', 'wpmla' ); ?></th>
							<th class="col-name"><?php esc_html_e( 'File', 'wpmla' ); ?></th>
							<th class="col-size"><?php esc_html_e( 'Size', 'wpmla' ); ?></th>
							<th class="col-dims"><?php esc_html_e( 'Dimensions', 'wpmla' ); ?></th>
							<th class="col-status"><?php esc_html_e( 'Status', 'wpmla' ); ?></th>
							<th class="col-confidence"><?php esc_html_e( 'Confidence', 'wpmla' ); ?></th>
							<th class="col-rec"><?php esc_html_e( 'Recommendation', 'wpmla' ); ?></th>
							<th class="col-actions"><?php esc_html_e( 'Actions', 'wpmla' ); ?></th>
						</tr>
					</thead>
					<tbody id="wpmla-tbody">
						<tr class="wpmla-loading-row"><td colspan="9"><?php esc_html_e( 'Loading…', 'wpmla' ); ?></td></tr>
					</tbody>
				</table>
			</div>

			<div class="wpmla-table-footer">
				<div class="wpmla-bulk-bar" id="wpmla-bulk-bar">
					<span id="wpmla-selected-count">0 <?php esc_html_e( 'selected', 'wpmla' ); ?></span>
					<button type="button" class="button button-primary" id="wpmla-bulk-delete" disabled>
						<?php esc_html_e( 'Delete selected', 'wpmla' ); ?>
					</button>
					<button type="button" class="button" id="wpmla-bulk-exclude" disabled>
						<?php esc_html_e( 'Exclude selected', 'wpmla' ); ?>
					</button>
					<span class="wpmla-bulk-note"><?php esc_html_e( 'Bulk delete only processes high-confidence files; others need individual review.', 'wpmla' ); ?></span>
				</div>
				<div class="wpmla-pagination" id="wpmla-pagination"></div>
			</div>

			<p class="wpmla-table-summary" id="wpmla-table-summary"></p>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * History
	 * ------------------------------------------------------------------- */

	/**
	 * Scan history table.
	 *
	 * @return void
	 */
	private function render_history() {
		$store  = WPMLA_Store::instance();
		$scans  = $store->get_scans( 50 );
		?>
		<div class="wpmla-panel">
			<?php if ( ! $scans ) : ?>
				<div class="wpmla-empty"><p><?php esc_html_e( 'No scans have run yet.', 'wpmla' ); ?></p></div>
			<?php else : ?>
				<div class="wpmla-table-wrap">
					<table class="wpmla-table wpmla-history-table">
						<thead>
							<tr>
								<th>#</th>
								<th><?php esc_html_e( 'Started', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Duration', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Status', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Files', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Oversized', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Unused', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Orphans', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Missing', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Recoverable', 'wpmla' ); ?></th>
								<th><?php esc_html_e( 'Trigger', 'wpmla' ); ?></th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $scans as $row ) : ?>
								<tr class="<?php echo esc_attr( 'wpmla-status-' . $row->status ); ?>">
									<td><?php echo (int) $row->id; ?></td>
									<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $row->started_at ) ); ?></td>
									<td><?php echo esc_html( $this->format_duration( $row->duration_ms ) ); ?></td>
									<td><span class="wpmla-status-badge status-<?php echo esc_attr( $row->status ); ?>"><?php echo esc_html( WPMLA_Text::scan_status( $row->status ) ); ?></span></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row->media_scanned ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row->oversized_count ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row->unused_count ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row->orphan_count ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row->missing_count ) ); ?></td>
									<td><?php echo esc_html( WPMLA_Paths::format_size( $row->recoverable_bytes ) ); ?></td>
									<td><?php echo 'auto' === $row->trigger_type ? esc_html__( 'Scheduled', 'wpmla' ) : esc_html__( 'Manual', 'wpmla' ); ?></td>
									<td>
										<a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'overview', 'scan_id' => (int) $row->id ), admin_url( 'admin.php' ) ) ); ?>">
											<?php esc_html_e( 'View', 'wpmla' ); ?>
										</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="wpmla-hint">
					<?php esc_html_e( 'Detailed results are kept for the two most recent scans; older scans keep their summary only.', 'wpmla' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	/**
	 * Settings screen.
	 *
	 * @return void
	 */
	private function render_settings() {
		$s         = WPMLA_Settings::get();
		$groups    = WPMLA_Settings::file_type_groups();
		$excluded  = WPMLA_Store::instance()->get_exclusions();
		$frequency = wp_get_schedules();
		?>
		<div class="wpmla-panel wpmla-settings">
			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( 'wpmla_settings_group' ); ?>

				<h2 class="wpmla-settings-title"><?php esc_html_e( 'Oversized image detection', 'wpmla' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpmla_size_threshold_kb"><?php esc_html_e( 'File size threshold', 'wpmla' ); ?></label></th>
						<td>
							<input type="number" min="1" max="102400" name="wpmla_settings[size_threshold_kb]" id="wpmla_size_threshold_kb" value="<?php echo esc_attr( $s['size_threshold_kb'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Images larger than this (in KB) are flagged as oversized.', 'wpmla' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpmla_max_dimension"><?php esc_html_e( 'Maximum dimension', 'wpmla' ); ?></label></th>
						<td>
							<input type="number" min="100" max="20000" name="wpmla_settings[max_dimension]" id="wpmla_max_dimension" value="<?php echo esc_attr( $s['max_dimension'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Images with a width or height above this (px) are flagged as unnecessarily high-resolution.', 'wpmla' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpmla_min_dimension"><?php esc_html_e( 'Minimum dimension guard', 'wpmla' ); ?></label></th>
						<td>
							<input type="number" min="0" max="5000" name="wpmla_settings[min_dimension]" id="wpmla_min_dimension" value="<?php echo esc_attr( $s['min_dimension'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Images smaller than this on both sides are never flagged by the size rule (icons, badges…).', 'wpmla' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'High-resolution check', 'wpmla' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="wpmla_settings[check_high_res]" value="1" <?php checked( ! empty( $s['check_high_res'] ) ); ?> />
								<?php esc_html_e( 'Flag images whose dimensions exceed the maximum', 'wpmla' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Display-size heuristic', 'wpmla' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="wpmla_settings[check_display]" value="1" <?php checked( ! empty( $s['check_display'] ) ); ?> />
								<?php esc_html_e( 'Flag used images that are much wider than the content area', 'wpmla' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Only applies where usage information is reliable.', 'wpmla' ); ?>
								<label>
									<?php esc_html_e( 'Content width:', 'wpmla' ); ?>
									<input type="number" min="200" max="4000" name="wpmla_settings[content_width]" value="<?php echo esc_attr( $s['content_width'] ); ?>" class="small-text" />
									<?php esc_html_e( 'px', 'wpmla' ); ?>
								</label>
							</p>
						</td>
					</tr>
				</table>

				<h2 class="wpmla-settings-title"><?php esc_html_e( 'What to scan', 'wpmla' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'File types', 'wpmla' ); ?></th>
						<td>
							<?php foreach ( $groups as $key => $exts ) : ?>
								<label class="wpmla-type-option">
									<input type="checkbox" name="wpmla_settings[file_types][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $s['file_types'], true ) ); ?> />
									<?php echo esc_html( ucfirst( $key ) ); ?>
									<code><?php echo esc_html( implode( ', ', array_slice( $exts, 0, 6 ) ) ); ?>…</code>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpmla_exclude_dirs"><?php esc_html_e( 'Excluded directories', 'wpmla' ); ?></label></th>
						<td>
							<textarea name="wpmla_settings[exclude_dirs]" id="wpmla_exclude_dirs" rows="4" class="large-text code"><?php echo esc_textarea( $s['exclude_dirs'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One path per line, relative to wp-content (e.g. cache or uploads/backup). These are skipped entirely.', 'wpmla' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Plugin files', 'wpmla' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="wpmla_settings[scan_plugins]" value="1" <?php checked( ! empty( $s['scan_plugins'] ) ); ?> />
								<?php esc_html_e( 'Search plugin files for image references — needed for 100% accurate results; plugin media files themselves are never listed', 'wpmla' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<h2 class="wpmla-settings-title"><?php esc_html_e( 'Scanning engine', 'wpmla' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpmla_batch_size"><?php esc_html_e( 'Batch size', 'wpmla' ); ?></label></th>
						<td>
							<input type="number" min="25" max="1000" name="wpmla_settings[batch_size]" id="wpmla_batch_size" value="<?php echo esc_attr( $s['batch_size'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Files processed per AJAX request. Lower it if your server times out.', 'wpmla' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic scans', 'wpmla' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="wpmla_settings[auto_scan]" value="1" <?php checked( ! empty( $s['auto_scan'] ) ); ?> />
								<?php esc_html_e( 'Run scans automatically via WP-Cron', 'wpmla' ); ?>
							</label>
							<br />
							<label>
								<?php esc_html_e( 'Frequency:', 'wpmla' ); ?>
								<select name="wpmla_settings[scan_frequency]">
									<?php foreach ( array( 'hourly', 'twice_daily', 'daily', 'weekly' ) as $freq ) : ?>
										<option value="<?php echo esc_attr( $freq ); ?>" <?php selected( $s['scan_frequency'], $freq ); ?>>
											<?php echo esc_html( isset( $frequency[ $freq ] ) ? $frequency[ $freq ]['display'] : $freq ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</label>
						</td>
					</tr>
				</table>

				<h2 class="wpmla-settings-title"><?php esc_html_e( 'Cleanup safety', 'wpmla' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Bulk deletion confidence', 'wpmla' ); ?></th>
						<td>
							<label>
								<input type="radio" name="wpmla_settings[bulk_confidence]" value="high" <?php checked( 'high', $s['bulk_confidence'] ); ?> />
								<?php esc_html_e( 'High confidence only (recommended)', 'wpmla' ); ?>
							</label>
							<br />
							<label>
								<input type="radio" name="wpmla_settings[bulk_confidence]" value="medium" <?php checked( 'medium', $s['bulk_confidence'] ); ?> />
								<?php esc_html_e( 'Allow medium confidence with per-file confirmation', 'wpmla' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Backup before deletion', 'wpmla' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="wpmla_settings[backup_before_delete]" value="1" <?php checked( ! empty( $s['backup_before_delete'] ) ); ?> />
								<?php esc_html_e( 'Back up files and database records before deleting', 'wpmla' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Backups are stored in wp-content/uploads/wpmla-backups (blocked from direct web access).', 'wpmla' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpmla_backup_keep"><?php esc_html_e( 'Backups to keep', 'wpmla' ); ?></label></th>
						<td>
							<input type="number" min="1" max="100" name="wpmla_settings[backup_keep]" id="wpmla_backup_keep" value="<?php echo esc_attr( $s['backup_keep'] ); ?>" class="small-text" />
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'wpmla' ) ); ?>
			</form>

			<div class="wpmla-settings-side">
				<h2 class="wpmla-settings-title"><?php esc_html_e( 'Excluded files', 'wpmla' ); ?></h2>
				<?php if ( ! $excluded ) : ?>
					<p class="description"><?php esc_html_e( 'No files are excluded. Use the “Exclude” action on any result row to hide it from future recommendations.', 'wpmla' ); ?></p>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'These files are hidden from cleanup recommendations:', 'wpmla' ); ?></p>
					<ul class="wpmla-exclusion-list">
						<?php foreach ( $excluded as $row ) : ?>
							<li><code><?php echo esc_html( $row['path'] ); ?></code></li>
						<?php endforeach; ?>
					</ul>
					<p class="description"><?php esc_html_e( 'Un-exclude them from the Unused Media tab (filter: Excluded).', 'wpmla' ); ?></p>
				<?php endif; ?>

				<h2 class="wpmla-settings-title"><?php esc_html_e( 'Safety guarantees', 'wpmla' ); ?></h2>
				<ul class="wpmla-guarantees">
					<li><?php esc_html_e( 'Scanning is 100% read-only.', 'wpmla' ); ?></li>
					<li><?php esc_html_e( 'Nothing is ever deleted automatically.', 'wpmla' ); ?></li>
					<li><?php esc_html_e( 'References are re-checked immediately before deletion.', 'wpmla' ); ?></li>
					<li><?php esc_html_e( 'Themes, plugins and backups are never deletable.', 'wpmla' ); ?></li>
					<li><?php esc_html_e( 'Unregistered files need a clean path inside wp-content.', 'wpmla' ); ?></li>
				</ul>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * CSV export
	 * ------------------------------------------------------------------- */

	/**
	 * Streams a CSV of the current tab's results.
	 *
	 * @return void
	 */
	public function maybe_export_csv() {
		if ( ! isset( $_GET['wpmla_export'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'wpmla' ) );
		}
		check_admin_referer( 'wpmla_export' );

		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'unused';
		$scan_id = isset( $_GET['scan_id'] ) ? (int) $_GET['scan_id'] : 0;
		$store   = WPMLA_Store::instance();
		$scan    = $scan_id ? $store->get_scan( $scan_id ) : $store->get_latest_scan();

		if ( ! $scan ) {
			wp_die( esc_html__( 'No scan data to export.', 'wpmla' ) );
		}

		$filters = array();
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
			case 'unused':
				$filters['status'] = 'unused';
				break;
		}

		$filename = sprintf( 'wpmla-%s-scan-%d-%s.csv', $tab, (int) $scan->id, gmdate( 'Ymd-His' ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'w' );
		if ( ! $out ) {
			wp_die( esc_html__( 'Could not open the output stream.', 'wpmla' ) );
		}

		// UTF-8 BOM for Excel.
		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv(
			$out,
			array(
				'file_name',
				'rel_path',
				'size_bytes',
				'size_human',
				'width',
				'height',
				'format',
				'media_type',
				'in_media_library',
				'attachment_id',
				'usage_status',
				'confidence',
				'oversized',
				'recommendation',
				'reasons',
				'modified',
				'excluded',
				'deleted',
			)
		);

		$chunk = 500;
		$offset = 0;

		while ( true ) {
			$rows = $store->export_batch( (int) $scan->id, $filters, $offset, $chunk );
			if ( ! $rows ) {
				break;
			}

			foreach ( $rows as $row ) {
				$reasons = WPMLA_Text::reasons_from_json( $row->reasons );
				$texts   = wp_list_pluck( $reasons, 'text' );
				$rec     = json_decode( (string) $row->rec_params, true );

				fputcsv(
					$out,
					array(
						$this->csv_safe( $row->file_name ),
						$this->csv_safe( $row->rel_path ),
						(int) $row->file_size,
						WPMLA_Paths::format_size( $row->file_size ),
						$row->width ? (int) $row->width : '',
						$row->height ? (int) $row->height : '',
						$this->csv_safe( $row->format ),
						$this->csv_safe( $row->media_type ),
						$row->in_library ? 'yes' : 'no',
						$row->attachment_id ? (int) $row->attachment_id : '',
						$this->csv_safe( $row->usage_status ),
						$this->csv_safe( $row->confidence ),
						$row->is_oversized ? 'yes' : 'no',
						$this->csv_safe( WPMLA_Text::recommendation( $row->recommendation, is_array( $rec ) ? $rec : array() ) ),
						$this->csv_safe( implode( ' | ', $texts ) ),
						$row->mtime ? gmdate( 'Y-m-d H:i:s', (int) $row->mtime ) : '',
						$row->excluded ? 'yes' : 'no',
						$row->deleted ? 'yes' : 'no',
					)
				);
			}

			$offset += $chunk;
			if ( count( $rows ) < $chunk ) {
				break;
			}
		}

		fclose( $out );
		exit;
	}

	/**
	 * Neutralises spreadsheet formula injection in CSV cells.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Formats a millisecond duration.
	 *
	 * @param int $ms Milliseconds.
	 * @return string
	 */
	private function format_duration( $ms ) {
		$ms = (int) $ms;
		if ( $ms <= 0 ) {
			return '—';
		}
		$seconds = (int) round( $ms / 1000 );
		if ( $seconds < 60 ) {
			return sprintf( /* translators: %d: seconds */ __( '%ds', 'wpmla' ), $seconds );
		}
		$minutes = (int) floor( $seconds / 60 );
		$rest    = $seconds % 60;
		return sprintf( /* translators: 1: minutes, 2: seconds */ __( '%dm %ds', 'wpmla' ), $minutes, $rest );
	}
}
