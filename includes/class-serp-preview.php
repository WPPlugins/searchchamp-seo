<?php
/**
 * Atlio SEO — Google SERP snippet preview (desktop + mobile).
 *
 * A PREVIEW-ONLY surface: it renders how the post's title / description / URL
 * would appear as a Google search result. It carries NO readability engine and
 * NO traffic-light scoring — it simply mirrors the meta the user is already
 * editing, live, as they type.
 *
 * The initial (server-rendered) values are the CURRENTLY-EFFECTIVE meta,
 * resolved host-plugin-aware through AtlioSEO_SEO_Host::read() — so a Yoast /
 * Rank Math / AIOSEO / SEOPress site shows what actually renders, and a
 * no-host site shows the plugin's own `_atlio_seo_*` values. The title falls
 * back to the post title (exactly as Google would) when no meta title is set.
 *
 * ch07 compliance: this class emits NO inline <script>/<style>. All behaviour
 * lives in the enqueued assets/js/serp-preview.js + assets/css/serp-preview.css;
 * every control carries a data-testid.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Serp_Preview {

	/** Google's approximate pixel-bounded truncation, expressed in characters. */
	private const TITLE_MAX_DESKTOP = 60;
	private const DESC_MAX_DESKTOP  = 160;

	/**
	 * The title separator used to approximate a host plugin's rendered title
	 * ("Post Title | Site Name") and to expand a stored `%%sep%%` token. Yoast /
	 * Rank Math sites are template-driven; the exact glyph is site-configurable,
	 * so we use a common, neutral pipe for the preview approximation.
	 */
	private const TITLE_SEPARATOR = '|';

	/**
	 * Assemble the CURRENTLY-EFFECTIVE SERP fields for a post, host-plugin aware.
	 *
	 * Title uses the effective meta title, falling back to the post title (as
	 * Google does). Description uses the effective meta description ('' when
	 * unset — the caller shows an empty-state hint, we never fabricate one).
	 * The URL is the post permalink; display_url is the Google-style breadcrumb.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $plugin  Pre-detected host slug ('' none); null → detect.
	 * @return array{title:string,description:string,url:string,display_url:string,plugin:string}
	 */
	public static function assemble( int $post_id, ?string $plugin = null ): array {
		$plugin      = null === $plugin ? AtlioSEO_SEO_Host::detect() : $plugin;
		$host_active = '' !== $plugin;
		$post_title  = (string) get_the_title( $post_id );

		$title = AtlioSEO_SEO_Host::read( $post_id, $plugin, 'title' );
		if ( '' === $title ) {
			// No per-post title override. On a host-managed (Yoast / Rank Math /
			// AIOSEO / SEOPress) site the site-wide title template renders as
			// "<post title> | <site name>", so approximate that suffix; with no host
			// active, Google shows the bare post title exactly.
			$title = $host_active ? self::apply_site_suffix( $post_title ) : $post_title;
		} else {
			// A stored host title can carry template tokens (%%title%% %%sep%%
			// %%sitename%%…) that would otherwise show literally — expand the known
			// ones and strip any unknown, as the host itself would when rendering.
			$title = self::expand_variables( $title, $post_title );
		}

		$description = self::expand_variables(
			AtlioSEO_SEO_Host::read( $post_id, $plugin, 'description' ),
			$post_title
		);

		$url = (string) get_permalink( $post_id );
		if ( '' === $url || false === $url ) {
			$url = home_url();
		}

		return [
			'title'       => $title,
			'description' => $description,
			'url'         => $url,
			'display_url' => self::display_url( $url ),
			'plugin'      => $plugin,
		];
	}

	/**
	 * Append the "| Site Name" suffix a host plugin's default title template adds
	 * when a post has no per-post title override. Pure. Returns the title unchanged
	 * when the site name or the title itself is empty (nothing meaningful to add).
	 *
	 * @param string $title The bare post/effective title.
	 * @return string
	 */
	public static function apply_site_suffix( string $title ): string {
		$title = trim( $title );
		$site  = trim( (string) get_bloginfo( 'name' ) );
		if ( '' === $title || '' === $site ) {
			return $title;
		}
		return $title . ' ' . self::TITLE_SEPARATOR . ' ' . $site;
	}

	/**
	 * Expand the SEO-plugin title/description template tokens Yoast, Rank Math,
	 * AIOSEO and SEOPress all share into the values they would actually render,
	 * so a stored "%%title%% %%sep%% %%sitename%%" previews as real text instead of
	 * raw variables. Known tokens are substituted; any unknown "%%…%%" token is
	 * stripped (the host renders nothing for a variable it does not recognise).
	 * Whitespace left by empty expansions (e.g. %%page%% on a single result) is
	 * collapsed. Pure. Case-insensitive on the token names.
	 *
	 * @param string $text       Raw stored meta value (may contain %%tokens%%).
	 * @param string $post_title The post title (%%title%% expansion).
	 * @return string
	 */
	public static function expand_variables( string $text, string $post_title ): string {
		if ( false === strpos( $text, '%%' ) ) {
			return $text; // Fast path — nothing to expand.
		}

		$known = [
			'%%sitename%%' => (string) get_bloginfo( 'name' ),
			'%%title%%'    => $post_title,
			'%%sep%%'      => self::TITLE_SEPARATOR,
			'%%page%%'     => '', // No pagination in a single-result preview.
		];
		$text = str_ireplace( array_keys( $known ), array_values( $known ), $text );

		// Strip any remaining unknown "%%…%%" token entirely.
		$text = (string) preg_replace( '/%%[^%]*%%/', '', $text );

		// Collapse whitespace introduced by empty expansions and tidy the ends.
		$text = (string) preg_replace( '/\s{2,}/', ' ', $text );
		return trim( $text );
	}

	/**
	 * Build the Google-style breadcrumb display URL from a permalink:
	 * "example.com › blog › my-post". Pure.
	 *
	 * @param string $url Full permalink.
	 * @return string
	 */
	public static function display_url( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$segments = array_values( array_filter( explode( '/', $path ), static fn( $s ) => '' !== $s ) );
		if ( '' === $host ) {
			return $url;
		}
		return empty( $segments ) ? $host : $host . ' › ' . implode( ' › ', $segments );
	}

	/**
	 * Register + enqueue the preview asset pair. Idempotent; safe to call on any
	 * surface that renders a preview (classic meta box, Bulk Meta editor).
	 */
	public static function enqueue(): void {
		wp_enqueue_style(
			'atlio-seo-serp-preview',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/serp-preview.css',
			[],
			ATLIO_SEO_VERSION
		);
		wp_enqueue_script(
			'atlio-seo-serp-preview',
			ATLIO_SEO_PLUGIN_URL . 'assets/js/serp-preview.js',
			[],
			ATLIO_SEO_VERSION,
			true
		);
	}

	/**
	 * Enqueue on the classic post editor only (skipped in the block editor, which
	 * renders its own preview inside the Gutenberg sidebar).
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_for_editor( string $hook ): void {
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return; // Gutenberg sidebar renders its own preview.
		}
		self::enqueue();
	}

	/**
	 * Render a preview widget. Emits ONLY HTML (+ data-* wiring) — the enqueued
	 * serp-preview.js binds it to the given input selectors and re-renders live;
	 * serp-preview.css styles the desktop/mobile cards. No inline script/style.
	 *
	 * @param int   $post_id Post the preview initialises from.
	 * @param array $opts {
	 *     @type string $title_input   CSS selector for the live title input.
	 *     @type string $desc_input    CSS selector for the live description input.
	 *     @type string $slug_input    Optional CSS selector for a slug input.
	 *     @type string $scope         'document' (default) or 'row' (closest <tr>).
	 *     @type bool   $collapsed      Start hidden (bulk row-expand). Default false.
	 * }
	 */
	public static function render( int $post_id, array $opts = [] ): void {
		$fields = self::assemble( $post_id );

		$title_input   = (string) ( $opts['title_input'] ?? '#atlio_seo_title' );
		$desc_input    = (string) ( $opts['desc_input'] ?? '#atlio_seo_description' );
		$slug_input    = (string) ( $opts['slug_input'] ?? '' );
		$scope         = 'row' === ( $opts['scope'] ?? 'document' ) ? 'row' : 'document';
		$scope_selector = (string) ( $opts['scope_selector'] ?? '' );
		$collapsed     = ! empty( $opts['collapsed'] );

		$wrap_attr = $collapsed ? ' hidden' : '';
		?>
		<div
			class="atlio-serp-preview is-desktop"
			data-atlio-serp
			data-testid="atlio-serp-preview"
			data-scope="<?php echo esc_attr( $scope ); ?>"
			data-scope-selector="<?php echo esc_attr( $scope_selector ); ?>"
			data-title-input="<?php echo esc_attr( $title_input ); ?>"
			data-desc-input="<?php echo esc_attr( $desc_input ); ?>"
			data-slug-input="<?php echo esc_attr( $slug_input ); ?>"
			data-fallback-title="<?php echo esc_attr( (string) get_the_title( $post_id ) ); ?>"
			data-base-url="<?php echo esc_attr( $fields['url'] ); ?>"
			<?php echo $wrap_attr; // phpcs:ignore WordPress.Security.EscapeOutput ?>
		>
			<div class="atlio-serp-toolbar">
				<span class="atlio-serp-label"><?php esc_html_e( 'Search result preview', 'searchchamp-seo' ); ?></span>
				<span class="atlio-serp-devices">
					<button type="button" class="atlio-serp-device active" data-atlio-serp-device="desktop" data-testid="atlio-serp-device-desktop"><?php esc_html_e( 'Desktop', 'searchchamp-seo' ); ?></button>
					<button type="button" class="atlio-serp-device" data-atlio-serp-device="mobile" data-testid="atlio-serp-device-mobile"><?php esc_html_e( 'Mobile', 'searchchamp-seo' ); ?></button>
				</span>
			</div>
			<div class="atlio-serp-card">
				<div class="atlio-serp-url" data-atlio-serp-url><?php echo esc_html( $fields['display_url'] ); ?></div>
				<div class="atlio-serp-title" data-atlio-serp-title data-testid="atlio-serp-title"><?php echo esc_html( self::truncate( '' !== $fields['title'] ? $fields['title'] : (string) get_the_title( $post_id ), self::TITLE_MAX_DESKTOP ) ); ?></div>
				<div class="atlio-serp-desc" data-atlio-serp-desc data-testid="atlio-serp-desc"><?php echo esc_html( self::truncate( $fields['description'], self::DESC_MAX_DESKTOP ) ); ?></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Character-bounded truncation with an ellipsis (server-side parity with the
	 * JS). Pure.
	 *
	 * @param string $text Text to bound.
	 * @param int    $max  Max characters.
	 * @return string
	 */
	public static function truncate( string $text, int $max ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
	}
}
