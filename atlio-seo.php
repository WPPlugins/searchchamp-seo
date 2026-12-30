<?php
/**
 * Plugin Name:       SearchChamp SEO
 * Plugin URI:        https://searchchamp.com/wordpress-plugin/searchchamp-seo
 * Description:       Connect your WordPress site to SearchChamp for AI-powered SEO analysis, one-click audit fixes, content optimization, and AI-search visibility.
 * Version:           0.13.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            SearchChamp
 * Author URI:        https://searchchamp.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       searchchamp-seo
 * Domain Path:       /languages
 *
 * NOTE ON THE TWO IDENTITIES (decisions/005-brand-rename-scope.md):
 * the PUBLIC identity is SearchChamp — plugin name, wordpress.org slug, text
 * domain, URIs. The INTERNAL identity stays Atlio — `ATLIO_SEO_*` constants,
 * `AtlioSEO_*` classes, `atlio_seo_*` hooks and option names, the `atlio/v1`
 * REST namespace, and the `atlio_seo_fix_history` table. That split is
 * deliberate: none of it is visible to the directory, while renaming persisted
 * keys is the one change here that could actually lose a customer's data.
 *
 * The `Update URI` header above is REMOVED by bin/build-dist.sh for the
 * wordpress.org build. It must be: a non-w.org Update URI tells WordPress core
 * to leave this plugin's update slot alone, which is exactly right for the
 * self-hosted build and exactly wrong for a directory-hosted one.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Duplicate-load guard.
 *
 * The wordpress.org build installs to `searchchamp-seo/` while existing
 * self-hosted installs live in `atlio-seo/`, so a site can end up with both
 * activated. Without this, the second copy would re-declare the `AtlioSEO` class
 * and take down the entire site — front end and admin — with a fatal error, and
 * the admin could not deactivate anything because they could not load wp-admin.
 *
 * Bail before any require, and tell them which one to turn off.
 */
if ( defined( 'ATLIO_SEO_VERSION' ) ) {
	if ( ! function_exists( 'searchchamp_seo_duplicate_copy_notice' ) ) {
		/**
		 * Admin notice naming the duplicate so it can be deactivated.
		 *
		 * Scoped and made dismissible for wordpress.org review round 1
		 * (2026-08-24, item 1 / Guideline 11). It reports a genuinely broken
		 * install rather than promoting anything, so it is kept — but it now
		 * appears only on the two screens where the fix happens: the Plugins
		 * screen the notice tells the admin to open, and the Dashboard they land
		 * on. It stays a `notice-error` because only one of the two copies is
		 * actually running.
		 *
		 * Degrades CLOSED: an unresolvable screen renders nothing.
		 */
		function searchchamp_seo_duplicate_copy_notice(): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			if ( ! function_exists( 'get_current_screen' ) ) {
				return;
			}
			$screen = get_current_screen();
			if ( ! $screen || ! in_array( (string) $screen->id, [ 'dashboard', 'plugins' ], true ) ) {
				return;
			}
			echo '<div class="notice notice-error is-dismissible"><p><strong>'
				. esc_html__( 'SearchChamp SEO is installed twice.', 'searchchamp-seo' )
				. '</strong> '
				. esc_html__(
					'Two copies of this plugin are active (most likely the wordpress.org version alongside an older direct download). Only the first one loaded is running. Deactivate and delete the duplicate under Plugins to clear this notice — your settings and history are shared and will not be affected.',
					'searchchamp-seo'
				)
				. '</p></div>';
		}
		add_action( 'admin_notices', 'searchchamp_seo_duplicate_copy_notice' );
	}
	return;
}

