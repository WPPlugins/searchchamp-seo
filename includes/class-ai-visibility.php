<?php
/**
 * AI Visibility command center (chunk 10, plugin side).
 *
 * Consumes GET {features-api}/v1/wp/ai-visibility (site-scoped, the connected
 * site auto-resolves from the site_key). Powers two surfaces:
 *
 *   1. The dashboard widget's lead snapshot (per-engine mention/citation status
 *      + a crawler-activity count) — see class-dashboard-widget.php.
 *   2. A dedicated "AI Visibility" admin submenu page — the fuller engine-by-
 *      engine view + the AI-bot crawler log + a deep link to the matching Atlio
 *      dashboard surface.
 *
 * Graceful degradation: the last good API response is stashed in a short-TTL
 * transient; when the API is unreachable (WP_Error / 401) the surfaces render
 * that cached copy with a STALE indicator instead of a blank/crash. All data
 * assembly (build_snapshot / build_view / canonicalisation) is pure so it is
 * unit-testable without WordPress or HTTP. No render method emits an inline
 * <script>/<style>; every interactive control carries a data-testid.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_AI_Visibility {

	/** Submenu page slug (under the top-level atlio-seo menu). */
	private const PAGE_SLUG = 'atlio-seo-ai-visibility';

	/** Fresh-response cache (cache-hit path) — short TTL. */
	private const TRANSIENT_FRESH = 'atlio_seo_av_fresh';

	/** Last-known-good response for the STALE offline fallback — longer TTL. */
	private const TRANSIENT_LAST_GOOD = 'atlio_seo_av_last_good';

	private const TTL_FRESH     = 600;    // 10 minutes.
	private const TTL_LAST_GOOD = 86400;  // 24 hours.

	/** Allowlisted rolling windows accepted from the query string. */
	private const WINDOWS = [ '7d', '30d', '90d' ];

	/**
	 * Names of the AI tools SearchChamp asked when this version was built.
	 *
	 * The page shows the tools and names the API sends, so this is only the
	 * fallback: for an answer without names (an older API, or its cached copy)
	 * and for an answer without a usable list.
	 */
	private const KNOWN_ENGINES = [
		'chatgpt'             => 'ChatGPT',
		'gemini'              => 'Gemini',
		'perplexity'          => 'Perplexity',
		'google_aio'          => 'Google AI Mode',
		'google_ai_overviews' => 'Google AI Overviews',
	];

	public static function init(): void {
		// Priority 11 so the top-level Atlio SEO menu (registered by
		// AtlioSEO_Admin at the default priority 10) already exists as a parent.
		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ], 11 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
	}

	/**
	 * The hook add_submenu_page() actually returned. Empty until register_menu().
	 *
	 * @var string
	 */
	private static $page_hook = '';

	/**
	 * Screen hook suffix WordPress assigns to this submenu page.
	 *
	 * NEVER hardcode this — WordPress derives it from the parent MENU TITLE, not
	 * the parent slug. See AtlioSEO_Admin::submenu_hook_for().
	 */
	public static function page_hook(): string {
		if ( '' !== self::$page_hook ) {
			return self::$page_hook;
		}
		return class_exists( 'AtlioSEO_Admin' ) && method_exists( 'AtlioSEO_Admin', 'submenu_hook_for' )
			? AtlioSEO_Admin::submenu_hook_for( self::PAGE_SLUG )
			: 'atlio-seo_page_' . self::PAGE_SLUG;
	}

	/**
	 * Record the hook add_submenu_page() actually returned.
	 *
	 * @param string $hook Screen hook suffix.
	 */
	public static function set_page_hook( string $hook ): void {
		self::$page_hook = $hook;
	}

	public static function register_menu(): void {
		$hook = add_submenu_page(
			'atlio-seo',
			__( 'AI Visibility', 'searchchamp-seo' ),
			__( 'AI Visibility', 'searchchamp-seo' ),
			'manage_options',
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ]
		);
		if ( is_string( $hook ) && '' !== $hook ) {
			self::set_page_hook( $hook );
		}
	}

	/**
	 * Enqueue the AV page stylesheet + controller (window selector + refresh).
	 * Only on the AV page; no inline <script>/<style>. Every string the JS shows
	 * travels via wp_localize_script so the file stays a static asset.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( self::page_hook() !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'atlio-seo-admin',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/admin.css',
			[],
			ATLIO_SEO_VERSION
		);
		wp_enqueue_style(
			'atlio-seo-ai-visibility',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/ai-visibility.css',
			[ 'atlio-seo-admin' ],
			ATLIO_SEO_VERSION
		);
		wp_enqueue_script(
			'atlio-seo-ai-visibility',
			ATLIO_SEO_PLUGIN_URL . 'assets/js/ai-visibility.js',
			[ 'jquery' ],
			ATLIO_SEO_VERSION,
			true
		);
		wp_localize_script(
			'atlio-seo-ai-visibility',
			'AtlioSEOAV',
			[
				'pageSlug' => self::PAGE_SLUG,
			]
		);
	}

	// ── Data access (cache + graceful degradation) ──────────────────────────

	/**
	 * Sanitise a requested window to one of the allowlisted values (default 30d).
	 * Pure.
	 *
	 * @param mixed $window Raw requested window.
	 * @return string One of 7d|30d|90d.
	 */
	public static function normalize_window( $window ): string {
		$window = is_scalar( $window ) ? (string) $window : '';
		return in_array( $window, self::WINDOWS, true ) ? $window : '30d';
	}

	/**
	 * Fetch the AI-visibility payload with a fresh-cache read and a stale
	 * offline fallback.
	 *
	 *   - Cache hit (and not forced) → return the fresh copy, stale = false.
	 *   - API success → cache fresh + last-good, return it, stale = false.
	 *   - API failure (WP_Error / 401) → return the last-good copy with
	 *     stale = true when one exists; otherwise return the WP_Error (the
	 *     renderer shows a branded error/reconnect state).
	 *
	 * @param bool   $force  Skip the fresh cache (used by the Refresh control).
	 * @param string $window One of 7d|30d|90d.
	 * @return array{resp: array|WP_Error, stale: bool, error?: string}
	 */
	public static function get_av_data( bool $force = false, string $window = '30d' ): array {
		$window = self::normalize_window( $window );

		if ( ! $force ) {
			$cached = get_transient( self::TRANSIENT_FRESH );
			if ( is_array( $cached ) ) {
				return [ 'resp' => $cached, 'stale' => false ];
			}
		}

		$client = new AtlioSEO_API_Client();
		$resp   = $client->get_ai_visibility( $window );

		if ( ! is_wp_error( $resp ) ) {
			set_transient( self::TRANSIENT_FRESH, $resp, self::TTL_FRESH );
			set_transient( self::TRANSIENT_LAST_GOOD, $resp, self::TTL_LAST_GOOD );
			return [ 'resp' => $resp, 'stale' => false ];
		}

		// API unreachable — serve last-known-good with a STALE marker if we have it.
		$last = get_transient( self::TRANSIENT_LAST_GOOD );
		if ( is_array( $last ) ) {
			return [
				'resp'  => $last,
				'stale' => true,
				'error' => $resp->get_error_message(),
			];
		}

		return [
			'resp'  => $resp,
			'stale' => false,
			'error' => $resp->get_error_message(),
		];
	}

	// ── Pure view-model builders ─────────────────────────────────────────────

	/**
	 * Index the API `engines` array by engine key, guarding a lying wire shape
	 * (a JSONB/3rd-party payload can declare `engines` yet hand back a non-array
	 * or non-array rows). Pure.
	 *
	 * @param mixed $resp The decoded API response.
	 * @return array<string, array<string,mixed>> engine key => row.
	 */
	private static function index_engines( $resp ): array {
		$rows = ( is_array( $resp ) && isset( $resp['engines'] ) && is_array( $resp['engines'] ) )
			? $resp['engines']
			: [];
		$by_key = [];
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['engine'] ) && is_scalar( $row['engine'] ) ) {
				$by_key[ (string) $row['engine'] ] = $row;
			}
		}
		return $by_key;
	}

	/**
	 * Normalise one engine row into a display model. An empty row renders as an
	 * untracked placeholder. Pure.
	 *
	 * status is the strongest signal present: cited > mentioned > tracked >
	 * untracked.
	 *
	 * @param string $key   Engine key.
	 * @param string $label Display label.
	 * @param array  $row   The matching API row (or [] when absent).
	 * @return array<string,mixed>
	 */
	private static function engine_model( string $key, string $label, array $row ): array {
		$tracked   = ! empty( $row['tracked'] );
		$mentioned = ! empty( $row['mentioned'] );
		$cited     = ! empty( $row['cited'] );

		if ( $cited ) {
			$status = 'cited';
		} elseif ( $mentioned ) {
			$status = 'mentioned';
		} elseif ( $tracked ) {
			$status = 'tracked';
		} else {
			$status = 'untracked';
		}

		return [
			'engine'           => $key,
			'label'            => $label,
			'tracked'          => $tracked,
			'mentioned'        => $mentioned,
			'cited'            => $cited,
			'results'          => isset( $row['results'] ) ? (int) $row['results'] : 0,
			'mentions'         => isset( $row['mentions'] ) ? (int) $row['mentions'] : 0,
			'mention_rate_pct' => isset( $row['mention_rate_pct'] ) ? (float) $row['mention_rate_pct'] : 0.0,
			'last_seen_at'     => isset( $row['last_seen_at'] ) && is_scalar( $row['last_seen_at'] )
				? (string) $row['last_seen_at'] : '',
			'status'           => $status,
		];
	}

	/**
	 * Build one model for each AI tool in the response, in its order. A row
	 * without a name is shown only when we know the tool, so an older API answer
	 * cannot bring back a tool we do not ask. Pure.
	 *
	 * @param mixed $resp The decoded API response.
	 * @return array<int, array<string,mixed>>
	 */
	private static function build_engines( $resp ): array {
		$engines = [];
		foreach ( self::index_engines( $resp ) as $key => $row ) {
			$key   = (string) $key;
			$label = isset( $row['label'] ) && is_string( $row['label'] ) && '' !== $row['label']
				? $row['label']
				: ( self::KNOWN_ENGINES[ $key ] ?? '' );
			if ( '' !== $label ) {
				$engines[] = self::engine_model( $key, $label, $row );
			}
		}
		if ( [] === $engines ) {
			foreach ( self::KNOWN_ENGINES as $key => $label ) {
				$engines[] = self::engine_model( $key, $label, [] );
			}
		}
		return $engines;
	}

	/**
	 * Compact snapshot for the dashboard widget (per-engine mention/citation
	 * status + a crawler-activity count). Site-scoped by construction — the API
	 * resolves the single connected site, so no project list can leak here. Pure.
	 *
	 * @param array|WP_Error $resp     The API response (or WP_Error on failure).
	 * @param bool           $is_stale Whether $resp is a stale cached copy.
	 * @return array<string,mixed>
	 */
	public static function build_snapshot( $resp, bool $is_stale = false ): array {
		if ( is_wp_error( $resp ) ) {
			return [
				'ok'    => false,
				'error' => $resp->get_error_message(),
				'stale' => false,
			];
		}

		$crawler = ( is_array( $resp ) && isset( $resp['crawler_activity'] ) && is_array( $resp['crawler_activity'] ) )
			? $resp['crawler_activity']
			: [];

		return [
			'ok'            => true,
			'has_data'      => ! empty( $resp['has_data'] ),
			'domain'        => ( is_array( $resp ) && isset( $resp['domain'] ) && is_scalar( $resp['domain'] ) )
				? (string) $resp['domain'] : '',
			'window'        => ( is_array( $resp ) && isset( $resp['window'] ) && is_scalar( $resp['window'] ) )
				? (string) $resp['window'] : '',
			'engines'       => self::build_engines( $resp ),
			'crawler_total' => isset( $crawler['window_total'] ) ? (int) $crawler['window_total'] : 0,
			'stale'         => $is_stale,
		];
	}

	/**
	 * Fuller view model for the dedicated AI Visibility page: the AI tools with
	 * detail, the AI-bot crawler log (recent hits + per-bot totals), the trend
	 * series, and the metadata the page header shows. Pure.
	 *
	 * @param array|WP_Error $resp     The API response (or WP_Error on failure).
	 * @param bool           $is_stale Whether $resp is a stale cached copy.
	 * @return array<string,mixed>
	 */
	public static function build_view( $resp, bool $is_stale = false ): array {
		if ( is_wp_error( $resp ) ) {
			return [
				'ok'    => false,
				'error' => $resp->get_error_message(),
				'stale' => false,
			];
		}

		$crawler = ( is_array( $resp ) && isset( $resp['crawler_activity'] ) && is_array( $resp['crawler_activity'] ) )
			? $resp['crawler_activity']
			: [];

		$by_bot = [];
		$rows   = ( isset( $crawler['by_bot'] ) && is_array( $crawler['by_bot'] ) ) ? $crawler['by_bot'] : [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$by_bot[] = [
				'bot_name'     => isset( $row['bot_name'] ) && is_scalar( $row['bot_name'] ) ? (string) $row['bot_name'] : '',
				'visits'       => isset( $row['visits'] ) ? (int) $row['visits'] : 0,
				'last_seen_at' => isset( $row['last_seen_at'] ) && is_scalar( $row['last_seen_at'] ) ? (string) $row['last_seen_at'] : '',
			];
		}

		$recent = [];
		$rows   = ( isset( $crawler['recent'] ) && is_array( $crawler['recent'] ) ) ? $crawler['recent'] : [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$recent[] = [
				'bot_name'   => isset( $row['bot_name'] ) && is_scalar( $row['bot_name'] ) ? (string) $row['bot_name'] : '',
				'url_path'   => isset( $row['url_path'] ) && is_scalar( $row['url_path'] ) ? (string) $row['url_path'] : '',
				'visited_at' => isset( $row['visited_at'] ) && is_scalar( $row['visited_at'] ) ? (string) $row['visited_at'] : '',
			];
		}

		$trend = [];
		$rows  = ( is_array( $resp ) && isset( $resp['trend'] ) && is_array( $resp['trend'] ) ) ? $resp['trend'] : [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$trend[] = [
				'date'     => isset( $row['date'] ) && is_scalar( $row['date'] ) ? (string) $row['date'] : '',
				'results'  => isset( $row['results'] ) ? (int) $row['results'] : 0,
				'mentions' => isset( $row['mentions'] ) ? (int) $row['mentions'] : 0,
			];
		}

		return [
			'ok'                  => true,
			'has_data'            => ! empty( $resp['has_data'] ),
			'domain'              => ( is_array( $resp ) && isset( $resp['domain'] ) && is_scalar( $resp['domain'] ) )
				? (string) $resp['domain'] : '',
			'window'              => ( is_array( $resp ) && isset( $resp['window'] ) && is_scalar( $resp['window'] ) )
				? (string) $resp['window'] : '',
			'generated_at'        => ( is_array( $resp ) && isset( $resp['generated_at'] ) && is_scalar( $resp['generated_at'] ) )
				? (string) $resp['generated_at'] : '',
			'engines'             => self::build_engines( $resp ),
			'crawler_total'       => isset( $crawler['window_total'] ) ? (int) $crawler['window_total'] : 0,
			'crawler_by_bot'      => $by_bot,
			'crawler_recent'      => $recent,
			'trend'               => $trend,
			'stale'               => $is_stale,
		];
	}

	/**
	 * The SearchChamp app base URL for this install — production by default; dev
	 * only when a dev API URL is configured. Mirrors the ch06 dashboard_url()
	 * helper so deep links point at the right environment.
	 *
	 * Both delegations resolve to AtlioSEO_API_Client::app_base_for() (spec-007
	 * D-ENV); the inline fallback is kept CORRECT, not dead.
	 */
	public static function dashboard_url(): string {
		if ( class_exists( 'AtlioSEO_Admin' ) && method_exists( 'AtlioSEO_Admin', 'dashboard_url' ) ) {
			return AtlioSEO_Admin::dashboard_url();
		}

		$api_url = (string) get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT );

		if ( class_exists( 'AtlioSEO_API_Client' ) && method_exists( 'AtlioSEO_API_Client', 'app_base_for' ) ) {
			return AtlioSEO_API_Client::app_base_for( $api_url );
		}

		// Fallback — must stay in step with AtlioSEO_API_Client::is_dev_api_url().
		// Pinned by tests/Unit/DashboardUrlParityTest.php.
		$is_dev = false !== strpos( $api_url, 'api-dev.searchchamp.dev' )
			|| false !== strpos( $api_url, 'api-dev.atlio.ai' )
			|| false !== strpos( $api_url, 'dev.atlio.ai' )
			|| false !== strpos( $api_url, 'features-api-dev' )
			|| false !== strpos( $api_url, '-dev.' );
		return $is_dev ? 'https://searchchamp.dev' : 'https://searchchamp.com';
	}

	// ── Render (no inline <script>/<style>) ──────────────────────────────────

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$api_key = (string) get_option( 'atlio_seo_api_key', '' );
		$window  = self::normalize_window( sanitize_key( wp_unslash( $_GET['window'] ?? '30d' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$force   = isset( $_GET['atlio_av_refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$av_link = self::dashboard_url() . '/ai-visibility';
		?>
		<div class="wrap atlio-seo-admin atlio-av">
			<h1 class="atlio-seo-title"><?php esc_html_e( 'AI Visibility', 'searchchamp-seo' ); ?></h1>

			<?php if ( '' === $api_key ) : ?>
				<div class="atlio-card atlio-card--connect" data-testid="atlio-av-unconnected">
					<div class="atlio-card__header">
						<span class="atlio-badge atlio-badge--muted"><?php esc_html_e( 'Not connected', 'searchchamp-seo' ); ?></span>
						<h2 class="atlio-card__title"><?php esc_html_e( 'Connect this site to see AI visibility', 'searchchamp-seo' ); ?></h2>
					</div>
					<p>
						<?php
						printf(
							/* translators: %s: link to settings page */
							esc_html__( 'Add your Site Key in %s to track how ChatGPT, Gemini, Perplexity, Google AI Mode, and Google AI Overviews mention and cite this site.', 'searchchamp-seo' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=atlio-seo' ) ) . '" data-testid="atlio-av-settings-link">'
								. esc_html__( 'SearchChamp SEO settings', 'searchchamp-seo' ) . '</a>'
						);
						?>
					</p>
				</div>
				</div>
				<?php
				return;
			endif;

			$data  = self::get_av_data( $force, $window );
			$view  = self::build_view( $data['resp'], (bool) $data['stale'] );
			?>

			<?php if ( empty( $view['ok'] ) ) : ?>
				<div class="notice notice-error atlio-av-error" data-testid="atlio-av-error">
					<p>
						<strong><?php esc_html_e( 'AI Visibility is temporarily unavailable.', 'searchchamp-seo' ); ?></strong>
						<?php esc_html_e( 'We could not reach SearchChamp and have no recent data cached for this site. Check your connection on the settings page and try again.', 'searchchamp-seo' ); ?>
					</p>
					<p>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=atlio-seo' ) ); ?>" data-testid="atlio-av-reconnect"><?php esc_html_e( 'Open settings', 'searchchamp-seo' ); ?></a>
						<a class="button" href="<?php echo esc_url( add_query_arg( 'atlio_av_refresh', '1' ) ); ?>" data-testid="atlio-av-retry"><?php esc_html_e( 'Retry', 'searchchamp-seo' ); ?></a>
					</p>
				</div>
			<?php else : ?>

				<div class="atlio-av-toolbar">
					<div class="atlio-av-meta">
						<?php if ( '' !== $view['domain'] ) : ?>
							<span class="atlio-av-domain" data-testid="atlio-av-domain"><?php echo esc_html( $view['domain'] ); ?></span>
						<?php endif; ?>
						<?php if ( ! empty( $view['stale'] ) ) : ?>
							<span class="atlio-badge atlio-badge--pending" data-testid="atlio-av-stale-badge"><?php esc_html_e( 'Showing cached data (offline)', 'searchchamp-seo' ); ?></span>
						<?php endif; ?>
					</div>
					<form method="get" class="atlio-av-controls" data-testid="atlio-av-controls">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
						<label for="atlio-av-window" class="screen-reader-text"><?php esc_html_e( 'Time window', 'searchchamp-seo' ); ?></label>
						<select name="window" id="atlio-av-window" data-testid="atlio-av-window">
							<?php foreach ( self::WINDOWS as $w ) : ?>
								<option value="<?php echo esc_attr( $w ); ?>" <?php echo $w === $view['window'] || ( '' === $view['window'] && $w === $window ) ? 'selected' : ''; ?>>
									<?php
									/* translators: %s: rolling window like 7d/30d/90d. */
									printf( esc_html__( 'Last %s', 'searchchamp-seo' ), esc_html( $w ) );
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<button type="submit" name="atlio_av_refresh" value="1" class="button" data-testid="atlio-av-refresh"><?php esc_html_e( 'Refresh', 'searchchamp-seo' ); ?></button>
						<a class="button button-primary" href="<?php echo esc_url( $av_link ); ?>" target="_blank" rel="noopener" data-testid="atlio-av-dashboard-link"><?php esc_html_e( 'Open in SearchChamp &rarr;', 'searchchamp-seo' ); ?></a>
					</form>
				</div>

				<?php if ( empty( $view['has_data'] ) ) : ?>
					<div class="atlio-card" data-testid="atlio-av-empty">
						<div class="atlio-card__header">
							<span class="atlio-badge atlio-badge--muted"><?php esc_html_e( 'No data yet', 'searchchamp-seo' ); ?></span>
							<h2 class="atlio-card__title"><?php esc_html_e( 'No AI-visibility results yet', 'searchchamp-seo' ); ?></h2>
						</div>
						<p><?php esc_html_e( 'SearchChamp has not recorded any AI-engine results for this site in the selected window. Once tracking runs, per-engine mentions and citations will appear here.', 'searchchamp-seo' ); ?></p>
					</div>
				<?php endif; ?>

				<?php
				// spec-004 — a compact readiness summary that DEEP-LINKS to the AI Search
				// Readiness panel. Deliberately not a second copy of that panel's
				// read-backs: one composed surface, per ADR 004-A. collect_panel( false )
				// keeps this page from making a second Atlio request of its own.
				if ( class_exists( 'AtlioSEO_Readiness' ) && method_exists( 'AtlioSEO_Readiness', 'score' ) ) :
					$readiness_panel = AtlioSEO_Readiness::collect_panel( false );
					$readiness_score = $readiness_panel['score'] ?? [ 'total' => 0, 'band' => 'needs-work', 'hints' => [] ];
					?>
					<div class="atlio-card" data-testid="atlio-av-readiness-summary">
						<div class="atlio-card__header">
							<h2 class="atlio-card__title"><?php esc_html_e( 'AI Search Readiness', 'searchchamp-seo' ); ?></h2>
							<span class="atlio-badge <?php echo esc_attr( AtlioSEO_Readiness::band_badge_class( (string) $readiness_score['band'] ) ); ?>" data-testid="atlio-av-readiness-band">
								<?php echo esc_html( AtlioSEO_Readiness::band_label( (string) $readiness_score['band'] ) ); ?>
							</span>
						</div>
						<p data-testid="atlio-av-readiness-total">
							<?php
							printf(
								/* translators: %d: readiness score out of 100. */
								esc_html__( '%d / 100 — llms.txt, Markdown twins, AI-robots policy, crawler beacon.', 'searchchamp-seo' ),
								(int) $readiness_score['total']
							);
							?>
						</p>
						<?php if ( ! empty( $readiness_score['hints'] ) ) : ?>
							<p class="description" data-testid="atlio-av-readiness-hint">
								<?php echo esc_html( (string) $readiness_score['hints'][0]['hint'] ); ?>
							</p>
						<?php endif; ?>
						<p>
							<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=atlio-seo-readiness' ) ); ?>" data-testid="atlio-av-readiness-link">
								<?php esc_html_e( 'Open AI Search Readiness', 'searchchamp-seo' ); ?>
							</a>
						</p>
					</div>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Engines', 'searchchamp-seo' ); ?></h2>
				<div class="atlio-table-scroll">
				<table class="widefat striped atlio-av-engines" data-testid="atlio-av-engines">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Engine', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Status', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Mentions', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Results', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Mention rate', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Last seen', 'searchchamp-seo' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $view['engines'] as $engine ) : ?>
							<tr data-testid="atlio-av-engine-<?php echo esc_attr( $engine['engine'] ); ?>">
								<td><strong><?php echo esc_html( $engine['label'] ); ?></strong></td>
								<td><?php echo self::status_badge_html( (string) $engine['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td><?php echo esc_html( (string) $engine['mentions'] ); ?></td>
								<td><?php echo esc_html( (string) $engine['results'] ); ?></td>
								<td><?php echo esc_html( number_format( (float) $engine['mention_rate_pct'], 1 ) . '%' ); ?></td>
								<td><?php echo esc_html( '' !== $engine['last_seen_at'] ? $engine['last_seen_at'] : '—' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>

				<h2><?php esc_html_e( 'AI crawler activity', 'searchchamp-seo' ); ?></h2>
				<p class="description" data-testid="atlio-av-crawler-total">
					<?php
					printf(
						/* translators: %d: number of AI-bot visits. */
						esc_html( _n( '%d AI-bot visit in this window.', '%d AI-bot visits in this window.', (int) $view['crawler_total'], 'searchchamp-seo' ) ),
						(int) $view['crawler_total']
					);
					?>
				</p>

				<?php if ( ! empty( $view['crawler_by_bot'] ) ) : ?>
					<div class="atlio-table-scroll">
					<table class="widefat striped atlio-av-bots" data-testid="atlio-av-bots">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Bot', 'searchchamp-seo' ); ?></th>
								<th><?php esc_html_e( 'Visits', 'searchchamp-seo' ); ?></th>
								<th><?php esc_html_e( 'Last seen', 'searchchamp-seo' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $view['crawler_by_bot'] as $bot ) : ?>
								<tr>
									<td><?php echo esc_html( '' !== $bot['bot_name'] ? $bot['bot_name'] : '—' ); ?></td>
									<td><?php echo esc_html( (string) $bot['visits'] ); ?></td>
									<td><?php echo esc_html( '' !== $bot['last_seen_at'] ? $bot['last_seen_at'] : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $view['crawler_recent'] ) ) : ?>
					<h3><?php esc_html_e( 'Recent crawls', 'searchchamp-seo' ); ?></h3>
					<div class="atlio-table-scroll">
					<table class="widefat striped atlio-av-crawls" data-testid="atlio-av-crawls">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Bot', 'searchchamp-seo' ); ?></th>
								<th><?php esc_html_e( 'Path', 'searchchamp-seo' ); ?></th>
								<th><?php esc_html_e( 'When', 'searchchamp-seo' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $view['crawler_recent'] as $hit ) : ?>
								<tr>
									<td><?php echo esc_html( '' !== $hit['bot_name'] ? $hit['bot_name'] : '—' ); ?></td>
									<td><?php echo esc_html( '' !== $hit['url_path'] ? $hit['url_path'] : '—' ); ?></td>
									<td><?php echo esc_html( '' !== $hit['visited_at'] ? $hit['visited_at'] : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				<?php endif; ?>

			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Small branded status pill for an engine row. The class name is derived from
	 * the (already-validated, enum) status, so the output is safe HTML with the
	 * label escaped. Pure.
	 *
	 * @param string $status One of cited|mentioned|tracked|untracked.
	 * @return string
	 */
	public static function status_badge_html( string $status ): string {
		$map = [
			'cited'     => [ 'atlio-badge--ok', __( 'Cited', 'searchchamp-seo' ) ],
			'mentioned' => [ 'atlio-badge--pending', __( 'Mentioned', 'searchchamp-seo' ) ],
			'tracked'   => [ 'atlio-badge--muted', __( 'Tracked', 'searchchamp-seo' ) ],
			'untracked' => [ 'atlio-badge--muted', __( 'Not tracked', 'searchchamp-seo' ) ],
		];
		[ $class, $label ] = $map[ $status ] ?? $map['untracked'];
		return '<span class="atlio-badge ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}
}
