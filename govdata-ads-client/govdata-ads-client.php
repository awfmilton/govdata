<?php
/**
 * Plugin Name:       GovData Ads Client
 * Plugin URI:        https://www.govdata.ca
 * Description:       Connects a WordPress site to the GovData Ad Services network via a server-side proxy so the partner API key never reaches visitors. Use [govdata_ad zone="zone_slug"] or do_action( 'gac_zone', 'zone_slug' ).
 * Version:           2.0.0
 * Requires at least: 6.4
 * Tested up to:      6.8
 * Requires PHP:      8.1
 * Author:            Alexander Milton
 * License:           MPL-2.0
 * License URI:       https://mozilla.org/MPL/2.0/
 * Text Domain:       govdata-ads-client
 *
 * @package GovAdsClient
 */

defined( 'ABSPATH' ) || exit;

define( 'GAC_VERSION', '2.0.0' );
define( 'GAC_DIR', plugin_dir_path( __FILE__ ) );
define( 'GAC_URL', plugin_dir_url( __FILE__ ) );

require_once GAC_DIR . 'inc/class-gac-payload.php';
require_once GAC_DIR . 'inc/class-gac-eligibility.php';
require_once GAC_DIR . 'inc/class-gac-fetcher.php';
require_once GAC_DIR . 'inc/class-gac-rest.php';
require_once GAC_DIR . 'inc/class-gac-shortcode.php';
require_once GAC_DIR . 'inc/class-gac-settings.php';

GovAdsClient\Eligibility::instance();
GovAdsClient\REST::instance();
GovAdsClient\Shortcode::instance();
GovAdsClient\Settings::instance();
