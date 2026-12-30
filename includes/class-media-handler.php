<?php
/**
 * Atlio SEO Media Handler — SSRF-guarded image sideload + body rewrite.
 *
 * Consumed by AtlioSEO_Draft_Receiver to turn the Atlio publish message's
 * placeholder tokens and hero image into real WordPress media-library
 * attachments, rewriting the article body to point at the WP-hosted URLs and
 * setting the hero as the featured image.
 *
 * WIRE SHAPE (review C-1 — must match the producer, cw-publisher inline-images.ts):
 *   The producer tokenises by swapping ONLY the <img> src VALUE — it does
 *   `tag.replace(src, token)` (inline-images.ts:193), so the body it emits keeps
 *   the existing `<img …>` wrapper, its `alt`, and any wrapping
 *   `<figure>/<figcaption>` intact and carries a bare token AS the src value:
 *       <img src="__ATLIO_IMG_0__" alt="a chart">
 *   The token format is `__ATLIO_IMG_<n>__`. This plugin therefore performs the
 *   INVERSE: it replaces each token with the sideloaded WP-media URL STRING
 *   (token → URL), preserving the wrapper/alt/caption the body already carries —
 *   exactly the token→URL contract the Shopify adapter uses. Building a fresh
 *   <img> element here would nest it inside the existing `src=""` and break
 *   every inline image.
 *
 * SECURITY (spec-044 threat model — this class owns T2, T4, T8):
 *
 *   T2-SSRF (CRITICAL): every image URL is validated against an EXACT host
 *   allowlist (the SearchChamp proxy host(s) + the cw-assets S3 bucket host
 *   pattern, never a bare `*.searchchamp.com` or `*.amazonaws.com`); the scheme MUST be https;
 *   host literals that resolve to RFC1918 / link-local / loopback are rejected
 *   BEFORE any connection; and because the proxy 302-redirects to a presigned
 *   S3 URL we resolve the redirect ourselves (a no-follow GET) and re-validate
 *   the Location host against the allowlist before the download. download_url()
 *   runs with reject_unsafe_urls on as a second line of defence.
 *
 *   T4-XSS (HIGH): the WP-media URL swapped into the body's existing src is
 *   esc_url()'d (attribute-safe), and the caller re-runs wp_kses_post() on the
 *   FINAL assembled body. Nothing attacker-controlled reaches the body unescaped.
 *
 *   T8-PARTIAL-PUBLISH (MED): if ANY required image (hero, or an inline whose
 *   token appears in the body) fails to sideload, process() throws
 *   AtlioSEO_Media_Exception so the receiver creates NO post (fail-closed).
 *   Before returning, it asserts the final body has 0 residual `__ATLIO_IMG_`
 *   tokens and 0 occurrences of the proxy/S3 host. inline_images is capped.
 *
 * @package Atlio_SEO
 * @since 0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown on any image-processing failure so the receiver fails closed.
 *
 * The message is ALWAYS a generic, non-sensitive code — it must NEVER include
 * a presigned S3 URL or the raw image URL (threat T3 secret-leak).
 */
class AtlioSEO_Media_Exception extends Exception {}

class AtlioSEO_Media_Handler {

	/**
	 * Hard cap on the number of inline images accepted in one message
	 * (mirror of cw-publisher's MAX_INLINE_IMAGES). Defence against a hostile
	 * message fanning out an unbounded number of outbound fetches.
	 */
	const MAX_INLINE_IMAGES = 30;

	/**
	 * Max bytes a single image download may be (8 MB). download_url enforces
	 * this via the `limit_response_size` arg; a larger image fails closed.
	 */
	const MAX_IMAGE_BYTES = 8388608;

	/**
	 * Max redirect hops we resolve ourselves before giving up.
	 */
	const MAX_REDIRECTS = 3;

	/**
	 * Bytes we allow a redirect-resolution probe to read (a few KB — enough for
	 * response headers). Used ONLY on the HEAD-rejected fallback GET so a hop is
	 * never buffered up to MAX_IMAGE_BYTES just to read Location/Content-Type
	 * (REV1-13). The real image is downloaded exactly once, later, by download_url.
	 */
	const HEAD_PROBE_BYTES = 8192;

