<?php
/**
 * Statistical anomalies in the federal grants and contributions data.
 *
 * What runs
 *   The detector reads grantconts.master_table (Open Government Licence, read-only connection pt-grantconts-01),
 *   original agreements only (amendment_number IS NULL), values of $10 or more, complete fiscal years from 2018-19
 *   (see FIRST_FY). It never reads non-commercial
 *   data (House of Commons expenditures and the like): SOURCES below is the only list of tables it may read.
 *
 *   1. Batches (one per fiscal year, April to March, from agreement_start_date): count agreements per department
 *      (owner_org_en), start month and first digit of agreement_value, and sum their values. Each batch is one
 *      indexed range query and its counts are saved in {prefix}pt_anomaly_cells.
 *   2. Score (after the last batch): run the tests below on the saved counts and write the anomalies found to
 *      {prefix}pt_anomalies. One row per (test, department, fiscal year); a row that no longer qualifies is kept and
 *      marked "cleared", so links keep working and history is not lost.
 *
 * Tests and thresholds (see also the methods note on /anomalies/)
 *   benford_first_digit   First digits of agreement values against Benford's law, P(d) = log10(1 + 1/d).
 *                         Per department and fiscal year, and per department over all years. A group is tested
 *                         only with at least 300 values (below that the expected MAD of a conforming sample is
 *                         large enough to blur Nigrini's bands). Flagged when BOTH: Nigrini's mean absolute
 *                         deviation (MAD) is above 0.015 ("nonconformity" for first digits; Nigrini, Benford's
 *                         Law, 2012) AND the chi-square test (8 degrees of freedom) is significant after a
 *                         Benjamini-Hochberg false discovery rate correction at q = 0.01 across every test in the
 *                         run. The MAD condition matters: with thousands of values the chi-square test rejects
 *                         even trivial deviations, so it alone is not a useful signal.
 *   march_spike           Share of a department's agreements in a fiscal year that start in March (the last month
 *                         of the federal fiscal year) against the same department's March share in all its other
 *                         complete fiscal years. Tested with at least 100 agreements in the year and 300 in the
 *                         baseline. Flagged when the share is at least 1.5 times the baseline AND at least 5
 *                         percentage points above it AND a one-sided binomial test (normal approximation with
 *                         continuity correction) is significant after the same BH correction.
 *   march_concentration   A department's March share over all complete years against the calendar share of March
 *                         (31 / 365). Tested with at least 300 agreements; flagged when the share is at least twice
 *                         the calendar share AND significant after the BH correction.
 *
 *   None of this is evidence of wrongdoing. Fixed program amounts (for example $5,000 grants) break Benford's law
 *   by design, and many programs open intakes or sign agreements on a fiscal-year cycle. The page says so.
 *
 * How it is run
 *   wp govdata-anomalies run [--fy=<year>] [--score-only]   all batches then score (or one fiscal year, then score)
 *   wp govdata-anomalies status | list [--limit=<n>]
 *   A weekly WP-Cron event starts a run that does one batch per event (a minute apart), never on a page load.
 *
 * The older inline hook (do_action( 'publictech_analyze', $schema, $table, $rows )) still works: its findings go
 * to the same table, one row per reason, instead of an ever-growing wp_options array.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Anomalies {
	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	public const DB_VERSION   = '1';
	public const SOURCE       = 'grantconts';
	public const SOURCE_ALIAS = 'pt-grantconts-01';
	public const CRON_HOOK    = 'publictech_anomalies_weekly';
	public const STEP_HOOK    = 'publictech_anomalies_step';
	public const RUN_OPTION   = 'pt_anomalies_run';
	public const LAST_OPTION  = 'pt_anomalies_last_run';
	public const COUNT_KEY    = 'pt_anomalies_open_counts';

	/** The only tables the detector may read. Non-commercial sources must never be added here. */
	public const SOURCES = [ 'grantconts' => 'master_table' ];

	/**
	 * First fiscal year tested (2018-19). The dataset reaches back to 2005-06, but before 2018-19 it holds a tenth
	 * or less of the agreements of later years (about 8,000 to 50,000 a year against 90,000 to 170,000), so the
	 * month and digit patterns of those years say more about what was carried over than about what was signed.
	 */
	public const FIRST_FY = 2018;

	public const MIN_BENFORD_N       = 300;
	public const MAD_NONCONFORMITY   = 0.015;
	public const MIN_MARCH_N         = 100;
	public const MIN_MARCH_BASELINE  = 300;
	public const MARCH_RATIO         = 1.5;
	public const MARCH_MIN_POINTS    = 0.05;
	public const CONCENTRATION_RATIO = 2.0;
	public const FDR_Q               = 0.01;
	public const CALENDAR_MARCH      = 31 / 365;

	/** Tests the batch run owns (the inline hook stores other reasons). */
	public const TESTS = [ 'benford_first_digit', 'march_spike', 'march_concentration' ];

	private function __construct() {
		// Legacy inline hook. Example: do_action( 'publictech_analyze', 'pt-contracts-03', 'awards', $rows );
		add_action( 'publictech_analyze', [ $this, 'analyze_batch' ], 10, 3 );
		add_action( 'init', [ $this, 'boot' ] );
		add_action( self::CRON_HOOK, [ self::class, 'start_run' ] );
		add_action( self::STEP_HOOK, [ self::class, 'step' ] );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'govdata-anomalies', Anomalies_CLI::class );
		}
	}

	/** Create or upgrade the tables, and keep the weekly run scheduled. */
	public function boot(): void {
		if ( get_option( 'pt_anomalies_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// Sundays 08:00 UTC (early morning in Canada).
			$next = strtotime( 'next sunday 08:00 UTC' ) ?: time() + DAY_IN_SECONDS;
			wp_schedule_event( $next, 'weekly', self::CRON_HOOK );
		}
	}

	/* ───────────────────────── Storage ───────────────────────── */

	public static function cells_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_anomaly_cells';
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_anomalies';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cs    = $wpdb->get_charset_collate();
		$cells = self::cells_table();
		$main  = self::table();
		dbDelta( "CREATE TABLE {$cells} (
  source varchar(32) NOT NULL,
  fy smallint(5) unsigned NOT NULL,
  org varchar(191) NOT NULL,
  month tinyint(3) unsigned NOT NULL,
  digit tinyint(3) unsigned NOT NULL,
  n int(10) unsigned NOT NULL DEFAULT 0,
  value decimal(20,2) NOT NULL DEFAULT 0,
  PRIMARY KEY  (source,fy,org,month,digit)
) {$cs};" );
		dbDelta( "CREATE TABLE {$main} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(32) NOT NULL,
  test varchar(32) NOT NULL,
  scope varchar(16) NOT NULL,
  org varchar(191) NOT NULL,
  fy smallint(5) unsigned NOT NULL DEFAULT 0,
  n int(10) unsigned NOT NULL DEFAULT 0,
  statistic double NOT NULL DEFAULT 0,
  p_value double NOT NULL DEFAULT 1,
  p_adjusted double NOT NULL DEFAULT 1,
  effect double NOT NULL DEFAULT 0,
  detail longtext NULL,
  status varchar(12) NOT NULL DEFAULT 'open',
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_finding (source,test,org,fy),
  KEY status_source (status,source),
  KEY org (org)
) {$cs};" );
		// The old storage was an ever-growing array per schema/table in wp_options; remove any leftovers.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'pt\\_anomaly\\_flags\\_%'" );
		update_option( 'pt_anomalies_db_version', self::DB_VERSION, true );
	}

	/* ───────────────────────── Batches ───────────────────────── */

	/** Fiscal years to analyse: every complete one (the current, unfinished year is left out). */
	public static function fiscal_years( ?int $now = null ): array {
		$now = $now ?? time();
		$y   = (int) gmdate( 'Y', $now );
		$cur = (int) gmdate( 'n', $now ) >= 4 ? $y : $y - 1;  // fiscal year that contains today
		return range( self::FIRST_FY, $cur - 1 );
	}

	/** Weekly cron entry: queue every fiscal year and start the first batch. */
	public static function start_run(): void {
		$state = get_option( self::RUN_OPTION );
		if ( is_array( $state ) && ! empty( $state['started'] ) && ( time() - (int) $state['started'] ) < DAY_IN_SECONDS ) {
			return; // a run is already in progress
		}
		update_option( self::RUN_OPTION, [ 'started' => time(), 'todo' => self::fiscal_years() ], false );
		wp_schedule_single_event( time() + 5, self::STEP_HOOK );
	}

	/** One cron step: one fiscal year, or the scoring when none are left. */
	public static function step(): void {
		$state = get_option( self::RUN_OPTION );
		if ( ! is_array( $state ) ) {
			return;
		}
		$todo = array_values( (array) ( $state['todo'] ?? [] ) );
		if ( $todo ) {
			$fy = (int) array_shift( $todo );
			try {
				self::collect_fy( $fy );
			} catch ( \Throwable $e ) {
				error_log( '[PublicTech] Anomalies batch ' . $fy . ' failed: ' . $e->getMessage() );
				$state['failed'][] = $fy;
			}
			$state['todo'] = $todo;
			update_option( self::RUN_OPTION, $state, false );
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STEP_HOOK );
			return;
		}
		try {
			if ( empty( $state['failed'] ) ) {
				self::score();
			} else {
				// Do not clear findings on partial data; keep the previous results until a clean run.
				error_log( '[PublicTech] Anomalies run skipped scoring: batches failed for ' . implode( ',', (array) $state['failed'] ) );
			}
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] Anomalies scoring failed: ' . $e->getMessage() );
		}
		delete_option( self::RUN_OPTION );
	}

	/**
	 * Read one fiscal year's counts from grantconts and save them as cells. Returns the number of agreements.
	 */
	public static function collect_fy( int $fy ): int {
		global $wpdb;
		$table = self::SOURCES[ self::SOURCE ];
		$db    = publictech_db( self::SOURCE_ALIAS );
		$rows  = $db->select(
			'SELECT /*+ MAX_EXECUTION_TIME(300000) */ owner_org_en AS org, MONTH(agreement_start_date) AS m,
			        LEFT(CAST(agreement_value AS CHAR), 1) AS d, COUNT(*) AS n, SUM(agreement_value) AS v
			   FROM `' . $table . '`
			  WHERE amendment_number IS NULL AND agreement_value >= 10
			    AND agreement_start_date >= ? AND agreement_start_date < ?
			    AND owner_org_en IS NOT NULL AND owner_org_en <> \'\'
			  GROUP BY owner_org_en, MONTH(agreement_start_date), LEFT(CAST(agreement_value AS CHAR), 1)',
			[ sprintf( '%d-04-01', $fy ), sprintf( '%d-04-01', $fy + 1 ) ]
		);
		$cells = self::cells_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$cells} WHERE source = %s AND fy = %d", self::SOURCE, $fy ) );
		$total = 0;
		$batch = [];
		$flush = static function () use ( &$batch, $wpdb, $cells ) {
			if ( $batch ) {
				$wpdb->query( "INSERT INTO {$cells} (source,fy,org,month,digit,n,value) VALUES " . implode( ',', $batch )
					. ' ON DUPLICATE KEY UPDATE n = n + VALUES(n), value = value + VALUES(value)' );
				$batch = [];
			}
		};
		foreach ( $rows as $r ) {
			$d = (int) $r['d'];
			$m = (int) $r['m'];
			if ( $d < 1 || $d > 9 || $m < 1 || $m > 12 ) {
				continue;
			}
			$org     = mb_substr( trim( (string) $r['org'] ), 0, 191 );
			$batch[] = $wpdb->prepare( '(%s,%d,%s,%d,%d,%d,%f)', self::SOURCE, $fy, $org, $m, $d, (int) $r['n'], (float) $r['v'] );
			$total  += (int) $r['n'];
			if ( count( $batch ) >= 500 ) {
				$flush();
			}
		}
		$flush();
		return $total;
	}

	/**
	 * Run every test on the saved cells and write the findings. Returns a summary.
	 *
	 * @return array{tested:int,flagged:int,by_test:array<string,int>,cleared:int}
	 */
	public static function score(): array {
		global $wpdb;
		$cells = self::cells_table();
		$fys   = self::fiscal_years();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT fy, org, month, digit, n, value FROM {$cells} WHERE source = %s AND fy BETWEEN %d AND %d", self::SOURCE, min( $fys ), max( $fys ) ),
			ARRAY_A
		);
		// Counts from years no longer tested are dropped.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$cells} WHERE source = %s AND fy < %d", self::SOURCE, self::FIRST_FY ) );
		$groups   = self::groups_from_cells( (array) $rows );
		$cands    = self::candidates( $groups );
		$findings = self::evaluate( $cands );

		$now     = gmdate( 'Y-m-d H:i:s' );
		$main    = self::table();
		$by_test = [];
		foreach ( $findings as $f ) {
			$by_test[ $f['test'] ] = ( $by_test[ $f['test'] ] ?? 0 ) + 1;
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$main} (source,test,scope,org,fy,n,statistic,p_value,p_adjusted,effect,detail,status,first_seen,last_seen)
				 VALUES (%s,%s,%s,%s,%d,%d,%f,%s,%s,%f,%s,'open',%s,%s)
				 ON DUPLICATE KEY UPDATE scope = VALUES(scope), n = VALUES(n), statistic = VALUES(statistic), p_value = VALUES(p_value),
				   p_adjusted = VALUES(p_adjusted), effect = VALUES(effect), detail = VALUES(detail), status = 'open', last_seen = VALUES(last_seen)",
				self::SOURCE, $f['test'], $f['scope'], $f['org'], $f['fy'], $f['n'], $f['statistic'],
				sprintf( '%.6e', $f['p_value'] ), sprintf( '%.6e', $f['p_adjusted'] ),
				$f['effect'], wp_json_encode( $f['detail'] ), $now, $now
			) );
		}
		// Anything open that this run did not find again is cleared (kept, not deleted).
		$cleared = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$main} SET status = 'cleared' WHERE source = %s AND status = 'open' AND test IN ('benford_first_digit','march_spike','march_concentration') AND last_seen < %s",
			self::SOURCE, $now
		) );
		$summary = [ 'tested' => count( $cands ), 'flagged' => count( $findings ), 'by_test' => $by_test, 'cleared' => $cleared ];
		update_option( self::LAST_OPTION, $summary + [ 'at' => $now, 'fiscal_years' => [ min( $fys ), max( $fys ) ] ], false );
		delete_transient( self::COUNT_KEY );
		wp_cache_delete( 'pt_count_flags', 'publictech' );
		return $summary;
	}

	/* ───────────────────────── Pure statistics (unit-tested) ───────────────────────── */

	/** Benford's expected first-digit proportions, keys 1..9. */
	public static function benford_expected(): array {
		$e = [];
		for ( $d = 1; $d <= 9; $d++ ) {
			$e[ $d ] = log10( 1 + 1 / $d );
		}
		return $e;
	}

	/**
	 * Benford first-digit test on digit counts (keys 1..9).
	 *
	 * @return array{n:int,chi2:float,p:float,mad:float,conformity:string,observed:array<int,float>,expected:array<int,float>}
	 */
	public static function benford_test( array $counts ): array {
		$n   = (int) array_sum( array_map( 'intval', $counts ) );
		$exp = self::benford_expected();
		$chi = 0.0;
		$mad = 0.0;
		$obs = [];
		for ( $d = 1; $d <= 9; $d++ ) {
			$o         = (int) ( $counts[ $d ] ?? 0 );
			$obs[ $d ] = $n ? $o / $n : 0.0;
			if ( $n ) {
				$e    = $exp[ $d ] * $n;
				$chi += ( $o - $e ) ** 2 / $e;
				$mad += abs( $obs[ $d ] - $exp[ $d ] );
			}
		}
		$mad /= 9;
		return [
			'n'          => $n,
			'chi2'       => $chi,
			'p'          => $n ? self::chi2_sf_df8( $chi ) : 1.0,
			'mad'        => $mad,
			'conformity' => self::nigrini_band( $mad ),
			'observed'   => $obs,
			'expected'   => $exp,
		];
	}

	/** Nigrini's first-digit conformity bands for the MAD. */
	public static function nigrini_band( float $mad ): string {
		if ( $mad <= 0.006 ) {
			return 'close';
		}
		if ( $mad <= 0.012 ) {
			return 'acceptable';
		}
		if ( $mad <= self::MAD_NONCONFORMITY ) {
			return 'marginal';
		}
		return 'nonconformity';
	}

	/** Upper tail of the chi-square distribution with 8 degrees of freedom (closed form for even df). */
	public static function chi2_sf_df8( float $x ): float {
		if ( $x <= 0 ) {
			return 1.0;
		}
		$h   = $x / 2;
		$sum = 1 + $h + $h * $h / 2 + $h ** 3 / 6;
		return min( 1.0, exp( -$h ) * $sum );
	}

	/** Complementary error function (Numerical Recipes erfcc; fractional error under 1.2e-7). */
	public static function erfc( float $x ): float {
		$z = abs( $x );
		$t = 1 / ( 1 + 0.5 * $z );
		$r = $t * exp( -$z * $z - 1.26551223 + $t * ( 1.00002368 + $t * ( 0.37409196 + $t * ( 0.09678418 + $t * ( -0.18628806
			+ $t * ( 0.27886807 + $t * ( -1.13520398 + $t * ( 1.48851587 + $t * ( -0.82215223 + $t * 0.17087277 ) ) ) ) ) ) ) ) );
		return $x >= 0 ? $r : 2 - $r;
	}

	/**
	 * One-sided test that k successes in n trials exceed probability p0 (normal approximation, continuity corrected).
	 *
	 * @return array{z:float,p:float}
	 */
	public static function binomial_upper( int $k, int $n, float $p0 ): array {
		if ( $n <= 0 || $p0 <= 0 || $p0 >= 1 ) {
			return [ 'z' => 0.0, 'p' => 1.0 ];
		}
		$sd = sqrt( $n * $p0 * ( 1 - $p0 ) );
		$z  = ( $k - 0.5 - $n * $p0 ) / $sd;
		return [ 'z' => $z, 'p' => min( 1.0, 0.5 * self::erfc( $z / M_SQRT2 ) ) ];
	}

	/**
	 * Benjamini-Hochberg adjusted p-values, same keys as the input.
	 *
	 * @param array<int|string,float> $p
	 * @return array<int|string,float>
	 */
	public static function bh_adjust( array $p ): array {
		$m = count( $p );
		if ( ! $m ) {
			return [];
		}
		asort( $p );
		$keys = array_keys( $p );
		$vals = array_values( $p );
		$adj  = [];
		$min  = 1.0;
		for ( $i = $m - 1; $i >= 0; $i-- ) {
			$min                = min( $min, $vals[ $i ] * $m / ( $i + 1 ) );
			$adj[ $keys[ $i ] ] = min( 1.0, $min );
		}
		return $adj;
	}

	/**
	 * Fold cells into per-department, per-fiscal-year groups.
	 *
	 * @param array<int,array<string,mixed>> $cells Rows with fy, org, month, digit, n, value.
	 * @return array<string,array<int,array{digits:array<int,int>,months:array<int,int>,month_value:array<int,float>,n:int,value:float}>>
	 */
	public static function groups_from_cells( array $cells ): array {
		$g = [];
		foreach ( $cells as $c ) {
			$org = (string) $c['org'];
			$fy  = (int) $c['fy'];
			$m   = (int) $c['month'];
			$d   = (int) $c['digit'];
			$n   = (int) $c['n'];
			$v   = (float) $c['value'];
			if ( $m < 1 || $m > 12 || $d < 1 || $d > 9 ) {
				continue;
			}
			if ( ! isset( $g[ $org ][ $fy ] ) ) {
				$g[ $org ][ $fy ] = [ 'digits' => array_fill( 1, 9, 0 ), 'months' => array_fill( 1, 12, 0 ), 'month_value' => array_fill( 1, 12, 0.0 ), 'n' => 0, 'value' => 0.0 ];
			}
			$g[ $org ][ $fy ]['digits'][ $d ]      += $n;
			$g[ $org ][ $fy ]['months'][ $m ]      += $n;
			$g[ $org ][ $fy ]['month_value'][ $m ] += $v;
			$g[ $org ][ $fy ]['n']                 += $n;
			$g[ $org ][ $fy ]['value']             += $v;
		}
		ksort( $g );
		return $g;
	}

	/**
	 * Every test that has enough data, before the multiple-comparisons correction.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function candidates( array $groups ): array {
		$out = [];
		foreach ( $groups as $org => $years ) {
			$org        = (string) $org;
			$all_digits = array_fill( 1, 9, 0 );
			$all_n      = 0;
			$all_march  = 0;
			$all_mvalue = 0.0;
			$all_value  = 0.0;
			foreach ( $years as $y ) {
				foreach ( $y['digits'] as $d => $c ) {
					$all_digits[ $d ] += $c;
				}
				$all_n      += $y['n'];
				$all_march  += $y['months'][3];
				$all_mvalue += $y['month_value'][3];
				$all_value  += $y['value'];
			}

			foreach ( $years as $fy => $y ) {
				// Benford, department and fiscal year.
				if ( $y['n'] >= self::MIN_BENFORD_N ) {
					$out[] = self::benford_candidate( $org, (int) $fy, 'dept_year', $y['digits'] );
				}
				// March spike against the department's other complete years.
				$base_n = $all_n - $y['n'];
				$base_m = $all_march - $y['months'][3];
				if ( $y['n'] >= self::MIN_MARCH_N && $base_n >= self::MIN_MARCH_BASELINE ) {
					$p0    = min( 0.999, max( $base_m / $base_n, 1 / $base_n ) );
					$share = $y['months'][3] / $y['n'];
					$t     = self::binomial_upper( (int) $y['months'][3], (int) $y['n'], $p0 );
					$out[] = [
						'test'      => 'march_spike',
						'scope'     => 'dept_year',
						'org'       => $org,
						'fy'        => (int) $fy,
						'n'         => (int) $y['n'],
						'statistic' => $t['z'],
						'p_value'   => $t['p'],
						'effect'    => $share,
						'qualifies' => $share >= self::MARCH_RATIO * $p0 && ( $share - $p0 ) >= self::MARCH_MIN_POINTS,
						'detail'    => [
							'march'       => (int) $y['months'][3],
							'share'       => $share,
							'baseline'    => $p0,
							'baseline_n'  => $base_n,
							'march_value' => round( $y['month_value'][3], 2 ),
							'value'       => round( $y['value'], 2 ),
							'value_share' => $y['value'] > 0 ? $y['month_value'][3] / $y['value'] : 0.0,
							'months'      => array_values( $y['months'] ),
						],
					];
				}
			}

			if ( $all_n >= self::MIN_BENFORD_N && count( $years ) > 1 ) {
				$out[] = self::benford_candidate( $org, 0, 'dept', $all_digits );
			}
			if ( $all_n >= self::MIN_MARCH_BASELINE ) {
				$share = $all_march / $all_n;
				$t     = self::binomial_upper( $all_march, $all_n, self::CALENDAR_MARCH );
				$out[] = [
					'test'      => 'march_concentration',
					'scope'     => 'dept',
					'org'       => $org,
					'fy'        => 0,
					'n'         => $all_n,
					'statistic' => $t['z'],
					'p_value'   => $t['p'],
					'effect'    => $share,
					'qualifies' => $share >= self::CONCENTRATION_RATIO * self::CALENDAR_MARCH,
					'detail'    => [
						'march'       => $all_march,
						'share'       => $share,
						'baseline'    => self::CALENDAR_MARCH,
						'march_value' => round( $all_mvalue, 2 ),
						'value'       => round( $all_value, 2 ),
						'value_share' => $all_value > 0 ? $all_mvalue / $all_value : 0.0,
						'years'       => count( $years ),
						'first_fy'    => (int) min( array_keys( $years ) ),
						'last_fy'     => (int) max( array_keys( $years ) ),
					],
				];
			}
		}
		return $out;
	}

	private static function benford_candidate( string $org, int $fy, string $scope, array $digits ): array {
		$b = self::benford_test( $digits );
		return [
			'test'      => 'benford_first_digit',
			'scope'     => $scope,
			'org'       => $org,
			'fy'        => $fy,
			'n'         => $b['n'],
			'statistic' => $b['chi2'],
			'p_value'   => $b['p'],
			'effect'    => $b['mad'],
			'qualifies' => $b['mad'] > self::MAD_NONCONFORMITY,
			'detail'    => [
				'counts'     => array_values( array_map( 'intval', $digits ) ),
				'observed'   => array_map( static fn( $v ) => round( $v, 4 ), array_values( $b['observed'] ) ),
				'expected'   => array_map( static fn( $v ) => round( $v, 4 ), array_values( $b['expected'] ) ),
				'mad'        => $b['mad'],
				'conformity' => $b['conformity'],
			],
		];
	}

	/**
	 * Apply the correction and the effect-size conditions. Returns only the anomalies to show.
	 *
	 * @param array<int,array<string,mixed>> $cands From candidates().
	 * @return array<int,array<string,mixed>>
	 */
	public static function evaluate( array $cands ): array {
		$adj = self::bh_adjust( array_map( static fn( $c ) => (float) $c['p_value'], $cands ) );
		$out = [];
		foreach ( $cands as $i => $c ) {
			$c['p_adjusted'] = $adj[ $i ] ?? 1.0;
			if ( $c['qualifies'] && $c['p_adjusted'] < self::FDR_Q ) {
				unset( $c['qualifies'] );
				$c['detail']['tests_in_run'] = count( $cands );
				$out[] = $c;
			}
		}
		return $out;
	}

	/* ───────────────────────── Reading (pages, tile) ───────────────────────── */

	/**
	 * Open anomalies, by department then newest fiscal year.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function open( string $org = '' ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return [];
		}
		$main = self::table();
		$sql  = "SELECT * FROM {$main} WHERE source = %s AND status = 'open'";
		$args = [ self::SOURCE ];
		if ( '' !== $org ) {
			$sql   .= ' AND org = %s';
			$args[] = $org;
		}
		$sql .= ' ORDER BY org ASC, fy = 0 DESC, fy DESC, test ASC';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		foreach ( $rows as &$r ) {
			$r['detail'] = json_decode( (string) $r['detail'], true ) ?: [];
		}
		unset( $r );
		return $rows;
	}

	/** ['total' => n, <test> => n, 'departments' => n] */
	public static function open_counts(): array {
		$c = get_transient( self::COUNT_KEY );
		if ( is_array( $c ) ) {
			return $c;
		}
		global $wpdb;
		$c = [ 'total' => 0, 'benford_first_digit' => 0, 'march_spike' => 0, 'march_concentration' => 0, 'departments' => 0 ];
		if ( self::installed() ) {
			$main = self::table();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT test, COUNT(*) AS n FROM {$main} WHERE source = %s AND status = 'open' GROUP BY test", self::SOURCE ), ARRAY_A ) as $r ) {
				$c[ (string) $r['test'] ] = (int) $r['n'];
				$c['total']              += (int) $r['n'];
			}
			$c['departments'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT org) FROM {$main} WHERE source = %s AND status = 'open'", self::SOURCE ) );
		}
		set_transient( self::COUNT_KEY, $c, HOUR_IN_SECONDS );
		return $c;
	}

	private static function installed(): bool {
		return get_option( 'pt_anomalies_db_version' ) === self::DB_VERSION;
	}

	/** "2019-20" for 2019; "all years" for 0. */
	public static function fy_label( int $fy ): string {
		return $fy ? sprintf( '%d-%02d', $fy, ( $fy + 1 ) % 100 ) : __( 'all years', 'publictech-core' );
	}

	/** One plain sentence describing an anomaly row. */
	public static function describe( array $r ): string {
		$d = (array) ( $r['detail'] ?? [] );
		switch ( (string) $r['test'] ) {
			case 'benford_first_digit':
				$obs = array_values( (array) ( $d['observed'] ?? [] ) );
				$exp = array_values( (array) ( $d['expected'] ?? [] ) );
				$big = 0;
				$gap = 0.0;
				foreach ( $obs as $i => $o ) {
					$g = (float) $o - (float) ( $exp[ $i ] ?? 0 );
					if ( abs( $g ) > abs( $gap ) ) {
						$gap = $g;
						$big = (int) $i;
					}
				}
				return sprintf(
					/* translators: 1: number of agreements, 2: digit, 3: observed percent, 4: expected percent, 5: MAD */
					__( 'Of %1$s agreement values, %3$s%% start with the digit %2$d; Benford\'s law expects %4$s%%. Mean absolute deviation %5$s (above 0.015 is nonconformity).', 'publictech-core' ),
					number_format_i18n( (int) $r['n'] ),
					$big + 1,
					number_format_i18n( 100 * (float) ( $obs[ $big ] ?? 0 ), 1 ),
					number_format_i18n( 100 * (float) ( $exp[ $big ] ?? 0 ), 1 ),
					number_format( (float) $r['effect'], 3 )
				);
			case 'march_spike':
				return sprintf(
					/* translators: 1: March agreements, 2: all agreements, 3: share, 4: baseline share, 5: value share */
					__( '%1$s of %2$s agreements (%3$s%%) start in March, the last month of the fiscal year. In this department\'s other years the share is %4$s%%. March holds %5$s%% of the year\'s value.', 'publictech-core' ),
					number_format_i18n( (int) ( $d['march'] ?? 0 ) ),
					number_format_i18n( (int) $r['n'] ),
					number_format_i18n( 100 * (float) ( $d['share'] ?? 0 ), 1 ),
					number_format_i18n( 100 * (float) ( $d['baseline'] ?? 0 ), 1 ),
					number_format_i18n( 100 * (float) ( $d['value_share'] ?? 0 ), 1 )
				);
			case 'march_concentration':
				return sprintf(
					/* translators: 1: March agreements, 2: all agreements, 3: share, 4: value share */
					__( 'Over all years, %1$s of %2$s agreements (%3$s%%) start in March; an even spread over the year would put about 8.5%% in March. March holds %4$s%% of the value.', 'publictech-core' ),
					number_format_i18n( (int) ( $d['march'] ?? 0 ) ),
					number_format_i18n( (int) $r['n'] ),
					number_format_i18n( 100 * (float) ( $d['share'] ?? 0 ), 1 ),
					number_format_i18n( 100 * (float) ( $d['value_share'] ?? 0 ), 1 )
				);
		}
		return (string) $r['test'];
	}

	/** Short label for a test. */
	public static function test_label( string $test ): string {
		$labels = [
			'benford_first_digit' => __( 'First digits differ from Benford\'s law', 'publictech-core' ),
			'march_spike'         => __( 'More agreements start in March than in other years', 'publictech-core' ),
			'march_concentration' => __( 'Agreements cluster in March', 'publictech-core' ),
		];
		return $labels[ $test ] ?? $test;
	}

	/* ───────────────────────── Legacy inline hook ───────────────────────── */

	/**
	 * Analyse a batch of rows passed through `publictech_analyze` and store what it finds.
	 *
	 * @param string                         $schema External DB alias.
	 * @param string                         $table  Table name.
	 * @param array<int,array<string,mixed>> $rows   Rows to analyse.
	 */
	public function analyze_batch( string $schema, string $table, array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		$flags = self::statistical_flags( $rows );
		// Hook signature: add_filter( 'publictech_anomaly_review', fn( $flags, $rows, $schema, $table ) => $flags );
		$flags = (array) apply_filters( 'publictech_anomaly_review', $flags, $rows, $schema, $table );
		if ( ! $flags || ! self::installed() ) {
			return;
		}
		global $wpdb;
		$by = [];
		foreach ( $flags as $f ) {
			$reason                  = sanitize_key( (string) ( $f['reason'] ?? 'flag' ) );
			$by[ $reason ]['n']      = ( $by[ $reason ]['n'] ?? 0 ) + 1;
			$by[ $reason ]['score']  = max( (float) ( $by[ $reason ]['score'] ?? 0 ), (float) ( $f['score'] ?? 0 ) );
			$by[ $reason ]['rows'][] = $f['row_id'] ?? null;
		}
		$now  = gmdate( 'Y-m-d H:i:s' );
		$main = self::table();
		foreach ( $by as $reason => $x ) {
			$ids = array_slice( array_values( array_filter( $x['rows'], static fn( $v ) => null !== $v ) ), 0, 200 );
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$main} (source,test,scope,org,fy,n,statistic,effect,detail,status,first_seen,last_seen)
				 VALUES (%s,%s,'batch',%s,0,%d,%f,%f,%s,'open',%s,%s)
				 ON DUPLICATE KEY UPDATE n = VALUES(n), statistic = VALUES(statistic), detail = VALUES(detail), last_seen = VALUES(last_seen)",
				mb_substr( $schema, 0, 32 ), mb_substr( (string) $reason, 0, 32 ), mb_substr( $table, 0, 191 ), $x['n'], $x['score'], $x['score'],
				wp_json_encode( [ 'rows' => $ids ] ), $now, $now
			) );
		}
	}

	/** Findings stored for a schema/table by the inline hook. */
	public function flags_for( string $schema, string $table ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return [];
		}
		$main = self::table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$main} WHERE source = %s AND org = %s ORDER BY last_seen DESC", $schema, $table ), ARRAY_A );
	}

	/**
	 * Row-level checks for the inline hook. Public + static so unit tests can exercise the math without WP.
	 *
	 * @return array<int,array{row_id:mixed,reason:string,score:float}>
	 */
	public static function statistical_flags( array $rows ): array {
		$out = [];

		// 1) Benford on the amount column, batch of 30 or more.
		$amount_key = null;
		foreach ( [ 'amount_cad', 'amount', 'value' ] as $k ) {
			if ( isset( $rows[0][ $k ] ) ) {
				$amount_key = $k;
				break;
			}
		}
		if ( $amount_key && count( $rows ) >= 30 ) {
			$counts = array_fill( 1, 9, 0 );
			foreach ( $rows as $r ) {
				$d = self::first_digit( (float) ( $r[ $amount_key ] ?? 0 ) );
				if ( $d ) {
					$counts[ $d ]++;
				}
			}
			if ( array_sum( $counts ) >= 30 ) {
				$b = self::benford_test( $counts );
				// p of about 0.05 at 8 df is 15.507.
				if ( $b['chi2'] > 15.507 ) {
					$out[] = [ 'row_id' => null, 'reason' => 'benford_first_digit', 'score' => round( $b['chi2'], 2 ) ];
				}
			}
		}

		// 2) Weekend / holiday timing.
		$date_key = null;
		foreach ( [ 'awarded_date', 'txn_date', 'date' ] as $k ) {
			if ( isset( $rows[0][ $k ] ) ) {
				$date_key = $k;
				break;
			}
		}
		if ( $date_key ) {
			$holidays = (array) apply_filters( 'publictech_anomaly_holidays', [ '01-01', '07-01', '12-25', '12-26' ] );
			foreach ( $rows as $r ) {
				$raw = (string) ( $r[ $date_key ] ?? '' );
				if ( '' === $raw ) {
					continue;
				}
				$ts = strtotime( $raw );
				if ( ! $ts ) {
					continue;
				}
				$dow = (int) gmdate( 'w', $ts );
				$md  = gmdate( 'm-d', $ts );
				if ( 0 === $dow || 6 === $dow || in_array( $md, $holidays, true ) ) {
					$out[] = [
						'row_id' => $r['id'] ?? $r['txn_id'] ?? null,
						'reason' => 0 === $dow || 6 === $dow ? 'weekend_award' : 'holiday_award',
						'score'  => 1.0,
					];
				}
			}
		}

		return $out;
	}

	/** Leading digit 1..9 of a positive number, 0 when there is none. */
	public static function first_digit( float $v ): int {
		if ( $v <= 0 || ! is_finite( $v ) ) {
			return 0;
		}
		$d = (int) floor( $v / 10 ** floor( log10( $v ) ) + 1e-9 );
		return $d >= 1 && $d <= 9 ? $d : 0;
	}
}

