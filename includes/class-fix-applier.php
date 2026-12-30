<?php
/**
 * Atlio SEO Fix Applier
 *
 * Static helper class that writes a single SEO fix value to the ONE SEO plugin
 * that actually owns the site's front-end output. No WP hooks — pure utility.
 *
 * Coexistence rule (host-aware): the target key is resolved through the shared
 * detector (class-seo-host.php). When Yoast / Rank Math / AIOSEO / SEOPress is
 * active, the fix is written to THAT plugin's key only — NOT fanned out across
 * all five families (the previous behaviour polluted every competitor plugin's
 * meta with a value the active plugin then ignored). When no host plugin is
 * active, the value lands on the plugin's own `_atlio_seo_*` key, which
 * class-frontend-output.php renders.
 *
 * Supported fields → shared field slug:
 *   meta_title       → title
 *   meta_description → description
 *   canonical_url    → canonical
 *   og_title         → og_title
 *   og_description   → og_description
 *   og_image         → og_image
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Fix_Applier {

	/**
	 * Applier field → shared meta_key_map field slug.
	 *
	 * @var array<string, string>
	 */
	private const FIELD_SLUGS = [
		'meta_title'       => 'title',
		'meta_description' => 'description',
		'canonical_url'    => 'canonical',
		'og_title'         => 'og_title',
		'og_description'   => 'og_description',
		'og_image'         => 'og_image',
	];

	/**
	 * Apply a single SEO fix to the ACTIVE plugin's meta key for a post.
	 *
	 * @param int    $post_id  Target post ID.
	 * @param string $field    Field slug: meta_title | meta_description | canonical_url | og_title | og_description | og_image.
	 * @param array  $payload  Associative array containing the value for $field.
	 *
	 * @return bool True if the target meta key was written (or was already up to date).
	 *              False if the post is invalid, the field is unsupported, the sanitized
	 *              value is empty, or the DB write failed.
	 */
	public static function apply( int $post_id, string $field, array $payload ): bool {
		// Guard: post must exist and be positive.
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return false;
		}

		// Guard: field must be supported.
		if ( ! isset( self::FIELD_SLUGS[ $field ] ) ) {
			return false;
		}

		// Sanitize the incoming value according to field type.
		$value = self::sanitize_value( $field, $payload );

		if ( '' === $value ) {
			return false;
		}

		// Resolve the ONE key owned by the active plugin (or our own key when none).
		$plugin   = AtlioSEO_SEO_Host::detect();
		$meta_key = AtlioSEO_SEO_Host::key_for( $plugin, self::FIELD_SLUGS[ $field ] );
		if ( '' === $meta_key ) {
			return false;
		}

		$result = update_post_meta( $post_id, $meta_key, $value );
		if ( false !== $result ) {
			// update_post_meta returns a meta ID (int) on insert, true on update.
			return true;
		}
		// update_post_meta returns false both on DB error AND when the value is
		// unchanged (no-op). Treat the no-op case as success.
		return get_post_meta( $post_id, $meta_key, true ) === $value;
	}

	/**
	 * Read the CURRENT value at the active host key for a field, BEFORE an apply()
	 * overwrites it — captured by the receiver so a fix can be reversed LOCALLY
	 * (see AtlioSEO_Fix_History::undo_fix). Reads the exact key apply() writes:
	 * key_for( detect(), FIELD_SLUGS[$field] ). Returns '' for an unsupported field,
	 * an unresolvable key, or an unset value. Pure read (no write, no side effect).
	 *
	 * @param int    $post_id Target post ID.
	 * @param string $field   Field slug (meta_title | meta_description | canonical_url | og_title | og_description | og_image).
	 * @return string The pre-fix value, or '' when unsupported / missing.
	 */
	public static function current_value( int $post_id, string $field ): string {
		if ( ! isset( self::FIELD_SLUGS[ $field ] ) ) {
			return '';
		}
		$plugin   = AtlioSEO_SEO_Host::detect();
		$meta_key = AtlioSEO_SEO_Host::key_for( $plugin, self::FIELD_SLUGS[ $field ] );
		if ( '' === $meta_key ) {
			return '';
		}
		return (string) get_post_meta( $post_id, $meta_key, true );
	}

	/**
	 * The plugin the next apply() call would write to (slug and human label), so a
	 * caller can name the real target in its success message instead of claiming a
	 * write to "all SEO plugins". '' slug ⇒ no host, label 'Atlio SEO'.
	 *
	 * @return array{plugin:string,label:string}
	 */
	public static function active_target(): array {
		$plugin = AtlioSEO_SEO_Host::detect();
		return [
			'plugin' => $plugin,
			'label'  => AtlioSEO_SEO_Host::label( $plugin ),
		];
	}

	/**
	 * Sanitize the payload value for the given field.
	 *
	 * @param string $field   Field slug.
	 * @param array  $payload Raw payload array.
	 *
	 * @return string Sanitized value, or empty string if missing/invalid.
	 */
	private static function sanitize_value( string $field, array $payload ): string {
		switch ( $field ) {
			case 'meta_title':
				$raw = isset( $payload['meta_title'] ) ? (string) $payload['meta_title'] : '';
				return mb_substr( sanitize_text_field( $raw ), 0, 60 );

			case 'meta_description':
				$raw = isset( $payload['meta_description'] ) ? (string) $payload['meta_description'] : '';
				return mb_substr( sanitize_text_field( $raw ), 0, 160 );

			case 'canonical_url':
				$raw = isset( $payload['canonical_url'] ) ? (string) $payload['canonical_url'] : '';
				return esc_url_raw( $raw );

			case 'og_title':
				$raw = isset( $payload['og_title'] ) ? (string) $payload['og_title'] : '';
				return sanitize_text_field( $raw );

			case 'og_description':
				$raw = isset( $payload['og_description'] ) ? (string) $payload['og_description'] : '';
				return sanitize_text_field( $raw );

			case 'og_image':
				$raw = isset( $payload['og_image'] ) ? (string) $payload['og_image'] : '';
				return esc_url_raw( $raw );

			default:
				return '';
		}
	}
}
