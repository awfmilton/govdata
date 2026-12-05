<?php
/**
 * Ownership checks and timing helpers for GovData Ad Services.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Access {

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {}

	/**
	 * Whether an ad owned by $ad_owner_id may be attached to a campaign owned by
	 * $campaign_owner_id. Pure function: true only when both IDs are positive and equal.
	 */
	public static function may_attach( int $campaign_owner_id, int $ad_owner_id ): bool {
		return $campaign_owner_id > 0 && $ad_owner_id > 0 && $campaign_owner_id === $ad_owner_id;
	}

	/**
	 * Microseconds still to wait so a request lasts at least $floor seconds.
	 * Pure function; never returns a negative integer.
	 */
	public static function delay_needed( float $start, float $now, float $floor ): int {
		$elapsed   = max( 0.0, $now - $start );
		$remaining = $floor - $elapsed;
		if ( $remaining <= 0.0 ) {
			return 0;
		}
		return (int) round( $remaining * 1000000 );
	}

	/**
	 * Return the post_author ID of a govads_campaign post, or 0 if not a valid
	 * non-trashed campaign.
	 */
	public static function campaign_owner( int $campaign_id ): int {
		if ( $campaign_id <= 0 ) {
			return 0;
		}
		$post = get_post( $campaign_id );
		if ( ! $post || 'govads_campaign' !== $post->post_type || 'trash' === $post->post_status ) {
			return 0;
		}
		return (int) $post->post_author;
	}

	/**
	 * Whether $user_id may view or modify $campaign_id (staff or campaign owner).
	 */
	public static function user_can_manage_campaign( int $user_id, int $campaign_id ): bool {
		if ( $user_id <= 0 || $campaign_id <= 0 ) {
			return false;
		}
		$post = get_post( $campaign_id );
		if ( ! $post || 'govads_campaign' !== $post->post_type || 'trash' === $post->post_status ) {
			return false;
		}
		if ( user_can( $user_id, 'edit_others_posts' ) ) {
			return true;
		}
		return (int) $post->post_author === $user_id;
	}

	/**
	 * Whether $user_id may view or modify $ad_id (staff or ad owner).
	 */
	public static function user_can_manage_ad( int $user_id, int $ad_id ): bool {
		if ( $user_id <= 0 || $ad_id <= 0 ) {
			return false;
		}
		$post = get_post( $ad_id );
		if ( ! $post || 'govads_ad' !== $post->post_type || 'trash' === $post->post_status ) {
			return false;
		}
		if ( user_can( $user_id, 'edit_others_posts' ) ) {
			return true;
		}
		return (int) $post->post_author === $user_id;
	}
}
