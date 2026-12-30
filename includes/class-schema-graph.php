<?php
/**
 * Atlio SEO pushed JSON-LD `@graph` — receiver, store, and render builder.
 *
 * Implements the cross-repo contract in the monorepo at
 * `specs/219-publish-jsonld-schema/plugin-contract.md` (CQ-10, 2026-07-16): the
 * Atlio platform GENERATES a per-article schema.org `@graph`; this plugin
 * stores it verbatim and RENDERS it. The plugin never synthesises nodes.
 *
 * Surfaces:
 *   - POST /wp-json/atlio/v1/schema-graph        — one post's graph.
 *   - POST /wp-json/atlio/v1/schema-graph/bulk   — backfill for N posts.
 *   - `draft.schema` on POST /wp-json/atlio/v1/drafts (see class-draft-receiver.php).
 *   - Render assembly for AtlioSEO_Schema::output_schema() (see below).
 *
 * Storage (contract §1) — ONE postmeta key, one JSON blob:
 *   _atlio_seo_schema_graph       the live document, `wp_json_encode`d verbatim.
 *   _atlio_seo_schema_graph_prev  the prior-state envelope (see ADR-003-D).
 *
 * DESIGN NOTES that are load-bearing — do not "simplify" these away:
 *
 *  1. THIS CLASS NEVER ECHOES (ADR-003-A). It returns the finished `<script>`
 *     string; AtlioSEO_Schema::output_schema() is the single emitter. phpcs
 *     excludes WordPress.Security.EscapeOutput for class-schema.php ONLY, and
 *     that frozen baseline must not grow — so keeping output there keeps this
 *     file clean under the full standard, and keeps every step unit-testable
 *     without output buffering.
 *
 *  2. THE PRIOR GRAPH IS NEVER STORED IN FIX-HISTORY (ADR-003-B).
 *     AtlioSEO_Fix_History::log_fix() pushes value_before/value_applied through
 *     wp_kses_post() into TEXT columns. kses STRIPS `<script>…</script>` runs and
 *     entity-encodes `&` — and FR-012 explicitly requires supporting a node value
 *     containing `</script>`, so a round-trip through the history row would
 *     restore corrupted JSON that no longer parses. The verbatim bytes therefore
 *     live in postmeta (LONGTEXT, no kses); the history row carries only a
 *     kses-safe SUMMARY. revert() reads postmeta and never the row, so pruning
 *     the 90-day history can never remove the ability to undo.
 *
 *  3. ESCAPING FOLLOWS THE MONO'S CODE, NOT THE CONTRACT'S PROSE (ADR-003-C).
 *     Contract §3's "`<`/`>`/`&` → `<`/`>`/`&`" has identical source and target in
 *     its raw bytes (a typo). The cited function,
 *     packages/schema-graph/src/render.ts::escapeForScript(), escapes to
 *     `<` / `>` / `&` — JSON unicode escapes. HTML entities would
 *     corrupt the JSON-LD; the \uXXXX form is valid JSON that decodes back to the
 *     original character, and is the only form that can byte-match the mono.
 *
 * @package Atlio_SEO
 * @since 0.7.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pushed JSON-LD `@graph` receiver + render builder.
 */
class AtlioSEO_Schema_Graph {

	/**
	 * Postmeta key holding the live pushed document (contract §1).
	 */
	const META_GRAPH = '_atlio_seo_schema_graph';

	/**
	 * Postmeta key holding the prior-state envelope (ADR-003-D).
	 */
	const META_GRAPH_PREV = '_atlio_seo_schema_graph_prev';

	/**
	 * Fix-history issue_type for schema writes.
	 */
	const ISSUE_TYPE = 'schema_graph';

	/**
	 * Contract revision this receiver implements (advertised in capabilities()).
	 */
	const CONTRACT = 'cq10';

	/**
	 * Max raw body for the single-post route (256 KB). Between schema-config's
	 * 64 KB control payload and the draft receiver's 1 MB article payload.
	 */
	const MAX_BODY_BYTES = 262144;

	/**
	 * Max raw body for the bulk route (1 MB — matches the draft receiver).
	 */
	const MAX_BULK_BODY_BYTES = 1048576;

	/**
	 * Max nodes in one `@graph`. A real article graph is under ten.
	 */
	const MAX_GRAPH_NODES = 100;

	/**
	 * Max nesting depth of the document. Defeats deep-nesting parser DoS.
	 */
	const MAX_GRAPH_DEPTH = 20;

	/**
	 * Max items in one bulk request — bounds write amplification.
	 */
	const MAX_BULK_ITEMS = 50;

	/**
	 * Seconds a store lock is honoured before it is treated as stale.
	 */
	const LOCK_STALE_SECONDS = 300;

	/**
	 * Node families a host SEO plugin owns — suppressed at render when a host is
	 * active (contract §4). Site-scoped families plus the two that host FAQ/HowTo
	 * blocks commonly emit on the same page.
	 *
	 * @var array<int,string>
	 */
	const SUPPRESSED_TYPES = [ 'Organization', 'LocalBusiness', 'WebSite', 'FAQPage', 'HowTo' ];

	/**
	 * Article families. NEVER suppressed (contract §4.3) — the mono's Article node
	 * carries real assigned-author E-E-A-T data no host plugin reliably matches.
	 *
	 * @var array<int,string>
	 */
	const ARTICLE_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle' ];

	/**
	 * Families that mirror on-page content and therefore must not be served once
	 * the post has been edited away from the graph that was pushed (AC-15).
	 *
	 * @var array<int,string>
	 */
	const CONTENT_MIRROR_TYPES = [ 'FAQPage', 'HowTo' ];

