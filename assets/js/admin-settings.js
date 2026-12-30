/**
 * SearchChamp SEO — admin settings screen controller.
 *
 * Replaces the previously-inline <script> blocks in class-admin.php. Reads
 * nonces + i18n strings from the localized `AtlioSEOAdmin` object. Every handler
 * guards on element presence so the file is safe to load on the settings screen
 * regardless of connection state (some controls only render when connected).
 */
( function ( $ ) {
	'use strict';

	var cfg = window.AtlioSEOAdmin || {};
	var ajaxUrl = cfg.ajaxUrl || window.ajaxurl;
	var nonces = cfg.nonces || {};
	var i18n = cfg.i18n || {};

	function setStatus( $el, cls, text ) {
		$el.removeClass( 'is-ok is-pending is-error is-muted' ).addClass( cls ).text( text );
	}

	// ── Advanced disclosure ──────────────────────────────────────────────
	var $toggle = $( '#atlio-advanced-toggle' );
	var $advBody = $( '#atlio-advanced-body' );
	if ( $toggle.length && $advBody.length ) {
		$toggle.on( 'click', function () {
			var open = $advBody.hasClass( 'atlio-hidden' );
			$advBody.toggleClass( 'atlio-hidden', ! open );
			$toggle.attr( 'aria-expanded', open ? 'true' : 'false' );
		} );
	}

	// ── Test connection ──────────────────────────────────────────────────
	$( '#atlio-test-connection' ).on( 'click', function () {
		var $btn = $( this );
		var $result = $( '#atlio-test-result' );

		$btn.prop( 'disabled', true ).text( i18n.testing );
		setStatus( $result, 'is-muted', i18n.connecting );

		$.post( ajaxUrl, {
			action: 'atlio_seo_test_connection',
			nonce: nonces.test,
			api_url: $( '#atlio_seo_api_url' ).val(),
			api_key: $( '#atlio_seo_api_key' ).val()
		}, function ( res ) {
			$btn.prop( 'disabled', false ).text( i18n.testConnection );
			// Read the LIVE connection state from the response BODY
			// (res.data.connected), never the transport-level success flag —
			// a 200 whose body is {connected:false} is NOT connected.
			if ( res.success && res.data && res.data.connected === true ) {
				setStatus( $result, 'is-ok', i18n.connected );
			} else if ( res.success && res.data && res.data.pending_activation ) {
				setStatus( $result, 'is-pending', i18n.awaiting );
			} else if ( res.success ) {
				setStatus( $result, 'is-error', i18n.disconnected );
			} else {
				setStatus( $result, 'is-error', ( res && res.data ) || i18n.connFailed );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false ).text( i18n.testConnection );
			setStatus( $result, 'is-error', i18n.requestError );
		} );
	} );

	// ── Copy webhook secret ──────────────────────────────────────────────
	$( '#atlio-copy-secret' ).on( 'click', function () {
		var $btn = $( this );
		var $feedback = $( '#atlio-copy-result' );
		$btn.prop( 'disabled', true );
		$.post( ajaxUrl, {
			action: 'atlio_seo_copy_secret',
			nonce: nonces.copy
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			if ( res.success && res.data && res.data.secret ) {
				var done = function () {
					setStatus( $feedback, 'is-ok', i18n.copied );
					window.setTimeout( function () { $feedback.text( '' ); }, 3000 );
				};
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( res.data.secret ).then( done ).catch( function () {
						setStatus( $feedback, 'is-error', i18n.copyFailed );
					} );
				} else {
					setStatus( $feedback, 'is-error', i18n.copyFailed );
				}
			} else {
				setStatus( $feedback, 'is-error', i18n.noSecret );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			setStatus( $feedback, 'is-error', i18n.reqError );
		} );
	} );

	// ── Reconnect / rotate key ───────────────────────────────────────────
	$( '#atlio-reconnect' ).on( 'click', function () {
		if ( ! window.confirm( i18n.confirmReconnect ) ) { return; }
		var $btn = $( this );
		var $result = $( '#atlio-reconnect-result' );
		$btn.prop( 'disabled', true );
		setStatus( $result, 'is-muted', i18n.reconnecting );
		$.post( ajaxUrl, {
			action: 'atlio_seo_reconnect',
			nonce: nonces.reconnect
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			if ( res.success ) {
				setStatus( $result, 'is-ok', i18n.reconnected );
			} else {
				setStatus( $result, 'is-error', ( res && res.data ) || i18n.reconnectFailed );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			setStatus( $result, 'is-error', i18n.reqError );
		} );
	} );

	// ── Disconnect ───────────────────────────────────────────────────────
	$( '#atlio-disconnect' ).on( 'click', function () {
		if ( ! window.confirm( i18n.confirmDisconnect ) ) { return; }
		var $btn = $( this );
		var $result = $( '#atlio-disconnect-result' );
		$btn.prop( 'disabled', true );
		setStatus( $result, 'is-muted', i18n.disconnecting );
		$.post( ajaxUrl, {
			action: 'atlio_seo_disconnect',
			nonce: nonces.disconnect
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			if ( res.success ) {
				setStatus( $result, 'is-ok', i18n.disconnectedReload );
				window.location.reload();
			} else {
				setStatus( $result, 'is-error', ( res && res.data ) || i18n.disconnectFailed );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			setStatus( $result, 'is-error', i18n.reqError );
		} );
	} );

	// ── Default share image picker (WP media modal) ──────────────────────
	( function () {
		var btn = document.getElementById( 'atlio-pick-share-image' );
		var field = document.getElementById( 'atlio_seo_default_share_image' );
		var prev = document.getElementById( 'atlio-share-image-preview' );
		if ( ! btn || ! field || ! window.wp || ! window.wp.media ) { return; }
		var frame;
		btn.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			if ( frame ) { frame.open(); return; }
			frame = window.wp.media( {
				title: i18n.pickImageTitle,
				button: { text: i18n.pickImageButton },
				library: { type: 'image' },
				multiple: false
			} );
			frame.on( 'select', function () {
				var att = frame.state().get( 'selection' ).first().toJSON();
				field.value = att.url || '';
				if ( prev ) {
					prev.src = att.url || '';
					if ( att.url ) {
						prev.classList.remove( 'atlio-hidden' );
					} else {
						prev.classList.add( 'atlio-hidden' );
					}
				}
			} );
			frame.open();
		} );
	} )();
} )( jQuery );
