/**
 * SearchChamp SEO — Bulk Meta editor controller.
 *
 * Replaces the previously-inline <script> at the foot of
 * AtlioSEO_Meta_Editor::render_page() (wordpress.org review round 1, item 2).
 * The nonce, the ajax URL and every user-facing string now arrive through the
 * localized `AtlioSEOBulkMeta` object.
 *
 * NOTE: the workspace API key is deliberately NOT exposed to the browser. All
 * AI generation runs server-side via the atlio_gen_meta admin-ajax handler
 * (which holds the credential), mirroring class-page-issues.php.
 */
( function ( $ ) {
	'use strict';

	var table = $( '#atlio-bulk-meta-table' );
	if ( ! table.length ) {
		return;
	}

	var cfg = window.AtlioSEOBulkMeta || {};
	var i18n = cfg.i18n || {};
	var nonce = cfg.nonce || '';
	var ajaxUrl = cfg.ajaxUrl || window.ajaxurl;

	function getRow( el ) {
		return $( el ).closest( 'tr' );
	}

	function setStatus( row, info, color ) {
		// `info` is the object from statusFromValues (or a {label} for transient
		// states like Saving…). Set BOTH the visible label and the
		// machine-readable data-status enum so filtering is locale-safe.
		var span = row.find( '.atlio-status' );
		span.text( info.label ).css( 'color', color || info.color || '' );
		if ( info.status ) {
			span.attr( 'data-status', info.status );
		}
	}

	function statusFromValues( kw, title, desc ) {
		var score = ( kw.trim().length > 0 ? 1 : 0 ) +
			( title.trim().length > 0 ? 1 : 0 ) +
			( desc.trim().length > 0 ? 1 : 0 );

		return {
			status: score === 3 ? 'complete' : ( score > 0 ? 'partial' : 'empty' ),
			label: score === 3 ? i18n.complete : ( score > 0 ? i18n.partial : i18n.missing ),
			color: score === 3 ? '#22c55e' : ( score > 0 ? '#f59e0b' : '#ef4444' ),
		};
	}

	// ── Dirty tracking: enable Save on any field change ───────────────────
	table.on( 'input', '.atlio-meta-input', function () {
		getRow( this ).find( '.atlio-save-btn' ).prop( 'disabled', false ).text( i18n.save );
	} );

	// ── Save ──────────────────────────────────────────────────────────────
	function saveRow( row, onDone ) {
		var keyword = row.find( '.atlio-keyword' ).val();
		var title = row.find( '.atlio-title' ).val();
		var desc = row.find( '.atlio-desc' ).val();
		var btn = row.find( '.atlio-save-btn' );

		btn.prop( 'disabled', true ).text( '…' );
		setStatus( row, { label: i18n.saving }, '#888' );

		$.post( ajaxUrl, {
			action: 'atlio_save_meta',
			nonce: nonce,
			post_id: row.data( 'post-id' ),
			keyword: keyword,
			title: title,
			desc: desc,
		}, function ( res ) {
			var s = statusFromValues( keyword, title, desc );
			setStatus(
				row,
				res.success ? s : { label: i18n.error, status: 'error' },
				res.success ? s.color : '#ef4444'
			);
			btn.prop( 'disabled', true ).text( i18n.saved );
			if ( onDone ) {
				onDone( res.success );
			}
		} ).fail( function () {
			setStatus( row, { label: i18n.error, status: 'error' }, '#ef4444' );
			btn.prop( 'disabled', false ).text( i18n.save );
			if ( onDone ) {
				onDone( false );
			}
		} );
	}

	table.on( 'click', '.atlio-save-btn', function () {
		saveRow( getRow( this ) );
	} );

	// ── Char counter ──────────────────────────────────────────────────────
	table.on( 'input', '.atlio-title, .atlio-desc', function () {
		var max = $( this ).is( '.atlio-title' ) ? 60 : 160;
		var len = $( this ).val().length;
		$( this ).next( '.atlio-char-hint' )
			.text( len + '/' + max )
			.css( 'color', len > max ? '#ef4444' : '#888' );
	} );

	// ── AI generation ─────────────────────────────────────────────────────
	function callRowAjax( row, onSuccess, onFail ) {
		$.post( ajaxUrl, {
			action: 'atlio_gen_meta',
			nonce: nonce,
			post_id: row.data( 'post-id' ),
			title: row.find( '.atlio-gen-btn' ).data( 'post-title' ),
			keyword: row.find( '.atlio-keyword' ).val(),
		}, function ( res ) {
			if ( res.success && res.data ) {
				onSuccess( res.data );
			} else {
				onFail();
			}
		} ).fail( onFail );
	}

	function applyToRow( row, data, field ) {
		var k = data.focus_keyword || '';
		var t = data.meta_title || '';
		var d = data.meta_description || '';
		var kwField = row.find( '.atlio-keyword' );
		var tField = row.find( '.atlio-title' );
		var dField = row.find( '.atlio-desc' );
		var changed = false;

		if ( ! field || field === 'keyword' ) {
			if ( k && ( field || ! kwField.val() ) ) {
				kwField.val( k );
				changed = true;
			}
		}
		if ( ! field || field === 'title' ) {
			if ( t && ( field || ! tField.val() ) ) {
				tField.val( t );
				tField.siblings( '.atlio-char-hint' ).text( t.length + '/60' );
				changed = true;
			}
		}
		if ( ! field || field === 'desc' ) {
			if ( d && ( field || ! dField.val() ) ) {
				dField.val( d );
				dField.siblings( '.atlio-char-hint' ).text( d.length + '/160' );
				changed = true;
			}
		}
		if ( changed ) {
			row.find( '.atlio-save-btn' ).prop( 'disabled', false ).text( i18n.save );
		}

		var s = statusFromValues( kwField.val(), tField.val(), dField.val() );
		setStatus( row, s, s.color );
	}

	function genRow( row, onDone ) {
		var btn = row.find( '.atlio-gen-btn' );
		btn.text( '…' ).prop( 'disabled', true );
		setStatus( row, { label: i18n.generating }, '#888' );

		callRowAjax( row, function ( data ) {
			btn.text( i18n.ai ).prop( 'disabled', false );
			applyToRow( row, data, null );
			if ( onDone ) {
				onDone( true );
			}
		}, function () {
			btn.text( i18n.ai ).prop( 'disabled', false );
			setStatus( row, { label: i18n.genFailed, status: 'error' }, '#ef4444' );
			if ( onDone ) {
				onDone( false );
			}
		} );
	}

	function genField( row, field ) {
		var fieldBtn = row.find( '.atlio-gen-field-btn[data-field="' + field + '"]' );
		fieldBtn.text( '…' ).prop( 'disabled', true );
		callRowAjax( row, function ( data ) {
			fieldBtn.text( '✨' ).prop( 'disabled', false );
			applyToRow( row, data, field );
		}, function () {
			fieldBtn.text( '✨' ).prop( 'disabled', false );
		} );
	}

	table.on( 'click', '.atlio-gen-btn', function () {
		genRow( getRow( this ) );
	} );

	table.on( 'click', '.atlio-gen-field-btn', function () {
		genField( getRow( this ), $( this ).data( 'field' ) );
	} );

	// ── Selection ─────────────────────────────────────────────────────────
	function updateSelectedBtn() {
		var n = $( '.atlio-row-check:checked' ).length;
		$( '#atlio-gen-selected-btn' ).toggle( n > 0 ).text( n > 0 ? i18n.generateSelected + ' (' + n + ')' : '' );
	}

	$( '#atlio-select-all' ).on( 'change', function () {
		$( '.atlio-row-check' ).prop( 'checked', this.checked );
		updateSelectedBtn();
	} );

	table.on( 'change', '.atlio-row-check', function () {
		var all = $( '.atlio-row-check' ).length;
		var checked = $( '.atlio-row-check:checked' ).length;
		$( '#atlio-select-all' )
			.prop( 'indeterminate', checked > 0 && checked < all )
			.prop( 'checked', checked === all );
		updateSelectedBtn();
	} );

	// ── Bulk generate (sequential) ────────────────────────────────────────
	function runBulk( rows ) {
		if ( ! rows || ! rows.length ) {
			return;
		}
		var total = rows.length;
		var progress = $( '#atlio-bulk-progress' );
		$( '#atlio-gen-all-btn, #atlio-gen-selected-btn' ).prop( 'disabled', true );

		function next( idx ) {
			if ( idx >= rows.length ) {
				$( '#atlio-gen-all-btn, #atlio-gen-selected-btn' ).prop( 'disabled', false );
				progress.text( '' );
				return;
			}
			progress.text( ( idx + 1 ) + '/' + total );
			genRow( $( rows[ idx ] ), function () {
				next( idx + 1 );
			} );
		}
		next( 0 );
	}

	$( '#atlio-gen-all-btn' ).on( 'click', function () {
		// All rows that don't already have Complete status.
		runBulk( table.find( 'tbody tr[data-post-id]' ).filter( function () {
			return $( this ).find( '.atlio-status' ).attr( 'data-status' ) !== 'complete';
		} ) );
	} );

	$( '#atlio-gen-selected-btn' ).on( 'click', function () {
		runBulk( table.find( 'tbody tr[data-post-id]' ).filter( function () {
			return $( this ).find( '.atlio-row-check' ).is( ':checked' );
		} ) );
	} );
} )( jQuery );
