=== GovData Ads Client ===
Contributors: alexandermilton
Tags: advertising, contextual ads, privacy, govdata
Requires at least: 6.4
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 2.0.0
License: MPL-2.0
License URI: https://mozilla.org/MPL/2.0/

Connects a WordPress site to the GovData Ad Services hub with a server-side proxy, cookieless loading, and per-page non-commercial controls.

== Description ==

GovData Ads Client displays image ads from a GovData Ad Services hub (such as https://www.govdata.ca) on partner WordPress sites.

How it works:

* Your partner API key is stored on your server and is never sent to visitors or printed in page HTML.
* Shortcode `[govdata_ad zone="global_footer"]` or template action `do_action( 'gac_zone', 'global_footer' )` prints an empty placeholder.
* As the slot approaches the viewport, the browser loader requests a fresh ad payload from your own site's REST route (`/wp-json/gac/v1/slot?zone=...`).
* Your server fetches the ad from the hub, sanitizes the payload, and returns it to the browser without caching single-use impression tokens.
* Every ad renders with a visible "Sponsored" bar above the creative, alt text, and standard links (`rel="noopener noreferrer sponsored"`).

== Privacy ==

* This plugin sets no cookies and uses no browser storage (no localStorage or sessionStorage).
* No personal profiles or cross-site tracking identifiers are created or sent.
* When a visitor views or clicks an ad, the browser sends a beacon directly to the hub's `/wp-json/govads/v1/track` endpoint. That request carries the visitor's IP address (standard HTTP connection metadata), the page URL, the referrer, and the single-use impression token.
* Visitors with Global Privacy Control (GPC) or Do Not Track (DNT) enabled still see contextual ads, but zero impression or click beacons are sent.

== Marking Pages as Non-Commercial or Political ==

You can prevent ads from appearing on specific pages in three ways:

1. **Per-page checkbox:** Edit any post or page and check "No ads on this page (non-commercial or political content)" in the GovData Ads box in the sidebar.
2. **Excluded categories and tags:** Go to Settings, GovData Ads Client and enter comma-separated category or tag slugs under Page Exclusions.
3. **Built-in refusals:** Ads are automatically refused on admin screens, feeds, previews, 404 pages, and search results.

You can also control eligibility in code with the `gac_page_allows_ads` filter. It runs last and receives the built-in decision and the array of page facts:

    add_filter( 'gac_page_allows_ads', function ( bool $allowed, array $facts ): bool {
        if ( is_page( 'election-guide' ) ) {
            return false;
        }
        return $allowed;
    }, 10, 2 );

== Installation ==

1. Upload the `govdata-ads-client` folder to `/wp-content/plugins/` and activate it.
2. Go to Settings, GovData Ads Client.
3. Confirm the Hub URL (default `https://www.govdata.ca`) and paste the partner API key issued by the hub administrator.
4. Click "Test connection" to verify the key and site host.
5. Add `[govdata_ad zone="global_footer"]` to a page or `do_action( 'gac_zone', 'global_footer' )` to a template.

== Changelog ==

= 2.0.0 =
* Rebuilt around a local REST proxy (`gac/v1/slot`) with per-IP rate limiting and `Cache-Control: no-store`.
* Removed cookies and HTML5 ad rendering; added visible "Sponsored" bar and GPC/DNT respect.
* Added per-post "No ads" meta box, category/tag exclusions, and the `gac_page_allows_ads` filter.
* Added plain-language connection testing and full uninstall cleanup.
