<?php
/**
 * Plain-English search (free, no AI model): reaches every table, read-only.
 *
 * How it reads a question:
 *   1. Bill numbers ("C-69") -> LEGISinfo bills and their recorded votes. Postal codes ("P7B 5E1") -> riding and MP.
 *      Years narrow date-bearing results.
 *   2. Topic words ("lobbying", "votes", "travel", "immigrants", "refugees", "aid", ...) -> the tables they mean
 *      (TOPICS below). They order the results and allow scanning big tables that have no index on the column.
 *   3. The remaining words -> grantconts.nlp_dictionary (every distinct name, title, organisation, supplier, place,
 *      party, institution and subject value in every table; built weekly by database/ai/build_nlp_dictionary.py),
 *      exact, prefix and whole-word matches, in one indexed query. Each matching (table, column) becomes a section.
 *   4. Hubs: a match that is a country, politician/MP, riding, party or committee is turned into its id and followed
 *      into every table carrying that key (country_id, politician_id, mp_person_id, riding_id, party_id,
 *      committee_id), which is how the number-only tables (immigration figures, votes, expenses, aid flows, claims)
 *      are reached.
 * Each section shows up to 20 rows; asking for one table (table=...) returns up to 100. Hansard: a link to the
 * same words on hansard.govdata.ca. Read-only like AI search: pt_read, START TRANSACTION READ ONLY, time limit.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class NLP_Search {

	private const SECTION_ROWS = 20;
	private const MAX_SECTIONS = 12;
	private const MAX_QUERIES  = 40;
	private const SCAN_ROWS    = 2_000_000;   // tables up to this size may be scanned when a topic word asks for them
	private const TIMEOUT_MS   = 4000;

	/** Everyday words -> the tables they mean (prefix match on table names). */
	private const TOPICS = [
		'lobby'       => [ 'lob_' ],      'lobbied' => [ 'lob_' ], 'lobbying' => [ 'lob_' ], 'lobbyist' => [ 'lob_' ], 'lobbyists' => [ 'lob_' ],
		'vote'        => [ 'parl_division', 'op_bills_membervote', 'op_bills_votequestion', 'op_bills_partyvote' ],
		'votes'       => [ 'parl_division', 'op_bills_membervote', 'op_bills_votequestion', 'op_bills_partyvote' ],
		'voted'       => [ 'parl_division', 'op_bills_membervote' ], 'division' => [ 'parl_division' ],
		'expense'     => [ 'hoc_exp', 'mp_expenditure' ], 'expenses' => [ 'hoc_exp', 'mp_expenditure' ], 'spending' => [ 'hoc_exp', 'mp_expenditure', 'master_table' ],
		'travel'      => [ 'hoc_exp_travel' ], 'trips' => [ 'hoc_exp_travel' ], 'hospitality' => [ 'hoc_exp_hospitality' ],
		'contract'    => [ 'hoc_exp_contracts', 'mp_expenditure' ], 'contracts' => [ 'hoc_exp_contracts', 'mp_expenditure' ], 'supplier' => [ 'hoc_exp_contracts', 'mp_expenditure' ],
		'grant'       => [ 'master_table', 'agreements', 'recipients', 'programs' ], 'grants' => [ 'master_table', 'agreements', 'recipients', 'programs' ],
		'contribution' => [ 'master_table', 'agreements' ], 'funding' => [ 'master_table', 'agreements', 'lob_reg_registration_govtfunding' ],
		'immigrant'   => [ 'imm_' ], 'immigrants' => [ 'imm_' ], 'immigration' => [ 'imm_' ], 'residents' => [ 'imm_fact' ], 'permits' => [ 'imm_fact' ],
		'students'    => [ 'imm_fact' ], 'workers' => [ 'imm_fact' ], 'permit' => [ 'imm_fact' ], 'study' => [ 'imm_fact' ], 'newcomers' => [ 'imm_' ],
		'citizenship' => [ 'imm_bill_tags', 'law_' ], 'invitations' => [ 'imm_ee_draws' ], 'claimants' => [ 'irb_' ], 'claimant' => [ 'irb_' ], 'express' => [ 'imm_ee_draws' ], 'draw' => [ 'imm_ee_draws' ], 'draws' => [ 'imm_ee_draws' ], 'crs' => [ 'imm_ee_draws' ],
		'quarter'     => [ 'hoc_exp_periods' ], 'naics' => [ 'naics' ], 'industry' => [ 'naics' ],
		'refugee'     => [ 'irb_' ], 'refugees' => [ 'irb_' ], 'asylum' => [ 'irb_' ], 'claims' => [ 'irb_' ],
		'aid'         => [ 'aid_', 'cty_oda', 'cty_dac1' ], 'development' => [ 'aid_', 'cty_oda' ], 'oda' => [ 'cty_oda', 'cty_dac1' ],
		'election'    => [ 'op_elections_', 'op_elections_election' ], 'elections' => [ 'op_elections_' ], 'candidate' => [ 'op_elections_candidacy' ], 'candidates' => [ 'op_elections_candidacy' ],
		'committee'   => [ 'op_committees_' ], 'committees' => [ 'op_committees_' ],
		'law'         => [ 'law_', 'cty_law_tags', 'aid_law_tags' ], 'laws' => [ 'law_', 'cty_law_tags', 'aid_law_tags' ], 'act' => [ 'law_' ], 'amendment' => [ 'law_', 'amendments' ],
		'born'        => [ 'parl_person_birth' ], 'birthplace' => [ 'parl_person_birth' ],
		'riding'      => [ 'op_core_riding', 'pcbfr', 'locations' ], 'postal' => [ 'pcbfr' ],
		'said'        => [], 'speech' => [], 'speeches' => [], 'hansard' => [], 'debate' => [],
	];

	/** Tables whose matched rows are entities to follow: [table => [name column(s) => key in other tables, id column]]. */
	private const HUBS = [
		'imm_country'          => [ 'key' => 'country_id', 'id' => 'country_id' ],
		'imm_country_iso'      => [ 'key' => 'country_id', 'id' => 'country_id' ],
		'op_core_politician'   => [ 'key' => 'politician_id', 'id' => 'id' ],
		'op_core_riding'       => [ 'key' => 'riding_id', 'id' => 'id' ],
		'op_core_party'        => [ 'key' => 'party_id', 'id' => 'id' ],
		'op_committees_committee' => [ 'key' => 'committee_id', 'id' => 'id' ],
		'op_bills_bill'        => [ 'key' => 'bill_id', 'id' => 'id' ],
	];

	private const STOP = [ 'the', 'a', 'an', 'of', 'in', 'on', 'for', 'to', 'and', 'or', 'by', 'with', 'from', 'about', 'what', 'which', 'who',
		'how', 'many', 'much', 'show', 'me', 'list', 'find', 'all', 'is', 'are', 'was', 'were', 'did', 'does', 'do', 'give', 'get', 'tell',
		'data', 'please', 'canada', 'canadian', 'federal', 'government', 'mp', 'mps', 'bill', 'bills', 'most', 'top', 'between', 'since',
		'le', 'la', 'les', 'de', 'des', 'du', 'et', 'en', 'au', 'aux' ];

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private int $queries = 0;
	private ?\PDO $pdo   = null;
	private array $catalog = [];
	private array $tables  = [];   // name => catalog entry

	/** -> ['mode'=>'nlp','action'=>'search','sections'=>[...],'explanation'=>...] */
	public function answer( string $question, string $only_table = '' ): array {
		$catalog = AI_Search::instance()->catalog( true ); // grantconts only: NLP queries run on govdata-serving
		if ( ! $catalog ) {
			return [ 'error' => 'unavailable', 'message' => __( 'Search is temporarily unavailable.', 'publictech-core' ) ];
		}
		$this->catalog = $catalog;
		foreach ( $catalog['tables'] as $t ) {
			$this->tables[ strtolower( $t['name'] ) ] = $t;
		}
		$sections = [];
		$found    = [];
		$phrase   = '';
		$topics   = [];
		try {
			$this->pdo = Multi_DB::instance()->connection( Riding_Cache_Warmer::source_alias() )->pdo();
			$this->pdo->exec( 'SET SESSION MAX_EXECUTION_TIME = ' . self::TIMEOUT_MS );
			$this->pdo->exec( 'START TRANSACTION READ ONLY' );

			// 1. Bills, postal codes, years.
			if ( preg_match_all( '/\b(?:bill\s+)?([CS])\s*-\s*(\d{1,4})\b|\bbill\s+([CS])\s*(\d{1,4})\b/i', $question, $bm, PREG_SET_ORDER ) ) {
				foreach ( array_slice( $bm, 0, 3 ) as $b ) {
					$num = strtoupper( $b[1] ?: $b[3] ) . '-' . (int) ( $b[2] ?: $b[4] );
					$found[]    = sprintf( __( 'bill %s', 'publictech-core' ), $num );
					$sections[] = $this->section( 'parl_bills', sprintf( __( 'Bill %s in each session (LEGISinfo)', 'publictech-core' ), $num ),
						'SELECT parliament, session, number_code, short_title_en, long_title_en, status_en, sponsor_name, house_1r, royal_assent FROM parl_bills WHERE number_code = ? ORDER BY parliament DESC, session DESC', [ $num ] );
					$sections[] = $this->section( 'parl_divisions', sprintf( __( 'Recorded House votes on %s', 'publictech-core' ), $num ),
						'SELECT parliament, session, division_no, DATE(held_at) AS date, result, yeas, nays, subject FROM parl_divisions WHERE bill_number = ? ORDER BY held_at DESC', [ $num ] );
				}
				$question = preg_replace( '/\b(?:bill\s+)?[CS]\s*-\s*\d{1,4}\b|\bbill\s+[CS]\s*\d{1,4}\b/i', ' ', $question );
			}
			if ( preg_match( '/\b([A-Za-z]\d[A-Za-z])\s?(\d[A-Za-z]\d)\b/', $question, $pm ) ) {
				$pc         = strtoupper( $pm[1] . $pm[2] );
				$found[]    = sprintf( __( 'postal code %s', 'publictech-core' ), strtoupper( $pm[1] . ' ' . $pm[2] ) );
				$sections[] = $this->section( 'mps', sprintf( __( 'MP for postal code %s', 'publictech-core' ), strtoupper( $pm[1] . ' ' . $pm[2] ) ),
					'SELECT m.first_name, m.last_name, m.party, m.district_name, m.province, m.email FROM mps m WHERE m.district_name IN (SELECT DISTINCT p.riding_name_en FROM pcbfr p WHERE p.postal_code = ?)', [ $pc ] );
				$question = str_replace( $pm[0], ' ', $question );
			}
			// Counting questions ("how many immigrants arrived last quarter", "refugee claims from Haiti in 2024"):
			// answered in a sentence from the right series, with the recent periods beside it.
			$count = $this->count_question( $question );
			if ( $count ) {
				$sections[] = $count;
				$found[]    = $count['found'];
			}
			preg_match_all( '/\b(19[5-9]\d|20[0-4]\d)\b/', $question, $ym );
			$years    = array_values( array_unique( $ym[1] ?? [] ) );
			$question = preg_replace( '/\b(19[5-9]\d|20[0-4]\d)\b/', ' ', $question );

			// 2. Topic words.
			$words = array_values( array_filter( preg_split( '/[^\p{L}\p{N}\'’&\-]+/u', mb_strtolower( $question ) ), fn( $w ) => mb_strlen( $w ) > 1 ) );
			$rest  = [];
			foreach ( $words as $w ) {
				if ( array_key_exists( $w, self::TOPICS ) ) {
					$topics = array_merge( $topics, self::TOPICS[ $w ] );
					$found[] = $w;
				} elseif ( ! in_array( $w, self::STOP, true ) ) {
					$rest[] = $w;
				}
			}
			$topics = array_values( array_unique( $topics ) );
			$phrase = trim( implode( ' ', $rest ) );

			// 3 + 4. Dictionary, then hubs.
			if ( mb_strlen( $phrase ) >= 2 ) {
				$found[] = '“' . $phrase . '”';
				$hits    = $this->dictionary( $phrase, $only_table );
				$hubs    = [];
				// Direct sections: one per (table, column), topic tables first, then the most rows.
				usort( $hits, fn( $a, $b ) => [ $this->topic_rank( $b['tbl'], $topics ), $b['score'], $b['n'] ] <=> [ $this->topic_rank( $a['tbl'], $topics ), $a['score'], $a['n'] ] );
				foreach ( $hits as $h ) {
					if ( isset( self::HUBS[ $h['tbl'] ] ) ) {
						$hubs[] = $h;
					}
				}
				foreach ( $hubs as $h ) {                                      // follow at most two entities
					if ( count( array_filter( $sections ) ) >= self::MAX_SECTIONS ) {
						break;
					}
					foreach ( $this->follow_hub( $h, $topics, $years, $only_table ) as $sec ) {
						$sections[] = $sec;
					}
					if ( count( $hubs ) > 1 && $h === $hubs[1] ) {
						break;
					}
				}
				foreach ( $hits as $h ) {
					if ( count( array_filter( $sections ) ) >= self::MAX_SECTIONS || $this->queries >= self::MAX_QUERIES ) {
						break;
					}
					if ( ! $this->scannable( $h['tbl'], $h['col'], $topics ) && '' === $only_table ) {
						continue;
					}
					$vals = array_slice( $h['values'], 0, 10 );
					$sections[] = $this->section( $h['tbl'],
						sprintf( __( '%1$s where %2$s is “%3$s”', 'publictech-core' ), $h['tbl'], $h['col'], implode( '”, “', array_slice( $vals, 0, 3 ) ) . ( count( $vals ) > 3 ? '”…' : '' ) ),
						'SELECT * FROM `' . $h['tbl'] . '` WHERE `' . $h['col'] . '` IN (' . implode( ',', array_fill( 0, count( $vals ), '?' ) ) . ')' . $this->year_filter( $h['tbl'], $years ),
						$vals, (string) ( $this->tables[ $h['tbl'] ]['description'] ?? '' ), '' !== $only_table );
				}
			}
			// Small reference tables a topic word names (draws, periods, elections, amendments): show their rows
			// directly, narrowed to the years asked for. Large tables need a name to narrow them (above).
			$shown = array_column( array_filter( $sections ), 'table' );
			foreach ( $this->tables as $name => $t ) {
				if ( count( array_filter( $sections ) ) >= self::MAX_SECTIONS || $this->queries >= self::MAX_QUERIES ) {
					break;
				}
				if ( 'view' === $t['kind'] || in_array( $name, $shown, true ) || ! $this->topic_rank( $name, $topics ) || (int) $t['rows'] > 5000
					|| preg_match( '/^(ai_|audit_|staging|nlp_|cty_report|mp_hansard_report)/', $name ) ) {
					continue;
				}
				$sections[] = $this->section( $name, sprintf( __( '%s (a reference table)', 'publictech-core' ), $name ),
					'SELECT * FROM `' . $name . '` WHERE 1' . $this->year_filter( $name, $years ), [], (string) $t['description'], false );
			}
			if ( $topics && mb_strlen( $phrase ) < 2 ) {
				// Topic words only: say what those tables hold (from the catalog) so the visitor can ask about them.
				$rows = [];
				foreach ( $this->tables as $name => $t ) {
					if ( $this->topic_rank( $name, $topics ) ) {
						$rows[] = [ 'table' => $name, 'holds' => $t['description'], 'approx_rows' => (int) $t['rows'] ];
					}
				}
				if ( $rows ) {
					array_unshift( $sections, [ 'table' => '', 'title' => __( 'Tables about that topic', 'publictech-core' ), 'description' => __( 'Add a name (an MP, an organization, a country, a riding) to see rows, or ask AI search a full question.', 'publictech-core' ),
						'fields' => [ 'table', 'holds', 'approx_rows' ], 'rows' => array_slice( $rows, 0, 30 ), 'more' => false ] );
				}
			}
		} catch ( \Throwable $e ) {
			error_log( '[publictech] nlp search: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		} finally {
			if ( $this->pdo ) {
				try {
					$this->pdo->exec( 'ROLLBACK' );
					$this->pdo->exec( 'SET SESSION MAX_EXECUTION_TIME = 0' );
				} catch ( \Throwable $e ) {
					// connection already gone
				}
			}
		}
		$sections = array_values( array_filter( $sections ) );
		$hansard  = mb_strlen( $phrase ) >= 3 ? Hansard::url( [ 'q' => '"' . $phrase . '"' ] ) : '';
		if ( ! $sections ) {
			return [ 'mode' => 'nlp', 'action' => 'search', 'sections' => [], 'found' => $found, 'hansard_url' => $hansard,
				'explanation' => __( 'Nothing matched in the tables. Try a name (an MP, an organization, a riding, a country), a bill number such as C-69, a postal code, or a topic word with a name (“Unifor lobbying”, “Haiti immigration”). AI search can answer full questions.', 'publictech-core' ) ];
		}
		return [
			'mode' => 'nlp', 'action' => 'search', 'found' => $found, 'years' => $years ?? [],
			'explanation' => sprintf(
				/* translators: %s: what was recognised */
				__( 'Found %s. Each section shows up to 20 rows from one table; open one for up to 100. For conditions, totals or comparisons, use AI search.', 'publictech-core' ),
				$found ? implode( ', ', $found ) : __( 'your words', 'publictech-core' ) ),
			'sections' => $sections, 'hansard_url' => $hansard,
		];
	}

	/* ---------- counting questions ---------- */

	private const NATIONAL = 'province IS NULL AND cma IS NULL AND census_division IS NULL AND census_subdiv IS NULL AND cat_main IS NULL AND cat_group IS NULL AND cat_component IS NULL AND occupation IS NULL AND gender IS NULL AND age_group IS NULL';

	/** Measures the counting questions understand: words -> how the series is stored (see database/ai catalog notes). */
	private const MEASURES = [
		'refugee'   => [ 're' => '/\b(refugee|asylum)\s+claim|\bclaims?\s+for\s+(refugee|asylum)|\brefugee\s+claimants?\b/i', 'label' => 'refugee claims', 'kind' => 'irb' ],
		'study'     => [ 're' => '/\bstudy\s+permits?\b|\binternational\s+students?\b|\bforeign\s+students?\b/i', 'label' => 'study permits issued', 'kind' => 'monthly', 'sources' => [ 'ircc_tr_study_citz' ], 'pops' => [ 'study_permits' ], 'src' => 'IRCC' ],
		'work'      => [ 're' => '/\bwork\s+permits?\b|\btemporary\s+(foreign\s+)?workers?\b|\bTFWP\b|\bIMP\b/i', 'label' => 'work permits issued (TFWP, IMP and H&C)', 'kind' => 'monthly', 'sources' => [ 'ircc_tr_tfwp_citz', 'ircc_tr_imp_citz', 'ircc_tr_hc_citz' ], 'pops' => [ 'work_permits_tfwp', 'work_permits_imp', 'work_permits_hc' ], 'src' => 'IRCC' ],
		'pr'        => [ 're' => '/\bpermanent\s+residen(ts?|ce|cy)\b|\bPRs?\b|\blanded\s+immigrants?\b/i', 'label' => 'new permanent residents', 'kind' => 'monthly', 'sources' => [ 'ircc_pr_citz' ], 'pops' => [ 'permanent_residents' ], 'src' => 'IRCC' ],
		'immigrants' => [ 're' => '/\bimmigrants?\b|\bimmigration\b|\bnewcomers?\b|\bnew\s+arrivals?\b/i', 'label' => 'immigrants', 'kind' => 'statcan' ],
	];

	/** "how many ..." / "number of ..." questions about immigration measures -> one answered section, or null. */
	private function count_question( string $q ): ?array {
		if ( ! preg_match( '/\b(how\s+many|number\s+of|total|count|how\s+much)\b/i', $q ) ) {
			return null;
		}
		$key = '';
		foreach ( self::MEASURES as $k => $m ) {
			if ( preg_match( $m['re'], $q ) ) {
				$key = $k;
				break;
			}
		}
		if ( '' === $key ) {
			return null;
		}
		$m       = self::MEASURES[ $key ];
		$country = $this->country_in( $q );
		if ( 'immigrants' === $key && $country ) {
			$key = 'pr';                                   // by country: IRCC permanent residents by citizenship
			$m   = self::MEASURES['pr'];
		}
		$when = $this->period_asked( $q );
		try {
			if ( 'irb' === $m['kind'] ) {
				return $this->count_irb( $country, $when );
			}
			$series = 'statcan' === $m['kind'] ? $this->series_statcan() : $this->series_monthly( $m, $country );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! $series ) {
			return null;
		}
		return $this->answer_from_series( $series, $m, $country, $when, 'statcan' === $m['kind'] ? 'quarter' : 'month' );
	}

	/** A country named in the question (imm_country names, 1 to 4 words), as [id, name], or null. */
	private function country_in( string $q ): ?array {
		$words = preg_split( '/[^\p{L}\'’\-]+/u', $q, -1, PREG_SPLIT_NO_EMPTY );
		for ( $n = 4; $n >= 1; $n-- ) {
			for ( $i = 0; $i + $n <= count( $words ); $i++ ) {
				$cand = implode( ' ', array_slice( $words, $i, $n ) );
				if ( mb_strlen( $cand ) < 4 || preg_match( '/^(canada|from|last|this|year|quarter|month|many|refugee|claims?)$/i', $cand ) ) {
					continue;
				}
				$this->queries++;
				$st = $this->pdo->prepare( "SELECT c.country_id, c.name_en FROM imm_country c WHERE c.kind = 'country' AND (LOWER(c.name_en) = LOWER(?) OR c.country_id IN (SELECT a.country_id FROM imm_country_alias a WHERE a.alias_norm = LOWER(?))) LIMIT 1" );
				try {
					$st->execute( [ $cand, $cand ] );
					$r = $st->fetch( \PDO::FETCH_NUM );
				} catch ( \Throwable $e ) {
					$r = false;
				}
				if ( $r ) {
					return [ (int) $r[0], (string) $r[1] ];
				}
			}
		}
		return null;
	}

	/** The period asked for: [type, value]: last_quarter | last_month | last_year | this_year | year Y | quarter Y-Qn | default. */
	private function period_asked( string $q ): array {
		if ( preg_match( '/\bQ([1-4])\s*(?:of\s*)?(20\d\d|19\d\d)\b|\b(20\d\d|19\d\d)\s*-?\s*Q([1-4])\b/i', $q, $m ) ) {
			return [ 'quarter', ( $m[2] ?: $m[3] ) . '-Q' . ( $m[1] ?: $m[4] ) ];
		}
		if ( preg_match( '/\b(last|previous|latest|most\s+recent)\s+quarter\b/i', $q ) ) {
			return [ 'last_quarter', '' ];
		}
		if ( preg_match( '/\b(last|previous|latest|most\s+recent)\s+month\b/i', $q ) ) {
			return [ 'last_month', '' ];
		}
		if ( preg_match( '/\b(this|current)\s+year\b|\bso\s+far\b|\byear\s+to\s+date\b/i', $q ) ) {
			return [ 'this_year', '' ];
		}
		if ( preg_match( '/\bin\s+(19[6-9]\d|20[0-4]\d)\b|\b(19[6-9]\d|20[0-4]\d)\b/', $q, $m ) ) {
			return [ 'year', $m[1] ?: $m[2] ];
		}
		return [ 'last_year', '' ];   // "last year", or no period: the latest complete year
	}

	/** Statistics Canada 17-10-0040 national quarterly immigrants: ['YYYY-MM' (quarter start) => value]. */
	private function series_statcan(): array {
		$this->queries++;
		$st = $this->pdo->query( "SELECT DATE_FORMAT(ref_period, '%Y-%m'), value FROM imm_fact WHERE source_key = 'statcan_17100040' AND population = 'immigrants' AND country_id IS NULL AND " . self::NATIONAL . ' ORDER BY ref_period' );
		$out = [];
		foreach ( $st->fetchAll( \PDO::FETCH_NUM ) as [ $k, $v ] ) {
			$out[ $k ] = (int) $v;
		}
		return $out;
	}

	/** IRCC monthly series (all countries, or one): ['YYYY-MM' => value]. */
	private function series_monthly( array $m, ?array $country ): array {
		$src  = implode( ',', array_fill( 0, count( $m['sources'] ), '?' ) );
		$pops = implode( ',', array_fill( 0, count( $m['pops'] ), '?' ) );
		$args = array_merge( $m['sources'], $m['pops'] );
		$sql  = "SELECT DATE_FORMAT(ref_period, '%Y-%m'), SUM(value) FROM imm_fact WHERE source_key IN ($src) AND population IN ($pops) AND grain = 'month' AND " . self::NATIONAL;
		if ( $country ) {
			$sql   .= ' AND country_id = ?';
			$args[] = $country[0];
		}
		$this->queries++;
		$st = $this->pdo->prepare( $sql . ' GROUP BY 1 ORDER BY 1' );
		$st->execute( $args );
		$out = [];
		foreach ( $st->fetchAll( \PDO::FETCH_NUM ) as [ $k, $v ] ) {
			$out[ $k ] = (int) $v;
		}
		return $out;
	}

	private static function quarter_label( int $y, int $q ): string {
		$months = [ 1 => 'January–March', 2 => 'April–June', 3 => 'July–September', 4 => 'October–December' ];
		return sprintf( 'Q%d %d (%s %d)', $q, $y, $months[ $q ], $y );
	}

	/** Roll a monthly or quarterly series up to the period asked; build the sentence and the recent-periods table. */
	private function answer_from_series( array $series, array $m, ?array $country, array $when, string $grain ): ?array {
		// Quarters: [Y-Qn => [value, complete]]
		$q = [];
		$y = [];
		foreach ( $series as $k => $v ) {
			[ $yy, $mm ] = array_map( 'intval', explode( '-', $k ) );
			$qq  = intdiv( $mm - 1, 3 ) + 1;
			$qk  = $yy . '-Q' . $qq;
			$q[ $qk ][0] = ( $q[ $qk ][0] ?? 0 ) + $v;
			$q[ $qk ][1] = ( $q[ $qk ][1] ?? 0 ) + ( 'quarter' === $grain ? 3 : 1 );
			$y[ $yy ][0] = ( $y[ $yy ][0] ?? 0 ) + $v;
			$y[ $yy ][1] = ( $y[ $yy ][1] ?? 0 ) + ( 'quarter' === $grain ? 3 : 1 );
		}
		$complete_q = array_keys( array_filter( $q, static fn( $r ) => $r[1] >= 3 ) );
		$complete_y = array_keys( array_filter( $y, static fn( $r ) => $r[1] >= 12 ) );
		$where = $country ? ' from ' . $country[1] : ' to Canada';
		$what  = 'immigrants' === $m['label'] ? 'immigrants arrived in Canada' : $m['label'] . ( 'refugee claims' === $m['label'] ? '' : '' );
		$verb  = static function ( int $n, string $period ) use ( $m, $country, $what ) {
			$num = number_format_i18n( $n );
			if ( 'immigrants' === $m['label'] ) {
				return sprintf( '%s immigrants arrived in Canada in %s.', $num, $period );
			}
			return sprintf( '%s %s%s in %s.', $num, $m['label'], $country ? ' (citizens of ' . $country[1] . ')' : ' in Canada', $period );
		};
		$type = $when[0];
		$val  = null;
		$sentence = '';
		$rows = [];
		if ( in_array( $type, [ 'last_quarter', 'quarter' ], true ) ) {
			$key = 'quarter' === $type ? $when[1] : ( $complete_q ? end( $complete_q ) : '' );
			if ( ! isset( $q[ $key ] ) ) {
				return null;
			}
			[ $yy, $qq ] = array_map( 'intval', explode( '-Q', $key ) );
			$sentence = $verb( $q[ $key ][0], self::quarter_label( $yy, $qq ) ) . ( $q[ $key ][1] < 3 ? ' (Partial quarter: not all months are published yet.)' : '' );
			foreach ( array_slice( array_reverse( $q, true ), 0, 8, true ) as $k => $r ) {
				$rows[] = [ 'quarter' => $k, 'value' => $r[0], 'complete' => $r[1] >= 3 ? 'yes' : 'partial' ];
			}
		} elseif ( 'last_month' === $type && 'month' === $grain ) {
			$key = array_key_last( $series );
			$sentence = $verb( $series[ $key ], gmdate( 'F Y', strtotime( $key . '-01' ) ) );
			foreach ( array_slice( array_reverse( $series, true ), 0, 12, true ) as $k => $v ) {
				$rows[] = [ 'month' => $k, 'value' => $v ];
			}
		} else {
			$yr = 'year' === $type ? (int) $when[1] : ( 'this_year' === $type ? (int) array_key_last( $y ) : (int) ( $complete_y ? end( $complete_y ) : 0 ) );
			if ( ! isset( $y[ $yr ] ) ) {
				return null;
			}
			$partial  = $y[ $yr ][1] < 12;
			$sentence = $verb( $y[ $yr ][0], (string) $yr ) . ( $partial ? ' (So far: the year is not complete in the published data.)' : '' );
			foreach ( array_slice( array_reverse( $y, true ), 0, 10, true ) as $k => $r ) {
				$rows[] = [ 'year' => $k, 'value' => $r[0], 'complete' => $r[1] >= 12 ? 'yes' : 'partial' ];
			}
		}
		$source = 'immigrants' === $m['label'] ? 'Statistics Canada, table 17-10-0040 (quarterly)' : 'Immigration, Refugees and Citizenship Canada (IRCC) open data, monthly' . ( $country ? ', by country of citizenship' : '' );
		return [ 'table' => 'imm_fact', 'title' => ucfirst( $m['label'] ) . ( $country ? ' — ' . $country[1] : '' ), 'answer' => $sentence,
			'description' => 'Source: ' . $source . '. Figures as published; recent months can be revised.', 'found' => $m['label'],
			'fields' => array_keys( $rows[0] ?? [ 'period' => '' ] ), 'rows' => $rows, 'more' => false ];
	}

	/** IRB refugee claims (yearly): national "Total" row or one country. */
	private function count_irb( ?array $country, array $when ): ?array {
		$sql = 'SELECT year, referred, accepted, rejected, abandoned, withdrawn_other, finalized, pending, period FROM irb_rpd_claims WHERE '
			. ( $country ? 'country_id = ?' : "country_raw = 'Total'" ) . ' ORDER BY year DESC LIMIT 10';
		$this->queries++;
		$st = $this->pdo->prepare( $sql );
		$st->execute( $country ? [ $country[0] ] : [] );
		$rows = $st->fetchAll( \PDO::FETCH_ASSOC );
		if ( ! $rows ) {
			return null;
		}
		$pick = null;
		$want = 'year' === $when[0] ? (int) $when[1] : null;
		foreach ( $rows as $r ) {
			$full = false !== stripos( (string) $r['period'], 'January to December' );
			if ( $want ? (int) $r['year'] === $want : ( 'this_year' === $when[0] || $full ) ) {
				$pick = $r;
				break;
			}
		}
		$pick = $pick ?? $rows[0];
		$sentence = sprintf( '%s refugee claims were referred to the Immigration and Refugee Board%s in %s (%s); %s were accepted and %s rejected.',
			number_format_i18n( (int) $pick['referred'] ), $country ? ' from claimants of ' . $country[1] : '', $pick['year'], $pick['period'],
			number_format_i18n( (int) $pick['accepted'] ), number_format_i18n( (int) $pick['rejected'] ) );
		return [ 'table' => 'irb_rpd_claims', 'title' => 'Refugee claims' . ( $country ? ' — ' . $country[1] : '' ), 'answer' => $sentence,
			'description' => 'Source: Immigration and Refugee Board of Canada, Refugee Protection Division statistics (2013 onward).', 'found' => 'refugee claims',
			'fields' => array_keys( $rows[0] ), 'rows' => $rows, 'more' => false ];
	}

	/** Words to plain ASCII lower case, as the dictionary stores them. */
	private static function fold( string $s ): string {
		$s = function_exists( 'transliterator_transliterate' ) ? (string) transliterator_transliterate( 'Any-Latin; Latin-ASCII; Lower()', $s ) : strtolower( remove_accents( $s ) );
		return trim( (string) preg_replace( '/\s+/', ' ', (string) preg_replace( "/[^a-z0-9&'\\- ]+/", ' ', $s ) ) );
	}

	/**
	 * Dictionary hits grouped by (table, column): [tbl, col, values[], n, score]. Exact > prefix > all words.
	 */
	private function dictionary( string $phrase, string $only ): array {
		$term = self::fold( $phrase );
		if ( strlen( $term ) < 2 ) {
			return [];
		}
		$words = array_filter( explode( ' ', $term ), fn( $w ) => strlen( $w ) >= 2 );
		$ft    = implode( ' ', array_map( fn( $w ) => '+' . preg_replace( '/[^a-z0-9]/', '', $w ) . ( strlen( $w ) >= 3 ? '*' : '' ), $words ) );
		$sql   = "SELECT tbl, col, display, n, 3 AS score FROM nlp_dictionary WHERE term = ?
		          UNION ALL SELECT tbl, col, display, n, 2 FROM nlp_dictionary WHERE term LIKE ? AND term <> ?";
		$args  = [ $term, addcslashes( $term, '%_\\' ) . '%', $term ];
		if ( str_replace( [ '+', '*', ' ' ], '', $ft ) !== '' ) {
			$sql .= ' UNION ALL SELECT tbl, col, display, n, 1 FROM nlp_dictionary WHERE MATCH(term) AGAINST (? IN BOOLEAN MODE)';
			$args[] = $ft;
		}
		$this->queries++;
		try {
			$st = $this->pdo->prepare( "SELECT * FROM ( $sql ) d ORDER BY score DESC, n DESC LIMIT 400" );
			$st->execute( $args );
			$rows = $st->fetchAll( \PDO::FETCH_ASSOC );
		} catch ( \Throwable $e ) {
			error_log( '[publictech] nlp dictionary: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return [];
		}
		$groups = [];
		foreach ( $rows as $r ) {
			if ( '' !== $only && $r['tbl'] !== $only ) {
				continue;
			}
			$k = $r['tbl'] . '.' . $r['col'];
			$groups[ $k ] ??= [ 'tbl' => $r['tbl'], 'col' => $r['col'], 'values' => [], 'n' => 0, 'score' => (int) $r['score'] ];
			if ( count( $groups[ $k ]['values'] ) < 10 && ! in_array( $r['display'], $groups[ $k ]['values'], true ) ) {
				$groups[ $k ]['values'][] = $r['display'];
			}
			$groups[ $k ]['n']    += (int) $r['n'];
			$groups[ $k ]['score'] = max( $groups[ $k ]['score'], (int) $r['score'] );
		}
		return array_values( $groups );
	}

	private function topic_rank( string $table, array $topics ): int {
		foreach ( $topics as $p ) {
			if ( 0 === strpos( $table, $p ) ) {
				return 1;
			}
		}
		return 0;
	}

	private function indexed( string $table, string $col ): bool {
		foreach ( (array) ( $this->tables[ $table ]['indexes'] ?? [] ) as $ix ) {
			if ( strtolower( explode( ',', $ix )[0] ) === strtolower( $col ) ) {
				return true;
			}
		}
		return false;
	}

	/** A table/column may be read when it is indexed, small, or a topic word asked for that table (then scanned). */
	private function scannable( string $table, string $col, array $topics ): bool {
		$rows = (int) ( $this->tables[ $table ]['rows'] ?? 0 );
		return $this->indexed( $table, $col ) || $rows <= 200000 || ( $this->topic_rank( $table, $topics ) && $rows <= self::SCAN_ROWS );
	}

	/** " AND YEAR(<date column>) IN (...)" when years were asked for and the table has a date or year column. */
	private function year_filter( string $table, array $years ): string {
		if ( ! $years ) {
			return '';
		}
		$ys = implode( ',', array_map( 'intval', $years ) );
		foreach ( (array) ( $this->tables[ $table ]['columns'] ?? [] ) as $c ) {
			$n = $c['name'];
			if ( preg_match( '/^(year|fiscal_year_start|fy_start)$/', $n ) ) {
				return " AND `$n` IN ($ys)";
			}
		}
		foreach ( (array) ( $this->tables[ $table ]['columns'] ?? [] ) as $c ) {
			if ( preg_match( '/^(date|datetime|timestamp)/', $c['type'] ) ) {
				return ' AND YEAR(`' . $c['name'] . "`) IN ($ys)";
			}
		}
		return '';
	}

	/** From a hub hit (a country, politician, riding, party, committee): its ids, then every table with that key. */
	private function follow_hub( array $hit, array $topics, array $years, string $only ): array {
		$hub = self::HUBS[ $hit['tbl'] ];
		$vals = array_slice( $hit['values'], 0, 3 );
		try {
			$this->queries++;
			$st = $this->pdo->prepare( 'SELECT DISTINCT `' . $hub['id'] . '` FROM `' . $hit['tbl'] . '` WHERE `' . $hit['col'] . '` IN (' . implode( ',', array_fill( 0, count( $vals ), '?' ) ) . ') LIMIT 5' );
			$st->execute( $vals );
			$ids = array_map( 'intval', $st->fetchAll( \PDO::FETCH_COLUMN ) );
		} catch ( \Throwable $e ) {
			return [];
		}
		if ( ! $ids ) {
			return [];
		}
		$keys = [ $hub['key'] => $ids ];
		// A politician is also an MP person (expenses, lobbying matches) through mp_persons.op_politician_id.
		if ( 'politician_id' === $hub['key'] ) {
			try {
				$this->queries++;
				$st = $this->pdo->prepare( 'SELECT id FROM mp_persons WHERE op_politician_id IN (' . implode( ',', $ids ) . ')' );
				$st->execute();
				$mp = array_map( 'intval', $st->fetchAll( \PDO::FETCH_COLUMN ) );
				if ( $mp ) {
					$keys['mp_person_id'] = $mp;
				}
			} catch ( \Throwable $e ) {
				// mp_persons unavailable: politician tables only
			}
		}
		$cands = [];
		foreach ( $this->tables as $name => $t ) {
			if ( 'view' === $t['kind'] || $name === $hit['tbl'] || ( '' !== $only && $name !== $only ) || preg_match( '/^(ai_|audit_|staging|nlp_|cty_report|mp_hansard_report|corrections)/', $name ) ) {
				continue;
			}
			foreach ( $keys as $key => $vals ) {
				foreach ( $t['columns'] as $c ) {
					if ( $c['name'] === $key && ( $this->indexed( $name, $key ) || (int) $t['rows'] <= 200000 || ( $this->topic_rank( $name, $topics ) && (int) $t['rows'] <= self::SCAN_ROWS ) ) ) {
						$cands[] = [ $name, $key, $vals ];
					}
				}
			}
		}
		usort( $cands, fn( $a, $b ) => [ $this->topic_rank( $b[0], $topics ), (int) $this->tables[ $b[0] ]['rows'] ] <=> [ $this->topic_rank( $a[0], $topics ), (int) $this->tables[ $a[0] ]['rows'] ] );
		$out = [];
		foreach ( array_slice( $cands, 0, 8 ) as [ $name, $key, $vals ] ) {
			if ( $this->queries >= self::MAX_QUERIES ) {
				break;
			}
			$out[] = $this->section( $name,
				sprintf( __( '%1$s for %2$s', 'publictech-core' ), $name, implode( ', ', array_slice( $hit['values'], 0, 2 ) ) ),
				'SELECT * FROM `' . $name . '` WHERE `' . $key . '` IN (' . implode( ',', array_map( 'intval', $vals ) ) . ')' . $this->year_filter( $name, $years ),
				[], (string) ( $this->tables[ $name ]['description'] ?? '' ), '' !== $only );
		}
		return $out;
	}

	/** One read-only section, or null when it has no rows. */
	private function section( string $table, string $title, string $sql, array $params, string $desc = '', bool $full = false ): ?array {
		if ( $this->queries >= self::MAX_QUERIES ) {
			return null;
		}
		$this->queries++;
		$limit = $full ? AI_Search::ROW_LIMIT : self::SECTION_ROWS + 1;
		try {
			$st = $this->pdo->prepare( $sql . ' LIMIT ' . $limit );
			$st->execute( $params );
			$rows = [];
			while ( ( $row = $st->fetch( \PDO::FETCH_ASSOC ) ) && count( $rows ) < $limit ) {
				$rows[] = array_map( static fn( $v ) => is_string( $v ) && strlen( $v ) > 400 ? substr( $v, 0, 400 ) . '…' : $v, $row );
			}
			$st->closeCursor();
		} catch ( \Throwable $e ) {
			return null;   // a slow or odd table is skipped, not fatal
		}
		if ( ! $rows ) {
			return null;
		}
		$more = ! $full && count( $rows ) > self::SECTION_ROWS;
		return [ 'table' => $table, 'title' => $title, 'description' => $desc, 'fields' => array_keys( $rows[0] ),
			'rows' => array_slice( $rows, 0, $full ? AI_Search::ROW_LIMIT : self::SECTION_ROWS ), 'more' => $more ];
	}
}
