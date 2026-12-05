<?php
/**
 * REST routes for the front-end advertiser portal (/ad-services page).
 *
 * All routes use nonce auth (X-WP-Nonce: wp_rest) so they work for
 * logged-in WP users without bearer tokens or API keys.
 *
 * Routes added here:
 *   GET  /govads/v1/me/campaigns       list user's campaigns
 *   POST /govads/v1/me/campaigns       create campaign
 *   GET  /govads/v1/me/ads             list user's ads + meta
 *   POST /govads/v1/me/ads             create ad (returns pending)
 *   POST /govads/v1/me/ads/{id}        update ad fields or pause/resume
 *   POST /govads/v1/me/request-access  notify admin + flag user meta
 *   POST /govads/v1/register           self-serve advertiser registration
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Frontend_REST {

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register' ] );
	}

	public function register(): void {
		$adv = [ $this, 'advertiser_permission' ];

		register_rest_route( GOVADS_REST_NS, '/me/campaigns', [
			[ 'methods' => \WP_REST_Server::READABLE,  'permission_callback' => $adv, 'callback' => [ $this, 'get_campaigns' ] ],
			[ 'methods' => \WP_REST_Server::CREATABLE, 'permission_callback' => $adv, 'callback' => [ $this, 'create_campaign' ],
			  'args' => [
				  'title'      => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
				  'start_date' => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
				  'end_date'   => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
			  ] ],
		] );

		register_rest_route( GOVADS_REST_NS, '/me/ads', [
			[ 'methods' => \WP_REST_Server::READABLE,  'permission_callback' => $adv, 'callback' => [ $this, 'get_ads' ] ],
			[ 'methods' => \WP_REST_Server::CREATABLE, 'permission_callback' => $adv, 'callback' => [ $this, 'create_ad' ],
			  'args' => [
				  'title'         => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
				  'type'          => [ 'type' => 'string', 'default' => 'image', 'sanitize_callback' => 'sanitize_key' ],
				  'image_url'     => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'esc_url_raw' ],
				  'alt'           => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
				  'html'          => [ 'type' => 'string', 'default' => '' ],
				  'target_url'    => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'esc_url_raw' ],
				  'size'          => [ 'type' => 'string', 'default' => '300x250', 'sanitize_callback' => 'sanitize_text_field' ],
				  'campaign_id'   => [ 'type' => 'integer', 'default' => 0 ],
				  'start_date'    => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
				  'end_date'      => [ 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ],
				  'attest_policy' => [ 'type' => 'boolean', 'default' => false ],
			  ] ],
		] );

		register_rest_route( GOVADS_REST_NS, '/me/ads/(?P<id>\d+)', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => $adv,
			'callback'            => [ $this, 'update_ad' ],
			'args'                => [ 'id' => [ 'type' => 'integer' ] ],
		] );

		register_rest_route( GOVADS_REST_NS, '/me/request-access', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => 'is_user_logged_in',
			'callback'            => [ $this, 'request_access' ],
		] );

		// Public self-serve registration (nonce-verified, rate-limited, and email-verified inside handler).
		register_rest_route( GOVADS_REST_NS, '/register', [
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
		] );

		// ── Admin-only portal endpoints ───────────────────────────────────────
		$admin = static fn() => current_user_can( 'edit_others_posts' );

		register_rest_route( GOVADS_REST_NS, '/admin/overview', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => [ $this, 'admin_overview' ],
		] );

		register_rest_route( GOVADS_REST_NS, '/admin/advertisers', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => [ $this, 'admin_advertisers' ],
		] );

		register_rest_route( GOVADS_REST_NS, '/admin/pending', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => [ $this, 'admin_pending_ads' ],
		] );
	}

	// ── Permission ────────────────────────────────────────────────────────────

	public function advertiser_permission(): bool {
		return current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' );
	}

	// ── Campaigns ─────────────────────────────────────────────────────────────

	public function get_campaigns(): \WP_REST_Response {
		$uid      = get_current_user_id();
		$is_admin = current_user_can( 'edit_others_posts' );

		$rows = get_posts( [
			'post_type'      => 'govads_campaign',
			'post_status'    => 'any',
			'author'         => $is_admin ? 0 : $uid,
			'posts_per_page' => 100,
			'no_found_rows'  => true,
		] );

		$result = [];
		foreach ( $rows as $c ) {
			$result[] = [
				'id'         => $c->ID,
				'title'      => $c->post_title,
				'start_date' => (string) get_post_meta( $c->ID, 'govads_campaign_start_date', true ),
				'end_date'   => (string) get_post_meta( $c->ID, 'govads_campaign_end_date', true ),
				'status'     => (string) ( get_post_meta( $c->ID, 'govads_campaign_status', true ) ?: 'active' ),
				'created'    => $c->post_date,
			];
		}
		return new \WP_REST_Response( $result, 200 );
	}

	public function create_campaign( \WP_REST_Request $req ): \WP_REST_Response {
		$id = wp_insert_post( [
			'post_title'  => $req->get_param( 'title' ),
			'post_type'   => 'govads_campaign',
			'post_status' => 'publish',
			'post_author' => get_current_user_id(),
		] );

		if ( is_wp_error( $id ) ) {
			return new \WP_REST_Response( [ 'error' => 'create_failed' ], 500 );
		}

		update_post_meta( $id, 'govads_campaign_start_date',    $req->get_param( 'start_date' ) );
		update_post_meta( $id, 'govads_campaign_end_date',      $req->get_param( 'end_date' ) );
		update_post_meta( $id, 'govads_campaign_status',        'active' );
		update_post_meta( $id, 'govads_campaign_advertiser_id', get_current_user_id() );

		return new \WP_REST_Response( [
			'id'     => $id,
			'title'  => $req->get_param( 'title' ),
			'status' => 'active',
		], 201 );
	}

	// ── Ads ───────────────────────────────────────────────────────────────────

	public function get_ads(): \WP_REST_Response {
		$uid      = get_current_user_id();
		$is_admin = current_user_can( 'edit_others_posts' );

		$rows = get_posts( [
			'post_type'      => 'govads_ad',
			'post_status'    => 'any',
			'author'         => $is_admin ? 0 : $uid,
			'posts_per_page' => 100,
			'no_found_rows'  => true,
			'orderby'        => 'date',
			'order'          => 'DESC',
		] );

		$result = [];
		foreach ( $rows as $ad ) {
			$result[] = [
				'id'          => $ad->ID,
				'title'       => $ad->post_title,
				'type'        => (string) ( get_post_meta( $ad->ID, 'govads_ad_type',      true ) ?: 'image' ),
				'size'        => (string) ( get_post_meta( $ad->ID, 'govads_ad_size',      true ) ?: '300x250' ),
				'status'      => (string) ( get_post_meta( $ad->ID, 'govads_ad_status',    true ) ?: 'pending' ),
				'image_url'   => (string) get_post_meta( $ad->ID, 'govads_ad_image_url',   true ),
				'alt'         => (string) get_post_meta( $ad->ID, 'govads_ad_alt',         true ),
				'target_url'  => (string) get_post_meta( $ad->ID, 'govads_ad_target_url',  true ),
				'campaign_id' => (int)    get_post_meta( $ad->ID, 'govads_ad_campaign_id', true ),
				'start_date'  => (string) get_post_meta( $ad->ID, 'govads_ad_start_date',  true ),
				'end_date'    => (string) get_post_meta( $ad->ID, 'govads_ad_end_date',    true ),
				'attested'    => '' !== (string) get_post_meta( $ad->ID, 'govads_ad_attested_at', true ),
				'created'     => $ad->post_date,
				'mine'        => (int) $ad->post_author === $uid,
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

		$size = (string) $req->get_param( 'size' );
		if ( ! array_key_exists( $size, Renderer::SIZES ) ) {
			$size = '300x250';
		}

		$alt = $this->clean_alt( (string) $req->get_param( 'alt' ) );
		$uid = get_current_user_id();

		$id = wp_insert_post( [
			'post_title'  => $req->get_param( 'title' ),
			'post_type'   => 'govads_ad',
			'post_status' => 'pending',
			'post_author' => $uid,
		] );

		if ( is_wp_error( $id ) ) {
			return new \WP_REST_Response( [ 'error' => 'create_failed' ], 500 );
		}

		update_post_meta( $id, 'govads_ad_type',        $type );
		update_post_meta( $id, 'govads_ad_image_url',   $req->get_param( 'image_url' ) );
		update_post_meta( $id, 'govads_ad_alt',         $alt );
		if ( Policy::html5_enabled() ) {
			update_post_meta( $id, 'govads_ad_html', wp_kses_post( (string) $req->get_param( 'html' ) ) );
		}
		update_post_meta( $id, 'govads_ad_target_url',  $req->get_param( 'target_url' ) );
		update_post_meta( $id, 'govads_ad_size',        $size );
		update_post_meta( $id, 'govads_ad_campaign_id', (int) $req->get_param( 'campaign_id' ) );
		update_post_meta( $id, 'govads_ad_start_date',  $req->get_param( 'start_date' ) );
		update_post_meta( $id, 'govads_ad_end_date',    $req->get_param( 'end_date' ) );
		update_post_meta( $id, 'govads_ad_status',      'pending' );
		update_post_meta( $id, 'govads_advertiser_id',  $uid );
		update_post_meta( $id, 'govads_ad_weight',      10 );
		update_post_meta( $id, 'govads_ad_attested_at', current_time( 'mysql', true ) );
		update_post_meta( $id, 'govads_ad_attested_by', $uid );

		return new \WP_REST_Response( [
			'id'     => $id,
			'title'  => $req->get_param( 'title' ),
			'size'   => $size,
			'status' => 'pending',
		], 201 );
	}

	public function update_ad( \WP_REST_Request $req ): \WP_REST_Response {
		$ad_id = (int) $req->get_param( 'id' );
		$uid   = get_current_user_id();
		$ad    = get_post( $ad_id );

		if ( ! $ad || 'govads_ad' !== $ad->post_type ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}
		if ( ! current_user_can( 'edit_others_posts' ) && (int) $ad->post_author !== $uid ) {
			return new \WP_REST_Response( [ 'error' => 'forbidden' ], 403 );
		}

		$action = sanitize_key( (string) ( $req->get_param( 'action' ) ?? '' ) );
		$status = (string) get_post_meta( $ad_id, 'govads_ad_status', true );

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

		// Validate all inputs before writing anything.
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
		$meta_updates   = [];
		$new_title      = null;

		$field_map = [
			'govads_ad_image_url'  => [ 'image_url',  'esc_url_raw',         true ],
			'govads_ad_target_url' => [ 'target_url', 'esc_url_raw',         true ],
			'govads_ad_start_date' => [ 'start_date', 'sanitize_text_field', false ],
			'govads_ad_end_date'   => [ 'end_date',   'sanitize_text_field', false ],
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

		if ( null !== $clean_type && $clean_type !== (string) get_post_meta( $ad_id, 'govads_ad_type', true ) ) {
			$dirty_creative                 = true;
			$meta_updates['govads_ad_type'] = $clean_type;
		}

		$size = $req->get_param( 'size' );
		if ( null !== $size && array_key_exists( (string) $size, Renderer::SIZES )
			&& (string) $size !== (string) get_post_meta( $ad_id, 'govads_ad_size', true ) ) {
			$dirty_creative                 = true;
			$meta_updates['govads_ad_size'] = (string) $size;
		}

		$campaign_id = $req->get_param( 'campaign_id' );
		if ( null !== $campaign_id ) {
			$meta_updates['govads_ad_campaign_id'] = (int) $campaign_id;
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
			update_post_meta( $ad_id, 'govads_ad_attested_at', current_time( 'mysql', true ) );
			update_post_meta( $ad_id, 'govads_ad_attested_by', $uid );

			// Changing the creative of a live ad sends it back through review.
			if ( in_array( $status, [ 'approved', 'paused' ], true ) ) {
				$status = 'pending';
				update_post_meta( $ad_id, 'govads_ad_status', 'pending' );
				wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'pending' ] );
				Renderer::instance()->flush_pools();
			}
		}

		return new \WP_REST_Response( [ 'ok' => true, 'status' => $status ?: 'pending' ], 200 );
	}

	// ── Access request ────────────────────────────────────────────────────────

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

	// ── Self-serve registration ───────────────────────────────────────────────

	public function register_advertiser( \WP_REST_Request $req ): \WP_REST_Response {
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

		// Honeypot: silently accept without creating an account.
		if ( '' !== trim( (string) $req->get_param( 'website' ) ) ) {
			return $generic_ok;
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

		// Do not reveal whether the email already exists.
		if ( email_exists( $email ) ) {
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
			return $generic_ok;
		}

		// Derive a unique username from the email local-part.
		$base     = sanitize_user( current( explode( '@', $email ) ), true );
		$username = $base ?: 'advertiser';
		$i        = 1;
		while ( username_exists( $username ) ) {
			$username = $base . $i;
			$i++;
		}

		$uid = wp_insert_user( [
			'user_login'   => $username,
			'user_email'   => $email,
			'user_pass'    => $password,
			'display_name' => $name,
			'first_name'   => $name,
			'role'         => 'subscriber',
		] );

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

		return $generic_ok;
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

	// ── Admin portal endpoints ────────────────────────────────────────────────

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

		$ad_counts   = wp_count_posts( 'govads_ad' );
		$pending     = is_object( $ad_counts ) ? (int) ( $ad_counts->pending ?? 0 ) : 0;
		$approved    = is_object( $ad_counts ) ? (int) ( $ad_counts->publish ?? 0 ) : 0;

		$advertisers = count( get_users( [ 'role' => 'govdata_advertiser', 'fields' => 'ID' ] ) );
		$campaigns   = (int) ( wp_count_posts( 'govads_campaign' )->publish ?? 0 );

		return new \WP_REST_Response( [
			'impressions'   => $imp,
			'clicks'        => $clk,
			'ctr'           => $imp ? round( $clk / $imp * 100, 2 ) : 0,
			'pending_ads'   => $pending,
			'active_ads'    => $approved,
			'advertisers'   => $advertisers,
			'campaigns'     => $campaigns,
		], 200 );
	}

	public function admin_advertisers(): \WP_REST_Response {
		global $wpdb;
		$users       = get_users( [ 'role' => 'govdata_advertiser', 'number' => 200 ] );
		$stats_table = DB::table( 'daily_stats' );
		$date_from   = gmdate( 'Y-m-d', strtotime( '-30 days' ) );

		$result = [];
		foreach ( $users as $u ) {
			$ad_ids = get_posts( [
				'post_type'      => 'govads_ad',
				'post_status'    => 'any',
				'author'         => $u->ID,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			] );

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

		// Sort by impressions desc.
		usort( $result, static fn( $a, $b ) => $b['impressions'] <=> $a['impressions'] );

		return new \WP_REST_Response( $result, 200 );
	}

	public function admin_pending_ads(): \WP_REST_Response {
		$rows = get_posts( [
			'post_type'      => 'govads_ad',
			'post_status'    => [ 'pending', 'draft' ],
			'posts_per_page' => 100,
			'no_found_rows'  => true,
			// phpcs:disable WordPress.DB.SlowDBQuery
			'meta_query'     => [
				[ 'key' => 'govads_ad_status', 'value' => 'pending', 'compare' => '=' ],
			],
			// phpcs:enable
		] );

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

			$result[] = [
				'id'               => $ad->ID,
				'title'            => $ad->post_title,
				'type'             => (string) ( get_post_meta( $ad->ID, 'govads_ad_type', true ) ?: 'image' ),
				'size'             => $size,
				'width'            => (int) $dims[0],
				'height'           => (int) $dims[1],
				'image_url'        => (string) get_post_meta( $ad->ID, 'govads_ad_image_url', true ),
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

	// ── Helpers ───────────────────────────────────────────────────────────────

	private function clean_alt( string $raw ): string {
		$clean = sanitize_text_field( $raw );
		return function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, 150, 'UTF-8' ) : substr( $clean, 0, 150 );
	}
}
