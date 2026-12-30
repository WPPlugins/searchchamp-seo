<?php
/**
 * Atlio SEO Robots-Policy Receiver (spec-105 US2, FR-007)
 *
 * Registers and handles POST /wp-json/atlio/v1/robots-policy — receives a
 * signed AI-access-policy push from the Atlio mono and persists the option
 * AtlioSEO_Robots_Policy reads to render the sentinel-wrapped `robots_txt`
 * block (includes/class-robots-policy.php).
 *
 * Cross-repo contract (mono + this receiver MUST match — do not deviate):
 *   - Wire body: { "directives": [ { "token": string, "directive": "allow"|"disallow" }, ... ] }
 *   - Signature (ADR 040-E, require_timestamp = TRUE — this is a /config
 *     control message): the signer computes
 *       'sha256=' . hash_hmac('sha256', "{ts}.{rawBody}", perSiteSecret)
 *     with the SAME secret stored in option 'atlio_seo_plugin_nonce_secret'.
 *     Verified here via AtlioSEO_Signed_Request::verify($request, true).
 *
 * Security model (mirrors class-schema-receiver.php exactly):
 *   - HMAC + timestamp verification happens BEFORE any option write.
 *   - Rate limiting + IP-change alerting via Atlio_Rate_Limiter.
 *   - Per-entry sanitisation is delegated to
 *     AtlioSEO_Robots_Policy::render_directives()'s OWN validation at render
 *     time (token/directive shape); this receiver only enforces the wire
 *     shape (array of arrays) and a hard entry-count cap before persisting,
 *     so a malformed individual entry degrades to "not rendered" rather than
 *     rejecting the whole push.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Robots_Policy_Receiver {

	/**
	 * Max body size in bytes (a policy push is a small, bounded control payload).
	 */
	const MAX_BODY_BYTES = 65536;

	/**
	 * Hard cap on the number of directive entries a single push may set —
	 * bounds the rendered robots.txt block size regardless of what the mono
	 * sends (defence in depth; the mono's own bot_registry is far smaller
	 * than this).
	 */
	const MAX_DIRECTIVES = 200;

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
			'/robots-policy',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_push' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);
	}

	/**
	 * Permission callback — gate the route behind the shared rate limiter.
	 * Auth (HMAC + timestamp) is verified inside the handler, not here.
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
	 * Handle an incoming robots-policy push.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_push( WP_REST_Request $request ): WP_REST_Response {
		$raw_body   = $request->get_body();
		$sig_header = (string) $request->get_header( 'x_atlio_signature' );

		if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			return self::error_response( 413, 'BODY_TOO_LARGE', 'Request body exceeds 64 KB cap.' );
		}

		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			$msg = ( 'not_configured' === $sig_error['code'] )
				? 'Shared secret is not configured.'
				: 'Signature does not match.';
			return self::error_response( 401, 'INVALID_SIGNATURE', $msg );
		}

		$secret      = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		$fingerprint = substr( hash_hmac( 'sha256', $sig_header, $secret ), 0, 8 );
		Atlio_Rate_Limiter::track_ip_change( $fingerprint );

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'Body is not valid JSON.' );
		}

		$clean_directives = self::sanitize_directives( $data['directives'] ?? [] );

		AtlioSEO_Robots_Policy::update_policy( $clean_directives );

		return new WP_REST_Response( [ 'ok' => true, 'count' => count( $clean_directives ) ], 200 );
	}

	/**
	 * Sanitise the pushed directive list to the wire shape
	 * `{token: string, directive: string}`, capped at MAX_DIRECTIVES. Does
	 * NOT validate token/directive semantics beyond string-typing — that is
	 * AtlioSEO_Robots_Policy::render_directives()'s job at render time, so an
	 * individual malformed entry degrades to "not rendered" rather than
	 * rejecting the whole push.
	 *
	 * @param mixed $raw The decoded `directives` value.
	 * @return array<int, array{token:string, directive:string}>
	 */
	private static function sanitize_directives( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $entry ) {
			if ( count( $out ) >= self::MAX_DIRECTIVES ) {
				break;
			}
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$token     = isset( $entry['token'] ) ? sanitize_text_field( (string) $entry['token'] ) : '';
			$directive = isset( $entry['directive'] ) ? sanitize_text_field( (string) $entry['directive'] ) : '';
			if ( '' === $token || '' === $directive ) {
				continue;
			}
			$out[] = [
				'token'     => $token,
				'directive' => $directive,
			];
		}

		return $out;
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
