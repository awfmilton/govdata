<?php
/**
 * Delivery rules, pacing, campaign counters, and serving decisions.
 *
 * Pure static methods (campaign_decision, pacing_allowance, limit_ads) have
 * no WordPress runtime dependency so they can be unit tested directly.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Delivery {

	private static ?self $instance = null;

	/** @var array<int,int> Per-request cache of lifetime impressions per campaign. */
	private static array $served_cache = [];

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'init', [ DB::class, 'install' ], 5 );
	}

	/**
	 * Decide whether a campaign may serve in a given zone at a given timestamp.
	 *
	 * Returns '' when eligible, or the first failing reason code in precedence order:
	 * cancelled, ended, paused, draft, not_paid, not_started, expired,
	 * zone_not_in_plan, cap_reached, paced.
	 *
	 * @param array<string,mixed> $c         Campaign state array.
	 * @param int                 $served    Lifetime impressions served so far.
	 * @param int                 $now_ts    Current Unix timestamp.
	 * @param string              $zone_slug Target zone slug.
	 */
	public static function campaign_decision( array $c, int $served, int $now_ts, string $zone_slug ): string {
		$status = (string) ( $c['status'] ?? 'draft' );

		if ( 'cancelled' === $status ) {
			return 'cancelled';
		}
		if ( 'ended' === $status ) {
			return 'ended';
		}
		if ( 'paused' === $status ) {
			return 'paused';
		}
		if ( 'active' !== $status ) {
			return 'draft';
		}

		if ( empty( $c['paid'] ) ) {
			return 'not_paid';
		}

		$start_ts = array_key_exists( 'start_ts', $c )
			? (int) $c['start_ts']
			: self::parse_utc_day_ts( (string) ( $c['start'] ?? '' ), false );

		$end_ts = array_key_exists( 'end_ts', $c )
			? (int) $c['end_ts']
			: self::parse_utc_day_ts( (string) ( $c['end'] ?? '' ), true );

		if ( $start_ts > 0 && $now_ts < $start_ts ) {
			return 'not_started';
		}
		if ( $end_ts > 0 && $now_ts > $end_ts ) {
			return 'expired';
		}

		$zones = [];
		if ( isset( $c['zones'] ) && is_array( $c['zones'] ) ) {
			foreach ( $c['zones'] as $z ) {
				$z = trim( (string) $z );
				if ( '' !== $z ) {
					$zones[] = $z;
				}
			}
		}
		if ( ! empty( $zones ) && ! in_array( $zone_slug, $zones, true ) ) {
			return 'zone_not_in_plan';
		}

		$cap = (int) ( $c['cap'] ?? 0 );
		if ( $cap > 0 && $served >= $cap ) {
			return 'cap_reached';
		}
		if ( $cap > 0 && $start_ts > 0 && $end_ts > $start_ts
			&& $served >= self::pacing_allowance( $cap, $start_ts, $end_ts, $now_ts ) ) {
			return 'paced';
		}

		return '';
	}

	/**
	 * Compute the even-delivery impression allowance for the current point in flight.
	 */
	public static function pacing_allowance( int $cap, int $start_ts, int $end_ts, int $now_ts ): int {
		if ( $cap <= 0 ) {
			return PHP_INT_MAX;
		}
		if ( $end_ts <= $start_ts ) {
			return $cap;
		}

		$fraction = ( $now_ts - $start_ts ) / ( $end_ts - $start_ts );
		if ( $fraction < 0.0 ) {
			$fraction = 0.0;
		} elseif ( $fraction > 1.0 ) {
			$fraction = 1.0;
		}

		$burst     = max( 50, (int) ceil( $cap * 0.01 ) );
		$allowance = (int) ceil( $cap * $fraction * 1.15 ) + $burst;

		return min( $cap, $allowance );
	}

	/**
	 * Keep the first $max_ads ad IDs (oldest first). Zero or negative means no limit.
	 *
	 * @param int[] $ad_ids_oldest_first Ad IDs ordered oldest first.
	 * @return int[]
	 */
	public static function limit_ads( array $ad_ids_oldest_first, int $max_ads ): array {
		$ids = array_values( $ad_ids_oldest_first );
		if ( $max_ads <= 0 ) {
			return $ids;
		}
		return array_slice( $ids, 0, $max_ads );
	}

	/**
	 * Load campaign state from WordPress post and post meta.
	 *
	 * @return array{
	 *   id: int,
	 *   owner: int,
	 *   status: string,
	 *   paid: bool,
	 *   start: string,
	 *   end: string,
	 *   start_ts: int,
	 *   end_ts: int,
	 *   cap: int,
	 *   zones: string[],
	 *   targets: array<string,string[]>,
	 *   plan: string,
	 *   max_ads: int,
	 *   order_id: int
	 * }
	 */
	public static function campaign_state( int $campaign_id ): array {
		$post = $campaign_id > 0 ? get_post( $campaign_id ) : null;
		if ( ! $post || 'govads_campaign' !== $post->post_type ) {
			return [
				'id'       => $campaign_id,
				'owner'    => 0,
				'status'   => 'draft',
				'paid'     => false,
				'start'    => '',
				'end'      => '',
				'start_ts' => 0,
				'end_ts'   => 0,
				'cap'      => 0,
				'zones'    => [],
				'targets'  => [],
				'plan'     => '',
				'max_ads'  => 0,
				'order_id' => 0,
			];
		}

		$status      = (string) get_post_meta( $campaign_id, 'govads_campaign_status', true );
		$status      = '' !== $status ? $status : 'draft';
		$start       = trim( (string) get_post_meta( $campaign_id, 'govads_campaign_start_date', true ) );
		$end         = trim( (string) get_post_meta( $campaign_id, 'govads_campaign_end_date', true ) );
		$order_id    = (int) get_post_meta( $campaign_id, 'govads_campaign_order_id', true );
		$paid_at     = trim( (string) get_post_meta( $campaign_id, 'govads_campaign_paid_at', true ) );
		$plan        = (string) get_post_meta( $campaign_id, 'govads_campaign_plan', true );
		$cap         = (int) get_post_meta( $campaign_id, 'govads_campaign_impression_cap', true );
		$max_ads     = (int) get_post_meta( $campaign_id, 'govads_campaign_max_ads', true );
		$raw_z       = get_post_meta( $campaign_id, 'govads_campaign_zones', true );
		$raw_targets = get_post_meta( $campaign_id, 'govads_campaign_targets', true );

		$zones = [];
		if ( is_array( $raw_z ) ) {
			foreach ( $raw_z as $z ) {
				$z = sanitize_key( (string) $z );
				if ( '' !== $z ) {
					$zones[] = $z;
				}
			}
		} elseif ( is_string( $raw_z ) && '' !== trim( $raw_z ) ) {
			foreach ( explode( ',', $raw_z ) as $z ) {
				$z = sanitize_key( trim( $z ) );
				if ( '' !== $z ) {
					$zones[] = $z;
				}
			}
		}

		$targets = ( is_array( $raw_targets ) && class_exists( __NAMESPACE__ . '\\Context' ) )
			? Context::normalize( $raw_targets )
			: [];

		$tz = wp_timezone();

		return [
			'id'       => $campaign_id,
			'owner'    => (int) $post->post_author,
			'status'   => $status,
			'paid'     => $order_id > 0 && '' !== $paid_at,
			'start'    => $start,
			'end'      => $end,
			'start_ts' => self::parse_day_ts( $start, $tz, false ),
			'end_ts'   => self::parse_day_ts( $end, $tz, true ),
			'cap'      => $cap,
			'zones'    => array_values( array_unique( $zones ) ),
			'targets'  => $targets,
			'plan'     => $plan,
			'max_ads'  => $max_ads,
			'order_id' => $order_id,
		];
	}

	/**
	 * Lifetime impressions served for a campaign, cached per request.
	 */
	public static function served( int $campaign_id ): int {
		if ( $campaign_id <= 0 ) {
			return 0;
		}
		if ( array_key_exists( $campaign_id, self::$served_cache ) ) {
			return self::$served_cache[ $campaign_id ];
		}

		global $wpdb;
		$table = DB::table( 'campaign_counters' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(impressions), 0) FROM `{$table}` WHERE campaign_id = %d",
				$campaign_id
			)
		);
		// phpcs:enable

		self::$served_cache[ $campaign_id ] = $total;
		return $total;
	}

	/**
	 * Impressions served today (UTC) for a campaign.
	 */
	public static function served_today( int $campaign_id ): int {
		if ( $campaign_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		$table = DB::table( 'campaign_counters' );
		$today = gmdate( 'Y-m-d' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(impressions, 0) FROM `{$table}` WHERE campaign_id = %d AND stat_date = %s",
				$campaign_id,
				$today
			)
		);
		// phpcs:enable
	}

	/**
	 * Atomically increment a campaign's daily impression or click counter (UTC).
	 */
	public static function record( int $campaign_id, string $type ): void {
		if ( $campaign_id <= 0 || ! in_array( $type, [ 'impression', 'click' ], true ) ) {
			return;
		}

		global $wpdb;
		$table = DB::table( 'campaign_counters' );
		$today = gmdate( 'Y-m-d' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		if ( 'impression' === $type ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (campaign_id, stat_date, impressions, clicks)
					 VALUES (%d, %s, 1, 0)
					 ON DUPLICATE KEY UPDATE impressions = impressions + 1",
					$campaign_id,
					$today
				)
			);
			if ( array_key_exists( $campaign_id, self::$served_cache ) ) {
				self::$served_cache[ $campaign_id ]++;
			}
		} else {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (campaign_id, stat_date, impressions, clicks)
					 VALUES (%d, %s, 0, 1)
					 ON DUPLICATE KEY UPDATE clicks = clicks + 1",
					$campaign_id,
					$today
				)
			);
		}
		// phpcs:enable
	}

	/**
	 * Count approved ads belonging to a campaign.
	 */
	public static function active_ad_count( int $campaign_id ): int {
		if ( $campaign_id <= 0 ) {
			return 0;
		}

		$ids = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'     => 'govads_ad_campaign_id',
						'value'   => $campaign_id,
						'compare' => '=',
						'type'    => 'NUMERIC',
					],
					[
						'key'     => 'govads_ad_status',
						'value'   => 'approved',
						'compare' => '=',
					],
				],
				// phpcs:enable WordPress.DB.SlowDBQuery
			]
		);

		return count( $ids );
	}

	/**
	 * Summary payload for the advertiser portal.
	 *
	 * @return array{
	 *   status: string,
	 *   plan: string,
	 *   paid: bool,
	 *   start: string,
	 *   end: string,
	 *   cap: int,
	 *   served: int,
	 *   max_ads: int,
	 *   active_ads: int,
	 *   zones: string[],
	 *   targets: array<string,string[]>,
	 *   decision: string
	 * }
	 */
	public static function campaign_summary( int $campaign_id ): array {
		$state      = self::campaign_state( $campaign_id );
		$served     = self::served( $campaign_id );
		$active_ads = self::active_ad_count( $campaign_id );
		$zone       = ! empty( $state['zones'] ) ? (string) $state['zones'][0] : 'global_footer';
		$decision   = self::campaign_decision( $state, $served, time(), $zone );

		$targets = array_merge(
			[
				'province' => [],
				'riding'   => [],
				'org'      => [],
				'topic'    => [],
			],
			$state['targets']
		);

		return [
			'status'     => $state['status'],
			'plan'       => $state['plan'],
			'paid'       => $state['paid'],
			'start'      => $state['start'],
			'end'        => $state['end'],
			'cap'        => $state['cap'],
			'served'     => $served,
			'max_ads'    => $state['max_ads'],
			'active_ads' => $active_ads,
			'zones'      => $state['zones'],
			'targets'    => $targets,
			'decision'   => $decision,
		];
	}

	// Private helpers.

	private static function parse_utc_day_ts( string $ymd, bool $end_of_day ): int {
		return self::parse_day_ts( $ymd, new \DateTimeZone( 'UTC' ), $end_of_day );
	}

	private static function parse_day_ts( string $ymd, \DateTimeZone $tz, bool $end_of_day ): int {
		$ymd = trim( $ymd );
		if ( '' === $ymd ) {
			return 0;
		}
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $tz );
		if ( false === $dt || $dt->format( 'Y-m-d' ) !== $ymd ) {
			return 0;
		}
		if ( $end_of_day ) {
			$dt = $dt->setTime( 23, 59, 59 );
		}
		return $dt->getTimestamp();
	}
}
