<?php
/**
 * AI Search Readiness — GEO command panel (chunk 11, plugin side).
 *
 * Unifies the four otherwise-disconnected "GEO" primitives the plugin already
 * ships — AI Crawler Tracking, Markdown Twins, IndexNow, and the AI-robots
 * policy — behind ONE wp-admin submenu that shows, for each, a clear on/off, a
 * live status, and a READ-BACK of what is actually active (the robots policy
 * text, the schema sameAs / Wikidata config, the current llms.txt + its
 * last-push time, and the IndexNow submission log — all previously invisible
 * wp_options with no UI).
 *
 * It adds three things the plugin lacked:
 *   1. A one-click SELF-TEST that self-fetches the site as an AI bot and reports
 *      pass/fail PER primitive — reusing the existing `Atlio-SelfTest` beacon
 *      path in class-crawler-tracker.php — and flags when the self-fetch was
 *      served from a full-page cache / CDN (in which case PHP never ran, so the
 *      beacon could not have fired: cache blindness).
 *   2. LOCAL llms.txt generate / preview / serve from wp-admin (the plugin
 *      previously only RECEIVED pushes via class-llms-txt-receiver.php).
 *   3. An editable Markdown-twins prefix + exposed-post-type config (previously
 *      code-only, frozen at `markdown` + post/page), with a warning when the
 *      Composer `vendor/` is missing (which silently degrades every twin to
 *      flattened plain text).
 *
 * Plus a light, per-user-dismissible post-connect nudge to turn the GEO features
 * on (all OFF by default), respecting the anti-nag rule from chunk 07.
 *
 * All data assembly (read-back builders, self-test evaluators, cache detection,
 * llms.txt composition, twins-config sanitisation, nudge gating) is PURE so it
 * is unit-testable without WordPress or HTTP. No render method emits an inline
 * <script>/<style>; every interactive control carries a data-testid. Deep links
 * use ch06's dashboard_url() helper via ch10's shim.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Readiness {

	/** Submenu page slug (under the top-level atlio-seo menu). */
	private const PAGE_SLUG = 'atlio-seo-readiness';

	/** Settings group owning the editable Markdown-twins config (self-contained form). */
	private const OPTION_GROUP = 'atlio_seo_readiness';

	/** Per-user meta flag: the post-connect "turn on GEO features" nudge is dismissed. */
	private const NUDGE_DISMISS_META = 'atlio_seo_geo_nudge_dismissed';

	/** wp_option holding the local llms.txt write log (shared with the receiver). */
	private const LLMS_WRITE_LOG_OPTION = 'atlio_seo_llms_txt_write_log';

	/** Cap on write-log entries we keep (mirrors the receiver's FIFO bound). */
	private const LLMS_WRITE_LOG_MAX = 50;

	/** Max eligible pages listed in a locally-generated llms.txt body. */
	private const LLMS_MAX_ENTRIES = 200;

	/**
	 * After how long a served llms.txt is reported as STALE (spec-004 FR-006).
	 *
	 * This is a PLUGIN-LOCAL freshness heuristic, NOT a platform-configured cadence.
	 * A read-only review of the platform (2026-07-26) found no cadence to read: no
	 * EventBridge schedule in llms-txt-stack.ts, no cadence column on
	 * llms_txt_configs, LT_CADENCE_HOURS unreferenced by any lt-* worker, and the
	 * push body is exactly {version_id, content, filename}. Regeneration there is
	 * event-driven and on-demand. Accepting a `refresh_interval_seconds` field no
	 * producer will ever send would be structurally dead code, so we don't; the
	 * platform-side cadence is filed as deferred cross-repo work
	 * (specs/004-geo-stack-wiring/spec.md §9). The UI must describe this as a local
	 * freshness check and never imply Atlio configured it.
	 */
	const LLMS_STALE_AFTER_SECONDS = 604800; // 7 days.

	/** admin-post action name for the per-engine AI-robots toggle form (spec-004). */
	const ROBOTS_ENGINES_ACTION = 'atlio_seo_robots_engines';

	/**
	 * Response headers that indicate the self-fetch was served from a full-page
	 * cache / CDN edge (so PHP never ran → the crawler beacon could not fire).
	 * Lower-case; matched case-insensitively against a "hit" value (or, for
	 * `age`, a positive integer).
	 */
	private const CACHE_HEADERS = [
		'x-cache',
		'cf-cache-status',
		'x-litespeed-cache',
		'x-proxy-cache',
		'x-fastcgi-cache',
		'x-nginx-cache',
		'x-cache-status',
		'x-wp-super-cache',
		'age',
	];

	// ── WP wiring ────────────────────────────────────────────────────────────

	public static function init(): void {
		// Priority 12 so the top-level Atlio SEO menu (priority 10) and the AI
		// Visibility submenu (priority 11) already exist as siblings.
		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ], 12 );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
		add_action( 'admin_notices', [ __CLASS__, 'maybe_show_geo_nudge' ] );

		add_action( 'wp_ajax_atlio_seo_readiness_self_test',   [ __CLASS__, 'ajax_self_test' ] );
		add_action( 'wp_ajax_atlio_seo_readiness_llms_preview', [ __CLASS__, 'ajax_llms_preview' ] );
		add_action( 'wp_ajax_atlio_seo_readiness_llms_serve',   [ __CLASS__, 'ajax_llms_serve' ] );
		add_action( 'wp_ajax_atlio_seo_dismiss_geo_nudge',      [ __CLASS__, 'ajax_dismiss_geo_nudge' ] );

		// spec-004 — per-engine AI-robots toggles (admin-post, not AJAX: it is a plain
		// form submit that redirects, so it works without JS).
		add_action( 'admin_post_' . self::ROBOTS_ENGINES_ACTION, [ __CLASS__, 'handle_robots_engines_save' ] );
	}

	/**
	 * The hook add_submenu_page() actually returned. Empty until register_menu()
	 * runs.
	 *
	 * @var string
	 */
	private static $page_hook = '';

	/**
	 * Screen hook suffix WordPress assigns to this submenu page.
	 *
	 * NEVER hardcode this. WordPress derives a submenu hook from
	 * `sanitize_title( PARENT MENU TITLE )`, not the parent slug — so the literal
	 * `'atlio-seo_page_…'` silently stopped matching in v0.9.0 when the menu title
	 * became "SearchChamp SEO", and this page lost its stylesheet AND its
	 * JavaScript. See AtlioSEO_Admin::submenu_hook_for().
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
			__( 'AI Search Readiness', 'searchchamp-seo' ),
			__( 'AI Search Readiness', 'searchchamp-seo' ),
			'manage_options',
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ]
		);
		if ( is_string( $hook ) && '' !== $hook ) {
			self::set_page_hook( $hook );
		}
	}

	/**
	 * Register the editable Markdown-twins config (prefix + exposed post types)
	 * in a SELF-CONTAINED settings group, so saving the panel's twins form never
	 * collides with the main settings screen's group. These two options were
	 * previously read by the twin engine but had no UI to change them.
	 */
	public static function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			AtlioSEO_Markdown_Twin::OPT_PREFIX,
			[
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_title',
				'default'           => AtlioSEO_Markdown_Twin::DEFAULT_PREFIX,
			]
		);
		register_setting(
			self::OPTION_GROUP,
			AtlioSEO_Markdown_Twin::OPT_TYPES,
			[
				'type'              => 'array',
				'sanitize_callback' => [ __CLASS__, 'sanitize_post_types' ],
				'default'           => AtlioSEO_Markdown_Twin::DEFAULT_TYPES,
			]
		);
	}

	/**
	 * Enqueue the panel's stylesheet + controller on THIS page only, and the
	 * shared notice controller on any screen where the post-connect GEO nudge is
	 * live (so its dismiss "x" persists without inline JS). No inline
	 * <script>/<style>; every JS-consumed string travels via wp_localize_script.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( self::page_hook() === $hook ) {
			wp_enqueue_style(
				'atlio-seo-admin',
				ATLIO_SEO_PLUGIN_URL . 'assets/css/admin.css',
				[],
				ATLIO_SEO_VERSION
			);
			wp_enqueue_style(
				'atlio-seo-readiness',
				ATLIO_SEO_PLUGIN_URL . 'assets/css/readiness.css',
				[ 'atlio-seo-admin' ],
				ATLIO_SEO_VERSION
			);
			wp_enqueue_script(
				'atlio-seo-readiness',
				ATLIO_SEO_PLUGIN_URL . 'assets/js/readiness.js',
				[ 'jquery' ],
				ATLIO_SEO_VERSION,
				true
			);
			wp_localize_script(
				'atlio-seo-readiness',
				'AtlioSEOReadiness',
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonces'  => [
						'selfTest'    => wp_create_nonce( 'atlio_seo_readiness_self_test' ),
						'llmsPreview' => wp_create_nonce( 'atlio_seo_readiness_llms_preview' ),
						'llmsServe'   => wp_create_nonce( 'atlio_seo_readiness_llms_serve' ),
					],
					'i18n'    => [
						'running'      => __( 'Running self-test…', 'searchchamp-seo' ),
						'generating'   => __( 'Generating…', 'searchchamp-seo' ),
						'serving'      => __( 'Publishing llms.txt…', 'searchchamp-seo' ),
						'served'       => __( 'Published ✓', 'searchchamp-seo' ),
						'pass'         => __( 'Pass', 'searchchamp-seo' ),
						'fail'         => __( 'Fail', 'searchchamp-seo' ),
						'cached'       => __( 'Served from cache', 'searchchamp-seo' ),
						'requestError' => __( 'Request error — check browser console', 'searchchamp-seo' ),
					],
				]
			);
			return;
		}

		// Off-page: only where the nudge can actually render. The gate is the SAME
		// one maybe_show_geo_nudge() uses — if the two disagree, the nudge appears
		// with no controller and its dismiss "x" silently fails to persist.
		if ( self::screen_allows_geo_nudge( self::current_screen_id() ) && self::geo_nudge_active() ) {
			wp_enqueue_script(
				'atlio-seo-admin-notice',
				ATLIO_SEO_PLUGIN_URL . 'assets/js/admin-notice.js',
				[ 'jquery' ],
				ATLIO_SEO_VERSION,
				true
			);
		}
	}

	// ── Twins config sanitisation ────────────────────────────────────────────

	/**
	 * Settings sanitize_callback for the exposed post-type list. Filters to a
	 * clean string[] (drops forbidden + duplicates + empties), intersecting with
	 * the site's public post types when WordPress is available, and NEVER returns
	 * an empty set (falls back to the default post/page so twins never break).
	 *
	 * @param mixed $value Raw submitted value (array of type slugs, or a string).
	 * @return string[]
	 */
	public static function sanitize_post_types( $value ): array {
		if ( is_array( $value ) ) {
			$raw = $value;
		} elseif ( is_string( $value ) && '' !== $value ) {
			$raw = [ $value ];
		} else {
			$raw = [];
		}

		$filtered = self::filter_post_types( $raw, AtlioSEO_Markdown_Twin::FORBIDDEN_TYPES );

		if ( function_exists( 'get_post_types' ) ) {
			$public = get_post_types( [ 'public' => true ], 'names' );
			if ( is_array( $public ) && ! empty( $public ) ) {
				$allowed  = array_map( 'strval', array_values( $public ) );
				$filtered = array_values( array_intersect( $filtered, $allowed ) );
			}
		}

		return ! empty( $filtered ) ? $filtered : AtlioSEO_Markdown_Twin::DEFAULT_TYPES;
	}

	/**
	 * Pure core of post-type sanitisation: lower-case, trim, drop non-string /
	 * empty / forbidden entries, de-duplicate. WordPress-free so it is directly
	 * unit-testable.
	 *
	 * @param array    $raw       Raw type slugs.
	 * @param string[] $forbidden Slugs that may never be exposed.
	 * @return string[]
	 */
	public static function filter_post_types( array $raw, array $forbidden ): array {
		$out = [];
		foreach ( $raw as $slug ) {
			if ( ! is_scalar( $slug ) ) {
				continue;
			}
			$clean = strtolower( trim( (string) $slug ) );
			if ( '' === $clean || in_array( $clean, $forbidden, true ) || in_array( $clean, $out, true ) ) {
				continue;
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * Whether the Composer HTML→Markdown converter is present. When it is NOT,
	 * every twin silently degrades to flattened plain text (see
	 * AtlioSEO_Markdown_Twin::to_markdown()), so the panel must warn.
	 */
	public static function vendor_available(): bool {
		return class_exists( '\\League\\HTMLToMarkdown\\HtmlConverter' );
	}

	// ── Read-back builders (pure) ────────────────────────────────────────────

	/**
	 * AI Crawler Tracking read-back. Pure.
	 *
	 * @param bool $enabled     Whether crawler tracking is toggled on.
	 * @param bool $provisioned Whether the ingest token/url/site_id are present.
	 * @return array{feature:string,enabled:bool,provisioned:bool,status:string}
	 */
	public static function build_crawler_readback( bool $enabled, bool $provisioned ): array {
		if ( ! $enabled ) {
			$status = 'off';
		} elseif ( $provisioned ) {
			$status = 'active';
		} else {
			$status = 'unprovisioned';
		}
		return [
			'feature'     => 'crawler',
			'enabled'     => $enabled,
			'provisioned' => $provisioned,
			'status'      => $status,
		];
	}

	/**
	 * AI-robots policy read-back — the ACTUAL directives that render into
	 * robots.txt, the rendered block text, and whether a physical robots.txt file
	 * makes the whole thing inert. Pure.
	 *
	 * spec-004: `$twin` is forwarded to the renderer so `block_text` is EXACTLY what
	 * robots.txt serves, twin allowances included. The read-back must not drift from the
	 * live output — it is the same renderer, called with the same arguments.
	 *
	 * @param array $policy       The policy in force (array of {token,directive}).
	 * @param bool  $has_physical Whether a physical robots.txt exists at the root.
	 * @param array $twin         Twin config, as AtlioSEO_Robots_Policy::twin_config().
	 * @return array{feature:string,inert:bool,entry_count:int,entries:array,block_text:string,active:bool}
	 */
	public static function build_robots_readback( array $policy, bool $has_physical, array $twin = [] ): array {
		$block   = AtlioSEO_Robots_Policy::render_directives( $policy, $twin );
		$entries = [];
		foreach ( $policy as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$token     = isset( $entry['token'] ) && is_scalar( $entry['token'] ) ? (string) $entry['token'] : '';
			$directive = isset( $entry['directive'] ) && is_scalar( $entry['directive'] ) ? (string) $entry['directive'] : '';
			if ( '' === $token ) {
				continue;
			}
			$entries[] = [ 'token' => $token, 'directive' => $directive ];
		}
		return [
			'feature'     => 'robots',
			'inert'       => $has_physical,
			'entry_count' => count( $entries ),
			'entries'     => $entries,
			'block_text'  => $block,
			// Active only when a non-empty block would actually render AND is not
			// short-circuited by a physical robots.txt file.
			'active'      => '' !== $block && ! $has_physical,
		];
	}

	/**
	 * Schema sameAs / Wikidata read-back. Pure.
	 *
	 * @param array  $same_as      The configured sameAs URLs.
	 * @param string $wikidata_qid The configured Wikidata QID (may be empty).
	 * @return array{feature:string,same_as:array,wikidata_qid:string,wikidata_url:string,configured:bool}
	 */
	public static function build_sameas_readback( array $same_as, string $wikidata_qid ): array {
		$urls = [];
		foreach ( $same_as as $u ) {
			if ( is_scalar( $u ) && '' !== trim( (string) $u ) ) {
				$urls[] = trim( (string) $u );
			}
		}
		$qid          = trim( $wikidata_qid );
		$wikidata_url = AtlioSEO_Schema::wikidata_url( $qid );
		return [
			'feature'      => 'sameas',
			'same_as'      => $urls,
			'wikidata_qid' => $qid,
			'wikidata_url' => $wikidata_url,
			'configured'   => ! empty( $urls ) || '' !== $wikidata_url,
		];
	}

	/**
	 * Markdown Twins read-back — on/off, the ACTIVE prefix + exposed post types,
	 * and the vendor-missing degradation warning. Pure.
	 *
	 * @param bool     $enabled          Whether twins are on.
	 * @param string   $prefix           The active route prefix.
	 * @param string[] $types            The exposed post types.
	 * @param bool     $vendor_available Whether the HTML→Markdown converter is present.
	 * @return array{feature:string,enabled:bool,prefix:string,post_types:array,vendor_available:bool,vendor_warning:bool,status:string}
	 */
	public static function build_markdown_readback( bool $enabled, string $prefix, array $types, bool $vendor_available ): array {
		$clean_types = [];
		foreach ( $types as $t ) {
			if ( is_scalar( $t ) && '' !== trim( (string) $t ) ) {
				$clean_types[] = (string) $t;
			}
		}
		return [
			'feature'          => 'markdown',
			'enabled'          => $enabled,
			'prefix'           => '' !== $prefix ? $prefix : AtlioSEO_Markdown_Twin::DEFAULT_PREFIX,
			'post_types'       => $clean_types,
			'vendor_available' => $vendor_available,
			// Only a live concern when twins are ON: a missing converter degrades
			// every served twin to flattened plain text.
			'vendor_warning'   => $enabled && ! $vendor_available,
			'status'           => $enabled ? 'on' : 'off',
		];
	}

	/**
	 * IndexNow read-back — on/off, the served key location, and the most recent
	 * submission-log outcomes (newest first) with a per-status tally. Pure.
	 *
	 * @param bool   $enabled      Whether IndexNow is on.
	 * @param string $key_location The public https://host/<key>.txt (or '').
	 * @param array  $log          The rolling submission log.
	 * @param int    $limit        Max recent entries to surface.
	 * @return array{feature:string,enabled:bool,key_location:string,recent:array,counts:array,total:int}
	 */
	public static function build_indexnow_readback( bool $enabled, string $key_location, array $log, int $limit = 10 ): array {
		$clean = [];
		foreach ( $log as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$clean[] = [
				'url'    => isset( $entry['url'] ) && is_scalar( $entry['url'] ) ? (string) $entry['url'] : '',
				'status' => isset( $entry['status'] ) && is_scalar( $entry['status'] ) ? (string) $entry['status'] : '',
				'code'   => isset( $entry['code'] ) ? (int) $entry['code'] : 0,
				'reason' => isset( $entry['reason'] ) && is_scalar( $entry['reason'] ) ? (string) $entry['reason'] : '',
				'time'   => isset( $entry['time'] ) ? (int) $entry['time'] : 0,
			];
		}

		$counts = [ 'success' => 0, 'retrying' => 0, 'failed' => 0 ];
		foreach ( $clean as $e ) {
			if ( isset( $counts[ $e['status'] ] ) ) {
				++$counts[ $e['status'] ];
			}
		}

		// Newest first, capped.
		$recent = array_reverse( $clean );
		if ( $limit > 0 && count( $recent ) > $limit ) {
			$recent = array_slice( $recent, 0, $limit );
		}

		return [
			'feature'      => 'indexnow',
			'enabled'      => $enabled,
			'key_location' => $key_location,
			'recent'       => $recent,
			'counts'       => $counts,
			'total'        => count( $clean ),
		];
	}

	/**
	 * llms.txt read-back — whether a file is currently served, its byte size, and
	 * the last push/generate time (from the shared write log). Pure.
	 *
	 * spec-004 additions: `stale` (FR-020, via llms_is_stale()), `stale_after_seconds`
	 * so the UI can state the threshold it applied, and `has_twin_links` — whether the
	 * SERVED body actually references a Markdown twin, which is signal 5 of the
	 * readiness rubric (a twin-linking llms.txt is what makes the twins discoverable).
	 *
	 * @param string     $current_content The current llms.txt file contents ('' if none).
	 * @param array|null $last_write      The newest write-log entry, or null.
	 * @param int|null   $now             Override "now" (testing); defaults to time().
	 * @return array{feature:string,has_file:bool,bytes:int,last_push_at:string,source:string,stale:bool,stale_after_seconds:int,has_twin_links:bool}
	 */
	public static function build_llms_readback( string $current_content, ?array $last_write, ?int $now = null ): array {
		$has_file     = '' !== trim( $current_content );
		$last_push_at = '';
		$source       = '';
		if ( is_array( $last_write ) ) {
			$last_push_at = isset( $last_write['written_at'] ) && is_scalar( $last_write['written_at'] )
				? (string) $last_write['written_at'] : '';
			$source = isset( $last_write['source'] ) && is_scalar( $last_write['source'] )
				? (string) $last_write['source'] : 'atlio';
		}
		return [
			'feature'             => 'llms',
			'has_file'            => $has_file,
			'bytes'               => strlen( $current_content ),
			'last_push_at'        => $last_push_at,
			'source'              => $source,
			'stale'               => $has_file && self::llms_is_stale( $last_push_at, self::LLMS_STALE_AFTER_SECONDS, null === $now ? time() : $now ),
			'stale_after_seconds' => self::LLMS_STALE_AFTER_SECONDS,
			'has_twin_links'      => $has_file && self::body_has_twin_links( $current_content ),
		];
	}

	/**
	 * Whether a served llms.txt is older than the freshness threshold. Pure.
	 *
	 * An ABSENT or unparseable timestamp is NOT stale — unknown is not the same as
	 * decayed, and a file with no write-log entry (e.g. one written before the log
	 * existed, or by hand) must be reported as "last update unknown" rather than
	 * silently scored down.
	 *
	 * @param string $last_push_at ISO-8601 timestamp of the last write, or ''.
	 * @param int    $after        Age in seconds after which the file is stale.
	 * @param int    $now          Current unix time.
	 * @return bool
	 */
	public static function llms_is_stale( string $last_push_at, int $after, int $now ): bool {
		if ( '' === trim( $last_push_at ) || $after <= 0 ) {
			return false;
		}
		$ts = strtotime( $last_push_at );
		if ( false === $ts ) {
			return false;
		}
		return ( $now - $ts ) > $after;
	}

	/**
	 * Whether an llms.txt body references at least one Markdown twin. Pure.
	 *
	 * Matches the `.md` link form compose_llms_txt() emits (an http(s) URL ending in
	 * `.md`), so it is true for a body this plugin generated with twins on, and also
	 * for a platform-generated body that references twins — the signal is "are the
	 * twins discoverable from llms.txt", regardless of who wrote the file.
	 *
	 * @param string $body The llms.txt contents.
	 * @return bool
	 */
	public static function body_has_twin_links( string $body ): bool {
		return 1 === preg_match( '#https?://[^\s()<>"\']+\.md(?![a-z0-9])#i', $body );
	}

	/**
	 * The newest entry in a write log (by `written_at`, falling back to array
	 * order when timestamps are missing/equal). Pure.
	 *
	 * @param array $log The write log.
	 * @return array|null
	 */
	public static function latest_write_log_entry( array $log ): ?array {
		$best    = null;
		$best_ts = -1;
		foreach ( $log as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$at = isset( $entry['written_at'] ) ? strtotime( (string) $entry['written_at'] ) : false;
			$ts = ( false !== $at ) ? $at : 0;
			// >= so that, with equal/absent timestamps, the LAST one wins (FIFO tail).
			if ( $ts >= $best_ts ) {
				$best_ts = $ts;
				$best    = $entry;
			}
		}
		return $best;
	}

	// ── Crawler-beacon stats, via the ch10 STALE pattern (spec-004 FR-019) ───

	/**
	 * AI-crawler beacon read-back. Pure.
	 *
	 * The LOCAL facts (`enabled`, `provisioned`) always come from options and are
	 * always reported. The REMOTE facts (visit counts) come from the AI-Visibility
	 * payload, which is fetched through AtlioSEO_AI_Visibility::get_av_data() — so the
	 * 0.4.2 graceful-degradation contract applies verbatim: fresh cache, else live
	 * API, else last-known-good with `stale = true`, else nothing.
	 *
	 * When the remote side is unavailable, `available` is false and the counts are 0,
	 * but the local facts still render — the panel must never blank out because the
	 * network is down.
	 *
	 * @param bool           $enabled     Crawler tracking on.
	 * @param bool           $provisioned Ingest url/site_id/token all present.
	 * @param array|WP_Error $av          AI_Visibility::build_view() output, or a WP_Error.
	 * @param bool           $stale       Whether $av is a stale cached copy.
	 * @return array{feature:string,enabled:bool,provisioned:bool,available:bool,stale:bool,window:string,window_total:int,by_bot:array,status:string}
	 */
	public static function build_beacon_readback( bool $enabled, bool $provisioned, $av, bool $stale = false ): array {
		$available = is_array( $av ) && ! empty( $av['ok'] );

		$by_bot = [];
		if ( $available && isset( $av['crawler_by_bot'] ) && is_array( $av['crawler_by_bot'] ) ) {
			foreach ( $av['crawler_by_bot'] as $row ) {
				// Guard a lying wire shape: a payload may declare the key yet hand back
				// non-array rows (the repo's recurring wire-shape bug class).
				if ( ! is_array( $row ) ) {
					continue;
				}
				$by_bot[] = [
					'bot_name'     => isset( $row['bot_name'] ) && is_scalar( $row['bot_name'] ) ? (string) $row['bot_name'] : '',
					'visits'       => isset( $row['visits'] ) ? (int) $row['visits'] : 0,
					'last_seen_at' => isset( $row['last_seen_at'] ) && is_scalar( $row['last_seen_at'] ) ? (string) $row['last_seen_at'] : '',
				];
			}
		}

		if ( ! $enabled ) {
			$status = 'off';
		} elseif ( ! $provisioned ) {
			$status = 'unprovisioned';
		} else {
			$status = 'active';
		}

		return [
			'feature'      => 'beacon',
			'enabled'      => $enabled,
			'provisioned'  => $provisioned,
			'available'    => $available,
			'stale'        => $available && $stale,
			'window'       => ( $available && isset( $av['window'] ) && is_scalar( $av['window'] ) ) ? (string) $av['window'] : '',
			'window_total' => ( $available && isset( $av['crawler_total'] ) ) ? (int) $av['crawler_total'] : 0,
			'by_bot'       => $by_bot,
			'status'       => $status,
		];
	}

	/**
	 * Collect the beacon read-back from live state. WordPress boundary.
	 *
	 * NON-BLOCKING + NON-FATAL by construction, because collect_panel() is also called
	 * by AtlioSEO_Atlio_Manages::collect() and previously performed ZERO network I/O
	 * (REV1-14's sibling lesson was literally "settings page no longer blocks ~30s"):
	 *   - the remote fetch is skipped entirely unless the site is connected AND
	 *     crawler tracking is on — an unconnected site pays nothing;
	 *   - it goes through get_av_data(), which is transient-first;
	 *   - anything unexpected degrades to `available: false` rather than propagating.
	 *
	 * @return array
	 */
	public static function collect_beacon(): array {
		$enabled     = (bool) get_option( 'atlio_seo_enable_crawler_tracking', false );
		$provisioned = '' !== (string) get_option( 'atlio_seo_crawler_ingest_token', '' )
			&& '' !== (string) get_option( 'atlio_seo_crawler_ingest_url', '' )
			&& '' !== (string) get_option( 'atlio_seo_crawler_site_id', '' );
		$connected   = '' !== (string) get_option( 'atlio_seo_api_key', '' );

		if ( ! $connected || ! $enabled || ! class_exists( 'AtlioSEO_AI_Visibility' ) ) {
			return self::build_beacon_readback( $enabled, $provisioned, null, false );
		}

		$data  = AtlioSEO_AI_Visibility::get_av_data();
		$view  = AtlioSEO_AI_Visibility::build_view( $data['resp'], (bool) $data['stale'] );
		return self::build_beacon_readback( $enabled, $provisioned, $view, (bool) $data['stale'] );
	}

	// ── Readiness score (spec-004 FR-021/FR-022) ─────────────────────────────

	/**
	 * Score the site's AI-search readiness out of 100. PURE — it reads no options, so
	 * the rubric is directly unit-testable against the written table.
	 *
	 * THE RUBRIC IS NORMATIVE and lives in specs/004-geo-stack-wiring/spec.md §5. The
	 * test suite asserts against that table, so if this code and the table ever
	 * disagree the build fails. Do not tune a weight here without editing §5.
	 *
	 *   1. llms.txt            25  served & fresh 25 | served & stale 15 | none 0
	 *   2. Markdown twins      25  off 0 | on: round(25 * covered/total), total==0 → 25
	 *   3. AI-robots policy    20  inert 0 | ≥1 engine allowed 20 | block-only 10 | none 5
	 *   4. Crawler beacon      20  off 0 | unprovisioned 6 | 0 visits 12 | ≥1 visit 20
	 *   5. Twin discoverability 10 twins off 0 | llms.txt links twins 10 | else 5
	 *
	 * Bands: <40 needs-work, <70 partial, <90 good, else excellent.
	 *
	 * @param array $panel A collect_panel() view model.
	 * @return array{total:int,band:string,signals:array<int,array<string,mixed>>,hints:array<int,array<string,mixed>>}
	 */
	public static function score( array $panel ): array {
		$llms     = is_array( $panel['llms'] ?? null ) ? $panel['llms'] : [];
		$coverage = is_array( $panel['twin_coverage'] ?? null ) ? $panel['twin_coverage'] : [];
		$robots   = is_array( $panel['robots'] ?? null ) ? $panel['robots'] : [];
		$beacon   = is_array( $panel['beacon'] ?? null ) ? $panel['beacon'] : [];

		$signals = [
			self::score_llms( $llms ),
			self::score_twins( $coverage ),
			self::score_robots( $robots ),
			self::score_beacon( $beacon ),
			self::score_discoverability( $coverage, $llms ),
		];

		$total = 0;
		foreach ( $signals as $signal ) {
			$total += (int) $signal['points'];
		}
		$total = max( 0, min( 100, $total ) );

		// Hints, ordered by the points they would recover (largest first). A stable
		// sort keeps rubric order for equal gaps.
		$hints = [];
		foreach ( $signals as $index => $signal ) {
			$gap = (int) $signal['max'] - (int) $signal['points'];
			if ( $gap <= 0 || '' === (string) $signal['hint'] ) {
				continue;
			}
			$hints[] = [
				'key'      => $signal['key'],
				'label'    => $signal['label'],
				'recovers' => $gap,
				'hint'     => $signal['hint'],
				'order'    => $index,
			];
		}
		usort(
			$hints,
			static function ( array $a, array $b ): int {
				if ( $a['recovers'] === $b['recovers'] ) {
					return $a['order'] <=> $b['order'];
				}
				return $b['recovers'] <=> $a['recovers'];
			}
		);

		return [
			'total'   => $total,
			'band'    => self::score_band( $total ),
			'signals' => $signals,
			'hints'   => array_values( $hints ),
		];
	}

	/**
	 * The band a total falls in. Pure.
	 *
	 * @param int $total Score out of 100.
	 * @return string One of needs-work|partial|good|excellent.
	 */
	public static function score_band( int $total ): string {
		if ( $total < 40 ) {
			return 'needs-work';
		}
		if ( $total < 70 ) {
			return 'partial';
		}
		if ( $total < 90 ) {
			return 'good';
		}
		return 'excellent';
	}

	/**
	 * Rubric signal 1 — llms.txt (25).
	 *
	 * @param array $llms The llms read-back.
	 * @return array<string,mixed>
	 */
	private static function score_llms( array $llms ): array {
		$has   = ! empty( $llms['has_file'] );
		$stale = ! empty( $llms['stale'] );

		if ( ! $has ) {
			return self::signal( 'llms', __( 'llms.txt', 'searchchamp-seo' ), 0, 25, __( 'No llms.txt is served at the site root.', 'searchchamp-seo' ), __( 'Generate and publish an llms.txt so AI engines get a curated map of this site.', 'searchchamp-seo' ) );
		}
		if ( $stale ) {
			return self::signal( 'llms', __( 'llms.txt', 'searchchamp-seo' ), 15, 25, __( 'Served, but it has not been updated in over a week.', 'searchchamp-seo' ), __( 'Re-publish llms.txt so it reflects your current pages.', 'searchchamp-seo' ) );
		}
		return self::signal( 'llms', __( 'llms.txt', 'searchchamp-seo' ), 25, 25, __( 'Served and up to date.', 'searchchamp-seo' ), '' );
	}

	/**
	 * Rubric signal 2 — Markdown twins (25).
	 *
	 * @param array $coverage The twin-coverage read-back.
	 * @return array<string,mixed>
	 */
	private static function score_twins( array $coverage ): array {
		$label = __( 'Markdown twins', 'searchchamp-seo' );
		if ( empty( $coverage['enabled'] ) ) {
			return self::signal( 'twins', $label, 0, 25, __( 'Off — no .md mirror is served.', 'searchchamp-seo' ), __( 'Turn on Markdown Twins so AI crawlers can read clean Markdown instead of parsing your HTML.', 'searchchamp-seo' ) );
		}

		$total   = (int) ( $coverage['total'] ?? 0 );
		$covered = (int) ( $coverage['covered'] ?? 0 );

		if ( 0 === $total ) {
			// An empty site is not UNREADY. The panel still prints "0 of 0" — the
			// detail below says so explicitly, so nothing implies "100%".
			return self::signal( 'twins', $label, 25, 25, __( 'On. No eligible pages published yet.', 'searchchamp-seo' ), '' );
		}

		$points = (int) min( 25, round( 25 * $covered / $total ) );
		$detail = sprintf(
			/* translators: 1: covered page count, 2: total eligible pages. */
			__( 'On. %1$d of %2$d eligible pages have a Markdown twin.', 'searchchamp-seo' ),
			$covered,
			$total
		);
		$hint = ( $points >= 25 )
			? ''
			: __( 'Some published pages have no Markdown twin — check the exposed post types below.', 'searchchamp-seo' );

		return self::signal( 'twins', $label, $points, 25, $detail, $hint );
	}

	/**
	 * Rubric signal 3 — AI-robots policy (20).
	 *
	 * @param array $robots The robots read-back.
	 * @return array<string,mixed>
	 */
	private static function score_robots( array $robots ): array {
		$label = __( 'AI-robots policy', 'searchchamp-seo' );

		// Inert scores ZERO regardless of the policy: a physical robots.txt means the
		// web server answers /robots.txt directly and nothing we write is ever served.
		if ( ! empty( $robots['inert'] ) ) {
			return self::signal( 'robots', $label, 0, 20, __( 'Inert — a physical robots.txt at the site root means WordPress never serves robots.txt.', 'searchchamp-seo' ), __( 'Remove the physical robots.txt file (or merge the SearchChamp block into it by hand) so the AI-access rules take effect.', 'searchchamp-seo' ) );
		}

		$block = (string) ( $robots['block_text'] ?? '' );

		// Count only entries that could actually produce a directive. A row with no
		// token or an unrecognised directive renders nothing, so a policy consisting
		// entirely of such rows is "no usable policy", not "a block-only policy" —
		// scoring it as the latter would credit a policy that says nothing.
		$entries = [];
		foreach ( is_array( $robots['entries'] ?? null ) ? $robots['entries'] : [] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$token     = isset( $entry['token'] ) && is_scalar( $entry['token'] ) ? trim( (string) $entry['token'] ) : '';
			$directive = isset( $entry['directive'] ) && is_scalar( $entry['directive'] ) ? (string) $entry['directive'] : '';
			if ( '' === $token || ! in_array( $directive, AtlioSEO_Robots_Policy::VALID_DIRECTIVES, true ) ) {
				continue;
			}
			$entries[] = [
				'token'     => $token,
				'directive' => $directive,
			];
		}

		if ( empty( $entries ) ) {
			// Not zero: with no policy the WordPress default is permissive, so AI
			// crawlers are not blocked — it is simply unmanaged.
			return self::signal( 'robots', $label, 5, 20, __( 'No AI-access policy is set — the default WordPress robots.txt applies.', 'searchchamp-seo' ), __( 'Choose which AI engines may crawl this site using the per-engine controls below.', 'searchchamp-seo' ) );
		}

		$allowed = [];
		foreach ( $entries as $entry ) {
			if ( 'allow' === $entry['directive'] ) {
				$allowed[] = $entry['token'];
			}
		}

		if ( empty( $allowed ) ) {
			return self::signal( 'robots', $label, 10, 20, __( 'A policy is in force, but no AI engine is explicitly allowed.', 'searchchamp-seo' ), __( 'Allow at least one AI engine if you want this site to appear in AI answers.', 'searchchamp-seo' ) );
		}

		// Every allowed token must actually appear in the rendered block — an entry
		// dropped by the renderer's validation would otherwise be reported as active.
		foreach ( $allowed as $token ) {
			if ( false === strpos( $block, $token ) ) {
				return self::signal( 'robots', $label, 10, 20, __( 'A policy is set but at least one rule did not render into robots.txt.', 'searchchamp-seo' ), __( 'One or more bot rules were rejected as malformed — re-push the policy from SearchChamp.', 'searchchamp-seo' ) );
			}
		}

		return self::signal(
			'robots',
			$label,
			20,
			20,
			sprintf(
				/* translators: %d: number of allowed AI crawlers. */
				__( 'Active — %d AI crawler rule(s) allowed and rendering into robots.txt.', 'searchchamp-seo' ),
				count( $allowed )
			),
			''
		);
	}

	/**
	 * Rubric signal 4 — crawler beacon (20).
	 *
	 * @param array $beacon The beacon read-back.
	 * @return array<string,mixed>
	 */
	private static function score_beacon( array $beacon ): array {
		$label = __( 'AI-crawler beacon', 'searchchamp-seo' );

		if ( empty( $beacon['enabled'] ) ) {
			return self::signal( 'beacon', $label, 0, 20, __( 'Off — AI-bot visits are not being reported.', 'searchchamp-seo' ), __( 'Turn on AI Crawler Tracking to see which AI engines actually fetch your pages.', 'searchchamp-seo' ) );
		}
		if ( empty( $beacon['provisioned'] ) ) {
			return self::signal( 'beacon', $label, 6, 20, __( 'Enabled but not provisioned.', 'searchchamp-seo' ), __( 'Save the settings page with a valid Site Key to provision crawler reporting.', 'searchchamp-seo' ) );
		}

		$visits = (int) ( $beacon['window_total'] ?? 0 );
		if ( $visits > 0 ) {
			$detail = sprintf(
				/* translators: %d: number of AI-bot visits. */
				__( 'Active — %d AI-bot visit(s) recorded.', 'searchchamp-seo' ),
				$visits
			);
			// A STALE copy keeps the points it earned — the panel marks it stale
			// separately rather than silently scoring the site down while offline.
			return self::signal( 'beacon', $label, 20, 20, $detail, '' );
		}

		$detail = empty( $beacon['available'] )
			? __( 'Active locally. Visit counts are unavailable right now.', 'searchchamp-seo' )
			: __( 'Active, but no AI-bot visits recorded yet.', 'searchchamp-seo' );

		return self::signal( 'beacon', $label, 12, 20, $detail, __( 'No AI-bot visits yet. A full-page cache or CDN can also hide them — run the self-test above.', 'searchchamp-seo' ) );
	}

	/**
	 * Rubric signal 5 — twin discoverability (10).
	 *
	 * @param array $coverage The twin-coverage read-back.
	 * @param array $llms     The llms read-back.
	 * @return array<string,mixed>
	 */
	private static function score_discoverability( array $coverage, array $llms ): array {
		$label = __( 'Twin discoverability', 'searchchamp-seo' );

		if ( empty( $coverage['enabled'] ) ) {
			return self::signal( 'discoverability', $label, 0, 10, __( 'Markdown twins are off, so there is nothing to discover.', 'searchchamp-seo' ), __( 'Turn on Markdown Twins first.', 'searchchamp-seo' ) );
		}
		if ( ! empty( $llms['has_file'] ) && ! empty( $llms['has_twin_links'] ) ) {
			return self::signal( 'discoverability', $label, 10, 10, __( 'llms.txt links to the Markdown twins.', 'searchchamp-seo' ), '' );
		}
		return self::signal( 'discoverability', $label, 5, 10, __( 'Twins are served but llms.txt does not reference them.', 'searchchamp-seo' ), __( 'Re-publish llms.txt to include a Markdown link for every page.', 'searchchamp-seo' ) );
	}

	/**
	 * Build one score-signal row.
	 *
	 * @param string $key    Machine key.
	 * @param string $label  Display label.
	 * @param int    $points Points awarded.
	 * @param int    $max    Points available.
	 * @param string $detail What the panel shows.
	 * @param string $hint   Next step, or '' when nothing is owed.
	 * @return array<string,mixed>
	 */
	private static function signal( string $key, string $label, int $points, int $max, string $detail, string $hint ): array {
		return [
			'key'    => $key,
			'label'  => $label,
			'points' => $points,
			'max'    => $max,
			'detail' => $detail,
			'hint'   => $hint,
		];
	}

	// ── Self-test: cache detection + per-primitive evaluators (pure) ─────────

	/**
	 * Whether a normalised (lower-case-keyed) header map indicates a cache HIT.
	 * Pure — the WordPress-free core of the CDN/full-page-cache blindness check.
	 *
	 * @param array<string,string> $headers Lower-case header name => value.
	 * @return bool
	 */
	public static function detect_cache_headers( array $headers ): bool {
		foreach ( $headers as $name => $value ) {
			$name  = strtolower( (string) $name );
			$value = (string) $value;
			if ( 'age' === $name ) {
				if ( ctype_digit( trim( $value ) ) && (int) $value > 0 ) {
					return true;
				}
				continue;
			}
			if ( in_array( $name, self::CACHE_HEADERS, true ) && false !== stripos( $value, 'hit' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalise a wp_remote_get() return value into a probe the pure evaluators
	 * consume. WordPress boundary (uses the wp_remote_retrieve_* wrappers).
	 *
	 * @param array|WP_Error $response The wp_remote_get() result.
	 * @return array{ok:bool,code:int,content_type:string,robots_tag:string,body:string,cached:bool,error:string}
	 */
	public static function normalize_probe( $response ): array {
		if ( is_wp_error( $response ) ) {
			return [
				'ok'           => false,
				'code'         => 0,
				'content_type' => '',
				'robots_tag'   => '',
				'body'         => '',
				'cached'       => false,
				'error'        => $response->get_error_message(),
			];
		}

		$headers = [];
		foreach ( self::CACHE_HEADERS as $h ) {
			$headers[ $h ] = wp_remote_retrieve_header( $response, $h );
		}

		return [
			'ok'           => true,
			'code'         => wp_remote_retrieve_response_code( $response ),
			'content_type' => strtolower( wp_remote_retrieve_header( $response, 'content-type' ) ),
			'robots_tag'   => strtolower( wp_remote_retrieve_header( $response, 'x-robots-tag' ) ),
			'body'         => wp_remote_retrieve_body( $response ),
			'cached'       => self::detect_cache_headers( $headers ),
			'error'        => '',
		];
	}

	/**
	 * Evaluate the crawler-beacon primitive. Pure.
	 *
	 * A pass requires: tracking enabled, ingest provisioned, the self-fetch
	 * reached PHP with a 200, and it was NOT served from cache — because a cached
	 * response means WordPress never ran, so the beacon could not have fired.
	 *
	 * @param bool  $enabled     Crawler tracking on.
	 * @param bool  $provisioned Ingest url/site_id/token present.
	 * @param array $probe       Normalised self-fetch probe.
	 * @return array{primitive:string,label:string,pass:bool,cached:bool,detail:string}
	 */
	public static function evaluate_beacon( bool $enabled, bool $provisioned, array $probe ): array {
		$cached = ! empty( $probe['cached'] );
		if ( ! $enabled ) {
			return self::result( 'beacon', __( 'AI-crawler beacon', 'searchchamp-seo' ), false, $cached, __( 'AI Crawler Tracking is off — no beacon will fire.', 'searchchamp-seo' ) );
		}
		if ( ! $provisioned ) {
			return self::result( 'beacon', __( 'AI-crawler beacon', 'searchchamp-seo' ), false, $cached, __( 'Enabled but not provisioned — save settings with a valid Site Key.', 'searchchamp-seo' ) );
		}
		if ( empty( $probe['ok'] ) || 200 !== (int) $probe['code'] ) {
			return self::result( 'beacon', __( 'AI-crawler beacon', 'searchchamp-seo' ), false, $cached, __( 'Could not self-fetch the homepage as an AI bot.', 'searchchamp-seo' ) );
		}
		if ( $cached ) {
			return self::result( 'beacon', __( 'AI-crawler beacon', 'searchchamp-seo' ), false, true, __( 'The self-fetch was served from a full-page cache / CDN — WordPress never ran, so the beacon cannot fire for cached bot hits.', 'searchchamp-seo' ) );
		}
		return self::result( 'beacon', __( 'AI-crawler beacon', 'searchchamp-seo' ), true, false, __( 'The site ran PHP for an AI-bot request — the beacon path is live.', 'searchchamp-seo' ) );
	}

	/**
	 * Evaluate the Markdown-twin primitive. Pure.
	 *
	 * A pass requires twins enabled and the twin route resolving with a 200 that
	 * carries the twin system's signature (a text/markdown content-type or the
	 * `X-Robots-Tag: noindex` the twin + its sitemap always emit).
	 *
	 * @param bool  $enabled Markdown twins on.
	 * @param array $probe   Normalised self-fetch probe.
	 * @return array{primitive:string,label:string,pass:bool,cached:bool,detail:string}
	 */
	public static function evaluate_twin( bool $enabled, array $probe ): array {
		$cached = ! empty( $probe['cached'] );
		if ( ! $enabled ) {
			return self::result( 'twin', __( 'Markdown twin', 'searchchamp-seo' ), false, $cached, __( 'Markdown Twins is off — no .md mirror is served.', 'searchchamp-seo' ) );
		}
		if ( empty( $probe['ok'] ) || 200 !== (int) $probe['code'] ) {
			return self::result( 'twin', __( 'Markdown twin', 'searchchamp-seo' ), false, $cached, __( 'The Markdown-twin route did not resolve (no 200).', 'searchchamp-seo' ) );
		}
		$is_markdown = false !== strpos( (string) $probe['content_type'], 'markdown' );
		$is_twin_tag = false !== strpos( (string) $probe['robots_tag'], 'noindex' );
		if ( ! $is_markdown && ! $is_twin_tag ) {
			return self::result( 'twin', __( 'Markdown twin', 'searchchamp-seo' ), false, $cached, __( 'A page resolved but did not look like an SearchChamp twin (missing markdown content-type / noindex header).', 'searchchamp-seo' ) );
		}
		return self::result( 'twin', __( 'Markdown twin', 'searchchamp-seo' ), true, $cached, __( 'The Markdown-twin route resolves and serves a machine-readable mirror.', 'searchchamp-seo' ) );
	}

	/**
	 * Evaluate the AI-robots-policy primitive. Pure.
	 *
	 * With no policy pushed there is nothing to enforce (pass, informational).
	 * With a policy, the fetched robots.txt must carry the Atlio block and every
	 * expected bot token. A physical robots.txt file makes the filter inert.
	 *
	 * @param array    $probe           Normalised self-fetch probe of /robots.txt.
	 * @param bool     $inert           Whether a physical robots.txt short-circuits WP.
	 * @param string[] $expected_tokens Bot tokens the pushed policy names.
	 * @return array{primitive:string,label:string,pass:bool,cached:bool,detail:string}
	 */
	public static function evaluate_robots( array $probe, bool $inert, array $expected_tokens ): array {
		$cached = ! empty( $probe['cached'] );
		if ( $inert ) {
			return self::result( 'robots', __( 'AI-robots policy', 'searchchamp-seo' ), false, $cached, __( 'A physical robots.txt exists at the site root — WordPress never serves robots.txt, so SearchChamp rules are inert.', 'searchchamp-seo' ) );
		}
		if ( empty( $probe['ok'] ) || 200 !== (int) $probe['code'] ) {
			return self::result( 'robots', __( 'AI-robots policy', 'searchchamp-seo' ), false, $cached, __( 'Could not fetch robots.txt.', 'searchchamp-seo' ) );
		}
		if ( empty( $expected_tokens ) ) {
			return self::result( 'robots', __( 'AI-robots policy', 'searchchamp-seo' ), true, $cached, __( 'No AI-robots policy configured — the default WordPress robots.txt is in effect.', 'searchchamp-seo' ) );
		}
		$body       = (string) $probe['body'];
		$has_block  = false !== strpos( $body, '# BEGIN Atlio AI' );
		$missing    = [];
		foreach ( $expected_tokens as $tok ) {
			$tok = (string) $tok;
			if ( '' !== $tok && false === strpos( $body, $tok ) ) {
				$missing[] = $tok;
			}
		}
		if ( ! $has_block || ! empty( $missing ) ) {
			$detail = ! $has_block
				? __( 'The SearchChamp AI block is not present in the served robots.txt.', 'searchchamp-seo' )
				: sprintf(
					/* translators: %s: comma-separated bot tokens. */
					__( 'Robots.txt is served but missing rules for: %s.', 'searchchamp-seo' ),
					implode( ', ', $missing )
				);
			return self::result( 'robots', __( 'AI-robots policy', 'searchchamp-seo' ), false, $cached, $detail );
		}
		return self::result( 'robots', __( 'AI-robots policy', 'searchchamp-seo' ), true, $cached, __( 'The served robots.txt reflects the pushed AI-access policy.', 'searchchamp-seo' ) );
	}

	/**
	 * Evaluate the llms.txt primitive. Pure.
	 *
	 * A pass requires a 200 with a non-empty body at /llms.txt.
	 *
	 * @param array $probe Normalised self-fetch probe of /llms.txt.
	 * @return array{primitive:string,label:string,pass:bool,cached:bool,detail:string}
	 */
	public static function evaluate_llms( array $probe ): array {
		$cached = ! empty( $probe['cached'] );
		if ( empty( $probe['ok'] ) || 200 !== (int) $probe['code'] ) {
			return self::result( 'llms', __( 'llms.txt served', 'searchchamp-seo' ), false, $cached, __( 'No llms.txt is served (no 200 at /llms.txt). Generate and publish one below.', 'searchchamp-seo' ) );
		}
		if ( '' === trim( (string) $probe['body'] ) ) {
			return self::result( 'llms', __( 'llms.txt served', 'searchchamp-seo' ), false, $cached, __( 'llms.txt is reachable but empty.', 'searchchamp-seo' ) );
		}
		return self::result( 'llms', __( 'llms.txt served', 'searchchamp-seo' ), true, $cached, __( 'llms.txt is served at the site root.', 'searchchamp-seo' ) );
	}

	/**
	 * Build a per-primitive result row.
	 *
	 * @return array{primitive:string,label:string,pass:bool,cached:bool,detail:string}
	 */
	private static function result( string $primitive, string $label, bool $pass, bool $cached, string $detail ): array {
		return [
			'primitive' => $primitive,
			'label'     => $label,
			'pass'      => $pass,
			'cached'    => $cached,
			'detail'    => $detail,
		];
	}

	/**
	 * Run the full self-test: self-fetch the site as an AI bot on four surfaces
	 * and evaluate each primitive. WordPress boundary (uses wp_remote_get +
	 * option reads); the evaluation itself is delegated to the pure evaluators.
	 *
	 * @return array{results:array<int,array>,cache_warning:bool,ran_at:string}
	 */
	public static function run_self_test(): array {
		$enabled     = (bool) get_option( 'atlio_seo_enable_crawler_tracking', false );
		$provisioned = '' !== (string) get_option( 'atlio_seo_crawler_ingest_token', '' )
			&& '' !== (string) get_option( 'atlio_seo_crawler_ingest_url', '' )
			&& '' !== (string) get_option( 'atlio_seo_crawler_site_id', '' );

		// The `Atlio-SelfTest` token — NOT the URL — is what AtlioSEO_Crawler_Tracker
		// keys self-test detection on, so the advertised URL is free to track the
		// live brand domain. Pinned by CrawlerTrackerTest's UA fixtures.
		$self_test_ua = 'Atlio-SelfTest/1.0 (+https://searchchamp.com; GPTBot compatible)';

		$beacon_probe = self::normalize_probe( self::fetch( home_url( '/' ), $self_test_ua ) );
		$twin_probe   = self::normalize_probe( self::fetch( self::self_test_twin_url(), $self_test_ua ) );
		$robots_probe = self::normalize_probe( self::fetch( home_url( '/robots.txt' ), $self_test_ua ) );
		$llms_probe   = self::normalize_probe( self::fetch( home_url( '/llms.txt' ), $self_test_ua ) );

		$twins_enabled = AtlioSEO_Markdown_Twin::is_enabled();

		// effective_policy() — a locally-set policy must be self-tested too, and the
		// filter, the read-back and this check must all name the same authority.
		$expected_tokens = [];
		foreach ( AtlioSEO_Robots_Policy::effective_policy() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['token'] ) && is_scalar( $entry['token'] ) ) {
				$expected_tokens[] = (string) $entry['token'];
			}
		}
		$robots_inert = AtlioSEO_Robots_Policy::has_physical_robots_file();

		$results = [
			self::evaluate_beacon( $enabled, $provisioned, $beacon_probe ),
			self::evaluate_twin( $twins_enabled, $twin_probe ),
			self::evaluate_robots( $robots_probe, $robots_inert, $expected_tokens ),
			self::evaluate_llms( $llms_probe ),
		];

		$cache_warning = false;
		foreach ( $results as $r ) {
			if ( ! empty( $r['cached'] ) ) {
				$cache_warning = true;
				break;
			}
		}

		return [
			'results'       => $results,
			'cache_warning' => $cache_warning,
			'ran_at'        => gmdate( 'c' ),
		];
	}

	/**
	 * Choose a URL to probe the Markdown-twin route. Prefers a real eligible page
	 * (so the check exercises a genuine twin), falling back to the twin sitemap
	 * (a stable route that also proves the rewrite resolves).
	 *
	 * @return string
	 */
	public static function self_test_twin_url(): string {
		$types = AtlioSEO_Markdown_Twin::enabled_types();
		$ids   = get_posts(
			[
				'post_type'        => $types,
				'post_status'      => 'publish',
				'numberposts'      => 1,
				'has_password'     => false,
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
			]
		);
		if ( is_array( $ids ) && ! empty( $ids ) ) {
			$post = get_post( (int) $ids[0] );
			if ( is_object( $post ) ) {
				$url = AtlioSEO_Markdown_Twin::twin_url( $post );
				if ( is_string( $url ) && '' !== $url ) {
					return $url;
				}
			}
		}
		return home_url( '/' . AtlioSEO_Markdown_Twin::route_prefix() . '/' . AtlioSEO_Markdown_Twin::SITEMAP_SLUG . '.txt' );
	}

	/**
	 * Perform a single self-fetch with an AI-bot user-agent. Extracted so the
	 * self-test's HTTP boundary is a single, stubbable seam.
	 *
	 * @param string $url URL to fetch.
	 * @param string $ua  User-agent to present.
	 * @return array|WP_Error
	 */
	private static function fetch( string $url, string $ua ) {
		return wp_remote_get(
			$url,
			[
				'timeout'     => 8,
				'redirection' => 2,
				'user-agent'  => $ua,
				'headers'     => [ 'User-Agent' => $ua ],
			]
		);
	}

	// ── Local llms.txt generate / preview / serve ────────────────────────────

	/**
	 * Compose an llms.txt body from a site descriptor + a list of page entries.
	 * Deterministic + WordPress-free so it is directly unit-testable. Follows the
	 * llms.txt convention: an H1 site title, a blockquote summary, then a list of
	 * links under a "## Pages" heading.
	 *
	 * ── Markdown twins (spec-004 FR-007/FR-008) ───────────────────────────────────
	 * An entry may carry an optional `twin_url`, in which case the row advertises the
	 * machine-readable mirror alongside the canonical page. When `$twin_sitemap` is
	 * given, a `## Markdown twins` section names the sitemap so a crawler can
	 * enumerate every twin without guessing the prefix.
	 *
	 * With no `twin_url` on any entry and no `$twin_sitemap`, the output is
	 * BYTE-IDENTICAL to the pre-0.8.0 rendering (asserted directly by a test) — the
	 * twins-off path is provably untouched.
	 *
	 * NOTE: this composes the LOCALLY-generated file only. A body pushed by the
	 * platform is written verbatim by AtlioSEO_LlmsTxt_Receiver and must never be
	 * enriched here — the platform re-fingerprints the served bytes ~15 minutes after
	 * a push and auto-rolls-back on any interior drift.
	 *
	 * @param array       $site         ['title'=>..,'tagline'=>..,'url'=>..].
	 * @param array       $entries      Each ['title'=>..,'url'=>..,'excerpt'=>..,'twin_url'=>..].
	 * @param string|null $twin_sitemap Absolute URL of the twin sitemap, or null.
	 * @return string
	 */
	public static function compose_llms_txt( array $site, array $entries, ?string $twin_sitemap = null ): string {
		$title   = trim( (string) ( $site['title'] ?? '' ) );
		$tagline = trim( (string) ( $site['tagline'] ?? '' ) );
		$url     = trim( (string) ( $site['url'] ?? '' ) );
		if ( '' === $title ) {
			$title = $url !== '' ? $url : 'Website';
		}

		$lines   = [];
		$lines[] = '# ' . self::one_line( $title );
		$lines[] = '';
		if ( '' !== $tagline ) {
			$lines[] = '> ' . self::one_line( $tagline );
			$lines[] = '';
		}
		if ( '' !== $url ) {
			$lines[] = 'Website: ' . $url;
			$lines[] = '';
		}

		$rows = [];
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$e_title = self::one_line( (string) ( $entry['title'] ?? '' ) );
			$e_url   = trim( (string) ( $entry['url'] ?? '' ) );
			if ( '' === $e_title || '' === $e_url ) {
				continue;
			}
			$e_excerpt = self::one_line( (string) ( $entry['excerpt'] ?? '' ) );
			$row       = '- [' . $e_title . '](' . $e_url . ')';
			if ( '' !== $e_excerpt ) {
				$row .= ': ' . $e_excerpt;
			}
			// FR-007 — advertise the Markdown twin next to the canonical page. Passed
			// through one_line() like every other value so a hostile permalink cannot
			// break the Markdown link or inject a line.
			$e_twin = self::one_line( (string) ( $entry['twin_url'] ?? '' ) );
			if ( '' !== $e_twin ) {
				$row .= ' — Markdown: ' . $e_twin;
			}
			$rows[] = $row;
		}

		if ( ! empty( $rows ) ) {
			$lines[] = '## Pages';
			$lines[] = '';
			foreach ( $rows as $row ) {
				$lines[] = $row;
			}
			$lines[] = '';
		}

		$sitemap = self::one_line( (string) $twin_sitemap );
		if ( '' !== $sitemap ) {
			$lines[] = '## Markdown twins';
			$lines[] = '';
			$lines[] = 'Every page above is also served as Markdown at the same path under';
			$lines[] = 'a `.md` extension. Full list: ' . $sitemap;
			$lines[] = '';
		}

		return rtrim( implode( "\n", $lines ) ) . "\n";
	}

	/**
	 * Collapse whitespace/newlines to a single line (Markdown link text + list
	 * items must not contain raw newlines). Pure.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function one_line( string $value ): string {
		$value = (string) preg_replace( '/\s+/', ' ', $value );
		// Neutralise the few characters that would break a Markdown link.
		$value = str_replace( [ '[', ']' ], [ '(', ')' ], $value );
		return trim( $value );
	}

	/**
	 * Append an entry to a write log with FIFO capping. Pure — the shared shape
	 * used by both the receiver and local generation, so the read-back's
	 * "last push time" is accurate for either source.
	 *
	 * @param array $log   Existing log.
	 * @param array $entry New entry.
	 * @param int   $max   Max entries to keep.
	 * @return array
	 */
	public static function append_write_log( array $log, array $entry, int $max ): array {
		$log[] = $entry;
		if ( $max > 0 && count( $log ) > $max ) {
			$log = array_slice( $log, -$max );
		}
		return array_values( $log );
	}

	/**
	 * Gather the local site descriptor + eligible page entries for llms.txt.
	 * WordPress boundary (get_bloginfo / get_posts). Uses the same eligibility as
	 * the Markdown-twin engine so the two surfaces agree on what is public.
	 *
	 * @return array{site:array,entries:array}
	 */
	public static function collect_llms_data(): array {
		$site = [
			'title'   => (string) get_bloginfo( 'name' ),
			'tagline' => (string) get_bloginfo( 'description' ),
			'url'     => home_url( '/' ),
		];

		$types   = AtlioSEO_Markdown_Twin::enabled_types();
		$ids     = get_posts(
			[
				'post_type'        => $types,
				'post_status'      => 'publish',
				'numberposts'      => self::LLMS_MAX_ENTRIES,
				'has_password'     => false,
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
			]
		);
		$now     = time();
		$twins   = AtlioSEO_Markdown_Twin::is_enabled();
		$entries = [];
		foreach ( (array) $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! is_object( $post ) || ! AtlioSEO_Markdown_Twin::is_eligible( $post, $types, $now ) ) {
				continue;
			}
			$entry = [
				'title'   => (string) ( $post->post_title ?? '' ),
				'url'     => (string) get_permalink( $post ),
				'excerpt' => wp_strip_all_tags( (string) ( $post->post_excerpt ?? '' ) ),
			];
			// FR-008 — the twin URL comes from the twin engine's own builder, so it
			// round-trips through resolve(); never hand-built by concatenation. Only
			// when twins are ON, so llms.txt never links a route that would 404.
			if ( $twins ) {
				$twin_url = AtlioSEO_Markdown_Twin::twin_url( $post );
				if ( is_string( $twin_url ) && '' !== $twin_url ) {
					$entry['twin_url'] = $twin_url;
				}
			}
			$entries[] = $entry;
		}

		return [ 'site' => $site, 'entries' => $entries ];
	}

	/**
	 * The twin-sitemap URL to advertise in llms.txt, or null when twins are off.
	 *
	 * @return string|null
	 */
	public static function llms_twin_sitemap_url(): ?string {
		if ( ! AtlioSEO_Markdown_Twin::is_enabled() ) {
			return null;
		}
		return home_url(
			'/' . AtlioSEO_Markdown_Twin::route_prefix() . '/' . AtlioSEO_Markdown_Twin::SITEMAP_SLUG . '.txt'
		);
	}

	/**
	 * Generate the llms.txt body locally (collect + compose).
	 *
	 * @return string
	 */
	public static function generate_llms_txt(): string {
		$data = self::collect_llms_data();
		return self::compose_llms_txt( $data['site'], $data['entries'], self::llms_twin_sitemap_url() );
	}

	// ── Markdown-twin coverage (spec-004 FR-010) ─────────────────────────────

	/**
	 * Twin coverage over a caller-supplied post list. Pure.
	 *
	 * `total` counts every ELIGIBLE post (the honest denominator); `covered` counts
	 * those that additionally yield a twin URL — a front-page or path-less permalink
	 * has no twin, so it raises the denominator without raising the numerator.
	 *
	 * When the feature is OFF, `covered` and `percent` are 0 but `total` is still
	 * reported: "0 of 12" is the truth, whereas hiding the denominator would let the
	 * panel imply there is nothing to cover.
	 *
	 * `total === 0` yields `percent = 0` — the panel must print "0 of 0", never
	 * "100%" (the rubric handles the empty-site case separately, on purpose).
	 *
	 * @param bool     $enabled  Whether twins are on.
	 * @param array    $posts    WP_Post-like objects, each optionally carrying a
	 *                           precomputed `atlio_twin_url` string.
	 * @param string[] $types    Configured exposed post types.
	 * @param int      $now      Current unix time.
	 * @return array{feature:string,enabled:bool,covered:int,total:int,percent:int}
	 */
	public static function twin_coverage( bool $enabled, array $posts, array $types, int $now ): array {
		$total   = 0;
		$covered = 0;
		foreach ( $posts as $post ) {
			if ( ! is_object( $post ) || ! AtlioSEO_Markdown_Twin::is_eligible( $post, $types, $now ) ) {
				continue;
			}
			++$total;
			if ( $enabled && '' !== (string) ( $post->atlio_twin_url ?? '' ) ) {
				++$covered;
			}
		}
		return [
			'feature' => 'twin_coverage',
			'enabled' => $enabled,
			'covered' => $enabled ? $covered : 0,
			'total'   => $total,
			'percent' => ( $total > 0 && $enabled ) ? (int) round( 100 * $covered / $total ) : 0,
		];
	}

	/**
	 * Collect twin coverage from live state. WordPress boundary.
	 *
	 * Uses the SAME get_posts() shape as AtlioSEO_Markdown_Twin::build_sitemap() —
	 * same statuses, same password filter, same cap — so the panel's denominator can
	 * never disagree with what the twin sitemap actually lists.
	 *
	 * @return array{feature:string,enabled:bool,covered:int,total:int,percent:int}
	 */
	public static function collect_twin_coverage(): array {
		$enabled = AtlioSEO_Markdown_Twin::is_enabled();
		$types   = AtlioSEO_Markdown_Twin::enabled_types();
		$ids     = get_posts(
			[
				'post_type'        => $types,
				'post_status'      => 'publish',
				'numberposts'      => AtlioSEO_Markdown_Twin::SITEMAP_MAX,
				'has_password'     => false,
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
			]
		);

		$posts = [];
		foreach ( (array) $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! is_object( $post ) ) {
				continue;
			}
			$url                  = $enabled ? AtlioSEO_Markdown_Twin::twin_url( $post ) : null;
			$post->atlio_twin_url = is_string( $url ) ? $url : '';
			$posts[]              = $post;
		}

		return self::twin_coverage( $enabled, $posts, $types, time() );
	}

	/**
	 * Write a locally-generated llms.txt to the site root and record it in the
	 * shared write log (source: local), so the read-back "last generated" time is
	 * accurate. Uses WP_Filesystem for correct permission handling (mirrors the
	 * receiver's writer).
	 *
	 * @param string $content File contents.
	 * @return int|WP_Error Bytes written, or a WP_Error.
	 */
	public static function serve_llms_txt( string $content ) {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		global $wp_filesystem;
		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'unknown_io_error', __( 'Failed to initialise WP_Filesystem.', 'searchchamp-seo' ) );
		}

		$target = ABSPATH . 'llms.txt';
		if ( $wp_filesystem->exists( $target ) ) {
			if ( ! $wp_filesystem->is_writable( $target ) ) {
				return new WP_Error( 'permission_denied', __( 'llms.txt is not writable.', 'searchchamp-seo' ) );
			}
		} elseif ( ! $wp_filesystem->is_writable( ABSPATH ) ) {
			return new WP_Error( 'path_not_writable', __( 'WordPress root is not writable.', 'searchchamp-seo' ) );
		}

		$ok = $wp_filesystem->put_contents( $target, $content, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : false );
		if ( false === $ok ) {
			return new WP_Error( 'unknown_io_error', __( 'Could not write llms.txt.', 'searchchamp-seo' ) );
		}

		$log   = get_option( self::LLMS_WRITE_LOG_OPTION, [] );
		$log   = is_array( $log ) ? $log : [];
		$entry = [
			'version_id'    => 'local-' . gmdate( 'YmdHis' ),
			'written_at'    => gmdate( 'c' ),
			'content_hash'  => hash( 'sha256', $content ),
			'bytes_written' => strlen( $content ),
			'source'        => 'local',
		];
		update_option( self::LLMS_WRITE_LOG_OPTION, self::append_write_log( $log, $entry, self::LLMS_WRITE_LOG_MAX ), false );

		return strlen( $content );
	}

	/**
	 * Read the currently-served llms.txt file contents ('' when absent).
	 *
	 * @return string
	 */
	public static function current_llms_txt(): string {
		$target = ABSPATH . 'llms.txt';
		if ( ! is_readable( $target ) ) {
			return '';
		}
		return (string) file_get_contents( $target );
	}

	// ── Post-connect GEO nudge (per-user dismissible) ────────────────────────

	/**
	 * Whether ANY of the toggle-able GEO features is still off. Pure.
	 *
	 * @param bool $crawler  Crawler tracking on.
	 * @param bool $twins    Markdown twins on.
	 * @param bool $indexnow IndexNow on.
	 * @return bool
	 */
	public static function any_geo_feature_off( bool $crawler, bool $twins, bool $indexnow ): bool {
		return ! ( $crawler && $twins && $indexnow );
	}

	/**
	 * Whether the post-connect "turn on GEO features" nudge should render. Pure so
	 * the per-user dismissal gate is unit-testable: show only when the site is
	 * connected, at least one GEO feature is off, and this user has not dismissed
	 * it (anti-nag: persistent per-user dismissal, never per-screen).
	 *
	 * @param bool $connected   Whether a Site Key is stored.
	 * @param bool $any_geo_off Whether any GEO feature is still off.
	 * @param bool $dismissed   Whether the current user dismissed the nudge.
	 * @return bool
	 */
	public static function should_show_geo_nudge( bool $connected, bool $any_geo_off, bool $dismissed ): bool {
		return $connected && $any_geo_off && ! $dismissed;
	}

	/**
	 * Whether the GEO nudge may render on this screen. Pure.
	 *
	 * wordpress.org review round 1 (2026-08-24, item 1) named this notice as the
	 * likeliest Guideline 11 trigger, and it was right: the nudge described
	 * features the admin had not turned on, and it did so on EVERY admin screen.
	 *
	 * It is kept rather than deleted because it points at four things this plugin
	 * already does for free — Markdown twins, llms.txt, an AI-robots policy and
	 * AI-crawler tracking, all shipped and all off by default — so an admin who
	 * never opens the panel never discovers them. What changed is the reach: it
	 * now renders ONLY on this plugin's own admin pages (and not on the AI Search
	 * Readiness panel itself, which already shows the toggles). It advertises no
	 * paid tier, it is dismissible, and the dismissal persists per user.
	 *
	 * Degrades CLOSED: an unresolvable screen renders nothing.
	 *
	 * @param string $screen_id WP_Screen::$id.
	 * @return bool
	 */
	public static function screen_allows_geo_nudge( string $screen_id ): bool {
		if ( '' === $screen_id ) {
			return false;
		}
		// The panel itself surfaces every toggle; nudging there is noise. Checked
		// FIRST because the readiness slug contains the menu slug.
		if ( false !== strpos( $screen_id, self::PAGE_SLUG ) ) {
			return false;
		}
		if ( ! class_exists( 'AtlioSEO_Admin' ) || ! method_exists( 'AtlioSEO_Admin', 'screen_belongs_to_plugin' ) ) {
			return false;
		}
		return AtlioSEO_Admin::screen_belongs_to_plugin( $screen_id );
	}

	/**
	 * The current screen id, or '' when it cannot be determined.
	 *
	 * @return string
	 */
	private static function current_screen_id(): string {
		if ( class_exists( 'AtlioSEO_Admin' ) && method_exists( 'AtlioSEO_Admin', 'current_screen_id' ) ) {
			return AtlioSEO_Admin::current_screen_id();
		}
		return '';
	}

	/**
	 * WordPress-facing gate: is the GEO nudge active for the current user/site?
	 *
	 * @return bool
	 */
	public static function geo_nudge_active(): bool {
		$connected = '' !== (string) get_option( 'atlio_seo_api_key', '' );
		$any_off   = self::any_geo_feature_off(
			(bool) get_option( 'atlio_seo_enable_crawler_tracking', false ),
			(bool) get_option( 'atlio_seo_ai_crawler_enabled', false ),
			(bool) get_option( 'atlio_seo_enable_indexnow', false )
		);
		$user_id   = get_current_user_id();
		$dismissed = $user_id > 0 && '' !== (string) get_user_meta( $user_id, self::NUDGE_DISMISS_META, true );
		return self::should_show_geo_nudge( $connected, $any_off, $dismissed );
	}

	/**
	 * Render the dismissible post-connect nudge on THIS PLUGIN'S OWN admin screens
	 * (except the Readiness panel itself, which already surfaces the toggles).
	 * The dismiss "x" is wired by assets/js/admin-notice.js (no inline <script>).
	 *
	 * Scoped from "any admin screen" to "our screens" for wordpress.org review
	 * round 1, item 1 — see screen_allows_geo_nudge() for the reasoning.
	 */
	public static function maybe_show_geo_nudge(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::screen_allows_geo_nudge( self::current_screen_id() ) ) {
			return;
		}
		if ( ! self::geo_nudge_active() ) {
			return;
		}
		$panel_url     = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$dismiss_nonce = wp_create_nonce( 'atlio_seo_dismiss_geo_nudge' );
		?>
		<div class="notice notice-info is-dismissible atlio-geo-nudge" id="atlio-geo-nudge" data-dismiss-nonce="<?php echo esc_attr( $dismiss_nonce ); ?>">
			<p>
				<strong><?php esc_html_e( 'Make this site AI-search ready.', 'searchchamp-seo' ); ?></strong>
				<?php esc_html_e( 'SearchChamp can serve Markdown twins, an llms.txt, an AI-robots policy, and track AI crawlers — they are off by default.', 'searchchamp-seo' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $panel_url ); ?>" data-testid="atlio-geo-nudge-cta"><?php esc_html_e( 'Open AI Search Readiness', 'searchchamp-seo' ); ?></a>
			</p>
		</div>
		<?php
	}

	// ── AJAX endpoints ───────────────────────────────────────────────────────

	public static function ajax_self_test(): void {
		check_ajax_referer( 'atlio_seo_readiness_self_test', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}
		wp_send_json_success( self::run_self_test() );
	}

	public static function ajax_llms_preview(): void {
		check_ajax_referer( 'atlio_seo_readiness_llms_preview', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}
		$content = self::generate_llms_txt();
		wp_send_json_success( [ 'content' => $content, 'bytes' => strlen( $content ) ] );
	}

	public static function ajax_llms_serve(): void {
		check_ajax_referer( 'atlio_seo_readiness_llms_serve', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}
		$content = self::generate_llms_txt();
		$result  = self::serve_llms_txt( $content );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		wp_send_json_success(
			[
				'bytes'      => (int) $result,
				'url'        => home_url( '/llms.txt' ),
				'written_at' => gmdate( 'c' ),
			]
		);
	}

	/**
	 * Persist the per-engine AI-robots choices (spec-004 FR-015/FR-016/FR-017).
	 *
	 * Order of checks is load-bearing:
	 *   1. capability  — `manage_options`, the same grade every sibling handler requires;
	 *   2. nonce       — check_admin_referer();
	 *   3. Atlio-managed re-check — SERVER-SIDE. The form renders its inputs `disabled`
	 *      when Atlio manages the policy, but a `disabled` attribute is presentation,
	 *      never an authorization control: anyone can POST the form directly. Without
	 *      this re-check the lock would be cosmetic.
	 *
	 * Writes a sanitised ARRAY (never raw JSON text) to the LOCAL option, so a pushed
	 * policy is never mutated by a local edit.
	 *
	 * @return void
	 */
	public static function handle_robots_engines_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'searchchamp-seo' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::ROBOTS_ENGINES_ACTION );

		if ( AtlioSEO_Robots_Policy::is_atlio_managed() ) {
			// Refuse WITHOUT writing. The disabled inputs are not the control.
			self::redirect_to_panel( 'atlio-managed' );
			return;
		}

		$state = [];
		foreach ( AtlioSEO_AI_Engines::engines() as $engine ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
			$raw               = isset( $_POST['atlio_engine'][ $engine ] ) ? sanitize_key( wp_unslash( $_POST['atlio_engine'][ $engine ] ) ) : 'unset';
			$state[ $engine ] = in_array( $raw, AtlioSEO_Robots_Policy::ENGINE_STATES, true ) ? $raw : 'unset';
		}

		AtlioSEO_Robots_Policy::update_local_policy(
			AtlioSEO_Robots_Policy::policy_from_engine_state( $state )
		);

		// The robots block is composed at request time from the option, but the twin
		// rewrite rules are not involved, so no flush is needed here.
		self::redirect_to_panel( 'saved' );
	}

	/**
	 * Redirect back to the panel with a status flag. Extracted so the handler has one
	 * exit path and so tests can stub it.
	 *
	 * @param string $status Status slug for the notice.
	 * @return void
	 */
	private static function redirect_to_panel( string $status ): void {
		$url = add_query_arg(
			[
				'page'                => self::PAGE_SLUG,
				'atlio_robots_status' => $status,
			],
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		// Guard for the unit tier, where wp_safe_redirect is a no-op stub.
		if ( ! defined( 'ATLIO_SEO_TESTS_DIR' ) ) {
			exit;
		}
	}

	public static function ajax_dismiss_geo_nudge(): void {
		check_ajax_referer( 'atlio_seo_dismiss_geo_nudge', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::NUDGE_DISMISS_META, 1 );
		}
		wp_send_json_success();
	}

	// ── Render (no inline <script>/<style>) ──────────────────────────────────

	/**
	 * Collect the full read-back view model from wp_options. WordPress boundary;
	 * every piece of assembly is delegated to the pure builders above.
	 *
	 * spec-004 adds `twin_coverage`, `beacon` and `score`. `$with_beacon = false` skips
	 * the ONLY part of this method that can touch the network, so
	 * AtlioSEO_Atlio_Manages (which shares this collector and previously performed zero
	 * HTTP) keeps its original cost.
	 *
	 * @param bool $with_beacon Whether to collect the remote crawler-beacon stats.
	 * @return array<string,array>
	 */
	public static function collect_panel( bool $with_beacon = true ): array {
		$provisioned = '' !== (string) get_option( 'atlio_seo_crawler_ingest_token', '' )
			&& '' !== (string) get_option( 'atlio_seo_crawler_ingest_url', '' )
			&& '' !== (string) get_option( 'atlio_seo_crawler_site_id', '' );

		$log = get_option( self::LLMS_WRITE_LOG_OPTION, [] );
		$log = is_array( $log ) ? $log : [];

		$indexnow_log = get_option( 'atlio_seo_indexnow_log', [] );
		$indexnow_log = is_array( $indexnow_log ) ? $indexnow_log : [];

		$panel = [
			'crawler'  => self::build_crawler_readback(
				(bool) get_option( 'atlio_seo_enable_crawler_tracking', false ),
				$provisioned
			),
			// effective_policy() (not get_policy()) so a locally-set policy is read back
			// too — the same authority append_ai_policy() and the self-test use.
			'robots'   => self::build_robots_readback(
				AtlioSEO_Robots_Policy::effective_policy(),
				AtlioSEO_Robots_Policy::has_physical_robots_file(),
				AtlioSEO_Robots_Policy::twin_config()
			),
			'sameas'   => self::build_sameas_readback(
				AtlioSEO_Schema::read_same_as_option(),
				(string) get_option( 'atlio_schema_wikidata_qid', '' )
			),
			'markdown' => self::build_markdown_readback(
				AtlioSEO_Markdown_Twin::is_enabled(),
				AtlioSEO_Markdown_Twin::route_prefix(),
				AtlioSEO_Markdown_Twin::enabled_types(),
				self::vendor_available()
			),
			'indexnow' => self::build_indexnow_readback(
				(bool) get_option( 'atlio_seo_enable_indexnow', false ),
				AtlioSEO_IndexNow_Publisher::key_location(),
				$indexnow_log
			),
			'llms'     => self::build_llms_readback(
				self::current_llms_txt(),
				self::latest_write_log_entry( $log )
			),
			// The exact capability set this plugin reports to the platform on the
			// signed capabilities route (spec-003 FR-023). Read from the SAME
			// AtlioSEO_Capabilities::report() the route serves, so the admin screen
			// can never drift from what the platform is actually told.
			'capabilities' => class_exists( 'AtlioSEO_Capabilities' )
				? ( AtlioSEO_Capabilities::report()['capabilities'] ?? [] )
				: [],
			// spec-004 — the twin coverage number the panel + rubric signal 2 use.
			'twin_coverage' => self::collect_twin_coverage(),
		];

		// The one network-touching signal. Skipped entirely when the caller opts out.
		$panel['beacon'] = $with_beacon
			? self::collect_beacon()
			: self::build_beacon_readback(
				(bool) get_option( 'atlio_seo_enable_crawler_tracking', false ),
				$provisioned,
				null,
				false
			);

		// Derived last, from the assembled read-backs, so the score can never disagree
		// with what the panel shows.
		$panel['score'] = self::score( $panel );

		return $panel;
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$api_key      = (string) get_option( 'atlio_seo_api_key', '' );
		$panel        = self::collect_panel();
		$settings_url = admin_url( 'admin.php?page=atlio-seo' );
		$md           = $panel['markdown'];
		$prefix       = (string) get_option( AtlioSEO_Markdown_Twin::OPT_PREFIX, AtlioSEO_Markdown_Twin::DEFAULT_PREFIX );
		$active_types = AtlioSEO_Markdown_Twin::enabled_types();
		$all_types    = function_exists( 'get_post_types' ) ? get_post_types( [ 'public' => true ], 'names' ) : [ 'post', 'page' ];
		$all_types    = is_array( $all_types ) ? array_values( array_map( 'strval', $all_types ) ) : [ 'post', 'page' ];
		?>
		<div class="wrap atlio-seo-admin atlio-readiness">
			<h1 class="atlio-seo-title"><?php esc_html_e( 'AI Search Readiness', 'searchchamp-seo' ); ?></h1>
			<p class="description atlio-readiness__lede">
				<?php esc_html_e( 'Everything that makes this site legible to AI search — Markdown twins, llms.txt, an AI-robots policy, and AI-crawler tracking — in one place. Turn each on, see exactly what is active, and run a one-click self-test.', 'searchchamp-seo' ); ?>
			</p>

			<?php if ( '' === $api_key ) : ?>
				<div class="notice notice-warning" data-testid="atlio-readiness-unconnected">
					<p>
						<?php
						printf(
							/* translators: %s: settings link */
							esc_html__( 'Connect this site in %s to provision AI-crawler tracking and unlock the GEO features.', 'searchchamp-seo' ),
							'<a href="' . esc_url( $settings_url ) . '" data-testid="atlio-readiness-settings-link">' . esc_html__( 'SearchChamp SEO settings', 'searchchamp-seo' ) . '</a>'
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php self::render_robots_notice(); ?>

			<!-- AI Search Readiness score (spec-004 FR-021/FR-022) -->
			<?php
			$score = is_array( $panel['score'] ?? null ) ? $panel['score'] : self::score( $panel );
			?>
			<div class="atlio-card atlio-readiness-score" data-testid="atlio-readiness-score-card">
				<div class="atlio-card__header">
					<h2 class="atlio-card__title"><?php esc_html_e( 'AI Search Readiness score', 'searchchamp-seo' ); ?></h2>
					<span class="atlio-badge <?php echo esc_attr( self::band_badge_class( (string) $score['band'] ) ); ?>" data-testid="atlio-readiness-band">
						<?php echo esc_html( self::band_label( (string) $score['band'] ) ); ?>
					</span>
				</div>
				<p class="atlio-readiness-score__total" data-testid="atlio-readiness-total">
					<?php
					printf(
						/* translators: %d: readiness score out of 100. */
						esc_html__( '%d / 100', 'searchchamp-seo' ),
						(int) $score['total']
					);
					?>
				</p>
				<div class="atlio-table-scroll">
				<table class="widefat striped atlio-readiness-signals" data-testid="atlio-readiness-signals">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Signal', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Points', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Status', 'searchchamp-seo' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $score['signals'] as $signal ) : ?>
							<tr data-testid="atlio-readiness-signal-<?php echo esc_attr( (string) $signal['key'] ); ?>">
								<td><strong><?php echo esc_html( (string) $signal['label'] ); ?></strong></td>
								<td><?php echo esc_html( $signal['points'] . ' / ' . $signal['max'] ); ?></td>
								<td><?php echo esc_html( (string) $signal['detail'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<?php if ( ! empty( $score['hints'] ) ) : ?>
					<h3><?php esc_html_e( 'Next steps', 'searchchamp-seo' ); ?></h3>
					<ol class="atlio-list atlio-readiness-hints" data-testid="atlio-readiness-hints">
						<?php foreach ( $score['hints'] as $hint ) : ?>
							<li data-testid="atlio-readiness-hint-<?php echo esc_attr( (string) $hint['key'] ); ?>">
								<?php echo esc_html( (string) $hint['hint'] ); ?>
								<span class="atlio-readiness-hints__gain">
									<?php
									printf(
										/* translators: %d: points this step would recover. */
										esc_html__( '(+%d)', 'searchchamp-seo' ),
										(int) $hint['recovers']
									);
									?>
								</span>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php else : ?>
					<p class="description" data-testid="atlio-readiness-no-hints"><?php esc_html_e( 'Every readiness signal is satisfied. Nothing to do.', 'searchchamp-seo' ); ?></p>
				<?php endif; ?>
				<p class="description">
					<?php esc_html_e( 'Scoring rubric: llms.txt 25, Markdown twins 25, AI-robots policy 20, AI-crawler beacon 20, twin discoverability 10.', 'searchchamp-seo' ); ?>
				</p>
			</div>

			<!-- Self-test -->
			<div class="atlio-card" data-testid="atlio-readiness-selftest-card">
				<div class="atlio-card__header">
					<h2 class="atlio-card__title"><?php esc_html_e( 'One-click self-test', 'searchchamp-seo' ); ?></h2>
				</div>
				<p class="description"><?php esc_html_e( 'Fetch this site as an AI bot and confirm each primitive end-to-end: the crawler beacon fires, a Markdown twin resolves, robots.txt allows the intended bots, and llms.txt is served. Also flags when a full-page cache / CDN serves the request (which hides bot hits).', 'searchchamp-seo' ); ?></p>
				<button type="button" class="button button-primary" id="atlio-run-selftest" data-testid="atlio-run-selftest"><?php esc_html_e( 'Run self-test', 'searchchamp-seo' ); ?></button>
				<span id="atlio-selftest-status" class="atlio-inline-status" role="status" aria-live="polite" data-testid="atlio-selftest-status"></span>
				<div id="atlio-selftest-results" class="atlio-selftest-results" data-testid="atlio-selftest-results" hidden></div>
			</div>

			<!-- AI Crawler Tracking -->
			<?php self::render_feature_row(
				__( 'AI Crawler Tracking', 'searchchamp-seo' ),
				'crawler',
				$panel['crawler']['status'],
				$settings_url
			); ?>
			<div class="atlio-readback" data-testid="atlio-readback-crawler">
				<p class="description">
					<?php
					if ( 'active' === $panel['crawler']['status'] ) {
						esc_html_e( 'Reporting AI-bot visits to SearchChamp. Note: full-page caches / CDNs can hide some hits — run the self-test to check.', 'searchchamp-seo' );
					} elseif ( 'unprovisioned' === $panel['crawler']['status'] ) {
						esc_html_e( 'Enabled but not provisioned — save settings with a valid Site Key.', 'searchchamp-seo' );
					} else {
						esc_html_e( 'Off — AI-bot visits are not being reported.', 'searchchamp-seo' );
					}
					?>
				</p>

				<!-- Beacon stats, with the 0.4.2 STALE fallback (spec-004 FR-019) -->
				<?php $beacon = is_array( $panel['beacon'] ?? null ) ? $panel['beacon'] : []; ?>
				<div class="atlio-beacon-stats" data-testid="atlio-readback-beacon">
					<?php if ( ! empty( $beacon['stale'] ) ) : ?>
						<span class="atlio-badge atlio-badge--pending" data-testid="atlio-beacon-stale-badge">
							<?php esc_html_e( 'Showing cached data (offline)', 'searchchamp-seo' ); ?>
						</span>
					<?php endif; ?>

					<?php if ( empty( $beacon['available'] ) ) : ?>
						<p class="description" data-testid="atlio-beacon-unavailable">
							<?php esc_html_e( 'Visit counts are unavailable right now — SearchChamp could not be reached and nothing is cached for this site. Everything else on this page is read from WordPress and is still accurate.', 'searchchamp-seo' ); ?>
						</p>
					<?php else : ?>
						<p class="description" data-testid="atlio-beacon-total">
							<?php
							printf(
								/* translators: 1: visit count, 2: rolling window like 30d. */
								esc_html( _n( '%1$d AI-bot visit in the last %2$s.', '%1$d AI-bot visits in the last %2$s.', (int) $beacon['window_total'], 'searchchamp-seo' ) ),
								(int) $beacon['window_total'],
								esc_html( '' !== (string) $beacon['window'] ? (string) $beacon['window'] : '30d' )
							);
							?>
						</p>
						<?php if ( ! empty( $beacon['by_bot'] ) ) : ?>
							<div class="atlio-table-scroll">
							<table class="widefat striped" data-testid="atlio-beacon-by-bot">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Bot', 'searchchamp-seo' ); ?></th>
										<th><?php esc_html_e( 'Visits', 'searchchamp-seo' ); ?></th>
										<th><?php esc_html_e( 'Last seen', 'searchchamp-seo' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $beacon['by_bot'] as $bot ) : ?>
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
					<?php endif; ?>
				</div>
			</div>

			<!-- Markdown Twins (editable prefix + post types) -->
			<?php self::render_feature_row(
				__( 'Markdown Twins', 'searchchamp-seo' ),
				'markdown',
				$md['enabled'] ? 'on' : 'off',
				$settings_url
			); ?>
			<div class="atlio-readback" data-testid="atlio-readback-markdown">
				<?php $cov = is_array( $panel['twin_coverage'] ?? null ) ? $panel['twin_coverage'] : []; ?>
				<p class="description" data-testid="atlio-twin-coverage">
					<?php
					printf(
						/* translators: 1: pages with a twin, 2: total eligible pages, 3: percentage. */
						esc_html__( 'Coverage: %1$d of %2$d eligible pages have a Markdown twin (%3$d%%).', 'searchchamp-seo' ),
						(int) ( $cov['covered'] ?? 0 ),
						(int) ( $cov['total'] ?? 0 ),
						(int) ( $cov['percent'] ?? 0 )
					);
					?>
					<?php if ( ! empty( $cov['enabled'] ) && 0 === (int) ( $cov['total'] ?? 0 ) ) : ?>
						<?php esc_html_e( 'No eligible pages are published yet.', 'searchchamp-seo' ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $md['vendor_warning'] ) : ?>
					<div class="notice notice-warning inline" data-testid="atlio-markdown-vendor-warning">
						<p><?php esc_html_e( 'The Markdown converter library (Composer vendor/) is missing, so every twin is being served as flattened plain text instead of structured Markdown. Run "composer install --no-dev" and redeploy.', 'searchchamp-seo' ); ?></p>
					</div>
				<?php endif; ?>
				<form method="post" action="options.php" class="atlio-twins-form">
					<?php settings_fields( self::OPTION_GROUP ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="atlio_seo_ai_crawler_prefix"><?php esc_html_e( 'Route prefix', 'searchchamp-seo' ); ?></label></th>
							<td>
								<code>/</code><input type="text" name="<?php echo esc_attr( AtlioSEO_Markdown_Twin::OPT_PREFIX ); ?>" id="atlio_seo_ai_crawler_prefix" value="<?php echo esc_attr( $prefix ); ?>" class="regular-text" data-testid="atlio-twins-prefix" /><code>/&lt;path&gt;.md</code>
								<p class="description"><?php esc_html_e( 'The URL prefix twins are served under. Changing it re-flushes the rewrite rules automatically.', 'searchchamp-seo' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Exposed post types', 'searchchamp-seo' ); ?></th>
							<td>
								<fieldset data-testid="atlio-twins-post-types">
									<?php foreach ( $all_types as $type ) : ?>
										<?php if ( in_array( $type, AtlioSEO_Markdown_Twin::FORBIDDEN_TYPES, true ) ) { continue; } ?>
										<label class="atlio-checkbox-row">
											<input type="checkbox" name="<?php echo esc_attr( AtlioSEO_Markdown_Twin::OPT_TYPES ); ?>[]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, $active_types, true ) ); ?> />
											<?php echo esc_html( $type ); ?>
										</label>
									<?php endforeach; ?>
								</fieldset>
								<p class="description"><?php esc_html_e( 'Which content types get a Markdown twin. Defaults to posts and pages.', 'searchchamp-seo' ); ?></p>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Save twin settings', 'searchchamp-seo' ), 'secondary', 'submit', true, [ 'data-testid' => 'atlio-twins-save' ] ); ?>
				</form>
			</div>

			<!-- IndexNow -->
			<?php self::render_feature_row(
				__( 'IndexNow', 'searchchamp-seo' ),
				'indexnow',
				$panel['indexnow']['enabled'] ? 'on' : 'off',
				$settings_url
			); ?>
			<div class="atlio-readback" data-testid="atlio-readback-indexnow">
				<?php if ( '' !== $panel['indexnow']['key_location'] ) : ?>
					<p class="description"><?php esc_html_e( 'Key file:', 'searchchamp-seo' ); ?> <code data-testid="atlio-indexnow-keyloc"><?php echo esc_html( $panel['indexnow']['key_location'] ); ?></code></p>
				<?php endif; ?>
				<p class="description">
					<?php
					printf(
						/* translators: 1: success count, 2: retrying count, 3: failed count */
						esc_html__( 'Submission log: %1$d succeeded, %2$d retrying, %3$d failed.', 'searchchamp-seo' ),
						(int) $panel['indexnow']['counts']['success'],
						(int) $panel['indexnow']['counts']['retrying'],
						(int) $panel['indexnow']['counts']['failed']
					);
					?>
				</p>
				<?php if ( ! empty( $panel['indexnow']['recent'] ) ) : ?>
					<div class="atlio-table-scroll">
					<table class="widefat striped" data-testid="atlio-indexnow-log">
						<thead><tr>
							<th><?php esc_html_e( 'URL', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Status', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Code', 'searchchamp-seo' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $panel['indexnow']['recent'] as $row ) : ?>
								<tr>
									<td><?php echo esc_html( $row['url'] ); ?></td>
									<td><?php echo esc_html( $row['status'] ); ?></td>
									<td><?php echo esc_html( (string) $row['code'] ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				<?php endif; ?>
			</div>

			<!-- AI-robots policy -->
			<div class="atlio-feature-head">
				<h2 data-testid="atlio-feature-robots"><?php esc_html_e( 'AI-robots policy', 'searchchamp-seo' ); ?></h2>
				<?php echo self::status_badge_html( $panel['robots']['active'] ? 'on' : ( $panel['robots']['inert'] ? 'inert' : 'off' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
			<div class="atlio-readback" data-testid="atlio-readback-robots">
				<?php if ( $panel['robots']['inert'] ) : ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'A physical robots.txt file exists at the site root — WordPress never serves robots.txt, so any pushed AI-access rules are inert. Remove the physical file or merge the rules manually.', 'searchchamp-seo' ); ?></p></div>
				<?php endif; ?>
				<?php if ( '' !== $panel['robots']['block_text'] ) : ?>
					<p class="description"><?php esc_html_e( 'Active robots.txt block (pushed from SearchChamp):', 'searchchamp-seo' ); ?></p>
					<pre class="atlio-code-block" data-testid="atlio-robots-block"><?php echo esc_html( $panel['robots']['block_text'] ); ?></pre>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'No AI-robots policy has been pushed from SearchChamp yet.', 'searchchamp-seo' ); ?></p>
				<?php endif; ?>
				<?php self::render_engine_toggles( $panel ); ?>

				<?php if ( $panel['sameas']['configured'] ) : ?>
					<p class="description"><?php esc_html_e( 'Entity links (schema sameAs):', 'searchchamp-seo' ); ?></p>
					<ul class="atlio-list" data-testid="atlio-sameas-list">
						<?php foreach ( $panel['sameas']['same_as'] as $u ) : ?>
							<li><?php echo esc_html( $u ); ?></li>
						<?php endforeach; ?>
						<?php if ( '' !== $panel['sameas']['wikidata_url'] ) : ?>
							<li data-testid="atlio-sameas-wikidata"><?php echo esc_html( $panel['sameas']['wikidata_url'] ); ?></li>
						<?php endif; ?>
					</ul>
				<?php endif; ?>
			</div>

			<!-- llms.txt generate / preview / serve -->
			<div class="atlio-card" data-testid="atlio-readback-llms">
				<div class="atlio-card__header">
					<h2 class="atlio-card__title"><?php esc_html_e( 'llms.txt', 'searchchamp-seo' ); ?></h2>
					<?php echo self::status_badge_html( $panel['llms']['has_file'] ? 'on' : 'off' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
				<p class="description">
					<?php if ( $panel['llms']['has_file'] ) : ?>
						<?php
						printf(
							/* translators: 1: byte size, 2: last push time, 3: source */
							esc_html__( 'Currently served: %1$d bytes. Last updated %2$s (%3$s).', 'searchchamp-seo' ),
							(int) $panel['llms']['bytes'],
							esc_html( '' !== $panel['llms']['last_push_at'] ? $panel['llms']['last_push_at'] : __( 'unknown', 'searchchamp-seo' ) ),
							esc_html( 'local' === $panel['llms']['source'] ? __( 'generated here', 'searchchamp-seo' ) : __( 'pushed from SearchChamp', 'searchchamp-seo' ) )
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'No llms.txt is served yet. Generate one from your published pages, preview it, then publish it to the site root.', 'searchchamp-seo' ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $panel['llms']['has_file'] && 'local' !== $panel['llms']['source'] ) : ?>
					<div class="notice notice-warning inline" data-testid="atlio-llms-atlio-managed-warning">
						<p>
							<?php esc_html_e( 'SearchChamp manages this llms.txt. If you publish a local version, SearchChamp will detect the change when it re-checks the file (about 15 minutes after its last publish) and restore its own version. Generate and preview freely — but make lasting changes in SearchChamp.', 'searchchamp-seo' ); ?>
						</p>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $panel['llms']['stale'] ) ) : ?>
					<div class="notice notice-warning inline" data-testid="atlio-llms-stale-warning">
						<p><?php esc_html_e( 'This llms.txt has not been updated in over a week, so it may not list your newest pages. (Local freshness check — SearchChamp does not set a refresh schedule.)', 'searchchamp-seo' ); ?></p>
					</div>
				<?php endif; ?>
				<p>
					<button type="button" class="button" id="atlio-llms-generate" data-testid="atlio-llms-generate"><?php esc_html_e( 'Generate & preview', 'searchchamp-seo' ); ?></button>
					<button type="button" class="button button-primary" id="atlio-llms-serve" data-testid="atlio-llms-serve"><?php esc_html_e( 'Publish llms.txt', 'searchchamp-seo' ); ?></button>
					<span id="atlio-llms-status" class="atlio-inline-status" role="status" aria-live="polite" data-testid="atlio-llms-status"></span>
				</p>
				<label for="atlio-llms-preview" class="screen-reader-text"><?php esc_html_e( 'llms.txt preview', 'searchchamp-seo' ); ?></label>
				<textarea id="atlio-llms-preview" class="atlio-llms-preview" rows="14" readonly data-testid="atlio-llms-preview" hidden></textarea>
			</div>

			<?php self::render_capabilities( $panel ); ?>
		</div>
		<?php
	}

	/**
	 * What this build reports to SearchChamp on the signed capabilities route.
	 *
	 * spec-007 D-CAPUI: build_panel() has always collected this set, with a comment
	 * saying it is read from the same AtlioSEO_Capabilities::report() the route
	 * serves "so the admin screen can never drift from what the platform is actually
	 * told" — but render_page() never emitted it, so the surface did not exist. It is
	 * rendered rather than the collection dropped because that comment states the
	 * intent, and "what does this install actually report?" is the first question in
	 * any connection-support case. See decisions/007-capability-panel-render.md.
	 *
	 * Reads $panel['capabilities'] — NEVER a fresh report() call — which is what
	 * preserves the single-source property.
	 *
	 * @param array $panel The collect_panel() view model.
	 * @return void
	 */
	private static function render_capabilities( array $panel ): void {
		$caps = isset( $panel['capabilities'] ) && is_array( $panel['capabilities'] ) ? $panel['capabilities'] : [];
		if ( empty( $caps ) ) {
			return;
		}

		// Top-level feature capabilities render as on/off; `fix_types` is a list.
		$features = [];
		foreach ( $caps as $key => $value ) {
			if ( 'fix_types' === $key ) {
				continue;
			}
			$features[ $key ] = is_array( $value ) ? ! empty( $value['supported'] ) : (bool) $value;
		}
		?>
		<div class="atlio-feature-head">
			<h2 data-testid="atlio-feature-capabilities"><?php esc_html_e( 'Reported to SearchChamp', 'searchchamp-seo' ); ?></h2>
		</div>
		<div class="atlio-readback" data-testid="atlio-capabilities">
			<p class="description">
				<?php esc_html_e( 'The exact capability set this build advertises to SearchChamp. Read from the same source the signed capabilities route serves, so it cannot drift from what the platform is told.', 'searchchamp-seo' ); ?>
			</p>
			<ul class="atlio-list">
				<?php foreach ( $features as $key => $supported ) : ?>
					<li data-testid="atlio-capability-<?php echo esc_attr( $key ); ?>">
						<code><?php echo esc_html( $key ); ?></code>
						<?php echo self::status_badge_html( $supported ? 'on' : 'off' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( ! empty( $caps['fix_types'] ) && is_array( $caps['fix_types'] ) ) : ?>
				<p class="description" data-testid="atlio-capability-fix-types">
					<?php esc_html_e( 'Fix types this build can execute:', 'searchchamp-seo' ); ?>
					<code><?php echo esc_html( implode( ', ', array_map( 'strval', $caps['fix_types'] ) ) ); ?></code>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Per-engine AI-robots allow/block controls (spec-004 FR-013…FR-017).
	 *
	 * Three honest states the UI must not blur:
	 *   - Atlio-managed → every control is `disabled` AND the reason is stated. The
	 *     save handler ALSO re-checks server-side (a disabled input is presentation,
	 *     not authorization).
	 *   - an engine with no crawler token (Grok) → an explanatory row with NO control,
	 *     never a toggle that could not take effect.
	 *   - `mixed` → shown as mixed rather than flattened to allow/disallow.
	 *
	 * @param array $panel The collect_panel() view model.
	 * @return void
	 */
	private static function render_engine_toggles( array $panel ): void {
		$managed = AtlioSEO_Robots_Policy::is_atlio_managed();
		$state   = AtlioSEO_Robots_Policy::effective_state( AtlioSEO_Robots_Policy::effective_policy() );
		$unknown = AtlioSEO_AI_Engines::OTHER_TOKENS;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="atlio-engines-form" data-testid="atlio-engines-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ROBOTS_ENGINES_ACTION ); ?>" />
			<?php wp_nonce_field( self::ROBOTS_ENGINES_ACTION ); ?>

			<h3><?php esc_html_e( 'AI engines', 'searchchamp-seo' ); ?></h3>

			<?php if ( $managed ) : ?>
				<div class="notice notice-info inline" data-testid="atlio-engines-locked">
					<p>
						<strong><?php esc_html_e( 'SearchChamp manages this site’s AI-robots policy.', 'searchchamp-seo' ); ?></strong>
						<?php esc_html_e( 'These controls are read-only here because the policy is set in SearchChamp and pushed to this site — a local change would be overwritten by the next push. Change it in SearchChamp instead.', 'searchchamp-seo' ); ?>
					</p>
					<p>
						<a class="button" href="<?php echo esc_url( self::dashboard_link() ); ?>" target="_blank" rel="noopener" data-testid="atlio-engines-manage-in-atlio">
							<?php esc_html_e( 'Manage in SearchChamp &rarr;', 'searchchamp-seo' ); ?>
						</a>
					</p>
				</div>
			<?php endif; ?>

			<div class="atlio-table-scroll">
			<table class="widefat striped atlio-engines" data-testid="atlio-engines-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Engine', 'searchchamp-seo' ); ?></th>
						<th><?php esc_html_e( 'Crawlers', 'searchchamp-seo' ); ?></th>
						<th><?php esc_html_e( 'Access', 'searchchamp-seo' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( AtlioSEO_AI_Engines::engines() as $engine ) : ?>
						<?php
						$tokens  = AtlioSEO_AI_Engines::tokens_for( $engine );
						$current = (string) ( $state[ $engine ] ?? 'unset' );
						?>
						<tr data-testid="atlio-engine-row-<?php echo esc_attr( $engine ); ?>">
							<td><strong><?php echo esc_html( AtlioSEO_AI_Engines::label( $engine ) ); ?></strong></td>
							<td>
								<?php if ( empty( $tokens ) ) : ?>
									<span class="description"><?php esc_html_e( 'No published crawler user-agent', 'searchchamp-seo' ); ?></span>
								<?php else : ?>
									<code><?php echo esc_html( implode( ', ', $tokens ) ); ?></code>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( empty( $tokens ) ) : ?>
									<span class="description" data-testid="atlio-engine-no-token-<?php echo esc_attr( $engine ); ?>">
										<?php esc_html_e( 'This engine publishes no crawler, so robots.txt cannot address it.', 'searchchamp-seo' ); ?>
									</span>
								<?php else : ?>
									<label for="atlio-engine-<?php echo esc_attr( $engine ); ?>" class="screen-reader-text">
										<?php echo esc_html( AtlioSEO_AI_Engines::label( $engine ) ); ?>
									</label>
									<select
										name="atlio_engine[<?php echo esc_attr( $engine ); ?>]"
										id="atlio-engine-<?php echo esc_attr( $engine ); ?>"
										data-testid="atlio-engine-select-<?php echo esc_attr( $engine ); ?>"
										<?php disabled( $managed ); ?>
									>
										<option value="unset" <?php selected( 'unset', $current ); ?>><?php esc_html_e( 'Not specified', 'searchchamp-seo' ); ?></option>
										<option value="allow" <?php selected( 'allow', $current ); ?>><?php esc_html_e( 'Allow', 'searchchamp-seo' ); ?></option>
										<option value="disallow" <?php selected( 'disallow', $current ); ?>><?php esc_html_e( 'Block', 'searchchamp-seo' ); ?></option>
										<?php if ( 'mixed' === $current ) : ?>
											<option value="mixed" selected data-testid="atlio-engine-mixed-<?php echo esc_attr( $engine ); ?>">
												<?php esc_html_e( 'Mixed (per-crawler rules differ)', 'searchchamp-seo' ); ?>
											</option>
										<?php endif; ?>
									</select>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>

			<p class="description" data-testid="atlio-engines-other">
				<?php
				printf(
					/* translators: %s: comma-separated list of other AI crawler tokens. */
					esc_html__( 'Other AI crawlers this site reports but does not group under an engine: %s. They are recorded in crawler analytics; set rules for them in SearchChamp.', 'searchchamp-seo' ),
					esc_html( implode( ', ', $unknown ) )
				);
				?>
			</p>

			<?php if ( ! $managed ) : ?>
				<?php submit_button( __( 'Save AI engine access', 'searchchamp-seo' ), 'secondary', 'submit', true, [ 'data-testid' => 'atlio-engines-save' ] ); ?>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Render the admin notice for a robots-toggle save round-trip.
	 *
	 * @return void
	 */
	private static function render_robots_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag on a redirect; no action taken.
		$status = isset( $_GET['atlio_robots_status'] ) ? sanitize_key( wp_unslash( $_GET['atlio_robots_status'] ) ) : '';
		if ( 'saved' === $status ) {
			?>
			<div class="notice notice-success is-dismissible" data-testid="atlio-robots-saved">
				<p><?php esc_html_e( 'AI engine access saved. It is now reflected in this site’s robots.txt.', 'searchchamp-seo' ); ?></p>
			</div>
			<?php
		} elseif ( 'atlio-managed' === $status ) {
			?>
			<div class="notice notice-error is-dismissible" data-testid="atlio-robots-refused">
				<p><?php esc_html_e( 'No change was made: SearchChamp manages this site’s AI-robots policy, so it can only be changed in SearchChamp.', 'searchchamp-seo' ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Deep link to the Atlio dashboard, reusing ch10's environment-aware helper.
	 *
	 * @return string
	 */
	private static function dashboard_link(): string {
		if ( class_exists( 'AtlioSEO_AI_Visibility' ) && method_exists( 'AtlioSEO_AI_Visibility', 'dashboard_url' ) ) {
			return AtlioSEO_AI_Visibility::dashboard_url();
		}
		return 'https://searchchamp.com';
	}

	/**
	 * Badge class for a readiness band. Pure; the band is a validated enum.
	 *
	 * @param string $band One of needs-work|partial|good|excellent.
	 * @return string
	 */
	public static function band_badge_class( string $band ): string {
		$map = [
			'excellent'  => 'atlio-badge--ok',
			'good'       => 'atlio-badge--ok',
			'partial'    => 'atlio-badge--pending',
			'needs-work' => 'atlio-badge--error',
		];
		return $map[ $band ] ?? 'atlio-badge--muted';
	}

	/**
	 * Display label for a readiness band.
	 *
	 * @param string $band One of needs-work|partial|good|excellent.
	 * @return string
	 */
	public static function band_label( string $band ): string {
		switch ( $band ) {
			case 'excellent':
				return __( 'Excellent', 'searchchamp-seo' );
			case 'good':
				return __( 'Good', 'searchchamp-seo' );
			case 'partial':
				return __( 'Partial', 'searchchamp-seo' );
			default:
				return __( 'Needs work', 'searchchamp-seo' );
		}
	}

	/**
	 * Render a feature heading row with an on/off status badge + a "manage in
	 * settings" link. Kept tiny + escaped so the render method stays declarative.
	 *
	 * @param string $label        Feature label.
	 * @param string $key          Feature key (for the data-testid).
	 * @param string $status       Status token (on|off|active|unprovisioned).
	 * @param string $settings_url Where the toggle lives.
	 */
	private static function render_feature_row( string $label, string $key, string $status, string $settings_url ): void {
		?>
		<div class="atlio-feature-head">
			<h2 data-testid="atlio-feature-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></h2>
			<?php echo self::status_badge_html( $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<a class="atlio-manage-link" href="<?php echo esc_url( $settings_url ); ?>" data-testid="atlio-manage-<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Manage in Settings', 'searchchamp-seo' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Small branded on/off status pill. The class is derived from a validated enum
	 * so the output is safe HTML with the label escaped. Pure.
	 *
	 * @param string $status One of on|active|off|unprovisioned|inert.
	 * @return string
	 */
	public static function status_badge_html( string $status ): string {
		$map = [
			'on'            => [ 'atlio-badge--ok', __( 'On', 'searchchamp-seo' ) ],
			'active'        => [ 'atlio-badge--ok', __( 'Active', 'searchchamp-seo' ) ],
			'off'           => [ 'atlio-badge--muted', __( 'Off', 'searchchamp-seo' ) ],
			'unprovisioned' => [ 'atlio-badge--pending', __( 'Not provisioned', 'searchchamp-seo' ) ],
			'inert'         => [ 'atlio-badge--error', __( 'Inert', 'searchchamp-seo' ) ],
		];
		[ $class, $label ] = $map[ $status ] ?? $map['off'];
		return '<span class="atlio-badge ' . esc_attr( $class ) . '" data-testid="atlio-status-' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
	}
}
