<?php
/**
 * Reversible undo — apply a platform rollback to the LIVE post (chunk 12).
 *
 * Atlio never reverses your work when you cancel or disconnect: every fix, meta
 * value, and published post the plugin applied is written as PLAIN WordPress data
 * (real post rows + post meta) that survives forever. "Undo anytime" is a genuine,
 * on-demand operation the OWNER triggers — the opposite of tools that silently
 * strip everything they touched the moment you stop paying.
 *
 * The platform's POST /v1/wp/publish-history/{id}/rollback route is the source of
 * truth for WHAT to restore: in plugin-mode the platform does NOT push to
 * WordPress, it hands back a `restored_payload` (the state to restore the live
 * post TO). This class APPLIES that payload to the live post via WP — post
 * fields, raw meta, and host-aware SEO meta (through AtlioSEO_SEO_Host::write so
 * the revert takes effect on the RENDERED page, exactly like a forward fix) — and
 * records the undo in Fix History so the audit trail is complete.
 *
 * All assembly (diff, seo-field extraction, payload apply) is PURE / stub-only so
 * it is unit-testable without a live WordPress or HTTP.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Rollback {

	/**
	 * SEO field slugs we know how to write host-aware (mirrors
	 * AtlioSEO_SEO_Host::meta_key_map field slugs). A `restored_payload` may carry
	 * these under a `seo` sub-array OR flat at the top level.
	 */
	private const SEO_FIELDS = [
		'title',
		'description',
		'canonical',
		'focus_keyword',
		'og_title',
		'og_description',
		'og_image',
	];

	/**
	 * Post-table columns we allow a rollback to restore. Anything else in a
	 * `post` sub-array is ignored (never trust an opaque payload to set arbitrary
	 * columns like post_author / ID).
	 */
	private const POST_FIELDS = [
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
	];

	// ── Pure assembly ────────────────────────────────────────────────────────

	/**
	 * Extract the recognised SEO field slugs from a payload. Accepts either a
	 * structured `['seo' => [...]]` sub-array or the slugs flat at the top level
	 * (or both, with the explicit `seo` sub-array winning). Pure.
	 *
	 * @param array $src A restored_payload / applied_payload.
	 * @return array<string,string> field slug => value (only recognised, scalar slugs).
	 */
	public static function collect_seo_fields( array $src ): array {
		$out  = [];
		$seo  = ( isset( $src['seo'] ) && is_array( $src['seo'] ) ) ? $src['seo'] : [];
		// Flat first, then let an explicit `seo` sub-array override.
		foreach ( [ $src, $seo ] as $bag ) {
			foreach ( self::SEO_FIELDS as $field ) {
				if ( array_key_exists( $field, $bag ) && is_scalar( $bag[ $field ] ) ) {
					$out[ $field ] = (string) $bag[ $field ];
				}
			}
		}
		return $out;
	}

	/**
	 * Extract the allowed post-table columns from a payload's `post` sub-array.
	 * Pure.
	 *
	 * @param array $src A restored_payload.
	 * @return array<string,string>
	 */
	public static function collect_post_fields( array $src ): array {
		$post = ( isset( $src['post'] ) && is_array( $src['post'] ) ) ? $src['post'] : [];
		$out  = [];
		foreach ( self::POST_FIELDS as $field ) {
			if ( array_key_exists( $field, $post ) && is_scalar( $post[ $field ] ) ) {
				$out[ $field ] = (string) $post[ $field ];
			}
		}
		return $out;
	}

	/**
	 * Extract the raw post-meta map from a payload's `meta` sub-array. Pure.
	 *
	 * @param array $src A restored_payload.
	 * @return array<string,string>
	 */
	public static function collect_raw_meta( array $src ): array {
		$meta = ( isset( $src['meta'] ) && is_array( $src['meta'] ) ) ? $src['meta'] : [];
		$out  = [];
		foreach ( $meta as $key => $value ) {
			if ( is_string( $key ) && '' !== $key && is_scalar( $value ) ) {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Build a single before → after diff. Pure — the "SEE what changed before you
	 * undo" primitive: `before` is the value the live post is at NOW (what Atlio
	 * applied), `after` is the value it will be restored TO.
	 *
	 * @param string $before Current / applied value.
	 * @param string $after  Restored value (what it becomes after undo).
	 * @return array{before:string,after:string,changed:bool,before_len:int,after_len:int}
	 */
	public static function build_diff( string $before, string $after ): array {
		return [
			'before'     => $before,
			'after'      => $after,
			'changed'    => $before !== $after,
			'before_len' => mb_strlen( $before ),
			'after_len'  => mb_strlen( $after ),
		];
	}

	/**
	 * Build a per-field before → after diff list for an undo preview, over the
	 * union of SEO fields + post fields + raw meta keys present in either payload.
	 * `before` = the currently-applied value; `after` = the value that will be
	 * restored. Pure so the confirmation UI can show exactly what an undo changes.
	 *
	 * @param array $applied  The applied_payload (current state — the "after" of the fix).
	 * @param array $restored The restored_payload (the "before" of the fix; the undo target).
	 * @return array<int,array{field:string,label:string,before:string,after:string,changed:bool}>
	 */
	public static function build_payload_diff( array $applied, array $restored ): array {
		$applied_map  = self::flatten_for_diff( $applied );
		$restored_map = self::flatten_for_diff( $restored );

		$fields = array_values( array_unique( array_merge( array_keys( $applied_map ), array_keys( $restored_map ) ) ) );
		sort( $fields );

		$rows = [];
		foreach ( $fields as $field ) {
			$before = (string) ( $applied_map[ $field ] ?? '' );
			$after  = (string) ( $restored_map[ $field ] ?? '' );
			$rows[] = [
				'field'   => $field,
				'label'   => self::field_label( $field ),
				'before'  => $before,
				'after'   => $after,
				'changed' => $before !== $after,
			];
		}
		return $rows;
	}

	/**
	 * Flatten a payload to a single field=>value map for diffing: SEO slugs
	 * (prefixed `seo:`), post columns (`post:`), raw meta (`meta:`). Pure.
	 *
	 * @param array $src Payload.
	 * @return array<string,string>
	 */
	private static function flatten_for_diff( array $src ): array {
		$out = [];
		foreach ( self::collect_seo_fields( $src ) as $k => $v ) {
			$out[ 'seo:' . $k ] = $v;
		}
		foreach ( self::collect_post_fields( $src ) as $k => $v ) {
			$out[ 'post:' . $k ] = $v;
		}
		foreach ( self::collect_raw_meta( $src ) as $k => $v ) {
			$out[ 'meta:' . $k ] = $v;
		}
		return $out;
	}

	/**
	 * Human label for a flattened diff field key. Pure.
	 *
	 * @param string $field e.g. "seo:title", "post:post_title", "meta:_foo".
	 * @return string
	 */
	public static function field_label( string $field ): string {
		$parts = explode( ':', $field, 2 );
		$slug  = $parts[1] ?? $field;
		$slug  = str_replace( [ 'post_', '_' ], [ '', ' ' ], $slug );
		return ucwords( trim( $slug ) );
	}

	// ── Apply to the live post (stub-only WordPress writes) ───────────────────

	/**
	 * Apply a restored_payload to the live post so the page actually reverts.
	 * Writes post-table columns (wp_update_post), raw post meta (update_post_meta),
	 * and host-aware SEO meta (AtlioSEO_SEO_Host::write, so the revert renders
	 * through the active SEO plugin exactly like a forward fix). Every write is
	 * plain WordPress data that persists after any later disconnect.
	 *
	 * @param int         $post_id Target post ID.
	 * @param array       $restored The platform restored_payload.
	 * @param string|null $plugin  Detected host slug (defaults to a live detect()).
	 * @return array{ok:bool,post_id:int,applied:array<int,string>,seo:array,meta:array,post:array}
	 */
	public static function apply_restored_payload( int $post_id, array $restored, ?string $plugin = null ): array {
		$applied = [];

		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return [ 'ok' => false, 'post_id' => $post_id, 'applied' => [], 'seo' => [], 'meta' => [], 'post' => [] ];
		}

		$plugin = ( null === $plugin ) ? AtlioSEO_SEO_Host::detect() : $plugin;

		// 1) Post-table columns.
		$post_fields = self::collect_post_fields( $restored );
		if ( ! empty( $post_fields ) ) {
			$update = [ 'ID' => $post_id ];
			foreach ( $post_fields as $col => $val ) {
				$update[ $col ] = $val;
			}
			wp_update_post( $update );
			foreach ( array_keys( $post_fields ) as $col ) {
				$applied[] = 'post:' . $col;
			}
		}

		// 2) Raw post meta (verbatim restore).
		foreach ( self::collect_raw_meta( $restored ) as $key => $val ) {
			if ( '' === $val ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $val );
			}
			$applied[] = 'meta:' . $key;
		}

		// 3) Host-aware SEO meta — writes the active plugin's key AND the plugin's
		//    own `_atlio_seo_*` mirror, so the revert takes effect on the rendered
		//    page (parity with AtlioSEO_Fix_Applier). An empty value clears it.
		$seo = self::collect_seo_fields( $restored );
		foreach ( $seo as $field => $val ) {
			AtlioSEO_SEO_Host::write( $post_id, $plugin, $field, $val );
			$applied[] = 'seo:' . $field;
		}

		return [
			'ok'      => ! empty( $applied ),
			'post_id' => $post_id,
			'applied' => $applied,
			'seo'     => $seo,
			'meta'    => self::collect_raw_meta( $restored ),
			'post'    => $post_fields,
		];
	}

	// ── WordPress boundary: fetch the rollback, apply it, record it ───────────

	/**
	 * Perform a reversible undo end-to-end: call the platform rollback route for
	 * `$history_id`, then APPLY the returned restored_payload to the live post so
	 * the page reverts. Records the undo in Fix History (status 'applied',
	 * issue_type 'rollback') for a complete audit trail.
	 *
	 * @param string $history_id The platform publish-history id.
	 * @return array|WP_Error On success: { ok, post_id, history_id, rollback_history_id, applied[], diff[] }.
	 */
	public static function rollback( string $history_id ) {
		$history_id = trim( $history_id );
		if ( '' === $history_id ) {
			return new WP_Error( 'atlio_rollback_bad_id', __( 'Missing history id.', 'searchchamp-seo' ), [ 'status' => 400 ] );
		}

		$client   = new AtlioSEO_API_Client();
		$response = $client->publish_history_rollback( $history_id );
		if ( is_wp_error( $response ) ) {
			return $response; // 400 / 401 / 404 / 409 surface verbatim.
		}
		if ( ! is_array( $response ) ) {
			return new WP_Error( 'atlio_rollback_bad_response', __( 'Unexpected rollback response.', 'searchchamp-seo' ), [ 'status' => 502 ] );
		}

		$restored = ( isset( $response['restored_payload'] ) && is_array( $response['restored_payload'] ) )
			? $response['restored_payload'] : [];
		if ( empty( $restored ) ) {
			// Defensive: the route returns 409 for this, but guard the plugin side too.
			return new WP_Error( 'atlio_rollback_no_payload', __( 'This entry has no snapshot to restore.', 'searchchamp-seo' ), [ 'status' => 409 ] );
		}

		$post_id = (int) ( $response['wp_post_id'] ?? 0 );
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return new WP_Error( 'atlio_rollback_post_missing', __( 'The post to restore no longer exists on this site.', 'searchchamp-seo' ), [ 'status' => 404 ] );
		}

		$applied_payload = ( isset( $response['applied_payload'] ) && is_array( $response['applied_payload'] ) )
			? $response['applied_payload'] : [];

		$result = self::apply_restored_payload( $post_id, $restored );

		// Record the undo in the local audit trail.
		if ( class_exists( 'AtlioSEO_Fix_History' ) ) {
			AtlioSEO_Fix_History::log_fix( [
				'fix_id'        => 'rollback:' . $history_id,
				'connection_id' => (string) get_option( 'atlio_seo_connection_id', '' ),
				'page_url'      => (string) ( get_permalink( $post_id ) ?: '' ),
				'issue_type'    => 'rollback',
				'value_applied' => implode( ', ', $result['applied'] ),
				'status'        => $result['ok'] ? 'applied' : 'failed',
				'reason'        => $result['ok'] ? '' : 'rollback applied no fields',
			] );
		}

		return [
			'ok'                  => $result['ok'],
			'post_id'             => $post_id,
			'history_id'          => (string) ( $response['history_id'] ?? $history_id ),
			'rollback_history_id' => (string) ( $response['rollback_history_id'] ?? '' ),
			'post_type'           => (string) ( $response['post_type'] ?? '' ),
			'applied'             => $result['applied'],
			'diff'                => self::build_payload_diff( $applied_payload, $restored ),
		];
	}

	// ── AJAX (thin wrapper; guarded) ──────────────────────────────────────────

	/**
	 * AJAX: reversible undo. Nonce + manage_options guarded. Delegates to
	 * rollback() and returns the summary (or the error message + status).
	 */
	public static function ajax_rollback(): void {
		check_ajax_referer( 'atlio_seo_rollback', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'searchchamp-seo' ) ], 403 );
		}

		$history_id = isset( $_POST['history_id'] ) ? sanitize_text_field( wp_unslash( $_POST['history_id'] ) ) : '';
		$result     = self::rollback( $history_id );

		if ( is_wp_error( $result ) ) {
			// get_error_data(), NOT ->data — WP_Error has no public `data` property
			// and the `??` swallows the undefined-property warning, so this silently
			// returned 500 for every rollback error. Same defect as
			// AtlioSEO_Fix_History::ajax_undo_fix().
			$data   = $result->get_error_data();
			$status = (int) ( is_array( $data ) ? ( $data['status'] ?? 500 ) : 500 );
			wp_send_json_error( [ 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ], $status );
		}

		wp_send_json_success( $result );
	}
}
