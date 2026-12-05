<?php
/**
 * Styles and scripts for the foreign worker approvals (LMIA) pages (include before get_header()).
 * Charts reuse the country pages' helpers (country-report.js exports window.PT_CTY) and styles (country.css,
 * immigration.css). The map page also loads MapLibre GL, the PMTiles protocol and the Protomaps basemap styles,
 * pinned versions from cdnjs and jsdelivr ($pt_lmia_map = true).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

$pt_lmia_map = ! empty( $pt_lmia_map );
add_action( 'wp_enqueue_scripts', static function () use ( $pt_lmia_map ) {
	$ver = static fn( string $rel ): string => PUBLICTECH_TERMINAL_VERSION . '.' . (string) @filemtime( PUBLICTECH_TERMINAL_DIR . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	wp_enqueue_style( 'publictech-country', PUBLICTECH_TERMINAL_URL . 'assets/css/country.css', [], PUBLICTECH_TERMINAL_VERSION );
	wp_enqueue_style( 'publictech-immigration', PUBLICTECH_TERMINAL_URL . 'assets/css/immigration.css', [ 'publictech-country' ], PUBLICTECH_TERMINAL_VERSION );
	wp_enqueue_style( 'publictech-lmia', PUBLICTECH_TERMINAL_URL . 'assets/css/lmia.css', [ 'publictech-immigration' ], $ver( 'assets/css/lmia.css' ) );
	wp_enqueue_script( 'publictech-country', PUBLICTECH_TERMINAL_URL . 'assets/js/country-report.js', [ 'd3', 'publictech-charts' ], PUBLICTECH_TERMINAL_VERSION, true );
	$deps = [ 'publictech-country' ];
	if ( $pt_lmia_map ) {
		wp_enqueue_style( 'maplibre-gl', 'https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/5.24.1/maplibre-gl.css', [], null );
		wp_enqueue_script( 'maplibre-gl', 'https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/5.24.1/maplibre-gl.js', [], null, true );
		wp_enqueue_script( 'pmtiles', 'https://cdn.jsdelivr.net/npm/pmtiles@4.5.0/dist/pmtiles.js', [], null, true );
		wp_enqueue_script( 'protomaps-basemaps', 'https://cdn.jsdelivr.net/npm/@protomaps/basemaps@5.7.2/dist/basemaps.js', [], null, true );
		$deps = array_merge( $deps, [ 'maplibre-gl', 'pmtiles', 'protomaps-basemaps' ] );
	}
	wp_enqueue_script( 'publictech-lmia', PUBLICTECH_TERMINAL_URL . 'assets/js/lmia.js', $deps, $ver( 'assets/js/lmia.js' ), true );
} );
