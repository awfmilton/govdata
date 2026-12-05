<?php
/**
 * Styles and scripts for the Immigration page templates (include before get_header()).
 * The charts reuse the country pages' helpers (country-report.js exports window.PT_CTY) and styles (country.css).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', static function () {
	// The Immigration files change more often than the theme version: add their modification time, so a browser
	// holding an older copy fetches the new one (a page's charts are drawn by a function the old file lacks).
	$ver = static function ( string $rel ): string {
		$mt = @filemtime( PUBLICTECH_TERMINAL_DIR . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return PUBLICTECH_TERMINAL_VERSION . ( $mt ? '.' . $mt : '' );
	};
	wp_enqueue_style( 'publictech-country', PUBLICTECH_TERMINAL_URL . 'assets/css/country.css', [], PUBLICTECH_TERMINAL_VERSION );
	wp_enqueue_style( 'publictech-immigration', PUBLICTECH_TERMINAL_URL . 'assets/css/immigration.css', [ 'publictech-country' ], $ver( 'assets/css/immigration.css' ) );
	wp_enqueue_script( 'publictech-country', PUBLICTECH_TERMINAL_URL . 'assets/js/country-report.js', [ 'd3', 'publictech-charts' ], PUBLICTECH_TERMINAL_VERSION, true );
	wp_enqueue_script( 'publictech-immigration', PUBLICTECH_TERMINAL_URL . 'assets/js/immigration.js', [ 'publictech-country' ], $ver( 'assets/js/immigration.js' ), true );
} );
