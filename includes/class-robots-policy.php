<?php
/**
 * Atlio-managed AI-access robots.txt writer (spec-105 US2, FR-007).
 *
 * Writes an AI-crawler allow/deny block into WordPress's VIRTUAL robots.txt
 * via the core `robots_txt` filter, wrapped in `# BEGIN Atlio AI` /
 * `# END Atlio AI` sentinels so a future re-render can find and replace
 * exactly its own block without disturbing anything else.
 *
 * Composes, never clobbers: the callback APPENDS to whatever `$output` a host
 * SEO plugin (Yoast, Rank Math — both also hook `robots_txt`) already
 * produced, rather than replacing it. Priority is left at WordPress's
 * default (10); a host plugin's own priority ordering is untouched.
 *
 * Physical-file bypass (Edge Cases — "physical robots.txt present"): when a
 * REAL robots.txt file exists at the webroot, Apache/Nginx serves it
 * directly and the request never reaches PHP at all — the `robots_txt`
 * filter above simply never fires for that site. has_physical_robots_file()
 * lets the admin settings screen detect and report this INERT state
 * independently (from an admin-page request, not a live /robots.txt
 * request, since PHP can never observe the live request in the first
 * place) — the UI must say "inert", never imply the filter succeeded.
 *
 * Policy source: "driven by policy pushed from SaaS" (FR-007) — directives
 * are pushed via the signed AtlioSEO_Robots_Policy_Receiver endpoint (mirrors
 * class-schema-receiver.php's HMAC pattern) and persisted to a single
 * wp_option. No policy pushed yet -> get_policy() returns [] -> the filter
 * is a clean no-op (never invents a default policy on the plugin's own
 * authority).
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Robots_Policy {

	/**
	 * wp_option key holding the pushed policy: array<int, array{token:string, directive:string}>.
	 */
	const POLICY_OPTION = 'atlio_seo_ai_robots_policy';

	/**
	 * wp_option key holding the LOCALLY-set policy (spec-004 / WP-03).
	 *
	 * Kept in a SEPARATE option from the pushed one on purpose. The two are never
	 * merged: a pushed policy always wins outright (effective_policy()), so a later
	 * push can never silently inherit a local edit, and a local edit is never lost
	 * when Atlio stops managing the site.
	 */
	const LOCAL_POLICY_OPTION = 'atlio_seo_ai_robots_policy_local';

	/**
	 * The three per-engine states the toggle UI can express. `unset` means "say
	 * nothing about this engine" — the absence of a directive, not a directive.
	 */
	const ENGINE_STATES = [ 'allow', 'disallow', 'unset' ];

	/**
	 * The only two directive values a pushed entry may specify. Anything else
	 * is dropped by render_directives() — never rendered as a raw pass-through
	 * string (header-injection guard).
	 */
	const VALID_DIRECTIVES = [ 'allow', 'disallow' ];

	/**
	 * Register WP hooks. Called once from the plugin bootstrap.
	 */
	public static function init(): void {
		add_filter( 'robots_txt', [ __CLASS__, 'append_ai_policy' ], 10, 2 );
	}

	/**
	 * The persisted AI-access policy, or [] if none has been pushed yet.
	 *
	 * @return array<int, array{token:string, directive:string}>
	 */
	public static function get_policy(): array {
		$policy = get_option( self::POLICY_OPTION, [] );
		return is_array( $policy ) ? $policy : [];
	}

	/**
	 * Persist a pushed policy verbatim (the receiver is responsible for
	 * sanitising each entry before calling this).
	 *
	 * @param array<int, array{token:string, directive:string}> $directives
	 * @return void
	 */
	public static function update_policy( array $directives ): void {
		update_option( self::POLICY_OPTION, $directives, false );
	}

	// ---------------------------------------------------------------------
	// Local policy layer + the "Atlio manages this" lock (spec-004 / WP-03)
	// ---------------------------------------------------------------------

	/**
	 * Whether Atlio manages this site's AI-robots policy.
	 *
	 * DERIVED from the presence of a pushed policy — never a stored boolean, so it
	 * cannot drift out of sync with what is actually rendered.
	 *
	 * KNOWN LIMITATION (documented, not papered over): an Atlio push of an EMPTY
	 * directive list persists `[]`, which is indistinguishable from "never pushed"
	 * under the current wire contract — the receiver stores exactly what it is given
	 * and the push carries no `managed` flag. `specs/105-geo-pending-gaps`' contract
	 * specifies such a flag; the shipped pusher does not send it. Filed as deferred
	 * cross-repo work in specs/004-geo-stack-wiring/spec.md §9. Local edits are never
	 * lost either way, because the local layer is a separate option.
	 *
	 * @return bool
	 */
	public static function is_atlio_managed(): bool {
		return [] !== self::get_policy();
	}

	/**
	 * The locally-set policy, or [] when none.
	 *
	 * @return array<int, array{token:string, directive:string}>
	 */
	public static function get_local_policy(): array {
		$policy = get_option( self::LOCAL_POLICY_OPTION, [] );
		return is_array( $policy ) ? $policy : [];
	}

	/**
	 * Persist a locally-set policy. Stores a sanitised ARRAY (never raw JSON text —
	 * update_option() does not unslash, but a JSON string round-trip is the exact
	 * shape that bit spec-003 through update_metadata()'s wp_unslash()).
	 *
	 * @param array<int, array{token:string, directive:string}> $directives Sanitised entries.
	 * @return void
	 */
	public static function update_local_policy( array $directives ): void {
		update_option( self::LOCAL_POLICY_OPTION, $directives, false );
	}

	/**
	 * The policy that actually renders: the pushed one when Atlio manages the site,
	 * otherwise the local one. The two are NEVER merged.
	 *
	 * This is the single authority — the `robots_txt` filter, the readiness read-back
	 * and the self-test's expected-token list all read it, so they cannot disagree
	 * about what is in force.
	 *
	 * @return array<int, array{token:string, directive:string}>
	 */
	public static function effective_policy(): array {
		$pushed = self::get_policy();
		return [] !== $pushed ? $pushed : self::get_local_policy();
	}

	/**
	 * Resolve a flat token policy into a per-ENGINE state for the toggle UI. Pure.
	 *
	 * An engine is `allow`/`disallow` only when EVERY token it owns agrees; a partial
	 * or conflicting policy resolves to `mixed` and is surfaced as such rather than
	 * being silently flattened to one side (flattening would misreport what
	 * robots.txt actually says). An engine with no directive at all is `unset`.
	 *
	 * @param array<int, array{token?:mixed, directive?:mixed}> $policy The policy in force.
	 * @return array<string, string> Engine key => allow|disallow|mixed|unset.
	 */
	public static function effective_state( array $policy ): array {
		$by_token = [];
		foreach ( $policy as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$token     = isset( $entry['token'] ) && is_scalar( $entry['token'] ) ? strtolower( trim( (string) $entry['token'] ) ) : '';
			$directive = isset( $entry['directive'] ) && is_scalar( $entry['directive'] ) ? (string) $entry['directive'] : '';
			if ( '' === $token || ! in_array( $directive, self::VALID_DIRECTIVES, true ) ) {
				continue;
			}
			$by_token[ $token ] = $directive;
		}

		$out = [];
		foreach ( AtlioSEO_AI_Engines::engines() as $engine ) {
			$tokens = AtlioSEO_AI_Engines::tokens_for( $engine );
			if ( empty( $tokens ) ) {
				// No crawler token exists for this engine, so no directive can apply.
				$out[ $engine ] = 'unset';
				continue;
			}

			$states = [];
			foreach ( $tokens as $token ) {
				$key      = strtolower( $token );
				$states[] = $by_token[ $key ] ?? 'unset';
			}
			$unique = array_values( array_unique( $states ) );

			if ( 1 === count( $unique ) ) {
				$out[ $engine ] = $unique[0];
				continue;
			}
			$out[ $engine ] = 'mixed';
		}

		return $out;
	}

	/**
	 * The inverse of effective_state(): expand a per-engine choice into one policy
	 * entry per mapped token. Pure.
	 *
	 * `unset` (and any unrecognised value, and any engine with no tokens) contributes
	 * nothing — the absence of a directive, so robots.txt stays silent about it.
	 *
	 * @param array<string, mixed> $state Engine key => allow|disallow|unset.
	 * @return array<int, array{token:string, directive:string}>
	 */
	public static function policy_from_engine_state( array $state ): array {
		$out = [];
		foreach ( AtlioSEO_AI_Engines::engines() as $engine ) {
			$choice = isset( $state[ $engine ] ) && is_scalar( $state[ $engine ] ) ? (string) $state[ $engine ] : 'unset';
			if ( ! in_array( $choice, self::VALID_DIRECTIVES, true ) ) {
				continue;
			}
			foreach ( AtlioSEO_AI_Engines::tokens_for( $engine ) as $token ) {
				$out[] = [
					'token'     => $token,
					'directive' => $choice,
				];
			}
		}
		return $out;
	}

	/**
	 * Build the sentinel-wrapped AI-access block from a policy array.
	 *
	 * Pure (no WP option reads) — directly unit-testable. Each entry needs a
	 * non-empty `token` and a `directive` in VALID_DIRECTIVES; anything else
	 * is silently dropped (never a fatal, never a raw pass-through of
	 * attacker-controlled data into the file — a token containing a literal
	 * newline could otherwise inject arbitrary extra robots.txt directives).
	 * An empty (or entirely-invalid) policy renders to '' — never an empty
	 * sentinel pair.
	 *
	 * ── Markdown-twin allowance (spec-004 / WP-03, FR-011) ────────────────────────
	 * When `$twin` says twins are enabled, each ALLOWED token additionally gets an
	 * explicit `Allow: /{prefix}/` so an AI crawler is told it may fetch the
	 * machine-readable mirrors, and one global `Sitemap:` line is appended AFTER all
	 * user-agent groups (`Sitemap` is a global directive; inside a group it confuses
	 * "last matching group wins" parsers — including the platform's own
	 * services/api/src/handlers/_lib/robots-ai-matrix.ts).
	 *
	 * A twin `Allow:` is NEVER added to a `disallow` entry (FR-011a): that same
	 * platform grader treats `Allow: /` or `/*` as overriding a root `Disallow`, so
	 * adding an allow line under a blocked token would silently flip that bot's graded
	 * policy from disallow to allow. That is a real consumer, not a hypothetical.
	 *
	 * With `$twin` omitted the output is BYTE-IDENTICAL to the pre-0.8.0 rendering, so
	 * every existing consumer and test is unaffected.
	 *
	 * @param array<int, array{token?:mixed, directive?:mixed}> $policy Policy entries.
	 * @param array{enabled?:mixed, prefix?:mixed, sitemap_url?:mixed}  $twin   Twin config.
	 * @return string
	 */
	public static function render_directives( array $policy, array $twin = [] ): string {
		$twin_prefix  = self::safe_twin_prefix( $twin );
		$twin_sitemap = ( '' !== $twin_prefix ) ? self::safe_sitemap_url( $twin ) : '';

		$lines = [];
		foreach ( $policy as $entry ) {
			$token     = isset( $entry['token'] ) && is_string( $entry['token'] ) ? $entry['token'] : '';
			$directive = isset( $entry['directive'] ) && is_string( $entry['directive'] ) ? $entry['directive'] : '';

			// Reject a token containing control characters (newline injection
			// guard) or an unrecognised directive BEFORE emitting anything.
			if ( '' === $token || false !== strpbrk( $token, "\r\n\0" ) ) {
				continue;
			}
			if ( ! in_array( $directive, self::VALID_DIRECTIVES, true ) ) {
				continue;
			}

			$lines[] = 'User-agent: ' . $token;
			$lines[] = ( 'allow' === $directive ? 'Allow: /' : 'Disallow: /' );

			// FR-011 / FR-011a — allowed tokens only, never a disallowed one.
			if ( 'allow' === $directive && '' !== $twin_prefix ) {
				$lines[] = 'Allow: /' . $twin_prefix . '/';
			}
		}

		if ( empty( $lines ) ) {
			return '';
		}

		// Global directive: after every group, never inside one.
		if ( '' !== $twin_sitemap ) {
			$lines[] = '';
			$lines[] = 'Sitemap: ' . $twin_sitemap;
		}

		return "# BEGIN Atlio AI\n" . implode( "\n", $lines ) . "\n# END Atlio AI\n";
	}

	/**
	 * Validate the twin route prefix for inclusion in robots.txt, or '' to emit
	 * nothing. Pure.
	 *
	 * Defence in depth: the caller already passes a sanitize_title()'d prefix, but
	 * this re-validates rather than trusting it — an `Allow:` line is written into a
	 * public file, so a traversal segment, an encoded dot, whitespace or a newline
	 * must produce NO line at all rather than a mangled one. Returns '' unless the
	 * prefix is exactly `[a-z0-9-]+` (the full character set sanitize_title() can
	 * yield for an ASCII slug) and twins are actually enabled — we never advertise a
	 * route that 404s.
	 *
	 * @param array{enabled?:mixed, prefix?:mixed} $twin Twin config.
	 * @return string A safe prefix, or ''.
	 */
	private static function safe_twin_prefix( array $twin ): string {
		if ( empty( $twin['enabled'] ) ) {
			return '';
		}
		$prefix = isset( $twin['prefix'] ) && is_string( $twin['prefix'] ) ? trim( $twin['prefix'], '/' ) : '';
		if ( '' === $prefix || 1 !== preg_match( '/^[a-z0-9-]+$/', $prefix ) ) {
			return '';
		}
		return $prefix;
	}

	/**
	 * Validate the twin-sitemap URL for inclusion in robots.txt, or '' to emit
	 * nothing. Pure.
	 *
	 * Requires an absolute http(s) URL with no control characters and no whitespace.
	 * The only caller derives it from home_url(), so it is same-host by construction;
	 * this guard exists so that can never become an injection point if that changes.
	 *
	 * @param array{sitemap_url?:mixed} $twin Twin config.
	 * @return string A safe URL, or ''.
	 */
	private static function safe_sitemap_url( array $twin ): string {
		$url = isset( $twin['sitemap_url'] ) && is_string( $twin['sitemap_url'] ) ? trim( $twin['sitemap_url'] ) : '';
		if ( '' === $url ) {
			return '';
		}
		if ( 1 !== preg_match( '#^https?://[^\s]+$#', $url ) ) {
			return '';
		}
		if ( false !== strpbrk( $url, "\r\n\0\t" ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * The `robots_txt` filter callback (FR-007).
	 *
	 * APPENDS the Atlio block after whatever `$output` already contains — a
	 * host SEO plugin's own `robots_txt` additions are never disturbed. A
	 * no-op when the policy is empty (nothing pushed yet) or when the site
	 * itself is not public (WordPress already blanket-disallows everything;
	 * layering AI-specific directives on a fully-private site is meaningless).
	 *
	 * @param string $output The robots.txt body built so far.
	 * @param bool   $public Whether Settings > Reading allows search engines.
	 * @return string
	 */
	public static function append_ai_policy( string $output, bool $public ): string {
		if ( ! $public ) {
			return $output;
		}

		// effective_policy() (not get_policy()) so a locally-set policy renders when
		// Atlio manages nothing — one authority shared with the read-back + self-test.
		$block = self::render_directives( self::effective_policy(), self::twin_config() );
		if ( '' === $block ) {
			return $output;
		}

		$separator = ( '' !== $output && "\n" !== substr( $output, -1 ) ) ? "\n" : '';
		return $output . $separator . $block;
	}

	/**
	 * The live Markdown-twin config in the shape render_directives() consumes.
	 * WordPress boundary (the renderer itself stays pure).
	 *
	 * Returns [] — i.e. "emit nothing about twins" — when the twin engine is absent or
	 * switched off, so robots.txt never advertises a route that would 404.
	 *
	 * @return array{enabled?:bool, prefix?:string, sitemap_url?:string}
	 */
	public static function twin_config(): array {
		if ( ! class_exists( 'AtlioSEO_Markdown_Twin' ) || ! AtlioSEO_Markdown_Twin::is_enabled() ) {
			return [];
		}
		$prefix = AtlioSEO_Markdown_Twin::route_prefix();
		return [
			'enabled'     => true,
			'prefix'      => $prefix,
			'sitemap_url' => home_url( '/' . $prefix . '/' . AtlioSEO_Markdown_Twin::SITEMAP_SLUG . '.txt' ),
		];
	}

	/**
	 * Whether a PHYSICAL robots.txt file exists at the webroot (the
	 * `robots_txt` filter is inert when it does — the web server serves the
	 * file directly and PHP never runs for that request).
	 *
	 * @param string|null $abspath Override for testing; defaults to ABSPATH.
	 * @return bool
	 */
	public static function has_physical_robots_file( ?string $abspath = null ): bool {
		$base = $abspath ?? ( defined( 'ABSPATH' ) ? ABSPATH : '' );
		if ( '' === $base ) {
			return false;
		}
		return file_exists( rtrim( $base, '/' ) . '/robots.txt' );
	}
}
