<?php
/**
 * Bulk Meta Editor for Atlio SEO.
 *
 * Adds an "Atlio SEO > Bulk Meta" submenu page.
 * Lists published posts/pages, allows inline editing of focus keyword,
 * meta title, and meta description. Saves via AJAX. Also offers
 * per-row and bulk AI generation of meta title and description.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Meta_Editor {

	private static string $page_slug    = 'atlio-seo-bulk-meta';
	private static string $nonce_action = 'atlio_seo_bulk_meta';

	public static function init(): void {
		add_action( 'admin_menu',                        [ __CLASS__, 'register_menu'   ] );
		add_action( 'wp_ajax_atlio_save_meta',           [ __CLASS__, 'ajax_save_meta'  ] );
		add_action( 'wp_ajax_atlio_gen_meta',            [ __CLASS__, 'ajax_gen_meta'   ] );
		add_action( 'admin_enqueue_scripts',             [ __CLASS__, 'enqueue_assets'  ] );
	}

	/**
	 * The hook add_submenu_page() actually returned. Empty until register_menu().
	 *
	 * @var string
	 */
	private static $page_hook = '';

	/**
	 * Screen hook suffix for the Bulk Meta page.
	 *
	 * NEVER hardcode this — WordPress derives it from the parent MENU TITLE, not
	 * the parent slug. See AtlioSEO_Admin::submenu_hook_for().
	 */
	public static function page_hook(): string {
		if ( '' !== self::$page_hook ) {
			return self::$page_hook;
		}
		return class_exists( 'AtlioSEO_Admin' ) && method_exists( 'AtlioSEO_Admin', 'submenu_hook_for' )
			? AtlioSEO_Admin::submenu_hook_for( self::$page_slug )
			: 'atlio-seo_page_' . self::$page_slug;
	}

	/**
	 * Record the hook add_submenu_page() actually returned.
	 *
	 * @param string $hook Screen hook suffix.
	 */
	public static function set_page_hook( string $hook ): void {
		self::$page_hook = $hook;
	}

	/**
	 * Enqueue everything the Bulk Meta page needs, on that page only.
	 *
	 * Since wordpress.org review round 1 (2026-08-24, item 2) this includes the
	 * screen's own controller, which used to be a ~220-line inline <script> at
	 * the foot of render_page(). The nonce, the ajax URL and every user-facing
	 * string it interpolated now travel via wp_localize_script.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( self::page_hook() !== $hook ) {
			return;
		}

		// admin.css, not just the SERP preview bundle (spec-009 N1). This screen
		// DID register an enqueue callback, so the spec-008 "screen with no
		// callback" framing never flagged it — but the callback only loaded
		// assets/css/serp-preview.css, which defines neither .atlio-card nor
		// .atlio-table-scroll. The bulk-meta table below is a five-column
		// .widefat, so without admin.css its scroll wrapper is inert markup and
		// the screen overflows exactly like the other two did. Registering a
		// callback is not the property that matters; LOADING admin.css is, and
		// that is what AdminScreenAssetSweepTest now asserts.
		wp_enqueue_style(
			'atlio-seo-admin',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/admin.css',
			[],
			ATLIO_SEO_VERSION
		);

		AtlioSEO_Serp_Preview::enqueue();

		wp_enqueue_script(
			'atlio-seo-bulk-meta',
			ATLIO_SEO_PLUGIN_URL . 'assets/js/bulk-meta.js',
			[ 'jquery' ],
			ATLIO_SEO_VERSION,
			true
		);

		wp_localize_script(
			'atlio-seo-bulk-meta',
			'AtlioSEOBulkMeta',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::$nonce_action ),
				'i18n'    => [
					'save'              => __( 'Save', 'searchchamp-seo' ),
					'saved'             => __( 'Saved', 'searchchamp-seo' ),
					'saving'            => __( 'Saving…', 'searchchamp-seo' ),
					'generating'        => __( 'Generating…', 'searchchamp-seo' ),
					'complete'          => __( 'Complete', 'searchchamp-seo' ),
					'partial'           => __( 'Partial', 'searchchamp-seo' ),
					'missing'           => __( 'Missing', 'searchchamp-seo' ),
					'error'             => __( 'Error', 'searchchamp-seo' ),
					'genFailed'         => __( 'Gen. failed', 'searchchamp-seo' ),
					'generateSelected'  => __( 'Generate Selected', 'searchchamp-seo' ),
					'ai'                => __( 'AI', 'searchchamp-seo' ),
				],
			]
		);
	}

	/**
	 * Locale-independent status enum for a 0–3 completeness score. Pure.
	 * Replaces the old, fragile compare against the translated "Complete" string.
	 *
	 * @param int $score 0..3
	 * @return string 'complete'|'partial'|'empty'
	 */
	public static function status_enum( int $score ): string {
		if ( $score >= 3 ) {
			return 'complete';
		}
		return $score > 0 ? 'partial' : 'empty';
	}

	/**
	 * Presentation tuple (enum + translated label + colour) for a score. The enum
	 * is the machine-readable key the JS filters on; the label is display-only.
	 *
	 * @param int $score 0..3
	 * @return array{status:string,label:string,color:string}
	 */
	public static function status_meta( int $score ): array {
		$status = self::status_enum( $score );
		$map    = [
			'complete' => [ __( 'Complete', 'searchchamp-seo' ), '#22c55e' ],
			'partial'  => [ __( 'Partial', 'searchchamp-seo' ), '#f59e0b' ],
			'empty'    => [ __( 'Missing', 'searchchamp-seo' ), '#ef4444' ],
		];
		return [
			'status' => $status,
			'label'  => $map[ $status ][0],
			'color'  => $map[ $status ][1],
		];
	}

	/**
	 * Build the WP_Query arguments for the Bulk Meta listing. No WP_Query, no
	 * output — so the authorization-relevant shape can be asserted directly in the
	 * unit tier (there is no WP_Query stub, and a faithful one would be a large
	 * surface whose fidelity nothing checks; see
	 * decisions/011-bulk-meta-perm-and-row-filter.md).
	 *
	 * NOT PURE since spec-012: it consults the CURRENT USER's `edit_others_posts`
	 * capability (see the author constraint below). That is deliberate and is what
	 * makes the constraint assertable on real values through the object-aware
	 * current_user_can() harness. (This docblock said "PURE — no globals" through
	 * 0.9.5; it was corrected rather than left to lie.)
	 *
	 * SECURITY — `'perm' => 'readable'` (spec-011 A1). Without it, core's
	 * status/ownership filter never engages and this screen — the ONLY one below
	 * `manage_options` — listed every draft, pending, private and scheduled post
	 * on the site to any Contributor.
	 *
	 * `perm` is DEFENCE IN DEPTH, not the whole fix: a `draft` owned by another
	 * user is not a "private" status, so `perm` alone does not exclude it from a
	 * caller holding `edit_posts`. The load-bearing half is the per-row
	 * user_can_edit_row() check applied to the results. Both must stay.
	 *
	 * @param array<string>       $post_types  Post types to query.
	 * @param string|array<string> $post_status Status or statuses.
	 * @param int                 $per_page    Page size.
	 * @param int                 $paged       1-based page number.
	 * @param array               $meta_query  Meta query (may be empty).
	 * @param string              $search      Search term ('' = none).
	 * @return array WP_Query arguments.
	 */
	public static function build_query_args(
		array $post_types,
		$post_status,
		int $per_page,
		int $paged,
		array $meta_query = [],
		string $search = ''
	): array {
		$args = [
			'post_type'      => $post_types,
			'post_status'    => $post_status,
			// Engage core's status/ownership filter. See the docblock above.
			'perm'           => 'readable',
			'posts_per_page' => $per_page,
			'paged'          => $paged,
			'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'modified',
			'order'          => 'DESC',
		];
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		// SECURITY — pre-query author constraint (spec-012 F2).
		//
		// The per-row user_can_edit_row() filter below runs at RENDER, so three
		// signals still derived from the UNFILTERED result set: the response
		// length, `max_num_pages`, and the item count. Measured live on v0.9.5 as
		// a Contributor: `?s=` matching 0 / 1 / 7 embargoed admin drafts returned
		// 85588 / 85597 / 85633 bytes — monotonic in the unfiltered match count,
		// i.e. an ARBITRARY-KEYWORD EXISTENCE/COUNT ORACLE over embargoed titles.
		// (Row content never leaked; 0 rows rendered in all three cases.)
		//
		// spec-011 deferred this on the stated grounds that a pre-query fix "would
		// require an author constraint that changes admin/editor semantics". THAT
		// WAS WRONG. `edit_others_posts` is granted by core to `administrator` and
		// `editor`, and to neither `author` nor `contributor` — so this constraint
		// is a NO-OP for exactly the roles that rationale was protecting. See the
		// dated correction in decisions/011-bulk-meta-perm-and-row-filter.md.
		//
		// This is the THIRD of three layers, not a replacement for either other:
		//   - author (here)        closes the length/pager/count oracle
		//   - perm => 'readable'   closes private/protected statuses
		//   - user_can_edit_row()  closes another user's DRAFT — not a private
		//                          status, so `perm` alone lets it through
		// Deleting any one re-opens something the other two do not cover.
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author'] = get_current_user_id();
		}

		return $args;
	}

	/**
	 * May the CURRENT user edit this specific post? (spec-011 A1.)
	 *
	 * The screen's menu capability is `edit_posts`, which is a ROLE-level claim
	 * ("may edit posts in general"). Deciding which posts to SHOW requires a
	 * PER-OBJECT claim, which is this. A Contributor holds `edit_posts` but cannot
	 * `edit_post` another author's draft — that gap is the entire defect.
	 *
	 * @param int $post_id Post to test.
	 * @return bool True when the current user may edit that post.
	 */
	public static function user_can_edit_row( int $post_id ): bool {
		return $post_id > 0 && current_user_can( 'edit_post', $post_id );
	}

	public static function register_menu(): void {
		$hook = add_submenu_page(
			'atlio-seo',
			__( 'Bulk Meta Editor', 'searchchamp-seo' ),
			__( 'Bulk Meta', 'searchchamp-seo' ),
			'edit_posts',
			self::$page_slug,
			[ __CLASS__, 'render_page' ]
		);
		if ( is_string( $hook ) && '' !== $hook ) {
			self::set_page_hook( $hook );
		}
	}

	// ── Page render ────────────────────────────────────────────────────────

	public static function render_page(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$post_types = apply_filters( 'atlio_seo_bulk_meta_post_types', [ 'post', 'page' ] );
		$filter     = sanitize_key( $_GET['filter'] ?? 'all' ); // phpcs:ignore WordPress.Security.NonceVerification
		$paged      = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$per_page   = 30;

		// Search + post-type filter + include-drafts (all GET, read-only list).
		$search         = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$ptype_filter   = sanitize_key( $_GET['ptype'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$include_drafts = ! empty( $_GET['include_drafts'] ); // phpcs:ignore WordPress.Security.NonceVerification

		// Constrain the type filter to the allowed set; empty = all types.
		$query_post_types = ( '' !== $ptype_filter && in_array( $ptype_filter, $post_types, true ) )
			? [ $ptype_filter ]
			: $post_types;

		// Include drafts/pending/private/scheduled when the box is ticked, else
		// published only (the historical default).
		$post_status = $include_drafts
			? [ 'publish', 'draft', 'pending', 'private', 'future' ]
			: 'publish';

		// Coexist with the active host SEO plugin: read + write ITS keys so the
		// list reflects (and edits change) what actually renders on the page.
		$plugin    = AtlioSEO_SEO_Host::detect();
		$title_key = AtlioSEO_SEO_Host::key_for( $plugin, 'title' );
		$desc_key  = AtlioSEO_SEO_Host::key_for( $plugin, 'description' );

		$meta_query = [];
		if ( 'missing' === $filter ) {
			// Key the "Missing meta" filter off the HOST plugin's real title/desc
			// keys, so a Yoast/Rank Math-migrated site isn't reported as all-missing.
			$meta_query = [
				'relation' => 'OR',
				[
					'key'     => $title_key,
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => $title_key,
					'value'   => '',
					'compare' => '=',
				],
				[
					'key'     => $desc_key,
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => $desc_key,
					'value'   => '',
					'compare' => '=',
				],
			];
		}

		$query_args = self::build_query_args(
			$query_post_types,
			$post_status,
			$per_page,
			$paged,
			$meta_query,
			$search
		);
		$query = new WP_Query( $query_args );

		// Only a boolean "is a key configured?" is needed here — the raw key is
		// NEVER sent to the browser; AI generation runs server-side (atlio_gen_meta).
		$api_key = get_option( 'atlio_seo_api_key', '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Bulk Meta Editor', 'searchchamp-seo' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Edit SEO meta for your posts and pages. Edit a row, then click Save on that row to store your changes.', 'searchchamp-seo' ); ?></p>

			<?php $coexist_notice = AtlioSEO_SEO_Host::coexistence_notice( $plugin ); ?>
			<?php if ( '' !== $coexist_notice ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html( $coexist_notice ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! $api_key ) : ?>
				<div class="notice notice-warning"><p>
					<?php
					printf(
						/* translators: %s: link to settings */
						esc_html__( 'No API key configured — AI generation unavailable. %s', 'searchchamp-seo' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=atlio-seo' ) ) . '">' . esc_html__( 'Add API key', 'searchchamp-seo' ) . '</a>'
					);
					?>
				</p></div>
			<?php endif; ?>

			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( add_query_arg( [ 'page' => self::$page_slug, 'filter' => 'all' ], admin_url( 'admin.php' ) ) ); ?>" <?php echo 'all' === $filter ? 'class="current"' : ''; ?>><?php esc_html_e( 'All', 'searchchamp-seo' ); ?></a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( [ 'page' => self::$page_slug, 'filter' => 'missing' ], admin_url( 'admin.php' ) ) ); ?>" <?php echo 'missing' === $filter ? 'class="current"' : ''; ?>><?php esc_html_e( 'Missing meta', 'searchchamp-seo' ); ?></a></li>
			</ul>

			<form method="get" class="atlio-bulk-filters" style="margin:8px 0;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::$page_slug ); ?>" />
				<input type="hidden" name="filter" value="<?php echo esc_attr( $filter ); ?>" />
				<label class="screen-reader-text" for="atlio-bulk-search"><?php esc_html_e( 'Search posts', 'searchchamp-seo' ); ?></label>
				<input type="search" id="atlio-bulk-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search posts…', 'searchchamp-seo' ); ?>" data-testid="atlio-bulk-search" />
				<label class="screen-reader-text" for="atlio-bulk-ptype"><?php esc_html_e( 'Post type', 'searchchamp-seo' ); ?></label>
				<select id="atlio-bulk-ptype" name="ptype" data-testid="atlio-bulk-ptype">
					<option value=""><?php esc_html_e( 'All types', 'searchchamp-seo' ); ?></option>
					<?php foreach ( $post_types as $pt ) : ?>
						<option value="<?php echo esc_attr( $pt ); ?>" <?php echo $pt === $ptype_filter ? 'selected' : ''; ?>><?php echo esc_html( $pt ); ?></option>
					<?php endforeach; ?>
				</select>
				<label style="display:flex;gap:4px;align-items:center;">
					<input type="checkbox" name="include_drafts" value="1" <?php echo $include_drafts ? 'checked' : ''; ?> data-testid="atlio-bulk-include-drafts" />
					<?php esc_html_e( 'Include drafts & private', 'searchchamp-seo' ); ?>
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'searchchamp-seo' ); ?></button>
			</form>

			<?php if ( $api_key ) : ?>
			<div id="atlio-bulk-toolbar" style="margin:8px 0;display:flex;gap:8px;align-items:center;">
				<button type="button" id="atlio-gen-all-btn" class="button button-primary">
					<?php esc_html_e( 'Generate All AI', 'searchchamp-seo' ); ?>
				</button>
				<button type="button" id="atlio-gen-selected-btn" class="button" style="display:none;">
					<?php esc_html_e( 'Generate Selected', 'searchchamp-seo' ); ?>
				</button>
				<span id="atlio-bulk-progress" style="font-size:12px;color:#888;"></span>
			</div>
			<?php endif; ?>

			<div class="atlio-table-scroll">
			<table class="wp-list-table widefat fixed striped" id="atlio-bulk-meta-table">
				<thead>
					<tr>
						<?php if ( $api_key ) : ?>
						<th style="width:3%;text-align:center;">
							<input type="checkbox" id="atlio-select-all" title="<?php esc_attr_e( 'Select all', 'searchchamp-seo' ); ?>" />
						</th>
						<?php endif; ?>
						<th style="width:20%"><?php esc_html_e( 'Post', 'searchchamp-seo' ); ?></th>
						<th style="width:12%"><?php esc_html_e( 'Keyword', 'searchchamp-seo' ); ?></th>
						<th style="width:25%"><?php esc_html_e( 'Meta Title', 'searchchamp-seo' ); ?></th>
						<th><?php esc_html_e( 'Meta Description', 'searchchamp-seo' ); ?></th>
						<th style="width:8%"><?php esc_html_e( 'Status', 'searchchamp-seo' ); ?></th>
						<?php if ( $api_key ) : ?>
						<th style="width:8%"><?php esc_html_e( 'Actions', 'searchchamp-seo' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
				<?php $rendered_rows = 0; ?>
				<?php if ( $query->have_posts() ) : ?>
					<?php while ( $query->have_posts() ) : $query->the_post(); ?>
						<?php
						$post_id  = get_the_ID();

						// SECURITY (spec-011 A1) — the load-bearing authorization
						// check. The menu capability `edit_posts` is a ROLE-level
						// claim; deciding which rows to DISCLOSE needs a per-object
						// one. Skip BEFORE any meta is read, so a post the caller
						// may not edit never reaches the markup at all.
						//
						// Do not "simplify" this away because build_query_args()
						// already sets perm => readable: a draft owned by another
						// user is not a "private" status, so perm does not exclude
						// it for a caller holding edit_posts. Removing this line
						// re-opens the disclosure — AdminScreenCapabilityContractTest
						// plants exactly that and must go red.
						if ( ! self::user_can_edit_row( (int) $post_id ) ) {
							continue;
						}
						++$rendered_rows;

						// Effective values from the active host plugin's keys (fallback
						// to _atlio_seo_* when no host) so pills/inputs reflect reality.
						$keyword   = AtlioSEO_SEO_Host::read( $post_id, $plugin, 'focus_keyword' );
						$seo_title = AtlioSEO_SEO_Host::read( $post_id, $plugin, 'title' );
						$seo_desc  = AtlioSEO_SEO_Host::read( $post_id, $plugin, 'description' );

						$has_kw    = '' !== $keyword;
						$has_title = '' !== $seo_title;
						$has_desc  = '' !== $seo_desc;
						$score     = (int) $has_kw + (int) $has_title + (int) $has_desc;
						// Status expressed as a locale-independent ENUM (data-status),
						// so the JS never string-compares the translated label.
						$status_info  = self::status_meta( $score );
						$status_enum  = $status_info['status'];
						$status_color = $status_info['color'];
						$status_label = $status_info['label'];
						?>
						<tr data-post-id="<?php echo esc_attr( (string) $post_id ); ?>">
							<?php if ( $api_key ) : ?>
							<td style="text-align:center;">
								<input type="checkbox" class="atlio-row-check" />
							</td>
							<?php endif; ?>
							<td>
								<strong><a href="<?php echo esc_url( (string) get_edit_post_link( $post_id ) ); ?>"><?php echo esc_html( get_the_title() ); ?></a></strong>
								<br><span style="color:#888;font-size:11px;"><?php echo esc_html( get_post_type() ); ?></span>
							</td>
							<td>
								<div style="display:flex;gap:4px;align-items:center;">
									<input
										type="text"
										class="atlio-meta-input atlio-keyword"
										value="<?php echo esc_attr( $keyword ); ?>"
										placeholder="<?php esc_attr_e( 'focus keyword', 'searchchamp-seo' ); ?>"
										style="flex:1;min-width:0;"
									/>
									<?php if ( $api_key ) : ?>
									<button type="button" class="button button-small atlio-gen-field-btn" data-field="keyword" title="<?php esc_attr_e( 'Generate keyword with AI', 'searchchamp-seo' ); ?>" style="padding:2px 5px;font-size:12px;">✨</button>
									<?php endif; ?>
								</div>
							</td>
							<td>
								<div style="display:flex;gap:4px;align-items:center;">
									<div style="flex:1;min-width:0;">
										<input
											type="text"
											class="atlio-meta-input atlio-title"
											value="<?php echo esc_attr( $seo_title ); ?>"
											placeholder="<?php esc_attr_e( '50-60 chars', 'searchchamp-seo' ); ?>"
											maxlength="60"
											style="width:100%"
										/>
										<span class="atlio-char-hint" style="font-size:10px;color:#888;"><?php echo esc_html( (string) mb_strlen( $seo_title ) ); ?>/60</span>
									</div>
									<?php if ( $api_key ) : ?>
									<button type="button" class="button button-small atlio-gen-field-btn" data-field="title" title="<?php esc_attr_e( 'Generate meta title with AI', 'searchchamp-seo' ); ?>" style="padding:2px 5px;font-size:12px;align-self:flex-start;">✨</button>
									<?php endif; ?>
								</div>
							</td>
							<td>
								<div style="display:flex;gap:4px;align-items:flex-start;">
									<div style="flex:1;min-width:0;">
										<textarea
											class="atlio-meta-input atlio-desc"
											rows="2"
											placeholder="<?php esc_attr_e( '150-160 chars', 'searchchamp-seo' ); ?>"
											maxlength="160"
											style="width:100%"
										><?php echo esc_textarea( $seo_desc ); ?></textarea>
										<span class="atlio-char-hint" style="font-size:10px;color:#888;"><?php echo esc_html( (string) mb_strlen( $seo_desc ) ); ?>/160</span>
									</div>
									<?php if ( $api_key ) : ?>
									<button type="button" class="button button-small atlio-gen-field-btn" data-field="desc" title="<?php esc_attr_e( 'Generate meta description with AI', 'searchchamp-seo' ); ?>" style="padding:2px 5px;font-size:12px;">✨</button>
									<?php endif; ?>
								</div>
							</td>
							<td style="text-align:center;">
								<span class="atlio-status" data-status="<?php echo esc_attr( $status_enum ); ?>" style="font-size:11px;font-weight:600;color:<?php echo esc_attr( $status_color ); ?>;"><?php echo esc_html( $status_label ); ?></span>
								<br>
								<button type="button" class="button-link atlio-serp-toggle" data-atlio-serp-toggle="#atlio-serp-row-<?php echo esc_attr( (string) $post_id ); ?>" aria-expanded="false" style="font-size:11px;"><?php esc_html_e( 'Preview', 'searchchamp-seo' ); ?></button>
							</td>
							<?php if ( $api_key ) : ?>
							<td style="text-align:center;white-space:nowrap;">
								<button
									type="button"
									class="button button-small atlio-save-btn"
									disabled
									title="<?php esc_attr_e( 'Save changes', 'searchchamp-seo' ); ?>"
									style="margin-bottom:3px;"
								><?php esc_html_e( 'Save', 'searchchamp-seo' ); ?></button>
								<br>
								<button
									type="button"
									class="button button-small atlio-gen-btn"
									data-post-title="<?php echo esc_attr( get_the_title() ); ?>"
									title="<?php esc_attr_e( 'Generate all empty fields with AI', 'searchchamp-seo' ); ?>"
								>&#10024; <?php esc_html_e( 'AI', 'searchchamp-seo' ); ?></button>
							</td>
							<?php endif; ?>
						</tr>
						<tr id="atlio-serp-row-<?php echo esc_attr( (string) $post_id ); ?>" class="atlio-serp-preview-row" hidden>
							<td colspan="<?php echo $api_key ? 7 : 5; ?>">
								<?php
								// Live SERP snippet preview bound to THIS row's title/desc
								// inputs (resolved via the data-post-id scope selector).
								AtlioSEO_Serp_Preview::render(
									(int) $post_id,
									[
										'title_input'    => '.atlio-title',
										'desc_input'     => '.atlio-desc',
										'scope_selector' => 'tr[data-post-id="' . (int) $post_id . '"]',
									]
								);
								?>
							</td>
						</tr>
					<?php endwhile; wp_reset_postdata(); ?>
				<?php endif; ?>
				<?php if ( 0 === $rendered_rows ) : ?>
					<?php
					// Keyed off rows ACTUALLY RENDERED, not off have_posts(): after the
					// per-row authorization filter a non-empty result set can still
					// render nothing, and an empty <tbody> would look like a broken
					// screen rather than an empty one.
					?>
					<tr><td colspan="<?php echo $api_key ? 7 : 5; ?>" style="text-align:center;padding:20px;"><?php esc_html_e( 'No posts found.', 'searchchamp-seo' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			</div>

			<?php self::render_pagination( $query->max_num_pages, $paged ); ?>
		</div>

		<?php
	}

	private static function render_pagination( int $total_pages, int $current ): void {
		if ( $total_pages <= 1 ) {
			return;
		}
		$links = paginate_links( [
			'base'      => add_query_arg( 'paged', '%#%' ),
			'format'    => '',
			'current'   => $current,
			'total'     => $total_pages,
			'prev_text' => '&laquo;',
			'next_text' => '&raquo;',
		] );
		if ( $links ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
	}

	// ── AJAX: save meta ────────────────────────────────────────────────────

	public static function ajax_save_meta(): void {
		check_ajax_referer( self::$nonce_action, 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$keyword = sanitize_text_field( wp_unslash( $_POST['keyword'] ?? '' ) );
		$title   = sanitize_text_field( wp_unslash( $_POST['title']   ?? '' ) );
		$desc    = sanitize_text_field( wp_unslash( $_POST['desc']    ?? '' ) );

		self::save_post_meta( $post_id, $keyword, $title, $desc );

		wp_send_json_success();
	}

	// ── AJAX: AI generate ──────────────────────────────────────────────────

	public static function ajax_gen_meta(): void {
		check_ajax_referer( self::$nonce_action, 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$api_key = get_option( 'atlio_seo_api_key', '' );
		if ( ! $api_key ) {
			wp_send_json_error( 'No API key' );
		}

		$post_title = sanitize_text_field( wp_unslash( $_POST['title']   ?? '' ) );
		$keyword    = sanitize_text_field( wp_unslash( $_POST['keyword'] ?? '' ) );

		$client = new AtlioSEO_API_Client();
		$result = $client->request(
			'POST',
			'/v1/wp/content/ai-meta',
			self::gen_request_payload( $post_id, $post_title, $keyword )
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		$focus_kw   = sanitize_text_field( $result['focus_keyword']   ?? '' );
		$meta_title = sanitize_text_field( $result['meta_title']       ?? '' );
		$meta_desc  = sanitize_text_field( $result['meta_description'] ?? '' );

		// Auto-save generated values — only fill fields that are empty in the
		// EFFECTIVE (host-aware) store, writing to the host plugin's keys.
		$plugin = AtlioSEO_SEO_Host::detect();
		if ( $focus_kw && '' === AtlioSEO_SEO_Host::read( $post_id, $plugin, 'focus_keyword' ) ) {
			AtlioSEO_SEO_Host::write( $post_id, $plugin, 'focus_keyword', $focus_kw );
		}
		if ( $meta_title && '' === AtlioSEO_SEO_Host::read( $post_id, $plugin, 'title' ) ) {
			AtlioSEO_SEO_Host::write( $post_id, $plugin, 'title', $meta_title );
		}
		if ( $meta_desc && '' === AtlioSEO_SEO_Host::read( $post_id, $plugin, 'description' ) ) {
			AtlioSEO_SEO_Host::write( $post_id, $plugin, 'description', $meta_desc );
		}

		wp_send_json_success( [
			'focus_keyword'    => $focus_kw,
			'meta_title'       => $meta_title,
			'meta_description' => $meta_desc,
		] );
	}

	// ── Helpers ────────────────────────────────────────────────────────────

	/**
	 * Build the AI-meta request body. Feeds the post CONTENT (as a stripped,
	 * bounded excerpt) in addition to the title + focus keyword, so generation is
	 * grounded in the actual body — not just the headline. Pure/host-aware.
	 *
	 * @param int    $post_id    Post ID (source of the content excerpt).
	 * @param string $post_title Post/headline title.
	 * @param string $keyword    Focus keyword.
	 * @return array{title:string,keyword:string,excerpt:string,project_id:string}
	 */
	public static function gen_request_payload( int $post_id, string $post_title, string $keyword ): array {
		$post    = get_post( $post_id );
		$content = $post ? (string) ( $post->post_content ?? '' ) : '';
		$excerpt = trim( wp_strip_all_tags( $content ) );
		if ( mb_strlen( $excerpt ) > 600 ) {
			$excerpt = rtrim( mb_substr( $excerpt, 0, 600 ) );
		}
		return [
			'title'      => $post_title,
			'keyword'    => $keyword,
			'excerpt'    => $excerpt,
			'project_id' => (string) get_option( 'atlio_seo_default_project_id', '' ),
		];
	}

	private static function save_post_meta( int $post_id, string $keyword, string $title, string $desc ): void {
		// Write to the active host plugin's keys (so the edit renders) + the
		// _atlio_seo_* mirror; never the other competitor families.
		$plugin = AtlioSEO_SEO_Host::detect();
		AtlioSEO_SEO_Host::write( $post_id, $plugin, 'focus_keyword', $keyword );
		AtlioSEO_SEO_Host::write( $post_id, $plugin, 'title', $title );
		AtlioSEO_SEO_Host::write( $post_id, $plugin, 'description', $desc );
	}
}
