<?php
/**
 * Frontend meta tag output.
 *
 * Yields to major SEO plugins (Yoast, Rank Math, AIOSEO, SEOPress) when active.
 * Only outputs on singular pages that have Atlio SEO meta data stored.
 *
 * REV1-01 — no-host title/canonical duplication (fixed): when NO host SEO plugin
 * owns output, the document `<title>` and `rel=canonical` are NOT echoed at
 * wp_head. Echoing them there stacked a SECOND `<title>` on top of the theme's
 * title-tag support (`_wp_render_title_tag`) and a SECOND canonical on top of
 * core's `rel_canonical` — two of each, site-wide. Instead we FILTER the values
 * the theme/core already render: the title via `pre_get_document_title` and the
 * canonical via `get_canonical_url`, and we ONLY override when an Atlio value
 * actually exists for the post (otherwise we defer entirely, returning the
 * passed-through value unchanged). The wp_head emitter now only prints the
 * non-duplicating description + Open Graph block.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Frontend {

	public static function init(): void {
		// Non-duplicating tags (description + Open Graph) are printed directly.
		add_action( 'wp_head', [ __CLASS__, 'output_meta_tags' ], 1 );

		// Title + canonical are set by FILTERING what the theme/core already
		// render — never by echoing our own tag (REV1-01). Priority 20 so we win
		// over earlier defaults but a later, more specific filter can still adjust.
		add_filter( 'pre_get_document_title', [ __CLASS__, 'filter_document_title' ], 20 );
		add_filter( 'get_canonical_url', [ __CLASS__, 'filter_canonical_url' ], 20, 2 );
	}

	/**
	 * Print the description + Open Graph block on singular pages when no host SEO
	 * plugin owns output. Never prints `<title>` or `rel=canonical` — those are
	 * handled through the document-title / canonical filters so we do not
	 * duplicate the theme title-tag or core's rel_canonical (REV1-01).
	 */
	public static function output_meta_tags(): void {
		// Yield to installed SEO plugins — they own the output. Uses the shared
		// detector (class-seo-host.php) so the yield decision here matches exactly
		// what the edit surfaces write to (Yoast > Rank Math > AIOSEO > SEOPress).
		if ( AtlioSEO_SEO_Host::host_active() ) {
			return;
		}

		if ( ! is_singular() ) {
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		$title  = get_post_meta( $post_id, '_atlio_seo_title', true ) ?: get_the_title();
		$desc   = get_post_meta( $post_id, '_atlio_seo_description', true );
		$og_t   = get_post_meta( $post_id, '_atlio_seo_og_title', true ) ?: $title;
		$og_d   = get_post_meta( $post_id, '_atlio_seo_og_description', true ) ?: $desc;
		$og_img = get_post_meta( $post_id, '_atlio_seo_og_image', true )
				  ?: get_the_post_thumbnail_url( $post_id, 'large' );

		// NOTE (REV1-01): the document <title> is set via pre_get_document_title
		// and the canonical via get_canonical_url — deliberately NOT echoed here.
		// Emitting them at wp_head duplicated the theme's title-tag + core's
		// rel_canonical on every singular page.

		if ( $desc ) {
			echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}

		echo '<meta property="og:title" content="' . esc_attr( $og_t ) . '" />' . "\n";

		if ( $og_d ) {
			echo '<meta property="og:description" content="' . esc_attr( $og_d ) . '" />' . "\n";
		}

		if ( $og_img ) {
			echo '<meta property="og:image" content="' . esc_url( $og_img ) . '" />' . "\n";
		}

		echo '<meta property="og:url" content="' . esc_url( get_permalink() ) . '" />' . "\n";
		echo '<meta property="og:type" content="article" />' . "\n";
	}

	/**
	 * `pre_get_document_title` filter: override the document title with the Atlio
	 * title ONLY when one exists for this singular post and no host plugin owns
	 * output. Otherwise return the passed-through value UNCHANGED so the theme/core
	 * builds the title normally — no second `<title>` is ever produced (REV1-01).
	 *
	 * @param string $title Title computed so far ('' means "not yet decided").
	 * @return string
	 */
	public static function filter_document_title( $title ): string {
		$atlio = self::atlio_meta( '_atlio_seo_title' );
		return null !== $atlio ? $atlio : (string) $title;
	}

	/**
	 * `get_canonical_url` filter: override the canonical URL with the Atlio
	 * canonical ONLY when one exists for this singular post and no host plugin owns
	 * output. Otherwise return core's computed canonical UNCHANGED — no second
	 * `rel=canonical` is ever produced (REV1-01).
	 *
	 * @param string      $canonical_url Canonical URL core computed.
	 * @param \WP_Post|object|null $post  The post the canonical is for.
	 * @return string
	 */
	public static function filter_canonical_url( $canonical_url, $post = null ): string {
		$post_id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : null;
		$atlio   = self::atlio_meta( '_atlio_seo_canonical', $post_id );
		return null !== $atlio ? $atlio : (string) $canonical_url;
	}

	/**
	 * Return a non-empty Atlio meta value for the current (or given) singular post
	 * when this plugin owns SEO output, or null to signal "defer — do not
	 * override". Centralises the host-active / is_singular / value-present guards
	 * so title + canonical share exactly one override discipline.
	 *
	 * @param string   $key     Meta key (e.g. '_atlio_seo_title').
	 * @param int|null $post_id Optional explicit post id (canonical filter passes it).
	 * @return string|null The value when it should override, else null.
	 */
	private static function atlio_meta( string $key, ?int $post_id = null ): ?string {
		if ( AtlioSEO_SEO_Host::host_active() ) {
			return null;
		}
		if ( ! is_singular() ) {
			return null;
		}
		$post_id = $post_id ?: (int) get_the_ID();
		if ( $post_id <= 0 ) {
			return null;
		}
		$value = (string) get_post_meta( $post_id, $key, true );
		return '' !== $value ? $value : null;
	}
}
