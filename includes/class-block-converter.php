<?php
/**
 * Atlio SEO Block Converter — sanitized article HTML → native Gutenberg block
 * grammar (spec — WP publish "native blocks" chunk).
 *
 * WHY (live evidence): the draft receiver stored raw HTML as `post_content`, so
 * the block parser wrapped the WHOLE article in a single `core/freeform`
 * (Classic) block (verified live on posts 877 / 91). This converter turns the
 * article into REAL, delimiter-annotated blocks (`<!-- wp:paragraph -->…`), so
 * `wp.data.select('core/block-editor').getBlocks()` returns many typed native
 * blocks and NO `core/freeform`. It is wired into AtlioSEO_Draft_Receiver AFTER
 * media processing, so each inline `<img>` already points at a sideloaded
 * WP-media URL; images are emitted as `core/image` bound to the real attachment
 * id (resolved from AtlioSEO_Media_Handler::last_media_map() or a `wp-image-<id>`
 * class), so the block references the media library rather than a bare URL.
 *
 * BYTE-STABILITY: the serialized markup mirrors WordPress core's own block
 * serializer output (canonical `<!-- wp:… -->` delimiters + the exact inner
 * HTML each block's `save()` emits), so opening the post in Gutenberg and
 * re-saving does NOT trip block validation ("this block contains unexpected or
 * invalid content") — no recovery, no corruption.
 *
 * PART B — builder guard: detect_builder() reports whether a target post is
 * owned by a page builder (Elementor / Bricks / Divi / Beaver / WPBakery /
 * SiteOrigin). The receiver consults it BEFORE overwriting an existing post's
 * layout so a builder-managed page is never clobbered (fail closed).
 *
 * Pure + dependency-light: only DOMDocument (libxml) + the WP escaping helpers.
 * On ANY parse failure it returns the input HTML unchanged — content is never
 * lost, only (at worst) left as the pre-existing single freeform block.
 *
 * @package Atlio_SEO
 * @since 0.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Block_Converter {

	/**
	 * Post-meta keys that mark a page-builder-owned layout. Elementor + Bricks
	 * are matched precisely (their canonical content/mode keys); a handful of
	 * other common builders round out the "and similar" coverage. Kept in sync
	 * with AtlioSEO_Content_Extractor's builder keys.
	 *
	 * @var array<string,string> meta_key => human builder label.
	 */
	private const OTHER_BUILDER_META = [
		'_et_pb_use_builder'  => 'Divi',          // value 'on'
		'_fl_builder_enabled' => 'Beaver Builder', // truthy
		'_wpb_vc_js_status'   => 'WPBakery',       // 'true'
		'panels_data'         => 'SiteOrigin',     // non-empty
	];

	/**
	 * Convert a sanitized HTML article body into native Gutenberg block grammar.
	 *
	 * @param string             $html      The (already wp_kses_post'd) article body.
	 * @param array<string,int>  $media_map url => attachment-id map (from the media
	 *                                      handler) used to bind core/image blocks
	 *                                      to their sideloaded media library ids.
	 * @return string Serialized block markup, or the input unchanged on parse failure.
	 */
	public static function convert( string $html, array $media_map = [], string $post_title = '' ): string {
		$trimmed = trim( $html );
		if ( '' === $trimmed ) {
			return $html;
		}

		try {
			$root = self::parse_root( $trimmed );
		} catch ( \Throwable $e ) {
			return $html; // never lose content — fall back to the raw body.
		}
		if ( null === $root ) {
			return $html;
		}

		// PART E (WP-07) — drop a leading H1 that merely REPEATS the post title.
		// The content generator prepends `<h1>{title}</h1>` to every body, so after
		// PART D demoted it the rendered page showed the headline TWICE: the theme's
		// H1 plus an identical H2 directly beneath it. Demoting fixed the SEO half
		// (exactly one H1) and left the visible half. Stripping is title-aware and
		// scoped to the FIRST heading only, so a genuine mid-article heading that
		// happens to echo the title is untouched.
		try {
			self::strip_leading_title_h1( $root, $post_title );
		} catch ( \Throwable $e ) {
			// Never lose content over this — fall through with the tree as-is.
			$root = self::parse_root( $trimmed ) ?? $root;
		}

		// PART C — normalise residual citation syntax in body TEXT into real
		// anchors BEFORE any block is serialized, so every serializer (paragraph,
		// list-item, quote, table…) inherits the fix without knowing about it.
		// A contract-compliant body (real <a href>, no literal tokens) is left
		// byte-identical — this is a no-op on the current production path.
		try {
			self::normalize_citations( $root );
		} catch ( \Throwable $e ) {
			// Never lose content over a normalisation failure — carry on with the
			// un-normalised tree (worst case: today's v0.4.3 behaviour).
			$root = self::parse_root( $trimmed ) ?? $root;
		}

		$blocks = [];
		foreach ( iterator_to_array( $root->childNodes ) as $node ) {
			$block = self::node_to_block( $node, $media_map );
			if ( '' !== $block ) {
				$blocks[] = $block;
			}
		}

		if ( empty( $blocks ) ) {
			return $html;
		}

		// Top-level blocks are joined by a blank line, exactly as the editor saves.
		return implode( "\n\n", $blocks );
	}

	/**
	 * Detect whether $post_id is owned by a page builder. Returns the builder's
	 * human label (e.g. 'Elementor', 'Bricks') or '' when none is detected.
	 *
	 * A brand-new Atlio post carries only the plugin's own meta, so this returns
	 * '' for it — NEW posts are unaffected. It fires only when the receiver is
	 * about to overwrite an EXISTING, builder-managed layout.
	 *
	 * @param int $post_id Target post.
	 * @return string Builder label, or '' when no builder owns the post.
	 */
	public static function detect_builder( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		// Elementor — the layout tree (_elementor_data) or the edit-mode flag.
		$ele_data = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_string( $ele_data ) && self::is_meaningful( $ele_data ) ) {
			return 'Elementor';
		}
		if ( 'builder' === (string) get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return 'Elementor';
		}

		// Bricks — the canonical content key OR any other non-empty _bricks_* meta.
		$all = get_post_meta( $post_id );
		if ( is_array( $all ) ) {
			foreach ( $all as $key => $value ) {
				if ( 0 !== strpos( (string) $key, '_bricks_' ) ) {
					continue;
				}
				$scalar = is_array( $value ) ? (string) reset( $value ) : (string) $value;
				if ( self::is_meaningful( $scalar ) ) {
					return 'Bricks';
				}
			}
		}

		// Other common builders (best-effort "and similar" coverage).
		foreach ( self::OTHER_BUILDER_META as $key => $label ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( '_et_pb_use_builder' === $key ) {
				if ( 'on' === $value ) {
					return $label;
				}
				continue;
			}
			if ( is_array( $value ) ? ! empty( $value ) : self::is_meaningful( (string) $value ) ) {
				// A 'false'/'0' string is not an active builder marker.
				if ( in_array( strtolower( (string) $value ), [ 'false', '0' ], true ) ) {
					continue;
				}
				return $label;
			}
		}

		return '';
	}

	/**
	 * Whether a meta string is a real, non-empty builder payload (not '', '[]',
	 * '{}', or whitespace).
	 */
	private static function is_meaningful( string $value ): bool {
		$v = trim( $value );
		return '' !== $v && '[]' !== $v && '{}' !== $v;
	}

	/**
	 * Parse an HTML fragment and return the element whose child nodes are the
	 * top-level blocks (the document `<body>`). Uses a UTF-8 prolog so DOMDocument
	 * does not mangle multibyte text.
	 *
	 * REV1-07: the previous implementation wrapped the fragment in a sentinel
	 * `<div id="atlio-blocks-root">` and iterated that wrapper's children. But
	 * `wp_kses_post` does NOT balance tags, so a single stray `</div>` in the LLM
	 * HTML closed the sentinel wrapper EARLY — libxml then reparented everything
	 * after it as siblings of the wrapper (direct `<body>` children), and those
	 * blocks were dropped silently. Iterating the `<body>`'s children directly
	 * removes the fragile sentinel entirely: an unmatched close tag is simply
	 * discarded by the HTML parser while every real top-level element survives as
	 * a direct `<body>` child, so no block can vanish.
	 *
	 * @param string $html Fragment.
	 * @return \DOMElement|null
	 */
	private static function parse_root( string $html ): ?\DOMElement {
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = $doc->loadHTML(
			'<?xml encoding="UTF-8">' . $html,
			LIBXML_NOERROR | LIBXML_NOWARNING
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		if ( ! $ok ) {
			return null;
		}

		$body = $doc->getElementsByTagName( 'body' )->item( 0 );

		return $body instanceof \DOMElement ? $body : null;
	}

	/**
	 * Map a single top-level DOM node to its serialized block markup ('' to skip,
	 * e.g. a whitespace-only text node).
	 *
	 * @param \DOMNode           $node
	 * @param array<string,int>  $media_map
	 * @return string
	 */
	private static function node_to_block( \DOMNode $node, array $media_map ): string {
		// Bare text at the top level: whitespace is dropped; real text becomes a
		// paragraph so no content is lost.
		if ( XML_TEXT_NODE === $node->nodeType ) {
			$text = trim( (string) $node->textContent );
			return '' === $text ? '' : self::paragraph_block( esc_html( $text ) );
		}

		if ( ! ( $node instanceof \DOMElement ) ) {
			return ''; // comments / PIs — nothing to emit.
		}

		$tag = strtolower( $node->tagName );

		switch ( $tag ) {
			case 'h1':
				// PART D — the article body must not carry an H1 when the theme
				// already renders the post title as one (verified live: 2 identical
				// H1s on every fleet site, v0.4.3). Demote to H2, matching the
				// platform's own demoteBodyH1() semantics EXACTLY so the two
				// implementations cannot drift. Headless themes that do not render
				// the title opt out via atlio_seo_preserve_body_h1.
				return self::heading_block( self::body_h1_level(), self::inner_html( $node ), self::heading_attrs_from_node( $node ) );

			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				return self::heading_block( (int) substr( $tag, 1 ), self::inner_html( $node ), self::heading_attrs_from_node( $node ) );

			case 'p':
				return self::paragraph_or_image( $node, $media_map );

			case 'figure':
				return self::figure_block( $node, $media_map );

			case 'img':
				$img = self::image_block( $node, $media_map );
				return '' !== $img ? $img : self::paragraph_block( self::inner_html( $node ) );

			case 'ul':
			case 'ol':
				return self::list_block( $node );

			case 'blockquote':
				return self::quote_block( $node, $media_map );

			case 'table':
				return self::table_block( $node );

			case 'pre':
				return self::code_block( $node );

			case 'hr':
				return self::separator_block();

			default:
				// Unknown block-level element (div, section, …): keep it verbatim in
				// a core/html block so its markup survives untouched.
				return self::html_block( self::outer_html( $node ) );
		}
	}

	/**
	 * A `<p>` that wraps ONLY an image (with a real src) becomes a core/image
	 * block; otherwise a normal paragraph (an inline image inside prose stays
	 * inline in the paragraph).
	 */
	private static function paragraph_or_image( \DOMElement $node, array $media_map ): string {
		$img = self::sole_image_child( $node );
		if ( null !== $img ) {
			$block = self::image_block( $img, $media_map );
			if ( '' !== $block ) {
				return $block;
			}
		}
		return self::paragraph_block( self::inner_html( $node ) );
	}

	/**
	 * A `<figure>` → core/image when it wraps an `<img>` (with optional
	 * `<figcaption>`), core/table when it wraps a `<table>`, else a core/html
	 * passthrough.
	 */
	private static function figure_block( \DOMElement $node, array $media_map ): string {
		$img = self::first_child_tag( $node, 'img' );
		if ( $img instanceof \DOMElement ) {
			$caption = self::first_child_tag( $node, 'figcaption' );
			$cap_html = $caption instanceof \DOMElement ? self::inner_html( $caption ) : '';
			$block   = self::image_block( $img, $media_map, $cap_html );
			if ( '' !== $block ) {
				return $block;
			}
		}
		$table = self::first_child_tag( $node, 'table' );
		if ( $table instanceof \DOMElement ) {
			return self::table_block( $table );
		}
		return self::html_block( self::outer_html( $node ) );
	}

	// --- PART E: leading title-H1 removal (WP-07) ----------------------------

	/**
	 * Normalise heading/title text for comparison: decode entities, drop markup,
	 * collapse whitespace, casefold.
	 *
	 * Must stay semantically identical to the platform's `normalizeHeadingText()`
	 * in `packages/text-safety/src/content-meta.ts` — the two halves decide the same
	 * question on the same content, and a divergence means one side strips while the
	 * other demotes. Pure.
	 *
	 * @param string $text Raw text or markup.
	 * @return string
	 */
	public static function normalize_heading_text( string $text ): string {
		$plain = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Normalise the punctuation a generator commonly swaps (curly vs straight).
		$plain = strtr( $plain, [ '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-' ] );
		$plain = preg_replace( '/\s+/u', ' ', $plain ) ?? $plain;
		return trim( function_exists( 'mb_strtolower' ) ? mb_strtolower( $plain, 'UTF-8' ) : strtolower( $plain ) );
	}

	/**
	 * Remove the body's FIRST heading when it is an `<h1>` whose text merely repeats
	 * the post title.
	 *
	 * Deliberately narrow:
	 *   - only the first heading element is considered (the generator's artifact),
	 *   - only `h1` (a real `h2` section heading is never touched),
	 *   - only on an exact normalised match against a NON-EMPTY title,
	 *   - and only when the body H1 is not being preserved for a headless theme
	 *     (`atlio_seo_preserve_body_h1`) — if the theme does not render the title,
	 *     the body H1 is the ONLY headline and removing it would lose the heading.
	 *
	 * With no title supplied the behaviour is unchanged (PART D demotes), so any
	 * caller that does not pass one keeps today's semantics.
	 *
	 * @param \DOMNode $root        Body root.
	 * @param string   $post_title  The post title, if known.
	 * @return void
	 */
	private static function strip_leading_title_h1( \DOMNode $root, string $post_title ): void {
		if ( '' === trim( $post_title ) ) {
			return;
		}
		// A headless theme keeping its body H1 must keep the heading itself.
		if ( 1 === self::body_h1_level() ) {
			return;
		}

		$target = self::normalize_heading_text( $post_title );
		if ( '' === $target ) {
			return;
		}

		foreach ( iterator_to_array( $root->childNodes ) as $node ) {
			if ( ! ( $node instanceof \DOMElement ) ) {
				continue;
			}
			$tag = strtolower( $node->tagName );
			if ( ! preg_match( '/^h[1-6]$/', $tag ) ) {
				continue; // skip leading prose/images; keep looking for the FIRST heading.
			}
			// The first heading in the body. Strip it only if it is an H1 echoing the title.
			if ( 'h1' === $tag && self::normalize_heading_text( self::inner_html( $node ) ) === $target ) {
				// …but never strip it to NOTHING. If the title H1 is the body's only
				// content, removing it empties the tree, convert() hits its
				// never-lose-content fallback and returns the RAW html — which both
				// keeps the duplicate heading AND loses block conversion. Demote
				// instead (PART D), which is the better of the two outcomes.
				if ( self::has_other_content( $node ) ) {
					$node->parentNode->removeChild( $node );
				}
			}
			return; // first heading examined either way — never look further.
		}
	}

	/**
	 * Does the body carry anything besides this node? Whitespace-only text nodes
	 * do not count. Pure.
	 *
	 * @param \DOMNode $node The candidate node.
	 * @return bool
	 */
	private static function has_other_content( \DOMNode $node ): bool {
		foreach ( iterator_to_array( $node->parentNode->childNodes ) as $sibling ) {
			if ( $sibling === $node ) {
				continue;
			}
			if ( $sibling instanceof \DOMElement ) {
				return true;
			}
			if ( '' !== trim( (string) $sibling->textContent ) ) {
				return true;
			}
		}
		return false;
	}

	// --- PART D: body-H1 policy ----------------------------------------------

	/**
	 * Option + filter name controlling whether a body `<h1>` survives.
	 */
	const PRESERVE_H1_OPTION = 'atlio_seo_preserve_body_h1';

	/**
	 * The heading level a body `<h1>` is emitted at: 2 (demoted, the default) or
	 * 1 (preserved, for headless themes that do not render the post title).
	 *
	 * Demotion — rather than removal — is deliberate: it matches the platform's
	 * demoteBodyH1() byte-for-byte in intent, keeps the heading (and therefore the
	 * document outline and any anchor links into it) intact, and is idempotent
	 * when a body has ALREADY been demoted platform-side.
	 *
	 * @return int 1 or 2.
	 */
	private static function body_h1_level(): int {
		$preserve = (bool) get_option( self::PRESERVE_H1_OPTION, false );

		/**
		 * Filter whether an article body's `<h1>` is preserved at level 1.
		 *
		 * Default false — the body H1 is demoted to `<h2>` so the rendered page has
		 * exactly one H1 (the theme's post title). Return true for a headless /
		 * decoupled theme that does NOT render the post title itself.
		 *
		 * @param bool $preserve Whether to keep the body H1 at level 1.
		 */
		$preserve = (bool) apply_filters( self::PRESERVE_H1_OPTION, $preserve );

		return $preserve ? 1 : 2;
	}

	// --- PART C: citation normalisation --------------------------------------

	/**
	 * A literal `[Source: <url>]` / `[Sources: …]` / `[Citation: …]` marker. Matches
	 * the platform's stripCitationMarkers() vocabulary exactly, so the two agree on
	 * what a citation token IS — they only differ in what they DO with it (the
	 * platform deletes; the plugin renders it as a link).
	 *
	 * ReDoS-safe: a single negated class with no nested quantifier — linear time on
	 * a long unterminated `[` run.
	 */
	const CITATION_TOKEN_RE = '/\[[ \t]*(?:sources?|citations?)[ \t]*:[ \t]*([^\]]+?)[ \t]*\]/i';

	/**
	 * A residual markdown link `[label](url)`. The label class EXCLUDES brackets so
	 * a nested-bracket label declines to match rather than mis-parsing.
	 *
	 * The URL permits BALANCED single-level parens. It originally excluded parens
	 * outright ("so it cannot run past the closing paren"), which was ReDoS-safe but
	 * silently declined to match the most commonly cited URL shapes on the web —
	 * Wikipedia disambiguation (`…/Espresso_(coffee)`) and Microsoft Learn
	 * (`…format(v=vs.110)`). A declined match means the whole `[label](url)` token
	 * survives into the published post as LITERAL markdown text, which is exactly
	 * what SC-001 forbids (found live on the QA fleet, v0.9.6). It also hid
	 * unsafe-scheme links from the scheme check, so `[x](javascript:alert(1))` kept
	 * its payload as visible text instead of degrading to the bare label per FR-004.
	 *
	 * ReDoS safety is preserved by the ATOMIC group `(?>…)`: the alternation can
	 * never backtrack into itself, so a long unterminated `a(b(a(b…` run fails in
	 * linear time (measured: 20k-char adversarial inputs in <1 ms). Keep the atomic
	 * group — dropping it reintroduces catastrophic backtracking. Nesting is one
	 * level deep by construction, which covers every real URL shape.
	 *
	 * Capture-group COUNT is load-bearing: buildCitationSegments() splices this
	 * pattern into a combined regex and reads groups 2/3 by position, so the URL
	 * must stay exactly ONE capturing group (the inner groups are non-capturing).
	 */
	const MD_LINK_RE = '/\[([^\[\]]+)\]\([ \t]*((?>(?:[^()\s]+|\([^()\s]*\))+))[ \t]*\)/';

	/**
	 * Element names whose SUBTREE is never rewritten: an existing anchor (no
	 * double-linkifying) and code/pre (a code sample showing `[Source: …]` or
	 * markdown syntax must stay verbatim).
	 */
	const CITATION_SKIP_ANCESTORS = [ 'a', 'code', 'pre' ];

	/**
	 * The CSS hook every generated citation anchor carries.
	 */
	const CITATION_CLASS = 'atlio-citation';

	/**
	 * Rewrite residual citation syntax in body TEXT into real anchors.
	 *
	 * WHY (live evidence, 2026-07-26): published on plugin v0.4.3 across all five
	 * fleet sites, a body carrying `[Source: https://…]` or `[label](https://…)`
	 * rendered those tokens as LITERAL VISIBLE TEXT — in the article, in the search
	 * snippet, and in AI-crawler extractions. The production platform strips /
	 * converts both before sending, but the plugin is separately versioned and
	 * installed on customer sites, so platform↔plugin skew is permanent and the
	 * plugin had no guard of its own.
	 *
	 * Operates on TEXT NODES ONLY. Attribute values are therefore structurally
	 * unreachable, and `__ATLIO_IMG_n__` media placeholders (which live in `src`
	 * attributes and contain no brackets) can never match.
	 *
	 * Node lists are snapshotted with iterator_to_array() BEFORE mutation — a live
	 * DOMNodeList silently skips nodes when the tree is edited mid-iteration, which
	 * is exactly the class of bug REV1-07 already cost this file.
	 *
	 * @param \DOMElement $root Body element whose subtree is normalised in place.
	 * @return void
	 */
	private static function normalize_citations( \DOMElement $root ): void {
		$doc = $root->ownerDocument;
		if ( ! $doc instanceof \DOMDocument ) {
			return;
		}

		$xpath = new \DOMXPath( $doc );
		$nodes = $xpath->query( './/text()', $root );
		if ( false === $nodes ) {
			return;
		}

		// Snapshot BEFORE mutating the tree (see the docblock).
		foreach ( iterator_to_array( $nodes ) as $text_node ) {
			if ( ! $text_node instanceof \DOMText ) {
				continue;
			}
			if ( self::has_skipped_ancestor( $text_node ) ) {
				continue;
			}
			self::rewrite_text_node( $text_node );
		}
	}

	/**
	 * True when any ancestor of $node is an element whose subtree must be left
	 * verbatim (an existing `<a>`, or `<code>`/`<pre>`).
	 *
	 * Uses the real ancestor CHAIN rather than a regex lookaround, so nesting depth
	 * and interleaved inline markup cannot defeat it.
	 *
	 * @param \DOMNode $node Starting node.
	 * @return bool
	 */
	private static function has_skipped_ancestor( \DOMNode $node ): bool {
		for ( $p = $node->parentNode; $p instanceof \DOMElement; $p = $p->parentNode ) {
			if ( in_array( strtolower( $p->tagName ), self::CITATION_SKIP_ANCESTORS, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace every citation token / markdown link inside one text node with the
	 * corresponding nodes, splicing them into the parent in the original order.
	 *
	 * @param \DOMText $text_node The node to rewrite (replaced in place when it matches).
	 * @return void
	 */
	private static function rewrite_text_node( \DOMText $text_node ): void {
		$text   = (string) $text_node->nodeValue;
		$parent = $text_node->parentNode;
		if ( '' === $text || ! $parent instanceof \DOMNode ) {
			return;
		}
		// Cheap bail-out: no '[' means nothing can match (the overwhelmingly common
		// case on a contract-compliant body, keeping this pass effectively free).
		if ( false === strpos( $text, '[' ) ) {
			return;
		}

		$doc      = $text_node->ownerDocument;
		$segments = self::split_citations( $text );
		if ( null === $segments ) {
			return; // nothing matched — leave the node untouched (byte-identical).
		}

		$fragment = $doc->createDocumentFragment();
		foreach ( $segments as $segment ) {
			if ( 'text' === $segment['type'] ) {
				if ( '' !== $segment['text'] ) {
					$fragment->appendChild( $doc->createTextNode( $segment['text'] ) );
				}
				continue;
			}
			$fragment->appendChild( self::citation_anchor( $doc, $segment['label'], $segment['url'] ) );
		}

		$parent->replaceChild( $fragment, $text_node );
	}

	/**
	 * Split raw text into an ordered list of `text` and `link` segments.
	 *
	 * Both patterns are applied in ONE left-to-right pass over a combined
	 * alternation so a given span is never processed twice and ordering is exact.
	 *
	 * Returns null when nothing matched, so the caller can leave the node — and
	 * therefore the serialized bytes — completely untouched.
	 *
	 * @param string $text Raw text-node value.
	 * @return array<int,array{type:string,text?:string,label?:string,url?:string}>|null
	 */
	private static function split_citations( string $text ): ?array {
		$combined = '/' . substr( self::CITATION_TOKEN_RE, 1, -2 ) . '|'
			. substr( self::MD_LINK_RE, 1, -1 ) . '/i';

		$matches = [];
		$found   = preg_match_all( $combined, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER );
		if ( ! $found ) {
			return null;
		}

		$segments = [];
		$cursor   = 0;
		$emitted  = 0;

		foreach ( $matches as $m ) {
			$whole  = (string) $m[0][0];
			$offset = (int) $m[0][1];

			// Group 1 = the [Source: …] payload; groups 2/3 = markdown label + url.
			$is_token = isset( $m[1] ) && '' !== (string) $m[1][0] && -1 !== (int) $m[1][1];
			$label    = $is_token ? '' : (string) ( $m[2][0] ?? '' );
			$url      = $is_token ? trim( (string) $m[1][0] ) : trim( (string) ( $m[3][0] ?? '' ) );

			$replacement = self::resolve_citation( $is_token, $label, $url );
			if ( null === $replacement ) {
				// Leave this occurrence exactly as it was found.
				continue;
			}

			$segments[] = [ 'type' => 'text', 'text' => substr( $text, $cursor, $offset - $cursor ) ];
			$segments[] = $replacement;
			$cursor     = $offset + strlen( $whole );
			++$emitted;
		}

		if ( 0 === $emitted ) {
			return null;
		}

		$segments[] = [ 'type' => 'text', 'text' => substr( $text, $cursor ) ];

		return $segments;
	}

	/**
	 * Decide what one matched occurrence becomes.
	 *
	 * - `[Source: <http(s) url>]`  → a link labelled with the URL's HOST. Using the
	 *   host (never an arbitrary string) means the visible label can never lie
	 *   about where the link goes.
	 * - `[Source: <anything else>]` → REMOVED (an empty text segment), matching the
	 *   platform's stripCitationMarkers(): a non-navigable citation is noise.
	 * - `[label](<http(s) url>)`   → a link labelled `label`.
	 * - `[label](<other scheme>)`  → the LABEL as plain text, link dropped. Mirrors
	 *   the platform's allow-list behaviour ("dropped to plain anchor text") and
	 *   never destroys the author's prose.
	 *
	 * @param bool   $is_token True for the `[Source: …]` form.
	 * @param string $label    Markdown label ('' for the token form).
	 * @param string $url      Candidate URL.
	 * @return array{type:string,text?:string,label?:string,url?:string}|null Null to leave verbatim.
	 */
	private static function resolve_citation( bool $is_token, string $label, string $url ) {
		if ( self::is_safe_http_url( $url ) ) {
			$text = $is_token ? self::url_host( $url ) : $label;
			if ( '' === trim( $text ) ) {
				$text = $url;
			}
			return [ 'type' => 'link', 'label' => $text, 'url' => $url ];
		}

		// Unsafe / non-navigable target.
		return $is_token
			? [ 'type' => 'text', 'text' => '' ]      // drop the whole marker.
			: [ 'type' => 'text', 'text' => $label ]; // keep the prose, drop the link.
	}

	/**
	 * Whether a URL is a plain http(s) URL with a real host.
	 *
	 * SECURITY: validates the PARSED scheme, never an exact-string prefix compare
	 * (pm 100) — `javascript:`, `data:`, `vbscript:` and protocol-relative `//host`
	 * all fail here, so they can never become a clickable anchor.
	 *
	 * @param string $url Candidate.
	 * @return bool
	 */
	private static function is_safe_http_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = (string) ( $parts['host'] ?? '' );

		return in_array( $scheme, [ 'http', 'https' ], true ) && '' !== $host;
	}

	/**
	 * The host of a URL, for use as a human-readable citation label.
	 *
	 * @param string $url Safe http(s) URL.
	 * @return string Host without a leading `www.`, or '' when unparsable.
	 */
	private static function url_host( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
		return preg_replace( '/^www\./i', '', $host );
	}

	/**
	 * Build the anchor element for a citation.
	 *
	 * SECURITY: created via DOM APIs — createElement + createTextNode +
	 * setAttribute — so the serializer performs the escaping. No HTML string is
	 * ever concatenated here, which is what makes an attribute-breaking URL or a
	 * markup-bearing label structurally harmless.
	 *
	 * `rel="nofollow noopener"` because the URL is wire-supplied, LLM-selected
	 * third-party content: no ranking signal is passed and no opener is exposed.
	 *
	 * @param \DOMDocument $doc   Owner document.
	 * @param string       $label Visible link text.
	 * @param string       $url   Validated http(s) URL.
	 * @return \DOMElement
	 */
	private static function citation_anchor( \DOMDocument $doc, string $label, string $url ): \DOMElement {
		$a = $doc->createElement( 'a' );
		$a->appendChild( $doc->createTextNode( $label ) );
		$a->setAttribute( 'href', esc_url_raw( $url ) );
		$a->setAttribute( 'rel', 'nofollow noopener' );
		$a->setAttribute( 'class', self::CITATION_CLASS );
		return $a;
	}

	// --- Block serializers (canonical, byte-stable markup) -------------------

	private static function paragraph_block( string $inner ): string {
		return "<!-- wp:paragraph -->\n<p>" . $inner . "</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * The heading attributes core/heading can round-trip, read off a source node.
	 *
	 * ONLY `id` and `class` survive, because they are the only two the block
	 * actually models (`anchor` and `className`). Any other attribute is dropped
	 * DELIBERATELY: Gutenberg validates a block's saved markup against what its
	 * save() would produce from the parsed attributes, so emitting an attribute the
	 * block does not model makes the editor flag "This block contains unexpected or
	 * invalid content" — strictly worse than dropping it. (FR-007 / WP-08.)
	 *
	 * Pure: takes the node, returns a plain map, no WP calls.
	 *
	 * @param \DOMElement $node Source heading element.
	 * @return array{anchor?:string,className?:string}
	 */
	private static function heading_attrs_from_node( \DOMElement $node ): array {
		$out    = [];
		$anchor = trim( $node->getAttribute( 'id' ) );
		$class  = trim( preg_replace( '/\s+/', ' ', $node->getAttribute( 'class' ) ) ?? '' );

		if ( '' !== $anchor ) {
			$out['anchor'] = $anchor;
		}
		if ( '' !== $class ) {
			$out['className'] = $class;
		}
		return $out;
	}

	/**
	 * Serialize a core/heading block.
	 *
	 * FR-007 requires the demote to preserve ATTRIBUTES as well as inner markup,
	 * matching the platform's demoteBodyH1(). It previously dropped them for every
	 * heading h1–h6, so `<h1 id="intro" class="lead">` became a bare `<h2>`.
	 *
	 * Preserving them correctly means writing them in BOTH places: `anchor` /
	 * `className` in the block-comment JSON (what Gutenberg parses) and the matching
	 * `id` / `class` in the HTML (what save() would render). Writing only the HTML
	 * half is what invalidates the block, which is why the naive fix is worse than
	 * the bug. Key order is fixed (level, anchor, className) so the markup stays
	 * byte-stable across runs.
	 *
	 * @param int                                  $level Heading level 1-6.
	 * @param string                               $inner Inner HTML.
	 * @param array{anchor?:string,className?:string} $attrs Round-trippable attributes.
	 * @return string
	 */
	private static function heading_block( int $level, string $inner, array $attrs = [] ): string {
		$level = max( 1, min( 6, $level ) );

		$json = [];
		// core/heading omits the level attr for the default (h2).
		if ( 2 !== $level ) {
			$json['level'] = $level;
		}
		$anchor = (string) ( $attrs['anchor'] ?? '' );
		$class  = (string) ( $attrs['className'] ?? '' );
		if ( '' !== $anchor ) {
			$json['anchor'] = $anchor;
		}
		if ( '' !== $class ) {
			$json['className'] = $class;
		}

		$comment_attrs = empty( $json ) ? '' : ' ' . wp_json_encode( $json );

		// save() renders className into class= and anchor into id=, in that order.
		$html_attrs = '';
		if ( '' !== $class ) {
			$html_attrs .= ' class="' . esc_attr( $class ) . '"';
		}
		if ( '' !== $anchor ) {
			$html_attrs .= ' id="' . esc_attr( $anchor ) . '"';
		}

		return "<!-- wp:heading{$comment_attrs} -->\n<h{$level}{$html_attrs}>" . $inner . "</h{$level}>\n<!-- /wp:heading -->";
	}

	private static function list_block( \DOMElement $node ): string {
		$ordered = 'ol' === strtolower( $node->tagName );
		$tag     = $ordered ? 'ol' : 'ul';
		$items   = [];
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			if ( $child instanceof \DOMElement && 'li' === strtolower( $child->tagName ) ) {
				$items[] = self::list_item_block( $child );
			}
		}
		if ( empty( $items ) ) {
			return '';
		}
		$attrs = $ordered ? ' {"ordered":true}' : '';
		$inner = "<{$tag}>" . implode( "\n\n", $items ) . "</{$tag}>";
		return "<!-- wp:list{$attrs} -->\n" . $inner . "\n<!-- /wp:list -->";
	}

	/**
	 * Serialize one `<li>` as a wp:list-item block, RECURSING into any nested
	 * `<ul>`/`<ol>` as a nested `<!-- wp:list -->` InnerBlock (REV1-07). Emitting
	 * a nested list's raw `<ul>` verbatim inside `wp:list-item` produces "this
	 * block contains invalid content" + an Attempt-Recovery prompt in Gutenberg;
	 * the nested list must itself be delimiter-annotated block grammar, placed
	 * inside the `<li>` after the item's own inline/text content.
	 *
	 * @param \DOMElement $li A list item element.
	 * @return string
	 */
	private static function list_item_block( \DOMElement $li ): string {
		$doc    = $li->ownerDocument;
		$inline = '';
		$nested = '';
		foreach ( iterator_to_array( $li->childNodes ) as $child ) {
			if ( $child instanceof \DOMElement
				&& in_array( strtolower( $child->tagName ), [ 'ul', 'ol' ], true )
			) {
				// A nested list becomes a nested wp:list InnerBlock inside this <li>.
				$nested .= self::list_block( $child );
				continue;
			}
			// Everything else (text + inline markup: strong/em/a/code…) stays inline.
			$inline .= (string) $doc->saveHTML( $child );
		}
		$inner = trim( $inline ) . $nested;
		return "<!-- wp:list-item -->\n<li>" . $inner . "</li>\n<!-- /wp:list-item -->";
	}

	private static function quote_block( \DOMElement $node, array $media_map ): string {
		$inner_blocks = [];
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType ) {
				$text = trim( (string) $child->textContent );
				if ( '' !== $text ) {
					$inner_blocks[] = self::paragraph_block( esc_html( $text ) );
				}
				continue;
			}
			if ( $child instanceof \DOMElement ) {
				$block = self::node_to_block( $child, $media_map );
				if ( '' !== $block ) {
					$inner_blocks[] = $block;
				}
			}
		}
		if ( empty( $inner_blocks ) ) {
			$inner_blocks[] = self::paragraph_block( '' );
		}
		$inner = '<blockquote class="wp-block-quote">' . implode( "\n\n", $inner_blocks ) . '</blockquote>';
		return "<!-- wp:quote -->\n" . $inner . "\n<!-- /wp:quote -->";
	}

	private static function table_block( \DOMElement $table ): string {
		$inner = '<figure class="wp-block-table"><table>' . self::inner_html( $table ) . '</table></figure>';
		return "<!-- wp:table -->\n" . $inner . "\n<!-- /wp:table -->";
	}

	private static function code_block( \DOMElement $pre ): string {
		$inner = '<pre class="wp-block-code"><code>' . esc_html( (string) $pre->textContent ) . '</code></pre>';
		return "<!-- wp:code -->\n" . $inner . "\n<!-- /wp:code -->";
	}

	private static function separator_block(): string {
		return "<!-- wp:separator -->\n" . '<hr class="wp-block-separator has-alpha-channel-opacity"/>' . "\n<!-- /wp:separator -->";
	}

	private static function html_block( string $html ): string {
		return "<!-- wp:html -->\n" . $html . "\n<!-- /wp:html -->";
	}

	/**
	 * Serialize a core/image block bound to the sideloaded attachment id when it
	 * can be resolved (from the wp-image-<id> class or the media map). Returns ''
	 * when the img has no usable src (so the caller can fall back to a paragraph).
	 *
	 * @param \DOMElement       $img
	 * @param array<string,int> $media_map url => attachment id.
	 * @param string            $caption   Optional caption inner HTML.
	 * @return string
	 */
	private static function image_block( \DOMElement $img, array $media_map, string $caption = '' ): string {
		$src = trim( (string) $img->getAttribute( 'src' ) );
		if ( '' === $src ) {
			return '';
		}
		$alt = (string) $img->getAttribute( 'alt' );
		$id  = self::resolve_attachment_id( $img, $src, $media_map );

		$img_class = $id > 0 ? ' class="wp-image-' . $id . '"' : '';
		$img_tag   = '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( $alt ) . '"' . $img_class . '/>';

		$fig_inner = $img_tag;
		if ( '' !== trim( $caption ) ) {
			// REV1-07: core's canonical figcaption class is `wp-element-caption`
			// (not the legacy `wp-block-image__caption`); using the wrong class
			// trips block validation on a captioned image.
			$fig_inner .= '<figcaption class="wp-element-caption">' . $caption . '</figcaption>';
		}

		$attrs = '{' . ( $id > 0 ? '"id":' . $id . ',' : '' ) . '"sizeSlug":"large","linkDestination":"none"}';
		$figure = '<figure class="wp-block-image size-large">' . $fig_inner . '</figure>';

		return "<!-- wp:image {$attrs} -->\n" . $figure . "\n<!-- /wp:image -->";
	}

	/**
	 * Resolve the media-library attachment id for an image: first a
	 * `wp-image-<id>` class token (WordPress's own convention), then the
	 * url→id map recorded by the media handler when it sideloaded the image.
	 */
	private static function resolve_attachment_id( \DOMElement $img, string $src, array $media_map ): int {
		$class = (string) $img->getAttribute( 'class' );
		if ( '' !== $class && preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m ) ) {
			return (int) $m[1];
		}
		if ( isset( $media_map[ $src ] ) ) {
			return (int) $media_map[ $src ];
		}
		return 0;
	}

	// --- DOM helpers ---------------------------------------------------------

	/**
	 * The single `<img>` element child of a node (ignoring whitespace-only text),
	 * or null when the node has any other meaningful content.
	 */
	private static function sole_image_child( \DOMElement $node ): ?\DOMElement {
		$img = null;
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType ) {
				if ( '' !== trim( (string) $child->textContent ) ) {
					return null; // real text alongside the image → not sole.
				}
				continue;
			}
			if ( $child instanceof \DOMElement && 'img' === strtolower( $child->tagName ) ) {
				if ( null !== $img ) {
					return null; // more than one image.
				}
				$img = $child;
				continue;
			}
			return null; // some other element → not a sole image.
		}
		return $img;
	}

	/**
	 * The first descendant-or-child element with the given tag name, or null.
	 */
	private static function first_child_tag( \DOMElement $node, string $tag ): ?\DOMElement {
		$found = $node->getElementsByTagName( $tag )->item( 0 );
		return $found instanceof \DOMElement ? $found : null;
	}

	/**
	 * Inner HTML of a node (its children serialized), trimmed. Preserves inline
	 * markup (strong / em / a / code …).
	 */
	private static function inner_html( \DOMNode $node ): string {
		$doc  = $node->ownerDocument;
		$html = '';
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			$html .= (string) $doc->saveHTML( $child );
		}
		return trim( $html );
	}

	/**
	 * Outer HTML of a node (the element itself, serialized).
	 */
	private static function outer_html( \DOMNode $node ): string {
		$doc = $node->ownerDocument;
		return trim( (string) $doc->saveHTML( $node ) );
	}
}
