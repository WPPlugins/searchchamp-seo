<?php
/**
 * Atlio SEO — Posts list (edit.php) integration.
 *
 * Adds exactly ONE lean "Atlio" column to the posts/pages list tables showing
 * each post's meta-completeness (a 0–3 score over focus keyword / meta title /
 * meta description), a "Fix with Atlio" row action that jumps to the editor, and
 * a bulk action that generates + applies AI meta for the selected posts.
 *
 * Every effective-value read is host-plugin aware (AtlioSEO_SEO_Host::read), so
 * a Yoast / Rank Math / AIOSEO / SEOPress site is scored on what actually
 * renders — never on the empty `_atlio_seo_*` keys.
 *
 * ch07: the column badge is markup + CSS classes only (styled by the enqueued
 * assets/css/posts-list.css) — no inline <script>/<style>.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Posts_List {

	private const COLUMN   = 'atlio_seo';
	private const BULK_GEN = 'atlio_generate_meta';
	private const NONCE    = 'atlio_seo_posts_list';

	/**
	 * Hard cap on how many posts a single synchronous bulk-generate request will
	 * process. Each selected post makes ONE blocking remote AI call; a full page /
	 * "Select All" of hundreds would run N sequential remote calls in one PHP
	 * request (PHP timeout, partial application, and uncontrolled credit spend).
	 * Anything beyond the cap is left unprocessed and surfaced in the admin notice
	 * so the operator can re-run a bounded batch with visible cost. (REV1-12)
	 */
	private const MAX_BULK = 10;

	/**
	 * Post types the column attaches to. Filterable so custom types can opt in.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		return apply_filters( 'atlio_seo_posts_list_post_types', [ 'post', 'page' ] );
	}

	public static function init(): void {
		foreach ( self::post_types() as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", [ __CLASS__, 'register_columns' ] );
			add_action( "manage_{$pt}_posts_custom_column", [ __CLASS__, 'render_column' ], 10, 2 );
			add_filter( "manage_edit-{$pt}_sortable_columns", [ __CLASS__, 'sortable_columns' ] );
			add_filter( "bulk_actions-edit-{$pt}", [ __CLASS__, 'register_bulk_actions' ] );
			add_filter( "handle_bulk_actions-edit-{$pt}", [ __CLASS__, 'handle_bulk_action' ], 10, 3 );
		}
		add_filter( 'post_row_actions', [ __CLASS__, 'row_actions' ], 10, 2 );
		add_filter( 'page_row_actions', [ __CLASS__, 'row_actions' ], 10, 2 );
		add_action( 'pre_get_posts', [ __CLASS__, 'maybe_sort_query' ] );
		add_action( 'admin_notices', [ __CLASS__, 'admin_notice' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	// ── Column registration + render ────────────────────────────────────────

	/**
	 * Insert the single Atlio column immediately after the title column.
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public static function register_columns( array $columns ): array {
		$out = [];
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out[ self::COLUMN ] = __( 'SearchChamp SEO', 'searchchamp-seo' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'SearchChamp SEO', 'searchchamp-seo' );
		}
		return $out;
	}

	/**
	 * Mark the Atlio column sortable.
	 *
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public static function sortable_columns( array $columns ): array {
		$columns[ self::COLUMN ] = self::COLUMN;
		return $columns;
	}

	/**
	 * Echo the completeness badge for the Atlio column.
	 *
	 * @param string $column  Column id.
	 * @param int    $post_id Post ID.
	 */
	public static function render_column( string $column, int $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		echo self::badge_html( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html internally.
	}

	// ── Scoring (host-aware) ────────────────────────────────────────────────

	/**
	 * 0–3 meta-completeness score: focus keyword + meta title + meta description,
	 * counted from the EFFECTIVE (host-plugin aware) values.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $plugin  Pre-detected host slug; null → detect.
	 * @return int 0..3
	 */
	public static function score( int $post_id, ?string $plugin = null ): int {
		$plugin = null === $plugin ? AtlioSEO_SEO_Host::detect() : $plugin;
		$kw     = '' !== AtlioSEO_SEO_Host::read( $post_id, $plugin, 'focus_keyword' );
		$title  = '' !== AtlioSEO_SEO_Host::read( $post_id, $plugin, 'title' );
		$desc   = '' !== AtlioSEO_SEO_Host::read( $post_id, $plugin, 'description' );
		return (int) $kw + (int) $title + (int) $desc;
	}

	/**
	 * Locale-independent status enum for a score. Pure.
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
	 * Build the escaped badge markup (score pill + status word). CSS-class styled.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $plugin  Pre-detected host slug; null → detect.
	 * @return string
	 */
	public static function badge_html( int $post_id, ?string $plugin = null ): string {
		$score  = self::score( $post_id, $plugin );
		$status = self::status_enum( $score );
		$labels = [
			'complete' => __( 'Complete', 'searchchamp-seo' ),
			'partial'  => __( 'Partial', 'searchchamp-seo' ),
			'empty'    => __( 'Missing', 'searchchamp-seo' ),
		];
		return sprintf(
			'<span class="atlio-seo-score atlio-seo-score--%1$s" data-status="%1$s" data-score="%2$d"><span class="atlio-seo-score__num">%2$d/3</span> <span class="atlio-seo-score__label">%3$s</span></span>',
			esc_attr( $status ),
			(int) $score,
			esc_html( $labels[ $status ] )
		);
	}

	// ── Row action: "Fix with Atlio" ────────────────────────────────────────

	/**
	 * Add a "Fix with Atlio" row action linking to the editor (where the Atlio
	 * meta box / Gutenberg sidebar lives).
	 *
	 * @param array<string,string> $actions Existing row actions.
	 * @param object               $post    WP_Post (or seeded stub with ->ID/->post_type).
	 * @return array<string,string>
	 */
	public static function row_actions( array $actions, $post ): array {
		$post_id   = (int) ( is_object( $post ) ? ( $post->ID ?? 0 ) : $post );
		$post_type = is_object( $post ) ? ( $post->post_type ?? 'post' ) : 'post';
		if ( ! in_array( $post_type, self::post_types(), true ) ) {
			return $actions;
		}
		$url = get_edit_post_link( $post_id );
		if ( $url ) {
			$actions[ self::COLUMN ] = sprintf(
				'<a href="%s" class="atlio-seo-fix-link">%s</a>',
				esc_url( $url . '#atlio-seo-meta' ),
				esc_html__( 'Fix with SearchChamp', 'searchchamp-seo' )
			);
		}
		return $actions;
	}

	// ── Bulk action: generate meta for selected posts ───────────────────────

	/**
	 * Register the bulk action.
	 *
	 * @param array<string,string> $actions
	 * @return array<string,string>
	 */
	public static function register_bulk_actions( array $actions ): array {
		$actions[ self::BULK_GEN ] = __( 'Generate SEO meta with SearchChamp', 'searchchamp-seo' );
		return $actions;
	}

	/**
	 * Handle the bulk generate action: generate + apply meta for each selected
	 * post (only filling EMPTY effective fields), then redirect with a count.
	 *
	 * @param string $redirect_to Base redirect URL.
	 * @param string $action      The bulk action id.
	 * @param int[]  $post_ids    Selected post IDs.
	 * @return string Redirect URL with a result query arg.
	 */
	public static function handle_bulk_action( string $redirect_to, string $action, array $post_ids ): string {
		if ( self::BULK_GEN !== $action ) {
			return $redirect_to;
		}

		// Bound the synchronous batch: process at most MAX_BULK posts inline, leaving
		// the remainder unprocessed (reported to the operator) so a "Select All" can
		// never fan out into hundreds of blocking remote AI calls in one request.
		$capped = 0;
		if ( count( $post_ids ) > self::MAX_BULK ) {
			$capped   = count( $post_ids ) - self::MAX_BULK;
			$post_ids = array_slice( $post_ids, 0, self::MAX_BULK );
		}

		$updated = 0;
		$failed  = 0;
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				$failed++;
				continue;
			}
			$data = self::generate_meta_for_post( $post_id );
			if ( is_wp_error( $data ) ) {
				$failed++;
				continue;
			}
			if ( self::apply_generated_meta( $post_id, $data ) ) {
				$updated++;
			}
		}

		return add_query_arg(
			[
				'atlio_bulk_updated' => $updated,
				'atlio_bulk_failed'  => $failed,
				'atlio_bulk_capped'  => $capped,
			],
			$redirect_to
		);
	}

	/**
	 * Build the AI-meta request payload for a post — title + focus keyword +
	 * an excerpt of the post CONTENT (not just the title). Pure/host-aware.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $plugin  Pre-detected host slug; null → detect.
	 * @return array{title:string,keyword:string,excerpt:string,project_id:string}
	 */
	public static function bulk_payload( int $post_id, ?string $plugin = null ): array {
		$plugin  = null === $plugin ? AtlioSEO_SEO_Host::detect() : $plugin;
		$post    = get_post( $post_id );
		$title   = $post ? (string) ( $post->post_title ?? '' ) : '';
		$content = $post ? (string) ( $post->post_content ?? '' ) : '';
		$excerpt = trim( wp_strip_all_tags( $content ) );
		if ( mb_strlen( $excerpt ) > 600 ) {
			$excerpt = rtrim( mb_substr( $excerpt, 0, 600 ) );
		}
		return [
			'title'      => $title,
			'keyword'    => AtlioSEO_SEO_Host::read( $post_id, $plugin, 'focus_keyword' ),
			'excerpt'    => $excerpt,
			'project_id' => (string) get_option( 'atlio_seo_default_project_id', '' ),
		];
	}

	/**
	 * Call the Atlio API to generate meta for a post (content-fed).
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error
	 */
	public static function generate_meta_for_post( int $post_id ) {
		if ( '' === (string) get_option( 'atlio_seo_api_key', '' ) ) {
			return new WP_Error( 'atlio_no_key', 'No API key' );
		}
		$client = new AtlioSEO_API_Client();
		return $client->request( 'POST', '/v1/wp/content/ai-meta', self::bulk_payload( $post_id ) );
	}

	/**
	 * Apply generated values, filling ONLY the fields that are empty in the
	 * EFFECTIVE (host-aware) store — never overwriting a value the user set.
	 * Writes through AtlioSEO_SEO_Host::write (host key + _atlio_seo_* mirror).
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    { focus_keyword, meta_title, meta_description }.
	 * @return bool True when at least one field was written.
	 */
	public static function apply_generated_meta( int $post_id, array $data ): bool {
		$plugin  = AtlioSEO_SEO_Host::detect();
		$changed = false;

		$map = [
			'focus_keyword' => (string) ( $data['focus_keyword'] ?? '' ),
			'title'         => (string) ( $data['meta_title'] ?? '' ),
			'description'   => (string) ( $data['meta_description'] ?? '' ),
		];
		foreach ( $map as $field => $value ) {
			if ( '' === $value ) {
				continue;
			}
			if ( '' === AtlioSEO_SEO_Host::read( $post_id, $plugin, $field ) ) {
				AtlioSEO_SEO_Host::write( $post_id, $plugin, $field, $value );
				$changed = true;
			}
		}
		return $changed;
	}

	// ── Sortable column wiring ──────────────────────────────────────────────

	/**
	 * Query-var overrides that order the list by meta-completeness. Ordering keys
	 * off the host title meta key (present-title rows group together) while an
	 * EXISTS/NOT-EXISTS OR keeps every post in the result set. Pure.
	 *
	 * @param string      $orderby Requested orderby.
	 * @param string|null $plugin  Detected host slug ('' none).
	 * @return array<string,mixed> Empty when $orderby isn't ours.
	 */
	public static function orderby_vars( string $orderby, ?string $plugin ): array {
		if ( self::COLUMN !== $orderby ) {
			return [];
		}
		$title_key = AtlioSEO_SEO_Host::key_for( (string) $plugin, 'title' );
		return [
			'meta_query' => [
				'relation' => 'OR',
				[
					'key'     => $title_key,
					'compare' => 'EXISTS',
				],
				[
					'key'     => $title_key,
					'compare' => 'NOT EXISTS',
				],
			],
			'orderby' => 'meta_value',
		];
	}

	/**
	 * pre_get_posts hook: apply the completeness ordering on the admin list only.
	 *
	 * @param object $query WP_Query (or stub with get/set/is_main_query).
	 */
	public static function maybe_sort_query( $query ): void {
		if ( ! is_admin() ) {
			return;
		}
		if ( method_exists( $query, 'is_main_query' ) && ! $query->is_main_query() ) {
			return;
		}
		$orderby = (string) $query->get( 'orderby' );
		$vars    = self::orderby_vars( $orderby, AtlioSEO_SEO_Host::detect() );
		foreach ( $vars as $key => $value ) {
			$query->set( $key, $value );
		}
	}

	// ── Result notice + assets ──────────────────────────────────────────────

	/**
	 * Screens on which the bulk-action result notice may render. Pure.
	 *
	 * The message reports the outcome of a bulk action the user just ran from the
	 * posts/pages list table, so the list table is the only place it is
	 * meaningful. Before wordpress.org review round 1 (2026-08-24, item 1) it was
	 * ungated: `wp-admin/profile.php?atlio_bulk_updated=999` rendered a fabricated
	 * success banner on any admin screen, to any logged-in user.
	 *
	 * Degrades CLOSED — an unresolvable screen base renders nothing.
	 *
	 * @param string $screen_base WP_Screen::$base.
	 * @return bool
	 */
	public static function screen_allows_result_notice( string $screen_base ): bool {
		return 'edit' === $screen_base;
	}

	/** The current screen base, or '' when it cannot be determined. */
	private static function current_screen_base(): string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return '';
		}
		$screen = get_current_screen();
		return ( $screen && isset( $screen->base ) ) ? (string) $screen->base : '';
	}

	public static function admin_notice(): void {
		// The counts come straight off the query string, so anyone who can reach
		// wp-admin could otherwise conjure this banner anywhere. Gate on the same
		// capability the bulk action itself requires, and on the screen the action
		// was run from.
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		if ( ! self::screen_allows_result_notice( self::current_screen_base() ) ) {
			return;
		}
		if ( ! isset( $_GET['atlio_bulk_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$updated = absint( $_GET['atlio_bulk_updated'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$failed  = absint( $_GET['atlio_bulk_failed'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$capped  = absint( $_GET['atlio_bulk_capped'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$msg     = sprintf(
			/* translators: %d: number of posts updated */
			_n( 'SearchChamp generated SEO meta for %d post.', 'SearchChamp generated SEO meta for %d posts.', $updated, 'searchchamp-seo' ),
			$updated
		);
		if ( $failed > 0 ) {
			$msg .= ' ' . sprintf(
				/* translators: %d: number of posts skipped */
				_n( '%d was skipped.', '%d were skipped.', $failed, 'searchchamp-seo' ),
				$failed
			);
		}
		if ( $capped > 0 ) {
			$msg .= ' ' . sprintf(
				/* translators: 1: number of posts left unprocessed, 2: per-request batch cap */
				_n(
					'%1$d post was left unprocessed (SearchChamp generates SEO meta for at most %2$d posts per run to control credit usage) — select fewer and run again.',
					'%1$d posts were left unprocessed (SearchChamp generates SEO meta for at most %2$d posts per run to control credit usage) — select fewer and run again.',
					$capped,
					'searchchamp-seo'
				),
				$capped,
				self::MAX_BULK
			);
		}
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			$capped > 0 ? 'notice-warning' : 'notice-success',
			esc_html( $msg )
		);
	}

	/**
	 * Enqueue the column stylesheet on the list-table screen only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'atlio-seo-posts-list',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/posts-list.css',
			[],
			ATLIO_SEO_VERSION
		);
	}
}
