<?php
/**
 * Atlio SEO — Shared host SEO-plugin detection + meta-key mapping.
 *
 * ONE canonical place that answers "which SEO plugin owns this site's meta?" and
 * "which post-meta keys does that plugin store title / description / focus-keyword
 * / canonical / OpenGraph values under?". Every Atlio surface that reads or writes
 * SEO meta (the classic meta box, the Gutenberg sidebar, the Bulk Meta Editor, the
 * draft receiver, the schema engine, the fix applier, the frontend emitter) MUST
 * go through this class so they all agree on the same host and the same keys.
 *
 * Before this class each surface either (a) wrote ONLY `_atlio_seo_*` keys — which
 * a host plugin (Yoast / Rank Math / AIOSEO / SEOPress) never reads, so the edit
 * silently changed nothing on the rendered page — or (b) polluted ALL five plugin
 * families at once (the fix-applier bug). The shared detector makes coexistence
 * HONEST: read + write the ONE plugin that actually owns front-end output.
 *
 * Detection priority (first match wins): Yoast > Rank Math > AIOSEO > SEOPress.
 * Returns '' when none of the four is active (the plugin then owns output and its
 * own `_atlio_seo_*` keys are the effective store — see class-frontend-output.php).
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_SEO_Host {

	/**
	 * Slugs, in detection-priority order.
	 */
	const YOAST    = 'wpseo';
	const RANKMATH = 'rankmath';
	const AIOSEO   = 'aioseo';
	const SEOPRESS = 'seopress';

	/**
	 * The plugin's OWN meta keys, read by class-frontend-output.php when NO host
	 * plugin is active. These are also the effective store in the no-host case.
	 */
	const ATLIO_TITLE       = '_atlio_seo_title';
	const ATLIO_DESCRIPTION = '_atlio_seo_description';
	const ATLIO_FOCUS_KW    = '_atlio_seo_keyword';
	const ATLIO_CANONICAL   = '_atlio_seo_canonical';
	const ATLIO_OG_TITLE    = '_atlio_seo_og_title';
	const ATLIO_OG_DESC     = '_atlio_seo_og_description';
	const ATLIO_OG_IMAGE    = '_atlio_seo_og_image';

	/**
	 * Sample the runtime for each supported host plugin. Reads the constants /
	 * classes / functions each plugin defines, with a tests-only fallback to the
	 * `$GLOBALS['atlio_test']['plugin_active']` stub registry (no real plugin
	 * constants exist under the Docker-free unit tier).
	 *
	 * Keys mirror class-schema.php::detect_host() exactly so the two stay in
	 * lock-step (that method now delegates here).
	 *
	 * @return array{wpseo:bool,rankmath:bool,aioseo:bool,seopress:bool}
	 */
	public static function env(): array {
		$flag = static function ( string $name ): bool {
			return ! empty( $GLOBALS['atlio_test']['plugin_active'][ $name ] );
		};

		return [
			self::YOAST    => defined( 'WPSEO_VERSION' ) || $flag( self::YOAST ),
			self::RANKMATH => defined( 'RANK_MATH_VERSION' ) || function_exists( 'rank_math' ) || $flag( self::RANKMATH ),
			self::AIOSEO   => defined( 'AIOSEO_VERSION' ) || class_exists( 'All_in_One_SEO_Pack' ) || $flag( self::AIOSEO ),
			self::SEOPRESS => defined( 'SEOPRESS_VERSION' ) || $flag( self::SEOPRESS ),
		];
	}

	/**
	 * The single active host plugin slug (priority Yoast > Rank Math > AIOSEO >
	 * SEOPress), or '' when none is active.
	 *
	 * @return string 'wpseo'|'rankmath'|'aioseo'|'seopress'|''.
	 */
	public static function detect(): string {
		$env = self::env();
		if ( ! empty( $env[ self::YOAST ] ) ) {
			return self::YOAST;
		}
		if ( ! empty( $env[ self::RANKMATH ] ) ) {
			return self::RANKMATH;
		}
		if ( ! empty( $env[ self::AIOSEO ] ) ) {
			return self::AIOSEO;
		}
		if ( ! empty( $env[ self::SEOPRESS ] ) ) {
			return self::SEOPRESS;
		}
		return '';
	}

	/**
	 * True when ANY supported host SEO plugin is emitting front-end meta / schema.
	 *
	 * @param array<string,bool>|null $env Optional pre-sampled env (defaults to env()).
	 * @return bool
	 */
	public static function host_active( ?array $env = null ): bool {
		$env = null === $env ? self::env() : $env;
		return ! empty( $env[ self::YOAST ] )
			|| ! empty( $env[ self::RANKMATH ] )
			|| ! empty( $env[ self::AIOSEO ] )
			|| ! empty( $env[ self::SEOPRESS ] );
	}

	/**
	 * Field-slug → post-meta-key map for the given plugin. Every write / read of
	 * SEO meta resolves the concrete key through this map, so surfaces never
	 * hard-code a competitor's key.
	 *
	 * Field slugs: title, description, focus_keyword, canonical, og_title,
	 * og_description, og_image.
	 *
	 * A '' value means that plugin does NOT store the field in post meta (AIOSEO
	 * keeps the focus keyword in its own `aioseo_posts` table, not post meta) —
	 * callers must fall back to the plugin's own `_atlio_seo_*` key for read/write
	 * of that one field and surface the limitation honestly, never silently no-op.
	 *
	 * When $plugin is '' (no host active) the map returns the plugin's OWN
	 * `_atlio_seo_*` keys, which ARE the effective, rendered store in that case.
	 *
	 * @param string $plugin Detected slug ('' for none).
	 * @return array{title:string,description:string,focus_keyword:string,canonical:string,og_title:string,og_description:string,og_image:string}
	 */
	public static function meta_key_map( string $plugin ): array {
		switch ( $plugin ) {
			case self::YOAST:
				return [
					'title'          => '_yoast_wpseo_title',
					'description'    => '_yoast_wpseo_metadesc',
					'focus_keyword'  => '_yoast_wpseo_focuskw',
					'canonical'      => '_yoast_wpseo_canonical',
					'og_title'       => '_yoast_wpseo_opengraph-title',
					'og_description' => '_yoast_wpseo_opengraph-description',
					'og_image'       => '_yoast_wpseo_opengraph-image',
				];
			case self::RANKMATH:
				return [
					'title'          => 'rank_math_title',
					'description'    => 'rank_math_description',
					'focus_keyword'  => 'rank_math_focus_keyword',
					'canonical'      => 'rank_math_canonical_url',
					'og_title'       => 'rank_math_facebook_title',
					'og_description' => 'rank_math_facebook_description',
					'og_image'       => 'rank_math_facebook_image',
				];
			case self::AIOSEO:
				return [
					'title'          => '_aioseo_title',
					'description'    => '_aioseo_description',
					'focus_keyword'  => '', // AIOSEO stores the focus kw in its own table, not post meta.
					'canonical'      => '_aioseo_canonical_url',
					'og_title'       => '_aioseo_og_title',
					'og_description' => '_aioseo_og_description',
					'og_image'       => '_aioseo_og_image',
				];
			case self::SEOPRESS:
				return [
					'title'          => '_seopress_titles_title',
					'description'    => '_seopress_titles_desc',
					'focus_keyword'  => '_seopress_analysis_target_kw',
					'canonical'      => '_seopress_robots_canonical',
					'og_title'       => '_seopress_social_fb_title',
					'og_description' => '_seopress_social_fb_desc',
					'og_image'       => '_seopress_social_fb_img',
				];
			default:
				// No host plugin — the plugin's own keys ARE the effective store.
				return [
					'title'          => self::ATLIO_TITLE,
					'description'    => self::ATLIO_DESCRIPTION,
					'focus_keyword'  => self::ATLIO_FOCUS_KW,
					'canonical'      => self::ATLIO_CANONICAL,
					'og_title'       => self::ATLIO_OG_TITLE,
					'og_description' => self::ATLIO_OG_DESC,
					'og_image'       => self::ATLIO_OG_IMAGE,
				];
		}
	}

	/**
	 * Resolve the concrete post-meta key for one field on the given plugin, with a
	 * fall-back to the plugin's own `_atlio_seo_*` key when the host does not store
	 * that field in post meta (AIOSEO focus keyword). Guarantees a NON-empty,
	 * writable/readable key for every field so a surface never silently no-ops.
	 *
	 * @param string $plugin Detected slug ('' for none).
	 * @param string $field  Field slug.
	 * @return string A concrete, non-empty meta key.
	 */
	public static function key_for( string $plugin, string $field ): string {
		$map  = self::meta_key_map( $plugin );
		$host = $map[ $field ] ?? '';
		if ( '' !== $host ) {
			return $host;
		}
		// Host doesn't store this field in post meta — use our own key.
		$fallback = self::meta_key_map( '' );
		return $fallback[ $field ] ?? '';
	}

	/**
	 * AIOSEO's per-post model class. AIOSEO does NOT render from post meta — it
	 * stores per-post SEO in its own `{prefix}aioseo_posts` table and reads from
	 * there. `_aioseo_*` post meta is written by AIOSEO for multilingual-plugin
	 * interop only; nothing reads it back when rendering.
	 */
	const AIOSEO_MODEL = 'AIOSEO\\Plugin\\Common\\Models\\Post';

	/**
	 * Our field slug → AIOSEO model/column name, for the fields AIOSEO keeps in its
	 * own table. Verified against AIOSEO 4.9.10's `aioseo_posts` schema.
	 *
	 * `focus_keyword` is deliberately absent: AIOSEO stores keyphrases as a JSON
	 * blob with its own analysis payload, which is not ours to synthesise. It stays
	 * on the `_atlio_seo_*` fallback and stays reported as host-unsupported.
	 *
	 * @var array<string,string>
	 */
	const AIOSEO_FIELDS = [
		'title'          => 'title',
		'description'    => 'description',
		'og_title'       => 'og_title',
		'og_description' => 'og_description',
		'canonical'      => 'canonical_url',
	];

	/**
	 * Whether AIOSEO's model API is usable in this runtime.
	 *
	 * Mirrors env()'s tests-only stub convention: a test sets
	 * `$GLOBALS['atlio_test']['aioseo_model']` to force either branch.
	 *
	 * @return bool
	 */
	public static function aioseo_model_available(): bool {
		if ( isset( $GLOBALS['atlio_test']['aioseo_model'] ) ) {
			return (bool) $GLOBALS['atlio_test']['aioseo_model'];
		}
		return class_exists( self::AIOSEO_MODEL ) && method_exists( self::AIOSEO_MODEL, 'savePost' );
	}

	/**
	 * Write one field into AIOSEO's own store via its supported model API.
	 *
	 * WHY (live evidence, 2026-07-26, AIOSEO 4.9.10 on pulse.studiokit.cc): the
	 * plugin wrote `_aioseo_title` / `_aioseo_description` post meta exactly as
	 * meta_key_map() specified, and the rendered page ignored both — `<title>` fell
	 * back to AIOSEO's default template and `<meta name="description">` to an
	 * auto-generated body excerpt. `wp_aioseo_posts` had ZERO rows and
	 * `Models\Post::getPost($id)->exists()` was false. Writing to a key the host
	 * never reads, and reporting success, is the REV1-04 bug class recurring on a
	 * different host.
	 *
	 * The model is used rather than a direct `$wpdb` write against `aioseo_posts`
	 * so the plugin is not coupled to a third-party table schema across versions.
	 *
	 * PARTIAL-SAVE SAFETY: the CURRENT values of the other managed fields are read
	 * back and merged into the payload before saving. AIOSEO's `savePost()` merge
	 * semantics have varied across versions; merging first means a per-field write
	 * can never clear a sibling field regardless of which semantics are in force.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   Our field slug.
	 * @param string $value   Sanitized value ('' to clear).
	 * @return bool True when the write was attempted through the model.
	 */
	private static function aioseo_write( int $post_id, string $field, string $value ): bool {
		$column = self::AIOSEO_FIELDS[ $field ] ?? '';
		if ( '' === $column || ! self::aioseo_model_available() ) {
			return false;
		}

		$model = self::AIOSEO_MODEL;
		$data  = [ $column => $value ];

		// Merge the other managed fields' current values so a partial save cannot
		// clear them (see PARTIAL-SAVE SAFETY above).
		$current = $model::getPost( $post_id );
		if ( is_object( $current ) ) {
			foreach ( self::AIOSEO_FIELDS as $other_column ) {
				if ( $other_column === $column || array_key_exists( $other_column, $data ) ) {
					continue;
				}
				$existing = isset( $current->{$other_column} ) ? (string) $current->{$other_column} : '';
				if ( '' !== $existing ) {
					$data[ $other_column ] = $existing;
				}
			}
		}

		$model::savePost( $post_id, $data );

		return true;
	}

	/**
	 * Read one field from AIOSEO's own store, or '' when unavailable/unset.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   Our field slug.
	 * @return string
	 */
	private static function aioseo_read( int $post_id, string $field ): string {
		$column = self::AIOSEO_FIELDS[ $field ] ?? '';
		if ( '' === $column || ! self::aioseo_model_available() ) {
			return '';
		}

		$model = self::AIOSEO_MODEL;
		$post  = $model::getPost( $post_id );
		if ( ! is_object( $post ) || ! isset( $post->{$column} ) ) {
			return '';
		}
		return (string) $post->{$column};
	}

	/**
	 * Read the CURRENTLY-EFFECTIVE value of a field for a post: the active host
	 * plugin's key when a host is active, falling back to the plugin's own
	 * `_atlio_seo_*` key when the host value is empty (so legacy/migrated Atlio
	 * values still display). When no host is active the plugin's own key IS the
	 * effective store, so this reads that directly.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $plugin  Detected slug ('' for none).
	 * @param string $field   Field slug.
	 * @return string The effective value ('' when unset).
	 */
	public static function read( int $post_id, string $plugin, string $field ): string {
		// AIOSEO renders from its own table, so that is the authoritative read when
		// the model is available. Falls through to the meta/mirror path when empty.
		if ( self::AIOSEO === $plugin ) {
			$from_model = self::aioseo_read( $post_id, $field );
			if ( '' !== $from_model ) {
				return $from_model;
			}
		}

		$key = self::key_for( $plugin, $field );
		$val = '' === $key ? '' : (string) get_post_meta( $post_id, $key, true );

		if ( '' === $val && '' !== $plugin ) {
			$atlio = self::meta_key_map( '' )[ $field ] ?? '';
			if ( '' !== $atlio && $atlio !== $key ) {
				$val = (string) get_post_meta( $post_id, $atlio, true );
			}
		}
		return $val;
	}

	/**
	 * Write a field for a post so the edit TAKES EFFECT on the rendered page: the
	 * active host plugin's key (so the host renders it) AND the plugin's own
	 * `_atlio_seo_*` mirror (canonical store, and what renders if the host is later
	 * deactivated). Never touches the OTHER competitor families — no pollution.
	 * An empty value deletes both keys.
	 *
	 * When no host is active the two keys coincide (the `_atlio_seo_*` key), so it
	 * is a single write. When the host does not store the field in post meta
	 * (AIOSEO focus keyword) the host key resolves to the `_atlio_seo_*` fallback,
	 * so only that own key is written — the caller should surface the caveat.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $plugin  Detected slug ('' for none).
	 * @param string $field   Field slug.
	 * @param string $value   Sanitized value ('' to clear).
	 * @return void
	 */
	public static function write( int $post_id, string $plugin, string $field, string $value ): void {
		// AIOSEO: the rendered value lives in AIOSEO's own table, so write there
		// FIRST through its model API. The `_atlio_seo_*` mirror below still runs,
		// so the value stays visible to our own surfaces and survives AIOSEO being
		// deactivated later.
		if ( self::AIOSEO === $plugin ) {
			self::aioseo_write( $post_id, $field, $value );
		}

		$effective = self::key_for( $plugin, $field );
		$atlio     = self::meta_key_map( '' )[ $field ] ?? '';

		$keys = array_values( array_unique( array_filter( [ $effective, $atlio ] ) ) );
		foreach ( $keys as $key ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		}
	}

	/**
	 * True when the field is NOT storable in the host plugin's post meta (so an
	 * edit to it will NOT reach the host and won't render through the host). Used
	 * by edit surfaces to surface an honest per-field caveat (AIOSEO focus kw).
	 *
	 * @param string $plugin Detected slug.
	 * @param string $field  Field slug.
	 * @return bool
	 */
	public static function field_unsupported_by_host( string $plugin, string $field ): bool {
		if ( '' === $plugin ) {
			return false; // No host — the plugin owns every field.
		}

		// AIOSEO keeps these in its own table. When its model API is available we
		// DO reach the host, so the field is supported; when it is not (a partial
		// or older install), a post-meta write will never render — say so rather
		// than reporting a silent success.
		if ( self::AIOSEO === $plugin && isset( self::AIOSEO_FIELDS[ $field ] ) ) {
			return ! self::aioseo_model_available();
		}

		$map = self::meta_key_map( $plugin );
		return '' === ( $map[ $field ] ?? '' );
	}

	/**
	 * Human-readable name for the plugin slug (for honest UI messaging).
	 *
	 * @param string $plugin Slug ('' for none).
	 * @return string
	 */
	public static function label( string $plugin ): string {
		switch ( $plugin ) {
			case self::YOAST:
				return 'Yoast SEO';
			case self::RANKMATH:
				return 'Rank Math';
			case self::AIOSEO:
				return 'All in One SEO';
			case self::SEOPRESS:
				return 'SEOPress';
			default:
				// The product's own display name — shown in the Gutenberg sidebar
				// (activePluginLabel), the page-issues panel, the focus-keyword note
				// and the coexistence notice. Display-only: traced every caller, it is
				// never persisted and never sent over the wire, so renaming it is safe
				// (spec-006 S4). The other arms are third-party product names.
				return 'SearchChamp SEO';
		}
	}

	/**
	 * The inline coexistence notice text an edit surface shows so the user knows
	 * exactly where their meta is written. '' when no host plugin is active (the
	 * plugin's own fields render directly, nothing to explain).
	 *
	 * @param string $plugin Detected slug ('' for none).
	 * @return string Plain-text notice (translated), or '' when no host.
	 */
	public static function coexistence_notice( string $plugin ): string {
		if ( '' === $plugin ) {
			return '';
		}
		return sprintf(
			/* translators: %1$s: active SEO plugin name (Yoast SEO, Rank Math, …). */
			__( '%1$s is active and owns this page’s SEO output. SearchChamp writes your title, description, and focus keyword directly to %1$s so your edits take effect on the live page.', 'searchchamp-seo' ),
			self::label( $plugin )
		);
	}
}