/**
 * wp govdata-anomalies: run the anomaly detector in batches from the command line.
 */
final class Anomalies_CLI {

	/**
	 * Collect the counts (every complete fiscal year, or one) and score them.
	 *
	 * ## OPTIONS
	 *
	 * [--fy=<year>]
	 * : Only re-collect this fiscal year (2019 = 2019-20), then score.
	 *
	 * [--score-only]
	 * : Do not read grantconts; score the counts already saved.
	 */
	public function run( $args, $assoc ): void {
		Anomalies::install();
		if ( empty( $assoc['score-only'] ) ) {
			$fys = isset( $assoc['fy'] ) ? [ (int) $assoc['fy'] ] : Anomalies::fiscal_years();
			foreach ( $fys as $fy ) {
				$t = microtime( true );
				$n = Anomalies::collect_fy( $fy );
				\WP_CLI::line( sprintf( '%s: %s agreements (%.1fs)', Anomalies::fy_label( $fy ), number_format( $n ), microtime( true ) - $t ) );
			}
		}
		$s = Anomalies::score();
		\WP_CLI::success( sprintf( '%d tests, %d anomalies open %s, %d cleared', $s['tested'], $s['flagged'], wp_json_encode( $s['by_test'] ), $s['cleared'] ) );
	}

	/** Show the last run, any run in progress and the open counts. */
	public function status( $args, $assoc ): void {
		$next = wp_next_scheduled( Anomalies::CRON_HOOK );
		\WP_CLI::line( 'last run: ' . wp_json_encode( get_option( Anomalies::LAST_OPTION ) ) );
		\WP_CLI::line( 'in progress: ' . wp_json_encode( get_option( Anomalies::RUN_OPTION ) ) );
		\WP_CLI::line( 'next weekly run: ' . ( $next ? gmdate( 'c', (int) $next ) : 'not scheduled' ) );
		\WP_CLI::line( 'open: ' . wp_json_encode( Anomalies::open_counts() ) );
	}

	/**
	 * List open anomalies.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : How many (default 50).
	 */
	public function list( $args, $assoc ): void {
		$rows = array_slice( Anomalies::open(), 0, (int) ( $assoc['limit'] ?? 50 ) );
		$out  = array_map(
			static fn( $r ) => [
				'id'     => $r['id'],
				'test'   => $r['test'],
				'org'    => $r['org'],
				'fy'     => Anomalies::fy_label( (int) $r['fy'] ),
				'n'      => $r['n'],
				'effect' => round( (float) $r['effect'], 4 ),
				'p_adj'  => sprintf( '%.2e', (float) $r['p_adjusted'] ),
			],
			$rows
		);
		\WP_CLI\Utils\format_items( 'table', $out, [ 'id', 'test', 'org', 'fy', 'n', 'effect', 'p_adj' ] );
	}
}
