<?php
/**
 * Wires the govads_zone action hook to the Renderer and conditionally enqueues
 * the JS loader and CSS on front-end pages that allow commercial ads.
 *
 * Templates call: do_action( 'govads_zone', 'zone_slug' )
 * This class listens for that action and renders the placeholder div only
 * when the current page allows ads, the zone is active, and the loader is
 * enqueued. If the plugin is deactivated the do_action calls are no-ops.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Zones {

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'govads_zone',        [ $this, 'render' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 25 );
	}

	public function render( string $zone_slug ): void {
		if ( Policy::is_nc_request() || Policy::is_nc_zone( $zone_slug ) ) {
			return;
		}
		if ( ! wp_script_is( 'govads-loader', 'enqueued' ) ) {
			return;
		}
		Renderer::instance()->render_zone( $zone_slug );
	}

	public function enqueue(): void {
		if ( ! $this->should_load() ) {
			return;
		}

		wp_enqueue_style(
			'govads-zones',
			GOVADS_URL . 'assets/css/govads-zones.css',
			[],
			GOVADS_VERSION
		);

		wp_enqueue_script(
			'govads-loader',
			GOVADS_URL . 'assets/js/govads-loader.js',
			[],
			GOVADS_VERSION,
			[ 'strategy' => 'defer', 'in_footer' => true ]
		);

		wp_localize_script(
			'govads-loader',
			'GOVADS',
			[
				'rest'   => esc_url_raw( rest_url( GOVADS_REST_NS ) ),
				'nonce'  => wp_create_nonce( 'wp_rest' ),
				'policy' => esc_url_raw( Policy::policy_url() ),
			]
		);
	}

	private function should_load(): bool {
		if ( Policy::is_nc_request() ) {
			return false;
		}
		if ( ! is_admin() && ! is_feed() && ! is_embed() ) {
			return true;
		}
		return (bool) apply_filters( 'govads_force_assets', false );
	}
}
