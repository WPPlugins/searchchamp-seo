/**
 * SearchChamp SEO — Page Issues panel controller.
 *
 * Replaces the previously-inline <script> in AtlioSEO_Page_Issues::render()
 * (wordpress.org review round 1, item 2). The nonce and every user-facing
 * string now arrive through the localized `AtlioSEOPageIssues` object; the post
 * id continues to ride on the panel's own data-attribute.
 *
 * The panel only becomes interactive when the site is connected AND the post is
 * published — otherwise render() emits a short explanatory paragraph and none
 * of the controls below exist. Every lookup is therefore guarded, and the whole
 * controller no-ops when the interactive markup is absent.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'atlio-page-issues' );
	if ( ! root ) {
		return;
	}

	var statusEl = document.getElementById( 'atlio-page-issues-status' );
	var actionsEl = document.getElementById( 'atlio-page-issues-actions' );
	var listEl = document.getElementById( 'atlio-page-issues-list' );
	var fixBtn = document.getElementById( 'atlio-fix-meta-btn' );
	var refreshBtn = document.getElementById( 'atlio-issues-refresh-btn' );
	var fixStatus = document.getElementById( 'atlio-fix-meta-status' );
	var ogBtn = document.getElementById( 'atlio-fix-ogimage-btn' );
	var ogStatus = document.getElementById( 'atlio-ogimage-status' );
	var rescanBtn = document.getElementById( 'atlio-rescan-btn' );
	var rescanStatus = document.getElementById( 'atlio-rescan-status' );

	// Not connected, or not published: the panel is a static message.
	if ( ! statusEl || ! actionsEl || ! listEl || ! fixBtn || ! refreshBtn ) {
		return;
	}

	var cfg = window.AtlioSEOPageIssues || {};
	var T = cfg.i18n || {};
	var ajaxUrl = cfg.ajaxUrl || window.ajaxurl;
	var nonce = cfg.nonce || '';
	var postId = parseInt( root.getAttribute( 'data-post-id' ), 10 ) || 0;

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s === null || s === undefined ? '' : String( s );
		return d.innerHTML;
	}

	function render( data ) {
		listEl.innerHTML = '';
		if ( ! data || ! data.has_audit ) {
			statusEl.textContent = T.noAudit;
			actionsEl.style.display = '';
			fixBtn.style.display = 'none';
			return;
		}

		var issues = data.issues || [];
		if ( ! issues.length ) {
			statusEl.textContent = T.none;
			statusEl.style.color = '#0d9488';
			actionsEl.style.display = '';
			fixBtn.style.display = 'none';
			return;
		}

		statusEl.textContent = issues.length + ' ' + T.count;
		statusEl.style.color = '';
		actionsEl.style.display = '';

		var hasMetaFix = false;
		var hasOgImage = false;

		issues.forEach( function ( it ) {
			var sev = it.severity || 'info';
			if ( sev !== 'critical' && sev !== 'warn' && sev !== 'info' ) {
				sev = 'info';
			}
			// "AI Fix" writes only the meta title + description — NOT Open Graph /
			// og:image (which needs a share image). Guard here too so the button
			// never promises a fix it can't deliver, even if the API's
			// meta_fixable flag is broad.
			var fixable = !! it.meta_fixable && String( it.issue_type || '' ).indexOf( 'og' ) === -1;
			if ( fixable ) {
				hasMetaFix = true;
			}
			if ( String( it.issue_type || '' ).indexOf( 'og_image' ) !== -1 ) {
				hasOgImage = true;
			}

			var li = document.createElement( 'li' );
			li.className = 'sev-' + sev;
			var html = '<span class="atlio-issue-sev sev-' + sev + '">' + esc( sev ) + '</span>' +
				'<span class="atlio-issue-title">' + esc( it.title || it.issue_type ) + '</span>' +
				( fixable ? '<span class="atlio-issue-meta-tag">' + esc( T.aiFixable ) + '</span>' : '' );
			if ( it.description ) {
				html += '<p class="atlio-issue-desc">' + esc( it.description ) + '</p>';
			}
			if ( it.ai_fix_suggestion ) {
				html += '<p class="atlio-issue-fix">→ ' + esc( it.ai_fix_suggestion ) + '</p>';
			}
			li.innerHTML = html;
			listEl.appendChild( li );
		} );

		fixBtn.style.display = hasMetaFix ? '' : 'none';
		if ( ogBtn ) {
			ogBtn.style.display = hasOgImage ? '' : 'none';
		}
	}

	function post( action, extra ) {
		var fd = new FormData();
		fd.append( 'action', action );
		fd.append( 'nonce', nonce );
		fd.append( 'post_id', postId );
		Object.keys( extra || {} ).forEach( function ( k ) {
			fd.append( k, extra[ k ] );
		} );
		return fetch( ajaxUrl, { method: 'POST', body: fd } ).then( function ( r ) {
			return r.json();
		} );
	}

	function fetchIssues() {
		statusEl.textContent = T.loading;
		statusEl.style.color = '';
		listEl.innerHTML = '';
		post( 'atlio_page_issues' )
			.then( function ( res ) {
				if ( res && res.success ) {
					render( res.data );
					return;
				}
				statusEl.textContent = T.failed + ( res && res.data ? ' (' + esc( res.data ) + ')' : '' );
				actionsEl.style.display = '';
			} )
			.catch( function () {
				statusEl.textContent = T.failed;
				actionsEl.style.display = '';
			} );
	}

	// ── AI Fix meta issues ────────────────────────────────────────────────
	fixBtn.addEventListener( 'click', function () {
		fixBtn.disabled = true;
		fixStatus.textContent = T.fixing;
		fixStatus.style.color = '#757575';

		post( 'atlio_fix_meta' )
			.then( function ( res ) {
				if ( res && res.success ) {
					// The fix is applied locally; the server audit won't change until
					// it re-runs, so we DON'T re-fetch (that would show the same list
					// and read as "nothing happened"). Persist a clear confirmation
					// and retire the button instead.
					var target = res.data && res.data.target ? String( res.data.target ) : '';
					fixStatus.textContent = target ? T.fixedTpl.replace( '%s', target ) : T.fixedFallback;
					fixStatus.style.color = '#0d9488';
					fixBtn.style.display = 'none';
					return;
				}
				fixBtn.disabled = false;
				fixStatus.textContent = T.fixFail + ( res && res.data ? ': ' + esc( res.data ) : '' );
				fixStatus.style.color = '#cc0000';
			} )
			.catch( function () {
				fixBtn.disabled = false;
				fixStatus.textContent = T.fixFail;
				fixStatus.style.color = '#cc0000';
			} );
	} );

	// ── Re-run audit for this page (poll to completion) ───────────────────
	function pollRun( runId, attempt ) {
		if ( attempt > 36 ) { // ~3 min at 5s
			rescanStatus.textContent = T.rescanSlow;
			rescanStatus.style.color = '#b45309';
			rescanBtn.disabled = false;
			return;
		}

		post( 'atlio_run_status', { run_id: runId } )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					setTimeout( function () {
						pollRun( runId, attempt + 1 );
					}, 5000 );
					return;
				}
				var st = res.data || {};
				if ( ! st.terminal ) {
					rescanStatus.textContent = T.rescanRunning;
					setTimeout( function () {
						pollRun( runId, attempt + 1 );
					}, 5000 );
					return;
				}
				if ( st.status === 'completed' || st.status === 'partial' ) {
					rescanStatus.textContent = T.rescanDone;
					rescanStatus.style.color = '#0d9488';
					rescanBtn.disabled = false;
					setTimeout( fetchIssues, 1200 );
					return;
				}
				rescanStatus.textContent = T.rescanFailed;
				rescanStatus.style.color = '#cc0000';
				rescanBtn.disabled = false;
			} )
			.catch( function () {
				setTimeout( function () {
					pollRun( runId, attempt + 1 );
				}, 5000 );
			} );
	}

	if ( rescanBtn && rescanStatus ) {
		rescanBtn.addEventListener( 'click', function () {
			if ( ! window.confirm( T.rescanConfirm ) ) {
				return;
			}
			rescanBtn.disabled = true;
			rescanStatus.style.color = '#757575';
			rescanStatus.textContent = T.rescanQueued;

			post( 'atlio_rescan_page' )
				.then( function ( res ) {
					if ( res && res.success && res.data && res.data.run_id ) {
						pollRun( res.data.run_id, 0 );
						return;
					}
					rescanBtn.disabled = false;
					rescanStatus.textContent = res && res.data ? esc( res.data ) : T.rescanFailed;
					rescanStatus.style.color = '#cc0000';
				} )
				.catch( function () {
					rescanBtn.disabled = false;
					rescanStatus.textContent = T.rescanFailed;
					rescanStatus.style.color = '#cc0000';
				} );
		} );
	}

	// ── Set OG image ──────────────────────────────────────────────────────
	if ( ogBtn && ogStatus ) {
		ogBtn.addEventListener( 'click', function () {
			ogBtn.disabled = true;
			ogStatus.style.color = '#757575';
			ogStatus.textContent = T.ogSetting;

			post( 'atlio_fix_og_image' )
				.then( function ( res ) {
					ogBtn.disabled = false;
					if ( res && res.success ) {
						ogStatus.textContent = T.ogSet;
						ogStatus.style.color = '#0d9488';
						setTimeout( fetchIssues, 1200 );
						return;
					}
					var reason = res && res.data && res.data.reason ? res.data.reason : '';
					ogStatus.textContent = reason === 'no_image' ? T.ogNoImage : T.ogFail;
					ogStatus.style.color = '#cc0000';
				} )
				.catch( function () {
					ogBtn.disabled = false;
					ogStatus.textContent = T.ogFail;
					ogStatus.style.color = '#cc0000';
				} );
		} );
	}

	refreshBtn.addEventListener( 'click', fetchIssues );
	fetchIssues();
} )();
