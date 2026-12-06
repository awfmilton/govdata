/**
 * GovData Ad Services — Front-End Portal JS
 *
 * Plain ES5 IIFE matching existing app.js conventions.
 * All data is fetched from /govads/v1/me/* REST endpoints.
 */
(function () {
	'use strict';

	var P = window.GOVADS_PORTAL;
	if ( ! P ) { return; }

	var REST  = P.rest;
	var NONCE = P.nonce;

	// ── API helper ────────────────────────────────────────────────────────────
	function apiFetch( method, path, body ) {
		return fetch( REST + path, {
			method:      method,
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce':    NONCE,
				'Content-Type':  'application/json',
			},
			body: body ? JSON.stringify( body ) : undefined,
		} ).then( function ( r ) {
			if ( r.status === 204 ) { return null; }
			return r.json().catch( function () { return {}; } ).then( function ( data ) {
				if ( ! r.ok && data && typeof data === 'object' && ! data.error ) {
					data.error = data.code || ( 'http_' + r.status );
				}
				return data;
			} );
		} );
	}

	// ── Unauthenticated: request-access button ────────────────────────────────
	var reqBtn = document.getElementById( 'adsRequestAccess' );
	if ( reqBtn ) {
		reqBtn.addEventListener( 'click', function () {
			reqBtn.disabled = true;
			reqBtn.textContent = 'Sending...';
			apiFetch( 'POST', '/me/request-access' ).then( function () {
				var msg = document.getElementById( 'adsRequestMsg' );
				if ( msg ) {
					msg.className = 'ads-notice info';
					msg.textContent = 'Request sent. We will email you when your account is approved.';
					msg.style.display = '';
				}
				reqBtn.style.display = 'none';
			} ).catch( function () {
				reqBtn.disabled = false;
				reqBtn.textContent = 'Request Advertiser Access';
			} );
		} );
	}

	if ( ! P.canAds ) { return; }

	// ── State ─────────────────────────────────────────────────────────────────
	var ads              = [];
	var campaigns        = [];
	var stats            = [];
	var plansCache       = null;
	var targetsCatalog   = null;
	var targetDraft      = null;
	var chartsLoaded     = false;
	var chartsList       = [];
	var chartSearchTimer = null;
	var pickedChart      = null;
	var adminLoaded      = false;
	var uploadedImageUrl = '';
	var utmTouched       = false;
	var openPlanCampId   = 0;
	var openDateCampId   = 0;
	var openTargetCampId = 0;
	var openPreviewAdId  = 0;
	var previewState     = {};

	var ZONE_LABELS = {
		global_footer:         'site footer',
		dashboard_below_hero:  'home page banner',
		riding_report_sidebar: 'riding reports',
		entity_report_sidebar: 'organisation reports',
		chart_sponsor:         'chart sponsor',
	};

	var TARGET_GROUPS = [
		{ key: 'province', label: 'Province' },
		{ key: 'riding',   label: 'Riding' },
		{ key: 'org',      label: 'Organisation' },
		{ key: 'topic',    label: 'Page type' },
	];

	var TARGET_SPECIFICITY = [ 'riding', 'org', 'province', 'topic' ];

	var HARD_BLOCK_CODES = [ 'html5_disabled', 'not_attested', 'no_campaign', 'no_image', 'ad_limit', 'chart_not_open', 'chart_changed' ];
	var BLOCK_MESSAGES   = {
		chart_not_open: 'This chart is not published or does not use an open data source.',
		chart_changed:  'This chart changed after the ad was submitted. Ask the advertiser to re-submit.',
	};
	var LOAD_ERR_HTML    = '<div class="ads-notice error">Could not load. Reload the page to try again.</div>';

	function fmtNum( n ) {
		if ( n >= 1e6 ) { return ( n / 1e6 ).toFixed( 1 ) + 'M'; }
		if ( n >= 1e3 ) { return ( n / 1e3 ).toFixed( 1 ) + 'K'; }
		return String( n );
	}

	function fmtInt( n ) {
		var num = parseInt( n, 10 ) || 0;
		return num.toLocaleString ? num.toLocaleString( 'en-CA' ) : String( num );
	}

	function slugify( s ) {
		return String( s || '' )
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '-' )
			.replace( /^-+|-+$/g, '' );
	}

	function formatZoneList( zones ) {
		if ( ! Array.isArray( zones ) || zones.length === 0 ) {
			return 'all placements';
		}
		return zones.map( function ( z ) {
			return ZONE_LABELS[ z ] || z;
		} ).join( ', ' );
	}

	function buildTargetUrl( rawUrl, utmEnabled, utmCampaign ) {
		var clean = String( rawUrl || '' ).trim();
		if ( ! utmEnabled || ! clean ) { return clean; }
		try {
			var u = new URL( clean );
			if ( ! u.searchParams.has( 'utm_source' ) ) {
				u.searchParams.set( 'utm_source', 'govdata.ca' );
			}
			if ( ! u.searchParams.has( 'utm_medium' ) ) {
				u.searchParams.set( 'utm_medium', 'display' );
			}
			var campVal = String( utmCampaign || '' ).trim();
			if ( campVal && ! u.searchParams.has( 'utm_campaign' ) ) {
				u.searchParams.set( 'utm_campaign', campVal );
			}
			return u.toString();
		} catch ( e ) {
			return clean;
		}
	}

	function csvSafeCell( val ) {
		var s = val == null ? '' : String( val );
		if ( /^[=+\-@]/.test( s ) ) {
			s = "'" + s;
		}
		if ( /[",\r\n]/.test( s ) ) {
			s = '"' + s.replace( /"/g, '""' ) + '"';
		}
		return s;
	}

	function escHtml( s ) {
		return String( s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	function statusBadge( status ) {
		return '<span class="ads-status ' + escHtml( status ) + '">' + escHtml( status ) + '</span>';
	}

	// ── Tab switching ─────────────────────────────────────────────────────────
	var tabBtns  = document.querySelectorAll( '.ads-nav-btn' );
	var tabViews = document.querySelectorAll( '.ads-view' );

	function showTab( name ) {
		tabBtns.forEach( function ( b ) {
			var active = b.dataset.adsTab === name;
			b.classList.toggle( 'active', active );
			b.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );
		tabViews.forEach( function ( v ) {
			v.classList.toggle( 'active', v.id === 'view-' + name );
		} );
		if ( name === 'stats' ) {
			if ( window.GOVADS_STATS_UI && typeof window.GOVADS_STATS_UI.activate === 'function' ) {
				window.GOVADS_STATS_UI.activate();
			}
			try {
				document.dispatchEvent( new CustomEvent( 'govads:tab', { detail: { tab: 'stats' } } ) );
			} catch ( e ) { /* ignore */ }
		}
		if ( name === 'admin' && P.isAdmin && ! adminLoaded ) {
			loadAdmin();
		}
	}

	tabBtns.forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			showTab( btn.dataset.adsTab );
		} );
	} );

	var goStatsBtn = document.getElementById( 'adsGoStats' );
	if ( goStatsBtn ) {
		goStatsBtn.addEventListener( 'click', function () { showTab( 'stats' ); } );
	}

	// ── Initial data load ─────────────────────────────────────────────────────
	var initErr = { ads: false, campaigns: false, stats: false };

	Promise.all( [
		apiFetch( 'GET', '/me/ads' ).catch( function () { initErr.ads = true; return null; } ),
		apiFetch( 'GET', '/me/campaigns' ).catch( function () { initErr.campaigns = true; return null; } ),
		apiFetch( 'GET', '/stats?days=30' ).catch( function () { initErr.stats = true; return null; } ),
	] ).then( function ( results ) {
		if ( ! initErr.ads && Array.isArray( results[0] ) ) {
			ads = results[0];
		} else {
			initErr.ads = true;
			ads = [];
		}

		if ( ! initErr.campaigns && Array.isArray( results[1] ) ) {
			campaigns = results[1];
		} else {
			initErr.campaigns = true;
			campaigns = [];
		}

		if ( ! initErr.stats && Array.isArray( results[2] ) ) {
			stats = results[2];
		} else {
			initErr.stats = true;
			stats = [];
		}

		if ( initErr.stats ) {
			setHtml( 'adsActivityBody', LOAD_ERR_HTML );
			if ( ! initErr.ads ) {
				var activeAds = ads.filter( function ( a ) { return a.status === 'approved'; } ).length;
				setText( 'kpiActive', String( activeAds ) );
			}
		} else {
			renderOverview();
		}

		if ( initErr.ads ) {
			setHtml( 'adsListBody', LOAD_ERR_HTML );
		} else {
			renderAdsList();
		}

		if ( initErr.campaigns ) {
			setHtml( 'adsCampaignBody', LOAD_ERR_HTML );
		} else {
			renderCampaigns();
		}

		populateCampaignDropdown();
		updateNavBadges();
	} ).catch( function () {
		setHtml( 'adsActivityBody', LOAD_ERR_HTML );
		setHtml( 'adsListBody', LOAD_ERR_HTML );
		setHtml( 'adsCampaignBody', LOAD_ERR_HTML );
	} );

	// ── Overview ──────────────────────────────────────────────────────────────
	function renderOverview() {
		var totalImp = 0, totalClk = 0;
		stats.forEach( function ( r ) {
			totalImp += parseInt( r.impressions, 10 ) || 0;
			totalClk += parseInt( r.clicks, 10 )      || 0;
		} );
		var ctr       = totalImp ? ( totalClk / totalImp * 100 ).toFixed( 2 ) : '0.00';
		var activeAds = ads.filter( function ( a ) { return a.status === 'approved'; } ).length;

		setText( 'kpiImp',    fmtNum( totalImp ) );
		setText( 'kpiClk',    fmtNum( totalClk ) );
		setText( 'kpiCtr',    ctr + '%' );
		setText( 'kpiActive', String( activeAds ) );

		// Group stats by date for activity table.
		var byDate = {};
		stats.forEach( function ( r ) {
			var d = r.stat_date;
			if ( ! byDate[ d ] ) { byDate[ d ] = { imp: 0, clk: 0, live: false }; }
			byDate[ d ].imp += parseInt( r.impressions, 10 ) || 0;
			byDate[ d ].clk += parseInt( r.clicks, 10 )      || 0;
			if ( r.live ) { byDate[ d ].live = true; }
		} );

		var dates = Object.keys( byDate ).sort().reverse().slice( 0, 14 );
		var body  = document.getElementById( 'adsActivityBody' );
		if ( ! body ) { return; }

		if ( dates.length === 0 ) {
			body.innerHTML = '<div class="ads-empty">No activity yet. Submit and get an ad approved to start tracking.</div>';
			return;
		}

		var rows = dates.map( function ( d ) {
			var r    = byDate[ d ];
			var ctrD = r.imp ? ( r.clk / r.imp * 100 ).toFixed( 2 ) + '%' : '-';
			var label = r.live ? 'Today (live)' : escHtml( d );
			return '<tr>'
				+ '<td>' + label + '</td>'
				+ '<td>' + fmtNum( r.imp ) + '</td>'
				+ '<td>' + fmtNum( r.clk ) + '</td>'
				+ '<td>' + ctrD + '</td>'
				+ '</tr>';
		} ).join( '' );

		body.innerHTML = '<div class="ads-table-wrap"><table class="ads-table">'
			+ '<thead><tr><th>Date</th><th>Impressions</th><th>Clicks</th><th>CTR</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table></div>';
	}

	// ── Ads list & preview links ──────────────────────────────────────────────
	function renderPreviewDrawerHtml( adId ) {
		var st = previewState[ adId ] || {};
		if ( st.loading ) {
			return '<div class="ads-loading">Creating preview link</div>';
		}
		if ( st.error ) {
			return '<div class="ads-preview-box">'
				+ '<div class="ads-notice error">' + escHtml( st.error ) + '</div>'
				+ '<div style="margin-top:8px"><button type="button" class="ads-btn" data-preview-action="close" data-id="' + adId + '">Close</button></div>'
				+ '</div>';
		}
		return '<div class="ads-preview-box">'
			+ '<div class="ads-preview-row">'
			+ '<input type="text" class="ads-preview-input" id="adsPreviewUrl-' + adId + '" value="' + escHtml( st.url || '' ) + '" readonly aria-label="Preview link">'
			+ '<button type="button" class="cta" data-preview-action="copy" data-id="' + adId + '" style="font-size:10px;padding:6px 10px">Copy</button>'
			+ '<button type="button" class="ads-btn" data-preview-action="renew" data-id="' + adId + '">New link</button>'
			+ '<button type="button" class="ads-btn" data-preview-action="close" data-id="' + adId + '">Close</button>'
			+ '</div>'
			+ '<div class="ads-help" style="margin-top:6px">Anyone with this link can see the preview for 14 days. Make a new link to cancel the old one.</div>'
			+ '</div>';
	}

	function renderAdsList() {
		var body = document.getElementById( 'adsListBody' );
		if ( ! body ) { return; }

		if ( ads.length === 0 ) {
			body.innerHTML = '<div class="ads-empty">No ads yet. Click <strong>+ New Ad</strong> to get started.</div>';
			return;
		}

		var rows = ads.map( function ( ad ) {
			var thumb = '';
			var isSponsored = ad.type === 'sponsored_chart';
			if ( isSponsored ) {
				var cTitle = ad.chart_title || ( ad.chart_id ? ( 'Chart #' + ad.chart_id ) : 'Sponsored chart' );
				thumb = '<div class="ads-thumb-chart">'
					+ ( ad.chart_url
						? '<a href="' + escHtml( ad.chart_url ) + '" target="_blank" rel="noopener">' + escHtml( cTitle ) + '</a>'
						: escHtml( cTitle ) )
					+ '</div>';
			} else if ( ad.image_url ) {
				thumb = '<img class="ads-thumb" src="' + escHtml( ad.image_url ) + '" alt="" loading="lazy">';
			} else {
				thumb = '<div class="ads-thumb-ph">' + escHtml( ad.type ) + '</div>';
			}

			var campName = '';
			if ( ad.campaign_id ) {
				var camp = campaigns.find( function ( c ) { return c.id === ad.campaign_id; } );
				if ( camp ) { campName = '<div class="sub">Campaign: ' + escHtml( camp.title ) + '</div>'; }
			}

			var pauseBtn = '';
			if ( ad.status === 'approved' ) {
				pauseBtn = '<button type="button" class="ads-btn" data-action="pause" data-id="' + ad.id + '">Pause</button>';
			} else if ( ad.status === 'paused' ) {
				pauseBtn = '<button type="button" class="ads-btn" data-action="resume" data-id="' + ad.id + '">Resume</button>';
			}

			var rejectHtml = ( ad.status === 'rejected' && ad.reject_reason )
				? '<div class="sub ads-reject-reason">' + escHtml( ad.reject_reason ) + '</div>'
				: '';

			var canManage = ad.mine !== false || P.isAdmin;
			var metaLine  = isSponsored ? 'Sponsored chart' : escHtml( ad.size );

			var rowHtml = '<tr>'
				+ '<td>' + thumb + '</td>'
				+ '<td><strong>' + escHtml( ad.title ) + '</strong><div class="sub mono">' + metaLine + '</div>' + campName + '</td>'
				+ '<td>' + statusBadge( ad.status ) + rejectHtml + '</td>'
				+ '<td class="mono" style="font-size:10px;color:var(--ink-2)">' + escHtml( ad.created ? ad.created.split( ' ' )[0] : '' ) + '</td>'
				+ '<td><div style="display:flex;gap:6px;flex-wrap:wrap">'
				+ ( ad.mine !== false ? '<button type="button" class="ads-btn" data-action="edit" data-id="' + ad.id + '">Edit</button>' : '' )
				+ '<button type="button" class="ads-btn" data-action="preview" data-id="' + ad.id + '">Preview link</button>'
				+ pauseBtn
				+ ( canManage ? '<button type="button" class="ads-btn danger" data-action="delete" data-id="' + ad.id + '">Delete</button>' : '' )
				+ '</div></td>'
				+ '</tr>';

			if ( openPreviewAdId === ad.id ) {
				rowHtml += '<tr class="ads-inline-row"><td colspan="5">' + renderPreviewDrawerHtml( ad.id ) + '</td></tr>';
			}

			return rowHtml;
		} ).join( '' );

		body.innerHTML = '<div class="ads-table-wrap"><table class="ads-table">'
			+ '<thead><tr><th>Preview</th><th>Ad</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table></div>';

		// Bind row action buttons.
		body.querySelectorAll( '[data-action]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				handleAdAction( btn.dataset.action, parseInt( btn.dataset.id, 10 ) );
			} );
		} );

		body.querySelectorAll( '[data-preview-action]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				handlePreviewAction( btn.dataset.previewAction, parseInt( btn.dataset.id, 10 ), btn );
			} );
		} );
	}

	function fetchPreviewLink( adId, revokeFirst ) {
		previewState[ adId ] = { loading: true, url: '', error: '' };
		renderAdsList();

		var start = revokeFirst
			? apiFetch( 'POST', '/me/ads/' + adId + '/preview', { action: 'revoke' } )
			: Promise.resolve( null );

		start.then( function () {
			return apiFetch( 'POST', '/me/ads/' + adId + '/preview', {} );
		} ).then( function ( res ) {
			if ( res && res.url ) {
				previewState[ adId ] = { loading: false, url: res.url, error: '' };
			} else {
				previewState[ adId ] = {
					loading: false,
					url:     '',
					error:   ( res && res.message ) ? res.message : 'Could not create a preview link.',
				};
			}
			renderAdsList();
		} ).catch( function () {
			previewState[ adId ] = { loading: false, url: '', error: 'Network error. Please try again.' };
			renderAdsList();
		} );
	}

	function handlePreviewAction( action, adId, btn ) {
		if ( action === 'close' ) {
			openPreviewAdId = 0;
			renderAdsList();
			return;
		}
		if ( action === 'renew' ) {
			fetchPreviewLink( adId, true );
			return;
		}
		if ( action === 'copy' ) {
			var inp = document.getElementById( 'adsPreviewUrl-' + adId );
			if ( ! inp || ! inp.value ) { return; }
			var text = inp.value;
			var markCopied = function () {
				btn.textContent = 'Copied';
				setTimeout( function () { btn.textContent = 'Copy'; }, 1500 );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( markCopied ).catch( function () {
					inp.select();
					document.execCommand( 'copy' );
					markCopied();
				} );
			} else {
				inp.select();
				document.execCommand( 'copy' );
				markCopied();
			}
		}
	}

	function handleAdAction( action, adId ) {
		if ( action === 'edit' ) {
			var ad = ads.find( function ( a ) { return a.id === adId; } );
			if ( ad ) { openAdForm( ad ); }
			return;
		}
		if ( action === 'preview' ) {
			if ( openPreviewAdId === adId ) {
				openPreviewAdId = 0;
				renderAdsList();
				return;
			}
			openPreviewAdId = adId;
			fetchPreviewLink( adId, false );
			return;
		}
		if ( action === 'delete' ) {
			if ( ! window.confirm( 'Delete this ad? This cannot be undone.' ) ) { return; }
			apiFetch( 'POST', '/me/ads/' + adId, { action: 'delete' } ).then( function ( res ) {
				if ( res && res.ok ) {
					if ( openPreviewAdId === adId ) { openPreviewAdId = 0; }
					ads = ads.filter( function ( a ) { return a.id !== adId; } );
					renderAdsList();
					renderOverview();
					renderCampaigns();
					updateNavBadges();
				}
			} );
			return;
		}
		if ( action === 'pause' || action === 'resume' ) {
			apiFetch( 'POST', '/me/ads/' + adId, { action: action } ).then( function ( res ) {
				if ( res && res.status ) {
					var ad = ads.find( function ( a ) { return a.id === adId; } );
					if ( ad ) { ad.status = res.status; }
					renderAdsList();
					renderOverview();
				}
			} );
		}
	}

	function updateNavBadges() {
		var pending = ads.filter( function ( a ) { return a.status === 'pending'; } ).length;
		var badge   = document.getElementById( 'navBadgeAds' );
		if ( badge ) {
			badge.textContent = String( pending );
			badge.style.display = pending ? '' : 'none';
		}
	}

	// ── Ad form ───────────────────────────────────────────────────────────────
	var formPanel    = document.getElementById( 'adsFormPanel' );
	var listPanel    = document.getElementById( 'adsListPanel' );

	function setImagePreview( id, url, statusText ) {
		setVal( 'adImageId', id ? String( id ) : '' );
		uploadedImageUrl = url || '';
		var preview = document.getElementById( 'adImagePreview' );
		if ( preview ) {
			if ( url ) {
				preview.src = url;
				preview.style.display = '';
			} else {
				preview.src = '';
				preview.style.display = 'none';
			}
		}
		var statusEl = document.getElementById( 'adImageStatus' );
		if ( statusEl ) {
			statusEl.textContent = statusText || '';
			statusEl.className   = 'ads-help full';
		}
	}

	function syncUtmCampaignFromSelected() {
		if ( utmTouched ) { return; }
		var cid  = parseInt( getVal( 'adCampaign' ), 10 ) || 0;
		var camp = campaigns.find( function ( c ) { return c.id === cid; } );
		setVal( 'adUtmCampaign', camp ? slugify( camp.title ) : '' );
	}

	function updateFinalUrlPreview() {
		var prevEl = document.getElementById( 'adFinalUrlPreview' );
		if ( ! prevEl ) { return; }
		var utmCheck = document.getElementById( 'adUtmEnable' );
		var enabled  = Boolean( utmCheck && utmCheck.checked );
		var raw      = getVal( 'adTargetUrl' );
		if ( ! enabled || ! raw ) {
			prevEl.textContent = '';
			return;
		}
		prevEl.textContent = 'Final URL: ' + buildTargetUrl( raw, true, getVal( 'adUtmCampaign' ) );
	}

	function syncCampaignRequirement() {
		var notice    = document.getElementById( 'adsNoCampaignNotice' );
		var submitBtn = document.getElementById( 'adsFormSubmitBtn' );
		var sel       = document.getElementById( 'adCampaign' );
		var hasCamp   = campaigns.length > 0;
		if ( notice )    { notice.style.display = hasCamp ? 'none' : ''; }
		if ( submitBtn ) { submitBtn.disabled   = ! hasCamp; }
		if ( sel )       { sel.disabled         = ! hasCamp; }
	}

	function updateSponsorCount() {
		var el  = document.getElementById( 'adSponsorText' );
		var cnt = document.getElementById( 'adSponsorCount' );
		if ( el && cnt ) {
			cnt.textContent = String( el.value.length ) + ' / 140';
		}
	}

	function renderPickedChart() {
		var el = document.getElementById( 'adChartPicked' );
		if ( ! el ) { return; }
		if ( ! pickedChart || ! pickedChart.id ) {
			el.style.display = 'none';
			el.innerHTML = '';
			return;
		}
		el.style.display = '';
		el.innerHTML = 'Selected chart: '
			+ ( pickedChart.url
				? '<a href="' + escHtml( pickedChart.url ) + '" target="_blank" rel="noopener">' + escHtml( pickedChart.title ) + '</a>'
				: '<strong>' + escHtml( pickedChart.title ) + '</strong>' );
	}

	function renderChartResults() {
		var box = document.getElementById( 'adChartResults' );
		if ( ! box ) { return; }
		if ( ! chartsList.length ) {
			box.innerHTML = '<div class="ads-help" style="padding:8px">No matching open-data charts found.</div>';
			return;
		}
		var pickedId = parseInt( getVal( 'adChartId' ), 10 ) || 0;
		box.innerHTML = chartsList.map( function ( c ) {
			var on = c.id === pickedId;
			return '<div class="ads-chart-item' + ( on ? ' selected' : '' ) + '">'
				+ '<div class="ads-chart-item-info">'
				+ '<a href="' + escHtml( c.url ) + '" target="_blank" rel="noopener">' + escHtml( c.title ) + '</a>'
				+ ( c.author ? '<span class="ads-chart-author">by ' + escHtml( c.author ) + '</span>' : '' )
				+ '</div>'
				+ '<button type="button" class="ads-btn" data-pick-chart="' + c.id + '">' + ( on ? 'Selected' : 'Select' ) + '</button>'
				+ '</div>';
		} ).join( '' );

		box.querySelectorAll( '[data-pick-chart]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var cid = parseInt( btn.getAttribute( 'data-pick-chart' ), 10 );
				var found = chartsList.find( function ( c ) { return c.id === cid; } );
				if ( found ) {
					setVal( 'adChartId', String( found.id ) );
					pickedChart = found;
					renderPickedChart();
					renderChartResults();
				}
			} );
		} );
	}

	function searchCharts( query ) {
		var box = document.getElementById( 'adChartResults' );
		if ( box ) { box.innerHTML = '<div class="ads-loading">Searching charts</div>'; }
		var qs = query ? '?search=' + encodeURIComponent( query ) : '';
		apiFetch( 'GET', '/me/charts' + qs ).then( function ( list ) {
			chartsLoaded = true;
			chartsList   = Array.isArray( list ) ? list : [];
			renderChartResults();
		} ).catch( function () {
			if ( box ) { box.innerHTML = '<div class="ads-notice error">Could not load charts.</div>'; }
		} );
	}

	function openAdForm( ad ) {
		var heading   = document.getElementById( 'adsFormHeading' );
		var editId    = document.getElementById( 'adsEditId' );
		var submitBtn = document.getElementById( 'adsFormSubmitBtn' );
		var attestEl  = document.getElementById( 'adAttest' );
		var fileEl    = document.getElementById( 'adImageFile' );
		var utmCheck  = document.getElementById( 'adUtmEnable' );
		var rowUtm    = document.getElementById( 'rowUtm' );
		var typeSel   = document.getElementById( 'adType' );

		populateCampaignDropdown();
		utmTouched = false;
		if ( fileEl )   { fileEl.value = ''; }
		if ( utmCheck ) { utmCheck.checked = false; }
		if ( rowUtm )   { rowUtm.style.display = 'none'; }

		if ( ad ) {
			var adType = ad.type || 'image';
			if ( adType === 'html5' && ! P.html5 ) { adType = 'image'; }
			if ( heading )   { heading.textContent = 'Edit Ad'; }
			if ( editId )    { editId.value = String( ad.id ); }
			if ( submitBtn ) { submitBtn.textContent = 'Update Ad'; }
			if ( typeSel )   { typeSel.disabled = true; }
			setVal( 'adTitle',     ad.title );
			setVal( 'adType',      adType );
			setVal( 'adSize',      ad.size && ad.size !== 'chart' ? ad.size : '300x250' );
			setImagePreview( ad.image_id || 0, ad.image_url || '', '' );
			setVal( 'adAlt',       ad.alt || '' );
			if ( P.html5 ) { setVal( 'adHtml', '' ); }
			setVal( 'adChartId',     ad.chart_id ? String( ad.chart_id ) : '' );
			setVal( 'adChartSearch', '' );
			setVal( 'adSponsorName', ad.sponsor_name || '' );
			setVal( 'adSponsorText', ad.sponsor_text || '' );
			pickedChart = ad.chart_id
				? { id: ad.chart_id, title: ad.chart_title || ( 'Chart #' + ad.chart_id ), url: ad.chart_url || '' }
				: null;
			renderPickedChart();
			updateSponsorCount();
			setVal( 'adTargetUrl', ad.target_url );
			if ( ad.campaign_id ) {
				setVal( 'adCampaign', String( ad.campaign_id ) );
			}
			setVal( 'adStartDate', ad.start_date || '' );
			setVal( 'adEndDate',   ad.end_date   || '' );
			if ( attestEl ) { attestEl.checked = false; }
			toggleTypeFields( adType );
		} else {
			if ( heading )   { heading.textContent = 'Submit New Ad'; }
			if ( editId )    { editId.value = ''; }
			if ( submitBtn ) { submitBtn.textContent = 'Submit for Review'; }
			if ( typeSel )   { typeSel.disabled = false; }
			var form = document.getElementById( 'adsNewAdForm' );
			if ( form ) { form.reset(); }
			setImagePreview( 0, '', '' );
			setVal( 'adChartId', '' );
			pickedChart = null;
			renderPickedChart();
			updateSponsorCount();
			if ( attestEl ) { attestEl.checked = false; }
			if ( campaigns.length > 0 ) {
				setVal( 'adCampaign', String( campaigns[0].id ) );
			}
			toggleTypeFields( 'image' );
		}

		syncUtmCampaignFromSelected();
		updateFinalUrlPreview();
		syncCampaignRequirement();
		hideMsg( 'adsFormMsg' );
		if ( formPanel ) { formPanel.style.display = ''; }
		showTab( 'ads' );
		if ( formPanel ) { formPanel.scrollIntoView( { behavior: 'smooth', block: 'start' } ); }
	}

	function closeAdForm() {
		if ( formPanel ) { formPanel.style.display = 'none'; }
		var editId = document.getElementById( 'adsEditId' );
		if ( editId ) { editId.value = ''; }
	}

	// Wire open buttons.
	[ 'adsShowNewAd', 'adsOpenForm' ].forEach( function ( id ) {
		var el = document.getElementById( id );
		if ( el ) { el.addEventListener( 'click', function () { openAdForm( null ); } ); }
	} );

	[ 'adsCloseForm', 'adsCancelForm' ].forEach( function ( id ) {
		var el = document.getElementById( id );
		if ( el ) { el.addEventListener( 'click', closeAdForm ); }
	} );

	// Ad type toggle.
	var adTypeEl = document.getElementById( 'adType' );
	if ( adTypeEl ) {
		adTypeEl.addEventListener( 'change', function () {
			toggleTypeFields( adTypeEl.value );
		} );
	}

	function toggleTypeFields( type ) {
		var isImg   = type === 'image';
		var isChart = type === 'sponsored_chart';
		var isHtml  = type === 'html5';

		var rowImg   = document.getElementById( 'rowImageUpload' );
		var rowAlt   = document.getElementById( 'rowAlt' );
		var rowHtml  = document.getElementById( 'rowHtml' );
		var rowChart = document.getElementById( 'rowSponsoredChart' );
		var wrapSize = document.getElementById( 'wrapAdSize' );
		var wrapSt   = document.getElementById( 'wrapAdStart' );
		var wrapEn   = document.getElementById( 'wrapAdEnd' );

		if ( rowImg )   { rowImg.style.display   = isImg ? '' : 'none'; }
		if ( rowAlt )   { rowAlt.style.display   = isImg ? '' : 'none'; }
		if ( rowHtml )  { rowHtml.style.display  = isHtml ? '' : 'none'; }
		if ( rowChart ) { rowChart.style.display = isChart ? '' : 'none'; }
		if ( wrapSize ) { wrapSize.style.display = isChart ? 'none' : ''; }
		if ( wrapSt )   { wrapSt.style.display   = isChart ? 'none' : ''; }
		if ( wrapEn )   { wrapEn.style.display   = isChart ? 'none' : ''; }

		if ( isChart && ! chartsLoaded ) {
			searchCharts( getVal( 'adChartSearch' ) );
		}
	}

	var chartSearchEl = document.getElementById( 'adChartSearch' );
	if ( chartSearchEl ) {
		chartSearchEl.addEventListener( 'input', function () {
			if ( chartSearchTimer ) { clearTimeout( chartSearchTimer ); }
			chartSearchTimer = setTimeout( function () {
				searchCharts( chartSearchEl.value.trim() );
			}, 250 );
		} );
	}

	var sponsorTextEl = document.getElementById( 'adSponsorText' );
	if ( sponsorTextEl ) {
		sponsorTextEl.addEventListener( 'input', updateSponsorCount );
	}

	// Image upload handler.
	var adImageFileEl = document.getElementById( 'adImageFile' );
	if ( adImageFileEl ) {
		adImageFileEl.addEventListener( 'change', function () {
			var file = adImageFileEl.files && adImageFileEl.files[0];
			if ( ! file ) { return; }

			var statusEl = document.getElementById( 'adImageStatus' );
			if ( statusEl ) {
				statusEl.className   = 'ads-help full';
				statusEl.textContent = 'Uploading image...';
			}

			var fd = new FormData();
			fd.append( 'image', file );
			fd.append( 'size', getVal( 'adSize' ) );

			fetch( REST + '/me/media', {
				method:      'POST',
				credentials: 'same-origin',
				headers:     { 'X-WP-Nonce': NONCE },
				body:        fd,
			} ).then( function ( r ) {
				return r.json().catch( function () { return {}; } ).then( function ( data ) {
					if ( ! r.ok || ! data || data.error ) {
						setImagePreview( 0, '', '' );
						if ( statusEl ) {
							statusEl.className   = 'ads-notice error full';
							statusEl.textContent = ( data && data.message ) ? data.message : 'Could not upload image. Please try again.';
						}
						return;
					}
					setImagePreview( data.id, data.url, 'Uploaded (' + data.width + 'x' + data.height + ').' );
				} );
			} ).catch( function () {
				setImagePreview( 0, '', '' );
				if ( statusEl ) {
					statusEl.className   = 'ads-notice error full';
					statusEl.textContent = 'Network error while uploading image. Please try again.';
				}
			} );
		} );
	}

	// Clear uploaded image if size changes.
	var adSizeEl = document.getElementById( 'adSize' );
	if ( adSizeEl ) {
		adSizeEl.addEventListener( 'change', function () {
			if ( getVal( 'adImageId' ) ) {
				if ( adImageFileEl ) { adImageFileEl.value = ''; }
				setImagePreview( 0, '', 'Size changed. Please upload a new image for ' + adSizeEl.value + '.' );
			}
		} );
	}

	// UTM controls.
	var utmCheckEl = document.getElementById( 'adUtmEnable' );
	if ( utmCheckEl ) {
		utmCheckEl.addEventListener( 'change', function () {
			var rowUtm = document.getElementById( 'rowUtm' );
			if ( rowUtm ) { rowUtm.style.display = utmCheckEl.checked ? '' : 'none'; }
			if ( utmCheckEl.checked && ! getVal( 'adUtmCampaign' ) ) {
				syncUtmCampaignFromSelected();
			}
			updateFinalUrlPreview();
		} );
	}

	var utmCampInput = document.getElementById( 'adUtmCampaign' );
	if ( utmCampInput ) {
		utmCampInput.addEventListener( 'input', function () {
			utmTouched = true;
			updateFinalUrlPreview();
		} );
	}

	var targetUrlInput = document.getElementById( 'adTargetUrl' );
	if ( targetUrlInput ) {
		targetUrlInput.addEventListener( 'input', updateFinalUrlPreview );
	}

	var adCampaignSel = document.getElementById( 'adCampaign' );
	if ( adCampaignSel ) {
		adCampaignSel.addEventListener( 'change', function () {
			syncUtmCampaignFromSelected();
			updateFinalUrlPreview();
		} );
	}

	var goCreateCampBtn = document.getElementById( 'adsGoCreateCampaign' );
	if ( goCreateCampBtn ) {
		goCreateCampBtn.addEventListener( 'click', function () {
			showTab( 'campaigns' );
			if ( campFormPanel ) { campFormPanel.style.display = ''; }
		} );
	}

	// Ad form submit.
	var adForm = document.getElementById( 'adsNewAdForm' );
	if ( adForm ) {
		adForm.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var editId   = getVal( 'adsEditId' );
			var adType   = getVal( 'adType' ) || 'image';
			if ( adType === 'html5' && ! P.html5 ) { adType = 'image'; }
			var attestEl = document.getElementById( 'adAttest' );
			var attested = Boolean( attestEl && attestEl.checked );
			var utmOn    = Boolean( utmCheckEl && utmCheckEl.checked );
			var finalUrl = buildTargetUrl( getVal( 'adTargetUrl' ), utmOn, getVal( 'adUtmCampaign' ) );
			var campId   = parseInt( getVal( 'adCampaign' ), 10 ) || 0;
			var titleVal = getVal( 'adTitle' ).trim();

			if ( ! campId ) {
				showMsg( 'adsFormMsg', 'error', 'Create a campaign first.' );
				return;
			}
			if ( ! titleVal || ! finalUrl ) {
				showMsg( 'adsFormMsg', 'error', 'Ad name and destination URL are required.' );
				return;
			}
			if ( ! attested ) {
				showMsg( 'adsFormMsg', 'error', 'Please confirm the ad follows the advertising policy and is not a political or issue ad.' );
				return;
			}

			var body, path;
			if ( adType === 'sponsored_chart' ) {
				var chartId     = parseInt( getVal( 'adChartId' ), 10 ) || 0;
				var sponsorName = getVal( 'adSponsorName' ).trim();
				var sponsorText = getVal( 'adSponsorText' ).trim();
				if ( ! chartId ) {
					showMsg( 'adsFormMsg', 'error', 'Please choose a chart to sponsor.' );
					return;
				}
				if ( ! sponsorName || sponsorName.length > 60 ) {
					showMsg( 'adsFormMsg', 'error', 'Sponsor name is required and must be at most 60 characters.' );
					return;
				}
				if ( ! sponsorText || sponsorText.length > 140 ) {
					showMsg( 'adsFormMsg', 'error', 'Sponsor message is required and must be at most 140 characters.' );
					return;
				}
				body = {
					title:         titleVal,
					chart_id:      chartId,
					sponsor_name:  sponsorName,
					sponsor_text:  sponsorText,
					target_url:    finalUrl,
					campaign_id:   campId,
					attest_policy: attested,
				};
				path = editId ? '/me/sponsored-ads/' + editId : '/me/sponsored-ads';
			} else {
				body = {
					title:         titleVal,
					type:          adType,
					size:          getVal( 'adSize' ),
					image_id:      parseInt( getVal( 'adImageId' ), 10 ) || 0,
					alt:           getVal( 'adAlt' ),
					target_url:    finalUrl,
					campaign_id:   campId,
					start_date:    getVal( 'adStartDate' ),
					end_date:      getVal( 'adEndDate' ),
					attest_policy: attested,
				};
				if ( P.html5 ) {
					body.html = getVal( 'adHtml' );
				}
				if ( body.type === 'image' && ! body.image_id ) {
					showMsg( 'adsFormMsg', 'error', 'Please upload an image that matches the selected ad size.' );
					return;
				}
				path = editId ? '/me/ads/' + editId : '/me/ads';
				if ( editId ) { body.action = 'update'; }
			}

			var submitBtn = document.getElementById( 'adsFormSubmitBtn' );
			if ( submitBtn ) { submitBtn.disabled = true; submitBtn.textContent = 'Saving...'; }

			apiFetch( 'POST', path, body ).then( function ( res ) {
				if ( submitBtn ) { submitBtn.disabled = false; }
				if ( ! res || res.error ) {
					if ( submitBtn ) { submitBtn.textContent = editId ? 'Update Ad' : 'Submit for Review'; }
					var errText = ( res && res.message ) ? res.message : 'Could not save the ad. Please try again.';
					showMsg( 'adsFormMsg', 'error', errText );
					return;
				}
				var localImgUrl = ( res && res.image_url ) ? res.image_url : uploadedImageUrl;
				var extra = adType === 'sponsored_chart'
					? {
						type:        'sponsored_chart',
						size:        'chart',
						chart_title: ( res && res.chart_title ) || ( pickedChart && pickedChart.title ) || '',
						chart_url:   ( res && res.chart_url ) || ( pickedChart && pickedChart.url ) || '',
					}
					: { image_url: localImgUrl };

				if ( editId ) {
					if ( res.status ) { extra.status = res.status; }
					ads = ads.map( function ( a ) {
						return a.id === parseInt( editId, 10 )
							? Object.assign( {}, a, body, extra )
							: a;
					} );
					showMsg( 'adsFormMsg', 'ok', res.status === 'pending'
						? 'Ad updated. It will be reviewed again before it goes live.'
						: 'Ad updated.' );
					if ( submitBtn ) { submitBtn.textContent = 'Update Ad'; }
				} else {
					ads.unshift( Object.assign( {}, body, extra, {
						id:      res.id,
						status:  'pending',
						created: new Date().toISOString().slice( 0, 10 ),
					} ) );
					closeAdForm();
				}
				renderAdsList();
				renderOverview();
				renderCampaigns();
				updateNavBadges();
			} ).catch( function () {
				if ( submitBtn ) {
					submitBtn.disabled   = false;
					submitBtn.textContent = editId ? 'Update Ad' : 'Submit for Review';
				}
				showMsg( 'adsFormMsg', 'error', 'Network error. Please try again.' );
			} );
		} );
	}

	// ── Campaigns ─────────────────────────────────────────────────────────────
	function getCampaignSummary( c ) {
		if ( c.summary && typeof c.summary === 'object' ) {
			return c.summary;
		}
		var approved = ads.filter( function ( a ) {
			return a.campaign_id === c.id && a.status === 'approved';
		} ).length;
		return {
			status:     c.status || 'draft',
			plan:       '',
			paid:       false,
			start:      c.start_date || '',
			end:        c.end_date || '',
			cap:        0,
			served:     0,
			max_ads:    0,
			active_ads: approved,
			zones:      [],
			decision:   c.status || 'draft',
		};
	}

	function renderPlanChooserHtml( campId ) {
		if ( plansCache === null ) {
			return '<div class="ads-loading">Loading plans</div>';
		}
		if ( ! Array.isArray( plansCache ) || plansCache.length === 0 ) {
			return '<div class="ads-notice error">No plans are available right now. Please try again later.</div>';
		}
		var cards = plansCache.map( function ( p ) {
			var priceStr = 'CAD ' + Number( p.price || 0 ).toFixed( 2 );
			var impStr   = p.impressions ? fmtInt( p.impressions ) + ' impressions' : 'Unlimited impressions';
			var adsStr   = p.max_ads ? p.max_ads + ' active ' + ( p.max_ads === 1 ? 'ad' : 'ads' ) : 'Unlimited active ads';
			var zoneStr  = formatZoneList( p.zones );
			return '<div class="ads-plan-card">'
				+ '<strong>' + escHtml( p.name ) + '</strong>'
				+ '<div class="ads-plan-card-price">' + escHtml( priceStr ) + '</div>'
				+ '<div class="ads-plan-card-meta">'
				+ escHtml( String( p.days || 30 ) + ' days' ) + '<br>'
				+ escHtml( impStr ) + '<br>'
				+ escHtml( adsStr ) + '<br>'
				+ 'Placements: ' + escHtml( zoneStr )
				+ '</div>'
				+ '<button type="button" class="cta" data-buy-plan="' + p.product_id + '" data-camp-id="' + campId + '" style="width:100%;justify-content:center;font-size:10px;padding:7px 10px">Buy ' + escHtml( p.name ) + '</button>'
				+ '</div>';
		} ).join( '' );

		return '<div class="ads-plan-chooser">'
			+ '<div style="display:flex;justify-content:space-between;align-items:center">'
			+ '<strong>Choose a plan</strong>'
			+ '<button type="button" class="ads-btn" data-camp-action="close-drawer" data-id="' + campId + '">Close</button>'
			+ '</div>'
			+ '<div class="ads-plan-cards">' + cards + '</div>'
			+ '<div class="ads-notice error" id="campCheckoutErr-' + campId + '" style="display:none;margin-top:10px"></div>'
			+ '</div>';
	}

	function renderDateEditorHtml( c ) {
		return '<div class="ads-inline-editor">'
			+ '<div class="ads-inline-dates">'
			+ '<label>Start Date<input type="date" id="editCampStart-' + c.id + '" value="' + escHtml( c.start_date || '' ) + '"></label>'
			+ '<label>End Date<input type="date" id="editCampEnd-' + c.id + '" value="' + escHtml( c.end_date || '' ) + '"></label>'
			+ '<button type="button" class="cta" data-camp-action="save-dates" data-id="' + c.id + '" style="font-size:10px;padding:7px 12px">Save</button>'
			+ '<button type="button" class="ads-btn" data-camp-action="close-drawer" data-id="' + c.id + '">Cancel</button>'
			+ '</div>'
			+ '<div class="ads-notice error" id="campDateErr-' + c.id + '" style="display:none;margin-top:8px"></div>'
			+ '</div>';
	}

	function normalizeTargetsObj( raw ) {
		var out = { province: [], riding: [], org: [], topic: [] };
		if ( ! raw || typeof raw !== 'object' ) { return out; }
		TARGET_GROUPS.forEach( function ( g ) {
			if ( Array.isArray( raw[ g.key ] ) ) {
				out[ g.key ] = raw[ g.key ].map( function ( v ) { return String( v ); } );
			}
		} );
		return out;
	}

	function estimateTargetViews( draft ) {
		if ( ! targetsCatalog || ! targetsCatalog.dimensions ) { return 0; }
		for ( var i = 0; i < TARGET_SPECIFICITY.length; i++ ) {
			var dim  = TARGET_SPECIFICITY[ i ];
			var vals = ( draft && Array.isArray( draft[ dim ] ) ) ? draft[ dim ] : [];
			if ( vals.length > 0 ) {
				var opts = targetsCatalog.dimensions[ dim ] || [];
				var sum  = 0;
				opts.forEach( function ( o ) {
					if ( vals.indexOf( String( o.value ) ) !== -1 ) {
						sum += parseInt( o.requests_30d, 10 ) || 0;
					}
				} );
				return sum;
			}
		}
		return parseInt( targetsCatalog.total_requests_30d, 10 ) || 0;
	}

	function targetSummaryText( draft ) {
		var est = estimateTargetViews( draft );
		return 'Your targets match about ' + fmtInt( est ) + ( est === 1 ? ' ad view' : ' ad views' ) + ' in the last 30 days (estimate).';
	}

	function renderTargetEditorHtml( c ) {
		var head = '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">'
			+ '<strong>Targeting</strong>'
			+ '<button type="button" class="ads-btn" data-camp-action="close-drawer" data-id="' + c.id + '">Close</button>'
			+ '</div>'
			+ '<p class="ads-help" style="margin:6px 0 12px">Ads are matched to the page being viewed, never to the person. Pages with non-commercial government data never show ads.</p>';

		if ( targetsCatalog === null ) {
			return '<div class="ads-target-editor">' + head + '<div class="ads-loading">Loading targeting options</div></div>';
		}

		var dims = targetsCatalog.dimensions || {};
		var groupsHtml = TARGET_GROUPS.map( function ( g ) {
			var items = Array.isArray( dims[ g.key ] ) ? dims[ g.key ] : [];
			var sel   = ( targetDraft && targetDraft[ g.key ] ) ? targetDraft[ g.key ] : [];
			var listHtml = items.length
				? items.map( function ( item ) {
					var val     = String( item.value );
					var checked = sel.indexOf( val ) !== -1 ? ' checked' : '';
					var reqs    = parseInt( item.requests_30d, 10 ) || 0;
					var views   = reqs > 0
						? ( 'about ' + fmtInt( reqs ) + ( reqs === 1 ? ' ad view' : ' ad views' ) + ' in the last 30 days' )
						: 'new, no data yet';
					return '<label class="ads-target-item" data-search-text="' + escHtml( ( item.label + ' ' + val ).toLowerCase() ) + '">'
						+ '<input type="checkbox" data-target-dim="' + g.key + '" value="' + escHtml( val ) + '"' + checked + '>'
						+ '<span class="ads-target-text">'
						+ '<span class="ads-target-label">' + escHtml( item.label ) + '</span>'
						+ '<span class="ads-target-count">' + escHtml( views ) + '</span>'
						+ '</span>'
						+ '</label>';
				} ).join( '' )
				: '<div class="ads-help" style="padding:8px">No options available.</div>';

			return '<div class="ads-target-group">'
				+ '<div class="ads-target-group-hd">'
				+ '<span>' + escHtml( g.label ) + '</span>'
				+ '<span class="mono" id="campTargetCnt-' + c.id + '-' + g.key + '">' + ( sel.length ? sel.length + ' selected' : 'Any' ) + '</span>'
				+ '</div>'
				+ '<input type="search" class="ads-target-search" data-target-search="' + g.key + '" placeholder="Search ' + escHtml( g.label.toLowerCase() ) + '..." aria-label="Search ' + escHtml( g.label ) + '">'
				+ '<div class="ads-target-list" data-target-list="' + g.key + '">' + listHtml + '</div>'
				+ '</div>';
		} ).join( '' );

		return '<div class="ads-target-editor" id="campTargetEditor-' + c.id + '">'
			+ head
			+ '<div class="ads-targets-grid">' + groupsHtml + '</div>'
			+ '<div class="ads-target-summary" id="campTargetSummary-' + c.id + '">' + escHtml( targetSummaryText( targetDraft ) ) + '</div>'
			+ '<div class="ads-form-actions" style="margin-top:10px">'
			+ '<button type="button" class="cta" data-camp-action="save-targets" data-id="' + c.id + '" style="font-size:10px;padding:7px 12px">Save</button>'
			+ '<button type="button" class="ads-btn" data-camp-action="clear-targets" data-id="' + c.id + '">Clear all</button>'
			+ '<button type="button" class="ads-btn" data-camp-action="close-drawer" data-id="' + c.id + '">Cancel</button>'
			+ '</div>'
			+ '<div class="ads-notice error" id="campTargetErr-' + c.id + '" style="display:none;margin-top:8px"></div>'
			+ '</div>';
	}

	function bindTargetEditorEvents( body, campId ) {
		var editor = document.getElementById( 'campTargetEditor-' + campId );
		if ( ! editor ) { return; }

		editor.querySelectorAll( '[data-target-search]' ).forEach( function ( inp ) {
			inp.addEventListener( 'input', function () {
				var dim  = inp.getAttribute( 'data-target-search' );
				var q    = inp.value.trim().toLowerCase();
				var list = editor.querySelector( '[data-target-list="' + dim + '"]' );
				if ( ! list ) { return; }
				list.querySelectorAll( '.ads-target-item' ).forEach( function ( item ) {
					var txt = item.getAttribute( 'data-search-text' ) || '';
					item.style.display = ( ! q || txt.indexOf( q ) !== -1 ) ? '' : 'none';
				} );
			} );
		} );

		editor.querySelectorAll( 'input[data-target-dim]' ).forEach( function ( cb ) {
			cb.addEventListener( 'change', function () {
				if ( ! targetDraft ) { targetDraft = normalizeTargetsObj( null ); }
				var dim = cb.getAttribute( 'data-target-dim' );
				var val = cb.value;
				var arr = targetDraft[ dim ] || [];
				if ( cb.checked ) {
					if ( arr.indexOf( val ) === -1 ) { arr.push( val ); }
				} else {
					arr = arr.filter( function ( v ) { return v !== val; } );
				}
				targetDraft[ dim ] = arr;

				var cntEl = document.getElementById( 'campTargetCnt-' + campId + '-' + dim );
				if ( cntEl ) { cntEl.textContent = arr.length ? arr.length + ' selected' : 'Any'; }
				var sumEl = document.getElementById( 'campTargetSummary-' + campId );
				if ( sumEl ) { sumEl.textContent = targetSummaryText( targetDraft ); }
			} );
		} );
	}

	function renderCampaigns() {
		var body = document.getElementById( 'adsCampaignBody' );
		if ( ! body ) { return; }

		if ( campaigns.length === 0 ) {
			body.innerHTML = '<div class="ads-empty">No campaigns yet. Campaigns help you group and schedule multiple ads.</div>';
			return;
		}

		var rows = campaigns.map( function ( c ) {
			var s        = getCampaignSummary( c );
			var status   = s.status || c.status || 'draft';
			var decision = s.decision || s.reason || '';
			var adCount  = ads.filter( function ( a ) { return a.campaign_id === c.id; } ).length;
			var startVal = s.start || c.start_date || '';
			var endVal   = s.end || c.end_date || '';
			var detailHtml  = '';
			var actionsHtml = '';

			if ( status === 'draft' ) {
				if ( s.active_ads > 0 ) {
					detailHtml  = '<div class="sub">Ready for a plan.</div>';
					actionsHtml += '<button type="button" class="cta" data-camp-action="buy" data-id="' + c.id + '" style="font-size:10px;padding:4px 10px">Buy a plan</button>';
				} else {
					detailHtml = '<div class="sub">Draft. Get an ad approved, then buy a plan.</div>';
				}
				actionsHtml += '<button type="button" class="ads-btn" data-camp-action="edit-dates" data-id="' + c.id + '">Edit dates</button>';
			} else if ( status === 'active' ) {
				var cap    = parseInt( s.cap, 10 ) || 0;
				var served = parseInt( s.served, 10 ) || 0;
				var activeLine = 'Active until ' + escHtml( endVal || 'end of run' ) + '. ';
				if ( cap > 0 ) {
					activeLine += fmtInt( served ) + ' of ' + fmtInt( cap ) + ' impressions.';
				} else {
					activeLine += fmtInt( served ) + ' impressions.';
				}
				detailHtml = '<div class="sub">' + activeLine + '</div>';
				if ( cap > 0 ) {
					var pct = Math.min( 100, Math.round( served / cap * 100 ) );
					detailHtml += '<div class="ads-progress-wrap">'
						+ '<progress class="ads-progress" value="' + Math.min( served, cap ) + '" max="' + cap + '"></progress>'
						+ '<span class="ads-progress-label">' + pct + '%</span>'
						+ '</div>';
				}
				if ( decision === 'paced' ) {
					detailHtml += '<div class="sub">Spreading your impressions evenly over the run.</div>';
				} else if ( decision === 'cap_reached' ) {
					detailHtml += '<div class="sub">All impressions delivered.</div>';
				} else if ( decision === 'not_started' ) {
					detailHtml += '<div class="sub">Starts ' + escHtml( startVal ) + '.</div>';
				}
				actionsHtml += '<button type="button" class="ads-btn" data-camp-action="pause" data-id="' + c.id + '">Pause</button>';
			} else if ( status === 'paused' ) {
				detailHtml   = '<div class="sub">Paused.</div>';
				actionsHtml += '<button type="button" class="ads-btn" data-camp-action="resume" data-id="' + c.id + '">Resume</button>';
			} else if ( status === 'ended' ) {
				detailHtml = '<div class="sub">Ended.</div>';
			} else if ( status === 'cancelled' ) {
				detailHtml = '<div class="sub">Cancelled.</div>';
			}

			if ( status !== 'cancelled' && status !== 'ended' ) {
				actionsHtml += '<button type="button" class="ads-btn" data-camp-action="targeting" data-id="' + c.id + '">Targeting</button>';
			}

			var rowHtml = '<tr>'
				+ '<td><strong>' + escHtml( c.title ) + '</strong></td>'
				+ '<td>' + statusBadge( status ) + detailHtml + '</td>'
				+ '<td class="mono" style="font-size:10px;color:var(--ink-2)">' + escHtml( startVal || '-' ) + ' to ' + escHtml( endVal || '-' ) + '</td>'
				+ '<td class="mono" style="font-size:10px;color:var(--ink-2)">' + String( adCount ) + ' ad' + ( adCount !== 1 ? 's' : '' ) + '</td>'
				+ '<td><div style="display:flex;gap:6px;flex-wrap:wrap">' + actionsHtml + '</div></td>'
				+ '</tr>';

			if ( openPlanCampId === c.id ) {
				rowHtml += '<tr class="ads-inline-row"><td colspan="5">' + renderPlanChooserHtml( c.id ) + '</td></tr>';
			} else if ( openDateCampId === c.id ) {
				rowHtml += '<tr class="ads-inline-row"><td colspan="5">' + renderDateEditorHtml( c ) + '</td></tr>';
			} else if ( openTargetCampId === c.id ) {
				rowHtml += '<tr class="ads-inline-row"><td colspan="5">' + renderTargetEditorHtml( c ) + '</td></tr>';
			}

			return rowHtml;
		} ).join( '' );

		body.innerHTML = '<div class="ads-table-wrap"><table class="ads-table">'
			+ '<thead><tr><th>Campaign</th><th>Status</th><th>Dates</th><th>Ads</th><th>Actions</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table></div>';

		body.querySelectorAll( '[data-camp-action]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				handleCampaignAction( btn.dataset.campAction, parseInt( btn.dataset.id, 10 ), btn );
			} );
		} );

		body.querySelectorAll( '[data-buy-plan]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				startPlanCheckout( parseInt( btn.dataset.campId, 10 ), parseInt( btn.dataset.buyPlan, 10 ), btn );
			} );
		} );

		if ( openTargetCampId ) {
			bindTargetEditorEvents( body, openTargetCampId );
		}
	}

	function handleCampaignAction( action, campId, btn ) {
		if ( action === 'close-drawer' ) {
			openPlanCampId   = 0;
			openDateCampId   = 0;
			openTargetCampId = 0;
			targetDraft      = null;
			renderCampaigns();
			return;
		}

		if ( action === 'buy' ) {
			openDateCampId   = 0;
			openTargetCampId = 0;
			openPlanCampId   = ( openPlanCampId === campId ) ? 0 : campId;
			renderCampaigns();
			if ( openPlanCampId && plansCache === null ) {
				apiFetch( 'GET', '/me/plans' ).then( function ( list ) {
					plansCache = Array.isArray( list ) ? list : [];
					renderCampaigns();
				} ).catch( function () {
					plansCache = [];
					renderCampaigns();
				} );
			}
			return;
		}

		if ( action === 'edit-dates' ) {
			openPlanCampId   = 0;
			openTargetCampId = 0;
			openDateCampId   = ( openDateCampId === campId ) ? 0 : campId;
			renderCampaigns();
			return;
		}

		if ( action === 'targeting' ) {
			openPlanCampId = 0;
			openDateCampId = 0;
			if ( openTargetCampId === campId ) {
				openTargetCampId = 0;
				targetDraft      = null;
				renderCampaigns();
				return;
			}
			var camp = campaigns.find( function ( c ) { return c.id === campId; } );
			var cur  = ( camp && camp.summary && camp.summary.targets ) ? camp.summary.targets : ( camp && camp.targets ? camp.targets : null );
			openTargetCampId = campId;
			targetDraft      = normalizeTargetsObj( cur );
			renderCampaigns();
			if ( targetsCatalog === null ) {
				apiFetch( 'GET', '/me/targets' ).then( function ( res ) {
					targetsCatalog = ( res && res.dimensions ) ? res : { dimensions: {}, total_requests_30d: 0 };
					renderCampaigns();
				} ).catch( function () {
					targetsCatalog = { dimensions: {}, total_requests_30d: 0 };
					renderCampaigns();
				} );
			}
			return;
		}

		if ( action === 'clear-targets' ) {
			targetDraft = normalizeTargetsObj( null );
			renderCampaigns();
			return;
		}

		if ( action === 'save-targets' ) {
			var tErr = document.getElementById( 'campTargetErr-' + campId );
			if ( tErr ) { tErr.style.display = 'none'; }
			btn.disabled = true;
			btn.textContent = 'Saving...';
			var payload = normalizeTargetsObj( targetDraft );
			apiFetch( 'POST', '/me/campaigns/' + campId, {
				action:  'targets',
				targets: payload,
			} ).then( function ( res ) {
				btn.disabled = false;
				btn.textContent = 'Save';
				if ( ! res || res.error ) {
					if ( tErr ) {
						tErr.textContent   = ( res && res.message ) ? res.message : 'Could not save targeting.';
						tErr.style.display = '';
					}
					return;
				}
				var saved = normalizeTargetsObj( res.targets || payload );
				campaigns = campaigns.map( function ( c ) {
					if ( c.id !== campId ) { return c; }
					var updated = Object.assign( {}, c, { targets: saved } );
					if ( updated.summary ) {
						updated.summary = Object.assign( {}, updated.summary, { targets: saved } );
					}
					return updated;
				} );
				openTargetCampId = 0;
				targetDraft      = null;
				renderCampaigns();
			} ).catch( function () {
				btn.disabled = false;
				btn.textContent = 'Save';
				if ( tErr ) {
					tErr.textContent   = 'Network error. Please try again.';
					tErr.style.display = '';
				}
			} );
			return;
		}

		if ( action === 'save-dates' ) {
			var startVal = getVal( 'editCampStart-' + campId );
			var endVal   = getVal( 'editCampEnd-' + campId );
			var errEl    = document.getElementById( 'campDateErr-' + campId );
			if ( errEl ) { errEl.style.display = 'none'; }
			btn.disabled = true;
			apiFetch( 'POST', '/me/campaigns/' + campId, {
				action:     'update',
				start_date: startVal,
				end_date:   endVal,
			} ).then( function ( res ) {
				btn.disabled = false;
				if ( ! res || res.error ) {
					if ( errEl ) {
						errEl.textContent   = ( res && res.message ) ? res.message : 'Could not update dates.';
						errEl.style.display = '';
					}
					return;
				}
				campaigns = campaigns.map( function ( c ) {
					if ( c.id !== campId ) { return c; }
					var updated = Object.assign( {}, c, { start_date: res.start_date, end_date: res.end_date } );
					if ( updated.summary ) {
						updated.summary = Object.assign( {}, updated.summary, { start: res.start_date, end: res.end_date } );
					}
					return updated;
				} );
				openDateCampId = 0;
				renderCampaigns();
			} ).catch( function () {
				btn.disabled = false;
				if ( errEl ) {
					errEl.textContent   = 'Network error. Please try again.';
					errEl.style.display = '';
				}
			} );
			return;
		}

		if ( action === 'pause' || action === 'resume' ) {
			btn.disabled = true;
			apiFetch( 'POST', '/me/campaigns/' + campId, { action: action } ).then( function ( res ) {
				btn.disabled = false;
				if ( res && res.status ) {
					campaigns = campaigns.map( function ( c ) {
						if ( c.id !== campId ) { return c; }
						var updated = Object.assign( {}, c, { status: res.status } );
						if ( updated.summary ) {
							updated.summary = Object.assign( {}, updated.summary, { status: res.status } );
						}
						return updated;
					} );
					renderCampaigns();
				}
			} ).catch( function () {
				btn.disabled = false;
			} );
		}
	}

	function startPlanCheckout( campId, productId, btn ) {
		var errEl = document.getElementById( 'campCheckoutErr-' + campId );
		if ( errEl ) { errEl.style.display = 'none'; }
		btn.disabled = true;
		var origText = btn.textContent;
		btn.textContent = 'Starting checkout...';

		apiFetch( 'POST', '/me/campaigns/' + campId + '/checkout', { product_id: productId } ).then( function ( res ) {
			if ( res && res.url ) {
				window.location.href = res.url;
				return;
			}
			btn.disabled    = false;
			btn.textContent = origText;
			if ( errEl ) {
				errEl.textContent   = ( res && res.message ) ? res.message : 'Could not start checkout. Please try again.';
				errEl.style.display = '';
			}
		} ).catch( function () {
			btn.disabled    = false;
			btn.textContent = origText;
			if ( errEl ) {
				errEl.textContent   = 'Network error. Please try again.';
				errEl.style.display = '';
			}
		} );
	}

	function populateCampaignDropdown() {
		var sel = document.getElementById( 'adCampaign' );
		if ( ! sel ) { return; }
		var prev = sel.value;
		while ( sel.options.length > 0 ) {
			sel.remove( 0 );
		}
		campaigns.forEach( function ( c ) {
			var opt = document.createElement( 'option' );
			opt.value       = String( c.id );
			opt.textContent = c.title;
			sel.appendChild( opt );
		} );
		if ( prev && campaigns.some( function ( c ) { return String( c.id ) === String( prev ); } ) ) {
			sel.value = prev;
		}
		syncCampaignRequirement();
	}

	// Campaign form toggle.
	var campFormPanel = document.getElementById( 'adsCampaignFormPanel' );
	document.getElementById( 'adsOpenCampaignForm' ) && document.getElementById( 'adsOpenCampaignForm' ).addEventListener( 'click', function () {
		if ( campFormPanel ) { campFormPanel.style.display = ''; }
	} );
	[ 'adsCloseCampaignForm', 'adsCancelCampaign' ].forEach( function ( id ) {
		var el = document.getElementById( id );
		if ( el ) {
			el.addEventListener( 'click', function () {
				if ( campFormPanel ) { campFormPanel.style.display = 'none'; }
			} );
		}
	} );

	// Campaign form submit.
	var campForm = document.getElementById( 'adsNewCampaignForm' );
	if ( campForm ) {
		campForm.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var title = getVal( 'campTitle' );
			if ( ! title ) {
				showMsg( 'adsCampMsg', 'error', 'Campaign name is required.' );
				return;
			}
			var startDate = getVal( 'campStart' );
			var endDate   = getVal( 'campEnd' );
			var submitBtn = campForm.querySelector( '[type=submit]' );
			if ( submitBtn ) { submitBtn.disabled = true; submitBtn.textContent = 'Creating...'; }
			apiFetch( 'POST', '/me/campaigns', {
				title:      title,
				start_date: startDate,
				end_date:   endDate,
			} ).then( function ( res ) {
				if ( submitBtn ) { submitBtn.disabled = false; submitBtn.textContent = 'Create Campaign'; }
				if ( ! res || res.error ) {
					var errText = ( res && res.message ) ? res.message : 'Could not create the campaign. Please try again.';
					showMsg( 'adsCampMsg', 'error', errText );
					return;
				}
				campaigns.push( {
					id:         res.id,
					title:      res.title,
					status:     res.status || 'draft',
					start_date: res.start_date != null ? res.start_date : startDate,
					end_date:   res.end_date != null ? res.end_date : endDate,
					summary: {
						status:     res.status || 'draft',
						plan:       '',
						paid:       false,
						start:      res.start_date != null ? res.start_date : startDate,
						end:        res.end_date != null ? res.end_date : endDate,
						cap:        0,
						served:     0,
						max_ads:    0,
						active_ads: 0,
						zones:      [],
						decision:   'draft',
					},
				} );
				campForm.reset();
				hideMsg( 'adsCampMsg' );
				if ( campFormPanel ) { campFormPanel.style.display = 'none'; }
				renderCampaigns();
				populateCampaignDropdown();
			} ).catch( function () {
				if ( submitBtn ) { submitBtn.disabled = false; submitBtn.textContent = 'Create Campaign'; }
				showMsg( 'adsCampMsg', 'error', 'Network error. Please try again.' );
			} );
		} );
	}

	// ── Admin tab ─────────────────────────────────────────────────────────────
	function loadAdmin() {
		adminLoaded = true;
		Promise.all( [
			apiFetch( 'GET', '/admin/overview' ),
			apiFetch( 'GET', '/admin/pending' ),
			apiFetch( 'GET', '/admin/advertisers' ),
		] ).then( function ( results ) {
			renderAdminOverview( results[0] || {} );
			renderAdminPending( Array.isArray( results[1] ) ? results[1] : [] );
			renderAdminAdvertisers( Array.isArray( results[2] ) ? results[2] : [] );
		} ).catch( function ( err ) {
			console.error( 'GovAds admin load error', err );
		} );
	}

	function renderAdminOverview( o ) {
		setText( 'admKpiImp',         fmtNum( parseInt( o.impressions, 10 ) || 0 ) );
		setText( 'admKpiClk',         fmtNum( parseInt( o.clicks, 10 )      || 0 ) );
		setText( 'admKpiAdvertisers', String( o.advertisers || 0 ) );
		setText( 'admKpiPending',     String( o.pending_ads || 0 ) );

		var badge = document.getElementById( 'navBadgePending' );
		if ( badge ) {
			badge.textContent   = String( o.pending_ads || 0 );
			badge.style.display = o.pending_ads ? '' : 'none';
		}
	}

	function renderAdminPending( pending ) {
		var body = document.getElementById( 'adsAdminPendingBody' );
		if ( ! body ) { return; }

		if ( pending.length === 0 ) {
			body.innerHTML = '<div class="ads-empty">No ads awaiting review.</div>';
			return;
		}

		var byId = {};
		var cards = pending.map( function ( ad ) {
			byId[ ad.id ] = ad;

			var w = parseInt( ad.width, 10 ) || 300;
			var h = parseInt( ad.height, 10 ) || 250;
			var creativeHtml = '';

			if ( ad.type === 'sponsored_chart' ) {
				var chartTitle = ad.chart_title || ( ad.chart_id ? ( 'Chart #' + ad.chart_id ) : 'Unknown chart' );
				var chartLink  = ad.chart_url
					? '<a href="' + escHtml( ad.chart_url ) + '" target="_blank" rel="noopener">' + escHtml( chartTitle ) + '</a>'
					: escHtml( chartTitle );
				creativeHtml = '<div class="ads-review-creative ads-review-sponsored">'
					+ '<div><strong>Chart:</strong> ' + chartLink + '</div>'
					+ '<div><strong>Sponsor name:</strong> ' + escHtml( ad.sponsor_name || '' ) + '</div>'
					+ '<div><strong>Sponsor message:</strong> ' + escHtml( ad.sponsor_text || '' ) + '</div>'
					+ '</div>';
			} else if ( ad.type === 'html5' || ad.html ) {
				creativeHtml = '<div class="ads-review-creative">'
					+ '<div class="sub mono" style="margin-bottom:6px">Stored HTML (escaped text, not rendered)</div>'
					+ '<pre class="ads-src">' + escHtml( ad.html || '' ) + '</pre>'
					+ '</div>';
			} else if ( ad.image_url ) {
				creativeHtml = '<div class="ads-review-creative">'
					+ '<img class="ads-review-img" src="' + escHtml( ad.image_url ) + '" alt="' + escHtml( ad.alt || 'Advertisement' ) + '" width="' + w + '" height="' + h + '" loading="lazy">'
					+ '</div>';
			} else {
				creativeHtml = '<div class="ads-review-creative"><div class="sub mono">No creative image provided.</div></div>';
			}

			var datesText = 'No schedule set';
			if ( ad.start_date || ad.end_date ) {
				datesText = ( ad.start_date || 'Immediate' ) + ' to ' + ( ad.end_date || 'No end date' );
			}

			var advParts = [];
			if ( ad.advertiser )       { advParts.push( escHtml( ad.advertiser ) ); }
			if ( ad.advertiser_email ) { advParts.push( escHtml( ad.advertiser_email ) ); }
			if ( ad.company )          { advParts.push( escHtml( ad.company ) ); }
			var advText = advParts.length ? advParts.join( ', ' ) : 'Unknown';

			var policyText = ad.attested_at
				? 'Policy confirmed on ' + escHtml( ad.attested_at )
				: 'Not confirmed';

			var flags = Array.isArray( ad.flags ) ? ad.flags : [];
			var flagsHtml = flags.map( function ( flag ) {
				return '<div class="ads-flag">Political or issue term match: ' + escHtml( flag ) + '</div>';
			} ).join( '' );

			var block = ( ad.block && typeof ad.block === 'object' ) ? ad.block : { code: '', message: '' };
			var approveBlocked = HARD_BLOCK_CODES.indexOf( block.code ) !== -1;
			var blockMsg = block.message || BLOCK_MESSAGES[ block.code ] || 'This ad cannot be approved.';
			var blockHtml = approveBlocked
				? '<div class="ads-flag">' + escHtml( blockMsg ) + '</div>'
				: '';

			return '<div class="ads-review" id="pending-row-' + ad.id + '">'
				+ '<div class="ads-review-head">'
				+ '<strong>' + escHtml( ad.title ) + '</strong>'
				+ '<span class="mono" style="font-size:11px;color:var(--ink-2)">' + escHtml( ad.size ) + ' (' + escHtml( ad.type ) + ')</span>'
				+ '</div>'
				+ creativeHtml
				+ '<div class="ads-review-meta">'
				+ '<div><strong>Destination URL:</strong> <a href="' + escHtml( ad.target_url ) + '" target="_blank" rel="noopener noreferrer nofollow">' + escHtml( ad.target_url ) + '</a></div>'
				+ ( ad.image_url ? '<div><strong>Image URL:</strong> <span class="mono">' + escHtml( ad.image_url ) + '</span></div>' : '' )
				+ '<div><strong>Alt text:</strong> ' + escHtml( ad.alt || 'None' ) + '</div>'
				+ '<div><strong>Campaign:</strong> ' + escHtml( ad.campaign_title || 'None' ) + '</div>'
				+ '<div><strong>Dates:</strong> ' + escHtml( datesText ) + '</div>'
				+ '<div><strong>Advertiser:</strong> ' + advText + '</div>'
				+ '<div><strong>Policy:</strong> ' + policyText + '</div>'
				+ '</div>'
				+ flagsHtml
				+ blockHtml
				+ '<div class="ads-review-actions">'
				+ '<button type="button" class="ads-btn" data-adm="approve" data-id="' + ad.id + '"' + ( approveBlocked ? ' disabled' : '' ) + '>Approve</button>'
				+ '<button type="button" class="ads-btn danger" data-adm="reject" data-id="' + ad.id + '">Reject</button>'
				+ '<span class="ads-review-err" id="pending-err-' + ad.id + '"></span>'
				+ '</div>'
				+ '</div>';
		} ).join( '' );

		body.innerHTML = '<div class="ads-review-list">' + cards + '</div>';

		body.querySelectorAll( '[data-adm]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var ad = byId[ parseInt( btn.dataset.id, 10 ) ];
				if ( ad ) {
					handleAdminAction( btn.dataset.adm, ad, btn );
				}
			} );
		} );
	}

	function handleAdminAction( action, ad, btn ) {
		var errEl = document.getElementById( 'pending-err-' + ad.id );
		if ( errEl ) { errEl.textContent = ''; }

		var payload = { ad_id: ad.id };

		if ( action === 'reject' ) {
			var reason = window.prompt( 'Reason for the advertiser (required):' );
			if ( reason === null ) { return; }
			reason = String( reason ).trim();
			if ( ! reason ) {
				if ( errEl ) { errEl.textContent = 'A rejection reason is required.'; }
				return;
			}
			payload.reason = reason;
		} else if ( action === 'approve' ) {
			var block = ( ad.block && typeof ad.block === 'object' ) ? ad.block : {};
			if ( HARD_BLOCK_CODES.indexOf( block.code ) !== -1 ) {
				return;
			}
			var flags = Array.isArray( ad.flags ) ? ad.flags : [];
			if ( flags.length ) {
				if ( ! window.confirm( 'This ad matched political or issue terms: ' + flags.join( ', ' ) + '. Approve anyway?' ) ) {
					return;
				}
				payload.override_flags = true;
			}
		}

		btn.disabled = true;
		btn.textContent = '...';

		var path = action === 'approve' ? '/admin/approve' : '/admin/reject';
		apiFetch( 'POST', path, payload ).then( function ( res ) {
			if ( res && res.ok ) {
				var row = document.getElementById( 'pending-row-' + ad.id );
				if ( row && row.parentNode ) { row.parentNode.removeChild( row ); }
				apiFetch( 'GET', '/admin/overview' ).then( renderAdminOverview );
				var list = document.querySelector( '#adsAdminPendingBody .ads-review-list' );
				if ( list && list.children.length === 0 ) {
					document.getElementById( 'adsAdminPendingBody' ).innerHTML = '<div class="ads-empty">No ads awaiting review.</div>';
				}
			} else {
				btn.disabled = false;
				btn.textContent = action === 'approve' ? 'Approve' : 'Reject';
				if ( errEl ) {
					errEl.textContent = ( res && res.message ) ? res.message : 'Action failed. Please try again.';
				}
			}
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = action === 'approve' ? 'Approve' : 'Reject';
			if ( errEl ) {
				errEl.textContent = 'Network error. Please try again.';
			}
		} );
	}

	function renderAdminAdvertisers( list ) {
		var body = document.getElementById( 'adsAdminAdvertisersBody' );
		if ( ! body ) { return; }

		if ( list.length === 0 ) {
			body.innerHTML = '<div class="ads-empty">No advertisers registered yet.</div>';
			return;
		}

		var rows = list.map( function ( a ) {
			var ctr = a.impressions ? ( a.clicks / a.impressions * 100 ).toFixed( 2 ) + '%' : '—';
			var company = a.company ? '<div class="sub">' + escHtml( a.company ) + '</div>' : '';
			return '<tr>'
				+ '<td><strong>' + escHtml( a.name ) + '</strong>' + company + '<div class="sub mono">' + escHtml( a.email ) + '</div></td>'
				+ '<td>' + String( a.ad_count ) + '</td>'
				+ '<td>' + fmtNum( a.impressions ) + '</td>'
				+ '<td>' + fmtNum( a.clicks ) + '</td>'
				+ '<td>' + ctr + '</td>'
				+ '</tr>';
		} ).join( '' );

		body.innerHTML = '<div class="ads-table-wrap"><table class="ads-table">'
			+ '<thead><tr><th>Advertiser</th><th>Ads</th><th>Impressions</th><th>Clicks</th><th>CTR</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table></div>';
	}

	// ── DOM helpers ───────────────────────────────────────────────────────────
	function setText( id, text ) {
		var el = document.getElementById( id );
		if ( el ) { el.textContent = text; }
	}

	function setHtml( id, html ) {
		var el = document.getElementById( id );
		if ( el ) { el.innerHTML = html; }
	}

	function getVal( id ) {
		var el = document.getElementById( id );
		return el ? el.value : '';
	}

	function setVal( id, val ) {
		var el = document.getElementById( id );
		if ( el ) { el.value = val == null ? '' : val; }
	}

	function showMsg( id, type, text ) {
		var el = document.getElementById( id );
		if ( ! el ) { return; }
		el.className   = 'ads-notice ' + type;
		el.textContent = text;
		el.style.display = '';
	}

	function hideMsg( id ) {
		var el = document.getElementById( id );
		if ( el ) { el.style.display = 'none'; }
	}
})();
