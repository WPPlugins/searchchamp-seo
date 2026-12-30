<?php
/**
 * Atlio SEO — uninstall cleanup.
 *
 * Runs ONLY when the user deletes the plugin from the WordPress admin (WordPress
 * defines WP_UNINSTALL_PLUGIN and loads this file standalone — the plugin
 * bootstrap does NOT run). It:
 *   1. attempts a best-effort server-side revoke of the connection,
 *   2. deletes EVERY atlio_* option (incl. the dynamic atlio_draft_lock_*,
 *      atlio_seo_last_seen_ip_* and the signing secret),
 *   3. drops the fix-history table ({prefix}atlio_seo_fix_history),
 *   4. deletes all plugin transients (named + the atlio_rl_* rate-limit set),
 *   5. clears the scheduled hooks (atlio_seo_daily_cleanup + any pending
 *      atlio_seo_indexnow_submit).
 *
 * The work lives in atlio_seo_uninstall() so it is unit-testable; it is invoked
 * automatically only under the WP_UNINSTALL_PLUGIN guard at the bottom.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'atlio_seo_uninstall' ) ) {
	/**
	 * Perform the full uninstall cleanup. Idempotent + fail-safe: every step is
	 * best-effort so a single failure (e.g. an unreachable API for the revoke)
	 * never blocks the rest of the teardown.
	 *
	 * On MULTISITE the per-site teardown (revoke + options incl. api_key + signing
	 * secret + fix-history table + transients + atlio post meta) runs for EVERY
	 * site; running it once left every OTHER subsite with a live api_key +
	 * plugin_nonce_secret. The network-global teardown (user meta on the shared
	 * wp_usermeta, scheduled hooks) runs exactly once. (REV1-11)
	 *
	 * @return void
	 */
	function atlio_seo_uninstall(): void {
		// Per-site teardown for every site on a network; once on single-site.
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
			$site_ids = get_sites( [ 'fields' => 'ids', 'number' => 0 ] );
			foreach ( (array) $site_ids as $site_id ) {
				if ( function_exists( 'switch_to_blog' ) ) {
					switch_to_blog( (int) $site_id );
				}
				atlio_seo_uninstall_site();
				if ( function_exists( 'restore_current_blog' ) ) {
					restore_current_blog();
				}
			}
		} else {
			atlio_seo_uninstall_site();
		}

		// ── Network-global teardown (runs once) ──────────────────────────────
		// User meta lives in the shared wp_usermeta table (not per-site).
		atlio_seo_uninstall_user_meta();

		// Clear scheduled hooks.
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'atlio_seo_daily_cleanup' );
			wp_clear_scheduled_hook( 'atlio_seo_indexnow_submit' );
		}
	}
}

