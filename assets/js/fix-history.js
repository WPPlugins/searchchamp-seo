/**
 * Fix History — reversible undo controller (chunk 12).
 *
 * Wires the per-row "Undo" button to the atlio_seo_undo_fix AJAX action, which
 * restores the value the field held BEFORE the fix, LOCALLY (this plugin owns the
 * captured pre-fix value) and host-aware — the opposite of the platform rollback
 * route, which validates a wp_publish_history UUID and 400s a meta fix's id. The
 * button carries the fix-history row id in data-row-id. No inline script; all data
 * arrives via the localized AtlioSEOFixHistory object. Undo is always reversible.
 */
( function () {
	'use strict';

	var cfg = window.AtlioSEOFixHistory || {};
	var i18n = cfg.i18n || {};

	function onClick( e ) {
		var btn = e.currentTarget;
		var rowId = btn.getAttribute( 'data-row-id' ) || '';
		if ( ! rowId ) {
			return;
		}
		if ( ! window.confirm( i18n.confirm || 'Undo this change?' ) ) {
			return;
		}

		var status = document.createElement( 'span' );
		status.className = 'atlio-inline-status';
		status.setAttribute( 'role', 'status' );
		status.textContent = i18n.undoing || 'Undoing…';
		btn.parentNode.appendChild( status );
		btn.disabled = true;

		var body = new window.URLSearchParams();
		body.append( 'action', cfg.action || 'atlio_seo_undo_fix' );
		body.append( 'nonce', cfg.nonce || '' );
		body.append( 'row_id', rowId );

		window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( res ) {
			return res.json();
		} ).then( function ( json ) {
			if ( json && json.success ) {
				status.textContent = i18n.undone || 'Reverted ✓';
				btn.setAttribute( 'aria-disabled', 'true' );
			} else {
				var msg = ( json && json.data && json.data.message ) ? json.data.message : ( i18n.failed || 'Undo failed' );
				status.textContent = msg;
				btn.disabled = false;
			}
		} ).catch( function () {
			status.textContent = i18n.reqError || 'Request error';
			btn.disabled = false;
		} );
	}

	function init() {
		var buttons = document.querySelectorAll( '.atlio-fix-undo' );
		for ( var i = 0; i < buttons.length; i++ ) {
			buttons[ i ].addEventListener( 'click', onClick );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
