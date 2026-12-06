<?php
/**
 * Unit tests for \PublicTech\Core\Bill_Labels and \PublicTech\Core\Public_Summary::bill_facts().
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Bill_Labels;
use PublicTech\Core\Public_Summary;

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $s ): string {
		return trim( strip_tags( (string) $s ) );
	}
}

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-gemini.php';
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-public-summary.php';
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-bill-labels.php';

final class BillLabelsTest extends TestCase {

	public function test_constants_match_contract(): void {
		$this->assertSame( 'pt_bills_review', Bill_Labels::QV );
		$this->assertSame( 'edit_others_posts', Bill_Labels::CAP );
		$this->assertSame( 'pt_bill_label', Bill_Labels::ACTION );
		$this->assertSame( 'pt_bill_label', Bill_Labels::NONCE );
		$this->assertSame( [ 'expands', 'restricts', 'mixed', 'procedural', 'unrelated' ], Bill_Labels::STANCES );
		$this->assertSame( [ 'increase', 'decrease', 'both', 'none' ], Bill_Labels::DIRECTIONS );
		$this->assertSame( [ 'confirm', 'change', 'remove' ], Bill_Labels::DECISIONS );
		$this->assertSame( 25, Bill_Labels::PER_PAGE );
		$this->assertSame( 500, Bill_Labels::NOTE_MAX );
		$this->assertSame( '1', Bill_Labels::REWRITE_VERSION );
	}

	public function test_validate_accepts_each_decision(): void {
		$confirm = Bill_Labels::validate(
			[
				'bill_id'  => '42',
				'decision' => 'confirm',
				'note'     => 'Matches clause 3.',
			]
		);
		$this->assertIsArray( $confirm );
		$this->assertSame( 42, $confirm['bill_id'] );
		$this->assertSame( 'confirm', $confirm['decision'] );
		$this->assertNull( $confirm['stance'] );
		$this->assertNull( $confirm['direction'] );
		$this->assertSame( 'Matches clause 3.', $confirm['note'] );

		$change = Bill_Labels::validate(
			[
				'bill_id'   => 99,
				'decision'  => 'change',
				'stance'    => 'restricts',
				'direction' => 'decrease',
				'note'      => '',
			]
		);
		$this->assertIsArray( $change );
		$this->assertSame( 99, $change['bill_id'] );
		$this->assertSame( 'change', $change['decision'] );
		$this->assertSame( 'restricts', $change['stance'] );
		$this->assertSame( 'decrease', $change['direction'] );
		$this->assertSame( '', $change['note'] );

		$remove = Bill_Labels::validate(
			[
				'bill_id'  => 7,
				'decision' => 'remove',
			]
		);
		$this->assertIsArray( $remove );
		$this->assertSame( 7, $remove['bill_id'] );
		$this->assertSame( 'remove', $remove['decision'] );
		$this->assertNull( $remove['stance'] );
		$this->assertNull( $remove['direction'] );
		$this->assertSame( '', $remove['note'] );
	}

	public function test_validate_rejects_missing_or_bad_fields(): void {
		$missing_stance = Bill_Labels::validate(
			[
				'bill_id'   => 10,
				'decision'  => 'change',
				'direction' => 'increase',
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $missing_stance );
		$this->assertSame( 'bad_stance', $missing_stance->get_error_code() );

		$missing_dir = Bill_Labels::validate(
			[
				'bill_id'  => 10,
				'decision' => 'change',
				'stance'   => 'expands',
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $missing_dir );
		$this->assertSame( 'bad_direction', $missing_dir->get_error_code() );

		$bad_stance = Bill_Labels::validate(
			[
				'bill_id'   => 10,
				'decision'  => 'change',
				'stance'    => 'neutral',
				'direction' => 'none',
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $bad_stance );
		$this->assertSame( 'bad_stance', $bad_stance->get_error_code() );

		$bad_decision = Bill_Labels::validate(
			[
				'bill_id'  => 10,
				'decision' => 'approve',
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $bad_decision );
		$this->assertSame( 'bad_decision', $bad_decision->get_error_code() );

		foreach ( [ 0, -5, '0', 'abc', '12px', null ] as $bad_id ) {
			$res = Bill_Labels::validate(
				[
					'bill_id'  => $bad_id,
					'decision' => 'confirm',
				]
			);
			$this->assertInstanceOf( \WP_Error::class, $res );
			$this->assertSame( 'bad_bill_id', $res->get_error_code() );
		}
	}

	public function test_validate_note_is_trimmed_stripped_and_cut_to_500_chars(): void {
		$long = '   <b>Reviewed</b> ' . str_repeat( 'é', 550 ) . ' <em>end</em>   ';
		$res  = Bill_Labels::validate(
			[
				'bill_id'  => 5,
				'decision' => 'confirm',
				'note'     => $long,
			]
		);
		$this->assertIsArray( $res );
		$this->assertStringStartsWith( 'Reviewed ', $res['note'] );
		$this->assertStringNotContainsString( '<b>', $res['note'] );
		$this->assertStringNotContainsString( '<em>', $res['note'] );
		$this->assertSame( Bill_Labels::NOTE_MAX, mb_strlen( $res['note'], 'UTF-8' ) );

		// Reviewer notes do not alter em or en dashes.
		$with_dash = Bill_Labels::validate(
			[
				'bill_id'  => 5,
				'decision' => 'confirm',
				'note'     => '  Section 12—14 applies.  ',
			]
		);
		$this->assertIsArray( $with_dash );
		$this->assertSame( 'Section 12—14 applies.', $with_dash['note'] );
	}

	public function test_bill_facts_extracts_expected_keys_newest_on_bill_vote_and_cleans_dashes(): void {
		$bill = [
			'id'                => 4201,
			'session'           => '45-1',
			'number'            => 'C-12',
			'slug'              => '45-1/c-12',
			'parliament'        => 45,
			'sess'              => 1,
			'chamber'           => 'C',
			'bill_type'         => 'House Government Bill',
			'type'              => 'government',
			'type_label'        => 'Government bill',
			'title'             => 'Border Security Act — 2025',
			'title_long'        => 'An Act to amend the Immigration and Refugee Protection Act — 2025–2026',
			'title_short'       => 'Border Security Act — 2025',
			'sponsor'           => [
				'name'          => 'Pat Example',
				'politician_id' => 123,
				'role'          => 'Minister of Public Safety',
				'party'         => 'Liberal',
				'url'           => 'https://govdata.test/mp/pat-example/',
				'former'        => false,
			],
			'status'            => 'Royal assent received',
			'major_stage'       => 'Royal assent',
			'outcome'           => 'law',
			'outcome_label'     => 'Became law',
			'introduced'        => '2025-05-14',
			'royal_assent'      => '2025-11-20',
			'statute'           => 'S.C. 2025, c. 12',
			'statute_url'       => 'https://laws-lois.justice.gc.ca/eng/AnnualStatutes/2025_12/',
			'summary_legisinfo' => 'LEGIS_SENTINEL should not appear.',
			'has_text'          => true,
			'text_words'        => 9800,
			'stages'            => [],
			'ai'                => [
				'summary' => 'AI_SENTINEL_SUMMARY should never be in facts.',
				'intent'  => 'AI_SENTINEL_INTENT',
				'changes' => [ 'AI_SENTINEL_CHANGE' ],
				'debate'  => 'AI_SENTINEL_DEBATE',
				'model'   => 'gemini-2.5-flash',
				'at'      => '2025-11-21 00:00:00',
			],
			'label'             => [
				'stance'       => 'restricts',
				'stance_label' => 'restricts',
				'direction'    => 'decrease',
				'evidence'     => 'LABEL_SENTINEL_EVIDENCE',
				'method'       => 'ai',
				'reviewed'     => false,
				'reviewed_at'  => '',
				'text'         => 'LABEL_SENTINEL_TEXT',
			],
			'acts'              => [
				'Immigration and Refugee Protection Act',
				'Citizenship Act — Part II',
				'Customs Act',
				'Fourth Act Should Be Omitted',
			],
			'tags'              => [
				[ 'kind' => 'topic', 'tag' => 'TAG_SENTINEL_IMMIGRATION', 'source' => 'rule' ],
			],
			'votes'             => [
				[
					'id'           => 101,
					'number'       => 14,
					'date'         => '2025-06-10',
					'type'         => 'second_reading',
					'type_label'   => 'Second reading',
					'on_bill'      => true,
					'result'       => 'Y',
					'result_label' => 'Passed',
					'yea'          => 180,
					'nay'          => 140,
					'paired'       => 2,
				],
				[
					'id'           => 103,
					'number'       => 42,
					'date'         => '2025-11-05',
					'type'         => 'time_allocation',
					'type_label'   => 'Time allocation',
					'on_bill'      => false,
					'result'       => 'Y',
					'result_label' => 'Passed',
					'yea'          => 175,
					'nay'          => 145,
					'paired'       => 0,
				],
				[
					'id'           => 102,
					'number'       => 38,
					'date'         => '2025-10-28',
					'type'         => 'third_reading',
					'type_label'   => 'Third reading',
					'on_bill'      => true,
					'result'       => 'Y',
					'result_label' => 'Passed',
					'yea'          => 185,
					'nay'          => 138,
					'paired'       => 0,
				],
			],
			'debates'           => [
				'house'     => 34,
				'committee' => 12,
				'sittings'  => [],
			],
		];

		$facts = Public_Summary::bill_facts( $bill );

		$this->assertSame( 'C-12', $facts['bill_number'] );
		$this->assertSame( '45th Parliament, 1st session', $facts['session'] );
		$this->assertSame( 'Border Security Act, 2025', $facts['title'] );
		$this->assertSame( 'An Act to amend the Immigration and Refugee Protection Act, 2025 to 2026', $facts['long_title'] );
		$this->assertSame( 'Government bill', $facts['bill_type'] );
		$this->assertSame( 'Pat Example', $facts['sponsor'] );
		$this->assertSame( 'Liberal', $facts['sponsor_party'] );
		$this->assertSame( '2025-05-14', $facts['introduced'] );
		$this->assertSame( 'Became law', $facts['outcome'] );
		$this->assertSame( 'Royal assent', $facts['latest_stage'] );
		$this->assertSame( '2025-11-20', $facts['royal_assent'] );
		$this->assertSame( 'S.C. 2025, c. 12', $facts['statute'] );
		$this->assertSame( 2, $facts['recorded_votes_on_bill'] );
		$this->assertSame(
			[
				'date'   => '2025-10-28',
				'stage'  => 'Third reading',
				'result' => 'Passed',
				'yea'    => 185,
				'nay'    => 138,
			],
			$facts['last_vote_on_bill']
		);
		$this->assertSame(
			[
				'Immigration and Refugee Protection Act',
				'Citizenship Act, Part II',
				'Customs Act',
			],
			$facts['acts_amended']
		);
		$this->assertSame( 46, $facts['debate_speeches'] );
		$this->assertSame( 'LEGISinfo and House of Commons recorded divisions', $facts['source'] );

		$encoded = (string) json_encode( $facts, JSON_UNESCAPED_UNICODE );
		$this->assertStringNotContainsString( 'AI_SENTINEL', $encoded );
		$this->assertStringNotContainsString( 'LABEL_SENTINEL', $encoded );
		$this->assertStringNotContainsString( 'TAG_SENTINEL', $encoded );
		$this->assertStringNotContainsString( 'LEGIS_SENTINEL', $encoded );
		$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', $encoded );
	}

	public function test_bill_facts_drops_nulls_and_omits_duplicate_long_title(): void {
		$this->assertSame( [], Public_Summary::bill_facts( [] ) );

		$facts = Public_Summary::bill_facts(
			[
				'number'        => 'S-201',
				'session'       => '44-1',
				'title'         => 'An Act respecting national parks',
				'title_long'    => 'An Act respecting national parks',
				'type_label'    => 'Senate public or private bill',
				'sponsor'       => null,
				'introduced'    => '2022-03-01',
				'outcome_label' => 'Died on the order paper',
				'major_stage'   => null,
				'royal_assent'  => null,
				'statute'       => '',
				'acts'          => [],
				'votes'         => [],
				'debates'       => [ 'house' => 0, 'committee' => 0 ],
			]
		);

		$this->assertSame( 'S-201', $facts['bill_number'] );
		$this->assertSame( '44th Parliament, 1st session', $facts['session'] );
		$this->assertSame( 'An Act respecting national parks', $facts['title'] );
		$this->assertArrayNotHasKey( 'long_title', $facts );
		$this->assertArrayNotHasKey( 'sponsor', $facts );
		$this->assertArrayNotHasKey( 'sponsor_party', $facts );
		$this->assertArrayNotHasKey( 'latest_stage', $facts );
		$this->assertArrayNotHasKey( 'royal_assent', $facts );
		$this->assertArrayNotHasKey( 'statute', $facts );
		$this->assertArrayNotHasKey( 'recorded_votes_on_bill', $facts );
		$this->assertArrayNotHasKey( 'last_vote_on_bill', $facts );
		$this->assertArrayNotHasKey( 'acts_amended', $facts );
		$this->assertArrayNotHasKey( 'debate_speeches', $facts );
	}
}
