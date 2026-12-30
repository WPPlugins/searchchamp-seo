<?php
/**
 * Security transparency panel for Atlio SEO (chunk 12).
 *
 * The plugin already RECORDS a security-alert log (SECURITY-T5: HMAC fingerprint
 * seen from a new egress IP inside a short window — a possible signing-secret
 * theft signal, see AtlioSEO_Rate_Limiter::track_ip_change) into the
 * `atlio_seo_security_alerts` option, but until now it had NO admin surface. This
 * class gives the owner three things in one screen:
 *   1. The security-alert log (newest first, with a per-fingerprint IP-change
 *      readout) — previously invisible.
 *   2. A signed-request / replay-protection status table, per endpoint, so the
 *      owner can see exactly which routes Atlio calls and that each one is HMAC
 *      signed, timestamp-bound, and replay-protected.
 *   3. A plain-language "how Atlio authenticates to this site" explainer.
 *
 * All assembly is PURE so both the log read-back and the endpoint table are
 * unit-testable without WordPress.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Security_Center {

	private const PAGE_SLUG = 'atlio-seo-security';

	public static function init(): void {
		// Priority 14 so it sits after Readiness (12) under the Atlio SEO menu.
		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ], 14 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
	}

	public static function register_menu(): void {
		self::$page_hook = add_submenu_page(
			'atlio-seo',
			__( 'Security & Trust', 'searchchamp-seo' ),
			__( 'Security & Trust', 'searchchamp-seo' ),
			'manage_options',
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ]
		);
	}

	/** The hook suffix returned by add_submenu_page(), captured at registration. */
	private static $page_hook = '';

	/**
	 * Enqueue the shared admin stylesheet on THIS page only.
	 *
	 * WHY THIS EXISTS (spec-008 DEF-3). This screen registered no
	 * admin_enqueue_scripts callback at all, so assets/css/admin.css never loaded:
	 * its .atlio-card markup rendered unstyled and its tables got no width
	 * management, which is why it overflowed horizontally at 375px (measured:
	 * clientWidth 375, scrollWidth 406, the "Purpose" column clipped to "Purpo").
	 * Following the house pattern fixes the overflow and the missing card styling
	 * together.
	 *
	 * CORRECTION (spec-009 N1). spec-008 originally recorded here that this was "the
	 * ONLY plugin screen" with no enqueue callback. That was wrong, and the error was
	 * load-bearing: "What SearchChamp Manages" (class-atlio-manages.php) had none
	 * either, and the false claim is part of why nobody looked. DEF-3 was closed as
	 * an instance rather than as a class. The property is now swept repo-wide by
	 * tests/Unit/AdminScreenAssetSweepTest.php.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( '' === self::$page_hook || self::$page_hook !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'atlio-seo-admin',
			ATLIO_SEO_PLUGIN_URL . 'assets/css/admin.css',
			[],
			ATLIO_SEO_VERSION
		);
	}

	// ── Pure read-backs ───────────────────────────────────────────────────────

	/**
	 * Normalise the `atlio_seo_security_alerts` log into a newest-first, capped
	 * view model with a total. Each raw entry is
	 * { at, fingerprint, prev_ip, new_ip, delta_s } (see track_ip_change). Pure.
	 *
	 * @param array $alerts Raw log.
	 * @param int   $limit  Max recent entries to surface (0 = all).
	 * @return array{total:int,recent:array<int,array{at:string,fingerprint:string,prev_ip:string,new_ip:string,delta_s:int}>}
	 */
	public static function build_alerts_readback( array $alerts, int $limit = 20 ): array {
		$clean = [];
		foreach ( $alerts as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$clean[] = [
				'at'          => isset( $entry['at'] ) && is_scalar( $entry['at'] ) ? (string) $entry['at'] : '',
				'fingerprint' => isset( $entry['fingerprint'] ) && is_scalar( $entry['fingerprint'] ) ? (string) $entry['fingerprint'] : '',
				'prev_ip'     => isset( $entry['prev_ip'] ) && is_scalar( $entry['prev_ip'] ) ? (string) $entry['prev_ip'] : '',
				'new_ip'      => isset( $entry['new_ip'] ) && is_scalar( $entry['new_ip'] ) ? (string) $entry['new_ip'] : '',
				'delta_s'     => isset( $entry['delta_s'] ) ? (int) $entry['delta_s'] : 0,
			];
		}

		$recent = array_reverse( $clean ); // newest first (FIFO tail is newest).
		if ( $limit > 0 && count( $recent ) > $limit ) {
			$recent = array_slice( $recent, 0, $limit );
		}

		return [
			'total'  => count( $clean ),
			'recent' => $recent,
		];
	}

	/**
	 * The signed-request / replay-protection status of every endpoint Atlio calls
	 * on this site. Pure, static data (the plugin's own security contract) plus the
	 * live "verifiable" flag, which is true only when a signing secret is stored —
	 * without it every signed push is rejected 401 not_configured.
	 *
	 * @param bool $secret_present Whether the shared signing secret is stored.
	 * @return array{verifiable:bool,endpoints:array<int,array{path:string,method:string,signed:bool,timestamp_required:bool,replay_protected:bool,note:string}>}
	 */
	public static function build_endpoint_status( bool $secret_present ): array {
		$endpoints = [
			[ 'path' => '/atlio/v1/seo-meta',       'method' => 'POST', 'note' => __( 'Apply an approved SEO-meta fix.', 'searchchamp-seo' ) ],
			[ 'path' => '/atlio/v1/lookup-post',    'method' => 'POST', 'note' => __( 'Resolve a URL to a post before a fix.', 'searchchamp-seo' ) ],
			[ 'path' => '/atlio/v1/drafts',         'method' => 'POST', 'note' => __( 'Receive a Content Writer draft to publish.', 'searchchamp-seo' ) ],
			[ 'path' => '/atlio/v1/llms-txt',       'method' => 'POST', 'note' => __( 'Receive a pushed llms.txt.', 'searchchamp-seo' ) ],
			[ 'path' => '/atlio/v1/robots-policy',  'method' => 'POST', 'note' => __( 'Receive a pushed AI-robots policy.', 'searchchamp-seo' ) ],
			[ 'path' => '/atlio/v1/schema',         'method' => 'POST', 'note' => __( 'Receive pushed schema / entity config.', 'searchchamp-seo' ) ],
		];

		$rows = [];
		foreach ( $endpoints as $e ) {
			$rows[] = [
				'path'               => $e['path'],
				'method'             => $e['method'],
				'signed'             => true,
				'timestamp_required' => true,
				'replay_protected'   => true,
				'note'               => $e['note'],
			];
		}

		return [
			'verifiable' => $secret_present,
			'endpoints'  => $rows,
		];
	}

	/**
	 * Plain-language "how Atlio authenticates to this site" explainer as a list of
	 * short paragraphs. Pure so the copy is testable + reusable.
	 *
	 * @return string[]
	 */
	public static function auth_explainer(): array {
		return [
			__( 'When you connect, SearchChamp issues this site a private signing secret. It is stored here in WordPress and is never sent back to SearchChamp.', 'searchchamp-seo' ),
			__( 'Every request SearchChamp makes to this site is signed with that secret using HMAC-SHA256 over the exact request body plus a timestamp.', 'searchchamp-seo' ),
			__( 'This plugin re-computes the signature and rejects anything that does not match, is older than five minutes, or has already been seen — so a stolen or replayed request cannot change your site.', 'searchchamp-seo' ),
			__( 'If the same signing key is ever seen from a new network location within seconds, the plugin logs a security alert here so you can rotate the secret by reconnecting.', 'searchchamp-seo' ),
			__( 'Nothing SearchChamp applies is locked in: every change is plain WordPress data you own, and you can undo any of it at any time from Fix History — even after you disconnect.', 'searchchamp-seo' ),
		];
	}

	// ── WordPress boundary ────────────────────────────────────────────────────

	/**
	 * Collect the full security view model from options. WordPress boundary; all
	 * assembly is delegated to the pure builders above.
	 *
	 * @return array{alerts:array,endpoints:array,explainer:array,secret_present:bool,connected:bool}
	 */
	public static function collect(): array {
		$alerts = get_option( 'atlio_seo_security_alerts', [] );
		$alerts = is_array( $alerts ) ? $alerts : [];

		$secret_present = '' !== (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		$connected      = '' !== (string) get_option( 'atlio_seo_api_key', '' );

		return [
			'alerts'         => self::build_alerts_readback( $alerts ),
			'endpoints'      => self::build_endpoint_status( $secret_present ),
			'explainer'      => self::auth_explainer(),
			'secret_present' => $secret_present,
			'connected'      => $connected,
		];
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$view      = self::collect();
		$alerts    = $view['alerts'];
		$endpoints = $view['endpoints'];
		?>
		<div class="wrap atlio-seo-admin atlio-security">
			<h1 class="atlio-seo-title"><?php esc_html_e( 'Security & Trust', 'searchchamp-seo' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Exactly how SearchChamp authenticates to this site, which endpoints it uses, and any anomalies detected. Everything SearchChamp applies is plain WordPress data you own — and you can undo it anytime.', 'searchchamp-seo' ); ?>
			</p>

			<!-- How SearchChamp authenticates -->
			<div class="atlio-card" data-testid="atlio-security-explainer">
				<div class="atlio-card__header">
					<h2 class="atlio-card__title"><?php esc_html_e( 'How SearchChamp authenticates to this site', 'searchchamp-seo' ); ?></h2>
				</div>
				<?php foreach ( $view['explainer'] as $para ) : ?>
					<p class="description"><?php echo esc_html( $para ); ?></p>
				<?php endforeach; ?>
			</div>

			<!-- Signed-request status per endpoint -->
			<div class="atlio-card" data-testid="atlio-security-endpoints">
				<div class="atlio-card__header">
					<h2 class="atlio-card__title"><?php esc_html_e( 'Signed request status', 'searchchamp-seo' ); ?></h2>
				</div>
				<?php if ( ! $endpoints['verifiable'] ) : ?>
					<div class="notice notice-warning inline" data-testid="atlio-security-unverifiable">
						<p><?php esc_html_e( 'No signing secret is stored, so signed pushes will be rejected. Reconnect this site to reissue it.', 'searchchamp-seo' ); ?></p>
					</div>
				<?php endif; ?>
				<div class="atlio-table-scroll">
				<table class="widefat striped" data-testid="atlio-security-endpoint-table">
					<thead><tr>
						<th><?php esc_html_e( 'Endpoint', 'searchchamp-seo' ); ?></th>
						<th><?php esc_html_e( 'Signed', 'searchchamp-seo' ); ?></th>
						<th><?php esc_html_e( 'Timestamp', 'searchchamp-seo' ); ?></th>
						<th><?php esc_html_e( 'Replay-protected', 'searchchamp-seo' ); ?></th>
						<th><?php esc_html_e( 'Purpose', 'searchchamp-seo' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $endpoints['endpoints'] as $row ) : ?>
							<tr>
								<td><code><?php echo esc_html( $row['method'] . ' ' . $row['path'] ); ?></code></td>
								<td><?php echo $row['signed'] ? esc_html__( 'Yes', 'searchchamp-seo' ) : esc_html__( 'No', 'searchchamp-seo' ); ?></td>
								<td><?php echo $row['timestamp_required'] ? esc_html__( 'Required', 'searchchamp-seo' ) : esc_html__( 'Optional', 'searchchamp-seo' ); ?></td>
								<td><?php echo $row['replay_protected'] ? esc_html__( 'Yes', 'searchchamp-seo' ) : esc_html__( 'No', 'searchchamp-seo' ); ?></td>
								<td><?php echo esc_html( $row['note'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			</div>

			<!-- Security alert log -->
			<div class="atlio-card" data-testid="atlio-security-alerts">
				<div class="atlio-card__header">
					<h2 class="atlio-card__title"><?php esc_html_e( 'Security alerts', 'searchchamp-seo' ); ?></h2>
				</div>
				<?php if ( 0 === $alerts['total'] ) : ?>
					<p class="description" data-testid="atlio-security-alerts-empty"><?php esc_html_e( 'No security anomalies have been detected. If the same signing key is ever seen from a new network location within seconds, it will be logged here.', 'searchchamp-seo' ); ?></p>
				<?php else : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %d: number of alerts */
							esc_html( _n( '%d anomaly detected. Review the source IPs below and reconnect to rotate the signing secret if you do not recognise them.', '%d anomalies detected. Review the source IPs below and reconnect to rotate the signing secret if you do not recognise them.', $alerts['total'], 'searchchamp-seo' ) ),
							(int) $alerts['total']
						);
						?>
					</p>
					<div class="atlio-table-scroll">
					<table class="widefat striped" data-testid="atlio-security-alert-table">
						<thead><tr>
							<th><?php esc_html_e( 'When', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Key fingerprint', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Previous IP', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'New IP', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Within', 'searchchamp-seo' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $alerts['recent'] as $a ) : ?>
								<tr>
									<td><?php echo esc_html( $a['at'] ); ?></td>
									<td><code><?php echo esc_html( $a['fingerprint'] ); ?></code></td>
									<td><?php echo esc_html( $a['prev_ip'] ); ?></td>
									<td><?php echo esc_html( $a['new_ip'] ); ?></td>
									<td><?php echo esc_html( (string) $a['delta_s'] . 's' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
