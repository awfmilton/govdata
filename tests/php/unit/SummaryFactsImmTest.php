<?php
/**
 * Unit tests for \PublicTech\Core\Summary_Facts_Imm.
 *
 * Covers all eight immigration payload builders plus country(), country_index(), and foreign_aid(),
 * verifying headline facts, null/empty/zero dropping, absence of MP/senator name lists, absence of
 * em/en dashes, and defensive handling of empty or partial payloads.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Summary_Facts_Imm;

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-summary-facts-imm.php';

final class SummaryFactsImmTest extends TestCase {

	/** Assert universal contract invariants on a non-empty facts array. */
	private function assertValidFacts( array $facts ): void {
		$this->assertNotEmpty( $facts );
		$this->assertArrayHasKey( 'page', $facts );
		$this->assertArrayHasKey( 'source', $facts );
		$this->assertIsString( $facts['page'] );
		$this->assertIsString( $facts['source'] );
		$this->assertNotSame( '', $facts['page'] );
		$this->assertNotSame( '', $facts['source'] );
		$this->assertLessThanOrEqual( 15, count( $facts ) );

		foreach ( $facts as $k => $v ) {
			$this->assertNotNull( $v, "Key {$k} must not be null" );
			$this->assertNotSame( '', $v, "Key {$k} must not be empty string" );
			$this->assertNotSame( 0, $v, "Key {$k} must not be zero int" );
			$this->assertNotSame( 0.0, $v, "Key {$k} must not be zero float" );
			$this->assertStringNotContainsString( "\u{2014}", (string) $k );
			$this->assertStringNotContainsString( "\u{2013}", (string) $k );
			if ( is_string( $v ) ) {
				$this->assertStringNotContainsString( "\u{2014}", $v, "Em dash in {$k}" );
				$this->assertStringNotContainsString( "\u{2013}", $v, "En dash in {$k}" );
			}
		}
	}

	public function test_unknown_key_and_unavailable_return_empty(): void {
		$this->assertSame( [], Summary_Facts_Imm::imm( 'unknown_key', [ 'last_full_year' => 2025 ] ) );
		$this->assertSame( [], Summary_Facts_Imm::imm( 'jobs', [ 'available' => false, 'source' => [ 'latest' => '2026-03' ] ] ) );
		$this->assertSame( [], Summary_Facts_Imm::imm( 'asylum', [ 'available' => false, 'claims' => [ 'latest' => '2026-02' ] ] ) );
		$this->assertSame( [], Summary_Facts_Imm::country( [ 'available' => false, 'country' => [ 'name' => 'Testland' ] ] ) );
	}

	public function test_imm_overview(): void {
		$payload = [
			'last_full_year'      => 2025,
			'national'            => [ [ 1946, 71719 ], [ 2024, 480000 ], [ 2025, 395000 ] ],
			'national_last'       => [ 2025, 395000 ],
			'national_prev'       => [ 2024, 480000 ],
			'national_change_pct' => -17.7,
			'national_peak'       => [ 2024, 480000 ],
			'ytd'                 => [
				'year'       => 2026,
				'months'     => 2,
				'value'      => 62000,
				'prev'       => 71000,
				'change_pct' => -12.7,
			],
			'categories'          => [
				'last'      => 2025,
				'main_last' => [
					[ 'Economic', 230000, 58.2 ],
					[ 'Family', 95000, 24.1 ],
					[ 'Refugees', 60000, 15.2 ],
					[ 'Empty Cat', 0, null ],
				],
			],
			'top'                 => [
				[ 'alpha', 'Alphaland', 120000, 30.4, 1, [] ],
				[ 'beta', 'Betaland', 40000, 10.1, 2, [] ],
			],
			'temporary'           => [
				'flows' => [ 'study' => [ 'year' => 2025, 'value' => 240000 ] ],
			],
			'refugee'             => [
				'last' => [ 2025, '2025', 165000, 50000, 10000, 1000, 2000, 63000, 275000 ],
			],
		];

		$facts = Summary_Facts_Imm::imm( 'overview', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( 395000, $facts['permanent_residents_2025'] );
		$this->assertSame( -17.7, $facts['permanent_residents_change_pct_vs_2024'] );
		$this->assertSame( '2024: 480,000 people', $facts['peak_permanent_residents_since_1946'] );
		$this->assertSame( 62000, $facts['ytd_permanent_residents_jan_to_feb_2026'] );
		$this->assertSame( -12.7, $facts['ytd_change_pct_vs_2025'] );
		$this->assertSame( 240000, $facts['study_permits_2025'] );
		$this->assertSame( 165000, $facts['refugee_claims_referred_2025'] );
		$this->assertSame( 275000, $facts['refugee_claims_pending_end_2025'] );
		$this->assertStringContainsString( 'Economic: 230,000 (58.2%)', (string) $facts['categories_2025'] );
		$this->assertStringNotContainsString( 'Empty Cat', (string) $facts['categories_2025'] );
		$this->assertStringContainsString( 'Alphaland: 120,000 (30.4%)', (string) $facts['top_source_countries_2025'] );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'overview', [] ) );
	}

	public function test_imm_pr_countries(): void {
		$payload = [
			'years'          => [ 1964, 2024, 2025 ],
			'last_full_year' => 2025,
			'countries'      => [
				[ 'alpha', 'Alphaland', false, [ 500, 100000, 120000 ] ],
				[ 'beta', 'Betaland', false, [ 1000, 45000, 38000 ] ],
				[ 'gamma', 'Gammaland', true, [ 2000, null, 0 ] ],
			],
			'totals'         => [
				[ 1964, 112606, 110000, 2606, 'last_permanent_residence', 112606 ],
				[ 2025, 394500, 392000, 2500, 'citizenship', 395000 ],
			],
			'decades'        => [
				[
					'label'   => '1960s',
					'from'    => 1964,
					'to'      => 1969,
					'partial' => true,
					'total'   => 900000,
					'top'     => [ [ 'gamma', 'Gammaland', 200000, 22.2 ] ],
				],
				[
					'label'   => '2020s',
					'from'    => 2020,
					'to'      => 2025,
					'partial' => true,
					'total'   => 2400000,
					'top'     => [
						[ 'alpha', 'Alphaland', 700000, 29.2 ],
						[ 'beta', 'Betaland', 220000, 9.2 ],
					],
				],
			],
		];

		$facts = Summary_Facts_Imm::imm( 'pr_countries', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( '1964 to 2025', $facts['years_covered'] );
		$this->assertSame( 3, $facts['countries_tracked'] );
		$this->assertSame( 394500, $facts['permanent_residents_2025'] );
		$this->assertSame( 395000, $facts['statcan_permanent_residents_2025'] );
		$this->assertSame( 'country of citizenship', $facts['basis_2025'] );
		$this->assertSame( 'Alphaland: 120,000; Betaland: 38,000', $facts['top_countries_2025'] );
		$this->assertStringContainsString( '2020s (2020 to 2025): Alphaland 700,000 (29.2%)', (string) $facts['latest_decade_leaders'] );
		$this->assertStringContainsString( '1960s (1964 to 1969): Gammaland 200,000 (22.2%)', (string) $facts['earliest_decade_leaders'] );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'pr_countries', [] ) );
	}

	public function test_imm_temporary(): void {
		$payload = [
			'last_full_year' => 2025,
			'latest_month'   => '2026-02-01',
			'programs'       => [
				'study' => 'Study permits',
				'tfwp'  => 'Temporary Foreign Worker Program',
				'imp'   => 'International Mobility Program',
				'hc'    => 'Humanitarian and compassionate',
			],
			'top_flows'      => [
				'study' => [
					'year'  => 2025,
					'total' => 240000,
					'rows'  => [
						[ 'alpha', 'Alphaland', 95000, 39.6 ],
						[ 'beta', 'Betaland', 25000, 10.4 ],
					],
				],
				'tfwp'  => [ 'year' => 2025, 'total' => 150000, 'rows' => [] ],
				'imp'   => [ 'year' => 2025, 'total' => 610000, 'rows' => [] ],
				'hc'    => [ 'year' => 2025, 'total' => 0, 'rows' => [] ],
			],
			'ytd'            => [
				'study' => [ 'year' => 2026, 'months' => 2, 'value' => 30000, 'change_pct' => -22.5 ],
			],
			'top_holders'    => [
				'study' => [ 'year' => 2025, 'total' => 810000, 'rows' => [] ],
				'tfwp'  => [ 'year' => 2025, 'total' => 210000, 'rows' => [] ],
				'imp'   => [ 'year' => 2025, 'total' => 980000, 'rows' => [] ],
			],
		];

		$facts = Summary_Facts_Imm::imm( 'temporary', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( '2026-02', $facts['latest_month'] );
		$this->assertSame( 240000, $facts['study_permits_2025'] );
		$this->assertSame( 150000, $facts['tfwp_work_permits_2025'] );
		$this->assertSame( 610000, $facts['imp_work_permits_2025'] );
		$this->assertArrayNotHasKey( 'humanitarian_work_permits_2025', $facts );
		$this->assertSame( -22.5, $facts['study_permits_ytd_change_pct_2026'] );
		$this->assertSame( 810000, $facts['study_permit_holders_dec_31_2025'] );
		$this->assertSame( 210000, $facts['tfwp_holders_dec_31_2025'] );
		$this->assertSame( 980000, $facts['imp_holders_dec_31_2025'] );
		$this->assertStringContainsString( 'Alphaland: 95,000 (39.6%)', (string) $facts['top_study_countries_2025'] );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'temporary', [] ) );
	}

	public function test_imm_refugee_claims(): void {
		$payload = [
			'years'    => [ 2013, 2026 ],
			'national' => [
				[ 2025, '2025', 165000, 48000, 12000, 2000, 3000, 65000, 260000, 80.0, 73.8, true ],
				[ 2026, 'January to March 2026', 35000, 14000, 4000, 500, 700, 19200, 275000, 77.8, 72.9, false ],
			],
			'periods'  => [
				[ 'key' => '2026', 'label' => '2026 (to March)', 'partial' => true ],
				[ 'key' => '2025', 'label' => '2025', 'partial' => false ],
			],
			'tables'   => [
				'2025' => [
					[ 'alpha', 'Alphaland', 22000, 8000, 2000, 100, 200, 40000, 80.0, false ],
					[ 'beta', 'Betaland', 18000, 5000, 3000, 100, 100, 30000, 62.5, false ],
					[ null, 'Unknown', 0, null, null, null, null, 0, null, false ],
				],
			],
		];

		$facts = Summary_Facts_Imm::imm( 'refugee_claims', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( '2013 to 2026', $facts['years_covered'] );
		$this->assertSame( 165000, $facts['claims_referred_2025'] );
		$this->assertSame( 65000, $facts['claims_finalized_2025'] );
		$this->assertSame( 48000, $facts['claims_accepted_2025'] );
		$this->assertSame( 12000, $facts['claims_rejected_2025'] );
		$this->assertSame( 80.0, $facts['acceptance_rate_merits_pct_2025'] );
		$this->assertSame( 275000, $facts['claims_pending'] );
		$this->assertSame( 'January to March 2026', $facts['claims_pending_as_of'] );
		$this->assertSame( '35,000 (January to March 2026)', $facts['claims_referred_ytd'] );
		$this->assertSame( 'Alphaland: 22,000; Betaland: 18,000', $facts['top_countries_referred_2025'] );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'refugee_claims', [] ) );
	}

	public function test_imm_express_entry(): void {
		$payload = [
			'first_date'        => '2015-01-31',
			'total_invitations' => 890000,
			'latest'            => [ '340', '2026-04-15', 'Canadian Experience Class', 'CEC', 4000, 521 ],
			'draws'             => [
				[ '340', '2026-04-15', 'Canadian Experience Class', 'CEC', 4000, 521 ],
				[ '339', '2026-04-01', 'Provincial Nominee Program', 'PNP', 800, 740 ],
			],
			'by_year'           => [
				[ 2025, 50, 95000, [ 40000, 55000 ] ],
				[ 2026, 12, 24000, [ 10000, 14000 ] ],
			],
			'pool'              => [
				'as_of' => '2026-04-13',
				'draw'  => '340',
				'total' => 235000,
				'bands' => [],
			],
		];

		$facts = Summary_Facts_Imm::imm( 'express_entry', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( '2026-04-15', $facts['latest_round_date'] );
		$this->assertSame( 'Canadian Experience Class', $facts['latest_round_type'] );
		$this->assertSame( 4000, $facts['latest_round_invitations'] );
		$this->assertSame( 521, $facts['latest_round_crs_cutoff'] );
		$this->assertSame( 24000, $facts['invitations_2026'] );
		$this->assertSame( 12, $facts['rounds_2026'] );
		$this->assertSame( 890000, $facts['total_invitations_since_2015'] );
		$this->assertSame( 2, $facts['total_rounds_since_2015'] );
		$this->assertSame( 235000, $facts['pool_candidates'] );
		$this->assertSame( '2026-04-13', $facts['pool_as_of'] );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'express_entry', [] ) );
	}

	public function test_imm_law_parliament(): void {
		$payload = [
			'bills'     => [
				[
					'session'      => '45-1',
					'number'       => 'C-12',
					'title'        => 'An Act to amend the Immigration Act',
					'sponsor'      => 'Jane Private Sponsor',
					'government'   => true,
					'royal_assent' => '2025-11-10',
				],
				[
					'session'      => '44-1',
					'number'       => 'C-205',
					'title'        => 'Citizenship Reform Act',
					'sponsor'      => 'John Backbencher',
					'government'   => false,
					'royal_assent' => null,
				],
			],
			'divisions' => [
				[ 'date' => '2025-10-01', 'result' => 'Agreed To', 'yeas' => 200, 'nays' => 110 ],
				[ 'date' => '2024-05-15', 'result' => 'Negatived', 'yeas' => 120, 'nays' => 190 ],
			],
			'laws'      => [
				[ 'title' => 'Immigration and Refugee Protection Act', 'kind' => 'act', 'current_to' => '2026-03-01' ],
				[ 'title' => 'Citizenship Act', 'kind' => 'act', 'current_to' => '2026-03-01' ],
				[ 'title' => 'Immigration Regulations', 'kind' => 'regulation', 'current_to' => '2026-03-01' ],
			],
			'coverage'  => [
				'bills_from'      => '1994-01-17',
				'divisions_from'  => '2004-10-04',
				'divisions_to'    => '2026-04-01',
				'laws_current_to' => '2026-03-01',
			],
		];

		$facts = Summary_Facts_Imm::imm( 'law_parliament', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( 2, $facts['bills_count_since_1994'] );
		$this->assertSame( 1, $facts['government_bills_count'] );
		$this->assertSame( 1, $facts['bills_with_royal_assent'] );
		$this->assertSame( 2, $facts['recorded_house_votes'] );
		$this->assertSame( '2004-10-04 to 2026-04-01', $facts['votes_coverage'] );
		$this->assertSame( 3, $facts['acts_and_regulations_tracked'] );
		$this->assertSame( '2026-03-01', $facts['laws_current_to'] );
		$this->assertSame( 'C-12 (45-1): An Act to amend the Immigration Act', $facts['latest_bill'] );
		$this->assertSame( 'Immigration and Refugee Protection Act; Citizenship Act', $facts['acts_tracked'] );

		$encoded = (string) wp_json_encode( $facts );
		$this->assertStringNotContainsString( 'Jane Private Sponsor', $encoded );
		$this->assertStringNotContainsString( 'John Backbencher', $encoded );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'law_parliament', [] ) );
	}

	public function test_imm_jobs(): void {
		$payload = [
			'available' => true,
			'source'    => [
				'publisher' => 'Statistics Canada',
				'table'     => '14-10-0471-01',
				'first'     => '2006-01',
				'latest'    => '2026-03',
			],
			'windows'   => [
				'3y' => [
					'from'   => '2023-03',
					'to'     => '2026-03',
					'groups' => [
						'born'      => [
							'15 years and over' => [
								'employment_change' => -45.2,
								'rate_to'           => 60.4,
							],
						],
						'landed'    => [
							'15 years and over' => [
								'employment_change' => 520.5,
								'rate_to'           => 61.8,
							],
						],
						'remainder' => [
							'15 years and over' => [
								'employment_change' => 110.0,
								'rate_to'           => 65.0,
							],
						],
						'total'     => [
							'15 years and over' => [
								'employment_change' => 585.3,
								'employment_to'     => 21050.4,
								'rate_to'           => 61.1,
							],
						],
					],
				],
			],
		];

		$facts = Summary_Facts_Imm::imm( 'jobs', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( '2006-01 to 2026-03', $facts['series_months'] );
		$this->assertSame( '2023-03 to 2026-03', $facts['comparison_period'] );
		$this->assertSame( -45.2, $facts['born_in_canada_employment_change_thousands'] );
		$this->assertSame( 60.4, $facts['born_in_canada_employment_rate_latest_pct'] );
		$this->assertSame( 520.5, $facts['landed_immigrants_employment_change_thousands'] );
		$this->assertSame( 61.8, $facts['landed_immigrants_employment_rate_latest_pct'] );
		$this->assertSame( 110.0, $facts['other_residents_employment_change_thousands'] );
		$this->assertSame( 585.3, $facts['total_employment_change_thousands'] );
		$this->assertSame( 21050.4, $facts['total_employment_latest_thousands'] );
		$this->assertSame( 61.1, $facts['total_employment_rate_latest_pct'] );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'jobs', [] ) );
		$this->assertSame( [], Summary_Facts_Imm::imm( 'jobs', [ 'available' => true, 'windows' => [] ] ) );
	}

	public function test_imm_asylum(): void {
		$payload = [
			'available'   => true,
			'claims'      => [
				'first'   => '2015-01',
				'latest'  => '2026-02',
				'months'  => [ '2025-01', '2025-02', '2025-03', '2026-01', '2026-02' ],
				'monthly' => [
					'Airport' => [ 3000, 2800, 2900, 2100, 2000 ],
					'Inland'  => [ 7000, 6200, 6500, 5000, 4900 ],
				],
				'years'   => [
					[ 'year' => 2025, 'months' => 12, 'total' => 142000 ],
					[ 'year' => 2026, 'months' => 2, 'total' => 14000 ],
				],
			],
			'rcmp'        => [
				'months' => [ '2025-01', '2025-02', '2026-01', '2026-02' ],
				'total'  => [ [ 300 ], [ 250 ], [ 180 ], [ 170 ] ],
			],
			'irb_monthly' => [
				'months'      => [ '2026-01', '2026-02' ],
				'rpd_pending' => [ 270000, 274500 ],
			],
			'removals'    => [
				'types'          => [
					'Criminality (s. 36)',
					'Non compliance (s. 41), refugee claimants',
				],
				'years'          => [
					[ 2025, [ 1200, 14500 ], 18200 ],
				],
				'current_year'   => 2025,
				'current_months' => 12,
			],
		];

		$facts = Summary_Facts_Imm::imm( 'asylum', $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( '2026-02', $facts['claims_latest_month'] );
		$this->assertSame( 142000, $facts['asylum_claimants_2025'] );
		$this->assertSame( 14000, $facts['asylum_claimants_jan_to_feb_2026'] );
		$this->assertSame( 19000, $facts['asylum_claimants_jan_to_feb_2025'] );
		$this->assertSame( 350, $facts['rcmp_interceptions_jan_to_feb_2026'] );
		$this->assertSame( 550, $facts['rcmp_interceptions_jan_to_feb_2025'] );
		$this->assertSame( 274500, $facts['irb_claims_pending'] );
		$this->assertSame( '2026-02', $facts['irb_claims_pending_as_of'] );
		$this->assertSame( 14500, $facts['cbsa_removals_asylum_claimants_2025'] );
		$this->assertSame( 18200, $facts['cbsa_removals_total_2025'] );

		$this->assertSame( [], Summary_Facts_Imm::imm( 'asylum', [] ) );
	}

	public function test_country_builder_and_no_mp_names(): void {
		$payload = [
			'country'          => [ 'name' => 'Alphaland', 'iso2' => 'AL', 'historical' => false ],
			'immigration'      => [
				'last_full_year' => 2025,
				'last10'         => 450000,
				'rank_last10'    => 2,
				'since_1964'     => 1100000,
			],
			'aid'              => [
				'last_year'    => 2024,
				'base_year'    => 2023,
				'last10_gross' => 845.5,
				'rank_last10'  => 6,
				'total_gross'  => 2100.0,
			],
			'temporary'        => [
				'years5'           => [ 2021, 2025 ],
				'study5'           => 320000,
				'asylum_years'     => [ 2021, 2025 ],
				'asylum_referred5' => 25000,
			],
			'parliamentarians' => [
				[ 'name' => 'Alice Member', 'mp' => true, 'senator' => false ],
				[ 'name' => 'Bob Senator', 'mp' => false, 'senator' => true ],
				[ 'name' => 'Carol Both', 'mp' => true, 'senator' => true ],
			],
			'laws'             => [
				[ 'title' => 'Alphaland Sanctions Regulations', 'topic' => 'sanctions' ],
				[ 'title' => 'Alphaland Tax Convention Act', 'topic' => 'tax' ],
			],
			'bills'            => [
				[ 'number' => 'C-10', 'title' => 'Alphaland Trade Bill' ],
			],
		];

		$facts = Summary_Facts_Imm::country( $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( 450000, $facts['permanent_residents_2016_to_2025'] );
		$this->assertSame( 2, $facts['permanent_residents_rank_2016_to_2025'] );
		$this->assertSame( 1100000, $facts['permanent_residents_since_1964'] );
		$this->assertSame( 845.5, $facts['aid_gross_millions_2023_usd_2015_to_2024'] );
		$this->assertSame( 6, $facts['aid_rank_2015_to_2024'] );
		$this->assertSame( 2, $facts['mps_born_here_since_1867'] );
		$this->assertSame( 2, $facts['senators_born_here_since_1867'] );
		$this->assertSame( 2, $facts['federal_laws_naming_country'] );
		$this->assertSame( 1, $facts['sanctions_laws_count'] );
		$this->assertSame( 1, $facts['house_bills_naming_country_since_1994'] );
		$this->assertSame( 320000, $facts['study_permits_2021_to_2025'] );

		$encoded = (string) wp_json_encode( $facts );
		$this->assertStringNotContainsString( 'Alice Member', $encoded );
		$this->assertStringNotContainsString( 'Bob Senator', $encoded );
		$this->assertStringNotContainsString( 'Carol Both', $encoded );

		// High-income country with zero aid and grants instead.
		$no_aid = Summary_Facts_Imm::country( [
			'country'     => [ 'name' => 'Betaland' ],
			'immigration' => [ 'last_full_year' => 2025, 'last10' => 50000, 'rank_last10' => null ],
			'aid'         => [ 'last_year' => 2024, 'base_year' => 2023, 'last10_gross' => 0.0, 'total_gross' => 0.0 ],
			'grants'      => [ 'count' => 12, 'total' => 4500000 ],
		] );
		$this->assertValidFacts( $no_aid );
		$this->assertSame( 4500000, $no_aid['federal_grants_cad'] );
		$this->assertArrayNotHasKey( 'aid_gross_millions_2023_usd_2015_to_2024', $no_aid );
		$this->assertArrayNotHasKey( 'permanent_residents_rank_2016_to_2025', $no_aid );

		$this->assertSame( [], Summary_Facts_Imm::country( [] ) );
		$this->assertSame( [], Summary_Facts_Imm::country( [ 'country' => [ 'name' => 'EmptyCountry' ] ] ) );
	}

	public function test_country_index_builder(): void {
		$payload = [
			'totals'      => [
				'countries'                    => 218,
				'immigration_last_full_year'   => 2025,
				'aid_last_year'                => 2024,
				'aid_base_year'                => 2023,
				'parliamentarians_born_abroad' => 490,
				'laws'                         => 145,
				'bills'                        => 82,
			],
			'current_mps' => [
				'members'          => 343,
				'born_in_canada'   => 280,
				'born_abroad'      => 55,
				'born_abroad_list' => [
					[ 'Secret Named MP', 'Liberal', 'Sample Riding', 'Alphaland', 'alpha', '' ],
				],
			],
			'countries'   => [
				[ 'slug' => 'alpha', 'name' => 'Alphaland', 'imm_last10' => 800000, 'aid_last10' => 500.5 ],
				[ 'slug' => 'beta', 'name' => 'Betaland', 'imm_last10' => 300000, 'aid_last10' => 1200.2 ],
				[ 'slug' => 'gamma', 'name' => 'Gammaland', 'imm_last10' => 0, 'aid_last10' => 0.0 ],
			],
		];

		$facts = Summary_Facts_Imm::country_index( $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( 218, $facts['countries_count'] );
		$this->assertSame( 2025, $facts['immigration_last_full_year'] );
		$this->assertSame( 2024, $facts['aid_last_year'] );
		$this->assertSame( 490, $facts['parliamentarians_born_abroad_since_1867'] );
		$this->assertSame( 343, $facts['current_mps_total'] );
		$this->assertSame( 55, $facts['current_mps_born_abroad'] );
		$this->assertSame( 145, $facts['laws_naming_a_country'] );
		$this->assertSame( 82, $facts['house_bills_naming_a_country_since_1994'] );
		$this->assertSame( 'Alphaland: 800,000; Betaland: 300,000', $facts['top_immigration_countries_2016_to_2025'] );
		$this->assertSame( 'Betaland: 1200.2; Alphaland: 500.5', $facts['top_aid_countries_millions_2023_usd_2015_to_2024'] );
		$this->assertStringNotContainsString( 'Secret Named MP', (string) wp_json_encode( $facts ) );

		$this->assertSame( [], Summary_Facts_Imm::country_index( [] ) );
	}

	public function test_foreign_aid_builder(): void {
		$payload = [
			'base_year'        => 2023,
			'window'           => [ 2015, 2024 ],
			'totals'           => [
				[ 1960, 75.0, 500.0, 0.19, null ],
				[ 2023, 10800.0, 7900.0, 0.37, 0.38 ],
				[ 2024, 11200.0, 8100.0, 0.36, null ],
			],
			'refugees'         => [
				[ 2023, 2100.0, 74000, 10800.0, 28378 ],
				[ 2024, 2400.0, null, 11200.0, null ],
			],
			'gac'              => [
				'n'       => 8500,
				'value'   => 62000000000,
				'by_year' => [
					[ 2017, 15, 1000000 ],
					[ 2018, 420, 5000000000 ],
				],
			],
			'top_last10'       => [
				[ 'beta', 'Betaland', 1200.2, 300000, 1 ],
				[ 'alpha', 'Alphaland', 500.5, 800000, 2 ],
			],
			'agencies_last10'  => [
				[ 'World Bank (IDA)', 3500.0 ],
				[ 'Global Fund', 1900.5 ],
			],
			'spearman_imm_aid' => 0.42,
			'cad'              => [ 'last_fy' => '2023-24' ],
		];

		$facts = Summary_Facts_Imm::foreign_aid( $payload );
		$this->assertValidFacts( $facts );
		$this->assertSame( '1960 to 2024', $facts['series_years'] );
		$this->assertSame( 11200.0, $facts['net_oda_cad_millions_2024'] );
		$this->assertSame( 0.38, $facts['oda_share_of_gni_pct_2023'] );
		$this->assertSame( 2400.0, $facts['in_donor_refugee_costs_cad_millions_2024'] );
		$this->assertSame( 8500, $facts['gac_agreements_count_since_2018'] );
		$this->assertSame( 62000000000, $facts['gac_agreements_value_cad_since_2018'] );
		$this->assertSame( 'Betaland: 1200.2; Alphaland: 500.5', $facts['top_recipients_millions_2023_usd_2015_to_2024'] );
		$this->assertSame( 'World Bank (IDA): 3,500; Global Fund: 1900.5', $facts['top_multilateral_agencies_millions_2023_usd_2015_to_2024'] );
		$this->assertSame( 0.42, $facts['spearman_correlation_immigrants_and_aid'] );
		$this->assertSame( '2023-24', $facts['latest_fiscal_year_gac_stats'] );

		$this->assertSame( [], Summary_Facts_Imm::foreign_aid( [] ) );
	}

	public function test_malformed_partial_payloads_never_throw(): void {
		$weird = [
			'last_full_year'      => 'not-a-year',
			'national'            => 'not-an-array',
			'national_last'       => [ null, 'bad' ],
			'ytd'                 => 'bad',
			'categories'          => 123,
			'top'                 => [ 'not-a-row', [ 'a', '', 0, null ] ],
			'temporary'           => null,
			'refugee'             => [ 'last' => 'bad' ],
			'years'               => 'bad',
			'countries'           => [ 'bad' ],
			'totals'              => 'bad',
			'decades'             => [ 'bad' ],
			'draws'               => 'bad',
			'by_year'             => 'bad',
			'latest'              => 'bad',
			'pool'                => 'bad',
			'bills'               => [ 'bad' ],
			'divisions'           => 'bad',
			'laws'                => [ 'bad' ],
			'coverage'            => 'bad',
			'source'              => 'bad',
			'windows'             => 'bad',
			'claims'              => 'bad',
			'rcmp'                => 'bad',
			'irb_monthly'         => 'bad',
			'removals'            => 'bad',
			'country'             => [ 'name' => 'Weirdland' ],
			'immigration'         => 'bad',
			'aid'                 => 'bad',
			'grants'              => 'bad',
			'parliamentarians'    => 'bad',
			'current_mps'         => 'bad',
			'refugees'            => 'bad',
			'gac'                 => 'bad',
			'top_last10'          => 'bad',
			'agencies_last10'     => 'bad',
			'cad'                 => 'bad',
		];

		foreach ( [ 'overview', 'pr_countries', 'temporary', 'refugee_claims', 'express_entry', 'law_parliament', 'jobs', 'asylum' ] as $key ) {
			$this->assertSame( [], Summary_Facts_Imm::imm( $key, $weird ) );
		}
		$this->assertSame( [], Summary_Facts_Imm::country( $weird ) );
		$this->assertSame( [], Summary_Facts_Imm::country_index( $weird ) );
		$this->assertSame( [], Summary_Facts_Imm::foreign_aid( $weird ) );
	}
}
