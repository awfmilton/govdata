/**
 * GovData Ad Services: Advertiser Stats Dashboard (D3 v7)
 *
 * Plain ES5 IIFE. Reads window.GOVADS_PORTAL and window.d3.
 * Degrades to data tables only when window.d3 is not available.
 */
(function () {
	'use strict';

	var P = window.GOVADS_PORTAL;
	if ( ! P || ! P.canAds ) { return; }

	var REST  = P.rest;
	var NONCE = P.nonce;

	var state = {
		days:           30,
		advertiserId:   0,
		loaded:         false,
		advLoaded:      false,
		data:           null,
		drawers:        [],
		resizeObs:      null,
	};

	function escHtml( s ) {
		return String( s == null ? '' : s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	function fmtInt( n ) {
		var v = Math.round( Number( n ) || 0 );
		return v.toLocaleString ? v.toLocaleString( 'en-CA' ) : String( v );
	}

	function fmtShort( n ) {
		var v = Number( n ) || 0;
		var a = Math.abs( v );
		if ( a >= 1e6 ) { return ( v / 1e6 ).toFixed( 1 ).replace( /\.0$/, '' ) + 'M'; }
		if ( a >= 1e3 ) { return ( v / 1e3 ).toFixed( 1 ).replace( /\.0$/, '' ) + 'k'; }
		return String( Math.round( v ) );
	}

	function fmtPct( clk, imp ) {
		if ( ! imp ) { return '0.00%'; }
		return ( ( clk / imp ) * 100 ).toFixed( 2 ) + '%';
	}

	function theme() {
		var cs = getComputedStyle( document.documentElement );
		var v  = function ( name, fallback ) {
			return ( cs.getPropertyValue( name ) || '' ).trim() || fallback;
		};
		return {
			accent: v( '--accent', '#00a0d2' ),
			warn:   v( '--warn', '#ffb454' ),
			pos:    v( '--pos', '#3ddc97' ),
			neg:    v( '--neg', '#ff6b6b' ),
			ink0:   v( '--ink-0', '#e6edf3' ),
			ink1:   v( '--ink-1', '#c9d1d9' ),
			ink2:   v( '--ink-2', '#8b949e' ),
			ink3:   v( '--ink-3', '#6e7681' ),
			line:   v( '--line', '#30363d' ),
			bg1:    v( '--bg-1', '#0d1117' ),
			bg2:    v( '--bg-2', '#161b22' ),
		};
	}

	function apiFetch( path ) {
		return fetch( REST + path, {
			method:      'GET',
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': NONCE,
			},
		} ).then( function ( r ) {
			return r.json().catch( function () { return {}; } ).then( function ( data ) {
				if ( ! r.ok ) {
					var msg = ( data && data.message ) ? data.message : 'Could not load stats.';
					throw new Error( msg );
				}
				return data;
			} );
		} );
	}

	function dayX( ymd ) {
		var d = new Date( String( ymd ) + 'T00:00:00Z' );
		var y = d.getUTCFullYear();
		return y + ( d.getTime() - Date.UTC( y, 0, 1 ) ) / ( Date.UTC( y + 1, 0, 1 ) - Date.UTC( y, 0, 1 ) );
	}

	function dayLabel( x ) {
		var y  = Math.floor( x );
		var ms = Date.UTC( y, 0, 1 ) + ( x - y ) * ( Date.UTC( y + 1, 0, 1 ) - Date.UTC( y, 0, 1 ) );
		return new Date( ms ).toISOString().slice( 0, 10 );
	}

	function shortDate( ymd ) {
		var months = [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ];
		var parts  = String( ymd || '' ).split( '-' );
		if ( parts.length !== 3 ) { return String( ymd || '' ); }
		var m = parseInt( parts[1], 10 ) - 1;
		var d = parseInt( parts[2], 10 );
		return ( months[ m ] || parts[1] ) + ' ' + d;
	}

	function wrapText( text, maxChars ) {
		var words = String( text || '' ).split( /\s+/ );
		var lines = [];
		var cur   = '';
		words.forEach( function ( w ) {
			if ( cur && ( cur.length + 1 + w.length ) > maxChars ) {
				lines.push( cur );
				cur = w;
			} else {
				cur = cur ? cur + ' ' + w : w;
			}
		} );
		if ( cur ) { lines.push( cur ); }
		return lines.length ? lines : [ '' ];
	}

	function updateCsvLink() {
		var link = document.getElementById( 'adsDownloadCsv' );
		if ( ! link ) { return; }
		var qs = 'days=' + encodeURIComponent( String( state.days ) );
		if ( P.isAdmin && state.advertiserId > 0 ) {
			qs += '&advertiser_id=' + encodeURIComponent( String( state.advertiserId ) );
		}
		qs += '&_wpnonce=' + encodeURIComponent( NONCE );
		link.href = REST + '/stats/v2.csv?' + qs;
	}

	function updatePeriodButtons() {
		document.querySelectorAll( '[data-stats-days]' ).forEach( function ( btn ) {
			var on = parseInt( btn.getAttribute( 'data-stats-days' ), 10 ) === state.days;
			btn.classList.toggle( 'active', on );
			btn.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
		} );
	}

	function loadAdvertisers() {
		if ( ! P.isAdmin || state.advLoaded ) { return; }
		var sel = document.getElementById( 'statsAdvertiser' );
		if ( ! sel ) { return; }
		state.advLoaded = true;
		apiFetch( '/admin/advertisers' ).then( function ( list ) {
			if ( ! Array.isArray( list ) ) { return; }
			while ( sel.options.length > 1 ) {
				sel.remove( 1 );
			}
			list.forEach( function ( a ) {
				var opt = document.createElement( 'option' );
				opt.value       = String( a.id );
				opt.textContent = a.company ? ( a.name + ' (' + a.company + ')' ) : a.name;
				sel.appendChild( opt );
			} );
		} ).catch( function () {
			state.advLoaded = false;
		} );
	}

	function clearResizeObserver() {
		if ( state.resizeObs ) {
			state.resizeObs.disconnect();
			state.resizeObs = null;
		}
		state.drawers = [];
	}

	function registerChart( host, drawFn ) {
		if ( ! host || ! window.d3 ) { return; }
		var rec = { host: host, draw: drawFn, width: host.clientWidth };
		state.drawers.push( rec );
		drawFn( host );
		if ( window.ResizeObserver ) {
			if ( ! state.resizeObs ) {
				state.resizeObs = new ResizeObserver( function () {
					state.drawers.forEach( function ( r ) {
						var w = r.host.clientWidth;
						if ( w > 0 && w !== r.width ) {
							r.width = w;
							r.draw( r.host );
						}
					} );
				} );
			}
			state.resizeObs.observe( host );
		}
	}

	function redrawAll() {
		state.drawers.forEach( function ( r ) {
			if ( r.host && r.host.clientWidth > 0 ) {
				r.width = r.host.clientWidth;
				r.draw( r.host );
			}
		} );
	}

	document.addEventListener( 'pt:theme', redrawAll );

	function createSvg( host, width, height, ariaLabel ) {
		host.innerHTML = '';
		return d3.select( host )
			.append( 'svg' )
			.attr( 'xmlns', 'http://www.w3.org/2000/svg' )
			.attr( 'viewBox', '0 0 ' + width + ' ' + height )
			.attr( 'width', width )
			.attr( 'height', height )
			.style( 'width', '100%' )
			.style( 'height', height + 'px' )
			.style( 'display', 'block' )
			.attr( 'role', 'img' )
			.attr( 'aria-label', ariaLabel );
	}

	function createTip( host ) {
		host.style.position = 'relative';
		var tip = document.createElement( 'div' );
		tip.className = 'ads-chart-tip';
		tip.style.display = 'none';
		host.appendChild( tip );
		return tip;
	}

	function positionTip( tip, host, cx, cy ) {
		tip.style.display = 'block';
		var W = host.clientWidth || 300;
		var tw = tip.offsetWidth || 120;
		var left = cx + 12;
		if ( left + tw > W - 6 ) {
			left = cx - tw - 12;
		}
		tip.style.left = Math.max( 4, left ) + 'px';
		tip.style.top  = Math.max( 4, cy ) + 'px';
	}

	// ── Chart 1: Daily impressions and clicks (small-multiples pair) ──────────
	function drawDailyChart( host, daily ) {
		var t = theme();
		var W = Math.max( 260, host.clientWidth || 600 );
		var H = 290;
		var m = { l: 48, r: 16, t: 24, b: 26 };
		var gap = 30;
		var panelH = Math.floor( ( H - m.t - m.b - gap ) / 2 );
		var topY0 = m.t;
		var topY1 = m.t + panelH;
		var botY0 = topY1 + gap;
		var botY1 = botY0 + panelH;

		var rows = daily.map( function ( r ) {
			return {
				date:        String( r.date || '' ),
				x:           dayX( r.date ),
				impressions: parseInt( r.impressions, 10 ) || 0,
				clicks:      parseInt( r.clicks, 10 ) || 0,
			};
		} );

		var totImp = 0, totClk = 0, peak = rows[0] || { date: '', impressions: 0 };
		rows.forEach( function ( r ) {
			totImp += r.impressions;
			totClk += r.clicks;
			if ( r.impressions > peak.impressions ) { peak = r; }
		} );

		var label = 'Daily impressions and clicks over the last ' + state.days + ' days. '
			+ 'Total ' + fmtInt( totImp ) + ' impressions and ' + fmtInt( totClk ) + ' clicks. '
			+ ( peak.date ? 'Highest day: ' + peak.date + ' with ' + fmtInt( peak.impressions ) + ' impressions.' : '' );

		var svg = createSvg( host, W, H, label );
		var tip = createTip( host );

		var xDomain = d3.extent( rows, function ( r ) { return r.x; } );
		if ( xDomain[0] === xDomain[1] ) {
			xDomain = [ xDomain[0] - 0.002, xDomain[1] + 0.002 ];
		}
		var x = d3.scaleLinear().domain( xDomain ).range( [ m.l, W - m.r ] );
		var yImp = d3.scaleLinear()
			.domain( [ 0, Math.max( 1, d3.max( rows, function ( r ) { return r.impressions; } ) || 1 ) * 1.1 ] )
			.nice( 3 )
			.range( [ topY1, topY0 ] );
		var yClk = d3.scaleLinear()
			.domain( [ 0, Math.max( 1, d3.max( rows, function ( r ) { return r.clicks; } ) || 1 ) * 1.1 ] )
			.nice( 3 )
			.range( [ botY1, botY0 ] );

		// Panel headers.
		svg.append( 'text' )
			.attr( 'x', m.l )
			.attr( 'y', topY0 - 8 )
			.attr( 'fill', t.ink1 )
			.style( 'font-family', '"JetBrains Mono", monospace' )
			.style( 'font-size', '10px' )
			.text( 'IMPRESSIONS' );

		svg.append( 'text' )
			.attr( 'x', m.l )
			.attr( 'y', botY0 - 8 )
			.attr( 'fill', t.ink1 )
			.style( 'font-family', '"JetBrains Mono", monospace' )
			.style( 'font-size', '10px' )
			.text( 'CLICKS' );

		// Gridlines and y axes.
		[ [ yImp, topY1 ], [ yClk, botY1 ] ].forEach( function ( pair ) {
			var ys = pair[0];
			svg.append( 'g' )
				.attr( 'transform', 'translate(' + m.l + ',0)' )
				.call( d3.axisLeft( ys ).ticks( 3 ).tickSize( -( W - m.l - m.r ) ).tickFormat( '' ) )
				.call( function ( g ) {
					g.select( '.domain' ).remove();
					g.selectAll( 'line' ).attr( 'stroke', t.line ).attr( 'opacity', 0.35 );
				} );
			var ay = svg.append( 'g' )
				.attr( 'transform', 'translate(' + m.l + ',0)' )
				.call( d3.axisLeft( ys ).ticks( 3 ).tickFormat( fmtShort ) );
			ay.selectAll( 'text' ).attr( 'fill', t.ink2 ).style( 'font-family', '"JetBrains Mono", monospace' ).style( 'font-size', '10px' );
			ay.selectAll( 'path,line' ).attr( 'stroke', t.line );
		} );

		// Shared x-axis at bottom.
		var tickCount = Math.max( 2, Math.min( rows.length, Math.floor( ( W - m.l - m.r ) / 75 ) ) );
		var ax = svg.append( 'g' )
			.attr( 'transform', 'translate(0,' + botY1 + ')' )
			.call( d3.axisBottom( x ).ticks( tickCount ).tickFormat( function ( v ) { return shortDate( dayLabel( v ) ); } ) );
		ax.selectAll( 'text' ).attr( 'fill', t.ink2 ).style( 'font-family', '"JetBrains Mono", monospace' ).style( 'font-size', '10px' );
		ax.selectAll( 'path,line' ).attr( 'stroke', t.line );

		// Baseline for top panel.
		svg.append( 'line' )
			.attr( 'x1', m.l ).attr( 'x2', W - m.r )
			.attr( 'y1', topY1 ).attr( 'y2', topY1 )
			.attr( 'stroke', t.line );

		// Lines.
		var impLine = d3.line().x( function ( r ) { return x( r.x ); } ).y( function ( r ) { return yImp( r.impressions ); } );
		var clkLine = d3.line().x( function ( r ) { return x( r.x ); } ).y( function ( r ) { return yClk( r.clicks ); } );

		if ( rows.length > 1 ) {
			svg.append( 'path' ).datum( rows ).attr( 'fill', 'none' ).attr( 'stroke', t.accent ).attr( 'stroke-width', 2 ).attr( 'd', impLine );
			svg.append( 'path' ).datum( rows ).attr( 'fill', 'none' ).attr( 'stroke', t.pos ).attr( 'stroke-width', 2 ).attr( 'd', clkLine );
		} else if ( rows.length === 1 ) {
			svg.append( 'circle' ).attr( 'cx', x( rows[0].x ) ).attr( 'cy', yImp( rows[0].impressions ) ).attr( 'r', 3.5 ).attr( 'fill', t.accent );
			svg.append( 'circle' ).attr( 'cx', x( rows[0].x ) ).attr( 'cy', yClk( rows[0].clicks ) ).attr( 'r', 3.5 ).attr( 'fill', t.pos );
		}

		// Hover crosshair + dots.
		var vline = svg.append( 'line' )
			.attr( 'y1', topY0 ).attr( 'y2', botY1 )
			.attr( 'stroke', t.ink2 ).attr( 'stroke-dasharray', '3,3' )
			.style( 'display', 'none' );
		var dotImp = svg.append( 'circle' ).attr( 'r', 3.5 ).attr( 'fill', t.accent ).attr( 'stroke', t.bg2 ).attr( 'stroke-width', 1.5 ).style( 'display', 'none' );
		var dotClk = svg.append( 'circle' ).attr( 'r', 3.5 ).attr( 'fill', t.pos ).attr( 'stroke', t.bg2 ).attr( 'stroke-width', 1.5 ).style( 'display', 'none' );

		function onMove( ev ) {
			var rect = host.getBoundingClientRect();
			var px   = ev.clientX - rect.left;
			var xv   = x.invert( px );
			var best = rows[0];
			var dist = Infinity;
			for ( var i = 0; i < rows.length; i++ ) {
				var d = Math.abs( rows[i].x - xv );
				if ( d < dist ) { dist = d; best = rows[i]; }
			}
			var cx = x( best.x );
			vline.attr( 'x1', cx ).attr( 'x2', cx ).style( 'display', null );
			dotImp.attr( 'cx', cx ).attr( 'cy', yImp( best.impressions ) ).style( 'display', null );
			dotClk.attr( 'cx', cx ).attr( 'cy', yClk( best.clicks ) ).style( 'display', null );
			tip.textContent = best.date
				+ ' | Impressions: ' + fmtInt( best.impressions )
				+ ' | Clicks: ' + fmtInt( best.clicks )
				+ ' | CTR: ' + fmtPct( best.clicks, best.impressions );
			positionTip( tip, host, cx, topY0 + 4 );
		}

		function onLeave() {
			vline.style( 'display', 'none' );
			dotImp.style( 'display', 'none' );
			dotClk.style( 'display', 'none' );
			tip.style.display = 'none';
		}

		svg.append( 'rect' )
			.attr( 'x', m.l ).attr( 'y', topY0 )
			.attr( 'width', Math.max( 1, W - m.l - m.r ) )
			.attr( 'height', Math.max( 1, botY1 - topY0 ) )
			.attr( 'fill', 'transparent' )
			.style( 'touch-action', 'pan-y' )
			.on( 'pointermove', onMove )
			.on( 'pointerdown', onMove )
			.on( 'pointerleave', onLeave );
	}

	// ── Chart 2: Daily CTR line chart ─────────────────────────────────────────
	function drawCtrChart( host, daily ) {
		var t = theme();
		var W = Math.max( 260, host.clientWidth || 600 );
		var H = 190;
		var m = { l: 48, r: 16, t: 14, b: 26 };

		var totImp = 0, totClk = 0;
		var rows = daily.map( function ( r ) {
			var imp = parseInt( r.impressions, 10 ) || 0;
			var clk = parseInt( r.clicks, 10 ) || 0;
			totImp += imp;
			totClk += clk;
			return {
				date:        String( r.date || '' ),
				x:           dayX( r.date ),
				impressions: imp,
				clicks:      clk,
				ctr:         imp > 0 ? ( clk / imp ) * 100 : 0,
			};
		} );

		var label = 'Daily click-through rate over the last ' + state.days + ' days. Overall CTR: ' + fmtPct( totClk, totImp ) + '.';
		var svg = createSvg( host, W, H, label );
		var tip = createTip( host );

		var xDomain = d3.extent( rows, function ( r ) { return r.x; } );
		if ( xDomain[0] === xDomain[1] ) {
			xDomain = [ xDomain[0] - 0.002, xDomain[1] + 0.002 ];
		}
		var maxCtr = d3.max( rows, function ( r ) { return r.ctr; } ) || 1;
		var x = d3.scaleLinear().domain( xDomain ).range( [ m.l, W - m.r ] );
		var y = d3.scaleLinear().domain( [ 0, Math.max( 0.5, maxCtr * 1.15 ) ] ).nice( 4 ).range( [ H - m.b, m.t ] );

		svg.append( 'g' )
			.attr( 'transform', 'translate(' + m.l + ',0)' )
			.call( d3.axisLeft( y ).ticks( 4 ).tickSize( -( W - m.l - m.r ) ).tickFormat( '' ) )
			.call( function ( g ) {
				g.select( '.domain' ).remove();
				g.selectAll( 'line' ).attr( 'stroke', t.line ).attr( 'opacity', 0.35 );
			} );

		var ay = svg.append( 'g' )
			.attr( 'transform', 'translate(' + m.l + ',0)' )
			.call( d3.axisLeft( y ).ticks( 4 ).tickFormat( function ( d ) { return d.toFixed( 1 ) + '%'; } ) );
		ay.selectAll( 'text' ).attr( 'fill', t.ink2 ).style( 'font-family', '"JetBrains Mono", monospace' ).style( 'font-size', '10px' );
		ay.selectAll( 'path,line' ).attr( 'stroke', t.line );

		var tickCount = Math.max( 2, Math.min( rows.length, Math.floor( ( W - m.l - m.r ) / 75 ) ) );
		var ax = svg.append( 'g' )
			.attr( 'transform', 'translate(0,' + ( H - m.b ) + ')' )
			.call( d3.axisBottom( x ).ticks( tickCount ).tickFormat( function ( v ) { return shortDate( dayLabel( v ) ); } ) );
		ax.selectAll( 'text' ).attr( 'fill', t.ink2 ).style( 'font-family', '"JetBrains Mono", monospace' ).style( 'font-size', '10px' );
		ax.selectAll( 'path,line' ).attr( 'stroke', t.line );

		var line = d3.line().x( function ( r ) { return x( r.x ); } ).y( function ( r ) { return y( r.ctr ); } );
		if ( rows.length > 1 ) {
			svg.append( 'path' ).datum( rows ).attr( 'fill', 'none' ).attr( 'stroke', t.warn ).attr( 'stroke-width', 2 ).attr( 'd', line );
		} else if ( rows.length === 1 ) {
			svg.append( 'circle' ).attr( 'cx', x( rows[0].x ) ).attr( 'cy', y( rows[0].ctr ) ).attr( 'r', 3.5 ).attr( 'fill', t.warn );
		}

		var vline = svg.append( 'line' )
			.attr( 'y1', m.t ).attr( 'y2', H - m.b )
			.attr( 'stroke', t.ink2 ).attr( 'stroke-dasharray', '3,3' )
			.style( 'display', 'none' );
		var dot = svg.append( 'circle' ).attr( 'r', 3.5 ).attr( 'fill', t.warn ).attr( 'stroke', t.bg2 ).attr( 'stroke-width', 1.5 ).style( 'display', 'none' );

		function onMove( ev ) {
			var rect = host.getBoundingClientRect();
			var px   = ev.clientX - rect.left;
			var xv   = x.invert( px );
			var best = rows[0];
			var dist = Infinity;
			for ( var i = 0; i < rows.length; i++ ) {
				var d = Math.abs( rows[i].x - xv );
				if ( d < dist ) { dist = d; best = rows[i]; }
			}
			var cx = x( best.x );
			vline.attr( 'x1', cx ).attr( 'x2', cx ).style( 'display', null );
			dot.attr( 'cx', cx ).attr( 'cy', y( best.ctr ) ).style( 'display', null );
			tip.textContent = best.date + ' | CTR: ' + best.ctr.toFixed( 2 ) + '% (' + fmtInt( best.clicks ) + ' / ' + fmtInt( best.impressions ) + ')';
			positionTip( tip, host, cx, m.t + 4 );
		}

		function onLeave() {
			vline.style( 'display', 'none' );
			dot.style( 'display', 'none' );
			tip.style.display = 'none';
		}

		svg.append( 'rect' )
			.attr( 'x', m.l ).attr( 'y', m.t )
			.attr( 'width', Math.max( 1, W - m.l - m.r ) )
			.attr( 'height', Math.max( 1, H - m.t - m.b ) )
			.attr( 'fill', 'transparent' )
			.style( 'touch-action', 'pan-y' )
			.on( 'pointermove', onMove )
			.on( 'pointerdown', onMove )
			.on( 'pointerleave', onLeave );
	}

	// ── Charts 3 & 4: Horizontal bar chart (placement / page type) ────────────
	function drawHBarChart( host, items, titleText, barColor ) {
		var t = theme();
		var rows = ( items || [] ).slice().sort( function ( a, b ) {
			return ( parseInt( b.impressions, 10 ) || 0 ) - ( parseInt( a.impressions, 10 ) || 0 );
		} );

		if ( ! rows.length ) {
			host.innerHTML = '<div class="ads-empty">No data for this period.</div>';
			return;
		}

		var W      = Math.max( 260, host.clientWidth || 400 );
		var narrow = W < 420;
		var lw     = narrow ? 108 : 150;
		var rowH   = narrow ? 38 : 34;
		var m      = { t: 8, r: 58, b: 24, l: lw };
		var H      = m.t + m.b + rows.length * rowH;

		var summary = rows.map( function ( r ) {
			return ( r.label || r.zone || r.topic || '' ) + ': ' + fmtInt( r.impressions );
		} ).join( '; ' );
		var svg = createSvg( host, W, H, titleText + ' over the last ' + state.days + ' days. ' + summary + '.' );
		var tip = createTip( host );

		var maxImp = d3.max( rows, function ( r ) { return parseInt( r.impressions, 10 ) || 0; } ) || 1;
		var x = d3.scaleLinear().domain( [ 0, maxImp ] ).nice( 3 ).range( [ m.l, W - m.r ] );
		var y = d3.scaleBand()
			.domain( rows.map( function ( r, i ) { return i; } ) )
			.range( [ m.t, H - m.b ] )
			.padding( 0.25 );

		var ax = svg.append( 'g' )
			.attr( 'transform', 'translate(0,' + ( H - m.b ) + ')' )
			.call( d3.axisBottom( x ).ticks( Math.max( 2, Math.floor( ( W - m.l - m.r ) / 65 ) ) ).tickFormat( fmtShort ) );
		ax.selectAll( 'text' ).attr( 'fill', t.ink2 ).style( 'font-family', '"JetBrains Mono", monospace' ).style( 'font-size', '10px' );
		ax.selectAll( 'path,line' ).attr( 'stroke', t.line );

		rows.forEach( function ( r, idx ) {
			var imp   = parseInt( r.impressions, 10 ) || 0;
			var clk   = parseInt( r.clicks, 10 ) || 0;
			var lbl   = String( r.label || r.zone || r.topic || 'Other' );
			var by    = y( idx );
			var bh    = y.bandwidth();
			var lines = wrapText( lbl, Math.floor( ( lw - 12 ) / 6.2 ) ).slice( 0, 2 );

			var txt = svg.append( 'text' )
				.attr( 'x', m.l - 8 )
				.attr( 'y', by + bh / 2 - ( lines.length - 1 ) * 5.5 + 3.5 )
				.attr( 'text-anchor', 'end' )
				.attr( 'fill', t.ink1 )
				.style( 'font-family', '"Montserrat", sans-serif' )
				.style( 'font-size', '11px' );
			lines.forEach( function ( ln, li ) {
				txt.append( 'tspan' ).attr( 'x', m.l - 8 ).attr( 'dy', li ? 12 : 0 ).text( ln );
			} );

			svg.append( 'rect' )
				.attr( 'x', m.l )
				.attr( 'y', by )
				.attr( 'width', Math.max( 2, x( imp ) - m.l ) )
				.attr( 'height', bh )
				.attr( 'rx', 2 )
				.attr( 'fill', barColor )
				.on( 'pointermove', function ( ev ) {
					var rect = host.getBoundingClientRect();
					tip.textContent = lbl + ' | Impressions: ' + fmtInt( imp ) + ' | Clicks: ' + fmtInt( clk ) + ' | CTR: ' + fmtPct( clk, imp );
					positionTip( tip, host, ev.clientX - rect.left, Math.max( 4, by - 6 ) );
				} )
				.on( 'pointerleave', function () { tip.style.display = 'none'; } );

			svg.append( 'text' )
				.attr( 'x', x( imp ) + 6 )
				.attr( 'y', by + bh / 2 + 3.5 )
				.attr( 'fill', t.ink1 )
				.style( 'font-family', '"JetBrains Mono", monospace' )
				.style( 'font-size', '10px' )
				.text( fmtInt( imp ) );
		} );
	}

	// ── Save SVG as 2x PNG (client-side only) ─────────────────────────────────
	function inlineComputedStyles( origNode, cloneNode ) {
		if ( origNode.nodeType !== 1 || cloneNode.nodeType !== 1 ) { return; }
		var tag = origNode.tagName.toLowerCase();
		if ( [ 'text', 'tspan', 'path', 'line', 'rect', 'circle', 'polyline' ].indexOf( tag ) !== -1 ) {
			var cs = getComputedStyle( origNode );
			if ( tag === 'text' || tag === 'tspan' ) {
				cloneNode.setAttribute( 'fill', cs.fill || '#c9d1d9' );
				cloneNode.style.fontFamily = cs.fontFamily || 'sans-serif';
				cloneNode.style.fontSize   = cs.fontSize || '10px';
				cloneNode.style.fontWeight = cs.fontWeight || '400';
			} else {
				cloneNode.setAttribute( 'fill', cs.fill || 'none' );
				cloneNode.setAttribute( 'stroke', cs.stroke || 'none' );
				if ( cs.strokeWidth ) { cloneNode.setAttribute( 'stroke-width', cs.strokeWidth ); }
				if ( cs.strokeDasharray && cs.strokeDasharray !== 'none' ) {
					cloneNode.setAttribute( 'stroke-dasharray', cs.strokeDasharray );
				}
				if ( cs.opacity ) { cloneNode.setAttribute( 'opacity', cs.opacity ); }
			}
		}
		var oKids = origNode.childNodes;
		var cKids = cloneNode.childNodes;
		for ( var i = 0; i < oKids.length && i < cKids.length; i++ ) {
			inlineComputedStyles( oKids[i], cKids[i] );
		}
	}

	function saveChartPng( hostId, chartName ) {
		var host = document.getElementById( hostId );
		if ( ! host ) { return; }
		var svg = host.querySelector( 'svg' );
		if ( ! svg ) { return; }

		var rect  = svg.getBoundingClientRect();
		var W     = Math.max( 1, Math.round( Number( svg.getAttribute( 'width' ) ) || rect.width || 600 ) );
		var H     = Math.max( 1, Math.round( Number( svg.getAttribute( 'height' ) ) || rect.height || 240 ) );
		var clone = svg.cloneNode( true );

		clone.setAttribute( 'xmlns', 'http://www.w3.org/2000/svg' );
		clone.setAttribute( 'width', String( W ) );
		clone.setAttribute( 'height', String( H ) );
		inlineComputedStyles( svg, clone );

		var xml  = new XMLSerializer().serializeToString( clone );
		var blob = new Blob( [ xml ], { type: 'image/svg+xml;charset=utf-8' } );
		var url  = URL.createObjectURL( blob );
		var img  = new Image();
		var bg   = theme().bg2;
		var fname = 'govdata-ad-' + chartName + '-' + state.days + 'd.png';

		img.onload = function () {
			var canvas = document.createElement( 'canvas' );
			canvas.width  = W * 2;
			canvas.height = H * 2;
			var ctx = canvas.getContext( '2d' );
			if ( ctx ) {
				ctx.scale( 2, 2 );
				ctx.fillStyle = bg;
				ctx.fillRect( 0, 0, W, H );
				ctx.drawImage( img, 0, 0, W, H );
			}
			URL.revokeObjectURL( url );
			if ( canvas.toBlob ) {
				canvas.toBlob( function ( pngBlob ) {
					if ( ! pngBlob ) { return; }
					var dlUrl = URL.createObjectURL( pngBlob );
					var a = document.createElement( 'a' );
					a.href     = dlUrl;
					a.download = fname;
					document.body.appendChild( a );
					a.click();
					document.body.removeChild( a );
					setTimeout( function () { URL.revokeObjectURL( dlUrl ); }, 1000 );
				}, 'image/png' );
			}
		};
		img.onerror = function () {
			URL.revokeObjectURL( url );
		};
		img.src = url;
	}

	// ── Fallback tables & sortable ad table ───────────────────────────────────
	function buildDataTable( headers, rows, srOnly ) {
		var cls = srOnly ? ' class="ads-sr-only"' : ' class="ads-table-wrap"';
		var head = headers.map( function ( h ) { return '<th>' + escHtml( h ) + '</th>'; } ).join( '' );
		var body = rows.map( function ( r ) {
			return '<tr>' + r.map( function ( c ) { return '<td>' + escHtml( c ) + '</td>'; } ).join( '' ) + '</tr>';
		} ).join( '' );
		return '<div' + cls + '><table class="ads-table"><thead><tr>' + head + '</tr></thead><tbody>' + body + '</tbody></table></div>';
	}

	function makeSortable( table ) {
		if ( ! table ) { return; }
		var ths = table.querySelectorAll( 'th[data-sort]' );
		ths.forEach( function ( th, col ) {
			th.style.cursor = 'pointer';
			th.setAttribute( 'tabindex', '0' );
			var dir = -1;
			function sortCol() {
				var tb   = table.tBodies[0];
				var rows = Array.prototype.slice.call( tb.rows );
				var num  = th.getAttribute( 'data-sort' ) === 'num';
				dir = -dir;
				rows.sort( function ( a, b ) {
					var x = a.cells[ col ].getAttribute( 'data-v' ) || a.cells[ col ].textContent;
					var y = b.cells[ col ].getAttribute( 'data-v' ) || b.cells[ col ].textContent;
					return num ? dir * ( ( parseFloat( x ) || 0 ) - ( parseFloat( y ) || 0 ) ) : dir * x.localeCompare( y );
				} );
				rows.forEach( function ( r ) { tb.appendChild( r ); } );
				ths.forEach( function ( o ) { o.removeAttribute( 'aria-sort' ); } );
				th.setAttribute( 'aria-sort', dir > 0 ? 'ascending' : 'descending' );
			}
			th.addEventListener( 'click', sortCol );
			th.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' ) { e.preventDefault(); sortCol(); }
			} );
		} );
	}

	// ── Main dashboard render ─────────────────────────────────────────────────
	function renderDashboard( data ) {
		var container = document.getElementById( 'adsStatsDashboard' );
		if ( ! container ) { return; }

		clearResizeObserver();

		var daily   = Array.isArray( data.daily ) ? data.daily : [];
		var byZone  = Array.isArray( data.by_zone ) ? data.by_zone : [];
		var byTopic = Array.isArray( data.by_topic ) ? data.by_topic : [];
		var byAd    = Array.isArray( data.by_ad ) ? data.by_ad : [];

		var totalImp = 0, totalClk = 0;
		daily.forEach( function ( r ) {
			totalImp += parseInt( r.impressions, 10 ) || 0;
			totalClk += parseInt( r.clicks, 10 ) || 0;
		} );
		if ( totalImp === 0 && totalClk === 0 ) {
			byAd.forEach( function ( r ) {
				totalImp += parseInt( r.impressions, 10 ) || 0;
				totalClk += parseInt( r.clicks, 10 ) || 0;
			} );
		}

		if ( totalImp === 0 && totalClk === 0 ) {
			container.innerHTML = '<div class="ads-empty">No impressions yet. Numbers appear when your ad starts running.</div>';
			return;
		}

		var hasD3 = Boolean( window.d3 );
		var saveBtnHtml = function ( hostId, key ) {
			if ( ! hasD3 ) { return ''; }
			return '<div class="ads-chart-foot">'
				+ '<button type="button" class="ads-btn" data-save-host="' + hostId + '" data-save-key="' + key + '">Save chart as image</button>'
				+ '</div>';
		};

		var dailyTable = buildDataTable(
			[ 'Date', 'Impressions', 'Clicks' ],
			daily.map( function ( r ) { return [ r.date || '', fmtInt( r.impressions ), fmtInt( r.clicks ) ]; } ),
			hasD3
		);

		var ctrTable = buildDataTable(
			[ 'Date', 'CTR', 'Impressions', 'Clicks' ],
			daily.map( function ( r ) {
				var imp = parseInt( r.impressions, 10 ) || 0;
				var clk = parseInt( r.clicks, 10 ) || 0;
				return [ r.date || '', fmtPct( clk, imp ), fmtInt( imp ), fmtInt( clk ) ];
			} ),
			hasD3
		);

		var zoneTable = buildDataTable(
			[ 'Placement', 'Impressions', 'Clicks', 'CTR' ],
			byZone.map( function ( r ) {
				var imp = parseInt( r.impressions, 10 ) || 0;
				var clk = parseInt( r.clicks, 10 ) || 0;
				return [ r.label || r.zone || '', fmtInt( imp ), fmtInt( clk ), fmtPct( clk, imp ) ];
			} ),
			hasD3
		);

		var topicTable = buildDataTable(
			[ 'Page type', 'Impressions', 'Clicks', 'CTR' ],
			byTopic.map( function ( r ) {
				var imp = parseInt( r.impressions, 10 ) || 0;
				var clk = parseInt( r.clicks, 10 ) || 0;
				return [ r.label || r.topic || '', fmtInt( imp ), fmtInt( clk ), fmtPct( clk, imp ) ];
			} ),
			hasD3
		);

		var sortedAds = byAd.slice().sort( function ( a, b ) {
			return ( parseInt( b.impressions, 10 ) || 0 ) - ( parseInt( a.impressions, 10 ) || 0 );
		} );
		var adRowsHtml = sortedAds.map( function ( r ) {
			var imp = parseInt( r.impressions, 10 ) || 0;
			var clk = parseInt( r.clicks, 10 ) || 0;
			var ctr = imp > 0 ? ( clk / imp ) * 100 : 0;
			var title = r.title || ( 'Ad #' + r.ad_id );
			return '<tr>'
				+ '<td data-v="' + escHtml( title ) + '"><strong>' + escHtml( title ) + '</strong></td>'
				+ '<td class="mono" data-v="' + imp + '">' + fmtInt( imp ) + '</td>'
				+ '<td class="mono" data-v="' + clk + '">' + fmtInt( clk ) + '</td>'
				+ '<td class="mono" data-v="' + ctr.toFixed( 4 ) + '">' + fmtPct( clk, imp ) + '</td>'
				+ '</tr>';
		} ).join( '' );

		var adTableHtml = sortedAds.length
			? '<div class="ads-table-wrap"><table class="ads-table" id="adsStatsByAdTable">'
				+ '<thead><tr>'
				+ '<th data-sort="str">Ad</th>'
				+ '<th data-sort="num">Impressions</th>'
				+ '<th data-sort="num">Clicks</th>'
				+ '<th data-sort="num">CTR</th>'
				+ '</tr></thead>'
				+ '<tbody>' + adRowsHtml + '</tbody>'
				+ '</table></div>'
			: '<div class="ads-empty">No ad breakdown available for this period.</div>';

		container.innerHTML = ''
			+ '<div class="ads-stats-summary">'
			+ '<div class="ads-stat-pill"><span class="lab">Impressions</span><span class="val">' + fmtInt( totalImp ) + '</span></div>'
			+ '<div class="ads-stat-pill"><span class="lab">Clicks</span><span class="val">' + fmtInt( totalClk ) + '</span></div>'
			+ '<div class="ads-stat-pill"><span class="lab">CTR</span><span class="val">' + fmtPct( totalClk, totalImp ) + '</span></div>'
			+ '</div>'
			+ '<div class="ads-chart-card">'
			+ '<div class="ads-chart-title">Daily impressions and clicks</div>'
			+ ( hasD3 ? '<div class="ads-chart-host" id="adsChartDaily"></div>' : '' )
			+ dailyTable
			+ saveBtnHtml( 'adsChartDaily', 'daily' )
			+ '</div>'
			+ '<div class="ads-chart-card">'
			+ '<div class="ads-chart-title">Daily CTR</div>'
			+ ( hasD3 ? '<div class="ads-chart-host" id="adsChartCtr"></div>' : '' )
			+ ctrTable
			+ saveBtnHtml( 'adsChartCtr', 'ctr' )
			+ '</div>'
			+ '<div class="ads-stats-row">'
			+ '<div class="ads-chart-card">'
			+ '<div class="ads-chart-title">By placement</div>'
			+ ( hasD3 ? '<div class="ads-chart-host" id="adsChartPlacement"></div>' : '' )
			+ zoneTable
			+ saveBtnHtml( 'adsChartPlacement', 'placement' )
			+ '</div>'
			+ '<div class="ads-chart-card">'
			+ '<div class="ads-chart-title">By page type</div>'
			+ ( hasD3 ? '<div class="ads-chart-host" id="adsChartPagetype"></div>' : '' )
			+ topicTable
			+ saveBtnHtml( 'adsChartPagetype', 'pagetype' )
			+ '</div>'
			+ '</div>'
			+ '<div class="ads-chart-card">'
			+ '<div class="ads-chart-title">By ad</div>'
			+ adTableHtml
			+ '</div>';

		makeSortable( document.getElementById( 'adsStatsByAdTable' ) );

		if ( hasD3 ) {
			var t = theme();
			if ( daily.length ) {
				registerChart( document.getElementById( 'adsChartDaily' ), function ( host ) { drawDailyChart( host, daily ); } );
				registerChart( document.getElementById( 'adsChartCtr' ), function ( host ) { drawCtrChart( host, daily ); } );
			}
			registerChart( document.getElementById( 'adsChartPlacement' ), function ( host ) { drawHBarChart( host, byZone, 'Impressions by placement', t.accent ); } );
			registerChart( document.getElementById( 'adsChartPagetype' ), function ( host ) { drawHBarChart( host, byTopic, 'Impressions by page type', t.pos ); } );

			container.querySelectorAll( '[data-save-host]' ).forEach( function ( btn ) {
				btn.addEventListener( 'click', function () {
					saveChartPng( btn.getAttribute( 'data-save-host' ), btn.getAttribute( 'data-save-key' ) );
				} );
			} );
		}
	}

	function loadDashboard() {
		var container = document.getElementById( 'adsStatsDashboard' );
		if ( ! container ) { return; }

		updatePeriodButtons();
		updateCsvLink();
		container.innerHTML = '<div class="ads-loading">Loading</div>';

		var path = '/stats/v2?days=' + encodeURIComponent( String( state.days ) );
		if ( P.isAdmin && state.advertiserId > 0 ) {
			path += '&advertiser_id=' + encodeURIComponent( String( state.advertiserId ) );
		}

		apiFetch( path ).then( function ( data ) {
			state.loaded = true;
			state.data   = data || {};
			renderDashboard( state.data );
		} ).catch( function ( err ) {
			var msg = ( err && err.message ) ? err.message : 'Could not load stats. Reload the page to try again.';
			container.innerHTML = '<div class="ads-notice error">' + escHtml( msg ) + '</div>';
		} );
	}

	function activate() {
		loadAdvertisers();
		if ( ! state.loaded ) {
			loadDashboard();
		} else {
			redrawAll();
		}
	}

	// Bind controls.
	document.querySelectorAll( '[data-stats-days]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var d = parseInt( btn.getAttribute( 'data-stats-days' ), 10 );
			if ( ! d || d === state.days ) { return; }
			state.days = d;
			loadDashboard();
		} );
	} );

	var advSel = document.getElementById( 'statsAdvertiser' );
	if ( advSel ) {
		advSel.addEventListener( 'change', function () {
			state.advertiserId = parseInt( advSel.value, 10 ) || 0;
			loadDashboard();
		} );
	}

	document.addEventListener( 'govads:tab', function ( ev ) {
		if ( ev && ev.detail && ev.detail.tab === 'stats' ) {
			activate();
		}
	} );

	updatePeriodButtons();
	updateCsvLink();

	window.GOVADS_STATS_UI = {
		activate: activate,
		reload:   loadDashboard,
	};

	var statsView = document.getElementById( 'view-stats' );
	if ( statsView && statsView.classList.contains( 'active' ) ) {
		activate();
	}
})();
