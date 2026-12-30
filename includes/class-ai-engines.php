<?php
/**
 * AI engine ↔ crawler-token grouping (spec-004 / WP-03).
 *
 * The AI-robots policy is expressed on the wire as a flat list of bot user-agent
 * TOKENS (`{token, directive}` — see class-robots-policy.php), but a site owner
 * thinks in ENGINES ("let ChatGPT in, keep Claude out"). This class is the single
 * place that grouping is declared, and it is used by three consumers so they can
 * never disagree: the per-engine toggle UI, the effective-state read-back, and the
 * local-policy writer.
 *
 * ── HONEST STATEMENT OF WHAT THIS IS (and is not) ─────────────────────────────
 * This is a PLUGIN-LOCAL PRESENTATION GROUPING. The Atlio platform has **no**
 * bot→engine mapping table: `bot_registry` carries a free-text `vendor` column,
 * `engine_registry` carries engine tokens, and there is no foreign key, junction
 * table, or code-level map between the two (verified read-only, 2026-07-26). So
 * unlike AtlioSEO_Crawler_Tracker::BOT_TOKENS — which genuinely mirrors
 * `bot_registry` — nothing here may be described as mirroring a server source of
 * truth. If the platform ever ships a real mapping, THAT becomes authoritative and
 * this grouping should be replaced by it, not merged with it.
 *
 * Two invariants, both pinned by tests in tests/Unit/AiEnginesTest.php:
 *   1. Every token named here is matched by AtlioSEO_Crawler_Tracker::bot_pattern(),
 *      so the UI can never offer a toggle for a bot this plugin cannot even see.
 *   2. An AI tool that is also on the AI Visibility page has the same name there.
 *      The two lists differ on purpose: this one is about crawlers, that page
 *      shows the AI tools SearchChamp asks, as the API lists them.
 *
 * An engine with no crawler token (Grok ships no documented crawler UA) is declared
 * with an empty token list on purpose: it renders as an explicit "no crawler token"
 * row with NO control, rather than a toggle that could never take effect.
 *
 * @package Atlio_SEO
 * @since 0.8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Engine → crawler-token grouping. Pure; no WordPress dependency.
 */
class AtlioSEO_AI_Engines {

	/**
	 * Engine key => the crawler UA tokens that engine's vendor operates.
	 *
	 * Keys are the engine keys of the platform.
	 * Tokens are drawn from AtlioSEO_Crawler_Tracker::BOT_TOKENS (invariant 1).
	 *
	 * `grok` is intentionally empty — xAI publishes no crawler user-agent, so there
	 * is nothing a robots.txt directive could name.
	 *
	 * @var array<string, string[]>
	 */
	const MAP = [
		'chatgpt'    => [ 'GPTBot', 'OAI-SearchBot', 'ChatGPT-User' ],
		'perplexity' => [ 'PerplexityBot', 'Perplexity-User' ],
		'claude'     => [ 'ClaudeBot', 'Claude-SearchBot', 'Claude-User', 'Claude-Web', 'anthropic-ai' ],
		'gemini'     => [ 'Google-Extended' ],
		'grok'       => [],
	];

	/**
	 * Human-readable labels, the same as on the AI Visibility page, so the two
	 * surfaces read identically.
	 *
	 * @var array<string, string>
	 */
	const LABELS = [
		'chatgpt'    => 'ChatGPT',
		'perplexity' => 'Perplexity',
		'claude'     => 'Claude',
		'gemini'     => 'Gemini',
		'grok'       => 'Grok',
	];

	/**
	 * Crawler tokens this plugin reports but which no engine above claims — other AI
	 * crawlers (training corpora, search indexes, assistants) that deserve an honest
	 * "other AI crawlers" row rather than being silently invisible.
	 *
	 * Kept in one place so tests can assert MAP ∪ OTHER covers every token the
	 * tracker matches — adding a bot to the tracker without classifying it fails the
	 * build instead of quietly disappearing from the UI.
	 *
	 * @var string[]
	 */
	const OTHER_TOKENS = [
		'GoogleOther',
		'Applebot-Extended',
		'meta-externalagent',
		'meta-externalfetcher',
		'Amazonbot',
		'Bytespider',
		'CCBot',
		'DuckAssistBot',
		'MistralAI-User',
		'cohere-ai',
	];

	/**
	 * The engine keys, in display order.
	 *
	 * @return string[]
	 */
	public static function engines(): array {
		return array_keys( self::MAP );
	}

	/**
	 * The crawler tokens an engine owns ([] for an engine with no crawler).
	 *
	 * @param string $engine Engine key.
	 * @return string[]
	 */
	public static function tokens_for( string $engine ): array {
		return self::MAP[ $engine ] ?? [];
	}

	/**
	 * Whether an engine has at least one crawler token (i.e. whether a robots
	 * directive for it can do anything at all).
	 *
	 * @param string $engine Engine key.
	 * @return bool
	 */
	public static function has_tokens( string $engine ): bool {
		return ! empty( self::MAP[ $engine ] );
	}

	/**
	 * Display label for an engine (falls back to the raw key).
	 *
	 * @param string $engine Engine key.
	 * @return string
	 */
	public static function label( string $engine ): string {
		return self::LABELS[ $engine ] ?? $engine;
	}

	/**
	 * The engine that owns a crawler token, or null when no engine claims it.
	 * Case-insensitive, matching the platform's own substring matching semantics.
	 *
	 * @param string $token Crawler UA token.
	 * @return string|null
	 */
	public static function engine_for_token( string $token ): ?string {
		$needle = strtolower( trim( $token ) );
		if ( '' === $needle ) {
			return null;
		}
		foreach ( self::MAP as $engine => $tokens ) {
			foreach ( $tokens as $candidate ) {
				if ( strtolower( $candidate ) === $needle ) {
					return $engine;
				}
			}
		}
		return null;
	}

	/**
	 * Every token any engine claims, de-duplicated.
	 *
	 * @return string[]
	 */
	public static function all_engine_tokens(): array {
		$out = [];
		foreach ( self::MAP as $tokens ) {
			foreach ( $tokens as $token ) {
				if ( ! in_array( $token, $out, true ) ) {
					$out[] = $token;
				}
			}
		}
		return $out;
	}
}
