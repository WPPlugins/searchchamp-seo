/**
 * SearchChamp SEO — SERP snippet preview controller (vanilla, no build step).
 *
 * Binds every [data-atlio-serp] preview to its title/description/slug inputs and
 * re-renders live as the user types. Purely presentational — no scoring, no
 * network calls. Desktop/mobile toggle just swaps a CSS class; both views
 * reflect the same effective meta.
 *
 * Also drives optional row-expand toggles ([data-atlio-serp-toggle]) used by the
 * Bulk Meta editor so a preview can be shown/hidden per row.
 */
( function () {
	'use strict';

	function truncate( value, max ) {
		value = String( value == null ? '' : value ).trim();
		if ( value.length <= max ) {
			return value;
		}
		return value.slice( 0, max - 1 ).replace( /\s+$/, '' ) + '…';
	}

	function displayUrl( base, slug ) {
		var host = '';
		var path = '';
		try {
			var u = new URL( base );
			host = u.hostname;
			path = u.pathname;
		} catch ( e ) {
			return base;
		}
		var segments = path.split( '/' ).filter( Boolean );
		if ( slug ) {
			if ( segments.length ) {
				segments[ segments.length - 1 ] = slug;
			} else {
				segments.push( slug );
			}
		}
		return segments.length ? host + ' › ' + segments.join( ' › ' ) : host;
	}

	function initPreview( root ) {
		if ( root.__atlioSerpInit ) {
			return;
		}
		root.__atlioSerpInit = true;

		var scopeSelector = root.getAttribute( 'data-scope-selector' ) || '';
		var scope;
		if ( scopeSelector ) {
			scope = document.querySelector( scopeSelector ) || document;
		} else if ( root.getAttribute( 'data-scope' ) === 'row' ) {
			scope = root.closest( 'tr' ) || document;
		} else {
			scope = document;
		}

		var titleSel = root.getAttribute( 'data-title-input' ) || '';
		var descSel  = root.getAttribute( 'data-desc-input' ) || '';
		var slugSel  = root.getAttribute( 'data-slug-input' ) || '';
		var fallback = root.getAttribute( 'data-fallback-title' ) || '';
		var baseUrl  = root.getAttribute( 'data-base-url' ) || '';

		var titleInput = titleSel ? scope.querySelector( titleSel ) : null;
		var descInput  = descSel ? scope.querySelector( descSel ) : null;
		var slugInput  = slugSel ? scope.querySelector( slugSel ) : null;

		var titleEl = root.querySelector( '[data-atlio-serp-title]' );
		var descEl  = root.querySelector( '[data-atlio-serp-desc]' );
		var urlEl   = root.querySelector( '[data-atlio-serp-url]' );

		function render() {
			var mobile = root.classList.contains( 'is-mobile' );
			var titleVal = ( titleInput && titleInput.value.trim() ) || fallback;
			var descVal  = descInput ? descInput.value.trim() : '';
			var slugVal  = slugInput ? slugInput.value.trim() : '';

			if ( titleEl ) {
				titleEl.textContent = truncate( titleVal, mobile ? 58 : 60 );
			}
			if ( descEl ) {
				descEl.textContent = truncate( descVal, mobile ? 120 : 160 );
			}
			if ( urlEl ) {
				urlEl.textContent = displayUrl( baseUrl, slugVal );
			}
		}

		[ titleInput, descInput, slugInput ].forEach( function ( input ) {
			if ( input ) {
				input.addEventListener( 'input', render );
			}
		} );

		root.querySelectorAll( '[data-atlio-serp-device]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var mobile = btn.getAttribute( 'data-atlio-serp-device' ) === 'mobile';
				root.classList.toggle( 'is-mobile', mobile );
				root.classList.toggle( 'is-desktop', ! mobile );
				root.querySelectorAll( '[data-atlio-serp-device]' ).forEach( function ( b ) {
					b.classList.toggle( 'active', b === btn );
				} );
				render();
			} );
		} );

		render();
	}

	function initToggles() {
		document.querySelectorAll( '[data-atlio-serp-toggle]' ).forEach( function ( btn ) {
			if ( btn.__atlioSerpToggle ) {
				return;
			}
			btn.__atlioSerpToggle = true;
			btn.addEventListener( 'click', function () {
				var targetSel = btn.getAttribute( 'data-atlio-serp-toggle' );
				var target = targetSel ? document.querySelector( targetSel ) : null;
				if ( ! target ) {
					return;
				}
				var show = target.hasAttribute( 'hidden' );
				if ( show ) {
					target.removeAttribute( 'hidden' );
				} else {
					target.setAttribute( 'hidden', '' );
				}
				btn.setAttribute( 'aria-expanded', show ? 'true' : 'false' );
			} );
		} );
	}

	function initAll() {
		document.querySelectorAll( '[data-atlio-serp]' ).forEach( initPreview );
		initToggles();
	}

	if ( document.readyState !== 'loading' ) {
		initAll();
	} else {
		document.addEventListener( 'DOMContentLoaded', initAll );
	}
	document.addEventListener( 'atlio:serp:refresh', initAll );
	window.atlioSerpInit = initAll;
} )();
