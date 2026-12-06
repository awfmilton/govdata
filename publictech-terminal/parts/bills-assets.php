<?php
/**
 * Styles and scripts for the federal bills pages (include before get_header()).
 * Charts reuse the country pages' helpers (country-report.js exports window.PT_CTY) and styles
 * (country.css, immigration.css).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', static function () {
	$ver = static fn( string $rel ): string => PUBLICTECH_TERMINAL_VERSION . '.' . (string) @filemtime( PUBLICTECH_TERMINAL_DIR . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	wp_enqueue_style( 'publictech-country', PUBLICTECH_TERMINAL_URL . 'assets/css/country.css', [], PUBLICTECH_TERMINAL_VERSION );
	wp_enqueue_style( 'publictech-immigration', PUBLICTECH_TERMINAL_URL . 'assets/css/immigration.css', [ 'publictech-country' ], PUBLICTECH_TERMINAL_VERSION );
	wp_enqueue_style( 'publictech-bills', PUBLICTECH_TERMINAL_URL . 'assets/css/bills.css', [ 'publictech-immigration' ], $ver( 'assets/css/bills.css' ) );
	wp_enqueue_script( 'publictech-country', PUBLICTECH_TERMINAL_URL . 'assets/js/country-report.js', [ 'd3', 'publictech-charts' ], PUBLICTECH_TERMINAL_VERSION, true );
	wp_enqueue_script( 'publictech-bills', PUBLICTECH_TERMINAL_URL . 'assets/js/bills.js', [ 'publictech-country' ], $ver( 'assets/js/bills.js' ), true );
} );
