<?php
/**
 * Atlio SEO plugin capability report (spec 002).
 *
 * Tells the platform which fix types THIS build of the plugin can actually
 * execute, so a deploy lane can be gated on the receiver being present rather
 * than on the mere existence of a WordPress connection.
 *
 * ── Honest statement of the current contract gap ──────────────────────────────
 * The platform's `get-publisher-capabilities.ts` declares `link_insert` as
 * supported by the WordPress publisher, but derives that capability PURELY from "a
 * WordPress connection exists" — it reads no plugin version and no
 * plugin-reported capability. So this report has **no consumer today**. It is
 * shipped as the plugin's half of the contract (the plugin is separately
 * versioned and installed on customer sites, so its half must be in the field
 * first); the missing consumer is recorded as a follow-up in
 * `specs/002-wp-link-insert-fix-type/spec.md` §9.2. Nothing in this plugin, and
 * nothing in any Atlio artifact, may claim the platform gates on it.
 *
 * WHY THIS IS AN INBOUND ROUTE, NOT AN ADDITION TO THE HEARTBEAT:
 * `AtlioSEO_Heartbeat::send()` posts `{connection_id, plugin_version}` to a LIVE
 * platform receiver under a different signing scheme (hex HMAC of the raw body,
 * no timestamp, no `sha256=` prefix). Adding fields to a working wire contract for
 * a field with no consumer is pure regression surface. An additive signed inbound
 * route cannot break the heartbeat.
 *
 * @package Atlio_SEO
 * @since 0.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Capabilities {

	/**
	 * Fix types the `/atlio/v1/seo-meta` receiver accepts. Kept in sync with
	 * AtlioSEO_Fix_Receiver::field_limits() by a unit test, not by hope.
	 *
	 * @var string[]
	 */
	const META_FIX_TYPES = [
		'meta_title',
		'meta_description',
		'canonical_url',
		'og_title',
		'og_description',
		'og_image',
	];

	/**
	 * Build the capability report. Pure apart from reading the version constant and
	 * the item cap (which is filterable), so the shape is directly unit-testable.
	 *
	 * @return array{plugin_version:string,capabilities:array<string,mixed>}
	 */
	public static function report(): array {
		$fix_types = self::META_FIX_TYPES;
		$has_links = class_exists( 'AtlioSEO_Link_Inserter' );
		$has_graph = class_exists( 'AtlioSEO_Schema_Graph' );

		// spec-004 / WP-03 — the GEO stack. Declared HERE, not by extending the
		// heartbeat payload: this class's header argues (correctly) that adding fields
		// to a live wire contract for a capability with no consumer yet is pure
		// regression surface, and `geo_stack` has no platform consumer either (filed as
		// deferred cross-repo work in specs/004-geo-stack-wiring/spec.md §9).
		$has_llms   = class_exists( 'AtlioSEO_LlmsTxt_Receiver' );
		$has_twins  = class_exists( 'AtlioSEO_Markdown_Twin' );
		$has_robots = class_exists( 'AtlioSEO_Robots_Policy' );
		$has_beacon = class_exists( 'AtlioSEO_Crawler_Tracker' );
		$has_panel  = class_exists( 'AtlioSEO_Readiness' );

		if ( $has_links ) {
			$fix_types[] = AtlioSEO_Link_Inserter::ISSUE_TYPE;
		}
		if ( $has_graph ) {
			$fix_types[] = AtlioSEO_Schema_Graph::ISSUE_TYPE;
		}

		return [
			'plugin_version' => defined( 'ATLIO_SEO_VERSION' ) ? ATLIO_SEO_VERSION : '',
			'capabilities'   => [
				'fix_types'   => $fix_types,
				'link_insert' => [
					'supported'             => $has_links,
					'batch'                 => $has_links,
					'max_items_per_request' => $has_links ? AtlioSEO_Link_Inserter::max_items() : 0,
					'revert'                => $has_links,
					'batch_revert'          => $has_links,
					'drift_detection'       => $has_links,
				],
				// Pushed JSON-LD `@graph` receiver + renderer (spec-003, contract
				// CQ-10). Reported HERE rather than on the heartbeat: this class's
				// header argues — correctly — that adding fields to a live wire
				// contract for a capability with no consumer yet is pure regression
				// surface, so both capabilities share this one additive signed route.
				// Derived from the class that implements each feature, never a
				// hand-maintained boolean (a unit test pins the set to the real
				// methods and routes).
				'schema_graph' => [
					'supported'             => $has_graph,
					'contract'              => $has_graph ? AtlioSEO_Schema_Graph::CONTRACT : '',
					'receive'               => $has_graph,
					'render'                => $has_graph && method_exists( 'AtlioSEO_Schema_Graph', 'render_block' ),
					'batch'                 => $has_graph && method_exists( 'AtlioSEO_Schema_Graph', 'handle_bulk' ),
					'max_items_per_request' => $has_graph ? AtlioSEO_Schema_Graph::MAX_BULK_ITEMS : 0,
					'dry_run'               => $has_graph,
					'revert'                => $has_graph && method_exists( 'AtlioSEO_Schema_Graph', 'revert' ),
					'host_suppression'      => $has_graph,
				],
				// The wired GEO stack (spec-004 / WP-03). Every sub-key is derived from
				// the class/method that implements it — never a hand-maintained boolean —
				// so a partial build reports the missing primitive instead of lying.
				'geo_stack'    => [
					'supported'      => $has_llms && $has_twins && $has_robots && $has_beacon,
					'llms_txt'       => [
						'receive'        => $has_llms,
						'local_generate' => $has_panel && method_exists( 'AtlioSEO_Readiness', 'generate_llms_txt' ),
						'twin_links'     => $has_panel && method_exists( 'AtlioSEO_Readiness', 'llms_twin_sitemap_url' ),
						// A pushed body is served byte-verbatim (FR-002a) so the
						// platform's post-publish fingerprint check can pass.
						'verbatim_write' => $has_llms,
						'filenames'      => [ 'llms.txt' ],
					],
					'markdown_twins' => [
						'serve'          => $has_twins,
						'sitemap'        => $has_twins,
						'discovery_link' => $has_twins && method_exists( 'AtlioSEO_Markdown_Twin', 'output_discovery_link' ),
						'coverage'       => $has_panel && method_exists( 'AtlioSEO_Readiness', 'twin_coverage' ),
						'prefix'         => $has_twins ? AtlioSEO_Markdown_Twin::route_prefix() : '',
						'enabled'        => $has_twins && AtlioSEO_Markdown_Twin::is_enabled(),
					],
					'robots_policy'  => [
						'receive'        => class_exists( 'AtlioSEO_Robots_Policy_Receiver' ),
						'render'         => $has_robots,
						'local_override' => $has_robots && method_exists( 'AtlioSEO_Robots_Policy', 'update_local_policy' ),
						'atlio_managed'  => $has_robots && AtlioSEO_Robots_Policy::is_atlio_managed(),
						'twin_allow'     => $has_robots && method_exists( 'AtlioSEO_Robots_Policy', 'twin_config' ),
						'per_engine'     => class_exists( 'AtlioSEO_AI_Engines' ),
					],
					'crawler_beacon' => [
						'report'     => $has_beacon,
						'self_test'  => $has_beacon && method_exists( 'AtlioSEO_Crawler_Tracker', 'is_self_test' ),
						// The allow-list THIS build reports, so the platform can see
						// exactly which crawlers a given install is able to observe.
						'bot_tokens' => $has_beacon ? AtlioSEO_Crawler_Tracker::BOT_TOKENS : [],
					],
					'readiness'      => [
						'panel'     => $has_panel,
						'score'     => $has_panel && method_exists( 'AtlioSEO_Readiness', 'score' ),
						'self_test' => $has_panel && method_exists( 'AtlioSEO_Readiness', 'run_self_test' ),
					],
				],
			],
		];
	}
}
