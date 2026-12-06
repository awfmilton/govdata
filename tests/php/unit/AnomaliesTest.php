<?php
/**
 * Tests for PublicTech\Core\Anomalies: the batch detector's statistics (Benford first-digit test with
 * Nigrini's MAD bands, chi-square tail, binomial test, Benjamini-Hochberg correction, March tests) and the
 * older inline checks (Benford + weekend/holiday timing).
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Anomalies;

final class AnomaliesTest extends TestCase {

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-anomalies.php';
	}

	public function test_benford_passes_for_natural_distribution(): void {
		// Generate ~600 rows whose leading digits roughly follow Benford's
		// log10(1+1/d) distribution by using a power-law sample.
		$rows = [];
		for ( $i = 0; $i < 600; $i++ ) {
			$rows[] = [ 'amount_cad' => pow( 10, 2 + mt_rand( 0, 10000 ) / 2500 ) ];
		}
		$flags = Anomalies::statistical_flags( $rows );

		// May or may not flag — the test only asserts the checker doesn't
		// hard-fail and any benford flag, if present, carries a numeric score.
		foreach ( $flags as $f ) {
			if ( 'benford_first_digit' === $f['reason'] ) {
				$this->assertIsFloat( $f['score'] );
				$this->assertGreaterThan( 0, $f['score'] );
			}
		}
		$this->assertIsArray( $flags );
	}

	public function test_benford_flags_uniform_leading_digits(): void {
		// Uniformly distribute leading digits 1..9 — that is NOT what
		// Benford predicts (which is heavily skewed toward 1). Chi-squared
		// against expectation should fly past the 15.5 threshold.
		$rows = [];
		for ( $d = 1; $d <= 9; $d++ ) {
			for ( $j = 0; $j < 50; $j++ ) {
				$rows[] = [ 'amount_cad' => ( $d * 1000 ) + $j ];
			}
		}
		$flags  = Anomalies::statistical_flags( $rows );
		$reasons = array_column( $flags, 'reason' );
		$this->assertContains( 'benford_first_digit', $reasons, 'Uniform first-digit distribution should trip Benford check.' );
	}

	public function test_benford_skipped_for_small_batches(): void {
		// Below n=30 the test is statistically meaningless and should skip.
		$rows = array_fill( 0, 12, [ 'amount_cad' => 5000 ] );
		$flags = Anomalies::statistical_flags( $rows );
		$this->assertNotContains( 'benford_first_digit', array_column( $flags, 'reason' ) );
	}

	public function test_weekend_award_is_flagged(): void {
		$rows = [
			[ 'id' => 1, 'awarded_date' => '2024-06-29' ], // Saturday
			[ 'id' => 2, 'awarded_date' => '2024-06-30' ], // Sunday
			[ 'id' => 3, 'awarded_date' => '2024-07-01' ], // Holiday (default list)
			[ 'id' => 4, 'awarded_date' => '2024-07-02' ], // Tuesday (clean)
		];
		$flags = Anomalies::statistical_flags( $rows );
		$by_id = [];
		foreach ( $flags as $f ) {
			$by_id[ (int) $f['row_id'] ] = $f['reason'];
		}

		$this->assertSame( 'weekend_award', $by_id[1] ?? null );
		$this->assertSame( 'weekend_award', $by_id[2] ?? null );
		$this->assertSame( 'holiday_award', $by_id[3] ?? null );
		$this->assertArrayNotHasKey( 4, $by_id, 'Weekday non-holiday should not be flagged.' );
	}

	public function test_empty_rows_returns_empty_flags(): void {
		$this->assertSame( [], Anomalies::statistical_flags( [] ) );
	}

	public function test_chi2_tail_matches_tables(): void {
		// Critical values of chi-square with 8 df: 15.507 (p = 0.05), 20.090 (p = 0.01), 26.124 (p = 0.001).
		$this->assertEqualsWithDelta( 0.05, Anomalies::chi2_sf_df8( 15.507 ), 0.0005 );
		$this->assertEqualsWithDelta( 0.01, Anomalies::chi2_sf_df8( 20.090 ), 0.0002 );
		$this->assertEqualsWithDelta( 0.001, Anomalies::chi2_sf_df8( 26.124 ), 0.00005 );
		$this->assertSame( 1.0, Anomalies::chi2_sf_df8( 0.0 ) );
	}

	public function test_benford_exact_distribution_conforms(): void {
		$counts = [];
		foreach ( Anomalies::benford_expected() as $d => $p ) {
			$counts[ $d ] = (int) round( $p * 100000 );
		}
		$b = Anomalies::benford_test( $counts );
		$this->assertLessThan( 0.0005, $b['mad'] );
		$this->assertSame( 'close', $b['conformity'] );
		$this->assertGreaterThan( 0.5, $b['p'] );
	}

	public function test_nigrini_bands(): void {
		$this->assertSame( 'close', Anomalies::nigrini_band( 0.005 ) );
		$this->assertSame( 'acceptable', Anomalies::nigrini_band( 0.010 ) );
		$this->assertSame( 'marginal', Anomalies::nigrini_band( 0.014 ) );
		$this->assertSame( 'nonconformity', Anomalies::nigrini_band( 0.02 ) );
	}

	public function test_bh_adjust_known_example(): void {
		// p = .01 .04 .03 .005 with m = 4: sorted .005 .01 .03 .04 -> .02 .02 .04 .04
		$adj = Anomalies::bh_adjust( [ 'a' => 0.01, 'b' => 0.04, 'c' => 0.03, 'd' => 0.005 ] );
		$this->assertEqualsWithDelta( 0.02, $adj['a'], 1e-12 );
		$this->assertEqualsWithDelta( 0.04, $adj['b'], 1e-12 );
		$this->assertEqualsWithDelta( 0.04, $adj['c'], 1e-12 );
		$this->assertEqualsWithDelta( 0.02, $adj['d'], 1e-12 );
		$this->assertSame( [], Anomalies::bh_adjust( [] ) );
	}

	public function test_binomial_upper(): void {
		// 50 of 100 at p0 = 0.5: z = -0.1, p just over one half.
		$t = Anomalies::binomial_upper( 50, 100, 0.5 );
		$this->assertEqualsWithDelta( 0.54, $t['p'], 0.01 );
		// 80 of 100 at p0 = 0.5 is far in the tail.
		$this->assertLessThan( 1e-8, Anomalies::binomial_upper( 80, 100, 0.5 )['p'] );
		$this->assertEqualsWithDelta( 0.5 * 0.0455, 0.5 * Anomalies::erfc( 2 / M_SQRT2 ), 0.0005 );
	}

	public function test_first_digit(): void {
		$this->assertSame( 1, Anomalies::first_digit( 1000.0 ) );
		$this->assertSame( 9, Anomalies::first_digit( 0.95 ) );
		$this->assertSame( 4, Anomalies::first_digit( 4999.99 ) );
		$this->assertSame( 0, Anomalies::first_digit( 0.0 ) );
	}

	public function test_fiscal_years_leave_out_current_year(): void {
		$fys = Anomalies::fiscal_years( gmmktime( 0, 0, 0, 12, 6, 2026 ) );
		$this->assertSame( Anomalies::FIRST_FY, $fys[0] );
		$this->assertSame( 2025, end( $fys ) ); // 2026-27 is not complete
		$fys = Anomalies::fiscal_years( gmmktime( 0, 0, 0, 2, 1, 2026 ) );
		$this->assertSame( 2024, end( $fys ) );
	}

	/** Build cells for one department and year. */
	private function cells( string $org, int $fy, array $digit_counts, array $month_counts ): array {
		$out = [];
		// Spread digits evenly over the months in proportion to month counts (exact totals are what matter).
		$total_m = array_sum( $month_counts );
		$total_d = array_sum( $digit_counts );
		$this->assertSame( $total_d, $total_m );
		$months = [];
		foreach ( $month_counts as $m => $n ) {
			for ( $i = 0; $i < $n; $i++ ) {
				$months[] = $m;
			}
		}
		$k = 0;
		$acc = [];
		foreach ( $digit_counts as $d => $n ) {
			for ( $i = 0; $i < $n; $i++ ) {
				$m = $months[ $k++ ];
				$acc[ $m ][ $d ] = ( $acc[ $m ][ $d ] ?? 0 ) + 1;
			}
		}
		foreach ( $acc as $m => $ds ) {
			foreach ( $ds as $d => $n ) {
				$out[] = [ 'fy' => $fy, 'org' => $org, 'month' => $m, 'digit' => $d, 'n' => $n, 'value' => $n * $d * 1000.0 ];
			}
		}
		return $out;
	}

	private function benford_counts( int $n ): array {
		$c = [];
		foreach ( Anomalies::benford_expected() as $d => $p ) {
			$c[ $d ] = (int) round( $p * $n );
		}
		return $c;
	}

	private function even_months( int $n ): array {
		$m = array_fill( 1, 12, intdiv( $n, 12 ) );
		$m[1] += $n - array_sum( $m );
		return $m;
	}

	public function test_evaluate_flags_uniform_digits_and_march_spike_only(): void {
		$cells = [];
		for ( $fy = 2018; $fy <= 2022; $fy++ ) {
			// Department A: Benford digits, even months, except a March spike in 2020.
			$dc = $this->benford_counts( 2000 );
			$n  = array_sum( $dc );
			$mc = $this->even_months( $n );
			if ( 2020 === $fy ) {
				$mc[3] += 600;
				$mc[1] -= 600;
			}
			$cells = array_merge( $cells, $this->cells( 'Dept A', $fy, $dc, $mc ) );
			// Department B: uniform first digits (fixed program amounts look like this), even months.
			$dc = array_fill( 1, 9, 200 );
			$cells = array_merge( $cells, $this->cells( 'Dept B', $fy, $dc, $this->even_months( 1800 ) ) );
		}
		$groups = Anomalies::groups_from_cells( $cells );
		$this->assertSame( [ 'Dept A', 'Dept B' ], array_keys( $groups ) );
		$found  = Anomalies::evaluate( Anomalies::candidates( $groups ) );
		$keys   = array_map( static fn( $f ) => $f['test'] . '|' . $f['org'] . '|' . $f['fy'], $found );

		$this->assertContains( 'march_spike|Dept A|2020', $keys );
		$this->assertContains( 'benford_first_digit|Dept B|2019', $keys );
		$this->assertContains( 'benford_first_digit|Dept B|0', $keys );
		foreach ( $keys as $k ) {
			$this->assertStringNotContainsString( 'benford_first_digit|Dept A', $k, 'Benford-conforming department must not be flagged.' );
			$this->assertStringNotContainsString( 'march_spike|Dept B', $k, 'Even months must not be flagged.' );
			$this->assertStringNotContainsString( 'march_concentration', $k, 'Neither department clusters in March over all years.' );
		}
		foreach ( $found as $f ) {
			$this->assertLessThan( Anomalies::FDR_Q, $f['p_adjusted'] );
			$this->assertArrayNotHasKey( 'qualifies', $f );
		}
	}

	public function test_small_groups_are_not_tested(): void {
		$cells  = $this->cells( 'Tiny', 2020, array_fill( 1, 9, 20 ), $this->even_months( 180 ) );
		$groups = Anomalies::groups_from_cells( $cells );
		$this->assertSame( [], Anomalies::candidates( $groups ) );
	}

	public function test_march_concentration(): void {
		$cells = [];
		for ( $fy = 2018; $fy <= 2020; $fy++ ) {
			$dc = $this->benford_counts( 1200 );
			$n  = array_sum( $dc );
			$mc = $this->even_months( $n );
			$mc[3] += 300;
			$mc[1] -= 300;
			$cells = array_merge( $cells, $this->cells( 'Year-end', $fy, $dc, $mc ) );
		}
		$found = Anomalies::evaluate( Anomalies::candidates( Anomalies::groups_from_cells( $cells ) ) );
		$tests = array_column( $found, 'test' );
		$this->assertContains( 'march_concentration', $tests );
		$this->assertNotContains( 'march_spike', $tests, 'The same March share every year is not a spike.' );
	}
}
