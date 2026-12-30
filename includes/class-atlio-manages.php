<?php
/**
 * "What Atlio manages here" — one consolidated read-back of everything the Atlio
 * SaaS does to this WordPress site (chunk 12).
 *
 * A single, honest inventory that answers "what has Atlio actually changed?" by
 * REUSING the read-back assemblers the plugin already ships:
 *   - Active AI-robots policy + entity links (sameAs / Wikidata)  → ch11 Readiness
 *   - Current llms.txt + last push                                → ch11 Readiness
 *   - IndexNow submission log                                     → ch11 Readiness
 *   - Markdown-twin + AI-crawler tracking status                  → ch11 Readiness
 *   - Security-anomaly alerts                                     → ch12 Security Center
 *   - Per-fix value_applied history                               → ch08 Fix History
 *
 * Nothing here re-computes state — it collates the existing read-backs into one
 * screen, plus the reassurance that all of it is plain WordPress data the owner
 * keeps forever and can undo anytime. The manifest assembly is PURE so it is
 * unit-testable without WordPress.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Atlio_Manages {

	private const PAGE_SLUG = 'atlio-seo-manages';

	/** Max recent fixes surfaced in the value_applied history block. */
	private const FIX_LIMIT = 25;

	public static function init(): void {
		// Priority 13 — between Readiness (12) and the Security Center (14).
		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ], 13 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
	}

	public static function register_menu(): void {
		self::$page_hook = add_submenu_page(
			'atlio-seo',
			__( 'What SearchChamp Manages', 'searchchamp-seo' ),
			__( 'What SearchChamp Manages', 'searchchamp-seo' ),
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
	 * WHY THIS EXISTS (spec-009 N1). spec-008 DEF-3 fixed this on the Security
	 * Center and declared it the only affected screen. It was not: this screen also
	 * registered no admin_enqueue_scripts callback — not here and not in the loader
	 * (class-atlio-seo.php, which is where Fix History's and SERP Preview's
	 * registrations live). So assets/css/admin.css never loaded here either, and the
	 * consequences were the same two: .atlio-card rendered unstyled (computed
	 * border-radius 0px, transparent background, against 8px on Security & Trust),
	 * and the fix-history table below got no width management, overflowing the page
	 * at 375px (measured: clientWidth 375, scrollWidth 439, from a 430px-wide
	 * TABLE.widefat.striped).
	 *
	 * Both verification sweeps missed it because that table only renders when
	 * $fixes['total'] > 0 and the test site had no fix rows. The lesson is recorded
	 * as a repo-wide sweep in tests/Unit/AdminScreenAssetSweepTest.php: the reason
	 * DEF-3 did not generalise is that its pin read one file.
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

	// ── Pure assembly ─────────────────────────────────────────────────────────

	/**
	 * Summarise fix-history rows into a compact, newest-first value_applied list.
	 * Pure — the rows are already newest-first from get_history(). Each item keeps
	 * the page, issue type, applied value, status and time so a user can SEE every
	 * concrete change Atlio made.
	 *
	 * @param array<object|array> $rows  Fix-history rows.
	 * @param int                 $limit Max items (0 = all).
	 * @return array{total:int,items:array<int,array{page_url:string,issue_type:string,value_applied:string,status:string,received_at:string}>}
	 */
	public static function build_fix_summary( array $rows, int $limit = self::FIX_LIMIT ): array {
		$items = [];
		foreach ( $rows as $row ) {
			$r = (object) $row;
			$items[] = [
				'page_url'      => isset( $r->page_url ) ? (string) $r->page_url : '',
				'issue_type'    => isset( $r->issue_type ) ? (string) $r->issue_type : '',
				'value_applied' => isset( $r->value_applied ) ? (string) $r->value_applied : '',
				'status'        => isset( $r->status ) ? (string) $r->status : '',
				'received_at'   => isset( $r->received_at ) ? (string) $r->received_at : '',
			];
		}
		$total = count( $items );
		if ( $limit > 0 && $total > $limit ) {
			$items = array_slice( $items, 0, $limit );
		}
		return [ 'total' => $total, 'items' => $items ];
	}

	/**
	 * Assemble the full "what Atlio manages" manifest from the already-built
	 * read-backs. Pure — a pure collator, so the consolidation is unit-testable and
	 * every source is present exactly once.
	 *
	 * @param array $panel  The ch11 Readiness panel read-back (collect_panel()).
	 * @param array $alerts The ch12 security-alerts read-back (build_alerts_readback()).
	 * @param array $fixes  The fix-history summary (build_fix_summary()).
	 * @return array{robots:array,sameas:array,llms:array,indexnow:array,markdown:array,crawler:array,security:array,fixes:array,owned:bool}
	 */
	public static function build_manifest( array $panel, array $alerts, array $fixes ): array {
		return [
			'robots'   => $panel['robots']   ?? [],
			'sameas'   => $panel['sameas']   ?? [],
			'llms'     => $panel['llms']     ?? [],
			'indexnow' => $panel['indexnow'] ?? [],
			'markdown' => $panel['markdown'] ?? [],
			'crawler'  => $panel['crawler']  ?? [],
			'security' => $alerts,
			'fixes'    => $fixes,
			// Everything Atlio applies is plain WP data the owner keeps forever.
			'owned'    => true,
		];
	}

	// ── WordPress boundary ────────────────────────────────────────────────────

	/**
	 * Collect the manifest from live state. Reuses ch11's Readiness read-backs and
	 * ch12's security read-back; reads the newest fix-history rows for the
	 * value_applied history. WordPress boundary.
	 *
	 * @return array
	 */
	public static function collect(): array {
		// collect_panel( false ) — skip the crawler-beacon fetch (spec-004). This page
		// only needs the LOCAL read-backs, and it previously performed zero network I/O;
		// opting out keeps it that way rather than making a second screen wait on the
		// Atlio API (REV1-14: "settings page no longer blocks ~30s").
		$panel = class_exists( 'AtlioSEO_Readiness' ) ? AtlioSEO_Readiness::collect_panel( false ) : [];

		$raw_alerts = get_option( 'atlio_seo_security_alerts', [] );
		$raw_alerts = is_array( $raw_alerts ) ? $raw_alerts : [];
		$alerts     = class_exists( 'AtlioSEO_Security_Center' )
			? AtlioSEO_Security_Center::build_alerts_readback( $raw_alerts )
			: [ 'total' => 0, 'recent' => [] ];

		$rows  = class_exists( 'AtlioSEO_Fix_History' ) ? AtlioSEO_Fix_History::get_history( 1, self::FIX_LIMIT ) : [];
		$fixes = self::build_fix_summary( is_array( $rows ) ? $rows : [] );

		return self::build_manifest( $panel, $alerts, $fixes );
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$m            = self::collect();
		$fixes        = $m['fixes'];
		$security     = $m['security'];
		$fix_hist_url = admin_url( 'admin.php?page=atlio-seo-fix-history' );
		$readiness    = admin_url( 'admin.php?page=atlio-seo-readiness' );
		?>
		<div class="wrap atlio-seo-admin atlio-manages">
			<h1 class="atlio-seo-title"><?php esc_html_e( 'What SearchChamp Manages Here', 'searchchamp-seo' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Everything the SearchChamp platform does to this site, in one place. All of it is plain WordPress data you own forever — you can undo any change at any time, even after you disconnect.', 'searchchamp-seo' ); ?>
			</p>

			<!-- AI-robots policy + entity links -->
			<div class="atlio-card" data-testid="atlio-manages-robots">
				<div class="atlio-card__header"><h2 class="atlio-card__title"><?php esc_html_e( 'AI-robots policy & entity links', 'searchchamp-seo' ); ?></h2></div>
				<?php if ( ! empty( $m['robots']['block_text'] ) ) : ?>
					<pre class="atlio-code-block" data-testid="atlio-manages-robots-block"><?php echo esc_html( (string) $m['robots']['block_text'] ); ?></pre>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'No AI-robots policy is active.', 'searchchamp-seo' ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $m['sameas']['configured'] ) ) : ?>
					<ul class="atlio-list" data-testid="atlio-manages-sameas">
						<?php foreach ( (array) ( $m['sameas']['same_as'] ?? [] ) as $u ) : ?>
							<li><?php echo esc_html( (string) $u ); ?></li>
						<?php endforeach; ?>
						<?php if ( ! empty( $m['sameas']['wikidata_url'] ) ) : ?>
							<li><?php echo esc_html( (string) $m['sameas']['wikidata_url'] ); ?></li>
						<?php endif; ?>
					</ul>
				<?php endif; ?>
			</div>

			<!-- llms.txt -->
			<div class="atlio-card" data-testid="atlio-manages-llms">
				<div class="atlio-card__header"><h2 class="atlio-card__title"><?php esc_html_e( 'llms.txt', 'searchchamp-seo' ); ?></h2></div>
				<p class="description">
					<?php if ( ! empty( $m['llms']['has_file'] ) ) : ?>
						<?php
						printf(
							/* translators: 1: bytes, 2: last push time */
							esc_html__( 'Served: %1$d bytes, last updated %2$s.', 'searchchamp-seo' ),
							(int) ( $m['llms']['bytes'] ?? 0 ),
							esc_html( '' !== (string) ( $m['llms']['last_push_at'] ?? '' ) ? (string) $m['llms']['last_push_at'] : __( 'unknown', 'searchchamp-seo' ) )
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'No llms.txt is currently served.', 'searchchamp-seo' ); ?>
					<?php endif; ?>
				</p>
			</div>

			<!-- IndexNow log -->
			<div class="atlio-card" data-testid="atlio-manages-indexnow">
				<div class="atlio-card__header"><h2 class="atlio-card__title"><?php esc_html_e( 'IndexNow submissions', 'searchchamp-seo' ); ?></h2></div>
				<p class="description">
					<?php
					$counts = $m['indexnow']['counts'] ?? [ 'success' => 0, 'retrying' => 0, 'failed' => 0 ];
					printf(
						/* translators: 1: success, 2: retrying, 3: failed */
						esc_html__( '%1$d succeeded, %2$d retrying, %3$d failed.', 'searchchamp-seo' ),
						(int) ( $counts['success'] ?? 0 ),
						(int) ( $counts['retrying'] ?? 0 ),
						(int) ( $counts['failed'] ?? 0 )
					);
					?>
				</p>
			</div>

			<!-- Markdown twins + crawler tracking -->
			<div class="atlio-card" data-testid="atlio-manages-geo">
				<div class="atlio-card__header"><h2 class="atlio-card__title"><?php esc_html_e( 'Markdown twins & AI-crawler tracking', 'searchchamp-seo' ); ?></h2></div>
				<p class="description">
					<?php
					printf(
						/* translators: 1: markdown status, 2: crawler status */
						esc_html__( 'Markdown twins: %1$s. AI-crawler tracking: %2$s.', 'searchchamp-seo' ),
						esc_html( (string) ( $m['markdown']['status'] ?? 'off' ) ),
						esc_html( (string) ( $m['crawler']['status'] ?? 'off' ) )
					);
					?>
					<a href="<?php echo esc_url( $readiness ); ?>" data-testid="atlio-manages-readiness-link"><?php esc_html_e( 'Manage in AI Search Readiness', 'searchchamp-seo' ); ?></a>
				</p>
			</div>

			<!-- Security anomalies -->
			<div class="atlio-card" data-testid="atlio-manages-security">
				<div class="atlio-card__header"><h2 class="atlio-card__title"><?php esc_html_e( 'Security anomalies', 'searchchamp-seo' ); ?></h2></div>
				<p class="description">
					<?php
					// The count is hoisted into a local ON PURPOSE (spec-008 DEF-1).
					// `wp i18n make-pot` SILENTLY DROPS an _n() call whose count
					// argument contains a null-coalescing operator: with
					// `(int) ( $security['total'] ?? 0 )` inline, neither msgid was
					// ever extracted, so this string pair was untranslatable in every
					// locale — with no error, and with the .pot otherwise correct.
					// (The identical pair in class-security-center.php, whose count
					// argument has no `??`, extracts fine.) Rendered output is
					// unchanged. PotFreshnessTest now fails if a `??` count argument
					// reappears anywhere.
					$anomaly_count = (int) ( $security['total'] ?? 0 );
					printf(
						/* translators: %d: alert count */
						esc_html( _n( '%d anomaly detected.', '%d anomalies detected.', $anomaly_count, 'searchchamp-seo' ) ),
						// The cast is repeated here ON PURPOSE. WordPress.Security.EscapeOutput
						// reasons syntactically: a bare `$anomaly_count` is an unescaped output
						// argument and is a hard ERROR in the official Plugin Check, even though
						// the variable is provably an int one line above. An explicit (int) is
						// what the sniff accepts as neutralising — same form the sibling call in
						// class-security-center.php uses.
						(int) $anomaly_count
					);
					?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=atlio-seo-security' ) ); ?>" data-testid="atlio-manages-security-link"><?php esc_html_e( 'Open Security & Trust', 'searchchamp-seo' ); ?></a>
				</p>
			</div>

			<!-- Per-fix value_applied history -->
			<div class="atlio-card" data-testid="atlio-manages-fixes">
				<div class="atlio-card__header"><h2 class="atlio-card__title"><?php esc_html_e( 'Applied fixes', 'searchchamp-seo' ); ?></h2></div>
				<?php if ( 0 === $fixes['total'] ) : ?>
					<p class="description"><?php esc_html_e( 'SearchChamp has not applied any fixes to this site yet.', 'searchchamp-seo' ); ?></p>
				<?php else : ?>
					<div class="atlio-table-scroll">
					<table class="widefat striped" data-testid="atlio-manages-fix-table">
						<thead><tr>
							<th><?php esc_html_e( 'Page', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Change', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Value applied', 'searchchamp-seo' ); ?></th>
							<th><?php esc_html_e( 'Status', 'searchchamp-seo' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $fixes['items'] as $item ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( $item['page_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $item['page_url'] ); ?></a></td>
									<td><?php echo esc_html( $item['issue_type'] ); ?></td>
									<td><?php echo esc_html( mb_strlen( $item['value_applied'] ) > 80 ? rtrim( mb_substr( $item['value_applied'], 0, 80 ) ) . '…' : $item['value_applied'] ); ?></td>
									<td><?php echo esc_html( $item['status'] ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
					<p class="description">
						<a href="<?php echo esc_url( $fix_hist_url ); ?>" data-testid="atlio-manages-fixhistory-link"><?php esc_html_e( 'See full Fix History and undo any change', 'searchchamp-seo' ); ?></a>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
