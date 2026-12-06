<?php
/**
 * MCP limits (owner, 2026-12-06): a daily limit on every tier; a monthly live-data budget on Analyst (100) and
 * Newsroom (500), separate from their daily limit; Institutional 30,000 a day and 100,000 a month in total.
 * Counters are keyed by the UTC day and calendar month, so they reset when either changes.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Access_Tiers;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-access-tiers.php';

final class McpLimitsTest extends TestCase {

	private function tier( string $slug ): array {
		$m = new \ReflectionMethod( Access_Tiers::class, 'tiers' );
		$m->setAccessible( true );
		return $m->invoke( Access_Tiers::instance() )[ $slug ];
	}

	private function used( int $day = 0, int $month = 0, int $data = 0 ): array {
		return [ 'day' => $day, 'month' => $month, 'data_month' => $data ];
	}

	public function test_analyst_live_data_is_a_separate_monthly_budget(): void {
		$q = $this->tier( 'analyst' );
		[ $ok, $why, $add ] = Access_Tiers::mcp_decide( $q, 'data', $this->used( 1_000, 0, 99 ) );
		$this->assertTrue( $ok, 'the 100th live-data call is allowed, even with the daily limit used up' );
		$this->assertSame( [ 'day' => 0, 'month' => 0, 'data_month' => 1 ], $add, 'live data does not count toward the day' );
		[ $ok, $why ] = Access_Tiers::mcp_decide( $q, 'data', $this->used( 0, 0, 100 ) );
		$this->assertFalse( $ok );
		$this->assertSame( 'data_monthly', $why );
		[ $ok ] = Access_Tiers::mcp_decide( $q, 'pages', $this->used( 5, 5, 100 ) );
		$this->assertTrue( $ok, 'page tools still work when the live-data budget is spent' );
		[ $ok, $why ] = Access_Tiers::mcp_decide( $q, 'pages', $this->used( 1_000 ) );
		$this->assertFalse( $ok );
		$this->assertSame( 'daily', $why );
	}

	public function test_newsroom_budget_is_500(): void {
		$q = $this->tier( 'newsroom' );
		$this->assertTrue( Access_Tiers::mcp_decide( $q, 'data', $this->used( 0, 0, 499 ) )[0] );
		$this->assertSame( 'data_monthly', Access_Tiers::mcp_decide( $q, 'data', $this->used( 0, 0, 500 ) )[1] );
	}

	public function test_institutional_daily_and_monthly_totals(): void {
		$q = $this->tier( 'institutional' );
		[ $ok, , $add ] = Access_Tiers::mcp_decide( $q, 'data', $this->used( 29_999, 99_999 ) );
		$this->assertTrue( $ok );
		$this->assertSame( [ 'day' => 1, 'month' => 1, 'data_month' => 1 ], $add, 'every call counts toward the day and the month' );
		$this->assertSame( 'daily', Access_Tiers::mcp_decide( $q, 'data', $this->used( 30_000, 10 ) )[1] );
		$this->assertSame( 'monthly', Access_Tiers::mcp_decide( $q, 'pages', $this->used( 10, 100_000 ) )[1] );
	}

	public function test_free_has_no_monthly_total_and_no_live_data_budget(): void {
		$q = $this->tier( 'free' );
		$this->assertTrue( Access_Tiers::mcp_decide( $q, 'pages', $this->used( 199, 999_999 ) )[0], 'no monthly total on free' );
		$this->assertSame( 'daily', Access_Tiers::mcp_decide( $q, 'pages', $this->used( 200 ) )[1] );
		$this->assertSame( 'data_monthly', Access_Tiers::mcp_decide( $q, 'data', $this->used() )[1], 'a zero live-data budget refuses (the tier gate refuses first anyway)' );
	}

	public function test_counters_reset_with_the_utc_day_and_month(): void {
		$dec31 = gmmktime( 23, 59, 59, 12, 31, 2026 );
		$jan1  = $dec31 + 1;
		$a     = Access_Tiers::mcp_keys( 7, $dec31 );
		$b     = Access_Tiers::mcp_keys( 7, $jan1 );
		$this->assertNotSame( $a['day'], $b['day'] );
		$this->assertNotSame( $a['month'], $b['month'], 'monthly total resets on the 1st' );
		$this->assertNotSame( $a['data_month'], $b['data_month'], 'live-data budget resets on the 1st' );
		$mid = Access_Tiers::mcp_keys( 7, gmmktime( 12, 0, 0, 12, 15, 2026 ) );
		$this->assertSame( $a['month'], $mid['month'], 'same month, same monthly counter' );
		$this->assertNotSame( $a['day'], $mid['day'] );
		$this->assertNotSame( Access_Tiers::mcp_keys( 8, $dec31 )['day'], $a['day'], 'per account' );

		$r = Access_Tiers::mcp_resets( gmmktime( 10, 0, 0, 12, 6, 2026 ) );
		$this->assertSame( '2026-12-07T00:00:00Z', $r['day'] );
		$this->assertSame( '2027-01-01T00:00:00Z', $r['month'] );
		$this->assertSame( '2026-03-01T00:00:00Z', Access_Tiers::mcp_resets( gmmktime( 0, 0, 0, 2, 28, 2026 ) )['month'] );
	}

	public function test_limit_messages_name_the_limit_and_enterprise(): void {
		$usage = [ 'day' => [ 200, 200 ], 'month' => [ 0, null ], 'data_month' => [ 100, 100 ], 'resets' => [ 'day' => '2026-12-07T00:00:00Z', 'month' => '2027-01-01T00:00:00Z' ] ];
		$m = Access_Tiers::mcp_limit_message( 'data_monthly', [ 'label' => 'Analyst' ], $usage );
		$this->assertStringContainsString( 'Monthly live-data MCP limit', $m );
		$this->assertStringContainsString( '2027-01-01', $m );
		$this->assertStringContainsString( 'Enterprise', $m );
		$this->assertStringContainsString( Access_Tiers::ENTERPRISE_CONTACT, $m );
		$this->assertStringContainsString( 'Daily MCP limit', Access_Tiers::mcp_limit_message( 'daily', [ 'label' => 'Free' ], $usage ) );
		$this->assertStringContainsString( '2026-12-07', Access_Tiers::mcp_limit_message( 'daily', [ 'label' => 'Free' ], $usage ) );
		$this->assertStringContainsString( 'Monthly MCP limit', Access_Tiers::mcp_limit_message( 'monthly', [ 'label' => 'Institutional' ], $usage ) );
	}
}
