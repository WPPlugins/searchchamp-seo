<?php
/**
 * Core plugin class — singleton bootstrap.
 *
 * Loads all components and registers WordPress hooks.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO {

	private static ?AtlioSEO $instance = null;

	private function __construct() {
		$this->load_dependencies();
		$this->init_hooks();
	}

	public static function get_instance(): AtlioSEO {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function load_dependencies(): void {
		// Rename backward-compatibility (spec-005) — legacy .mo fallback + the
		// frozen persisted-key namespace. Loaded FIRST: the textdomain filter it
		// registers has to be in place before `plugins_loaded` fires.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-compat.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-api-client.php';
		// Shared host-SEO-plugin detection + meta-key map — load FIRST so every
		// meta surface (seo-meta, gutenberg, meta-editor, draft-receiver, schema,
		// fix-applier, frontend-output) can call it.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-seo-host.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-admin.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-seo-meta.php';
		// SERP snippet preview (preview-only) — shared by the classic meta box,
		// the Bulk Meta editor, and the Gutenberg sidebar. Load before those.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-serp-preview.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-gutenberg.php';
		// Posts-list (edit.php) Atlio column + row/bulk actions.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-posts-list.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-dashboard-widget.php';
		// AI-Visibility command center (chunk 10) — powers the dashboard widget's
		// lead snapshot AND its own submenu page. Loaded before the widget uses it.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-ai-visibility.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-meta-editor.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-page-issues.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-fix-applier.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-rate-limiter.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-signed-request.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-fix-receiver.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-llms-txt-receiver.php';
		// Content Writer publish (spec-044 US3): SSRF-guarded media sideload +
		// the signed POST /atlio/v1/drafts receiver. Both depend on
		// Atlio_Rate_Limiter + AtlioSEO_Signed_Request (required above).
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-media-handler.php';
		// HTML → native Gutenberg block grammar + page-builder detection.
		// Loaded BEFORE the draft receiver, which converts the body after media.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-block-converter.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-draft-receiver.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-fix-history.php';
		// spec 002 — the `link_insert` fix type. Loaded AFTER class-block-converter
		// (whose detect_builder() it calls as a fail-closed guard) and after
		// class-fix-history (which dispatches its Undo). It registers no hooks of its
		// own: its routes ride on AtlioSEO_Fix_Receiver::init().
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-link-inserter.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-capabilities.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-frontend-output.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-schema.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-schema-receiver.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-schema-graph.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-crawler-tracker.php';
		// spec-004 / WP-03 — engine ↔ crawler-token grouping. Loaded AFTER
		// class-crawler-tracker (whose BOT_TOKENS it classifies) and BEFORE
		// class-robots-policy + class-readiness, which both consume it. Registers no
		// hooks: it is a pure lookup.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-ai-engines.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-heartbeat.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-indexnow-publisher.php';
		// Shared page-builder content extractor (spec-105 US2, FR-008) — must
		// load BEFORE class-markdown-twin.php, which now calls it.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-content-extractor.php';
		// Markdown twins (spec-040 US1). Depends on Atlio_Rate_Limiter (above) and
		// league/html-to-markdown (composer autoload, loaded in the main plugin file).
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-markdown-twin.php';
		// Robots.txt AI-access policy (spec-105 US2). Depends on
		// Atlio_Rate_Limiter + AtlioSEO_Signed_Request (above).
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-robots-policy.php';
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-robots-policy-receiver.php';
		// Prune-pages redirect receiver (B383 PR 4). Inert until a site turns
		// `atlio_seo_redirects_enabled` on. Depends on Atlio_Rate_Limiter + AtlioSEO_Signed_Request.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-redirects-receiver.php';
		// AI Search Readiness GEO panel (chunk 11) — unifies crawler tracking,
		// markdown twins, IndexNow, and the AI-robots policy behind one submenu,
		// adds a self-test + local llms.txt generate/preview/serve. Loaded AFTER
		// every primitive it reads back (markdown-twin, robots-policy, indexnow,
		// schema, crawler-tracker).
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-readiness.php';
		// Reversible undo (chunk 12): consume the platform rollback route + apply the
		// restored_payload to the live post. Depends on the API client + SEO host +
		// fix-history (all required above).
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-rollback.php';
		// "What Atlio manages here" (chunk 12) — collates the ch11 Readiness
		// read-backs + ch12 security read-back + ch08 fix history into one screen.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-atlio-manages.php';
		// Security transparency (chunk 12) — surfaces the previously-invisible
		// atlio_seo_security_alerts log + signed-request status + auth explainer.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-security-center.php';
		// WP Site Health checks (chunk 12) — connection / signing secret / cron /
		// physical-robots-inert / composer vendor.
		require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-site-health.php';
		// Self-hosted updater (chunk 09): teaches wp-admin → Updates about newer
		// SearchChamp releases via the anonymous platform update manifest + enables
		// one-click updates. Depends on the API client's features_base_for().
		//
		// CONDITIONAL BY DESIGN (spec-006): bin/build-dist.sh physically removes this
		// file from the wordpress.org (`directory`) build, because Plugin Check's
		// `plugin_updater_detected` is a STATIC scan that rejects the file's presence
		// regardless of the runtime channel gate inside it. A directory build must
		// therefore load cleanly with the file absent — hence file_exists() here and
		// class_exists() at the init() call site. The direct build still ships it.
		if ( file_exists( ATLIO_SEO_PLUGIN_DIR . 'includes/class-updater.php' ) ) {
			require_once ATLIO_SEO_PLUGIN_DIR . 'includes/class-updater.php';
		}
	}

	private function init_hooks(): void {
		// Must be registered before `plugins_loaded` so the legacy-.mo fallback is
		// live by the time load_textdomain() below runs.
		AtlioSEO_Compat::init();
		add_action( 'plugins_loaded', [ $this, 'load_textdomain' ] );

		if ( is_admin() ) {
			AtlioSEO_Admin::init();
			AtlioSEO_Dashboard_Widget::init();
			// AI Visibility submenu page (chunk 10) + its page-scoped asset enqueue.
			AtlioSEO_AI_Visibility::init();
			AtlioSEO_Meta_Editor::init();
			// Per-page audit issues panel on the post editor (+ one-click AI meta fix).
			AtlioSEO_Page_Issues::init();
			// Posts list (edit.php): Atlio meta-completeness column + row/bulk actions.
			AtlioSEO_Posts_List::init();
			// AI Search Readiness GEO panel (chunk 11) submenu + its self-test /
			// llms.txt AJAX + the post-connect nudge.
			AtlioSEO_Readiness::init();
			// Chunk 12: "What Atlio manages here" + Security & Trust submenus.
			AtlioSEO_Atlio_Manages::init();
			AtlioSEO_Security_Center::init();
			// WP Site Health tests (Tools → Site Health → Status).
			AtlioSEO_Site_Health::init();
			// Reversible undo AJAX (admin-only) — calls the platform rollback route
			// and applies the restored_payload to the live post. Kept for the PUBLISH
			// surface (undoing a re-published post, id = wp_publish_history UUID).
			add_action( 'wp_ajax_atlio_seo_rollback', [ 'AtlioSEO_Rollback', 'ajax_rollback' ] );
			// Fix History → Undo (admin-only) — LOCAL reversible undo of an applied
			// META fix: restores the captured pre-fix value host-aware. Separate from
			// the platform rollback route above (which 400s a meta fix_id).
			add_action( 'wp_ajax_atlio_seo_undo_fix', [ 'AtlioSEO_Fix_History', 'ajax_undo_fix' ] );
			// Fix History undo controller + before→after diff assets (page-scoped).
			add_action( 'admin_enqueue_scripts', [ 'AtlioSEO_Fix_History', 'enqueue_assets' ] );
			// SERP snippet preview assets on the classic post editor (the Gutenberg
			// sidebar renders its own preview; the Bulk Meta page enqueues its own).
			add_action( 'admin_enqueue_scripts', [ 'AtlioSEO_Serp_Preview', 'enqueue_for_editor' ] );
			// Fix History CSV export (admin-post handler).
			add_action( 'admin_post_atlio_seo_fix_history_export', [ 'AtlioSEO_Fix_History', 'handle_export' ] );
		}

		// Idempotent schema upgrade: dbDelta-ALTERs the fix-history table to add any
		// new column (value_before, for local reversible undo) once after a plugin
		// update. On `init` (NOT is_admin-gated) so the column exists before the
		// /atlio/v1/seo-meta REST receiver next writes a fix row.
		add_action( 'init', [ 'AtlioSEO_Fix_History', 'maybe_upgrade' ] );

		AtlioSEO_Meta::init();
		AtlioSEO_Gutenberg::init();
		AtlioSEO_Fix_Receiver::init();
		AtlioSEO_LlmsTxt_Receiver::init();
		// Content Writer draft/publish receiver (spec-044 US3).
		AtlioSEO_Draft_Receiver::init();
		AtlioSEO_Frontend::init();
		AtlioSEO_Schema::init();
		AtlioSEO_Schema_Receiver::init();
		AtlioSEO_Schema_Graph::init();
		AtlioSEO_Crawler_Tracker::init();
		// Connection heartbeat — reports liveness on the existing daily cron so the
		// dashboard's last_ping_at is real (no-op until genuinely connected).
		AtlioSEO_Heartbeat::init();
		// IndexNow on publish (spec-041 US6). Honest scope: a Bing-only fast path
		// — reaches Bing → ChatGPT/Copilot, NOT Google/Gemini/Perplexity/Claude.
		AtlioSEO_IndexNow_Publisher::init();
		// Markdown twins (spec-040 US1) — opt-in via Settings → Atlio SEO
		// (off by default; the rewrite route only mounts when enabled).
		AtlioSEO_Markdown_Twin::register();
		// Robots.txt AI-access policy (spec-105 US2) — a no-op until a policy
		// is pushed from Atlio (Robots_Policy::get_policy() returns []).
		AtlioSEO_Robots_Policy::init();
		AtlioSEO_Robots_Policy_Receiver::init();
		// Redirects (B383 PR 4) — OFF by default: a push is refused and nothing is served
		// until the site turns `atlio_seo_redirects_enabled` on.
		AtlioSEO_Redirects_Receiver::init();
		// Self-hosted updater (chunk 09) — NOT gated on is_admin, because WP's
		// scheduled update check runs on cron too.
		//
		// class_exists() pairs with the file_exists() require above: the wordpress.org
		// build ships without this class entirely (spec-006). The guard FAILS CLOSED —
		// no class means init() never runs, which means no update offer is ever
		// injected. There is no path that offers an update without also registering
		// verify_download(), because the same init() registers both.
		if ( class_exists( 'AtlioSEO_Updater' ) ) {
			AtlioSEO_Updater::init();
		}

		if ( ! wp_next_scheduled( 'atlio_seo_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'atlio_seo_daily_cleanup' );
		}
		add_action( 'atlio_seo_daily_cleanup', [ 'AtlioSEO_Fix_History', 'prune_old_entries' ] );
		// spec 002 — without this, every link_insert batch leaks a full copy of the
		// pre-insert post_content into wp_postmeta, per touched post, forever.
		add_action( 'atlio_seo_daily_cleanup', [ 'AtlioSEO_Link_Inserter', 'prune_backups' ] );
	}

	/**
	 * Load translations.
	 *
	 * The domain equals the wordpress.org slug (`searchchamp-seo`) — a hard
	 * directory requirement, and what translate.wordpress.org language packs are
	 * keyed on. Sites carrying a hand-supplied `atlio-seo-<locale>.mo` from before
	 * the rename keep working via AtlioSEO_Compat's `load_textdomain_mofile`
	 * filter, registered in init_hooks() above.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			AtlioSEO_Compat::DOMAIN,
			false,
			dirname( plugin_basename( ATLIO_SEO_PLUGIN_FILE ) ) . '/languages/'
		);
	}
}
