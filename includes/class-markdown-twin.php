<?php
/**
 * Per-page Markdown "twin" generator + server (spec-040 US1).
 *
 * Serves a deterministic Markdown rendering of every published, public page of a
 * configured post type at a stable URL mirroring the canonical path under a
 * prefix (default `/markdown/`), e.g. `/blog/my-post/` → `/markdown/blog/my-post.md`.
 *
 * Hardening (threat-model):
 *  - I1: eligibility is hard-gated AFTER resolving the post (never inferred from
 *        url_to_postid); the same predicate gates the sitemap + auto-discovery.
 *  - T1: the captured path is single-decoded and traversal/encoded-dot/NUL/
 *        backslash/`wp-*` inputs are rejected; a canonical round-trip ensures one
 *        twin per canonical path.
 *  - T5: identical body for every client (URL-addressed, never UA-gated → no
 *        cloaking); `X-Robots-Tag: noindex, nofollow` + canonical front-matter.
 *
 * Twin conversion is deterministic (league/html-to-markdown) — no LLM, faithful
 * to the source by construction (ADR 040-A/B).
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Markdown twin engine.
 */
class AtlioSEO_Markdown_Twin {

	const QUERY_FLAG    = 'atlio_md';
	const QUERY_VAR     = 'atlio_md_path';
	const QUERY_SITEMAP = 'atlio_md_sitemap';

	/**
	 * Markdown-sitemap slug (served at /{prefix}/sitemap.txt) + a sane cap on the
	 * number of twin URLs listed (a single bounded page — large sites get the
	 * most-recently-modified SITEMAP_MAX; llms.txt/US3 is the richer surface).
	 */
	const SITEMAP_SLUG = 'sitemap';
	const SITEMAP_MAX  = 5000;

	const OPT_ENABLED = 'atlio_seo_ai_crawler_enabled';
	const OPT_PREFIX  = 'atlio_seo_ai_crawler_prefix';
	const OPT_TYPES   = 'atlio_seo_ai_crawler_post_types';

	const DEFAULT_PREFIX = 'markdown';
	const DEFAULT_TYPES  = [ 'post', 'page' ];

	/**
	 * Post types that may never be exposed regardless of configuration.
	 */
	const FORBIDDEN_TYPES = [ 'revision', 'attachment', 'nav_menu_item', 'auto-draft' ];

	/**
	 * spec-105 US2 (FR-009) — the twin (and its sitemap/error responses) must
	 * never be indexed AND must never have its outbound links followed/crawled
	 * as if it were the canonical page (it is a machine-readable mirror, not a
	 * page to rank). Widened from `noindex` alone.
	 */
	const ROBOTS_TAG_VALUE = 'noindex, nofollow';

	/**
	 * Per-IP rate-limit budget for the twin route (T013). The HTML→Markdown
	 * conversion is CPU work, so an unbounded route is a conversion-DoS surface;
	 * 120 req / 60 s comfortably clears any well-behaved AI crawler (typically
	 * <2 req/s with crawl-delay) while making flooding economically pointless.
	 */
	const RL_WINDOW_SECONDS = 60;
	const RL_MAX_REQUESTS   = 120;

	/**
	 * Rendered-twin cache TTL in seconds (T011/T012). Keyed by post id + modified
	 * time so an edit busts it; protects against re-converting on repeat fetches
	 * and against a thundering herd on a popular twin.
	 */
	const CACHE_TTL = 300;

	/**
	 * The `Cache-Control` value emitted on both the 200 and the 304 path. A single
	 * constant so a revalidating client is never told a different freshness by the
	 * 304 than by the response it is revalidating (spec-007 D-304).
	 */
	const CACHE_CONTROL_VALUE = 'public, max-age=300';

	// ---------------------------------------------------------------------
	// Configuration (set by admin settings / the /config receiver)
	// ---------------------------------------------------------------------

	/**
	 * Whether the feature is enabled for this site.
	 */
	public static function is_enabled(): bool {
		return '1' === (string) get_option( self::OPT_ENABLED, '0' );
	}

