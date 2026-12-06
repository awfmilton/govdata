<?php
/**
 * Unit tests for the pure static helpers in \PublicTech\Core\Public_Summary.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Gemini;
use PublicTech\Core\Public_Summary;

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-gemini.php';
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-public-summary.php';

final class PublicSummaryTest extends TestCase {

	public function test_riding_facts_occupied_excludes_current_mp_and_keeps_dashes(): void {
		$riding = [
			'id'              => 12,
			'code'            => '35106',
			'rep_order'       => 2023,
			'name_en'         => 'Thunder Bay—Rainy River',
			'name_fr'         => 'Thunder Bay—Rainy River',
			'province'        => 'ON',
			'population'      => 81475,
			'population_year' => 2021,
			'lmia_slug'       => 'thunder-bay-rainy-river',
			'boundary'        => '2023 representation order: 343 ridings, first used in the April 28, 2025 general election',
			'stats'           => [
				'grants' => [
					'total_value'     => 145230987.64,
					'agreement_count' => 812,
					'first_year'      => 2005,
					'last_year'       => 2025,
					'generated_at'    => '2026-03-01T00:00:00Z',
				],
				'lmia'   => [
					'approved'        => 1540,
					'latest_year'     => 2024,
					'latest_approved' => 218,
					'generated_at'    => '2026-03-01T00:00:00Z',
				],
			],
		];

		$facts = Public_Summary::riding_facts(
			$riding,
			[
				'vacant'            => false,
				'current_mp'        => 'Sitting Member',
				'last_member'       => 'Previous Member',
				'last_member_until' => '2025-04-27',
			]
		);

		$this->assertSame( 'Thunder Bay—Rainy River', $facts['name'] );
		$this->assertSame( 'Ontario', $facts['province'] );
		$this->assertSame( 81475, $facts['population_2021'] );
		$this->assertSame( $riding['boundary'], $facts['boundaries'] );

		$this->assertArrayNotHasKey( 'seat_vacant', $facts );
		$this->assertArrayNotHasKey( 'last_member', $facts );
		$this->assertArrayNotHasKey( 'last_member_until', $facts );
		$this->assertArrayNotHasKey( 'current_mp', $facts );
		$this->assertArrayNotHasKey( 'mp', $facts );
		$this->assertStringNotContainsString( 'Sitting Member', (string) json_encode( $facts ) );

		$this->assertSame( 145230988, $facts['federal_grants']['total_dollars'] );
		$this->assertSame( 812, $facts['federal_grants']['agreements'] );
		$this->assertSame( 2005, $facts['federal_grants']['first_year'] );
		$this->assertSame( 2025, $facts['federal_grants']['last_year'] );
		$this->assertSame( 'Government of Canada grants and contributions disclosures', $facts['federal_grants']['source'] );

		$this->assertSame( 1540, $facts['lmia']['positions_approved_since_2014'] );
		$this->assertSame( 2024, $facts['lmia']['latest_full_year'] );
		$this->assertSame( 218, $facts['lmia']['positions_approved_latest_year'] );
		$this->assertSame( 'ESDC Labour Market Impact Assessment lists', $facts['lmia']['source'] );
	}

	public function test_riding_facts_vacant_and_province_mapping(): void {
		$riding = [
			'code'       => '10001',
			'name_en'    => 'Avalon',
			'province'   => 'NL',
			'population' => 86494,
			'boundary'   => '2023 representation order: 343 ridings, first used in the April 28, 2025 general election',
			'stats'      => [],
		];

		$facts = Public_Summary::riding_facts(
			$riding,
			[
				'vacant'            => true,
				'last_member'       => 'Jane Example',
				'last_member_until' => '2026-02-01',
			]
		);

		$this->assertTrue( $facts['seat_vacant'] );
		$this->assertSame( 'Jane Example', $facts['last_member'] );
		$this->assertSame( '2026-02-01', $facts['last_member_until'] );
		$this->assertSame( 'Newfoundland and Labrador', $facts['province'] );
		$this->assertArrayNotHasKey( 'federal_grants', $facts );
		$this->assertArrayNotHasKey( 'lmia', $facts );

		$expected_provinces = [
			'AB' => 'Alberta',
			'BC' => 'British Columbia',
			'MB' => 'Manitoba',
			'NB' => 'New Brunswick',
			'NL' => 'Newfoundland and Labrador',
			'NS' => 'Nova Scotia',
			'NT' => 'Northwest Territories',
			'NU' => 'Nunavut',
			'ON' => 'Ontario',
			'PE' => 'Prince Edward Island',
			'QC' => 'Quebec',
			'SK' => 'Saskatchewan',
			'YT' => 'Yukon',
		];
		foreach ( $expected_provinces as $code => $full ) {
			$out = Public_Summary::riding_facts( [ 'name_en' => 'Test', 'province' => $code ] );
			$this->assertSame( $full, $out['province'], "Code $code should map to $full" );
		}
	}

	public function test_lmia_riding_facts_picks_latest_full_year_and_rounds_rates(): void {
		$payload = [
			'fed'                => '35046',
			'name'               => 'Kitchener—Conestoga',
			'prov'               => 'ON',
			'pop'                => 108450,
			'canada_pop'         => 36991981,
			'approved'           => 4250,
			'refused'            => 190,
			'approved_employers' => 310,
			'employer_count'     => 340,
			'years'              => [ 2022, 2023, 2024, 2025 ],
			'full_years'         => [ 2022, 2023, 2024 ],
			'by_year'            => [
				'2023' => [ 900, 30, 120, 10 ],
				'2024' => [ 1345, 42, 155, 14 ],
				'2025' => [ 410, 12, 60, 4 ],
			],
			'canada_by_year'     => [
				'2023' => 240000,
				'2024' => 235400,
				'2025' => 90000,
			],
			'by_stream'          => [
				'hw' => [ 1100, 40, 110 ],
				'lw' => [ 1950, 95, 160 ],
				'ag' => [ 820, 10, 45 ],
				'gt' => [ 120, 5, 15 ],
			],
			'top_employers'      => [
				[ 99, 'Secret Test Bakery Inc.', 'ON', 400, 10, 'secret-test-bakery' ],
			],
		];

		$facts = Public_Summary::lmia_riding_facts( $payload );

		$this->assertSame( 'Kitchener—Conestoga', $facts['name'] );
		$this->assertSame( 'Ontario', $facts['province'] );
		$this->assertSame( 108450, $facts['population_2021'] );
		$this->assertSame( 4250, $facts['positions_approved_since_2014'] );
		$this->assertSame( 190, $facts['positions_refused_since_2014'] );
		$this->assertSame( 310, $facts['approved_employers_since_2014'] );
		$this->assertSame( 340, $facts['employer_count'] );

		$this->assertSame( 2024, $facts['latest_full_year']['year'] );
		$this->assertSame( 1345, $facts['latest_full_year']['positions_approved'] );
		// 1345 * 1000 / 108450 = 12.4020... -> 12.4
		$this->assertSame( 12.4, $facts['latest_full_year']['per_1000_residents'] );
		// 235400 * 1000 / 36991981 = 6.3635... -> 6.4
		$this->assertSame( 6.4, $facts['latest_full_year']['canada_per_1000_residents'] );

		$this->assertSame( 'low-wage', $facts['top_stream']['stream'] );
		$this->assertSame( 1950, $facts['top_stream']['positions_approved'] );

		// No employer names in riding facts.
		$this->assertStringNotContainsString( 'Secret Test Bakery', (string) json_encode( $facts ) );
	}

	public function test_lmia_employer_facts_returns_empty_for_person(): void {
		$this->assertSame(
			[],
			Public_Summary::lmia_employer_facts(
				[
					'id'       => 501,
					'name'     => 'Alex Example',
					'person'   => true,
					'approved' => 12,
				]
			)
		);
		$this->assertSame(
			[],
			Public_Summary::lmia_employer_facts(
				[
					'id'        => 502,
					'name'      => 'Alex Example',
					'is_person' => 1,
					'approved'  => 12,
				]
			)
		);
	}

	public function test_lmia_employer_facts_company_fields(): void {
		$payload = [
			'id'             => 77,
			'name'           => 'Northern Timber Co. Ltd.',
			'person'         => false,
			'approved'       => 320,
			'refused'        => 18,
			'noc_count'      => 11,
			'location_count' => 4,
			'years'          => [
				[ 2018, 40, 2, 12 ],
				[ 2021, 110, 6, 30 ],
				[ 2024, 170, 10, 45 ],
			],
			'streams'        => [
				[ 'ag', 25, 0 ],
				[ 'hw', 210, 12 ],
				[ 'lw', 85, 6 ],
				[ 'gt', 5, 0 ],
			],
			'locations'      => [
				[ 'BC', 'Prince George', 'V2L1A1', 200, 10, '2018Q1', '2024Q4', '59005' ],
				[ 'AB', 'Grande Prairie', 'T8V0A1', 120, 8, '2021Q2', '2024Q3', '48024' ],
			],
		];

		$facts = Public_Summary::lmia_employer_facts( $payload );

		$this->assertSame( 'Northern Timber Co. Ltd.', $facts['employer'] );
		$this->assertSame( 320, $facts['positions_approved'] );
		$this->assertSame( 18, $facts['positions_refused'] );
		$this->assertSame( 2018, $facts['first_year'] );
		$this->assertSame( 2024, $facts['last_year'] );
		$this->assertSame( 11, $facts['occupations_count'] );
		$this->assertSame( 4, $facts['locations_count'] );
		$this->assertCount( 3, $facts['main_streams'] );
		$this->assertSame( 'high-wage', $facts['main_streams'][0]['stream'] );
		$this->assertSame( 210, $facts['main_streams'][0]['positions_approved'] );
		$this->assertSame( 'Prince George', $facts['primary_location']['city'] );
		$this->assertSame( 'British Columbia', $facts['primary_location']['province'] );

		$foreign = Public_Summary::lmia_employer_facts(
			[
				'name'      => 'Global Corp',
				'approved'  => 10,
				'locations' => [ [ 'XX', 'London', '', 10, 0, '2023Q1', '2023Q1', '' ] ],
			]
		);
		$this->assertSame( 'Outside Canada', $foreign['primary_location']['province'] );
	}

	public function test_entity_facts_keeps_top_3_programs_and_top_2_departments(): void {
		$snapshot = [
			'name'    => 'Canadian Climate Institute',
			'total'   => 24500000.40,
			'count'   => 19,
			'payload' => [
				'entity_name'   => 'Canadian Climate Institute',
				'totals'        => [
					'total_funding'   => 24500000.40,
					'agreement_count' => 19,
					'first_year'      => 2019,
					'last_year'       => 2025,
					'peak_year'       => [ 'year' => 2022, 'total' => 6250000.80 ],
				],
				'by_program'    => [
					[ 'program' => 'Program Small', 'total' => 200000.0, 'count' => 1 ],
					[ 'program' => 'Program Alpha', 'total' => 12000000.2, 'count' => 8 ],
					[ 'program' => 'Program Gamma', 'total' => 3100000.0, 'count' => 3 ],
					[ 'program' => 'Program Beta', 'total' => 8500000.9, 'count' => 5 ],
					[ 'program' => 'Program Tiny', 'total' => 700000.0, 'count' => 2 ],
				],
				'by_department' => [
					[ 'department' => 'Natural Resources Canada', 'total' => 3500000.0, 'count' => 4 ],
					[ 'department' => 'Environment and Climate Change Canada', 'total' => 19800000.4, 'count' => 13 ],
					[ 'department' => 'Innovation, Science and Economic Development Canada', 'total' => 1200000.0, 'count' => 2 ],
				],
			],
		];

		$facts = Public_Summary::entity_facts( $snapshot );

		$this->assertSame( 'Canadian Climate Institute', $facts['organisation'] );
		$this->assertSame( 24500000, $facts['total_funding_dollars'] );
		$this->assertSame( 19, $facts['agreements'] );
		$this->assertSame( 2019, $facts['first_year'] );
		$this->assertSame( 2025, $facts['last_year'] );
		$this->assertSame( [ 'year' => 2022, 'total_dollars' => 6250001 ], $facts['peak_year'] );

		$this->assertCount( 3, $facts['top_programs'] );
		$this->assertSame( 'Program Alpha', $facts['top_programs'][0]['program'] );
		$this->assertSame( 12000000, $facts['top_programs'][0]['total_dollars'] );
		$this->assertSame( 'Program Beta', $facts['top_programs'][1]['program'] );
		$this->assertSame( 8500001, $facts['top_programs'][1]['total_dollars'] );
		$this->assertSame( 'Program Gamma', $facts['top_programs'][2]['program'] );

		$this->assertCount( 2, $facts['top_departments'] );
		$this->assertSame( 'Environment and Climate Change Canada', $facts['top_departments'][0]['department'] );
		$this->assertSame( 'Natural Resources Canada', $facts['top_departments'][1]['department'] );

		// Direct build_snapshot() shape (without outer 'payload' wrapper) works identically.
		$direct = Public_Summary::entity_facts( $snapshot['payload'] );
		$this->assertSame( $facts, $direct );
	}

	public function test_keep_names_collects_riding_names_and_preserves_them_in_no_dashes(): void {
		$riding_facts = Public_Summary::riding_facts(
			[
				'name_en'  => 'Thunder Bay—Rainy River',
				'province' => 'ON',
			]
		);
		$this->assertSame( [ 'Thunder Bay—Rainy River' ], Public_Summary::keep_names( $riding_facts ) );

		$lmia_riding = Public_Summary::lmia_riding_facts(
			[
				'name'     => 'Kitchener—Conestoga',
				'prov'     => 'ON',
				'approved' => 100,
			]
		);
		$this->assertSame( [ 'Kitchener—Conestoga' ], Public_Summary::keep_names( $lmia_riding ) );

		$mp_facts = [
			'page'         => 'Canadian Member of Parliament profile',
			'name'         => 'Jane Doe',
			'party'        => 'Liberal',
			'riding'       => 'Kitchener—Conestoga',
			'ridings_held' => [
				[ 'riding' => 'Kitchener—Conestoga', 'boundaries' => '2023 order', 'from' => '2025-04-28', 'to' => 'present' ],
				[ 'riding' => 'Brantford—Brant', 'boundaries' => '2013 order', 'from' => '2019-10-21', 'to' => '2025-04-27' ],
			],
		];
		$keep = Public_Summary::keep_names( $mp_facts );
		$this->assertSame( [ 'Kitchener—Conestoga', 'Brantford—Brant' ], $keep );

		$employer_facts = Public_Summary::lmia_employer_facts(
			[
				'name'     => 'North—South Logistics',
				'approved' => 50,
			]
		);
		$this->assertSame( [], Public_Summary::keep_names( $employer_facts ) );

		[ $clean, $fixes ] = Gemini::no_dashes(
			'Thunder Bay—Rainy River had 1,540 approvals — mostly between 2014–2024.',
			Public_Summary::keep_names( $riding_facts )
		);
		$this->assertSame( 'Thunder Bay—Rainy River had 1,540 approvals, mostly between 2014 to 2024.', $clean );
		$this->assertSame( 2, $fixes );
	}
}
