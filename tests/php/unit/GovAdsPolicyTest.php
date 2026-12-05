<?php
/**
 * Unit tests for GovAds\Policy pure helper methods.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Policy;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-renderer.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-policy.php';

final class GovAdsPolicyTest extends TestCase {

	public function test_normalize_sizes_handles_arrays_json_csv_case_and_fallbacks(): void {
		$this->assertSame( [ '728x90', '300x250' ], Policy::normalize_sizes( [ '728x90', '300x250' ] ) );
		$this->assertSame( [ '728x90' ], Policy::normalize_sizes( '["728x90"]' ) );
		$this->assertSame( [ '970x90' ], Policy::normalize_sizes( '["970x90","bogus","970x90"]' ) );
		$this->assertSame( [ '728x90', '300x250' ], Policy::normalize_sizes( '728x90, 300x250' ) );
		$this->assertSame( [ '728x90' ], Policy::normalize_sizes( '728X90' ) );

		$this->assertSame( [ '300x250' ], Policy::normalize_sizes( '999x999' ) );
		$this->assertSame( [ '300x250' ], Policy::normalize_sizes( [ 'bogus' ] ) );
		$this->assertSame( [ '300x250' ], Policy::normalize_sizes( '' ) );
		$this->assertSame( [ '300x250' ], Policy::normalize_sizes( null ) );
		$this->assertSame( [ '300x250' ], Policy::normalize_sizes( 42 ) );
	}

	public function test_political_flags_detects_terms_bills_urls_and_respects_word_boundaries(): void {
		$this->assertSame(
			[ 'liberal', 'vote' ],
			Policy::political_flags( [ 'Vote Liberal on Monday' ] )
		);

		$bill_flags = Policy::political_flags( [ 'Support Bill C-21 now' ] );
		$this->assertContains( 'bill c-21', $bill_flags );
		$this->assertSame( [ 'bill c', 'bill c-21' ], $bill_flags );

		$this->assertSame(
			[ 'official agent', 'paid for by' ],
			Policy::political_flags( [ 'Paid for by the official agent' ] )
		);

		$this->assertSame( [], Policy::political_flags( [ 'Spring sale on running shoes' ] ) );
		$this->assertSame( [], Policy::political_flags( [ 'Electronics deals' ] ) );
		$this->assertSame( [], Policy::political_flags( [ 'Empire Partyware' ] ) );

		$this->assertSame(
			[ 'elections' ],
			Policy::political_flags( [ 'https://example.com/elections' ] )
		);

		$this->assertSame(
			[ 'ballot', 'liberal', 'vote' ],
			Policy::political_flags( [ 'Vote now!', 'LIBERAL vote campaign', 'Ballot and liberal' ] )
		);
	}

	public function test_visitor_key_is_deterministic_rotates_by_date_and_ip_and_is_64_hex(): void {
		$k1 = Policy::visitor_key( '198.51.100.10', 'Mozilla/5.0', '2026-04-01', 'test-secret' );
		$k2 = Policy::visitor_key( '198.51.100.10', 'Mozilla/5.0', '2026-04-01', 'test-secret' );
		$k3 = Policy::visitor_key( '198.51.100.10', 'Mozilla/5.0', '2026-04-02', 'test-secret' );
		$k4 = Policy::visitor_key( '198.51.100.11', 'Mozilla/5.0', '2026-04-01', 'test-secret' );

		$this->assertSame( $k1, $k2 );
		$this->assertNotSame( $k1, $k3 );
		$this->assertNotSame( $k1, $k4 );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $k1 );
	}

	public function test_is_nc_zone_distinguishes_retired_and_active_zones(): void {
		$this->assertTrue( Policy::is_nc_zone( 'mp_profile_sidebar' ) );
		$this->assertTrue( Policy::is_nc_zone( 'archive_sidebar' ) );
		$this->assertFalse( Policy::is_nc_zone( 'global_footer' ) );
		$this->assertFalse( Policy::is_nc_zone( 'dashboard_below_hero' ) );
	}
}
