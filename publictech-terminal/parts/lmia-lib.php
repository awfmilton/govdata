<?php
/**
 * Small formatting helpers for the foreign worker approvals (LMIA) templates.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'pt_lmia_n' ) ) {
	/** Whole number with thousands separators; a dash for null. */
	function pt_lmia_n( $v ): string {
		return null === $v ? '-' : number_format_i18n( (float) $v );
	}

	/** Rate with one decimal. */
	function pt_lmia_rate( $v ): string {
		return null === $v ? '-' : number_format_i18n( (float) $v, 1 );
	}

	/** '2026Q2' -> 'April to June 2026'; '2017H1' -> 'January to June 2017'; '2015' -> '2015'. */
	function pt_lmia_period( string $p ): string {
		$q = [ 1 => __( 'January to March', 'publictech-terminal' ), 2 => __( 'April to June', 'publictech-terminal' ), 3 => __( 'July to September', 'publictech-terminal' ), 4 => __( 'October to December', 'publictech-terminal' ) ];
		if ( preg_match( '/^(\d{4})Q([1-4])$/', $p, $m ) ) {
			return $q[ (int) $m[2] ] . ' ' . $m[1];
		}
		if ( preg_match( '/^(\d{4})H1$/', $p, $m ) ) {
			return __( 'January to June', 'publictech-terminal' ) . ' ' . $m[1];
		}
		return $p;
	}

	/** Stream code -> label. */
	function pt_lmia_stream( string $s ): string {
		$l = [
			'hw'  => __( 'High-wage', 'publictech-terminal' ),
			'lw'  => __( 'Low-wage', 'publictech-terminal' ),
			'ag'  => __( 'Primary agriculture', 'publictech-terminal' ),
			'gt'  => __( 'Global Talent', 'publictech-terminal' ),
			'pr'  => __( 'Permanent residence only', 'publictech-terminal' ),
			'na'  => __( 'Not given (2014 to 2016)', 'publictech-terminal' ),
			'ot'  => __( 'Other or not stated', 'publictech-terminal' ),
			'all' => __( 'All streams', 'publictech-terminal' ),
		];
		return $l[ $s ] ?? $s;
	}

	/** Year label: the latest year is marked partial when its last quarter is not out yet. */
	function pt_lmia_year( int $y, array $full_years ): string {
		return in_array( $y, array_map( 'intval', $full_years ), true ) ? (string) $y : sprintf( __( '%d (so far)', 'publictech-terminal' ), $y );
	}

	/** Province code -> name. */
	function pt_lmia_prov( string $c ): string {
		$n = [ 'NL' => 'Newfoundland and Labrador', 'PE' => 'Prince Edward Island', 'NS' => 'Nova Scotia', 'NB' => 'New Brunswick', 'QC' => 'Quebec', 'ON' => 'Ontario', 'MB' => 'Manitoba', 'SK' => 'Saskatchewan', 'AB' => 'Alberta', 'BC' => 'British Columbia', 'YT' => 'Yukon', 'NT' => 'Northwest Territories', 'NU' => 'Nunavut', 'XX' => 'Outside Canada' ];
		return $n[ $c ] ?? $c;
	}
}
