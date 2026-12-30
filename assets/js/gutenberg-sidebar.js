/**
 * SearchChamp SEO — Gutenberg Sidebar (vanilla JS, no build step required).
 *
 * Loaded only when the compiled build/gutenberg-sidebar.js is absent.
 * Uses wp.element.createElement instead of JSX.
 *
 * SECURITY: this script NEVER receives the workspace API key. All AI/score
 * calls go through the plugin's admin-ajax handlers (atlio_gutenberg_score /
 * atlio_gutenberg_ai_meta), which hold the credential server-side — mirroring
 * class-page-issues.php. atlioSeoData carries only ajaxUrl + nonce + hasKey.
 */
(function () {
	var el                    = wp.element.createElement;
	var Fragment              = wp.element.Fragment;
	var useState              = wp.element.useState;
	var registerPlugin        = wp.plugins.registerPlugin;
	var PluginSidebar         = wp.editPost.PluginSidebar;
	var PluginSidebarMoreMenuItem = wp.editPost.PluginSidebarMoreMenuItem;
	var useSelect             = wp.data.useSelect;
	var useDispatch           = wp.data.useDispatch;
	var PanelBody             = wp.components.PanelBody;
	var TextControl           = wp.components.TextControl;
	var TextareaControl       = wp.components.TextareaControl;
	var Button                = wp.components.Button;
	var Notice                = wp.components.Notice;
	var Spinner               = wp.components.Spinner;

	// i18n. The `wp-i18n` dependency is declared by class-gutenberg.php's enqueue and
	// the handle is registered for translations via wp_set_script_translations(), so
	// every string below is extractable by `wp i18n make-pot` and resolvable from a
	// locale's JSON catalogue.
	//
	// The text domain is written out as the LITERAL 'searchchamp-seo' at every call
	// site, never hoisted into a `var DOMAIN`. make-pot resolves the domain argument
	// statically and silently drops any call whose domain it cannot read — so a
	// tidy-looking constant would put all ~27 of these strings back exactly where
	// spec-010 found them: absent from the catalogue and untranslatable, with no
	// error. Measured, not assumed. Pinned by GutenbergSidebarI18nTest.
	var __      = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	// Character budgets for the meta fields, shared by the labels and the hints so
	// a limit and the copy describing it can never drift apart.
	var TITLE_MAX      = 60;
	var TITLE_MIN      = 30;
	var TITLE_AIM_LOW  = 50;
	var DESC_MAX       = 160;
	var DESC_MIN       = 120;
	var DESC_AIM_LOW   = 150;

	var atlioSeo = window.atlioSeoData || {};

	// ── SERP preview helpers (preview-only: no scoring) ──────────────────────
	function serpTruncate( value, max ) {
		value = String( value == null ? '' : value ).trim();
		return value.length <= max ? value : value.slice( 0, max - 1 ).replace( /\s+$/, '' ) + '…';
	}
	function serpDisplayUrl( base, slug ) {
		var host = '';
		var path = '';
		try {
			var u = new URL( base );
			host = u.hostname;
			path = u.pathname;
		} catch ( e ) {
			return base || '';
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

	// ── Server-side AJAX bridge ──────────────────────────────────────────────
	// POSTs to admin-ajax with the plugin nonce; the handler calls the SearchChamp
	// API with the server-held key and returns the WP { success, data } envelope.
	function postAjax( action, fields ) {
		var fd = new FormData();
		fd.append( 'action', action );
		fd.append( 'nonce', atlioSeo.nonce || '' );
		Object.keys( fields ).forEach( function ( k ) {
			fd.append( k, fields[ k ] == null ? '' : String( fields[ k ] ) );
		} );
		return fetch( atlioSeo.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success ) { return res.data || {}; }
				throw new Error( ( res && res.data ) ? String( res.data ) : __( 'Request failed', 'searchchamp-seo' ) );
			} );
	}

	function AtlioSeoPanel() {
		var postContent = useSelect( function ( s ) {
			return s( 'core/editor' ).getEditedPostContent();
		} );
		var postTitle = useSelect( function ( s ) {
			return s( 'core/editor' ).getEditedPostAttribute( 'title' ) || '';
		} );
		var meta = useSelect( function ( s ) {
			return s( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {};
		} );
		var permalink = useSelect( function ( s ) {
			var ed = s( 'core/editor' );
			return ( ed && ed.getPermalink ) ? ( ed.getPermalink() || '' ) : '';
		} );
		var slug = useSelect( function ( s ) {
			return s( 'core/editor' ).getEditedPostAttribute( 'slug' ) || '';
		} );
		var editPost = useDispatch( 'core/editor' ).editPost;

		var deviceState = useState( 'desktop' );
		var device      = deviceState[0];
		var setDevice   = deviceState[1];

		// Host-aware fallback: on a Yoast / Rank Math / AIOSEO / SEOPress site the
		// effective title/description/keyword live in the host's meta keys, not the
		// block editor's `_atlio_seo_*` meta — so seed the display from the
		// server-computed effective values when our own meta is empty. This makes the
		// sidebar match the classic meta box / Bulk editor instead of showing blanks.
		var effective = atlioSeo.effective || {};
		var keyword   = meta._atlio_seo_keyword     || effective._atlio_seo_keyword     || '';
		var metaTitle = meta._atlio_seo_title        || effective._atlio_seo_title        || '';
		var metaDesc  = meta._atlio_seo_description  || effective._atlio_seo_description  || '';

		var scoreState   = useState( { score: null, loading: false, error: null } );
		var state        = scoreState[0];
		var setState     = scoreState[1];

		var aiState      = useState( { loading: false, error: null } );
		var aiS          = aiState[0];
		var setAiS       = aiState[1];

		function setMeta( key, value ) {
			var update = {};
			update[key] = value;
			editPost( { meta: Object.assign( {}, meta, update ) } );
		}

		function scoreContent() {
			if ( ! atlioSeo.hasKey || ! postContent ) return;
			setState( function ( s ) { return Object.assign( {}, s, { loading: true, error: null } ); } );
			postAjax( 'atlio_gutenberg_score', { html: postContent, keyword: keyword } )
				.then( function ( d ) {
					setState( function ( s ) { return Object.assign( {}, s, { score: d.score != null ? d.score : null, loading: false } ); } );
				} )
				.catch( function () {
					setState( function ( s ) { return Object.assign( {}, s, { loading: false, error: __( 'Score check failed', 'searchchamp-seo' ) } ); } );
				} );
		}

		function callAiMeta( onSuccess ) {
			if ( ! atlioSeo.hasKey ) return Promise.resolve();
			var excerpt = postContent.replace( /<[^>]+>/g, ' ' ).replace( /\s+/g, ' ' ).trim().slice( 0, 300 );
			return postAjax( 'atlio_gutenberg_ai_meta', {
				title:   postTitle,
				keyword: keyword,
				excerpt: excerpt,
			} ).then( function ( d ) { onSuccess( d ); } );
		}

		function generateMeta() {
			if ( ! atlioSeo.hasKey ) return;
			setAiS( { loading: true, error: null } );
			callAiMeta( function ( d ) {
				if ( d.focus_keyword && ! keyword )    setMeta( '_atlio_seo_keyword',     d.focus_keyword );
				if ( d.meta_title && ! metaTitle )     setMeta( '_atlio_seo_title',       d.meta_title );
				if ( d.meta_description && ! metaDesc ) setMeta( '_atlio_seo_description', d.meta_description );
				setAiS( { loading: false, error: null } );
			} ).catch( function () {
				setAiS( { loading: false, error: __( 'AI generation failed', 'searchchamp-seo' ) } );
			} );
		}

		function generateField( field ) {
			if ( ! atlioSeo.hasKey ) return;
			setAiS( { loading: true, error: null } );
			callAiMeta( function ( d ) {
				if ( field === 'keyword' && d.focus_keyword )   setMeta( '_atlio_seo_keyword',     d.focus_keyword );
				if ( field === 'title' && d.meta_title )        setMeta( '_atlio_seo_title',       d.meta_title );
				if ( field === 'description' && d.meta_description ) setMeta( '_atlio_seo_description', d.meta_description );
				setAiS( { loading: false, error: null } );
			} ).catch( function () {
				setAiS( { loading: false, error: __( 'AI generation failed', 'searchchamp-seo' ) } );
			} );
		}

		var noKey = ! atlioSeo.hasKey;

		return el(
			Fragment,
			null,
			// `target` / `name` are the INTERNAL sidebar identifier and are frozen
			// (decisions/005-brand-rename-scope.md) — only the human-readable label moves.
			el( PluginSidebarMoreMenuItem, { target: 'atlio-seo-sidebar' }, __( 'SearchChamp SEO', 'searchchamp-seo' ) ),
			el(
				PluginSidebar,
				{ name: 'atlio-seo-sidebar', title: __( 'SearchChamp SEO', 'searchchamp-seo' ), icon: 'chart-line' },

				// The menu named here MUST match AtlioSEO_Admin::menu_title(), and every
				// screen it names must ACTUALLY EXIST. This notice is the only
				// instruction an unconnected user gets.
				//
				// 0.9.4 corrected the BRAND half of this string and left the WAYFINDING
				// half: it still said "› Settings", and there is no Settings submenu.
				// The live submenus are Fix History, Bulk Meta, AI Visibility, AI Search
				// Readiness, What SearchChamp Manages and Security & Trust — the API key
				// lives on the top-level screen itself. So the destination is named
				// without any submenu path.
				//
				// Pinned by GutenbergSidebarI18nTest, which now checks any "›" path
				// against the REGISTERED submenu set rather than one hardcoded string.
				noKey && el( Notice, { status: 'warning', isDismissible: false },
					__( 'No API key configured. Go to SearchChamp SEO to connect.', 'searchchamp-seo' )
				),

				// Honest coexistence notice: when a host SEO plugin owns front-end
				// output, tell the user their edits are written to it (and take effect
				// via the server-side mirror) — never silently no-op.
				atlioSeo.hostNotice && el( Notice, { status: 'info', isDismissible: false },
					atlioSeo.hostNotice
				),

				// Content Score
				el( PanelBody, { title: __( 'Content Score', 'searchchamp-seo' ), initialOpen: true },
					state.score !== null && el( 'div', {
						style: {
							fontSize: '32px', fontWeight: 'bold', textAlign: 'center', padding: '8px 0',
							color: state.score >= 70 ? '#22c55e' : state.score >= 40 ? '#f59e0b' : '#ef4444',
						},
					}, sprintf( /* translators: %d: content score out of 100. */ __( '%d / 100', 'searchchamp-seo' ), state.score ) ),
					el( Button, {
						variant: 'secondary',
						onClick: scoreContent,
						isBusy: state.loading,
						disabled: state.loading || ! postContent || noKey,
						style: { width: '100%', justifyContent: 'center', marginTop: state.score !== null ? '8px' : '0' },
					},
					state.loading
						? el( Fragment, null, el( Spinner ), ' ' + __( 'Scoring…', 'searchchamp-seo' ) )
						: __( 'Analyze Content', 'searchchamp-seo' )
					),
					state.error && el( Notice, { status: 'error', isDismissible: false }, state.error )
				),

				// Search Preview (Google SERP snippet — desktop + mobile, preview-only)
				el( PanelBody, { title: __( 'Search Preview', 'searchchamp-seo' ), initialOpen: true },
					el( 'div', { style: { display: 'flex', gap: '4px', marginBottom: '8px' } },
						el( Button, {
							variant: device === 'desktop' ? 'primary' : 'secondary',
							isSmall: true,
							onClick: function () { setDevice( 'desktop' ); },
						}, __( 'Desktop', 'searchchamp-seo' ) ),
						el( Button, {
							variant: device === 'mobile' ? 'primary' : 'secondary',
							isSmall: true,
							onClick: function () { setDevice( 'mobile' ); },
						}, __( 'Mobile', 'searchchamp-seo' ) )
					),
					el( 'div', {
						style: {
							border: '1px solid #dcdcde', borderRadius: '8px', padding: '10px 12px',
							background: '#fff', maxWidth: device === 'mobile' ? '360px' : '100%',
							fontFamily: 'arial, sans-serif',
						},
					},
						el( 'div', { style: { color: '#202124', fontSize: device === 'mobile' ? '12px' : '13px', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } },
							serpDisplayUrl( permalink, slug )
						),
						el( 'div', {
							style: {
								color: '#1a0dab', fontSize: device === 'mobile' ? '16px' : '18px',
								lineHeight: 1.3, margin: '2px 0 3px',
								whiteSpace: device === 'mobile' ? 'normal' : 'nowrap',
								overflow: 'hidden', textOverflow: 'ellipsis',
							},
						}, serpTruncate( metaTitle || postTitle, device === 'mobile' ? 58 : 60 ) ),
						el( 'div', { style: { color: '#4d5156', fontSize: device === 'mobile' ? '13px' : '14px', lineHeight: 1.5 } },
							metaDesc
								? serpTruncate( metaDesc, device === 'mobile' ? 120 : 160 )
								: el( 'span', { style: { fontStyle: 'italic', color: '#8c8f94' } }, __( 'Add a meta description to preview it here.', 'searchchamp-seo' ) )
						)
					)
				),

				// Focus Keyword
				el( PanelBody, { title: __( 'Focus Keyword', 'searchchamp-seo' ), initialOpen: true },
					el( 'div', { style: { display: 'flex', gap: '6px', alignItems: 'flex-end' } },
						el( 'div', { style: { flex: 1 } },
							el( TextControl, {
								label: __( 'Target Keyword', 'searchchamp-seo' ),
								value: keyword,
								onChange: function ( v ) { setMeta( '_atlio_seo_keyword', v ); },
								placeholder: __( 'e.g. best seo tools dubai', 'searchchamp-seo' ),
								__nextHasNoMarginBottom: true,
							} )
						),
						el( Button, {
							variant: 'secondary',
							onClick: function () { generateField( 'keyword' ); },
							isBusy: aiS.loading,
							disabled: aiS.loading || noKey,
							title: __( 'Generate keyword with AI', 'searchchamp-seo' ),
							style: { padding: '6px 8px', minWidth: 'auto', flexShrink: 0 },
						}, '✨' )
					)
				),

				// Meta Title
				el( PanelBody, { title: __( 'Meta Title', 'searchchamp-seo' ), initialOpen: false },
					el( 'div', { style: { display: 'flex', gap: '6px', alignItems: 'flex-end' } },
						el( 'div', { style: { flex: 1 } },
							el( TextControl, {
								label: sprintf(
									/* translators: 1: current character count, 2: maximum characters. */
									__( 'Meta Title (%1$d / %2$d)', 'searchchamp-seo' ), metaTitle.length, TITLE_MAX ),
								value: metaTitle,
								onChange: function ( v ) { setMeta( '_atlio_seo_title', v ); },
								placeholder: __( 'SEO meta title…', 'searchchamp-seo' ),
								maxLength: TITLE_MAX,
								help: metaTitle.length > TITLE_MAX
									? sprintf(
										/* translators: %d: maximum characters. */
										__( 'Too long — trim to %d characters.', 'searchchamp-seo' ), TITLE_MAX )
									: ( metaTitle.length > 0 && metaTitle.length < TITLE_MIN
										? sprintf(
											/* translators: 1: lower bound, 2: upper bound, in characters. */
											__( 'A bit short — aim for %1$d–%2$d characters.', 'searchchamp-seo' ), TITLE_AIM_LOW, TITLE_MAX )
										: undefined ),
								__nextHasNoMarginBottom: true,
							} )
						),
						el( Button, {
							variant: 'secondary',
							onClick: function () { generateField( 'title' ); },
							isBusy: aiS.loading,
							disabled: aiS.loading || noKey,
							title: __( 'Generate meta title with AI', 'searchchamp-seo' ),
							style: { padding: '6px 8px', minWidth: 'auto', flexShrink: 0 },
						}, '✨' )
					)
				),

				// Meta Description
				el( PanelBody, { title: __( 'Meta Description', 'searchchamp-seo' ), initialOpen: false },
					el( 'div', { style: { display: 'flex', gap: '6px', alignItems: 'flex-start', marginBottom: '4px' } },
						el( 'div', { style: { flex: 1 } },
							el( TextareaControl, {
								label: sprintf(
									/* translators: 1: current character count, 2: maximum characters. */
									__( 'Meta Description (%1$d / %2$d)', 'searchchamp-seo' ), metaDesc.length, DESC_MAX ),
								value: metaDesc,
								onChange: function ( v ) { setMeta( '_atlio_seo_description', v ); },
								rows: 3,
								placeholder: __( 'SEO meta description…', 'searchchamp-seo' ),
								help: metaDesc.length > DESC_MAX
									? sprintf(
										/* translators: %d: maximum characters. */
										__( 'Too long — trim to %d characters.', 'searchchamp-seo' ), DESC_MAX )
									: ( metaDesc.length > 0 && metaDesc.length < DESC_MIN
										? sprintf(
											/* translators: 1: lower bound, 2: upper bound, in characters. */
											__( 'A bit short — aim for %1$d–%2$d characters.', 'searchchamp-seo' ), DESC_AIM_LOW, DESC_MAX )
										: undefined ),
								__nextHasNoMarginBottom: true,
							} )
						),
						el( Button, {
							variant: 'secondary',
							onClick: function () { generateField( 'description' ); },
							isBusy: aiS.loading,
							disabled: aiS.loading || noKey,
							title: __( 'Generate meta description with AI', 'searchchamp-seo' ),
							style: { padding: '6px 8px', minWidth: 'auto', flexShrink: 0, marginTop: '24px' },
						}, '✨' )
					),
					el( Button, {
						variant: 'primary',
						onClick: generateMeta,
						isBusy: aiS.loading,
						disabled: aiS.loading || noKey,
						style: { width: '100%', justifyContent: 'center', marginTop: '4px' },
					},
					aiS.loading
						? el( Fragment, null, el( Spinner ), ' ' + __( 'Generating…', 'searchchamp-seo' ) )
						// The emoji stays OUTSIDE the msgid: it is decoration, and baking it
						// into the catalogue would force every translator to carry it.
						: '✨ ' + __( 'Generate All Empty Fields', 'searchchamp-seo' )
					),
					aiS.error && el( Notice, { status: 'error', isDismissible: false }, aiS.error )
				)
			)
		);
	}

	registerPlugin( 'atlio-seo', { render: AtlioSeoPanel, icon: 'chart-line' } );
} )();
