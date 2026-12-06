<?php
/**
 * Uninstall routine for GovData Ads Client.
 *
 * Removes all gac_ options, the _gac_no_ads post meta, and rate-limit
 * transients.
 *
 * @package GovAdsClient
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$gac_options = [
	'gac_hub_url',
	'gac_api_key',
	'gac_excluded_categories',
	'gac_excluded_tags',
];

foreach ( $gac_options as $gac_option ) {
	delete_option( $gac_option );
}

delete_post_meta_by_key( '_gac_no_ads' );

global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_gac_rl_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_gac_rl_' ) . '%'
	)
);
// phpcs:enable
