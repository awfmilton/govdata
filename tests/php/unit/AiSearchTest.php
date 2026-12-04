<?php
/**
 * AI search safety: the read-only query check and the IP block list.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\AI_Search;

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $k, $d = false ) { return $GLOBALS['pt_test_options'][ $k ] ?? $d; }
}
if ( ! function_exists( 'PublicTech\Core\get_option' ) ) {
	eval( 'namespace PublicTech\Core; function get_option( $k, $d = false ) { return $GLOBALS["pt_test_options"][ $k ] ?? $d; }' ); // phpcs:ignore Squiz.PHP.Eval
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-ai-search.php';

final class AiSearchTest extends TestCase {

	private function catalog(): array {
		return [ 'tables' => [ [ 'name' => 'master_table' ], [ 'name' => 'parl_divisions' ], [ 'name' => 'parl_division_votes' ], [ 'name' => 'mps' ],
			[ 'name' => 'bills', 'db' => 'bills' ], [ 'name' => 'bill_votes', 'db' => 'bills' ], [ 'name' => 'bill_member_votes', 'db' => 'bills' ],
			[ 'name' => 'bill_texts', 'db' => 'bills' ], [ 'name' => 'politicians', 'db' => 'bills' ] ] ];
	}

	private function ok( string $sql ): string {
		$r = AI_Search::validate_sql( $sql, $this->catalog() );
		$this->assertIsString( $r, 'expected accepted: ' . $sql . ' -> ' . ( is_object( $r ) ? $r->get_error_message() : '' ) );
		return $r;
	}

	private function no( string $sql ): void {
		$this->assertInstanceOf( \WP_Error::class, AI_Search::validate_sql( $sql, $this->catalog() ), 'expected rejected: ' . $sql );
	}

	public function test_accepts_reads_and_forces_limit(): void {
		$this->assertStringEndsWith( 'LIMIT 100', $this->ok( 'SELECT owner_org_en, SUM(agreement_value) AS total FROM master_table GROUP BY owner_org_en ORDER BY total DESC' ) );
		$this->assertStringEndsWith( 'LIMIT 100', $this->ok( "SELECT * FROM mps WHERE province = 'ON' LIMIT 5000" ) );
		$this->assertMatchesRegularExpression( '/LIMIT 10$/i', $this->ok( "select * from mps where party = 'NDP' limit 10;" ) );
		$this->ok( 'WITH v AS (SELECT person_id, COUNT(*) n FROM parl_division_votes GROUP BY person_id) SELECT * FROM v ORDER BY n DESC LIMIT 10' );
		$this->ok( "SELECT d.subject FROM parl_divisions d JOIN parl_division_votes v ON v.division_no = d.division_no WHERE d.subject LIKE '%update the act%' LIMIT 5" );
		$this->ok( "SELECT * FROM grantconts.mps WHERE last_name = 'Joly' LIMIT 3" );
		$this->ok( 'SELECT COUNT(*) AS n FROM master_table' );                          // size questions are fine
		$this->ok( 'SELECT * FROM master_table WHERE id = 42' );                        // one record is a lookup, not a batch
		$this->ok( "SELECT * FROM master_table WHERE id > 1000 AND recipient_province = 'NS' LIMIT 50" );
	}

	/** Owner rule: insights and their raw rows, never a whole table, pages of one, or id-range batches. */
	public function test_rejects_bulk_export(): void {
		foreach ( [
			'SELECT * FROM mps', 'SELECT * FROM mps LIMIT 100', 'SELECT first_name, last_name FROM mps ORDER BY last_name',
			'SELECT * FROM master_table LIMIT 100 OFFSET 100', 'SELECT * FROM master_table LIMIT 100, 100',
			'SELECT * FROM master_table WHERE 1=1', 'SELECT * FROM master_table WHERE TRUE', 'SELECT * FROM mps WHERE party IS NOT NULL',
			'SELECT * FROM master_table WHERE id > 5000', 'SELECT * FROM master_table WHERE id BETWEEN 1 AND 100',
			'SELECT * FROM master_table WHERE id >= 100 AND id < 200', 'SELECT * FROM parl_division_votes WHERE person_id > 0',
			'SELECT * FROM master_table WHERE id IN (1,2,3,4,5,6,7,8,9,10,11,12)',
			'SELECT * FROM master_table m WHERE m.id > 100 OR 1=1',
		] as $sql ) {
			$this->no( $sql );
		}
	}

	public function test_rejects_writes_and_tricks(): void {
		foreach ( [
			'DELETE FROM mps', 'UPDATE mps SET party = 1', 'INSERT INTO mps VALUES (1)', 'DROP TABLE mps',
			'SELECT * FROM mps; DROP TABLE mps', 'SELECT * FROM mps -- comment', 'SELECT * FROM mps /* x */', 'SELECT * FROM mps # x',
			'SELECT * INTO OUTFILE "/tmp/x" FROM mps', 'SELECT LOAD_FILE("/etc/passwd")', 'SELECT SLEEP(10)', 'SELECT BENCHMARK(1e9, MD5(1))',
			'SELECT * FROM mps FOR UPDATE', 'SELECT * FROM mps LOCK IN SHARE MODE', 'SELECT @@version', 'SET @a = 1',
			'SELECT * FROM information_schema.tables', 'SELECT * FROM mysql.user', 'SELECT * FROM otherdb.users',
			'SELECT * FROM wp_users', 'SHOW TABLES', 'CALL proc()', 'SELECT GET_LOCK("a", 10)',
			'SELECT id FROM op_hansards_statement WHERE content_en LIKE "%tax%"', 'SELECT * FROM master_table WHERE MATCH(recipient_legal_name) AGAINST ("x")',
		] as $sql ) {
			$this->no( $sql );
		}
	}

	public function test_blocklist_matches_ips_and_ranges(): void {
		$GLOBALS['pt_test_options'][ AI_Search::OPT_BLOCKED ] = "203.0.113.7\n198.51.100.0/24\n2001:db8::/32";
		$this->assertTrue( AI_Search::is_blocked( '203.0.113.7' ) );
		$this->assertFalse( AI_Search::is_blocked( '203.0.113.8' ) );
		$this->assertTrue( AI_Search::is_blocked( '198.51.100.250' ) );
		$this->assertFalse( AI_Search::is_blocked( '198.51.101.1' ) );
		$this->assertTrue( AI_Search::is_blocked( '2001:db8:1::5' ) );
		$this->assertFalse( AI_Search::is_blocked( '2001:db9::1' ) );
		$this->assertFalse( AI_Search::is_blocked( 'not-an-ip' ) );
	}

	public function test_bills_database_queries(): void {
		// One database per query; bill tables run on govdata_bills.
		$this->ok( "SELECT COUNT(*) AS n FROM bill_member_votes mv JOIN bill_votes v ON v.id = mv.vote_id JOIN politicians p ON p.politician_id = mv.politician_id WHERE p.name = 'Michelle Rempel Garner' AND v.on_bill = 1 AND mv.vote = 'Y'" );
		$this->no( 'SELECT b.number, m.agreement_value FROM bills b JOIN master_table m ON m.recipient_legal_name = b.sponsor_name WHERE b.id = 5' );
		// Full-text search is allowed on bill tables only.
		$this->ok( "SELECT b.slug, COUNT(*) AS n FROM bill_texts t JOIN bills b ON b.id = t.bill_id WHERE MATCH(t.text_en) AGAINST('+refugee +claimant' IN BOOLEAN MODE) GROUP BY b.slug ORDER BY n DESC LIMIT 10" );
		$this->no( "SELECT COUNT(*) AS n FROM master_table WHERE MATCH(description_eng) AGAINST('housing')" );
		// Database prefixes are accepted for the two known databases and removed.
		$r = $this->ok( 'SELECT COUNT(*) AS n FROM govdata_bills.bills WHERE outcome = \'law\'' );
		$this->assertStringNotContainsString( 'govdata_bills.', $r );
		$this->no( 'SELECT COUNT(*) AS n FROM otherdb.bills WHERE id = 1' );
	}
}
