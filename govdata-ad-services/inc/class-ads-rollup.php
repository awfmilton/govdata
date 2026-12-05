<?php
/**
 * Daily stats aggregation cron with automatic backfill.
 *
 * Runs at 02:00 UTC daily. Aggregates every unrolled UTC day from the day
 * after govads_rollup_last through yesterday (capped at 31 days back) into
 * the daily_stats table, then prunes raw rows older than the retention window
 * (default 90 days).
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Rollup {

	private const HOOK         = 'govads_daily_rollup';
	private const LAST_OPTION  = 'govads_rollup_last';
	private const MAX_BACKFILL = 31;

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( self::HOOK, [ $this, 'run' ] );
		add_action( 'init', [ $this, 'maybe_schedule' ] );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 02:00:00' ), 'daily', self::HOOK );
		}
	}

	public static function unschedule(): void {
		$ts = wp_next_scheduled( self::HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::HOOK );
		}
	}

	public function maybe_schedule(): void {
		self::schedule();
	}

	/**
	 * Backfill every missed UTC day up to yesterday, then prune expired raw events.
	 */
	public function run(): void {
		if ( ! get_option( 'govads_db_version' ) ) {
			return;
		}

		$yesterday = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$min_start = gmdate( 'Y-m-d', strtotime( '-' . self::MAX_BACKFILL . ' days' ) );
		$last      = (string) get_option( self::LAST_OPTION, '' );

		if ( '' === $last || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $last ) ) {
			$cursor = $yesterday;
		} else {
			$next_ts = strtotime( $last . ' +1 day UTC' );
			$cursor  = false !== $next_ts ? gmdate( 'Y-m-d', $next_ts ) : $yesterday;
			if ( $cursor < $min_start ) {
				$cursor = $min_start;
			}
		}

		while ( $cursor <= $yesterday ) {
			$this->roll_day( $cursor );
			update_option( self::LAST_OPTION, $cursor, false );
			$next_ts = strtotime( $cursor . ' +1 day UTC' );
			if ( false === $next_ts ) {
				break;
			}
			$cursor = gmdate( 'Y-m-d', $next_ts );
		}

		$this->prune_raw();
	}

	/**
	 * Idempotently aggregate raw impressions and clicks for a single UTC day (Y-m-d).
	 */
	public function roll_day( string $ymd ): void {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return;
		}

		global $wpdb;

		$day_start = $ymd . ' 00:00:00';
		$day_end   = $ymd . ' 23:59:59';
		$imp       = DB::table( 'impressions' );
		$clks      = DB::table( 'clicks' );
		$stats     = DB::table( 'daily_stats' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

		// Aggregate impressions for the day (MAX(campaign_id) keeps the unique key intact).
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$stats}` (stat_date, ad_id, zone_id, campaign_id, site_key, impressions, clicks, ctr)
				 SELECT %s, ad_id, zone_id, MAX(campaign_id), site_key, COUNT(*), 0, 0.0000
				 FROM `{$imp}`
				 WHERE created_at BETWEEN %s AND %s
				 GROUP BY ad_id, zone_id, site_key
				 ON DUPLICATE KEY UPDATE impressions = VALUES(impressions), campaign_id = VALUES(campaign_id)",
				$ymd,
				$day_start,
				$day_end
			)
		);

		// Merge clicks (recomputed count makes re-runs idempotent).
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$stats}` (stat_date, ad_id, zone_id, campaign_id, site_key, impressions, clicks, ctr)
				 SELECT %s, ad_id, zone_id, MAX(campaign_id), site_key, 0, COUNT(*), 0.0000
				 FROM `{$clks}`
				 WHERE created_at BETWEEN %s AND %s
				 GROUP BY ad_id, zone_id, site_key
				 ON DUPLICATE KEY UPDATE clicks = VALUES(clicks), campaign_id = GREATEST(campaign_id, VALUES(campaign_id))",
				$ymd,
				$day_start,
				$day_end
			)
		);

		// Recalculate CTR for the day's rows.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$stats}`
				 SET ctr = IF(impressions > 0, clicks / impressions, 0.0000)
				 WHERE stat_date = %s",
				$ymd
			)
		);

		// phpcs:enable
	}

	/** Prune raw event rows older than the configured retention window. */
	private function prune_raw(): void {
		global $wpdb;

		$retention = (int) apply_filters( 'govads_raw_retention_days', 90 );
		if ( $retention <= 0 ) {
			return;
		}

		$imp  = DB::table( 'impressions' );
		$clks = DB::table( 'clicks' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$imp}` WHERE created_at < ( UTC_TIMESTAMP() - INTERVAL %d DAY )",
				$retention
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$clks}` WHERE created_at < ( UTC_TIMESTAMP() - INTERVAL %d DAY )",
				$retention
			)
		);
		// phpcs:enable
	}
}