define( 'ATLIO_SEO_VERSION', '0.13.0' );
define( 'ATLIO_SEO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ATLIO_SEO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * The main plugin file's own path. The updater derives the install folder (and
 * therefore the slug and the update-transient key) from this, rather than from
 * ATLIO_SEO_PLUGIN_DIR, which is a general-purpose path other code legitimately
 * points elsewhere.
 */
define( 'ATLIO_SEO_PLUGIN_FILE', __FILE__ );

/**
 * Mirrors the `Update URI:` header above so the updater can read it at runtime
 * without paying for get_plugin_data() (admin-only, parses the whole file).
 * bin/build-dist.sh rewrites BOTH together, and bin/plugin-check.php asserts
 * they still agree — a drift between them would silently change update
 * behaviour. Empty string == no Update URI == the wordpress.org build.
 */
define( 'ATLIO_SEO_UPDATE_URI', '' );

/**
 * Distribution channel, stamped by bin/build-dist.sh. `direct` = downloaded from
 * searchchamp.com and self-updating; `directory` = installed from wordpress.org,
 * where core owns updates and the self-updater must stay dark. Absent (a git
 * checkout) is treated as `direct`. See decisions/005-updater-directory-gate.md.
 */
if ( ! defined( 'ATLIO_SEO_DIST_CHANNEL' ) ) {
	define( 'ATLIO_SEO_DIST_CHANNEL', 'directory' );
}
// API base URLs. Fresh installs default to the PRODUCTION gateway; a developer
// testing against dev overrides it in Settings → SearchChamp SEO → API URL.
//
// NO API Gateway stage suffix. These are CUSTOM DOMAINS mapped to the gateway
// stage, so the stage segment must NOT appear in the path — appending it yields
// API Gateway's unmatched-route default. Verified live 2026-07-27 (spec-007 §3.1):
//   GET https://api.searchchamp.com/v1/wp/status       -> 401 {"message":"Unauthorized"}          (route matched)
//   GET https://api.searchchamp.com/prod/v1/wp/status  -> 403 {"message":"Missing Authentication Token"}  (unmatched)
// The pre-0.9.1 constants carried `/prod` and `/dev` because they addressed the
// execute-api host directly; the custom domains do not need them.
define( 'ATLIO_SEO_API_URL_PROD',    'https://api.searchchamp.com' );
define( 'ATLIO_SEO_API_URL_DEV',     'https://api-dev.searchchamp.dev' );
define( 'ATLIO_SEO_API_URL_DEFAULT', ATLIO_SEO_API_URL_PROD );

// Feature API base (custom domain — no stage suffix). Hosts the AI-crawler
// tracking config endpoint: GET /v1/wp/crawler-ingest-config. Kept separate
// from the legacy API URL above because the two are different gateways.
//
// This gateway (not the legacy one above) is what actually serves every
// /v1/wp/* route: it answers with the APPLICATION's error envelope
// ({"error":"unauthenticated",...}) where the legacy host answers with the
// gateway authorizer's ({"message":"Unauthorized"}). Re-verified 2026-07-27 —
// the 0.9.1 domain change is a straight RENAME that preserves this split, not a
// migration to a different gateway.
define( 'ATLIO_SEO_FEATURES_API_URL_PROD', 'https://features-api.searchchamp.com' );
define( 'ATLIO_SEO_FEATURES_API_URL_DEV',  'https://features-api-dev.searchchamp.dev' );

// Composer autoloader — provides league/html-to-markdown for the Markdown
// twins feature (spec-040). vendor/ is gitignored; it must be materialised with
// `composer install --no-dev` before deploy/rsync (CI bundles it into release
// zips). Guarded so the plugin degrades gracefully if vendor/ is absent.
$atlio_seo_autoload = ATLIO_SEO_PLUGIN_DIR . 'vendor/autoload.php';
if ( is_readable( $atlio_seo_autoload ) ) {
	require_once $atlio_seo_autoload;
}
unset( $atlio_seo_autoload );

require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-atlio-seo.php';

/**
 * Activation: create the Fix-History table AND flush rewrite rules.
 *
 * Rewrite-based features (e.g. the Markdown-twin `/markdown/<path>.md` route)
 * register their rules on `init`, which has NOT fired during activation, so we
 * register them here first, then flush — otherwise the rule is absent from the
 * rewrite_rules option and the URL 404s until a manual Settings → Permalinks
 * save. (Found via live plugin test.)
 */
if ( ! function_exists( 'atlio_seo_activate' ) ) {
	/**
	 * The `! function_exists()` wrapper is load-bearing, not defensive style.
	 * PHP EARLY-BINDS an unconditional top-level function declaration when the
	 * file is compiled — before a single statement in it runs — so the
	 * duplicate-load guard's `return` above cannot protect this. Declared bare,
	 * a second activated copy fatals with "Cannot redeclare atlio_seo_activate()"
	 * at compile time and white-screens the site, which is precisely what the
	 * guard exists to prevent. Wrapping makes the declaration conditional, which
	 * PHP defers to runtime. See tests/fixtures/double-load.php.
	 */
	function atlio_seo_activate(): void {
		if ( class_exists( 'AtlioSEO_Fix_History' ) ) {
			AtlioSEO_Fix_History::create_table();
		}
		if ( class_exists( 'AtlioSEO_Markdown_Twin' ) ) {
			AtlioSEO_Markdown_Twin::add_rewrite_rules();
		}
		flush_rewrite_rules();
	}
}
register_activation_hook( __FILE__, 'atlio_seo_activate' );

/**
 * Deactivation: drop our rewrite rules so they don't linger as dead entries, and
 * clear the plugin's scheduled hooks so no cron fires after the plugin is off
 * (the daily fix-history cleanup + any pending IndexNow submission).
 */
if ( ! function_exists( 'atlio_seo_deactivate' ) ) {
	/**
	 * Conditional for the same early-binding reason as atlio_seo_activate() above.
	 */
	function atlio_seo_deactivate(): void {
		wp_clear_scheduled_hook( 'atlio_seo_daily_cleanup' );
		wp_clear_scheduled_hook( 'atlio_seo_indexnow_submit' );
		flush_rewrite_rules();
	}
}
register_deactivation_hook( __FILE__, 'atlio_seo_deactivate' );

AtlioSEO::get_instance();
