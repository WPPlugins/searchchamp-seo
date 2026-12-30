<?php
/**
 * Atlio SEO Fix Receiver
 *
 * Registers and handles the WP REST endpoint POST /atlio/v1/seo-meta that
 * receives fix requests from Atlio SEO's sa-applier Lambda.
 *
 * Security model:
 *   - HMAC-SHA256 signature verification happens BEFORE any DB read/write
 *     (the only exception is the get_option() call to load the shared secret).
 *   - hash_equals() is used for constant-time comparison.
 *   - fix_id replay protection is enforced before the fix is applied.
 *   - An empty / unconfigured secret always yields 401 not_configured.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Fix_Receiver {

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
			'/seo-meta',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_fix' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ], // auth is HMAC inside handler
			]
		);

		register_rest_route(
			'atlio/v1',
			'/lookup-post',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_lookup_post' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);

		// spec 002 — the `link_insert` fix type. Registered HERE, alongside the other
		// signed receivers, so the security posture (HMAC-in-handler, rate limit in
		// the permission callback, no option writes pre-auth) is defined in exactly
		// one place rather than re-derived in a new class.
		register_rest_route(
			'atlio/v1',
			'/link-insert',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_link_insert' ],
				'permission_callback' => [ __CLASS__, 'check_link_insert_rate_limit' ],
			]
		);

		register_rest_route(
			'atlio/v1',
			'/capabilities',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_capabilities' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);
	}

	/**
	 * Per-minute request budget for /link-insert — TIGHTER than the shared default
	 * because each request is a multi-post CONTENT mutation, not a single meta
	 * write. Atlio_Rate_Limiter::check() already accepts a window/max, so this needs
	 * no change to the limiter.
	 */
	const LINK_INSERT_MAX_REQUESTS = 20;

	/**
	 * Permission callback for /link-insert: the shared limiter with the tighter
	 * budget above. Auth remains the HMAC inside the handler (SECURITY-T5); this
	 * callback performs NO option writes.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public static function check_link_insert_rate_limit( WP_REST_Request $request ) {
		if ( ! class_exists( 'Atlio_Rate_Limiter' ) ) {
			return self::rate_limiter_unavailable();
		}

		$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		$key    = 'link-insert:' . Atlio_Rate_Limiter::key_from_request( $request, $secret );

		if ( ! Atlio_Rate_Limiter::check( $key, Atlio_Rate_Limiter::DEFAULT_WINDOW_SECONDS, self::LINK_INSERT_MAX_REQUESTS ) ) {
			return new WP_Error( 'rate_limited', 'Too many requests', [ 'status' => 429 ] );
		}

		return true;
	}

	/**
	 * Permission callback — gate the route behind the shared rate limiter.
	 *
	 * Auth (HMAC) is verified inside the handler, NOT here (spec-022
	 * SECURITY-T5). This callback short-circuits flooding before any work
	 * is done. It performs NO option writes: the SECURITY-T5 IP-change
	 * tracking was moved to AFTER signature verification inside each handler
	 * (REV1-02b) so an unauthenticated caller can no longer drive
	 * update_option() writes pre-auth. (Matches class-llms-txt-receiver.php.)
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error true to allow; WP_Error on rate-limit overflow.
	 */
	public static function check_rate_limit( WP_REST_Request $request ) {
		if ( ! class_exists( 'Atlio_Rate_Limiter' ) ) {
			// Fail CLOSED: a missing limiter must NOT silently disable flood
			// protection on a signed, DB-writing endpoint. Reject + log a security
			// alert so the outage is visible rather than an open door.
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
	 * SECURITY-T5 IP-change tracking for a signature-verified request.
	 *
	 * MUST be called only AFTER AtlioSEO_Signed_Request::verify() has passed
	 * (REV1-02b) so an unauthenticated caller cannot trigger the update_option()
	 * writes this performs. The fingerprint is derived from the (verified)
	 * signature; the last-seen-IP comparison itself keys on a constant per-site
	 * slot inside the limiter, so a secret thief on a new IP trips the alert.
	 *
	 * @param WP_REST_Request $request Verified request.
	 * @return void
	 */
	private static function track_signed_ip_change( WP_REST_Request $request ): void {
		if ( ! class_exists( 'Atlio_Rate_Limiter' ) ) {
			return;
		}
		$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		$sig    = (string) $request->get_header( 'x_atlio_signature' );
		if ( '' !== $sig && '' !== $secret ) {
			$fingerprint = substr( hash_hmac( 'sha256', $sig, $secret ), 0, 8 );
			Atlio_Rate_Limiter::track_ip_change( $fingerprint );
		}
	}

	/**
	 * POST /wp-json/atlio/v1/lookup-post
	 *
	 * Body: { "url": "https://blog.example.com/some-post/" }
	 * Response: { "ok": true, "post_id": 1234 } or { "ok": false, "reason": "not_found" }
	 *
	 * Same HMAC scheme as /seo-meta. Used by sa-applier to translate the legacy
	 * cms_target.resource_url shape into posts/{id} before dispatch.
	 */
	public static function handle_lookup_post( WP_REST_Request $request ): WP_REST_Response {
		$raw_body = $request->get_body();

		// Shared HMAC verification (ADR 040-E). Timestamp REQUIRED: /lookup-post
		// now enforces replay protection (X-Atlio-Timestamp + ±300s skew); the
		// legacy body-only tolerance was dropped as part of the security sweep.
		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => $sig_error['code'] ], $sig_error['status'] );
		}

		// SECURITY-T5 IP-change tracking — AFTER verify (REV1-02b).
		self::track_signed_ip_change( $request );

		$data = json_decode( $raw_body, true );
		$url  = is_array( $data ) ? (string) ( $data['url'] ?? '' ) : '';
		if ( '' === $url ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'invalid_payload' ], 422 );
		}

		$post_id = url_to_postid( $url );
		if ( $post_id <= 0 ) {
			// Fallback: try the page_for_posts or home_url match (some sites have custom permalinks)
			$home = home_url( '/' );
			if ( rtrim( $url, '/' ) === rtrim( $home, '/' ) ) {
				$front_id = (int) get_option( 'page_on_front', 0 );
				if ( $front_id > 0 ) {
					$post_id = $front_id;
				}
			}
		}

		if ( $post_id <= 0 ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'not_found' ], 404 );
		}

		return new WP_REST_Response( [ 'ok' => true, 'post_id' => $post_id ], 200 );
	}

	/**
	 * Handle an incoming fix request.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_fix( WP_REST_Request $request ): WP_REST_Response {

		// ------------------------------------------------------------------
		// Step 1 — Get raw body and signature header.
		// MUST use get_body() — php://input is already consumed by the REST API.
		// ------------------------------------------------------------------
		$raw_body   = $request->get_body();
		$fix_id_hdr = $request->get_header( 'x_atlio_fix_id' ); // available for logging

		// ------------------------------------------------------------------
		// Step 2 + 3 — Verify the HMAC signature (constant-time) via the shared
		// verifier (ADR 040-E). Timestamp REQUIRED ($require_timestamp = true):
		// every /seo-meta fix must carry X-Atlio-Timestamp so it is replay-
		// protected by the ±300s skew window. The legacy body-only tolerance was
		// dropped in the security sweep. No DB reads/writes occur before this point.
		// ------------------------------------------------------------------
		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => $sig_error['code'] ], $sig_error['status'] );
		}

		// SECURITY-T5 IP-change tracking — AFTER verify (REV1-02b): only a
		// signature-verified caller may drive the update_option() writes.
		self::track_signed_ip_change( $request );

		// ------------------------------------------------------------------
		// Step 4 — Parse and validate body.
		// ------------------------------------------------------------------
		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'invalid_payload' ], 422 );
		}

		$fix_id   = isset( $data['fix_id'] )   ? sanitize_text_field( $data['fix_id'] )   : '';
		$resource = isset( $data['resource'] ) ? sanitize_text_field( $data['resource'] ) : '';
		$field    = isset( $data['field'] )    ? sanitize_text_field( $data['field'] )    : '';
		$payload  = isset( $data['payload'] )  ? (array) $data['payload']                 : [];

		if ( '' === $fix_id || '' === $resource || '' === $field || empty( $payload ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'invalid_payload' ], 422 );
		}

		// ------------------------------------------------------------------
		// Step 5 — Validate resource format (must be posts/{integer} or pages/{integer}).
		// ------------------------------------------------------------------
		if ( ! preg_match( '/^(?:posts|pages)\/(\d+)$/', $resource, $matches ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'invalid_resource' ], 422 );
		}

		$post_id = (int) $matches[1];
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'post_not_found' ], 422 );
		}

		// ------------------------------------------------------------------
		// Step 6 — Validate field is supported.
		// Log unsupported fields before returning so they appear in history.
		// ------------------------------------------------------------------
		$supported_fields = [ 'meta_title', 'meta_description', 'canonical_url', 'og_title', 'og_description', 'og_image' ];
		if ( ! in_array( $field, $supported_fields, true ) ) {
			AtlioSEO_Fix_History::log_fix( [
				'fix_id'        => $fix_id,
				'connection_id' => sanitize_text_field( $data['connection_id'] ?? '' ),
				'page_url'      => get_permalink( $post_id ) ?: '',
				'issue_type'    => $field,
				'value_applied' => '',
				'status'        => 'unsupported',
				'reason'        => "Field '{$field}' is not supported",
			] );
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'unsupported_field' ], 422 );
		}

		// ------------------------------------------------------------------
		// Step 7 — Max-length validation (T018).
		// Accept the value keyed by the field name or its hyphenated variant.
		// ------------------------------------------------------------------
		$limits = self::field_limits();

		$raw_value = $payload[ $field ] ?? $payload[ str_replace( '_', '-', $field ) ] ?? '';
		// REV1-09: reject a non-scalar wire value (array/object). Casting an array
		// to string yields the literal 'Array' (with a PHP warning) which would
		// otherwise pass the length check and be written to post meta.
		if ( ! is_scalar( $raw_value ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'invalid_payload' ], 422 );
		}
		if ( '' === $raw_value ) {
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'invalid_payload' ], 422 );
		}
		// Fail closed if a supported field has no configured limit (should never
		// happen — supported_fields and field_limits() are kept in sync).
		$max_len = $limits[ $field ] ?? 0;
		if ( $max_len <= 0 || mb_strlen( (string) $raw_value ) > $max_len ) {
			return new WP_REST_Response(
				[
					'ok'      => false,
					'fix_id'  => $fix_id,
					'reason'  => 'invalid_payload',
					'message' => "Value exceeds maximum length for {$field}",
				],
				422
			);
		}

		// ------------------------------------------------------------------
		// Step 8 — Replay protection + ATOMIC claim (REV1-02c).
		//
		// The durable replay record is the fix-history row (the SELECT below),
		// but a bare SELECT→apply is non-atomic: two concurrent deliveries of the
		// same fix_id can both pass the SELECT and both apply. We close that
		// window with an ATOMIC add_option() claim — add_option is fail-if-exists
		// and backed by the wp_options UNIQUE(option_name) key, so exactly one
		// racer wins and the loser is rejected 409 WITHOUT applying. This holds
		// even though the fix-history table's fix_id column carries only a plain
		// `KEY idx_fix_id` (a UNIQUE index there would let us claim on the row
		// itself; that schema change lives in class-fix-history.php and is
		// FLAGGED for the orchestrator — see the task report).
		// ------------------------------------------------------------------
		global $wpdb;
		$table    = $wpdb->prefix . 'atlio_seo_fix_history';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table is $wpdb->prefix + a hardcoded literal (a table name cannot be a placeholder); $fix_id IS parameterised. Uncached by design: this is the atomic duplicate-claim read.
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE fix_id = %s LIMIT 1", $fix_id ) );
		if ( $existing ) {
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'already_processed' ], 409 );
		}

		$claim_key = 'atlio_seo_fix_claim_' . md5( $fix_id );
		if ( ! add_option( $claim_key, '1', '', 'no' ) ) {
			// Lost the atomic race. The winner may already have written the durable
			// fix-history row (→ already_processed) or may still be in flight
			// (→ duplicate_in_flight). Either way we do NOT apply.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see the identical claim read above.
			$winner = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE fix_id = %s LIMIT 1", $fix_id ) );
			$reason = $winner ? 'already_processed' : 'duplicate_in_flight';
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => $reason ], 409 );
		}

		// ------------------------------------------------------------------
		// Step 9 — Apply fix.
		// Capture the CURRENT value at the active host key BEFORE apply()
		// overwrites it, so the fix can be reversed LOCALLY (Fix History → Undo)
		// without the platform rollback route (which 400s a meta fix_id).
		// AtlioSEO_Fix_Applier::apply() returns true if at least one meta key
		// was written (or was already up to date).
		// ------------------------------------------------------------------
		$value_before = AtlioSEO_Fix_Applier::current_value( $post_id, $field );
		$ok           = AtlioSEO_Fix_Applier::apply( $post_id, $field, $payload );
		$page_url     = get_permalink( $post_id ) ?: '';

		// ------------------------------------------------------------------
		// Step 10 — Log result and respond.
		// ------------------------------------------------------------------
		AtlioSEO_Fix_History::log_fix( [
			'fix_id'        => $fix_id,
			'connection_id' => sanitize_text_field( $data['connection_id'] ?? '' ),
			'page_url'      => $page_url,
			'post_id'       => $post_id,
			'issue_type'    => $field,
			'value_applied' => (string) $raw_value,
			'value_before'  => $value_before,
			'status'        => $ok ? 'applied' : 'failed',
			'reason'        => $ok ? '' : 'update_post_meta returned false',
		] );

		// Release the in-flight concurrency claim now that processing is complete.
		// The durable replay guard is the fix-history row written above (caught by
		// the Step 8 SELECT on any redelivery), so the claim option no longer needs
		// to persist — deleting it stops atlio_seo_fix_claim_* options accumulating.
		delete_option( $claim_key );

		if ( $ok ) {
			return new WP_REST_Response( [ 'ok' => true, 'fix_id' => $fix_id, 'applied_fields' => [ $field ] ], 200 );
		}

		return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'write_failed' ], 422 );
	}

	/**
	 * POST /wp-json/atlio/v1/link-insert — the `link_insert` fix type (spec 002).
	 *
	 * Accepts a single item or a batch (apply-all). Envelope-level problems are
	 * non-200; PER-ITEM outcomes always ride back inside a 200 `items[]`, because a
	 * batch must continue past a failed item — an apply-all where one suggestion has
	 * drifted is the normal case, not an error.
	 *
	 * Security ordering is identical to handle_fix(): signature verified before any
	 * DB read or write, IP-change tracking only AFTER verify (REV1-02b), replay
	 * guarded by the durable history row PLUS an atomic add_option() claim
	 * (REV1-02c). Full analysis: specs/002-wp-link-insert-fix-type/threat-model.md.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_link_insert( WP_REST_Request $request ): WP_REST_Response {
		$raw_body = $request->get_body();

		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => $sig_error['code'] ], $sig_error['status'] );
		}

		self::track_signed_ip_change( $request );

		if ( ! class_exists( 'AtlioSEO_Link_Inserter' ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'unsupported_fix_type' ], 501 );
		}

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'invalid_payload' ], 422 );
		}

		$fix_id = isset( $data['fix_id'] ) && is_scalar( $data['fix_id'] )
			? sanitize_text_field( (string) $data['fix_id'] )
			: '';
		if ( '' === $fix_id ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'invalid_payload' ], 422 );
		}

		$items = self::normalize_link_items( $data );
		if ( empty( $items ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'invalid_payload' ], 422 );
		}

		$max = AtlioSEO_Link_Inserter::max_items();
		if ( count( $items ) > $max ) {
			// A hard refusal, NEVER a silent truncation: a bulk write must not hide a
			// rejection in a field the caller reads as success (pm 148).
			return new WP_REST_Response(
				[
					'ok'        => false,
					'fix_id'    => $fix_id,
					'reason'    => 'too_many_items',
					'max_items' => $max,
				],
				422
			);
		}

		// --- Replay protection + atomic claim (mirrors handle_fix() step 8). -------
		global $wpdb;
		$table    = $wpdb->prefix . 'atlio_seo_fix_history';
		// LIKE, not `=`: a batch writes one history row PER ITEM, each keyed
		// `<fix_id>:<item_id>`, so the batch-level replay guard has to match the
		// prefix. $needle is still a bound parameter — the wildcard is ours, not the
		// caller's, and $fix_id is sanitize_text_field()'d above.
		$needle   = $fix_id . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table is $wpdb->prefix + a hardcoded literal (a table name cannot be a placeholder); $needle IS parameterised. Uncached by design: this is the atomic duplicate-claim read.
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE fix_id LIKE %s LIMIT 1", $needle ) );
		if ( $existing ) {
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => 'already_processed' ], 409 );
		}

		$claim_key = 'atlio_seo_fix_claim_' . md5( $fix_id );
		if ( ! add_option( $claim_key, '1', '', 'no' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see the identical claim read above.
			$winner = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE fix_id LIKE %s LIMIT 1", $needle ) );
			$reason = $winner ? 'already_processed' : 'duplicate_in_flight';
			return new WP_REST_Response( [ 'ok' => false, 'fix_id' => $fix_id, 'reason' => $reason ], 409 );
		}

		$connection_id = isset( $data['connection_id'] ) && is_scalar( $data['connection_id'] )
			? sanitize_text_field( (string) $data['connection_id'] )
			: '';

		try {
			$result = AtlioSEO_Link_Inserter::apply_batch( $fix_id, $connection_id, $items );
		} finally {
			// Released on EVERY exit path: the durable replay guard is the history row,
			// so releasing the claim never weakens replay protection, and a fatal
			// mid-batch cannot wedge this fix_id forever (threat-model D-5).
			delete_option( $claim_key );
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Normalise the request body into a list of items, accepting either the batch
	 * form (`items: [...]`) or the single form (the item fields flat alongside
	 * `fix_id`). Exactly one downstream code path then exists.
	 *
	 * @param array $data Decoded request body.
	 * @return array<int,array> Raw items (validated later, per item).
	 */
	public static function normalize_link_items( array $data ): array {
		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$items = [];
			foreach ( $data['items'] as $item ) {
				if ( is_array( $item ) ) {
					$items[] = $item;
				}
			}
			return $items;
		}

		// Single form: recognised by the presence of a resource to act on.
		if ( isset( $data['resource'] ) && is_scalar( $data['resource'] ) ) {
			return [
				[
					'item_id'     => $data['item_id'] ?? '',
					'resource'    => $data['resource'],
					'anchor_text' => $data['anchor_text'] ?? '',
					'target_url'  => $data['target_url'] ?? '',
					'locator'     => $data['locator'] ?? [],
					'rel'         => $data['rel'] ?? '',
					'attrs'       => $data['attrs'] ?? [],
				],
			];
		}

		return [];
	}

	/**
	 * POST /wp-json/atlio/v1/capabilities — what fix types THIS build supports.
	 *
	 * Signature-verified like every other route: an unauthenticated caller must not
	 * be able to enumerate the site's capability surface and plugin version
	 * (threat-model I-2). The body may be `{}`.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_capabilities( WP_REST_Request $request ): WP_REST_Response {
		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => $sig_error['code'] ], $sig_error['status'] );
		}

		self::track_signed_ip_change( $request );

		if ( ! class_exists( 'AtlioSEO_Capabilities' ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'reason' => 'unsupported' ], 501 );
		}

		return new WP_REST_Response( array_merge( [ 'ok' => true ], AtlioSEO_Capabilities::report() ), 200 );
	}

	/**
	 * Fail-closed response when the rate limiter class is unavailable. Emits a
	 * `[atlio-security]` error_log line and returns a 503 WP_Error so the route
	 * DENIES rather than silently allowing unbounded signed traffic. Extracted +
	 * public so the fail-closed shape is unit-testable (the class-absent branch
	 * itself can't be exercised once the class is loaded in-process).
	 *
	 * @return WP_Error
	 */
	public static function rate_limiter_unavailable(): WP_Error {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[atlio-security] rate limiter unavailable — failing closed on /atlio/v1 (seo-meta/lookup-post)' );
		}
		return new WP_Error(
			'rate_limiter_unavailable',
			'Rate limiter unavailable',
			[ 'status' => 503 ]
		);
	}

	/**
	 * Per-field maximum length map (chars). Pure + WordPress-free so the
	 * supported-field ↔ limit coverage is unit-testable.
	 *
	 * MUST contain an entry for every field in the handler's supported_fields
	 * list — a supported field missing here previously threw an undefined-index
	 * warning on PHP 8 and made every value read as over-length (og_image bug).
	 * URL-bearing fields (canonical_url, og_image) allow the 2083-char de-facto
	 * browser URL cap.
	 *
	 * @return array<string,int>
	 */
	public static function field_limits(): array {
		return [
			'meta_title'       => 60,
			'meta_description' => 160,
			'canonical_url'    => 2083,
			'og_title'         => 255,
			'og_description'   => 255,
			'og_image'         => 2083,
		];
	}
}
