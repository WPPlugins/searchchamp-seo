<?php
/**
 * Plugin → Atlio connection heartbeat.
 *
 * Periodically tells the platform this connection is still alive so the
 * dashboard can render a real `last_ping_at`. Fires on the plugin's existing
 * daily cron (atlio_seo_daily_cleanup) — no extra scheduled event — and is a
 * no-op until the site is genuinely connected (a connection id + signing secret
 * both exist, i.e. activation actually completed).
 *
 * Wire contract (matches the platform receiver EXACTLY):
 *   POST {features-api}/v1/wp/plugin/heartbeat
 *   Body:   {"connection_id":"<uuid>","plugin_version":"<string>"}
 *   Header: X-Atlio-Signature: hex( hmac_sha256( raw_body, signing_secret ) )
 *           — a HEX HMAC of the raw body with the signing secret, with NO
 *             timestamp prefix and NO "sha256=" prefix (this differs from the
 *             inbound signed receivers, which sign "timestamp.raw_body").
 *   Success: HTTP 204.
 *
 * @package Atlio_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AtlioSEO_Heartbeat {

	/**
	 * The existing cron hook the heartbeat piggybacks on (already scheduled in
	 * AtlioSEO::init_hooks()). No new wp_schedule_event is registered.
	 */
	const CRON_HOOK = 'atlio_seo_daily_cleanup';

	public static function init(): void {
		add_action( self::CRON_HOOK, [ __CLASS__, 'send' ] );
	}

	/**
	 * Build the exact JSON body the signature must cover.
	 *
	 * Pure / WordPress-free (uses wp_json_encode, which the stub maps to
	 * json_encode) so the sign→verify round-trip is unit-testable.
	 *
	 * @param string $connection_id  Stored atlio_connection_id.
	 * @param string $plugin_version Current plugin version.
	 * @return string The raw JSON body.
	 */
	public static function build_payload( string $connection_id, string $plugin_version ): string {
		return (string) wp_json_encode(
			[
				'connection_id'  => $connection_id,
				'plugin_version' => $plugin_version,
			]
		);
	}

	/**
	 * Sign the raw body: hex HMAC-SHA256 of the raw body with the signing secret.
	 * NO timestamp prefix, NO "sha256=" prefix — the platform heartbeat receiver
	 * compares against exactly this value.
	 *
	 * @param string $raw_body The exact bytes POSTed.
	 * @param string $secret   The signing_secret from /v1/wp/plugin/activate.
	 * @return string Lower-case hex signature.
	 */
	public static function sign_body( string $raw_body, string $secret ): string {
		return hash_hmac( 'sha256', $raw_body, $secret );
	}

	/**
	 * Send one heartbeat. No-op unless the site is genuinely connected (both a
	 * connection id and a signing secret are stored). Fire-and-forget.
	 */
	public static function send(): void {
		$connection_id = (string) get_option( 'atlio_seo_connection_id', '' );
		$secret        = (string) get_option( 'atlio_seo_plugin_nonce_secret', '' );
		if ( '' === $connection_id || '' === $secret ) {
			return; // Never installed / never activated — nothing to ping with.
		}

		$api_url = (string) get_option( 'atlio_seo_api_url', ATLIO_SEO_API_URL_DEFAULT );
		$base    = AtlioSEO_API_Client::features_base_for( $api_url );

		$raw = self::build_payload( $connection_id, ATLIO_SEO_VERSION );
		$sig = self::sign_body( $raw, $secret );

		wp_remote_post(
			$base . '/v1/wp/plugin/heartbeat',
			[
				'method'   => 'POST',
				'blocking' => false,
				'timeout'  => 10,
				'headers'  => [
					'Content-Type'      => 'application/json',
					'X-Atlio-Signature' => $sig,
					'User-Agent'        => 'AtlioSEO-WP/' . ATLIO_SEO_VERSION,
				],
				'body'     => $raw,
			]
		);
	}
}