	/**
	 * url => attachment-id map for the images sideloaded in the LAST process()
	 * call. The block converter (class-block-converter.php) reads this via
	 * last_media_map() so a core/image block can reference the real media-library
	 * id instead of a bare URL. Reset at the top of every process() call so state
	 * never leaks between requests.
	 *
	 * @var array<string,int>
	 */
	private static array $media_map = [];

	/**
	 * The url => attachment-id map from the last process() call.
	 *
	 * @return array<string,int>
	 */
	public static function last_media_map(): array {
		return self::$media_map;
	}

	/**
	 * Exact host allowlist (literal hostnames). The S3 bucket host is matched by
	 * a regex (region + env + suffix pinned) via is_host_allowed(); these are the
	 * non-S3 proxy hosts. Overridable via the `atlio_seo_image_allowlist_hosts`
	 * filter or the ATLIO_SEO_IMAGE_ALLOWLIST_HOSTS constant (comma-separated).
	 *
	 * @return array<int,string>
	 */
	private static function allowlist_hosts(): array {
		// The retired features-api*.atlio.ai hosts were REMOVED here, not kept
		// alongside the new ones (decisions/007-ssrf-allowlist-replace-not-append.md).
		// An allowlist entry for a domain the project no longer controls is a
		// standing takeover risk: this list also gates every redirect Location in
		// resolve_safe_redirect(), so a stale trusted host is a pre-approved
		// sideload source AND a pre-approved redirect target.
		$default = [
			'features-api-dev.searchchamp.dev',
			'features-api.searchchamp.com',
		];

		if ( defined( 'ATLIO_SEO_IMAGE_ALLOWLIST_HOSTS' ) ) {
			$csv     = (string) constant( 'ATLIO_SEO_IMAGE_ALLOWLIST_HOSTS' );
			$default = array_values( array_filter( array_map( 'trim', explode( ',', $csv ) ) ) );
		}

		/**
		 * Filter the EXACT proxy host allowlist for inline-image sideloads.
		 *
		 * @param array<int,string> $hosts Exact hostnames (no wildcards).
		 */
		$hosts = apply_filters( 'atlio_seo_image_allowlist_hosts', $default );

		return is_array( $hosts ) ? array_map( 'strval', $hosts ) : $default;
	}

	/**
	 * Regex for the cw-assets S3 bucket host. EXACT region (eu-west-1) + bucket
	 * prefix pinned; the env segment + bucket suffix vary. NEVER a bare
	 * `*.amazonaws.com` or `*.s3.*`. Example match:
	 *   atlio-cw-assets-dev-abc123.s3.eu-west-1.amazonaws.com
	 *
	 * Overridable via the `atlio_seo_image_allowlist_s3_regex` filter.
	 */
	private static function s3_host_regex(): string {
		$default = '/^atlio-cw-assets-[a-z0-9-]+\.s3\.eu-west-1\.amazonaws\.com$/i';

		/**
		 * Filter the cw-assets S3 host regex (full-string anchored).
		 *
		 * @param string $regex PCRE for the allowed S3 host.
		 */
		$regex = apply_filters( 'atlio_seo_image_allowlist_s3_regex', $default );

		return is_string( $regex ) && '' !== $regex ? $regex : $default;
	}

