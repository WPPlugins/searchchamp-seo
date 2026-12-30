<?php
/**
 * Shared signed-request verifier for all Atlio → plugin endpoints.
 *
 * Implements ADR 040-E: HMAC-SHA256 over `timestamp + "." + raw_body` with a
 * ±300s skew window, giving every endpoint replay protection in one place
 * instead of the per-receiver copy-paste that previously diverged.
 *
 * As of the security-hardening sweep, EVERY signed receiver requires the
 * timestamp: `/seo-meta`, `/lookup-post`, `/llms-txt`, `/config`, and `/draft`
 * all call verify() with `$require_timestamp = true`. The legacy body-only
 * tolerance (`$require_timestamp = false`) is retained only in verify_raw() for
 * backward-compatible unit coverage; no production caller opts into it anymore.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stateless HMAC + replay verifier.
 */
class AtlioSEO_Signed_Request {

	/**
	 * Maximum allowed clock skew between the signed timestamp and now, in seconds.
	 */
	const SKEW_SECONDS = 300;

	/**
	 * Option holding the shared HMAC secret (issued by Atlio at plugin activation).
	 */
	const SECRET_OPTION = 'atlio_seo_plugin_nonce_secret';

	/**
	 * Pure verification core — no WordPress dependencies, fully unit-testable.
	 *
	 * @param string      $raw_body          Exact request body the signature covers.
	 * @param string|null $sig_header         `X-Atlio-Signature` value (`sha256=<hex>`).
	 * @param string|null $ts_header          `X-Atlio-Timestamp` value (unix seconds) or null.
	 * @param string      $secret             Shared HMAC secret.
	 * @param int         $now                Current unix time (injected for testing).
	 * @param bool        $require_timestamp  When true, a missing timestamp is rejected.
	 * @return array|null Null on success; otherwise `['code'=>..,'status'=>..,'message'=>..]`.
	 */
	public static function verify_raw( string $raw_body, ?string $sig_header, ?string $ts_header, string $secret, int $now, bool $require_timestamp = true ): ?array {
		if ( '' === $secret ) {
			return self::fail( 'not_configured', 401, 'Plugin is not connected to SearchChamp.' );
		}

		$sig_header = (string) $sig_header;
		if ( '' === $sig_header ) {
			return self::fail( 'invalid_signature', 401, 'Missing request signature.' );
		}

		$has_timestamp = ( null !== $ts_header && '' !== (string) $ts_header );

		if ( $has_timestamp ) {
			$ts = (string) $ts_header;
			if ( ! ctype_digit( $ts ) ) {
				return self::fail( 'stale_timestamp', 401, 'Malformed request timestamp.' );
			}
			if ( abs( $now - (int) $ts ) > self::SKEW_SECONDS ) {
				return self::fail( 'stale_timestamp', 401, 'Request timestamp outside the allowed window.' );
			}
			$expected = 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $raw_body, $secret );
		} else {
			if ( $require_timestamp ) {
				return self::fail( 'missing_timestamp', 401, 'Missing request timestamp.' );
			}
			// Legacy body-only signature (pre-040 backend). Accepted only when the
			// caller opts in via $require_timestamp = false.
			$expected = 'sha256=' . hash_hmac( 'sha256', $raw_body, $secret );
		}

		if ( ! hash_equals( $expected, $sig_header ) ) {
			return self::fail( 'invalid_signature', 401, 'Request signature does not match.' );
		}

		return null;
	}

	/**
	 * WordPress wrapper: pulls the secret from options and the body/headers from
	 * the REST request, then delegates to verify_raw().
	 *
	 * @param WP_REST_Request $request           Incoming request.
	 * @param bool            $require_timestamp  Require `X-Atlio-Timestamp`.
	 * @param int|null        $now                Override "now" (testing); defaults to time().
	 * @return array|null Null on success; failure descriptor otherwise.
	 */
	public static function verify( $request, bool $require_timestamp = true, ?int $now = null ): ?array {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		$now    = ( null === $now ) ? time() : (int) $now;

		$sig = (string) $request->get_header( 'x_atlio_signature' );
		$ts  = (string) $request->get_header( 'x_atlio_timestamp' );
		$ts  = ( '' === $ts ) ? null : $ts;

		return self::verify_raw( (string) $request->get_body(), $sig, $ts, $secret, $now, $require_timestamp );
	}

	/**
	 * Build a failure descriptor.
	 *
	 * @param string $code    Machine-readable reason.
	 * @param int    $status  HTTP status.
	 * @param string $message Human-readable message.
	 * @return array{code:string,status:int,message:string}
	 */
	private static function fail( string $code, int $status, string $message ): array {
		return [
			'code'    => $code,
			'status'  => $status,
			'message' => $message,
		];
	}
}
