<?php
/**
 * Unit tests for pure helpers in \PublicTech\Core\Shared_Queries.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Shared_Queries;

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-access-tiers.php';
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-shared-queries.php';

final class SharedQueriesTest extends TestCase {

	public function test_new_code_and_is_code(): void {
		$seen = [];
		for ( $i = 0; $i < 20; $i++ ) {
			$code = Shared_Queries::new_code();
			$this->assertSame( 10, strlen( $code ) );
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{10}\z/', $code );
			$this->assertTrue( Shared_Queries::is_code( $code ) );
			$seen[ $code ] = true;
		}
		$this->assertCount( 20, $seen );

		$this->assertFalse( Shared_Queries::is_code( '' ) );
		$this->assertFalse( Shared_Queries::is_code( 'Abc123456' ) );       // 9 chars
		$this->assertFalse( Shared_Queries::is_code( 'Abc12345678' ) );     // 11 chars
		$this->assertFalse( Shared_Queries::is_code( 'Abc12345-7' ) );      // hyphen
		$this->assertFalse( Shared_Queries::is_code( 'Abc12345_7' ) );      // underscore
		$this->assertFalse( Shared_Queries::is_code( "Abc1234567\n" ) );    // trailing newline
	}

	public function test_valid_display_name(): void {
		$login = 'jdoe_123';
		$email = 'jane.doe@example.com';

		// Good names.
		$this->assertTrue( Shared_Queries::valid_display_name( 'Jane Doe', $login, $email ) );
		$this->assertTrue( Shared_Queries::valid_display_name( 'Éric Côté', $login, $email ) );
		$this->assertTrue( Shared_Queries::valid_display_name( "Dr. J. O'Connor-Smith", $login, $email ) );
		$this->assertTrue( Shared_Queries::valid_display_name( 'AB', $login, $email ) );
		$this->assertTrue( Shared_Queries::valid_display_name( str_repeat( 'a', 60 ), $login, $email ) );

		// Login and email rejected (case-insensitive).
		$this->assertFalse( Shared_Queries::valid_display_name( 'jdoe_123', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'JDOE_123', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'janedoe', 'JaneDoe', $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( $email, $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'JANE.DOE@EXAMPLE.COM', $login, $email ) );

		// '@' rejected.
		$this->assertFalse( Shared_Queries::valid_display_name( '@janedoe', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'Jane @ Ottawa', $login, $email ) );

		// URLs rejected.
		$this->assertFalse( Shared_Queries::valid_display_name( 'https://example.com', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'http://govdata.ca', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'www.example.com', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'example.com', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'govdata.ca', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'check my-site.org', $login, $email ) );

		// Too short / too long.
		$this->assertFalse( Shared_Queries::valid_display_name( '', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( ' ', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'A', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( '  A  ', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( str_repeat( 'a', 61 ), $login, $email ) );

		// Disallowed characters or punctuation only.
		$this->assertFalse( Shared_Queries::valid_display_name( 'Jane <script>', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( 'Jane/Doe', $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( "Jane\nDoe", $login, $email ) );
		$this->assertFalse( Shared_Queries::valid_display_name( '...', $login, $email ) );
	}

	public function test_nc_sources_for(): void {
		// Each prefix family.
		$this->assertSame( [ 'commons', 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.op_bills_bill' ] ) );
		$this->assertSame( [ 'commons', 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.parl_divisions' ] ) );
		$this->assertSame( [ 'commons', 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.hoc_exp_travel' ] ) );
		$this->assertSame( [ 'commons', 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.mp_expenditure_periods' ] ) );
		$this->assertSame( [ 'commons', 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.mps' ] ) );

		// Bills alias.
		$this->assertSame( [ 'commons', 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-bills.bills' ] ) );
		$this->assertSame( [ 'commons', 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-bills.bill_votes' ] ) );

		// IRB, asylum, Express Entry, immigration bills, precomputed reports, LMIA non-compliant.
		$this->assertSame( [ 'irb' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.irb_rpd_claims' ] ) );
		$this->assertSame( [ 'irb', 'ircc_web', 'cbsa' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.imm_asylum_claims' ] ) );
		$this->assertSame( [ 'ircc_web' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.imm_ee_draws' ] ) );
		$this->assertSame( [ 'parl' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.imm_bill_tags' ] ) );
		$this->assertSame( [ 'commons', 'parl', 'irb' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.imm_report' ] ) );
		$this->assertSame( [ 'commons', 'parl', 'irb' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.cty_report' ] ) );
		$this->assertSame( [ 'ircc_web' ], Shared_Queries::nc_sources_for( [ 'pt-grantconts-01.lmia_noncompliant_employers' ] ) );

		// Mixed sources deduplicate and follow Access_Tiers::NC_SOURCES order.
		$this->assertSame(
			[ 'commons', 'parl', 'irb', 'ircc_web', 'cbsa' ],
			Shared_Queries::nc_sources_for( [
				'pt-grantconts-01.lmia_noncompliant',
				'pt-grantconts-01.imm_asylum',
				'pt-bills.bills',
				'pt-grantconts-01.master_table',
			] )
		);

		// Non-NC tables return [].
		$this->assertSame(
			[],
			Shared_Queries::nc_sources_for( [
				'pt-grantconts-01.master_table',
				'pt-grantconts-01.imm_fact',
				'pt-grantconts-01.lmia_ridings',
				'pt-grantconts-01.agreements',
			] )
		);
		$this->assertSame( [], Shared_Queries::nc_sources_for( [] ) );
	}

	public function test_split_rows(): void {
		$empty = Shared_Queries::split_rows( [] );
		$this->assertSame( [], $empty['inline'] );
		$this->assertFalse( $empty['rest'] );

		$at_limit = array_fill( 0, Shared_Queries::INLINE_ROWS, [ 'a' => 1 ] );
		$res_eq   = Shared_Queries::split_rows( $at_limit );
		$this->assertCount( Shared_Queries::INLINE_ROWS, $res_eq['inline'] );
		$this->assertFalse( $res_eq['rest'] );

		$over_one = array_fill( 0, Shared_Queries::INLINE_ROWS + 1, [ 'a' => 1 ] );
		$res_over = Shared_Queries::split_rows( $over_one );
		$this->assertCount( Shared_Queries::INLINE_ROWS, $res_over['inline'] );
		$this->assertTrue( $res_over['rest'] );

		$over_max = array_fill( 0, Shared_Queries::MAX_ROWS + 50, [ 'a' => 1 ] );
		$res_max  = Shared_Queries::split_rows( $over_max );
		$this->assertCount( Shared_Queries::INLINE_ROWS, $res_max['inline'] );
		$this->assertTrue( $res_max['rest'] );
	}

	public function test_url_and_no_dashes(): void {
		$this->assertSame( 'https://govdata.test/q/Abc1234567/', Shared_Queries::url( 'Abc1234567' ) );
		$clean = Shared_Queries::no_dashes( "Grants \u{2014} 2020\u{2013}2024" );
		$this->assertStringNotContainsString( "\u{2014}", $clean );
		$this->assertStringNotContainsString( "\u{2013}", $clean );
	}
}
