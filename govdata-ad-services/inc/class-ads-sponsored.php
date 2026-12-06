<?php
/**
 * Sponsored chart ad format for GovData Ad Services.
 *
 * Allows an advertiser to sponsor an existing public user-chart built from
 * open data that permits commercial use. The sponsor never creates, edits,
 * or chooses the chart data. If the chart changes, the sponsorship stops
 * serving until re-submitted and re-approved.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Sponsored {

	/** Default allowlist of open-data chart endpoints that allow commercial ads. */
	public const OPEN_ENDPOINTS = [
		'/publictech/v1/stream/grantconts/',
		'/publictech/v1/riding/',
		'/publictech/v1/map/riding-totals',
		'/publictech/v1/entity/',
		'/publictech/v1/dashboard/stats',
	];

	private const MAX_SPONSOR_NAME = 60;
	private const MAX_SPONSOR_TEXT = 140;

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'govads_slot_attrs', [ $this, 'filter_slot_attrs' ], 10, 2 );
		add_action( 'save_post_user-chart', [ $this, 'on_chart_save' ], 10, 1 );
		add_action( 'updated_post_meta', [ $this, 'on_chart_meta_update' ], 10, 4 );
	}

	// Pure static helpers.

	/**
	 * Whether a decoded pt_source array points to an open-data endpoint that
	 * permits commercial ads. Pure function (uses apply_filters only).
	 *
	 * @param array<string,mixed> $source Decoded pt_source JSON.
	 */
	public static function source_is_open( array $source ): bool {
		$type = isset( $source['type'] ) && is_string( $source['type'] ) ? strtolower( trim( $source['type'] ) ) : '';
		if ( ! in_array( $type, [ 'rest', 'endpoint' ], true ) ) {
			return false;
		}

		$endpoint = isset( $source['endpoint'] ) && is_string( $source['endpoint'] ) ? trim( $source['endpoint'] ) : '';
		if ( '' === $endpoint || '/' !== $endpoint[0] ) {
			return false;
		}
		if ( str_contains( $endpoint, '://' ) || str_contains( $endpoint, '..' ) || str_contains( $endpoint, '//' ) ) {
			return false;
		}
		if ( 1 !== preg_match( '#^/publictech/v1/[A-Za-z0-9_/\-]+$#', $endpoint ) ) {
			return false;
		}

		if ( preg_match( '#^/publictech/v1/stream/([^/]+)/([^/]+)#', $endpoint, $matches ) ) {
			$table = $matches[2];
			if ( class_exists( '\PublicTech\Core\Access_Tiers' )
				&& method_exists( '\PublicTech\Core\Access_Tiers', 'is_nc_table' )
				&& \PublicTech\Core\Access_Tiers::is_nc_table( $table ) ) {
				return false;
			}
		}

		$allowlist = (array) apply_filters( 'govads_open_chart_endpoints', self::OPEN_ENDPOINTS );
		foreach ( $allowlist as $allowed ) {
			if ( ! is_string( $allowed ) ) {
				continue;
			}
			$allowed = trim( $allowed );
			if ( '' === $allowed ) {
				continue;
			}
			if ( str_ends_with( $allowed, '/' ) ) {
				if ( str_starts_with( $endpoint, $allowed ) && strlen( $endpoint ) > strlen( $allowed ) ) {
					return true;
				}
			} elseif ( $endpoint === $allowed || str_starts_with( $endpoint, $allowed . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stable SHA-256 fingerprint of a chart's spec and data source JSON.
	 * Pure function.
	 */
	public static function spec_hash( string $spec_json, string $source_json ): string {
		return hash( 'sha256', $spec_json . "\n" . $source_json );
	}

	// WordPress state helpers.

	/**
	 * Whether a user-chart post exists, is published, and uses an open data source.
	 */
	public static function chart_is_open( int $chart_id ): bool {
		if ( $chart_id <= 0 ) {
			return false;
		}
		$post = get_post( $chart_id );
		if ( ! $post || 'user-chart' !== $post->post_type || 'publish' !== $post->post_status ) {
			return false;
		}
		$source_json = (string) get_post_meta( $chart_id, 'pt_source', true );
		$source      = json_decode( $source_json, true );
		return is_array( $source ) && self::source_is_open( $source );
	}

	/**
	 * Current spec_hash for a stored user-chart post.
	 */
	public static function current_chart_hash( int $chart_id ): string {
		$spec_json   = (string) get_post_meta( $chart_id, 'pt_spec', true );
		$source_json = (string) get_post_meta( $chart_id, 'pt_source', true );
		return self::spec_hash( $spec_json, $source_json );
	}

	/**
	 * Whether a sponsored_chart ad is safe to serve right now: chart is
	 * published, its data source is open, and its current hash matches the
	 * hash approved at submission time.
	 */
	public static function is_servable( int $ad_id ): bool {
		if ( $ad_id <= 0 ) {
			return false;
		}
		if ( 'sponsored_chart' !== (string) get_post_meta( $ad_id, 'govads_ad_type', true ) ) {
			return false;
		}
		$chart_id = (int) get_post_meta( $ad_id, 'govads_ad_chart_id', true );
		if ( ! self::chart_is_open( $chart_id ) ) {
			return false;
		}
		$stored_hash = (string) get_post_meta( $ad_id, 'govads_ad_chart_hash', true );
		if ( '' === $stored_hash ) {
			return false;
		}
		return hash_equals( $stored_hash, self::current_chart_hash( $chart_id ) );
	}

	// Hooks.

	/**
	 * Attach data-chart-id to the chart_sponsor slot on single user-chart pages.
	 *
	 * @param array<string,string> $attrs     Existing data-* attribute map.
	 * @param string               $zone_slug Zone slug being rendered.
	 * @return array<string,string>
	 */
	public function filter_slot_attrs( array $attrs, string $zone_slug ): array {
		if ( 'chart_sponsor' === $zone_slug && function_exists( 'is_singular' ) && is_singular( 'user-chart' ) ) {
			$chart_id = (int) get_queried_object_id();
			if ( $chart_id > 0 ) {
				$attrs['chart-id'] = (string) $chart_id;
			}
		}
		return $attrs;
	}

	/** Flush ad pools when a user-chart is saved so edited charts stop serving immediately. */
	public function on_chart_save( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		Renderer::instance()->flush_pools();
	}

	/** Flush ad pools when a user-chart's spec or source meta changes via REST. */
	public function on_chart_meta_update( int $meta_id, int $object_id, string $meta_key, mixed $meta_value ): void {
		if ( ! in_array( $meta_key, [ 'pt_spec', 'pt_source' ], true ) ) {
			return;
		}
		if ( 'user-chart' === get_post_type( $object_id ) ) {
			Renderer::instance()->flush_pools();
		}
	}

	// REST routes.

	public function register_routes(): void {
		$perm = static fn(): bool => current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' );

		register_rest_route(
			GOVADS_REST_NS,
			'/me/charts',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $perm,
				'callback'            => [ $this, 'rest_list_charts' ],
				'args'                => [
					'search' => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/me/sponsored-ads',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => $perm,
				'callback'            => [ $this, 'rest_create' ],
				'args'                => [
					'title'         => [ 'type' => 'string',  'required' => true,  'sanitize_callback' => 'sanitize_text_field' ],
					'chart_id'      => [ 'type' => 'integer', 'required' => true ],
					'sponsor_name'  => [ 'type' => 'string',  'required' => true,  'sanitize_callback' => 'sanitize_text_field' ],
					'sponsor_text'  => [ 'type' => 'string',  'required' => true,  'sanitize_callback' => 'sanitize_text_field' ],
					'target_url'    => [ 'type' => 'string',  'required' => true,  'sanitize_callback' => 'esc_url_raw' ],
					'campaign_id'   => [ 'type' => 'integer', 'required' => true ],
					'start_date'    => [ 'type' => 'string',  'default'  => '',    'sanitize_callback' => 'sanitize_text_field' ],
					'end_date'      => [ 'type' => 'string',  'default'  => '',    'sanitize_callback' => 'sanitize_text_field' ],
					'attest_policy' => [ 'type' => 'boolean', 'default'  => false ],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/me/sponsored-ads/(?P<id>\d+)',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => $perm,
				'callback'            => [ $this, 'rest_update' ],
				'args'                => [
					'id' => [ 'type' => 'integer', 'required' => true ],
				],
			]
		);
	}

	public function rest_list_charts( \WP_REST_Request $req ): \WP_REST_Response {
		$search = trim( (string) $req->get_param( 'search' ) );
		$args   = [
			'post_type'      => 'user-chart',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		];
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$posts = get_posts( $args );
		$out   = [];

		foreach ( $posts as $post ) {
			if ( ! self::chart_is_open( (int) $post->ID ) ) {
				continue;
			}
			$author = get_userdata( (int) $post->post_author );
			$out[]  = [
				'id'     => (int) $post->ID,
				'title'  => get_the_title( $post ),
				'url'    => (string) get_permalink( $post ),
				'author' => $author ? (string) $author->display_name : '',
			];
			if ( count( $out ) >= 50 ) {
				break;
			}
		}

		return new \WP_REST_Response( $out, 200 );
	}

	public function rest_create( \WP_REST_Request $req ): \WP_REST_Response {
		if ( ! (bool) $req->get_param( 'attest_policy' ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'attestation_required',
					'message' => __( 'Please confirm the ad follows the advertising policy: it is not a political or issue ad.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$uid          = get_current_user_id();
		$title        = trim( sanitize_text_field( (string) $req->get_param( 'title' ) ) );
		$chart_id     = (int) $req->get_param( 'chart_id' );
		$sponsor_name = trim( sanitize_text_field( (string) $req->get_param( 'sponsor_name' ) ) );
		$sponsor_text = trim( sanitize_text_field( (string) $req->get_param( 'sponsor_text' ) ) );
		$target_url   = esc_url_raw( (string) $req->get_param( 'target_url' ) );
		$campaign_id  = (int) $req->get_param( 'campaign_id' );
		$start_date   = sanitize_text_field( (string) $req->get_param( 'start_date' ) );
		$end_date     = sanitize_text_field( (string) $req->get_param( 'end_date' ) );

		$err = $this->validate_fields( $title, $sponsor_name, $sponsor_text, $target_url );
		if ( null !== $err ) {
			return $err;
		}

		if ( ! Access::may_attach( Access::campaign_owner( $campaign_id ), $uid ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'campaign_forbidden',
					'message' => __( 'Please choose one of your own campaigns for this ad.', 'govdata-ad-services' ),
				],
				403
			);
		}

		if ( ! self::chart_is_open( $chart_id ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'chart_not_open',
					'message' => __( 'This chart is not published or uses data that does not allow commercial ads.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$chart_hash = self::current_chart_hash( $chart_id );

		$ad_id = wp_insert_post(
			[
				'post_title'  => $title,
				'post_type'   => 'govads_ad',
				'post_status' => 'pending',
				'post_author' => $uid,
			]
		);

		if ( is_wp_error( $ad_id ) || ! $ad_id ) {
			return new \WP_REST_Response( [ 'error' => 'create_failed' ], 500 );
		}

		update_post_meta( $ad_id, 'govads_ad_type', 'sponsored_chart' );
		update_post_meta( $ad_id, 'govads_ad_size', 'chart' );
		update_post_meta( $ad_id, 'govads_ad_chart_id', $chart_id );
		update_post_meta( $ad_id, 'govads_ad_chart_hash', $chart_hash );
		update_post_meta( $ad_id, 'govads_ad_sponsor_name', $sponsor_name );
		update_post_meta( $ad_id, 'govads_ad_sponsor_text', $sponsor_text );
		update_post_meta( $ad_id, 'govads_ad_target_url', $target_url );
		update_post_meta( $ad_id, 'govads_ad_campaign_id', $campaign_id );
		update_post_meta( $ad_id, 'govads_ad_start_date', $start_date );
		update_post_meta( $ad_id, 'govads_ad_end_date', $end_date );
		update_post_meta( $ad_id, 'govads_ad_status', 'pending' );
		update_post_meta( $ad_id, 'govads_advertiser_id', $uid );
		update_post_meta( $ad_id, 'govads_ad_weight', 10 );
		update_post_meta( $ad_id, 'govads_ad_attested_at', current_time( 'mysql', true ) );
		update_post_meta( $ad_id, 'govads_ad_attested_by', $uid );

		$this->maybe_notify_moderators( $ad_id );

		return new \WP_REST_Response(
			[
				'id'           => $ad_id,
				'title'        => $title,
				'type'         => 'sponsored_chart',
				'size'         => 'chart',
				'chart_id'     => $chart_id,
				'sponsor_name' => $sponsor_name,
				'sponsor_text' => $sponsor_text,
				'target_url'   => $target_url,
				'campaign_id'  => $campaign_id,
				'status'       => 'pending',
				'flags'        => Policy::ad_political_flags( $ad_id ),
			],
			201
		);
	}

	public function rest_update( \WP_REST_Request $req ): \WP_REST_Response {
		$ad_id = (int) $req->get_param( 'id' );
		$uid   = get_current_user_id();

		if ( ! Access::user_can_manage_ad( $uid, $ad_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$type = (string) get_post_meta( $ad_id, 'govads_ad_type', true );
		if ( 'sponsored_chart' !== $type ) {
			return new \WP_REST_Response(
				[
					'error'   => 'invalid_type',
					'message' => __( 'This ad is not a sponsored chart.', 'govdata-ad-services' ),
				],
				400
			);
		}

		if ( ! (bool) $req->get_param( 'attest_policy' ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'attestation_required',
					'message' => __( 'Please confirm the ad follows the advertising policy: it is not a political or issue ad.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$ad       = get_post( $ad_id );
		$ad_owner = (int) $ad->post_author;
		$status   = (string) get_post_meta( $ad_id, 'govads_ad_status', true );

		$cur_title        = (string) $ad->post_title;
		$cur_chart_id     = (int) get_post_meta( $ad_id, 'govads_ad_chart_id', true );
		$cur_chart_hash   = (string) get_post_meta( $ad_id, 'govads_ad_chart_hash', true );
		$cur_sponsor_name = (string) get_post_meta( $ad_id, 'govads_ad_sponsor_name', true );
		$cur_sponsor_text = (string) get_post_meta( $ad_id, 'govads_ad_sponsor_text', true );
		$cur_target_url   = (string) get_post_meta( $ad_id, 'govads_ad_target_url', true );
		$cur_campaign_id  = (int) get_post_meta( $ad_id, 'govads_ad_campaign_id', true );
		$cur_start_date   = (string) get_post_meta( $ad_id, 'govads_ad_start_date', true );
		$cur_end_date     = (string) get_post_meta( $ad_id, 'govads_ad_end_date', true );

		$new_title        = null !== $req->get_param( 'title' )
			? trim( sanitize_text_field( (string) $req->get_param( 'title' ) ) )
			: $cur_title;
		$new_chart_id     = null !== $req->get_param( 'chart_id' )
			? (int) $req->get_param( 'chart_id' )
			: $cur_chart_id;
		$new_sponsor_name = null !== $req->get_param( 'sponsor_name' )
			? trim( sanitize_text_field( (string) $req->get_param( 'sponsor_name' ) ) )
			: $cur_sponsor_name;
		$new_sponsor_text = null !== $req->get_param( 'sponsor_text' )
			? trim( sanitize_text_field( (string) $req->get_param( 'sponsor_text' ) ) )
			: $cur_sponsor_text;
		$new_target_url   = null !== $req->get_param( 'target_url' )
			? esc_url_raw( (string) $req->get_param( 'target_url' ) )
			: $cur_target_url;
		$new_campaign_id  = null !== $req->get_param( 'campaign_id' )
			? (int) $req->get_param( 'campaign_id' )
			: $cur_campaign_id;
		$new_start_date   = null !== $req->get_param( 'start_date' )
			? sanitize_text_field( (string) $req->get_param( 'start_date' ) )
			: $cur_start_date;
		$new_end_date     = null !== $req->get_param( 'end_date' )
			? sanitize_text_field( (string) $req->get_param( 'end_date' ) )
			: $cur_end_date;

		$err = $this->validate_fields( $new_title, $new_sponsor_name, $new_sponsor_text, $new_target_url );
		if ( null !== $err ) {
			return $err;
		}

		if ( ! Access::may_attach( Access::campaign_owner( $new_campaign_id ), $ad_owner ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'campaign_forbidden',
					'message' => __( 'This ad must belong to a campaign owned by the ad author.', 'govdata-ad-services' ),
				],
				403
			);
		}

		if ( ! self::chart_is_open( $new_chart_id ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'chart_not_open',
					'message' => __( 'This chart is not published or uses data that does not allow commercial ads.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$new_hash = self::current_chart_hash( $new_chart_id );
		$changed  = ( $new_title !== $cur_title )
			|| ( $new_chart_id !== $cur_chart_id )
			|| ( '' === $cur_chart_hash || ! hash_equals( $cur_chart_hash, $new_hash ) )
			|| ( $new_sponsor_name !== $cur_sponsor_name )
			|| ( $new_sponsor_text !== $cur_sponsor_text )
			|| ( $new_target_url !== $cur_target_url )
			|| ( $new_campaign_id !== $cur_campaign_id )
			|| ( $new_start_date !== $cur_start_date )
			|| ( $new_end_date !== $cur_end_date );

		if ( $new_title !== $cur_title ) {
			wp_update_post(
				[
					'ID'         => $ad_id,
					'post_title' => $new_title,
				]
			);
		}

		update_post_meta( $ad_id, 'govads_ad_size', 'chart' );
		update_post_meta( $ad_id, 'govads_ad_chart_id', $new_chart_id );
		update_post_meta( $ad_id, 'govads_ad_sponsor_name', $new_sponsor_name );
		update_post_meta( $ad_id, 'govads_ad_sponsor_text', $new_sponsor_text );
		update_post_meta( $ad_id, 'govads_ad_target_url', $new_target_url );
		update_post_meta( $ad_id, 'govads_ad_campaign_id', $new_campaign_id );
		update_post_meta( $ad_id, 'govads_ad_start_date', $new_start_date );
		update_post_meta( $ad_id, 'govads_ad_end_date', $new_end_date );

		if ( $changed ) {
			update_post_meta( $ad_id, 'govads_ad_chart_hash', $new_hash );

			if ( $uid === $ad_owner ) {
				update_post_meta( $ad_id, 'govads_ad_attested_at', current_time( 'mysql', true ) );
				update_post_meta( $ad_id, 'govads_ad_attested_by', $uid );
			} else {
				update_post_meta( $ad_id, 'govads_ad_staff_confirmed_at', current_time( 'mysql', true ) );
				update_post_meta( $ad_id, 'govads_ad_staff_confirmed_by', $uid );
			}

			if ( in_array( $status, [ 'approved', 'paused', 'rejected' ], true ) ) {
				$status = 'pending';
				update_post_meta( $ad_id, 'govads_ad_status', 'pending' );
				wp_update_post(
					[
						'ID'          => $ad_id,
						'post_status' => 'pending',
					]
				);
				Renderer::instance()->flush_pools();
			}

			$this->maybe_notify_moderators( $ad_id );
		}

		return new \WP_REST_Response(
			[
				'ok'     => true,
				'id'     => $ad_id,
				'status' => $status ?: 'pending',
				'flags'  => Policy::ad_political_flags( $ad_id ),
			],
			200
		);
	}

	// Private helpers.

	private function validate_fields( string $title, string $sponsor_name, string $sponsor_text, string $target_url ): ?\WP_REST_Response {
		if ( '' === $title ) {
			return new \WP_REST_Response(
				[
					'error'   => 'missing_title',
					'message' => __( 'Please enter an ad name.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$name_len = self::str_len( $sponsor_name );
		if ( $name_len < 1 || $name_len > self::MAX_SPONSOR_NAME ) {
			return new \WP_REST_Response(
				[
					'error'   => 'invalid_sponsor_name',
					'message' => __( 'Sponsor name must be between 1 and 60 characters.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$text_len = self::str_len( $sponsor_text );
		if ( $text_len < 1 || $text_len > self::MAX_SPONSOR_TEXT ) {
			return new \WP_REST_Response(
				[
					'error'   => 'invalid_sponsor_text',
					'message' => __( 'Sponsor message must be between 1 and 140 characters.', 'govdata-ad-services' ),
				],
				400
			);
		}

		if ( ! self::is_http_url( $target_url ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'invalid_target_url',
					'message' => __( 'Destination URL must start with http:// or https://.', 'govdata-ad-services' ),
				],
				400
			);
		}

		return null;
	}

	private static function str_len( string $s ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	private static function is_http_url( string $url ): bool {
		if ( '' === $url || 1 !== preg_match( '#^https?://#i', $url ) ) {
			return false;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && '' !== $host;
	}

	private function maybe_notify_moderators( int $ad_id ): void {
		if ( class_exists( __NAMESPACE__ . '\\Frontend_REST' ) ) {
			$frontend = Frontend_REST::instance();
			if ( method_exists( $frontend, 'notify_moderators' ) ) {
				$frontend->notify_moderators( $ad_id );
			}
		}
	}
}
