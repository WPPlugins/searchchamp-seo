<?php
/**
 * WordPress admin dashboard widget for Atlio SEO.
 *
 * Shows the latest site audit health scores for all connected projects.
 * Results are cached in a transient for 10 minutes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Dashboard_Widget {

	private static string $widget_id    = 'atlio_seo_dashboard_widget';
	private static string $transient_id = 'atlio_seo_widget_data';

	public static function init(): void {
		add_action( 'wp_dashboard_setup', [ __CLASS__, 'register_widget' ] );
	}

	public static function register_widget(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			self::$widget_id,
			__( 'SearchChamp SEO', 'searchchamp-seo' ),
			[ __CLASS__, 'render_widget' ]
		);
	}

	public static function render_widget(): void {
		$api_key = get_option( 'atlio_seo_api_key', '' );
		if ( ! $api_key ) {
			echo '<p>' . sprintf(
				/* translators: %s: link to settings page */
				esc_html__( 'Connect SearchChamp SEO to see your site scores. %s', 'searchchamp-seo' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=atlio-seo' ) ) . '">'
					. esc_html__( 'Go to settings', 'searchchamp-seo' )
					. '</a>'
			) . '</p>';
			return;
		}

		$data = get_transient( self::$transient_id );
		if ( false === $data ) {
			$data = self::fetch_widget_data();
			set_transient( self::$transient_id, $data, 10 * MINUTE_IN_SECONDS );
		}

		self::render_widget_content( $data );
	}

	private static function fetch_widget_data(): array {
		$project_id = (string) get_option( 'atlio_seo_default_project_id', '' );

		// No project bound to THIS connection → do not fetch (and never leak the
		// account's other client sites). The renderer shows a connect CTA.
		if ( '' === $project_id ) {
			return [ 'unbound' => true ];
		}

		// Lead with THIS SITE's AI-visibility snapshot (chunk 10). Site-scoped by
		// construction — the AV endpoint resolves the single connected site, so no
		// project list can leak. Degrades gracefully to a stale cached copy.
		$av_data  = AtlioSEO_AI_Visibility::get_av_data();
		$snapshot = AtlioSEO_AI_Visibility::build_snapshot( $av_data['resp'], (bool) $av_data['stale'] );

		$client   = new AtlioSEO_API_Client();
		$projects = $client->request( 'GET', '/v1/wp/projects' );
		$health   = $client->request( 'GET', '/v1/wp/audit/health?projectId=' . rawurlencode( $project_id ) );

		$data          = self::build_widget_data(
			$project_id,
			$projects,
			$health,
			(string) get_option( 'atlio_seo_workspace_name', '' ),
			(string) ( wp_parse_url( home_url(), PHP_URL_HOST ) ?: '' )
		);
		$data['av'] = $snapshot;
		return $data;
	}

	/**
	 * Build the (single-project) widget payload from the raw API results. Pure —
	 * no WordPress/HTTP calls — so the "this site only" scoping is unit-testable.
	 *
	 * Shows ONLY the project bound to this connection ($project_id, the Default
	 * Project). The projects list is used purely to resolve the bound project's
	 * name/domain; when it errors or omits the bound id we fall back to the
	 * workspace name + this site's host, never to another project.
	 *
	 * @param string         $project_id     The bound Default Project id.
	 * @param array|WP_Error $projects        Result of GET /v1/wp/projects.
	 * @param array|WP_Error $health          Result of GET /v1/wp/audit/health.
	 * @param string         $workspace_name  Fallback display name.
	 * @param string         $site_host       This site's host (fallback domain).
	 * @return array{projects: array<int, array<string,mixed>>}
	 */
	public static function build_widget_data( string $project_id, $projects, $health, string $workspace_name = '', string $site_host = '' ): array {
		$bound = null;
		if ( ! is_wp_error( $projects ) ) {
			$list = ( is_array( $projects ) && isset( $projects['projects'] ) ) ? $projects['projects'] : $projects;
			foreach ( (array) $list as $project ) {
				if ( is_array( $project ) && (string) ( $project['id'] ?? '' ) === $project_id ) {
					$bound = $project;
					break;
				}
			}
		}

		$name   = ( $bound['name'] ?? '' ) ?: ( $workspace_name ?: __( 'This site', 'searchchamp-seo' ) );
		$domain = ( $bound['domain'] ?? '' ) ?: $site_host;

		return [
			'projects' => [
				[
					'name'         => $name,
					'domain'       => $domain,
					'health_score' => is_wp_error( $health ) ? null : ( $health['health_score'] ?? null ),
					'status'       => is_wp_error( $health ) ? 'error' : ( $health['status'] ?? 'unknown' ),
				],
			],
		];
	}

	/**
	 * The SearchChamp app base URL for this install — production by default; dev
	 * only when a dev API URL is configured.
	 *
	 * Delegates to AtlioSEO_API_Client::app_base_for() (spec-007 D-ENV). This
	 * widget renders on wp-admin/index.php — a different load path from the
	 * settings screen — so the inline fallback is kept CORRECT, not dead.
	 */
	private static function dashboard_url(): string {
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

	/**
	 * Render the lead AI-visibility snapshot for this site: a per-engine
	 * mention/citation row + a crawler-activity count. Branded empty / stale /
	 * error states — NEVER a raw "API error 401". Inline style attributes match
	 * the existing widget markup (dashboard widgets share no enqueued stylesheet);
	 * no inline <script>/<style> blocks are emitted.
	 *
	 * @param array $av The snapshot from AtlioSEO_AI_Visibility::build_snapshot().
	 */
	private static function render_av_snapshot( array $av ): void {
		echo '<div data-testid="atlio-widget-av" style="margin:0 0 12px;">';
		echo '<div style="font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#64748b;font-weight:700;margin:0 0 6px;">'
			. esc_html__( 'AI Visibility', 'searchchamp-seo' ) . '</div>';

		// Error / reconnect state — branded, never a raw status string.
		if ( empty( $av['ok'] ) ) {
			echo '<p style="margin:0 0 4px;color:#b45309;" data-testid="atlio-widget-av-error">'
				. esc_html__( 'AI visibility is temporarily unavailable.', 'searchchamp-seo' )
				. ' <a href="' . esc_url( admin_url( 'admin.php?page=atlio-seo' ) ) . '">'
				. esc_html__( 'Check connection', 'searchchamp-seo' ) . '</a></p>';
			echo '</div>';
			return;
		}

		if ( ! empty( $av['stale'] ) ) {
			echo '<p style="margin:0 0 6px;font-size:11px;color:#b45309;font-weight:600;" data-testid="atlio-widget-av-stale">'
				. esc_html__( 'Showing cached data (offline)', 'searchchamp-seo' ) . '</p>';
		}

		if ( empty( $av['has_data'] ) ) {
			echo '<p style="margin:0 0 4px;color:#64748b;" data-testid="atlio-widget-av-empty">'
				. esc_html__( 'No AI-engine results yet for this site.', 'searchchamp-seo' ) . '</p>';
		} else {
			echo '<div style="display:flex;flex-wrap:wrap;gap:6px;margin:0 0 6px;" data-testid="atlio-widget-av-engines">';
			foreach ( (array) ( $av['engines'] ?? [] ) as $engine ) {
				$status = (string) ( $engine['status'] ?? 'untracked' );
				$colors = [
					'cited'     => '#15803d',
					'mentioned' => '#b45309',
					'tracked'   => '#64748b',
					'untracked' => '#94a3b8',
				];
				$labels = [
					'cited'     => __( 'Cited', 'searchchamp-seo' ),
					'mentioned' => __( 'Mentioned', 'searchchamp-seo' ),
					'tracked'   => __( 'Tracked', 'searchchamp-seo' ),
					'untracked' => __( 'Not tracked', 'searchchamp-seo' ),
				];
				$color = $colors[ $status ] ?? $colors['untracked'];
				$label = $labels[ $status ] ?? $labels['untracked'];
				echo '<span style="display:inline-flex;align-items:center;gap:4px;font-size:12px;padding:2px 8px;border-radius:9999px;background:' . esc_attr( $color ) . '18;color:' . esc_attr( $color ) . ';">'
					. '<strong>' . esc_html( (string) ( $engine['label'] ?? '' ) ) . '</strong>'
					. '<span style="opacity:.85;">' . esc_html( $label ) . '</span></span>';
			}
			echo '</div>';
		}

		$crawls = (int) ( $av['crawler_total'] ?? 0 );
		echo '<p style="margin:0;font-size:12px;color:#475569;" data-testid="atlio-widget-av-crawlers">'
			. esc_html(
				sprintf(
					/* translators: %d: number of AI-bot visits. */
					_n( '%d AI-bot crawl in this window', '%d AI-bot crawls in this window', $crawls, 'searchchamp-seo' ),
					$crawls
				)
			) . '</p>';

		echo '<p style="margin:6px 0 0;"><a href="' . esc_url( admin_url( 'admin.php?page=atlio-seo-ai-visibility' ) ) . '" style="font-size:12px;" data-testid="atlio-widget-av-more">'
			. esc_html__( 'View AI Visibility &rarr;', 'searchchamp-seo' ) . '</a></p>';
		echo '<hr style="margin:12px 0;border:none;border-top:1px solid #f0f0f0;" />';
		echo '</div>';
	}

	private static function render_widget_content( array $data ): void {
		if ( isset( $data['error'] ) ) {
			echo '<p style="color:#cc0000;">' . esc_html( $data['error'] ) . '</p>';
			return;
		}

		// No project bound to this connection → connect CTA (never a project list).
		if ( ! empty( $data['unbound'] ) ) {
			echo '<p>' . sprintf(
				/* translators: %s: link to settings page */
				esc_html__( 'Choose the SearchChamp SEO project for this site to see its health score. %s', 'searchchamp-seo' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=atlio-seo' ) ) . '">'
					. esc_html__( 'Open settings', 'searchchamp-seo' )
					. '</a>'
			) . '</p>';
			return;
		}

		// Lead: THIS SITE's AI-visibility snapshot (per-engine mention/citation
		// status + a crawler-activity count). Branded stale/error states — never a
		// raw "API error 401" string (the central 401 notice handles reconnect).
		if ( isset( $data['av'] ) ) {
			self::render_av_snapshot( $data['av'] );
		}

		$projects = $data['projects'] ?? [];
		if ( empty( $projects ) ) {
			echo '<p>' . esc_html__( 'No projects found. Create one in your SearchChamp SEO dashboard.', 'searchchamp-seo' ) . '</p>';
			return;
		}

		echo '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
		echo '<thead><tr>'
			. '<th style="text-align:left;padding:4px 8px 4px 0;color:#666;font-weight:600;">' . esc_html__( 'Project', 'searchchamp-seo' ) . '</th>'
			. '<th style="text-align:center;padding:4px 0;color:#666;font-weight:600;">' . esc_html__( 'Health', 'searchchamp-seo' ) . '</th>'
			. '</tr></thead><tbody>';

		foreach ( $projects as $proj ) {
			$score = $proj['health_score'];
			$color = '#6b7280'; // grey = no data
			if ( null !== $score ) {
				$color = $score >= 70 ? '#22c55e' : ( $score >= 40 ? '#f59e0b' : '#ef4444' );
			}
			$label = null !== $score ? (int) $score : '—';

			echo '<tr style="border-top:1px solid #f0f0f0;">';
			echo '<td style="padding:6px 8px 6px 0;">';
			echo '<strong>' . esc_html( $proj['name'] ) . '</strong>';
			if ( $proj['domain'] ) {
				echo '<br><span style="color:#888;font-size:11px;">' . esc_html( $proj['domain'] ) . '</span>';
			}
			echo '</td>';
			echo '<td style="text-align:center;padding:6px 0;">';
			echo '<span style="display:inline-block;min-width:36px;padding:2px 8px;border-radius:9999px;background:' . esc_attr( $color ) . '20;color:' . esc_attr( $color ) . ';font-weight:700;font-size:13px;">' . esc_html( (string) $label ) . '</span>';
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p style="margin:8px 0 0;text-align:right;"><a href="' . esc_url( self::dashboard_url() ) . '" target="_blank" rel="noopener" style="font-size:12px;">'
			. esc_html__( 'Open SearchChamp SEO Dashboard &rarr;', 'searchchamp-seo' )
			. '</a></p>';

		// Refresh link
		echo '<p style="margin:4px 0 0;text-align:right;"><a href="'
			. esc_url( add_query_arg( 'atlio_refresh_widget', '1' ) )
			. '" style="font-size:11px;color:#aaa;">'
			. esc_html__( 'Refresh', 'searchchamp-seo' )
			. '</a></p>';

		// Handle refresh
		if ( isset( $_GET['atlio_refresh_widget'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_transient( self::$transient_id );
		}
	}
}
