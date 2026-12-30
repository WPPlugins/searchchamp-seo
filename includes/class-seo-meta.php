<?php
/**
 * SEO meta box for posts and pages.
 *
 * Adds an "Atlio SEO" meta box to the post/page editor with fields for:
 *   - Focus Keyword
 *   - Meta Title
 *   - Meta Description
 *
 * Data stored as post meta:
 *   _atlio_seo_keyword     — focus keyword
 *   _atlio_seo_title       — custom meta title
 *   _atlio_seo_description — custom meta description
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Meta {

	private static string $nonce_action = 'atlio_seo_meta_nonce';
	private static string $nonce_field  = 'atlio_seo_nonce';

	public static function init(): void {
		add_action( 'add_meta_boxes',        [ __CLASS__, 'register_meta_box' ] );
		add_action( 'save_post',             [ __CLASS__, 'save_meta' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
	}

	/**
	 * Screens this meta box's assets belong on. The box renders on the classic
	 * post editor only (register_meta_box() bails in the block editor, which has
	 * the Gutenberg sidebar instead), so nothing here may load anywhere else.
	 *
	 * Pure, so the scoping is unit-testable without a WordPress screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return bool
	 */
	public static function is_editor_screen( string $hook ): bool {
		return in_array( $hook, [ 'post.php', 'post-new.php' ], true );
	}

	/**
	 * Enqueue the meta box's stylesheet and controller.
	 *
	 * Both used to be printed inline — a <script> inside render_meta_box() and a
	 * <style> echoed from `admin_head` — which wordpress.org review round 1
	 * (2026-08-24, item 2) flagged. The dynamic values the script used to have
	 * interpolated into it (the nonce and every user-facing string) now travel
	 * via wp_localize_script; the post id rides on a data-attribute in the box's
	 * own markup.
	 *
	 * The controller no-ops when the box is absent, so scoping to the post editor
	 * screen is sufficient and there is no need to guess the post type here.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( ! self::is_editor_screen( $hook ) ) {
			return;
		}

		// The box is classic-editor only — register_meta_box() bails when the
		// screen is the block editor, which has the Gutenberg sidebar instead —
		// so neither asset has anything to act on there. Mirrors
		// AtlioSEO_Serp_Preview::enqueue_for_editor(), which already makes the
		// same call for the same reason.
		//
		// Deliberately degrades OPEN: an undeterminable screen loads the assets.
		// The controller is inert without its markup, so a needless load costs a
		// few KB, whereas a needless SKIP leaves the classic editor's Save and AI
		// buttons dead.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}

		wp_enqueue_style(
			'atlio-seo-meta-box',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/meta-box.css',
			[],
			ATLIO_SEO_VERSION
		);

		wp_enqueue_script(
			'atlio-seo-meta-box',
			ATLIO_SEO_PLUGIN_URL . 'assets/js/meta-box.js',
			[],
			ATLIO_SEO_VERSION,
			true
		);

		wp_localize_script(
			'atlio-seo-meta-box',
			'AtlioSEOMetaBox',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'atlio_seo_bulk_meta' ),
				'i18n'    => [
					'save'             => __( 'Save SEO Fields', 'searchchamp-seo' ),
					'saving'           => __( 'Saving…', 'searchchamp-seo' ),
					'saved'            => __( 'Saved ✓', 'searchchamp-seo' ),
					'saveFailed'       => __( 'Save failed', 'searchchamp-seo' ),
					'generating'       => __( 'Generating…', 'searchchamp-seo' ),
					'generated'        => __( '✓ Generated', 'searchchamp-seo' ),
					'genError'         => __( 'Error:', 'searchchamp-seo' ),
					'genUnknown'       => __( 'unknown', 'searchchamp-seo' ),
					'genRequestFailed' => __( 'Request failed', 'searchchamp-seo' ),
					/* translators: %1$d: current length, %2$d: max length */
					'charCount'        => __( '%1$d / %2$d characters', 'searchchamp-seo' ),
				],
			]
		);
	}

	public static function register_meta_box(): void {
		// Block editor uses the Gutenberg sidebar (class-gutenberg.php) — skip here to prevent
		// the meta box bridge from submitting empty values and deleting REST-saved meta.
		$screen = get_current_screen();
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}

		$post_types = apply_filters( 'atlio_seo_meta_box_post_types', [ 'post', 'page' ] );
		foreach ( $post_types as $post_type ) {
			add_meta_box(
				'atlio-seo-meta',
				__( 'SearchChamp SEO', 'searchchamp-seo' ),
				[ __CLASS__, 'render_meta_box' ],
				$post_type,
				'normal',
				'high'
			);
		}
	}

	public static function render_meta_box( WP_Post $post ): void {
		wp_nonce_field( self::$nonce_action, self::$nonce_field );

		// Read the CURRENTLY-EFFECTIVE values: when a host SEO plugin is active
		// these come from ITS meta keys (so the box mirrors what actually renders),
		// falling back to _atlio_seo_* only when no host plugin owns output.
		$plugin      = AtlioSEO_SEO_Host::detect();
		$keyword     = AtlioSEO_SEO_Host::read( $post->ID, $plugin, 'focus_keyword' );
		$title       = AtlioSEO_SEO_Host::read( $post->ID, $plugin, 'title' );
		$description = AtlioSEO_SEO_Host::read( $post->ID, $plugin, 'description' );

		$notice = AtlioSEO_SEO_Host::coexistence_notice( $plugin );
		$kw_unsupported = AtlioSEO_SEO_Host::field_unsupported_by_host( $plugin, 'focus_keyword' );
		?>
		<div class="atlio-seo-meta-box" data-post-id="<?php echo (int) $post->ID; ?>">
			<?php if ( '' !== $notice ) : ?>
				<div class="atlio-seo-coexist-notice" style="background:#eef6ff;border-left:3px solid #3b82f6;padding:8px 10px;margin:0 0 12px;font-size:12px;color:#1e3a8a;">
					<?php echo esc_html( $notice ); ?>
					<?php if ( $kw_unsupported ) : ?>
						<br><em><?php echo esc_html( sprintf( /* translators: %s: plugin name */ __( 'Note: %s stores the focus keyword in its own table, so the keyword below is kept in SearchChamp only.', 'searchchamp-seo' ), AtlioSEO_SEO_Host::label( $plugin ) ) ); ?></em>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<div class="atlio-seo-field">
				<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
					<label for="atlio_seo_keyword"><strong><?php esc_html_e( 'Focus Keyword', 'searchchamp-seo' ); ?></strong></label>
					<button type="button" class="button button-small atlio-gen-field-btn" data-field="keyword" style="font-size:12px;padding:2px 7px;">&#10024; <?php esc_html_e( 'AI', 'searchchamp-seo' ); ?></button>
				</div>
				<input
					type="text"
					id="atlio_seo_keyword"
					name="atlio_seo_keyword"
					value="<?php echo esc_attr( $keyword ); ?>"
					placeholder="<?php esc_attr_e( 'e.g. best SEO tools 2025', 'searchchamp-seo' ); ?>"
					class="widefat"
				/>
				<p class="description"><?php esc_html_e( 'The primary keyword you are targeting for this post.', 'searchchamp-seo' ); ?></p>
			</div>

			<div class="atlio-seo-field">
				<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
					<label for="atlio_seo_title"><strong><?php esc_html_e( 'Meta Title', 'searchchamp-seo' ); ?></strong></label>
					<button type="button" class="button button-small atlio-gen-field-btn" data-field="title" style="font-size:12px;padding:2px 7px;">&#10024; <?php esc_html_e( 'AI', 'searchchamp-seo' ); ?></button>
				</div>
				<input
					type="text"
					id="atlio_seo_title"
					name="atlio_seo_title"
					value="<?php echo esc_attr( $title ); ?>"
					placeholder="<?php esc_attr_e( 'Leave blank to use post title', 'searchchamp-seo' ); ?>"
					class="widefat"
					maxlength="60"
				/>
				<p class="description atlio-char-count" data-field="atlio_seo_title" data-max="60">
					<?php
					$len = mb_strlen( $title );
					printf(
						/* translators: %1$d: current length, %2$d: max length */
						esc_html__( '%1$d / %2$d characters', 'searchchamp-seo' ),
						(int) $len,
						60
					);
					?>
				</p>
			</div>

			<div class="atlio-seo-field">
				<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
					<label for="atlio_seo_description"><strong><?php esc_html_e( 'Meta Description', 'searchchamp-seo' ); ?></strong></label>
					<button type="button" class="button button-small atlio-gen-field-btn" data-field="description" style="font-size:12px;padding:2px 7px;">&#10024; <?php esc_html_e( 'AI', 'searchchamp-seo' ); ?></button>
				</div>
				<textarea
					id="atlio_seo_description"
					name="atlio_seo_description"
					rows="3"
					placeholder="<?php esc_attr_e( 'Write a compelling description (150–160 characters)', 'searchchamp-seo' ); ?>"
					class="widefat"
					maxlength="160"
				><?php echo esc_textarea( $description ); ?></textarea>
				<p class="description atlio-char-count" data-field="atlio_seo_description" data-max="160">
					<?php
					$desc_len = mb_strlen( $description );
					printf(
						/* translators: %1$d: current length, %2$d: max length */
						esc_html__( '%1$d / %2$d characters', 'searchchamp-seo' ),
						(int) $desc_len,
						160
					);
					?>
				</p>
			</div>

			<?php
			// Live Google SERP snippet preview (desktop + mobile). Preview-only:
			// mirrors the effective title/description above as the user types.
			// Behaviour lives in the enqueued serp-preview.js (no inline script).
			AtlioSEO_Serp_Preview::render(
				$post->ID,
				[
					'title_input' => '#atlio_seo_title',
					'desc_input'  => '#atlio_seo_description',
				]
			);
			?>
		</div>

		<div class="atlio-seo-field" style="padding-top:4px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
			<button type="button" id="atlio-seo-save-btn" class="button button-primary" disabled>
				<?php esc_html_e( 'Save SEO Fields', 'searchchamp-seo' ); ?>
			</button>
			<button type="button" id="atlio-gen-ai-btn" class="button button-secondary" style="background:linear-gradient(135deg,#7c3aed,#0d9488);color:#fff;border:none;cursor:pointer;">
				&#10024; <?php esc_html_e( 'Generate All Empty Fields', 'searchchamp-seo' ); ?>
			</button>
			<span id="atlio-gen-ai-status" style="font-size:12px;color:#757575;"></span>
		</div>

		<?php
	}

	public static function save_meta( int $post_id, WP_Post $post ): void {
		// Nonce check
		if (
			! isset( $_POST[ self::$nonce_field ] ) ||
			! wp_verify_nonce( sanitize_key( $_POST[ self::$nonce_field ] ), self::$nonce_action )
		) {
			return;
		}

		// Autosave / revision skip
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Capability check
		$post_type_obj = get_post_type_object( $post->post_type );
		if ( ! $post_type_obj || ! current_user_can( $post_type_obj->cap->edit_post, $post_id ) ) {
			return;
		}

		// Write to the ACTIVE host plugin's keys (so the edit takes effect on the
		// rendered page) plus the plugin's own _atlio_seo_* mirror — never the other
		// competitor families. When no host plugin is active this is a single write
		// to _atlio_seo_*, which class-frontend-output.php renders.
		$plugin = AtlioSEO_SEO_Host::detect();
		$fields = [
			'atlio_seo_keyword'     => 'focus_keyword',
			'atlio_seo_title'       => 'title',
			'atlio_seo_description' => 'description',
		];

		foreach ( $fields as $post_key => $field ) {
			if ( isset( $_POST[ $post_key ] ) ) {
				$value = sanitize_text_field( wp_unslash( $_POST[ $post_key ] ) );
				AtlioSEO_SEO_Host::write( $post_id, $plugin, $field, $value );
			}
		}
	}
}
