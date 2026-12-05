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
	var statsLoaded      = false;
	var adminLoaded      = false;
	var uploadedImageUrl = '';
	var utmTouched       = false;
	var openPlanCampId   = 0;
	var openDateCampId   = 0;

	var ZONE_LABELS = {
		global_footer:         'site footer',
		dashboard_below_hero:  'home page banner',
		riding_report_sidebar: 'riding reports',
		entity_report_sidebar: 'organisation reports',
	};

	var HARD_BLOCK_CODES = [ 'html5_disabled', 'not_attested', 'no_campaign', 'no_image', 'ad_limit' ];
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
		if ( name === 'stats' && ! statsLoaded ) {
			loadStats();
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
			statsLoaded = true;
		} else {
			initErr.stats = true;
			stats = [];
		}

		if ( initErr.stats ) {
			setHtml( 'adsActivityBody', LOAD_ERR_HTML );
			setHtml( 'adsStatsBody', LOAD_ERR_HTML );
			if ( ! initErr.ads ) {
				var activeAds = ads.filter( function ( a ) { return a.status === 'approved'; } ).length;
				setText( 'kpiActive', String( activeAds ) );
			}
		} else {
			renderOverview();
			renderStats();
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
		setHtml( 'adsStatsBody', LOAD_ERR_HTML );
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

		body.innerHTML = '<table class="ads-table">'
			+ '<thead><tr><th>Date</th><th>Impressions</th><th>Clicks</th><th>CTR</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table>';
	}

	// ── Ads list ──────────────────────────────────────────────────────────────
	function renderAdsList() {
		var body = document.getElementById( 'adsListBody' );
		if ( ! body ) { return; }

		if ( ads.length === 0 ) {
			body.innerHTML = '<div class="ads-empty">No ads yet. Click <strong>+ New Ad</strong> to get started.</div>';
			return;
		}

		var rows = ads.map( function ( ad ) {
			var thumb = ad.image_url
				? '<img class="ads-thumb" src="' + escHtml( ad.image_url ) + '" alt="" loading="lazy">'
				: '<div class="ads-thumb-ph">' + escHtml( ad.type ) + '</div>';

			var campName = '';
			if ( ad.campaign_id ) {
				var camp = campaigns.find( function ( c ) { return c.id === ad.campaign_id; } );
				if ( camp ) { campName = '<div class="sub">↳ ' + escHtml( camp.title ) + '</div>'; }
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

			return '<tr>'
				+ '<td>' + thumb + '</td>'
				+ '<td><strong>' + escHtml( ad.title ) + '</strong><div class="sub mono">' + escHtml( ad.size ) + '</div>' + campName + '</td>'
				+ '<td>' + statusBadge( ad.status ) + rejectHtml + '</td>'
				+ '<td class="mono" style="font-size:10px;color:var(--ink-2)">' + escHtml( ad.created ? ad.created.split( ' ' )[0] : '' ) + '</td>'
				+ '<td><div style="display:flex;gap:6px;flex-wrap:wrap">'
				+ ( ad.mine !== false ? '<button type="button" class="ads-btn" data-action="edit" data-id="' + ad.id + '">Edit</button>' : '' )
				+ pauseBtn
				+ ( canManage ? '<button type="button" class="ads-btn danger" data-action="delete" data-id="' + ad.id + '">Delete</button>' : '' )
				+ '</div></td>'
				+ '</tr>';
		} ).join( '' );

		body.innerHTML = '<table class="ads-table">'
			+ '<thead><tr><th>Preview</th><th>Ad</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table>';

		// Bind row action buttons.
		body.querySelectorAll( '[data-action]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				handleAdAction( btn.dataset.action, parseInt( btn.dataset.id, 10 ) );
			} );
		} );
	}

	function handleAdAction( action, adId ) {
		if ( action === 'edit' ) {
			var ad = ads.find( function ( a ) { return a.id === adId; } );
			if ( ad ) { openAdForm( ad ); }
			return;
		}
		if ( action === 'delete' ) {
			if ( ! window.confirm( 'Delete this ad? This cannot be undone.' ) ) { return; }
			apiFetch( 'POST', '/me/ads/' + adId, { action: 'delete' } ).then( function ( res ) {
				if ( res && res.ok ) {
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

	function openAdForm( ad ) {
		var heading   = document.getElementById( 'adsFormHeading' );
		var editId    = document.getElementById( 'adsEditId' );
		var submitBtn = document.getElementById( 'adsFormSubmitBtn' );
		var attestEl  = document.getElementById( 'adAttest' );
		var fileEl    = document.getElementById( 'adImageFile' );
		var utmCheck  = document.getElementById( 'adUtmEnable' );
		var rowUtm    = document.getElementById( 'rowUtm' );

		populateCampaignDropdown();
		utmTouched = false;
		if ( fileEl )   { fileEl.value = ''; }
		if ( utmCheck ) { utmCheck.checked = false; }
		if ( rowUtm )   { rowUtm.style.display = 'none'; }

		if ( ad ) {
			if ( heading )   { heading.textContent = 'Edit Ad'; }
			if ( editId )    { editId.value = String( ad.id ); }
			if ( submitBtn ) { submitBtn.textContent = 'Update Ad'; }
			setVal( 'adTitle',     ad.title );
			setVal( 'adType',      P.html5 ? ad.type : 'image' );
			setVal( 'adSize',      ad.size );
			setImagePreview( ad.image_id || 0, ad.image_url || '', '' );
			setVal( 'adAlt',       ad.alt || '' );
			if ( P.html5 ) { setVal( 'adHtml', '' ); }
			setVal( 'adTargetUrl', ad.target_url );
			if ( ad.campaign_id ) {
				setVal( 'adCampaign', String( ad.campaign_id ) );
			}
			setVal( 'adStartDate', ad.start_date || '' );
			setVal( 'adEndDate',   ad.end_date   || '' );
			if ( attestEl ) { attestEl.checked = false; }
			toggleTypeFields( P.html5 ? ad.type : 'image' );
		} else {
			if ( heading )   { heading.textContent = 'Submit New Ad'; }
			if ( editId )    { editId.value = ''; }
			if ( submitBtn ) { submitBtn.textContent = 'Submit for Review'; }
			var form = document.getElementById( 'adsNewAdForm' );
			if ( form ) { form.reset(); }
			setImagePreview( 0, '', '' );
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
		var rowImg  = document.getElementById( 'rowImageUpload' );
		var rowHtml = document.getElementById( 'rowHtml' );
		if ( rowImg )  { rowImg.style.display  = type === 'image' ? '' : 'none'; }
		if ( rowHtml ) { rowHtml.style.display = type === 'html5' ? '' : 'none'; }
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
			var attestEl = document.getElementById( 'adAttest' );
			var attested = Boolean( attestEl && attestEl.checked );
			var utmOn    = Boolean( utmCheckEl && utmCheckEl.checked );
			var finalUrl = buildTargetUrl( getVal( 'adTargetUrl' ), utmOn, getVal( 'adUtmCampaign' ) );

			var body = {
				title:         getVal( 'adTitle' ),
				type:          P.html5 ? getVal( 'adType' ) : 'image',
				size:          getVal( 'adSize' ),
				image_id:      parseInt( getVal( 'adImageId' ), 10 ) || 0,
				alt:           getVal( 'adAlt' ),
				target_url:    finalUrl,
				campaign_id:   parseInt( getVal( 'adCampaign' ), 10 ) || 0,
				start_date:    getVal( 'adStartDate' ),
				end_date:      getVal( 'adEndDate' ),
				attest_policy: attested,
			};
			if ( P.html5 ) {
				body.html = getVal( 'adHtml' );
			}

			if ( ! body.campaign_id ) {
				showMsg( 'adsFormMsg', 'error', 'Create a campaign first.' );
				return;
			}
			if ( ! body.title || ! body.target_url ) {
				showMsg( 'adsFormMsg', 'error', 'Ad name and destination URL are required.' );
				return;
			}
			if ( body.type === 'image' && ! body.image_id ) {
				showMsg( 'adsFormMsg', 'error', 'Please upload an image that matches the selected ad size.' );
				return;
			}
			if ( ! attested ) {
				showMsg( 'adsFormMsg', 'error', 'Please confirm the ad follows the advertising policy and is not a political or issue ad.' );
				return;
			}

			var submitBtn = document.getElementById( 'adsFormSubmitBtn' );
			if ( submitBtn ) { submitBtn.disabled = true; submitBtn.textContent = 'Saving...'; }

			var method = 'POST';
			var path   = editId ? '/me/ads/' + editId : '/me/ads';
			if ( editId ) { body.action = 'update'; }

			apiFetch( method, path, body ).then( function ( res ) {
				if ( submitBtn ) { submitBtn.disabled = false; }
				if ( ! res || res.error ) {
					if ( submitBtn ) { submitBtn.textContent = editId ? 'Update Ad' : 'Submit for Review'; }
					var errText = ( res && res.message ) ? res.message : 'Could not save the ad. Please try again.';
					showMsg( 'adsFormMsg', 'error', errText );
					return;
				}
				var localImgUrl = ( res && res.image_url ) ? res.image_url : uploadedImageUrl;
				if ( editId ) {
					if ( res.status ) { body.status = res.status; }
					ads = ads.map( function ( a ) {
						return a.id === parseInt( editId, 10 )
							? Object.assign( {}, a, body, { image_url: localImgUrl } )
							: a;
					} );
					showMsg( 'adsFormMsg', 'ok', res.status === 'pending'
						? 'Ad updated. It will be reviewed again before it goes live.'
						: 'Ad updated.' );
					if ( submitBtn ) { submitBtn.textContent = 'Update Ad'; }
				} else {
					ads.unshift( Object.assign( {}, body, {
						id:        res.id,
						image_url: localImgUrl,
						status:    'pending',
						created:   new Date().toISOString().slice( 0, 10 ),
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
			}

			return rowHtml;
		} ).join( '' );

		body.innerHTML = '<table class="ads-table">'
			+ '<thead><tr><th>Campaign</th><th>Status</th><th>Dates</th><th>Ads</th><th>Actions</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table>';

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
	}

	function handleCampaignAction( action, campId, btn ) {
		if ( action === 'close-drawer' ) {
			openPlanCampId = 0;
			openDateCampId = 0;
			renderCampaigns();
			return;
		}

		if ( action === 'buy' ) {
			openDateCampId = 0;
			openPlanCampId = ( openPlanCampId === campId ) ? 0 : campId;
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
			openPlanCampId = 0;
			openDateCampId = ( openDateCampId === campId ) ? 0 : campId;
			renderCampaigns();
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

	// ── Stats ─────────────────────────────────────────────────────────────────
	function loadStats() {
		var days = getVal( 'statsDays' ) || '30';
		var body = document.getElementById( 'adsStatsBody' );
		if ( body ) { body.innerHTML = '<div class="ads-loading">Loading</div>'; }
		apiFetch( 'GET', '/stats?days=' + days ).then( function ( data ) {
			if ( ! Array.isArray( data ) ) {
				setHtml( 'adsStatsBody', LOAD_ERR_HTML );
				return;
			}
			stats       = data;
			statsLoaded = true;
			renderStats();
			renderOverview();
		} ).catch( function () {
			setHtml( 'adsStatsBody', LOAD_ERR_HTML );
		} );
	}

	var statsDaysSel = document.getElementById( 'statsDays' );
	if ( statsDaysSel ) {
		statsDaysSel.addEventListener( 'change', loadStats );
	}

	var downloadCsvBtn = document.getElementById( 'adsDownloadCsv' );
	if ( downloadCsvBtn ) {
		downloadCsvBtn.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			var lines = [ 'Date,Ad ID,Zone ID,Impressions,Clicks,CTR' ];
			stats.forEach( function ( r ) {
				var row = [
					r.stat_date || '',
					r.ad_id || '',
					r.zone_id || '',
					r.impressions != null ? r.impressions : 0,
					r.clicks != null ? r.clicks : 0,
					r.ctr != null ? r.ctr : '',
				].map( csvSafeCell ).join( ',' );
				lines.push( row );
			} );
			var blob = new Blob( [ lines.join( '\r\n' ) + '\r\n' ], { type: 'text/csv;charset=utf-8;' } );
			var url  = URL.createObjectURL( blob );
			var a    = document.createElement( 'a' );
			a.href     = url;
			a.download = 'govdata-ad-stats.csv';
			document.body.appendChild( a );
			a.click();
			document.body.removeChild( a );
			setTimeout( function () { URL.revokeObjectURL( url ); }, 1000 );
		} );
	}

	function renderStats() {
		var body = document.getElementById( 'adsStatsBody' );
		if ( ! body ) { return; }

		if ( stats.length === 0 ) {
			body.innerHTML = '<div class="ads-empty">No stats available yet. Stats appear once your ad starts serving.</div>';
			return;
		}

		// Aggregate per ad.
		var perAd = {};
		stats.forEach( function ( r ) {
			var aid = r.ad_id;
			if ( ! perAd[ aid ] ) { perAd[ aid ] = { imp: 0, clk: 0, daily: [] }; }
			perAd[ aid ].imp  += parseInt( r.impressions, 10 ) || 0;
			perAd[ aid ].clk  += parseInt( r.clicks, 10 )      || 0;
			perAd[ aid ].daily.push( parseInt( r.impressions, 10 ) || 0 );
		} );

		// Sort by impressions desc.
		var adIds = Object.keys( perAd ).sort( function ( a, b ) {
			return perAd[ b ].imp - perAd[ a ].imp;
		} );

		var rows = adIds.map( function ( aid ) {
			var d    = perAd[ aid ];
			var ctr  = d.imp ? ( d.clk / d.imp * 100 ).toFixed( 2 ) + '%' : '—';
			var ad   = ads.find( function ( a ) { return String( a.id ) === String( aid ); } );
			var name = ad ? escHtml( ad.title ) : 'Ad #' + aid;
			var size = ad ? '<div class="sub mono">' + escHtml( ad.size ) + '</div>' : '';
			var spark = buildSparkline( d.daily.reverse() );

			return '<tr>'
				+ '<td><strong>' + name + '</strong>' + size + '</td>'
				+ '<td>' + fmtNum( d.imp ) + '</td>'
				+ '<td>' + fmtNum( d.clk ) + '</td>'
				+ '<td>' + ctr + '</td>'
				+ '<td class="ads-spark-cell">' + spark + '</td>'
				+ '</tr>';
		} ).join( '' );

		body.innerHTML = '<table class="ads-table">'
			+ '<thead><tr><th>Ad</th><th>Impressions</th><th>Clicks</th><th>CTR</th><th>Trend</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table>';
	}

	function buildSparkline( vals ) {
		var n = vals.length;
		if ( n < 2 ) { return '—'; }
		var max = Math.max.apply( null, vals ) || 1;
		var w = 80, h = 24;
		var pts = vals.map( function ( v, i ) {
			var x = Math.round( i / ( n - 1 ) * w );
			var y = Math.round( ( 1 - v / max ) * ( h - 4 ) + 2 );
			return x + ',' + y;
		} ).join( ' ' );
		return '<svg width="' + w + '" height="' + h + '" aria-hidden="true">'
			+ '<polyline points="' + pts + '" fill="none" stroke="var(--accent)" stroke-width="1.5" stroke-linejoin="round"/>'
			+ '</svg>';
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

			if ( ad.type === 'html5' || ad.html ) {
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
			var blockHtml = approveBlocked
				? '<div class="ads-flag">' + escHtml( block.message || 'This ad cannot be approved.' ) + '</div>'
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

		body.innerHTML = '<table class="ads-table">'
			+ '<thead><tr><th>Advertiser</th><th>Ads</th><th>Impressions</th><th>Clicks</th><th>CTR</th></tr></thead>'
			+ '<tbody>' + rows + '</tbody>'
			+ '</table>';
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
