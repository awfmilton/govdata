/**
 * GovData Ads Client: async, cookieless slot loader for partner sites.
 *
 * 1. Finds all .gac-slot placeholder divs rendered by PHP.
 * 2. Uses IntersectionObserver (200px rootMargin) to fetch each slot from
 *    this site's local REST proxy (/wp-json/gac/v1/slot?zone=...) so the
 *    partner API key never reaches the browser.
 * 3. Renders image ads with a visible "Sponsored" bar above the creative,
 *    alt text, and standard anchor links (rel="noopener noreferrer sponsored").
 * 4. Fires a viewable impression beacon to the hub /govads/v1/track endpoint
 *    once the slot is 50% visible for 1 second, and click beacons on click
 *    and middle click (auxclick).
 * 5. Sets no cookies and uses no web storage. Respects Global Privacy Control
 *    (GPC) and Do Not Track (DNT) by showing contextual ads while sending zero
 *    impression or click beacons.
 */
(function () {
	'use strict';

	if ( typeof GAC_CONFIG === 'undefined' || ! GAC_CONFIG.slotUrl ) {
		return;
	}

	var SLOT_URL  = GAC_CONFIG.slotUrl;
	var TRACK_URL = GAC_CONFIG.trackUrl || '';

	function isOptedOut() {
		if ( navigator.globalPrivacyControl === true ) {
			return true;
		}
		if ( navigator.doNotTrack === '1' ) {
			return true;
		}
		return false;
	}

	function hideSlot( slot ) {
		slot.hidden = true;
		slot.style.display = 'none';
	}

	function buildSlotUrl( zone ) {
		var sep = SLOT_URL.indexOf( '?' ) === -1 ? '?' : '&';
		return SLOT_URL + sep + 'zone=' + encodeURIComponent( zone );
	}

	function fillSlot( slot ) {
		var zone = slot.dataset.zone;
		if ( ! zone || slot.dataset.filled ) {
			return;
		}
		slot.dataset.filled = '1';

		fetch( buildSlotUrl( zone ), {
			credentials: 'same-origin',
			cache: 'no-store'
		} )
		.then( function ( r ) {
			if ( r.status !== 200 ) {
				return null;
			}
			return r.json();
		} )
		.then( function ( ad ) {
			if ( ! ad || ad.type !== 'image' || ! ad.image_url || ! ad.target_url || ! ad.ad_id ) {
				hideSlot( slot );
				return;
			}

			var w = parseInt( ad.width, 10 ) || 300;
			slot.style.width = w + 'px';
			slot.innerHTML   = buildAdHtml( ad );

			slot.dataset.adId   = ad.ad_id;
			slot.dataset.zoneId = ad.zone_id;

			if ( isOptedOut() || ! TRACK_URL ) {
				return;
			}

			var link = slot.querySelector( '.gac-link' );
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

		return '<div class="gac-label" style="height:' + labelH + 'px;line-height:' + labelH + 'px">Sponsored</div>'
			+ '<div class="gac-creative" style="width:100%;height:auto;aspect-ratio:' + w + ' / ' + h + '">'
			+ '<a class="gac-link" href="' + escAttr( ad.target_url ) + '" target="_blank" rel="noopener noreferrer sponsored">'
			+ '<img src="' + escAttr( ad.image_url ) + '" alt="' + escAttr( alt ) + '" width="' + w + '" height="' + h + '" loading="lazy" decoding="async">'
			+ '</a>'
			+ '</div>';
	}

	function observeImpression( slot, ad ) {
		if ( isOptedOut() || ! TRACK_URL ) {
			return;
		}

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
		if ( isOptedOut() || ! TRACK_URL ) {
			return;
		}

		var params = [
			'type='     + encodeURIComponent( type ),
			'ad_id='    + encodeURIComponent( ad.ad_id ),
			'zone_id='  + encodeURIComponent( ad.zone_id || 0 ),
			'token='    + encodeURIComponent( ad.impression_token || '' ),
			'page_url=' + encodeURIComponent( window.location.href ),
			'referrer=' + encodeURIComponent( document.referrer )
		];
		if ( type === 'click' && ad.target_url ) {
			params.push( 'target_url=' + encodeURIComponent( ad.target_url ) );
		}

		var url = TRACK_URL + '?' + params.join( '&' );
		if ( navigator.sendBeacon ) {
			navigator.sendBeacon( url );
		} else {
			fetch( url, { method: 'POST', keepalive: true, mode: 'no-cors' } );
		}
	}

	function escAttr( str ) {
		return String( str )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	function init() {
		var slots = document.querySelectorAll( '.gac-slot' );
		if ( ! slots.length ) {
			return;
		}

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
