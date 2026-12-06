<?php
/**
 * WordPress admin menus and page handlers for GovData Ad Services.
 *
 * Menu structure:
 *   GovData Ads (top-level)
 *     - Dashboard: impression / click / CTR overview
 *     - My Campaigns: campaign list + create (advertisers + admin)
 *     - Submit Ad: ad submission form (advertisers + admin)
 *     - Ad Stats: per-ad stats table (advertisers + admin)
 *     - Zones: zone CPT list (admin only)
 *     - All Ads: pending approval queue (admin only)
 *     - API Keys: partner site key management (admin only)
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Admin {

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'admin_menu', [ $this, 'register_menus' ] );
		add_action( 'admin_post_govads_save_campaign', [ $this, 'handle_save_campaign' ] );
		add_action( 'admin_post_govads_save_ad', [ $this, 'handle_save_ad' ] );
		add_action( 'admin_post_govads_moderate', [ $this, 'handle_moderate' ] );
		add_action( 'admin_post_govads_partner_create', [ $this, 'handle_partner_create' ] );
		add_action( 'admin_post_govads_partner_rotate', [ $this, 'handle_partner_rotate' ] );
		add_action( 'admin_post_govads_partner_revoke', [ $this, 'handle_partner_revoke' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
	}

	// Menu registration.

	public function register_menus(): void {
		$can_advertise = current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' );
		if ( ! $can_advertise ) {
			return;
		}

		$pending = $this->pending_ad_count();
		$badge   = $pending ? ' <span class="awaiting-mod">' . $pending . '</span>' : '';

		add_menu_page(
			__( 'GovData Ads', 'govdata-ad-services' ),
			__( 'GovData Ads', 'govdata-ad-services' ) . $badge,
			'read',
			'govads',
			[ $this, 'page_dashboard' ],
			'dashicons-megaphone',
			58
		);

		add_submenu_page( 'govads', __( 'Dashboard', 'govdata-ad-services' ), __( 'Dashboard', 'govdata-ad-services' ), 'read', 'govads', [ $this, 'page_dashboard' ] );
		add_submenu_page( 'govads', __( 'My Campaigns', 'govdata-ad-services' ), __( 'My Campaigns', 'govdata-ad-services' ), 'govads_manage_campaigns', 'govads-campaigns', [ $this, 'page_campaigns' ] );
		add_submenu_page( 'govads', __( 'Submit Ad', 'govdata-ad-services' ), __( 'Submit Ad', 'govdata-ad-services' ), 'govads_submit_ads', 'govads-submit', [ $this, 'page_submit_ad' ] );
		add_submenu_page( 'govads', __( 'Ad Stats', 'govdata-ad-services' ), __( 'Ad Stats', 'govdata-ad-services' ), 'govads_view_own_stats', 'govads-stats', [ $this, 'page_stats' ] );

		if ( current_user_can( 'edit_others_posts' ) ) {
			add_submenu_page( 'govads', __( 'Zones', 'govdata-ad-services' ), __( 'Zones', 'govdata-ad-services' ), 'edit_others_posts', 'edit.php?post_type=govads_zone', null );
			add_submenu_page( 'govads', __( 'All Ads', 'govdata-ad-services' ) . $badge, __( 'All Ads', 'govdata-ad-services' ) . $badge, 'edit_others_posts', 'govads-all-ads', [ $this, 'page_all_ads' ] );
		}

		if ( current_user_can( 'manage_options' ) ) {
			add_submenu_page( 'govads', __( 'Partner sites', 'govdata-ad-services' ), __( 'Partner sites', 'govdata-ad-services' ), 'manage_options', 'govads-keys', [ $this, 'page_api_keys' ] );
		}
	}

	// Page callbacks.

	public function page_dashboard(): void {
		require GOVADS_DIR . 'templates/admin-dashboard.php';
	}

	public function page_campaigns(): void {
		require GOVADS_DIR . 'templates/admin-campaigns.php';
	}

	public function page_submit_ad(): void {
		require GOVADS_DIR . 'templates/admin-ad-edit.php';
	}

	public function page_stats(): void {
		require GOVADS_DIR . 'templates/admin-stats.php';
	}

	public function page_all_ads(): void {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ) );
		}
		require GOVADS_DIR . 'templates/admin-all-ads.php';
	}

	public function page_api_keys(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ) );
		}
		require GOVADS_DIR . 'templates/admin-api-keys.php';
	}

	// Form handlers.

	public function handle_save_campaign(): void {
		check_admin_referer( 'govads_campaign_save' );
		if ( ! current_user_can( 'govads_manage_campaigns' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$campaign_id = (int) ( $_POST['campaign_id'] ?? 0 );
		$title       = sanitize_text_field( wp_unslash( (string) ( $_POST['campaign_title'] ?? '' ) ) );
		$start       = sanitize_text_field( (string) ( $_POST['campaign_start_date'] ?? '' ) );
		$end         = sanitize_text_field( (string) ( $_POST['campaign_end_date'] ?? '' ) );
		// phpcs:enable

		if ( '' === $title ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-campaigns&error=missing_title' ) );
			exit;
		}

		$uid  = get_current_user_id();
		$data = [
			'post_title'  => $title,
			'post_type'   => 'govads_campaign',
			'post_status' => 'publish',
		];

		if ( $campaign_id > 0 ) {
			if ( ! Access::user_can_manage_campaign( $uid, $campaign_id ) ) {
				wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
			}
			$data['ID'] = $campaign_id;
			wp_update_post( $data );

			$status = (string) ( get_post_meta( $campaign_id, 'govads_campaign_status', true ) ?: 'draft' );
			if ( 'draft' === $status ) {
				update_post_meta( $campaign_id, 'govads_campaign_start_date', $start );
				update_post_meta( $campaign_id, 'govads_campaign_end_date', $end );
			}
		} else {
			$data['post_author'] = $uid;
			$campaign_id         = wp_insert_post( $data );
			if ( $campaign_id && ! is_wp_error( $campaign_id ) ) {
				update_post_meta( $campaign_id, 'govads_campaign_advertiser_id', $uid );
				update_post_meta( $campaign_id, 'govads_campaign_start_date', $start );
				update_post_meta( $campaign_id, 'govads_campaign_end_date', $end );
				update_post_meta( $campaign_id, 'govads_campaign_status', 'draft' );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=govads-campaigns&saved=1' ) );
		exit;
	}

	public function handle_save_ad(): void {
		check_admin_referer( 'govads_ad_save' );
		if ( ! current_user_can( 'govads_submit_ads' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$ad_id       = (int) ( $_POST['ad_id'] ?? 0 );
		$title       = sanitize_text_field( wp_unslash( (string) ( $_POST['ad_title'] ?? '' ) ) );
		$type        = sanitize_key( (string) ( $_POST['ad_type'] ?? 'image' ) );
		$image_id    = (int) ( $_POST['ad_image_id'] ?? 0 );
		$alt         = sanitize_text_field( wp_unslash( (string) ( $_POST['ad_alt'] ?? '' ) ) );
		$html        = wp_kses_post( wp_unslash( (string) ( $_POST['ad_html'] ?? '' ) ) );
		$target_url  = esc_url_raw( (string) ( $_POST['ad_target_url'] ?? '' ) );
		$size        = sanitize_text_field( (string) ( $_POST['ad_size'] ?? '300x250' ) );
		$campaign_id = (int) ( $_POST['ad_campaign_id'] ?? 0 );
		$start_date  = sanitize_text_field( (string) ( $_POST['ad_start_date'] ?? '' ) );
		$end_date    = sanitize_text_field( (string) ( $_POST['ad_end_date'] ?? '' ) );
		$attest      = ! empty( $_POST['ad_attest_policy'] );
		// phpcs:enable

		$uid    = get_current_user_id();
		$alt    = function_exists( 'mb_substr' ) ? mb_substr( $alt, 0, 150, 'UTF-8' ) : substr( $alt, 0, 150 );
		$edit_q = $ad_id ? '&edit=' . $ad_id : '';

		$is_edit = false;
		if ( $ad_id > 0 ) {
			if ( ! Access::user_can_manage_ad( $uid, $ad_id ) ) {
				wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
			}
			$is_edit  = true;
			$ad_owner = (int) get_post_field( 'post_author', $ad_id );
		} else {
			$ad_owner = $uid;
		}

		if ( 'html5' === $type && ! Policy::html5_enabled() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-submit&error=html5_disabled' . $edit_q ) );
			exit;
		}
		$allowed_types = Policy::html5_enabled() ? [ 'image', 'html5' ] : [ 'image' ];
		if ( ! in_array( $type, $allowed_types, true ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-submit&error=html5_disabled' . $edit_q ) );
			exit;
		}

		if ( ! $attest ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-submit&error=attestation_required' . $edit_q ) );
			exit;
		}

		if ( '' === $title || '' === $target_url ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-submit&error=missing_fields' . $edit_q ) );
			exit;
		}

		if ( ! Access::may_attach( Access::campaign_owner( $campaign_id ), $ad_owner ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-submit&error=campaign_forbidden' . $edit_q ) );
			exit;
		}

		$valid_sizes = array_keys( Renderer::SIZES );
		if ( ! in_array( $size, $valid_sizes, true ) ) {
			$size = '300x250';
		}

		$image_url = '';
		if ( 'image' === $type ) {
			$valid_img = Media::validate_ad_image( $image_id, $ad_owner, $size );
			if ( null === $valid_img ) {
				wp_safe_redirect( admin_url( 'admin.php?page=govads-submit&error=image_invalid' . $edit_q ) );
				exit;
			}
			$image_id  = $valid_img['id'];
			$image_url = $valid_img['url'];
		}

		$data = [
			'post_title'  => $title,
			'post_type'   => 'govads_ad',
			'post_status' => 'pending',
		];

		if ( $is_edit ) {
			$data['ID'] = $ad_id;
			wp_update_post( $data );
		} else {
			$data['post_author'] = $uid;
			$ad_id               = wp_insert_post( $data );
			if ( $ad_id && ! is_wp_error( $ad_id ) ) {
				update_post_meta( $ad_id, 'govads_advertiser_id', $uid );
			}
		}

		if ( $ad_id && ! is_wp_error( $ad_id ) ) {
			update_post_meta( $ad_id, 'govads_ad_type', $type );
			update_post_meta( $ad_id, 'govads_ad_image_id', $image_id );
			update_post_meta( $ad_id, 'govads_ad_image_url', $image_url );
			update_post_meta( $ad_id, 'govads_ad_alt', $alt );
			if ( Policy::html5_enabled() ) {
				update_post_meta( $ad_id, 'govads_ad_html', $html );
			}
			update_post_meta( $ad_id, 'govads_ad_target_url', $target_url );
			update_post_meta( $ad_id, 'govads_ad_size', $size );
			update_post_meta( $ad_id, 'govads_ad_campaign_id', $campaign_id );
			update_post_meta( $ad_id, 'govads_ad_start_date', $start_date );
			update_post_meta( $ad_id, 'govads_ad_end_date', $end_date );
			update_post_meta( $ad_id, 'govads_ad_status', 'pending' );

			if ( $uid === $ad_owner ) {
				update_post_meta( $ad_id, 'govads_ad_attested_at', current_time( 'mysql', true ) );
				update_post_meta( $ad_id, 'govads_ad_attested_by', $uid );
			} else {
				update_post_meta( $ad_id, 'govads_ad_staff_confirmed_at', current_time( 'mysql', true ) );
				update_post_meta( $ad_id, 'govads_ad_staff_confirmed_by', $uid );
			}

			if ( ! get_post_meta( $ad_id, 'govads_ad_weight', true ) ) {
				update_post_meta( $ad_id, 'govads_ad_weight', 10 );
			}
			if ( $is_edit ) {
				Renderer::instance()->flush_pools();
			}
			Frontend_REST::instance()->notify_moderators( $ad_id );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=govads-submit&saved=1' ) );
		exit;
	}

	public function handle_moderate(): void {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$ad_id    = (int) ( $_POST['ad_id'] ?? 0 );
		$decision = sanitize_key( (string) ( $_POST['decision'] ?? '' ) );
		$override = ! empty( $_POST['override_flags'] );
		$reason   = sanitize_text_field( wp_unslash( (string) ( $_POST['reason'] ?? '' ) ) );
		// phpcs:enable

		check_admin_referer( 'govads_moderate_' . $ad_id );

		if ( $ad_id <= 0 || 'govads_ad' !== get_post_type( $ad_id ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-all-ads&blocked=not_found' ) );
			exit;
		}

		$ad    = get_post( $ad_id );
		$owner = $ad ? get_user_by( 'id', (int) $ad->post_author ) : null;
		$title = get_the_title( $ad_id );

		if ( 'approve' === $decision ) {
			$block = Policy::approval_block( $ad_id, $override );
			if ( '' !== $block['code'] ) {
				wp_safe_redirect( admin_url( 'admin.php?page=govads-all-ads&blocked=' . rawurlencode( $block['code'] ) ) );
				exit;
			}
			if ( $override && ! empty( $block['flags'] ) ) {
				update_post_meta( $ad_id, 'govads_ad_flags_overridden_by', get_current_user_id() );
				update_post_meta( $ad_id, 'govads_ad_flags_overridden_at', current_time( 'mysql', true ) );
			}
			update_post_meta( $ad_id, 'govads_ad_status', 'approved' );
			delete_post_meta( $ad_id, 'govads_ad_reject_reason' );
			wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'publish' ] );

			if ( $owner ) {
				wp_mail(
					$owner->user_email,
					__( 'Your ad has been approved: GovData Ad Services', 'govdata-ad-services' ),
					/* translators: %s: ad title */
					sprintf( __( 'Your ad "%s" has been approved and is ready to run once its campaign is paid and active.', 'govdata-ad-services' ), $title )
				);
			}
			Renderer::instance()->flush_pools();
			wp_safe_redirect( admin_url( 'admin.php?page=govads-all-ads&done=1' ) );
			exit;
		}

		if ( 'reject' === $decision ) {
			if ( '' === trim( $reason ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=govads-all-ads&blocked=reason_required' ) );
				exit;
			}
			update_post_meta( $ad_id, 'govads_ad_status', 'rejected' );
			update_post_meta( $ad_id, 'govads_ad_reject_reason', $reason );
			wp_update_post( [ 'ID' => $ad_id, 'post_status' => 'draft' ] );

			if ( $owner ) {
				wp_mail(
					$owner->user_email,
					__( 'Your ad requires changes: GovData Ad Services', 'govdata-ad-services' ),
					/* translators: 1: ad title 2: rejection reason */
					sprintf( __( 'Your ad "%1$s" was not approved. Reason: %2$s', 'govdata-ad-services' ), $title, $reason )
				);
			}
			Renderer::instance()->flush_pools();
			wp_safe_redirect( admin_url( 'admin.php?page=govads-all-ads&done=1' ) );
			exit;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=govads-all-ads' ) );
		exit;
	}

	public function handle_partner_create(): void {
		check_admin_referer( 'govads_partner_create' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$label    = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['partner_label'] ?? '' ) ) ) );
		$site_url = esc_url_raw( wp_unslash( (string) ( $_POST['partner_site_url'] ?? '' ) ) );
		$raw_list = wp_unslash( (string) ( $_POST['partner_hosts'] ?? '' ) );
		// phpcs:enable

		if ( '' === $label ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-keys&error=missing_label' ) );
			exit;
		}

		$hosts   = preg_split( '/[\r\n,]+/', $raw_list ) ?: [];
		$created = Auth::instance()->create_partner( $label, $site_url, $hosts );

		set_transient(
			'govads_partner_new_key_' . get_current_user_id(),
			[
				'pid'    => $created['pid'],
				'raw'    => $created['raw'],
				'action' => 'created',
			],
			2 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'admin.php?page=govads-keys&created=1' ) );
		exit;
	}

	public function handle_partner_rotate(): void {
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$pid = sanitize_key( (string) ( $_POST['partner_pid'] ?? '' ) );
		check_admin_referer( 'govads_partner_rotate_' . $pid );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		$rotated = Auth::instance()->rotate( $pid );
		if ( empty( $rotated['raw'] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-keys&error=invalid_partner' ) );
			exit;
		}

		set_transient(
			'govads_partner_new_key_' . get_current_user_id(),
			[
				'pid'    => $pid,
				'raw'    => $rotated['raw'],
				'action' => 'rotated',
			],
			2 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'admin.php?page=govads-keys&rotated=1' ) );
		exit;
	}

	public function handle_partner_revoke(): void {
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$pid = sanitize_key( (string) ( $_POST['partner_pid'] ?? '' ) );
		check_admin_referer( 'govads_partner_revoke_' . $pid );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		Auth::instance()->revoke( $pid );
		wp_safe_redirect( admin_url( 'admin.php?page=govads-keys&revoked=1' ) );
		exit;
	}

	public function enqueue_admin_assets( string $hook ): void {
		if ( false === strpos( $hook, 'govads' ) ) {
			return;
		}
		wp_enqueue_style(
			'govads-admin',
			GOVADS_URL . 'assets/css/govads-admin.css',
			[],
			GOVADS_VERSION
		);
	}

	// Helpers.

	private function pending_ad_count(): int {
		$counts = wp_count_posts( 'govads_ad' );
		return is_object( $counts ) ? (int) ( $counts->pending ?? 0 ) : 0;
	}
}