	/**
	 * The route prefix (sanitised; falls back to the default).
	 */
	public static function route_prefix(): string {
		$prefix = sanitize_title( (string) get_option( self::OPT_PREFIX, self::DEFAULT_PREFIX ) );
		return '' !== $prefix ? $prefix : self::DEFAULT_PREFIX;
	}

	/**
	 * Configured exposed post types (defaults to post + page).
	 *
	 * @return string[]
	 */
	public static function enabled_types(): array {
		$types = get_option( self::OPT_TYPES, self::DEFAULT_TYPES );
		if ( ! is_array( $types ) || empty( $types ) ) {
			return self::DEFAULT_TYPES;
		}
		$types = array_values( array_filter( array_map( 'strval', $types ) ) );
		return $types ? $types : self::DEFAULT_TYPES;
	}

	// ---------------------------------------------------------------------
	// Registration (WP wiring)
	// ---------------------------------------------------------------------

	/**
	 * Hook into WordPress. Called from the plugin loader.
	 */
	public static function register(): void {
		add_filter( 'query_vars', [ __CLASS__, 'add_query_vars' ] );
		add_action( 'init', [ __CLASS__, 'add_rewrite_rules' ] );
		add_action( 'template_redirect', [ __CLASS__, 'maybe_serve' ], 0 );
		// T014 — advertise each eligible page's twin via a <link rel="alternate">
		// in <head>, so crawlers can discover the .md without guessing the prefix.
		add_action( 'wp_head', [ __CLASS__, 'output_discovery_link' ], 5 );
		// Toggling the feature (or changing the prefix) on/off must flush the
		// rewrite rules so the route appears/disappears without a manual
		// Settings → Permalinks save. Fires after the option is persisted.
		add_action( 'update_option_' . self::OPT_ENABLED, [ __CLASS__, 'on_route_config_changed' ] );
		add_action( 'add_option_' . self::OPT_ENABLED, [ __CLASS__, 'on_route_config_changed' ] );
		add_action( 'update_option_' . self::OPT_PREFIX, [ __CLASS__, 'on_route_config_changed' ] );
	}

	/**
	 * Re-register the twin rewrite rule against the freshly-saved option values
	 * and flush. Hooked to the enable/prefix option writes; the option is already
	 * persisted when this fires, so is_enabled()/route_prefix() see the new value.
	 *
	 * @return void
	 */
	public static function on_route_config_changed(): void {
		self::add_rewrite_rules();
		flush_rewrite_rules();
	}

	/**
	 * Register the twin query vars.
	 *
	 * @param string[] $vars Existing query vars.
	 * @return string[]
	 */
	public static function add_query_vars( array $vars ): array {
		$vars[] = self::QUERY_FLAG;
		$vars[] = self::QUERY_VAR;
		$vars[] = self::QUERY_SITEMAP;
		return $vars;
	}

