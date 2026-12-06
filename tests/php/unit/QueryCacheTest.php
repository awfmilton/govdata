<?php
/**
 * Unit tests for pure helpers in \PublicTech\Core\Query_Cache and \PublicTech\Core\Data_Versions.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Data_Versions;
use PublicTech\Core\Query_Cache;

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-data-versions.php';
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-query-cache.php';

final class QueryCacheTest extends TestCase {

	public function test_normalize_question(): void {
		$this->assertSame(
			'what did "canada" spend in 2024',
			Query_Cache::normalize_question( "  What   did \u{201C}Canada\u{201D} spend in 2024?!  " )
		);
		$this->assertSame(
			"who's the mp for ottawa",
			Query_Cache::normalize_question( "Who\u{2019}s the MP for Ottawa..." )
		);
		$this->assertSame(
			'québec grants in 2023',
			Query_Cache::normalize_question( "Québec\tgrants\nin\u{00A0}2023 ? ! ." )
		);
		$this->assertSame( '', Query_Cache::normalize_question( '   ???  ' ) );
	}

	public function test_exact_key_stability(): void {
		$norm = Query_Cache::normalize_question( 'Top 10 grant recipients in 2024?' );
		$k1   = Query_Cache::exact_key( 'ai', $norm );
		$k2   = Query_Cache::exact_key( 'AI', Query_Cache::normalize_question( '  top   10 grant recipients in 2024! ' ) );
		$knlp = Query_Cache::exact_key( 'nlp', $norm );

		$this->assertSame( 40, strlen( $k1 ) );
		$this->assertSame( $k1, $k2 );
		$this->assertNotSame( $k1, $knlp );
	}

	public function test_qb_key_ignores_filter_order_and_whitespace_but_not_values(): void {
		$spec_a = [
			'schema'  => 'pt-grantconts-01',
			'table'   => 'Master_Table',
			'filters' => [
				[ 'col' => 'year', 'op' => '=', 'val' => ' 2024 ' ],
				[ 'col' => 'province', 'op' => '=', 'val' => '  ON  ' ],
			],
			'order'   => '  Agreement_Value   DESC  ',
			'offset'  => 0,
		];
		$spec_b = [
			'schema'  => ' pt-grantconts-01 ',
			'table'   => 'master_table',
			'filters' => [
				[ 'col' => 'PROVINCE', 'op' => '=', 'val' => 'ON' ],
				[ 'col' => 'year', 'op' => '=', 'val' => '2024' ],
			],
			'order'   => 'agreement_value desc',
			'offset'  => 0,
		];
		$spec_diff_val = $spec_b;
		$spec_diff_val['filters'][0]['val'] = 'QC';

		$spec_diff_offset = $spec_b;
		$spec_diff_offset['offset'] = 100;

		$spec_diff_order = $spec_b;
		$spec_diff_order['order'] = 'agreement_value asc';

		$ka = Query_Cache::qb_key( $spec_a );
		$kb = Query_Cache::qb_key( $spec_b );

		$this->assertSame( 40, strlen( $ka ) );
		$this->assertSame( $ka, $kb );
		$this->assertNotSame( $ka, Query_Cache::qb_key( $spec_diff_val ) );
		$this->assertNotSame( $ka, Query_Cache::qb_key( $spec_diff_offset ) );
		$this->assertNotSame( $ka, Query_Cache::qb_key( $spec_diff_order ) );
	}

	public function test_hard_signature(): void {
		$this->assertSame( sha1( '' ), Query_Cache::hard_signature( '' ) );
		$this->assertSame( sha1( '' ), Query_Cache::hard_signature( 'Who is the Minister of Finance?' ) );

		// Years differ.
		$this->assertNotSame(
			Query_Cache::hard_signature( 'Total grants in 2023' ),
			Query_Cache::hard_signature( 'Total grants in 2024' )
		);

		// Bill codes match regardless of case or "Bill" prefix.
		$this->assertSame(
			Query_Cache::hard_signature( 'How did MPs vote on Bill C-69?' ),
			Query_Cache::hard_signature( 'Summary of c-69' )
		);
		$this->assertNotSame(
			Query_Cache::hard_signature( 'Bill C-69' ),
			Query_Cache::hard_signature( 'Bill S-69' )
		);

		// Postal codes match regardless of spacing/casing, differ for different codes.
		$this->assertSame(
			Query_Cache::hard_signature( 'Federal grants in K1A 0A6' ),
			Query_Cache::hard_signature( 'Spending for postal code k1a0a6' )
		);
		$this->assertNotSame(
			Query_Cache::hard_signature( 'Federal grants in K1A 0A6' ),
			Query_Cache::hard_signature( 'Federal grants in M5V 3L9' )
		);

		// Decimals and comma-formatted numbers.
		$this->assertSame(
			Query_Cache::hard_signature( 'Grants over $1,000,000 in 2024' ),
			Query_Cache::hard_signature( '2024 funding above 1000000' )
		);
		$this->assertNotSame(
			Query_Cache::hard_signature( 'Grants over 1.5 million' ),
			Query_Cache::hard_signature( 'Grants over 2.5 million' )
		);
	}

	public function test_has_personal_info_positives(): void {
		// Email addresses.
		$this->assertTrue( Query_Cache::has_personal_info( 'Find grants for alice@example.com' ) );
		$this->assertTrue( Query_Cache::has_personal_info( 'Contact john.doe+test@parl.gc.ca' ) );

		// North American phone numbers.
		$this->assertTrue( Query_Cache::has_personal_info( 'Call 613-555-0199 about grants' ) );
		$this->assertTrue( Query_Cache::has_personal_info( 'Phone (613) 555 0199' ) );
		$this->assertTrue( Query_Cache::has_personal_info( 'Reach me at +1 613 555 0199' ) );
		$this->assertTrue( Query_Cache::has_personal_info( 'Number 6135550199' ) );

		// 9-digit SIN-like numbers.
		$this->assertTrue( Query_Cache::has_personal_info( 'My SIN is 123 456 789.' ) );
		$this->assertTrue( Query_Cache::has_personal_info( 'Check 123-456-789 please' ) );
		$this->assertTrue( Query_Cache::has_personal_info( 'ID 123456789' ) );
	}

	public function test_has_personal_info_negatives(): void {
		// Years, dollar amounts, bill numbers and postal codes are NOT personal info.
		$this->assertFalse( Query_Cache::has_personal_info( 'Total federal grants in 2023 and 2024' ) );
		$this->assertFalse( Query_Cache::has_personal_info( 'Contracts over $1,500,000 from 2021-22' ) );
		$this->assertFalse( Query_Cache::has_personal_info( 'Funding above $123456789 in Ontario' ) );
		$this->assertFalse( Query_Cache::has_personal_info( 'Spending above $100,000,000 in 2024' ) );
		$this->assertFalse( Query_Cache::has_personal_info( 'How did parties vote on Bill C-69 and S-215?' ) );
		$this->assertFalse( Query_Cache::has_personal_info( 'Grants in postal code K1A 0A6 and M5V-3L9' ) );
		$this->assertFalse( Query_Cache::has_personal_info( 'Agreement amount 123456789.50' ) );
	}

	public function test_pack_and_unpack_vector_round_trip(): void {
		$vec      = [ 0.0, 1.0, -0.5, 0.123456, 3.141592 ];
		$packed   = Query_Cache::pack_vector( $vec );
		$unpacked = Query_Cache::unpack_vector( $packed );

		$this->assertSame( count( $vec ) * 4, strlen( $packed ) );
		$this->assertCount( count( $vec ), $unpacked );
		foreach ( $vec as $i => $expected ) {
			$this->assertEqualsWithDelta( $expected, $unpacked[ $i ], 1e-6 );
		}

		$this->assertSame( '', Query_Cache::pack_vector( [] ) );
		$this->assertSame( [], Query_Cache::unpack_vector( '' ) );
		$this->assertSame( [], Query_Cache::unpack_vector( 'abc' ) );
	}

	public function test_cosine_similarity(): void {
		$this->assertEqualsWithDelta( 1.0, Query_Cache::cosine( [ 1.0, 0.0 ], [ 1.0, 0.0 ] ), 1e-9 );
		$this->assertEqualsWithDelta( 1.0, Query_Cache::cosine( [ 1.0, 2.0 ], [ 2.0, 4.0 ] ), 1e-9 );
		$this->assertEqualsWithDelta( 0.0, Query_Cache::cosine( [ 1.0, 0.0 ], [ 0.0, 1.0 ] ), 1e-9 );
		$this->assertEqualsWithDelta( -1.0, Query_Cache::cosine( [ 1.0, 0.0 ], [ -1.0, 0.0 ] ), 1e-9 );
		$this->assertSame( 0.0, Query_Cache::cosine( [], [] ) );
		$this->assertSame( 0.0, Query_Cache::cosine( [ 1.0 ], [ 1.0, 2.0 ] ) );
		$this->assertSame( 0.0, Query_Cache::cosine( [ 0.0, 0.0 ], [ 1.0, 0.0 ] ) );
	}

	public function test_status_line_texts_and_no_dashes(): void {
		$cases = [
			[ 'exact', 'December 5, 2026', 'Answered from a recent identical question; the data has not changed since. Data as of December 5, 2026.' ],
			[ 'similar', 'December 5, 2026', 'Answered from a similar question asked before; the data has not changed since. Data as of December 5, 2026.' ],
			[ 'qb', 'December 5, 2026', 'Answered from a recent identical query; the data has not changed since. Data as of December 5, 2026.' ],
			[ 'exact', '', 'Answered from a recent identical question; the data has not changed since.' ],
		];

		foreach ( $cases as [ $how, $as_of, $expected ] ) {
			$line = Query_Cache::status_line( $how, $as_of );
			$this->assertSame( $expected, $line );
			$this->assertStringNotContainsString( "\u{2014}", $line );
			$this->assertStringNotContainsString( "\u{2013}", $line );
		}
	}

	public function test_data_versions_split_ref(): void {
		$this->assertSame( [ 'pt-grantconts-01', 'master_table' ], Data_Versions::split_ref( 'pt-grantconts-01.master_table' ) );
		$this->assertSame( [ 'pt-bills', 'bill_votes' ], Data_Versions::split_ref( 'pt-bills.Bill_Votes' ) );
		$this->assertSame( [ 'my.host-01', 'grants' ], Data_Versions::split_ref( 'my.host-01.GRANTS' ) );
		$this->assertSame( [ 'simple', 'table_name' ], Data_Versions::split_ref( 'simple.Table_Name' ) );
		$this->assertSame( [ 'pt-bills', '%' ], Data_Versions::split_ref( 'pt-bills.%' ) );
		$this->assertSame( [ '', 'master_table' ], Data_Versions::split_ref( 'master_table' ) );
		$this->assertSame( [ '', '' ], Data_Versions::split_ref( '   ' ) );
	}

	public function test_data_versions_pattern_matches_and_as_of(): void {
		$this->assertTrue( Data_Versions::pattern_matches( 'pt-bills.%', 'pt-bills.bills' ) );
		$this->assertTrue( Data_Versions::pattern_matches( 'pt-bills.bill_%', 'pt-bills.bill_votes' ) );
		$this->assertFalse( Data_Versions::pattern_matches( 'pt-bills.bill_%', 'pt-bills.bills' ) );
		$this->assertTrue( Data_Versions::pattern_matches( 'pt-bills.bills', 'pt-bills.Bills' ) );
		$this->assertFalse( Data_Versions::pattern_matches( 'pt-bills.bills', 'pt-bills.bill_votes' ) );

		$this->assertSame(
			'December 5, 2026',
			Data_Versions::as_of( [
				'pt-bills.bills'                => '2026-12-01 10:00:00',
				'pt-grantconts-01.master_table' => 'start:2026-11-01 00:00:00|bump:2026-12-05 14:30:00',
			] )
		);
		// Unchanged since the server started: the data is as of that time at least.
		$this->assertSame(
			'November 1, 2026',
			Data_Versions::as_of( [
				'pt-grantconts-01.master_table' => 'start:2026-11-01 00:00:00',
				'pt-bills.bills'                => 'unknown',
			] )
		);
		$this->assertSame( '', Data_Versions::as_of( [] ) );
	}

	public function test_is_fresh(): void {
		$refs   = [ 'pt-grantconts-01.master_table', 'pt-bills.bills' ];
		$stored = [
			'pt-grantconts-01.master_table' => '2026-12-01 10:00:00',
			'pt-bills.bills'                => 'start:2026-11-01 00:00:00|bump:2026-12-05 14:30:00',
		];

		$this->assertTrue( Query_Cache::is_fresh( $refs, $stored, $stored ) );

		$changed = $stored;
		$changed['pt-bills.bills'] = 'start:2026-11-01 00:00:00|bump:2026-12-06 00:00:00';
		$this->assertFalse( Query_Cache::is_fresh( $refs, $stored, $changed ) );

		$unknown = $stored;
		$unknown['pt-bills.bills'] = 'unknown';
		$this->assertFalse( Query_Cache::is_fresh( $refs, $unknown, $unknown ) );
		$this->assertFalse( Query_Cache::is_fresh( [], [], [] ) );
	}
}
