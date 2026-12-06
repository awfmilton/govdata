<?php
/**
 * Verified-facts builders for public summaries of the immigration pages and country pages.
 *
 * Pure static transforms from the precomputed JSON payloads stored in grantconts.imm_report and
 * grantconts.cty_report. Never touches the database, never calls WordPress globals, never computes
 * new percentages, and never outputs lists of MPs' or senators' names.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Summary_Facts_Imm {

	/** Maximum number of data facts kept alongside page and source. */
	private const MAX_FACTS = 12;

	/** Short lowercase month names for YTD key suffixes. */
	private const MONTHS_SHORT = [
		1  => 'jan',
		2  => 'feb',
		3  => 'mar',
		4  => 'apr',
		5  => 'may',
		6  => 'jun',
		7  => 'jul',
		8  => 'aug',
		9  => 'sep',
		10 => 'oct',
		11 => 'nov',
		12 => 'dec',
	];

	/**
	 * Build verified facts for one of the eight immigration pages.
	 *
	 * @param string $key     Payload key from Immigration_Pages::TEMPLATES.
	 * @param array  $payload Decoded imm_report JSON payload.
	 * @return array<string, int|float|string|bool>
	 */
	public static function imm( string $key, array $payload ): array {
		if ( [] === $payload ) {
			return [];
		}
		if ( array_key_exists( 'available', $payload ) && false === $payload['available'] ) {
			return [];
		}

		return match ( $key ) {
			'overview'       => self::imm_overview( $payload ),
			'pr_countries'   => self::imm_pr_countries( $payload ),
			'temporary'      => self::imm_temporary( $payload ),
			'refugee_claims' => self::imm_refugee_claims( $payload ),
			'express_entry'  => self::imm_express_entry( $payload ),
			'law_parliament' => self::imm_law_parliament( $payload ),
			'jobs'           => self::imm_jobs( $payload ),
			'asylum'         => self::imm_asylum( $payload ),
			default          => [],
		};
	}

	/**
	 * Build verified facts for one country report page (/country/{slug}/).
	 *
	 * @param array $payload Decoded cty_report payload for 'country:<slug>'.
	 * @return array<string, int|float|string|bool>
	 */
	public static function country( array $payload ): array {
		if ( [] === $payload ) {
			return [];
		}
		if ( array_key_exists( 'available', $payload ) && false === $payload['available'] ) {
			return [];
		}

		$c    = self::arr( $payload['country'] ?? null );
		$name = self::str( $c['name'] ?? null );
		if ( '' === $name ) {
			return [];
		}

		$im    = self::arr( $payload['immigration'] ?? null );
		$ad    = self::arr( $payload['aid'] ?? null );
		$tr    = self::arr( $payload['temporary'] ?? null );
		$gr    = self::arr( $payload['grants'] ?? null );
		$pp    = self::arr( $payload['parliamentarians'] ?? null );
		$laws  = self::arr( $payload['laws'] ?? null );
		$bills = self::arr( $payload['bills'] ?? null );

		$facts = [];

		$last_full = self::pos_int( $im['last_full_year'] ?? null );
		$last10    = self::pos_num( $im['last10'] ?? null );
		if ( null !== $last_full && null !== $last10 ) {
			$span = ( $last_full - 9 ) . '_to_' . $last_full;
			$facts[ 'permanent_residents_' . $span ] = $last10;
			$rank = self::pos_int( $im['rank_last10'] ?? null );
			if ( null !== $rank ) {
				$facts[ 'permanent_residents_rank_' . $span ] = $rank;
			}
		}

		$since_1964 = self::pos_num( $im['since_1964'] ?? null );
		if ( null !== $since_1964 ) {
			$facts['permanent_residents_since_1964'] = $since_1964;
		}

		$aid_last  = self::pos_int( $ad['last_year'] ?? null );
		$base_year = self::pos_int( $ad['base_year'] ?? null );
		$aid10     = self::pos_num( $ad['last10_gross'] ?? null );
		$aid_total = self::pos_num( $ad['total_gross'] ?? null );
		$usd_unit  = null !== $base_year ? 'millions_' . $base_year . '_usd' : 'millions_usd';
		if ( null !== $aid_last && null !== $aid10 ) {
			$aspan = ( $aid_last - 9 ) . '_to_' . $aid_last;
			$facts[ 'aid_gross_' . $usd_unit . '_' . $aspan ] = $aid10;
			$arank = self::pos_int( $ad['rank_last10'] ?? null );
			if ( null !== $arank ) {
				$facts[ 'aid_rank_' . $aspan ] = $arank;
			}
		} elseif ( null !== $aid_total ) {
			$facts[ 'aid_total_gross_' . $usd_unit . '_since_1960' ] = $aid_total;
		}

		$mps      = 0;
		$senators = 0;
		foreach ( $pp as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			if ( ! empty( $p['mp'] ) ) {
				++$mps;
			}
			if ( ! empty( $p['senator'] ) ) {
				++$senators;
			}
		}
		if ( $mps > 0 ) {
			$facts['mps_born_here_since_1867'] = $mps;
		}
		if ( $senators > 0 ) {
			$facts['senators_born_here_since_1867'] = $senators;
		}

		$law_count      = 0;
		$sanction_count = 0;
		foreach ( $laws as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			++$law_count;
			if ( 'sanctions' === ( $l['topic'] ?? '' ) ) {
				++$sanction_count;
			}
		}
		if ( $law_count > 0 ) {
			$facts['federal_laws_naming_country'] = $law_count;
		}
		if ( $sanction_count > 0 ) {
			$facts['sanctions_laws_count'] = $sanction_count;
		}

		$bill_count = 0;
		foreach ( $bills as $b ) {
			if ( is_array( $b ) ) {
				++$bill_count;
			}
		}
		if ( $bill_count > 0 ) {
			$facts['house_bills_naming_country_since_1994'] = $bill_count;
		}

		$years5 = self::year_pair( $tr['years5'] ?? null );
		$study5 = self::pos_num( $tr['study5'] ?? null );
		if ( null !== $years5 && null !== $study5 ) {
			$facts[ 'study_permits_' . $years5[0] . '_to_' . $years5[1] ] = $study5;
		}

		$asy_years = self::year_pair( $tr['asylum_years'] ?? null );
		$asy_ref   = self::pos_num( $tr['asylum_referred5'] ?? null );
		if ( null !== $asy_years && null !== $asy_ref ) {
			$facts[ 'refugee_claims_' . $asy_years[0] . '_to_' . $asy_years[1] ] = $asy_ref;
		}

		$grants_total = self::pos_num( $gr['total'] ?? null );
		if ( null !== $grants_total ) {
			$facts['federal_grants_cad'] = $grants_total;
		}

		$meta = [];
		if ( ! empty( $c['historical'] ) ) {
			$meta['historical_state'] = true;
		}

		return self::finalize(
			$name . ' and Canada: immigration, aid, laws and Parliament',
			'IRCC, Statistics Canada, OECD DAC2a, Global Affairs Canada, Justice Laws, LEGISinfo, Wikidata',
			$facts,
			$meta
		);
	}

	/**
	 * Build verified facts for the /countries/ index page.
	 *
	 * @param array $payload Decoded cty_report payload for 'index'.
	 * @return array<string, int|float|string|bool>
	 */
	public static function country_index( array $payload ): array {
		if ( [] === $payload ) {
			return [];
		}
		if ( array_key_exists( 'available', $payload ) && false === $payload['available'] ) {
			return [];
		}

		$tot  = self::arr( $payload['totals'] ?? null );
		$cm   = self::arr( $payload['current_mps'] ?? null );
		$rows = self::arr( $payload['countries'] ?? null );

		$facts = [];

		$countries = self::pos_int( $tot['countries'] ?? null );
		if ( null !== $countries ) {
			$facts['countries_count'] = $countries;
		}

		$imm_last = self::pos_int( $tot['immigration_last_full_year'] ?? null );
		if ( null !== $imm_last ) {
			$facts['immigration_last_full_year'] = $imm_last;
		}

		$aid_last = self::pos_int( $tot['aid_last_year'] ?? null );
		if ( null !== $aid_last ) {
			$facts['aid_last_year'] = $aid_last;
		}

		$born_abroad_all = self::pos_int( $tot['parliamentarians_born_abroad'] ?? null );
		if ( null !== $born_abroad_all ) {
			$facts['parliamentarians_born_abroad_since_1867'] = $born_abroad_all;
		}

		$cm_members = self::pos_int( $cm['members'] ?? null );
		if ( null !== $cm_members ) {
			$facts['current_mps_total'] = $cm_members;
		}

		$cm_abroad = self::pos_int( $cm['born_abroad'] ?? null );
		if ( null !== $cm_abroad ) {
			$facts['current_mps_born_abroad'] = $cm_abroad;
		}

		$laws = self::pos_int( $tot['laws'] ?? null );
		if ( null !== $laws ) {
			$facts['laws_naming_a_country'] = $laws;
		}

		$bills = self::pos_int( $tot['bills'] ?? null );
		if ( null !== $bills ) {
			$facts['house_bills_naming_a_country_since_1994'] = $bills;
		}

		if ( $rows ) {
			$imm_list = [];
			$aid_list = [];
			foreach ( $rows as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$cname = self::str( $r['name'] ?? null );
				if ( '' === $cname ) {
					continue;
				}
				$iv = self::pos_num( $r['imm_last10'] ?? null );
				if ( null !== $iv ) {
					$imm_list[] = [ $cname, $iv ];
				}
				$av = self::pos_num( $r['aid_last10'] ?? null );
				if ( null !== $av ) {
					$aid_list[] = [ $cname, $av ];
				}
			}

			if ( $imm_list ) {
				usort( $imm_list, static fn( array $a, array $b ): int => $b[1] <=> $a[1] );
				$imm_key = null !== $imm_last
					? 'top_immigration_countries_' . ( $imm_last - 9 ) . '_to_' . $imm_last
					: 'top_immigration_countries_10_years';
				$facts[ $imm_key ] = self::format_ranked_pairs( array_slice( $imm_list, 0, 3 ) );
			}

			if ( $aid_list ) {
				usort( $aid_list, static fn( array $a, array $b ): int => $b[1] <=> $a[1] );
				$base     = self::pos_int( $tot['aid_base_year'] ?? null );
				$usd_unit = null !== $base ? 'millions_' . $base . '_usd' : 'millions_usd';
				$aid_key  = null !== $aid_last
					? 'top_aid_countries_' . $usd_unit . '_' . ( $aid_last - 9 ) . '_to_' . $aid_last
					: 'top_aid_countries_' . $usd_unit . '_10_years';
				$facts[ $aid_key ] = self::format_ranked_pairs( array_slice( $aid_list, 0, 3 ) );
			}
		}

		return self::finalize(
			'Canada and the world: countries index',
			'IRCC, Statistics Canada, OECD DAC2a, Justice Laws, LEGISinfo, Library of Parliament, Wikidata',
			$facts
		);
	}

	/**
	 * Build verified facts for the /foreign-aid/ page.
	 *
	 * @param array $payload Decoded cty_report payload for 'aid'.
	 * @return array<string, int|float|string|bool>
	 */
	public static function foreign_aid( array $payload ): array {
		if ( [] === $payload ) {
			return [];
		}
		if ( array_key_exists( 'available', $payload ) && false === $payload['available'] ) {
			return [];
		}

		$tot      = self::arr( $payload['totals'] ?? null );
		$ref      = self::arr( $payload['refugees'] ?? null );
		$gac      = self::arr( $payload['gac'] ?? null );
		$top10    = self::arr( $payload['top_last10'] ?? null );
		$agencies = self::arr( $payload['agencies_last10'] ?? null );
		$cad      = self::arr( $payload['cad'] ?? null );
		$win      = self::year_pair( $payload['window'] ?? null );
		$base     = self::pos_int( $payload['base_year'] ?? null );
		$usd_unit = null !== $base ? 'millions_' . $base . '_usd' : 'millions_usd';

		$facts = [];

		$first_row = ( $tot && is_array( $tot[0] ?? null ) ) ? $tot[0] : [];
		$last_row  = $tot ? end( $tot ) : [];
		$last_row  = is_array( $last_row ) ? $last_row : [];

		$first_yr = self::pos_int( $first_row[0] ?? null );
		$last_yr  = self::pos_int( $last_row[0] ?? null );
		if ( null !== $first_yr && null !== $last_yr ) {
			$facts['series_years'] = $first_yr . ' to ' . $last_yr;
		}

		$last_cad = self::pos_num( $last_row[1] ?? null );
		if ( null !== $last_yr && null !== $last_cad ) {
			$facts[ 'net_oda_cad_millions_' . $last_yr ] = $last_cad;
		}

		foreach ( array_reverse( $tot ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$ge_yr  = self::pos_int( $r[0] ?? null );
			$ge_pct = self::pos_num( $r[4] ?? null );
			if ( null !== $ge_yr && null !== $ge_pct ) {
				$facts[ 'oda_share_of_gni_pct_' . $ge_yr ] = $ge_pct;
				break;
			}
		}

		foreach ( array_reverse( $ref ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$ref_yr  = self::pos_int( $r[0] ?? null );
			$ref_cad = self::pos_num( $r[1] ?? null );
			if ( null !== $ref_yr && null !== $ref_cad ) {
				$facts[ 'in_donor_refugee_costs_cad_millions_' . $ref_yr ] = $ref_cad;
				break;
			}
		}

		$gac_from = null;
		foreach ( self::arr( $gac['by_year'] ?? null ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$gy = self::pos_int( $r[0] ?? null );
			$gn = self::pos_int( $r[1] ?? null );
			if ( null !== $gy && null !== $gn && $gn >= 100 ) {
				$gac_from = $gy;
				break;
			}
		}
		$gac_suffix = null !== $gac_from ? '_since_' . $gac_from : '';
		$gac_n      = self::pos_int( $gac['n'] ?? null );
		if ( null !== $gac_n ) {
			$facts[ 'gac_agreements_count' . $gac_suffix ] = $gac_n;
		}
		$gac_val = self::pos_num( $gac['value'] ?? null );
		if ( null !== $gac_val ) {
			$facts[ 'gac_agreements_value_cad' . $gac_suffix ] = $gac_val;
		}

		$win_suffix = null !== $win ? '_' . $win[0] . '_to_' . $win[1] : '';
		if ( $top10 ) {
			$pairs = [];
			foreach ( $top10 as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$cname = self::str( $r[1] ?? null );
				$val   = self::pos_num( $r[2] ?? null );
				if ( '' !== $cname && null !== $val ) {
					$pairs[] = [ $cname, $val ];
				}
			}
			if ( $pairs ) {
				$facts[ 'top_recipients_' . $usd_unit . $win_suffix ] = self::format_ranked_pairs( array_slice( $pairs, 0, 5 ) );
			}
		}

		if ( $agencies ) {
			$pairs = [];
			foreach ( $agencies as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$aname = self::str( $r[0] ?? null );
				$val   = self::pos_num( $r[1] ?? null );
				if ( '' !== $aname && null !== $val ) {
					$pairs[] = [ $aname, $val ];
				}
			}
			if ( $pairs ) {
				$facts[ 'top_multilateral_agencies_' . $usd_unit . $win_suffix ] = self::format_ranked_pairs( array_slice( $pairs, 0, 3 ) );
			}
		}

		$spearman = self::num( $payload['spearman_imm_aid'] ?? null );
		if ( null !== $spearman && 0.0 !== (float) $spearman ) {
			$facts['spearman_correlation_immigrants_and_aid'] = $spearman;
		}

		$last_fy = self::str( $cad['last_fy'] ?? null );
		if ( '' !== $last_fy ) {
			$facts['latest_fiscal_year_gac_stats'] = $last_fy;
		}

		return self::finalize(
			'Canada foreign aid',
			'OECD DAC1 and DAC2a, Global Affairs Canada, IRCC, Justice Laws, LEGISinfo',
			$facts
		);
	}

	/* ---------- immigration builders ---------- */

	private static function imm_overview( array $p ): array {
		$facts = [];

		$last_yr  = self::pos_int( $p['last_full_year'] ?? null );
		$nat      = self::arr( $p['national'] ?? null );
		$nat_last = self::arr( $p['national_last'] ?? null );
		$nat_prev = self::arr( $p['national_prev'] ?? null );
		$nat_peak = self::arr( $p['national_peak'] ?? null );
		$ytd      = self::arr( $p['ytd'] ?? null );
		$cat      = self::arr( $p['categories'] ?? null );
		$top      = self::arr( $p['top'] ?? null );
		$tmp      = self::arr( $p['temporary'] ?? null );
		$ref      = self::arr( $p['refugee'] ?? null );

		$pr_yr  = self::pos_int( $nat_last[0] ?? null ) ?? $last_yr;
		$pr_val = self::pos_num( $nat_last[1] ?? null );
		if ( null !== $pr_yr && null !== $pr_val ) {
			$facts[ 'permanent_residents_' . $pr_yr ] = $pr_val;
		}

		$prev_yr = self::pos_int( $nat_prev[0] ?? null );
		$chg     = self::num( $p['national_change_pct'] ?? null );
		if ( null !== $chg && 0.0 !== (float) $chg ) {
			$chg_key           = null !== $prev_yr ? 'permanent_residents_change_pct_vs_' . $prev_yr : 'permanent_residents_change_pct';
			$facts[ $chg_key ] = $chg;
		}

		$first_yr = ( $nat && is_array( $nat[0] ?? null ) ) ? self::pos_int( $nat[0][0] ?? null ) : null;
		$peak_yr  = self::pos_int( $nat_peak[0] ?? null );
		$peak_val = self::pos_num( $nat_peak[1] ?? null );
		if ( null !== $peak_yr && null !== $peak_val ) {
			$peak_key           = null !== $first_yr ? 'peak_permanent_residents_since_' . $first_yr : 'peak_permanent_residents';
			$facts[ $peak_key ] = $peak_yr . ': ' . self::fmt_num( $peak_val ) . ' people';
		}

		$ytd_yr  = self::pos_int( $ytd['year'] ?? null );
		$ytd_mo  = self::pos_int( $ytd['months'] ?? null );
		$ytd_val = self::pos_num( $ytd['value'] ?? null );
		if ( null !== $ytd_yr && null !== $ytd_mo && $ytd_mo <= 12 && null !== $ytd_val ) {
			$span = self::month_span( $ytd_mo );
			$facts[ 'ytd_permanent_residents_' . $span . '_' . $ytd_yr ] = $ytd_val;
			$ytd_chg = self::num( $ytd['change_pct'] ?? null );
			if ( null !== $ytd_chg && 0.0 !== (float) $ytd_chg ) {
				$facts[ 'ytd_change_pct_vs_' . ( $ytd_yr - 1 ) ] = $ytd_chg;
			}
		}

		$study     = self::arr( self::arr( $tmp['flows'] ?? null )['study'] ?? null );
		$study_yr  = self::pos_int( $study['year'] ?? null );
		$study_val = self::pos_num( $study['value'] ?? null );
		if ( null !== $study_yr && null !== $study_val ) {
			$facts[ 'study_permits_' . $study_yr ] = $study_val;
		}

		$ref_last = self::arr( $ref['last'] ?? null );
		$ref_yr   = self::pos_int( $ref_last[0] ?? null );
		$ref_num  = self::pos_num( $ref_last[2] ?? null );
		$ref_pend = self::pos_num( $ref_last[8] ?? null );
		if ( null !== $ref_yr && null !== $ref_num ) {
			$facts[ 'refugee_claims_referred_' . $ref_yr ] = $ref_num;
		}
		if ( null !== $ref_yr && null !== $ref_pend ) {
			$facts[ 'refugee_claims_pending_end_' . $ref_yr ] = $ref_pend;
		}

		$cat_yr   = self::pos_int( $cat['last'] ?? null );
		$cat_rows = self::arr( $cat['main_last'] ?? null );
		if ( null !== $cat_yr && $cat_rows ) {
			$items = [];
			foreach ( array_slice( $cat_rows, 0, 4 ) as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$label = self::str( $r[0] ?? null );
				$val   = self::pos_num( $r[1] ?? null );
				$share = self::num( $r[2] ?? null );
				if ( '' === $label || null === $val ) {
					continue;
				}
				$items[] = $label . ': ' . self::fmt_num( $val )
					. ( null !== $share ? ' (' . self::fmt_num( $share ) . '%)' : '' );
			}
			if ( $items ) {
				$facts[ 'categories_' . $cat_yr ] = implode( '; ', $items );
			}
		}

		if ( $top ) {
			$items = [];
			foreach ( array_slice( $top, 0, 5 ) as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$cname = self::str( $r[1] ?? null );
				$val   = self::pos_num( $r[2] ?? null );
				$share = self::num( $r[3] ?? null );
				if ( '' === $cname || null === $val ) {
					continue;
				}
				$items[] = $cname . ': ' . self::fmt_num( $val )
					. ( null !== $share ? ' (' . self::fmt_num( $share ) . '%)' : '' );
			}
			if ( $items ) {
				$top_key           = null !== $last_yr ? 'top_source_countries_' . $last_yr : 'top_source_countries';
				$facts[ $top_key ] = implode( '; ', $items );
			}
		}

		return self::finalize(
			'Immigration to Canada overview',
			'Statistics Canada (table 17-10-0040), IRCC, Immigration and Refugee Board',
			$facts
		);
	}

	private static function imm_pr_countries( array $p ): array {
		$facts = [];

		$years     = self::arr( $p['years'] ?? null );
		$countries = self::arr( $p['countries'] ?? null );
		$totals    = self::arr( $p['totals'] ?? null );
		$decades   = self::arr( $p['decades'] ?? null );

		$year_ints = [];
		foreach ( $years as $y ) {
			$yi = self::pos_int( $y );
			if ( null !== $yi ) {
				$year_ints[] = $yi;
			}
		}

		$last_yr  = self::pos_int( $p['last_full_year'] ?? null ) ?? ( $year_ints ? end( $year_ints ) : null );
		$first_yr = $year_ints ? $year_ints[0] : null;
		if ( null !== $first_yr && null !== $last_yr ) {
			$facts['years_covered'] = $first_yr . ' to ' . $last_yr;
		}

		$country_count = 0;
		foreach ( $countries as $r ) {
			if ( is_array( $r ) && '' !== self::str( $r[1] ?? null ) ) {
				++$country_count;
			}
		}
		if ( $country_count > 0 ) {
			$facts['countries_tracked'] = $country_count;
		}

		$basis_map = [
			'citizenship'              => 'country of citizenship',
			'birth'                    => 'country of birth',
			'last_permanent_residence' => 'country of last permanent residence',
		];

		if ( null !== $last_yr ) {
			foreach ( $totals as $t ) {
				if ( ! is_array( $t ) || self::pos_int( $t[0] ?? null ) !== $last_yr ) {
					continue;
				}
				$src_tot = self::pos_num( $t[1] ?? null );
				if ( null !== $src_tot ) {
					$facts[ 'permanent_residents_' . $last_yr ] = $src_tot;
				}
				$sc_tot = self::pos_num( $t[5] ?? null );
				if ( null !== $sc_tot ) {
					$facts[ 'statcan_permanent_residents_' . $last_yr ] = $sc_tot;
				}
				$basis = self::str( $t[4] ?? null );
				if ( '' !== $basis ) {
					$facts[ 'basis_' . $last_yr ] = $basis_map[ $basis ] ?? $basis;
				}
				break;
			}

			$idx = null;
			foreach ( $years as $i => $y ) {
				if ( self::pos_int( $y ) === $last_yr ) {
					$idx = $i;
					break;
				}
			}
			if ( null !== $idx && $countries ) {
				$ranked = [];
				foreach ( $countries as $r ) {
					if ( ! is_array( $r ) ) {
						continue;
					}
					$cname = self::str( $r[1] ?? null );
					$vals  = self::arr( $r[3] ?? null );
					$v     = self::pos_num( $vals[ $idx ] ?? null );
					if ( '' !== $cname && null !== $v ) {
						$ranked[] = [ $cname, $v ];
					}
				}
				if ( $ranked ) {
					usort( $ranked, static fn( array $a, array $b ): int => $b[1] <=> $a[1] );
					$facts[ 'top_countries_' . $last_yr ] = self::format_ranked_pairs( array_slice( $ranked, 0, 5 ) );
				}
			}
		}

		if ( $decades ) {
			$last_dec = end( $decades );
			if ( is_array( $last_dec ) ) {
				$str = self::format_decade_summary( $last_dec );
				if ( '' !== $str ) {
					$facts['latest_decade_leaders'] = $str;
				}
			}
			if ( count( $decades ) > 1 && is_array( $decades[0] ?? null ) ) {
				$str = self::format_decade_summary( $decades[0] );
				if ( '' !== $str ) {
					$facts['earliest_decade_leaders'] = $str;
				}
			}
		}

		return self::finalize(
			'Permanent residents of Canada by country',
			'IRCC open data (from 2015), IRCC 1980 to 2015 table, Immigration Statistics MP22-1 (1964 to 1979), Statistics Canada',
			$facts
		);
	}

	private static function imm_temporary( array $p ): array {
		$facts = [];

		$top_flows   = self::arr( $p['top_flows'] ?? null );
		$top_holders = self::arr( $p['top_holders'] ?? null );
		$annual      = self::arr( $p['annual'] ?? null );
		$holders     = self::arr( $p['holders'] ?? null );
		$ytd         = self::arr( $p['ytd'] ?? null );

		$latest_month = self::str( $p['latest_month'] ?? null );
		if ( strlen( $latest_month ) >= 7 ) {
			$facts['latest_month'] = substr( $latest_month, 0, 7 );
		}

		$flow_keys = [
			'study' => 'study_permits',
			'tfwp'  => 'tfwp_work_permits',
			'imp'   => 'imp_work_permits',
			'hc'    => 'humanitarian_work_permits',
		];

		foreach ( $flow_keys as $pk => $prefix ) {
			$f   = self::arr( $top_flows[ $pk ] ?? null );
			$yr  = self::pos_int( $f['year'] ?? null );
			$val = self::pos_num( $f['total'] ?? null );
			if ( null === $yr || null === $val ) {
				$ann_rows = self::arr( $annual[ $pk ] ?? null );
				$last_ann = $ann_rows ? end( $ann_rows ) : [];
				if ( is_array( $last_ann ) ) {
					$yr  = self::pos_int( $last_ann[0] ?? null );
					$val = self::pos_num( $last_ann[1] ?? null );
				}
			}
			if ( null !== $yr && null !== $val ) {
				$facts[ $prefix . '_' . $yr ] = $val;
			}
		}

		$study_ytd = self::arr( $ytd['study'] ?? null );
		$sytd_yr   = self::pos_int( $study_ytd['year'] ?? null );
		$sytd_chg  = self::num( $study_ytd['change_pct'] ?? null );
		if ( null !== $sytd_yr && null !== $sytd_chg && 0.0 !== (float) $sytd_chg ) {
			$facts[ 'study_permits_ytd_change_pct_' . $sytd_yr ] = $sytd_chg;
		}

		$holder_keys = [
			'study' => 'study_permit_holders_dec_31',
			'tfwp'  => 'tfwp_holders_dec_31',
			'imp'   => 'imp_holders_dec_31',
		];

		foreach ( $holder_keys as $pk => $prefix ) {
			$th  = self::arr( $top_holders[ $pk ] ?? null );
			$yr  = self::pos_int( $th['year'] ?? null );
			$val = self::pos_num( $th['total'] ?? null );
			if ( null === $yr || null === $val ) {
				$h_rows = self::arr( $holders[ $pk ] ?? null );
				$last_h = $h_rows ? end( $h_rows ) : [];
				if ( is_array( $last_h ) ) {
					$yr  = self::pos_int( $last_h[0] ?? null );
					$val = 'study' === $pk
						? ( self::pos_num( $last_h[1] ?? null ) ?? self::pos_num( $last_h[2] ?? null ) )
						: self::pos_num( $last_h[2] ?? null );
				}
			}
			if ( null !== $yr && null !== $val ) {
				$facts[ $prefix . '_' . $yr ] = $val;
			}
		}

		$study_flow = self::arr( $top_flows['study'] ?? null );
		$study_rows = self::arr( $study_flow['rows'] ?? null );
		$study_yr   = self::pos_int( $study_flow['year'] ?? null ) ?? self::pos_int( $p['last_full_year'] ?? null );
		if ( $study_rows ) {
			$items = [];
			foreach ( array_slice( $study_rows, 0, 3 ) as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$cname = self::str( $r[1] ?? null );
				$val   = self::pos_num( $r[2] ?? null );
				$share = self::num( $r[3] ?? null );
				if ( '' === $cname || null === $val ) {
					continue;
				}
				$items[] = $cname . ': ' . self::fmt_num( $val )
					. ( null !== $share ? ' (' . self::fmt_num( $share ) . '%)' : '' );
			}
			if ( $items ) {
				$key           = null !== $study_yr ? 'top_study_countries_' . $study_yr : 'top_study_countries';
				$facts[ $key ] = implode( '; ', $items );
			}
		}

		return self::finalize(
			'Students and temporary workers in Canada',
			'IRCC monthly open data',
			$facts
		);
	}

	private static function imm_refugee_claims( array $p ): array {
		$facts = [];

		$nat     = self::arr( $p['national'] ?? null );
		$years   = self::year_pair( $p['years'] ?? null );
		$periods = self::arr( $p['periods'] ?? null );
		$tables  = self::arr( $p['tables'] ?? null );

		$full = [];
		foreach ( $nat as $row ) {
			if ( is_array( $row ) && ! empty( $row[11] ) ) {
				$full[] = $row;
			}
		}
		$last_full = $full ? end( $full ) : [];
		$last_row  = $nat ? end( $nat ) : [];
		$cur       = ( is_array( $last_row ) && empty( $last_row[11] ) ) ? $last_row : [];

		if ( null !== $years ) {
			$facts['years_covered'] = $years[0] . ' to ' . $years[1];
		} elseif ( $nat ) {
			$y0 = is_array( $nat[0] ?? null ) ? self::pos_int( $nat[0][0] ?? null ) : null;
			$y1 = is_array( $last_row ) ? self::pos_int( $last_row[0] ?? null ) : null;
			if ( null !== $y0 && null !== $y1 ) {
				$facts['years_covered'] = $y0 . ' to ' . $y1;
			}
		}

		$yr = self::pos_int( $last_full[0] ?? null );
		if ( null !== $yr ) {
			$ref = self::pos_num( $last_full[2] ?? null );
			if ( null !== $ref ) {
				$facts[ 'claims_referred_' . $yr ] = $ref;
			}
			$fin = self::pos_num( $last_full[7] ?? null );
			if ( null !== $fin ) {
				$facts[ 'claims_finalized_' . $yr ] = $fin;
			}
			$acc = self::pos_num( $last_full[3] ?? null );
			if ( null !== $acc ) {
				$facts[ 'claims_accepted_' . $yr ] = $acc;
			}
			$rej = self::pos_num( $last_full[4] ?? null );
			if ( null !== $rej ) {
				$facts[ 'claims_rejected_' . $yr ] = $rej;
			}
			$rate = self::pos_num( $last_full[9] ?? null );
			if ( null !== $rate ) {
				$facts[ 'acceptance_rate_merits_pct_' . $yr ] = $rate;
			}
		}

		$pend_row = $cur ?: $last_full;
		$pend_val = self::pos_num( $pend_row[8] ?? null );
		if ( null !== $pend_val ) {
			$facts['claims_pending'] = $pend_val;
			$as_of                   = $cur
				? self::str( $cur[1] ?? null )
				: ( null !== $yr ? (string) $yr : '' );
			if ( '' !== $as_of ) {
				$facts['claims_pending_as_of'] = $as_of;
			}
		}

		$cur_ref = self::pos_num( $cur[2] ?? null );
		$cur_lab = self::str( $cur[1] ?? null );
		if ( null !== $cur_ref && '' !== $cur_lab ) {
			$facts['claims_referred_ytd'] = self::fmt_num( $cur_ref ) . ' (' . $cur_lab . ')';
		}

		$def_key = '';
		foreach ( $periods as $per ) {
			if ( is_array( $per ) && empty( $per['partial'] ) && '' !== self::str( $per['key'] ?? null ) ) {
				$def_key = self::str( $per['key'] );
				break;
			}
		}
		if ( '' === $def_key && $tables ) {
			$first_k = array_key_first( $tables );
			$def_key = is_string( $first_k ) || is_int( $first_k ) ? (string) $first_k : '';
		}

		if ( '' !== $def_key && isset( $tables[ $def_key ] ) && is_array( $tables[ $def_key ] ) ) {
			$pairs = [];
			foreach ( $tables[ $def_key ] as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$cname = self::str( $r[1] ?? null );
				$val   = self::pos_num( $r[2] ?? null );
				if ( '' !== $cname && null !== $val ) {
					$pairs[] = [ $cname, $val ];
				}
			}
			if ( $pairs ) {
				usort( $pairs, static fn( array $a, array $b ): int => $b[1] <=> $a[1] );
				$safe_k = preg_replace( '/[^a-z0-9_]/', '_', strtolower( $def_key ) );
				$safe_k = trim( (string) preg_replace( '/_+/', '_', (string) $safe_k ), '_' );
				$facts[ 'top_countries_referred_' . ( '' !== $safe_k ? $safe_k : 'latest' ) ] = self::format_ranked_pairs( array_slice( $pairs, 0, 5 ) );
			}
		}

		return self::finalize(
			'Refugee protection claims at the Immigration and Refugee Board',
			'Immigration and Refugee Board of Canada (Refugee Protection Division)',
			$facts
		);
	}

	private static function imm_express_entry( array $p ): array {
		$facts = [];

		$lat    = self::arr( $p['latest'] ?? null );
		$draws  = self::arr( $p['draws'] ?? null );
		$by_yr  = self::arr( $p['by_year'] ?? null );
		$pool   = self::arr( $p['pool'] ?? null );
		$first  = self::str( $p['first_date'] ?? null );
		$first4 = strlen( $first ) >= 4 ? self::pos_int( substr( $first, 0, 4 ) ) : null;

		$lat_date = self::str( $lat[1] ?? null );
		if ( '' !== $lat_date ) {
			$facts['latest_round_date'] = $lat_date;
		}
		$lat_name = self::str( $lat[2] ?? null );
		if ( '' === $lat_name ) {
			$lat_name = self::str( $lat[3] ?? null );
		}
		if ( '' !== $lat_name ) {
			$facts['latest_round_type'] = $lat_name;
		}
		$lat_inv = self::pos_num( $lat[4] ?? null );
		if ( null !== $lat_inv ) {
			$facts['latest_round_invitations'] = $lat_inv;
		}
		$lat_crs = self::pos_num( $lat[5] ?? null );
		if ( null !== $lat_crs ) {
			$facts['latest_round_crs_cutoff'] = $lat_crs;
		}

		$last_yr_row = $by_yr ? end( $by_yr ) : [];
		if ( is_array( $last_yr_row ) ) {
			$ly     = self::pos_int( $last_yr_row[0] ?? null );
			$ly_rnd = self::pos_int( $last_yr_row[1] ?? null );
			$ly_inv = self::pos_num( $last_yr_row[2] ?? null );
			if ( null !== $ly && null !== $ly_inv ) {
				$facts[ 'invitations_' . $ly ] = $ly_inv;
			}
			if ( null !== $ly && null !== $ly_rnd ) {
				$facts[ 'rounds_' . $ly ] = $ly_rnd;
			}
		}

		$since_suffix = null !== $first4 ? '_since_' . $first4 : '';
		$total_inv    = self::pos_num( $p['total_invitations'] ?? null );
		if ( null !== $total_inv ) {
			$facts[ 'total_invitations' . $since_suffix ] = $total_inv;
		}
		$draw_count = count( array_filter( $draws, 'is_array' ) );
		if ( $draw_count > 0 ) {
			$facts[ 'total_rounds' . $since_suffix ] = $draw_count;
		}

		$pool_total = self::pos_num( $pool['total'] ?? null );
		if ( null !== $pool_total ) {
			$facts['pool_candidates'] = $pool_total;
			$pool_as_of               = self::str( $pool['as_of'] ?? null );
			if ( '' !== $pool_as_of ) {
				$facts['pool_as_of'] = $pool_as_of;
			}
		}

		return self::finalize(
			'Express Entry rounds of invitations',
			'IRCC Express Entry rounds of invitations',
			$facts
		);
	}

	private static function imm_law_parliament( array $p ): array {
		$facts = [];

		$bills = self::arr( $p['bills'] ?? null );
		$divs  = self::arr( $p['divisions'] ?? null );
		$laws  = self::arr( $p['laws'] ?? null );
		$cov   = self::arr( $p['coverage'] ?? null );

		$bill_count = 0;
		$gov_count  = 0;
		$passed     = 0;
		$latest_b   = '';
		foreach ( $bills as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			++$bill_count;
			if ( ! empty( $b['government'] ) ) {
				++$gov_count;
			}
			if ( '' !== self::str( $b['royal_assent'] ?? null ) ) {
				++$passed;
			}
			if ( '' === $latest_b ) {
				$num   = self::str( $b['number'] ?? null );
				$sess  = self::str( $b['session'] ?? null );
				$title = self::str( $b['title'] ?? null );
				if ( '' !== $num && '' !== $title ) {
					$latest_b = $num . ( '' !== $sess ? ' (' . $sess . ')' : '' ) . ': ' . $title;
				}
			}
		}

		$bills_from = self::str( $cov['bills_from'] ?? null );
		$bills_yr   = strlen( $bills_from ) >= 4 ? self::pos_int( substr( $bills_from, 0, 4 ) ) : null;
		$b_suffix   = null !== $bills_yr ? '_since_' . $bills_yr : '';

		if ( $bill_count > 0 ) {
			$facts[ 'bills_count' . $b_suffix ] = $bill_count;
		}
		if ( $gov_count > 0 ) {
			$facts['government_bills_count'] = $gov_count;
		}
		if ( $passed > 0 ) {
			$facts['bills_with_royal_assent'] = $passed;
		}

		$div_count = count( array_filter( $divs, 'is_array' ) );
		if ( $div_count > 0 ) {
			$facts['recorded_house_votes'] = $div_count;
		}

		$divs_from = self::str( $cov['divisions_from'] ?? null );
		$divs_to   = self::str( $cov['divisions_to'] ?? null );
		if ( '' !== $divs_from && '' !== $divs_to ) {
			$facts['votes_coverage'] = $divs_from . ' to ' . $divs_to;
		} elseif ( '' !== $divs_from ) {
			$facts['votes_from'] = $divs_from;
		}

		$law_count = 0;
		$acts      = [];
		foreach ( $laws as $w ) {
			if ( ! is_array( $w ) ) {
				continue;
			}
			++$law_count;
			$wtitle = self::str( $w['title'] ?? null );
			if ( '' !== $wtitle && 'act' === ( $w['kind'] ?? '' ) && count( $acts ) < 3 ) {
				$acts[] = $wtitle;
			}
		}
		if ( $law_count > 0 ) {
			$facts['acts_and_regulations_tracked'] = $law_count;
		}

		$laws_to = self::str( $cov['laws_current_to'] ?? null );
		if ( '' !== $laws_to ) {
			$facts['laws_current_to'] = $laws_to;
		}
		if ( '' !== $latest_b ) {
			$facts['latest_bill'] = $latest_b;
		}
		if ( $acts ) {
			$facts['acts_tracked'] = implode( '; ', $acts );
		}

		return self::finalize(
			'Immigration law and Parliament',
			'LEGISinfo, House of Commons recorded divisions, Justice Laws Canada',
			$facts
		);
	}

	private static function imm_jobs( array $p ): array {
		$facts = [];

		$src    = self::arr( $p['source'] ?? null );
		$win    = self::arr( $p['windows'] ?? null );
		$table  = self::str( $src['table'] ?? null );
		$table  = '' !== $table ? $table : '14-10-0471-01';
		$pub    = self::str( $src['publisher'] ?? null );
		$pub    = '' !== $pub ? $pub : 'Statistics Canada';
		$first  = self::str( $src['first'] ?? null );
		$latest = self::str( $src['latest'] ?? null );

		if ( '' !== $first && '' !== $latest ) {
			$facts['series_months'] = $first . ' to ' . $latest;
		} elseif ( '' !== $latest ) {
			$facts['latest_month'] = $latest;
		}

		$wkey = isset( $win['3y'] ) && is_array( $win['3y'] )
			? '3y'
			: (string) array_key_first( $win );
		$cw   = '' !== $wkey ? self::arr( $win[ $wkey ] ?? null ) : [];

		$from = self::str( $cw['from'] ?? null );
		$to   = self::str( $cw['to'] ?? null );
		if ( '' !== $from && '' !== $to ) {
			$facts['comparison_period'] = $from . ' to ' . $to;
		}

		$groups = self::arr( $cw['groups'] ?? null );
		$age    = '15 years and over';

		$born  = self::arr( self::arr( $groups['born'] ?? null )[ $age ] ?? null );
		$land  = self::arr( self::arr( $groups['landed'] ?? null )[ $age ] ?? null );
		$rem   = self::arr( self::arr( $groups['remainder'] ?? null )[ $age ] ?? null );
		$total = self::arr( self::arr( $groups['total'] ?? null )[ $age ] ?? null );

		$pairs = [
			'born_in_canada_employment_change_thousands'    => $born['employment_change'] ?? null,
			'born_in_canada_employment_rate_latest_pct'     => $born['rate_to'] ?? null,
			'landed_immigrants_employment_change_thousands' => $land['employment_change'] ?? null,
			'landed_immigrants_employment_rate_latest_pct'  => $land['rate_to'] ?? null,
			'other_residents_employment_change_thousands'   => $rem['employment_change'] ?? null,
			'total_employment_change_thousands'             => $total['employment_change'] ?? null,
			'total_employment_latest_thousands'             => $total['employment_to'] ?? null,
			'total_employment_rate_latest_pct'              => $total['rate_to'] ?? null,
		];

		$has_metric = false;
		foreach ( $pairs as $k => $raw ) {
			$v = self::num( $raw );
			if ( null !== $v && 0.0 !== (float) $v ) {
				$facts[ $k ] = $v;
				$has_metric  = true;
			}
		}

		if ( ! $has_metric ) {
			return [];
		}

		return self::finalize(
			'Jobs by immigrant status in Canada',
			$pub . ', Labour Force Survey, table ' . $table,
			$facts
		);
	}

	private static function imm_asylum( array $p ): array {
		$facts = [];

		$cl   = self::arr( $p['claims'] ?? null );
		$rcmp = self::arr( $p['rcmp'] ?? null );
		$vol  = self::arr( $p['irb_monthly'] ?? null );
		$rem  = self::arr( $p['removals'] ?? null );

		$latest = self::str( $cl['latest'] ?? null );
		if ( strlen( $latest ) >= 7 ) {
			$facts['claims_latest_month'] = substr( $latest, 0, 7 );
		}

		$ly  = strlen( $latest ) >= 7 ? self::pos_int( substr( $latest, 0, 4 ) ) : null;
		$lmo = strlen( $latest ) >= 7 ? self::pos_int( substr( $latest, 5, 2 ) ) : null;

		$years    = self::arr( $cl['years'] ?? null );
		$full_yr  = null;
		$full_tot = null;
		$part_yr  = null;
		$part_mo  = null;
		$part_tot = null;
		foreach ( $years as $y ) {
			if ( ! is_array( $y ) ) {
				continue;
			}
			$yy = self::pos_int( $y['year'] ?? null );
			$ym = self::pos_int( $y['months'] ?? null );
			$yt = self::pos_num( $y['total'] ?? null );
			if ( null === $yy || null === $ym || null === $yt ) {
				continue;
			}
			if ( 12 === $ym ) {
				$full_yr  = $yy;
				$full_tot = $yt;
			} elseif ( $ym < 12 ) {
				$part_yr  = $yy;
				$part_mo  = $ym;
				$part_tot = $yt;
			}
		}

		if ( null !== $full_yr && null !== $full_tot ) {
			$facts[ 'asylum_claimants_' . $full_yr ] = $full_tot;
		}

		$cl_months  = self::arr( $cl['months'] ?? null );
		$cl_monthly = self::arr( $cl['monthly'] ?? null );

		if ( null !== $ly && null !== $lmo && $lmo <= 12 && $cl_months && $cl_monthly ) {
			$span = self::month_span( $lmo );
			$c1   = self::sum_monthly( $cl_months, $cl_monthly, $ly, $lmo );
			$c0   = self::sum_monthly( $cl_months, $cl_monthly, $ly - 1, $lmo );
			if ( $c1 > 0 ) {
				$facts[ 'asylum_claimants_' . $span . '_' . $ly ] = $c1;
			}
			if ( $c0 > 0 ) {
				$facts[ 'asylum_claimants_' . $span . '_' . ( $ly - 1 ) ] = $c0;
			}
		} elseif ( null !== $part_yr && null !== $part_mo && $part_mo <= 12 && null !== $part_tot ) {
			$facts[ 'asylum_claimants_' . self::month_span( $part_mo ) . '_' . $part_yr ] = $part_tot;
		}

		$rm_months = self::arr( $rcmp['months'] ?? null );
		$rm_total  = self::arr( $rcmp['total'] ?? null );
		if ( $rm_months && $rm_total ) {
			$rm_last = self::str( end( $rm_months ) );
			$ry      = $ly ?? ( strlen( $rm_last ) >= 7 ? self::pos_int( substr( $rm_last, 0, 4 ) ) : null );
			$rmo     = $lmo ?? ( strlen( $rm_last ) >= 7 ? self::pos_int( substr( $rm_last, 5, 2 ) ) : null );
			if ( null !== $ry && null !== $rmo && $rmo <= 12 ) {
				$tot_series = [];
				foreach ( $rm_months as $i => $_m ) {
					$row          = is_array( $rm_total[ $i ] ?? null ) ? $rm_total[ $i ] : [];
					$tot_series[] = self::pos_int( $row[0] ?? null ) ?? 0;
				}
				$span = self::month_span( $rmo );
				$r1   = self::sum_monthly( $rm_months, [ $tot_series ], $ry, $rmo );
				$r0   = self::sum_monthly( $rm_months, [ $tot_series ], $ry - 1, $rmo );
				if ( $r1 > 0 ) {
					$facts[ 'rcmp_interceptions_' . $span . '_' . $ry ] = $r1;
				}
				if ( $r0 > 0 ) {
					$facts[ 'rcmp_interceptions_' . $span . '_' . ( $ry - 1 ) ] = $r0;
				}
			}
		}

		$vol_months  = self::arr( $vol['months'] ?? null );
		$vol_pending = self::arr( $vol['rpd_pending'] ?? null );
		if ( $vol_months && $vol_pending ) {
			for ( $i = count( $vol_months ) - 1; $i >= 0; --$i ) {
				$pv = self::pos_num( $vol_pending[ $i ] ?? null );
				$pm = self::str( $vol_months[ $i ] ?? null );
				if ( null !== $pv ) {
					$facts['irb_claims_pending'] = $pv;
					if ( '' !== $pm ) {
						$facts['irb_claims_pending_as_of'] = substr( $pm, 0, 7 );
					}
					break;
				}
			}
		}

		$rem_years = self::arr( $rem['years'] ?? null );
		$rem_types = self::arr( $rem['types'] ?? null );
		$cur_ry    = self::pos_int( $rem['current_year'] ?? null );
		$cur_rmo   = self::pos_int( $rem['current_months'] ?? null );
		if ( $rem_years ) {
			$ry_row = end( $rem_years );
			if ( is_array( $ry_row ) ) {
				$ry_yr   = self::pos_int( $ry_row[0] ?? null );
				$ry_vals = self::arr( $ry_row[1] ?? null );
				$ry_tot  = self::pos_num( $ry_row[2] ?? null );
				if ( null !== $ry_yr ) {
					$suffix = ( $ry_yr === $cur_ry && null !== $cur_rmo && $cur_rmo < 12 )
						? '_' . self::month_span( $cur_rmo ) . '_' . $ry_yr
						: '_' . $ry_yr;
					$ti = array_search( 'Non compliance (s. 41), refugee claimants', $rem_types, true );
					if ( false !== $ti ) {
						$asylum_rem = self::pos_num( $ry_vals[ $ti ] ?? null );
						if ( null !== $asylum_rem ) {
							$facts[ 'cbsa_removals_asylum_claimants' . $suffix ] = $asylum_rem;
						}
					}
					if ( null !== $ry_tot ) {
						$facts[ 'cbsa_removals_total' . $suffix ] = $ry_tot;
					}
				}
			}
		} elseif ( null !== $cur_ry ) {
			$cur_tot = self::pos_num( $rem['current_total'] ?? null );
			if ( null !== $cur_tot ) {
				$suffix = ( null !== $cur_rmo && $cur_rmo < 12 )
					? '_' . self::month_span( $cur_rmo ) . '_' . $cur_ry
					: '_' . $cur_ry;
				$facts[ 'cbsa_removals_total' . $suffix ] = $cur_tot;
			}
		}

		return self::finalize(
			'Asylum seekers in Canada',
			'IRCC, RCMP via IRCC, Immigration and Refugee Board, CBSA, Public Accounts of Canada, GC InfoBase',
			$facts
		);
	}

	/* ---------- helpers ---------- */

	/**
	 * Drop null, empty and zero-only values, enforce the fact cap, and prepend page/source.
	 *
	 * @param string $page   Plain-language page label.
	 * @param string $source Publisher(s).
	 * @param array  $facts  Candidate data facts.
	 * @param array  $meta   Optional metadata kept only when at least one data fact survives.
	 * @return array<string, int|float|string|bool>
	 */
	private static function finalize( string $page, string $source, array $facts, array $meta = [] ): array {
		$clean = [];
		foreach ( $facts as $k => $v ) {
			if ( ! is_string( $k ) || '' === $k ) {
				continue;
			}
			if ( null === $v || '' === $v || [] === $v ) {
				continue;
			}
			if ( is_string( $v ) ) {
				$v = trim( $v );
				if ( '' === $v ) {
					continue;
				}
			} elseif ( is_int( $v ) && 0 === $v ) {
				continue;
			} elseif ( is_float( $v ) && ( 0.0 === $v || is_nan( $v ) || is_infinite( $v ) ) ) {
				continue;
			}
			$clean[ $k ] = $v;
		}

		if ( [] === $clean ) {
			return [];
		}

		if ( count( $clean ) > self::MAX_FACTS ) {
			$clean = array_slice( $clean, 0, self::MAX_FACTS, true );
		}

		return array_merge(
			[
				'page'   => $page,
				'source' => $source,
			],
			$meta,
			$clean
		);
	}

	private static function arr( mixed $v ): array {
		return is_array( $v ) ? $v : [];
	}

	private static function str( mixed $v ): string {
		return is_string( $v ) ? trim( $v ) : '';
	}

	private static function num( mixed $v ): int|float|null {
		if ( is_int( $v ) ) {
			return $v;
		}
		if ( is_float( $v ) ) {
			return ( is_nan( $v ) || is_infinite( $v ) ) ? null : $v;
		}
		if ( is_string( $v ) && is_numeric( $v ) ) {
			return str_contains( $v, '.' ) ? (float) $v : (int) $v;
		}
		return null;
	}

	private static function pos_num( mixed $v ): int|float|null {
		$n = self::num( $v );
		return ( null !== $n && $n > 0 ) ? $n : null;
	}

	private static function pos_int( mixed $v ): ?int {
		$n = self::num( $v );
		if ( null === $n ) {
			return null;
		}
		$i = (int) $n;
		return $i > 0 ? $i : null;
	}

	/**
	 * Extract a [start_year, end_year] pair of positive integers.
	 *
	 * @return array{0:int, 1:int}|null
	 */
	private static function year_pair( mixed $v ): ?array {
		if ( ! is_array( $v ) ) {
			return null;
		}
		$y0 = self::pos_int( $v[0] ?? null );
		$y1 = self::pos_int( $v[1] ?? null );
		return ( null !== $y0 && null !== $y1 ) ? [ $y0, $y1 ] : null;
	}

	private static function month_span( int $months ): string {
		$m = self::MONTHS_SHORT[ $months ] ?? '';
		if ( '' === $m ) {
			return $months . 'm';
		}
		return 1 === $months ? 'jan' : 'jan_to_' . $m;
	}

	private static function fmt_num( int|float $v ): string {
		if ( is_int( $v ) ) {
			return number_format( $v );
		}
		if ( floor( $v ) === $v ) {
			return number_format( (int) $v );
		}
		return (string) $v;
	}

	/**
	 * Format a list of [name, value] pairs as "Name: 1,234; Name2: 567".
	 *
	 * @param array<int, array{0:string, 1:int|float}> $pairs
	 */
	private static function format_ranked_pairs( array $pairs ): string {
		$out = [];
		foreach ( $pairs as $pair ) {
			$out[] = $pair[0] . ': ' . self::fmt_num( $pair[1] );
		}
		return implode( '; ', $out );
	}

	/**
	 * Format one decade block from the pr_countries payload.
	 */
	private static function format_decade_summary( array $decade ): string {
		$label = self::str( $decade['label'] ?? null );
		$top   = self::arr( $decade['top'] ?? null );
		if ( '' === $label || [] === $top ) {
			return '';
		}
		$items = [];
		foreach ( array_slice( $top, 0, 3 ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$cname = self::str( $c[1] ?? null );
			$val   = self::pos_num( $c[2] ?? null );
			$share = self::num( $c[3] ?? null );
			if ( '' === $cname || null === $val ) {
				continue;
			}
			$items[] = $cname . ' ' . self::fmt_num( $val )
				. ( null !== $share ? ' (' . self::fmt_num( $share ) . '%)' : '' );
		}
		if ( [] === $items ) {
			return '';
		}
		$from  = self::pos_int( $decade['from'] ?? null );
		$to    = self::pos_int( $decade['to'] ?? null );
		$range = ( null !== $from && null !== $to ) ? ' (' . $from . ' to ' . $to . ')' : '';
		return $label . $range . ': ' . implode( ', ', $items );
	}

	/**
	 * Sum one or more monthly series for a calendar year up to a given month.
	 */
	private static function sum_monthly( array $months, array $series, int $year, int $upto ): int {
		$total = 0;
		foreach ( $months as $i => $m ) {
			if ( ! is_string( $m ) || strlen( $m ) < 7 ) {
				continue;
			}
			if ( (int) substr( $m, 0, 4 ) === $year && (int) substr( $m, 5, 2 ) <= $upto ) {
				foreach ( $series as $s ) {
					if ( is_array( $s ) && is_numeric( $s[ $i ] ?? null ) ) {
						$total += (int) $s[ $i ];
					}
				}
			}
		}
		return $total;
	}
}