	/**
	 * Register WP hooks. Called once from the plugin bootstrap.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Register the two POST routes. There is deliberately NO read route.
	 */
	public static function register_routes(): void {
		register_rest_route(
			'atlio/v1',
			'/schema-graph',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_push' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);

		register_rest_route(
			'atlio/v1',
			'/schema-graph/bulk',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_bulk' ],
				'permission_callback' => [ __CLASS__, 'check_rate_limit' ],
			]
		);
	}

	/**
	 * Permission callback — shared rate limiter, failing CLOSED when the limiter
	 * is unavailable (mirrors the sibling receivers). Authentication itself is
	 * verified inside the handler; this only short-circuits flooding.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error True to allow; WP_Error otherwise.
	 */
	public static function check_rate_limit( $request ) {
		if ( ! class_exists( 'Atlio_Rate_Limiter' ) ) {
			return new WP_Error(
				'rate_limiter_unavailable',
				'Rate limiter unavailable.',
				[ 'status' => 503 ]
			);
		}

		$secret = (string) get_option( AtlioSEO_Signed_Request::SECRET_OPTION, '' );
		$key    = Atlio_Rate_Limiter::key_from_request( $request, $secret );

		if ( ! Atlio_Rate_Limiter::check( $key ) ) {
			return new WP_Error( 'rate_limited', 'Too many requests', [ 'status' => 429 ] );
		}

		return true;
	}

	// ---------------------------------------------------------------------
	// Pure core — no WordPress state, fully unit-testable.
	// ---------------------------------------------------------------------

	/**
	 * Validate a pushed schema document's SHAPE, SIZE, and ENCODING.
	 *
	 * Pure. Rejects rather than "cleaning": contract §3 forbids altering node
	 * content, so a payload that is not exactly right is refused at the boundary
	 * instead of being silently normalised into something the mono never sent.
	 *
	 * @param mixed $raw Decoded `schema` value (expected: the contract §2 object).
	 * @return array{ok:bool,code:string,message:string,graph:array} Result. On
	 *         success `graph` is the validated document; on failure it is [].
	 */
	public static function validate( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return self::invalid( 'VALIDATION_SCHEMA', 'Schema must be an object.' );
		}

		$context = $raw['@context'] ?? null;
		if ( ! is_string( $context ) || '' === trim( $context ) ) {
			return self::invalid( 'VALIDATION_SCHEMA', 'Schema @context must be a non-empty string.' );
		}

		if ( ! array_key_exists( '@graph', $raw ) ) {
			return self::invalid( 'VALIDATION_SCHEMA', 'Schema is missing @graph.' );
		}

		$graph = $raw['@graph'];
		if ( ! is_array( $graph ) || empty( $graph ) ) {
			return self::invalid( 'VALIDATION_SCHEMA', 'Schema @graph must be a non-empty array.' );
		}

		// Must be a LIST of nodes, not an object keyed by strings.
		if ( array_keys( $graph ) !== range( 0, count( $graph ) - 1 ) ) {
			return self::invalid( 'VALIDATION_SCHEMA', 'Schema @graph must be a JSON array.' );
		}

		if ( count( $graph ) > self::MAX_GRAPH_NODES ) {
			return self::invalid(
				'GRAPH_TOO_LARGE',
				'Schema @graph exceeds the ' . self::MAX_GRAPH_NODES . '-node cap.'
			);
		}

		foreach ( $graph as $node ) {
			if ( ! is_array( $node ) ) {
				return self::invalid( 'VALIDATION_SCHEMA', 'Every @graph entry must be an object.' );
			}
			// A JSON array (list) is not a node object.
			if ( ! empty( $node ) && array_keys( $node ) === range( 0, count( $node ) - 1 ) ) {
				return self::invalid( 'VALIDATION_SCHEMA', 'Every @graph entry must be an object.' );
			}
		}

		if ( self::depth_exceeds( $raw, self::MAX_GRAPH_DEPTH ) ) {
			return self::invalid(
				'GRAPH_TOO_LARGE',
				'Schema nesting exceeds the ' . self::MAX_GRAPH_DEPTH . '-level cap.'
			);
		}

		// Encodability is part of validity (AC-18).
		//
		// INVALID UTF-8 MUST BE CHECKED EXPLICITLY. wp_json_encode() does NOT return
		// false for it: core's _wp_json_sanity_check() strips/replaces the offending
		// bytes, so encoding SUCCEEDS with ALTERED content. Relying on the false
		// return therefore let malformed bytes through as `?` — silently altering
		// node content, which plugin-contract §3 forbids outright ("MUST NOT alter
		// node content"). Found by the 2026-07-27 verify sweep (defect F3); the guard
		// only ever *looked* correct because the genuinely unencodable INF/NAN case
		// does return false.
		if ( self::has_invalid_utf8( $raw ) ) {
			return self::invalid( 'VALIDATION_SCHEMA', 'Schema contains invalid UTF-8.' );
		}

