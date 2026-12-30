<?php
/**
 * SearchChamp redirect receiver (B383 PR 4) — POST /wp-json/atlio/v1/redirects.
 *
 * Receives the signed "Prune pages" redirect plan from the SearchChamp platform and, when a site has
 * turned redirects on, answers the old addresses with a 301 to their targets.
 *
 * INERT BY DEFAULT. Owner rule: nothing is redirected, deleted or unpublished on any site until the
 * owner has seen the list and decided. Until a site sets the `atlio_seo_redirects_enabled` filter (or
 * defines ATLIO_SEO_REDIRECTS_ENABLED) to true, a correctly signed push is answered 403
 * REDIRECTS_DISABLED and nothing is stored, and the front-end matcher serves nothing. The platform
 * side has its own gate (PRUNE_REDIRECT_APPLY_ENABLED, off) in front of this.
 *
 * A redirect never deletes, trashes or unpublishes anything: the page stays in WordPress and only its
 * address answers with a 301. Removing the redirect brings the page back as it was.
 *
 * Cross-repo contract (the caller is atlio-seo
 * services/api/src/handlers/_cw-page-draft/prune-wp-redirector.ts — keep the two in step):
 *   - Signature (require_timestamp = TRUE): 'sha256=' . hash_hmac('sha256', "{ts}.{rawBody}", secret),
 *     secret = option 'atlio_seo_plugin_nonce_secret'. Verified via AtlioSEO_Signed_Request::verify().
 *   - { "action": "add", "redirects": [ { "from": url, "to": url, "status": 301 } ] } → 200 { "applied": [from, …] }
 *   - { "action": "remove", "from": url }                                           → 200 { "removed": true }
 *   Only rows that pass the checks here are stored and listed in "applied"; the platform marks only those.
 *
 * Checks on each row: both addresses are http(s) on this site's own host ("www." ignored), the target
 * is a different page, status is 301, and no chain forms (the target is not itself redirected, and
 * the source is not already a target). At most MAX_REDIRECTS are stored.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Redirects_Receiver {

	/** Stored redirects: path key => { from, to, status }. */
	const OPTION = 'atlio_seo_redirects';

	/** A plan push is a small, bounded control payload. */
	const MAX_BODY_BYTES = 262144;

	/** Same cap as the platform's plan (PRUNE_PLAN.maxRows). */
	const MAX_REDIRECTS = 500;

	const MAX_URL_LENGTH = 2048;

	/**
	 * Register WP hooks. Call once from the plugin bootstrap.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_action( 'template_redirect', [ __CLASS__, 'maybe_redirect' ], 1 );
	}

	/**
	 * Off unless the site turns it on. Nothing is redirected while this is false.
	 */
	public static function is_enabled(): bool {
		$default = defined( 'ATLIO_SEO_REDIRECTS_ENABLED' ) && true === constant( 'ATLIO_SEO_REDIRECTS_ENABLED' );
		return true === apply_filters( 'atlio_seo_redirects_enabled', $default );
	}

	/**
	 * Register REST routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			'atlio/v1',
			'/redirects',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_push' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);
	}

	/**
	 * Permission callback — the shared rate limiter. Auth (HMAC + timestamp) is checked in the handler.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public static function check_rate_limit( WP_REST_Request $request ) {
		$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		$key    = Atlio_Rate_Limiter::key_from_request( $request, $secret );
		if ( ! Atlio_Rate_Limiter::check( $key ) ) {
			return new WP_Error( 'rate_limited', 'Too many requests', [ 'status' => 429 ] );
		}
		return true;
	}

	/**
	 * Handle a signed redirect push.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_push( WP_REST_Request $request ): WP_REST_Response {
		$raw_body = $request->get_body();
		if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			return self::error_response( 413, 'BODY_TOO_LARGE', 'Request body is too large.' );
		}

		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			$msg = ( 'not_configured' === $sig_error['code'] ) ? 'Shared secret is not configured.' : 'Signature does not match.';
			return self::error_response( 401, 'INVALID_SIGNATURE', $msg );
		}

		if ( ! self::is_enabled() ) {
			return self::error_response( 403, 'REDIRECTS_DISABLED', 'Redirects are turned off on this site. Nothing was changed.' );
		}

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'Body is not valid JSON.' );
		}

		$action = $data['action'] ?? null;
		if ( 'add' === $action && isset( $data['redirects'] ) && is_array( $data['redirects'] ) ) {
			return new WP_REST_Response( [ 'applied' => self::add( $data['redirects'] ) ], 200 );
		}
		if ( 'remove' === $action && isset( $data['from'] ) && is_string( $data['from'] ) ) {
			$key = self::key_of( $data['from'] );
			if ( null === $key ) {
				return self::error_response( 400, 'VALIDATION_FROM', 'The address is not a page of this site.' );
			}
			$stored = self::get_redirects();
			if ( isset( $stored[ $key ] ) ) {
				unset( $stored[ $key ] );
				update_option( self::OPTION, $stored, false );
			}
			return new WP_REST_Response( [ 'removed' => true ], 200 );
		}
		return self::error_response( 400, 'VALIDATION_ACTION', 'Unknown action.' );
	}

	/**
	 * Store the rows that pass every check; return their `from` exactly as sent.
	 *
	 * @param array $rows The decoded `redirects` list.
	 * @return string[]
	 */
	private static function add( array $rows ): array {
		$stored  = self::get_redirects();
		$applied = [];
		foreach ( $rows as $row ) {
			if ( count( $stored ) >= self::MAX_REDIRECTS ) {
				break;
			}
			if ( ! is_array( $row ) || ! is_string( $row['from'] ?? null ) || ! is_string( $row['to'] ?? null ) || 301 !== ( $row['status'] ?? null ) ) {
				continue;
			}
			$from_key = self::key_of( $row['from'] );
			$to_key   = self::key_of( $row['to'] );
			if ( null === $from_key || null === $to_key || $from_key === $to_key ) {
				continue;
			}
			// No chains: the target must not itself redirect, and the source must not be a target.
			if ( isset( $stored[ $to_key ] ) ) {
				continue;
			}
			$is_target = false;
			foreach ( $stored as $other_key => $other ) {
				if ( $other_key !== $from_key && self::key_of( (string) $other['to'] ) === $from_key ) {
					$is_target = true;
					break;
				}
			}
			if ( $is_target ) {
				continue;
			}
			$stored[ $from_key ] = [
				'from'   => esc_url_raw( $row['from'] ),
				'to'     => esc_url_raw( $row['to'] ),
				'status' => 301,
			];
			$applied[]           = $row['from'];
		}
		update_option( self::OPTION, $stored, false );
		return $applied;
	}

	/**
	 * The stored redirects (path key => row).
	 *
	 * @return array<string, array{from:string, to:string, status:int}>
	 */
	public static function get_redirects(): array {
		$stored = get_option( self::OPTION, [] );
		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * The target for a request path, or null. Always null while redirects are off.
	 *
	 * @param string $request_uri The request URI (path and optional query).
	 */
	public static function match_request( string $request_uri ): ?string {
		if ( ! self::is_enabled() ) {
			return null;
		}
		$key = self::path_key( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) );
		if ( null === $key ) {
			return null;
		}
		$stored = self::get_redirects();
		return isset( $stored[ $key ]['to'] ) ? (string) $stored[ $key ]['to'] : null;
	}

	/**
	 * `template_redirect` hook: answer a redirected address with its 301.
	 */
	public static function maybe_redirect(): void {
		if ( is_admin() || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$to = self::match_request( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		if ( null !== $to && wp_safe_redirect( $to, 301, 'SearchChamp' ) ) {
			exit;
		}
	}

	/**
	 * The path key of an absolute http(s) address on this site's own host, or null.
	 *
	 * @param string $url Absolute URL.
	 */
	private static function key_of( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > self::MAX_URL_LENGTH ) {
			return null;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = self::bare_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home   = self::bare_host( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host || $host !== $home ) {
			return null;
		}
		return self::path_key( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}

	/**
	 * '/a/b/' and '/a/b' are one page. The home page itself is never a redirect source.
	 *
	 * @param string $path URL path.
	 */
	private static function path_key( string $path ): ?string {
		$path = '/' . trim( rawurldecode( $path ), '/' );
		return '/' === $path ? null : $path;
	}

	/**
	 * Lower-case host without a leading "www.".
	 *
	 * @param string $host Host name.
	 */
	private static function bare_host( string $host ): string {
		$host = strtolower( $host );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Error envelope matching the other receivers.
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
