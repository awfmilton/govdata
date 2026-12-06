/**
 * GovData Ad Services: async, cookieless slot loader.
 *
 * 1. Finds all .govads-slot placeholder divs rendered by PHP.
 * 2. Uses IntersectionObserver (200px rootMargin) to fill slots lazily as
 *    they approach the viewport so ads never block page render.
 * 3. Sends signed page context (ctx, ctx_sig) and optional chart id to /serve.
 * 4. Renders image ads and text-only sponsored chart panels, each with a
 *    visible "Sponsored" bar above the creative.
 * 5. Hides any slot when /serve returns a non-200 response, invalid payload,
 *    or an unsupported creative type.
 * 6. A second IntersectionObserver fires an impression once an ad is 50%
 *    visible for at least 1 second (IAB viewability standard).
 * 7. Clicks follow standard anchor links and send a sendBeacon event (with
 *    target_url) on click and middle click (auxclick).
 * 8. Sets no cookies and uses no web storage. Respects pt_no_track=1,
 *    Global Privacy Control (GPC), and Do Not Track (DNT) by still showing
 *    contextual ads while sending zero impression or click events.
 */
(function () {
	'use strict';

	if ( typeof GOVADS === 'undefined' ) { return; }

	var REST  = GOVADS.rest;
	var NONCE = GOVADS.nonce;

	// Opt-out check.

	function isOptedOut() {
		if ( /(?:^|;\s*)pt_no_track=1(?:;|$)/.test( document.cookie ) ) {
			return true;
		}
		if ( navigator.globalPrivacyControl === true ) {
			return true;
		}
		if ( navigator.doNotTrack === '1' ) {
			return true;
		}
		return false;
	}

	// Slot filling.

	function hideSlot( slot ) {
		slot.hidden = true;
		slot.style.display = 'none';
	}

	function buildServeUrl( slot, zone ) {
		var url = REST + '/serve?zone=' + encodeURIComponent( zone );
		if ( slot.dataset.ctx ) {
			url += '&ctx=' + encodeURIComponent( slot.dataset.ctx );
		}
		if ( slot.dataset.ctxSig ) {
			url += '&ctx_sig=' + encodeURIComponent( slot.dataset.ctxSig );
		}
		if ( slot.dataset.chartId ) {
			url += '&chart=' + encodeURIComponent( slot.dataset.chartId );
		}
		return url;
	}

	function fillSlot( slot ) {
		var zone = slot.dataset.zone;
		if ( ! zone || slot.dataset.filled ) { return; }
		slot.dataset.filled = '1';

		fetch( buildServeUrl( slot, zone ), {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': NONCE }
		} )
		.then( function ( r ) {
			if ( r.status !== 200 ) { return null; }
			return r.json();
		} )
		.then( function ( ad ) {
			if ( ! ad || ad.html || ! ad.target_url ) {
				hideSlot( slot );
				return;
			}

			if ( ad.type === 'sponsored_chart' ) {
				if ( ! ad.sponsor_name ) {
					hideSlot( slot );
					return;
				}
				slot.style.height = 'auto';
				slot.innerHTML    = buildSponsoredChartHtml( ad );
			} else if ( ad.type === 'image' ) {
				if ( ! ad.image_url ) {
					hideSlot( slot );
					return;
				}
				var w = parseInt( ad.width, 10 ) || 300;
				slot.style.width = w + 'px';
				slot.innerHTML   = buildAdHtml( ad );
			} else {
				hideSlot( slot );
				return;
			}

			slot.dataset.adId   = ad.ad_id;
			slot.dataset.zoneId = ad.zone_id;
			slot.dataset.token  = ad.impression_token;

			if ( isOptedOut() ) {
				return;
			}

			var link = slot.querySelector( '.govads-link' );
			if ( link ) {
				link.addEventListener( 'click', function () {
					sendBeaconTrack( 'click', ad );
				} );
				link.addEventListener( 'auxclick', function ( e ) {
					if ( e.button === 1 ) {
						sendBeaconTrack( 'click', ad );
					}
				} );
			}

			observeImpression( slot, ad );
		} )
		.catch( function () {
			hideSlot( slot );
		} );
	}

	function buildAdHtml( ad ) {
		var w      = parseInt( ad.width, 10 ) || 300;
		var h      = parseInt( ad.height, 10 ) || 250;
		var labelH = parseInt( ad.label_h, 10 ) || 22;
		var alt    = ( ad.alt && String( ad.alt ).trim() ) ? String( ad.alt ).trim() : 'Advertisement';

		return '<div class="govads-label" style="height:' + labelH + 'px;line-height:' + labelH + 'px">Sponsored</div>'
			+ '<div class="govads-creative" style="width:100%;height:auto;aspect-ratio:' + w + ' / ' + h + '">'
			+ '<a class="govads-link" href="' + escAttr( ad.target_url ) + '" target="_blank" rel="noopener noreferrer sponsored">'
			+ '<img src="' + escAttr( ad.image_url ) + '" alt="' + escAttr( alt ) + '" width="' + w + '" height="' + h + '" loading="lazy" decoding="async">'
			+ '</a>'
			+ '</div>';
	}

	function buildSponsoredChartHtml( ad ) {
		var labelH = parseInt( ad.label_h, 10 ) || 22;
		var name   = escHtml( String( ad.sponsor_name || '' ).trim() );
		var text   = escHtml( String( ad.sponsor_text || '' ).trim() );
		var href   = escAttr( ad.target_url );

		return '<div class="govads-label" style="height:' + labelH + 'px;line-height:' + labelH + 'px">Sponsored</div>'
			+ '<div class="govads-sponsor-body">'
			+ '<p class="govads-sponsor"><strong>Sponsored by ' + name + '.</strong>'
			+ ( text ? ' ' + text : '' )
			+ ' <a class="govads-link" href="' + href + '" target="_blank" rel="noopener noreferrer sponsored">Visit ' + name + '</a></p>'
			+ '<p class="govads-sponsor-note">The sponsor did not create or change this chart&#39;s data.</p>'
			+ '</div>';
	}

	// Impression and click tracking.

	function observeImpression( slot, ad ) {
		if ( isOptedOut() ) { return; }

		if ( ! window.IntersectionObserver ) {
			sendBeaconTrack( 'impression', ad );
			return;
		}
		var timer = null;
		var io = new IntersectionObserver( function ( entries ) {
			entries.forEach( function ( entry ) {
				if ( entry.intersectionRatio >= 0.5 ) {
					if ( ! timer ) {
						timer = setTimeout( function () {
							sendBeaconTrack( 'impression', ad );
							io.disconnect();
						}, 1000 );
					}
				} else if ( timer ) {
					clearTimeout( timer );
					timer = null;
				}
			} );
		}, { threshold: [ 0, 0.5, 1 ] } );
		io.observe( slot );
	}

	function sendBeaconTrack( type, ad ) {
		if ( isOptedOut() ) { return; }

		var payload = {
			type:     type,
			ad_id:    ad.ad_id,
			zone_id:  ad.zone_id,
			token:    ad.impression_token,
			page_url: window.location.href,
			referrer: document.referrer
		};
		if ( type === 'click' && ad.target_url ) {
			payload.target_url = ad.target_url;
		}

		var body = JSON.stringify( payload );
		var url  = REST + '/track';
		if ( navigator.sendBeacon ) {
			navigator.sendBeacon( url, new Blob( [ body ], { type: 'application/json' } ) );
		} else {
			fetch( url, {
				method:    'POST',
				body:      body,
				keepalive: true,
				headers:   { 'Content-Type': 'application/json', 'X-WP-Nonce': NONCE }
			} );
		}
	}

	// Bootstrap.

	function escAttr( str ) {
		return String( str )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	function escHtml( str ) {
		return escAttr( str );
	}

	function init() {
		var slots = document.querySelectorAll( '.govads-slot' );
		if ( ! slots.length ) { return; }

		if ( ! window.IntersectionObserver ) {
			slots.forEach( fillSlot );
			return;
		}

		var fillObserver = new IntersectionObserver( function ( entries ) {
			entries.forEach( function ( entry ) {
				if ( entry.isIntersecting ) {
					fillObserver.unobserve( entry.target );
					fillSlot( entry.target );
				}
			} );
		}, { rootMargin: '200px' } );

		slots.forEach( function ( slot ) { fillObserver.observe( slot ); } );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
})();
