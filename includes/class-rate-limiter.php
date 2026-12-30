<?php
/**
 * Atlio SEO Rate Limiter
 *
 * Lightweight per-key rate limiter backed by the WordPress transients API.
 * Intended for use in REST `permission_callback` hooks on the `atlio/v1`
 * namespace to bound brute-force / replay surface against HMAC-signed
 * endpoints (spec-022, Threat T5 mitigation).
 *
 * The limiter is intentionally simple — a fixed window counter per key.
 * For the threat model (HMAC secret exfiltration → high-rate replay), a
 * fixed window is sufficient to make brute-force discovery economically
 * unattractive while keeping legitimate operator traffic unaffected.
 *
 * @package Atlio_SEO
 * @since 0.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Atlio_Rate_Limiter {

	/**
	 * Default sliding window in seconds.
	 */
	const DEFAULT_WINDOW_SECONDS = 60;

	/**
	 * Default max requests per window.
	 */
	const DEFAULT_MAX_REQUESTS = 60;

	/**
	 * Single, constant per-site option holding the last-seen client IP of a
	 * validly-signed request. Keyed on ONE stable name (not a per-request
	 * fingerprint) so a secret thief operating from a new egress IP actually
	 * trips the T5 IP-change alert (REV1-02d). There is exactly one shared HMAC
	 * secret per site, so one last-seen slot is the correct granularity and it is
	 * inherently bounded — no per-fingerprint pruning is required.
	 */
	const LAST_SEEN_IP_OPTION = 'atlio_seo_last_seen_ip';

	/**
	 * Object-cache group for the atomic counter path.
	 */
	const CACHE_GROUP = 'atlio_rl';

	/**
	 * Increment the counter for `$key` and report whether the request is
	 * within the configured budget.
	 *
	 * When a persistent object cache is present (Redis/Memcached), the increment
	 * runs through wp_cache_add()/wp_cache_incr(), which are ATOMIC on those
	 * backends — closing the get→set race the transient path has under
	 * concurrency. When no persistent object cache is configured, wp_cache_* is a
	 * per-request array that would NOT persist across the separate HTTP requests
	 * a limiter must count, so we fall back to the transient fixed-window counter
	 * (best-effort, non-atomic, but durable across requests).
	 *
	 * @param string $key            Stable per-caller key. For signed endpoints
	 *                               this is the client IP (see
	 *                               key_from_request()) — NEVER the caller-
	 *                               supplied signature, which is unique per
	 *                               request and would defeat the counter.
	 * @param int    $window_seconds Window size in seconds.
	 * @param int    $max_requests   Max requests allowed in window.
	 * @return bool true when the request is allowed; false on overflow.
	 */
	public static function check( string $key, int $window_seconds = self::DEFAULT_WINDOW_SECONDS, int $max_requests = self::DEFAULT_MAX_REQUESTS ): bool {
		$cache_key = md5( $key );

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache()
			&& function_exists( 'wp_cache_add' ) && function_exists( 'wp_cache_incr' ) ) {
			// Atomic path. add() succeeds only for the first hit in the window
			// (fail-if-exists), so exactly one racer seeds the counter; every
			// other racer increments atomically.
			if ( wp_cache_add( $cache_key, 1, self::CACHE_GROUP, $window_seconds ) ) {
				return true;
			}
			$count = wp_cache_incr( $cache_key, 1, self::CACHE_GROUP );
			if ( false === $count ) {
				// Key expired between add() and incr() — reseed the window.
				wp_cache_add( $cache_key, 1, self::CACHE_GROUP, $window_seconds );
				return true;
			}
			return (int) $count <= $max_requests;
		}

		// Transient fallback (no persistent object cache).
		$transient_key = 'atlio_rl_' . $cache_key;
		$current       = get_transient( $transient_key );

		if ( false === $current ) {
			set_transient( $transient_key, 1, $window_seconds );
			return true;
		}

		$current = (int) $current;
		if ( $current >= $max_requests ) {
			return false;
		}

		set_transient( $transient_key, $current + 1, $window_seconds );
		return true;
	}

	/**
	 * Derive a stable rate-limit key from the current REST request.
	 *
	 * The bucket is keyed on the CLIENT IP (REMOTE_ADDR) for both signed and
	 * unsigned traffic. It MUST NOT be keyed on the caller-supplied
	 * `X-Atlio-Signature` header: that signature covers the timestamp + body and
	 * is therefore unique to every legitimate request, so keying on it minted a
	 * fresh counter bucket per request and the limit was never reached
	 * (REV1-02a). REMOTE_ADDR keeps the legitimate Atlio backend (a stable
	 * egress IP) and an attacker on a different IP in separate buckets, which is
	 * the correct isolation for flood protection.
	 *
	 * `$hmac_secret` is retained for backward compatibility with existing call
	 * sites but is intentionally unused — the secret/signature must never shape
	 * the throttle key.
	 *
	 * @param WP_REST_Request $request     Current request.
	 * @param string          $hmac_secret Shared secret (accepted, unused).
	 * @return string The rate-limit key.
	 */
	public static function key_from_request( WP_REST_Request $request, string $hmac_secret = '' ): string {
		unset( $request, $hmac_secret ); // Key on client IP only (see docblock).
		$ip = self::client_ip();
		return 'ip:' . ( '' !== $ip ? $ip : 'unknown' );
	}

	/**
	 * Read the client IP. Uses REMOTE_ADDR only — this plugin does not sit behind
	 * a trusted reverse proxy that populates X-Forwarded-For, and an
	 * attacker-controlled XFF header must never be trusted for a security
	 * decision. Returns '' when REMOTE_ADDR is absent.
	 *
	 * @return string
	 */
	private static function client_ip(): string {
		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		// Validate the shape too: this value keys a security decision (rate limit,
		// HMAC IP-change alert), so a malformed one must degrade to 'unknown
		// client', never become a distinct bucket an attacker can pick.
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Record the last-seen IP for an HMAC fingerprint and, if the new IP
	 * differs from the previous one within `$alert_window_seconds`, append
	 * a security alert to the `atlio_seo_security_alerts` option (FIFO 100)
	 * and emit an `error_log()` line tagged `[atlio-security]`.
	 *
	 * This is the SECURITY-T5 mitigation — visibility into HMAC secret
	 * theft when the attacker operates from a different egress IP than the
	 * legitimate Atlio backend.
	 *
	 * @param string $fingerprint           Per-request signature fingerprint
	 *                                      (informational only — recorded in the
	 *                                      alert payload for context, NOT used as
	 *                                      the storage key). Pass an empty string
	 *                                      to skip.
	 * @param int    $alert_window_seconds  Time window in which an IP swap
	 *                                      is treated as anomalous.
	 * @return void
	 */
	public static function track_ip_change( string $fingerprint = '', int $alert_window_seconds = 60 ): void {
		if ( '' === $fingerprint ) {
			return;
		}

		$ip = self::client_ip();
		if ( '' === $ip ) {
			return;
		}

		// One constant per-site slot (REV1-02d). The previous implementation keyed
		// the last-seen IP on the per-request signature fingerprint, which is
		// unique to every legitimate request, so the "previous IP" slot was always
		// empty and the IP-change alert could never fire. Keying on a single
		// stable option means a validly-signed request from a NEW egress IP is
		// compared against the last legitimate IP and trips the alert.
		$option_key = self::LAST_SEEN_IP_OPTION;
		$prev       = get_option( $option_key, [] );
		$now        = time();

		if ( is_array( $prev ) && ! empty( $prev['ip'] ) && ! empty( $prev['at'] ) ) {
			$prev_ip = (string) $prev['ip'];
			$prev_at = (int) $prev['at'];

			if ( $prev_ip !== $ip && ( $now - $prev_at ) < $alert_window_seconds ) {
				$alert = [
					'at'          => gmdate( 'c', $now ),
					'fingerprint' => $fingerprint,
					'prev_ip'     => $prev_ip,
					'new_ip'      => $ip,
					'delta_s'     => $now - $prev_at,
				];

				$alerts = get_option( 'atlio_seo_security_alerts', [] );
				if ( ! is_array( $alerts ) ) {
					$alerts = [];
				}
				$alerts[] = $alert;
				if ( count( $alerts ) > 100 ) {
					$alerts = array_slice( $alerts, -100 );
				}
				update_option( 'atlio_seo_security_alerts', $alerts, false );

				// Mirror to the PHP error log for ops dashboards / tail -f. Gated on
				// WP_DEBUG: the DURABLE record is the atlio_seo_security_alerts option
				// written just above (surfaced in Security & Trust), so a production
				// install loses no signal by not writing to the webserver log — which
				// is what the directory guidelines ask for.
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( sprintf(
						'[atlio-security] hmac-ip-change fingerprint=%s prev_ip=%s new_ip=%s delta_s=%d',
						$fingerprint,
						$prev_ip,
						$ip,
						$now - $prev_at
					) );
				}
			}
		}

		update_option( $option_key, [ 'ip' => $ip, 'at' => $now ], false );
	}
}
