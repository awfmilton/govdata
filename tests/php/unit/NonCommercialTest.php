<?php
/**
 * Non-commercial data is never limited by tier (owner, 2026-12-05): which tables count as non-commercial, how an AI
 * search query is judged from the tables it reads, and the chart sources that every account may save.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Access_Tiers;
use PublicTech\Core\AI_Search;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-access-tiers.php';
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-ai-search.php';

final class NonCommercialTest extends TestCase {

	private function catalog(): array {
		return [ 'tables' => [ [ 'name' => 'master_table' ], [ 'name' => 'recipients' ], [ 'name' => 'imm_fact' ], [ 'name' => 'op_votes_membervote' ],
			[ 'name' => 'op_core_politician' ], [ 'name' => 'irb_rpd_claims' ], [ 'name' => 'imm_asylum' ], [ 'name' => 'hoc_exp_summary' ],
			[ 'name' => 'mps' ], [ 'name' => 'parl_divisions' ], [ 'name' => 'law_instruments' ], [ 'name' => 'lob_communication_primary' ],
			[ 'name' => 'bills', 'db' => 'bills' ], [ 'name' => 'politicians', 'db' => 'bills' ] ] ];
	}

	private function scope( string $sql ): string {
		return AI_Search::nc_scope( AI_Search::sql_tables( $sql, $this->catalog() ) );
	}

	public function test_non_commercial_tables(): void {
		foreach ( [ 'op_votes_membervote', 'op_hansards_statement', 'parl_divisions', 'hoc_exp_summary', 'mps', 'mp_hansard_report',
			'mp_persons', 'irb_rpd_claims', 'imm_asylum', 'imm_asylum_revisions', 'imm_ee_draws', 'imm_bill_tags', 'imm_report', 'cty_report' ] as $t ) {
			$this->assertTrue( Access_Tiers::is_nc_table( $t ), $t );
		}
		foreach ( [ 'master_table', 'recipients', 'imm_fact', 'law_instruments', 'aid_hpds', 'cty_oda', 'mpsx', 'lob_communication_primary' ] as $t ) {
			$this->assertFalse( Access_Tiers::is_nc_table( $t ), $t );
		}
		$this->assertTrue( Access_Tiers::is_nc_table( 'anything', 'bills' ), 'every govdata_bills table is non-commercial' );
	}

	public function test_query_only_non_commercial(): void {
		$this->assertSame( 'only', $this->scope( 'SELECT COUNT(*) FROM op_votes_membervote v JOIN op_core_politician p ON p.id = v.politician_id' ) );
		$this->assertSame( 'only', $this->scope( 'SELECT year, SUM(referred) FROM grantconts.irb_rpd_claims GROUP BY year' ) );
		$this->assertSame( 'only', $this->scope( 'SELECT COUNT(*) FROM bills WHERE status = "x"' ), 'govdata_bills via the catalog' );
		$this->assertSame( 'only', $this->scope( 'SELECT * FROM govdata_bills.anything WHERE x = 1' ), 'govdata_bills via the prefix' );
		$this->assertSame( 'only', $this->scope( 'WITH t AS (SELECT * FROM imm_asylum WHERE grain = "year") SELECT COUNT(*) FROM t' ), 'CTE names are not tables' );
	}

	public function test_query_mixed_counts_as_non_commercial(): void {
		$this->assertSame( 'mixed', $this->scope( 'SELECT m.last_name, SUM(a.agreement_value) FROM master_table a JOIN mps m ON m.mp_id = a.mp_id GROUP BY 1' ) );
		$this->assertSame( 'mixed', $this->scope( "SELECT * FROM imm_fact f WHERE f.country_id IN (SELECT country_id FROM irb_rpd_claims WHERE year = 2024)" ) );
	}

	public function test_query_open_data_counts(): void {
		$this->assertSame( '', $this->scope( 'SELECT COUNT(*) FROM master_table WHERE recipient_province = "ON"' ) );
		$this->assertSame( '', $this->scope( "SELECT * FROM recipients WHERE name = 'FROM op_votes_membervote'" ), 'table names inside strings do not count' );
		$this->assertSame( '', $this->scope( '' ) );
		$this->assertSame( '', AI_Search::nc_scope( [] ) );
	}

	public function test_answer_tells_the_visitor(): void {
		$this->assertSame( [ 'nc' => false ], AI_Search::nc_fields( '' ) );
		$only = AI_Search::nc_fields( 'only' );
		$this->assertSame( 'This question used only non-commercial data, so it did not count toward your limit.', $only['nc_note'] );
		$this->assertStringContainsString( 'did not count toward your limit', AI_Search::nc_fields( 'mixed' )['nc_note'] );
	}
}
