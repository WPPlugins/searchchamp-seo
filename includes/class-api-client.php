<?php
/**
 * Atlio SEO API Client
 *
 * Thin wrapper around wp_remote_request() for communicating with
 * the Atlio SEO REST API. Returns decoded JSON on success or WP_Error.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_API_Client {

	private string $api_url;
	private string $api_key;

	public function __construct( string $api_url = '', string $api_key = '' ) {
		$this->api_url = rtrim( $api_url ?: get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT ), '/' );
		$this->api_key = $api_key ?: (string) get_option( 'atlio_seo_api_key', '' );
	}

	/**
	 * Make an API request.
	 *
	 * @param string $method   HTTP method (GET, POST, PATCH, DELETE).
	 * @param string $endpoint API endpoint path, e.g. '/v1/users/me'.
	 * @param array  $body     Request body (encoded as JSON for non-GET requests).
	 *
	 * @return array|WP_Error Decoded response array on success, WP_Error on failure.
	 */
	public function request( string $method, string $endpoint, array $body = [] ): array|WP_Error {
		// /v1/wp/* routes live on the Feature API gateway (features-api[-dev]),
		// NOT the legacy API base. Only crawler-ingest-config was special-cased
		// before, so status/activate/etc. 403'd on the default URL — route every
		// /v1/wp/* call through features_api_base(). (Found via live plugin test.)
		$base = ( 0 === strpos( $endpoint, '/v1/wp/' ) ) ? $this->features_api_base() : $this->api_url;
		$url  = $base . $endpoint;
		$args = [
			'method'  => strtoupper( $method ),
			'headers' => [
				'Content-Type'  => 'application/json',
				// Belt-and-braces: the Atlio custom authorizer accepts either
				// Authorization: Bearer atl_<key> or X-API-Key. Send both so the
				// plugin works regardless of any proxy/CDN that strips one header.
				'Authorization' => 'Bearer ' . $this->api_key,
				'X-API-Key'     => $this->api_key,
				'User-Agent'    => 'AtlioSEO-WP/' . ATLIO_SEO_VERSION,
			],
			'timeout' => 15,
		];

		if ( ! empty( $body ) && strtoupper( $method ) !== 'GET' ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			// Central auth-loss handling: a 401 from ANY Atlio call raises the
			// persistent "reconnect" admin notice (see AtlioSEO_Admin) instead of
			// leaking a raw "API error 401" into a widget / Bulk Meta result.
			if ( 401 === (int) $code ) {
				self::flag_auth_error();
			}
			$message = $data['errors'][0]['message'] ?? "API error {$code}";
			return new WP_Error( 'atlio_api_error', $message, [ 'status' => $code ] );
		}

		// A successful call proves auth is currently valid → clear any prior
		// auth-loss incident so the notice does not linger after a reconnect.
		self::clear_auth_error();

		// The declared return is array|WP_Error, but a 2xx body can decode to a
		// non-array: an empty 204 (deactivate/heartbeat) decodes to null, or a bare
		// JSON scalar from a proxy/CDN ("ok", true, 123). Coalesce anything
		// non-array to [] so the return type holds and no TypeError is thrown.
		if ( ! is_array( $data ) ) {
			return [];
		}
		$payload = $data['data'] ?? $data;
		return is_array( $payload ) ? $payload : [];
	}

	/**
	 * Record a 401 auth-loss incident (once per continuous outage). The admin
	 * notice keys off atlio_seo_auth_error['incident']; the id stays stable while
	 * auth is broken and is regenerated only after a success clears it, so a
	 * dismiss silences one incident without hiding a later, distinct failure.
	 */
	private static function flag_auth_error(): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		$existing = get_option( 'atlio_seo_auth_error', [] );
		if ( is_array( $existing ) && ! empty( $existing['incident'] ) ) {
			return; // keep the same incident until a success clears it.
		}
		update_option(
			'atlio_seo_auth_error',
			[
				'incident' => substr( hash( 'sha256', uniqid( 'atlio_auth_', true ) ), 0, 16 ),
				'at'       => time(),
			]
		);
	}

	/**
	 * Clear a recorded auth-loss incident after any successful authenticated call.
	 */
	private static function clear_auth_error(): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'delete_option' ) ) {
			return;
		}
		if ( false !== get_option( 'atlio_seo_auth_error', false ) ) {
			delete_option( 'atlio_seo_auth_error' );
		}
	}

	/**
	 * Verify credentials by calling GET /v1/wp/status.
	 *
	 * Always passes ?wp_url=<own host> so the API can disambiguate when a
	 * workspace has multiple WP sites sharing the same workspace site_key.
	 * Without it, the endpoint returns the most-recently-registered
	 * wp_connections row regardless of which plugin asked, which surfaces
	 * the wrong site name/URL in our admin UI on multi-site workspaces.
	 */
	public function verify_connection(): array|WP_Error {
		$wp_url   = home_url();
		$endpoint = '/v1/wp/status?wp_url=' . rawurlencode( $wp_url );
		return $this->request( 'GET', $endpoint );
	}

	/**
	 * Activate the plugin connection via POST /v1/wp/plugin/activate.
	 *
	 * This endpoint is unauthenticated at the API Gateway level — the
	 * site_key in the body is the credential. Returns atlio_connection_id,
	 * signing_secret (stored once), and workspace_name on success.
	 *
	 * @param string $site_key      The site_key shown in the Atlio SEO dashboard install snippet.
	 * @param string $plugin_version The current plugin version constant.
	 *
	 * @return array|WP_Error Decoded response data on success, WP_Error on failure.
	 */
	public function plugin_activate( string $site_key, string $plugin_version ): array|WP_Error {
		$wp_url = rtrim( home_url(), '/' );

		// plugin/activate uses the site_key in the body, NOT as a bearer token.
		// Build the request manually to avoid sending the API key as Authorization.
		// On the Feature API gateway (features-api[-dev]), like all /v1/wp/* routes.
		$url  = $this->features_api_base() . '/v1/wp/plugin/activate';
		$body = wp_json_encode(
			[
				'wp_url'         => $wp_url,
				'site_key'       => $site_key,
				'plugin_version' => $plugin_version,
			]
		);

		$response = wp_remote_post(
			$url,
			[
				'headers' => [
					'Content-Type' => 'application/json',
					'User-Agent'   => 'AtlioSEO-WP/' . $plugin_version,
				],
				'body'    => $body,
				'timeout' => 15,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$message = $data['message'] ?? "Activation failed (HTTP {$code})";
			return new WP_Error( 'atlio_activate_error', $message, [ 'status' => $code ] );
		}

		return $data['data'] ?? $data;
	}

	/**
	 * Map the configured (legacy) API URL to the matching Feature API base.
	 *
	 * All /v1/wp/* routes (activate, heartbeat, status, content/score, keywords,
	 * crawler-ingest-config) live on the Feature API gateway
	 * (features-api.searchchamp.com / features-api-dev.searchchamp.dev), a
	 * different host from the legacy API.
	 */
	private function features_api_base(): string {
		return self::features_base_for( $this->api_url );
	}

	/**
	 * Resolve the Feature API base for a configured legacy API URL.
	 *
	 * Selection is PROD-by-default: the features gateway is dev ONLY when the
	 * configured URL carries an explicit dev marker. An unrecognized/custom URL
	 * therefore resolves to the PRODUCTION features gateway — it never silently
	 * falls back to the dev host (which would leak a customer's live traffic to a
	 * throwaway environment). Pure + static so the heartbeat sender and unit tests
	 * can call it without an instance.
	 *
	 * @param string $api_url The configured legacy API URL.
	 * @return string The features gateway base URL (no trailing slash).
	 */
	public static function features_base_for( string $api_url ): string {
		return self::is_dev_api_url( $api_url )
			? ATLIO_SEO_FEATURES_API_URL_DEV
			: ATLIO_SEO_FEATURES_API_URL_PROD;
	}

	/**
	 * Whether a configured API URL names a DEV environment.
	 *
	 * THE canonical dev/prod predicate. Before spec-007 this test existed in four
	 * near-identical copies (here plus three `dashboard_url()` helpers), which is
	 * why the 2026-07-22 domain move corrected none of them — a domain change
	 * needed four edits and got zero. Everything now delegates here.
	 *
	 * PROD-BY-DEFAULT: an unrecognised or custom URL is treated as PRODUCTION. It
	 * must never silently fall back to dev, which would leak a customer's live
	 * traffic into a throwaway environment.
	 *
	 * LEGACY TOKENS ARE RETAINED ON PURPOSE (decisions/007-legacy-dev-detection-retained.md).
	 * This reads a PERSISTED per-site option, not the constant: installs in the
	 * field still store the retired `features-api-dev` host and friends. Dropping
	 * legacy recognition would stop classifying those as dev and resolve them to
	 * the PRODUCTION gateway — a dev site's traffic landing in prod. Recognition is
	 * not trust: a match only selects between two first-party bases the plugin
	 * already ships. (Contrast AtlioSEO_Media_Handler's allowlist, where the retired
	 * hosts were REMOVED precisely because a match there grants fetch trust.)
	 *
	 * KNOWN LOOSENESS, pre-existing and deliberately not narrowed here: the `-dev.`
	 * catch-all matches any host containing that substring, including a customer's
	 * own self-hosted `api-dev.` gateway. The option is user-editable and already
	 * populated in the field, so tightening it is a behaviour change that needs its
	 * own migration story.
	 *
	 * @param string $api_url The configured legacy API URL.
	 * @return bool True when the URL names a dev environment.
	 */
	public static function is_dev_api_url( string $api_url ): bool {
		$dev_markers = [
			// Current (SearchChamp) hosts.
			'api-dev.searchchamp.dev',
			'features-api-dev.searchchamp.dev',
			// Retired (atlio.ai) hosts — still stored by installs in the field.
			'api-dev.atlio.ai',
			'dev.atlio.ai',
			// Environment-agnostic markers.
			'features-api-dev',
			'-dev.',
		];

		foreach ( $dev_markers as $marker ) {
			if ( false !== strpos( $api_url, $marker ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The SearchChamp app base URL for a configured API URL — the target of every
	 * "Manage in SearchChamp" / "Open Dashboard" deep link.
	 *
	 * Lives here, next to `is_dev_api_url()`, so the app link and the API base can
	 * never disagree about which environment an install is on.
	 *
	 * NOTE the dev host is the APEX `searchchamp.dev`. `dev.searchchamp.dev` does
	 * NOT resolve (verified 2026-07-27) — and the pre-0.9.1 `dev.atlio.ai` was
	 * NXDOMAIN, which is why the lock-banner escape hatch was a dead link.
	 *
	 * @param string $api_url The configured legacy API URL.
	 * @return string App base URL, no trailing slash.
	 */
	public static function app_base_for( string $api_url ): string {
		return self::is_dev_api_url( $api_url ) ? 'https://searchchamp.dev' : 'https://searchchamp.com';
	}

	/**
	 * Best-effort server-side revoke of this connection (Disconnect control).
	 *
	 * DELETE {features-api}/v1/wp/plugin/deactivate with the connection id so the
	 * backend stops pushing signed fixes to a site the owner just disconnected.
	 * The caller treats any failure as non-fatal (local credentials are cleared
	 * regardless).
	 *
	 * @param string $connection_id The stored atlio_connection_id.
	 * @return array|WP_Error
	 */
	public function plugin_disconnect( string $connection_id ): array|WP_Error {
		return $this->request(
			'DELETE',
			'/v1/wp/plugin/deactivate',
			[
				'wp_url'        => rtrim( home_url(), '/' ),
				'connection_id' => $connection_id,
			]
		);
	}

	/**
	 * Fetch the AI-visibility snapshot for this site (chunk 10).
	 *
	 * GET {features-api}/v1/wp/ai-visibility?wp_url=<home>&window=<7d|30d|90d>
	 * The connected site auto-resolves from the site_key; wp_url is passed to
	 * disambiguate a workspace with multiple WP sites (parity with
	 * verify_connection). Routes through request() so /v1/wp/* gateway selection
	 * and the central 401 auth-loss handling apply uniformly.
	 *
	 * @param string $window One of 7d|30d|90d (default 30d).
	 * @param string $site_id Optional explicit Atlio site UUID.
	 * @return array|WP_Error Flat AI-visibility payload on success.
	 */
	public function get_ai_visibility( string $window = '30d', string $site_id = '' ): array|WP_Error {
		$params = [ 'wp_url' => rtrim( home_url(), '/' ) ];
		if ( '' !== $window ) {
			$params['window'] = $window;
		}
		if ( '' !== $site_id ) {
			$params['site_id'] = $site_id;
		}
		return $this->request( 'GET', '/v1/wp/ai-visibility?' . http_build_query( $params ) );
	}

	/**
	 * Roll back one publish-history entry (chunk 12 — reversible undo).
	 *
	 * POST {features-api}/v1/wp/publish-history/{id}/rollback with the site_key as
	 * a Bearer token (handled by request()). In plugin-mode the PLATFORM does NOT
	 * push to WordPress — this route hands back the `restored_payload` (the state to
	 * restore the live post TO); the caller (AtlioSEO_Rollback) then applies it to
	 * the live post via WP so the page actually reverts.
	 *
	 * On success returns the flat rollback envelope:
	 *   { ok, rolled_back, history_id, rollback_history_id, wp_post_id (string),
	 *     post_type, restored_payload, applied_payload }
	 * Errors surface as WP_Error via request(): 400 bad id, 401 unauth, 404 unknown
	 * / other-tenant, 409 no_rollback_payload.
	 *
	 * @param string $history_id The platform publish-history id to roll back.
	 * @return array|WP_Error
	 */
	public function publish_history_rollback( string $history_id ): array|WP_Error {
		$id = rawurlencode( $history_id );
		return $this->request( 'POST', '/v1/wp/publish-history/' . $id . '/rollback' );
	}

	/**
	 * Fetch the AI-crawler ingest config for this site.
	 *
	 * GET {features-api}/v1/wp/crawler-ingest-config?wp_url=<home>[&site_id=<uuid>]
	 * Authenticated with the plugin's existing API key. Returns
	 * { ingest_url, site_id, ingest_token } so the crawler tracker can report
	 * AI-bot visits without the user pasting any middleware.
	 *
	 * @param string $site_id Optional explicit Atlio site UUID (default project).
	 * @return array|WP_Error
	 */
	public function get_crawler_ingest_config( string $site_id = '' ): array|WP_Error {
		$params = [ 'wp_url' => rtrim( home_url(), '/' ) ];
		if ( '' !== $site_id ) {
			$params['site_id'] = $site_id;
		}
		$url = $this->features_api_base() . '/v1/wp/crawler-ingest-config?' . http_build_query( $params );

		$response = wp_remote_get(
			$url,
			[
				'headers' => [
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $this->api_key,
					'X-API-Key'     => $this->api_key,
					'User-Agent'    => 'AtlioSEO-WP/' . ATLIO_SEO_VERSION,
				],
				'timeout' => 15,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$message = $data['message'] ?? "Crawler config error (HTTP {$code})";
			return new WP_Error( 'atlio_crawler_config_error', $message, [ 'status' => $code ] );
		}

		return $data['data'] ?? $data;
	}
}
