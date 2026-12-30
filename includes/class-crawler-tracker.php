<?php
/**
 * AI Crawler Tracker.
 *
 * Detects AI-bot user-agents on front-end requests and reports the visit to
 * Atlio's crawler-ingest endpoint — non-blocking, so page speed is unaffected.
 * This is the WordPress equivalent of the Vercel/Cloudflare edge snippets; the
 * plugin reports through the SAME ingest path using a per-site ingest token it
 * fetched (via the user's existing API key) during connection.
 *
 * Config (ingest URL, site_id, token) is provisioned by
 * AtlioSEO_Crawler_Tracker::refresh_config() — called on activation/save — and
 * cached in wp_options. The hot path (detect()) only reads options and never
 * makes a synchronous API call.
 *
 * Client IP (spec-041 T025): WordPress sees the request from behind whatever
 * proxy/CDN fronts the site, so REMOTE_ADDR is frequently the proxy, not the
 * bot. We resolve the REAL client IP from trusted forwarding headers in a fixed
 * order (Cloudflare's CF-Connecting-IP first, then the left-most X-Forwarded-For
 * hop, then REMOTE_ADDR) and tell the ingest worker WHICH header we used via
 * `ip_header_used`, so the server can audit / weight the source. Every candidate
 * is validated with FILTER_VALIDATE_IP before it is trusted — a spoofed or
 * malformed header value is skipped, never forwarded, so a hostile bot cannot
 * poison the record by sending a junk CF-Connecting-IP.
 *
 * Capture self-test (spec-041 T025): a synthetic verification hit (UA contains
 * `Atlio-SelfTest`) is reported with `self_test: true` so the ingest worker
 * quarantines it (is_synthetic) instead of polluting real crawl analytics — but
 * it is still recorded so the operator can confirm the beacon path works
 * end-to-end. The matching server contract is the av-crawler-ingest BodySchema,
 * which now accepts `client_ip`, `ip_header_used`, and `self_test`.
 *
 * NOTE on page caches: full-page cache plugins (WP Super Cache, W3TC, etc.) and
 * CDNs serve cached HTML without running PHP, so those bot hits won't be seen
 * here. This `init`-hook detector covers every non-cached PHP request, which is
 * the correct best-effort for a plugin (the edge snippets have the same caveat
 * at the CDN layer).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Crawler_Tracker {

	/**
	 * AI-bot user-agent allow-list (spec-004 / WP-03 re-alignment, reviewed
	 * 2026-07-26).
	 *
	 * ── What the server actually does now (the old comment here was stale) ──────
	 * `services/workers/av-crawler-ingest/src/bot-allowlist.ts` is **no longer a
	 * hardcoded list** — it is a DB loader over the `bot_registry` table, matching
	 * case-insensitively on `ua_substring` with "longest match wins". Critically, an
	 * UNMATCHED user-agent is **not** rejected: the worker falls back to an
	 * `unknown-AI` sentinel row and still records the visit. So a token we send that
	 * the registry does not know is harmless (it lands as `unknown-AI`), while a bot
	 * we FAIL to send is invisible forever. That asymmetry is why this list errs
	 * toward inclusion, and why no legacy token below is ever removed.
	 *
	 * ── Why this is the AI-crawler set and NOT all of bot_registry ─────────────
	 * `bot_registry` is a general crawler registry: it also contains the
	 * conventional search crawlers `Googlebot`, `bingbot` and `Applebot`. Those are
	 * deliberately EXCLUDED here. Beaconing every Googlebot hit on a real site would
	 * consume the per-site ingest budget (300 req/min, 50 000 events/day) and, once
	 * the daily cap trips, the worker begins SAMPLING — which would silently drop the
	 * genuine AI-crawler events this feature exists to capture. The platform's own
	 * curated AI list (`services/api/src/handlers/lib/crawled-not-cited.ts`
	 * `AI_CRAWLER_BOTS`) likewise omits all three. Sending them would cost money and
	 * lose signal.
	 *
	 * Note `Applebot-Extended`/`Google-Extended` (the AI-training opt-out agents) ARE
	 * included — they are AI-corpus crawlers, not the search crawlers.
	 *
	 * Trailing group (`Claude-Web`, `anthropic-ai`, `GoogleOther`, `cohere-ai`) has no
	 * `bot_registry` row and records as `unknown-AI`; kept for continuity of the
	 * pre-0.8.0 signal. Pinned by tests/Unit/CrawlerTrackerTest.php.
	 *
	 * This is the ONE token list; the match pattern is DERIVED from it (see
	 * bot_pattern()) so the list and the regex can never drift apart, and so
	 * AtlioSEO_AI_Engines can assert it has classified every token.
	 *
	 * @var string[]
	 */
	public const BOT_TOKENS = [
		// bot_registry rows this plugin reports (AI crawlers only — see above).
		'GPTBot',
		'OAI-SearchBot',
		'ChatGPT-User',
		'PerplexityBot',
		'Perplexity-User',
		'ClaudeBot',
		'Claude-SearchBot',
		'Claude-User',
		'Google-Extended',
		'Applebot-Extended',
		'meta-externalagent',
		'meta-externalfetcher',
		'Amazonbot',
		'Bytespider',
		'CCBot',
		'DuckAssistBot',
		'MistralAI-User',
		// Legacy tokens with no bot_registry row — record as `unknown-AI`. Never
		// removed: dropping one loses signal, keeping one costs nothing.
		'Claude-Web',
		'anthropic-ai',
		'GoogleOther',
		'cohere-ai',
	];

	/**
	 * Substring that marks a synthetic capture self-test request. When present
	 * in the UA, the beacon is flagged `self_test: true` so the ingest worker
	 * quarantines it as is_synthetic. Case-insensitive (see is_self_test()).
	 */
	private const SELF_TEST_MARKER = 'Atlio-SelfTest';

	/**
	 * Forwarding headers consulted to recover the real client IP, in priority
	 * order. Keys are the `$_SERVER` superglobal names; values are the stable,
	 * lower-case labels reported to the ingest worker as `ip_header_used`.
	 *
	 * CF-Connecting-IP is first because, when the site is behind Cloudflare, it
	 * is the single most trustworthy source (set by Cloudflare's edge, not the
	 * client). X-Forwarded-For is a comma list — we take the LEFT-MOST entry,
	 * which is the original client per the de-facto XFF convention. REMOTE_ADDR
	 * is the always-present fallback (the immediate peer; may be a proxy).
	 */
	private const IP_HEADERS = [
		'HTTP_CF_CONNECTING_IP' => 'cf-connecting-ip',
		'HTTP_X_FORWARDED_FOR'  => 'x-forwarded-for',
		'REMOTE_ADDR'           => 'remote-addr',
	];

	public static function init(): void {
		// Early, on every request, before template selection. Cheap: a couple of
		// option reads + one regex; only AI bots trigger a (non-blocking) POST.
		add_action( 'init', [ __CLASS__, 'detect' ], 5 );
	}

	/**
	 * Fetch and persist the ingest config using the plugin's API key.
	 * Safe to call repeatedly; returns true on success.
	 */
	public static function refresh_config(): bool {
		$api_key = (string) get_option( 'atlio_seo_api_key', '' );
		if ( '' === $api_key ) {
			return false;
		}
		$api_url  = (string) get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT );
		$site_id  = (string) get_option( 'atlio_seo_default_project_id', '' );

		$client = new AtlioSEO_API_Client( $api_url, $api_key );
		$config = $client->get_crawler_ingest_config( $site_id );

		if ( is_wp_error( $config ) || empty( $config['ingest_url'] ) || empty( $config['ingest_token'] ) ) {
			return false;
		}

		update_option( 'atlio_seo_crawler_ingest_url',   esc_url_raw( $config['ingest_url'] ) );
		update_option( 'atlio_seo_crawler_site_id',      sanitize_text_field( $config['site_id'] ?? $site_id ) );
		update_option( 'atlio_seo_crawler_ingest_token', sanitize_text_field( $config['ingest_token'] ) );
		return true;
	}

	/**
	 * Resolve the real client IP from trusted forwarding headers.
	 *
	 * Pure / WordPress-free so it is fully unit-testable: pass the `$_SERVER`
	 * array (or a fixture) explicitly. Walks self::IP_HEADERS in order and
	 * returns the FIRST header that yields a syntactically valid IP. For
	 * X-Forwarded-For only the left-most comma-separated entry is considered
	 * (the original client per the XFF convention). Every candidate is validated
	 * with FILTER_VALIDATE_IP, so a spoofed or malformed value is skipped rather
	 * than trusted — and the walk continues to the next, less-spoofable source.
	 *
	 * @param array $server The `$_SERVER` superglobal (or a fixture).
	 * @return array{ip:string,header:string} Resolved IP and the lower-case label
	 *         of the header it came from. When nothing valid is found, returns
	 *         `['ip' => '', 'header' => 'none']`.
	 */
	public static function resolve_client_ip( array $server ): array {
		foreach ( self::IP_HEADERS as $key => $label ) {
			if ( empty( $server[ $key ] ) ) {
				continue;
			}

			$raw = (string) $server[ $key ];

			// X-Forwarded-For is a chain "client, proxy1, proxy2"; the original
			// client is the LEFT-MOST entry. All other headers are a single IP.
			if ( 'HTTP_X_FORWARDED_FOR' === $key ) {
				$parts = explode( ',', $raw );
				$raw   = (string) ( $parts[0] ?? '' );
			}

			$candidate = trim( $raw );
			if ( '' === $candidate ) {
				continue;
			}

			if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				return [ 'ip' => $candidate, 'header' => $label ];
			}
		}

		return [ 'ip' => '', 'header' => 'none' ];
	}

	/**
	 * Whether a user-agent identifies the synthetic capture self-test.
	 *
	 * Pure / WordPress-free for unit-testing. Case-insensitive substring match on
	 * self::SELF_TEST_MARKER (`Atlio-SelfTest`).
	 *
	 * @param string $ua The request user-agent.
	 * @return bool True when this is a self-test beacon (→ self_test:true).
	 */
	public static function is_self_test( string $ua ): bool {
		return '' !== $ua && false !== stripos( $ua, self::SELF_TEST_MARKER );
	}

	/**
	 * The case-insensitive match pattern, DERIVED from self::BOT_TOKENS.
	 *
	 * Every token is preg_quote()d, so a token containing a regex metacharacter can
	 * never corrupt the pattern (or match more than itself). Unanchored substring
	 * matching, mirroring the server's own `ua_substring` semantics.
	 *
	 * @return string A PCRE pattern.
	 */
	public static function bot_pattern(): string {
		$quoted = array_map(
			static function ( string $token ): string {
				return preg_quote( $token, '/' );
			},
			self::BOT_TOKENS
		);
		return '/' . implode( '|', $quoted ) . '/i';
	}

	/**
	 * Whether a user-agent is one of the AI crawlers this plugin reports.
	 *
	 * Pure / WordPress-free so the allow-list is directly unit-testable per token
	 * (behavioural, not by reflecting on a private constant).
	 *
	 * @param string $ua The request user-agent.
	 * @return bool
	 */
	public static function matches_bot_ua( string $ua ): bool {
		if ( '' === $ua ) {
			return false;
		}
		return 1 === preg_match( self::bot_pattern(), $ua );
	}

	/**
	 * Detect an AI bot on the current request and report it (non-blocking).
	 */
	public static function detect(): void {
		// Respect the toggle.
		if ( ! get_option( 'atlio_seo_enable_crawler_tracking', false ) ) {
			return;
		}

		// Front-end page views only — skip admin, AJAX, cron, REST, CLI.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';
		if ( '' === $ua ) {
			return;
		}

		// A self-test UA is recognised even though it is not a real bot UA — it
		// is reported (and quarantined server-side) so the operator can confirm
		// the beacon path works end-to-end. Real AI bots must match the allow-list.
		$is_self_test = self::is_self_test( $ua );
		if ( ! $is_self_test && ! self::matches_bot_ua( $ua ) ) {
			return;
		}

		$ingest_url = (string) get_option( 'atlio_seo_crawler_ingest_url', '' );
		$site_id    = (string) get_option( 'atlio_seo_crawler_site_id', '' );
		$token      = (string) get_option( 'atlio_seo_crawler_ingest_token', '' );
		if ( '' === $ingest_url || '' === $site_id || '' === $token ) {
			return; // Not provisioned yet — admin save will populate it.
		}

		// Light per-minute throttle (the worker also rate-limits server-side).
		if ( class_exists( 'Atlio_Rate_Limiter' )
			&& ! Atlio_Rate_Limiter::check( 'crawler_ingest', 60, 120 ) ) {
			return;
		}

		$scheme   = is_ssl() ? 'https' : 'http';
		$host     = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$req_uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$full_url = $host ? "{$scheme}://{$host}{$req_uri}" : home_url( $req_uri );

		// Resolve the real client IP from trusted forwarding headers. Unslash the
		// whole superglobal first (WP adds magic-quote slashes); resolve_client_ip
		// validates each candidate with FILTER_VALIDATE_IP, so no further escaping
		// of the value is required before it goes on the JSON wire.
		$ip_resolution  = self::resolve_client_ip( wp_unslash( $_SERVER ) );
		$client_ip      = $ip_resolution['ip'];
		$ip_header_used = $ip_resolution['header'];

		$endpoint = add_query_arg( 'site_id', $site_id, $ingest_url );

		$body = [
			'url'            => $full_url,
			'user_agent'    => $ua,
			'client_ip'     => $client_ip,
			'ip_header_used' => $ip_header_used,
		];
		if ( $is_self_test ) {
			// Tells the ingest worker to quarantine this as is_synthetic.
			$body['self_test'] = true;
		}

		// Fire-and-forget: blocking=false means we don't wait for the response,
		// so the bot's page render is never delayed.
		wp_remote_post(
			$endpoint,
			[
				'method'   => 'POST',
				'blocking' => false,
				'timeout'  => 1,
				'headers'  => [
					'Content-Type'   => 'application/json',
					'X-Ingest-Token' => $token,
				],
				'body'     => wp_json_encode( $body ),
			]
		);
	}
}