if ( ! function_exists( 'atlio_seo_uninstall_site' ) ) {
	/**
	 * Per-site teardown: revoke, options, fix-history table, transients, and the
	 * plugin's atlio-prefixed post meta. Every step is best-effort. On multisite
	 * this runs inside each site's context (switch_to_blog) so per-site options
	 * (api_key, signing secret) and per-site tables (options/postmeta/fix-history)
	 * are all cleared.
	 *
	 * @return void
	 */
	function atlio_seo_uninstall_site(): void {
		global $wpdb;

		// ── 1. Best-effort server-side revoke ────────────────────────────────
		// Tell Atlio this connection is going away so the backend stops pushing
		// signed fixes to a dead site. Guarded: skips silently if the client or
		// HTTP layer is unavailable, or no key is stored.
		$api_key = (string) get_option( 'atlio_seo_api_key', '' );
		if ( '' !== $api_key
			&& class_exists( 'AtlioSEO_API_Client' )
			&& function_exists( 'wp_remote_request' ) ) {
			try {
				$client = new AtlioSEO_API_Client();
				$client->request(
					'DELETE',
					'/v1/wp/plugin/deactivate',
					[
						'wp_url'        => function_exists( 'home_url' ) ? home_url() : '',
						'connection_id' => (string) get_option( 'atlio_seo_connection_id', '' ),
					]
				);
			} catch ( \Throwable $e ) {
				// Never let a revoke failure abort the local teardown.
				unset( $e );
			}
		}

		// ── 2. Delete every atlio_* option ───────────────────────────────────
		// Dynamic sweep (covers atlio_draft_lock_*, atlio_seo_last_seen_ip_*,
		// and anything added later) …
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$like        = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( 'atlio' ) . '%' : 'atlio%';
			$option_cols = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", // phpcs:ignore WordPress.DB
					$like
				)
			);
			foreach ( (array) $option_cols as $option_name ) {
				delete_option( (string) $option_name );
			}
		}

		// … plus an explicit belt-and-braces list of the stable option names so
		// teardown is complete even if the LIKE sweep is unavailable.
		foreach ( atlio_seo_uninstall_option_names() as $option_name ) {
			delete_option( $option_name );
		}

		// ── 3. Drop the fix-history table ────────────────────────────────────
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$table = $wpdb->prefix . 'atlio_seo_fix_history';
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
		}

		// ── 4. Delete transients ─────────────────────────────────────────────
		foreach ( atlio_seo_uninstall_transient_names() as $transient ) {
			delete_transient( $transient );
			if ( function_exists( 'delete_site_transient' ) ) {
				delete_site_transient( $transient );
			}
		}
		// Dynamic transient sweep (the atlio_rl_* rate-limit counters + any
		// atlio-prefixed transients) — they are stored as _transient_* option rows.
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			foreach ( [ '_transient_atlio%', '_transient_timeout_atlio%', '_site_transient_atlio%', '_site_transient_timeout_atlio%' ] as $pattern ) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", // phpcs:ignore WordPress.DB
						$pattern
					)
				);
			}
		}

		// ── 5. Delete the plugin's atlio-prefixed post meta ──────────────────
		// Operational meta (_atlio_idempotency_key, _atlio_publish_builder_skip,
		// _atlio_content_*, atlio_*) is always removed. The SEO-OUTPUT keys
		// (_atlio_seo_*: the rendered title/description/focus-keyword) are treated
		// as opt-in user data — kept ONLY when ATLIO_SEO_KEEP_SEO_DATA is defined,
		// otherwise removed with everything else. (REV1-11)
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$postmeta = $wpdb->prefix . 'postmeta';
			if ( atlio_seo_uninstall_keep_seo_data() ) {
				$wpdb->query( "DELETE FROM {$postmeta} WHERE meta_key LIKE '_atlio_%' AND meta_key NOT LIKE '_atlio_seo_%'" ); // phpcs:ignore WordPress.DB
			} else {
				$wpdb->query( "DELETE FROM {$postmeta} WHERE meta_key LIKE '_atlio_%'" ); // phpcs:ignore WordPress.DB
			}
			// Non-underscore-prefixed atlio post meta (if any) is never SEO output.
			$wpdb->query( "DELETE FROM {$postmeta} WHERE meta_key LIKE 'atlio\\_%'" ); // phpcs:ignore WordPress.DB
		}
	}
}

if ( ! function_exists( 'atlio_seo_uninstall_user_meta' ) ) {
	/**
	 * Delete the plugin's user meta from the shared wp_usermeta table (network
	 * global on multisite). Covers atlio_seo_connect_nag_dismissed and any other
	 * atlio-prefixed user meta.
	 *
	 * @return void
	 */
	function atlio_seo_uninstall_user_meta(): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		$usermeta = $wpdb->prefix . 'usermeta';
		$wpdb->query( "DELETE FROM {$usermeta} WHERE meta_key = 'atlio_seo_connect_nag_dismissed'" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM {$usermeta} WHERE meta_key LIKE 'atlio\\_%' OR meta_key LIKE '_atlio_%'" ); // phpcs:ignore WordPress.DB
	}
}

if ( ! function_exists( 'atlio_seo_uninstall_keep_seo_data' ) ) {
	/**
	 * Whether the SEO-OUTPUT post meta (_atlio_seo_*) should be PRESERVED on
	 * uninstall. Opt-in: production sets the ATLIO_SEO_KEEP_SEO_DATA constant
	 * (in wp-config.php) to keep the rendered title/description/focus-keyword
	 * after removing the plugin.
	 *
	 * Tests may override deterministically via $GLOBALS['atlio_test']['keep_seo_data']
	 * (mirrors the tests-only override convention already used by class-seo-host.php).
	 *
	 * @return bool
	 */
	function atlio_seo_uninstall_keep_seo_data(): bool {
		if ( isset( $GLOBALS['atlio_test']['keep_seo_data'] ) ) {
			return (bool) $GLOBALS['atlio_test']['keep_seo_data'];
		}
		return defined( 'ATLIO_SEO_KEEP_SEO_DATA' ) && ATLIO_SEO_KEEP_SEO_DATA;
	}
}

if ( ! function_exists( 'atlio_seo_uninstall_option_names' ) ) {
	/**
	 * The stable (non-dynamic) atlio_* option names written by the plugin.
	 *
	 * @return string[]
	 */
	function atlio_seo_uninstall_option_names(): array {
		return [
			'atlio_seo_api_url',
			'atlio_seo_api_key',
			'atlio_seo_default_project_id',
			'atlio_seo_default_share_image',
			'atlio_seo_enable_crawler_tracking',
			'atlio_seo_ai_crawler_enabled',
			'atlio_seo_ai_crawler_prefix',
			'atlio_seo_ai_crawler_post_types',
			'atlio_seo_ai_robots_policy',
			'atlio_seo_redirects',
			'atlio_seo_enable_indexnow',
			'atlio_seo_indexnow_key',
			'atlio_seo_indexnow_log',
			'atlio_seo_connection_status',
			'atlio_seo_auth_error',
			'atlio_seo_auth_error_dismissed',
			'atlio_seo_connection_id',
			'atlio_seo_workspace_name',
			'atlio_seo_plugin_nonce_secret',
			'atlio_seo_activated_key_hash',
			'atlio_seo_crawler_ingest_token',
			'atlio_seo_crawler_ingest_url',
			'atlio_seo_crawler_site_id',
			'atlio_seo_llms_txt_write_log',
			'atlio_seo_security_alerts',
			'atlio_seo_last_seen_ip_index',
			'atlio_seo_image_allowlist_hosts',
		];
	}
}

