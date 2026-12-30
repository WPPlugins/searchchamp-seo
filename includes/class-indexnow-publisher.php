<?php
/**
 * IndexNow publisher (spec-041 US6 / FR-019).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * HONESTY (FR-019 / FR-025, ship-blocking):
 *   IndexNow is BING's protocol. A submission reaches Bing and the IndexNow
 *   participant search engines, so Bing-derived AI surfaces — specifically
 *   **ChatGPT Search and Microsoft Copilot** — can pick up the new/updated URL
 *   quickly. It does **NOT** submit to Google, Gemini, Perplexity, or Claude.
 *   Position it everywhere as a **"Bing → ChatGPT/Copilot only"** fast path —
 *   never imply broad AI coverage.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * What this class does:
 *   - On `transition_post_status` (to `publish`), enqueues EXACTLY ONE deferred
 *     submission via `wp_schedule_single_event` so the editor save is NEVER
 *     blocked by an outbound HTTP call. Revisions, autosaves, and any transition
 *     that does not END at `publish` are skipped, and a second firing for the
 *     same post is de-duped (one publish → one IndexNow batch — SC-009).
 *   - Generates + persists a per-site IndexNow key (32 hex chars) on first use
 *     and serves it verbatim at the site root as `{key}.txt` via a REST route
 *     (IndexNow verifies the file content equals the `key` field, AC US6.2).
 *   - In the deferred callback, VALIDATES the submitted URL's host against the
 *     site host BEFORE the network call. IndexNow silently rejects (HTTP 422)
 *     any URL whose host/scope differs from `keyLocation`'s host, so a local
 *     host-match gate turns that silent server-side failure into a local skip.
 *   - POSTs the canonical IndexNow wire shape:
 *       POST https://api.indexnow.org/indexnow
 *       { "host", "key", "keyLocation", "urlList": [<url>] }
 *     (protocol reference: https://www.indexnow.org/documentation — key is
 *     hex, 8–128 chars; `{key}.txt` at host root must equal `key`.)
 *   - INSPECTS the response (spec-105 US2, FR-005) — this call is blocking,
 *     which is safe because it already runs OUTSIDE the editor request (the
 *     deferred cron callback above), so nothing user-facing is stalled.
 *     200/202 -> recorded success. 400/403/422 -> recorded terminal failure,
 *     NEVER retried. 429 (or an unexpected status / raw transport failure)
 *     -> a bounded, backed-off retry (re-schedules itself with an
 *     incremented attempt counter), eventually recorded as a terminal
 *     failure once MAX_ATTEMPTS is exhausted. Every outcome -- including an
 *     in-progress retry -- is appended to a bounded rolling log
 *     (`atlio_seo_indexnow_log`); nothing is ever silently dropped.
 *
 * Mirrors the house unit-tier seams: pure predicates (`extract_host`,
 * `is_host_match`, `should_submit`) are WordPress-free and directly testable;
 * the WP-dependent hot path uses `get_option`/`update_option`,
 * `wp_schedule_single_event`, and `wp_remote_post` exactly like
 * class-crawler-tracker.php.
 *
 * @package Atlio_SEO
 * @since   0.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_IndexNow_Publisher {

	/**
	 * Canonical IndexNow submission endpoint (the protocol hub fans out to all
	 * participating engines). https://www.indexnow.org/documentation
	 */
	private const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Cron hook for the deferred per-URL submission. The single argument is the
	 * URL string; de-dupe relies on `wp_next_scheduled( CRON_HOOK, [ $url ] )`.
	 */
	public const CRON_HOOK = 'atlio_seo_indexnow_submit';

	/**
	 * wp_option key holding the per-site IndexNow key (32 hex chars).
	 */
	private const KEY_OPTION = 'atlio_seo_indexnow_key';

	/**
	 * Enable toggle. IndexNow is opt-in (parity with crawler tracking) — the
	 * publish hook is a no-op until the operator turns it on.
	 */
	private const ENABLE_OPTION = 'atlio_seo_enable_indexnow';

	/**
	 * Length (hex chars) of a freshly minted key. 32 sits comfortably inside the
	 * IndexNow 8–128 bound with ample entropy.
	 */
	private const KEY_HEX_LENGTH = 32;

	/**
	 * spec-105 US2 (FR-005) — response-code handling.
	 *
	 * Bounded retry budget for a 429 (or a raw transport failure / unexpected
	 * status): 3 total attempts (the original + 2 retries) with exponential
	 * backoff, never retried forever. Terminal codes (400/403/422) are NEVER
	 * retried — the submission itself is rejected, not merely delayed.
	 */
	private const MAX_ATTEMPTS             = 3;
	private const RETRY_BASE_DELAY_SECONDS = 60;

	/**
	 * wp_option key holding a bounded rolling log of submission outcomes
	 * (success/retrying/failed), so a submission is NEVER silently dropped —
	 * every outcome, including an in-progress retry, is recorded.
	 */
	private const LOG_OPTION      = 'atlio_seo_indexnow_log';
	private const LOG_MAX_ENTRIES = 100;

	/**
	 * Register WP hooks. Called once from the plugin bootstrap (loader).
	 */
	public static function init(): void {
		add_action( 'transition_post_status', [ __CLASS__, 'on_transition' ], 10, 3 );
		// accepted_args=2: a bounded 429/error retry re-schedules with an
		// incremented attempt counter (FR-005); the ORIGINAL publish-triggered
		// schedule in on_transition() passes only [$url], and $attempt's
		// default (0) covers that call transparently.
		add_action( self::CRON_HOOK, [ __CLASS__, 'submit_url' ], 10, 2 );
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		// Serve {key}.txt at the LITERAL host root. IndexNow's keyLocation is
		// https://<host>/<key>.txt and the protocol's ownership-scope rule
		// requires the key file to sit at (or above) the submitted URLs' path —
		// root-level post URLs are only in scope when the key is at root. The
		// REST route below is a testable fallback but is NOT where IndexNow
		// looks; without this root interceptor every submission 404s on
		// verification. Priority 0 so we answer before any routing/redirect.
		add_action( 'init', [ __CLASS__, 'maybe_serve_key_at_root' ], 0 );
	}

	/**
	 * Serve the IndexNow `{key}.txt` verbatim at the site root and exit.
	 *
	 * Direct REQUEST_URI interception (the standard ads.txt / key-file pattern) —
	 * no rewrite rule or flush dependency. Fires only when the requested path is
	 * exactly `<key>.txt` for THIS site's provisioned key, so there is no
	 * collision surface and no secret exposure (the key is the public IndexNow
	 * verification token by design).
	 *
	 * @return void
	 */
	public static function maybe_serve_key_at_root(): void {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( '' === $key || ! self::is_valid_key( $key ) ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( (string) $uri, PHP_URL_PATH );
		if ( ! self::is_key_request_path( $path, $key ) ) {
			return;
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: noindex' );
		}
		echo esc_html( $key );
		exit;
	}

	/**
	 * Pure predicate: is this request path the root key-file for `$key`?
	 *
	 * The served path MUST equal the path of the `keyLocation` we send to
	 * IndexNow (`https://<host>/<key>.txt` → path `/<key>.txt`), otherwise
	 * verification 404s. WordPress-free so it is directly unit-testable.
	 *
	 * @param string $path The URL path (already query-stripped), e.g. '/ab12.txt'.
	 * @param string $key  The provisioned IndexNow key.
	 * @return bool
	 */
	public static function is_key_request_path( string $path, string $key ): bool {
		if ( '' === $key ) {
			return false;
		}
		return ltrim( $path, '/' ) === $key . '.txt';
	}

	/**
	 * Register the `{key}.txt` verification route at the site root.
	 *
	 * IndexNow checks `https://<host>/<key>.txt` and requires the body to be the
	 * key, character-for-character. We expose it through the REST API under the
	 * plugin namespace; a rewrite that mounts it at the literal site root is the
	 * v2 integration concern — the REST route makes the contract testable and
	 * always reachable. The route is registered only once a key exists.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( '' === $key ) {
			return;
		}

		register_rest_route(
			'atlio/v1',
			'/indexnow-key/' . $key . '.txt',
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'serve_key' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Serve the IndexNow key verbatim (text/plain), or 404 when unprovisioned.
	 *
	 * The body is the raw key string — NO JSON envelope — because IndexNow
	 * verifies the served file content equals the submitted `key` exactly.
	 *
	 * @param WP_REST_Request $request Incoming request (unused; route is keyed).
	 * @return WP_REST_Response
	 */
	public static function serve_key( WP_REST_Request $request ): WP_REST_Response {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( '' === $key ) {
			return new WP_REST_Response( 'Not found', 404 );
		}

		$response = new WP_REST_Response( $key, 200 );
		if ( method_exists( $response, 'header' ) ) {
			$response->header( 'Content-Type', 'text/plain; charset=utf-8' );
		}
		return $response;
	}

	/**
	 * Get the persisted IndexNow key, minting + storing one on first use.
	 *
	 * Idempotent: a non-empty stored key is returned unchanged. A new key is 32
	 * lower-case hex chars (well inside IndexNow's 8–128 hex bound).
	 *
	 * @return string The 32-hex-char key.
	 */
	public static function get_or_create_key(): string {
		$existing = (string) get_option( self::KEY_OPTION, '' );
		if ( '' !== $existing && self::is_valid_key( $existing ) ) {
			return $existing;
		}

		$key = self::generate_key();
		update_option( self::KEY_OPTION, $key );
		return $key;
	}

	/**
	 * Generate a fresh IndexNow key: KEY_HEX_LENGTH lower-case hex chars.
	 *
	 * Pure (no WP). Uses random_bytes (CSPRNG) so the key is unguessable; falls
	 * back deterministically only if the platform lacks a CSPRNG, which it won't
	 * on any supported PHP 8.0+ runtime.
	 *
	 * @return string
	 */
	public static function generate_key(): string {
		$bytes = (int) ceil( self::KEY_HEX_LENGTH / 2 );
		try {
			$raw = random_bytes( $bytes );
		} catch ( \Exception $e ) {
			// random_bytes throws only when no CSPRNG is available. Degrade to a
			// time+entropy hash so the feature still works (key uniqueness, not
			// secrecy, is what IndexNow relies on).
			$raw = hash( 'sha256', uniqid( (string) wp_rand(), true ), true );
		}
		return substr( bin2hex( $raw ), 0, self::KEY_HEX_LENGTH );
	}

	/**
	 * Whether a string is a syntactically valid IndexNow key (8–128 hex chars).
	 *
	 * Pure (no WP).
	 *
	 * @param string $key Candidate key.
	 * @return bool
	 */
	public static function is_valid_key( string $key ): bool {
		return (bool) preg_match( '/^[a-f0-9]{8,128}$/i', $key );
	}

	/**
	 * Extract the lower-case host of a URL, or '' when it has none.
	 *
	 * Pure (no WP) — wrappers (wp_parse_url) are the stubbed boundary. Used by
	 * is_host_match() for the client-side host gate.
	 *
	 * @param string $url Absolute URL.
	 * @return string Lower-case host, or '' if not parseable.
	 */
	public static function extract_host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}
		return strtolower( $host );
	}

	/**
	 * Whether `$url`'s host EXACTLY equals the submitting site host.
	 *
	 * Pure (no WP). A subdomain or any foreign host is NOT a match — IndexNow
	 * scopes a key to a single host and silently 422s a cross-host submission,
	 * so we reject mismatches locally before the network call (AC US6.2).
	 *
	 * @param string $url       URL to submit.
	 * @param string $site_host Lower-case host of this site (from home_url()).
	 * @return bool
	 */
	public static function is_host_match( string $url, string $site_host ): bool {
		$url_host = self::extract_host( $url );
		if ( '' === $url_host || '' === $site_host ) {
			return false;
		}
		return $url_host === strtolower( $site_host );
	}

	/**
	 * Whether a status transition should trigger an IndexNow submission.
	 *
	 * Pure-ish (no option reads; uses only wp_is_post_revision/autosave, both
	 * stubbed in the unit tier). True ONLY when the post ENDS at `publish` and is
	 * neither a revision nor an autosave. The OLD status is irrelevant for the
	 * end-state (publish→publish is a meaningful update and qualifies); what
	 * matters is that the NEW status is `publish`.
	 *
	 * @param string $new_status New post status.
	 * @param string $old_status Previous post status (unused beyond clarity).
	 * @param object $post       The WP_Post (or stub) being transitioned.
	 * @return bool
	 */
	public static function should_submit( string $new_status, string $old_status, $post ): bool {
		unset( $old_status ); // End-state gate: only $new_status matters.

		if ( 'publish' !== $new_status ) {
			return false;
		}
		if ( ! is_object( $post ) ) {
			return false;
		}
		if ( wp_is_post_revision( $post ) ) {
			return false;
		}
		if ( wp_is_post_autosave( $post ) ) {
			return false;
		}
		return true;
	}

	/**
	 * `transition_post_status` callback — enqueue ONE deferred submission.
	 *
	 * Never makes a network call here; it only schedules a single cron event so
	 * the editor save returns immediately (FR-019, acceptance 1). `should_submit`
	 * filters out revisions/autosaves/non-publish transitions, and
	 * `wp_next_scheduled` de-dupes so a single publish yields one batch (SC-009).
	 *
	 * @param string $new_status New post status.
	 * @param string $old_status Previous post status.
	 * @param object $post       The WP_Post (or stub) being transitioned.
	 * @return void
	 */
	public static function on_transition( string $new_status, string $old_status, $post ): void {
		if ( ! get_option( self::ENABLE_OPTION, false ) ) {
			return;
		}
		if ( ! self::should_submit( $new_status, $old_status, $post ) ) {
			return;
		}

		$url = (string) get_permalink( $post );
		if ( '' === $url ) {
			return;
		}

		// De-dupe: a single publish can fire transition_post_status more than
		// once; only the first schedules. One publish → one IndexNow batch.
		if ( false !== wp_next_scheduled( self::CRON_HOOK, [ $url ] ) ) {
			return;
		}

		// Ensure a key exists before we promise to submit (the deferred callback
		// also guards, but minting here keeps the served {key}.txt in step).
		self::get_or_create_key();

		wp_schedule_single_event( time(), self::CRON_HOOK, [ $url ] );
	}

	/**
	 * Deferred cron callback — validate host, POST to IndexNow, then INSPECT the
	 * response (FR-005) and record/retry accordingly.
	 *
	 * Runs OUTSIDE the editor request (scheduled by on_transition(), or by this
	 * method itself on a bounded 429/error retry) — the editor save is never
	 * blocked either way, so inspecting the response here (blocking=true) is
	 * safe and necessary: a fire-and-forget submission can never be verified,
	 * which is exactly the gap FR-005 closes. Validates the URL host against
	 * the site host BEFORE the network call (AC US6.2) so a cross-host URL is
	 * skipped locally rather than failing silently server-side (HTTP 422).
	 *
	 * @param string $url     The URL to submit.
	 * @param int    $attempt Zero-based retry counter (0 = original attempt).
	 * @return void
	 */
	public static function submit_url( string $url, int $attempt = 0 ): void {
		$url = (string) $url;
		if ( '' === $url ) {
			return;
		}

		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( '' === $key || ! self::is_valid_key( $key ) ) {
			// No provisioned key → nothing authenticates the submission. Skip.
			return;
		}

		$site_host = self::extract_host( home_url( '/' ) );
		if ( '' === $site_host ) {
			return;
		}

		// CLIENT-SIDE host-match gate (AC US6.2): reject before any network call.
		if ( ! self::is_host_match( $url, $site_host ) ) {
			return;
		}

		$key_location = 'https://' . $site_host . '/' . $key . '.txt';

		$body = [
			'host'        => $site_host,
			'key'         => $key,
			'keyLocation' => $key_location,
			'urlList'     => [ $url ],
		];

		$response = wp_remote_post(
			self::ENDPOINT,
			[
				'method'   => 'POST',
				'blocking' => true,
				'timeout'  => 10,
				'headers'  => [
					'Content-Type' => 'application/json',
				],
				'body'     => wp_json_encode( $body ),
			]
		);

		self::handle_response( $url, $attempt, $response );
	}

	/**
	 * Inspect an IndexNow response and record/retry the outcome (FR-005).
	 *
	 * 200/202 -> recorded success. 400/403/422 -> recorded terminal failure,
	 * NEVER retried (the submission itself was rejected). 429, an unexpected
	 * status, or a raw transport failure (WP_Error) -> a bounded, backed-off
	 * retry; once MAX_ATTEMPTS is exhausted, recorded as a terminal failure.
	 * Every branch calls record_outcome() — a submission is never silently
	 * dropped.
	 *
	 * @param string        $url     The submitted URL.
	 * @param int           $attempt The attempt number this response is for.
	 * @param array|WP_Error $response The wp_remote_post() return value.
	 * @return void
	 */
	private static function handle_response( string $url, int $attempt, $response ): void {
		if ( is_wp_error( $response ) ) {
			self::retry_or_exhaust( $url, $attempt, 0, $response->get_error_message() );
			return;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 === $code || 202 === $code ) {
			self::record_outcome( $url, 'success', $code, '' );
			return;
		}

		if ( in_array( $code, [ 400, 403, 422 ], true ) ) {
			self::record_outcome( $url, 'failed', $code, (string) wp_remote_retrieve_body( $response ) );
			return;
		}

		// 429 and any other unexpected status (5xx, 0, ...) share the same
		// bounded-retry treatment — IndexNow's documented transient case is
		// 429, but an undocumented status is safer treated as transient than
		// as an immediate terminal rejection.
		self::retry_or_exhaust( $url, $attempt, $code, (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Schedule a backed-off retry, or give up as a terminal failure once
	 * MAX_ATTEMPTS is exhausted (never retries forever).
	 *
	 * @param string $url     The submitted URL.
	 * @param int    $attempt The attempt number that just failed.
	 * @param int    $code    HTTP status code (0 for a raw transport failure).
	 * @param string $reason  Response body or error message, for the log.
	 * @return void
	 */
	private static function retry_or_exhaust( string $url, int $attempt, int $code, string $reason ): void {
		if ( $attempt >= self::MAX_ATTEMPTS - 1 ) {
			self::record_outcome( $url, 'failed', $code, 'retries exhausted: ' . $reason );
			return;
		}

		self::record_outcome( $url, 'retrying', $code, $reason );

		$delay = self::RETRY_BASE_DELAY_SECONDS * ( 2 ** $attempt );
		wp_schedule_single_event( time() + $delay, self::CRON_HOOK, [ $url, $attempt + 1 ] );
	}

	/**
	 * Append a submission outcome to the bounded rolling log (never silently
	 * dropped — FR-005 / Edge Cases), and surface a non-success outcome to the
	 * PHP error log for ops visibility (mirrors class-rate-limiter.php's
	 * `[atlio-*]`-tagged error_log convention).
	 *
	 * @param string $url    The submitted URL.
	 * @param string $status One of 'success' | 'retrying' | 'failed'.
	 * @param int    $code   HTTP status code (0 for a raw transport failure).
	 * @param string $reason Response body or error message; '' for a clean success.
	 * @return void
	 */
	public static function record_outcome( string $url, string $status, int $code, string $reason ): void {
		$log = get_option( self::LOG_OPTION, [] );
		if ( ! is_array( $log ) ) {
			$log = [];
		}
		$log[] = [
			'url'    => $url,
			'status' => $status,
			'code'   => $code,
			'reason' => $reason,
			'time'   => time(),
		];
		if ( count( $log ) > self::LOG_MAX_ENTRIES ) {
			$log = array_slice( $log, -self::LOG_MAX_ENTRIES );
		}
		update_option( self::LOG_OPTION, $log, false );

		// Gated on WP_DEBUG — the durable record is the bounded LOG_OPTION written
		// just above and surfaced in the AI Search Readiness panel.
		if ( 'success' !== $status && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				'[atlio-indexnow] %s url=%s code=%d reason=%s',
				$status,
				$url,
				$code,
				$reason
			) );
		}
	}

	/**
	 * Public `keyLocation` for the current key (https://<host>/<key>.txt).
	 *
	 * Convenience for admin display; returns '' when no key/host is resolvable.
	 *
	 * @return string
	 */
	public static function key_location(): string {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( '' === $key ) {
			return '';
		}
		$site_host = self::extract_host( home_url( '/' ) );
		if ( '' === $site_host ) {
			return '';
		}
		return 'https://' . $site_host . '/' . $key . '.txt';
	}
}