	/**
	 * Whether any host in a body matches the cw-assets bucket regex. Pure.
	 *
	 * The fail-closed assertion after an inline-image rewrite needs to prove no
	 * asset-bucket URL survived into the published post. Through 0.11.0 it did
	 * that with a second hardcoded copy of the host —
	 * `stripos( $body, '.s3.<region>.<provider>' )` — which had two problems:
	 *
	 *   * It was a SECOND source of truth. `s3_host_regex()` is filterable via
	 *     `atlio_seo_image_allowlist_s3_regex`, so a site that points the plugin
	 *     at a different bucket authorised sideloads from that bucket while the
	 *     residual check went on looking for the default one — i.e. the guard was
	 *     blind on exactly the sites that had customised it.
	 *   * A hardcoded provider hostname in a string literal is an ERROR under
	 *     Plugin Check's `PluginCheck.CodeAnalysis.Offloading` sniff, which is a
	 *     flat pattern match over every string in every shipped PHP file and
	 *     cannot tell a guard that REJECTS a host from code that fetches from it.
	 *
	 * Consulting `s3_host_regex()` fixes both at once, and narrows the check in
	 * one deliberate way: a body that merely mentions somebody ELSE's bucket is
	 * no longer treated as a leak of ours. That was over-reach — a customer's
	 * article is allowed to link to a third-party asset host.
	 *
	 * @param string $body Rewritten post body.
	 * @return bool
	 */
	public static function body_carries_asset_bucket_host( string $body ): bool {
		if ( '' === $body ) {
			return false;
		}

		// Every host-shaped token, whether or not it carries a scheme, so a bare
		// hostname pasted into the body is caught as well as a full URL.
		if ( ! preg_match_all( '/[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?)+/', $body, $matches ) ) {
			return false;
		}

		$regex = self::s3_host_regex();
		foreach ( $matches[0] as $candidate ) {
			if ( preg_match( $regex, strtolower( $candidate ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate a single URL against the scheme + host allowlist + private-IP
	 * literal blocklist. Pure (no network) — used both for the initial URL and
	 * for each redirect Location.
	 *
	 * @param string $url Candidate URL.
	 * @return bool true when safe to fetch.
	 */
	public static function is_host_allowed( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}

		// (a) https only.
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'https' !== $scheme ) {
			return false;
		}

		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host ) {
			return false;
		}

		// (c) Reject IP-literal hosts pointing at link-local / private / loopback
		// space BEFORE the allowlist check (the allowlist is hostnames, but a raw
		// IP literal must never slip through and would not match anyway — explicit
		// rejection makes the intent unmistakable and blocks `[::1]`-style hosts).
		$ip_literal = trim( $host, '[]' ); // strip IPv6 brackets.
		if ( filter_var( $ip_literal, FILTER_VALIDATE_IP ) ) {
			if ( ! self::is_public_ip( $ip_literal ) ) {
				return false;
			}
			// A bare public-IP host is still not on the (hostname) allowlist.
			return false;
		}

		// (b) + (d) EXACT host allowlist: proxy hosts (literal) or the pinned S3 regex.
		if ( in_array( $host, self::allowlist_hosts(), true ) ) {
			return true;
		}
		if ( preg_match( self::s3_host_regex(), $host ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether an IP literal is a routable public address (rejects RFC1918,
	 * 127/8, 169.254/16, ::1, fc00::/7, 0.0.0.0, etc.).
	 *
	 * @param string $ip IP literal.
	 * @return bool true if public.
	 */
	private static function is_public_ip( string $ip ): bool {
		// PHP's FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE rejects private + reserved
		// ranges (covers 10/8, 172.16/12, 192.168/16, 127/8, 169.254/16, ::1,
		// fc00::/7, 0.0.0.0/8, etc.). A non-public IP returns false.
		return false !== filter_var(
			$ip,
			FILTER_VALIDATE_IP,
			FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
		);
	}

	/**
	 * Resolve any redirect chain for an allowlisted proxy URL WITHOUT following
	 * it automatically, re-validating every Location host against the allowlist.
	 * Returns the final, allowlisted URL to download from.
	 *
	 * A 2xx answer here means "as far as this probe can tell, THIS url is the
	 * resource" — it is a HINT, not proof that the chain is resolved. An origin
	 * may legitimately answer HEAD with 200 + Content-Type/Content-Length while
	 * its GET still 302s (see download_safely() for the live case). The download
	 * therefore re-resolves any hop it actually meets; this method exists to spare
	 * it the common ones cheaply, not to guarantee it will meet none.
	 *
	 * @param string $url Initial (already-allowlisted) URL.
	 * @return string Final safe URL.
	 * @throws AtlioSEO_Media_Exception When a redirect points off-allowlist.
	 */
	private static function resolve_safe_redirect( string $url ): string {
		$current = $url;

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			// REV1-13: probe with a no-follow HEAD (no body) so we can read the
			// Location / Content-Type header WITHOUT buffering the whole image on
			// every hop (the old full GET with limit_response_size = 8 MB roughly
			// DOUBLED total bytes because download_url then re-fetched the body).
			$response = self::probe_headers( $current );

			if ( is_wp_error( $response ) ) {
				// Generic — never leak the URL (T3).
				throw new AtlioSEO_Media_Exception( 'image_fetch_failed' );
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $location ) {
					throw new AtlioSEO_Media_Exception( 'image_redirect_no_location' );
				}
				// RE-VALIDATE the redirect target against the SAME allowlist
				// (this is the SSRF-via-302 mitigation — the metadata host etc.
				// is rejected here even though the initial URL was allowlisted).
				if ( ! self::is_host_allowed( $location ) ) {
					throw new AtlioSEO_Media_Exception( 'image_redirect_blocked' );
				}
				$current = $location;
				continue;
			}

			// Non-redirect (2xx or error): content-type sniff guards against an
			// allowlisted host serving HTML/binary instead of an image.
			if ( $code >= 200 && $code < 300 ) {
				$ctype = strtolower( wp_remote_retrieve_header( $response, 'content-type' ) );
				if ( '' !== $ctype && 0 !== strpos( $ctype, 'image/' ) ) {
					throw new AtlioSEO_Media_Exception( 'image_not_an_image' );
				}
			}

			return $current;
		}

		throw new AtlioSEO_Media_Exception( 'image_too_many_redirects' );
	}

	/**
	 * Read a URL's response headers cheaply for redirect resolution (REV1-13):
	 * a no-follow HEAD (which carries no body). If the origin does not ANSWER the
	 * HEAD usably — anything that is not 2xx/3xx — or the HEAD call errors, fall
	 * back to a byte-RANGED, size-capped GET that streams only a few KB — never the
	 * whole image. Either way the actual image body is downloaded exactly once,
	 * later, by download_url(); this probe never buffers MAX_IMAGE_BYTES.
	 *
	 * WHY THE FALLBACK IS NOT NARROWED TO 405/501 (live defect, 2026-07-27).
	 * It used to be, and that broke EVERY publish carrying an Atlio-hosted image.
	 * Measured against the live dev API:
	 *
	 *   GET  …/articles/<art>/inline-image?key=<key>  → 302 → presigned S3 → 200 image/jpeg
	 *   HEAD (same URL)                               → 403
	 *   GET  <the presigned S3 Location> (Range: …)   → 206 image/jpeg
	 *   HEAD <the presigned S3 Location>              → 403
	 *
	 * The proxy route is GET-only and an S3 presign signs the METHOD, so BOTH hops
	 * answer HEAD with 403 — and a WAF, a CDN or an object store may answer 401 /
	 * 404 / 429 / 5xx for exactly the same reason. A method rejection is only ONE
	 * of the ways an origin says "I do not answer HEAD here"; 405/501 is far too
	 * narrow a reading of it. Only a 2xx (the metadata) or a 3xx (the Location we
	 * came for) is an ANSWER; everything else is a non-answer and must be re-asked
	 * with the verb the download itself will use. The fallback GET is still
	 * no-follow and still allowlist-re-validated by the caller, so widening the
	 * trigger does not widen the SSRF surface.
	 *
	 * @param string $url URL to probe (already allowlist-validated by the caller).
	 * @return array|WP_Error WP-HTTP response (or WP_Error) for the caller to inspect.
	 */
	private static function probe_headers( string $url ) {
		$common = [
			'redirection'        => 0,
			'reject_unsafe_urls' => true,
			'timeout'            => 15,
		];

		$head = wp_remote_get( $url, array_merge( $common, [ 'method' => 'HEAD' ] ) );

		if ( ! is_wp_error( $head ) ) {
			$code = wp_remote_retrieve_response_code( $head );
			// A USABLE answer only: 2xx carries the content-type we came for, 3xx
			// carries the Location. Anything else is the origin declining to answer
			// HEAD for this object — re-ask with the ranged GET below.
			if ( $code >= 200 && $code < 400 ) {
				return $head;
			}
		}

		// HEAD rejected or errored — fall back to a tiny ranged GET. limit_response_size
		// is a few KB (NOT MAX_IMAGE_BYTES), and the Range header asks the origin for
		// only the first bytes, so no hop ever buffers the full image.
		return self::probe_ranged_get( $url );
	}

	/**
	 * Ask a URL the same question the DOWNLOAD asks — a GET — but no-follow, byte
	 * ranged and size capped, so the answer costs a few KB rather than the whole
	 * image. This is the only probe whose verb matches the download's, which is why
	 * it is both probe_headers()'s fallback and how download_safely() reads a hop.
	 *
	 * @param string $url URL to probe (already allowlist-validated by the caller).
	 * @return array|WP_Error WP-HTTP response (or WP_Error).
	 */
	private static function probe_ranged_get( string $url ) {
		return wp_remote_get(
			$url,
			[
				'method'              => 'GET',
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'timeout'             => 15,
				'limit_response_size' => self::HEAD_PROBE_BYTES,
				'headers'             => [ 'Range' => 'bytes=0-' . ( self::HEAD_PROBE_BYTES - 1 ) ],
			]
		);
	}

	/**
	 * Download an allowlisted image, following any redirect the DOWNLOAD itself
	 * meets — one hop at a time, under this plugin's control, re-validating every
	 * hop against the same allowlist.
	 *
	 * WHY THIS EXISTS (live defect, 2026-07-27, second occurrence). resolve_safe_
	 * redirect() used to be treated as authoritative: whatever it returned was
	 * downloaded with `redirection => 0`, i.e. the code ASSUMED the probe had
	 * already resolved every hop. Then the inline-image proxy started answering
	 * HEAD with `200` + Content-Type/Content-Length and NO Location — deliberately,
	 * so a public unauthenticated probe is never handed a presigned S3 credential
	 * (`X-Amz-Signature`). Measured live:
	 *
	 *   HEAD …/inline-image?key=…  → 200 image/jpeg, content-length 554803, no Location
	 *   GET  …/inline-image?key=…  → 302 → presigned S3 → 200 image/jpeg
	 *
	 * Both answers are honest; they are just answers to different questions. The
	 * probe short-circuited on the 2xx, the unresolved proxy URL went to
	 * download_url(), and the `redirection => 0` download met the 302 and died with
	 * `WP_Error http_404 / "Found"` — a 422 and an image-less article for every
	 * publish carrying an Atlio-hosted image.
	 *
	 * WHY NOT JUST `redirection => N`. Because a hop the TRANSPORT follows is a hop
	 * this class never sees and therefore never allowlist-checks, and the allowlist
	 * re-validation is the entire SSRF mitigation (T2). WP's own
	 * `reject_unsafe_urls` would still bar RFC1918/link-local targets, but it knows
	 * nothing of our host allowlist — a redirect to any public host would sail
	 * through. So the transport stays pinned to no-follow and the loop below does
	 * the following: read the hop with the download's own verb, re-validate the
	 * Location against is_host_allowed(), and only then fetch it.
	 *
	 * @param string $url Initial (already-allowlisted) URL.
	 * @return array{0:string,1:string} [ temp file path, the URL the bytes came from ].
	 * @throws AtlioSEO_Media_Exception On an off-allowlist hop, an over-long chain,
	 *                                  or a download failure that is not a redirect.
	 */
	private static function download_safely( string $url ): array {
		$current = $url;

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$tmp = self::download_no_follow( $current );
			if ( ! is_wp_error( $tmp ) ) {
				return [ (string) $tmp, $current ];
			}

			// The download did not complete. If the origin answered with a redirect,
			// THAT is why — resolve this one hop ourselves and retry. Read with the
			// GET the download uses, so an origin that answers HEAD and GET
			// differently cannot desync the two again.
			$location = self::redirect_target( $current );
			if ( null === $location ) {
				// Not a redirect — a genuine fetch failure. Generic code, never the
				// URL: a presigned S3 URL carries X-Amz-Signature (T3).
				throw new AtlioSEO_Media_Exception( 'image_fetch_failed' );
			}

			// RE-VALIDATE every hop, not just the first (the SSRF-via-302 mitigation).
			if ( ! self::is_host_allowed( $location ) ) {
				throw new AtlioSEO_Media_Exception( 'image_redirect_blocked' );
			}

			$current = $location;
		}

		throw new AtlioSEO_Media_Exception( 'image_too_many_redirects' );
	}

	/**
	 * One download attempt, with the transport pinned to no-follow.
	 *
	 * download_url() does not accept HTTP args, so http_request_args is hooked for
	 * the duration of this call only: reject_unsafe_urls ON, `redirection` 0 (a
	 * hostile or merely surprising response must never bounce the transport
	 * somewhere this class has not checked), and the size cap.
	 *
	 * @param string $url URL to fetch (already allowlist-validated).
	 * @return string|WP_Error Temp file path, or the download error.
	 */
	private static function download_no_follow( string $url ) {
		$harden = static function ( array $args ): array {
			$args['reject_unsafe_urls']  = true;
			$args['redirection']         = 0;
			$args['limit_response_size'] = self::MAX_IMAGE_BYTES;
			return $args;
		};

		add_filter( 'http_request_args', $harden, 9999 );
		$tmp = download_url( $url, 20 );
		remove_filter( 'http_request_args', $harden, 9999 );

		return $tmp;
	}

	/**
	 * The Location a URL redirects to, read with the download's own verb and
	 * without following it. Null when the URL does not redirect (so the caller
	 * knows the download failure was something else).
	 *
	 * @param string $url URL to read (already allowlist-validated).
	 * @return string|null The raw Location, or null when this is not a redirect.
	 * @throws AtlioSEO_Media_Exception When a redirect carries no Location.
	 */
	private static function redirect_target( string $url ): ?string {
		$response = self::probe_ranged_get( $url );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 300 || $code >= 400 ) {
			return null;
		}

		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( '' === $location ) {
			throw new AtlioSEO_Media_Exception( 'image_redirect_no_location' );
		}

		return $location;
	}

	/**
	 * Sideload a single allowlisted image URL into the media library and return
	 * the new attachment id. Fails closed (throws) on any error.
	 *
	 * @param string $url     Image URL (already allowlist-validated by caller).
	 * @param int    $post_id Post to attach to.
	 * @return int Attachment id.
	 * @throws AtlioSEO_Media_Exception On a non-allowlisted host / fetch failure.
	 */
	private static function sideload( string $url, int $post_id ): int {
		if ( ! self::is_host_allowed( $url ) ) {
			throw new AtlioSEO_Media_Exception( 'image_host_not_allowed' );
		}

		// download_url() + media_handle_sideload() + wp_read_image_metadata() live in
		// wp-admin/includes and are NOT autoloaded in the REST context this handler
		// runs in — without these requires they are undefined (a fatal 500). The
		// PHPUnit stubs define them, so this surfaced ONLY on a live WP install
		// (live-verify finding — the classic stub-masks-reality gap). function_exists
		// keeps the requires idempotent + cheap across the per-image loop.
		if ( ! function_exists( 'download_url' ) || ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		// Resolve + re-validate the proxy 302 → presigned S3 hop(s) ourselves
		// (the SSRF-via-redirect mitigation — see resolve_safe_redirect()).
		$safe_url = self::resolve_safe_redirect( $url );

		// Download it, following (and re-validating) any hop the DOWNLOAD itself
		// meets — the probe's answer is a hint, not a guarantee that the chain is
		// resolved. The transport never follows anything; see download_safely().
		[ $tmp, $source_url ] = self::download_safely( $safe_url );

		$file_array = [
			// Name it after the URL the BYTES came from — the proxy path carries no
			// extension, the resolved object does.
			'name'      => self::filename_from_url( $source_url ),
			'tmp_name'  => $tmp,
			// Carried so the (test) sideload stub can resolve the configured
			// outcome by source URL; harmless in production (an unknown key).
			'_atlio_src' => $source_url,
		];

		$attach_id = media_handle_sideload( $file_array, $post_id );

		if ( is_wp_error( $attach_id ) ) {
			throw new AtlioSEO_Media_Exception( 'image_sideload_failed' );
		}

		return (int) $attach_id;
	}

	/**
	 * Derive a safe filename (with extension) from a URL path. Falls back to a
	 * generic .jpg name when the path carries no usable basename.
	 */
	private static function filename_from_url( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = $path ? basename( $path ) : '';
		$base = preg_replace( '/[^A-Za-z0-9._-]/', '', $base );
		if ( '' === (string) $base || false === strpos( (string) $base, '.' ) ) {
			return 'atlio-image-' . substr( md5( $url ), 0, 8 ) . '.jpg';
		}
		return (string) $base;
	}

	/**
	 * Process a draft body: sideload hero + each inline image, rewrite each
	 * placeholder token to the sideloaded WP-media URL (token → URL, preserving
	 * the body's existing <img> wrapper/alt/caption), set the hero as featured.
	 *
	 * @param int    $post_id Post id (already created).
	 * @param string $body    The article body (after wp_kses_post).
	 * @param array  $extras  The message `draft.extras` block.
	 * @return string The rewritten body (caller re-runs wp_kses_post before save).
	 * @throws AtlioSEO_Media_Exception On any SSRF/sideload/partial failure (fail-closed).
	 */
	public static function process( int $post_id, string $body, array $extras ): string {
		// Reset the url->id map for this run (the block converter reads it after).
		self::$media_map = [];

		$inline = $extras['inline_images'] ?? [];
		if ( ! is_array( $inline ) ) {
			$inline = [];
		}

		// T2: cap the number of inline images before doing any work.
		if ( count( $inline ) > self::MAX_INLINE_IMAGES ) {
			throw new AtlioSEO_Media_Exception( 'too_many_inline_images' );
		}

		// --- Hero (optional) ---------------------------------------------
		$hero_url = isset( $extras['hero_image_url'] ) ? (string) $extras['hero_image_url'] : '';
		if ( '' !== $hero_url ) {
			$hero_attach = self::sideload( $hero_url, $post_id ); // throws on failure (T8).
			// Core function is set_post_thumbnail() (wp-includes/post.php) — there is
			// NO wp_set_post_thumbnail() in WordPress (live-verify: it 500'd; the stub
			// had invented the wrong name, masking it in unit tests).
			set_post_thumbnail( $post_id, $hero_attach );
		}

		// --- Inline images ------------------------------------------------
		foreach ( $inline as $img ) {
			if ( ! is_array( $img ) ) {
				throw new AtlioSEO_Media_Exception( 'invalid_inline_image' );
			}
			$token = isset( $img['placeholder_token'] ) ? (string) $img['placeholder_token'] : '';
			$url   = isset( $img['url'] ) ? (string) $img['url'] : '';

			// Only sideload images whose token actually appears in the body —
			// an entry with no matching token is a no-op (avoids fetching
			// unreferenced images), but a token IN the body with no entry is a
			// fail-closed residual (asserted at the end).
			if ( '' === $token || false === strpos( $body, $token ) ) {
				continue;
			}
			if ( '' === $url ) {
				throw new AtlioSEO_Media_Exception( 'inline_image_missing_url' );
			}

			$attach_id = self::sideload( $url, $post_id ); // throws on failure (T8).
			$src       = (string) wp_get_attachment_url( $attach_id );
			if ( '' === $src ) {
				throw new AtlioSEO_Media_Exception( 'inline_image_no_src' );
			}

			// Record the sideloaded WP-media URL → attachment id so the block
			// converter can bind the resulting core/image block to the real media
			// library id. Keyed by the raw attachment URL (the DOM-decoded src the
			// converter sees), not the esc_url'd body value.
			self::$media_map[ $src ] = (int) $attach_id;

			// review C-1: the producer (cw-publisher inline-images.ts) tokenises by
			// swapping ONLY the <img> src VALUE — the wire body keeps
			// `<img src="__ATLIO_IMG_n__" alt="…">` plus any wrapping
			// <figure>/<figcaption>. So replace the token (the src value) with the
			// sideloaded WP-media URL, preserving the existing <img> wrapper, alt,
			// and caption (the same token→URL contract the Shopify adapter uses).
			// Substituting a full <img> element here would nest it inside the
			// existing src="" and break every inline image. esc_url keeps the value
			// attribute-safe; the caller re-runs wp_kses_post on the FINAL body (T4).
			$body = str_replace( $token, esc_url( $src ), $body );
		}

		// --- T8 fail-closed assertions -----------------------------------
		// 1) No residual placeholder tokens (a body token with no inline entry).
		//    review C-2: the producer emits `__ATLIO_IMG_<n>__` (NOT `{{ATLIO_IMAGE}}`)
		//    — check the REAL prefix or an orphaned token slips into a published post.
		if ( false !== strpos( $body, '__ATLIO_IMG_' ) ) {
			throw new AtlioSEO_Media_Exception( 'residual_image_token' );
		}
		// 2) No residual proxy / S3 host occurrences (no Atlio/S3 URL leaked into
		//    the published body — only WP-media URLs may remain).
		foreach ( self::allowlist_hosts() as $host ) {
			if ( '' !== $host && false !== stripos( $body, $host ) ) {
				throw new AtlioSEO_Media_Exception( 'residual_proxy_host' );
			}
		}
		if ( self::body_carries_asset_bucket_host( $body ) ) {
			throw new AtlioSEO_Media_Exception( 'residual_s3_host' );
		}

		return $body;
	}
}