if ( ! function_exists( 'atlio_seo_uninstall_transient_names' ) ) {
	/**
	 * The named (non-dynamic) transients the plugin stores.
	 *
	 * @return string[]
	 */
	function atlio_seo_uninstall_transient_names(): array {
		return [
			'atlio_seo_projects_list',
			'atlio_seo_widget_data',
		];
	}
}

if ( ! function_exists( 'atlio_seo_uninstall_read_plugin_constants' ) ) {
	/**
	 * Read the plugin's string `define()` constant VALUES from the main plugin
	 * file WITHOUT executing it (booting atlio-seo.php in the uninstall context
	 * would load the whole plugin). Returns a name => literal-string map for every
	 * `define( 'NAME', 'value' )` in the file; constant-reference defines (e.g.
	 * ATLIO_SEO_API_URL_DEFAULT = ATLIO_SEO_API_URL_PROD) are intentionally skipped.
	 *
	 * @param string $plugin_file Absolute path to atlio-seo.php.
	 * @return array<string,string>
	 */
	function atlio_seo_uninstall_read_plugin_constants( string $plugin_file ): array {
		$out = [];
		if ( ! is_readable( $plugin_file ) ) {
			return $out;
		}
		$src = (string) file_get_contents( $plugin_file );
		if ( preg_match_all( "/define\\(\\s*'([A-Z0-9_]+)'\\s*,\\s*'([^']*)'\\s*\\)/", $src, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $pair ) {
				$out[ $pair[1] ] = $pair[2];
			}
		}
		return $out;
	}
}

// Auto-run only in the real WordPress uninstall context.
if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	// A second copy of the plugin (WordPress.org next to the website download) uses the
	// same settings and history. They are cleared when the last copy is deleted.
	// Compared with this file's own folder: when both are deleted in one go, WordPress
	// sets WP_UNINSTALL_PLUGIN only for the first.
	foreach ( (array) glob( WP_PLUGIN_DIR . '/*/atlio-seo.php' ) as $atlio_seo_copy ) {
		if ( basename( dirname( (string) $atlio_seo_copy ) ) !== basename( __DIR__ ) ) {
			return;
		}
	}
	unset( $atlio_seo_copy );

	// Load the API client (bootstrap has not run) so the revoke can fire.
	$atlio_seo_client = __DIR__ . '/includes/class-api-client.php';
	if ( ! class_exists( 'AtlioSEO_API_Client' ) && is_readable( $atlio_seo_client ) ) {
		// Source the canonical API base VALUES from the main plugin file so the
		// uninstall context targets the SAME production gateway the plugin ships
		// with. Pinning the default to DEV here would send the revoke DELETE
		// (carrying the PROD key) to the throwaway dev gateway whenever
		// atlio_seo_api_url is absent but a key is stored. (REV1-11)
		$atlio_seo_consts = atlio_seo_uninstall_read_plugin_constants( __DIR__ . '/atlio-seo.php' );
		if ( ! defined( 'ATLIO_SEO_VERSION' ) ) {
			define( 'ATLIO_SEO_VERSION', 'uninstall' );
		}
		if ( ! defined( 'ATLIO_SEO_API_URL_DEFAULT' ) ) {
			define( 'ATLIO_SEO_API_URL_DEFAULT', $atlio_seo_consts['ATLIO_SEO_API_URL_PROD'] ?? 'https://api.searchchamp.com' );
		}
		if ( ! defined( 'ATLIO_SEO_FEATURES_API_URL_PROD' ) ) {
			define( 'ATLIO_SEO_FEATURES_API_URL_PROD', $atlio_seo_consts['ATLIO_SEO_FEATURES_API_URL_PROD'] ?? 'https://features-api.searchchamp.com' );
		}
		if ( ! defined( 'ATLIO_SEO_FEATURES_API_URL_DEV' ) ) {
			define( 'ATLIO_SEO_FEATURES_API_URL_DEV', $atlio_seo_consts['ATLIO_SEO_FEATURES_API_URL_DEV'] ?? 'https://features-api-dev.searchchamp.dev' );
		}
		require_once $atlio_seo_client;
		unset( $atlio_seo_consts );
	}
	unset( $atlio_seo_client );

	atlio_seo_uninstall();
}