		// Still needed: INF/NAN and resource values are unencodable for other reasons
		// and would otherwise surface as an empty <script> block on EVERY render.
		$encoded = wp_json_encode( $raw );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			return self::invalid( 'VALIDATION_SCHEMA', 'Schema is not encodable as JSON.' );
		}

		return [
			'ok'      => true,
			'code'    => '',
			'message' => '',
			'graph'   => $raw,
		];
	}

	/**
	 * Whether any string anywhere in a value is not valid UTF-8.
	 *
	 * Recurses into arrays and checks BOTH values and KEYS. Keys matter: an invalid
	 * key is what wp_json_encode() mangles into `?`, which can silently collide two
	 * distinct properties into one — a content alteration that is invisible in the
	 * encoded output.
	 *
	 * Uses `preg_match('//u', …)`, the standard UTF-8 validity test: PCRE compiled
	 * with UTF support fails to match on malformed input. mb_check_encoding() would
	 * read more clearly but mbstring is NOT a declared requirement of this plugin,
	 * so depending on it here would make validation silently unavailable on some
	 * hosts — the worst possible failure mode for a validator.
	 *
	 * @param mixed $value Any value from the decoded document.
	 * @return bool True when invalid UTF-8 is present anywhere.
	 */
	private static function has_invalid_utf8( $value ): bool {
		if ( is_string( $value ) ) {
			return 1 !== preg_match( '//u', $value );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) && 1 !== preg_match( '//u', $key ) ) {
					return true;
				}
				if ( self::has_invalid_utf8( $item ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a value nests deeper than the allowed number of levels.
	 *
	 * Bounded by construction: recursion can never exceed $remaining frames, so
	 * a hostile deeply-nested payload cannot exhaust the stack while being
	 * measured (the measurement is the DoS surface a naive depth() would open).
	 *
	 * @param mixed $value     Value to probe.
	 * @param int   $remaining Levels still permitted.
	 * @return bool True when the value is deeper than allowed.
	 */
	public static function depth_exceeds( $value, int $remaining ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( $remaining <= 0 ) {
			return true;
		}
		foreach ( $value as $child ) {
			if ( self::depth_exceeds( $child, $remaining - 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalise a node's `@type` to a list. schema.org permits a string OR an
	 * array (`"@type":["Article","BlogPosting"]`), and treating the array form as
	 * "no type" would silently defeat host suppression.
	 *
	 * @param array<string,mixed> $node Node to inspect.
	 * @return array<int,string> Declared types (possibly empty).
	 */
	public static function node_types( array $node ): array {
		$type = $node['@type'] ?? null;
		if ( is_string( $type ) ) {
			return '' === trim( $type ) ? [] : [ trim( $type ) ];
		}
		if ( ! is_array( $type ) ) {
			return [];
		}
		$out = [];
		foreach ( $type as $one ) {
			if ( is_string( $one ) && '' !== trim( $one ) ) {
				$out[] = trim( $one );
			}
		}
		return $out;
	}

	/**
	 * Whether a node declares any article family type.
	 *
	 * @param array<string,mixed> $node Node to inspect.
	 * @return bool
	 */
	public static function is_article_node( array $node ): bool {
		foreach ( self::node_types( $node ) as $type ) {
			if ( in_array( $type, self::ARTICLE_TYPES, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Apply the MANDATORY host-yielding clause (contract §4, ADR-219 O3/F1).
	 *
	 * When a host SEO plugin is active it already owns the site-scoped entity and
	 * commonly emits FAQ/HowTo blocks, so those families are dropped from the
	 * pushed graph before render — only ONE of {Atlio, host} ever renders each.
	 * The Article node (with its nested author Person) is NEVER dropped; an
	 * article type always wins over a co-declared suppressed type.
	 *
	 * @param array<string,mixed> $doc          Validated document.
	 * @param bool                $host_active  Whether a host SEO plugin is active.
	 * @param bool                $drop_mirrors Also drop content-mirroring families
	 *                                          (used when the post was edited after
	 *                                          the graph was pushed — AC-15).
	 * @return array<string,mixed> Document with a filtered `@graph` (possibly empty).
	 */
	public static function filter_for_host( array $doc, bool $host_active, bool $drop_mirrors = false ): array {
		$graph = isset( $doc['@graph'] ) && is_array( $doc['@graph'] ) ? $doc['@graph'] : [];
		$kept  = [];

		foreach ( $graph as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}

			if ( self::is_article_node( $node ) ) {
				$kept[] = $node;
				continue;
			}

			$types   = self::node_types( $node );
			$suppress = false;

			foreach ( $types as $type ) {
				if ( $host_active && in_array( $type, self::SUPPRESSED_TYPES, true ) ) {
					$suppress = true;
					break;
				}
				if ( $drop_mirrors && in_array( $type, self::CONTENT_MIRROR_TYPES, true ) ) {
					$suppress = true;
					break;
				}
			}

			if ( ! $suppress ) {
				$kept[] = $node;
			}
		}

		$doc['@graph'] = array_values( $kept );
		return $doc;
	}

	/**
	 * Reconcile location fields to the live permalink (contract §5).
	 *
	 * `url` answers "where is it right now" and is refreshed on every render, so
	 * a slug change or a permalink-structure change tracks automatically. `@id`
	 * is IDENTITY and is left byte-identical — it is derived from Atlio's article
	 * UUID, not the URL, and must survive a rename.
	 *
	 * The rewrite is never persisted; it is recomputed per render.
	 *
	 * @param array<string,mixed> $doc       Validated document.
	 * @param string              $permalink Live permalink for the post.
	 * @return array<string,mixed> Document with refreshed location fields.
	 */
	public static function reconcile_urls( array $doc, string $permalink ): array {
		if ( '' === $permalink ) {
			return $doc;
		}
		$graph = isset( $doc['@graph'] ) && is_array( $doc['@graph'] ) ? $doc['@graph'] : [];

		// The article's ORIGINAL url — breadcrumb entries pointing at the same
		// post are matched against this, so unrelated crumbs stay untouched.
		$original = '';
		foreach ( $graph as $node ) {
			if ( is_array( $node ) && self::is_article_node( $node ) && isset( $node['url'] ) && is_string( $node['url'] ) ) {
				$original = $node['url'];
				break;
			}
		}

		foreach ( $graph as $index => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}

			// Article: refresh location fields when the payload carries them. Never
			// invent fields the mono did not send (contract §3 — no node-content
			// changes); `@id` remains stable identity.
			if ( self::is_article_node( $node ) && isset( $node['url'] ) && is_string( $node['url'] ) ) {
				$node['url'] = $permalink;
				if ( isset( $node['mainEntityOfPage'] ) && is_array( $node['mainEntityOfPage'] )
					&& isset( $node['mainEntityOfPage']['@id'] ) && is_string( $node['mainEntityOfPage']['@id'] ) ) {
					$node['mainEntityOfPage']['@id'] = $permalink;
				}
				$graph[ $index ] = $node;
				continue;
			}

			// BreadcrumbList: refresh only entries that point at THIS post.
			if ( in_array( 'BreadcrumbList', self::node_types( $node ), true )
				&& isset( $node['itemListElement'] ) && is_array( $node['itemListElement'] ) ) {

				foreach ( $node['itemListElement'] as $i => $crumb ) {
					if ( ! is_array( $crumb ) ) {
						continue;
					}
					if ( '' !== $original && isset( $crumb['item'] ) && is_string( $crumb['item'] ) && $crumb['item'] === $original ) {
						$crumb['item'] = $permalink;
					}
					if ( '' !== $original && isset( $crumb['url'] ) && is_string( $crumb['url'] ) && $crumb['url'] === $original ) {
						$crumb['url'] = $permalink;
					}
					$node['itemListElement'][ $i ] = $crumb;
				}
				$graph[ $index ] = $node;
			}
		}

		$doc['@graph'] = $graph;
		return $doc;
	}

	/**
	 * Encode a document for embedding inside a `<script>` element.
	 *
	 * Mirrors packages/schema-graph/src/render.ts::escapeForScript() EXACTLY (see
	 * ADR-003-C): after encoding, `<`, `>` and `&` become their JSON unicode
	 * escapes so a node value containing `</script>` cannot terminate the script
	 * element. The escapes are inside JSON string literals, so json_decode()
	 * returns the ORIGINAL characters byte-for-byte — nothing is lost.
	 *
	 * DO NOT "unify" this with AtlioSEO_Schema::encode_graph(). That sibling uses
	 * PHP's `JSON_HEX_TAG`, which emits UPPERCASE `<`/`>` and does not
	 * touch `&` at all. Both are safe against script-tag breakout, but only the
	 * lowercase `<`/`>`/`&` form here matches the platform's own
	 * renderer byte-for-byte — and byte-parity with the platform is an acceptance
	 * criterion for the PUSHED graph (SchemaGraphParityTest). The legacy augment
	 * path has no such requirement, hence two deliberately different encoders.
	 *
	 * @param array<string,mixed> $doc Document to encode.
	 * @return string Encoded JSON, or '' when encoding fails (caller emits nothing).
	 */
	public static function encode_for_script( array $doc ): string {
		$json = wp_json_encode( $doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || '' === $json ) {
			// Invalid UTF-8 slipped past validation, or the encoder failed. Never
			// emit a broken/empty block (FR-016b, AC-18).
			return '';
		}

		return str_replace(
			[ '<', '>', '&' ],
			[ '\\u003c', '\\u003e', '\\u0026' ],
			$json
		);
	}

	/**
	 * Build a kses-safe one-line summary of a stored graph, for the fix-history
	 * row. The graph BYTES never go through log_fix() (ADR-003-B) — this does.
	 *
	 * @param string|null $json Stored JSON, or null/'' when absent.
	 * @return string Summary such as `nodes=4 bytes=1832 sha256=1a2b3c4d5e6f`, or `absent`.
	 */
	public static function summarize( ?string $json ): string {
		if ( null === $json || '' === $json ) {
			return 'absent';
		}
		$decoded = json_decode( $json, true );
		$nodes   = ( is_array( $decoded ) && isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] ) )
			? count( $decoded['@graph'] )
			: 0;

		return sprintf(
			'nodes=%d bytes=%d sha256=%s',
			$nodes,
			strlen( $json ),
			substr( hash( 'sha256', $json ), 0, 12 )
		);
	}

	/**
	 * The capability set advertised to the platform so it can detect support and
	 * gate its push (FR-023).
	 *
	 * DERIVED, never hand-maintained (FR-024, ADR-003-G): each entry is proven by
	 * the method that implements it actually existing, so the advertisement cannot
	 * drift from the code the way a hard-coded boolean would. A source-scan test
	 * pins this set against the routes actually registered.
	 *
	 * @return array<string,mixed>
	 */
	public static function capabilities(): array {
		$features = [];

		if ( method_exists( __CLASS__, 'handle_push' ) ) {
			$features[] = 'receive';
		}
		if ( method_exists( __CLASS__, 'handle_bulk' ) ) {
			$features[] = 'bulk';
		}
		if ( method_exists( __CLASS__, 'render_block' ) ) {
			$features[] = 'render';
		}
		if ( method_exists( __CLASS__, 'revert' ) ) {
			$features[] = 'revert';
		}

		return [
			'schema_graph' => [
				'contract' => self::CONTRACT,
				'features' => $features,
			],
		];
	}

	// ---------------------------------------------------------------------
	// Persistence.
	// ---------------------------------------------------------------------

	/**
	 * Write a JSON string to postmeta so the PERSISTED bytes are exactly the JSON
	 * that was passed in.
	 *
	 * Core's update_metadata() applies `wp_unslash()` to the value before writing.
	 * Handing it raw JSON therefore strips one level of backslashes on the way in:
	 * a node value of `C:\path` encodes to `"C:\\path"` and is persisted as
	 * `"C:\path"`, which json_decode() then REJECTS — the whole graph silently
	 * vanishes from the page. Slashing first cancels core's unslash exactly.
	 *
	 * Found live on a real WordPress install (the unit stubs used to store values
	 * verbatim, so this was invisible in CI until the stub was made faithful).
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @param string $json     JSON payload to persist verbatim.
	 */
	private static function write_meta( int $post_id, string $meta_key, string $json ): void {
		update_post_meta( $post_id, $meta_key, wp_slash( $json ) );
	}

	/**
	 * Read the stored document for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>|null Decoded document, or null when absent/corrupt.
	 */
	public static function read( int $post_id ): ?array {
		$raw = get_post_meta( $post_id, self::META_GRAPH, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['@graph'] ) || ! is_array( $decoded['@graph'] ) ) {
			return null;
		}
		return $decoded;
	}

	/**
	 * Store a validated graph for a post, capturing the prior state so the write
	 * is revertable, and recording an audit row.
	 *
	 * Idempotent: pushing a byte-identical graph is a reported no-op that does NOT
	 * rotate the backup (so a replayed push can never destroy the revert target).
	 *
	 * Concurrency: the read-modify-write across the two postmeta keys is guarded
	 * by the same atomic add_option() claim the draft receiver uses, so two
	 * concurrent writers cannot interleave and orphan a generation (AC-17).
	 *
	 * @param int                 $post_id Target post.
	 * @param array<string,mixed> $doc     Validated document (see validate()).
	 * @param array<string,mixed> $ctx     Optional audit context: fix_id, page_url.
	 * @return array{ok:bool,status:string,code:string,message:string} Result.
	 */
	public static function store( int $post_id, array $doc, array $ctx = [] ): array {
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return [
				'ok'      => false,
				'status'  => 'error',
				'code'    => 'POST_NOT_FOUND',
				'message' => 'Target post does not exist.',
			];
		}

		// AC-18 requires rejection AT STORE TIME. validate() runs first on the live
		// receiver path, but store() is public and independently callable, so the
		// check is repeated here rather than assumed — and wp_json_encode() cannot
		// be used as the detector (it sanitises invalid UTF-8 to `?` and succeeds,
		// which is exactly how altered content was reaching postmeta). See F3 in
		// specs/007-post-verify-defect-closure/spec.md.
		if ( self::has_invalid_utf8( $doc ) ) {
			return [
				'ok'      => false,
				'status'  => 'error',
				'code'    => 'VALIDATION_SCHEMA',
				'message' => 'Schema contains invalid UTF-8.',
			];
		}

		$encoded = wp_json_encode( $doc );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			return [
				'ok'      => false,
				'status'  => 'error',
				'code'    => 'VALIDATION_SCHEMA',
				'message' => 'Schema is not encodable as JSON.',
			];
		}

		$lock_key = self::lock_option_key( $post_id );
		if ( ! self::claim_lock( $lock_key ) ) {
			return [
				'ok'      => false,
				'status'  => 'error',
				'code'    => 'WRITE_IN_FLIGHT',
				'message' => 'Another schema write for this post is in progress.',
			];
		}

		try {
			$existing = get_post_meta( $post_id, self::META_GRAPH, true );
			$existing = is_string( $existing ) ? $existing : '';

			// Idempotency is decided SEMANTICALLY (decoded document equality), never
			// by comparing JSON bytes. A byte comparison against the stored value is
			// unreliable by construction: postmeta round-trips through core's
			// wp_unslash(), so the persisted string is not guaranteed to be the exact
			// string that was handed to update_post_meta(). Comparing decoded arrays
			// is immune to any such storage-layer re-encoding, and PHP's === on
			// arrays already compares keys, order, and values recursively — which is
			// exactly "is this the same document?".
			$existing_doc = self::read( $post_id );
			if ( null !== $existing_doc && $existing_doc === $doc ) {
				// Identical push — no write, no backup rotation, no audit churn.
				return [
					'ok'      => true,
					'status'  => 'unchanged',
					'code'    => '',
					'message' => '',
				];
			}

			// Capture prior state FIRST so a failure after this point still leaves
			// a coherent, revertable pair.
			$envelope = ( '' === $existing )
				? [ 'present' => false ]
				: [
					'present' => true,
					'graph'   => $existing,
				];
			self::write_meta( $post_id, self::META_GRAPH_PREV, (string) wp_json_encode( $envelope ) );

			self::write_meta( $post_id, self::META_GRAPH, $encoded );
			self::stamp_source_modified( $post_id );

			self::audit(
				$post_id,
				self::summarize( '' === $existing ? null : $existing ),
				self::summarize( $encoded ),
				'applied',
				$ctx
			);

			return [
				'ok'      => true,
				'status'  => 'stored',
				'code'    => '',
				'message' => '',
			];
		} finally {
			delete_option( $lock_key );
		}
	}

	/**
	 * Restore the prior state of a post's schema graph (FR-021).
	 *
	 * Restores the PRIOR STATE, not merely "delete the meta": when a graph existed
	 * before the write it is restored byte-for-byte; when none existed the key is
	 * removed entirely. The revert itself is revertable — the replaced graph
	 * becomes the new backup — so a double-undo returns to the correct generation.
	 *
	 * Depends ONLY on postmeta (AC-16): pruning or losing the fix-history row can
	 * never remove the ability to undo.
	 *
	 * @param int $post_id Target post.
	 * @return array{ok:bool,restored:string,code:string,message:string} Result.
	 *         `restored` is 'graph' (prior bytes restored) or 'absent' (key removed).
	 */
	public static function revert( int $post_id ): array {
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return [
				'ok'       => false,
				'restored' => '',
				'code'     => 'POST_NOT_FOUND',
				'message'  => 'The post to restore no longer exists on this site.',
			];
		}

		$raw_prev = get_post_meta( $post_id, self::META_GRAPH_PREV, true );
		if ( ! is_string( $raw_prev ) || '' === $raw_prev ) {
			return [
				'ok'       => false,
				'restored' => '',
				'code'     => 'NO_BACKUP',
				'message'  => 'This post has no schema snapshot to restore.',
			];
		}

		$envelope = json_decode( $raw_prev, true );
		if ( ! is_array( $envelope ) || ! array_key_exists( 'present', $envelope ) ) {
			return [
				'ok'       => false,
				'restored' => '',
				'code'     => 'NO_BACKUP',
				'message'  => 'The stored schema snapshot is unreadable.',
			];
		}

		$live = get_post_meta( $post_id, self::META_GRAPH, true );
		$live = is_string( $live ) ? $live : '';

		if ( true === $envelope['present'] && isset( $envelope['graph'] ) && is_string( $envelope['graph'] ) ) {
			self::write_meta( $post_id, self::META_GRAPH, $envelope['graph'] );
			$restored = 'graph';
		} else {
			delete_post_meta( $post_id, self::META_GRAPH );
			$restored = 'absent';
		}

		// Make the revert itself revertable.
		$next = ( '' === $live )
			? [ 'present' => false ]
			: [
				'present' => true,
				'graph'   => $live,
			];
		self::write_meta( $post_id, self::META_GRAPH_PREV, (string) wp_json_encode( $next ) );

		self::audit(
			$post_id,
			self::summarize( '' === $live ? null : $live ),
			'absent' === $restored ? 'absent' : self::summarize( $envelope['graph'] ),
			'reverted',
			[ 'fix_id' => 'schema-revert:' . $post_id ]
		);

		return [
			'ok'       => true,
			'restored' => $restored,
			'code'     => '',
			'message'  => '',
		];
	}

	/**
	 * Option key for the per-post store lock.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function lock_option_key( int $post_id ): string {
		return 'atlio_schema_graph_lock_' . $post_id;
	}

	/**
	 * Atomically claim the per-post write lock, taking over a stale claim.
	 * Mirrors class-draft-receiver.php's add_option() idiom.
	 *
	 * @param string $lock_key Option key.
	 * @return bool True when the lock is held by this caller.
	 */
	private static function claim_lock( string $lock_key ): bool {
		if ( add_option( $lock_key, (string) time(), '', 'no' ) ) {
			return true;
		}

		$held = (int) get_option( $lock_key, 0 );
		if ( $held > 0 && ( time() - $held ) > self::LOCK_STALE_SECONDS ) {
			// Stale claim (a crashed writer) — take it over.
			update_option( $lock_key, (string) time() );
			return true;
		}

		return false;
	}

	/**
	 * Record the post's modification stamp at store time, so the renderer can tell
	 * whether the article has been edited away from the graph it was given (AC-15).
	 *
	 * Kept in its own `<META_GRAPH>_stamp` key rather than inside the prev-envelope
	 * because it describes the LIVE graph, not the prior one — folding it into the
	 * backup would make a revert silently restore the wrong freshness stamp.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function stamp_source_modified( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$modified = isset( $post->post_modified_gmt ) ? (string) $post->post_modified_gmt : '';
		update_post_meta( $post_id, self::META_GRAPH . '_stamp', $modified );
	}

	/**
	 * Whether the post has been edited since its graph was pushed (AC-15).
	 *
	 * @param int $post_id Post ID.
	 * @return bool True when the post is newer than the graph it carries.
	 */
	public static function is_stale( int $post_id ): bool {
		$stamp = get_post_meta( $post_id, self::META_GRAPH . '_stamp', true );
		if ( ! is_string( $stamp ) || '' === $stamp ) {
			return false; // No stamp (legacy write) — do not degrade on a guess.
		}
		$post = get_post( $post_id );
		if ( ! $post || ! isset( $post->post_modified_gmt ) ) {
			return false;
		}
		return (string) $post->post_modified_gmt > $stamp;
	}

	/**
	 * Write one fix-history audit row. Best-effort by construction — revert()
	 * never depends on it (ADR-003-B) — but never silently skipped either.
	 *
	 * @param int                 $post_id Post ID.
	 * @param string              $before  kses-safe summary of the prior graph.
	 * @param string              $after   kses-safe summary of the new graph.
	 * @param string              $status  Fix-history status.
	 * @param array<string,mixed> $ctx     Optional fix_id / page_url overrides.
	 */
	private static function audit( int $post_id, string $before, string $after, string $status, array $ctx = [] ): void {
		if ( ! class_exists( 'AtlioSEO_Fix_History' ) ) {
			return;
		}

		AtlioSEO_Fix_History::log_fix(
			[
				'fix_id'        => (string) ( $ctx['fix_id'] ?? ( 'schema-graph:' . $post_id ) ),
				'connection_id' => (string) get_option( 'atlio_seo_connection_id', '' ),
				'page_url'      => (string) ( $ctx['page_url'] ?? ( get_permalink( $post_id ) ?: '' ) ),
				'post_id'       => $post_id,
				'issue_type'    => self::ISSUE_TYPE,
				'value_before'  => $before,
				'value_applied' => $after,
				'status'        => $status,
			]
		);
	}

	// ---------------------------------------------------------------------
	// Render assembly (returns strings; NEVER echoes — ADR-003-A).
	// ---------------------------------------------------------------------

	/**
	 * Build the document to render for a post, or null when nothing should be
	 * emitted.
	 *
	 * Order of operations matters: filter for host FIRST (so a suppressed node is
	 * never reconciled or measured), then reconcile locations, then decide whether
	 * anything survives. When every node is suppressed the caller must emit NO
	 * script tag at all — not an empty `@graph` (AC-19).
	 *
	 * @param int    $post_id     Post being rendered.
	 * @param bool   $host_active Whether a host SEO plugin is active.
	 * @param string $permalink   Live permalink.
	 * @param array  $augment     Optional typeless `{@id,sameAs}` augment node.
	 * @return array<string,mixed>|null Document to encode, or null.
	 */
	public static function build_document( int $post_id, bool $host_active, string $permalink, array $augment = [] ): ?array {
		$doc = self::read( $post_id );
		if ( null === $doc ) {
			return null;
		}

		$doc = self::filter_for_host( $doc, $host_active, self::is_stale( $post_id ) );
		$doc = self::reconcile_urls( $doc, $permalink );

		$graph = isset( $doc['@graph'] ) && is_array( $doc['@graph'] ) ? $doc['@graph'] : [];

		// Append the spec-041 sameAs augment when it adds something and cannot
		// contradict what is already declared (ADR-003-E). The guard inspects the
		// POST-filter document — the set actually about to be emitted.
		if ( ! empty( $augment ) && ! self::graph_declares_same_as( $graph, (string) ( $augment['@id'] ?? '' ) ) ) {
			$graph[] = $augment;
		}

		if ( empty( $graph ) ) {
			return null;
		}

		$doc['@graph'] = array_values( $graph );
		return $doc;
	}

	/**
	 * Whether the graph already declares `sameAs` for a given entity `@id`.
	 *
	 * @param array<int,mixed> $graph Nodes about to be emitted.
	 * @param string           $id    Entity `@id` the augment node targets.
	 * @return bool
	 */
	public static function graph_declares_same_as( array $graph, string $id ): bool {
		if ( '' === $id ) {
			return false;
		}
		foreach ( $graph as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( isset( $node['@id'] ) && is_string( $node['@id'] ) && $node['@id'] === $id && isset( $node['sameAs'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build the complete `<script type="application/ld+json">…</script>` string
	 * for a post, or '' when nothing should be emitted.
	 *
	 * Returns a STRING — this class never echoes (ADR-003-A). The caller
	 * (AtlioSEO_Schema::output_schema) is the single emitter.
	 *
	 * @param int    $post_id     Post being rendered.
	 * @param bool   $host_active Whether a host SEO plugin is active.
	 * @param string $permalink   Live permalink.
	 * @param array  $augment     Optional typeless `{@id,sameAs}` augment node.
	 * @return string Script element, or '' for "emit nothing".
	 */
	public static function render_block( int $post_id, bool $host_active, string $permalink, array $augment = [] ): string {
		$doc = self::build_document( $post_id, $host_active, $permalink, $augment );
		if ( null === $doc ) {
			return '';
		}

		$json = self::encode_for_script( $doc );
		if ( '' === $json ) {
			return '';
		}

		return '<script type="application/ld+json">' . $json . '</script>';
	}

	// ---------------------------------------------------------------------
	// REST handlers.
	// ---------------------------------------------------------------------

	/**
	 * Handle a single-post pushed-graph write.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function handle_push( $request ): WP_REST_Response {
		$raw_body   = (string) $request->get_body();
		$sig_header = (string) $request->get_header( 'x_atlio_signature' );

		if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			return self::error_response( 413, 'BODY_TOO_LARGE', 'Request body exceeds the size cap.' );
		}

		$gate = self::authenticate( $request, $sig_header, 'atlio_schema_graph_nonce_' );
		if ( $gate instanceof WP_REST_Response ) {
			return $gate;
		}

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'Body is not valid JSON.' );
		}

		$post_id = isset( $data['post_id'] ) ? (int) $data['post_id'] : 0;
		if ( $post_id <= 0 ) {
			return self::error_response( 422, 'VALIDATION_SCHEMA', 'post_id is required.' );
		}

		$check = self::validate( $data['schema'] ?? null );
		if ( ! $check['ok'] ) {
			return self::error_response( 422, $check['code'], $check['message'] );
		}

		if ( ! self::is_eligible_post( $post_id ) ) {
			return self::error_response( 404, 'POST_NOT_FOUND', 'Target post is not an eligible published post.' );
		}

		$result = self::store( $post_id, $check['graph'] );
		if ( ! $result['ok'] ) {
			$status = ( 'POST_NOT_FOUND' === $result['code'] ) ? 404 : 409;
			return self::error_response( $status, $result['code'], $result['message'] );
		}

		return new WP_REST_Response(
			[
				'ok'      => true,
				'post_id' => $post_id,
				'status'  => $result['status'],
			],
			200
		);
	}

	/**
	 * Handle a bulk backfill write.
	 *
	 * Partial failure is reported honestly: `ok` is true ONLY when nothing failed,
	 * and every item carries its own status — a failed item is never rolled up as
	 * a success.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function handle_bulk( $request ): WP_REST_Response {
		$raw_body   = (string) $request->get_body();
		$sig_header = (string) $request->get_header( 'x_atlio_signature' );

		if ( strlen( $raw_body ) > self::MAX_BULK_BODY_BYTES ) {
			return self::error_response( 413, 'BODY_TOO_LARGE', 'Request body exceeds the size cap.' );
		}

		$gate = self::authenticate( $request, $sig_header, 'atlio_schema_graph_bulk_nonce_' );
		if ( $gate instanceof WP_REST_Response ) {
			return $gate;
		}

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::error_response( 400, 'VALIDATION_BODY', 'Body is not valid JSON.' );
		}

		$items = $data['items'] ?? null;
		if ( ! is_array( $items ) || empty( $items ) ) {
			return self::error_response( 422, 'VALIDATION_SCHEMA', 'items must be a non-empty array.' );
		}
		if ( count( $items ) > self::MAX_BULK_ITEMS ) {
			return self::error_response(
				422,
				'VALIDATION_SCHEMA',
				'items exceeds the ' . self::MAX_BULK_ITEMS . '-item cap.'
			);
		}

		$dry_run = ! empty( $data['dry_run'] );
		$results = [];
		$counts  = [
			'stored'    => 0,
			'unchanged' => 0,
			'failed'    => 0,
		];

		foreach ( $items as $item ) {
			$result = self::process_bulk_item( $item, $dry_run );
			$results[] = $result;

			if ( 'error' === $result['status'] ) {
				++$counts['failed'];
			} elseif ( 'unchanged' === $result['status'] ) {
				++$counts['unchanged'];
			} else {
				++$counts['stored'];
			}
		}

		return new WP_REST_Response(
			[
				'ok'        => 0 === $counts['failed'],
				'dry_run'   => $dry_run,
				'stored'    => $counts['stored'],
				'unchanged' => $counts['unchanged'],
				'failed'    => $counts['failed'],
				'results'   => $results,
			],
			200
		);
	}

	/**
	 * Validate and (unless dry-running) store one bulk item.
	 *
	 * @param mixed $item    Raw item from the payload.
	 * @param bool  $dry_run When true, report the plan and write NOTHING.
	 * @return array<string,mixed> Per-item result.
	 */
	private static function process_bulk_item( $item, bool $dry_run ): array {
		if ( ! is_array( $item ) ) {
			return [
				'post_id' => 0,
				'status'  => 'error',
				'code'    => 'VALIDATION_SCHEMA',
				'message' => 'Item must be an object.',
			];
		}

		$post_id = isset( $item['post_id'] ) ? (int) $item['post_id'] : 0;
		if ( $post_id <= 0 ) {
			return [
				'post_id' => 0,
				'status'  => 'error',
				'code'    => 'VALIDATION_SCHEMA',
				'message' => 'post_id is required.',
			];
		}

		$check = self::validate( $item['schema'] ?? null );
		if ( ! $check['ok'] ) {
			return [
				'post_id' => $post_id,
				'status'  => 'error',
				'code'    => $check['code'],
				'message' => $check['message'],
			];
		}

		if ( ! self::is_eligible_post( $post_id ) ) {
			return [
				'post_id' => $post_id,
				'status'  => 'error',
				'code'    => 'POST_NOT_FOUND',
				'message' => 'Target post is not an eligible published post.',
			];
		}

		if ( $dry_run ) {
			$existing = get_post_meta( $post_id, self::META_GRAPH, true );
			$existing = is_string( $existing ) ? $existing : '';
			$would    = ( $existing === wp_json_encode( $check['graph'] ) ) ? 'unchanged' : 'stored';

			return [
				'post_id' => $post_id,
				'status'  => $would,
				'code'    => '',
				'message' => 'dry_run — no write performed.',
			];
		}

		$stored = self::store( $post_id, $check['graph'], [ 'fix_id' => 'schema-graph-bulk:' . $post_id ] );

		return [
			'post_id' => $post_id,
			'status'  => $stored['ok'] ? $stored['status'] : 'error',
			'code'    => $stored['code'],
			'message' => $stored['message'],
		];
	}

	/**
	 * Shared authentication gate: HMAC + timestamp verification, replay guard, and
	 * the SECURITY-T5 IP-change fingerprint. Runs BEFORE any body interpretation
	 * and before any write.
	 *
	 * @param WP_REST_Request $request       Incoming request.
	 * @param string          $sig_header    Signature header value.
	 * @param string          $replay_prefix Transient prefix for this route.
	 * @return WP_REST_Response|null Response to return, or null when authenticated.
	 */
	private static function authenticate( $request, string $sig_header, string $replay_prefix ): ?WP_REST_Response {
		$sig_error = AtlioSEO_Signed_Request::verify( $request, true );
		if ( null !== $sig_error ) {
			$msg = ( 'not_configured' === $sig_error['code'] )
				? 'Plugin is not connected to SearchChamp.'
				: 'Signature does not match.';
			return self::error_response( 401, 'INVALID_SIGNATURE', $msg );
		}

		$replay_key = $replay_prefix . md5( $sig_header );
		if ( false !== get_transient( $replay_key ) ) {
			return self::error_response( 409, 'REPLAY_DETECTED', 'This request has already been processed.' );
		}
		set_transient( $replay_key, 1, AtlioSEO_Signed_Request::SKEW_SECONDS );

		$secret      = (string) get_option( AtlioSEO_Signed_Request::SECRET_OPTION, '' );
		$fingerprint = substr( hash_hmac( 'sha256', $sig_header, $secret ), 0, 8 );
		if ( class_exists( 'Atlio_Rate_Limiter' ) ) {
			Atlio_Rate_Limiter::track_ip_change( $fingerprint );
		}

		return null;
	}

	/**
	 * Whether a post may carry a rendered graph: it must exist and be published.
	 * A draft/private/trashed post must never have schema rendered publicly.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_eligible_post( int $post_id ): bool {
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return false;
		}
		return 'publish' === get_post_status( $post_id );
	}

	/**
	 * Build an invalid-result descriptor.
	 *
	 * @param string $code    Contract error code.
	 * @param string $message Human-readable reason.
	 * @return array{ok:bool,code:string,message:string,graph:array}
	 */
	private static function invalid( string $code, string $message ): array {
		return [
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
			'graph'   => [],
		];
	}

	/**
	 * Build an error response in the nested envelope this class family uses
	 * (matching class-schema-receiver.php, NOT the draft receiver's flat shape).
	 *
	 * Carries a fixed code + static message only — never the payload, never the
	 * underlying signature failure detail, never the secret.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $code    Contract error code.
	 * @param string $message Human-readable message.
	 * @return WP_REST_Response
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