	/**
	 * Register the twin rewrite rule (only when enabled).
	 *
	 * The anchored regex never matches `wp-admin`/`wp-json`/`wp-content` because
	 * those sit at a different prefix.
	 */
	public static function add_rewrite_rules(): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		$prefix = self::route_prefix();
		// T015 — the markdown sitemap at /{prefix}/sitemap.txt. Registered BEFORE
		// the catch-all twin rule so it wins (the twin rule requires `.md`, so
		// `.txt` could not match it anyway, but order keeps intent explicit).
		add_rewrite_rule(
			'^' . preg_quote( $prefix, '#' ) . '/' . preg_quote( self::SITEMAP_SLUG, '#' ) . '\.txt$',
			'index.php?' . self::QUERY_SITEMAP . '=1',
			'top'
		);
		add_rewrite_rule(
			'^' . preg_quote( $prefix, '#' ) . '/(.+)\.md$',
			'index.php?' . self::QUERY_FLAG . '=1&' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);
	}

	// ---------------------------------------------------------------------
	// Pure: path sanitisation (threat-model T1)
	// ---------------------------------------------------------------------

	/**
	 * Sanitise the captured `<path>` from `/{prefix}/<path>.md`.
	 *
	 * Rejects traversal, percent-encoded dots/slashes (incl. double-encoding),
	 * NUL/control/backslash, reserved `wp-*` leading segments, and empties.
	 *
	 * @param string $captured Raw captured path (no `.md`).
	 * @return string|null Clean slug path, or null if unsafe.
	 */
	public static function sanitize_captured( string $captured ): ?string {
		$decoded = rawurldecode( $captured );

		// Control chars, NUL, backslash.
		if ( preg_match( '/[\x00-\x1f\\\\]/', $decoded ) ) {
			return null;
		}

		// Traversal / encoded evasion — check BOTH the raw and once-decoded forms.
		foreach ( [ $captured, $decoded ] as $candidate ) {
			if ( false !== strpos( $candidate, '..' ) ) {
				return null;
			}
			if ( false !== stripos( $candidate, '%2e' ) ) {
				return null;
			}
			if ( false !== stripos( $candidate, '%2f' ) ) {
				return null;
			}
		}

		$decoded = trim( $decoded, '/' );
		if ( '' === $decoded ) {
			return null;
		}

		// Reserved leading segment (defence in depth; the rewrite prefix already
		// prevents matching these).
		$first = strtolower( explode( '/', $decoded )[0] );
		if ( 0 === strpos( $first, 'wp-' ) ) {
			return null;
		}

		return $decoded;
	}

	// ---------------------------------------------------------------------
	// Pure: eligibility (threat-model I1)
	// ---------------------------------------------------------------------

	/**
	 * Whether a post may be exposed as a twin.
	 *
	 * @param mixed    $post          A WP_Post-like object.
	 * @param string[] $enabled_types Configured exposed types.
	 * @param int      $now           Current unix time.
	 * @return bool
	 */
	public static function is_eligible( $post, array $enabled_types, int $now ): bool {
		if ( ! is_object( $post ) ) {
			return false;
		}
		if ( 'publish' !== ( $post->post_status ?? '' ) ) {
			return false;
		}
		if ( '' !== (string) ( $post->post_password ?? '' ) ) {
			return false;
		}
		$type = (string) ( $post->post_type ?? '' );
		if ( in_array( $type, self::FORBIDDEN_TYPES, true ) ) {
			return false;
		}
		if ( ! in_array( $type, $enabled_types, true ) ) {
			return false;
		}
		// Future-dated defence (scheduled posts are usually `future` status and
		// already excluded above; this guards a published-but-future edge).
		$gmt = (string) ( $post->post_date_gmt ?? '' );
		if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
			$ts = strtotime( $gmt . ' UTC' );
			if ( false !== $ts && $ts > $now ) {
				return false;
			}
		}
		return true;
	}

	// ---------------------------------------------------------------------
	// Resolution (path → eligible post id)
	// ---------------------------------------------------------------------

	/**
	 * Resolve a captured twin path to an eligible post id, or null.
	 *
	 * @param string   $captured      Raw captured path.
	 * @param string[] $enabled_types Configured exposed types.
	 * @param int      $now           Current unix time.
	 * @return int|null
	 */
	public static function resolve( string $captured, array $enabled_types, int $now ): ?int {
		$clean = self::sanitize_captured( $captured );
		if ( null === $clean ) {
			return null;
		}

		// Resolve via WordPress, never a filesystem path. Try trailing-slash first
		// (matches the common /%postname%/ + date structures), then bare.
		$post_id = url_to_postid( home_url( '/' . $clean . '/' ) );
		if ( $post_id <= 0 ) {
			$post_id = url_to_postid( home_url( '/' . $clean ) );
		}
		if ( $post_id <= 0 ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! self::is_eligible( $post, $enabled_types, $now ) ) {
			return null;
		}

		// Canonical round-trip: the resolved permalink's path must equal the
		// requested path — one twin per canonical URL, no duplicate forms.
		$canonical = trim( (string) wp_parse_url( get_permalink( $post_id ), PHP_URL_PATH ), '/' );
		if ( $canonical !== trim( $clean, '/' ) ) {
			return null;
		}

		return $post_id;
	}

	// ---------------------------------------------------------------------
	// Rendering (front-matter + Markdown body)
	// ---------------------------------------------------------------------

	/**
	 * Build YAML front-matter from an allow-list of public fields only.
	 *
	 * Never iterates post meta (threat-model I2: no private/protected fields,
	 * no secrets).
	 *
	 * @param object $post WP_Post-like.
	 * @return string
	 */
	public static function front_matter( $post ): string {
		$title     = self::yaml_escape( (string) ( $post->post_title ?? '' ) );
		$canonical = self::yaml_escape( (string) get_permalink( $post ) );
		$excerpt   = self::yaml_escape( wp_strip_all_tags( (string) ( $post->post_excerpt ?? '' ) ) );
		$author    = self::yaml_escape( (string) get_the_author_meta( 'display_name', (int) ( $post->post_author ?? 0 ) ) );
		$date      = self::iso8601( (string) ( $post->post_date_gmt ?? '' ) );
		$modified  = self::iso8601( (string) ( $post->post_modified_gmt ?? ( $post->post_date_gmt ?? '' ) ) );

		$lines   = [ '---' ];
		$lines[] = 'title: "' . $title . '"';
		$lines[] = 'canonical: "' . $canonical . '"';
		if ( '' !== $date ) {
			$lines[] = 'date: "' . $date . '"';
		}
		if ( '' !== $modified ) {
			$lines[] = 'modified: "' . $modified . '"';
		}
		if ( '' !== $author ) {
			$lines[] = 'author: "' . $author . '"';
		}
		if ( '' !== $excerpt ) {
			$lines[] = 'excerpt: "' . $excerpt . '"';
		}
		$lines[] = '---';

		return implode( "\n", $lines );
	}

	/**
	 * Convert post HTML to Markdown (deterministic). Strips Gutenberg comment
	 * delimiters + script/style noise first; degrades to plain text if the
	 * Composer dependency is unavailable.
	 *
	 * @param string $html Rendered post HTML.
	 * @return string
	 */
	public static function to_markdown( string $html ): string {
		$html = self::strip_noise( $html );

		if ( ! class_exists( '\\League\\HTMLToMarkdown\\HtmlConverter' ) ) {
			return trim( wp_strip_all_tags( $html ) );
		}

		$converter = new \League\HTMLToMarkdown\HtmlConverter(
			[
				'strip_tags'          => true,
				'remove_nodes'        => 'script style',
				'hard_break'          => true,
				'use_autolinks'       => false,
				'header_style'        => 'atx',
			]
		);
		$converter->getEnvironment()->addConverter( new \League\HTMLToMarkdown\Converter\TableConverter() );

		return trim( $converter->convert( $html ) );
	}

	/**
	 * Render the full twin document (front-matter + Markdown body).
	 *
	 * @param object $post WP_Post-like.
	 * @return string
	 */
	public static function render( $post ): string {
		// spec-105 US2 (FR-008) — Elementor/Bricks pages store their real
		// content in a separate postmeta field, bypassing post_content
		// entirely; the shared extractor tries those first, falling through
		// to the_content (which already covers Gutenberg + active Divi).
		$html = AtlioSEO_Content_Extractor::extract( $post );
		$body = self::to_markdown( $html );
		return self::front_matter( $post ) . "\n\n" . $body . "\n";
	}

	// ---------------------------------------------------------------------
	// WP request handler (+ headers, threat-model T5/D1)
	// ---------------------------------------------------------------------

	/**
	 * Serve a twin on `template_redirect`, or fall through to a 404.
	 */
	public static function maybe_serve(): void {
		$is_twin    = (bool) get_query_var( self::QUERY_FLAG );
		$is_sitemap = (bool) get_query_var( self::QUERY_SITEMAP );
		if ( ! $is_twin && ! $is_sitemap ) {
			return;
		}
		if ( ! self::is_enabled() ) {
			self::send_404();
			return;
		}

		// T013 — per-IP (REMOTE_ADDR) rate limit, BEFORE resolve so invalid-path
		// probing is bounded too. NOTE: behind a CDN, REMOTE_ADDR is the edge IP
		// (coarse, per-edge buckets) — that is intentional (a spoofable forwarded
		// header must not let a flooder dodge the bucket). The PRIMARY conversion-
		// DoS bound is the body cache below: it caps HTML->Markdown work to
		// (page-count / CACHE_TTL) regardless of request volume; this limiter is
		// the secondary bound on direct-origin request rate. Fail-open only if the
		// limiter class is somehow absent (a deploy fault, not an attack): the twin
		// serves PUBLIC content, so the worst case is missing DoS protection, never
		// an authz bypass.
		if ( class_exists( 'Atlio_Rate_Limiter' )
			&& ! Atlio_Rate_Limiter::check( 'md_twin:' . self::client_ip(), self::RL_WINDOW_SECONDS, self::RL_MAX_REQUESTS )
		) {
			self::send_429();
			return;
		}

		if ( $is_sitemap ) {
			self::serve_sitemap();
			return;
		}

		$now     = time();
		$post_id = self::resolve( (string) get_query_var( self::QUERY_VAR ), self::enabled_types(), $now );
		if ( null === $post_id ) {
			self::send_404();
			return;
		}

		$post = get_post( $post_id );

		// T011/T012 — serve the rendered twin from cache when warm (keyed by
		// id+modified, so editing the post busts it); render + warm on a miss.
		$cache_key = self::cache_key( $post );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			$body = $cached;
		} else {
			$body = self::render( $post );
			set_transient( $cache_key, $body, self::CACHE_TTL );
		}

		// Conditional GET (spec-007 D-304). Deliberately placed HERE: after resolve,
		// after the eligibility gate, and after the rate limit — an ineligible or
		// rate-limited request must never reach header handling, so a 304 can never
		// become a way to probe for a post the twin route would otherwise 404.
		// The body is needed first because the ETag is body-length dependent.
		$etag          = self::etag_for( $post, $body );
		$last_modified = self::last_modified_for( $post );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read-only conditional-GET validators, unslashed and compared as opaque strings inside is_not_modified(); never rendered, never persisted.
		if ( self::is_not_modified( $_SERVER, $etag, $last_modified ) ) {
			self::send_304( $etag, $last_modified );
			return;
		}

		self::send_headers( $post, $body );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/markdown document body, not HTML; escaping would corrupt it.
		echo $body;
		exit;
	}

	/**
	 * Resolve the client IP for rate-limit keying. REMOTE_ADDR only (the twin
	 * route trusts no forwarded headers for keying — a spoofed XFF must not let a
	 * flooder dodge the bucket). Never empty, so the key is always well-formed.
	 *
	 * @return string
	 */
	public static function client_ip(): string {
		// Sanitised even though REMOTE_ADDR is server-set and consumed only as an
		// opaque bucket key (the limiter md5's it) and never rendered:
		// wordpress.org review round 1 (2026-08-24, item 3) flagged the raw read,
		// and there is no argument worth having here — sanitize_text_field() also
		// trims, which is what the previous trim() was doing anyway.
		$ip = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
		return '' !== $ip ? $ip : 'unknown';
	}

	/**
	 * Transient cache key for a post's rendered twin. Includes post_modified_gmt
	 * so any edit produces a fresh key (implicit invalidation). Bounded length
	 * (well under WP's 172-char transient-name limit).
	 *
	 * @param object $post WP_Post-like.
	 * @return string
	 */
	public static function cache_key( $post ): string {
		$modified = (string) ( $post->post_modified_gmt ?? ( $post->post_date_gmt ?? '' ) );
		return 'atlio_md_' . md5( (string) ( $post->ID ?? 0 ) . '|' . $modified );
	}

	// ---------------------------------------------------------------------
	// Discovery (T014) + sitemap (T015)
	// ---------------------------------------------------------------------

	/**
	 * Build the twin URL for a post: home/{prefix}/<canonical-path>.md.
	 *
	 * Derived from the post's own permalink path so it round-trips through
	 * resolve() (which maps the captured path back via url_to_postid). Returns
	 * null for the front page / a path-less permalink (no twin there).
	 *
	 * @param object $post WP_Post-like.
	 * @return string|null
	 */
	public static function twin_url( $post ): ?string {
		$permalink = get_permalink( $post );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return null;
		}
		$path = trim( (string) wp_parse_url( $permalink, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return null;
		}
		return home_url( '/' . self::route_prefix() . '/' . $path . '.md' );
	}

	/**
	 * wp_head: emit `<link rel="alternate" type="text/markdown">` on a singular
	 * view of a twin-eligible post, so AI crawlers discover the .md without
	 * guessing the prefix. No-op when disabled or the page is ineligible.
	 *
	 * @return void
	 */
	public static function output_discovery_link(): void {
		if ( ! self::is_enabled() || ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! ( $post instanceof WP_Post ) || ! self::is_eligible( $post, self::enabled_types(), time() ) ) {
			return;
		}
		$url = self::twin_url( $post );
		if ( null === $url ) {
			return;
		}
		printf(
			'<link rel="alternate" type="text/markdown" href="%s" />' . "\n",
			esc_url( $url )
		);
	}

	/**
	 * Serve the markdown sitemap (text/plain, one twin URL per line). Cached +
	 * rate-limited identically to a twin (the rate-limit ran in maybe_serve).
	 *
	 * @return void
	 */
	private static function serve_sitemap(): void {
		$cache_key = 'atlio_md_sitemap';
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			$body = $cached;
		} else {
			$body = self::build_sitemap();
			set_transient( $cache_key, $body, self::CACHE_TTL );
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: ' . self::ROBOTS_TAG_VALUE );
			header( 'Cache-Control: public, max-age=300' );
			status_header( 200 );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- newline-delimited URL list (text/plain), already esc_url_raw'd per line.
		echo $body;
		exit;
	}

	/**
	 * Build the markdown-sitemap body: the twin URL of every eligible published
	 * post (most-recently-modified first, capped at SITEMAP_MAX). Eligibility is
	 * re-checked per post (never inferred from the query alone — threat-model I1).
	 *
	 * @return string
	 */
	public static function build_sitemap(): string {
		$types = self::enabled_types();
		$ids   = get_posts(
			[
				'post_type'        => $types,
				'post_status'      => 'publish',
				'numberposts'      => self::SITEMAP_MAX,
				'has_password'     => false,
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
			]
		);
		$now   = time();
		$lines = [];
		foreach ( (array) $ids as $id ) {
			$post = get_post( $id );
			if ( ! is_object( $post ) || ! self::is_eligible( $post, $types, $now ) ) {
				continue;
			}
			$url = self::twin_url( $post );
			if ( null !== $url ) {
				$lines[] = esc_url_raw( $url );
			}
		}
		return $lines ? implode( "\n", $lines ) . "\n" : '';
	}

	/**
	 * Emit a 429 for a rate-limited twin request and exit.
	 */
	private static function send_429(): void {
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: ' . self::ROBOTS_TAG_VALUE );
			header( 'Retry-After: ' . self::RL_WINDOW_SECONDS );
			status_header( 429 );
		}
		echo 'Too Many Requests';
		exit;
	}

	/**
	 * Emit twin response headers (identical for every client — no UA gating).
	 *
	 * @param object $post WP_Post-like.
	 * @param string $body Rendered body (for ETag).
	 */
	private static function send_headers( $post, string $body ): void {
		if ( headers_sent() ) {
			return;
		}
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'X-Robots-Tag: ' . self::ROBOTS_TAG_VALUE );
		header( 'ETag: ' . self::etag_for( $post, $body ) );
		$last_modified = self::last_modified_for( $post );
		if ( '' !== $last_modified ) {
			header( 'Last-Modified: ' . $last_modified );
		}
		header( 'Cache-Control: ' . self::CACHE_CONTROL_VALUE );
		status_header( 200 );
	}

	/**
	 * The twin's entity tag, quoted and ready to emit.
	 *
	 * THE single source of the ETag. Both the 200 path (send_headers) and the 304
	 * path (send_304) obtain it here: if either computed its own, a future edit to
	 * one formula would produce a twin that 304s against an ETag it never issued —
	 * a silent, permanent stale-content bug.
	 *
	 * @param object $post WP_Post-like.
	 * @param string $body Rendered body.
	 * @return string Quoted ETag, e.g. `"9f8e…"`.
	 */
	public static function etag_for( $post, string $body ): string {
		$modified = (string) ( $post->post_modified_gmt ?? ( $post->post_date_gmt ?? '' ) );
		return '"' . md5( $modified . '|' . strlen( $body ) ) . '"';
	}

	/**
	 * The twin's Last-Modified value as an HTTP-date, or '' when unavailable.
	 *
	 * @param object $post WP_Post-like.
	 * @return string
	 */
	public static function last_modified_for( $post ): string {
		$modified = (string) ( $post->post_modified_gmt ?? ( $post->post_date_gmt ?? '' ) );
		if ( '' === $modified ) {
			return '';
		}
		$ts = strtotime( $modified . ' UTC' );
		return false === $ts ? '' : gmdate( 'D, d M Y H:i:s', $ts ) . ' GMT';
	}

	/**
	 * Conditional-GET decision (RFC 9110 §13.1.1–13.1.3).
	 *
	 * Pure: takes the request's server array rather than reading $_SERVER, so the
	 * precedence rule — the part most likely to be got wrong — is unit-testable.
	 * `maybe_serve()` ends in exit(), so an inline implementation would ship with
	 * zero coverage. See decisions/007-conditional-get-pure-helper.md.
	 *
	 * PRECEDENCE: when `If-None-Match` is present it DECIDES ALONE and
	 * `If-Modified-Since` is ignored entirely — including when INM does not match
	 * and IMS would have been satisfied. Only an absent INM defers to IMS.
	 *
	 * FAIL DIRECTION: open to CONTENT. Anything unparseable, absent or not an
	 * HTTP-date yields false (serve the full 200). A conditional-GET bug should
	 * waste bandwidth, never blank a page — and strtotime() accepts far more than
	 * the three HTTP-date formats RFC 9110 permits ('now' parses), so a permissive
	 * parse combined with a fail-closed direction would let any client suppress a
	 * twin's content for itself.
	 *
	 * SLASHES: WordPress runs `$_SERVER = add_magic_quotes( $_SERVER )` in
	 * wp_magic_quotes() (wp-includes/load.php), so by the time any plugin sees it an
	 * `If-None-Match: "abc"` header has become `\"abc\"`. Both validators are
	 * therefore unslashed here rather than at the call site, so the function is
	 * correct for every caller. This is not theoretical: it was caught live on
	 * harbor.studiokit.cc, where a matching ETag returned 200 while the quote-free
	 * `*` wildcard correctly returned 304 — the unit tests passed clean values (right
	 * for a pure function) and could not see it. Pinned by the slashed-input tests in
	 * MarkdownTwinConditionalGetTest.
	 *
	 * @param array<string,mixed> $server        Request server array ($_SERVER shape, possibly slashed).
	 * @param string              $etag          The current quoted ETag.
	 * @param string              $last_modified The current Last-Modified HTTP-date ('' if none).
	 * @return bool True when a 304 must be sent.
	 */
	public static function is_not_modified( array $server, string $etag, string $last_modified ): bool {
		$inm = isset( $server['HTTP_IF_NONE_MATCH'] )
			? trim( (string) wp_unslash( $server['HTTP_IF_NONE_MATCH'] ) )
			: '';

		if ( '' !== $inm ) {
			// If-None-Match present ⇒ it decides alone.
			return self::etag_matches( $inm, $etag );
		}

		$ims = isset( $server['HTTP_IF_MODIFIED_SINCE'] )
			? trim( (string) wp_unslash( $server['HTTP_IF_MODIFIED_SINCE'] ) )
			: '';
		if ( '' === $ims || '' === $last_modified ) {
			return false;
		}

		// Only accept something shaped like an HTTP-date. Guards against strtotime()
		// happily parsing 'now', '@99999999999' and similar into a permanent 304.
		if ( ! preg_match( '/^[A-Za-z]{3},?\s/', $ims ) ) {
			return false;
		}

		$since    = strtotime( $ims );
		$modified = strtotime( $last_modified );
		if ( false === $since || false === $modified ) {
			return false;
		}

		return $modified <= $since;
	}

	/**
	 * Whether an `If-None-Match` header matches the current entity tag.
	 *
	 * Handles the real header grammar: a comma-separated list, optional whitespace,
	 * the `*` wildcard, and the weak-validator prefix `W/` on the request side (a
	 * client echoes back what we sent, but proxies may weaken it). Comparison is on
	 * the quoted opaque value.
	 *
	 * @param string $header Raw If-None-Match value.
	 * @param string $etag   The current quoted ETag.
	 * @return bool
	 */
	private static function etag_matches( string $header, string $etag ): bool {
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( '*' === $candidate ) {
				return true;
			}
			// Strip a weak-validator prefix before comparing the opaque value.
			$candidate = (string) preg_replace( '/^W\//i', '', $candidate );
			if ( $candidate === $etag ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Emit a 304 and exit. No body.
	 *
	 * Re-sends ETag, Cache-Control and X-Robots-Tag: a 304 must never weaken the
	 * twins' `noindex, nofollow` posture, and a cache that revalidates must be told
	 * the validator and freshness again.
	 *
	 * @param string $etag          Current quoted ETag.
	 * @param string $last_modified Current Last-Modified HTTP-date ('' if none).
	 */
	private static function send_304( string $etag, string $last_modified ): void {
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: ' . self::ROBOTS_TAG_VALUE );
			header( 'ETag: ' . $etag );
			if ( '' !== $last_modified ) {
				header( 'Last-Modified: ' . $last_modified );
			}
			header( 'Cache-Control: ' . self::CACHE_CONTROL_VALUE );
			status_header( 304 );
		}
		exit;
	}

	/**
	 * Send a minimal 404 for a twin request.
	 */
	private static function send_404(): void {
		global $wp_query;
		if ( isset( $wp_query ) && is_object( $wp_query ) && method_exists( $wp_query, 'set_404' ) ) {
			$wp_query->set_404();
		}
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo "Not found\n";
		exit;
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * Remove Gutenberg comment delimiters and script/style noise before MD conversion.
	 *
	 * @param string $html Raw content HTML.
	 * @return string
	 */
	private static function strip_noise( string $html ): string {
		$html = (string) preg_replace( '/<!--.*?-->/s', '', $html );
		$html = (string) preg_replace( '@<(script|style)\b[^>]*>.*?</\\1>@is', '', $html );
		return $html;
	}

	/**
	 * Escape a value for a double-quoted YAML scalar.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function yaml_escape( string $value ): string {
		$value = str_replace( [ "\\", '"', "\r", "\n", "\t" ], [ '\\\\', '\\"', '', ' ', ' ' ], $value );
		return trim( $value );
	}

	/**
	 * Format a `Y-m-d H:i:s` GMT string as ISO-8601, or '' if blank/invalid.
	 *
	 * @param string $gmt MySQL GMT datetime.
	 * @return string
	 */
	private static function iso8601( string $gmt ): string {
		if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
			return '';
		}
		$ts = strtotime( $gmt . ' UTC' );
		return false !== $ts ? gmdate( 'c', $ts ) : '';
	}
}
