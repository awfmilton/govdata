<?php
/**
 * REST API routes under govads/v1.
 *
 * Public endpoints (/serve, /track) are rate-limited but require no auth.
 * /serve returns ad payload + HMAC token and verifies signed page context.
 * /track verifies that token to prevent replay attacks. External partner sites
 * authenticate via X-GovAds-Site-Key header (raw key verified by hash_equals
 * against stored hash).
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class REST {

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register' ] );
	}

	public function register(): void {
		register_rest_route(
			GOVADS_REST_NS,
			'/serve',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'serve' ],
				'args'                => [
					'zone'    => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
					'ctx'     => [
						'type'    => 'string',
						'default' => '',
					],
					'ctx_sig' => [
						'type'    => 'string',
						'default' => '',
					],
					'chart'   => [
						'type'    => 'integer',
						'default' => 0,
					],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/track',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'track' ],
			]
		);

		$stats_args = [
			'days'          => [ 'type' => 'integer', 'default' => 30, 'minimum' => 7, 'maximum' => 90 ],
			'advertiser_id' => [ 'type' => 'integer', 'default' => 0 ],
		];

		register_rest_route(
			GOVADS_REST_NS,
			'/stats',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => [ $this, 'stats_permission' ],
				'callback'            => [ $this, 'stats' ],
				'args'                => $stats_args,
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/stats/v2',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => [ $this, 'stats_permission' ],
				'callback'            => [ $this, 'stats_v2' ],
				'args'                => $stats_args,
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/stats/v2.csv',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => [ $this, 'stats_permission' ],
				'callback'            => [ $this, 'stats_v2_csv' ],
				'args'                => $stats_args,
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/approve',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => static fn() => current_user_can( 'edit_others_posts' ),
				'callback'            => [ $this, 'approve_ad' ],
				'args'                => [
					'ad_id'          => [ 'type' => 'integer', 'required' => true ],
					'override_flags' => [ 'type' => 'boolean', 'default' => false ],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/reject',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => static fn() => current_user_can( 'edit_others_posts' ),
				'callback'            => [ $this, 'reject_ad' ],
				'args'                => [
					'ad_id'  => [ 'type' => 'integer', 'required' => true ],
					'reason' => [ 'type' => 'string', 'default' => '' ],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/partners',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'callback'            => [ $this, 'create_partner' ],
				'args'                => [
					'label'        => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
					'site_url'     => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'esc_url_raw' ],
					'hosts'        => [ 'default' => [] ],
					'rate_per_min' => [ 'type' => 'integer', 'default' => 600 ],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/partners/(?P<pid>[0-9a-f]{8})/rotate',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'callback'            => [ $this, 'rotate_partner' ],
				'args'                => [
					'pid' => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_key' ],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/partners/(?P<pid>[0-9a-f]{8})/revoke',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'callback'            => [ $this, 'revoke_partner' ],
				'args'                => [
					'pid' => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_key' ],
				],
			]
		);
	}

	// Route handlers.

	public function serve( \WP_REST_Request $req ): \WP_REST_Response {
		if ( '' === GOVADS_HMAC_KEY ) {
			return new \WP_REST_Response( [ 'error' => 'not_configured' ], 503 );
		}

		$raw_key  = trim( (string) $req->get_header( 'X-GovAds-Site-Key' ) );
		$site_key = '';

		if ( '' !== $raw_key ) {
			$partner = Auth::instance()->verify( $raw_key );
			if ( null === $partner ) {
				return new \WP_REST_Response( [ 'error' => 'invalid_key' ], 401 );
			}

			$req_host = trim( (string) $req->get_header( 'X-GovAds-Site-Host' ) );
			if ( '' === $req_host || ! Auth::host_allowed( $req_host, (array) ( $partner['hosts'] ?? [] ) ) ) {
				return new \WP_REST_Response( [ 'error' => 'host_not_allowed' ], 403 );
			}

			$rate_limit = max( 1, (int) ( $partner['rate_per_min'] ?? 600 ) );
			if ( ! Tracker::instance()->partner_rate_limit_ok( (string) $partner['pid'], $rate_limit ) ) {
				return new \WP_REST_Response( [ 'error' => 'rate_limited' ], 429 );
			}

			$site_key = 'p_' . (string) $partner['pid'];
		} else {
			if ( ! Tracker::instance()->rate_limit_ok( $this->client_ip() ) ) {
				return new \WP_REST_Response( [ 'error' => 'rate_limited' ], 429 );
			}
		}

		$zone_slug = (string) $req->get_param( 'zone' );
		$chart_id  = '' === $site_key ? (int) $req->get_param( 'chart' ) : 0;

		// Context from partner sites is never trusted; treat partner requests as run-of-site.
		$ctx = [];
		if ( '' === $site_key ) {
			$ctx_raw = (string) $req->get_param( 'ctx' );
			$ctx_sig = (string) $req->get_param( 'ctx_sig' );
			if ( '' !== $ctx_raw && strlen( $ctx_raw ) <= 2048 && '' !== $ctx_sig && class_exists( __NAMESPACE__ . '\\Context' ) ) {
				$decoded = json_decode( $ctx_raw, true );
				if ( is_array( $decoded ) ) {
					$normalized = Context::normalize( $decoded );
					if ( Context::verify( $normalized, $ctx_sig, GOVADS_HMAC_KEY ) ) {
						$ctx = $normalized;
					}
				}
			}
		}

		$ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// Count inventory only for real ad placements on govdata.ca (not test or unknown zone names).
		$inventory_zones = [ 'dashboard_below_hero', 'riding_report_sidebar', 'entity_report_sidebar', 'global_footer', 'chart_sponsor' ];
		if ( '' === $site_key
			&& in_array( $zone_slug, $inventory_zones, true )
			&& ! Policy::tracking_opted_out()
			&& ! Tracker::is_bot( $ua )
			&& class_exists( __NAMESPACE__ . '\\Context' ) ) {
			Context::record_inventory( $zone_slug, $ctx );
		}

		$ad = Renderer::instance()->select_for_zone( $zone_slug, $site_key, $ctx, $chart_id );

		if ( ! $ad ) {
			return new \WP_REST_Response( null, 204 );
		}

		return new \WP_REST_Response( $ad, 200 );
	}

	public function track( \WP_REST_Request $req ): \WP_REST_Response {
		if ( '' === GOVADS_HMAC_KEY ) {
			return new \WP_REST_Response( [ 'error' => 'not_configured' ], 503 );
		}

		if ( Policy::tracking_opted_out() ) {
			return new \WP_REST_Response( null, 204 );
		}

		$ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( Tracker::is_bot( $ua ) ) {
			return new \WP_REST_Response( null, 204 );
		}

		if ( ! Tracker::instance()->rate_limit_ok( $this->client_ip() ) ) {
			return new \WP_REST_Response( [ 'error' => 'rate_limited' ], 429 );
		}

		// Read JSON body (same-origin application/json), query params, or text/plain JSON
		// sent via cross-origin sendBeacon from partner sites.
		$body_data = [];
		if ( null === $req->get_param( 'token' ) ) {
			$raw_body = trim( (string) $req->get_body() );
			if ( '' !== $raw_body && '{' === $raw_body[0] ) {
				$decoded = json_decode( $raw_body, true );
				if ( is_array( $decoded ) ) {
					$body_data = $decoded;
				}
			}
		}
		$param = static fn( string $key ) => $req->get_param( $key ) ?? ( $body_data[ $key ] ?? null );

		$type    = sanitize_key( (string) $param( 'type' ) );
		$ad_id   = (int) $param( 'ad_id' );
		$zone_id = (int) $param( 'zone_id' );
		$token   = (string) $param( 'token' );

		if ( ! in_array( $type, [ 'impression', 'click' ], true ) || $ad_id <= 0 ) {
			return new \WP_REST_Response( [ 'error' => 'invalid_params' ], 400 );
		}

		// The HMAC token is mandatory: it proves /serve issued this ad+zone
		// pair recently and carries the partner-site attribution. Without it
		// anyone could fabricate tracking events.
		$site_key = Renderer::instance()->verify_token( $token, $ad_id, $zone_id );
		if ( false === $site_key ) {
			return new \WP_REST_Response( [ 'error' => 'invalid_token' ], 403 );
		}

		// Partner tokens require an active partner and an allowed Origin (preferred) or Referer host.
		if ( '' !== $site_key ) {
			$pid     = Auth::pid_from_site_key( $site_key );
			$partner = '' !== $pid ? Auth::instance()->partner( $pid ) : null;
			if ( null === $partner || empty( $partner['active'] ) ) {
				return new \WP_REST_Response( [ 'error' => 'partner_inactive' ], 403 );
			}

			$origin = trim( (string) $req->get_header( 'Origin' ) );
			$host   = '' !== $origin ? Auth::origin_host( $origin ) : '';
			if ( '' === $host ) {
				$referer = trim( (string) $req->get_header( 'Referer' ) );
				$host    = '' !== $referer ? Auth::origin_host( $referer ) : '';
			}

			if ( '' === $host || ! Auth::host_allowed( $host, (array) ( $partner['hosts'] ?? [] ) ) ) {
				return new \WP_REST_Response( [ 'error' => 'origin_not_allowed' ], 403 );
			}
		}

		$ctx = [
			'site_key'   => $site_key,
			'token'      => $token,
			'session_id' => sanitize_text_field( (string) $param( 'session_id' ) ),
			'page_url'   => esc_url_raw( (string) $param( 'page_url' ) ),
			'referrer'   => esc_url_raw( (string) $param( 'referrer' ) ),
			'target_url' => esc_url_raw( (string) $param( 'target_url' ) ),
		];

		$tracker = Tracker::instance();
		if ( 'impression' === $type ) {
			$tracker->record_impression( $ad_id, $zone_id, $ctx );
		} else {
			$tracker->record_click( $ad_id, $zone_id, $ctx );
		}

		return new \WP_REST_Response( [ 'ok' => true ], 201 );
	}

	public function stats( \WP_REST_Request $req ): \WP_REST_Response {
		global $wpdb;

		$uid       = get_current_user_id();
		$is_admin  = current_user_can( 'edit_others_posts' );
		$author_id = $is_admin && $req->get_param( 'advertiser_id' )
			? (int) $req->get_param( 'advertiser_id' )
			: $uid;
		$days      = (int) $req->get_param( 'days' );
		$date_from = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );
		$today     = gmdate( 'Y-m-d' );
		$day_start = $today . ' 00:00:00';
		$day_end   = $today . ' 23:59:59';

		$ad_ids = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'any',
				'author'         => $author_id,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			]
		);

		if ( empty( $ad_ids ) ) {
			return new \WP_REST_Response( [], 200 );
		}

		$table        = DB::table( 'daily_stats' );
		$imp_table    = DB::table( 'impressions' );
		$clk_table    = DB::table( 'clicks' );
		$placeholders = implode( ',', array_fill( 0, count( $ad_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$imp_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ad_id, zone_id, site_key, COUNT(*) AS impressions
				 FROM `{$imp_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY ad_id, zone_id, site_key",
				...array_merge( $ad_ids, [ $day_start, $day_end ] )
			),
			ARRAY_A
		);

		$clk_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ad_id, zone_id, site_key, COUNT(*) AS clicks
				 FROM `{$clk_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY ad_id, zone_id, site_key",
				...array_merge( $ad_ids, [ $day_start, $day_end ] )
			),
			ARRAY_A
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT stat_date, ad_id, zone_id, site_key, impressions, clicks, ctr
				 FROM `{$table}`
				 WHERE ad_id IN ({$placeholders}) AND stat_date >= %s AND stat_date < %s
				 ORDER BY stat_date DESC
				 LIMIT 5000",
				...array_merge( $ad_ids, [ $date_from, $today ] )
			),
			ARRAY_A
		);
		// phpcs:enable

		$live_map = [];
		foreach ( $imp_today ?: [] as $r ) {
			$k              = $r['ad_id'] . ':' . $r['zone_id'] . ':' . $r['site_key'];
			$live_map[ $k ] = [
				'ad_id'       => (int) $r['ad_id'],
				'zone_id'     => (int) $r['zone_id'],
				'site_key'    => (string) $r['site_key'],
				'impressions' => (int) $r['impressions'],
				'clicks'      => 0,
			];
		}
		foreach ( $clk_today ?: [] as $r ) {
			$k = $r['ad_id'] . ':' . $r['zone_id'] . ':' . $r['site_key'];
			if ( ! isset( $live_map[ $k ] ) ) {
				$live_map[ $k ] = [
					'ad_id'       => (int) $r['ad_id'],
					'zone_id'     => (int) $r['zone_id'],
					'site_key'    => (string) $r['site_key'],
					'impressions' => 0,
					'clicks'      => 0,
				];
			}
			$live_map[ $k ]['clicks'] = (int) $r['clicks'];
		}

		$live_rows = [];
		foreach ( $live_map as $entry ) {
			$imp         = $entry['impressions'];
			$clk         = $entry['clicks'];
			$live_rows[] = [
				'stat_date'   => $today,
				'ad_id'       => $entry['ad_id'],
				'zone_id'     => $entry['zone_id'],
				'site_key'    => $entry['site_key'],
				'impressions' => $imp,
				'clicks'      => $clk,
				'ctr'         => number_format( $imp > 0 ? ( $clk / $imp ) : 0.0, 4, '.', '' ),
				'live'        => true,
			];
		}

		return new \WP_REST_Response( array_merge( $live_rows, $rows ?: [] ), 200 );
	}

	public function stats_v2( \WP_REST_Request $req ): \WP_REST_Response {
		$days   = (int) $req->get_param( 'days' );
		$adv_id = (int) $req->get_param( 'advertiser_id' );
		return new \WP_REST_Response( $this->build_stats_v2( $days, $adv_id ), 200 );
	}

	public function stats_v2_csv( \WP_REST_Request $req ): void {
		$days   = (int) $req->get_param( 'days' );
		$adv_id = (int) $req->get_param( 'advertiser_id' );
		$data   = $this->build_stats_v2( $days, $adv_id );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( sprintf( 'Content-Disposition: attachment; filename="govdata-ad-stats-%dd.csv"', (int) $data['days'] ) );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}

		$write_row = function ( array $cells ) use ( $out ): void {
			$safe = [];
			foreach ( $cells as $cell ) {
				$safe[] = $this->csv_safe( (string) $cell );
			}
			fputcsv( $out, $safe );
		};

		$write_row( [ 'section', 'date_or_key', 'label', 'impressions', 'clicks', 'ctr' ] );

		foreach ( $data['daily'] as $r ) {
			$imp = (int) $r['impressions'];
			$clk = (int) $r['clicks'];
			$ctr = number_format( $imp > 0 ? ( $clk / $imp ) : 0.0, 4, '.', '' );
			$write_row( [ 'daily', $r['date'], $r['date'], $imp, $clk, $ctr ] );
		}

		foreach ( $data['by_zone'] as $r ) {
			$imp = (int) $r['impressions'];
			$clk = (int) $r['clicks'];
			$ctr = number_format( $imp > 0 ? ( $clk / $imp ) : 0.0, 4, '.', '' );
			$write_row( [ 'by_zone', $r['zone'], $r['label'], $imp, $clk, $ctr ] );
		}

		foreach ( $data['by_topic'] as $r ) {
			$imp = (int) $r['impressions'];
			$clk = (int) $r['clicks'];
			$ctr = number_format( $imp > 0 ? ( $clk / $imp ) : 0.0, 4, '.', '' );
			$write_row( [ 'by_topic', $r['topic'], $r['label'], $imp, $clk, $ctr ] );
		}

		foreach ( $data['by_ad'] as $r ) {
			$imp = (int) $r['impressions'];
			$clk = (int) $r['clicks'];
			$ctr = number_format( $imp > 0 ? ( $clk / $imp ) : 0.0, 4, '.', '' );
			$write_row( [ 'by_ad', (string) $r['ad_id'], $r['title'], $imp, $clk, $ctr ] );
		}

		foreach ( $data['by_site'] as $r ) {
			$imp = (int) $r['impressions'];
			$clk = (int) $r['clicks'];
			$ctr = number_format( $imp > 0 ? ( $clk / $imp ) : 0.0, 4, '.', '' );
			$write_row( [ 'by_site', (string) $r['site_key'], $r['label'], $imp, $clk, $ctr ] );
		}

		fclose( $out );
		exit;
	}

	public function approve_ad( \WP_REST_Request $req ): \WP_REST_Response {
		$ad_id = (int) $req->get_param( 'ad_id' );
		if ( ! $ad_id || 'govads_ad' !== get_post_type( $ad_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$override = (bool) $req->get_param( 'override_flags' );
		$block    = Policy::approval_block( $ad_id, $override );
		if ( '' !== $block['code'] ) {
			$body = [
				'error'   => $block['code'],
				'message' => $block['message'],
			];
			if ( 'flagged' === $block['code'] ) {
				$body['flags'] = $block['flags'];
			}
			return new \WP_REST_Response( $body, 409 );
		}

		if ( $override && ! empty( $block['flags'] ) ) {
			update_post_meta( $ad_id, 'govads_ad_flags_overridden_by', get_current_user_id() );
			update_post_meta( $ad_id, 'govads_ad_flags_overridden_at', current_time( 'mysql', true ) );
		}

		delete_post_meta( $ad_id, 'govads_ad_reject_reason' );
		update_post_meta( $ad_id, 'govads_ad_status', 'approved' );
		wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'publish' ] );
		$this->notify_advertiser( $ad_id, 'approved' );
		Renderer::instance()->flush_pools();
		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public function reject_ad( \WP_REST_Request $req ): \WP_REST_Response {
		$ad_id  = (int) $req->get_param( 'ad_id' );
		$reason = sanitize_text_field( (string) $req->get_param( 'reason' ) );
		$reason = function_exists( 'mb_substr' ) ? mb_substr( $reason, 0, 500, 'UTF-8' ) : substr( $reason, 0, 500 );
		if ( ! $ad_id || 'govads_ad' !== get_post_type( $ad_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}
		update_post_meta( $ad_id, 'govads_ad_reject_reason', $reason );
		update_post_meta( $ad_id, 'govads_ad_status', 'rejected' );
		wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'draft' ] );
		$this->notify_advertiser( $ad_id, 'rejected', $reason );
		Renderer::instance()->flush_pools();
		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public function create_partner( \WP_REST_Request $req ): \WP_REST_Response {
		$label = trim( (string) $req->get_param( 'label' ) );
		if ( '' === $label ) {
			return new \WP_REST_Response( [ 'error' => 'missing_label' ], 400 );
		}

		$raw_hosts = $req->get_param( 'hosts' );
		if ( is_string( $raw_hosts ) ) {
			$hosts = preg_split( '/[\r\n,]+/', $raw_hosts ) ?: [];
		} elseif ( is_array( $raw_hosts ) ) {
			$hosts = $raw_hosts;
		} else {
			$hosts = [];
		}

		$result = Auth::instance()->create_partner(
			$label,
			(string) $req->get_param( 'site_url' ),
			$hosts,
			(int) $req->get_param( 'rate_per_min' )
		);

		return new \WP_REST_Response(
			[
				'pid'  => $result['pid'],
				'raw'  => $result['raw'],
				'note' => __( 'Copy this key now. It will not be shown again.', 'govdata-ad-services' ),
			],
			201
		);
	}

	public function rotate_partner( \WP_REST_Request $req ): \WP_REST_Response {
		$pid     = (string) $req->get_param( 'pid' );
		$partner = Auth::instance()->partner( $pid );
		if ( null === $partner ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}
		if ( empty( $partner['active'] ) ) {
			return new \WP_REST_Response( [ 'error' => 'partner_revoked' ], 400 );
		}

		$result = Auth::instance()->rotate( $pid );
		return new \WP_REST_Response(
			[
				'pid'  => $pid,
				'raw'  => (string) ( $result['raw'] ?? '' ),
				'note' => __( 'Copy this key now. It will not be shown again. The old key keeps working for 24 hours.', 'govdata-ad-services' ),
			],
			200
		);
	}

	public function revoke_partner( \WP_REST_Request $req ): \WP_REST_Response {
		$pid = (string) $req->get_param( 'pid' );
		if ( null === Auth::instance()->partner( $pid ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}
		Auth::instance()->revoke( $pid );
		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public function stats_permission(): bool {
		return current_user_can( 'govads_view_own_stats' ) || current_user_can( 'edit_others_posts' );
	}

	// Private helpers.

	/**
	 * Assemble the stats v2 payload for JSON and CSV endpoints.
	 *
	 * @return array{
	 *   daily: array<int,array{date:string,impressions:int,clicks:int}>,
	 *   by_zone: array<int,array{zone:string,label:string,impressions:int,clicks:int}>,
	 *   by_topic: array<int,array{topic:string,label:string,impressions:int,clicks:int}>,
	 *   by_ad: array<int,array{ad_id:int,title:string,impressions:int,clicks:int}>,
	 *   by_site: array<int,array{site_key:string,label:string,impressions:int,clicks:int}>,
	 *   days: int,
	 *   advertiser_id: int
	 * }
	 */
	private function build_stats_v2( int $days, int $req_advertiser_id ): array {
		global $wpdb;

		$days          = min( 90, max( 7, $days ) );
		$uid           = get_current_user_id();
		$is_admin      = current_user_can( 'edit_others_posts' );
		$advertiser_id = $is_admin ? max( 0, $req_advertiser_id ) : $uid;

		$ad_posts = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'any',
				'author'         => $advertiser_id,
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			]
		);

		if ( empty( $ad_posts ) ) {
			return [
				'daily'         => [],
				'by_zone'       => [],
				'by_topic'      => [],
				'by_ad'         => [],
				'by_site'       => [],
				'days'          => $days,
				'advertiser_id' => $advertiser_id,
			];
		}

		$ad_ids    = [];
		$ad_titles = [];
		foreach ( $ad_posts as $p ) {
			$aid               = (int) $p->ID;
			$ad_ids[]          = $aid;
			$ad_titles[ $aid ] = (string) $p->post_title;
		}

		$today       = gmdate( 'Y-m-d' );
		$date_from   = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );
		$today_start = $today . ' 00:00:00';
		$today_end   = $today . ' 23:59:59';
		$range_start = $date_from . ' 00:00:00';
		$range_end   = $today_end;

		$stats_table  = DB::table( 'daily_stats' );
		$imp_table    = DB::table( 'impressions' );
		$clk_table    = DB::table( 'clicks' );
		$placeholders = implode( ',', array_fill( 0, count( $ad_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

		// 1. Daily series (rollup + today's live counts).
		$daily_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT stat_date, SUM(impressions) AS impressions, SUM(clicks) AS clicks
				 FROM `{$stats_table}`
				 WHERE ad_id IN ({$placeholders}) AND stat_date >= %s AND stat_date < %s
				 GROUP BY stat_date
				 ORDER BY stat_date ASC",
				...array_merge( $ad_ids, [ $date_from, $today ] )
			),
			ARRAY_A
		);

		$today_imp = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$imp_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			)
		);

		$today_clk = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$clk_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			)
		);

		$daily = [];
		foreach ( $daily_rows ?: [] as $r ) {
			$daily[] = [
				'date'        => (string) $r['stat_date'],
				'impressions' => (int) $r['impressions'],
				'clicks'      => (int) $r['clicks'],
			];
		}
		if ( $today_imp > 0 || $today_clk > 0 ) {
			$daily[] = [
				'date'        => $today,
				'impressions' => $today_imp,
				'clicks'      => $today_clk,
			];
		}

		// 2. By zone (rollup + today's live counts).
		$zone_rollup = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT zone_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks
				 FROM `{$stats_table}`
				 WHERE ad_id IN ({$placeholders}) AND stat_date >= %s AND stat_date < %s
				 GROUP BY zone_id",
				...array_merge( $ad_ids, [ $date_from, $today ] )
			),
			ARRAY_A
		);

		$zone_imp_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT zone_id, COUNT(*) AS impressions
				 FROM `{$imp_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY zone_id",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			),
			ARRAY_A
		);

		$zone_clk_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT zone_id, COUNT(*) AS clicks
				 FROM `{$clk_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY zone_id",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			),
			ARRAY_A
		);

		$zone_map = [];
		foreach ( $zone_rollup ?: [] as $r ) {
			$zid              = (int) $r['zone_id'];
			$zone_map[ $zid ] = [
				'impressions' => (int) $r['impressions'],
				'clicks'      => (int) $r['clicks'],
			];
		}
		foreach ( $zone_imp_today ?: [] as $r ) {
			$zid = (int) $r['zone_id'];
			if ( ! isset( $zone_map[ $zid ] ) ) {
				$zone_map[ $zid ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$zone_map[ $zid ]['impressions'] += (int) $r['impressions'];
		}
		foreach ( $zone_clk_today ?: [] as $r ) {
			$zid = (int) $r['zone_id'];
			if ( ! isset( $zone_map[ $zid ] ) ) {
				$zone_map[ $zid ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$zone_map[ $zid ]['clicks'] += (int) $r['clicks'];
		}

		$by_zone = [];
		foreach ( $zone_map as $zid => $counts ) {
			$slug  = $zid > 0 ? (string) get_post_meta( $zid, 'govads_zone_slug', true ) : '';
			$label = $zid > 0 ? (string) get_post_meta( $zid, 'govads_zone_label', true ) : '';
			if ( '' === $slug ) {
				$slug = $zid > 0 ? 'zone_' . $zid : 'unknown';
			}
			if ( '' === $label ) {
				$label = $zid > 0 ? ( (string) get_the_title( $zid ) ?: $slug ) : __( 'Unknown zone', 'govdata-ad-services' );
			}
			$by_zone[] = [
				'zone'        => $slug,
				'label'       => $label,
				'impressions' => $counts['impressions'],
				'clicks'      => $counts['clicks'],
			];
		}
		usort(
			$by_zone,
			static fn( array $a, array $b ): int => ( $b['impressions'] <=> $a['impressions'] ) ?: ( $b['clicks'] <=> $a['clicks'] )
		);

		// 3. By ad (rollup + today's live counts).
		$ad_rollup = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ad_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks
				 FROM `{$stats_table}`
				 WHERE ad_id IN ({$placeholders}) AND stat_date >= %s AND stat_date < %s
				 GROUP BY ad_id",
				...array_merge( $ad_ids, [ $date_from, $today ] )
			),
			ARRAY_A
		);

		$ad_imp_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ad_id, COUNT(*) AS impressions
				 FROM `{$imp_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY ad_id",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			),
			ARRAY_A
		);

		$ad_clk_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ad_id, COUNT(*) AS clicks
				 FROM `{$clk_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY ad_id",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			),
			ARRAY_A
		);

		$ad_map = [];
		foreach ( $ad_rollup ?: [] as $r ) {
			$aid            = (int) $r['ad_id'];
			$ad_map[ $aid ] = [
				'impressions' => (int) $r['impressions'],
				'clicks'      => (int) $r['clicks'],
			];
		}
		foreach ( $ad_imp_today ?: [] as $r ) {
			$aid = (int) $r['ad_id'];
			if ( ! isset( $ad_map[ $aid ] ) ) {
				$ad_map[ $aid ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$ad_map[ $aid ]['impressions'] += (int) $r['impressions'];
		}
		foreach ( $ad_clk_today ?: [] as $r ) {
			$aid = (int) $r['ad_id'];
			if ( ! isset( $ad_map[ $aid ] ) ) {
				$ad_map[ $aid ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$ad_map[ $aid ]['clicks'] += (int) $r['clicks'];
		}

		$by_ad = [];
		foreach ( $ad_map as $aid => $counts ) {
			$by_ad[] = [
				'ad_id'       => $aid,
				'title'       => $ad_titles[ $aid ] ?? sprintf( __( 'Ad #%d', 'govdata-ad-services' ), $aid ),
				'impressions' => $counts['impressions'],
				'clicks'      => $counts['clicks'],
			];
		}
		usort(
			$by_ad,
			static fn( array $a, array $b ): int => ( $b['impressions'] <=> $a['impressions'] ) ?: ( $b['clicks'] <=> $a['clicks'] )
		);

		// 4. By topic (from raw impressions and clicks, classified by page_url).
		$imp_urls = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT page_url, COUNT(*) AS cnt
				 FROM `{$imp_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY page_url",
				...array_merge( $ad_ids, [ $range_start, $range_end ] )
			),
			ARRAY_A
		);

		$clk_urls = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT page_url, COUNT(*) AS cnt
				 FROM `{$clk_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY page_url",
				...array_merge( $ad_ids, [ $range_start, $range_end ] )
			),
			ARRAY_A
		);

		// phpcs:enable

		$topic_map   = [];
		$has_context = class_exists( __NAMESPACE__ . '\\Context' );

		foreach ( $imp_urls ?: [] as $r ) {
			$topic = $has_context ? Context::topic_for_path( (string) ( $r['page_url'] ?? '' ) ) : 'other';
			if ( ! isset( $topic_map[ $topic ] ) ) {
				$topic_map[ $topic ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$topic_map[ $topic ]['impressions'] += (int) $r['cnt'];
		}

		foreach ( $clk_urls ?: [] as $r ) {
			$topic = $has_context ? Context::topic_for_path( (string) ( $r['page_url'] ?? '' ) ) : 'other';
			if ( ! isset( $topic_map[ $topic ] ) ) {
				$topic_map[ $topic ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$topic_map[ $topic ]['clicks'] += (int) $r['cnt'];
		}

		$by_topic = [];
		foreach ( $topic_map as $topic => $counts ) {
			$by_topic[] = [
				'topic'       => $topic,
				'label'       => $has_context ? Context::topic_label( $topic ) : $topic,
				'impressions' => $counts['impressions'],
				'clicks'      => $counts['clicks'],
			];
		}
		usort(
			$by_topic,
			static fn( array $a, array $b ): int => ( $b['impressions'] <=> $a['impressions'] ) ?: ( $b['clicks'] <=> $a['clicks'] )
		);

		// 5. By site (rollup + today's live counts).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$site_rollup = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT site_key, SUM(impressions) AS impressions, SUM(clicks) AS clicks
				 FROM `{$stats_table}`
				 WHERE ad_id IN ({$placeholders}) AND stat_date >= %s AND stat_date < %s
				 GROUP BY site_key",
				...array_merge( $ad_ids, [ $date_from, $today ] )
			),
			ARRAY_A
		);

		$site_imp_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT site_key, COUNT(*) AS impressions
				 FROM `{$imp_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY site_key",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			),
			ARRAY_A
		);

		$site_clk_today = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT site_key, COUNT(*) AS clicks
				 FROM `{$clk_table}`
				 WHERE ad_id IN ({$placeholders}) AND created_at BETWEEN %s AND %s
				 GROUP BY site_key",
				...array_merge( $ad_ids, [ $today_start, $today_end ] )
			),
			ARRAY_A
		);
		// phpcs:enable

		$site_map = [];
		foreach ( $site_rollup ?: [] as $r ) {
			$sk              = (string) ( $r['site_key'] ?? '' );
			$site_map[ $sk ] = [
				'impressions' => (int) $r['impressions'],
				'clicks'      => (int) $r['clicks'],
			];
		}
		foreach ( $site_imp_today ?: [] as $r ) {
			$sk = (string) ( $r['site_key'] ?? '' );
			if ( ! isset( $site_map[ $sk ] ) ) {
				$site_map[ $sk ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$site_map[ $sk ]['impressions'] += (int) $r['impressions'];
		}
		foreach ( $site_clk_today ?: [] as $r ) {
			$sk = (string) ( $r['site_key'] ?? '' );
			if ( ! isset( $site_map[ $sk ] ) ) {
				$site_map[ $sk ] = [ 'impressions' => 0, 'clicks' => 0 ];
			}
			$site_map[ $sk ]['clicks'] += (int) $r['clicks'];
		}

		$auth    = Auth::instance();
		$by_site = [];
		foreach ( $site_map as $sk => $counts ) {
			$by_site[] = [
				'site_key'    => (string) $sk,
				'label'       => $auth->label_for_site_key( (string) $sk ),
				'impressions' => $counts['impressions'],
				'clicks'      => $counts['clicks'],
			];
		}
		usort(
			$by_site,
			static fn( array $a, array $b ): int => ( $b['impressions'] <=> $a['impressions'] ) ?: ( $b['clicks'] <=> $a['clicks'] )
		);

		return [
			'daily'         => $daily,
			'by_zone'       => $by_zone,
			'by_topic'      => $by_topic,
			'by_ad'         => $by_ad,
			'by_site'       => $by_site,
			'days'          => $days,
			'advertiser_id' => $advertiser_id,
		];
	}

	private function csv_safe( string $value ): string {
		if ( function_exists( '\PublicTech\Core\csv_safe_cell' ) ) {
			return \PublicTech\Core\csv_safe_cell( $value );
		}
		if ( '' === $value ) {
			return $value;
		}
		if ( preg_match( '/^-?\d+(?:\.\d+)?$/', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^[=+\-@\t\r]/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	private function client_ip(): string {
		return (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	private function notify_advertiser( int $ad_id, string $status, string $reason = '' ): void {
		$ad    = get_post( $ad_id );
		$owner = $ad ? get_user_by( 'id', (int) $ad->post_author ) : null;
		if ( ! $owner ) {
			return;
		}
		$title = get_the_title( $ad_id );
		if ( 'approved' === $status ) {
			$subject = __( 'Your ad has been approved: GovData Ad Services', 'govdata-ad-services' );
			/* translators: %s: ad title */
			$message = sprintf( __( 'Your ad "%s" has been approved and is now live.', 'govdata-ad-services' ), $title );
		} else {
			$subject = __( 'Your ad requires changes: GovData Ad Services', 'govdata-ad-services' );
			/* translators: 1: ad title 2: rejection reason */
			$message = sprintf( __( 'Your ad "%1$s" was not approved. Reason: %2$s', 'govdata-ad-services' ), $title, $reason ?: __( 'No reason given.', 'govdata-ad-services' ) );
		}
		wp_mail( $owner->user_email, $subject, $message );
	}
}
