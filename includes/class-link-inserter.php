<?php
/**
 * Atlio SEO Link Inserter — the `link_insert` fix type (spec 002).
 *
 * Applies an internal-link suggestion to a LIVE post by wrapping an existing run
 * of text in `post_content` with an `<a>`, WITHOUT disturbing a single other byte
 * of the document.
 *
 * WHY NO DOMDocument (the load-bearing design decision):
 *   class-block-converter.php's docblock states that the plugin's serialized block
 *   markup is byte-stable against WordPress core's own serializer ON PURPOSE — a
 *   mismatch makes Gutenberg render "this block contains unexpected or invalid
 *   content" and offer Attempt Recovery. A DOM parse-and-re-serialise of STORED
 *   post_content re-encodes entities, normalises attributes and closes implied
 *   tags, so it cannot promise byte-identity for the blocks it did not touch. It
 *   also yields no byte offsets, which the locator needs. So this class uses a
 *   single-pass, regex-free BYTE SCANNER and a substr() splice: every byte outside
 *   the one spliced range is provably unchanged.
 *
 * WHY NO parse_blocks()/serialize_blocks():
 *   Core round-trip, absent from the Docker-free unit stubs. Stubbing a
 *   re-serializer whose fidelity is the property under test would be circular.
 *
 * SECURITY (see specs/002-wp-link-insert-fix-type/threat-model.md):
 *   - The anchor's visible text is the DOCUMENT'S OWN BYTES, read back out of
 *     post_content and re-emitted verbatim. The wire-supplied `anchor_text` is
 *     used ONLY to locate. It is therefore structurally impossible for wire text
 *     to become page content (T-2).
 *   - `target_url` is validated on its PARSED scheme (pm 100 — never a string
 *     prefix compare) and must be SAME-HOST, which is what keeps external
 *     link-spam injection out of customer articles (E-1, E-3).
 *   - Block delimiters are HTML comments, and the scanner skips comments wholesale,
 *     so a splice can never land inside `<!-- wp:paragraph {...} -->` (T-4).
 *
 * The decision layer is PURE and WordPress-free (scanner, locator, splice,
 * validation, backup codec) so drift, nesting, code-block refusal and byte
 * identity are all unit-testable without a WordPress install. The WP boundary only
 * reads post_content, writes it back, and records history.
 *
 * @package Atlio_SEO
 * @since 0.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Link_Inserter {

	/** Fix-history issue_type for a successful insertion (the undo handle). */
	const ISSUE_TYPE = 'link_insert';

	/** Fix-history issue_type for the audit row a revert writes. */
	const ISSUE_TYPE_UNDO = 'link_insert_undo';

	/** Default cap on items in one signed batch (filterable). */
	const MAX_ITEMS_DEFAULT = 50;

	/** Filter name for the per-request item cap. */
	const MAX_ITEMS_FILTER = 'atlio_seo_link_insert_max_items';

	/** Max characters in an anchor text. It is an anchor, not a paragraph. */
	const MAX_ANCHOR_LEN = 300;

	/** Max characters in a target URL (matches the canonical_url cap). */
	const MAX_URL_LEN = 2083;

	/** Post-meta key prefix for the pre-insert content backup. */
	const BACKUP_META_PREFIX = '_atlio_link_insert_bk_';

	/** Days a backup is retained before the daily cron prunes it. */
	const BACKUP_TTL_DAYS = 90;

	/**
	 * Elements whose TEXT may never be wrapped in a new anchor.
	 *
	 * `a` prevents nested anchors; `code`/`pre` keep verbatim samples verbatim
	 * (the same set class-block-converter.php's CITATION_SKIP_ANCESTORS protects);
	 * the rest are raw-text or foreign-content elements where an inserted anchor
	 * would be meaningless or actively harmful.
	 *
	 * @var string[]
	 */
	const SKIP_ANCESTORS = [ 'a', 'code', 'pre', 'script', 'style', 'textarea', 'svg', 'iframe' ];

	/**
	 * Headings are skipped like SKIP_ANCESTORS: a suggested link never goes in a
	 * heading, and words in a heading must not make the same words in a paragraph
	 * ambiguous.
	 *
	 * @var string[]
	 */
	const HEADING_ELEMENTS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

	/**
	 * Ancestors that mean "verbatim sample" rather than "already linked", used to
	 * choose between the `code_block` and `nested_anchor` refusals.
	 *
	 * @var string[]
	 */
	const CODE_ANCESTORS = [ 'code', 'pre' ];

	/**
	 * HTML void elements — they never open a scope, so they must not be pushed onto
	 * the element stack (an unpushed `<br>` would otherwise swallow the rest of the
	 * block into a phantom scope).
	 *
	 * @var string[]
	 */
	const VOID_ELEMENTS = [
		'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
		'link', 'meta', 'param', 'source', 'track', 'wbr',
	];

	/**
	 * Block types this feature refuses to touch. Code/preformatted must stay
	 * verbatim; `core/html` is raw author markup with no well-formedness guarantee,
	 * making it the highest-corruption-risk target for the least benefit.
	 *
	 * @var string[]
	 */
	const REFUSED_BLOCKS = [ 'core/code', 'core/preformatted', 'core/html' ];

	/**
	 * `rel` tokens a caller may request. An allow-list, never a deny-list.
	 *
	 * @var string[]
	 */
	const REL_ALLOWLIST = [ 'nofollow', 'noopener', 'noreferrer', 'sponsored', 'ugc' ];

	// =====================================================================
	// PURE: the byte scanner
	// =====================================================================

	/**
	 * Walk an HTML fragment once and return every TEXT segment with the context
	 * needed to decide whether it may be wrapped in an anchor.
	 *
	 * Single pass, O(n), no regex over the document and no backtracking — a
	 * deliberate choice given this repo's ReDoS history (pm 211). Handles:
	 *
	 *   - HTML comments (`<!-- … -->`) skipped wholesale. Block delimiters ARE
	 *     comments, which is what makes them structurally unreachable.
	 *   - Declarations (`<!DOCTYPE …>`) skipped.
	 *   - Quoted attribute values, so a `>` inside an attribute does not end the tag.
	 *   - Void and self-closing elements, which never open a scope.
	 *   - A literal `<` that is not a tag start, which stays text.
	 *   - Unbalanced close tags, which pop to the nearest match or are ignored.
	 *
	 * @param string $html Fragment (a block's markup, or a whole post_content).
	 * @return array<int,array{start:int,len:int,skipped:bool,in_anchor:bool,anchor_href:string,in_code:bool}>
	 */
	public static function scan_text_segments( string $html ): array {
		$segments   = [];
		$len        = strlen( $html );
		$i          = 0;
		$stack      = []; // Each entry: [ 'name' => string, 'href' => string ].
		$text_start = null;

		while ( $i < $len ) {
			if ( '<' !== $html[ $i ] ) {
				if ( null === $text_start ) {
					$text_start = $i;
				}
				++$i;
				continue;
			}

			// A comment / declaration / tag begins here: close any pending text run
			// FIRST, so it is attributed to the scope that was open while it ran.
			$comment     = ( 0 === substr_compare( $html, '<!--', $i, 4 ) );
			$declaration = ( ! $comment && $i + 1 < $len && '!' === $html[ $i + 1 ] );
			$next        = ( $i + 1 < $len ) ? $html[ $i + 1 ] : '';
			$is_close    = ( '/' === $next );
			$name_start  = $is_close ? $i + 2 : $i + 1;
			$is_tag      = ( ! $comment && ! $declaration && $name_start < $len && ctype_alpha( $html[ $name_start ] ) );

			if ( ! $comment && ! $declaration && ! $is_tag ) {
				// A literal '<' in prose ("a < b"). Keep it as text.
				if ( null === $text_start ) {
					$text_start = $i;
				}
				++$i;
				continue;
			}

			if ( null !== $text_start ) {
				$segments[] = self::segment( $html, $text_start, $i - $text_start, $stack );
				$text_start = null;
			}

			if ( $comment ) {
				$end = strpos( $html, '-->', $i + 4 );
				$i   = ( false === $end ) ? $len : $end + 3;
				continue;
			}

			if ( $declaration ) {
				$end = strpos( $html, '>', $i );
				$i   = ( false === $end ) ? $len : $end + 1;
				continue;
			}

			// --- A real tag. Read its name, then scan to '>' respecting quotes. ---
			$j = $name_start;
			while ( $j < $len && ( ctype_alnum( $html[ $j ] ) || '-' === $html[ $j ] || ':' === $html[ $j ] ) ) {
				++$j;
			}
			$name = strtolower( substr( $html, $name_start, $j - $name_start ) );

			$k     = $j;
			$quote = '';
			while ( $k < $len ) {
				$c = $html[ $k ];
				if ( '' !== $quote ) {
					if ( $c === $quote ) {
						$quote = '';
					}
				} elseif ( '"' === $c || "'" === $c ) {
					$quote = $c;
				} elseif ( '>' === $c ) {
					break;
				}
				++$k;
			}
			$tag_end  = ( $k < $len ) ? $k + 1 : $len;
			$tag_html = substr( $html, $i, $tag_end - $i );

			// Self-closing: the last non-space char before '>' is '/'.
			$self_closing = false;
			if ( $k < $len && $k > $j ) {
				$m = $k - 1;
				while ( $m > $j && ctype_space( $html[ $m ] ) ) {
					--$m;
				}
				$self_closing = ( '/' === $html[ $m ] );
			}

			if ( $is_close ) {
				// Any heading end tag ends an open heading, as in a browser (`<h2>…</h3>`).
				$closes = in_array( $name, self::HEADING_ELEMENTS, true ) ? self::HEADING_ELEMENTS : [ $name ];
				for ( $d = count( $stack ) - 1; $d >= 0; $d-- ) {
					if ( in_array( $stack[ $d ]['name'], $closes, true ) ) {
						$stack = array_slice( $stack, 0, $d );
						break;
					}
				}
			} elseif ( ! $self_closing && ! in_array( $name, self::VOID_ELEMENTS, true ) ) {
				$stack[] = [
					'name' => $name,
					'href' => ( 'a' === $name ) ? self::extract_href( $tag_html ) : '',
				];
			}

			$i = $tag_end;
		}

		if ( null !== $text_start ) {
			$segments[] = self::segment( $html, $text_start, $len - $text_start, $stack );
		}

		return $segments;
	}

	/**
	 * Build one text segment record from the current element stack. Pure.
	 *
	 * @param string $html   Source fragment.
	 * @param int    $start  Byte offset of the text run.
	 * @param int    $length Byte length of the text run.
	 * @param array  $stack  Current element stack.
	 * @return array{start:int,len:int,skipped:bool,in_anchor:bool,anchor_href:string,in_code:bool}
	 */
	private static function segment( string $html, int $start, int $length, array $stack ): array {
		unset( $html );
		$in_anchor = false;
		$in_code   = false;
		$href      = '';
		$skipped   = false;

		foreach ( $stack as $frame ) {
			if ( in_array( $frame['name'], self::SKIP_ANCESTORS, true ) || in_array( $frame['name'], self::HEADING_ELEMENTS, true ) ) {
				$skipped = true;
			}
			if ( 'a' === $frame['name'] ) {
				$in_anchor = true;
				$href      = (string) $frame['href'];
			}
			if ( in_array( $frame['name'], self::CODE_ANCESTORS, true ) ) {
				$in_code = true;
			}
		}

		return [
			'start'       => $start,
			'len'         => $length,
			'skipped'     => $skipped,
			'in_anchor'   => $in_anchor,
			'anchor_href' => $href,
			'in_code'     => $in_code,
		];
	}

	/**
	 * Pull the `href` value out of a raw `<a …>` start tag. Pure, quote-aware,
	 * anchored to the attribute name so `data-href` cannot be mistaken for it.
	 *
	 * @param string $tag_html The full start tag, e.g. `<a href="/x" rel="nofollow">`.
	 * @return string The raw href value, or '' when absent.
	 */
	public static function extract_href( string $tag_html ): string {
		if ( ! preg_match( '/(?:^|\s)href\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag_html, $m ) ) {
			return '';
		}
		foreach ( [ 2, 3, 4 ] as $group ) {
			if ( isset( $m[ $group ] ) && '' !== $m[ $group ] ) {
				return trim( $m[ $group ] );
			}
		}
		return '';
	}

	/**
	 * The byte ranges of an HTML fragment that are plain, linkable text.
	 *
	 * @param string $html Fragment.
	 * @return array<int,array{0:int,1:int}> List of [ start, length ].
	 */
	public static function linkable_ranges( string $html ): array {
		$ranges = [];
		foreach ( self::scan_text_segments( $html ) as $segment ) {
			if ( ! $segment['skipped'] && $segment['len'] > 0 ) {
				$ranges[] = [ $segment['start'], $segment['len'] ];
			}
		}
		return $ranges;
	}

	/**
	 * Concatenate the linkable ranges into one string, plus an index map so an
	 * offset in that string maps back to an exact byte offset in the source.
	 *
	 * Offsets are BYTE offsets (the wire contract's `text_offset` is defined the
	 * same way). Byte offsets are what the splice needs, and a mismatch can only
	 * ever produce a `drift_detected` refusal — never a mis-splice.
	 *
	 * @param string $html   Fragment.
	 * @param array  $ranges Output of linkable_ranges().
	 * @return array{text:string,map:array<int,int>}
	 */
	public static function linkable_text( string $html, array $ranges ): array {
		$text = '';
		$map  = [];
		foreach ( $ranges as $range ) {
			list( $start, $length ) = $range;
			$text .= substr( $html, $start, $length );
			for ( $o = 0; $o < $length; $o++ ) {
				$map[] = $start + $o;
			}
		}
		return [
			'text' => $text,
			'map'  => $map,
		];
	}

	// =====================================================================
	// PURE: block segmentation
	// =====================================================================

	/**
	 * Split post_content into TOP-LEVEL block segments.
	 *
	 * Nesting depth is tracked, so an InnerBlocks tree (`core/quote` wrapping
	 * paragraphs, `core/list` wrapping list-items) counts as ONE top-level block —
	 * matching what `wp.data.select('core/block-editor').getBlocks()` returns, which
	 * is what a platform-side `block_index` would have been computed against.
	 *
	 * Content with NO block delimiters (Classic / freeform) yields a single implicit
	 * segment at index 0 with `name === null`. The Classic path is therefore the
	 * SAME code path, not a parallel implementation — deliberately, because two
	 * implementations of one rule drift (a documented failure class in this repo).
	 *
	 * @param string $content Raw post_content.
	 * @return array<int,array{name:?string,start:int,end:int,inner_start:int,inner_end:int}>
	 */
	public static function segment_blocks( string $content ): array {
		$len    = strlen( $content );
		$blocks = self::segment_blocks_scan( $content );

		if ( empty( $blocks ) ) {
			// Classic / freeform content: one implicit block spanning everything.
			return [
				[
					'name'        => null,
					'start'       => 0,
					'end'         => $len,
					'inner_start' => 0,
					'inner_end'   => $len,
				],
			];
		}

		return $blocks;
	}

	/**
	 * The real top-level block scanner. Walks the delimiter grammar once, keeping a
	 * per-name depth counter so nested InnerBlocks of the same type close correctly.
	 *
	 * @param string $content Raw post_content.
	 * @return array<int,array{name:?string,start:int,end:int,inner_start:int,inner_end:int}>
	 */
	private static function segment_blocks_scan( string $content ): array {
		$blocks = [];
		$len    = strlen( $content );
		$offset = 0;
		$open   = null;
		$depth  = 0;

		while ( $offset < $len ) {
			$pos = strpos( $content, '<!-- ', $offset );
			if ( false === $pos ) {
				break;
			}
			$end = strpos( $content, '-->', $pos );
			if ( false === $end ) {
				break;
			}
			$end += 3;

			$delimiter = substr( $content, $pos, $end - $pos );
			$is_open   = ( 0 === substr_compare( $delimiter, '<!-- wp:', 0, 8 ) );
			$is_closer = ( 0 === substr_compare( $delimiter, '<!-- /wp:', 0, 9 ) );

			if ( ! $is_open && ! $is_closer ) {
				$offset = $end;
				continue;
			}

			$name    = self::delimiter_block_name( $delimiter );
			$is_void = $is_open && self::delimiter_is_void( $delimiter );

			if ( null === $open ) {
				if ( $is_closer ) {
					$offset = $end; // Stray closer — ignore.
					continue;
				}
				if ( $is_void ) {
					$blocks[] = [
						'name'        => $name,
						'start'       => $pos,
						'end'         => $end,
						'inner_start' => $end,
						'inner_end'   => $end,
					];
					$offset = $end;
					continue;
				}
				$open   = [
					'name'        => $name,
					'start'       => $pos,
					'inner_start' => $end,
				];
				$depth  = 1;
				$offset = $end;
				continue;
			}

			if ( $name === $open['name'] ) {
				if ( $is_open && ! $is_void ) {
					++$depth;
				} elseif ( $is_closer ) {
					--$depth;
					if ( 0 === $depth ) {
						$blocks[] = [
							'name'        => $open['name'],
							'start'       => $open['start'],
							'end'         => $end,
							'inner_start' => $open['inner_start'],
							'inner_end'   => $pos,
						];
						$open = null;
					}
				}
			}

			$offset = $end;
		}

		// An unterminated block (truncated content): treat what we have as its body
		// so content is never unreachable.
		if ( null !== $open ) {
			$blocks[] = [
				'name'        => $open['name'],
				'start'       => $open['start'],
				'end'         => $len,
				'inner_start' => $open['inner_start'],
				'inner_end'   => $len,
			];
		}

		return $blocks;
	}

	/**
	 * The block name inside a delimiter, normalised to its fully-qualified form
	 * (`paragraph` → `core/paragraph`). Pure.
	 *
	 * @param string $delimiter e.g. `<!-- wp:heading {"level":3} -->` or `<!-- /wp:list -->`.
	 * @return string|null
	 */
	public static function delimiter_block_name( string $delimiter ): ?string {
		if ( ! preg_match( '#<!--\s*/?wp:([a-z0-9-]+(?:/[a-z0-9-]+)?)#i', $delimiter, $m ) ) {
			return null;
		}
		$name = strtolower( $m[1] );
		return ( false === strpos( $name, '/' ) ) ? 'core/' . $name : $name;
	}

	/**
	 * Whether an opening delimiter is self-closing (`<!-- wp:separator /-->`), which
	 * means the block has no inner HTML and no close delimiter. Pure.
	 *
	 * @param string $delimiter Opening delimiter.
	 * @return bool
	 */
	public static function delimiter_is_void( string $delimiter ): bool {
		return (bool) preg_match( '#/\s*-->$#', $delimiter );
	}

	// =====================================================================
	// PURE: locator resolution
	// =====================================================================

	/**
	 * Resolve where in a block's linkable text the anchor sits.
	 *
	 * Strategies, in order — the first that resolves EXACTLY wins:
	 *   1. `text_offset` — the recorded byte offset still holds the anchor verbatim.
	 *   2. `sentence`    — the recorded sentence occurs EXACTLY ONCE in the block and
	 *                      the anchor occurs EXACTLY ONCE inside it.
	 *   3. unique anchor — the anchor occurs EXACTLY ONCE in the whole block, so its
	 *                      position is the only one possible. This is deterministic,
	 *                      not a guess; it exists so a post edited ELSEWHERE (which
	 *                      shifts every offset) still applies cleanly.
	 *
	 * Anything else — offset mismatch with an ambiguous anchor, a sentence that no
	 * longer appears, a sentence or anchor that appears twice — is `drift_detected`.
	 * Ambiguity is drift, never a tie-break: a tie-break would be a guess, and the
	 * spec forbids guessing.
	 *
	 * A locator carrying NEITHER `text_offset` NOR `sentence` is `invalid_locator`:
	 * a malformed payload, which is a different problem from changed content.
	 *
	 * @param string $text     The block's linkable text.
	 * @param array  $locator  { block_index?: int, text_offset?: int, sentence?: string }.
	 * @param string $anchor   Exact anchor text to locate.
	 * @return array{ok:bool,offset?:int,strategy?:string,status?:string,reason?:string}
	 */
	public static function resolve_locator( string $text, array $locator, string $anchor ): array {
		if ( '' === $anchor ) {
			return self::locator_fail( 'invalid_anchor', 'The anchor text is empty.' );
		}

		$has_offset   = isset( $locator['text_offset'] ) && is_numeric( $locator['text_offset'] );
		$has_sentence = isset( $locator['sentence'] ) && is_string( $locator['sentence'] ) && '' !== trim( $locator['sentence'] );

		if ( ! $has_offset && ! $has_sentence ) {
			return self::locator_fail( 'invalid_locator', 'The locator carries neither a text offset nor a sentence.' );
		}

		$anchor_len = strlen( $anchor );

		// 1. Recorded offset.
		if ( $has_offset ) {
			$offset = (int) $locator['text_offset'];
			if ( $offset >= 0 && substr( $text, $offset, $anchor_len ) === $anchor ) {
				return [
					'ok'       => true,
					'offset'   => $offset,
					'strategy' => 'offset',
				];
			}
		}

		// 2. Recorded sentence — must be unique, and the anchor unique within it.
		if ( $has_sentence ) {
			$sentence = (string) $locator['sentence'];
			if ( 1 === substr_count( $text, $sentence ) ) {
				if ( 1 === substr_count( $sentence, $anchor ) ) {
					return [
						'ok'       => true,
						'offset'   => strpos( $text, $sentence ) + strpos( $sentence, $anchor ),
						'strategy' => 'sentence',
					];
				}
				return self::locator_fail(
					'drift_detected',
					'The anchor text does not appear exactly once in the recorded sentence.'
				);
			}
		}

		// 3. Unique occurrence anywhere in the block.
		if ( 1 === substr_count( $text, $anchor ) ) {
			return [
				'ok'       => true,
				'offset'   => strpos( $text, $anchor ),
				'strategy' => 'unique',
			];
		}

		return self::locator_fail(
			'drift_detected',
			'The anchor text is no longer at the recorded position and cannot be located unambiguously.'
		);
	}

	/**
	 * Build a locator failure descriptor. Pure.
	 *
	 * @param string $status Typed per-item status.
	 * @param string $reason Fixed human-readable sentence (never an exception message).
	 * @return array{ok:bool,status:string,reason:string}
	 */
	private static function locator_fail( string $status, string $reason ): array {
		return [
			'ok'     => false,
			'status' => $status,
			'reason' => $reason,
		];
	}

	/**
	 * Explain WHY an anchor text that exists in a block could not be linked, so the
	 * refusal is TYPED rather than a generic drift.
	 *
	 * @param string $html       The block's inner HTML.
	 * @param string $anchor     Anchor text.
	 * @param string $target_url The requested href (to detect an already-identical link).
	 * @return string One of 'already_linked' | 'nested_anchor' | 'code_block' | ''.
	 */
	public static function classify_unlinkable( string $html, string $anchor, string $target_url ): string {
		if ( '' === $anchor ) {
			return '';
		}

		$nested = false;
		$code   = false;

		foreach ( self::scan_text_segments( $html ) as $segment ) {
			if ( ! $segment['skipped'] ) {
				continue;
			}
			$chunk = substr( $html, $segment['start'], $segment['len'] );
			if ( false === strpos( $chunk, $anchor ) ) {
				continue;
			}
			if ( $segment['in_anchor'] ) {
				if ( '' !== $target_url && self::same_url( $segment['anchor_href'], $target_url ) ) {
					return 'already_linked';
				}
				$nested = true;
				continue;
			}
			if ( $segment['in_code'] ) {
				$code = true;
			}
		}

		if ( $nested ) {
			return 'nested_anchor';
		}
		return $code ? 'code_block' : '';
	}

	/**
	 * Whether two URLs point at the same place for the purpose of the
	 * already-linked check. Compares after trimming and normalising a trailing
	 * slash, so `/guide` and `/guide/` are the same link. Pure.
	 *
	 * @param string $a First URL.
	 * @param string $b Second URL.
	 * @return bool
	 */
	public static function same_url( string $a, string $b ): bool {
		$normalise = static function ( string $u ): string {
			$u = trim( html_entity_decode( $u, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return rtrim( $u, '/' );
		};
		return '' !== $a && $normalise( $a ) === $normalise( $b );
	}

	// =====================================================================
	// PURE: the splice
	// =====================================================================

	/**
	 * Wrap the bytes `[ $byte_start, $byte_start + $byte_len )` of `$html` in an
	 * anchor, leaving EVERY other byte of `$html` untouched.
	 *
	 * The anchor's visible text is `substr( $html, $byte_start, $byte_len )` — the
	 * document's OWN bytes. The wire-supplied anchor text is never emitted (see the
	 * class docblock, threat T-2), which is why the rendered text is unchanged by
	 * construction.
	 *
	 * @param string $html       Source fragment.
	 * @param int    $byte_start Start of the run to wrap.
	 * @param int    $byte_len   Length of the run to wrap.
	 * @param string $href       Validated same-host http(s) URL.
	 * @param string $rel        Already-filtered rel attribute value ('' for none).
	 * @param array  $attrs      Already-filtered extra attributes ( class / title ).
	 * @return string The new fragment.
	 */
	public static function splice_anchor( string $html, int $byte_start, int $byte_len, string $href, string $rel = '', array $attrs = [] ): string {
		$open = '<a href="' . esc_url( $href ) . '"';
		if ( '' !== $rel ) {
			$open .= ' rel="' . esc_attr( $rel ) . '"';
		}
		foreach ( $attrs as $name => $value ) {
			$open .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		$open .= '>';

		return substr( $html, 0, $byte_start )
			. $open
			. substr( $html, $byte_start, $byte_len )
			. '</a>'
			. substr( $html, $byte_start + $byte_len );
	}

	// =====================================================================
	// PURE: validation
	// =====================================================================

	/**
	 * Validate a target URL: length, PARSED scheme (pm 100 — never a string prefix
	 * compare, so `javascript:`, `data:`, `vbscript:` and protocol-relative
	 * `//host` all fail here), a real host, and SAME-HOST.
	 *
	 * Same-host is a security control, not a scope note: it is what stops a
	 * compromised or buggy producer monetising customer articles with links to
	 * third-party domains (threat-model E-3). Internal linking is the whole feature.
	 *
	 * @param string $url       Candidate target URL.
	 * @param string $site_host The site's own host.
	 * @return array{ok:bool,url?:string,status?:string,reason?:string}
	 */
	public static function validate_target_url( string $url, string $site_host ): array {
		$url = trim( $url );
		if ( '' === $url ) {
			return self::locator_fail( 'invalid_target', 'The target URL is missing.' );
		}
		if ( strlen( $url ) > self::MAX_URL_LEN ) {
			return self::locator_fail( 'invalid_target', 'The target URL is too long.' );
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return self::locator_fail( 'invalid_target', 'The target URL could not be parsed.' );
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );

		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host ) {
			return self::locator_fail( 'invalid_target', 'The target URL is not an absolute http(s) URL.' );
		}

		if ( self::bare_host( $host ) !== self::bare_host( $site_host ) ) {
			return self::locator_fail( 'invalid_target', 'The target URL is not on this site — only internal links are supported.' );
		}

		return [
			'ok'  => true,
			'url' => $url,
		];
	}

	/**
	 * A host without a leading `www.`, lower-cased, so `www.example.com` and
	 * `example.com` are treated as the same site. Pure.
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	public static function bare_host( string $host ): string {
		return (string) preg_replace( '/^www\./i', '', strtolower( trim( $host ) ) );
	}

	/**
	 * Filter a requested `rel` down to the allow-listed tokens. Pure.
	 *
	 * @param mixed $rel Raw wire value.
	 * @return string Space-joined allowed tokens ('' when none).
	 */
	public static function sanitize_rel( $rel ): string {
		if ( ! is_scalar( $rel ) ) {
			return '';
		}
		$tokens = preg_split( '/\s+/', strtolower( trim( (string) $rel ) ) );
		$out    = [];
		foreach ( (array) $tokens as $token ) {
			if ( in_array( $token, self::REL_ALLOWLIST, true ) && ! in_array( $token, $out, true ) ) {
				$out[] = $token;
			}
		}
		return implode( ' ', $out );
	}

	/**
	 * Filter requested extra attributes down to an allow-list. Pure.
	 *
	 * Only `class` (each token through sanitize_html_class) and `title` survive;
	 * everything else — including any `on*` handler and any `style` — is dropped.
	 * An allow-list, never a deny-list (threat-model T-3).
	 *
	 * @param mixed $attrs Raw wire value.
	 * @return array<string,string>
	 */
	public static function sanitize_attrs( $attrs ): array {
		if ( ! is_array( $attrs ) ) {
			return [];
		}
		$out = [];

		if ( isset( $attrs['class'] ) && is_scalar( $attrs['class'] ) ) {
			$classes = [];
			foreach ( (array) preg_split( '/\s+/', trim( (string) $attrs['class'] ) ) as $class ) {
				$clean = sanitize_html_class( (string) $class );
				if ( '' !== $clean && ! in_array( $clean, $classes, true ) ) {
					$classes[] = $clean;
				}
			}
			if ( ! empty( $classes ) ) {
				$out['class'] = implode( ' ', $classes );
			}
		}

		if ( isset( $attrs['title'] ) && is_scalar( $attrs['title'] ) ) {
			$title = sanitize_text_field( (string) $attrs['title'] );
			if ( '' !== $title ) {
				$out['title'] = $title;
			}
		}

		return $out;
	}

	/**
	 * Normalise one wire item into the canonical internal shape, and validate
	 * everything that can be checked WITHOUT touching the database.
	 *
	 * @param array  $raw       One wire item.
	 * @param string $site_host The site's own host.
	 * @return array{ok:bool,item?:array,status?:string,reason?:string,item_id?:string}
	 */
	public static function validate_item( array $raw, string $site_host ): array {
		$item_id = isset( $raw['item_id'] ) && is_scalar( $raw['item_id'] ) ? sanitize_text_field( (string) $raw['item_id'] ) : '';
		$anchor  = isset( $raw['anchor_text'] ) && is_scalar( $raw['anchor_text'] ) ? (string) $raw['anchor_text'] : '';

		if ( '' === $anchor || strlen( $anchor ) > self::MAX_ANCHOR_LEN ) {
			return array_merge(
				self::locator_fail( 'invalid_anchor', 'The anchor text is missing or too long.' ),
				[ 'item_id' => $item_id ]
			);
		}

		$target = isset( $raw['target_url'] ) && is_scalar( $raw['target_url'] ) ? (string) $raw['target_url'] : '';
		$url    = self::validate_target_url( $target, $site_host );
		if ( empty( $url['ok'] ) ) {
			return array_merge( $url, [ 'item_id' => $item_id ] );
		}

		$resource = isset( $raw['resource'] ) && is_scalar( $raw['resource'] ) ? sanitize_text_field( (string) $raw['resource'] ) : '';
		if ( ! preg_match( '#^(?:posts|pages)/(\d+)$#', $resource, $m ) ) {
			return array_merge(
				self::locator_fail( 'post_not_found', 'The resource does not name a post or page.' ),
				[ 'item_id' => $item_id ]
			);
		}

		$locator = isset( $raw['locator'] ) && is_array( $raw['locator'] ) ? $raw['locator'] : [];

		return [
			'ok'   => true,
			'item' => [
				'item_id'     => $item_id,
				'post_id'     => (int) $m[1],
				'anchor_text' => $anchor,
				'target_url'  => $url['url'],
				'locator'     => $locator,
				'rel'         => self::sanitize_rel( $raw['rel'] ?? '' ),
				'attrs'       => self::sanitize_attrs( $raw['attrs'] ?? [] ),
			],
		];
	}

	// =====================================================================
	// PURE: resolution across a whole document
	// =====================================================================

	/**
	 * Find the exact byte range in `$content` to wrap.
	 *
	 * When the locator names a `block_index`, only that block is considered. When it
	 * does not, every block is tried and the resolution must be unique across the
	 * document — ambiguity is drift, never a first-match tie-break.
	 *
	 * @param string $content    Raw post_content.
	 * @param array  $locator    Locator.
	 * @param string $anchor     Anchor text.
	 * @param string $target_url Requested href (for the already-linked classification).
	 * @return array{ok:bool,byte_start?:int,byte_len?:int,block_index?:int,strategy?:string,status?:string,reason?:string}
	 */
	public static function resolve_in_content( string $content, array $locator, string $anchor, string $target_url ): array {
		$blocks = self::segment_blocks( $content );
		if ( empty( $blocks ) ) {
			return self::locator_fail( 'drift_detected', 'The post has no content to link.' );
		}

		$indexes = array_keys( $blocks );
		if ( isset( $locator['block_index'] ) && is_numeric( $locator['block_index'] ) ) {
			$wanted = (int) $locator['block_index'];
			if ( ! isset( $blocks[ $wanted ] ) ) {
				return self::locator_fail( 'drift_detected', 'The recorded block no longer exists in this post.' );
			}
			$indexes = [ $wanted ];
		}

		$hits      = [];
		$refusal   = '';
		$last_fail = null;

		foreach ( $indexes as $index ) {
			$block = $blocks[ $index ];
			$inner = substr( $content, $block['inner_start'], $block['inner_end'] - $block['inner_start'] );

			if ( null !== $block['name'] && in_array( $block['name'], self::REFUSED_BLOCKS, true ) ) {
				if ( false !== strpos( $inner, $anchor ) ) {
					$refusal = 'code_block';
				}
				continue;
			}

			$ranges = self::linkable_ranges( $inner );
			$mapped = self::linkable_text( $inner, $ranges );

			$resolved = self::resolve_locator( $mapped['text'], $locator, $anchor );
			if ( empty( $resolved['ok'] ) ) {
				$last_fail = $resolved;
				if ( '' === $refusal ) {
					$class = self::classify_unlinkable( $inner, $anchor, $target_url );
					if ( '' !== $class ) {
						$refusal = $class;
					}
				}
				continue;
			}

			$offset     = (int) $resolved['offset'];
			$anchor_len = strlen( $anchor );
			$first      = $mapped['map'][ $offset ] ?? null;
			$last       = $mapped['map'][ $offset + $anchor_len - 1 ] ?? null;

			if ( null === $first || null === $last ) {
				$last_fail = self::locator_fail( 'drift_detected', 'The anchor text runs past the end of the block text.' );
				continue;
			}
			if ( $last - $first !== $anchor_len - 1 ) {
				// The run is not contiguous in the source: it straddles inline markup
				// (e.g. "foo <em>bar</em>"). Wrapping it would require restructuring the
				// markup, which this feature never does.
				$last_fail = self::locator_fail(
					'anchor_spans_markup',
					'The anchor text is split across inline markup and cannot be wrapped without restructuring it.'
				);
				continue;
			}

			$hits[] = [
				'ok'          => true,
				'byte_start'  => $block['inner_start'] + $first,
				'byte_len'    => $anchor_len,
				'block_index' => $index,
				'strategy'    => (string) $resolved['strategy'],
			];
		}

		if ( 1 === count( $hits ) ) {
			return $hits[0];
		}
		if ( count( $hits ) > 1 ) {
			return self::locator_fail(
				'drift_detected',
				'The anchor text occurs in more than one block, so its position is ambiguous.'
			);
		}
		if ( '' !== $refusal ) {
			return self::locator_fail( $refusal, self::refusal_reason( $refusal ) );
		}
		return null !== $last_fail
			? $last_fail
			: self::locator_fail( 'drift_detected', 'The anchor text was not found in this post.' );
	}

	/**
	 * Fixed, human-readable sentence for a typed refusal. Never an exception
	 * message, never a content excerpt, never a query (threat-model I-1). Pure.
	 *
	 * @param string $status Typed status.
	 * @return string
	 */
	public static function refusal_reason( string $status ): string {
		switch ( $status ) {
			case 'already_linked':
				return 'That text already links to the same destination.';
			case 'nested_anchor':
				return 'That text is already inside a link, and links cannot be nested.';
			case 'code_block':
				return 'That text is inside a code or preformatted block, which is kept verbatim.';
			case 'builder_owned':
				return 'This page is built with a page builder, so SearchChamp does not modify its layout.';
			case 'post_not_found':
				return 'That page no longer exists on this site.';
			case 'write_failed':
				return 'The change could not be saved, so the original content was restored.';
			default:
				return 'The link could not be applied.';
		}
	}

	// =====================================================================
	// PURE: backup codec
	// =====================================================================

	/**
	 * Encode a backup record for post-meta storage.
	 *
	 * Base64 is load-bearing, not decoration. The raw pre-insert post_content
	 * cannot be stored as-is because (a) `update_metadata()` unslashes its input, so
	 * a literal backslash in the article would be silently eaten, and (b) the
	 * obvious alternative — fix-history's `value_before` — is passed through
	 * `wp_kses_post()`, which rewrites HTML comments and collapses `--` runs, and
	 * HTML comments ARE the block-delimiter grammar. Base64's alphabet contains
	 * neither backslashes nor `-`-runs-in-comments, and it round-trips exactly.
	 *
	 * @param array $payload { before, after_hash, at, fix_id, item_ids }.
	 * @return string
	 */
	public static function encode_backup( array $payload ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Benign: a transport encoding for content storage, NOT code obfuscation. See the docblock above for why raw storage corrupts the payload.
		return base64_encode( (string) wp_json_encode( $payload ) );
	}

	/**
	 * Decode a backup record. Returns null for anything that is not a well-formed
	 * record carrying a `before` string — a corrupt backup must never be mistaken
	 * for an empty one (which would blank the post).
	 *
	 * @param string $raw Stored meta value.
	 * @return array|null
	 */
	public static function decode_backup( string $raw ): ?array {
		if ( '' === $raw ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Benign: decodes this plugin's OWN backup written by encode_backup(). Strict mode ($strict = true) so malformed input returns false rather than garbage.
		$json = base64_decode( $raw, true );
		if ( false === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || ! isset( $data['before'] ) || ! is_string( $data['before'] ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * The post-meta key holding the backup for one batch. Underscore-prefixed so
	 * WordPress treats it as protected and never exposes it over the REST meta API
	 * (threat-model I-3). Pure.
	 *
	 * @param string $fix_id Batch id.
	 * @return string
	 */
	public static function backup_key( string $fix_id ): string {
		return self::BACKUP_META_PREFIX . md5( $fix_id );
	}

	/**
	 * The per-request item cap, filterable, clamped to a sane range. Pure-ish (one
	 * filter call).
	 *
	 * @return int
	 */
	public static function max_items(): int {
		$max = (int) apply_filters( self::MAX_ITEMS_FILTER, self::MAX_ITEMS_DEFAULT );
		return max( 1, min( 500, $max ) );
	}

	// =====================================================================
	// WordPress boundary
	// =====================================================================

	/**
	 * The site's own host, used for the same-host target check.
	 *
	 * @return string
	 */
	public static function site_host(): string {
		$parts = wp_parse_url( home_url( '/' ) );
		return is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
	}

	/**
	 * Apply a whole batch. Every item is independent: a failure records its typed
	 * status and the loop CONTINUES, which is what makes an apply-all usable when
	 * one suggestion has drifted.
	 *
	 * @param string $fix_id        Batch id (the replay key).
	 * @param string $connection_id Connection id, recorded in history.
	 * @param array  $items         Raw wire items.
	 * @return array{ok:bool,fix_id:string,applied_count:int,failed_count:int,items:array<int,array>}
	 */
	public static function apply_batch( string $fix_id, string $connection_id, array $items ): array {
		$site_host = self::site_host();
		$results   = [];
		$applied   = 0;
		$failed    = 0;
		$backups   = []; // post_id => pre-batch post_content (captured once per post).

		foreach ( $items as $raw ) {
			$result = self::apply_item(
				$fix_id,
				$connection_id,
				is_array( $raw ) ? $raw : [],
				$site_host,
				$backups
			);
			if ( 'applied' === $result['status'] ) {
				++$applied;
			} else {
				++$failed;
			}
			$results[] = $result;
		}

		return [
			'ok'            => $applied > 0,
			'fix_id'        => $fix_id,
			'applied_count' => $applied,
			'failed_count'  => $failed,
			'items'         => $results,
		];
	}

	/**
	 * Apply one item.
	 *
	 * The gate order is deliberate: the cheapest and most security-relevant checks
	 * run first, and nothing touches the database before the payload is proven sane.
	 *
	 * @param string $fix_id        Batch id.
	 * @param string $connection_id Connection id.
	 * @param array  $raw           One wire item.
	 * @param string $site_host     Site host.
	 * @param array  $backups       By-reference map of post_id => pre-batch content.
	 * @return array{item_id:string,status:string,post_id:int,reason?:string,revision_id?:int,history_id?:int,anchor_text?:string,target_url?:string,strategy?:string}
	 */
	public static function apply_item( string $fix_id, string $connection_id, array $raw, string $site_host, array &$backups ): array {
		$validated = self::validate_item( $raw, $site_host );
		if ( empty( $validated['ok'] ) ) {
			return [
				'item_id' => (string) ( $validated['item_id'] ?? '' ),
				'status'  => (string) $validated['status'],
				'post_id' => 0,
				'reason'  => (string) $validated['reason'],
			];
		}

		$item    = $validated['item'];
		$post_id = (int) $item['post_id'];
		$item_id = (string) $item['item_id'];

		$post = get_post( $post_id );
		if ( null === $post || ! self::is_eligible_post( $post ) ) {
			return self::item_result( $item_id, 'post_not_found', $post_id );
		}

		// Fail closed on a page-builder-owned layout: its real content lives in
		// builder meta, so editing post_content would corrupt the page.
		if ( class_exists( 'AtlioSEO_Block_Converter' ) && '' !== AtlioSEO_Block_Converter::detect_builder( $post_id ) ) {
			return self::item_result( $item_id, 'builder_owned', $post_id );
		}

		$before = (string) $post->post_content;

		$resolved = self::resolve_in_content( $before, $item['locator'], $item['anchor_text'], $item['target_url'] );
		if ( empty( $resolved['ok'] ) ) {
			return self::item_result(
				$item_id,
				(string) $resolved['status'],
				$post_id,
				(string) ( $resolved['reason'] ?? '' )
			);
		}

		$after = self::splice_anchor(
			$before,
			(int) $resolved['byte_start'],
			(int) $resolved['byte_len'],
			$item['target_url'],
			$item['rel'],
			$item['attrs']
		);

		// Capture the pre-batch content ONCE per post, BEFORE the first mutation, so
		// two items landing in the same post still revert to the true pre-batch state.
		if ( ! isset( $backups[ $post_id ] ) ) {
			$backups[ $post_id ] = $before;
		}

		// A revision of the PRE-insert state: a human-visible restore point in
		// wp-admin and the correlation handle the platform contract reports. Revert
		// does NOT depend on it (revisions can be disabled site-wide).
		$revision_id = self::save_revision( $post_id );

		if ( ! self::write_content( $post_id, $after ) ) {
			self::write_content( $post_id, $before ); // Restore; never leave a half-write.
			return self::item_result( $item_id, 'write_failed', $post_id );
		}

		self::store_backup( $post_id, $fix_id, $backups[ $post_id ], $after, $item_id );

		$history_id = self::log_applied( $fix_id, $connection_id, $post_id, $item );

		return [
			'item_id'     => $item_id,
			'status'      => 'applied',
			'post_id'     => $post_id,
			'revision_id' => $revision_id,
			'history_id'  => $history_id,
			'anchor_text' => $item['anchor_text'],
			'target_url'  => $item['target_url'],
			'strategy'    => (string) $resolved['strategy'],
		];
	}

	/**
	 * Build a per-item failure result with the canonical reason for that status.
	 *
	 * @param string $item_id Item id.
	 * @param string $status  Typed status.
	 * @param int    $post_id Post id (0 when unresolved).
	 * @param string $reason  Optional override reason.
	 * @return array{item_id:string,status:string,post_id:int,reason:string}
	 */
	private static function item_result( string $item_id, string $status, int $post_id, string $reason = '' ): array {
		return [
			'item_id' => $item_id,
			'status'  => $status,
			'post_id' => $post_id,
			'reason'  => '' !== $reason ? $reason : self::refusal_reason( $status ),
		];
	}

	/**
	 * Whether a post may be mutated by this feature.
	 *
	 * Deliberately STRICTER than AtlioSEO_Draft_Receiver::safe_post_type(), which
	 * falls back to 'post' for an unknown type. Redirecting a MUTATION to a
	 * different post would be worse than refusing it, so this refuses.
	 *
	 * @param object $post A WP_Post (or the test stub's equivalent).
	 * @return bool
	 */
	public static function is_eligible_post( $post ): bool {
		$type   = (string) ( $post->post_type ?? '' );
		$status = (string) ( $post->post_status ?? '' );

		if ( in_array( $type, [ 'attachment', 'revision', 'nav_menu_item' ], true ) ) {
			return false;
		}
		if ( in_array( $status, [ 'trash', 'auto-draft' ], true ) ) {
			return false;
		}
		return '' !== $type;
	}

	/**
	 * Write post_content and VERIFY the exact bytes landed.
	 *
	 * `wp_slash()` is required because wp_update_post() unslashes its input, so an
	 * unslashed write would silently eat a literal backslash anywhere in the
	 * article. The read-back then proves the round-trip: reporting `applied` on the
	 * strength of wp_update_post()'s return value alone would report ATTEMPTED, not
	 * LANDED — and the platform charges on `applied_count` (skeptic P1-2).
	 *
	 * @param int    $post_id Target post.
	 * @param string $content Exact content to store.
	 * @return bool True only when the stored content is byte-identical to $content.
	 */
	public static function write_content( int $post_id, string $content ): bool {
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => wp_slash( $content ),
			]
		);
		$stored = get_post( $post_id );
		return null !== $stored && (string) $stored->post_content === $content;
	}

	/**
	 * Save a revision of the current post state, returning its id (0 when
	 * revisions are unavailable or disabled).
	 *
	 * @param int $post_id Target post.
	 * @return int
	 */
	public static function save_revision( int $post_id ): int {
		if ( ! function_exists( 'wp_save_post_revision' ) ) {
			return 0;
		}
		$revision = wp_save_post_revision( $post_id );
		return is_numeric( $revision ) ? (int) $revision : 0;
	}

	/**
	 * Persist (or refresh) the backup record for one post within one batch.
	 *
	 * `before` is always the PRE-BATCH content; `after_hash` is refreshed to the
	 * latest stored content so the revert staleness guard stays accurate when a
	 * batch touches the same post twice.
	 *
	 * @param int    $post_id Target post.
	 * @param string $fix_id  Batch id.
	 * @param string $before  Pre-batch content.
	 * @param string $after   Content just written.
	 * @param string $item_id The item that was just applied.
	 * @return void
	 */
	public static function store_backup( int $post_id, string $fix_id, string $before, string $after, string $item_id ): void {
		$key      = self::backup_key( $fix_id );
		$existing = self::decode_backup( (string) get_post_meta( $post_id, $key, true ) );
		$item_ids = ( null !== $existing && isset( $existing['item_ids'] ) && is_array( $existing['item_ids'] ) )
			? $existing['item_ids']
			: [];
		if ( '' !== $item_id && ! in_array( $item_id, $item_ids, true ) ) {
			$item_ids[] = $item_id;
		}

		update_post_meta(
			$post_id,
			$key,
			self::encode_backup(
				[
					'before'     => $before,
					'after_hash' => hash( 'sha256', $after ),
					'at'         => gmdate( 'c' ),
					'fix_id'     => $fix_id,
					'item_ids'   => $item_ids,
				]
			)
		);
	}

	/**
	 * Write the fix-history row for a successful insertion and return its id — the
	 * handle the existing Fix History Undo button carries.
	 *
	 * `value_applied` is a short human summary (`anchor → url`), NOT the document:
	 * that column is passed through wp_kses_post() and capped at 64 KB (see
	 * encode_backup()'s docblock), so content must never live there.
	 *
	 * @param string $fix_id        Batch id.
	 * @param string $connection_id Connection id.
	 * @param int    $post_id       Target post.
	 * @param array  $item          Normalised item.
	 * @return int The inserted row id (0 when unavailable).
	 */
	private static function log_applied( string $fix_id, string $connection_id, int $post_id, array $item ): int {
		global $wpdb;

		if ( ! class_exists( 'AtlioSEO_Fix_History' ) ) {
			return 0;
		}

		AtlioSEO_Fix_History::log_fix(
			[
				'fix_id'        => self::item_fix_id( $fix_id, (string) $item['item_id'] ),
				'connection_id' => $connection_id,
				'page_url'      => (string) ( get_permalink( $post_id ) ?: '' ),
				'post_id'       => $post_id,
				'issue_type'    => self::ISSUE_TYPE,
				'value_applied' => $item['anchor_text'] . ' → ' . $item['target_url'],
				'value_before'  => '',
				'status'        => 'applied',
				'reason'        => '',
			]
		);

		return isset( $wpdb->insert_id ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * The per-item fix-history handle. The BATCH id remains the replay key; each
	 * item gets a derived, unique handle so the history screen can list and undo
	 * insertions individually. Pure.
	 *
	 * @param string $fix_id  Batch id.
	 * @param string $item_id Item id.
	 * @return string
	 */
	public static function item_fix_id( string $fix_id, string $item_id ): string {
		return '' === $item_id ? $fix_id : $fix_id . ':' . $item_id;
	}

	// =====================================================================
	// Revert
	// =====================================================================

	/**
	 * Revert one applied insertion, driven from the existing Fix History Undo
	 * button. Restores the pre-batch content of that row's post BYTE-IDENTICALLY.
	 *
	 * Called from AtlioSEO_Fix_History::undo_fix() for a `link_insert` row.
	 *
	 * @param object $row A fix-history row.
	 * @return array{ok:bool,post_id:int,field:string,restored_to:string,cleared:bool}|WP_Error
	 */
	public static function revert_row( $row ) {
		$post_id = (int) ( $row->post_id ?? 0 );
		$handle  = (string) ( $row->fix_id ?? '' );
		$fix_id  = self::batch_id_from_handle( $handle );

		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return new WP_Error(
				'atlio_undo_post_missing',
				__( 'The page to restore no longer exists on this site.', 'searchchamp-seo' ),
				[ 'status' => 404 ]
			);
		}

		$restored = self::restore_post( $post_id, $fix_id );
		if ( is_wp_error( $restored ) ) {
			return $restored;
		}

		AtlioSEO_Fix_History::log_fix(
			[
				'fix_id'        => 'undo:' . $handle,
				'connection_id' => (string) ( $row->connection_id ?? '' ),
				'page_url'      => (string) ( $row->page_url ?? '' ),
				'post_id'       => $post_id,
				'issue_type'    => self::ISSUE_TYPE_UNDO,
				'value_applied' => (string) ( $row->value_applied ?? '' ),
				'value_before'  => '',
				'status'        => 'applied',
				'reason'        => '',
			]
		);

		return [
			'ok'          => true,
			'post_id'     => $post_id,
			'field'       => self::ISSUE_TYPE,
			'restored_to' => (string) ( $row->value_applied ?? '' ),
			'cleared'     => true,
		];
	}

	/**
	 * Revert an entire batch: every post the batch touched, each guarded
	 * independently, with a per-post outcome so a single stale post does not hide
	 * the rest (pm 148 — a bulk write must never hide a rejection).
	 *
	 * @param string $fix_id Batch id.
	 * @return array{ok:bool,fix_id:string,reverted:array<int,int>,failed:array<int,array{post_id:int,reason:string}>}
	 */
	public static function revert_batch( string $fix_id ): array {
		$reverted = [];
		$failed   = [];

		foreach ( self::posts_with_backup( $fix_id ) as $post_id ) {
			$result = self::restore_post( (int) $post_id, $fix_id );
			if ( is_wp_error( $result ) ) {
				$failed[] = [
					'post_id' => (int) $post_id,
					'reason'  => $result->get_error_code(),
				];
				continue;
			}
			$reverted[] = (int) $post_id;
		}

		// Terminalise the history rows for the posts that actually came back. Without
		// this the Fix History table keeps showing those insertions as `applied` with a
		// live Undo button whose backup this method just consumed — a button that can
		// only fail. The single-row path gets this from Fix_History::undo_fix(); this
		// second entry point has to mirror it or the two paths disagree.
		if ( ! empty( $reverted ) && class_exists( 'AtlioSEO_Fix_History' ) ) {
			AtlioSEO_Fix_History::mark_batch_reverted( $fix_id, $reverted );
		}

		return [
			'ok'       => ! empty( $reverted ),
			'fix_id'   => $fix_id,
			'reverted' => $reverted,
			'failed'   => $failed,
		];
	}

	/**
	 * Restore one post's pre-batch content.
	 *
	 * The staleness guard is the exact analogue of the one undo_fix() already
	 * applies to meta fixes: if the live content no longer hashes to what Atlio
	 * left behind, somebody edited the post since, and restoring would destroy
	 * their newer edit — so refuse instead.
	 *
	 * @param int    $post_id Target post.
	 * @param string $fix_id  Batch id.
	 * @return true|WP_Error
	 */
	public static function restore_post( int $post_id, string $fix_id ) {
		$key    = self::backup_key( $fix_id );
		$backup = self::decode_backup( (string) get_post_meta( $post_id, $key, true ) );

		if ( null === $backup ) {
			return new WP_Error(
				'atlio_undo_no_backup',
				__( 'SearchChamp has no saved copy of this page from before the change, so it cannot be restored here.', 'searchchamp-seo' ),
				[ 'status' => 422 ]
			);
		}

		$post    = get_post( $post_id );
		$current = null !== $post ? (string) $post->post_content : '';

		if ( hash( 'sha256', $current ) !== (string) ( $backup['after_hash'] ?? '' ) ) {
			return new WP_Error(
				'atlio_undo_stale',
				__( 'This page changed since SearchChamp added the link, so undoing would overwrite the newer version.', 'searchchamp-seo' ),
				[ 'status' => 409 ]
			);
		}

		if ( ! self::write_content( $post_id, (string) $backup['before'] ) ) {
			return new WP_Error(
				'atlio_undo_write_failed',
				__( 'The previous version could not be saved back to this page.', 'searchchamp-seo' ),
				[ 'status' => 500 ]
			);
		}

		delete_post_meta( $post_id, $key );

		return true;
	}

	/**
	 * The batch id encoded in a per-item fix-history handle. Pure.
	 *
	 * @param string $handle e.g. `batch-uuid:item-uuid`.
	 * @return string
	 */
	public static function batch_id_from_handle( string $handle ): string {
		$pos = strpos( $handle, ':' );
		return ( false === $pos ) ? $handle : substr( $handle, 0, $pos );
	}

	/**
	 * Every post id carrying a backup for the given batch.
	 *
	 * @param string $fix_id Batch id.
	 * @return int[]
	 */
	public static function posts_with_backup( string $fix_id ): array {
		global $wpdb;

		$key = self::backup_key( $fix_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Delete backups older than BACKUP_TTL_DAYS, in bounded batches so a large
	 * table is never locked for long. Mirrors
	 * AtlioSEO_Fix_History::prune_old_entries(); without it the plugin would leak a
	 * full copy of post_content per touched post, per batch, forever.
	 *
	 * @return int Number of backup rows deleted.
	 */
	public static function prune_backups(): int {
		global $wpdb;

		$like    = $wpdb->esc_like( self::BACKUP_META_PREFIX ) . '%';
		$cutoff  = time() - ( self::BACKUP_TTL_DAYS * DAY_IN_SECONDS );
		$deleted = 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$like
			)
		);

		foreach ( (array) $rows as $row ) {
			$backup = self::decode_backup( (string) ( $row->meta_value ?? '' ) );
			$at     = ( null !== $backup && isset( $backup['at'] ) ) ? strtotime( (string) $backup['at'] ) : false;

			// A corrupt or undated backup is unusable for a restore, so it is pruned
			// on the same schedule rather than kept forever.
			if ( false !== $at && $at >= $cutoff ) {
				continue;
			}

			delete_post_meta( (int) ( $row->post_id ?? 0 ), (string) ( $row->meta_key ?? '' ) );
			++$deleted;
		}

		return $deleted;
	}
}
