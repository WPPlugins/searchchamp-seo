<?php
/**
 * Admin settings page for Atlio SEO.
 *
 * On first Save: calls POST /v1/wp/plugin/activate with the site_key, stores
 * the returned signing_secret and connection_id needed for the fix-receiver
 * webhook. On subsequent saves: re-activates to rotate the signing secret only
 * when the Site Key changed (see should_activate_on_save).
 *
 * The connect surface is a branded, wizard-style flow: paste Site Key → verify →
 * a live connection-health card (site host, plugin version, last real ping,
 * connected project). All admin JS/CSS is enqueued (no inline <script>/<style>);
 * every interactive control carries a data-testid and status regions are
 * aria-live.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Admin {

	private static string $option_group = 'atlio_seo_settings';
	private static string $page_slug    = 'atlio-seo';

	/** Per-user meta flag: the "not connected" nag has been dismissed. */
	private const NAG_DISMISS_META = 'atlio_seo_connect_nag_dismissed';

	/**
	 * Transient that briefly caches the LIVE connection resolution (state + raw
	 * get-connection response) so a slow Atlio API does not block every wp-admin
	 * settings-screen load for up to ~15s per remote call. Short TTL so a revoked/
	 * rotated key still surfaces quickly; cleared on activate/reconnect/disconnect.
	 */
	private const LIVE_CONNECTION_TRANSIENT = 'atlio_seo_live_connection';

	/** How long (seconds) the live-connection resolution stays warm. */
	private const LIVE_CONNECTION_TTL = 60;

	public static function init(): void {
		add_action( 'admin_menu',    [ __CLASS__, 'register_menu'     ] );
		add_action( 'admin_init',    [ __CLASS__, 'register_settings' ] );
		add_action( 'admin_notices', [ __CLASS__, 'maybe_show_connection_notice' ] );
		add_action( 'admin_notices', [ __CLASS__, 'maybe_show_auth_error_notice' ] );
		add_action( 'wp_ajax_atlio_seo_test_connection',  [ __CLASS__, 'ajax_test_connection'  ] );
		add_action( 'wp_ajax_atlio_seo_get_projects',     [ __CLASS__, 'ajax_get_projects'     ] );
		add_action( 'wp_ajax_atlio_seo_copy_secret',      [ __CLASS__, 'ajax_copy_secret'      ] );
		add_action( 'wp_ajax_atlio_seo_reconnect',        [ __CLASS__, 'ajax_reconnect'        ] );
		add_action( 'wp_ajax_atlio_seo_disconnect',       [ __CLASS__, 'ajax_disconnect'       ] );
		add_action( 'wp_ajax_atlio_seo_dismiss_auth_notice', [ __CLASS__, 'ajax_dismiss_auth_notice' ] );
		add_action( 'wp_ajax_atlio_seo_dismiss_connection_nag', [ __CLASS__, 'ajax_dismiss_connection_nag' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );
	}

	/**
	 * Screen hook suffix for the top-level settings page.
	 *
	 * Safe to hardcode: WordPress builds a TOP-LEVEL hook as
	 * `toplevel_page_{$menu_slug}` — from the slug, which never changes.
	 * Submenu hooks are the dangerous ones; see submenu_hook_for().
	 */
	public static function settings_hook(): string {
		return 'toplevel_page_' . self::$page_slug;
	}

	/**
	 * The top-level menu's TITLE. One source, because the submenu hook suffix of
	 * every child page is derived from it (see submenu_hook_for()).
	 */
	public static function menu_title(): string {
		return __( 'SearchChamp SEO', 'searchchamp-seo' );
	}

	/**
	 * The screen hook suffix WordPress assigns to a submenu of this plugin's
	 * top-level menu.
	 *
	 * ⚠ WordPress derives a SUBMENU hook from `sanitize_title( PARENT MENU TITLE )`,
	 * **not** from the parent slug: `add_menu_page()` stores
	 * `$admin_page_hooks[$slug] = sanitize_title($menu_title)`, and
	 * `get_plugin_page_hookname()` prefixes the child with that value.
	 *
	 * This bit us for real. Four classes hardcoded `'atlio-seo_page_' . $slug`,
	 * which was correct while the menu title was "Atlio SEO"
	 * (sanitize_title → `atlio-seo`, coincidentally equal to the slug). v0.9.0's
	 * brand sweep changed the title to "SearchChamp SEO" → `searchchamp-seo`, so
	 * every hardcoded hook silently stopped matching and the AI Search Readiness,
	 * AI Visibility, Fix History and Bulk Meta screens lost their entire
	 * stylesheet AND their JavaScript — buttons dead, layout unstyled — with no
	 * error anywhere. Found by live browser verification during spec-007; no unit
	 * test could see it, because none of them run WordPress's menu system.
	 *
	 * Callers should prefer the hook that `add_submenu_page()` actually RETURNS
	 * (each screen stores it). This method is the fallback for contexts where the
	 * menu has not been registered, and keeps the title→hook derivation in ONE
	 * place instead of four copies of a literal.
	 *
	 * @param string $submenu_slug The submenu page slug.
	 * @return string Screen hook suffix.
	 */
	public static function submenu_hook_for( string $submenu_slug ): string {
		return sanitize_title( self::menu_title() ) . '_page_' . $submenu_slug;
	}

	/**
	 * Enqueue ALL admin CSS/JS for the plugin — no render method emits an inline
	 * <script>/<style>. Two concerns:
	 *
	 *  1. On the Atlio SEO settings screen: the branded stylesheet, the settings
	 *     controller script (test-connection / copy-secret / reconnect / disconnect
	 *     / share-image picker / Advanced toggle), and the WP media modal.
	 *  2. On ANY admin screen where the persistent 401 auth-loss notice is live:
	 *     the small notice controller (reconnect + dismiss), so the notice's
	 *     buttons work without inline JS.
	 *
	 * All nonces + i18n strings + flags travel via wp_localize_script so the JS
	 * files stay static assets.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_admin_assets( string $hook ): void {
		if ( self::settings_hook() === $hook ) {
			wp_enqueue_media();

			wp_enqueue_style(
				'atlio-seo-admin',
				ATLIO_SEO_PLUGIN_URL . 'assets/css/admin.css',
				[],
				ATLIO_SEO_VERSION
			);

			wp_enqueue_script(
				'atlio-seo-admin-settings',
				ATLIO_SEO_PLUGIN_URL . 'assets/js/admin-settings.js',
				[ 'jquery' ],
				ATLIO_SEO_VERSION,
				true
			);

			wp_localize_script(
				'atlio-seo-admin-settings',
				'AtlioSEOAdmin',
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonces'  => [
						'test'       => wp_create_nonce( 'atlio_seo_test_connection' ),
						'copy'       => wp_create_nonce( 'atlio_seo_copy_secret' ),
						'reconnect'  => wp_create_nonce( 'atlio_seo_reconnect' ),
						'disconnect' => wp_create_nonce( 'atlio_seo_disconnect' ),
					],
					'i18n'    => [
						'testing'            => __( 'Testing…', 'searchchamp-seo' ),
						'connecting'         => __( 'Connecting…', 'searchchamp-seo' ),
						'testConnection'     => __( 'Test Connection', 'searchchamp-seo' ),
						'connected'          => __( 'Connected ✓', 'searchchamp-seo' ),
						'awaiting'           => __( 'Awaiting activation', 'searchchamp-seo' ),
						'disconnected'       => __( 'Disconnected / Reauth needed', 'searchchamp-seo' ),
						'connFailed'         => __( 'Connection failed ✗', 'searchchamp-seo' ),
						'requestError'       => __( 'Request error — check browser console', 'searchchamp-seo' ),
						'copied'             => __( 'Copied ✓', 'searchchamp-seo' ),
						'copyFailed'         => __( 'Copy failed — use keyboard shortcut', 'searchchamp-seo' ),
						'noSecret'           => __( 'Could not retrieve secret', 'searchchamp-seo' ),
						'reqError'           => __( 'Request error', 'searchchamp-seo' ),
						'confirmReconnect'   => __( 'Rotate the signing secret and reconnect? Any in-flight pushes signed with the old secret will be rejected.', 'searchchamp-seo' ),
						'reconnecting'       => __( 'Reconnecting…', 'searchchamp-seo' ),
						'reconnected'        => __( 'Reconnected — secret rotated ✓', 'searchchamp-seo' ),
						'reconnectFailed'    => __( 'Reconnect failed', 'searchchamp-seo' ),
						'confirmDisconnect'  => __( 'Disconnect this site from SearchChamp? Local credentials will be removed and the connection revoked on SearchChamp.', 'searchchamp-seo' ),
						'disconnecting'      => __( 'Disconnecting…', 'searchchamp-seo' ),
						'disconnectedReload' => __( 'Disconnected. Reloading…', 'searchchamp-seo' ),
						'disconnectFailed'   => __( 'Disconnect failed', 'searchchamp-seo' ),
						'pickImageTitle'     => __( 'Select default share image', 'searchchamp-seo' ),
						'pickImageButton'    => __( 'Use this image', 'searchchamp-seo' ),
					],
				]
			);
		}

		// The auth-loss notice + the "not connected" nag can render on any admin
		// screen; their controller (assets/js/admin-notice.js) must be present
		// wherever either is shown, so their buttons work without inline <script>.
		// The screen gate is the SAME one the notices use. If these two ever
		// disagree, the notice renders with no controller behind it and its
		// Reconnect/Dismiss buttons silently do nothing.
		$screen_id = self::current_screen_id();

		$err       = get_option( 'atlio_seo_auth_error', [] );
		$dismissed = (string) get_option( 'atlio_seo_auth_error_dismissed', '' );
		$show_auth = self::screen_allows_auth_notice( $screen_id )
			&& self::should_show_auth_notice( $err, $dismissed );

		$user_id       = get_current_user_id();
		$has_key       = '' !== (string) get_option( 'atlio_seo_api_key', '' );
		$nag_dismissed = $user_id > 0 && '' !== (string) get_user_meta( $user_id, self::NAG_DISMISS_META, true );
		$show_nag      = self::screen_allows_connection_nag( $screen_id )
			&& self::should_show_connection_nag( $has_key, $nag_dismissed );

		if ( $show_auth || $show_nag ) {
			wp_enqueue_script(
				'atlio-seo-admin-notice',
				ATLIO_SEO_PLUGIN_URL . 'assets/js/admin-notice.js',
				[ 'jquery' ],
				ATLIO_SEO_VERSION,
				true
			);
			wp_localize_script(
				'atlio-seo-admin-notice',
				'AtlioSEONotice',
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonces'  => [
						'reconnect' => wp_create_nonce( 'atlio_seo_reconnect' ),
						'dismiss'   => wp_create_nonce( 'atlio_seo_dismiss_auth' ),
					],
					'i18n'    => [
						'reconnecting'    => __( 'Reconnecting…', 'searchchamp-seo' ),
						'reconnected'     => __( 'Reconnected ✓', 'searchchamp-seo' ),
						'reconnectFailed' => __( 'Reconnect failed — update your Site Key in settings.', 'searchchamp-seo' ),
						'reqError'        => __( 'Request error', 'searchchamp-seo' ),
					],
				]
			);
		}
	}

	public static function register_menu(): void {
		add_menu_page(
			self::menu_title(),
			self::menu_title(),
			'manage_options',
			self::$page_slug,
			[ __CLASS__, 'render_settings_page' ],
			'dashicons-chart-line',
			99
		);

		// Capture the hook add_submenu_page() actually returns — never assume it.
		$hook = add_submenu_page(
			'atlio-seo',
			__( 'Fix History', 'searchchamp-seo' ),
			__( 'Fix History', 'searchchamp-seo' ),
			'manage_options',
			'atlio-seo-fix-history',
			[ 'AtlioSEO_Fix_History', 'render_admin_page' ]
		);
		if ( is_string( $hook ) && '' !== $hook && class_exists( 'AtlioSEO_Fix_History' ) ) {
			AtlioSEO_Fix_History::set_page_hook( $hook );
		}
	}

	public static function register_settings(): void {
		register_setting(
			self::$option_group,
			'atlio_seo_api_url',
			[
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => ATLIO_SEO_API_URL_DEFAULT,
			]
		);

		register_setting(
			self::$option_group,
			'atlio_seo_api_key',
			[
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			]
		);

		register_setting(
			self::$option_group,
			'atlio_seo_default_project_id',
			[
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			]
		);

		register_setting(
			self::$option_group,
			'atlio_seo_enable_crawler_tracking',
			[
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			]
		);

		// Markdown twins (spec-040 US1). Option name === AtlioSEO_Markdown_Twin::OPT_ENABLED.
		// Persisting this fires update_option_atlio_seo_ai_crawler_enabled, which the
		// twin engine hooks to flush rewrite rules (no manual Permalinks save needed).
		register_setting(
			self::$option_group,
			'atlio_seo_ai_crawler_enabled',
			[
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			]
		);

		// IndexNow (spec-105 US2, FR-006). Option name ===
		// AtlioSEO_IndexNow_Publisher::ENABLE_OPTION. Off by default — the
		// publish hook is already a no-op until this is explicitly turned on
		// (parity with Markdown Twins / Crawler Tracking); this registers the
		// setting + adds the settings-screen checkbox that was previously
		// missing (the gate existed in code with no way for an owner to flip it).
		register_setting(
			self::$option_group,
			'atlio_seo_enable_indexnow',
			[
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			]
		);

		// Default social-share image (og:image). Fallback used by the per-page
		// "Set OG image" one-click fix (class-page-issues.php::resolve_share_image)
		// when a page has no Featured Image of its own.
		register_setting(
			self::$option_group,
			'atlio_seo_default_share_image',
			[
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => '',
			]
		);
	}

	// ── Pure helpers (unit-testable, WordPress-light) ────────────────────────

	/**
	 * Extract a bound project/site id from a get-connection (verify_connection)
	 * response. The platform disambiguates by wp_url and returns the project this
	 * WordPress site is bound to; the exact key has varied across API revisions, so
	 * probe the known aliases in priority order. Pure.
	 *
	 * @param mixed $resp The verify_connection() result (array | WP_Error | other).
	 * @return string The bound project id, or '' if none present.
	 */
	public static function bound_project_id_from_response( $resp ): string {
		if ( ! is_array( $resp ) ) {
			return '';
		}
		foreach ( [ 'project_id', 'default_project_id', 'site_id', 'projectId', 'siteId' ] as $key ) {
			if ( ! empty( $resp[ $key ] ) && is_scalar( $resp[ $key ] ) ) {
				return (string) $resp[ $key ];
			}
		}
		// Nested project object shape: { project: { id } }.
		if ( isset( $resp['project'] ) && is_array( $resp['project'] ) && ! empty( $resp['project']['id'] ) ) {
			return (string) $resp['project']['id'];
		}
		return '';
	}

	/**
	 * Resolve which project id the Default Project dropdown should pre-select.
	 * Fixes the old bug where the control defaulted to "— Select a project —" even
	 * when the site was connected and bound to exactly one project. Pure.
	 *
	 * Priority:
	 *   1. A saved default that still exists in the available list (honour it).
	 *   2. The project this connection is bound to (from the live status response).
	 *   3. The sole project when there is exactly one (nothing to disambiguate).
	 *   4. '' — the owner must choose (multiple projects, none saved/bound).
	 *
	 * @param array  $projects  Available projects (each ['id'=>.., 'name'=>..]).
	 * @param string $saved     The stored atlio_seo_default_project_id.
	 * @param string $bound     The project id bound to this connection (may be '').
	 * @return string The id to pre-select ('' when the owner must choose).
	 */
	public static function resolve_selected_project( array $projects, string $saved, string $bound = '' ): string {
		$ids = [];
		foreach ( $projects as $p ) {
			if ( is_array( $p ) && isset( $p['id'] ) && '' !== (string) $p['id'] ) {
				$ids[] = (string) $p['id'];
			}
		}
		if ( '' !== $saved && in_array( $saved, $ids, true ) ) {
			return $saved;
		}
		if ( '' !== $bound && in_array( $bound, $ids, true ) ) {
			return $bound;
		}
		if ( 1 === count( $ids ) ) {
			return $ids[0];
		}
		return '';
	}

	/**
	 * Screens on which a plugin-wide notice is ALLOWED to render at all.
	 *
	 * wordpress.org Guideline 11: "Plugins should not hijack the admin dashboard.
	 * Upgrade prompts, notices, alerts, and the like must be limited in scope and
	 * used with moderation." Review round 1 (2026-08-24, item 1) flagged the
	 * pattern rather than a line, so every surviving notice is now confined to the
	 * screens where its message is actionable.
	 *
	 * `dashboard` is where an admin lands after activating; `plugins` is where
	 * they just activated. Between them they cover the whole "I installed this and
	 * it is not set up" moment without following the user around wp-admin.
	 */
	public const NOTICE_SCREEN_IDS = [ 'dashboard', 'plugins' ];

	/**
	 * The current screen id, or '' when it cannot be determined.
	 *
	 * DEGRADES CLOSED. Every caller treats '' as "do not render": a notice that
	 * cannot prove which screen it is on is exactly the notice Guideline 11 is
	 * about.
	 *
	 * @return string
	 */
	public static function current_screen_id(): string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return '';
		}
		$screen = get_current_screen();
		return ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';
	}

	/**
	 * Whether a screen id belongs to one of THIS plugin's own admin pages.
	 *
	 * Every one of them is registered under the `atlio-seo` menu slug, so both the
	 * top-level hook (`toplevel_page_atlio-seo`) and every submenu hook
	 * (`searchchamp-seo_page_atlio-seo-…`) carry it. Pure.
	 *
	 * @param string $screen_id WP_Screen::$id.
	 * @return bool
	 */
	public static function screen_belongs_to_plugin( string $screen_id ): bool {
		return '' !== $screen_id && false !== strpos( $screen_id, self::$page_slug );
	}

	/**
	 * Whether the "not connected" nag may render on this screen. Pure.
	 *
	 * Dashboard and Plugins only. Before review round 1 this rendered on EVERY
	 * admin screen except our own, which is the Guideline 11 shape even though the
	 * notice is dismissible and the dismissal persists.
	 *
	 * @param string $screen_id WP_Screen::$id.
	 * @return bool
	 */
	public static function screen_allows_connection_nag( string $screen_id ): bool {
		return in_array( $screen_id, self::NOTICE_SCREEN_IDS, true );
	}

	/**
	 * Whether the persistent 401 auth-loss notice may render on this screen. Pure.
	 *
	 * Wider than the connect nag by exactly our own screens: an admin sitting on
	 * Fix History or AI Visibility while every call 401s needs to be told why the
	 * page is empty, and the notice's Reconnect button is the fix.
	 *
	 * @param string $screen_id WP_Screen::$id.
	 * @return bool
	 */
	public static function screen_allows_auth_notice( string $screen_id ): bool {
		return in_array( $screen_id, self::NOTICE_SCREEN_IDS, true )
			|| self::screen_belongs_to_plugin( $screen_id );
	}

	/**
	 * Whether the "Atlio SEO is not connected" nag should render on non-settings
	 * screens. Show only when there is no Site Key AND the current user has not
	 * dismissed it. Pure so the per-user dismiss gate is unit-testable.
	 *
	 * @param bool $has_key   Whether a Site Key is stored.
	 * @param bool $dismissed Whether the current user dismissed the nag.
	 * @return bool
	 */
	public static function should_show_connection_nag( bool $has_key, bool $dismissed ): bool {
		return ! $has_key && ! $dismissed;
	}

	/**
	 * Assemble the connection-health-card view model from raw, already-resolved
	 * inputs. Pure — no WordPress calls — so the "connected project + real last
	 * ping" assembly is unit-testable. The last-ping value is passed through
	 * verbatim (already the REAL last_ping_at from the platform, or '' → "never").
	 *
	 * @param string $live_state      One of connected|pending|disconnected|error|''.
	 * @param string $site_host       This site's host (parse_url host of home_url).
	 * @param string $plugin_version  ATLIO_SEO_VERSION.
	 * @param string $last_ping_at    Real last heartbeat time, or '' for never.
	 * @param string $workspace_name  Connected workspace display name.
	 * @param string $project_name    Resolved (auto-selected) project name.
	 * @return array{state:string,is_connected:bool,site_host:string,plugin_version:string,last_ping:string,has_ping:bool,workspace_name:string,project_name:string}
	 */
	public static function build_health_card(
		string $live_state,
		string $site_host,
		string $plugin_version,
		string $last_ping_at,
		string $workspace_name = '',
		string $project_name = ''
	): array {
		$has_ping = '' !== trim( $last_ping_at );
		return [
			'state'          => $live_state,
			'is_connected'   => 'connected' === $live_state,
			'site_host'      => $site_host,
			'plugin_version' => $plugin_version,
			'last_ping'      => $has_ping ? $last_ping_at : __( 'never', 'searchchamp-seo' ),
			'has_ping'       => $has_ping,
			'workspace_name' => $workspace_name,
			'project_name'   => '' !== $project_name ? $project_name : __( 'Not selected', 'searchchamp-seo' ),
		];
	}

	public static function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$connection_status = null;
		$api_key           = get_option( 'atlio_seo_api_key', '' );
		$api_url           = get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT );
		$default_project   = get_option( 'atlio_seo_default_project_id', '' );
		$workspace_name    = (string) get_option( 'atlio_seo_workspace_name', '' );
		$has_secret        = '' !== get_option( 'atlio_seo_plugin_nonce_secret', '' );

		// On save: exchange site_key for a signing_secret ONLY when this is a first
		// connect or the Site Key actually changed. A plain settings save that does
		// NOT change the key must NOT re-activate — re-activation rotates the HMAC
		// signing secret, which 401s any in-flight backend push signed with the old
		// secret. An explicit rotation goes through the "Reconnect / Rotate key"
		// button (ajax_reconnect), nonce + capability gated.
		if ( isset( $_GET['settings-updated'] ) && $api_key ) { // phpcs:ignore WordPress.Security.NonceVerification
			$prev_key_hash = (string) get_option( 'atlio_seo_activated_key_hash', '' );
			if ( self::should_activate_on_save( $has_secret, $api_key, $prev_key_hash ) ) {
				$connection_status = self::run_activation( $api_url, $api_key );
				$has_secret        = '' !== (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
				$workspace_name    = (string) get_option( 'atlio_seo_workspace_name', $workspace_name );
			}
		}

		if ( null === $connection_status ) {
			$connection_status = get_option( 'atlio_seo_connection_status', '' );
		}

		// Resolve the LIVE connection state from the platform (get-connection),
		// briefly transient-cached so a slow Atlio API does not block the settings
		// screen for ~15s on every load. A revoked/rotated key still surfaces within
		// LIVE_CONNECTION_TTL, and activate/reconnect/disconnect bust the cache.
		$live       = self::resolve_live_connection( (string) $api_url, (string) $api_key, (string) $connection_status );
		$live_state = $live['state'];
		$live_resp  = $live['resp'];
		if ( '' !== (string) $api_key && in_array( $live_state, [ 'connected', 'pending', 'disconnected' ], true ) ) {
			// Keep the stored status truthful for other surfaces.
			update_option( 'atlio_seo_connection_status', 'connected' === $live_state ? 'connected' : $live_state );
		}

		$last_ping = ( is_array( $live_resp ) && ! empty( $live_resp['last_ping_at'] ) )
			? (string) $live_resp['last_ping_at']
			: '';

		// Fetch available projects for the dropdown (only when genuinely connected).
		$projects = [];
		if ( $api_key && 'connected' === $live_state ) {
			$cached = get_transient( 'atlio_seo_projects_list' );
			if ( false !== $cached ) {
				$projects = $cached;
			} else {
				$client   = new AtlioSEO_API_Client( $api_url, $api_key );
				$response = $client->request( 'GET', '/v1/wp/projects' );
				if ( ! is_wp_error( $response ) ) {
					$projects = $response['projects'] ?? $response;
					if ( is_array( $projects ) ) {
						set_transient( 'atlio_seo_projects_list', $projects, 5 * MINUTE_IN_SECONDS );
					}
				}
			}
		}
		$projects = is_array( $projects ) ? $projects : [];

		// Auto-select the current site's project (fixes the "— Select a project —"
		// default even when connected).
		$bound_project_id = self::bound_project_id_from_response( $live_resp );
		$selected_project = self::resolve_selected_project( $projects, (string) $default_project, $bound_project_id );
		$selected_name    = '';
		foreach ( $projects as $p ) {
			if ( is_array( $p ) && (string) ( $p['id'] ?? '' ) === $selected_project ) {
				$selected_name = (string) ( $p['name'] ?? $selected_project );
			}
		}

		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$card      = self::build_health_card( $live_state, $site_host, ATLIO_SEO_VERSION, $last_ping, $workspace_name, $selected_name );

		// Advanced (raw gateway) stays collapsed unless a non-default URL is in use.
		$advanced_open = ( ATLIO_SEO_API_URL_DEFAULT !== (string) $api_url );
		?>
		<div class="wrap atlio-seo-admin">
			<h1 class="atlio-seo-title"><?php esc_html_e( 'SearchChamp SEO', 'searchchamp-seo' ); ?></h1>

			<?php if ( AtlioSEO_Robots_Policy::has_physical_robots_file() ) : ?>
				<div class="notice notice-warning">
					<p>
						<strong><?php esc_html_e( 'AI-access robots.txt rules are inert on this site.', 'searchchamp-seo' ); ?></strong>
						<?php esc_html_e( 'A physical robots.txt file exists at your site root, so your web server serves it directly and WordPress (including this plugin) never runs for that request. Remove the physical file to let SearchChamp manage AI-crawler access rules, or add them to your existing file manually.', 'searchchamp-seo' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			// ── Connection health card (connected) OR connect wizard (otherwise) ──
			if ( $card['is_connected'] ) :
				?>
				<div class="atlio-card atlio-card--connected" role="status" aria-live="polite" data-testid="atlio-health-card">
					<div class="atlio-card__header">
						<span class="atlio-badge atlio-badge--ok" data-testid="atlio-status-badge"><?php esc_html_e( 'Connected', 'searchchamp-seo' ); ?></span>
						<h2 class="atlio-card__title"><?php esc_html_e( 'Connection health', 'searchchamp-seo' ); ?></h2>
					</div>
					<dl class="atlio-healthgrid">
						<div class="atlio-healthgrid__item">
							<dt><?php esc_html_e( 'Site', 'searchchamp-seo' ); ?></dt>
							<dd data-testid="atlio-health-site"><?php echo esc_html( $card['site_host'] ); ?></dd>
						</div>
						<div class="atlio-healthgrid__item">
							<dt><?php esc_html_e( 'Workspace', 'searchchamp-seo' ); ?></dt>
							<dd data-testid="atlio-health-workspace"><?php echo esc_html( '' !== $card['workspace_name'] ? $card['workspace_name'] : __( 'Connected', 'searchchamp-seo' ) ); ?></dd>
						</div>
						<div class="atlio-healthgrid__item">
							<dt><?php esc_html_e( 'Project', 'searchchamp-seo' ); ?></dt>
							<dd data-testid="atlio-health-project"><?php echo esc_html( $card['project_name'] ); ?></dd>
						</div>
						<div class="atlio-healthgrid__item">
							<dt><?php esc_html_e( 'Plugin version', 'searchchamp-seo' ); ?></dt>
							<dd data-testid="atlio-health-version"><?php echo esc_html( $card['plugin_version'] ); ?></dd>
						</div>
						<div class="atlio-healthgrid__item">
							<dt><?php esc_html_e( 'Last ping', 'searchchamp-seo' ); ?></dt>
							<dd data-testid="atlio-health-ping"><?php echo esc_html( $card['last_ping'] ); ?></dd>
						</div>
					</dl>
				</div>
			<?php else : ?>
				<div class="atlio-card atlio-card--connect" data-testid="atlio-connect-wizard">
					<div class="atlio-card__header">
						<?php if ( 'pending' === $card['state'] ) : ?>
							<span class="atlio-badge atlio-badge--pending" data-testid="atlio-status-badge"><?php esc_html_e( 'Awaiting activation', 'searchchamp-seo' ); ?></span>
						<?php elseif ( 'disconnected' === $card['state'] ) : ?>
							<span class="atlio-badge atlio-badge--error" data-testid="atlio-status-badge"><?php esc_html_e( 'Reauth needed', 'searchchamp-seo' ); ?></span>
						<?php else : ?>
							<span class="atlio-badge atlio-badge--muted" data-testid="atlio-status-badge"><?php esc_html_e( 'Not connected', 'searchchamp-seo' ); ?></span>
						<?php endif; ?>
						<h2 class="atlio-card__title"><?php esc_html_e( 'Connect this site to SearchChamp SEO', 'searchchamp-seo' ); ?></h2>
					</div>
					<ol class="atlio-steps">
						<li><?php esc_html_e( 'Paste your Site Key from the SearchChamp dashboard (Integrations → WordPress → Generate).', 'searchchamp-seo' ); ?></li>
						<li><?php esc_html_e( 'Click Test Connection to verify — no save required.', 'searchchamp-seo' ); ?></li>
						<li><?php esc_html_e( 'Click Save Settings to activate the connection.', 'searchchamp-seo' ); ?></li>
					</ol>
					<?php if ( 'pending' === $card['state'] ) : ?>
						<p class="atlio-hint" role="status" aria-live="polite"><?php esc_html_e( 'This site has started connecting but has not finished activating. Save your Site Key to complete activation.', 'searchchamp-seo' ); ?></p>
					<?php elseif ( 'disconnected' === $card['state'] ) : ?>
						<p class="atlio-hint atlio-hint--error" role="status" aria-live="polite"><?php esc_html_e( 'Please check your Site Key and reconnect.', 'searchchamp-seo' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php" class="atlio-settings-form">
				<?php
				settings_fields( self::$option_group );
				do_settings_sections( self::$page_slug );
				?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="atlio_seo_api_key"><?php esc_html_e( 'Site Key', 'searchchamp-seo' ); ?></label>
						</th>
						<td>
							<input
								type="password"
								name="atlio_seo_api_key"
								id="atlio_seo_api_key"
								value="<?php echo esc_attr( $api_key ); ?>"
								class="regular-text"
								autocomplete="new-password"
								data-testid="atlio-site-key"
							/>
							<p class="description">
								<?php esc_html_e( 'Your Site Key from the SearchChamp SEO dashboard — Integrations → WordPress → Generate.', 'searchchamp-seo' ); ?>
							</p>
						</td>
					</tr>

					<?php if ( $has_secret ) : ?>
					<tr>
						<th scope="row">
							<?php esc_html_e( 'Webhook Secret', 'searchchamp-seo' ); ?>
						</th>
						<td>
							<code id="atlio-secret-mask">atl_&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</code>
							&nbsp;
							<button type="button" id="atlio-copy-secret" class="button button-small" data-testid="atlio-copy-secret">
								<?php esc_html_e( 'Copy', 'searchchamp-seo' ); ?>
							</button>
							<span id="atlio-copy-result" class="atlio-inline-status" role="status" aria-live="polite" data-testid="atlio-copy-result"></span>
							<p class="description"><?php esc_html_e( 'Auto-generated secret used to authenticate fix requests from SearchChamp SEO. Never share this.', 'searchchamp-seo' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>

					<tr>
						<th scope="row">
							<label for="atlio_seo_default_project_id"><?php esc_html_e( 'Default Project', 'searchchamp-seo' ); ?></label>
						</th>
						<td>
							<?php if ( ! empty( $projects ) ) : ?>
								<select name="atlio_seo_default_project_id" id="atlio_seo_default_project_id" class="regular-text" data-testid="atlio-default-project">
									<option value=""><?php esc_html_e( '— Select a project —', 'searchchamp-seo' ); ?></option>
									<?php foreach ( $projects as $project ) : ?>
										<?php
										if ( ! is_array( $project ) ) {
											continue;
										}
										$proj_id   = $project['id']   ?? '';
										$proj_name = $project['name'] ?? $proj_id;
										?>
										<option value="<?php echo esc_attr( (string) $proj_id ); ?>" <?php selected( $selected_project, (string) $proj_id ); ?>>
											<?php echo esc_html( (string) $proj_name ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							<?php else : ?>
								<input
									type="text"
									name="atlio_seo_default_project_id"
									id="atlio_seo_default_project_id"
									value="<?php echo esc_attr( $default_project ); ?>"
									class="regular-text"
									placeholder="<?php esc_attr_e( 'Save Site Key first to load projects', 'searchchamp-seo' ); ?>"
									data-testid="atlio-default-project"
								/>
							<?php endif; ?>
							<p class="description">
								<?php esc_html_e( 'The SearchChamp SEO project associated with this WordPress site.', 'searchchamp-seo' ); ?>
							</p>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="atlio_seo_enable_crawler_tracking"><?php esc_html_e( 'AI Crawler Tracking', 'searchchamp-seo' ); ?></label>
						</th>
						<td>
							<?php $crawler_on = (bool) get_option( 'atlio_seo_enable_crawler_tracking', false ); ?>
							<label>
								<input
									type="checkbox"
									name="atlio_seo_enable_crawler_tracking"
									id="atlio_seo_enable_crawler_tracking"
									value="1"
									<?php checked( $crawler_on ); ?>
									data-testid="atlio-crawler-tracking"
								/>
								<?php esc_html_e( 'Report AI bot visits (GPTBot, ClaudeBot, PerplexityBot, Bytespider…) to SearchChamp.', 'searchchamp-seo' ); ?>
							</label>
							<?php
							$crawler_ready = '' !== (string) get_option( 'atlio_seo_crawler_ingest_token', '' );
							if ( $crawler_on && $crawler_ready ) :
								?>
								<p class="description atlio-note atlio-note--ok">
									<?php esc_html_e( 'Tracking active — bot visits are being reported.', 'searchchamp-seo' ); ?>
								</p>
							<?php elseif ( $crawler_on && ! $crawler_ready ) : ?>
								<p class="description atlio-note atlio-note--warn">
									<?php esc_html_e( 'Enabled, but not yet provisioned. Save settings with a valid Site Key to activate.', 'searchchamp-seo' ); ?>
								</p>
							<?php else : ?>
								<p class="description">
									<?php esc_html_e( 'No code needed. See which AI bots crawl your content in SearchChamp → AI Visibility → Crawler Logs. Note: full-page cache plugins/CDNs may hide some bot hits.', 'searchchamp-seo' ); ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="atlio_seo_ai_crawler_enabled"><?php esc_html_e( 'Markdown Twins', 'searchchamp-seo' ); ?></label>
						</th>
						<td>
							<?php $md_twins_on = (bool) get_option( 'atlio_seo_ai_crawler_enabled', false ); ?>
							<label>
								<input
									type="checkbox"
									name="atlio_seo_ai_crawler_enabled"
									id="atlio_seo_ai_crawler_enabled"
									value="1"
									<?php checked( $md_twins_on ); ?>
									data-testid="atlio-markdown-twins"
								/>
								<?php esc_html_e( 'Serve a Markdown version of each page at /markdown/<path>.md', 'searchchamp-seo' ); ?>
							</label>
							<?php if ( $md_twins_on ) : ?>
								<p class="description atlio-note atlio-note--ok">
									<?php
									$md_prefix = esc_html( (string) get_option( 'atlio_seo_ai_crawler_prefix', 'markdown' ) );
									/* translators: %s: URL path prefix, e.g. "markdown". */
									printf( esc_html__( 'Active — twins are served under /%s/. Faithful Markdown rendering (no AI).', 'searchchamp-seo' ), $md_prefix ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
									?>
								</p>
							<?php else : ?>
								<p class="description">
									<?php esc_html_e( 'Faithful Markdown rendering (no AI) that makes pages easier for AI crawlers to read. This improves machine-readability; it does not by itself guarantee citation or ranking.', 'searchchamp-seo' ); ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="atlio_seo_enable_indexnow"><?php esc_html_e( 'IndexNow', 'searchchamp-seo' ); ?></label>
						</th>
						<td>
							<?php $indexnow_on = (bool) get_option( 'atlio_seo_enable_indexnow', false ); ?>
							<label>
								<input
									type="checkbox"
									name="atlio_seo_enable_indexnow"
									id="atlio_seo_enable_indexnow"
									value="1"
									<?php checked( $indexnow_on ); ?>
									data-testid="atlio-indexnow"
								/>
								<?php esc_html_e( 'Notify Bing instantly when a post is published or updated (Bing → ChatGPT/Copilot only).', 'searchchamp-seo' ); ?>
							</label>
							<?php if ( $indexnow_on ) : ?>
								<p class="description atlio-note atlio-note--ok">
									<?php esc_html_e( 'Active — new/updated posts are submitted to IndexNow on publish. This reaches Bing and the IndexNow-participant engines only; it does NOT submit to Google, Gemini, Perplexity, or Claude.', 'searchchamp-seo' ); ?>
								</p>
							<?php else : ?>
								<p class="description">
									<?php esc_html_e( 'Off by default. Fast-path indexing signal to Bing (and Bing-derived AI surfaces: ChatGPT Search, Microsoft Copilot) only — never a substitute for broader AI-search visibility.', 'searchchamp-seo' ); ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="atlio_seo_default_share_image"><?php esc_html_e( 'Default Share Image', 'searchchamp-seo' ); ?></label>
						</th>
						<td>
							<?php $default_share_image = (string) get_option( 'atlio_seo_default_share_image', '' ); ?>
							<input
								type="url"
								name="atlio_seo_default_share_image"
								id="atlio_seo_default_share_image"
								value="<?php echo esc_attr( $default_share_image ); ?>"
								class="regular-text"
								placeholder="https://example.com/share-image.jpg"
								data-testid="atlio-share-image"
							/>
							<button type="button" class="button" id="atlio-pick-share-image" data-testid="atlio-pick-share-image"><?php esc_html_e( 'Choose image', 'searchchamp-seo' ); ?></button>
							<p class="description">
								<?php esc_html_e( 'Used as the og:image fallback when a page has no Featured Image. The per-page “Set OG image” fix uses the page’s Featured Image first, then this default.', 'searchchamp-seo' ); ?>
							</p>
							<img
								src="<?php echo '' !== $default_share_image ? esc_url( $default_share_image ) : ''; ?>"
								alt=""
								id="atlio-share-image-preview"
								class="atlio-share-preview<?php echo '' !== $default_share_image ? '' : ' atlio-hidden'; ?>"
							/>
						</td>
					</tr>
				</table>

				<div class="atlio-advanced">
					<button
						type="button"
						class="button-link atlio-advanced__toggle"
						id="atlio-advanced-toggle"
						aria-expanded="<?php echo $advanced_open ? 'true' : 'false'; ?>"
						aria-controls="atlio-advanced-body"
						data-testid="atlio-advanced-toggle"
					>
						<?php esc_html_e( 'Advanced settings', 'searchchamp-seo' ); ?>
					</button>
					<div id="atlio-advanced-body" class="atlio-advanced__body<?php echo $advanced_open ? '' : ' atlio-hidden'; ?>">
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row">
									<label for="atlio_seo_api_url"><?php esc_html_e( 'API URL (gateway)', 'searchchamp-seo' ); ?></label>
								</th>
								<td>
									<input
										type="url"
										name="atlio_seo_api_url"
										id="atlio_seo_api_url"
										value="<?php echo esc_attr( $api_url ); ?>"
										class="regular-text"
										placeholder="<?php echo esc_attr( ATLIO_SEO_API_URL_DEFAULT ); ?>"
										data-testid="atlio-api-url"
									/>
									<p class="description">
										<?php
										printf(
											/* translators: 1: default URL, 2: dev URL */
											esc_html__( 'Leave on the default production gateway (%1$s) unless you are testing against development (%2$s).', 'searchchamp-seo' ),
											esc_html( ATLIO_SEO_API_URL_DEFAULT ),
											esc_html( ATLIO_SEO_API_URL_DEV )
										);
										?>
									</p>
								</td>
							</tr>
						</table>
					</div>
				</div>

				<?php submit_button( __( 'Save Settings', 'searchchamp-seo' ), 'primary', 'submit', true, [ 'data-testid' => 'atlio-save-settings' ] ); ?>
			</form>

			<!-- Test Connection -->
			<hr />
			<h2><?php esc_html_e( 'Test Connection', 'searchchamp-seo' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Click to verify the site is reachable without saving.', 'searchchamp-seo' ); ?></p>
			<button type="button" id="atlio-test-connection" class="button button-secondary" data-testid="atlio-test-connection">
				<?php esc_html_e( 'Test Connection', 'searchchamp-seo' ); ?>
			</button>
			<span id="atlio-test-result" class="atlio-inline-status" role="status" aria-live="polite" data-testid="atlio-test-result"></span>

			<?php if ( $has_secret ) : ?>
			<hr />
			<h2><?php esc_html_e( 'Reconnect', 'searchchamp-seo' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Rotate the webhook signing secret and re-exchange your Site Key. Only do this if the secret was leaked or pushes stopped working — a routine settings save no longer rotates the secret.', 'searchchamp-seo' ); ?>
			</p>
			<button type="button" id="atlio-reconnect" class="button button-secondary" data-testid="atlio-reconnect">
				<?php esc_html_e( 'Reconnect / Rotate key', 'searchchamp-seo' ); ?>
			</button>
			<span id="atlio-reconnect-result" class="atlio-inline-status" role="status" aria-live="polite" data-testid="atlio-reconnect-result"></span>
			<?php endif; ?>

			<?php if ( $api_key ) : ?>
			<hr />
			<h2><?php esc_html_e( 'Disconnect', 'searchchamp-seo' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Remove this site\'s SearchChamp credentials from WordPress and revoke the connection on SearchChamp. Fixes, scoring, and tracking stop until you reconnect with a Site Key.', 'searchchamp-seo' ); ?>
			</p>
			<button type="button" id="atlio-disconnect" class="button button-secondary" data-testid="atlio-disconnect">
				<?php esc_html_e( 'Disconnect', 'searchchamp-seo' ); ?>
			</button>
			<span id="atlio-disconnect-result" class="atlio-inline-status" role="status" aria-live="polite" data-testid="atlio-disconnect-result"></span>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * AJAX: Test API connection using credentials supplied in the request.
	 * Uses form-field values (not yet saved) so user can test before saving.
	 */
	public static function ajax_test_connection(): void {
		check_ajax_referer( 'atlio_seo_test_connection', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}

		$api_key = sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) );
		$api_url = esc_url_raw( wp_unslash( $_POST['api_url'] ?? '' ) );

		if ( ! $api_key ) {
			wp_send_json_error( __( 'No Site Key provided.', 'searchchamp-seo' ) );
		}
		if ( ! $api_url ) {
			$api_url = ATLIO_SEO_API_URL_DEFAULT;
		}

		// Test-only: use existing verify_connection for a lightweight status check.
		$client = new AtlioSEO_API_Client( $api_url, $api_key );
		$result = $client->verify_connection();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Return the plaintext webhook secret for clipboard copy.
	 * Security: nonce-protected, manage_options cap required.
	 * The secret is never rendered in HTML — only returned here over HTTPS.
	 */
	public static function ajax_copy_secret(): void {
		check_ajax_referer( 'atlio_seo_copy_secret', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}

		$secret = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		if ( '' === $secret ) {
			wp_send_json_error( __( 'No webhook secret found. Please save settings to re-generate.', 'searchchamp-seo' ) );
		}

		wp_send_json_success( [ 'secret' => $secret ] );
	}

	/**
	 * Decide whether a settings save should re-run plugin activation (which
	 * rotates the HMAC signing secret). Pure + WordPress-free so the rotation
	 * policy is unit-testable.
	 *
	 * Activate ONLY when:
	 *   - a Site Key is present, AND
	 *   - either this is a first connect (no signing secret yet) OR the Site Key
	 *     changed since the last activation.
	 * A plain re-save of unchanged settings returns false → the secret is NOT
	 * rotated and in-flight signed pushes keep verifying.
	 *
	 * @param bool   $has_secret    Whether a signing secret is already stored.
	 * @param string $saved_key     The Site Key just saved.
	 * @param string $prev_key_hash sha256 of the Site Key at the last activation.
	 * @return bool
	 */
	public static function should_activate_on_save( bool $has_secret, string $saved_key, string $prev_key_hash ): bool {
		if ( '' === $saved_key ) {
			return false;
		}
		if ( ! $has_secret ) {
			return true; // first connect — must exchange the key for a secret.
		}
		return hash( 'sha256', $saved_key ) !== $prev_key_hash; // key changed.
	}

	/**
	 * Run plugin activation (exchange site_key → signing_secret) and persist the
	 * returned credentials + the activated-key fingerprint. Shared by the
	 * first-connect/key-change save path and the explicit Reconnect button.
	 *
	 * @param string $api_url Configured API URL.
	 * @param string $api_key Site Key.
	 * @return string 'connected' on success, 'failed' otherwise.
	 */
	private static function run_activation( string $api_url, string $api_key ): string {
		$client = new AtlioSEO_API_Client( $api_url, $api_key );
		$result = $client->plugin_activate( $api_key, ATLIO_SEO_VERSION );

		if ( is_wp_error( $result ) ) {
			update_option( 'atlio_seo_connection_status', 'failed' );
			return 'failed';
		}

		update_option( 'atlio_seo_connection_status', 'connected' );

		// Store activation credentials (never log these).
		if ( ! empty( $result['signing_secret'] ) ) {
			update_option( 'atlio_seo_plugin_nonce_secret', sanitize_text_field( $result['signing_secret'] ) );
		}
		if ( ! empty( $result['atlio_connection_id'] ) ) {
			update_option( 'atlio_seo_connection_id', sanitize_text_field( $result['atlio_connection_id'] ) );
		}
		if ( ! empty( $result['workspace_name'] ) ) {
			update_option( 'atlio_seo_workspace_name', sanitize_text_field( $result['workspace_name'] ) );
		}

		// Record the fingerprint of the key we activated with, so a later plain
		// save with the same key does NOT re-activate (and re-rotate the secret).
		update_option( 'atlio_seo_activated_key_hash', hash( 'sha256', $api_key ) );

		delete_transient( 'atlio_seo_projects_list' );
		delete_transient( self::LIVE_CONNECTION_TRANSIENT );

		// Provision AI-crawler ingest config (URL + per-site token) using the
		// just-saved API key, so the crawler tracker can report visits without
		// any further user action.
		if ( get_option( 'atlio_seo_enable_crawler_tracking', false ) ) {
			AtlioSEO_Crawler_Tracker::refresh_config();
		}

		return 'connected';
	}

	/**
	 * AJAX: Explicit "Reconnect / Rotate key" — force a re-activation (which
	 * rotates the HMAC signing secret). This is the ONLY user-driven path that
	 * rotates the secret; guarded by nonce + manage_options capability.
	 */
	public static function ajax_reconnect(): void {
		check_ajax_referer( 'atlio_seo_reconnect', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}

		$api_key = (string) get_option( 'atlio_seo_api_key', '' );
		$api_url = (string) get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT );
		if ( '' === $api_key ) {
			wp_send_json_error( __( 'Add a Site Key and save before reconnecting.', 'searchchamp-seo' ) );
		}

		$status = self::run_activation( $api_url, $api_key );
		if ( 'connected' === $status ) {
			wp_send_json_success( [ 'status' => 'connected' ] );
		}
		wp_send_json_error( __( 'Reconnect failed. Check your Site Key and URL.', 'searchchamp-seo' ) );
	}

	/**
	 * AJAX: Return the current project list as JSON.
	 */
	public static function ajax_get_projects(): void {
		check_ajax_referer( 'atlio_seo_test_connection', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions.' );
		}

		$client   = new AtlioSEO_API_Client();
		$response = $client->request( 'GET', '/v1/wp/projects' );

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( $response->get_error_message() );
		}

		wp_send_json_success( $response['projects'] ?? $response );
	}

	/**
	 * Map a get-connection (verify_connection) response to a display state.
	 *
	 * Pure + WordPress-light so the banner/Test-Connection logic is unit-testable.
	 * The platform is authoritative: `connected` is true ONLY after a real
	 * activation, `pending_activation` covers a site that only ran start-connect.
	 * A WP_Error (network/other) is 'error' — the persistent 401 notice, raised
	 * centrally in the API client, handles the auth-loss case separately.
	 *
	 * @param array|WP_Error $resp The verify_connection() result.
	 * @return string One of 'connected' | 'pending' | 'disconnected' | 'error'.
	 */
	public static function connection_state_from_response( $resp ): string {
		if ( is_wp_error( $resp ) ) {
			return 'error';
		}
		if ( is_array( $resp ) && ! empty( $resp['connected'] ) ) {
			return 'connected';
		}
		if ( is_array( $resp ) && ! empty( $resp['pending_activation'] ) ) {
			return 'pending';
		}
		return 'disconnected';
	}

	/**
	 * Resolve the live connection state + raw get-connection response, briefly
	 * cached in a transient so the settings screen renders without a per-load
	 * blocking remote call (verify_connection can take up to ~15s when the Atlio
	 * API is slow, hanging wp-admin on every open).
	 *
	 * A warm transient short-circuits the network entirely. A cold load makes ONE
	 * verify_connection() call and caches an array response for LIVE_CONNECTION_TTL;
	 * a WP_Error is NOT cached (it retries next load rather than pinning an outage).
	 * The 'failed' stored status is resolved locally with no network call at all.
	 *
	 * @param string $api_url           Configured API URL.
	 * @param string $api_key           Stored Site Key.
	 * @param string $connection_status Stored atlio_seo_connection_status.
	 * @param bool   $force             Bypass the transient (e.g. right after a rotate).
	 * @return array{state:string,resp:mixed} state ∈ ''|connected|pending|disconnected|error.
	 */
	public static function resolve_live_connection( string $api_url, string $api_key, string $connection_status, bool $force = false ): array {
		if ( '' === $api_key ) {
			return [ 'state' => '', 'resp' => null ];
		}
		if ( 'failed' === $connection_status ) {
			return [ 'state' => 'disconnected', 'resp' => null ];
		}

		if ( ! $force ) {
			$cached = get_transient( self::LIVE_CONNECTION_TRANSIENT );
			if ( is_array( $cached ) && isset( $cached['state'] ) ) {
				return [ 'state' => (string) $cached['state'], 'resp' => $cached['resp'] ?? null ];
			}
		}

		$client    = new AtlioSEO_API_Client( $api_url, $api_key );
		$live_resp = $client->verify_connection();
		$state     = self::connection_state_from_response( $live_resp );

		// Only cache a decodable array response; a WP_Error (network/other) should
		// retry on the next load, never be pinned for the TTL window.
		if ( is_array( $live_resp ) ) {
			set_transient(
				self::LIVE_CONNECTION_TRANSIENT,
				[ 'state' => $state, 'resp' => $live_resp ],
				self::LIVE_CONNECTION_TTL
			);
		}

		return [ 'state' => $state, 'resp' => $live_resp ];
	}

	/**
	 * Whether the persistent 401 auth-loss notice should render.
	 *
	 * Pure so the per-incident dismiss logic is unit-testable: show when an
	 * incident is recorded AND it has not been dismissed. A NEW incident (a fresh
	 * 401 after a recovery) has a different id, so it resurfaces despite an earlier
	 * dismiss.
	 *
	 * @param mixed  $err       The atlio_seo_auth_error option value.
	 * @param string $dismissed The atlio_seo_auth_error_dismissed incident id.
	 * @return bool
	 */
	public static function should_show_auth_notice( $err, string $dismissed ): bool {
		if ( ! is_array( $err ) || empty( $err['incident'] ) ) {
			return false;
		}
		return (string) $err['incident'] !== $dismissed;
	}

	/**
	 * The SearchChamp app base URL for this install (prod unless a dev API URL is
	 * configured). Used for the "Open SearchChamp Dashboard" deep links.
	 *
	 * Delegates to AtlioSEO_API_Client::app_base_for() — the single canonical
	 * dev/prod predicate (spec-007 D-ENV). The inline fallback below is kept
	 * CORRECT rather than left as dead code: this method is reachable on admin load
	 * paths that do not necessarily have the API client loaded.
	 */
	public static function dashboard_url(): string {
		$api_url = (string) get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT );

		if ( class_exists( 'AtlioSEO_API_Client' ) && method_exists( 'AtlioSEO_API_Client', 'app_base_for' ) ) {
			return AtlioSEO_API_Client::app_base_for( $api_url );
		}

		// Fallback — must stay in step with AtlioSEO_API_Client::is_dev_api_url().
		// Pinned by tests/Unit/DashboardUrlParityTest.php.
		$is_dev = false !== strpos( $api_url, 'api-dev.searchchamp.dev' )
			|| false !== strpos( $api_url, 'api-dev.atlio.ai' )
			|| false !== strpos( $api_url, 'dev.atlio.ai' )
			|| false !== strpos( $api_url, 'features-api-dev' )
			|| false !== strpos( $api_url, '-dev.' );
		return $is_dev ? 'https://searchchamp.dev' : 'https://searchchamp.com';
	}

	/**
	 * Perform the local + best-effort remote disconnect. Extracted from the AJAX
	 * wrapper so the credential-clearing + revoke is unit-testable.
	 *
	 * Best-effort server-side revoke (DELETE /v1/wp/plugin/deactivate), then clear
	 * every stored credential so the plugin returns to a clean, disconnected state.
	 */
	public static function perform_disconnect(): void {
		$connection_id = (string) get_option( 'atlio_seo_connection_id', '' );
		$api_key       = (string) get_option( 'atlio_seo_api_key', '' );

		// Best-effort server-side revoke — never let a failure block local teardown.
		if ( '' !== $api_key && class_exists( 'AtlioSEO_API_Client' ) ) {
			$client = new AtlioSEO_API_Client();
			$client->plugin_disconnect( $connection_id );
		}

		foreach (
			[
				'atlio_seo_api_key',
				'atlio_seo_plugin_nonce_secret',
				'atlio_seo_connection_id',
				'atlio_seo_activated_key_hash',
				'atlio_seo_workspace_name',
				'atlio_seo_crawler_ingest_token',
				'atlio_seo_crawler_ingest_url',
				'atlio_seo_crawler_site_id',
				'atlio_seo_auth_error',
				'atlio_seo_auth_error_dismissed',
			] as $opt
		) {
			delete_option( $opt );
		}

		update_option( 'atlio_seo_connection_status', 'disconnected' );
		delete_transient( 'atlio_seo_projects_list' );
		delete_transient( 'atlio_seo_widget_data' );
		delete_transient( self::LIVE_CONNECTION_TRANSIENT );
	}

	/**
	 * AJAX: Disconnect — nonce + manage_options guarded. Clears local credentials
	 * and best-effort revokes the connection server-side.
	 */
	public static function ajax_disconnect(): void {
		check_ajax_referer( 'atlio_seo_disconnect', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}

		self::perform_disconnect();
		wp_send_json_success( [ 'status' => 'disconnected' ] );
	}

	/**
	 * AJAX: dismiss the persistent 401 notice for the CURRENT incident only.
	 * A later, distinct 401 (new incident id) will surface again.
	 */
	public static function ajax_dismiss_auth_notice(): void {
		check_ajax_referer( 'atlio_seo_dismiss_auth', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}

		$err      = get_option( 'atlio_seo_auth_error', [] );
		$incident = is_array( $err ) ? (string) ( $err['incident'] ?? '' ) : '';
		if ( '' !== $incident ) {
			update_option( 'atlio_seo_auth_error_dismissed', $incident );
		}
		wp_send_json_success();
	}

	/**
	 * AJAX: dismiss the "not connected" nag for the CURRENT user only. Stored as a
	 * per-user meta flag so one admin dismissing it does not hide the CTA from
	 * another. A later disconnect clears it (see perform_disconnect resets on
	 * reconnect) so a genuinely-disconnected site re-nags.
	 */
	public static function ajax_dismiss_connection_nag(): void {
		check_ajax_referer( 'atlio_seo_dismiss_connection_nag', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'searchchamp-seo' ) );
		}

		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::NAG_DISMISS_META, 1 );
		}
		wp_send_json_success();
	}

	/**
	 * Persistent, per-incident-dismissible admin notice raised when any Atlio API
	 * call returns 401 (the API client flags the incident centrally). Offers a
	 * Reconnect action + a deep link to the Atlio dashboard instead of leaking a
	 * raw "API error 401" into a widget or Bulk Meta result. The button behaviour
	 * lives in the enqueued assets/js/admin-notice.js (no inline <script>).
	 */
	public static function maybe_show_auth_error_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::screen_allows_auth_notice( self::current_screen_id() ) ) {
			return;
		}
		$err       = get_option( 'atlio_seo_auth_error', [] );
		$dismissed = (string) get_option( 'atlio_seo_auth_error_dismissed', '' );
		if ( ! self::should_show_auth_notice( $err, $dismissed ) ) {
			return;
		}

		$settings_url  = admin_url( 'admin.php?page=' . self::$page_slug );
		$dashboard_url = self::dashboard_url() . '/integrations/wordpress';
		?>
		<div class="notice notice-error" id="atlio-auth-error-notice">
			<p>
				<strong><?php esc_html_e( 'SearchChamp SEO lost authorization (HTTP 401).', 'searchchamp-seo' ); ?></strong>
				<?php esc_html_e( 'Your Site Key may have been revoked or rotated. Reconnect to restore fixes, scoring, and crawler tracking.', 'searchchamp-seo' ); ?>
			</p>
			<p>
				<button type="button" class="button button-primary" id="atlio-auth-reconnect" data-testid="atlio-auth-reconnect"><?php esc_html_e( 'Reconnect', 'searchchamp-seo' ); ?></button>
				<a class="button" href="<?php echo esc_url( $settings_url ); ?>" data-testid="atlio-auth-settings"><?php esc_html_e( 'Open settings', 'searchchamp-seo' ); ?></a>
				<a class="button" href="<?php echo esc_url( $dashboard_url ); ?>" target="_blank" rel="noopener" data-testid="atlio-auth-dashboard"><?php esc_html_e( 'Open SearchChamp Dashboard', 'searchchamp-seo' ); ?></a>
				<a href="#" id="atlio-auth-dismiss" class="atlio-dismiss-link" data-testid="atlio-auth-dismiss"><?php esc_html_e( 'Dismiss', 'searchchamp-seo' ); ?></a>
				<span id="atlio-auth-reconnect-result" class="atlio-inline-status" role="status" aria-live="polite" data-testid="atlio-auth-reconnect-result"></span>
			</p>
		</div>
		<?php
	}

	public static function maybe_show_connection_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::screen_allows_connection_nag( self::current_screen_id() ) ) {
			return;
		}
		$has_key   = '' !== (string) get_option( 'atlio_seo_api_key', '' );
		$user_id   = get_current_user_id();
		$dismissed = $user_id > 0 && '' !== (string) get_user_meta( $user_id, self::NAG_DISMISS_META, true );
		if ( ! self::should_show_connection_nag( $has_key, $dismissed ) ) {
			return;
		}
		$dismiss_nonce = wp_create_nonce( 'atlio_seo_dismiss_connection_nag' );
		?>
		<div class="notice notice-warning is-dismissible atlio-connect-nag" id="atlio-connect-nag" data-dismiss-nonce="<?php echo esc_attr( $dismiss_nonce ); ?>">
			<p>
				<?php
				printf(
					/* translators: %s: settings page link */
					esc_html__( 'SearchChamp SEO is not connected. %s to add your Site Key.', 'searchchamp-seo' ),
					sprintf(
						'<a href="%s" data-testid="atlio-nag-settings">%s</a>',
						esc_url( admin_url( 'admin.php?page=' . self::$page_slug ) ),
						esc_html__( 'Go to settings', 'searchchamp-seo' )
					)
				);
				?>
			</p>
		</div>
		<?php
	}
}
