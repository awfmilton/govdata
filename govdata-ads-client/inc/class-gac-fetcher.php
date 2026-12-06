<?php
/**
 * Server-side client for the GovData Ad Services hub REST API.
 *
 * Calls the hub with X-GovAds-Site-Key and X-GovAds-Site-Host headers so the
 * partner API key never leaves this server. Successful payloads are never
 * cached because hub impression tokens are single-use.
 *
 * @package GovAdsClient
 */

namespace GovAdsClient;

defined( 'ABSPATH' ) || exit;

final class Fetcher {

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {}

	/**
	 * Return the validated hub URL (without trailing slash) or ''.
	 */
	public function hub_url(): string {
		$raw = (string) get_option( 'gac_hub_url', Payload::DEFAULT_HUB_URL );
		return Payload::validate_hub_url( $raw );
	}

	/**
	 * Whether both a valid hub URL and a partner API key are configured.
	 */
	public function is_configured(): bool {
		return '' !== $this->hub_url() && '' !== $this->api_key();
	}

	/**
	 * Fetch a fresh, sanitized ad payload for the given zone slug.
	 * Never caches successful responses.
	 *
	 * @return array<string,mixed>|null
	 */
	public function fetch_slot( string $zone_slug ): ?array {
		if ( ! Payload::is_valid_zone( $zone_slug ) ) {
			return null;
		}

		$hub_url = $this->hub_url();
		$api_key = $this->api_key();
		if ( '' === $hub_url || '' === $api_key ) {
			return null;
		}

		$response = $this->request_serve( $hub_url, $api_key, $zone_slug );
		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return null;
		}

		$raw = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $raw ) ) {
			return null;
		}

		return Payload::sanitize( $raw, Payload::extract_host( $hub_url ) );
	}

	/**
	 * Test the hub connection against /serve?zone=global_footer.
	 *
	 * Returns one of: 'ok', 'auth', 'host', 'rate', 'unreachable'.
	 */
	public function test_connection(): string {
		$hub_url = $this->hub_url();
		$api_key = $this->api_key();
		if ( '' === $hub_url || '' === $api_key ) {
			return 'unreachable';
		}

		$response = $this->request_serve( $hub_url, $api_key, 'global_footer' );
		if ( is_wp_error( $response ) ) {
			return 'unreachable';
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code || 204 === $code ) {
			return 'ok';
		}
		if ( 401 === $code ) {
			return 'auth';
		}
		if ( 403 === $code ) {
			return 'host';
		}
		if ( 429 === $code ) {
			return 'rate';
		}

		return 'unreachable';
	}

	/**
	 * @return array<string,mixed>|\WP_Error
	 */
	private function request_serve( string $hub_url, string $api_key, string $zone_slug ): array|\WP_Error {
		$url       = $hub_url . '/wp-json/govads/v1/serve?zone=' . rawurlencode( $zone_slug );
		$site_host = Payload::extract_host( home_url() );

		return wp_safe_remote_get(
			$url,
			[
				'timeout'     => 4,
				'redirection' => 0,
				'headers'     => [
					'Accept'             => 'application/json',
					'X-GovAds-Site-Key'  => $api_key,
					'X-GovAds-Site-Host' => $site_host,
				],
			]
		);
	}

	private function api_key(): string {
		$key = (string) get_option( 'gac_api_key', '' );
		return (string) apply_filters( 'gac_get_api_key', $key );
	}
}
