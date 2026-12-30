/**
 * SearchChamp SEO — classic-editor meta box controller.
 *
 * Replaces the previously-inline <script> in AtlioSEO_Meta::render_meta_box()
 * (wordpress.org review round 1, item 2). Everything that used to be
 * interpolated by PHP now arrives through the localized `AtlioSEOMetaBox`
 * object, except the post id, which the meta box carries as a data-attribute on
 * its own wrapper — the same pattern the Page Issues panel already used.
 *
 * The whole controller is a no-op when the meta box is absent (block editor,
 * an unsupported post type), so the file is safe to enqueue for the post
 * editor screen as a whole.
 */
( function () {
	'use strict';

	var root = document.querySelector( '.atlio-seo-meta-box[data-post-id]' );
	if ( ! root ) {
		return;
	}

	var cfg = window.AtlioSEOMetaBox || {};
	var i18n = cfg.i18n || {};
	var ajaxUrl = cfg.ajaxUrl || window.ajaxurl;
	var nonce = cfg.nonce || '';
	var postId = parseInt( root.getAttribute( 'data-post-id' ), 10 ) || 0;

	// ── Character counters ────────────────────────────────────────────────
	function updateCharCount( fieldId, max ) {
		var field = document.getElementById( fieldId );
		// Scoped to .atlio-char-count on purpose: the per-field AI buttons in the
		// same box also carry data-field, and an unscoped selector would retarget
		// the counter at a button the moment either set of values changed.
		var counter = document.querySelector( '.atlio-char-count[data-field="' + fieldId + '"]' );
		if ( ! field || ! counter ) {
			return;
		}
		function update() {
			var len = field.value.length;
			counter.textContent = ( i18n.charCount || '%1$d / %2$d characters' )
				.replace( '%1$d', len )
				.replace( '%2$d', max );
			counter.style.color = len > max ? '#cc0000' : '';
		}
		field.addEventListener( 'input', update );
		update();
	}
	updateCharCount( 'atlio_seo_title', 60 );
	updateCharCount( 'atlio_seo_description', 160 );

	// ── Dirty tracking: enable Save on any field change ───────────────────
	[ 'atlio_seo_keyword', 'atlio_seo_title', 'atlio_seo_description' ].forEach( function ( id ) {
		var f = document.getElementById( id );
		if ( ! f ) {
			return;
		}
		f.addEventListener( 'input', function () {
			var btn = document.getElementById( 'atlio-seo-save-btn' );
			if ( btn ) {
				btn.disabled = false;
				btn.textContent = i18n.save;
			}
		} );
	} );

	// ── Save SEO Fields ───────────────────────────────────────────────────
	var saveBtn = document.getElementById( 'atlio-seo-save-btn' );
	var statusEl = document.getElementById( 'atlio-gen-ai-status' );

	if ( saveBtn ) {
		saveBtn.addEventListener( 'click', function () {
			var kw = ( document.getElementById( 'atlio_seo_keyword' ) || {} ).value || '';
			var title = ( document.getElementById( 'atlio_seo_title' ) || {} ).value || '';
			var desc = ( document.getElementById( 'atlio_seo_description' ) || {} ).value || '';

			saveBtn.disabled = true;
			saveBtn.textContent = i18n.saving;
			if ( statusEl ) {
				statusEl.textContent = '';
			}

			var fd = new FormData();
			fd.append( 'action', 'atlio_save_meta' );
			fd.append( 'nonce', nonce );
			fd.append( 'post_id', postId );
			fd.append( 'keyword', kw );
			fd.append( 'title', title );
			fd.append( 'desc', desc );

			fetch( ajaxUrl, { method: 'POST', body: fd } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( data ) {
					if ( data && data.success ) {
						saveBtn.textContent = i18n.saved;
						saveBtn.disabled = true;
						return;
					}
					saveBtn.textContent = i18n.save;
					saveBtn.disabled = false;
					if ( statusEl ) {
						statusEl.textContent = i18n.saveFailed;
						statusEl.style.color = '#cc0000';
					}
				} )
				.catch( function () {
					saveBtn.textContent = i18n.save;
					saveBtn.disabled = false;
					if ( statusEl ) {
						statusEl.textContent = i18n.saveFailed;
						statusEl.style.color = '#cc0000';
					}
				} );
		} );
	}

	// ── AI generation (server-side; the credential never reaches the browser) ──
	function callAjax( onSuccess, onError ) {
		var title = ( document.getElementById( 'title' ) || {} ).value || document.title;
		var kw = ( document.getElementById( 'atlio_seo_keyword' ) || {} ).value || '';
		var fd = new FormData();
		fd.append( 'action', 'atlio_gen_meta' );
		fd.append( 'nonce', nonce );
		fd.append( 'post_id', postId );
		fd.append( 'title', title );
		fd.append( 'keyword', kw );

		return fetch( ajaxUrl, { method: 'POST', body: fd } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( data ) {
				if ( data && data.success ) {
					onSuccess( data.data );
				} else {
					onError( i18n.genError + ' ' + ( ( data && data.data ) || i18n.genUnknown ) );
				}
			} )
			.catch( function () {
				onError( i18n.genRequestFailed );
			} );
	}

	function applyField( data, field, forceOverwrite ) {
		var kwField = document.getElementById( 'atlio_seo_keyword' );
		var tfField = document.getElementById( 'atlio_seo_title' );
		var dfField = document.getElementById( 'atlio_seo_description' );
		var d = data || {};

		if ( field === 'keyword' || ( ! field && d.focus_keyword ) ) {
			if ( kwField && d.focus_keyword && ( forceOverwrite || ! kwField.value ) ) {
				kwField.value = d.focus_keyword;
				kwField.dispatchEvent( new Event( 'input' ) );
			}
		}
		if ( field === 'title' || ( ! field && d.meta_title ) ) {
			if ( tfField && d.meta_title && ( forceOverwrite || ! tfField.value ) ) {
				tfField.value = d.meta_title;
				tfField.dispatchEvent( new Event( 'input' ) );
			}
		}
		if ( field === 'description' || ( ! field && d.meta_description ) ) {
			if ( dfField && d.meta_description && ( forceOverwrite || ! dfField.value ) ) {
				dfField.value = d.meta_description;
				dfField.dispatchEvent( new Event( 'input' ) );
			}
		}
	}

	var genAllBtn = document.getElementById( 'atlio-gen-ai-btn' );
	if ( genAllBtn ) {
		genAllBtn.addEventListener( 'click', function () {
			genAllBtn.disabled = true;
			if ( statusEl ) {
				statusEl.textContent = i18n.generating;
				statusEl.style.color = '#757575';
			}
			callAjax(
				function ( d ) {
					applyField( d, null, false );
					if ( statusEl ) {
						statusEl.textContent = i18n.generated;
						statusEl.style.color = '#0d9488';
					}
					genAllBtn.disabled = false;
				},
				function ( msg ) {
					if ( statusEl ) {
						statusEl.textContent = msg;
						statusEl.style.color = '#cc0000';
					}
					genAllBtn.disabled = false;
				}
			);
		} );
	}

	document.querySelectorAll( '.atlio-gen-field-btn' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var field = btn.dataset.field;
			var origText = btn.textContent;
			btn.disabled = true;
			btn.textContent = '…';
			callAjax(
				function ( d ) {
					applyField( d, field, true );
					btn.textContent = origText;
					btn.disabled = false;
				},
				function () {
					btn.textContent = origText;
					btn.disabled = false;
				}
			);
		} );
	} );
} )();
