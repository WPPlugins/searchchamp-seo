<?php
/**
 * Shared page-builder content-extraction engine (spec-105 US2, FR-008 —
 * "the hard problem").
 *
 * The .md twin generator (class-markdown-twin.php) and, in future, the full
 * schema field-filler (spec-107) both need the REAL rendered body text of a
 * page — but a page built with Elementor or Bricks stores that content in a
 * separate JSON postmeta field entirely, leaving `post_content` empty or a
 * placeholder shortcode. `apply_filters( 'the_content', $post->post_content )`
 * alone therefore returns empty/minimal content for those two builders.
 *
 * Gutenberg (core `do_blocks`) and an ACTIVE Divi (its own registered
 * `[et_pb_*]` shortcodes, expanded by core `do_shortcode`) are BOTH already
 * hooked onto the `the_content` filter by WordPress/the theme itself — no
 * separate parse_blocks()/do_shortcode() call is needed here for either;
 * extract() falls through to `the_content` for anything that isn't a
 * recognised builder-specific postmeta shape, and that fallback already
 * covers both.
 *
 * Public-field allow-list (FR-008): only the two named, explicit postmeta
 * keys below are ever read, each via `get_post_meta( $id, KEY, true )` —
 * NEVER a bare `get_post_meta( $id )` that would iterate every meta row on
 * the post (no secret/private-meta leakage surface).
 *
 * Output is HTML, not flattened plain text — a heading widget becomes a
 * real `<h2>` (etc.), a rich-text widget's own HTML passes through as-is —
 * so the downstream HTML-to-Markdown conversion produces genuinely
 * structured Markdown (headings, paragraphs, lists), not an unstructured
 * text blob. Covers the highest-value, most common element types per
 * builder (heading / rich-text / button / list) with a documented,
 * extensible pattern for adding more; an unrecognised element type is
 * silently skipped, never fatal, and an empty/all-unrecognised extraction
 * falls through to `the_content` rather than serving a truncated twin.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Content_Extractor {

	const META_ELEMENTOR = '_elementor_data';
	const META_BRICKS    = '_bricks_page_content_2';

	const VALID_HEADING_TAGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

	/**
	 * Extract the real rendered HTML body of a post, trying each recognised
	 * page-builder's own postmeta shape first, then falling through to
	 * `the_content` (which itself already covers Gutenberg + active Divi).
	 *
	 * @param object $post WP_Post-like (needs ->ID and ->post_content).
	 * @return string HTML.
	 */
	public static function extract( $post ): string {
		$id = (int) ( $post->ID ?? 0 );

		if ( $id > 0 ) {
			$elementor_data = get_post_meta( $id, self::META_ELEMENTOR, true );
			if ( is_string( $elementor_data ) && '' !== $elementor_data ) {
				$html = self::extract_elementor( $elementor_data );
				if ( '' !== trim( $html ) ) {
					return $html;
				}
			}

			$bricks_data = get_post_meta( $id, self::META_BRICKS, true );
			if ( is_string( $bricks_data ) && '' !== $bricks_data ) {
				$html = self::extract_bricks( $bricks_data );
				if ( '' !== trim( $html ) ) {
					return $html;
				}
			}
		}

		return (string) apply_filters( 'the_content', (string) ( $post->post_content ?? '' ) );
	}

	// -----------------------------------------------------------------
	// Elementor (_elementor_data — a nested tree: section > column > widget)
	// -----------------------------------------------------------------

	/**
	 * Pure — parse an `_elementor_data` JSON string into HTML. Never throws;
	 * malformed JSON or an unrecognised shape returns ''.
	 *
	 * @param string $json Raw `_elementor_data` postmeta value.
	 * @return string HTML.
	 */
	public static function extract_elementor( string $json ): string {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return '';
		}
		return self::walk_elementor( $data );
	}

	/**
	 * @param array<int, mixed> $elements
	 * @return string
	 */
	private static function walk_elementor( array $elements ): string {
		$parts = [];
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : [];
			$widget   = self::elementor_widget_html( (string) ( $element['widgetType'] ?? '' ), $settings );
			if ( '' !== $widget ) {
				$parts[] = $widget;
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$nested = self::walk_elementor( $element['elements'] );
				if ( '' !== $nested ) {
					$parts[] = $nested;
				}
			}
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * @param string               $widget_type Elementor `widgetType`.
	 * @param array<string, mixed> $settings    Elementor `settings` object.
	 * @return string HTML for this ONE widget, or '' if unrecognised/empty.
	 */
	private static function elementor_widget_html( string $widget_type, array $settings ): string {
		switch ( $widget_type ) {
			case 'heading':
				$title = is_string( $settings['title'] ?? null ) ? $settings['title'] : '';
				if ( '' === trim( wp_strip_all_tags( $title ) ) ) {
					return '';
				}
				$tag = $settings['header_size'] ?? '';
				$tag = in_array( $tag, self::VALID_HEADING_TAGS, true ) ? $tag : 'h2';
				return '<' . $tag . '>' . esc_html( $title ) . '</' . $tag . '>';

			case 'text-editor':
				// Elementor's own WYSIWYG output is already trusted HTML —
				// same trust level as post_content itself elsewhere in this
				// codebase; escaping it here would double-encode and break it.
				$editor = is_string( $settings['editor'] ?? null ) ? $settings['editor'] : '';
				return '' !== trim( wp_strip_all_tags( $editor ) ) ? $editor : '';

			case 'button':
				$text = is_string( $settings['text'] ?? null ) ? $settings['text'] : '';
				return '' !== trim( wp_strip_all_tags( $text ) ) ? '<p>' . esc_html( $text ) . '</p>' : '';

			case 'icon-list':
				$items = is_array( $settings['icon_list'] ?? null ) ? $settings['icon_list'] : [];
				$lis   = [];
				foreach ( $items as $item ) {
					$text = is_array( $item ) && is_string( $item['text'] ?? null ) ? $item['text'] : '';
					if ( '' !== trim( wp_strip_all_tags( $text ) ) ) {
						$lis[] = '<li>' . esc_html( $text ) . '</li>';
					}
				}
				return $lis ? '<ul>' . implode( '', $lis ) . '</ul>' : '';

			default:
				return '';
		}
	}

	// -----------------------------------------------------------------
	// Bricks (_bricks_page_content_2 — a flat array of {name, settings})
	// -----------------------------------------------------------------

	/**
	 * Pure — parse a `_bricks_page_content_2` JSON string into HTML. Never
	 * throws; malformed JSON or an unrecognised shape returns ''.
	 *
	 * @param string $json Raw `_bricks_page_content_2` postmeta value.
	 * @return string HTML.
	 */
	public static function extract_bricks( string $json ): string {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return '';
		}
		// Some Bricks versions/contexts wrap the flat element list under a
		// top-level "content" key rather than the array being the list itself.
		$elements = isset( $data['content'] ) && is_array( $data['content'] ) ? $data['content'] : $data;

		$parts = [];
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : [];
			$html     = self::bricks_element_html( (string) ( $element['name'] ?? '' ), $settings );
			if ( '' !== $html ) {
				$parts[] = $html;
			}
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * @param string               $name     Bricks element `name` (its type).
	 * @param array<string, mixed> $settings Bricks element `settings`.
	 * @return string HTML for this ONE element, or '' if unrecognised/empty.
	 */
	private static function bricks_element_html( string $name, array $settings ): string {
		switch ( $name ) {
			case 'heading':
				$text = is_string( $settings['text'] ?? null ) ? $settings['text'] : '';
				if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
					return '';
				}
				$tag = $settings['tag'] ?? '';
				$tag = in_array( $tag, self::VALID_HEADING_TAGS, true ) ? $tag : 'h2';
				return '<' . $tag . '>' . esc_html( $text ) . '</' . $tag . '>';

			case 'text':
			case 'text-basic':
				// Bricks' "text" element stores rich WYSIWYG HTML (trusted,
				// same as post_content); "text-basic" is plain text.
				$text = is_string( $settings['text'] ?? null ) ? $settings['text'] : '';
				if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
					return '';
				}
				return 'text-basic' === $name ? '<p>' . esc_html( $text ) . '</p>' : $text;

			case 'button':
				$text = is_string( $settings['text'] ?? null ) ? $settings['text'] : '';
				return '' !== trim( wp_strip_all_tags( $text ) ) ? '<p>' . esc_html( $text ) . '</p>' : '';

			default:
				return '';
		}
	}
}
