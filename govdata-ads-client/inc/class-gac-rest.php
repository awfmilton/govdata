<?php
/**
 * Local REST proxy route: GET /wp-json/gac/v1/slot?zone=...
 *
 * Keeps the partner API key on the server while allowing the browser loader
 * to request fresh, uncached single-use ad payloads on every page view.
 *
 * @package GovAdsClient
 */

namespace GovAdsClient;

defined( 'ABSPATH' ) || exit;

final class REST {

	public const REST_NS      = 'gac/v1';
	public const RATE_PER_MIN = 60;

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register' ] );
	}

	public function register(): void {
		register_rest_route(
			self::REST_NS,
			'/slot',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'slot' ],
				'args'                => [
					'zone' => [
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( $val ): bool => is_string( $val ) && Payload::is_valid_zone( $val ),
					],
				],
			]
		);
	}

	public function slot( \WP_REST_Request $req ): \WP_REST_Response {
		$zone = (string) $req->get_param( 'zone' );
		if ( ! Payload::is_valid_zone( $zone ) ) {
			return $this->no_store( new \WP_REST_Response( [ 'error' => 'invalid_zone' ], 400 ) );
		}

		if ( ! $this->rate_limit_ok( $this->client_ip() ) ) {
			return $this->no_store( new \WP_REST_Response( [ 'error' => 'rate_limited' ], 429 ) );
		}

		$ad = Fetcher::instance()->fetch_slot( $zone );
		if ( null === $ad ) {
			return $this->no_store( new \WP_REST_Response( null, 204 ) );
		}

		return $this->no_store( new \WP_REST_Response( $ad, 200 ) );
	}

	private function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private function rate_limit_ok( string $ip ): bool {
		$bucket = (int) floor( time() / 60 );
		$key    = 'gac_rl_' . md5( $ip . '|' . $bucket );
		$count  = (int) get_transient( $key );
		if ( $count >= self::RATE_PER_MIN ) {
			return false;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	private function client_ip(): string {
		return (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}
}
