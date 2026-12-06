<?php
/**
 * Unit tests for pure helpers in \PublicTech\Core\Bill_Pages.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace {
	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( $args, string $url = '' ): string {
			if ( ! is_array( $args ) || ! $args ) {
				return $url;
			}
			$sep = str_contains( $url, '?' ) ? '&' : '?';
			return $url . $sep . http_build_query( $args, '', '&', PHP_QUERY_RFC1738 );
		}
	}
}

namespace PublicTech\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use PublicTech\Core\Bill_Pages;

	require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-bill-pages.php';

	final class BillPagesTest extends TestCase {

		public function test_parse_slug(): void {
			$this->assertSame( [ 'session' => '45-1', 'number' => 'C-3' ], Bill_Pages::parse_slug( '45-1/c-3' ) );
			$this->assertSame( [ 'session' => '45-1', 'number' => 'C-3' ], Bill_Pages::parse_slug( '45-1/C-3' ) );
			$this->assertSame( [ 'session' => '45-1', 'number' => 'C-3' ], Bill_Pages::parse_slug( '45-1/c-3/' ) );
			$this->assertSame( [ 'session' => '35-2', 'number' => 'S-215A' ], Bill_Pages::parse_slug( '35-2/s-215a' ) );
			$this->assertSame( [ 'session' => '9-1', 'number' => 'C-1234' ], Bill_Pages::parse_slug( '9-1/c-1234' ) );

			// Bad sessions.
			$this->assertNull( Bill_Pages::parse_slug( '' ) );
			$this->assertNull( Bill_Pages::parse_slug( '451-1/c-3' ) );
			$this->assertNull( Bill_Pages::parse_slug( '45-10/c-3' ) );
			$this->assertNull( Bill_Pages::parse_slug( 'ab-1/c-3' ) );
			$this->assertNull( Bill_Pages::parse_slug( '45/c-3' ) );

			// Bad numbers or extra segments.
			$this->assertNull( Bill_Pages::parse_slug( '45-1/cc-3' ) );
			$this->assertNull( Bill_Pages::parse_slug( '45-1/c-12345' ) );
			$this->assertNull( Bill_Pages::parse_slug( '45-1/c-3ab' ) );
			$this->assertNull( Bill_Pages::parse_slug( '45-1/c3' ) );
			$this->assertNull( Bill_Pages::parse_slug( '45-1/c-3/vote/1' ) );
			$this->assertNull( Bill_Pages::parse_slug( "45-1/c-3\n" ) );
		}

		public function test_type_of_and_type_label(): void {
			$this->assertSame( 'government', Bill_Pages::type_of( 'House Government Bill' ) );
			$this->assertSame( 'government', Bill_Pages::type_of( 'Senate Government Bill' ) );
			$this->assertSame( 'private', Bill_Pages::type_of( "Private Member\u{2019}s Bill" ) );
			$this->assertSame( 'senate', Bill_Pages::type_of( 'Senate Public Bill' ) );
			$this->assertSame( 'senate', Bill_Pages::type_of( 'Senate Private Bill' ) );
			$this->assertSame( 'other', Bill_Pages::type_of( '' ) );
			$this->assertSame( 'other', Bill_Pages::type_of( 'Something else' ) );

			$this->assertSame( 'Government bill', Bill_Pages::type_label( 'government' ) );
			$this->assertSame( "Private member\u{2019}s bill", Bill_Pages::type_label( 'private' ) );
			$this->assertSame( 'Senate public or private bill', Bill_Pages::type_label( 'senate' ) );
			$this->assertSame( 'Bill', Bill_Pages::type_label( 'other' ) );
		}

		public function test_outcome_label(): void {
			$this->assertSame( 'Became law', Bill_Pages::outcome_label( 'law' ) );
			$this->assertSame( 'Before Parliament', Bill_Pages::outcome_label( 'active' ) );
			$this->assertSame( 'Died on the order paper', Bill_Pages::outcome_label( 'died' ) );
			$this->assertSame( 'Defeated', Bill_Pages::outcome_label( 'defeated' ) );
			$this->assertSame( 'Not proceeded with', Bill_Pages::outcome_label( 'not_proceeded' ) );
			$this->assertSame( 'Pro forma bill', Bill_Pages::outcome_label( 'pro_forma' ) );
			$this->assertSame( 'Unknown', Bill_Pages::outcome_label( 'unknown' ) );
			$this->assertSame( 'Unknown', Bill_Pages::outcome_label( '' ) );
		}

		public function test_vote_type_label_and_vote_label(): void {
			$this->assertSame( 'Second reading', Bill_Pages::vote_type_label( 'second_reading' ) );
			$this->assertSame( 'Third reading', Bill_Pages::vote_type_label( 'third_reading' ) );
			$this->assertSame( 'Report stage concurrence', Bill_Pages::vote_type_label( 'report_concurrence' ) );
			$this->assertSame( 'Senate amendments', Bill_Pages::vote_type_label( 'senate_amendments' ) );
			$this->assertSame( 'Report stage amendment', Bill_Pages::vote_type_label( 'report_amendment' ) );
			$this->assertSame( 'Amendment', Bill_Pages::vote_type_label( 'amendment' ) );
			$this->assertSame( 'Subamendment', Bill_Pages::vote_type_label( 'subamendment' ) );
			$this->assertSame( 'Time allocation', Bill_Pages::vote_type_label( 'time_allocation' ) );
			$this->assertSame( 'Previous question', Bill_Pages::vote_type_label( 'previous_question' ) );
			$this->assertSame( 'Committee report', Bill_Pages::vote_type_label( 'committee_report' ) );
			$this->assertSame( 'Other motion', Bill_Pages::vote_type_label( 'other' ) );
			$this->assertSame( 'Other motion', Bill_Pages::vote_type_label( 'anything_else' ) );

			$this->assertSame( 'Yea', Bill_Pages::vote_label( 'Y' ) );
			$this->assertSame( 'Nay', Bill_Pages::vote_label( 'N' ) );
			$this->assertSame( 'Paired', Bill_Pages::vote_label( 'P' ) );
			$this->assertSame( 'Did not vote', Bill_Pages::vote_label( 'A' ) );
			$this->assertSame( 'Yea', Bill_Pages::vote_label( 'y' ) );
		}

		public function test_session_label(): void {
			$this->assertSame( '1st Parliament, 1st session', Bill_Pages::session_label( '1-1' ) );
			$this->assertSame( '2nd Parliament, 2nd session', Bill_Pages::session_label( '2-2' ) );
			$this->assertSame( '3rd Parliament, 3rd session', Bill_Pages::session_label( '3-3' ) );
			$this->assertSame( '11th Parliament, 1st session', Bill_Pages::session_label( '11-1' ) );
			$this->assertSame( '12th Parliament, 2nd session', Bill_Pages::session_label( '12-2' ) );
			$this->assertSame( '13th Parliament, 3rd session', Bill_Pages::session_label( '13-3' ) );
			$this->assertSame( '21st Parliament, 1st session', Bill_Pages::session_label( '21-1' ) );
			$this->assertSame( '22nd Parliament, 2nd session', Bill_Pages::session_label( '22-2' ) );
			$this->assertSame( '41st Parliament, 2nd session', Bill_Pages::session_label( '41-2' ) );
			$this->assertSame( '45th Parliament, 1st session', Bill_Pages::session_label( '45-1' ) );
		}

		public function test_fmt_date(): void {
			$this->assertSame( 'December 6, 2026', Bill_Pages::fmt_date( '2026-12-06' ) );
			$this->assertSame( 'January 5, 2025', Bill_Pages::fmt_date( '2025-01-05 14:30:00' ) );
			$this->assertSame( '', Bill_Pages::fmt_date( null ) );
			$this->assertSame( '', Bill_Pages::fmt_date( '' ) );
			$this->assertSame( '', Bill_Pages::fmt_date( '0000-00-00' ) );
		}

		public function test_stance_and_direction_labels(): void {
			$this->assertSame( 'expands', Bill_Pages::stance_label( 'expands' ) );
			$this->assertSame( 'restricts', Bill_Pages::stance_label( 'restricts' ) );
			$this->assertSame( 'mixed', Bill_Pages::stance_label( 'mixed' ) );
			$this->assertSame( 'neutral', Bill_Pages::stance_label( 'procedural' ) );
			$this->assertSame( '', Bill_Pages::stance_label( 'unrelated' ) );
			$this->assertSame( '', Bill_Pages::stance_label( '' ) );

			$this->assertSame( 'mentions raising numbers or eligibility', Bill_Pages::direction_label( 'increase' ) );
			$this->assertSame( 'mentions lowering numbers or removing people', Bill_Pages::direction_label( 'decrease' ) );
			$this->assertSame( 'mentions both raising and lowering numbers', Bill_Pages::direction_label( 'both' ) );
			$this->assertSame( '', Bill_Pages::direction_label( 'none' ) );
		}

		public function test_label_from_row_and_formatters(): void {
			$this->assertNull( Bill_Pages::label_from_row( [ 'imm_stance' => null ] ) );
			$this->assertNull( Bill_Pages::label_from_row( [ 'imm_stance' => '' ] ) );
			$this->assertNull( Bill_Pages::label_from_row( [ 'imm_stance' => 'unrelated' ] ) );

			$unreviewed = Bill_Pages::label_from_row( [
				'imm_stance'      => 'restricts',
				'imm_direction'   => 'decrease',
				'imm_evidence'    => 'The bill limits asylum eligibility.',
				'imm_method'      => 'ai',
				'imm_reviewed'    => 0,
				'imm_reviewed_at' => null,
			] );
			$this->assertNotNull( $unreviewed );
			$this->assertSame( 'restricts', $unreviewed['stance'] );
			$this->assertSame( 'restricts', $unreviewed['stance_label'] );
			$this->assertSame( 'decrease', $unreviewed['direction'] );
			$this->assertSame( 'mentions lowering numbers or removing people', $unreviewed['direction_label'] );
			$this->assertSame( 'The bill limits asylum eligibility.', $unreviewed['evidence'] );
			$this->assertSame( 'ai', $unreviewed['method'] );
			$this->assertFalse( $unreviewed['reviewed'] );
			$this->assertSame( '', $unreviewed['reviewed_at'] );
			$this->assertSame(
				'Immigration: restricts, AI-assisted label, not yet reviewed by a person',
				$unreviewed['text']
			);
			$this->assertSame( 'restricts (AI, not reviewed)', Bill_Pages::label_short( $unreviewed ) );

			$reviewed = Bill_Pages::label_from_row( [
				'imm_stance'      => 'procedural',
				'imm_direction'   => 'none',
				'imm_evidence'    => 'Changes reporting deadlines.',
				'imm_method'      => 'human',
				'imm_reviewed'    => 1,
				'imm_reviewed_at' => '2026-12-06 15:20:00',
			] );
			$this->assertNotNull( $reviewed );
			$this->assertTrue( $reviewed['reviewed'] );
			$this->assertSame( 'neutral', $reviewed['stance_label'] );
			$this->assertSame(
				'Immigration: neutral, reviewed by govdata.ca on December 6, 2026',
				Bill_Pages::label_text( $reviewed )
			);
			$this->assertSame( 'neutral (reviewed Dec 6, 2026)', Bill_Pages::label_short( $reviewed ) );

			// Neither long nor short label strings may contain em or en dashes.
			foreach ( [ $unreviewed, $reviewed ] as $lbl ) {
				foreach ( [ Bill_Pages::label_text( $lbl ), Bill_Pages::label_short( $lbl ) ] as $str ) {
					$this->assertStringNotContainsString( "\u{2014}", $str );
					$this->assertStringNotContainsString( "\u{2013}", $str );
				}
			}
		}

		public function test_sanitize_filters(): void {
			$defaults = Bill_Pages::sanitize_filters( [] );
			$this->assertSame(
				[
					'q'       => '',
					'session' => '',
					'type'    => '',
					'status'  => '',
					'party'   => 0,
					'tag'     => '',
					'sort'    => 'introduced',
					'dir'     => 'desc',
					'page'    => 1,
				],
				$defaults
			);

			$bad = Bill_Pages::sanitize_filters( [
				'q'       => '  ' . str_repeat( 'x', 100 ) . '  ',
				'session' => '999-12',
				'type'    => 'unknown',
				'status'  => 'bogus',
				'party'   => -7,
				'tag'     => str_repeat( 'T', 120 ),
				'sort'    => 'DROP TABLE bills',
				'dir'     => 'sideways',
				'page'    => 0,
			] );
			$this->assertSame( 80, mb_strlen( $bad['q'] ) );
			$this->assertSame( '', $bad['session'] );
			$this->assertSame( '', $bad['type'] );
			$this->assertSame( '', $bad['status'] );
			$this->assertSame( 0, $bad['party'] );
			$this->assertSame( str_repeat( 't', 100 ), $bad['tag'] );
			$this->assertSame( 'introduced', $bad['sort'] );
			$this->assertSame( 'desc', $bad['dir'] );
			$this->assertSame( 1, $bad['page'] );

			$good = Bill_Pages::sanitize_filters( [
				'q'       => '  climate   act ',
				'session' => '45-1',
				'type'    => 'PRIVATE',
				'status'  => 'law',
				'party'   => '4',
				'tag'     => ' Immigration ',
				'sort'    => 'votes',
				'dir'     => 'ASC',
				'page'    => '3',
			] );
			$this->assertSame( 'climate act', $good['q'] );
			$this->assertSame( '45-1', $good['session'] );
			$this->assertSame( 'private', $good['type'] );
			$this->assertSame( 'law', $good['status'] );
			$this->assertSame( 4, $good['party'] );
			$this->assertSame( 'immigration', $good['tag'] );
			$this->assertSame( 'votes', $good['sort'] );
			$this->assertSame( 'asc', $good['dir'] );
			$this->assertSame( 3, $good['page'] );
		}

		public function test_csv_line(): void {
			$this->assertSame(
				"C-3,45-1,\"An Act, with comma\",\"Title \"\"quoted\"\"\",\"line1\nline2\",'=SUM(A1:A2),-42.50\r\n",
				Bill_Pages::csv_line( [
					'C-3',
					'45-1',
					'An Act, with comma',
					'Title "quoted"',
					"line1\nline2",
					'=SUM(A1:A2)',
					'-42.50',
				] )
			);
			$this->assertSame(
				"\"'=HYPERLINK(\"\"http://example.com\"\",\"\"click\"\")\"\r\n",
				Bill_Pages::csv_line( [ '=HYPERLINK("http://example.com","click")' ] )
			);
		}

		public function test_undash(): void {
			$this->assertSame( 'Bill C-21: Time Allocation Motion', Bill_Pages::undash( "Bill C-21\u{2014}Time Allocation Motion" ) );
			$this->assertSame( 'pages 3 to 7', Bill_Pages::undash( "pages 3\u{2013}7" ) );
			$this->assertSame( 'plain-hyphen text', Bill_Pages::undash( 'plain-hyphen text' ) );
		}

		public function test_url_helpers(): void {
			$this->assertSame( 'https://govdata.test/bill/45-1/c-3/', Bill_Pages::url( '45-1/C-3' ) );
			$this->assertSame( 'https://govdata.test/bill/45-1/c-3/vote/14/', Bill_Pages::vote_url( '45-1/c-3', 14 ) );
			$this->assertSame( 'https://govdata.test/bills/', Bill_Pages::index_url() );
			$this->assertSame(
				'https://govdata.test/bills/?session=45-1&page=2',
				Bill_Pages::index_url( [ 'q' => '', 'session' => '45-1', 'party' => 0, 'page' => 2 ] )
			);
			$this->assertSame( 'https://govdata.test/bills/votes/1234/', Bill_Pages::mp_votes_url( 1234 ) );
			$this->assertSame( 'https://www.parl.ca/legisinfo/en/bill/45-1/c-3', Bill_Pages::legisinfo_url( '45-1', 'C-3' ) );
			$this->assertSame( 'https://www.ourcommons.ca/Members/en/votes/45/1/14', Bill_Pages::commons_vote_url( '45-1', 14 ) );
			$this->assertSame( 'https://hansard.govdata.ca/en/house/2026-10-09#s5194989', Bill_Pages::hansard_page_url( 'house/2026-10-09#s5194989' ) );
			$this->assertSame( '', Bill_Pages::hansard_page_url( '' ) );
			$this->assertSame( '', Bill_Pages::hansard_page_url( '//evil.example/x' ) );
			$this->assertSame( '', Bill_Pages::hansard_page_url( 'house/<script>' ) );
			$this->assertSame( 'https://laws-lois.justice.gc.ca/eng/AnnualStatutes/2025_12/', Bill_Pages::statute_url( 2025, 12 ) );
			$this->assertSame( '', Bill_Pages::statute_url( 1999, 12 ) );
			$this->assertSame(
				'https://laws-lois.justice.gc.ca/Search/Search.aspx?txtS3archA11=%22Citizenship%20Act%22&ddC0nt3ntTyp3=Acts',
				Bill_Pages::justice_laws_url( 'Citizenship Act' )
			);
		}
	}
}
