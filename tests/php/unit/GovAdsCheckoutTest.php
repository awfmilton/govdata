<?php
/**
 * Unit tests for GovAds\Checkout pure static helpers.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Checkout;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-renderer.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-policy.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-checkout.php';

final class GovAdsCheckoutTest extends TestCase {

	public function test_flight_dates_handles_empty_future_past_invalid_and_calendar_boundaries(): void {
		// Empty start defaults to today and runs for days inclusive (today + 29).
		$this->assertSame(
			[ '2026-04-01', '2026-04-30' ],
			Checkout::flight_dates( '', '2026-04-01', 30 )
		);

		// Future start is preserved.
		$this->assertSame(
			[ '2026-05-10', '2026-06-08' ],
			Checkout::flight_dates( '2026-05-10', '2026-04-01', 30 )
		);

		// Past start is clamped to today.
		$this->assertSame(
			[ '2026-04-01', '2026-04-30' ],
			Checkout::flight_dates( '2026-03-01', '2026-04-01', 30 )
		);

		// Invalid dates fall back to today.
		$this->assertSame(
			[ '2026-04-01', '2026-04-30' ],
			Checkout::flight_dates( 'not-a-date', '2026-04-01', 30 )
		);
		$this->assertSame(
			[ '2026-04-01', '2026-04-30' ],
			Checkout::flight_dates( '2026-02-29', '2026-04-01', 30 )
		);
		$this->assertSame(
			[ '2026-04-01', '2026-04-30' ],
			Checkout::flight_dates( '2026-13-01', '2026-04-01', 30 )
		);

		// Month boundary in a non-leap year (Feb 2026 has 28 days).
		$this->assertSame(
			[ '2026-02-15', '2026-03-16' ],
			Checkout::flight_dates( '2026-02-15', '2026-02-01', 30 )
		);

		// Leap-year boundary (Feb 2028 has 29 days).
		$this->assertSame(
			[ '2028-02-15', '2028-03-15' ],
			Checkout::flight_dates( '2028-02-15', '2028-02-01', 30 )
		);
		$this->assertSame(
			[ '2028-02-29', '2028-03-29' ],
			Checkout::flight_dates( '2028-02-29', '2028-02-01', 30 )
		);

		// Year boundary.
		$this->assertSame(
			[ '2026-12-20', '2027-01-18' ],
			Checkout::flight_dates( '2026-12-20', '2026-12-01', 30 )
		);
	}

	public function test_parse_zones_filters_invalid_and_nc_zones_trims_dedupes_and_handles_empty(): void {
		$valid = [
			'dashboard_below_hero',
			'riding_report_sidebar',
			'entity_report_sidebar',
			'global_footer',
			'mp_profile_sidebar',
		];

		$this->assertSame(
			[ 'global_footer', 'dashboard_below_hero' ],
			Checkout::parse_zones( '  GLOBAL_FOOTER , bogus_zone , mp_profile_sidebar , dashboard_below_hero , global_footer ', $valid )
		);

		$this->assertSame(
			[],
			Checkout::parse_zones( '', $valid )
		);

		$this->assertSame(
			[],
			Checkout::parse_zones( '   ,  ', $valid )
		);

		$this->assertSame(
			[],
			Checkout::parse_zones( 'mp_profile_sidebar, archive_sidebar, unknown', $valid )
		);
	}

	public function test_cart_conflict_blocks_mixing_plans_and_other_products(): void {
		$plan_ids = [ 101, 102 ];

		// Empty cart allows either a plan or a data store product.
		$this->assertSame( '', Checkout::cart_conflict( [], 101, $plan_ids ) );
		$this->assertSame( '', Checkout::cart_conflict( [], 50, $plan_ids ) );

		// Plan into a cart with a data store product is blocked.
		$this->assertSame( 'mixed', Checkout::cart_conflict( [ 50 ], 101, $plan_ids ) );

		// Data store product into a cart with a plan is blocked.
		$this->assertSame( 'mixed', Checkout::cart_conflict( [ 101 ], 50, $plan_ids ) );

		// Adding another plan when a plan is already in the cart is blocked.
		$this->assertSame( 'mixed', Checkout::cart_conflict( [ 101 ], 102, $plan_ids ) );

		// Two non-plan products in the same cart are allowed.
		$this->assertSame( '', Checkout::cart_conflict( [ 50 ], 51, $plan_ids ) );
	}
}
