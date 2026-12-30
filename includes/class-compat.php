<?php
/**
 * Backward compatibility for the SearchChamp rename (spec-005).
 *
 * The listing is submitted to wordpress.org as **SearchChamp SEO**, slug and text
 * domain `searchchamp-seo`, because a directory slug is permanent after approval
 * and the product brand pivoted from Atlio to SearchChamp. Existing self-hosted
 * installs, however, are running out of a folder called `atlio-seo` with a text
 * domain of `atlio-seo`, and they must not notice.
 *
 * Three things could have broken them, and this class (plus the guard at the top
 * of the main plugin file) is what stops each one:
 *
 *  1. **The plugin moving folders.** It does not: the direct distribution keeps
 *     the `atlio-seo/` folder, so the basename recorded in `active_plugins`
 *     never changes and no install silently deactivates on update. Only the
 *     wordpress.org build uses `searchchamp-seo/`.
 *  2. **Two copies loaded at once.** Installing the directory build alongside the
 *     legacy folder would define the `AtlioSEO` class twice and fatal the whole
 *     site, admin included. The main plugin file bails out before any `require`
 *     when it sees the plugin is already loaded, and surfaces a notice instead.
 *  3. **Translations silently going missing.** A site with a hand-supplied
 *     `languages/atlio-seo-<locale>.mo` would stop resolving the moment the
 *     domain changed. mofile_path() falls back to the legacy filename when
 *     nothing exists under the new domain.
 *
 * What this class deliberately does NOT do is migrate persisted data. Option,
 * post-meta and transient names are unchanged, because renaming a persisted key
 * is the only thing in this whole change that could actually LOSE data, and the
 * directory never inspects an option name. persisted_key_prefixes() freezes that
 * decision so a future rename cannot land silently — see
 * decisions/005-brand-rename-scope.md and tests/Unit/PersistedKeysTest.php.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Compat {

	/** The text domain (and wordpress.org slug) the plugin uses from 0.5.0 on. */
	const DOMAIN = 'searchchamp-seo';

	/** The text domain used up to and including 0.4.3. */
	const LEGACY_DOMAIN = 'atlio-seo';

	/**
	 * Register the compatibility hooks. Must run BEFORE `plugins_loaded` fires,
	 * so the mofile filter is in place by the time load_plugin_textdomain() runs.
	 */
	public static function init(): void {
		add_filter( 'load_textdomain_mofile', [ __CLASS__, 'filter_mofile' ], 10, 2 );
		add_action( 'pre_uninstall_plugin', [ __CLASS__, 'keep_shared_data' ] );
	}

	/**
	 * PURE. Is $plugin a second copy of this plugin, in another folder?
	 *
	 * @param string $plugin Plugin being deleted, relative to the plugins folder.
	 * @param string $own    The copy that runs, same form.
	 */
	public static function is_another_copy( string $plugin, string $own ): bool {
		return $plugin !== $own && 'atlio-seo.php' === basename( $plugin );
	}

	/**
	 * The WordPress.org copy and the website copy share the site key, the settings and
	 * the fix history. Deleting one runs ITS uninstall.php, which clears all of them,
	 * also for the copy that stays. Every version so far declares its cleanup only when
	 * no function of that name exists, so an empty one declared here, right before the
	 * delete, keeps the data. uninstall.php has the same rule for when no copy runs.
	 *
	 * @param string $plugin Plugin being deleted, relative to the plugins folder.
	 */
	public static function keep_shared_data( $plugin ): void {
		if ( self::is_another_copy( (string) $plugin, plugin_basename( ATLIO_SEO_PLUGIN_FILE ) )
			&& ! function_exists( 'atlio_seo_uninstall' ) ) {
			/** Deliberately empty: a second copy still needs the data. */
			function atlio_seo_uninstall(): void {}
		}
	}

	/**
	 * PURE. Decide which .mo file to load for a given domain.
	 *
	 * Returns $mofile untouched for any other domain, and for ours whenever the
	 * new-domain file exists. Only when the new file is absent AND a legacy
	 * `atlio-seo-<locale>.mo` sits beside it do we return the legacy path — so a
	 * translation a site already had keeps working after the rename, while a
	 * proper `searchchamp-seo-<locale>.mo` always wins once present.
	 *
	 * The filesystem is injected so the decision is unit-testable without
	 * touching disk.
	 *
	 * @param string        $mofile Absolute path WordPress intends to load.
	 * @param string        $domain The text domain being loaded.
	 * @param callable|null $exists Predicate ( string $path ): bool. Defaults to is_readable().
	 * @return string The path to actually load.
	 */
	public static function mofile_path( string $mofile, string $domain, ?callable $exists = null ): string {
		if ( self::DOMAIN !== $domain || '' === $mofile ) {
			return $mofile;
		}

		$exists = $exists ?? static function ( string $path ): bool {
			return is_readable( $path );
		};

		if ( $exists( $mofile ) ) {
			return $mofile;
		}

		$dir  = dirname( $mofile );
		$file = basename( $mofile );

		// Only rewrite the domain PREFIX, and only when it is actually the prefix —
		// str_replace would also corrupt a locale or a directory that happened to
		// contain the string.
		$prefix = self::DOMAIN . '-';
		if ( 0 !== strpos( $file, $prefix ) ) {
			return $mofile;
		}

		$legacy = $dir . '/' . self::LEGACY_DOMAIN . '-' . substr( $file, strlen( $prefix ) );

		return $exists( $legacy ) ? $legacy : $mofile;
	}

	/**
	 * `load_textdomain_mofile` filter wrapper around the pure decision above.
	 *
	 * @param string $mofile Path WordPress intends to load.
	 * @param string $domain Text domain being loaded.
	 * @return string
	 */
	public static function filter_mofile( $mofile, $domain ) {
		return self::mofile_path( (string) $mofile, (string) $domain );
	}

	/**
	 * The FROZEN set of prefixes under which this plugin persists data.
	 *
	 * This is the enforcement behind "the rename loses no data". Nothing here
	 * moved to a `searchchamp_` prefix, and nothing should without a real
	 * migration: every rename needs one, every migration must run exactly once on
	 * every install including multisite subsites, and any install that misses it
	 * loses its connection credentials and its whole fix history.
	 *
	 * tests/Unit/PersistedKeysTest.php scans the source for literal option and
	 * meta keys and fails if any of them falls outside this set — so a future
	 * rename cannot be merged without someone deliberately editing this list,
	 * at which point they own writing the migration.
	 *
	 * @return string[]
	 */
	public static function persisted_key_prefixes(): array {
		return [
			'atlio_seo_',   // plugin options + transients (connection, toggles, logs)
			'atlio_schema_', // schema/sameAs options pushed over the signed channel
			'_atlio_seo_',  // post meta (title, description, keyword, OG fields)
		];
	}

	/** The database table the plugin owns, without the site table prefix. */
	public static function table_suffix(): string {
		return 'atlio_seo_fix_history';
	}

	/**
	 * PURE. Does a persisted key belong to this plugin's frozen namespace?
	 *
	 * @param string $key An option / meta key name.
	 * @return bool
	 */
	public static function is_own_persisted_key( string $key ): bool {
		foreach ( self::persisted_key_prefixes() as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
