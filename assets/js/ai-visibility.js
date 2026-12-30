/**
 * SearchChamp SEO — AI Visibility page controller.
 *
 * Progressive enhancement only: the window <select> and Refresh button already
 * work as a plain GET form (no-JS fallback). This just auto-submits the form
 * when the window changes so the picker feels instant. No inline handlers — the
 * page enqueues this file; all behaviour is bound here.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		var windowSelect = document.querySelector( '[data-testid="atlio-av-window"]' );
		if ( ! windowSelect ) {
			return;
		}

		windowSelect.addEventListener( 'change', function () {
			var form = windowSelect.closest( 'form' );
			if ( form ) {
				form.submit();
			}
		} );
	} );
}() );
