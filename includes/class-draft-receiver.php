<?php
/**
 * Atlio SEO Draft Receiver — POST /wp-json/atlio/v1/drafts
 *
 * Receives a signed publish message from the Atlio wp-publisher worker
 * (spec-044) and creates — or, since 0.11.0, UPDATES — a WordPress post from
 * it: title + sanitized body, hero + inline images sideloaded into the media
 * library (via AtlioSEO_Media_Handler), SEO meta written to the active SEO
 * plugin, and the idempotency key + Atlio publish id stored as post meta.
 *
 * Cross-repo contract (contracts.md §2 — all sides MUST match):
 *   Headers: X-Atlio-Signature: sha256=hmac(ts."."rawBody, perSiteSecret)
 *            X-Atlio-Timestamp: <unix seconds>   (require_timestamp = TRUE)
 *   Body:    { connection_id, workspace_id, status:'draft'|'publish',
 *              idempotency_key, enqueued_at, cw_draft_id?, cw_publish_id?,
 *              draft:{ post_type, title, content, wp_post_id?, seo?, extras?,
 *                      post_parent?, author?, categories?, tags?,   (spec-067 BL-3)
 *                      schedule_at? } }                              (spec-067 BL-6)
 *            (cw_draft_id / cw_publish_id are OPTIONAL back-references — M-1.)
 *            A FUTURE draft.schedule_at on a 'publish' message creates the post
 *            with WP status 'future' (scheduled-publish); see schedule_args().
 *   Success: 200 { ok:true, post_id:int, url, post_status }
 *   Failure: { ok:false, error:<code>, message:<generic> } with the status
 *            (401 sig, 409 replay/dup-inflight, 422 validation/SSRF/sideload).
 *
 * IN-PLACE UPDATE (0.11.0 — ADR WP-INPLACE-A, atlio-seo
 * decisions/wp-inplace-update-plugin-contract.md). `draft.wp_post_id` is an
 * OPTIONAL positive integer naming an EXISTING post to edit. It has been on the
 * wire (and ignored) since the worker started sending it; reading it is what
 * turns in-place editing on for a site. NO new endpoint, and the HMAC scheme is
 * unchanged. Absent ⇒ the historical CREATE path, unchanged. Present:
 *   1. The target is RESOLVED first. Missing, trashed, or a post_type that
 *      disagrees with draft.post_type ⇒ a terminal 422 that writes NOTHING and
 *      NEVER falls back to a create. That fallback is the duplicate-post bug
 *      this whole change exists to stop; reintroducing it inside the plugin
 *      would put it right back.
 *   2. The write is SCOPED to that id — wp_update_post() on the target, never a
 *      create, never a second post.
 *   3. wp_update_post() lets WordPress take its own native revision of the
 *      pre-edit row, which is what any later restore reads.
 *   4. Fields the payload does NOT name are left alone — slug/permalink above
 *      all (spec-213 FR-010: a republish must never change the live URL), plus
 *      author, date, menu order and terms. Absent is not empty.
 *   5. Idempotency is keyed TO THE TARGET: the short-circuit reads the target's
 *      own _atlio_idempotency_key, never a site-wide scan, so an update can
 *      never be answered by an unrelated post that happens to carry the key.
 *   6. The response envelope is unchanged and `post_id` EQUALS the requested
 *      `wp_post_id` (the worker's parsePluginDraftResponse maps it straight to
 *      the wp_post_id it persists).
 *   7. The 0.9.9/0.9.10 non-destructive media guarantee is SHARPENED: on an
 *      update the post predates the request and is the customer's live article,
 *      so a media failure neither deletes, trashes, nor demotes it to 'draft' —
 *      and the \Throwable rollback (remove to the trash) does not apply at all.
 *
 * SECURITY (this class owns T1/T3/T6/T7; T2/T4/T8 live in the media handler):
 *   - T7: verify($request, true) — timestamp REQUIRED; a body-only signature
 *     without X-Atlio-Timestamp is rejected (fail-open guard).
 *   - T1: the signature value is a one-time replay token, recorded in a
 *     SKEW-window transient AFTER verify() and BEFORE any write/sideload.
 *   - T6: an ATOMIC add_option() claim on the idempotency key gates the insert
 *     (add_option fail-if-exists is atomic in WP), and the idempotency key is
 *     written via wp_insert_post(meta_input) so there is no insert-without-key
 *     window (ADR-044-C).
 *   - T3: error responses + logs NEVER echo the raw body, signature, timestamp,
 *     or any image URL (esp. presigned S3 with X-Amz-Signature).
 *
 * @package Atlio_SEO
 * @since 0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Draft_Receiver {

	/**
	 * Max body size in bytes (1 MB — an article body + image metadata).
	 */
	const MAX_BODY_BYTES = 1048576;

	/**
	 * Post-meta key for the idempotency key (ADR-044-C).
	 */
	const META_IDEMPOTENCY = '_atlio_idempotency_key';

	/**
	 * Post-meta breadcrumb marking a post that is still being ASSEMBLED (media
	 * sideload in flight). Written at insert-time, removed at finalization
	 * (REV1-03). While present the post is a draft with NO idempotency key, so
	 * find_existing_post() never returns it as a completed publish and a
	 * fatal/timeout mid-sideload leaves nothing publishable.
	 */
	const META_PROCESSING = '_atlio_publish_processing';

	/**
	 * Seconds after which an in-flight idempotency LOCK claim is considered STALE
	 * and may be taken over by a redelivery (REV1-03). The prior attempt crashed
	 * or timed out (a fatal exceeded max_execution_time) before releasing the
	 * lock; without takeover every redelivery of that key would 409 forever.
	 */
	const LOCK_STALE_SECONDS = 300; // 5 minutes.

	/**
	 * One-time-migration option flag (REV1-08). Set once the legacy focus-keyword
	 * meta has been rewritten to the canonical key across existing posts.
	 */
	const OPT_FOCUS_KW_MIGRATED = 'atlio_draft_focus_kw_migrated';

	/**
	 * The DEAD legacy focus-keyword meta key (REV1-08). Nothing reads it; posts
	 * written under it before the fix are migrated to AtlioSEO_SEO_Host::ATLIO_FOCUS_KW.
	 */
	const LEGACY_FOCUS_KW = '_atlio_seo_focus_keyword';

	/**
	 * Post-meta key for the Atlio publish id (article_publishes.id).
	 */
	const META_CW_PUBLISH_ID = '_atlio_cw_publish_id';

	/**
	 * Post-meta keys for the content language + text direction (atlio-seo spec-088
	 * / multi-language epic). Set from draft.lang / draft.dir when the Atlio
	 * article was generated in a non-English language. Always stored so a theme
	 * (or a downstream consumer) can read them even when no multilingual plugin
	 * is active; when Polylang/WPML IS active the post language is ALSO set below.
	 */
	const META_CONTENT_LANGUAGE  = '_atlio_content_language';
	const META_CONTENT_DIRECTION = '_atlio_content_direction';

	/**
	 * Post-meta breadcrumb recording that an in-place content overwrite was
	 * SKIPPED because the target post is owned by a page builder (PART B —
	 * builder-safe fail-closed). Read from publish history / surfaced in the
	 * response so the operator sees why the layout was left untouched.
	 */
	const META_BUILDER_SKIP = '_atlio_publish_builder_skip';

	/**
	 * Post-meta breadcrumb recording that image processing FAILED for this post
	 * (2026-07-27 — non-destructive failure policy). Carries the media handler's
	 * GENERIC code (`image_fetch_failed`, `image_host_not_allowed`, …) — never a
	 * URL (T3: a presigned S3 URL carries X-Amz-Signature). Its presence means:
	 * this draft is a real article whose images could not be attached, kept so the
	 * operator can recover it; the publish itself still returned 422.
	 */
	const META_MEDIA_ERROR = '_atlio_publish_media_error';

	/**
	 * Max SEO short-field length (title/og_title/focus_kw).
	 */
	const SEO_SHORT_MAX = 320;

	/**
	 * Max SEO description length (cap then strip tags). Used for the longer
	 * social/og description; the search meta description caps tighter (below).
	 */
	const SEO_DESC_MAX = 320;

	/**
	 * Max search meta-description length. Search engines truncate a
	 * `<meta name="description">` around ~160 chars, so we cap there to keep the
	 * rendered snippet whole (spec — CW content-quality).
	 */
	const SEO_META_DESC_MAX = 160;

	/**
	 * Post-meta keys the plugin writes when NO host SEO plugin is active, read by
	 * class-frontend-output.php to emit a real <title> / <meta description>.
	 */
	const ATLIO_META_TITLE       = '_atlio_seo_title';
	const ATLIO_META_DESCRIPTION = '_atlio_seo_description';
	const ATLIO_META_OG_TITLE    = '_atlio_seo_og_title';
	const ATLIO_META_OG_DESC     = '_atlio_seo_og_description';
	// REV1-08: the canonical focus-keyword key is AtlioSEO_SEO_Host::ATLIO_FOCUS_KW
	// (`_atlio_seo_keyword`) — the key the sidebar, meta box, bulk editor, and
	// posts-list scoring all read/write. The old `_atlio_seo_focus_keyword` value
	// was a DEAD key that nothing read (see LEGACY_FOCUS_KW + the migration).
	const ATLIO_META_FOCUS_KW    = AtlioSEO_SEO_Host::ATLIO_FOCUS_KW;

	/**
	 * Register WP hooks. Call once from the plugin bootstrap.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		// REV1-08 — one-time backfill of the dead legacy focus-keyword key onto the
		// canonical key so posts published before the fix keep their focus keyword.
		add_action( 'admin_init', [ __CLASS__, 'migrate_legacy_focus_keyword' ] );
	}

	/**
	 * Register the REST route.
	 */
	public static function register_routes(): void {
		register_rest_route(
			'atlio/v1',
			'/drafts',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_draft' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);
	}

	/**
	 * Permission callback — gate behind the shared rate limiter (mirrors the
	 * other receivers). Auth (HMAC + timestamp) is verified inside the handler.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public static function check_rate_limit( WP_REST_Request $request ) {
		if ( ! class_exists( 'Atlio_Rate_Limiter' ) ) {
			// Fail CLOSED (parity with class-fix-receiver.php): a missing limiter
			// must not silently disable flood protection on this signed,
			// post-creating endpoint. Reject + log a security alert.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[atlio-security] rate limiter unavailable — failing closed on /atlio/v1/drafts' );
			}
			return new WP_Error( 'rate_limiter_unavailable', 'Rate limiter unavailable', [ 'status' => 503 ] );
		}

		$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		$key    = Atlio_Rate_Limiter::key_from_request( $request, $secret );

		if ( ! Atlio_Rate_Limiter::check( $key ) ) {
			return new WP_Error( 'rate_limited', 'Too many requests', [ 'status' => 429 ] );
		}

		// REV1-02: IP-change alerting (SECURITY-T5) MOVED to handle_draft(), fired
		// only AFTER AtlioSEO_Signed_Request::verify() succeeds — so an
		// unauthenticated caller can no longer drive the update_option() write this
		// entails (matches class-llms-txt-receiver.php's ordering).
		return true;
	}

	/**
	 * The lock option key for an idempotency key (exposed for tests).
	 *
	 * @param string $idempotency_key Raw key.
	 * @return string Option name used for the atomic claim.
	 */
	public static function lock_option_key( string $idempotency_key ): string {
		return 'atlio_draft_lock_' . md5( $idempotency_key );
	}

	/**
	 * The replay-nonce transient key for a signature value (exposed for tests).
	 *
	 * @param string $signature The X-Atlio-Signature header value.
	 * @return string Transient name.
	 */
	private static function replay_transient_key( string $signature ): string {
		return 'atlio_draft_nonce_' . md5( $signature );
	}

	/**
	 * Handle a draft publish message.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_draft( WP_REST_Request $request ): WP_REST_Response {

		// ------------------------------------------------------------------
		// Step 1 — Raw body + body-size cap (bound work before any parsing).
		// ------------------------------------------------------------------
		$raw_body   = $request->get_body();
		$sig_header = (string) $request->get_header( 'x_atlio_signature' );

		if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			return self::error( 413, 'body_too_large', 'Request body too large.' );
		}

		// ------------------------------------------------------------------
		// Step 2 — Verify HMAC + timestamp (T7: timestamp REQUIRED). Nothing is
		// written before this point (the only earlier touch is get_option for
		// the shared secret inside verify()). A body-only signature without a
		// timestamp is rejected even if it would otherwise match.
		// ------------------------------------------------------------------
		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			// Generic message (T3 — never echo the signature/body).
			return self::error( 401, 'invalid_signature', 'Request signature is missing or invalid.' );
		}

		// ------------------------------------------------------------------
		// Step 2b — IP-change alerting (SECURITY-T5). REV1-02: fired here, AFTER
		// signature verification, so an UNAUTHENTICATED caller cannot trigger the
		// update_option() write this entails (it lived in the permission callback
		// before verify()). A repeat-IP request is a no-op; a mismatched-IP one
		// in-window logs a security alert. Mirrors class-llms-txt-receiver.php.
		// ------------------------------------------------------------------
		if ( class_exists( 'Atlio_Rate_Limiter' ) && '' !== $sig_header ) {
			$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
			if ( '' !== $secret ) {
				$fingerprint = substr( hash_hmac( 'sha256', $sig_header, $secret ), 0, 8 );
				Atlio_Rate_Limiter::track_ip_change( $fingerprint );
			}
		}

		// ------------------------------------------------------------------
		// Step 3 — T1 REPLAY GUARD. The signature value is a one-time token.
		// Record it (TTL = the skew window) AFTER verify() and BEFORE any write
		// or sideload. A second occurrence in-window is a replay → 409 with no
		// post and no sideloads.
		// ------------------------------------------------------------------
		$replay_key = self::replay_transient_key( $sig_header );
		if ( false !== get_transient( $replay_key ) ) {
			return self::error( 409, 'replay_detected', 'This request has already been processed.' );
		}
		set_transient( $replay_key, 1, AtlioSEO_Signed_Request::SKEW_SECONDS );

		// ------------------------------------------------------------------
		// Step 4 — Parse + validate the body against the contract.
		// ------------------------------------------------------------------
		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::error( 422, 'invalid_body', 'Request body is not valid JSON.' );
		}

		$validation = self::validate( $data );
		if ( null !== $validation ) {
			return self::error( 422, $validation['code'], $validation['message'] );
		}

		$idempotency_key = (string) $data['idempotency_key'];
		// Optional back-reference (M-1): default to '' when absent.
		$cw_publish_id   = (string) ( $data['cw_publish_id'] ?? '' );
		$status          = (string) $data['status'];
		$draft           = (array) $data['draft'];
		$post_status     = ( 'publish' === $status ) ? 'publish' : 'draft';

		// ADR WP-INPLACE-A — an OPTIONAL draft.wp_post_id names an EXISTING post to
		// edit in place. 0 means "absent", which is the historical CREATE path,
		// unchanged. validate() has already rejected a present-but-unusable value
		// (non-integer / non-positive), so anything > 0 here is well-shaped.
		$target_id = self::requested_target_id( $draft );
		$is_update = $target_id > 0;

		// ------------------------------------------------------------------
		// Step 4b — atlio-seo B513: a CHOSEN author must be a real WordPress user.
		// When SearchChamp marks the byline `author_must_match` (the customer typed
		// it, or saved it as their default author), a name that matches no user —
		// or more than one — is refused here, before any claim, insert or media
		// work, so nothing is created and the admin is never silently credited.
		// Without the flag the byline stays best-effort, exactly as before.
		// The response names no request-derived value (T3); the platform already
		// holds the name it sent.
		// ------------------------------------------------------------------
		if ( true === ( $draft['author_must_match'] ?? false ) ) {
			$chosen = self::resolve_author( $draft['author'] ?? null );
			if ( 'not_found' === $chosen['status'] ) {
				return self::error( 422, 'author_not_found', 'No WordPress user matches the chosen author.' );
			}
			if ( 'ambiguous' === $chosen['status'] ) {
				return self::error( 422, 'author_ambiguous', 'More than one WordPress user matches the chosen author.' );
			}
		}

		// ------------------------------------------------------------------
		// Step 5 — T6 IDEMPOTENCY (and, on an UPDATE, resolving the target).
		//
		// CREATE. First, a fast meta_query for a prior COMPLETED post (the common
		// redelivery case). find_existing_post keys off the _atlio_idempotency_key
		// meta, which REV1-03 writes only at finalization — so a half-assembled post
		// (still 'processing', no key) is never returned here. If found, return it
		// with ZERO side-effects.
		//
		// UPDATE (ADR WP-INPLACE-A §1/§5). The target is resolved FIRST, before any
		// idempotency question: a wp_post_id that does not exist, is trashed, or
		// disagrees with draft.post_type is a terminal 422 that writes NOTHING and
		// never falls back to a create. Idempotency is then keyed TO THAT POST —
		// "already applied to post N", read from the target's own meta rather than a
		// site-wide scan. A site-wide scan would let an unrelated post carrying the
		// key answer the update, which both skips the requested edit and returns a
		// post_id that is not the requested one (breaking §6).
		//
		// Both paths then take an ATOMIC claim so two concurrent same-key requests
		// cannot both write, with STALE-claim takeover so a crashed/timed-out prior
		// attempt does not wedge the key at a permanent 409.
		// ------------------------------------------------------------------
		if ( $is_update ) {
			$target_error = self::resolve_update_target( $target_id, $draft );
			if ( null !== $target_error ) {
				return self::error( 422, $target_error['code'], $target_error['message'] );
			}
			if ( self::update_already_applied( $target_id, $idempotency_key ) ) {
				return self::success( $target_id );
			}
		} else {
			$existing_id = self::find_existing_post( $idempotency_key );
			if ( $existing_id > 0 ) {
				return self::success( $existing_id );
			}
		}

		$lock_key = self::lock_option_key( $idempotency_key );
		if ( ! self::claim_lock( $lock_key ) ) {
			// Lost the race. Re-check for the work the winner may have completed —
			// scoped the same way the short-circuit above is (target meta on an
			// update, site-wide key lookup on a create).
			if ( $is_update ) {
				if ( self::update_already_applied( $target_id, $idempotency_key ) ) {
					return self::success( $target_id );
				}
			} else {
				$existing_id = self::find_existing_post( $idempotency_key );
				if ( $existing_id > 0 ) {
					return self::success( $existing_id );
				}
			}
			// Winner is still in flight (fresh, non-stale claim) → 409, do NOT write.
			return self::error( 409, 'duplicate_in_flight', 'A publish for this article is already in progress.' );
		}

		// ------------------------------------------------------------------
		// Step 6 — Establish the post this request writes to.
		//
		// CREATE: insert in a NON-final 'processing' state (REV1-03). The post is
		// inserted as a DRAFT with a processing breadcrumb and WITHOUT the
		// idempotency key. Media sideloading (hero + up to 30 inline images, each a
		// ~15s probe + 20s download) can exceed max_execution_time; if a
		// fatal/timeout strikes AFTER this insert, the durable idempotency record and
		// the final status are NOT yet written — so nothing publishable and nothing
		// idempotency-findable is stranded, and the catch below rolls the
		// half-created post back. The key + final status are stamped at Step 8.
		//
		// UPDATE (ADR WP-INPLACE-A §2): NOTHING is inserted. The post already exists
		// and has already been resolved + authorised at Step 5; assembly runs against
		// that row and the single wp_update_post() carrying title/body/status is held
		// to Step 8, so any failure in between leaves the customer's live article
		// exactly as it was. META_PROCESSING is deliberately NOT stamped either: it
		// marks a row that is being ASSEMBLED and must never be surfaced as an
		// article, whereas this row IS the customer's article and predates the
		// request — a crash must leave it whole, not flagged half-built.
		// ------------------------------------------------------------------
		$title   = (string) ( $draft['title'] ?? '' );
		$content = wp_kses_post( (string) ( $draft['content'] ?? '' ) );

		if ( $is_update ) {
			$post_id = $target_id;
		} else {
			// spec-067 BL-3 — publish-destination controls. post_parent (page
			// hierarchy/route) + post_author (byline override) go INTO the insert;
			// categories + tags are applied AFTER (a term may need creating). All
			// are optional and defaulted to WordPress's normal behaviour when absent.
			$insert_args = [
				'post_type'    => self::safe_post_type( (string) ( $draft['post_type'] ?? 'post' ) ),
				// ALWAYS 'draft' while assembling — flipped to the final status only
				// after media succeeds (REV1-03). Never insert as 'publish' first.
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => $content,
				'meta_input'   => [
					self::META_PROCESSING => (string) time(),
				],
			];
			$post_parent = isset( $draft['post_parent'] ) ? absint( $draft['post_parent'] ) : 0;
			if ( $post_parent > 0 && get_post( $post_parent ) ) {
				$insert_args['post_parent'] = $post_parent;
			}
			$author_id = self::resolve_author_id( $draft['author'] ?? null );
			if ( $author_id <= 0 ) {
				// BUG-02.4: an unresolved byline must NEVER leave post_author at the
				// unauthenticated-REST default (0) — that yields a byline-less post
				// with a broken author archive (verified live: post 91). Fall back to
				// a real, valid WP user (configured default → first administrator →
				// any user).
				$author_id = self::default_author_id();
			}
			if ( $author_id > 0 ) {
				$insert_args['post_author'] = $author_id;
			}

			// atlio-seo spec-088 G9 — honour the transliterated ASCII slug the
			// generator produced. Without it WordPress derives post_name from the
			// (possibly Arabic/Spanish) title, yielding a percent-encoded or empty
			// slug. sanitize_title() is idempotent on an already-clean ASCII slug.
			// UPDATE deliberately does NOT do this — see build_update_args().
			if ( isset( $draft['slug'] ) && '' !== trim( (string) $draft['slug'] ) ) {
				$insert_args['post_name'] = sanitize_title( (string) $draft['slug'] );
			}

			$post_id = wp_insert_post( $insert_args, true );

			if ( is_wp_error( $post_id ) || ! is_int( $post_id ) || $post_id <= 0 ) {
				// Release the claim so a retry can proceed.
				delete_option( $lock_key );
				return self::error( 422, 'post_create_failed', 'Could not create the post.' );
			}
		}

		// ------------------------------------------------------------------
		// Step 7 — Populate the post: sideload images + rewrite the body, convert
		// to native blocks (builder-safe), write SEO meta, taxonomies, and locale.
		// EVERYTHING here runs inside a catch( \Throwable ) so a FATAL or TIMEOUT
		// (max_execution_time exceeded mid-sideload — NOT just the caught
		// AtlioSEO_Media_Exception) rolls the half-created post back and RELEASES
		// the lock, instead of leaving a permanent 409 + a half-published post with
		// raw __ATLIO_IMG_n__ tokens (REV1-03). $skip_reason survives the try.
		// ------------------------------------------------------------------
		$extras      = isset( $draft['extras'] ) && is_array( $draft['extras'] ) ? $draft['extras'] : [];
		$skip_reason = '';
		// UPDATE only: the assembled body, held back so the single write to the
		// customer's live article happens at Step 8 and nowhere else. Stays null when
		// a page-builder guard skipped the overwrite, in which case post_content is
		// omitted from that write entirely. $skip_reason and this both survive the try.
		$update_body = null;
		try {
			// 7a — media sideload + body rewrite. A media-specific failure keeps its
			// own 422 code (never leak the image URL — T3); ANY OTHER \Throwable is
			// caught by the outer handler below and rolled back the same way.
			try {
				$rewritten = AtlioSEO_Media_Handler::process( $post_id, $content, $extras );
			} catch ( AtlioSEO_Media_Exception $e ) {
				// NON-DESTRUCTIVE FAILURE (2026-07-27). This used to run a FORCED
				// wp_delete_post — a hard delete that BYPASSES THE TRASH and destroys
				// the article WordPress had just created, with no recovery path.
				// Together with the HEAD-probe defect (class-media-handler.php) it made
				// EVERY publish carrying an Atlio-hosted image destructive.
				//
				// A failed image fetch is not grounds for destroying prose. The post is
				// kept as the DRAFT it was inserted as, with the un-sideloadable images
				// omitted and a generic failure code stamped on it. The idempotency key
				// is still NOT written and the lock is still released, so a redelivery
				// re-attempts the publish rather than being handed an image-less draft
				// as a success. See preserve_media_failed_draft().
				//
				// ADR WP-INPLACE-A §7 sharpens that guarantee for an UPDATE. There the
				// post PREDATES the request: it is the customer's live article, not the
				// half-assembled row this request just made. So it is not deleted, not
				// trashed, and — the difference that matters — not demoted to 'draft'
				// either, because that would take a live page down over a failed image
				// fetch. Only a generic operator breadcrumb is written; the body,
				// status, slug, author, date and terms are exactly as they were.
				if ( $is_update ) {
					self::flag_media_failure_on_existing_post( $post_id, (string) $e->getMessage() );
				} else {
					self::preserve_media_failed_draft( $post_id, $content, (string) $e->getMessage() );
				}
				delete_option( $lock_key );
				// Generic code, never the underlying image URL (T3). post_id is returned
				// so the platform can point the user at the draft that was saved (create)
				// or the article that was left untouched (update).
				return self::error(
					422,
					'image_processing_failed',
					$is_update
						? 'One or more images could not be processed; the existing post was left unchanged.'
						: 'One or more images could not be processed; the article was saved as a draft without them.',
					[ 'post_id' => (int) $post_id ]
				);
			}

			// 7b — RE-RUN wp_kses_post on the FINAL assembled body (T4), then (PART B)
			// guard against clobbering a page-builder layout before (PART A) converting
			// to native Gutenberg block grammar + persisting.
			$final_body = wp_kses_post( $rewritten );

			// PART B — builder detection BEFORE overwrite. A brand-new Atlio post is
			// never builder-owned (returns ''), so a CREATE is unaffected. On an
			// in-place UPDATE (ADR WP-INPLACE-A) this guard is the one that actually
			// bites: if a builder (Elementor / Bricks / …) owns the target layout,
			// FAIL CLOSED — leave post_content untouched, record the reason, and
			// surface it, rather than replacing a built page with block markup.
			$builder = AtlioSEO_Block_Converter::detect_builder( $post_id );
			if ( '' !== $builder ) {
				$skip_reason = sprintf( 'target uses %s; in-place overwrite skipped', $builder );
				update_post_meta( $post_id, self::META_BUILDER_SKIP, $skip_reason );
			} else {
				// PART A — emit real Gutenberg blocks (paragraph/heading/list/image/
				// quote/table/code/separator) instead of one core/freeform block, with
				// each <img> bound to its sideloaded media-library id. Falls back to the
				// raw body internally on any parse failure, so content is never lost.
				// The title is passed so PART E can drop a leading H1 that merely
				// repeats it (WP-07) — the generator prepends `<h1>{title}</h1>`, which
				// rendered the headline twice once PART D demoted it rather than
				// removing it. Without a title the converter keeps today's demote.
				$blocks = AtlioSEO_Block_Converter::convert( $final_body, AtlioSEO_Media_Handler::last_media_map(), $title );
				if ( $is_update ) {
					// HELD BACK to Step 8 (ADR WP-INPLACE-A §2/§7). On a create this row
					// is a private, half-assembled draft nobody can see, so writing the
					// body here costs nothing. On an update it is the customer's LIVE
					// article: writing it here and then failing in 7c/7d/7e would leave
					// the page carrying new prose with stale SEO meta, schema or terms —
					// and unlike a create, an existing post cannot be rolled back. So the
					// body becomes the LAST thing that changes, in one write.
					$update_body = $blocks;
				} else {
					wp_update_post(
						[
							'ID'           => $post_id,
							'post_content' => $blocks,
						]
					);
				}
			}

			// 7c — SEO meta (FR-022 / T35): route every field through the shared host
			// writer so the active plugin's key + the _atlio_seo_* mirror stay in sync.
			if ( isset( $draft['seo'] ) && is_array( $draft['seo'] ) ) {
				self::write_seo_meta( $post_id, $draft['seo'] );
			}

			// 7c-bis (spec-003 FR-017) — pushed JSON-LD @graph. Written INSIDE this
			// try block, next to the SEO meta, so it shares the post's transactional
			// unit: if the graph cannot be stored the whole post is rolled back by
			// the catch below rather than publishing schema-less. The payload was
			// already shape-validated in validate() (ADR-003-F), so a failure here
			// is a genuine write failure, not a bad request.
			if ( isset( $draft['schema'] ) && class_exists( 'AtlioSEO_Schema_Graph' ) ) {
				$schema_result = AtlioSEO_Schema_Graph::store(
					$post_id,
					(array) $draft['schema'],
					[ 'fix_id' => 'schema-graph-publish:' . $cw_publish_id ]
				);
				if ( ! $schema_result['ok'] ) {
					throw new RuntimeException( 'schema_store_failed: ' . $schema_result['code'] );
				}
			}

			// 7d (spec-067 BL-3) — apply categories + tags. Names arrive on the wire
			// (the Atlio UI collects names, not WP term ids); resolve each to a term
			// id, CREATING it when missing, then assign. Posts only.
			self::apply_taxonomies( $post_id, $draft );

			// 7e (atlio-seo multi-language epic) — content language + direction. Store
			// lang/dir as post meta and, when Polylang/WPML is active, tag the post's
			// language. Best-effort — an unknown language / absent plugin is a no-op.
			self::set_content_locale( $post_id, $draft );
		} catch ( \Throwable $e ) {
			// A fatal/timeout (or any non-media \Throwable) during assembly. Roll the
			// half-created post back and RELEASE the lock so the SAME idempotency key
			// can be retried cleanly — never a permanent 409, never a half-published
			// post surfaced as ok:true (REV1-03). Message stays generic (T3).
			//
			// Unlike the media path above this one CANNOT preserve the post: the
			// failure is a fatal at an unknown point in assembly, so the row's state
			// is unknown and it must not be left behind as if it were an article.
			// It is removed to the TRASH (2026-07-27), never force-deleted, so an
			// operator can still recover the prose. NOTE: WordPress escalates this to
			// a permanent delete when the site sets EMPTY_TRASH_DAYS to 0 — that is
			// core's contract for "the trash is off", not a bypass of it.
			//
			// ADR WP-INPLACE-A §7 — and that removal MUST NOT apply to an UPDATE. The
			// row is the customer's pre-existing article, not something this request
			// created, so trashing it would take a live page down over a failed
			// assembly step. Nothing has been written to its body or status yet (both
			// are held to Step 8), so the article is already exactly as it was: the
			// honest response is to release the lock so the same key is re-runnable
			// and report the failure.
			if ( $is_update ) {
				delete_option( $lock_key );
				return self::error( 500, 'publish_failed', 'The article could not be updated; please retry.' );
			}
			wp_delete_post( $post_id, false );
			delete_option( $lock_key );
			return self::error( 500, 'publish_failed', 'The article could not be published; please retry.' );
		}

		// ------------------------------------------------------------------
		// Step 8 — FINALIZE (REV1-03). Assembly succeeded, so NOW: flip to the
		// final status (publish / scheduled 'future' / draft), stamp the durable
		// idempotency key + publish-id back-reference, and clear the processing
		// breadcrumb. Because the key is written LAST, a redelivery only ever
		// short-circuits on a FULLY-assembled post, and a mid-flight crash leaves
		// nothing idempotency-findable.
		//
		// On an UPDATE this is the ONE and ONLY write to the customer's article —
		// see build_update_args() for exactly which fields it may carry and why
		// every other field is deliberately absent (ADR WP-INPLACE-A §2/§3/§4).
		// ------------------------------------------------------------------
		$final_args = [ 'ID' => $post_id, 'post_status' => $post_status ];
		if ( $is_update ) {
			$final_args = array_merge( $final_args, self::build_update_args( $draft, $title, $update_body ) );
		}

		// spec-067 BL-6 (FR-009 / case P6) — scheduled publish. A FUTURE
		// draft.schedule_at on a status:'publish' message flips post_status to
		// 'future' + a future post_date so WordPress's scheduled-publish cron
		// publishes it at the requested instant. A past/invalid schedule_at (or a
		// draft) yields no override → immediate publish/draft. On an update an
		// absent schedule_at therefore leaves post_date untouched, which is the
		// "preserve the date the payload does not name" half of §4.
		$schedule_args = self::schedule_args( $draft, $post_status );
		if ( $schedule_args ) {
			$final_args = array_merge( $final_args, $schedule_args );
		}
		// ADR WP-INPLACE-A §2/§3 — wp_update_post(), scoped to this one id. It is
		// also what makes §3 true: core takes its own native revision of the
		// pre-edit row here, which is the record any later restore reads. Nothing
		// on this path writes the posts table directly, and nothing suppresses
		// revisions, so that happens by itself.
		wp_update_post( $final_args );

		update_post_meta( $post_id, self::META_IDEMPOTENCY, $idempotency_key );
		update_post_meta( $post_id, self::META_CW_PUBLISH_ID, $cw_publish_id );
		delete_post_meta( $post_id, self::META_PROCESSING );

		// Release the in-flight concurrency lock now that the post is fully
		// assembled. The durable idempotency record is the _atlio_idempotency_key
		// post meta (checked BEFORE the lock is ever claimed — via
		// find_existing_post on a create, update_already_applied on an update), so a
		// later redelivery still short-circuits without the lock.
		delete_option( $lock_key );

		// ADR WP-INPLACE-A §6 — on an update $post_id IS $target_id, so the returned
		// post_id equals the requested wp_post_id, as the contract requires.
		return self::success( $post_id, $skip_reason );
	}

	/**
	 * The target post id an in-place update is asking for (ADR WP-INPLACE-A).
	 *
	 * Returns 0 when `draft.wp_post_id` is absent or JSON `null` — both mean "no
	 * target", i.e. the historical CREATE path, matching how every other optional
	 * field in this envelope is read. A PRESENT, non-null value is never treated
	 * as absent: validate() has already rejected anything that is not a positive
	 * integer with a 422, so a garbled target can never silently become a create.
	 *
	 * @param array $draft The draft envelope.
	 * @return int Target post id, or 0 when this is a create.
	 */
	private static function requested_target_id( array $draft ): int {
		// isset() is false for null, which is exactly the "absent" reading above.
		if ( ! isset( $draft['wp_post_id'] ) ) {
			return 0;
		}
		return absint( $draft['wp_post_id'] );
	}

	/**
	 * Resolve and authorise the target of an in-place update (ADR WP-INPLACE-A §1).
	 *
	 * Returns null when the target is usable, otherwise a {code,message} descriptor
	 * the caller turns into a 422. EVERY failure here happens before anything is
	 * written, and NONE of them may fall back to creating a post: a fallback is the
	 * duplicate-post bug this whole change exists to stop, and putting it inside
	 * the plugin would simply move it.
	 *
	 * The post_type comparison is against the RAW `draft.post_type` the caller
	 * declared, not the create path's coerced safe_post_type() value — the contract
	 * is "its post_type does not match draft.post_type", and coercing first would
	 * let a payload declaring `attachment` match a real `post`. The declared type
	 * must ALSO be one safe_post_type() would accept, so this endpoint can never be
	 * pointed at an attachment, a revision, or an unregistered/non-public type.
	 *
	 * @param int   $wp_post_id The requested target.
	 * @param array $draft      The draft envelope.
	 * @return array{code:string,message:string}|null
	 */
	private static function resolve_update_target( int $wp_post_id, array $draft ): ?array {
		$post = get_post( $wp_post_id );
		if ( ! $post ) {
			return [
				'code'    => 'wp_post_id_not_found',
				'message' => 'The post named for update does not exist on this site.',
			];
		}

		if ( 'trash' === (string) $post->post_status ) {
			// A trashed post is on its way out. Editing it would silently resurrect
			// content the site owner deleted, and publishing it would put a page they
			// removed back on the internet.
			return [
				'code'    => 'wp_post_id_trashed',
				'message' => 'The post named for update is in the trash.',
			];
		}

		$declared = sanitize_key( (string) ( $draft['post_type'] ?? 'post' ) );
		if ( '' === $declared
			|| $declared !== (string) $post->post_type
			|| $declared !== self::safe_post_type( $declared ) ) {
			return [
				'code'    => 'wp_post_id_type_mismatch',
				'message' => 'The post named for update is not of the requested post type.',
			];
		}

		return null;
	}

	/**
	 * Has this exact update already been applied to this exact post?
	 * (ADR WP-INPLACE-A §5.)
	 *
	 * Deliberately reads the TARGET's own _atlio_idempotency_key rather than
	 * running find_existing_post()'s site-wide lookup. The site-wide form answers
	 * "some post carries this key", which on an update is the wrong question twice
	 * over: it would skip the edit the caller actually asked for, and it would
	 * return a post_id that is not the requested wp_post_id — breaking §6 and
	 * telling the worker it just updated a post it never touched.
	 *
	 * @param int    $target_id       The resolved target post.
	 * @param string $idempotency_key The message's key.
	 * @return bool True when this key has already been finalized ON THIS post.
	 */
	private static function update_already_applied( int $target_id, string $idempotency_key ): bool {
		return (string) get_post_meta( $target_id, self::META_IDEMPOTENCY, true ) === $idempotency_key;
	}

	/**
	 * The wp_update_post() fields an in-place update may carry, and ONLY those
	 * (ADR WP-INPLACE-A §2/§4).
	 *
	 * WHAT IS HERE, and why each is allowed: every one of them is NAMED by the
	 * payload, so writing it is what the caller asked for.
	 *   - post_title  — draft.title, which validate() requires to be non-empty.
	 *   - post_content — the assembled body, omitted entirely when a page-builder
	 *     guard skipped the overwrite (PART B) so the built layout survives.
	 *   - post_author — ONLY when draft.author is present AND resolves to a real
	 *     user. There is deliberately NO default_author_id() fallback here: that
	 *     fallback exists so a NEW post is never byline-less, and applying it to an
	 *     existing post would rewrite the merchant's byline to an administrator.
	 *   - post_parent — ONLY when draft.post_parent names a parent that exists.
	 * post_status and the scheduling fields are merged by the caller; post_status
	 * comes from the envelope's REQUIRED top-level `status`, matching what the
	 * app_password adapter sends for the same operation (buildWpRestBody always
	 * sets `status`), so the two transports agree.
	 *
	 * WHAT IS DELIBERATELY ABSENT. WordPress leaves an unnamed field untouched, so
	 * absence IS the preservation mechanism: date (unless schedule_at names one),
	 * menu order, comment/ping status, password, and every term the payload does
	 * not carry all survive verbatim.
	 *
	 * post_name is absent even when draft.slug IS present, which is the one place
	 * this diverges from the create path. spec-213 FR-010 is unconditional — a
	 * republish must never change the live URL — and the ADR calls slug/permalink
	 * out "above all". A published post's permalink is merchant-owned: rewriting it
	 * because a regenerated title produced a different slug would 404 every inbound
	 * link and every share of that article. A create has no live URL to protect,
	 * which is why it still honours the slug.
	 *
	 * @param array       $draft       The draft envelope.
	 * @param string      $title       The (validated, non-empty) draft title.
	 * @param string|null $update_body The assembled body, or null when the
	 *                                 page-builder guard skipped the overwrite.
	 * @return array<string,mixed> wp_update_post fields to merge.
	 */
	private static function build_update_args( array $draft, string $title, ?string $update_body ): array {
		$args = [ 'post_title' => $title ];

		if ( null !== $update_body ) {
			$args['post_content'] = $update_body;
		}

		$author_id = self::resolve_author_id( $draft['author'] ?? null );
		if ( $author_id > 0 ) {
			$args['post_author'] = $author_id;
		}

		$post_parent = isset( $draft['post_parent'] ) ? absint( $draft['post_parent'] ) : 0;
		if ( $post_parent > 0 && get_post( $post_parent ) ) {
			$args['post_parent'] = $post_parent;
		}

		return $args;
	}

	/**
	 * Record a media failure on a post that ALREADY EXISTED (ADR WP-INPLACE-A §7).
	 *
	 * The create path's preserve_media_failed_draft() degrades the row it just made
	 * to a clean, flagged draft. None of that is right for an update: this row is
	 * the customer's live article, and rewriting its body (to the pre-media prose)
	 * or its status (to 'draft') would each be a destructive edit made by a FAILED
	 * request. The post therefore keeps its body, status, slug, author, date and
	 * terms exactly as they were, and gains only the generic operator breadcrumb —
	 * the same one the create path writes — so the failure is still visible.
	 *
	 * @param int    $post_id The pre-existing target post.
	 * @param string $code    The media handler's generic failure code.
	 */
	private static function flag_media_failure_on_existing_post( int $post_id, string $code ): void {
		// Generic code only — never a URL (a presigned S3 URL carries a signature).
		$safe_code = preg_replace( '/[^a-z0-9_]/i', '', $code );
		update_post_meta( $post_id, self::META_MEDIA_ERROR, '' !== (string) $safe_code ? (string) $safe_code : 'image_processing_failed' );
	}

	/**
	 * Keep a post whose IMAGES could not be processed, instead of destroying it
	 * (2026-07-27 — non-destructive failure policy).
	 *
	 * WHY. The previous behaviour was `wp_delete_post( $post_id, true )`: a hard
	 * delete that bypasses the trash. A metadata probe returning the wrong status,
	 * an expired presign, a WAF rule, a full disk — any of them destroyed a real
	 * article the user had paid to generate. Images are an ATTACHMENT to the
	 * article; failing to fetch them is not a reason to destroy the prose.
	 *
	 * WHAT SURVIVES, AND WHY IT IS SAFE.
	 *   - The post stays 'draft' — the status it was inserted as. A message asking
	 *     for 'publish' is NOT honoured on this path, so a half-assembled article
	 *     is never surfaced publicly (the T8 fail-closed property is preserved:
	 *     nothing publishable is published).
	 *   - The body is the PRE-media content with every placeholder token (and the
	 *     <img> carrying it, and a wrapper left empty by its removal) stripped, so
	 *     the draft reads as clean prose and can never render `__ATLIO_IMG_0__`
	 *     or a src-less <img> — the residual the old fail-closed design existed to
	 *     prevent. Images that DID sideload stay in the media library, attached to
	 *     this post, so nothing is orphaned.
	 *   - The failure code is stamped on the post (generic code only — T3).
	 *   - The durable idempotency key is still NOT written (it is written only at
	 *     finalization), so find_existing_post() can never return this draft as a
	 *     completed publish, and a redelivery re-attempts the publish properly.
	 *
	 * @param int    $post_id The post to preserve.
	 * @param string $content The pre-media (already kses'd) body.
	 * @param string $code    The media handler's generic failure code.
	 */
	private static function preserve_media_failed_draft( int $post_id, string $content, string $code ): void {
		$clean = self::strip_image_placeholders( $content );

		wp_update_post(
			[
				'ID'           => $post_id,
				// Explicit: never the requested 'publish'. The insert already used
				// 'draft'; restating it makes the guarantee local and readable.
				'post_status'  => 'draft',
				// Core unslashes what wp_update_post is given, so slash to round-trip
				// the body byte-for-byte (a literal backslash is otherwise eaten).
				'post_content' => wp_slash( $clean ),
			]
		);

		// Generic code only — never a URL (a presigned S3 URL carries a signature).
		$safe_code = preg_replace( '/[^a-z0-9_]/i', '', $code );
		update_post_meta( $post_id, self::META_MEDIA_ERROR, '' !== (string) $safe_code ? (string) $safe_code : 'image_processing_failed' );

		// Assembly is over: the post is no longer in flight.
		delete_post_meta( $post_id, self::META_PROCESSING );
	}

	/**
	 * Remove every un-substituted inline-image placeholder from a body.
	 *
	 * The producer (cw-publisher inline-images.ts) emits the token AS the src
	 * VALUE of an existing <img>, e.g. `<img src="__ATLIO_IMG_0__" alt="a">`, so
	 * dropping the token alone would leave a src-less <img>. This drops the whole
	 * element, then any bare residual token, then a <figure> left holding nothing
	 * but its caption.
	 *
	 * @param string $body Body that may contain `__ATLIO_IMG_<n>__` tokens.
	 * @return string Body with the placeholders (and their carriers) removed.
	 */
	private static function strip_image_placeholders( string $body ): string {
		$out = preg_replace( '/<img\b[^>]*__ATLIO_IMG_\d+__[^>]*>/i', '', $body );
		$out = is_string( $out ) ? $out : $body;

		$out = preg_replace( '/__ATLIO_IMG_\d+__/', '', $out );
		$out = is_string( $out ) ? $out : $body;

		// A <figure> whose only remaining child is a <figcaption> (or nothing) was
		// the wrapper of a dropped image — a caption with no image is noise.
		$out = preg_replace(
			'#<figure\b[^>]*>\s*(?:<figcaption\b[^>]*>.*?</figcaption>\s*)?</figure>#is',
			'',
			$out
		);

		return is_string( $out ) ? $out : $body;
	}

	/**
	 * Atomically claim the in-flight idempotency lock, with STALE-claim takeover
	 * (REV1-03). The claim value is the unix second it was taken; a fresh claim
	 * wins via add_option (atomic fail-if-exists). If the option already exists,
	 * the claim is taken over ONLY when it is older than LOCK_STALE_SECONDS — i.e.
	 * a prior attempt crashed / timed out (a fatal exceeded max_execution_time)
	 * before releasing it. Without takeover such a key would 409 forever.
	 *
	 * @param string $lock_key The option name from lock_option_key().
	 * @return bool True when the caller now owns the lock.
	 */
	private static function claim_lock( string $lock_key ): bool {
		if ( add_option( $lock_key, (string) time(), '', 'no' ) ) {
			return true;
		}
		// Existing claim — take over only if it is STALE (crashed/timed-out).
		$started = (int) get_option( $lock_key, 0 );
		if ( $started > 0 && ( time() - $started ) > self::LOCK_STALE_SECONDS ) {
			// Refresh the claim timestamp so a genuine concurrent racer that arrives
			// right after does not ALSO treat it as stale.
			update_option( $lock_key, (string) time() );
			return true;
		}
		return false;
	}

	/**
	 * REV1-08 — one-time backfill of the DEAD legacy focus-keyword meta key
	 * (LEGACY_FOCUS_KW) onto the canonical AtlioSEO_SEO_Host::ATLIO_FOCUS_KW so
	 * posts published before the fix keep their focus keyword on the key every
	 * live surface (sidebar / meta box / bulk editor / posts-list) reads. Guarded
	 * by an option flag so it runs at most once. Cheap no-op after the first run.
	 *
	 * @return void
	 */
	public static function migrate_legacy_focus_keyword(): void {
		// SECURITY (spec-011 D3) — this runs on `admin_init`, which fires for EVERY
		// logged-in user on every wp-admin request (and on admin-ajax.php), down to
		// a Subscriber loading profile.php. Ungated, an unprivileged visitor
		// triggered a `post_type=any, post_status=any, numberposts=-1` scan plus a
		// site-wide meta backfill.
		//
		// The capability check MUST precede the option-flag read: checking it after
		// would let an unprivileged load CONSUME the one-time flag, silently
		// skipping the migration for everyone. Gated first, the migration still runs
		// exactly once — on the first administrator page load.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( '' !== (string) get_option( self::OPT_FOCUS_KW_MIGRATED, '' ) ) {
			return;
		}
		$ids = get_posts(
			[
				'post_type'   => 'any',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => self::LEGACY_FOCUS_KW,
			]
		);
		foreach ( (array) $ids as $id ) {
			self::migrate_post_focus_keyword( (int) $id );
		}
		update_option( self::OPT_FOCUS_KW_MIGRATED, '1' );
	}

	/**
	 * Migrate ONE post's focus keyword from the dead LEGACY_FOCUS_KW to the
	 * canonical key (REV1-08 read-fallback unit). Copies the legacy value onto the
	 * canonical key ONLY when the canonical key is empty (never clobber a newer
	 * value), then removes the legacy key. Returns true when a legacy value was
	 * found (and thus handled).
	 *
	 * @param int $post_id Post to migrate.
	 * @return bool True when the post carried a legacy focus keyword.
	 */
	public static function migrate_post_focus_keyword( int $post_id ): bool {
		$legacy = (string) get_post_meta( $post_id, self::LEGACY_FOCUS_KW, true );
		if ( '' === $legacy ) {
			return false;
		}
		$canonical = (string) get_post_meta( $post_id, AtlioSEO_SEO_Host::ATLIO_FOCUS_KW, true );
		if ( '' === $canonical ) {
			update_post_meta( $post_id, AtlioSEO_SEO_Host::ATLIO_FOCUS_KW, $legacy );
		}
		delete_post_meta( $post_id, self::LEGACY_FOCUS_KW );
		return true;
	}

	/**
	 * Persist the Atlio content language/direction and, when Polylang or WPML is
	 * active, set the post language. Best-effort + fail-safe: any missing field,
	 * unknown language, or absent multilingual plugin degrades to a no-op (the
	 * language META is still written so a theme can read it). The post body
	 * already carries a `dir="rtl"` wrapper from the generator, so RTL rendering
	 * does not depend on this.
	 *
	 * @param int                  $post_id Freshly-created post id.
	 * @param array<string,mixed>  $draft   The decoded draft envelope.
	 */
	private static function set_content_locale( int $post_id, array $draft ): void {
		// BCP-47 → primary subtag, lower-cased (e.g. 'ar-SA' → 'ar'). Empty/unknown
		// values are dropped so we never store or tag a bogus language.
		$raw_lang = isset( $draft['lang'] ) ? strtolower( trim( (string) $draft['lang'] ) ) : '';
		$lang     = preg_match( '/^[a-z]{2,3}/', $raw_lang, $m ) ? $m[0] : '';

		$raw_dir = isset( $draft['dir'] ) ? strtolower( trim( (string) $draft['dir'] ) ) : '';
		$dir     = in_array( $raw_dir, [ 'ltr', 'rtl' ], true ) ? $raw_dir : '';

		if ( '' === $lang && '' === $dir ) {
			return; // English / ungated article — nothing to tag.
		}

		if ( '' !== $lang ) {
			update_post_meta( $post_id, self::META_CONTENT_LANGUAGE, $lang );
		}
		if ( '' !== $dir ) {
			update_post_meta( $post_id, self::META_CONTENT_DIRECTION, $dir );
		}

		if ( '' === $lang ) {
			return; // direction stored; no language to hand to a multilingual plugin.
		}

		// Polylang: pll_set_post_language( post_id, slug ). Only tag when the
		// language is actually configured on the site, else Polylang drops the
		// assignment (and could orphan the post from the language filter).
		if ( function_exists( 'pll_set_post_language' ) ) {
			$configured = function_exists( 'pll_languages_list' )
				? (array) pll_languages_list()
				: [];
			if ( empty( $configured ) || in_array( $lang, $configured, true ) ) {
				pll_set_post_language( $post_id, $lang );
			}
			return;
		}

		// WPML: set the language details via its API action. Guarded by the
		// constant so this is a no-op when WPML is not installed.
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			do_action(
				'wpml_set_element_language_details',
				[
					'element_id'    => $post_id,
					'element_type'  => 'post_' . get_post_type( $post_id ),
					'language_code' => $lang,
				]
			);
		}
	}

	/**
	 * Resolve a byline value to a WP user id. Accepts a numeric id, a
	 * login/email/slug, or (atlio-seo B513, 0.13.0) the user's display name.
	 * Returns 0 when unresolvable or ambiguous (caller falls back to a real
	 * default user — the best-effort path).
	 *
	 * @param mixed $author Raw `draft.author` value.
	 * @return int
	 */
	private static function resolve_author_id( $author ): int {
		$resolved = self::resolve_author( $author );
		return 'ok' === $resolved['status'] ? $resolved['id'] : 0;
	}

	/**
	 * atlio-seo B513 — resolve a byline and say WHY it did not resolve, so a
	 * chosen author (`draft.author_must_match`) can be refused instead of being
	 * silently replaced by the site's admin.
	 *
	 * Order: numeric id → login → email → slug (each unique in WordPress) →
	 * display name (exact, case-insensitive; NOT unique, so two matches are
	 * 'ambiguous' and resolve to nobody).
	 *
	 * @param mixed $author Raw `draft.author` value.
	 * @return array{status:string,id:int} status: ok | none | not_found | ambiguous.
	 */
	public static function resolve_author( $author ): array {
		if ( is_int( $author ) || ( is_string( $author ) && ctype_digit( $author ) ) ) {
			$id   = absint( $author );
			$user = $id > 0 ? get_user_by( 'id', $id ) : false;
			return $user ? [ 'status' => 'ok', 'id' => (int) $user->ID ] : [ 'status' => 'not_found', 'id' => 0 ];
		}
		if ( ! is_string( $author ) || '' === trim( $author ) ) {
			return [ 'status' => 'none', 'id' => 0 ];
		}
		$needle = trim( $author );
		foreach ( [ 'login', 'email', 'slug' ] as $by ) {
			$user = get_user_by( $by, $needle );
			if ( $user ) {
				return [ 'status' => 'ok', 'id' => (int) $user->ID ];
			}
		}
		// A display name is free text and NOT unique. WP_User_Query treats a
		// search with no leading/trailing '*' as an exact column match; the
		// PHP filter re-checks it case-insensitively and catches a second match.
		$candidates = get_users(
			[
				'search'         => $needle,
				'search_columns' => [ 'display_name' ],
				'number'         => 3,
				'fields'         => [ 'ID', 'display_name' ],
			]
		);
		$ids = [];
		foreach ( (array) $candidates as $c ) {
			$name = is_object( $c ) && isset( $c->display_name ) ? trim( (string) $c->display_name ) : '';
			if ( '' !== $name && 0 === strcasecmp( $name, $needle ) ) {
				$ids[ (int) $c->ID ] = true;
			}
		}
		if ( 1 === count( $ids ) ) {
			return [ 'status' => 'ok', 'id' => (int) array_key_first( $ids ) ];
		}
		return count( $ids ) > 1 ? [ 'status' => 'ambiguous', 'id' => 0 ] : [ 'status' => 'not_found', 'id' => 0 ];
	}

	/**
	 * A guaranteed-valid fallback post author, so a published post is never
	 * created with post_author=0 (byline-less, broken author archive).
	 * Resolution order: the configured atlio_seo_default_author_id (if it maps
	 * to a real user) → the lowest-id administrator → the lowest-id user.
	 * Returns 0 only on a userless site (in which case the caller leaves the
	 * post at the request default — nothing better is available).
	 *
	 * @return int
	 */
	private static function default_author_id(): int {
		$configured = (int) get_option( 'atlio_seo_default_author_id', 0 );
		if ( $configured > 0 && get_user_by( 'id', $configured ) ) {
			return $configured;
		}
		$admins = get_users(
			[
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			]
		);
		if ( ! empty( $admins ) ) {
			return (int) $admins[0];
		}
		$any = get_users(
			[
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			]
		);
		return ! empty( $any ) ? (int) $any[0] : 0;
	}

	/**
	 * Resolve scheduling args from a FUTURE draft.schedule_at (spec-067 BL-6).
	 *
	 * Returns wp_insert_post overrides (post_status='future' + post_date /
	 * post_date_gmt) ONLY when:
	 *   - the resolved post_status is 'publish' (a draft is never scheduled), AND
	 *   - schedule_at parses to an instant strictly in the future.
	 * Otherwise returns [] (publish/save immediately). schedule_at arrives as an
	 * ISO-8601 UTC datetime string from the wp-publisher worker; strtotime()
	 * handles the trailing 'Z' / offset. post_date_gmt is the canonical UTC
	 * value; post_date is its site-local equivalent (WordPress stores both).
	 *
	 * @param array  $draft       The draft envelope.
	 * @param string $post_status The already-resolved 'publish'|'draft'.
	 * @return array<string,string|bool> wp_insert_post overrides, or [].
	 */
	private static function schedule_args( array $draft, string $post_status ): array {
		if ( 'publish' !== $post_status ) {
			return [];
		}
		$raw = isset( $draft['schedule_at'] ) ? trim( (string) $draft['schedule_at'] ) : '';
		if ( '' === $raw ) {
			return [];
		}
		$ts = strtotime( $raw );
		// Past or unparseable → publish now (never leave a post stuck in 'future').
		if ( false === $ts || $ts <= time() ) {
			return [];
		}
		$gmt = gmdate( 'Y-m-d H:i:s', $ts );
		return [
			'post_status'   => 'future',
			'post_date'     => get_date_from_gmt( $gmt ),
			'post_date_gmt' => $gmt,
			// Core clears undated draft dates unless this update explicitly edits them.
			'edit_date'     => true,
		];
	}

	/**
	 * Apply category + tag NAMES (creating terms when missing) to the post.
	 * Categories are hierarchical (need ids); tags are flat (names accepted).
	 * Only runs for post types that register the taxonomy.
	 *
	 * @param int   $post_id The created post.
	 * @param array $draft   The draft envelope.
	 * @return void
	 */
	private static function apply_taxonomies( int $post_id, array $draft ): void {
		$post_type = get_post_type( $post_id );

		if ( ! empty( $draft['categories'] ) && is_array( $draft['categories'] )
			&& is_object_in_taxonomy( $post_type, 'category' ) ) {
			$cat_ids = [];
			foreach ( $draft['categories'] as $name ) {
				$clean = sanitize_text_field( (string) $name );
				if ( '' === $clean ) {
					continue;
				}
				$existing = term_exists( $clean, 'category' );
				if ( $existing && isset( $existing['term_id'] ) ) {
					$cat_ids[] = (int) $existing['term_id'];
				} else {
					$created = wp_insert_term( $clean, 'category' );
					if ( ! is_wp_error( $created ) && isset( $created['term_id'] ) ) {
						$cat_ids[] = (int) $created['term_id'];
					}
				}
			}
			if ( $cat_ids ) {
				wp_set_post_terms( $post_id, $cat_ids, 'category', false );
			}
		}

		if ( ! empty( $draft['tags'] ) && is_array( $draft['tags'] )
			&& is_object_in_taxonomy( $post_type, 'post_tag' ) ) {
			$tag_names = array_values( array_filter( array_map(
				static function ( $t ) {
					return sanitize_text_field( (string) $t );
				},
				$draft['tags']
			) ) );
			if ( $tag_names ) {
				// Non-hierarchical: wp_set_post_terms accepts names and creates them.
				wp_set_post_terms( $post_id, $tag_names, 'post_tag', false );
			}
		}
	}

	/**
	 * Validate the decoded body against the contract. Returns null when valid,
	 * otherwise a {code,message} descriptor.
	 *
	 * @param array $data Decoded body.
	 * @return array{code:string,message:string}|null
	 */
	private static function validate( array $data ): ?array {
		// REQUIRED, security/idempotency-load-bearing fields. REV1-09 (part 1):
		// require is_scalar BEFORE the (string) cast — a JSON array/object casts to
		// the literal 'Array' (with a PHP warning) and would otherwise PASS the
		// non-empty check, so every array-keyed publish would collide on the
		// idempotency_key 'Array'. Reject non-scalar values outright.
		foreach ( [ 'connection_id', 'workspace_id', 'idempotency_key' ] as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_scalar( $data[ $key ] ) || '' === (string) $data[ $key ] ) {
				return [ 'code' => 'missing_field', 'message' => 'A required field is missing.' ];
			}
		}

		// M-1 (review MED): cw_draft_id / cw_publish_id are OPTIONAL back-references
		// (article_publishes/draft ids stored as post meta for traceability — NOT
		// security-load-bearing, and marked optional in the contract). Accept them
		// absent/empty; when PRESENT, they must still be scalar strings (never an
		// array/object injected into meta).
		foreach ( [ 'cw_draft_id', 'cw_publish_id' ] as $key ) {
			if ( isset( $data[ $key ] ) && ! is_scalar( $data[ $key ] ) ) {
				return [ 'code' => 'invalid_field', 'message' => 'A field has an invalid type.' ];
			}
		}

		$raw_status = $data['status'] ?? '';
		if ( ! is_scalar( $raw_status ) ) {
			return [ 'code' => 'invalid_status', 'message' => 'status must be draft or publish.' ];
		}
		$status = (string) $raw_status;
		if ( 'draft' !== $status && 'publish' !== $status ) {
			return [ 'code' => 'invalid_status', 'message' => 'status must be draft or publish.' ];
		}

		if ( ! isset( $data['draft'] ) || ! is_array( $data['draft'] ) ) {
			return [ 'code' => 'missing_draft', 'message' => 'draft block is missing.' ];
		}

		$draft = $data['draft'];
		if ( ! isset( $draft['title'] ) || '' === trim( (string) $draft['title'] ) ) {
			return [ 'code' => 'missing_title', 'message' => 'draft.title is required.' ];
		}
		if ( ! isset( $draft['content'] ) || ! is_string( $draft['content'] ) ) {
			return [ 'code' => 'missing_content', 'message' => 'draft.content is required.' ];
		}

		// draft.wp_post_id (ADR WP-INPLACE-A) — OPTIONAL positive integer naming an
		// EXISTING post to edit in place. Shape is checked HERE, before any write.
		// Absent or JSON null means "create", exactly as before. A PRESENT value
		// that is not a positive integer is a 422 and never a create: the caller
		// declared an intent to edit a specific post, so silently publishing a NEW
		// one instead is the duplicate-post bug this field exists to eliminate.
		// Whether the id RESOLVES is a separate, equally terminal 422 decided by
		// resolve_update_target() once the target can be loaded.
		if ( isset( $draft['wp_post_id'] ) ) {
			$raw       = $draft['wp_post_id'];
			$is_intish = is_int( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) );
			if ( ! $is_intish || (int) $raw <= 0 ) {
				// The message deliberately omits the dotted `draft.` prefix its
				// siblings use. `draft.wp_post_id` truncates at the underscore, so the
				// domain-shaped-literal sweep in ExternalServicesDisclosureTest reads
				// `draft.wp` as an undisclosed remote host and fails the compliance
				// gate. Widening that guard's exclusion set to accommodate a message
				// string is the wrong direction; the field name alone is unambiguous.
				return [
					'code'    => 'invalid_wp_post_id',
					'message' => 'wp_post_id must be a positive integer.',
				];
			}
		}

		// draft.schema (spec-003, contract CQ-10 §2) — OPTIONAL. Shape-validated
		// HERE, before any post is created, so a malformed payload is an honest
		// 422 instead of the 500 the Phase-7 catch-all would produce (ADR-003-F).
		// Absent ⇒ nothing changes for the existing publish path.
		if ( isset( $draft['schema'] ) && class_exists( 'AtlioSEO_Schema_Graph' ) ) {
			$schema_check = AtlioSEO_Schema_Graph::validate( $draft['schema'] );
			if ( ! $schema_check['ok'] ) {
				return [
					'code'    => 'invalid_schema',
					'message' => 'draft.schema is invalid: ' . $schema_check['message'],
				];
			}
		}

		return null;
	}

	/**
	 * meta_query for an existing post carrying this idempotency key.
	 *
	 * @param string $idempotency_key Raw key.
	 * @return int Existing post id, or 0 when none.
	 */
	private static function find_existing_post( string $idempotency_key ): int {
		$ids = get_posts(
			[
				'post_type'   => 'any',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_key'    => self::META_IDEMPOTENCY,
				'meta_value'  => $idempotency_key,
			]
		);
		return ! empty( $ids ) ? (int) $ids[0] : 0;
	}

	/**
	 * Constrain the wire post_type to a SAFE, publishable type (REV1-09 part 2).
	 * A bare sanitize_key() slug accepted anything — including 'attachment',
	 * 'revision', 'wp_template', or an unregistered type — which would create a
	 * post of a type WordPress never renders as an article (or corrupt the media/
	 * revision tables). Whitelist to the core content types plus any REGISTERED
	 * PUBLIC custom post type; anything else falls back to 'post'.
	 *
	 * @param string $post_type Raw wire value.
	 * @return string A safe, registered public post type ('post' fallback).
	 */
	private static function safe_post_type( string $post_type ): string {
		$clean = sanitize_key( $post_type );
		if ( '' === $clean ) {
			return 'post';
		}

		// Always-safe core content types.
		$allowed = [ 'post', 'page' ];

		// Extend with registered PUBLIC custom post types when WordPress is loaded
		// (get_post_types is undefined in the Docker-free unit tier — the core
		// whitelist above is the safe floor there). Explicitly exclude the built-in
		// public-but-not-article types ('attachment' is public in WP core).
		if ( function_exists( 'get_post_types' ) ) {
			$public = get_post_types( [ 'public' => true ], 'names' );
			if ( is_array( $public ) ) {
				$allowed = array_merge( $allowed, array_values( $public ) );
			}
		}
		$deny    = [ 'attachment', 'revision', 'nav_menu_item' ];
		$allowed = array_values( array_diff( array_unique( $allowed ), $deny ) );

		return in_array( $clean, $allowed, true ) ? $clean : 'post';
	}

	/**
	 * Write SEO meta. Sanitizes every field (short fields strip tags + markdown;
	 * the description also strips markdown, caps at ~160, and is plain text —
	 * never raw HTML/markdown, T4). When a supported host SEO plugin is active,
	 * writes to ITS keys. When NONE is active, FALLS BACK to the plugin's own
	 * `_atlio_seo_*` keys (read by class-frontend-output.php) so draft.seo is
	 * rendered rather than silently dropped.
	 *
	 * @param int   $post_id Target post.
	 * @param array $seo     The draft.seo block.
	 */
	private static function write_seo_meta( int $post_id, array $seo ): void {
		$active = AtlioSEO_SEO_Host::detect();

		$title       = self::sanitize_short( (string) ( $seo['title'] ?? '' ) );
		$description = self::sanitize_description( (string) ( $seo['description'] ?? '' ), self::SEO_META_DESC_MAX );
		$og_title    = self::sanitize_short( (string) ( $seo['og_title'] ?? '' ) );
		$og_desc     = self::sanitize_description( (string) ( $seo['og_description'] ?? '' ) );
		$focus_kw    = self::sanitize_short( (string) ( $seo['focus_kw'] ?? '' ) );

		// REV1-04: route EVERY field — including the SEO title, which the old
		// host-active branch silently dropped — through the shared host writer.
		// AtlioSEO_SEO_Host::write() writes the active plugin's key AND the
		// `_atlio_seo_*` mirror in one call (or, when the host doesn't store a field
		// like the AIOSEO focus keyword, the mirror alone), so the value stays
		// consistent with the meta box / bulk editor / rollback / undo instead of
		// only reaching a host key with no mirror. Only non-empty values are written
		// (write() treats '' as a DELETE — we don't want to clear on an absent field).
		$fields = [
			'title'          => $title,
			'description'    => $description,
			'og_title'       => $og_title,
			'og_description' => $og_desc,
			'focus_keyword'  => $focus_kw,
		];
		foreach ( $fields as $field => $value ) {
			if ( '' !== $value ) {
				AtlioSEO_SEO_Host::write( $post_id, $active, $field, $value );
			}
		}
	}

	/**
	 * Sanitize a short SEO field (title/og_title/focus_kw): strip markdown + tags,
	 * collapse whitespace, cap length. sanitize_text_field already strips tags.
	 */
	private static function sanitize_short( string $value ): string {
		$clean = self::strip_markdown( $value );
		$clean = sanitize_text_field( $clean );
		return mb_substr( $clean, 0, self::SEO_SHORT_MAX );
	}

	/**
	 * Sanitize a description field: strip ALL tags, strip markdown syntax, collapse
	 * whitespace, then cap length. Guarantees a PLAIN-TEXT value (no HTML, no
	 * markdown) so the rendered `<meta name="description">` is never raw markup
	 * even if the wire value arrives un-normalised (T4 / CW content-quality).
	 *
	 * @param int $max Maximum length (defaults to the longer social cap; the search
	 *                 meta description passes SEO_META_DESC_MAX for the ~160 cap).
	 */
	private static function sanitize_description( string $value, int $max = self::SEO_DESC_MAX ): string {
		$clean = wp_strip_all_tags( $value );
		$clean = self::strip_markdown( $clean );
		$clean = trim( preg_replace( '/\s+/', ' ', $clean ) );
		return mb_substr( $clean, 0, $max );
	}

	/**
	 * Defensively strip common Markdown syntax to plain text. The platform is
	 * fixed to send plain text, but the plugin must never render raw markdown if
	 * it arrives anyway. Handles: images/links (keeping the label), emphasis
	 * (**bold**, *italic*, boundary-safe _italic_, ~~strike~~), inline `code`, and
	 * line-leading block markers (headings, blockquotes, list bullets). Single
	 * underscores inside identifiers (snake_case) are preserved.
	 */
	private static function strip_markdown( string $value ): string {
		$s = (string) $value;

		// Citation markers: `[Source: url]`, `[Sources: …]`, `[Citation(s): …]`.
		// REMOVED here rather than linkified, unlike the article BODY (which
		// renders them as real anchors via AtlioSEO_Block_Converter). A meta
		// description / SEO title is a PLAIN-TEXT field — it cannot carry a link,
		// so a marker left in place renders as literal junk inside
		// `<meta name="description">` and in the search snippet. Mirrors the
		// platform's stripCitationMarkers() vocabulary exactly.
		//
		// Found by the 5× host matrix (spec 001, FR-012): before this, a citation
		// token in draft.seo.description survived into EVERY host's description
		// key — Yoast, Rank Math, AIOSEO, SEOPress and the no-host fallback alike.
		$s = preg_replace( '/\[[ \t]*(?:sources?|citations?)[ \t]*:[^\]]*\]/i', '', $s );

		// Images then links: ![alt](url) → alt, [text](url) → text.
		$s = preg_replace( '/!\[([^\]]*)\]\([^)]*\)/', '$1', $s );
		$s = preg_replace( '/\[([^\]]*)\]\([^)]*\)/', '$1', $s );

		// Emphasis — strongest markers first so inner ones don't partially match.
		$s = preg_replace( '/(\*\*\*|___)(.+?)\1/s', '$2', $s ); // ***bold italic***
		$s = preg_replace( '/(\*\*|__)(.+?)\1/s', '$2', $s );    // **bold** / __bold__
		$s = preg_replace( '/\*(.+?)\*/s', '$1', $s );           // *italic*
		// _italic_ only at word boundaries (never touch snake_case).
		$s = preg_replace( '/(?<![\w])_(?!_)(.+?)_(?![\w])/s', '$1', $s );
		$s = preg_replace( '/~~(.+?)~~/s', '$1', $s );           // ~~strike~~

		// Inline code `code` → code (also handles ``code``).
		$s = preg_replace( '/`+([^`]*)`+/', '$1', $s );

		// Line-leading block markers.
		$s = preg_replace( '/^[ \t]*#{1,6}[ \t]+/m', '', $s );          // # heading
		$s = preg_replace( '/^[ \t]*>[ \t]?/m', '', $s );              // > quote
		$s = preg_replace( '/^[ \t]*(?:[-*+]|\d+\.)[ \t]+/m', '', $s ); // - / 1. list

		return null === $s ? (string) $value : $s;
	}

	/**
	 * Build the success response: { ok:true, post_id, url, post_status } 200.
	 * When a page-builder guard skipped the in-place content overwrite (PART B),
	 * the generic reason is surfaced as `content_overwrite_skipped` + `reason`.
	 *
	 * @param int    $post_id     The (new or existing) post id.
	 * @param string $skip_reason Non-empty when a builder guard skipped the overwrite.
	 * @return WP_REST_Response
	 */
	private static function success( int $post_id, string $skip_reason = '' ): WP_REST_Response {
		$post   = get_post( $post_id );
		$status = $post ? (string) $post->post_status : 'draft';
		$url    = (string) ( get_permalink( $post_id ) ?: '' );

		$payload = [
			'ok'          => true,
			'post_id'     => (int) $post_id,
			'url'         => $url,
			'post_status' => $status,
		];
		if ( '' !== $skip_reason ) {
			$payload['content_overwrite_skipped'] = true;
			$payload['reason']                    = $skip_reason;
		}

		return rest_ensure_response( $payload );
	}

	/**
	 * Build an error response. The `message` is ALWAYS generic — it must never
	 * include the raw body, signature, timestamp, or any image URL (T3).
	 *
	 * @param int    $status  HTTP status.
	 * @param string $code    Machine-readable error code.
	 * @param string $message Generic human message.
	 * @param array  $extra   Extra NON-SENSITIVE fields to merge (e.g. the post_id
	 *                        of a draft preserved after an image failure). Never
	 *                        pass anything derived from the request body, an image
	 *                        URL, the signature, or the timestamp (T3).
	 * @return WP_REST_Response
	 */
	private static function error( int $status, string $code, string $message, array $extra = [] ): WP_REST_Response {
		$res = rest_ensure_response(
			array_merge(
				[
					'ok'      => false,
					'error'   => $code,
					'message' => $message,
				],
				$extra
			)
		);
		$res->set_status( $status );
		return $res;
	}
}
