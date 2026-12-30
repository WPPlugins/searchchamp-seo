<?php
/**
 * Fix History table manager for Atlio SEO.
 *
 * Manages the {prefix}atlio_seo_fix_history custom DB table — schema
 * creation, insert, paginated reads, row count, and periodic pruning.
 * Also provides a simple WP admin page for browsing history.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Fix_History {

	/**
	 * Schema version for the fix-history table. Bump whenever the CREATE TABLE
	 * changes so maybe_upgrade() re-runs dbDelta() (which ALTERs existing installs)
	 * on the next request after a plugin update. '2' added the value_before column
	 * (local reversible undo of a meta fix). '3' added post_id (undo resolves the
	 * target post from the stored id, since url_to_postid() returns 0 in the
	 * admin-ajax web context where rewrite rules aren't primed). '4' added the
	 * 'reverted' status to the ENUM — a terminal state undo_fix() flips the row to
	 * so the SAME applied fix cannot be undone twice (REV1-06).
	 */
	const DB_VERSION = '4';

	/** Option that records the installed fix-history schema version. */
	const DB_VERSION_OPTION = 'atlio_seo_fix_history_db_version';

	/**
	 * Create (or upgrade) the fix-history table via dbDelta().
	 *
	 * Safe to call on every activation / upgrade — dbDelta() is idempotent and
	 * ALTERs an existing table to add any new column (e.g. value_before).
	 */
	public static function create_table(): void {
		global $wpdb;

		$table   = $wpdb->prefix . 'atlio_seo_fix_history';
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  fix_id VARCHAR(128) NOT NULL DEFAULT '',
  connection_id VARCHAR(36) NOT NULL DEFAULT '',
  page_url VARCHAR(2083) NOT NULL DEFAULT '',
  post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  issue_type VARCHAR(64) NOT NULL DEFAULT '',
  value_applied TEXT,
  value_before TEXT,
  status ENUM('applied','failed','unsupported','reverted') NOT NULL DEFAULT 'applied',
  reason TEXT,
  PRIMARY KEY (id),
  KEY idx_received_at (received_at),
  KEY idx_fix_id (fix_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Run create_table() (which dbDelta-ALTERs the table) once whenever the stored
	 * schema version is behind the current DB_VERSION. Cheap on the hot path — a
	 * single get_option() compare — so it is safe to fire on every request; the
	 * dbDelta only runs the one time after a plugin update bumps the version.
	 *
	 * Hooked on `init` (NOT gated on is_admin) so the value_before column exists
	 * before the /atlio/v1/seo-meta REST receiver next writes a fix row.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
			return;
		}
		self::create_table();
	}

	/**
	 * Insert one fix record into the history table.
	 *
	 * `received_at` is intentionally omitted — MySQL DEFAULT CURRENT_TIMESTAMP
	 * handles it so the server clock is always the authority.
	 *
	 * @param array $data {
	 *     @type string      $fix_id        UUID of the fix (up to 36 chars).
	 *     @type string      $connection_id UUID of the WP connection (up to 36 chars).
	 *     @type string      $page_url      Full URL of the fixed page.
	 *     @type int         $post_id       WP post ID of the fixed page (stored so undo
	 *                                       resolves the target directly, not via
	 *                                       url_to_postid() which 0s in admin-ajax).
	 *     @type string      $issue_type    Short slug describing the issue (up to 64 chars).
	 *     @type string|null $value_applied The value that was applied (HTML allowed).
	 *     @type string|null $value_before  The value the field held BEFORE the fix, captured
	 *                                       at apply time so the fix can be reversed LOCALLY.
	 *     @type string      $status        'applied', 'failed', or 'unsupported'.
	 *     @type string|null $reason        Human-readable reason / error message.
	 * }
	 */
	public static function log_fix( array $data ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'atlio_seo_fix_history';

		$wpdb->insert(
			$table,
			[
				'fix_id'        => sanitize_text_field( $data['fix_id']        ?? '' ),
				'connection_id' => sanitize_text_field( $data['connection_id'] ?? '' ),
				'page_url'      => esc_url_raw(         $data['page_url']      ?? '' ),
				'post_id'       => isset( $data['post_id'] ) ? (int) $data['post_id'] : 0,
				'issue_type'    => sanitize_text_field( $data['issue_type']    ?? '' ),
				'value_applied' => isset( $data['value_applied'] ) ? wp_kses_post( $data['value_applied'] ) : null,
				'value_before'  => isset( $data['value_before'] ) ? wp_kses_post( $data['value_before'] ) : null,
				'status'        => sanitize_text_field( $data['status']        ?? 'applied' ),
				'reason'        => isset( $data['reason'] ) ? sanitize_text_field( $data['reason'] ) : null,
			],
			[ '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ]
		);
	}

	/**
	 * issue_type used by pushed JSON-LD @graph writes (spec-003). Mirrors
	 * AtlioSEO_Schema_Graph::ISSUE_TYPE as a literal so this class stays loadable
	 * without the graph class; a unit test pins the two together.
	 */
	const ISSUE_TYPE_SCHEMA_GRAPH = 'schema_graph';

	/**
	 * Fix-history issue_type (== the applier field slug) → shared host field slug.
	 * Mirrors AtlioSEO_Fix_Applier::FIELD_SLUGS so an applied meta fix can be
	 * reversed host-aware through AtlioSEO_SEO_Host::write(). Only these issue
	 * types are locally undoable; anything else (e.g. 'rollback', 'undo') is not.
	 * `schema_graph` is undoable too, but via the postmeta backup — see
	 * plan_restore() / undo_schema_graph().
	 *
	 * @var array<string,string>
	 */
	private const ISSUE_FIELD_SLUGS = [
		'meta_title'       => 'title',
		'meta_description' => 'description',
		'canonical_url'    => 'canonical',
		'og_title'         => 'og_title',
		'og_description'   => 'og_description',
		'og_image'         => 'og_image',
	];

	/**
	 * Pure: decide how to reverse one applied meta fix. Maps the row's issue_type
	 * to the shared host field slug, and chooses WRITE (restore a captured prior
	 * value) vs CLEAR (the field was empty before the fix, so undo removes it).
	 * Returns null when the issue_type is not a locally-undoable meta fix.
	 *
	 * @param string      $issue_type   The fix-history row's issue_type.
	 * @param string|null $value_before The captured pre-fix value ('' / null ⇒ clear).
	 * @return array{slug:string,action:string,value:string}|null
	 */
	public static function plan_restore( string $issue_type, ?string $value_before ): ?array {
		// Pushed JSON-LD @graph writes (spec-003) are undoable, but NOT from
		// value_before: the graph bytes deliberately never enter this table
		// (log_fix() runs values through wp_kses_post(), which would strip a
		// `</script>` inside a node value and restore corrupted JSON — ADR-003-B).
		// The verbatim prior document lives in postmeta, so the plan says
		// "restore from backup" and undo_fix() delegates to the graph class.
		if ( self::ISSUE_TYPE_SCHEMA_GRAPH === $issue_type ) {
			return [
				'slug'   => self::ISSUE_TYPE_SCHEMA_GRAPH,
				'action' => 'restore_from_backup',
				'value'  => '',
			];
		}

		$slug = self::ISSUE_FIELD_SLUGS[ $issue_type ] ?? '';
		if ( '' === $slug ) {
			return null;
		}
		$value = (string) ( $value_before ?? '' );
		return [
			'slug'   => $slug,
			'action' => '' === $value ? 'clear' : 'write',
			'value'  => $value,
		];
	}

	/**
	 * Reverse an applied meta fix LOCALLY: restore the value the field held before
	 * the fix (or clear it when the field was empty before), writing host-aware via
	 * AtlioSEO_SEO_Host::write() so the revert takes effect on the rendered page —
	 * exactly like a forward fix, and the OPPOSITE of the platform publish-rollback
	 * route (which validates a wp_publish_history UUID and 400s a meta fix_id). The
	 * undo is recorded as its own 'undo' audit row.
	 *
	 * @param int $row_id The fix-history row id (BIGINT auto-inc), NOT the fix_id.
	 * @return array{ok:bool,post_id:int,field:string,restored_to:string,cleared:bool}|WP_Error
	 */
	public static function undo_fix( int $row_id ) {
		global $wpdb;

		if ( $row_id <= 0 ) {
			return new WP_Error( 'atlio_undo_bad_id', __( 'Missing history id.', 'searchchamp-seo' ), [ 'status' => 400 ] );
		}

		$table = $wpdb->prefix . 'atlio_seo_fix_history';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $row_id ) );
		if ( ! $row ) {
			return new WP_Error( 'atlio_undo_not_found', __( 'That fix could not be found.', 'searchchamp-seo' ), [ 'status' => 404 ] );
		}

		if ( 'applied' !== (string) ( $row->status ?? '' ) ) {
			return new WP_Error( 'atlio_undo_not_applied', __( 'Only applied fixes can be undone.', 'searchchamp-seo' ), [ 'status' => 409 ] );
		}

		$issue_type = (string) ( $row->issue_type ?? '' );

		// A CONTENT fix (spec 002 `link_insert`) is reverted by restoring the post's
		// pre-batch post_content, not by writing a meta key — so it is dispatched HERE,
		// before the two meta-specific gates below.
		//
		// The placement is load-bearing, not stylistic. Both of the next checks are
		// meta-fix-specific and would reject a content fix with the WRONG reason:
		// plan_restore() returns null for any issue_type outside ISSUE_FIELD_SLUGS
		// (→ 422 atlio_undo_unsupported), and the $captured gate demands a
		// value_before that a content fix deliberately never stores there (that column
		// is wp_kses_post()'d and capped at 64 KB — see
		// AtlioSEO_Link_Inserter::encode_backup()). Without this branch the Undo button
		// that render_undo_cell() ALREADY renders for these rows would 422 on click.
		if ( class_exists( 'AtlioSEO_Link_Inserter' ) && AtlioSEO_Link_Inserter::ISSUE_TYPE === $issue_type ) {
			$reverted = AtlioSEO_Link_Inserter::revert_row( $row );
			if ( is_wp_error( $reverted ) ) {
				return $reverted;
			}
			// Terminal status so the SAME insertion cannot be undone twice (the
			// 'applied' !== status guard above then rejects a re-click) — REV1-06.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'reverted' WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$row_id
				)
			);
			return $reverted;
		}

		// Pushed @graph writes revert from the postmeta backup, so they bypass the
		// meta-field planner below entirely (that planner understands only the six
		// SEO slugs, and its "was the value captured?" and "did someone edit it
		// since?" guards are both expressed in terms of AtlioSEO_SEO_Host fields
		// that a JSON-LD document has no equivalent of).
		if ( self::ISSUE_TYPE_SCHEMA_GRAPH === $issue_type ) {
			return self::undo_schema_graph( $row, $row_id );
		}

		// value_before is stored as SQL NULL for LEGACY rows (written before
		// DB_VERSION 2 captured the prior value). NULL ("never captured") must NOT be
		// conflated with '' ("was empty before the fix"): an undo of a never-captured
		// row would map to a CLEAR and DELETE the field entirely — wiping BOTH the
		// host key and the _atlio_seo_* mirror, far more than the original apply ever
		// touched. Only an EXPLICITLY-captured '' is a legitimate clear (REV1-06 a/b).
		$captured = isset( $row->value_before ) && null !== $row->value_before;

		$plan = self::plan_restore( $issue_type, $captured ? (string) $row->value_before : null );
		if ( null === $plan ) {
			return new WP_Error( 'atlio_undo_unsupported', __( 'This kind of fix cannot be undone here.', 'searchchamp-seo' ), [ 'status' => 422 ] );
		}
		if ( ! $captured ) {
			return new WP_Error(
				'atlio_undo_unsupported',
				__( 'This fix was recorded before SearchChamp captured the previous value, so it cannot be safely undone here.', 'searchchamp-seo' ),
				[ 'status' => 422 ]
			);
		}

		// Resolve the target post from the STORED post_id — url_to_postid() returns 0
		// in the admin-ajax web context (rewrite rules aren't primed there), which
		// made the live Undo 404. Fall back to url_to_postid() only for legacy rows
		// written before the post_id column existed (post_id === 0).
		$post_id = (int) ( $row->post_id ?? 0 );
		if ( $post_id <= 0 ) {
			$post_id = url_to_postid( (string) ( $row->page_url ?? '' ) );
		}
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return new WP_Error( 'atlio_undo_post_missing', __( 'The page to restore no longer exists on this site.', 'searchchamp-seo' ), [ 'status' => 404 ] );
		}

		$plugin = AtlioSEO_SEO_Host::detect();

		// Guard against clobbering a LATER manual edit: only undo when the field still
		// holds the exact value Atlio applied. If someone changed it since (the current
		// effective value != value_applied), undoing would overwrite their newer edit —
		// refuse instead (REV1-06 c).
		$current = AtlioSEO_SEO_Host::read( $post_id, $plugin, $plan['slug'] );
		if ( $current !== (string) ( $row->value_applied ?? '' ) ) {
			return new WP_Error(
				'atlio_undo_stale',
				__( 'This page changed since SearchChamp applied the fix, so undoing would overwrite the newer value.', 'searchchamp-seo' ),
				[ 'status' => 409 ]
			);
		}

		// Restore host-aware: write the prior value, or clear the key when the field
		// was explicitly empty before the fix (write('') deletes both the host key and
		// mirror). Only reached for an explicitly-captured baseline (see $captured).
		AtlioSEO_SEO_Host::write( $post_id, $plugin, $plan['slug'], $plan['value'] );

		// Record the undo for the audit trail (mirrors class-rollback's undo row).
		self::log_fix( [
			'fix_id'        => 'undo:' . (string) ( $row->fix_id ?? $row_id ),
			'connection_id' => (string) ( $row->connection_id ?? '' ),
			'page_url'      => (string) ( $row->page_url ?? '' ),
			'post_id'       => $post_id,
			'issue_type'    => 'undo',
			'value_applied' => $plan['value'],
			'value_before'  => (string) ( $row->value_applied ?? '' ),
			'status'        => 'applied',
			'reason'        => '',
		] );

		// Flip the original row to a TERMINAL status so the SAME applied fix cannot be
		// undone again (the 'applied' != status guard above then rejects a re-click).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'reverted' WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$row_id
			)
		);

		return [
			'ok'          => true,
			'post_id'     => $post_id,
			'field'       => $issue_type,
			'restored_to' => 'clear' === $plan['action'] ? '' : $plan['value'],
			'cleared'     => 'clear' === $plan['action'],
		];
	}

	/**
	 * Reverse a pushed JSON-LD `@graph` write (spec-003 FR-020…FR-022).
	 *
	 * Delegates the actual restore to AtlioSEO_Schema_Graph::revert(), which reads
	 * the verbatim prior document from postmeta — so the undo keeps working even
	 * when this table's rows have been pruned (AC-16). Records its own audit row
	 * and flips the source row terminal, exactly like the meta-field path.
	 *
	 * @param object $row    The fix-history row.
	 * @param int    $row_id The row id.
	 * @return array{ok:bool,post_id:int,field:string,restored_to:string,cleared:bool}|WP_Error
	 */
	private static function undo_schema_graph( object $row, int $row_id ) {
		global $wpdb;

		if ( ! class_exists( 'AtlioSEO_Schema_Graph' ) ) {
			return new WP_Error(
				'atlio_undo_unsupported',
				__( 'Schema rendering is unavailable on this site.', 'searchchamp-seo' ),
				[ 'status' => 422 ]
			);
		}

		$post_id = (int) ( $row->post_id ?? 0 );
		if ( $post_id <= 0 ) {
			$post_id = url_to_postid( (string) ( $row->page_url ?? '' ) );
		}
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return new WP_Error(
				'atlio_undo_post_missing',
				__( 'The page to restore no longer exists on this site.', 'searchchamp-seo' ),
				[ 'status' => 404 ]
			);
		}

		$result = AtlioSEO_Schema_Graph::revert( $post_id );
		if ( empty( $result['ok'] ) ) {
			$status = ( 'POST_NOT_FOUND' === ( $result['code'] ?? '' ) ) ? 404 : 409;
			return new WP_Error(
				'atlio_undo_no_snapshot',
				__( 'This schema write has no snapshot to restore.', 'searchchamp-seo' ),
				[ 'status' => $status ]
			);
		}

		$cleared = ( 'absent' === $result['restored'] );

		// AtlioSEO_Schema_Graph::revert() already logged its own 'schema_graph'
		// audit row; this one records that the reversal came from the Fix History
		// UI, mirroring the meta-field undo trail.
		self::log_fix(
			[
				'fix_id'        => 'undo:' . (string) ( $row->fix_id ?? $row_id ),
				'connection_id' => (string) ( $row->connection_id ?? '' ),
				'page_url'      => (string) ( $row->page_url ?? '' ),
				'post_id'       => $post_id,
				'issue_type'    => 'undo',
				'value_applied' => $cleared ? 'absent' : 'restored',
				'value_before'  => (string) ( $row->value_applied ?? '' ),
				'status'        => 'applied',
				'reason'        => '',
			]
		);

		$table = $wpdb->prefix . 'atlio_seo_fix_history';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'reverted' WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$row_id
			)
		);

		return [
			'ok'          => true,
			'post_id'     => $post_id,
			'field'       => self::ISSUE_TYPE_SCHEMA_GRAPH,
			'restored_to' => $cleared ? '' : 'graph',
			'cleared'     => $cleared,
		];
	}

	/**
	 * Flip every still-`applied` row of a link_insert BATCH to the terminal
	 * `reverted` status, for the posts the batch actually restored.
	 *
	 * Why this exists: the `applied` -> `reverted` transition used to live ONLY in
	 * undo_fix() — the single-row caller. AtlioSEO_Link_Inserter::revert_batch() is
	 * a SECOND entry point that restores content directly and so bypassed it, which
	 * left the Fix History table advertising an Undo button for insertions that were
	 * already gone; clicking it deleted no backup and failed. An AUTO transition must
	 * use the same state DAG as the manual path or it regresses states.
	 *
	 * Rows are matched on the batch handle (`<fix_id>` or `<fix_id>:<item_id>`) AND
	 * the restored post ids, so a partially-failed batch only terminalises the posts
	 * that genuinely came back.
	 *
	 * @param string     $fix_id   Batch id.
	 * @param array<int> $post_ids Post ids successfully restored.
	 * @return int Number of rows transitioned.
	 */
	public static function mark_batch_reverted( string $fix_id, array $post_ids ): int {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $post_ids ), static fn( $id ) => $id > 0 ) );
		if ( '' === $fix_id || [] === $ids ) {
			return 0;
		}

		$table = $wpdb->prefix . 'atlio_seo_fix_history';
		$like  = $wpdb->esc_like( $fix_id ) . ':%';

		// The IN() list is built from ints that were just cast with intval() and
		// filtered to > 0, so it carries no caller-controlled text. Everything a
		// caller supplies ($fix_id) is bound through a placeholder.
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $table is a prefix constant and $placeholders is a generated run of %d for ints already cast + filtered above; every caller-supplied value is bound.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'reverted'
				  WHERE issue_type = %s AND status = 'applied'
				    AND ( fix_id = %s OR fix_id LIKE %s )
				    AND post_id IN ({$placeholders})",
				array_merge( [ AtlioSEO_Link_Inserter::ISSUE_TYPE, $fix_id, $like ], $ids )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return (int) $affected;
	}

	/**
	 * AJAX: reverse an applied meta fix LOCALLY (chunk 12 undo bugfix). Nonce +
	 * manage_options guarded. Delegates to undo_fix() with the row id (BIGINT), the
	 * value the JS Undo button carries in data-row-id — NOT the platform rollback
	 * route (which 400s a meta fix_id). Returns the restore summary or the error.
	 */
	public static function ajax_undo_fix(): void {
		check_ajax_referer( 'atlio_seo_undo_fix', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'searchchamp-seo' ) ], 403 );
		}

		$row_id = isset( $_POST['row_id'] ) ? absint( wp_unslash( $_POST['row_id'] ) ) : 0;
		$result = self::undo_fix( $row_id );

		if ( is_wp_error( $result ) ) {
			// get_error_data(), NOT ->data: WP_Error has no public `data` property,
			// so `->data['status'] ?? 500` silently collapsed EVERY undo error
			// (400/403/404/409/422) to a 500 live, while the test stub's bogus
			// `public $data` kept the unit tests green.
			$data   = $result->get_error_data();
			$status = (int) ( is_array( $data ) ? ( $data['status'] ?? 500 ) : 500 );
			wp_send_json_error( [ 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ], $status );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Valid status values for the filter, in the ENUM column order.
	 *
	 * `reverted` is included: it is a real ENUM member that the table DISPLAYS, so
	 * omitting it here meant `?status=reverted` fell through where_clauses()'s
	 * in_array() guard and was SILENTLY IGNORED — returning every row unfiltered
	 * rather than the reverted subset, with no error to tell the user their filter
	 * did nothing. PR #24 made `reverted` common (batch reverts now terminalise
	 * rows), which turned a latent gap into a visible one.
	 */
	private const STATUSES = [ 'applied', 'failed', 'unsupported', 'reverted' ];

	/**
	 * Build the WHERE fragment + prepared params for the given filters. Pure.
	 *
	 * Supported filters: 'status' (one of applied|failed|unsupported|reverted) and
	 * 'search' (matched against page_url, issue_type, and value_applied).
	 *
	 * @param array $filters { status?: string, search?: string }
	 * @return array{0:string,1:array} [ ' WHERE …' (or ''), params[] ]
	 */
	public static function where_clauses( array $filters ): array {
		global $wpdb;

		$where  = [];
		$params = [];

		$status = (string) ( $filters['status'] ?? '' );
		if ( in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(page_url LIKE %s OR issue_type LIKE %s OR value_applied LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$sql = empty( $where ) ? '' : ' WHERE ' . implode( ' AND ', $where );
		return [ $sql, $params ];
	}

	/**
	 * Return a paginated slice of fix-history rows, newest first, optionally
	 * filtered by status / search.
	 *
	 * @param int   $page     1-based page number.
	 * @param int   $per_page Rows per page (default 20).
	 * @param array $filters  { status?: string, search?: string }.
	 *
	 * @return array<object> Array of stdClass row objects.
	 */
	public static function get_history( int $page = 1, int $per_page = 20, array $filters = [] ): array {
		global $wpdb;

		$table  = $wpdb->prefix . 'atlio_seo_fix_history';
		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * $per_page;

		list( $where, $params ) = self::where_clauses( $filters );
		$sql  = "SELECT * FROM {$table}{$where} ORDER BY received_at DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$args = array_merge( $params, [ $per_page, $offset ] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ) );

		return $rows ?: [];
	}

	/**
	 * Return the total number of rows matching the given filters.
	 *
	 * @param array $filters { status?: string, search?: string }.
	 * @return int Total row count.
	 */
	public static function count( array $filters = [] ): int {
		global $wpdb;

		$table = $wpdb->prefix . 'atlio_seo_fix_history';

		list( $where, $params ) = self::where_clauses( $filters );
		$sql = "SELECT COUNT(*) FROM {$table}{$where}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// A multi-line ternary puts each $wpdb call on its own line, and a
		// phpcs:ignore only covers the NEXT line — so the ignore that used to sit
		// above the `return` silenced nothing. One statement per branch instead.
		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built above from $wpdb->prefix + literals only; with no params there is nothing to bind.
			return (int) $wpdb->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- every filter value IS bound through prepare(); only the table name is interpolated.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) );
	}

	/**
	 * Colour (CSS hex) for a status. Pure.
	 *
	 * @param string $status
	 * @return string
	 */
	public static function status_color( string $status ): string {
		switch ( $status ) {
			case 'applied':
				return '#0a7a29';
			case 'failed':
				return '#b32020';
			case 'unsupported':
				return '#9a6700';
			case 'reverted':
				return '#50575e';
			default:
				return '#50575e';
		}
	}

	/**
	 * Translated label for a status. Pure.
	 *
	 * @param string $status
	 * @return string
	 */
	public static function status_label( string $status ): string {
		switch ( $status ) {
			case 'applied':
				return __( 'Applied', 'searchchamp-seo' );
			case 'failed':
				return __( 'Failed', 'searchchamp-seo' );
			case 'unsupported':
				return __( 'Unsupported', 'searchchamp-seo' );
			case 'reverted':
				return __( 'Reverted', 'searchchamp-seo' );
			default:
				return $status;
		}
	}

	/**
	 * Escaped, length-bounded display of the value_applied column (which is
	 * stored but was never surfaced before this upgrade).
	 *
	 * @param object $row Fix-history row.
	 * @return string HTML-safe cell content.
	 */
	public static function render_value_cell( object $row ): string {
		$value = (string) ( $row->value_applied ?? '' );
		if ( '' === $value ) {
			return '<span style="color:#8c8f94;">—</span>';
		}
		$short = mb_strlen( $value ) > 80 ? rtrim( mb_substr( $value, 0, 80 ) ) . '…' : $value;
		return sprintf(
			'<span class="atlio-fix-value" title="%s">%s</span>',
			esc_attr( $value ),
			esc_html( $short )
		);
	}

	/**
	 * The hook add_submenu_page() actually returned. Empty until the menu is
	 * registered (AtlioSEO_Admin::register_menu() owns this page's registration).
	 *
	 * @var string
	 */
	private static $page_hook = '';

	/**
	 * Submenu hook suffix WordPress assigns this page.
	 *
	 * NEVER hardcode this — WordPress derives it from the parent MENU TITLE, not
	 * the parent slug. See AtlioSEO_Admin::submenu_hook_for().
	 */
	public static function page_hook(): string {
		if ( '' !== self::$page_hook ) {
			return self::$page_hook;
		}
		return class_exists( 'AtlioSEO_Admin' ) && method_exists( 'AtlioSEO_Admin', 'submenu_hook_for' )
			? AtlioSEO_Admin::submenu_hook_for( 'atlio-seo-fix-history' )
			: 'atlio-seo_page_atlio-seo-fix-history';
	}

	/**
	 * Record the hook add_submenu_page() actually returned.
	 *
	 * @param string $hook Screen hook suffix.
	 */
	public static function set_page_hook( string $hook ): void {
		self::$page_hook = $hook;
	}

	/**
	 * Cache-busting version for an admin asset: the file's mtime, so a changed
	 * asset busts the browser cache even between plugin releases (a version-pinned
	 * `?ver=ATLIO_SEO_VERSION` served the STALE fix-history.js after a hot-swap,
	 * which POSTed the old rollback action). Falls back to ATLIO_SEO_VERSION when
	 * the file/dir can't be stat'd. Pure-ish (a single filesystem stat).
	 *
	 * @param string $relative_path Path under the plugin dir, e.g. 'assets/js/fix-history.js'.
	 * @return string|int A filemtime int, or the plugin version string.
	 */
	private static function asset_version( string $relative_path ) {
		if ( defined( 'ATLIO_SEO_PLUGIN_DIR' ) ) {
			$mtime = @filemtime( ATLIO_SEO_PLUGIN_DIR . ltrim( $relative_path, '/' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $mtime ) {
				return $mtime;
			}
		}
		return ATLIO_SEO_VERSION;
	}

	/**
	 * Enqueue the undo controller on the Fix History page ONLY (no inline JS). The
	 * rollback nonce + i18n travel via wp_localize_script so the asset stays static.
	 * Assets are versioned by filemtime so a changed asset busts the browser cache.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( self::page_hook() !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'atlio-seo-admin',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/admin.css',
			[],
			self::asset_version( 'assets/css/admin.css' )
		);
		wp_enqueue_script(
			'atlio-seo-fix-history',
			ATLIO_SEO_PLUGIN_URL . 'assets/js/fix-history.js',
			[ 'jquery' ],
			self::asset_version( 'assets/js/fix-history.js' ),
			true
		);
		wp_localize_script(
			'atlio-seo-fix-history',
			'AtlioSEOFixHistory',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				// Local reversible undo of a meta fix (restores the captured pre-fix
				// value from this plugin's own data) — NOT the platform publish-rollback
				// route, which validates a wp_publish_history UUID and 400s a meta fix_id.
				'nonce'   => wp_create_nonce( 'atlio_seo_undo_fix' ),
				'action'  => 'atlio_seo_undo_fix',
				'i18n'    => [
					'confirm'   => __( 'Undo this change? SearchChamp restores the previous version of this page. You can re-apply anytime — nothing is lost.', 'searchchamp-seo' ),
					'undoing'   => __( 'Undoing…', 'searchchamp-seo' ),
					'undone'    => __( 'Reverted ✓', 'searchchamp-seo' ),
					'failed'    => __( 'Undo failed', 'searchchamp-seo' ),
					'reqError'  => __( 'Request error — check browser console', 'searchchamp-seo' ),
					'changed'   => __( 'Restored:', 'searchchamp-seo' ),
				],
			]
		);
	}

	/**
	 * Build a before → after diff for one fix row so a user SEES what changed
	 * before undoing. `after` is the stored value_applied (ch08); `before` is the
	 * previous value when the row records one (value_before — populated when the
	 * platform supplies the prior state), otherwise unknown. Pure.
	 *
	 * @param object $row Fix-history row.
	 * @return array{before:string,after:string,has_before:bool,changed:bool}
	 */
	public static function build_row_diff( object $row ): array {
		$after      = (string) ( $row->value_applied ?? '' );
		$before     = isset( $row->value_before ) ? (string) $row->value_before : '';
		$has_before = '' !== $before;
		return [
			'before'     => $before,
			'after'      => $after,
			'has_before' => $has_before,
			'changed'    => $before !== $after,
		];
	}

	/**
	 * Render the before → after diff cell. When a prior value is recorded it shows
	 * `old → new` (old struck through); otherwise it shows the applied value and
	 * notes that undoing restores the previous version. Escaped HTML. Pure.
	 *
	 * @param object $row Fix-history row.
	 * @return string
	 */
	public static function render_diff_cell( object $row ): string {
		$diff = self::build_row_diff( $row );
		$new  = (string) $diff['after'];
		$new_short = mb_strlen( $new ) > 60 ? rtrim( mb_substr( $new, 0, 60 ) ) . '…' : $new;

		if ( $diff['has_before'] ) {
			$old       = (string) $diff['before'];
			$old_short = mb_strlen( $old ) > 60 ? rtrim( mb_substr( $old, 0, 60 ) ) . '…' : $old;
			return sprintf(
				'<span class="atlio-diff" data-testid="atlio-fix-diff"><del title="%1$s">%2$s</del> <span class="atlio-diff-arrow">→</span> <ins title="%3$s">%4$s</ins></span>',
				esc_attr( $old ),
				esc_html( '' === $old_short ? '∅' : $old_short ),
				esc_attr( $new ),
				esc_html( '' === $new_short ? '∅' : $new_short )
			);
		}

		if ( '' === $new ) {
			return '<span style="color:#8c8f94;">—</span>';
		}
		return sprintf(
			'<span class="atlio-diff" data-testid="atlio-fix-diff"><ins title="%1$s">%2$s</ins></span>',
			esc_attr( $new ),
			esc_html( $new_short )
		);
	}

	/**
	 * Render the reversible-undo control for a row. Only 'applied' rows that carry
	 * an id AND an undo handle (fix_id) get an active button; everything else shows
	 * a muted dash. The button carries the history handle + a data-testid; its
	 * behaviour lives in assets/js/fix-history.js (no inline JS). Escaped. Pure.
	 *
	 * @param object $row Fix-history row.
	 * @return string
	 */
	/**
	 * Can a row of this issue_type actually be undone by undo_fix()?
	 *
	 * This allowlist MUST mirror undo_fix()'s dispatch exactly — it is the same
	 * decision, asked one step earlier so the UI never offers a button that the
	 * handler will reject. undo_fix() reverses: `link_insert` (content restore),
	 * `schema_graph` (postmeta backup), and the six ISSUE_FIELD_SLUGS meta fixes.
	 * Everything else falls through plan_restore() to 422 `atlio_undo_unsupported`.
	 *
	 * The concrete offender is the `link_insert_undo` AUDIT row that revert_row()
	 * writes with status='applied' after every successful undo: it is a record that
	 * an undo happened, not an undoable fix. Gating only on status (as this cell did)
	 * rendered a live Undo button on each of those audit rows which could only ever
	 * 422 — the same "offer an action that cannot succeed" defect class that PR #24
	 * fixed for the insertion row, left open one row over. It failed SAFELY (typed
	 * 4xx, nothing mutated) precisely because #24's status-code fix works.
	 *
	 * @param string $issue_type Row issue type.
	 * @return bool
	 */
	public static function is_undoable_issue_type( string $issue_type ): bool {
		if ( class_exists( 'AtlioSEO_Link_Inserter' ) && AtlioSEO_Link_Inserter::ISSUE_TYPE === $issue_type ) {
			return true;
		}
		if ( self::ISSUE_TYPE_SCHEMA_GRAPH === $issue_type ) {
			return true;
		}
		return isset( self::ISSUE_FIELD_SLUGS[ $issue_type ] );
	}

	public static function render_undo_cell( object $row ): string {
		$status = (string) ( $row->status ?? '' );
		$handle = (string) ( $row->fix_id ?? '' );
		$id     = (string) ( $row->id ?? '' );

		if ( 'applied' !== $status || '' === $handle || ! self::is_undoable_issue_type( (string) ( $row->issue_type ?? '' ) ) ) {
			return '<span style="color:#8c8f94;" data-testid="atlio-fix-undo-na">—</span>';
		}

		return sprintf(
			'<button type="button" class="button button-small atlio-fix-undo" data-history-id="%1$s" data-row-id="%2$s" data-testid="atlio-fix-undo">%3$s</button>',
			esc_attr( $handle ),
			esc_attr( $id ),
			esc_html__( 'Undo', 'searchchamp-seo' )
		);
	}

	/**
	 * Serialise rows to CSV (header + one line per fix), including the
	 * value_applied column. Pure — used by the export handler.
	 *
	 * @param array<object> $rows
	 * @return string CSV text.
	 */
	public static function format_csv( array $rows ): string {
		$csv = self::csv_line( [ 'Received', 'Page URL', 'Issue Type', 'Status', 'Value Applied', 'Reason' ] );
		foreach ( $rows as $row ) {
			$csv .= self::csv_line(
				[
					self::csv_escape_formula( (string) ( $row->received_at ?? '' ) ),
					self::csv_escape_formula( (string) ( $row->page_url ?? '' ) ),
					self::csv_escape_formula( (string) ( $row->issue_type ?? '' ) ),
					self::csv_escape_formula( (string) ( $row->status ?? '' ) ),
					self::csv_escape_formula( (string) ( $row->value_applied ?? '' ) ),
					self::csv_escape_formula( (string) ( $row->reason ?? '' ) ),
				]
			);
		}
		return $csv;
	}

	/**
	 * Encode one CSV record per RFC 4180.
	 *
	 * WHY THIS EXISTS (spec-006). The official Plugin Check raises a hard ERROR on
	 * the direct stream-open/close pair (WordPress.WP.AlternativeFunctions.file_system_operations_*),
	 * and those two calls block wordpress.org submission. The stream this code used
	 * was `php://temp` — an IN-MEMORY buffer that existed only so fputcsv() could
	 * encode; format_csv() returns a string and never touched disk. So the sniff's
	 * suggested remedy, WP_Filesystem, is genuinely inapplicable here: there is no
	 * file to write, and pulling WP_Filesystem into a pure function would add a
	 * filesystem-credentials prompt to a plain string transform. See
	 * decisions/006-csv-encoder-not-wp-filesystem.md.
	 *
	 * THE ENCODING RULE. A field is enclosed in `"` iff it contains any of `,` `"`
	 * `\` LF CR TAB or a space; an empty field is emitted bare; the record
	 * terminator is LF. Inside an enclosed field **every** `"` is doubled, with no
	 * exceptions. There is no escape character: `\` is an ordinary data byte.
	 *
	 * DELIBERATE DIVERGENCE FROM fputcsv (spec-008, DEF-2). Until 0.9.1 this
	 * function reproduced fputcsv() byte-for-byte, including its documented quirk of
	 * NOT doubling a `"` that is immediately preceded by `\`. That quirk is a
	 * security bug, not a compatibility feature. A wire-derived `value_applied` /
	 * `reason` / `page_url` containing the two bytes `\"` emitted a lone un-doubled
	 * quote, which TERMINATES the field under any strict RFC 4180 reader (Excel,
	 * Google Sheets, LibreOffice). The attacker-chosen text after it then becomes a
	 * NEW cell — and a new cell is not covered by csv_escape_formula(), which only
	 * guards the first character of each ORIGINAL field. Measured: the single field
	 *
	 *     a\",=cmd|' /C calc'!A0,b
	 *
	 * encoded to `"a\",=cmd|' /C calc'!A0,b"` and parsed strictly as THREE cells,
	 * the second beginning with `=` — i.e. a DDE payload that runs when the admin
	 * opens the export. The unbalanced trailing quote additionally swallowed the
	 * following row. Doubling every quote closes both: a strict parse now recovers
	 * exactly the fields that went in, so no cell can be synthesised and every cell
	 * is one that csv_escape_formula() already vetted.
	 *
	 * The wrapping DECISION is unchanged from fputcsv (`\`, TAB and space still
	 * trigger enclosure even though RFC 4180 does not require it — over-wrapping is
	 * always legal), so quote doubling is the ONLY behavioural difference.
	 * FixHistoryCsvParityTest enumerates that divergence explicitly and asserts
	 * agreement everywhere else; FixHistoryCsvInjectionTest pins the round-trip.
	 *
	 * Formula-injection neutralisation is NOT done here — csv_escape_formula()
	 * (REV1-10) runs on every wire-derived column before this point and is unchanged.
	 *
	 * @param array<string> $fields Field values, already formula-escaped.
	 * @return string One CSV record, LF-terminated.
	 */
	private static function csv_line( array $fields ): string {
		$delimiter = ',';
		$enclosure = '"';
		$must_wrap = $delimiter . $enclosure . '\\' . "\n\r\t ";

		$out = [];
		foreach ( $fields as $field ) {
			$field = (string) $field;

			if ( '' === $field || false === strpbrk( $field, $must_wrap ) ) {
				$out[] = $field;
				continue;
			}

			// RFC 4180: every enclosure inside an enclosed field is doubled.
			$out[] = $enclosure . str_replace( $enclosure, $enclosure . $enclosure, $field ) . $enclosure;
		}

		return implode( $delimiter, $out ) . "\n";
	}

	/**
	 * Neutralise CSV / spreadsheet formula injection. A cell whose first character
	 * is =, +, -, @, TAB (0x09) or CR (0x0D) is interpreted as a formula by Excel /
	 * Google Sheets / LibreOffice when the exported file is opened, so an attacker
	 * could smuggle a payload (=HYPERLINK(...), =cmd|...) through any wire-derived
	 * value (value_applied, reason, page_url, issue_type). Prefix such a cell with a
	 * single quote so the spreadsheet treats it as literal text. Pure. (REV1-10.)
	 *
	 * @param string $value Raw cell value.
	 * @return string Safe cell value.
	 */
	private static function csv_escape_formula( string $value ): string {
		if ( '' === $value ) {
			return $value;
		}
		if ( in_array( $value[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Build the CSV export URL (admin-post.php action + nonce + active filters).
	 *
	 * @param array $filters { status?: string, search?: string }.
	 * @return string
	 */
	public static function export_url( array $filters = [] ): string {
		$args = [
			'action'   => 'atlio_seo_fix_history_export',
			'_wpnonce' => wp_create_nonce( 'atlio_seo_fix_history_export' ),
		];
		if ( ! empty( $filters['status'] ) ) {
			$args['status'] = $filters['status'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$args['search'] = $filters['search'];
		}
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * admin-post handler: stream the (filtered) history as a CSV download.
	 */
	public static function handle_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export fix history.', 'searchchamp-seo' ) );
		}
		check_admin_referer( 'atlio_seo_fix_history_export' );

		$filters = [
			'status' => sanitize_key( $_GET['status'] ?? '' ),
			'search' => sanitize_text_field( wp_unslash( $_GET['search'] ?? '' ) ),
		];

		$rows = self::get_history( 1, 10000, $filters );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="atlio-fix-history.csv"' );
		echo self::format_csv( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Delete rows older than 90 days in batches of 500 to avoid table locks.
	 *
	 * Batched to prevent a single large DELETE from blocking MariaDB / MySQL
	 * for too long on busy sites with large history tables.
	 */
	public static function prune_old_entries(): void {
		global $wpdb;

		$table  = $wpdb->prefix . 'atlio_seo_fix_history';
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-90 days' ) );

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE received_at < %s LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$cutoff
				)
			);
		} while ( 500 === $deleted );
	}

	/**
	 * Render the Fix History admin page.
	 *
	 * Displays a paginated table of all recorded fixes. Output is fully
	 * escaped — all dynamic values pass through esc_html() / esc_url().
	 */
	public static function render_admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$per_page    = 20;
		$current_page = absint( $_GET['paged'] ?? 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		$current_page = max( 1, $current_page );

		// Filters (GET, read-only).
		$status_filter = sanitize_key( $_GET['status'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$search        = sanitize_text_field( wp_unslash( $_GET['search'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$filters       = [ 'status' => $status_filter, 'search' => $search ];
		$is_filtered   = '' !== $status_filter || '' !== $search;

		$total = self::count( $filters );
		$rows  = self::get_history( $current_page, $per_page, $filters );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Fix History', 'searchchamp-seo' ); ?></h1>
			<?php if ( $total > 0 || $is_filtered ) : ?>
				<a class="page-title-action" href="<?php echo esc_url( self::export_url( $filters ) ); ?>"><?php esc_html_e( 'Export CSV', 'searchchamp-seo' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<form method="get" class="atlio-fix-filters" style="margin:12px 0;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
				<input type="hidden" name="page" value="atlio-seo-fix-history" />
				<label class="screen-reader-text" for="atlio-fix-search"><?php esc_html_e( 'Search fixes', 'searchchamp-seo' ); ?></label>
				<input type="search" id="atlio-fix-search" name="search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search URL, issue, value…', 'searchchamp-seo' ); ?>" data-testid="atlio-fix-search" />
				<label class="screen-reader-text" for="atlio-fix-status"><?php esc_html_e( 'Status', 'searchchamp-seo' ); ?></label>
				<select id="atlio-fix-status" name="status" data-testid="atlio-fix-status">
					<option value=""><?php esc_html_e( 'All statuses', 'searchchamp-seo' ); ?></option>
					<option value="applied" <?php echo 'applied' === $status_filter ? 'selected' : ''; ?>><?php esc_html_e( 'Applied', 'searchchamp-seo' ); ?></option>
					<option value="failed" <?php echo 'failed' === $status_filter ? 'selected' : ''; ?>><?php esc_html_e( 'Failed', 'searchchamp-seo' ); ?></option>
					<option value="unsupported" <?php echo 'unsupported' === $status_filter ? 'selected' : ''; ?>><?php esc_html_e( 'Unsupported', 'searchchamp-seo' ); ?></option>
					<option value="reverted" <?php echo 'reverted' === $status_filter ? 'selected' : ''; ?>><?php esc_html_e( 'Reverted', 'searchchamp-seo' ); ?></option>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'searchchamp-seo' ); ?></button>
				<?php if ( $is_filtered ) : ?>
					<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=atlio-seo-fix-history' ) ); ?>"><?php esc_html_e( 'Clear', 'searchchamp-seo' ); ?></a>
				<?php endif; ?>
			</form>

			<?php if ( 0 === $total ) : ?>
				<div class="atlio-fix-empty" style="border:1px solid #dcdcde;border-radius:8px;padding:24px;text-align:center;background:#fff;max-width:620px;">
					<?php if ( $is_filtered ) : ?>
						<h2 style="margin-top:0;"><?php esc_html_e( 'No fixes match your filters', 'searchchamp-seo' ); ?></h2>
						<p><?php esc_html_e( 'Try a different status or search term, or clear the filters to see every recorded fix.', 'searchchamp-seo' ); ?></p>
					<?php else : ?>
						<h2 style="margin-top:0;"><?php esc_html_e( 'No fixes have been applied yet', 'searchchamp-seo' ); ?></h2>
						<p><?php esc_html_e( 'When SearchChamp pushes an SEO fix to this site — a corrected meta title, an added alt text, a canonical tag — it is recorded here with the exact value that was applied, so you always have an audit trail.', 'searchchamp-seo' ); ?></p>
						<p style="margin-top:14px;">
							<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=atlio-seo' ) ); ?>"><?php esc_html_e( 'Open SearchChamp SEO settings', 'searchchamp-seo' ); ?></a>
						</p>
					<?php endif; ?>
				</div>
			<?php else : ?>

				<?php /* spec-007 D-OVERFLOW — 8 columns overflowed the document by 3px at 500px, clipping every Undo button. The scroll container keeps the overflow inside the table instead of the page. */ ?>
				<div class="atlio-table-scroll">
				<table class="widefat fixed striped">
					<thead>
						<tr>
							<th scope="col" class="atlio-col-received"><?php esc_html_e( 'Received', 'searchchamp-seo' ); ?></th>
							<th scope="col" class="atlio-col-url"><?php esc_html_e( 'Page URL', 'searchchamp-seo' ); ?></th>
							<th scope="col" class="atlio-col-issue"><?php esc_html_e( 'Issue Type', 'searchchamp-seo' ); ?></th>
							<th scope="col" class="atlio-col-status"><?php esc_html_e( 'Status', 'searchchamp-seo' ); ?></th>
							<th scope="col" class="atlio-col-value"><?php esc_html_e( 'Value Applied', 'searchchamp-seo' ); ?></th>
							<th scope="col" class="atlio-col-change"><?php esc_html_e( 'Change', 'searchchamp-seo' ); ?></th>
							<th scope="col" class="atlio-col-reason"><?php esc_html_e( 'Reason', 'searchchamp-seo' ); ?></th>
							<th scope="col" class="atlio-col-undo"><?php esc_html_e( 'Undo', 'searchchamp-seo' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td class="atlio-col-received"><?php echo esc_html( $row->received_at ); ?></td>
								<td class="atlio-col-url">
									<a href="<?php echo esc_url( $row->page_url ); ?>" target="_blank" rel="noopener noreferrer">
										<?php echo esc_html( $row->page_url ); ?>
									</a>
								</td>
								<td class="atlio-col-issue"><?php echo esc_html( $row->issue_type ); ?></td>
								<td class="atlio-col-status">
									<span style="font-weight:600;color:<?php echo esc_attr( self::status_color( (string) $row->status ) ); ?>;">
										<?php echo esc_html( self::status_label( (string) $row->status ) ); ?>
									</span>
								</td>
								<td class="atlio-col-value"><?php echo self::render_value_cell( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td class="atlio-col-change"><?php echo self::render_diff_cell( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
								<td class="atlio-col-reason"><?php echo esc_html( (string) $row->reason ); ?></td>
								<td class="atlio-col-undo"><?php echo self::render_undo_cell( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div><!-- /.atlio-table-scroll -->

				<?php
				$total_pages = (int) ceil( $total / $per_page );

				if ( $total_pages > 1 ) :
					$base_url = add_query_arg( 'paged', '%#%' );
					?>
					<div class="tablenav bottom">
						<div class="tablenav-pages">
							<span class="displaying-num">
								<?php
								printf(
									/* translators: %s: number of items */
									esc_html__( '%s items', 'searchchamp-seo' ),
									esc_html( (string) $total )
								);
								?>
							</span>
							<?php if ( $current_page > 1 ) : ?>
								<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $current_page - 1 ) ); ?>">
									&laquo; <?php esc_html_e( 'Previous', 'searchchamp-seo' ); ?>
								</a>
							<?php endif; ?>
							<span class="paging-input">
								<?php
								printf(
									/* translators: 1: current page number, 2: total pages */
									esc_html__( 'Page %1$s of %2$s', 'searchchamp-seo' ),
									esc_html( (string) $current_page ),
									esc_html( (string) $total_pages )
								);
								?>
							</span>
							<?php if ( $current_page < $total_pages ) : ?>
								<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $current_page + 1 ) ); ?>">
									<?php esc_html_e( 'Next', 'searchchamp-seo' ); ?> &raquo;
								</a>
							<?php endif; ?>
						</div>
					</div>
					<?php
				endif;
				?>

			<?php endif; ?>
		</div>
		<?php
	}
}
