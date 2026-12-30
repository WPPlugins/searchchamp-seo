<?php
/**
 * Atlio SEO llms.txt Receiver
 *
 * Registers and handles POST /wp-json/atlio/v1/llms-txt — receives a
 * signed llms.txt body from the Atlio lt-publisher worker and writes the
 * file to the WordPress site root so it becomes reachable at
 * `https://<site>/llms.txt`.
 *
 * Contract reference:
 *   specs/022-agent-reliability-sweep/contracts/cms-publisher-llms-txt.md
 *
 * Security model (lifted verbatim from class-fix-receiver.php::handle_fix
 * lines 110-133):
 *   - HMAC-SHA256 signature verification happens BEFORE any filesystem
 *     touch (the only exception is the get_option() call to load the
 *     shared secret).
 *   - hash_equals() is used for constant-time comparison.
 *   - version_id replay protection is enforced via the
 *     `atlio_seo_llms_txt_write_log` option (FIFO 50, 24h window).
 *   - Rate limiting + IP-change alerting via Atlio_Rate_Limiter
 *     (SECURITY-T5 mitigation).
 *
 * @todo PHPUnit coverage pending — see spec-022 follow-up.
 *
 * @package Atlio_SEO
 * @since 0.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_LlmsTxt_Receiver {

	/**
	 * Max body size in bytes (256 KB).
	 */
	const MAX_BODY_BYTES = 262144;

	/**
	 * Idempotency window in seconds (24h).
	 */
	const IDEMPOTENCY_WINDOW_SECONDS = 86400;

	/**
	 * Max entries in the write log.
	 */
	const WRITE_LOG_MAX_ENTRIES = 50;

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
			'/llms-txt',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_publish' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);
	}

	/**
	 * Permission callback — gate the route behind the shared rate limiter.
	 *
	 * Auth (HMAC) is verified inside the handler, NOT here. This callback
	 * exists only to short-circuit obvious flooding before any work is
	 * done. The handler itself remains the source of truth for rejection.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error true to allow; WP_Error on rate-limit overflow.
	 */
	public static function check_rate_limit( WP_REST_Request $request ) {
		if ( ! class_exists( 'Atlio_Rate_Limiter' ) ) {
			// Fail CLOSED: on a partial deploy where the limiter class is missing,
			// a bare call to Atlio_Rate_Limiter::* fatals with a 500. Mirror the
			// sibling fix/draft receivers and return a controlled 503 instead, so
			// flood protection is never silently disabled on this signed endpoint.
			return self::rate_limiter_unavailable();
		}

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
	 * The fail-closed 503 raised when the shared rate limiter class is absent
	 * (a partial deploy). Public + extracted so the shape is unit-testable — the
	 * class-absent branch itself cannot be exercised once the class is loaded
	 * in-process. Mirrors AtlioSEO_Fix_Receiver::rate_limiter_unavailable().
	 *
	 * @return WP_Error
	 */
	public static function rate_limiter_unavailable(): WP_Error {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[atlio-security] rate limiter unavailable — failing closed on /atlio/v1/llms-txt' );
		}
		return new WP_Error(
			'rate_limiter_unavailable',
			'Rate limiter unavailable',
			[ 'status' => 503 ]
		);
	}

	/**
	 * Handle an incoming llms.txt publish request.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_publish( WP_REST_Request $request ): WP_REST_Response {

		// ------------------------------------------------------------------
		// Step 1 — Get raw body and signature header.
		// MUST use get_body() — php://input is already consumed by REST API.
		// ------------------------------------------------------------------
		$raw_body   = $request->get_body();
		$sig_header = (string) $request->get_header( 'x_atlio_signature' );

		// ------------------------------------------------------------------
		// Step 2 — Body size cap. Reject early to bound work done.
		// ------------------------------------------------------------------
		if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			return self::error_response( 413, 'BODY_TOO_LARGE', 'Request body exceeds 256 KB cap.' );
		}

		// ------------------------------------------------------------------
		// Step 3 + 4 — Verify the HMAC signature via the shared verifier
		// (ADR 040-E). Timestamp REQUIRED ($require_timestamp = true): the
		// /llms-txt push must carry X-Atlio-Timestamp so it is replay-protected
		// by the ±300s skew window. The legacy body-only tolerance was dropped in
		// the security sweep. Unconfigured and mismatch both map to the existing
		// INVALID_SIGNATURE response shape so external behaviour is unchanged.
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
		// Step 4b — IP-change tracking (SECURITY-T5).
		// Only fires for signature-verified requests so the fingerprint
		// is meaningful. A repeat-IP request is the common case and is a
		// no-op; a mismatched-IP request within 60s writes a security
		// alert + error_log entry.
		// ------------------------------------------------------------------
		$fingerprint = substr( hash_hmac( 'sha256', $sig_header, $secret ), 0, 8 );
		Atlio_Rate_Limiter::track_ip_change( $fingerprint );

		// ------------------------------------------------------------------
		// Step 5 — Parse and validate body.
		// ------------------------------------------------------------------
		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'Body is not valid JSON.' );
		}

		$version_id       = isset( $data['version_id'] ) ? sanitize_text_field( (string) $data['version_id'] ) : '';
		$content          = isset( $data['content'] ) ? (string) $data['content'] : '';
		$filename         = isset( $data['filename'] ) ? sanitize_text_field( (string) $data['filename'] ) : '';
		$required_version = isset( $data['required_version'] ) ? sanitize_text_field( (string) $data['required_version'] ) : '';

		if ( '' === $version_id || ! self::is_uuid( $version_id ) ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'version_id must be a UUID.' );
		}
		if ( '' === $content ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'content must not be empty.' );
		}
		if ( 'llms.txt' !== $filename ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'filename must be exactly "llms.txt".' );
		}

		// ------------------------------------------------------------------
		// Step 6 — Plugin version gate.
		// If the caller pins a required_version higher than this install,
		// fail loudly so the backend can route around stale installs.
		// ------------------------------------------------------------------
		if ( '' !== $required_version && version_compare( ATLIO_SEO_VERSION, $required_version, '<' ) ) {
			return new WP_REST_Response(
				[
					'error' => [
						'code'             => 'PLUGIN_VERSION_TOO_OLD',
						'message'          => 'Plugin version is older than the cutoff required by the caller.',
						'required_version' => $required_version,
						'current_version'  => ATLIO_SEO_VERSION,
					],
				],
				503
			);
		}

		// ------------------------------------------------------------------
		// Step 7 — Idempotency check.
		// If this version_id was written in the last 24h, return the
		// cached response WITHOUT touching the filesystem again.
		// ------------------------------------------------------------------
		$write_log    = self::load_write_log();
		$content_hash = hash( 'sha256', $content );
		$cached       = self::find_in_write_log( $write_log, $version_id );

		if ( null !== $cached ) {
			return new WP_REST_Response(
				[
					'status'        => 'published',
					'wp_post_id'    => null,
					'url'           => home_url( '/llms.txt' ),
					'written_at'    => $cached['written_at'],
					'bytes_written' => isset( $cached['bytes_written'] ) ? (int) $cached['bytes_written'] : strlen( $content ),
					'cached'        => true,
				],
				200
			);
		}

		// ------------------------------------------------------------------
		// Step 8 — Write llms.txt to the WP root via WP_Filesystem.
		// path is FIXED — we never concatenate the client-supplied filename
		// (contract: filename is pinned to literal "llms.txt").
		// ------------------------------------------------------------------
		$write_result = self::write_llms_txt( $content );
		if ( is_wp_error( $write_result ) ) {
			$reason = $write_result->get_error_code();
			return new WP_REST_Response(
				[
					'error' => [
						'code'    => 'WRITE_FAILED',
						'message' => $write_result->get_error_message(),
						'reason'  => $reason,
					],
				],
				500
			);
		}

		$written_at    = gmdate( 'c' );
		$bytes_written = (int) $write_result;

		// ------------------------------------------------------------------
		// Step 9 — Append to write log (FIFO, capped).
		// ------------------------------------------------------------------
		$write_log[] = [
			'version_id'    => $version_id,
			'written_at'    => $written_at,
			'content_hash'  => $content_hash,
			'bytes_written' => $bytes_written,
		];
		if ( count( $write_log ) > self::WRITE_LOG_MAX_ENTRIES ) {
			$write_log = array_slice( $write_log, -self::WRITE_LOG_MAX_ENTRIES );
		}
		update_option( 'atlio_seo_llms_txt_write_log', $write_log, false );

		return new WP_REST_Response(
			[
				'status'        => 'published',
				'wp_post_id'    => null,
				'url'           => home_url( '/llms.txt' ),
				'written_at'    => $written_at,
				'bytes_written' => $bytes_written,
			],
			200
		);
	}

	/**
	 * Load the write log option, pruning entries older than 24h.
	 *
	 * @return array<int, array{version_id:string,written_at:string,content_hash:string,bytes_written?:int}>
	 */
	private static function load_write_log(): array {
		$log = get_option( 'atlio_seo_llms_txt_write_log', [] );
		if ( ! is_array( $log ) ) {
			return [];
		}

		$cutoff = time() - self::IDEMPOTENCY_WINDOW_SECONDS;
		$kept   = [];
		foreach ( $log as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['written_at'] ) ) {
				continue;
			}
			$at = strtotime( (string) $entry['written_at'] );
			if ( false === $at || $at < $cutoff ) {
				continue;
			}
			$kept[] = $entry;
		}
		return $kept;
	}

	/**
	 * Look up an entry in the write log by version_id.
	 *
	 * @param array  $log        Write log entries.
	 * @param string $version_id Caller-supplied version id.
	 * @return array|null
	 */
	private static function find_in_write_log( array $log, string $version_id ): ?array {
		foreach ( $log as $entry ) {
			if ( isset( $entry['version_id'] ) && (string) $entry['version_id'] === $version_id ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Write `$content` to ABSPATH . 'llms.txt' via WP_Filesystem.
	 *
	 * @param string $content File contents.
	 * @return int|WP_Error Bytes written on success; WP_Error otherwise.
	 *                      Error codes (used as `reason` in the 500
	 *                      response per contract):
	 *                        - permission_denied
	 *                        - path_not_writable
	 *                        - unknown_io_error
	 */
	private static function write_llms_txt( string $content ) {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;
		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'unknown_io_error', 'Failed to initialise WP_Filesystem.' );
		}

		$target = ABSPATH . 'llms.txt';

		// If the file does not yet exist, ABSPATH must be writable. If it
		// does, the file itself must be writable. We check both for a
		// crisper error message.
		if ( $wp_filesystem->exists( $target ) ) {
			if ( ! $wp_filesystem->is_writable( $target ) ) {
				return new WP_Error( 'permission_denied', 'llms.txt is not writable.' );
			}
		} else {
			if ( ! $wp_filesystem->is_writable( ABSPATH ) ) {
				return new WP_Error( 'path_not_writable', 'WordPress root is not writable.' );
			}
		}

		$ok = $wp_filesystem->put_contents( $target, $content, FS_CHMOD_FILE );
		if ( false === $ok ) {
			return new WP_Error( 'unknown_io_error', 'WP_Filesystem::put_contents returned false.' );
		}

		return strlen( $content );
	}

	/**
	 * Build an error WP_REST_Response matching the contract envelope.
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

	/**
	 * Loose UUID v4-ish validator. Matches 8-4-4-4-12 hex blocks; the
	 * contract pins version_id to UUIDs but does not pin the version, so
	 * we accept any RFC 4122 shape.
	 */
	private static function is_uuid( string $candidate ): bool {
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $candidate );
	}
}
