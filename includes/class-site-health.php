<?php
/**
 * WP Site Health integration for Atlio SEO (chunk 12).
 *
 * Registers a set of "direct" Site Health tests (Tools → Site Health → Status)
 * so a site owner can confirm, in WordPress's own diagnostics surface, that the
 * Atlio connection is healthy end-to-end:
 *   - Connection healthy (a Site Key is stored).
 *   - Signing secret present (signed pushes can be verified).
 *   - Cleanup cron scheduled (heartbeat + fix-history pruning run).
 *   - Physical robots.txt is NOT shadowing a pushed AI-robots policy.
 *   - Composer vendor/ present (Markdown twins render as structured Markdown).
 *
 * Each check's evaluation is a PURE method returning a WP Site Health result
 * array, so both the pass and fail branches are unit-testable without WordPress.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Site_Health {

	/** Site Health badge colour for all SearchChamp checks. */
	private const BADGE = [ 'label' => 'SearchChamp SEO', 'color' => 'blue' ];

	public static function init(): void {
		add_filter( 'site_status_tests', [ __CLASS__, 'register_tests' ] );
	}

	/**
	 * Register the Atlio direct tests onto WP's site_status_tests structure.
	 *
	 * @param array $tests The existing tests array.
	 * @return array
	 */
	public static function register_tests( $tests ): array {
		if ( ! is_array( $tests ) ) {
			$tests = [];
		}
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = [];
		}

		$tests['direct']['atlio_connection']     = [ 'label' => __( 'SearchChamp SEO connection', 'searchchamp-seo' ), 'test' => [ __CLASS__, 'run_connection' ] ];
		$tests['direct']['atlio_signing_secret'] = [ 'label' => __( 'SearchChamp SEO signing secret', 'searchchamp-seo' ), 'test' => [ __CLASS__, 'run_signing_secret' ] ];
		$tests['direct']['atlio_cron']           = [ 'label' => __( 'SearchChamp SEO background tasks', 'searchchamp-seo' ), 'test' => [ __CLASS__, 'run_cron' ] ];
		$tests['direct']['atlio_robots']         = [ 'label' => __( 'SearchChamp SEO robots.txt policy', 'searchchamp-seo' ), 'test' => [ __CLASS__, 'run_robots' ] ];
		$tests['direct']['atlio_vendor']         = [ 'label' => __( 'SearchChamp SEO Markdown library', 'searchchamp-seo' ), 'test' => [ __CLASS__, 'run_vendor' ] ];

		return $tests;
	}

	// ── WordPress-boundary test callbacks (read state, delegate to pure eval) ──

	public static function run_connection(): array {
		return self::eval_connection( '' !== (string) get_option( 'atlio_seo_api_key', '' ) );
	}

	public static function run_signing_secret(): array {
		$connected = '' !== (string) get_option( 'atlio_seo_api_key', '' );
		return self::eval_signing_secret( '' !== (string) get_option( 'atlio_seo_plugin_nonce_secret', '' ), $connected );
	}

	public static function run_cron(): array {
		return self::eval_cron( false !== wp_next_scheduled( 'atlio_seo_daily_cleanup' ) );
	}

	public static function run_robots(): array {
		$has_physical = class_exists( 'AtlioSEO_Robots_Policy' ) && AtlioSEO_Robots_Policy::has_physical_robots_file();
		$policy       = class_exists( 'AtlioSEO_Robots_Policy' ) ? AtlioSEO_Robots_Policy::get_policy() : [];
		return self::eval_robots( (bool) $has_physical, is_array( $policy ) && ! empty( $policy ) );
	}

	public static function run_vendor(): array {
		$available = class_exists( '\\League\\HTMLToMarkdown\\HtmlConverter' );
		$twins_on  = class_exists( 'AtlioSEO_Markdown_Twin' ) && AtlioSEO_Markdown_Twin::is_enabled();
		return self::eval_vendor( $available, (bool) $twins_on );
	}

	// ── Pure evaluators (both branches unit-testable) ─────────────────────────

	/**
	 * @param bool $connected Whether a Site Key is stored.
	 * @return array WP Site Health result.
	 */
	public static function eval_connection( bool $connected ): array {
		if ( $connected ) {
			return self::result(
				'atlio_connection',
				'good',
				__( 'SearchChamp SEO is connected', 'searchchamp-seo' ),
				__( 'This site holds a valid SearchChamp Site Key, so SearchChamp can read your SEO data and push fixes you approve.', 'searchchamp-seo' )
			);
		}
		return self::result(
			'atlio_connection',
			'critical',
			__( 'SearchChamp SEO is not connected', 'searchchamp-seo' ),
			__( 'No SearchChamp Site Key is stored, so SearchChamp cannot manage this site. Connect it under SearchChamp SEO settings.', 'searchchamp-seo' )
		);
	}

	/**
	 * @param bool $present   Whether the signing secret is stored.
	 * @param bool $connected Whether the site is otherwise connected.
	 * @return array
	 */
	public static function eval_signing_secret( bool $present, bool $connected = true ): array {
		if ( $present ) {
			return self::result(
				'atlio_signing_secret',
				'good',
				__( 'Signed-request verification is active', 'searchchamp-seo' ),
				__( 'A shared signing secret is stored, so every fix SearchChamp pushes is HMAC-verified and replay-protected before it is applied.', 'searchchamp-seo' )
			);
		}
		// If the site was never connected, a missing secret is expected, not broken.
		$status = $connected ? 'recommended' : 'good';
		return self::result(
			'atlio_signing_secret',
			$status,
			__( 'No signing secret is stored', 'searchchamp-seo' ),
			$connected
				? __( 'This site is connected but has no signing secret, so signed pushes will be rejected. Reconnect under SearchChamp SEO settings to reissue it.', 'searchchamp-seo' )
				: __( 'No signing secret is stored because this site is not connected to SearchChamp yet.', 'searchchamp-seo' )
		);
	}

	/**
	 * @param bool $scheduled Whether the daily cleanup cron is scheduled.
	 * @return array
	 */
	public static function eval_cron( bool $scheduled ): array {
		if ( $scheduled ) {
			return self::result(
				'atlio_cron',
				'good',
				__( 'SearchChamp background tasks are scheduled', 'searchchamp-seo' ),
				__( 'The daily maintenance job is scheduled — the connection heartbeat runs and old fix-history rows are pruned automatically.', 'searchchamp-seo' )
			);
		}
		return self::result(
			'atlio_cron',
			'recommended',
			__( 'SearchChamp background tasks are not scheduled', 'searchchamp-seo' ),
			__( 'The daily maintenance job is missing, so the heartbeat and fix-history pruning will not run. Deactivating and reactivating the plugin re-schedules it.', 'searchchamp-seo' )
		);
	}

	/**
	 * @param bool $has_physical      Whether a physical robots.txt exists at root.
	 * @param bool $policy_configured Whether an AI-robots policy has been pushed.
	 * @return array
	 */
	public static function eval_robots( bool $has_physical, bool $policy_configured ): array {
		if ( ! $has_physical ) {
			return self::result(
				'atlio_robots',
				'good',
				__( 'robots.txt is served by WordPress', 'searchchamp-seo' ),
				__( 'No physical robots.txt shadows WordPress, so any AI-access policy SearchChamp pushes is served correctly.', 'searchchamp-seo' )
			);
		}
		// A physical file exists — only an ACTIVE concern when a policy was pushed.
		if ( $policy_configured ) {
			return self::result(
				'atlio_robots',
				'recommended',
				__( 'A physical robots.txt is overriding your AI-access policy', 'searchchamp-seo' ),
				__( 'A robots.txt file exists at the site root. WordPress never serves its own robots.txt when one exists, so the AI-access policy pushed from SearchChamp is inert. Remove the physical file or merge the rules into it.', 'searchchamp-seo' )
			);
		}
		return self::result(
			'atlio_robots',
			'good',
			__( 'A physical robots.txt is present', 'searchchamp-seo' ),
			__( 'A robots.txt file exists at the site root and no AI-access policy has been pushed, so nothing is being overridden.', 'searchchamp-seo' )
		);
	}

	/**
	 * @param bool $available   Whether the HTML→Markdown converter is installed.
	 * @param bool $twins_on    Whether Markdown Twins is enabled.
	 * @return array
	 */
	public static function eval_vendor( bool $available, bool $twins_on ): array {
		if ( $available ) {
			return self::result(
				'atlio_vendor',
				'good',
				__( 'The Markdown converter library is installed', 'searchchamp-seo' ),
				__( 'Composer dependencies are present, so Markdown twins are served as structured Markdown for AI crawlers.', 'searchchamp-seo' )
			);
		}
		// Missing vendor/ is only a live problem when twins are actually serving.
		if ( $twins_on ) {
			return self::result(
				'atlio_vendor',
				'recommended',
				__( 'The Markdown converter library is missing', 'searchchamp-seo' ),
				__( 'Markdown Twins is on but the Composer converter (vendor/) is missing, so every twin is served as flattened plain text. Run "composer install --no-dev" and redeploy.', 'searchchamp-seo' )
			);
		}
		return self::result(
			'atlio_vendor',
			'good',
			__( 'The Markdown converter library is not needed right now', 'searchchamp-seo' ),
			__( 'Markdown Twins is off, so the Composer converter is not required.', 'searchchamp-seo' )
		);
	}

	/**
	 * Build a WP Site Health result row. Pure.
	 *
	 * @param string $test_id    Stable test id.
	 * @param string $status     good|recommended|critical.
	 * @param string $label      Short result label.
	 * @param string $description Longer explanation (rendered as a paragraph).
	 * @return array
	 */
	private static function result( string $test_id, string $status, string $label, string $description ): array {
		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => self::BADGE,
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'test'        => 'atlio_' . str_replace( 'atlio_', '', $test_id ),
		];
	}
}
