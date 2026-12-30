<?php
/**
 * Gutenberg block editor integration for Atlio SEO.
 *
 * Registers post meta fields with the REST API (required for Gutenberg to
 * read/write them), then enqueues the single vanilla-JS sidebar script on
 * block editor screens. (The compiled React variant was removed on
 * convergence — see enqueue_assets().)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Gutenberg {

	/** Nonce action for the sidebar's server-side AJAX handlers. */
	private const AJAX_NONCE = 'atlio_seo_gutenberg';

	/** Meta keys to register with the REST API. */
	private static array $meta_keys = [
		'_atlio_seo_keyword',
		'_atlio_seo_title',
		'_atlio_seo_description',
	];

	/**
	 * Registered meta keys that must NOT be readable over REST by a caller who
	 * cannot edit the post. (spec-012 F1.)
	 *
	 * WHY ONLY THE KEYWORD. `_atlio_seo_title` and `_atlio_seo_description` are
	 * PUBLIC BY DESIGN — class-frontend-output.php renders them into <head>, so
	 * their REST copy discloses nothing a `curl` of the page does not already
	 * show. `_atlio_seo_keyword` is different: it appears ZERO times in the
	 * rendered page, yet `show_in_rest => true` returned it to unauthenticated
	 * callers on every published post, bulk-enumerable via
	 * `?per_page=100&_fields=id,meta`. A site's targeted keyword list is
	 * competitive information the operator never chose to publish.
	 *
	 * WHY NOT `show_in_rest => false`. The Gutenberg sidebar reads AND writes
	 * this key through the block editor's meta store (assets/js/gutenberg-sidebar.js
	 * :126, :170, :183, :297), which requires REST registration — turning it off
	 * breaks the sidebar. Core offers no per-key READ gate for registered meta
	 * (`auth_callback` governs writes only), so the redaction happens on the way
	 * out, in rest_prepare_{$post_type}. See decisions/012-rest-keyword-redaction.md.
	 */
	private const PRIVATE_META_KEYS = [ '_atlio_seo_keyword' ];

	/**
	 * The plugin's own REST-editable keys → shared field slug. The sidebar edits
	 * these via the block editor's meta store; the reconciler below mirrors each
	 * change onto the active host plugin's key so the edit renders (the compiled
	 * React bundle writes only `_atlio_seo_*`, so a server-side bridge is what
	 * makes the sidebar coexist honestly without a JS rebuild).
	 */
	private const ATLIO_FIELD_BY_KEY = [
		'_atlio_seo_title'       => 'title',
		'_atlio_seo_description' => 'description',
		'_atlio_seo_keyword'     => 'focus_keyword',
	];

	public static function init(): void {
		add_action( 'init',                        [ __CLASS__, 'register_meta'   ] );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_assets'  ] );
		// Server-side AJAX: the sidebar's Score + AI-meta calls run here so the
		// workspace API key stays on the server (mirrors class-page-issues.php).
		add_action( 'wp_ajax_atlio_gutenberg_score',   [ __CLASS__, 'ajax_score'   ] );
		add_action( 'wp_ajax_atlio_gutenberg_ai_meta', [ __CLASS__, 'ajax_ai_meta' ] );
		// Coexistence bridge: when the sidebar saves an _atlio_seo_* value (REST),
		// mirror it onto the active host plugin's key so the edit takes effect on
		// the rendered page instead of silently changing nothing.
		add_action( 'added_post_meta',   [ __CLASS__, 'mirror_meta_to_host' ], 10, 4 );
		add_action( 'updated_post_meta', [ __CLASS__, 'mirror_meta_to_host' ], 10, 4 );
	}

	/**
	 * Mirror an _atlio_seo_* title/description/focus-keyword write onto the active
	 * host SEO plugin's key so a Gutenberg-sidebar edit renders on the live page.
	 * No-ops when: the key isn't one we bridge; no host plugin is active (the
	 * _atlio_seo_* key already renders via class-frontend-output.php); or the host
	 * does not store that field in post meta (AIOSEO focus keyword). Writing the
	 * host key fires updated_post_meta again, but its key is not in the bridge map,
	 * so there is no recursion.
	 *
	 * @param int    $meta_id    Meta row id (unused).
	 * @param int    $post_id    Post the meta belongs to.
	 * @param string $meta_key   The meta key written.
	 * @param mixed  $meta_value The new value.
	 * @return void
	 */
	public static function mirror_meta_to_host( $meta_id, $post_id, $meta_key, $meta_value ): void {
		if ( ! isset( self::ATLIO_FIELD_BY_KEY[ $meta_key ] ) ) {
			return;
		}
		// NEVER mirror an empty value onto a host key. A block-editor save writes an
		// untouched, empty _atlio_seo_* field (add_metadata('') → added_post_meta);
		// mirroring that '' would CLEAR the site's real Yoast/Rank Math title or
		// description. Intentional clears go through AtlioSEO_SEO_Host::write, not
		// this passive meta-write bridge. (REV1-05)
		if ( '' === (string) $meta_value ) {
			return;
		}
		$plugin = AtlioSEO_SEO_Host::detect();
		if ( '' === $plugin ) {
			return; // No host — the _atlio_seo_* value already renders.
		}
		$host_key = AtlioSEO_SEO_Host::meta_key_map( $plugin )[ self::ATLIO_FIELD_BY_KEY[ $meta_key ] ] ?? '';
		if ( '' === $host_key ) {
			return; // Host doesn't store this field in post meta (AIOSEO focus kw).
		}
		update_post_meta( (int) $post_id, $host_key, (string) $meta_value );
	}

	/**
	 * Build the data localized to the sidebar script.
	 *
	 * SECURITY: this MUST NOT contain the workspace API key. The sidebar makes
	 * all AI/score calls through admin-ajax (ajaxUrl + nonce below), where the
	 * key is held server-side — the credential never reaches the browser for any
	 * role. `hasKey` is a boolean the UI uses to show a "not connected" notice.
	 *
	 * @return array<string,mixed>
	 */
	public static function script_data(): array {
		$plugin = AtlioSEO_SEO_Host::detect();

		return [
			// Host-aware EFFECTIVE values for the post being edited, so the sidebar
			// reads match the classic meta box / Bulk Meta editor: on a Yoast / Rank
			// Math / AIOSEO / SEOPress site the title/description/focus-keyword live
			// in the host's keys, NOT the block-editor's `_atlio_seo_*` meta — without
			// this the sidebar fields render EMPTY on a host site. The JS falls back to
			// these when its own `_atlio_seo_*` meta is empty. (REV1-05)
			'effective' => self::effective_values( $plugin ),
			'apiUrl'    => get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT ),
			'projectId' => get_option( 'atlio_seo_default_project_id', '' ),
			'pluginUrl' => ATLIO_SEO_PLUGIN_URL,
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( self::AJAX_NONCE ),
			'hasKey'    => '' !== (string) get_option( 'atlio_seo_api_key', '' ),
			// Honest coexistence: which host SEO plugin (if any) owns output, so the
			// sidebar can tell the user their edits are written to it (and take effect
			// on the page via the server-side mirror). Empty slug ⇒ Atlio owns output.
			'activePlugin'      => $plugin,
			'activePluginLabel' => AtlioSEO_SEO_Host::label( $plugin ),
			'hostNotice'        => AtlioSEO_SEO_Host::coexistence_notice( $plugin ),
		];
	}

	/**
	 * The CURRENTLY-EFFECTIVE (host-plugin aware) title / description / focus
	 * keyword for the post being edited, keyed by the sidebar's `_atlio_seo_*`
	 * meta keys so the JS can seed a field whose own `_atlio_seo_*` value is empty.
	 *
	 * Resolves the current post from the edit-screen global (`get_the_ID()`).
	 * Returns '' values (never null) so the JS `||` fallback stays clean. Empty
	 * map when no post is resolvable (e.g. a screen with no post context).
	 *
	 * @param string $plugin Detected host slug ('' for none).
	 * @return array{_atlio_seo_title:string,_atlio_seo_description:string,_atlio_seo_keyword:string}
	 */
	public static function effective_values( string $plugin ): array {
		$post_id = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		if ( $post_id <= 0 ) {
			return [
				'_atlio_seo_title'       => '',
				'_atlio_seo_description' => '',
				'_atlio_seo_keyword'     => '',
			];
		}
		return [
			'_atlio_seo_title'       => AtlioSEO_SEO_Host::read( $post_id, $plugin, 'title' ),
			'_atlio_seo_description' => AtlioSEO_SEO_Host::read( $post_id, $plugin, 'description' ),
			'_atlio_seo_keyword'     => AtlioSEO_SEO_Host::read( $post_id, $plugin, 'focus_keyword' ),
		];
	}

	/**
	 * Register meta fields with show_in_rest so Gutenberg can read/write them.
	 *
	 * The read-redaction filter (spec-012 F1) is registered in THIS SAME LOOP, so
	 * the set of post types whose REST output is filtered is the set of post types
	 * the meta is registered for, BY CONSTRUCTION. A separate registration keyed on
	 * a hard-coded [ 'post' ] — or on a second, independently-computed list — is the
	 * exact drift this avoids: a site that extends `atlio_seo_gutenberg_post_types`
	 * would otherwise register the meta on a type nothing redacts.
	 */
	public static function register_meta(): void {
		$post_types = apply_filters( 'atlio_seo_gutenberg_post_types', [ 'post', 'page' ] );

		foreach ( $post_types as $post_type ) {
			foreach ( self::$meta_keys as $key ) {
				register_post_meta(
					$post_type,
					$key,
					[
						'show_in_rest'  => true,
						'single'        => true,
						'type'          => 'string',
						'default'       => '',
						'auth_callback' => static function () {
							return current_user_can( 'edit_posts' );
						},
					]
				);
			}

			add_filter( "rest_prepare_{$post_type}", [ __CLASS__, 'filter_rest_response' ], 10, 2 );
		}
	}

	/**
	 * Remove PRIVATE_META_KEYS from a prepared REST payload unless the caller may
	 * edit the post. PURE except for the capability lookup — no globals, no
	 * response object, no output — so the authorization-relevant behaviour can be
	 * asserted on real values in the unit tier rather than through a hand-built
	 * WP_REST_Response whose fidelity nothing checks. (Same reasoning, and the same
	 * shape, as AtlioSEO_Meta_Editor::build_query_args() /
	 * user_can_edit_row() — decisions/011-bulk-meta-perm-and-row-filter.md.)
	 *
	 * FAILS CLOSED: an unresolvable post id (0) redacts.
	 *
	 * `$data` is returned untouched for every shape that carries no `meta` map —
	 * `_fields=id` responses have no `meta` key at all.
	 *
	 * @param array $data    The prepared response data.
	 * @param int   $post_id The post the response describes.
	 * @return array Data with the private keys removed when the caller lacks edit_post.
	 */
	public static function redact_private_meta( array $data, int $post_id ): array {
		if ( ! isset( $data['meta'] ) || ! is_array( $data['meta'] ) ) {
			return $data;
		}
		if ( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ) {
			return $data;
		}
		foreach ( self::PRIVATE_META_KEYS as $key ) {
			unset( $data['meta'][ $key ] );
		}
		return $data;
	}

	/**
	 * `rest_prepare_{$post_type}` callback — applies redact_private_meta() to the
	 * outgoing response.
	 *
	 * Deliberately additive-free: it only ever REMOVES a key this class owns. It
	 * never adds, rewrites or reorders anything, and it returns the original
	 * response object untouched on every unexpected shape (not a WP_REST_Response,
	 * non-array data, no `meta` map), so a third-party controller that reuses this
	 * hook cannot be corrupted by it.
	 *
	 * @param mixed $response The response object (WP_REST_Response in core).
	 * @param mixed $post     The post object being prepared (WP_Post in core).
	 * @return mixed The response, possibly with private meta removed.
	 */
	public static function filter_rest_response( $response, $post = null ) {
		if ( ! $response instanceof WP_REST_Response ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$post_id  = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		$redacted = self::redact_private_meta( $data, $post_id );
		if ( $redacted !== $data ) {
			$response->set_data( $redacted );
		}

		return $response;
	}

	/**
	 * Enqueue the Gutenberg sidebar on block editor screens.
	 *
	 * SINGLE implementation: the vanilla-JS sidebar (assets/js/gutenberg-sidebar.js,
	 * wp.element.createElement — no JSX, no build step). The previous compiled
	 * React variant (build/ + src/) was removed on convergence: it wrote only the
	 * `_atlio_seo_*` keys (bypassing the host-coexistence bridge / display parity)
	 * and required a `npm run build` that isn't part of the release pipeline. The
	 * vanilla sidebar reads the ch05 host fields from atlioSeoData and is the one
	 * true implementation.
	 */
	public static function enqueue_assets(): void {
		$vanilla_js_file = ATLIO_SEO_PLUGIN_DIR . 'assets/js/gutenberg-sidebar.js';
		if ( ! file_exists( $vanilla_js_file ) ) {
			return;
		}

		wp_enqueue_script(
			'atlio-seo-gutenberg',
			ATLIO_SEO_PLUGIN_URL . 'assets/js/gutenberg-sidebar.js',
			[
				'wp-plugins',
				'wp-edit-post',
				'wp-components',
				'wp-data',
				'wp-element',
				'wp-i18n',
			],
			ATLIO_SEO_VERSION,
			true
		);

		wp_localize_script(
			'atlio-seo-gutenberg',
			'atlioSeoData',
			self::script_data()
		);

		// The sidebar's own copy is translated in the BROWSER via wp.i18n.__(), not
		// server-side — so the handle needs its JSON catalogue registered or every
		// string resolves to the untranslated original in every locale. The `wp-i18n`
		// dependency above has been declared since 0.4.x; until 0.9.4 nothing used it,
		// and all ~27 sidebar strings were hardcoded English absent from the .pot.
		wp_set_script_translations(
			'atlio-seo-gutenberg',
			'searchchamp-seo',
			ATLIO_SEO_PLUGIN_DIR . 'languages'
		);
	}

	// ── AJAX: content score (server-side, credentialed) ──────────────────────

	public static function ajax_score(): void {
		check_ajax_referer( self::AJAX_NONCE, 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		if ( '' === (string) get_option( 'atlio_seo_api_key', '' ) ) {
			wp_send_json_error( 'No API key' );
		}

		// The post body being scored, filtered with wp_kses_post().
		//
		// Through 0.11.0 this was read raw under a sniff suppression arguing that
		// any sanitiser would change the very content the score is computed over.
		// wordpress.org review round 1 (2026-08-24, item 3) does not accept a
		// suppression comment as an answer, and wp_kses_post() is the filter that
		// costs nothing here: for every user WITHOUT `unfiltered_html` — every
		// user on a multisite, and every non-administrator elsewhere — WordPress
		// runs this exact filter on `wp_insert_post`, so the HTML scored is
		// byte-identical to the HTML that would be stored and the score does not
		// move. For the remaining administrators it drops only markup that is not
		// content (script/style/iframe blocks, event-handler attributes), which no
		// content score is computed over.
		//
		// The nonce and capability guards above are unchanged and still the real
		// access control: a user who can reach this can already save this HTML.
		$html    = wp_kses_post( wp_unslash( $_POST['html'] ?? '' ) );
		$keyword = sanitize_text_field( wp_unslash( $_POST['keyword'] ?? '' ) );

		$client = new AtlioSEO_API_Client();
		$result = $client->request(
			'POST',
			'/v1/wp/content/score',
			[
				'html'       => $html,
				'keyword'    => $keyword,
				'project_id' => (string) get_option( 'atlio_seo_default_project_id', '' ),
			]
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}

	// ── AJAX: AI meta generation (server-side, credentialed) ─────────────────

	public static function ajax_ai_meta(): void {
		check_ajax_referer( self::AJAX_NONCE, 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		if ( '' === (string) get_option( 'atlio_seo_api_key', '' ) ) {
			wp_send_json_error( 'No API key' );
		}

		$title   = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$keyword = sanitize_text_field( wp_unslash( $_POST['keyword'] ?? '' ) );
		$excerpt = sanitize_text_field( wp_unslash( $_POST['excerpt'] ?? '' ) );

		$client = new AtlioSEO_API_Client();
		$result = $client->request(
			'POST',
			'/v1/wp/content/ai-meta',
			[
				'title'      => $title,
				'keyword'    => $keyword,
				'excerpt'    => $excerpt,
				'project_id' => (string) get_option( 'atlio_seo_default_project_id', '' ),
			]
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}
}
