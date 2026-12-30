<?php
/**
 * Atlio SEO — Page Issues panel on the post/page editor.
 *
 * Renders a meta box BELOW the editor (both the classic and block editors —
 * a normal meta box appears in the block editor's lower meta-box area) that
 * shows the LATEST AUDIT issues for THIS page, fetched from the Atlio SEO API
 * (`GET /v1/wp/audit/page`). Meta issues (title / description) get a one-click
 * "AI Fix" that generates corrected meta (`/v1/wp/content/ai-meta`) and writes
 * it to the ACTIVE host SEO plugin's keys via AtlioSEO_Fix_Applier (host-aware,
 * never fanned out across every family) — so a fix raised
 * by the Atlio audit can be applied from inside WordPress, not only pushed from
 * the dashboard. Other lenses (technical, AI-crawl) are shown as advisory.
 *
 * Auth: the AJAX handlers run server-side with the plugin's stored credential
 * (site_key OR atl_* API key) — the credential never reaches the browser.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Page_Issues {

	private const NONCE = 'atlio_seo_page_issues';

	public static function init(): void {
		add_action( 'add_meta_boxes', [ __CLASS__, 'register_meta_box' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
		add_action( 'wp_ajax_atlio_page_issues', [ __CLASS__, 'ajax_fetch_issues' ] );
		add_action( 'wp_ajax_atlio_fix_meta', [ __CLASS__, 'ajax_fix_meta' ] );
		add_action( 'wp_ajax_atlio_rescan_page', [ __CLASS__, 'ajax_rescan_page' ] );
		add_action( 'wp_ajax_atlio_run_status', [ __CLASS__, 'ajax_run_status' ] );
		add_action( 'wp_ajax_atlio_fix_og_image', [ __CLASS__, 'ajax_fix_og_image' ] );
	}

	public static function register_meta_box(): void {
		$post_types = apply_filters( 'atlio_seo_page_issues_post_types', [ 'post', 'page' ] );
		foreach ( $post_types as $post_type ) {
			add_meta_box(
				'atlio-seo-page-issues',
				__( 'SearchChamp SEO — Page Issues', 'searchchamp-seo' ),
				[ __CLASS__, 'render' ],
				$post_type,
				'normal',
				'default'
			);
		}
	}

	/**
	 * Screens this panel's assets belong on. The panel is a post-editor meta box
	 * and renders in BOTH editors (a normal meta box appears in the block
	 * editor's lower meta-box area), so both post screens qualify — and nothing
	 * else does.
	 *
	 * Pure, so the scoping is unit-testable without a WordPress screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return bool
	 */
	public static function is_editor_screen( string $hook ): bool {
		return in_array( $hook, [ 'post.php', 'post-new.php' ], true );
	}

	/**
	 * Enqueue the panel's stylesheet and controller.
	 *
	 * Both used to be printed inline inside render(), which wordpress.org review
	 * round 1 (2026-08-24, item 2) flagged. Everything the script used to have
	 * interpolated into it — the nonce and eighteen user-facing strings — now
	 * travels via wp_localize_script.
	 *
	 * Scoped to the post editor and NOT further. The panel only becomes
	 * interactive when the site is connected and the post is published, but that
	 * is decided at RENDER time from the real post; re-deriving it here from a
	 * global would be a second source of truth, and getting it wrong by one case
	 * leaves the panel stuck on "Loading audit issues…" with no script to answer.
	 * The controller no-ops when the interactive markup is absent instead.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( ! self::is_editor_screen( $hook ) ) {
			return;
		}

		wp_enqueue_style(
			'atlio-seo-page-issues',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/page-issues.css',
			[],
			ATLIO_SEO_VERSION
		);

		wp_enqueue_script(
			'atlio-seo-page-issues',
			ATLIO_SEO_PLUGIN_URL . 'assets/js/page-issues.js',
			[],
			ATLIO_SEO_VERSION,
			true
		);

		wp_localize_script(
			'atlio-seo-page-issues',
			'AtlioSEOPageIssues',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => [
					'loading'       => __( 'Loading audit issues…', 'searchchamp-seo' ),
					'none'          => __( 'No issues found for this page. ✓', 'searchchamp-seo' ),
					'noAudit'       => __( 'No audit yet for this site. Run a Site Audit in SearchChamp SEO, then refresh.', 'searchchamp-seo' ),
					'failed'        => __( 'Could not load issues.', 'searchchamp-seo' ),
					'count'         => __( 'issue(s) found for this page', 'searchchamp-seo' ),
					'aiFixable'     => __( 'AI-fixable', 'searchchamp-seo' ),
					'fixing'        => __( 'Generating + applying meta…', 'searchchamp-seo' ),
					// %s is the actual target plugin (filled from the server
					// response), so we never falsely claim a write to every SEO
					// plugin (spec: honest coexistence).
					/* translators: %s: the SEO plugin the meta was written to, e.g. Yoast SEO. */
					'fixedTpl'      => __( '✓ Meta generated + applied to %s. Re-run the audit to refresh this list.', 'searchchamp-seo' ),
					'fixedFallback' => __( '✓ Meta generated + applied. Re-run the audit to refresh this list.', 'searchchamp-seo' ),
					'fixFail'       => __( 'AI fix failed', 'searchchamp-seo' ),
					'rescanConfirm' => __( 'Re-run the audit for this page? This re-crawls just this page, uses audit credits + 1 page of your monthly quota, and takes ~1–2 minutes.', 'searchchamp-seo' ),
					'rescanQueued'  => __( 'Audit queued — crawling this page… (~1–2 min)', 'searchchamp-seo' ),
					'rescanRunning' => __( 'Audit running…', 'searchchamp-seo' ),
					'rescanDone'    => __( '✓ Audit complete — refreshing issues.', 'searchchamp-seo' ),
					'rescanFailed'  => __( 'Audit did not complete. Please try again shortly.', 'searchchamp-seo' ),
					'rescanSlow'    => __( 'Still running — check back in a minute and hit Refresh.', 'searchchamp-seo' ),
					'ogSetting'     => __( 'Setting share image…', 'searchchamp-seo' ),
					'ogSet'         => __( '✓ Share image (og:image) set from this page\'s Featured Image. Re-run the audit to refresh this list.', 'searchchamp-seo' ),
					'ogNoImage'     => __( 'No image to use. Set a Featured Image on this page (or a default share image in SearchChamp SEO settings), then try again.', 'searchchamp-seo' ),
					'ogFail'        => __( 'Could not set the share image.', 'searchchamp-seo' ),
				],
			]
		);
	}

	public static function render( WP_Post $post ): void {
		$api_key   = (string) get_option( 'atlio_seo_api_key', '' );
		$connected = '' !== $api_key;
		$published = 'publish' === $post->post_status;
		$settings  = admin_url( 'admin.php?page=atlio-seo' );
		?>
		<div id="atlio-page-issues" data-post-id="<?php echo (int) $post->ID; ?>">
			<?php if ( ! $connected ) : ?>
				<p class="description">
					<?php
					printf(
						/* translators: %s: settings page link */
						esc_html__( 'Connect this site to SearchChamp SEO to see audit issues for this page. %s', 'searchchamp-seo' ),
						'<a href="' . esc_url( $settings ) . '">' . esc_html__( 'Open settings', 'searchchamp-seo' ) . '</a>'
					);
					?>
				</p>
			<?php elseif ( ! $published ) : ?>
				<p class="description"><?php esc_html_e( 'Publish this page to fetch its audit issues. SearchChamp audits live URLs.', 'searchchamp-seo' ); ?></p>
			<?php else : ?>
				<div id="atlio-page-issues-status" class="description"><?php esc_html_e( 'Loading audit issues…', 'searchchamp-seo' ); ?></div>
				<div id="atlio-page-issues-actions" style="margin:8px 0;display:none;">
					<button type="button" id="atlio-fix-meta-btn" class="button button-primary" style="display:none;">
						&#10024; <?php esc_html_e( 'AI Fix meta issues', 'searchchamp-seo' ); ?>
					</button>
					<button type="button" id="atlio-rescan-btn" class="button" title="<?php esc_attr_e( 'Re-crawls just this page and refreshes its issues. Uses audit credits + 1 page of your monthly quota.', 'searchchamp-seo' ); ?>">
						&#x21bb; <?php esc_html_e( 'Re-run audit for this page', 'searchchamp-seo' ); ?>
					</button>
					<button type="button" id="atlio-fix-ogimage-btn" class="button" style="display:none;">
						&#x1f5bc; <?php esc_html_e( 'Set OG image', 'searchchamp-seo' ); ?>
					</button>
					<button type="button" id="atlio-issues-refresh-btn" class="button"><?php esc_html_e( 'Refresh', 'searchchamp-seo' ); ?></button>
					<span id="atlio-fix-meta-status" style="font-size:12px;color:#757575;margin-left:6px;"></span>
					<div id="atlio-rescan-status" style="font-size:12px;color:#757575;margin-top:6px;"></div>
					<div id="atlio-ogimage-status" style="font-size:12px;color:#757575;margin-top:4px;"></div>
				</div>
				<ul id="atlio-page-issues-list" style="margin:8px 0 0;"></ul>
			<?php endif; ?>
		</div>

		<?php
	}

	/**
	 * Build the per-page issues endpoint (pure; WordPress-free → unit-testable).
	 * URL-encodes both params; appends site_id only when present.
	 *
	 * @param string $url     The page permalink.
	 * @param string $site_id Optional Atlio site UUID.
	 * @return string e.g. /v1/wp/audit/page?url=https%3A%2F%2F…&site_id=…
	 */
	public static function issues_endpoint( string $url, string $site_id = '' ): string {
		$endpoint = '/v1/wp/audit/page?url=' . rawurlencode( $url );
		if ( '' !== $site_id ) {
			$endpoint .= '&site_id=' . rawurlencode( $site_id );
		}
		return $endpoint;
	}

	// ── AJAX: fetch this page's audit issues (server-side, credentialed) ──────

	public static function ajax_fetch_issues(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$url = (string) get_permalink( $post_id );
		if ( '' === $url ) {
			wp_send_json_error( 'No permalink' );
		}

		$site_id  = (string) get_option( 'atlio_seo_default_project_id', '' );
		$endpoint = self::issues_endpoint( $url, $site_id );

		$client = new AtlioSEO_API_Client();
		$result = $client->request( 'GET', $endpoint );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}

	// ── AJAX: AI-fix the page's meta (generate + apply to the active SEO plugin) ──

	public static function ajax_fix_meta(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		if ( null === get_post( $post_id ) ) {
			wp_send_json_error( 'Post not found' );
		}

		$keyword = (string) get_post_meta( $post_id, '_atlio_seo_keyword', true );
		$excerpt = has_excerpt( $post_id ) ? (string) get_the_excerpt( $post_id ) : '';

		$client = new AtlioSEO_API_Client();
		$gen    = $client->request(
			'POST',
			'/v1/wp/content/ai-meta',
			[
				'title'   => (string) get_the_title( $post_id ),
				'keyword' => $keyword,
				'excerpt' => $excerpt,
			]
		);
		if ( is_wp_error( $gen ) ) {
			wp_send_json_error( $gen->get_error_message() );
		}

		$title = sanitize_text_field( $gen['meta_title'] ?? '' );
		$desc  = sanitize_text_field( $gen['meta_description'] ?? '' );

		$applied = [];
		if ( '' !== $title && AtlioSEO_Fix_Applier::apply( $post_id, 'meta_title', [ 'meta_title' => $title ] ) ) {
			$applied[] = 'meta_title';
		}
		if ( '' !== $desc && AtlioSEO_Fix_Applier::apply( $post_id, 'meta_description', [ 'meta_description' => $desc ] ) ) {
			$applied[] = 'meta_description';
		}

		if ( empty( $applied ) ) {
			wp_send_json_error( 'No meta could be generated or applied' );
		}

		$target = AtlioSEO_Fix_Applier::active_target();

		wp_send_json_success(
			[
				'applied'          => $applied,
				'meta_title'       => $title,
				'meta_description' => $desc,
				// The actual plugin the fix was written to (honest messaging).
				'target'           => $target['label'],
			]
		);
	}

	// ── AJAX: re-run a page-scoped audit (server-side, credentialed) ──────────

	public static function ajax_rescan_page(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$url = (string) get_permalink( $post_id );
		if ( '' === $url ) {
			wp_send_json_error( 'No permalink' );
		}

		$client = new AtlioSEO_API_Client();
		$result = $client->request(
			'POST',
			'/v1/wp/audit/rescan-page',
			[
				'url'     => $url,
				'site_id' => (string) get_option( 'atlio_seo_default_project_id', '' ),
			]
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		// { run_id, status } on success.
		wp_send_json_success( $result );
	}

	// ── AJAX: poll an audit run to completion ─────────────────────────────────

	public static function ajax_run_status(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		$run_id = sanitize_text_field( wp_unslash( $_POST['run_id'] ?? '' ) );
		if ( '' === $run_id ) {
			wp_send_json_error( 'run_id required' );
		}

		$client = new AtlioSEO_API_Client();
		$result = $client->request( 'GET', '/v1/wp/audit/run-status?run_id=' . rawurlencode( $run_id ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		// { run_id, status, terminal }.
		wp_send_json_success( $result );
	}

	// ── AJAX: set og:image for the page (one-click) ──────────────────────────

	public static function ajax_fix_og_image(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$url = self::resolve_share_image( $post_id );
		if ( '' === $url ) {
			// No image to point at — the user must supply one. Signalled distinctly
			// (reason=no_image) so the UI shows actionable guidance, not a generic error.
			wp_send_json_error( [ 'reason' => 'no_image' ] );
		}

		if ( AtlioSEO_Fix_Applier::apply( $post_id, 'og_image', [ 'og_image' => $url ] ) ) {
			wp_send_json_success( [ 'og_image' => $url ] );
		}
		wp_send_json_error( [ 'reason' => 'apply_failed' ] );
	}

	/**
	 * Resolve the share image for og:image: the post's Featured Image first, then
	 * the workspace-level default share image (Settings). Empty string if neither.
	 *
	 * @param int $post_id Post ID.
	 * @return string Image URL, or '' if none available.
	 */
	private static function resolve_share_image( int $post_id ): string {
		$thumb = get_the_post_thumbnail_url( $post_id, 'full' );
		if ( is_string( $thumb ) && '' !== $thumb ) {
			return $thumb;
		}
		return (string) get_option( 'atlio_seo_default_share_image', '' );
	}
}
