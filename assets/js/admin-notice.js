/**
 * SearchChamp SEO — admin notice controller.
 *
 * Replaces the previously-inline <script> in the persistent 401 auth-loss notice
 * AND drives the persistent, per-user dismissal of the "not connected" nag. Loaded
 * on any admin screen where either notice is shown (see enqueue_admin_assets).
 *
 * Auth-notice config (nonces + i18n) arrives via the localized `AtlioSEONotice`
 * object. The connect-nag reads its own dismiss nonce from a data-attribute on the
 * notice element and posts to the always-present admin `ajaxurl`, so it works even
 * when the auth notice (and thus AtlioSEONotice) is absent.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.AtlioSEONotice || {};
	var ajaxUrl = cfg.ajaxUrl || window.ajaxurl;
	var nonces = cfg.nonces || {};
	var i18n = cfg.i18n || {};

	// ── Persistent 401 auth-loss notice ──────────────────────────────────
	var $notice = $( '#atlio-auth-error-notice' );
	if ( $notice.length ) {
		$( '#atlio-auth-reconnect' ).on( 'click', function () {
			var $btn = $( this );
			var $result = $( '#atlio-auth-reconnect-result' );
			$btn.prop( 'disabled', true );
			$result.removeClass( 'is-ok is-error is-muted' ).addClass( 'is-muted' ).text( i18n.reconnecting );
			$.post( ajaxUrl, {
				action: 'atlio_seo_reconnect',
				nonce: nonces.reconnect
			}, function ( res ) {
				$btn.prop( 'disabled', false );
				if ( res.success ) {
					$result.removeClass( 'is-muted is-error' ).addClass( 'is-ok' ).text( i18n.reconnected );
					$notice.slideUp();
				} else {
					$result.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( ( res && res.data ) || i18n.reconnectFailed );
				}
			} ).fail( function () {
				$btn.prop( 'disabled', false );
				$result.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( i18n.reqError );
			} );
		} );

		$( '#atlio-auth-dismiss' ).on( 'click', function ( e ) {
			e.preventDefault();
			$.post( ajaxUrl, { action: 'atlio_seo_dismiss_auth_notice', nonce: nonces.dismiss } );
			$notice.slideUp();
		} );
	}

	// ── "Not connected" nag — persistent per-user dismissal ──────────────
	var $nag = $( '#atlio-connect-nag' );
	if ( $nag.length ) {
		var nagNonce = $nag.data( 'dismiss-nonce' );
		// WordPress core adds the .notice-dismiss "x" for .is-dismissible notices;
		// persist the dismissal server-side when the user clicks it.
		$nag.on( 'click', '.notice-dismiss', function () {
			$.post( ajaxUrl, {
				action: 'atlio_seo_dismiss_connection_nag',
				nonce: nagNonce
			} );
		} );
	}

	// ── Post-connect GEO nudge — persistent per-user dismissal ───────────
	var $geoNudge = $( '#atlio-geo-nudge' );
	if ( $geoNudge.length ) {
		var geoNonce = $geoNudge.data( 'dismiss-nonce' );
		$geoNudge.on( 'click', '.notice-dismiss', function () {
			$.post( ajaxUrl, {
				action: 'atlio_seo_dismiss_geo_nudge',
				nonce: geoNonce
			} );
		} );
	}
} )( jQuery );
