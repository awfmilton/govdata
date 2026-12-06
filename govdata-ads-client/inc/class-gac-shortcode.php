<?php
/**
 * Shortcode [govdata_ad zone="..."] and action do_action( 'gac_zone', 'zone' ).
 *
 * Prints an empty placeholder div only when Eligibility::page_allows_ads() is
 * true and the plugin is configured. The browser loader fills the slot lazily
 * via the local REST proxy.
 *
 * @package GovAdsClient
 */

namespace GovAdsClient;

defined( 'ABSPATH' ) || exit;

final class Shortcode {

	private static ?self $instance = null;

	private bool $assets_queued = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_shortcode( 'govdata_ad', [ $this, 'render_shortcode' ] );
		add_action( 'gac_zone', [ $this, 'render_action' ], 10, 1 );
	}

	/**
	 * @param array<string,string>|string $atts Shortcode attributes.
	 */
	public function render_shortcode( array|string $atts ): string {
		$atts = shortcode_atts( [ 'zone' => '' ], $atts, 'govdata_ad' );
		return $this->build_placeholder( (string) $atts['zone'] );
	}

	public function render_action( string $zone_slug ): void {
		$html = $this->build_placeholder( $zone_slug );
		if ( '' !== $html ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	private function build_placeholder( string $zone_slug ): string {
		$zone = trim( $zone_slug );
		if ( ! Payload::is_valid_zone( $zone ) ) {
			return '';
		}
		if ( ! Eligibility::page_allows_ads() ) {
			return '';
		}
		if ( ! Fetcher::instance()->is_configured() ) {
			return '';
		}

		if ( ! $this->assets_queued ) {
			$this->enqueue_assets();
			$this->assets_queued = true;
		}

		return sprintf(
			'<div class="gac-slot" role="region" aria-label="%s" data-zone="%s"></div>',
			esc_attr__( 'Advertisement', 'govdata-ads-client' ),
			esc_attr( $zone )
		);
	}

	private function enqueue_assets(): void {
		wp_enqueue_style(
			'gac-styles',
			GAC_URL . 'assets/css/gac-styles.css',
			[],
			GAC_VERSION
		);

		wp_enqueue_script(
			'gac-loader',
			GAC_URL . 'assets/js/gac-loader.js',
			[],
			GAC_VERSION,
			[ 'strategy' => 'defer', 'in_footer' => true ]
		);

		$hub_url = Fetcher::instance()->hub_url();

		wp_localize_script(
			'gac-loader',
			'GAC_CONFIG',
			[
				'slotUrl'  => rest_url( REST::REST_NS . '/slot' ),
				'trackUrl' => '' !== $hub_url ? $hub_url . '/wp-json/govads/v1/track' : '',
			]
		);
	}
}
