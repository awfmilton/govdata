<?php
/**
 * Unit tests for GovAds\Delivery and GovAds\Tracker pure static helpers.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Delivery;
use GovAds\Tracker;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-renderer.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-policy.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-tracker.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-delivery.php';

final class GovAdsDeliveryTest extends TestCase {

	/** @return array<string,mixed> */
	private function base_campaign(): array {
		return [
			'status'   => 'active',
			'paid'     => true,
			'start'    => '2026-05-01',
			'end'      => '2026-05-30',
			'start_ts' => gmmktime( 0, 0, 0, 5, 1, 2026 ),
			'end_ts'   => gmmktime( 23, 59, 59, 5, 30, 2026 ),
			'cap'      => 25000,
			'zones'    => [ 'global_footer' ],
		];
	}

	public function test_campaign_decision_returns_every_code_and_respects_precedence(): void {
		$mid_ts = gmmktime( 12, 0, 0, 5, 15, 2026 );
		$base   = $this->base_campaign();

		// Eligible to serve.
		$this->assertSame( '', Delivery::campaign_decision( $base, 100, $mid_ts, 'global_footer' ) );

		// Empty zones allows any zone.
		$all_zones          = $base;
		$all_zones['zones'] = [];
		$this->assertSame( '', Delivery::campaign_decision( $all_zones, 100, $mid_ts, 'dashboard_below_hero' ) );

		// Status codes and precedence over unpaid, dates, zones, caps.
		$c           = $base;
		$c['status'] = 'cancelled';
		$c['paid']   = false;
		$this->assertSame( 'cancelled', Delivery::campaign_decision( $c, 99999, 0, 'other_zone' ) );

		$c['status'] = 'ended';
		$this->assertSame( 'ended', Delivery::campaign_decision( $c, 99999, 0, 'other_zone' ) );

		$c['status'] = 'paused';
		$this->assertSame( 'paused', Delivery::campaign_decision( $c, 99999, 0, 'other_zone' ) );

		$c['status'] = 'draft';
		$this->assertSame( 'draft', Delivery::campaign_decision( $c, 99999, 0, 'other_zone' ) );

		$c['status'] = 'unknown_status';
		$this->assertSame( 'draft', Delivery::campaign_decision( $c, 99999, 0, 'other_zone' ) );

		// not_paid beats dates, zone, cap.
		$c         = $base;
		$c['paid'] = false;
		$this->assertSame( 'not_paid', Delivery::campaign_decision( $c, 99999, $base['start_ts'] - 10, 'other_zone' ) );

		// not_started beats zone and cap.
		$this->assertSame( 'not_started', Delivery::campaign_decision( $base, 99999, $base['start_ts'] - 1, 'other_zone' ) );

		// expired beats zone and cap.
		$this->assertSame( 'expired', Delivery::campaign_decision( $base, 99999, $base['end_ts'] + 1, 'other_zone' ) );

		// zone_not_in_plan beats cap_reached and paced.
		$this->assertSame( 'zone_not_in_plan', Delivery::campaign_decision( $base, 99999, $mid_ts, 'dashboard_below_hero' ) );

		// cap_reached beats paced.
		$this->assertSame( 'cap_reached', Delivery::campaign_decision( $base, 25000, $mid_ts, 'global_footer' ) );

		// paced when under cap but at or above pacing allowance.
		$start_plus_1h = $base['start_ts'] + 3600;
		$this->assertSame( 'paced', Delivery::campaign_decision( $base, 1000, $start_plus_1h, 'global_footer' ) );
	}

	public function test_campaign_decision_parses_utc_date_strings_when_timestamps_absent(): void {
		$c = [
			'status' => 'active',
			'paid'   => true,
			'start'  => '2026-06-01',
			'end'    => '2026-06-10',
			'cap'    => 0,
			'zones'  => [],
		];

		$before = gmmktime( 23, 59, 59, 5, 31, 2026 );
		$during = gmmktime( 12, 0, 0, 6, 5, 2026 );
		$after  = gmmktime( 0, 0, 0, 6, 11, 2026 );

		$this->assertSame( 'not_started', Delivery::campaign_decision( $c, 0, $before, 'global_footer' ) );
		$this->assertSame( '', Delivery::campaign_decision( $c, 0, $during, 'global_footer' ) );
		$this->assertSame( 'expired', Delivery::campaign_decision( $c, 0, $after, 'global_footer' ) );
	}

	public function test_pacing_allowance_curve_and_edge_cases(): void {
		$start = gmmktime( 0, 0, 0, 5, 1, 2026 );
		$end   = $start + ( 30 * 86400 );
		$cap   = 25000;

		// Burst floor is max(50, ceil(25000 * 0.01)) = 250.
		$this->assertSame( 250, Delivery::pacing_allowance( $cap, $start, $end, $start ) );

		// Now before start also returns burst floor.
		$this->assertSame( 250, Delivery::pacing_allowance( $cap, $start, $end, $start - 7200 ) );

		// One hour into a 30-day flight allows fewer than 1,000 impressions.
		$one_hour = Delivery::pacing_allowance( $cap, $start, $end, $start + 3600 );
		$this->assertGreaterThan( 250, $one_hour );
		$this->assertLessThan( 1000, $one_hour );

		// Half way through flight: ceil(25000 * 0.5 * 1.15) + 250 = 14375 + 250 = 14625.
		$mid = $start + ( 15 * 86400 );
		$this->assertSame( 14625, Delivery::pacing_allowance( $cap, $start, $end, $mid ) );

		// End of flight equals cap.
		$this->assertSame( $cap, Delivery::pacing_allowance( $cap, $start, $end, $end ) );
		$this->assertSame( $cap, Delivery::pacing_allowance( $cap, $start, $end, $end + 86400 ) );

		// No cap returns PHP_INT_MAX.
		$this->assertSame( PHP_INT_MAX, Delivery::pacing_allowance( 0, $start, $end, $mid ) );
		$this->assertSame( PHP_INT_MAX, Delivery::pacing_allowance( -10, $start, $end, $mid ) );

		// No end date (end <= start) returns cap.
		$this->assertSame( $cap, Delivery::pacing_allowance( $cap, $start, 0, $mid ) );
		$this->assertSame( $cap, Delivery::pacing_allowance( $cap, $start, $start, $mid ) );

		// Small cap uses 50 as burst floor.
		$this->assertSame( 50, Delivery::pacing_allowance( 1000, $start, $end, $start ) );
	}

	public function test_limit_ads_keeps_oldest_ids_or_all_when_zero(): void {
		$ids = [ 10, 20, 30, 40 ];

		$this->assertSame( [ 10, 20, 30, 40 ], Delivery::limit_ads( $ids, 0 ) );
		$this->assertSame( [ 10 ], Delivery::limit_ads( $ids, 1 ) );
		$this->assertSame( [ 10, 20 ], Delivery::limit_ads( $ids, 2 ) );
		$this->assertSame( [ 10, 20, 30, 40 ], Delivery::limit_ads( $ids, 10 ) );
		$this->assertSame( [], Delivery::limit_ads( [], 2 ) );
	}

	public function test_is_bot_detects_crawlers_libraries_and_empty_ua_but_allows_browsers(): void {
		$this->assertTrue( Tracker::is_bot( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ) );
		$this->assertTrue( Tracker::is_bot( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/125.0.0.0 Safari/537.36' ) );
		$this->assertTrue( Tracker::is_bot( 'curl/8.5.0' ) );
		$this->assertTrue( Tracker::is_bot( '' ) );
		$this->assertTrue( Tracker::is_bot( '   ' ) );
		$this->assertFalse( Tracker::is_bot( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0' ) );
	}
}
