<?php
/**
 * Schema / sameAs entity engine — AUGMENT mode (spec-041 T035).
 *
 * Emits JSON-LD that AUGMENTS the host SEO plugin's @graph rather than
 * duplicating it. The positioning is honest: schema here is indexation + entity
 * hygiene + rich-results eligibility (research §4.5) — the entity `sameAs` work
 * is the citation-relevant move because it feeds the Knowledge Graph.
 *
 * Behaviour (FR-010 / FR-011, AC US3.1, SC-005):
 *   - DETECT the active host SEO plugin (Yoast / Rank Math / AIOSEO / SEOPress)
 *     via defined()/class_exists()/function_exists(), mirroring the yield logic
 *     in class-frontend-output.php (the single existing host-detection site).
 *   - AUGMENT, NEVER DUPLICATE: when a host emitter is active, this engine does
 *     NOT emit a second Organization/WebSite/BreadcrumbList/Article node. It
 *     emits ONLY a supplementary node carrying the existing Organization's `@id`
 *     and our `sameAs[]` — a JSON-LD node WITHOUT an `@type`, which schema.org
 *     consumers fold into the already-declared entity by matching `@id`
 *     (graph-by-reference merge). So the host owns the entity's `@type`/name and
 *     we only contribute `sameAs`.
 *   - When NO host emitter is active, the plugin owns the graph, so we emit a
 *     minimal *full* Organization node (with `@type`) carrying the `sameAs[]`.
 *
 * `sameAs[]` + the optional Wikidata QID come from plugin options
 * (`atlio_schema_sameas`, `atlio_schema_wikidata_qid`). Each `sameAs` is
 * validated to resolve (HTTP 200) **SaaS-side** before it is pushed to these
 * options via the spec-040 signed channel — the thin agent does NOT make N
 * outbound HTTP validations on the hot path (plan §WS4: "the 200 validation runs
 * SaaS-side and is pushed to the plugin config"). The Organization `@id` we
 * merge onto is likewise resolved SaaS-side (it knows which host is active) and
 * pushed as `atlio_schema_org_id`; it defaults to the widely-shared
 * `<home_url>#organization` convention when not supplied.
 *
 * Output discipline (plan §WS4, research §7):
 *   - Sentinel-wrap the block with HTML comment markers + a static yield-guard so
 *     the node can never be double-emitted within a single request.
 *   - `is_singular()` gate (entity/article context only).
 *   - Encode via encode_graph() before emitting inside
 *     `<script type="application/ld+json">` — do NOT `esc_html()` JSON-LD
 *     (escaping the entity references would corrupt the document). encode_graph()
 *     keeps slashes/unicode unescaped for readability but adds `JSON_HEX_TAG`,
 *     without which a `</script>` inside any graph value (e.g. a post title)
 *     closes the block early and the remainder is parsed as HTML.
 *   - Hooked LATE on wp_head (after the host's own schema emit) so consumers see
 *     the host node first and our augment node as a same-`@id` addendum.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Schema {

	/**
	 * Sentinel markers wrapping the emitted block. Together with the static
	 * yield-guard below they make double-emission within one request impossible
	 * (research §7 sentinel-wrap + yield-guard).
	 */
	private const SENTINEL_OPEN  = '<!-- Atlio SEO: schema/sameAs (augment) -->';
	private const SENTINEL_CLOSE = '<!-- /Atlio SEO: schema/sameAs -->';

	/**
	 * Sentinel markers for the PUSHED `@graph` block (spec-003 / contract CQ-10).
	 * Distinct from the augment sentinels above so a live page can be checked for
	 * which of the two paths actually rendered.
	 */
	private const SENTINEL_GRAPH_OPEN  = '<!-- Atlio SEO: schema/@graph (pushed) -->';
	private const SENTINEL_GRAPH_CLOSE = '<!-- /Atlio SEO: schema/@graph -->';

	/**
	 * Yield-guard: set the first time output_schema() emits, so a second hook
	 * firing in the same request is a no-op. Reset only via reset_guard() (tests).
	 */
	private static bool $emitted = false;

	public static function init(): void {
		// LATE on wp_head: the host SEO plugin emits its @graph first (Yoast/Rank
		// Math/AIOSEO/SEOPress all hook well before this), so our supplementary
		// same-@id node lands as an addendum, not a competing declaration.
		add_action( 'wp_head', [ __CLASS__, 'output_schema' ], PHP_INT_MAX - 1 );
	}

	/**
	 * Whether a host SEO plugin is emitting structured data on the front end.
	 *
	 * Pure / WordPress-free predicate over an explicit environment array so it is
	 * fully unit-testable (no global constant/class fiddling). The keys mirror the
	 * exact checks in class-frontend-output.php — the only other host-detection
	 * site in the plugin — so the two stay in lock-step:
	 *   - Yoast:    WPSEO_VERSION defined
	 *   - Rank Math: RANK_MATH_VERSION defined OR rank_math() function exists
	 *   - AIOSEO:   AIOSEO_VERSION defined OR All_in_One_SEO_Pack class exists
	 *   - SEOPress: SEOPRESS_VERSION defined
	 *
	 * @param array{
	 *   wpseo?:bool, rankmath?:bool, aioseo?:bool, seopress?:bool
	 * } $env Truthy flags for each detected host. Defaults to the live runtime
	 *        environment (see detect_host()).
	 * @return bool True when ANY supported host emitter is active.
	 */
	public static function host_active( array $env ): bool {
		// Delegates to the shared detector so schema, the frontend emitter, and every
		// edit surface agree on the same host set (still a pure predicate over $env).
		return AtlioSEO_SEO_Host::host_active( $env );
	}

	/**
	 * Sample the live runtime for active host SEO plugins.
	 *
	 * Thin wrapper that reads the real constants/classes/functions and hands a
	 * plain array to the pure host_active()/build_graph() core — keeping every
	 * decision branch testable without defining WordPress globals.
	 *
	 * @return array{wpseo:bool,rankmath:bool,aioseo:bool,seopress:bool}
	 */
	public static function detect_host(): array {
		// Single source of truth (class-seo-host.php). Returns the same
		// {wpseo,rankmath,aioseo,seopress} bool-array shape this method always has.
		return AtlioSEO_SEO_Host::env();
	}

	/**
	 * Expand a Wikidata QID to its canonical entity URL for `sameAs`.
	 *
	 * Pure helper. Accepts a bare QID (`Q42`), trims surrounding whitespace, and
	 * validates the `Q<digits>` shape (case-insensitive on the leading Q). Returns
	 * the canonical Knowledge-Graph-readable entity URL
	 * (`https://www.wikidata.org/wiki/Q42`) or '' when the QID is empty/malformed,
	 * so a junk option value never lands on the wire.
	 *
	 * @param string $qid Raw Wikidata QID from options (may be empty).
	 * @return string Canonical wikidata.org entity URL, or '' if invalid.
	 */
	public static function wikidata_url( string $qid ): string {
		$qid = strtoupper( trim( $qid ) );
		if ( '' === $qid || 1 !== preg_match( '/^Q[1-9][0-9]*$/', $qid ) ) {
			return '';
		}
		return 'https://www.wikidata.org/wiki/' . $qid;
	}

	/**
	 * Build the JSON-LD payload to emit, or [] when there is nothing to add.
	 *
	 * Pure / WordPress-free core (mirrors resolve_client_ip's testable shape): all
	 * environment is passed in, no option reads, no constant checks. This is the
	 * method the T034 unit tests drive.
	 *
	 * Wire shape:
	 *   - AUGMENT (a host is active): a single node WITHOUT `@type` —
	 *       { "@context":"https://schema.org", "@id":<org_id>, "sameAs":[...] }
	 *     A typeless node keyed only by `@id` is, per JSON-LD/schema.org graph
	 *     semantics, a *reference* that merges into the host's already-declared
	 *     Organization (same `@id`) — it adds `sameAs` and declares NO new
	 *     Organization/WebSite/BreadcrumbList/Article node (FR-010, SC-005).
	 *   - STANDALONE (no host): a minimal full Organization node owning the graph —
	 *       { "@context", "@type":"Organization", "@id":<org_id>,
	 *         "url":<site_url>, ("name":<name>), "sameAs":[...] }
	 *
	 * Returns [] (→ caller emits nothing) when there are no `sameAs` links to
	 * contribute — augment mode has no value to add, and an empty standalone
	 * Organization is noise.
	 *
	 * @param array{
	 *   sameas?:array<int,string>, wikidata_qid?:string,
	 *   org_id?:string, site_url?:string, name?:string
	 * } $opts Resolved option values (already SaaS-validated; see class docblock).
	 * @param bool $host_active Whether a host SEO plugin is emitting (detect_host()).
	 * @return array<string,mixed> JSON-LD node, or [] when nothing to emit.
	 */
	public static function build_graph( array $opts, bool $host_active ): array {
		$same_as = self::normalize_same_as(
			$opts['sameas'] ?? [],
			$opts['wikidata_qid'] ?? ''
		);
		$article = ( isset( $opts['article'] ) && is_array( $opts['article'] ) && ! empty( $opts['article'] ) )
			? $opts['article']
			: [];

		$org_id = trim( (string) ( $opts['org_id'] ?? '' ) );
		if ( '' === $org_id ) {
			// Fall back to the widely-shared host convention so the augment node
			// still references *an* Organization `@id` (SaaS pushes the exact host
			// `@id` in atlio_schema_org_id when it knows the active host).
			$site   = rtrim( (string) ( $opts['site_url'] ?? '' ), '/' );
			$org_id = $site . '#organization';
		}

		if ( $host_active ) {
			// AUGMENT: the host owns the Article/BreadcrumbList/Organization graph,
			// so we NEVER emit those (no double-emit). We contribute ONLY a typeless,
			// @id-keyed reference that merges `sameAs` into the host's Organization.
			// With no sameAs there is nothing to add.
			if ( empty( $same_as ) ) {
				return [];
			}
			return [
				'@context' => 'https://schema.org',
				'@id'      => $org_id,
				'sameAs'   => $same_as,
			];
		}

		// STANDALONE — the plugin owns the graph.

		// CW-published-post path: a singular post is being rendered → emit a full
		// @graph (Article + BreadcrumbList + a publisher Organization). This is the
		// minimum rich-results-eligible structured data for a clean site.
		if ( ! empty( $article ) ) {
			return self::build_standalone_graph( $opts, $org_id, $same_as, $article );
		}

		// No post context (a non-post singular / sameAs-only augmentation of the
		// site). Emit a minimal Organization ONLY when there are sameAs links —
		// an empty standalone Organization would be pure noise.
		if ( empty( $same_as ) ) {
			return [];
		}

		$node = [
			'@context' => 'https://schema.org',
			'@type'    => 'Organization',
			'@id'      => $org_id,
		];
		$url = trim( (string) ( $opts['site_url'] ?? '' ) );
		if ( '' !== $url ) {
			$node['url'] = $url;
		}
		$name = trim( (string) ( $opts['name'] ?? '' ) );
		if ( '' !== $name ) {
			$node['name'] = $name;
		}
		$node['sameAs'] = $same_as;

		return $node;
	}

	/**
	 * Build the standalone @graph for a published post on a clean (no-host) site:
	 * a publisher Organization (carrying any configured `sameAs`), the Article
	 * node, and a BreadcrumbList. Pure — every value is supplied via $opts/$article.
	 *
	 * @param array             $opts    Resolved options (site_url, name).
	 * @param string            $org_id  Resolved Organization `@id`.
	 * @param array<int,string> $same_as Clean sameAs list (may be empty).
	 * @param array{
	 *   url?:string, title?:string, date_published?:string, date_modified?:string,
	 *   image?:string, author?:string, breadcrumbs?:array<int,array{name?:string,url?:string}>
	 * } $article Article context for the current post.
	 * @return array<string,mixed> A `@graph` document.
	 */
	private static function build_standalone_graph( array $opts, string $org_id, array $same_as, array $article ): array {
		$site_url  = trim( (string) ( $opts['site_url'] ?? '' ) );
		$site_name = trim( (string) ( $opts['name'] ?? '' ) );
		$post_url  = trim( (string) ( $article['url'] ?? '' ) );

		// Publisher Organization (owns the entity; carries sameAs when configured).
		$org = [
			'@type' => 'Organization',
			'@id'   => $org_id,
		];
		if ( '' !== $site_url ) {
			$org['url'] = $site_url;
		}
		if ( '' !== $site_name ) {
			$org['name'] = $site_name;
		}
		if ( ! empty( $same_as ) ) {
			$org['sameAs'] = $same_as;
		}

		// Article.
		$page_id = ( '' !== $post_url ? $post_url : $org_id ) . '#webpage';
		$article_node = [
			'@type'            => 'Article',
			'@id'              => ( '' !== $post_url ? $post_url : $org_id ) . '#article',
			'headline'         => (string) ( $article['title'] ?? '' ),
			'mainEntityOfPage' => [ '@type' => 'WebPage', '@id' => $page_id ],
			'publisher'        => [ '@id' => $org_id ],
		];
		if ( '' !== $post_url ) {
			$article_node['url'] = $post_url;
		}
		$date_published = trim( (string) ( $article['date_published'] ?? '' ) );
		if ( '' !== $date_published ) {
			$article_node['datePublished'] = $date_published;
		}
		$date_modified = trim( (string) ( $article['date_modified'] ?? '' ) );
		if ( '' !== $date_modified ) {
			$article_node['dateModified'] = $date_modified;
		}
		$image = trim( (string) ( $article['image'] ?? '' ) );
		if ( '' !== $image ) {
			$article_node['image'] = $image;
		}
		$author = trim( (string) ( $article['author'] ?? '' ) );
		if ( '' !== $author ) {
			$article_node['author'] = [ '@type' => 'Person', 'name' => $author ];
		}

		// BreadcrumbList (positions are 1-indexed per schema.org).
		$items = [];
		$pos   = 1;
		foreach ( (array) ( $article['breadcrumbs'] ?? [] ) as $crumb ) {
			if ( ! is_array( $crumb ) ) {
				continue;
			}
			$name = trim( (string) ( $crumb['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$item = [
				'@type'    => 'ListItem',
				'position' => $pos,
				'name'     => $name,
			];
			$crumb_url = trim( (string) ( $crumb['url'] ?? '' ) );
			if ( '' !== $crumb_url ) {
				$item['item'] = $crumb_url;
			}
			$items[] = $item;
			$pos++;
		}
		$breadcrumb = [
			'@type'           => 'BreadcrumbList',
			'@id'             => ( '' !== $post_url ? $post_url : $org_id ) . '#breadcrumb',
			'itemListElement' => $items,
		];

		return [
			'@context' => 'https://schema.org',
			'@graph'   => [ $org, $article_node, $breadcrumb ],
		];
	}

	/**
	 * Normalise `sameAs`: merge the configured links with the expanded Wikidata
	 * entity URL, drop empties, de-duplicate (preserving first-seen order), and
	 * re-index. Pure helper.
	 *
	 * @param array<int,string> $links Configured sameAs URLs.
	 * @param string            $qid   Wikidata QID (expanded to a URL, prepended).
	 * @return array<int,string> Clean, de-duplicated, re-indexed sameAs list.
	 */
	private static function normalize_same_as( array $links, string $qid ): array {
		$out = [];

		// Wikidata entity URL first — it is the Knowledge-Graph anchor (FR-011).
		$wd = self::wikidata_url( $qid );
		if ( '' !== $wd ) {
			$out[] = $wd;
		}

		foreach ( $links as $link ) {
			$link = trim( (string) $link );
			if ( '' === $link ) {
				continue;
			}
			$out[] = $link;
		}

		// De-dupe, preserve order, re-index (json_encode must emit a JSON array).
		return array_values( array_unique( $out ) );
	}

	/**
	 * Resolve `sameAs[]` from the option store into a clean string list.
	 *
	 * Stored as either a real array or a newline-separated string (the admin/SaaS
	 * channel may push either); both normalise to a list of trimmed non-empty
	 * lines. Pure-ish: only reads the option, no network.
	 *
	 * @return array<int,string>
	 */
	public static function read_same_as_option(): array {
		$raw = get_option( 'atlio_schema_sameas', [] );

		if ( is_array( $raw ) ) {
			$lines = $raw;
		} else {
			$lines = preg_split( '/[\r\n]+/', (string) $raw ) ?: [];
		}

		$out = [];
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * wp_head callback — gate, build, sentinel-wrap, and emit the JSON-LD.
	 */
	public static function output_schema(): void {
		// Yield-guard: never emit twice in one request.
		if ( self::$emitted ) {
			return;
		}

		// Entity/article context only.
		if ( ! is_singular() ) {
			return;
		}

		$host        = self::detect_host();
		$host_active = self::host_active( $host );

		// ------------------------------------------------------------------
		// PUSHED GRAPH TAKES PRECEDENCE (contract §2, ADR-003-E).
		//
		// When Atlio has pushed a per-article `@graph` for this post, it is the
		// richer and more accurate document, so it OWNS the output and the
		// standalone graph below is skipped entirely. Without this, a clean
		// (no-host) site would double-emit an Article/Organization — one node
		// built live by build_standalone_graph(), one from the pushed payload —
		// which is exactly the overlap the contract flags as the open question
		// this feature had to close. Exactly one ld+json block, always.
		// ------------------------------------------------------------------
		$pushed = self::pushed_graph_block( $host_active );
		if ( '' !== $pushed ) {
			self::$emitted = true;

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SENTINEL_GRAPH_OPEN is a private class constant holding a fixed HTML comment; escaping it would render it as visible page text.
			echo "\n" . self::SENTINEL_GRAPH_OPEN . "\n";
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A complete <script type="application/ld+json"> element built by AtlioSEO_Schema_Graph::render_block(); JSON-LD must NOT be esc_html'd (that would corrupt the document), and that method performs the context-correct escaping (< > & => their JSON unicode escapes), unit-tested against script-tag breakout with a byte-exact json_decode round-trip.
			echo $pushed . "\n";
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SENTINEL_GRAPH_CLOSE is a private class constant holding a fixed HTML comment; see above.
			echo self::SENTINEL_GRAPH_CLOSE . "\n";
			return;
		}

		$data = self::build_graph(
			[
				'sameas'       => self::read_same_as_option(),
				'wikidata_qid' => (string) get_option( 'atlio_schema_wikidata_qid', '' ),
				'org_id'       => (string) get_option( 'atlio_schema_org_id', '' ),
				'site_url'     => home_url( '/' ),
				'name'         => (string) get_bloginfo( 'name' ),
				// Post context for the Article + BreadcrumbList nodes (standalone,
				// no-host only — build_graph ignores it when a host is active).
				'article'      => self::current_article_context(),
			],
			$host_active
		);

		if ( empty( $data ) ) {
			return; // No sameAs to contribute — stay silent.
		}

		// Mark emitted BEFORE echo so a re-entrant hook can't slip a second copy.
		self::$emitted = true;

		$json = self::encode_graph( $data );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SENTINEL_OPEN is a private class constant holding a fixed HTML comment; escaping it would render it as visible page text.
		echo "\n" . self::SENTINEL_OPEN . "\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD must NOT be esc_html'd (that would corrupt the document); encode_graph() performs the context-correct escaping and is unit-tested against script-tag breakout.
		echo '<script type="application/ld+json">' . $json . '</script>' . "\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SENTINEL_CLOSE is a private class constant holding a fixed HTML comment; see above.
		echo self::SENTINEL_CLOSE . "\n";
	}

	/**
	 * PURE. Encode the graph for embedding inside an inline
	 * `<script type="application/ld+json">` block.
	 *
	 * JSON-LD must not be HTML-escaped — `esc_html()` would corrupt the document.
	 * The correct escaping for this context is done inside the JSON itself:
	 *
	 * - `JSON_HEX_TAG` turns `<` and `>` into `<` / `>`. Without it, any
	 *   graph value containing the literal text `</script>` closes the block early
	 *   and everything after it is parsed as HTML. That is reachable: the graph
	 *   carries `get_bloginfo('name')` and, via current_article_context(), the post
	 *   title and breadcrumb names — so any user who can set a post title could
	 *   inject markup into every page rendering that post. `JSON_UNESCAPED_SLASHES`
	 *   is what removed the accidental protection (PHP escapes `/` as `\/` by
	 *   default, which alone defeats `</script>`), so it must not be used here
	 *   without `JSON_HEX_TAG`.
	 * - `JSON_HEX_AMP` is defence in depth for the case where this string is ever
	 *   re-embedded somewhere `&` is entity-decoded.
	 * - U+2028 / U+2029 are valid in JSON but are line terminators to a JavaScript
	 *   parser, so they are escaped explicitly; `JSON_UNESCAPED_UNICODE` would
	 *   otherwise emit them raw.
	 *
	 * All four escapes are transparent to JSON-LD consumers: `<` decodes back
	 * to `<`, so the parsed graph is byte-identical in meaning.
	 *
	 * @param array $data The assembled graph.
	 * @return string JSON safe to place between <script> tags.
	 */
	public static function encode_graph( array $data ): string {
		$json = (string) wp_json_encode(
			$data,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
		);

		// Escape (do not strip) the raw JS line terminators, so the DECODED value is
		// unchanged. The replacements below are the six-character JSON escape
		// sequences \u2028 / \u2029, not the characters themselves.
		return str_replace(
			[ "\u{2028}", "\u{2029}" ],
			[ '\\u2028', '\\u2029' ],
			$json
		);
	}

	/**
	 * Assemble the Article/BreadcrumbList context for the post currently being
	 * rendered, or [] when there is none. Published singular content ONLY — a
	 * draft/preview or a non-post request emits no Article schema. Reads the live
	 * post via core functions; build_standalone_graph() does the pure shaping.
	 *
	 * @return array<string,mixed>
	 */
	private static function current_article_context(): array {
		if ( ! is_singular() ) {
			return [];
		}
		$post_id = (int) get_the_ID();
		if ( $post_id <= 0 ) {
			return [];
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return [];
		}
		// Published content only — never emit Article schema for a draft/preview.
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return [];
		}

		$url   = (string) ( get_permalink( $post_id ) ?: '' );
		$title = (string) get_the_title( $post_id );

		$ctx = [
			'url'         => $url,
			'title'       => $title,
			'breadcrumbs' => [
				[ 'name' => ( (string) get_bloginfo( 'name' ) ) ?: 'Home', 'url' => home_url( '/' ) ],
				[ 'name' => $title, 'url' => $url ],
			],
		];

		$pub = get_post_time( 'U', true, $post );
		if ( $pub ) {
			$ctx['date_published'] = gmdate( 'c', (int) $pub );
		}
		if ( function_exists( 'get_post_modified_time' ) ) {
			$mod = get_post_modified_time( 'U', true, $post );
			if ( $mod ) {
				$ctx['date_modified'] = gmdate( 'c', (int) $mod );
			}
		}

		$author_id = (int) ( $post->post_author ?? 0 );
		if ( $author_id > 0 ) {
			$author = (string) get_the_author_meta( 'display_name', $author_id );
			if ( '' !== $author ) {
				$ctx['author'] = $author;
			}
		}

		$thumb_id = (int) get_post_thumbnail_id( $post );
		if ( $thumb_id > 0 ) {
			$img = (string) ( wp_get_attachment_url( $thumb_id ) ?: '' );
			if ( '' !== $img ) {
				$ctx['image'] = $img;
			}
		}

		return $ctx;
	}

	/**
	 * Build the pushed-`@graph` script block for the post being rendered, or ''
	 * when there is none (or nothing survives host suppression).
	 *
	 * Delegates every decision to AtlioSEO_Schema_Graph — this method only
	 * resolves the live WordPress context (post id, permalink, configured
	 * `sameAs`). Guarded with class_exists so the emitter degrades cleanly if the
	 * graph class is ever absent.
	 *
	 * @param bool $host_active Whether a host SEO plugin is emitting.
	 * @return string Script element, or '' to fall through to the legacy path.
	 */
	private static function pushed_graph_block( bool $host_active ): string {
		if ( ! class_exists( 'AtlioSEO_Schema_Graph' ) ) {
			return '';
		}

		$post_id = (int) get_the_ID();
		if ( $post_id <= 0 ) {
			return '';
		}

		// Published content only — never expose a draft/private post's schema.
		if ( ! AtlioSEO_Schema_Graph::is_eligible_post( $post_id ) ) {
			return '';
		}

		$permalink = (string) ( get_permalink( $post_id ) ?: '' );

		return AtlioSEO_Schema_Graph::render_block(
			$post_id,
			$host_active,
			$permalink,
			self::same_as_augment_node()
		);
	}

	/**
	 * The typeless `{@id, sameAs}` reference node contributed alongside a pushed
	 * graph (ADR-003-E), or [] when there is nothing to contribute.
	 *
	 * This preserves the shipped spec-041 `sameAs` behaviour for posts that now
	 * carry a pushed graph — dropping it would silently delete a working feature.
	 * It is a typeless reference that JSON-LD merges into the already-declared
	 * Organization by `@id`; it declares no new entity and adds no content about
	 * the article, so contract §7's "never add a node the mono didn't send" (an
	 * anti-spam rule about fabricated FAQ/author/HowTo content) is not engaged.
	 * AtlioSEO_Schema_Graph::build_document() drops it if the graph already
	 * declares `sameAs` for the same `@id`.
	 *
	 * No `@context` here — the enclosing document already carries it.
	 *
	 * @return array<string,mixed>
	 */
	private static function same_as_augment_node(): array {
		$same_as = self::normalize_same_as(
			self::read_same_as_option(),
			(string) get_option( 'atlio_schema_wikidata_qid', '' )
		);
		if ( empty( $same_as ) ) {
			return [];
		}

		$org_id = trim( (string) get_option( 'atlio_schema_org_id', '' ) );
		if ( '' === $org_id ) {
			$org_id = rtrim( (string) home_url( '/' ), '/' ) . '#organization';
		}

		return [
			'@id'    => $org_id,
			'sameAs' => $same_as,
		];
	}

	/**
	 * Reset the yield-guard. Test-only seam (the guard is process-static, so a
	 * test exercising output_schema() twice must clear it between cases).
	 */
	public static function reset_guard(): void {
		self::$emitted = false;
	}
}
