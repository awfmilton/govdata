<?php
/**
 * REST routes for the front-end advertiser portal (/ad-services page).
 *
 * All authenticated routes use nonce auth (X-WP-Nonce: wp_rest) so they work
 * for logged-in WP users without bearer tokens or API keys.
 *
 * Routes added here:
 *   GET  /govads/v1/me/campaigns       list user's campaigns
 *   POST /govads/v1/me/campaigns       create draft campaign
 *   POST /govads/v1/me/campaigns/{id}  update, pause, or resume campaign
 *   GET  /govads/v1/me/ads             list user's ads + meta
 *   POST /govads/v1/me/ads             create ad (returns pending)
 *   POST /govads/v1/me/ads/{id}        update ad fields, pause/resume, or delete
 *   POST /govads/v1/me/request-access  notify admin + flag user meta
 *   POST /govads/v1/register           self-serve advertiser registration
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Frontend_REST {

	private const CLEANUP_HOOK = 'govads_cleanup_unverified';

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register' ] );
		add_action( self::CLEANUP_HOOK, [ $this, 'cleanup_unverified' ] );
		add_action( 'init', [ $this, 'maybe_schedule_cleanup' ] );
	}

	public function maybe_schedule_cleanup(): void {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	public function register(): void {
		$adv = [ $this, 'advertiser_permission' ];

		register_rest_route(
			GOVADS_REST_NS,
			'/me/campaigns',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'permission_callback' => $adv,
					'callback'            => [ $this, 'get_campaigns' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $adv,
					'callback'            => [ $this, 'create_campaign' ],
					'args'                => [
						'title'      => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
						'start_date' => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
						'end_date'   => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
					],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/me/campaigns/(?P<id>\d+)',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => $adv,
				'callback'            => [ $this, 'update_campaign' ],
				'args'                => [
					'id'         => [ 'type' => 'integer' ],
					'action'     => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_key' ],
					'title'      => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
					'start_date' => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
					'end_date'   => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
					'targets'    => [ 'default' => null ],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/me/ads',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'permission_callback' => $adv,
					'callback'            => [ $this, 'get_ads' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $adv,
					'callback'            => [ $this, 'create_ad' ],
					'args'                => [
						'title'         => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
						'type'          => [ 'type' => 'string', 'default' => 'image', 'sanitize_callback' => 'sanitize_key' ],
						'image_id'      => [ 'type' => 'integer', 'default' => 0 ],
						'alt'           => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
						'html'          => [ 'type' => 'string', 'default' => '' ],
						'target_url'    => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'esc_url_raw' ],
						'size'          => [ 'type' => 'string', 'default' => '300x250', 'sanitize_callback' => 'sanitize_text_field' ],
						'campaign_id'   => [ 'type' => 'integer', 'required' => true ],
						'start_date'    => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
						'end_date'      => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
						'attest_policy' => [ 'type' => 'boolean', 'default' => false ],
					],
				],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/me/ads/(?P<id>\d+)',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => $adv,
				'callback'            => [ $this, 'update_ad' ],
				'args'                => [ 'id' => [ 'type' => 'integer' ] ],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/me/request-access',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => 'is_user_logged_in',
				'callback'            => [ $this, 'request_access' ],
			]
		);

		// Public self-serve registration (nonce-verified, rate-limited, and email-verified inside handler).
		register_rest_route(
			GOVADS_REST_NS,
			'/register',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'register_advertiser' ],
				'args'                => [
					'email'         => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_email' ],
					'name'          => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
					'company'       => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
					'password'      => [ 'type' => 'string', 'required' => true ],
					'website'       => [ 'type' => 'string', 'default' => '' ],
					'captcha'       => [ 'type' => 'string', 'default' => '' ],
					'accept_terms'  => [ 'type' => 'boolean', 'default' => false ],
					'attest_policy' => [ 'type' => 'boolean', 'default' => false ],
				],
			]
		);

		// Admin-only portal endpoints.
		$admin = static fn() => current_user_can( 'edit_others_posts' );

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/overview',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $admin,
				'callback'            => [ $this, 'admin_overview' ],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/advertisers',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $admin,
				'callback'            => [ $this, 'admin_advertisers' ],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/admin/pending',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $admin,
				'callback'            => [ $this, 'admin_pending_ads' ],
			]
		);
	}

	// Permission check.

	public function advertiser_permission(): bool {
		return current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' );
	}

	// Campaigns.

	public function get_campaigns(): \WP_REST_Response {
		$uid      = get_current_user_id();
		$is_admin = current_user_can( 'edit_others_posts' );

		$rows = get_posts(
			[
				'post_type'      => 'govads_campaign',
				'post_status'    => 'any',
				'author'         => $is_admin ? 0 : $uid,
				'posts_per_page' => 100,
				'no_found_rows'  => true,
			]
		);

		$has_delivery = class_exists( 'GovAds\Delivery' );
		$result       = [];
		foreach ( $rows as $c ) {
			$item = [
				'id'         => $c->ID,
				'title'      => $c->post_title,
				'start_date' => (string) get_post_meta( $c->ID, 'govads_campaign_start_date', true ),
				'end_date'   => (string) get_post_meta( $c->ID, 'govads_campaign_end_date', true ),
				'status'     => (string) ( get_post_meta( $c->ID, 'govads_campaign_status', true ) ?: 'draft' ),
				'created'    => $c->post_date,
			];
			if ( $has_delivery ) {
				$item['summary'] = Delivery::campaign_summary( $c->ID );
			}
			$result[] = $item;
		}
		return new \WP_REST_Response( $result, 200 );
	}

	public function create_campaign( \WP_REST_Request $req ): \WP_REST_Response {
		$title = trim( (string) $req->get_param( 'title' ) );
		if ( '' === $title ) {
			return new \WP_REST_Response(
				[
					'error'   => 'missing_title',
					'message' => __( 'Please enter a campaign name.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$start = trim( (string) $req->get_param( 'start_date' ) );
		$end   = trim( (string) $req->get_param( 'end_date' ) );
		$date_err = $this->validate_campaign_dates( $start, $end );
		if ( null !== $date_err ) {
			return $date_err;
		}

		$uid = get_current_user_id();
		$id  = wp_insert_post(
			[
				'post_title'  => $title,
				'post_type'   => 'govads_campaign',
				'post_status' => 'publish',
				'post_author' => $uid,
			]
		);

		if ( is_wp_error( $id ) ) {
			return new \WP_REST_Response( [ 'error' => 'create_failed' ], 500 );
		}

		update_post_meta( $id, 'govads_campaign_start_date', $start );
		update_post_meta( $id, 'govads_campaign_end_date', $end );
		update_post_meta( $id, 'govads_campaign_status', 'draft' );
		update_post_meta( $id, 'govads_campaign_advertiser_id', $uid );

		return new \WP_REST_Response(
			[
				'id'         => $id,
				'title'      => $title,
				'start_date' => $start,
				'end_date'   => $end,
				'status'     => 'draft',
			],
			201
		);
	}

	public function update_campaign( \WP_REST_Request $req ): \WP_REST_Response {
		$campaign_id = (int) $req->get_param( 'id' );
		$uid         = get_current_user_id();

		if ( ! Access::user_can_manage_campaign( $uid, $campaign_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$action = sanitize_key( (string) $req->get_param( 'action' ) );
		$status = (string) ( get_post_meta( $campaign_id, 'govads_campaign_status', true ) ?: 'draft' );

		if ( 'pause' === $action ) {
			if ( 'active' !== $status ) {
				return new \WP_REST_Response(
					[
						'error'   => 'not_active',
						'message' => __( 'Only active campaigns can be paused.', 'govdata-ad-services' ),
					],
					400
				);
			}
			update_post_meta( $campaign_id, 'govads_campaign_status', 'paused' );
			Renderer::instance()->flush_pools();
			return new \WP_REST_Response( [ 'ok' => true, 'status' => 'paused' ], 200 );
		}

		if ( 'resume' === $action ) {
			$paid_at = (string) get_post_meta( $campaign_id, 'govads_campaign_paid_at', true );
			if ( '' === $paid_at ) {
				return new \WP_REST_Response(
					[
						'error'   => 'not_paid',
						'message' => __( 'This campaign has not been paid for yet.', 'govdata-ad-services' ),
					],
					400
				);
			}
			if ( 'paused' !== $status ) {
				return new \WP_REST_Response(
					[
						'error'   => 'not_paused',
						'message' => __( 'Only paused campaigns can be resumed.', 'govdata-ad-services' ),
					],
					400
				);
			}
			update_post_meta( $campaign_id, 'govads_campaign_status', 'active' );
			Renderer::instance()->flush_pools();
			return new \WP_REST_Response( [ 'ok' => true, 'status' => 'active' ], 200 );
		}

		if ( 'targets' === $action ) {
			if ( in_array( $status, [ 'cancelled', 'ended' ], true ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'campaign_closed',
						'message' => __( 'Targeting cannot be changed on a cancelled or ended campaign.', 'govdata-ad-services' ),
					],
					400
				);
			}

			$raw_targets = $req->get_param( 'targets' );
			if ( ! is_array( $raw_targets ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'invalid_targets',
						'message' => __( 'Targets must be an object of dimensions and values.', 'govdata-ad-services' ),
					],
					400
				);
			}

			$normalized = class_exists( __NAMESPACE__ . '\\Context' )
				? Context::normalize( $raw_targets )
				: [];

			update_post_meta( $campaign_id, 'govads_campaign_targets', $normalized );
			Renderer::instance()->flush_pools();

			$full_targets = array_merge(
				[
					'province' => [],
					'riding'   => [],
					'org'      => [],
					'topic'    => [],
				],
				$normalized
			);

			return new \WP_REST_Response(
				[
					'ok'      => true,
					'targets' => $full_targets,
				],
				200
			);
		}

		if ( 'update' === $action ) {
			$post          = get_post( $campaign_id );
			$current_start = (string) get_post_meta( $campaign_id, 'govads_campaign_start_date', true );
			$current_end   = (string) get_post_meta( $campaign_id, 'govads_campaign_end_date', true );

			$title_param = $req->get_param( 'title' );
			$start_param = $req->get_param( 'start_date' );
			$end_param   = $req->get_param( 'end_date' );

			$new_start = null !== $start_param ? trim( (string) $start_param ) : $current_start;
			$new_end   = null !== $end_param ? trim( (string) $end_param ) : $current_end;

			$dates_changed = ( $new_start !== $current_start ) || ( $new_end !== $current_end );
			if ( $dates_changed ) {
				if ( 'draft' !== $status ) {
					return new \WP_REST_Response(
						[
							'error'   => 'dates_locked',
							'message' => __( 'Campaign dates can only be changed while the campaign is a draft.', 'govdata-ad-services' ),
						],
						400
					);
				}
				$date_err = $this->validate_campaign_dates( $new_start, $new_end );
				if ( null !== $date_err ) {
					return $date_err;
				}
			}

			$new_title = $post ? $post->post_title : '';
			if ( null !== $title_param ) {
				$clean_title = trim( (string) $title_param );
				if ( '' === $clean_title ) {
					return new \WP_REST_Response(
						[
							'error'   => 'missing_title',
							'message' => __( 'Please enter a campaign name.', 'govdata-ad-services' ),
						],
						400
					);
				}
				$new_title = $clean_title;
				wp_update_post(
					[
						'ID'         => $campaign_id,
						'post_title' => $new_title,
					]
				);
			}

			if ( $dates_changed ) {
				update_post_meta( $campaign_id, 'govads_campaign_start_date', $new_start );
				update_post_meta( $campaign_id, 'govads_campaign_end_date', $new_end );
			}

			return new \WP_REST_Response(
				[
					'ok'         => true,
					'id'         => $campaign_id,
					'title'      => $new_title,
					'start_date' => $new_start,
					'end_date'   => $new_end,
					'status'     => $status,
				],
				200
			);
		}

		return new \WP_REST_Response(
			[
				'error'   => 'invalid_action',
				'message' => __( 'Unknown campaign action.', 'govdata-ad-services' ),
			],
			400
		);
	}

	// Ads.

	public function get_ads(): \WP_REST_Response {
		$uid      = get_current_user_id();
		$is_admin = current_user_can( 'edit_others_posts' );

		$rows = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'any',
				'author'         => $is_admin ? 0 : $uid,
				'posts_per_page' => 100,
				'no_found_rows'  => true,
				'orderby'        => 'date',
				'order'          => 'DESC',
			]
		);

		$result = [];
		foreach ( $rows as $ad ) {
			$image_id  = (int) get_post_meta( $ad->ID, 'govads_ad_image_id', true );
			$image_url = $image_id > 0
				? (string) wp_get_attachment_url( $image_id )
				: (string) get_post_meta( $ad->ID, 'govads_ad_image_url', true );

			$result[] = [
				'id'            => $ad->ID,
				'title'         => $ad->post_title,
				'type'          => (string) ( get_post_meta( $ad->ID, 'govads_ad_type', true ) ?: 'image' ),
				'size'          => (string) ( get_post_meta( $ad->ID, 'govads_ad_size', true ) ?: '300x250' ),
				'status'        => (string) ( get_post_meta( $ad->ID, 'govads_ad_status', true ) ?: 'pending' ),
				'image_id'      => $image_id,
				'image_url'     => $image_url,
				'alt'           => (string) get_post_meta( $ad->ID, 'govads_ad_alt', true ),
				'target_url'    => (string) get_post_meta( $ad->ID, 'govads_ad_target_url', true ),
				'campaign_id'   => (int) get_post_meta( $ad->ID, 'govads_ad_campaign_id', true ),
				'start_date'    => (string) get_post_meta( $ad->ID, 'govads_ad_start_date', true ),
				'end_date'      => (string) get_post_meta( $ad->ID, 'govads_ad_end_date', true ),
				'attested'      => '' !== (string) get_post_meta( $ad->ID, 'govads_ad_attested_at', true ),
				'reject_reason' => (string) get_post_meta( $ad->ID, 'govads_ad_reject_reason', true ),
				'created'       => $ad->post_date,
				'mine'          => (int) $ad->post_author === $uid,
			];
		}
		return new \WP_REST_Response( $result, 200 );
	}

	public function create_ad( \WP_REST_Request $req ): \WP_REST_Response {
		$type = sanitize_key( (string) $req->get_param( 'type' ) );
		if ( 'html5' === $type && ! Policy::html5_enabled() ) {
			return new \WP_REST_Response(
				[
					'error'   => 'html5_disabled',
					'message' => __( 'HTML5 ads are not accepted right now. Please upload an image ad.', 'govdata-ad-services' ),
				],
				400
			);
		}
		$allowed_types = Policy::html5_enabled() ? [ 'image', 'html5' ] : [ 'image' ];
		if ( ! in_array( $type, $allowed_types, true ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'invalid_type',
					'message' => __( 'Unsupported ad type. Please choose an image ad.', 'govdata-ad-services' ),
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

		$uid         = get_current_user_id();
		$campaign_id = (int) $req->get_param( 'campaign_id' );
		if ( ! Access::may_attach( Access::campaign_owner( $campaign_id ), $uid ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'campaign_forbidden',
					'message' => __( 'Please choose one of your own campaigns for this ad.', 'govdata-ad-services' ),
				],
				403
			);
		}

		$size = (string) $req->get_param( 'size' );
		if ( ! array_key_exists( $size, Renderer::SIZES ) ) {
			$size = '300x250';
		}

		$image_id  = 0;
		$image_url = '';
		if ( 'image' === $type ) {
			$req_image_id = (int) $req->get_param( 'image_id' );
			$valid_img    = Media::validate_ad_image( $req_image_id, $uid, $size );
			if ( null === $valid_img ) {
				return new \WP_REST_Response(
					[
						'error'   => 'image_invalid',
						'message' => __( 'Please upload an image that matches the selected ad size.', 'govdata-ad-services' ),
					],
					400
				);
			}
			$image_id  = $valid_img['id'];
			$image_url = $valid_img['url'];
		}

		$alt = $this->clean_alt( (string) $req->get_param( 'alt' ) );

		$id = wp_insert_post(
			[
				'post_title'  => $req->get_param( 'title' ),
				'post_type'   => 'govads_ad',
				'post_status' => 'pending',
				'post_author' => $uid,
			]
		);

		if ( is_wp_error( $id ) ) {
			return new \WP_REST_Response( [ 'error' => 'create_failed' ], 500 );
		}

		update_post_meta( $id, 'govads_ad_type', $type );
		update_post_meta( $id, 'govads_ad_image_id', $image_id );
		update_post_meta( $id, 'govads_ad_image_url', $image_url );
		update_post_meta( $id, 'govads_ad_alt', $alt );
		if ( Policy::html5_enabled() ) {
			update_post_meta( $id, 'govads_ad_html', wp_kses_post( (string) $req->get_param( 'html' ) ) );
		}
		update_post_meta( $id, 'govads_ad_target_url', $req->get_param( 'target_url' ) );
		update_post_meta( $id, 'govads_ad_size', $size );
		update_post_meta( $id, 'govads_ad_campaign_id', $campaign_id );
		update_post_meta( $id, 'govads_ad_start_date', $req->get_param( 'start_date' ) );
		update_post_meta( $id, 'govads_ad_end_date', $req->get_param( 'end_date' ) );
		update_post_meta( $id, 'govads_ad_status', 'pending' );
		update_post_meta( $id, 'govads_advertiser_id', $uid );
		update_post_meta( $id, 'govads_ad_weight', 10 );
		update_post_meta( $id, 'govads_ad_attested_at', current_time( 'mysql', true ) );
		update_post_meta( $id, 'govads_ad_attested_by', $uid );

		$this->notify_moderators( $id );

		return new \WP_REST_Response(
			[
				'id'        => $id,
				'title'     => $req->get_param( 'title' ),
				'size'      => $size,
				'image_id'  => $image_id,
				'image_url' => $image_url,
				'status'    => 'pending',
			],
			201
		);
	}

	public function update_ad( \WP_REST_Request $req ): \WP_REST_Response {
		$ad_id = (int) $req->get_param( 'id' );
		$uid   = get_current_user_id();

		if ( ! Access::user_can_manage_ad( $uid, $ad_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$ad       = get_post( $ad_id );
		$ad_owner = (int) $ad->post_author;
		$action   = sanitize_key( (string) ( $req->get_param( 'action' ) ?? '' ) );
		$status   = (string) get_post_meta( $ad_id, 'govads_ad_status', true );

		if ( 'delete' === $action ) {
			wp_trash_post( $ad_id );
			Renderer::instance()->flush_pools();
			return new \WP_REST_Response( [ 'ok' => true ], 200 );
		}

		// Pause/resume is a strict two-state toggle for approved ads only.
		if ( 'pause' === $action ) {
			if ( 'approved' !== $status ) {
				return new \WP_REST_Response( [ 'error' => 'not_running' ], 400 );
			}
			update_post_meta( $ad_id, 'govads_ad_status', 'paused' );
			wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'draft' ] );
			Renderer::instance()->flush_pools();
			return new \WP_REST_Response( [ 'ok' => true, 'status' => 'paused' ], 200 );
		}

		if ( 'resume' === $action ) {
			if ( 'paused' !== $status ) {
				return new \WP_REST_Response( [ 'error' => 'not_paused' ], 400 );
			}
			update_post_meta( $ad_id, 'govads_ad_status', 'approved' );
			wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'publish' ] );
			Renderer::instance()->flush_pools();
			return new \WP_REST_Response( [ 'ok' => true, 'status' => 'approved' ], 200 );
		}

		// Validate all inputs before writing anything. A missing campaign_id keeps the ad's current campaign.
		$campaign_id = null !== $req->get_param( 'campaign_id' )
			? (int) $req->get_param( 'campaign_id' )
			: (int) get_post_meta( $ad_id, 'govads_ad_campaign_id', true );
		if ( ! Access::may_attach( Access::campaign_owner( $campaign_id ), $ad_owner ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'campaign_forbidden',
					'message' => __( 'This ad must belong to a campaign owned by the ad author.', 'govdata-ad-services' ),
				],
				403
			);
		}

		$type = $req->get_param( 'type' );
		$html = $req->get_param( 'html' );

		if ( ! Policy::html5_enabled() ) {
			if ( null !== $type && 'html5' === sanitize_key( (string) $type ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'html5_disabled',
						'message' => __( 'HTML5 ads are not accepted right now. Please upload an image ad.', 'govdata-ad-services' ),
					],
					400
				);
			}
			if ( null !== $html && '' !== trim( (string) $html ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'html5_disabled',
						'message' => __( 'HTML5 ads are not accepted right now. Please upload an image ad.', 'govdata-ad-services' ),
					],
					400
				);
			}
		}

		$allowed_types = Policy::html5_enabled() ? [ 'image', 'html5' ] : [ 'image' ];
		if ( null !== $type && '' !== (string) $type ) {
			$clean_type = sanitize_key( (string) $type );
			if ( ! in_array( $clean_type, $allowed_types, true ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'invalid_type',
						'message' => __( 'Unsupported ad type. Please choose an image ad.', 'govdata-ad-services' ),
					],
					400
				);
			}
		} else {
			$clean_type = null;
		}

		$dirty_creative = false;
		$meta_updates   = [
			'govads_ad_campaign_id' => $campaign_id,
		];
		$new_title = null;

		$field_map = [
			'govads_ad_target_url' => [ 'target_url', 'esc_url_raw', true ],
			'govads_ad_start_date' => [ 'start_date', 'sanitize_text_field', false ],
			'govads_ad_end_date'   => [ 'end_date', 'sanitize_text_field', false ],
		];
		foreach ( $field_map as $meta_key => [ $param_key, $sanitizer, $is_creative ] ) {
			$val = $req->get_param( $param_key );
			if ( null === $val ) {
				continue;
			}
			$clean = $sanitizer( (string) $val );
			if ( $is_creative && $clean !== (string) get_post_meta( $ad_id, $meta_key, true ) ) {
				$dirty_creative = true;
			}
			$meta_updates[ $meta_key ] = $clean;
		}

		$alt = $req->get_param( 'alt' );
		if ( null !== $alt ) {
			$clean_alt = $this->clean_alt( (string) $alt );
			if ( $clean_alt !== (string) get_post_meta( $ad_id, 'govads_ad_alt', true ) ) {
				$dirty_creative = true;
			}
			$meta_updates['govads_ad_alt'] = $clean_alt;
		}

		$title = $req->get_param( 'title' );
		if ( $title ) {
			$clean_title = sanitize_text_field( (string) $title );
			if ( $clean_title !== $ad->post_title ) {
				$dirty_creative = true;
			}
			$new_title = $clean_title;
		}

		if ( Policy::html5_enabled() && null !== $html ) {
			$clean_html = wp_kses_post( (string) $html );
			if ( $clean_html !== (string) get_post_meta( $ad_id, 'govads_ad_html', true ) ) {
				$dirty_creative = true;
			}
			$meta_updates['govads_ad_html'] = $clean_html;
		}

		$current_type   = (string) ( get_post_meta( $ad_id, 'govads_ad_type', true ) ?: 'image' );
		$effective_type = $clean_type ?? $current_type;
		if ( null !== $clean_type && $clean_type !== $current_type ) {
			$dirty_creative                 = true;
			$meta_updates['govads_ad_type'] = $clean_type;
		}

		$current_size   = (string) ( get_post_meta( $ad_id, 'govads_ad_size', true ) ?: '300x250' );
		$effective_size = $current_size;
		$size           = $req->get_param( 'size' );
		if ( null !== $size && array_key_exists( (string) $size, Renderer::SIZES ) ) {
			$effective_size = (string) $size;
			if ( $effective_size !== $current_size ) {
				$dirty_creative                 = true;
				$meta_updates['govads_ad_size'] = $effective_size;
			}
		}

		if ( 'image' === $effective_type ) {
			$current_image_id   = (int) get_post_meta( $ad_id, 'govads_ad_image_id', true );
			$req_image_id       = $req->get_param( 'image_id' );
			$effective_image_id = null !== $req_image_id ? (int) $req_image_id : $current_image_id;

			$valid_img = Media::validate_ad_image( $effective_image_id, $ad_owner, $effective_size );
			if ( null === $valid_img ) {
				return new \WP_REST_Response(
					[
						'error'   => 'image_invalid',
						'message' => __( 'Please upload an image that matches the selected ad size.', 'govdata-ad-services' ),
					],
					400
				);
			}
			if ( $valid_img['id'] !== $current_image_id ) {
				$dirty_creative = true;
			}
			$meta_updates['govads_ad_image_id']  = $valid_img['id'];
			$meta_updates['govads_ad_image_url'] = $valid_img['url'];
		}

		// Require policy confirmation before writing any creative change.
		if ( $dirty_creative && ! (bool) $req->get_param( 'attest_policy' ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'attestation_required',
					'message' => __( 'Please confirm the ad follows the advertising policy: it is not a political or issue ad.', 'govdata-ad-services' ),
				],
				400
			);
		}

		// All checks passed; apply writes.
		foreach ( $meta_updates as $meta_key => $meta_val ) {
			update_post_meta( $ad_id, $meta_key, $meta_val );
		}
		if ( null !== $new_title ) {
			wp_update_post( [ 'ID' => $ad_id, 'post_title' => $new_title ] );
		}

		if ( $dirty_creative ) {
			if ( $uid === $ad_owner ) {
				update_post_meta( $ad_id, 'govads_ad_attested_at', current_time( 'mysql', true ) );
				update_post_meta( $ad_id, 'govads_ad_attested_by', $uid );
			} else {
				update_post_meta( $ad_id, 'govads_ad_staff_confirmed_at', current_time( 'mysql', true ) );
				update_post_meta( $ad_id, 'govads_ad_staff_confirmed_by', $uid );
			}

			// Changing the creative of an approved, paused, or rejected ad sends it back to review.
			if ( in_array( $status, [ 'approved', 'paused', 'rejected' ], true ) ) {
				$status = 'pending';
				update_post_meta( $ad_id, 'govads_ad_status', 'pending' );
				wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'pending' ] );
				Renderer::instance()->flush_pools();
			}

			$this->notify_moderators( $ad_id );
		}

		return new \WP_REST_Response( [ 'ok' => true, 'status' => $status ?: 'pending' ], 200 );
	}

	/**
	 * Notify moderators when an ad enters review. Rate-limited to one email per
	 * ad every 10 minutes.
	 */
	public function notify_moderators( int $ad_id ): void {
		$ad = get_post( $ad_id );
		if ( ! $ad || 'govads_ad' !== $ad->post_type ) {
			return;
		}

		$rl_key = 'govads_mod_mail_' . $ad_id;
		if ( get_transient( $rl_key ) ) {
			return;
		}
		set_transient( $rl_key, 1, 10 * MINUTE_IN_SECONDS );

		$recipients = (array) apply_filters( 'govads_moderator_emails', [ (string) get_option( 'admin_email' ) ] );
		$recipients = array_values( array_filter( array_map( 'sanitize_email', $recipients ), 'is_email' ) );
		if ( empty( $recipients ) ) {
			return;
		}

		$author         = get_user_by( 'id', (int) $ad->post_author );
		$advertiser     = $author ? $author->display_name : __( 'Unknown advertiser', 'govdata-ad-services' );
		$campaign_id    = (int) get_post_meta( $ad_id, 'govads_ad_campaign_id', true );
		$campaign_post  = $campaign_id ? get_post( $campaign_id ) : null;
		$campaign_title = ( $campaign_post && 'govads_campaign' === $campaign_post->post_type )
			? $campaign_post->post_title
			: __( 'None', 'govdata-ad-services' );

		$subject = sprintf(
			/* translators: %s: ad title */
			__( 'New ad to review: %s', 'govdata-ad-services' ),
			$ad->post_title
		);
		$message = sprintf(
			/* translators: 1: ad title 2: advertiser name 3: campaign title 4: review URL */
			__( "An ad is ready for review.\n\nAd: %1\$s\nAdvertiser: %2\$s\nCampaign: %3\$s\n\nReview queue: %4\$s", 'govdata-ad-services' ),
			$ad->post_title,
			$advertiser,
			$campaign_title,
			home_url( '/ad-services/#admin' )
		);

		wp_mail( $recipients, $subject, $message );
	}

	// Access request.

	public function request_access(): \WP_REST_Response {
		$uid  = get_current_user_id();
		$user = get_user_by( 'id', $uid );
		if ( ! $user ) {
			return new \WP_REST_Response( [ 'error' => 'not_logged_in' ], 401 );
		}

		$last = (string) get_user_meta( $uid, 'govads_access_requested', true );
		if ( '' !== $last ) {
			$last_ts = strtotime( $last );
			$now_ts  = (int) current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			if ( false !== $last_ts && ( $now_ts - $last_ts ) < DAY_IN_SECONDS ) {
				return new \WP_REST_Response( [ 'ok' => true ], 200 );
			}
		}

		update_user_meta( $uid, 'govads_access_requested', current_time( 'mysql' ) );

		wp_mail(
			(string) get_option( 'admin_email' ),
			/* translators: %s: user display name */
			sprintf( __( 'Advertiser Access Request: %s', 'govdata-ad-services' ), $user->display_name ),
			sprintf(
				/* translators: 1: user name 2: user email 3: admin URL */
				__( "%1\$s (%2\$s) requested advertiser access on GovData Ad Services.\n\nApprove: %3\$s\n\nTo approve, edit the user and assign the 'Advertiser' role.", 'govdata-ad-services' ),
				$user->display_name,
				$user->user_email,
				admin_url( 'user-edit.php?user_id=' . $uid )
			)
		);

		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	// Self-serve registration.

	public function register_advertiser( \WP_REST_Request $req ): \WP_REST_Response {
		$start = microtime( true );

		// Rate-limit: max 5 registration attempts per IP per hour.
		$ip     = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$rl_key = 'govads_reg_' . md5( $ip );
		$hits   = (int) get_transient( $rl_key );
		if ( $hits >= 5 ) {
			return new \WP_REST_Response(
				[
					'error'   => 'rate_limited',
					'message' => __( 'Too many attempts. Please try again later.', 'govdata-ad-services' ),
				],
				429
			);
		}
		set_transient( $rl_key, $hits + 1, HOUR_IN_SECONDS );

		// Explicit nonce verification for public registration route.
		$nonce = (string) $req->get_header( 'X-WP-Nonce' );
		if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'bad_nonce',
					'message' => __( 'Please reload the page and try again.', 'govdata-ad-services' ),
				],
				403
			);
		}

		if ( ! get_option( 'users_can_register' ) && ! (bool) apply_filters( 'govads_allow_self_register', true ) ) {
			return new \WP_REST_Response( [ 'error' => 'registration_closed' ], 403 );
		}

		$generic_ok = new \WP_REST_Response(
			[
				'ok'      => true,
				'message' => __( 'Check your email. We sent a link to confirm your address. The link works for 48 hours.', 'govdata-ad-services' ),
			],
			202
		);

		$respond_202 = static function () use ( $start, $generic_ok ): \WP_REST_Response {
			$floor = (float) apply_filters( 'govads_register_min_seconds', 1.5 );
			$wait  = Access::delay_needed( $start, microtime( true ), $floor );
			if ( $wait > 0 ) {
				usleep( $wait );
			}
			return $generic_ok;
		};

		// Honeypot: silently accept without creating an account.
		if ( '' !== trim( (string) $req->get_param( 'website' ) ) ) {
			return $respond_202();
		}

		// reCAPTCHA v3 when configured on the site.
		if ( class_exists( '\PublicTech\Core\Captcha' ) && '' !== \PublicTech\Core\Captcha::site_key() ) {
			$captcha_token = trim( (string) $req->get_param( 'captcha' ) );
			if ( '' === $captcha_token || ! \PublicTech\Core\Captcha::verify( $captcha_token, 'advertiser_register' ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'captcha_failed',
						'message' => __( 'Security check failed. Please reload the page and try again.', 'govdata-ad-services' ),
					],
					400
				);
			}
		}

		if ( ! (bool) $req->get_param( 'accept_terms' ) || ! (bool) $req->get_param( 'attest_policy' ) ) {
			return new \WP_REST_Response(
				[
					'error'   => 'policy_required',
					'message' => __( 'Please accept the terms of use and confirm you will follow the advertising policy.', 'govdata-ad-services' ),
				],
				400
			);
		}

		$email    = sanitize_email( (string) $req->get_param( 'email' ) );
		$name     = sanitize_text_field( (string) $req->get_param( 'name' ) );
		$company  = sanitize_text_field( (string) $req->get_param( 'company' ) );
		$password = (string) $req->get_param( 'password' );

		if ( ! is_email( $email ) ) {
			return new \WP_REST_Response( [ 'error' => 'invalid_email', 'message' => __( 'Please enter a valid email address.', 'govdata-ad-services' ) ], 400 );
		}
		if ( strlen( $password ) < 10 ) {
			return new \WP_REST_Response( [ 'error' => 'weak_password', 'message' => __( 'Password must be at least 10 characters.', 'govdata-ad-services' ) ], 400 );
		}

		// Do not reveal whether the email already exists; match password-hashing cost.
		if ( email_exists( $email ) ) {
			wp_hash_password( $password );
			wp_mail(
				$email,
				__( 'GovData advertiser account request', 'govdata-ad-services' ),
				sprintf(
					/* translators: 1: sign-in URL 2: password reset URL */
					__( "Someone tried to create a GovData advertiser account using this email address.\n\nIf that was you, sign in with your existing account at:\n%1\$s\n\nIf you forgot your password, you can reset it at:\n%2\$s\n\nIf you did not make this request, you can ignore this email.", 'govdata-ad-services' ),
					home_url( '/ad-services/' ),
					wp_lostpassword_url()
				)
			);
			return $respond_202();
		}

		// Derive a unique username from the email local-part.
		$base     = sanitize_user( current( explode( '@', $email ) ), true );
		$username = $base ?: 'advertiser';
		$i        = 1;
		while ( username_exists( $username ) ) {
			$username = $base . $i;
			$i++;
		}

		$uid = wp_insert_user(
			[
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => $password,
				'display_name' => $name,
				'first_name'   => $name,
				'role'         => 'subscriber',
			]
		);

		if ( is_wp_error( $uid ) ) {
			return new \WP_REST_Response( [ 'error' => 'create_failed', 'message' => $uid->get_error_message() ], 500 );
		}

		if ( $company ) {
			update_user_meta( $uid, 'govads_company', $company );
		}
		update_user_meta( $uid, 'govads_registered_at', current_time( 'mysql' ) );

		$token   = wp_generate_password( 32, false );
		$hash    = hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
		$expires = time() + ( 48 * HOUR_IN_SECONDS );
		update_user_meta( $uid, 'govads_verify_hash', $hash );
		update_user_meta( $uid, 'govads_verify_expires', $expires );

		$verify_url = add_query_arg(
			'govads_verify',
			$uid . '.' . $token,
			home_url( '/advertiser-register/' )
		);

		wp_mail(
			$email,
			__( 'Confirm your GovData advertiser email', 'govdata-ad-services' ),
			sprintf(
				/* translators: 1: advertiser name 2: verification URL */
				__( "Hello %1\$s,\n\nPlease confirm your email address to activate your GovData advertiser account:\n%2\$s\n\nThis link works for 48 hours. If you did not create this account, you can ignore this email.", 'govdata-ad-services' ),
				$name,
				$verify_url
			)
		);

		return $respond_202();
	}

	/**
	 * Verify an emailed confirmation link (<uid>.<token>) and return the redirect URL.
	 * Never logs the user in.
	 */
	public function handle_verify_link( string $raw ): string {
		$fail_url = home_url( '/advertiser-register/?verify=failed' );
		$parts    = explode( '.', $raw, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || '' === $parts[1] ) {
			return $fail_url;
		}

		$uid   = (int) $parts[0];
		$token = $parts[1];
		$user  = get_user_by( 'id', $uid );
		if ( ! $user ) {
			return $fail_url;
		}

		$stored_hash = (string) get_user_meta( $uid, 'govads_verify_hash', true );
		$expires     = (int) get_user_meta( $uid, 'govads_verify_expires', true );
		if ( '' === $stored_hash || $expires < time() ) {
			return $fail_url;
		}

		$expected = hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
		if ( ! hash_equals( $stored_hash, $expected ) ) {
			return $fail_url;
		}

		delete_user_meta( $uid, 'govads_verify_hash' );
		delete_user_meta( $uid, 'govads_verify_expires' );

		$auto_approve = (bool) apply_filters( 'govads_auto_approve_advertisers', true );
		if ( $auto_approve ) {
			$user->add_role( 'govdata_advertiser' );
		} else {
			update_user_meta( $uid, 'govads_access_requested', current_time( 'mysql' ) );
		}

		$company = (string) get_user_meta( $uid, 'govads_company', true );
		wp_mail(
			(string) get_option( 'admin_email' ),
			/* translators: %s: advertiser name */
			sprintf( __( 'New advertiser registered: %s', 'govdata-ad-services' ), $user->display_name ),
			sprintf(
				/* translators: 1: name 2: email 3: company 4: profile URL */
				__( "%1\$s (%2\$s)%3\$s confirmed their email and registered as an advertiser.\n\nProfile: %4\$s", 'govdata-ad-services' ),
				$user->display_name,
				$user->user_email,
				$company ? ' from ' . $company : '',
				admin_url( 'user-edit.php?user_id=' . $uid )
			)
		);

		return home_url( '/ad-services/?verified=1' );
	}

	/**
	 * Delete up to 50 stale unverified advertiser sign-ups older than 7 days.
	 *
	 * @param int $now_ts Optional site-local Unix timestamp override for testing.
	 * @return int Number of deleted users.
	 */
	public function cleanup_unverified( int $now_ts = 0 ): int {
		$now    = $now_ts > 0 ? $now_ts : (int) current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - ( 7 * DAY_IN_SECONDS ) );

		$users = get_users(
			[
				'number'     => 50,
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_query' => [
					'relation' => 'AND',
					[
						'key'     => 'govads_verify_hash',
						'compare' => 'EXISTS',
					],
					[
						'key'     => 'govads_verify_hash',
						'value'   => '',
						'compare' => '!=',
					],
					[
						'key'     => 'govads_registered_at',
						'value'   => $cutoff,
						'compare' => '<',
						'type'    => 'DATETIME',
					],
				],
				// phpcs:enable
			]
		);

		if ( empty( $users ) ) {
			return 0;
		}

		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$allowed_roles = [ 'subscriber', 'customer', 'bbp_participant' ];
		$deleted       = 0;

		foreach ( $users as $user ) {
			$uid = (int) $user->ID;
			if ( user_can( $uid, 'edit_others_posts' ) || user_can( $uid, 'manage_options' ) ) {
				continue;
			}
			$roles = (array) $user->roles;
			if ( ! empty( array_diff( $roles, $allowed_roles ) ) ) {
				continue;
			}
			if ( (int) count_user_posts( $uid, [ 'post', 'govads_ad', 'govads_campaign' ], false ) > 0 ) {
				continue;
			}
			if ( function_exists( 'wc_get_orders' ) ) {
				$orders = wc_get_orders(
					[
						'customer_id' => $uid,
						'limit'       => 1,
						'return'      => 'ids',
					]
				);
				if ( ! empty( $orders ) ) {
					continue;
				}
			}
			if ( wp_delete_user( $uid ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	// Admin portal endpoints.

	public function admin_overview(): \WP_REST_Response {
		global $wpdb;
		$stats_table = DB::table( 'daily_stats' );
		$date_from   = gmdate( 'Y-m-d', strtotime( '-30 days' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$agg = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM(impressions) AS imp, SUM(clicks) AS clk FROM `{$stats_table}` WHERE stat_date >= %s",
				$date_from
			),
			ARRAY_A
		);
		// phpcs:enable

		$imp = (int) ( $agg['imp'] ?? 0 );
		$clk = (int) ( $agg['clk'] ?? 0 );

		$ad_counts = wp_count_posts( 'govads_ad' );
		$pending   = is_object( $ad_counts ) ? (int) ( $ad_counts->pending ?? 0 ) : 0;
		$approved  = is_object( $ad_counts ) ? (int) ( $ad_counts->publish ?? 0 ) : 0;

		$advertisers = count( get_users( [ 'role' => 'govdata_advertiser', 'fields' => 'ID' ] ) );
		$campaigns   = (int) ( wp_count_posts( 'govads_campaign' )->publish ?? 0 );

		return new \WP_REST_Response(
			[
				'impressions' => $imp,
				'clicks'      => $clk,
				'ctr'         => $imp ? round( $clk / $imp * 100, 2 ) : 0,
				'pending_ads' => $pending,
				'active_ads'  => $approved,
				'advertisers' => $advertisers,
				'campaigns'   => $campaigns,
			],
			200
		);
	}

	public function admin_advertisers(): \WP_REST_Response {
		global $wpdb;
		$users       = get_users( [ 'role' => 'govdata_advertiser', 'number' => 200 ] );
		$stats_table = DB::table( 'daily_stats' );
		$date_from   = gmdate( 'Y-m-d', strtotime( '-30 days' ) );

		$result = [];
		foreach ( $users as $u ) {
			$ad_ids = get_posts(
				[
					'post_type'      => 'govads_ad',
					'post_status'    => 'any',
					'author'         => $u->ID,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				]
			);

			$imp = 0;
			$clk = 0;
			if ( ! empty( $ad_ids ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $ad_ids ), '%d' ) );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
				$agg = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT SUM(impressions) AS imp, SUM(clicks) AS clk FROM `{$stats_table}` WHERE ad_id IN ({$placeholders}) AND stat_date >= %s",
						...array_merge( $ad_ids, [ $date_from ] )
					),
					ARRAY_A
				);
				// phpcs:enable
				$imp = (int) ( $agg['imp'] ?? 0 );
				$clk = (int) ( $agg['clk'] ?? 0 );
			}

			$result[] = [
				'id'          => $u->ID,
				'name'        => $u->display_name,
				'email'       => $u->user_email,
				'company'     => (string) get_user_meta( $u->ID, 'govads_company', true ),
				'ad_count'    => count( $ad_ids ),
				'impressions' => $imp,
				'clicks'      => $clk,
				'registered'  => (string) get_user_meta( $u->ID, 'govads_registered_at', true ),
			];
		}

		usort( $result, static fn( $a, $b ) => $b['impressions'] <=> $a['impressions'] );

		return new \WP_REST_Response( $result, 200 );
	}

	public function admin_pending_ads(): \WP_REST_Response {
		$rows = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => [ 'pending', 'draft' ],
				'posts_per_page' => 100,
				'no_found_rows'  => true,
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_query'     => [
					[ 'key' => 'govads_ad_status', 'value' => 'pending', 'compare' => '=' ],
				],
				// phpcs:enable
			]
		);

		$result = [];
		foreach ( $rows as $ad ) {
			$author         = get_user_by( 'id', (int) $ad->post_author );
			$size           = (string) ( get_post_meta( $ad->ID, 'govads_ad_size', true ) ?: '300x250' );
			$dims           = Renderer::SIZES[ $size ] ?? [ 300, 250 ];
			$campaign_id    = (int) get_post_meta( $ad->ID, 'govads_ad_campaign_id', true );
			$campaign_post  = $campaign_id ? get_post( $campaign_id ) : null;
			$campaign_title = ( $campaign_post && 'govads_campaign' === $campaign_post->post_type )
				? $campaign_post->post_title
				: '';
			$image_id  = (int) get_post_meta( $ad->ID, 'govads_ad_image_id', true );
			$image_url = $image_id > 0
				? (string) wp_get_attachment_url( $image_id )
				: (string) get_post_meta( $ad->ID, 'govads_ad_image_url', true );

			$result[] = [
				'id'               => $ad->ID,
				'title'            => $ad->post_title,
				'type'             => (string) ( get_post_meta( $ad->ID, 'govads_ad_type', true ) ?: 'image' ),
				'size'             => $size,
				'width'            => (int) $dims[0],
				'height'           => (int) $dims[1],
				'image_id'         => $image_id,
				'image_url'        => $image_url,
				'alt'              => (string) get_post_meta( $ad->ID, 'govads_ad_alt', true ),
				'target_url'       => (string) get_post_meta( $ad->ID, 'govads_ad_target_url', true ),
				'html'             => (string) get_post_meta( $ad->ID, 'govads_ad_html', true ),
				'campaign_id'      => $campaign_id,
				'campaign_title'   => $campaign_title,
				'start_date'       => (string) get_post_meta( $ad->ID, 'govads_ad_start_date', true ),
				'end_date'         => (string) get_post_meta( $ad->ID, 'govads_ad_end_date', true ),
				'advertiser'       => $author ? $author->display_name : '',
				'advertiser_email' => $author ? $author->user_email : '',
				'company'          => $author ? (string) get_user_meta( $author->ID, 'govads_company', true ) : '',
				'created'          => $ad->post_date,
				'attested_at'      => (string) get_post_meta( $ad->ID, 'govads_ad_attested_at', true ),
				'flags'            => Policy::ad_political_flags( $ad->ID ),
				'block'            => Policy::approval_block( $ad->ID, false ),
			];
		}

		return new \WP_REST_Response( $result, 200 );
	}

	// Helpers.

	private function clean_alt( string $raw ): string {
		$clean = sanitize_text_field( $raw );
		return function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, 150, 'UTF-8' ) : substr( $clean, 0, 150 );
	}

	private function is_valid_ymd( string $date ): bool {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		return false !== $dt && $dt->format( 'Y-m-d' ) === $date;
	}

	private function validate_campaign_dates( string $start, string $end ): ?\WP_REST_Response {
		$today = current_time( 'Y-m-d' );

		if ( '' !== $start ) {
			if ( ! $this->is_valid_ymd( $start ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'invalid_dates',
						'message' => __( 'Start date must be in YYYY-MM-DD format.', 'govdata-ad-services' ),
					],
					400
				);
			}
			if ( $start < $today ) {
				return new \WP_REST_Response(
					[
						'error'   => 'invalid_dates',
						'message' => __( 'Start date cannot be in the past.', 'govdata-ad-services' ),
					],
					400
				);
			}
		}

		if ( '' !== $end ) {
			if ( ! $this->is_valid_ymd( $end ) ) {
				return new \WP_REST_Response(
					[
						'error'   => 'invalid_dates',
						'message' => __( 'End date must be in YYYY-MM-DD format.', 'govdata-ad-services' ),
					],
					400
				);
			}
			if ( '' !== $start && $end < $start ) {
				return new \WP_REST_Response(
					[
						'error'   => 'invalid_dates',
						'message' => __( 'End date cannot be before start date.', 'govdata-ad-services' ),
					],
					400
				);
			}
			if ( '' === $start && $end < $today ) {
				return new \WP_REST_Response(
					[
						'error'   => 'invalid_dates',
						'message' => __( 'End date cannot be in the past.', 'govdata-ad-services' ),
					],
					400
				);
			}
		}

		return null;
	}
}
