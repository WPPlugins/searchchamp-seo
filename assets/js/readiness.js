/**
 * SearchChamp SEO — AI Search Readiness panel controller.
 *
 * Drives the one-click self-test and the local llms.txt generate/preview/serve
 * controls. Replaces what would otherwise be inline <script> in the panel. All
 * nonces + i18n arrive via the localized `AtlioSEOReadiness` object; every DOM
 * value it writes is set as text (never HTML) so a returned detail string can
 * never inject markup.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.AtlioSEOReadiness || {};
	var ajaxUrl = cfg.ajaxUrl || window.ajaxurl;
	var nonces = cfg.nonces || {};
	var i18n = cfg.i18n || {};

	// ── Self-test ────────────────────────────────────────────────────────
	$( '#atlio-run-selftest' ).on( 'click', function () {
		var $btn = $( this );
		var $status = $( '#atlio-selftest-status' );
		var $results = $( '#atlio-selftest-results' );

		$btn.prop( 'disabled', true );
		$status.removeClass( 'is-ok is-error' ).addClass( 'is-muted' ).text( i18n.running || 'Running…' );
		$results.empty().attr( 'hidden', true );

		$.post( ajaxUrl, {
			action: 'atlio_seo_readiness_self_test',
			nonce: nonces.selfTest
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			if ( ! res || ! res.success || ! res.data ) {
				$status.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( ( res && res.data ) || i18n.requestError || 'Request failed' );
				return;
			}
			$status.removeClass( 'is-muted is-error' ).addClass( 'is-ok' ).text( '' );

			var data = res.data;
			var results = data.results || [];
			var $list = $( '<ul class="atlio-selftest-list"></ul>' );

			results.forEach( function ( r ) {
				var pass = !! r.pass;
				var $row = $( '<li class="atlio-selftest-row"></li>' );
				$row.addClass( pass ? 'is-pass' : 'is-fail' );

				var $badge = $( '<span class="atlio-badge"></span>' )
					.addClass( pass ? 'atlio-badge--ok' : 'atlio-badge--error' )
					.text( pass ? ( i18n.pass || 'Pass' ) : ( i18n.fail || 'Fail' ) );

				var $label = $( '<strong></strong>' ).text( r.label || r.primitive || '' );
				var $detail = $( '<span class="atlio-selftest-detail"></span>' ).text( ' ' + ( r.detail || '' ) );

				$row.append( $badge ).append( ' ' ).append( $label ).append( $detail );

				if ( r.cached ) {
					$row.append(
						$( '<span class="atlio-badge atlio-badge--pending atlio-selftest-cache"></span>' )
							.text( i18n.cached || 'Served from cache' )
					);
				}
				$list.append( $row );
			} );

			$results.append( $list );
			if ( data.cache_warning ) {
				$results.append(
					$( '<p class="atlio-selftest-cachewarn"></p>' ).text( i18n.cached || 'Served from cache' )
				);
			}
			$results.removeAttr( 'hidden' );
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			$status.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( i18n.requestError || 'Request failed' );
		} );
	} );

	// ── llms.txt: generate & preview ─────────────────────────────────────
	$( '#atlio-llms-generate' ).on( 'click', function () {
		var $btn = $( this );
		var $status = $( '#atlio-llms-status' );
		var $preview = $( '#atlio-llms-preview' );

		$btn.prop( 'disabled', true );
		$status.removeClass( 'is-ok is-error' ).addClass( 'is-muted' ).text( i18n.generating || 'Generating…' );

		$.post( ajaxUrl, {
			action: 'atlio_seo_readiness_llms_preview',
			nonce: nonces.llmsPreview
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			if ( res && res.success && res.data ) {
				$preview.val( res.data.content || '' ).removeAttr( 'hidden' );
				$status.removeClass( 'is-muted is-error' ).addClass( 'is-ok' ).text( '' );
			} else {
				$status.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( ( res && res.data ) || i18n.requestError || 'Request failed' );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			$status.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( i18n.requestError || 'Request failed' );
		} );
	} );

	// ── llms.txt: publish (serve to site root) ───────────────────────────
	$( '#atlio-llms-serve' ).on( 'click', function () {
		var $btn = $( this );
		var $status = $( '#atlio-llms-status' );

		$btn.prop( 'disabled', true );
		$status.removeClass( 'is-ok is-error' ).addClass( 'is-muted' ).text( i18n.serving || 'Publishing…' );

		$.post( ajaxUrl, {
			action: 'atlio_seo_readiness_llms_serve',
			nonce: nonces.llmsServe
		}, function ( res ) {
			$btn.prop( 'disabled', false );
			if ( res && res.success ) {
				$status.removeClass( 'is-muted is-error' ).addClass( 'is-ok' ).text( i18n.served || 'Published' );
			} else {
				$status.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( ( res && res.data ) || i18n.requestError || 'Request failed' );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			$status.removeClass( 'is-muted is-ok' ).addClass( 'is-error' ).text( i18n.requestError || 'Request failed' );
		} );
	} );
} )( jQuery );
