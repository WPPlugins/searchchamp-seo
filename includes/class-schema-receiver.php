<?php
/**
 * Atlio SEO Schema-Config Receiver
 *
 * Registers and handles POST /wp-json/atlio/v1/schema-config — receives a
 * signed schema-config push from the Atlio mono (the
 * PUT /v1/sites/{siteId}/wp/schema-config user-authed route → per-site signer)
 * and persists the two options the front-end schema engine reads:
 *
 *   - atlio_schema_sameas       (array<string> of http(s) URLs)
 *   - atlio_schema_wikidata_qid (string `Qxxx` or '')
 *
 * Those options are consumed by AtlioSEO_Schema (includes/class-schema.php,
 * spec-041 T035) via read_same_as_option() and get_option('atlio_schema_wikidata_qid').
 *
 * Cross-repo contract (all three sides MUST match — do not deviate):
 *   - Wire body: { "same_as": string[], "wikidata_qid": string|null }
 *   - Signature (ADR 040-E, require_timestamp = TRUE — this is a /config control
 *     message, NOT a legacy body-only receiver): the signer computes
 *       'sha256=' . hash_hmac('sha256', "{ts}.{rawBody}", perSiteSecret)
 *     with the SAME secret the plugin stores in option
 *     'atlio_seo_plugin_nonce_secret'. Verified here via
 *     AtlioSEO_Signed_Request::verify($request, true).
 *
 * Security model (mirrors class-llms-txt-receiver.php):
 *   - HMAC + timestamp signature verification happens BEFORE any option write
 *     (the only earlier touch is get_option() to load the shared secret).
 *   - hash_equals() constant-time comparison lives inside the shared verifier.
 *   - Rate limiting + IP-change alerting via Atlio_Rate_Limiter (SECURITY-T5).
 *
 * @package Atlio_SEO
 * @since 0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Schema_Receiver {

	/**
	 * Max body size in bytes (64 KB — schema-config is a tiny control payload).
	 */
	const MAX_BODY_BYTES = 65536;

	/**
	 * Register WP hooks. Call once from the plugin bootstrap.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Register REST routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			'atlio/v1',
			'/schema-config',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_push' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);
	}

	/**
	 * Permission callback — gate the route behind the shared rate limiter.
	 *
	 * Auth (HMAC + timestamp) is verified inside the handler, NOT here. This
	 * callback exists only to short-circuit obvious flooding before any work is
	 * done. The handler itself remains the source of truth for rejection.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error true to allow; WP_Error on rate-limit overflow.
	 */
	public static function check_rate_limit( WP_REST_Request $request ) {
		$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		$key    = Atlio_Rate_Limiter::key_from_request( $request, $secret );

		if ( ! Atlio_Rate_Limiter::check( $key ) ) {
			return new WP_Error(
				'rate_limited',
				'Too many requests',
				[ 'status' => 429 ]
			);
		}

		return true;
	}

	/**
	 * Handle an incoming schema-config push.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_push( WP_REST_Request $request ): WP_REST_Response {

		// ------------------------------------------------------------------
		// Step 1 — Get raw body and signature header.
		// MUST use get_body() — php://input is already consumed by the REST API.
		// ------------------------------------------------------------------
		$raw_body   = $request->get_body();
		$sig_header = (string) $request->get_header( 'x_atlio_signature' );

		// ------------------------------------------------------------------
		// Step 2 — Body size cap. Reject early to bound work done.
		// ------------------------------------------------------------------
		if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			return self::error_response( 413, 'BODY_TOO_LARGE', 'Request body exceeds 64 KB cap.' );
		}

		// ------------------------------------------------------------------
		// Step 3 — Verify the HMAC + timestamp signature (ADR 040-E).
		// require_timestamp = TRUE: /schema-config is a /config control
		// message, so a missing timestamp is rejected (no legacy tolerance).
		// ------------------------------------------------------------------
		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			$msg = ( 'not_configured' === $sig_error['code'] )
				? 'Shared secret is not configured.'
				: 'Signature does not match.';
			return self::error_response( 401, 'INVALID_SIGNATURE', $msg );
		}

		// Secret is still needed below for the SECURITY-T5 IP-change fingerprint.
		$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );

		// ------------------------------------------------------------------
		// Step 3b — IP-change tracking (SECURITY-T5). Only fires for
		// signature-verified requests so the fingerprint is meaningful.
		// ------------------------------------------------------------------
		$fingerprint = substr( hash_hmac( 'sha256', $sig_header, $secret ), 0, 8 );
		Atlio_Rate_Limiter::track_ip_change( $fingerprint );

		// ------------------------------------------------------------------
		// Step 4 — Parse and sanitise the body.
		// ------------------------------------------------------------------
		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'Body is not valid JSON.' );
		}

		$clean_same_as = self::sanitize_same_as( $data['same_as'] ?? [] );
		$clean_qid     = self::sanitize_wikidata_qid( $data['wikidata_qid'] ?? '' );

		// ------------------------------------------------------------------
		// Step 5 — Persist. These are the exact option keys read by
		// AtlioSEO_Schema (T035). same_as is stored as a real array
		// (read_same_as_option accepts array or newline string).
		// ------------------------------------------------------------------
		update_option( 'atlio_schema_sameas', $clean_same_as );
		update_option( 'atlio_schema_wikidata_qid', $clean_qid );

		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	/**
	 * Sanitise the `same_as` list: keep only http(s) URLs, drop everything else,
	 * de-dupe, and re-index so json_encode emits a JSON array.
	 *
	 * esc_url_raw alone does NOT enforce a scheme (the stub uses
	 * FILTER_SANITIZE_URL), so we explicitly require an http/https scheme.
	 *
	 * @param mixed $raw The decoded `same_as` value (expected: array<string>).
	 * @return array<int,string>
	 */
	private static function sanitize_same_as( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $candidate ) {
			if ( ! is_string( $candidate ) ) {
				continue;
			}
			$url = esc_url_raw( trim( $candidate ) );
			if ( '' === $url ) {
				continue;
			}
			$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				continue;
			}
			$out[] = $url;
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Sanitise the Wikidata QID to the canonical `Q[0-9]+` form, or '' when the
	 * input is null/empty/malformed.
	 *
	 * @param mixed $raw The decoded `wikidata_qid` value (string|null).
	 * @return string `Qxxx` or ''.
	 */
	private static function sanitize_wikidata_qid( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$qid = trim( $raw );
		return preg_match( '/^Q[0-9]+$/', $qid ) ? $qid : '';
	}

	/**
	 * Build an error WP_REST_Response matching the receiver envelope.
	 */
	private static function error_response( int $status, string $code, string $message ): WP_REST_Response {
		return new WP_REST_Response(
			[
				'error' => [
					'code'    => $code,
					'message' => $message,
				],
			],
			$status
		);
	}
}
