<?php
/**
 * Plain-English search (free, no AI model): finds a question's names, numbers and codes in every table, read-only.
 *
 * How it reads a question:
 *   - bill numbers ("C-69", "bill s 5")   -> LEGISinfo bills and their recorded votes
 *   - postal codes ("P7B 5E1")            -> the federal riding and its MP
 *   - the remaining words, as a phrase    -> every table's indexed name/title/code columns (prefix match, index
 *                                            friendly), plus whole-word matches in smaller tables' name columns,
 *                                            plus Hansard (hansard.govdata.ca) for what was said
 * Each section shows up to 20 rows; asking for one table (table=...) returns up to 100.
 *
 * Read-only like AI search: the pt_read account, START TRANSACTION READ ONLY, MAX_EXECUTION_TIME, LIMIT.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class NLP_Search {

	private const SECTION_ROWS   = 20;
	private const MAX_SECTIONS   = 10;
	private const MAX_QUERIES    = 60;
	private const SMALL_TABLE    = 60000;   // whole-word (%term%) scans only on tables up to this many rows
	private const TIMEOUT_MS     = 4000;
	private const STOP = [ 'the', 'a', 'an', 'of', 'in', 'on', 'for', 'to', 'and', 'or', 'by', 'with', 'from', 'about', 'what', 'which', 'who',
		'how', 'many', 'much', 'show', 'me', 'list', 'find', 'all', 'is', 'are', 'was', 'were', 'did', 'does', 'do', 'give', 'get', 'tell',
		'grants', 'grant', 'money', 'funding', 'data', 'please', 'canada', 'canadian', 'federal', 'government', 'mp', 'mps', 'bill', 'bills',
		'le', 'la', 'les', 'de', 'des', 'du', 'et', 'en', 'au', 'aux' ];

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private int $queries = 0;
	private ?\PDO $pdo   = null;

	/** -> ['mode'=>'nlp','action'=>'search','sections'=>[...],'explanation'=>...] */
	public function answer( string $question, string $only_table = '' ): array {
		$catalog = AI_Search::instance()->catalog();
		if ( ! $catalog ) {
			return [ 'error' => 'unavailable', 'message' => __( 'Search is temporarily unavailable.', 'publictech-core' ) ];
		}
		$sections = [];
		$found    = [];
		try {
			$this->pdo = Multi_DB::instance()->connection( Riding_Cache_Warmer::source_alias() )->pdo();
			$this->pdo->exec( 'SET SESSION MAX_EXECUTION_TIME = ' . self::TIMEOUT_MS );
			$this->pdo->exec( 'START TRANSACTION READ ONLY' );

			// Bills.
			if ( preg_match_all( '/\b(?:bill\s+)?([CS])\s*-?\s*(\d{1,4})\b/i', $question, $bm, PREG_SET_ORDER ) ) {
				foreach ( array_slice( $bm, 0, 3 ) as $b ) {
					$num = strtoupper( $b[1] ) . '-' . (int) $b[2];
					$found[] = sprintf( __( 'bill %s', 'publictech-core' ), $num );
					$sections[] = $this->section( 'parl_bills', sprintf( __( 'Bill %s in each session (LEGISinfo)', 'publictech-core' ), $num ),
						'SELECT parliament, session, number_code, short_title_en, long_title_en, status_en, sponsor_name, house_1r, royal_assent FROM parl_bills WHERE number_code = ? ORDER BY parliament DESC, session DESC', [ $num ] );
					$sections[] = $this->section( 'parl_divisions', sprintf( __( 'Recorded House votes on %s', 'publictech-core' ), $num ),
						'SELECT parliament, session, division_no, DATE(held_at) AS date, result, yeas, nays, subject FROM parl_divisions WHERE bill_number = ? ORDER BY held_at DESC', [ $num ] );
				}
				$question = preg_replace( '/\b(?:bill\s+)?[CS]\s*-?\s*\d{1,4}\b/i', ' ', $question );
			}
			// Postal codes.
			if ( preg_match( '/\b([A-Za-z]\d[A-Za-z])\s?(\d[A-Za-z]\d)\b/', $question, $pm ) ) {
				$pc = strtoupper( $pm[1] . $pm[2] );
				$found[] = sprintf( __( 'postal code %s', 'publictech-core' ), $pm[1] . ' ' . $pm[2] );
				$sections[] = $this->section( 'mps', sprintf( __( 'MP for postal code %s', 'publictech-core' ), strtoupper( $pm[1] . ' ' . $pm[2] ) ),
					'SELECT m.first_name, m.last_name, m.party, m.district_name, m.province, m.email FROM mps m WHERE m.district_name IN (SELECT DISTINCT p.riding_name_en FROM pcbfr p WHERE p.postal_code = ?)', [ $pc ] );
				$question = str_replace( $pm[0], ' ', $question );
			}
			// Years are reported, and used to narrow date-bearing results in the AI path; here they only label.
			preg_match_all( '/\b(19[5-9]\d|20[0-4]\d)\b/', $question, $ym );
			$question = preg_replace( '/\b(19[5-9]\d|20[0-4]\d)\b/', ' ', $question );

			// The rest, as a phrase, across every table.
			$words  = array_values( array_filter( preg_split( '/[^\p{L}\p{N}\'’&\-]+/u', mb_strtolower( $question ) ), fn( $w ) => mb_strlen( $w ) > 1 && ! in_array( $w, self::STOP, true ) ) );
			$phrase = trim( implode( ' ', $words ) );
			if ( mb_strlen( $phrase ) >= 3 ) {
				$found[] = '“' . $phrase . '”';
				foreach ( $this->phrase_targets( $catalog, $only_table ) as [ $table, $col, $small, $desc ] ) {
					if ( count( array_filter( $sections ) ) >= self::MAX_SECTIONS || $this->queries >= self::MAX_QUERIES ) {
						break;
					}
					$like = $small ? '%' . self::esc_like( $phrase ) . '%' : self::esc_like( $phrase ) . '%';
					$sections[] = $this->section( $table, sprintf( __( '%1$s matching “%2$s” (%3$s)', 'publictech-core' ), $table, $phrase, $col ),
						"SELECT * FROM `$table` WHERE `$col` LIKE ?", [ $like ], $desc, '' !== $only_table );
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
		$hansard  = isset( $phrase ) && mb_strlen( $phrase ) >= 3 ? Hansard::url( [ 'q' => '"' . $phrase . '"' ] ) : '';
		if ( ! $sections && ! $hansard ) {
			return [ 'mode' => 'nlp', 'action' => 'search', 'sections' => [], 'found' => $found,
				'explanation' => __( 'Nothing matched. Try a name (an MP, an organization, a riding, a country), a bill number such as C-69, or a postal code. AI search can answer full questions.', 'publictech-core' ) ];
		}
		return [
			'mode' => 'nlp', 'action' => 'search', 'found' => $found, 'years' => array_values( array_unique( $ym[1] ?? [] ) ),
			'explanation' => sprintf(
				/* translators: %s: what was recognised */
				__( 'Looked for %s in every table’s names, titles and codes. Each section shows up to 20 rows; open one table for up to 100. For a question with conditions (amounts, dates, comparisons), use AI search.', 'publictech-core' ),
				$found ? implode( ', ', $found ) : __( 'your words', 'publictech-core' ) ),
			'sections' => $sections, 'hansard_url' => $hansard,
		];
	}

	/** [table, column, is_small, description] for each indexed text column that holds names, titles or codes. */
	private function phrase_targets( array $catalog, string $only ): array {
		$out = [];
		foreach ( $catalog['tables'] as $t ) {
			if ( 'view' === $t['kind'] || ( '' !== $only && $t['name'] !== $only ) || preg_match( '/^(staging|audit_|ai_|cty_report|mp_hansard_report|corrections)/', $t['name'] ) ) {
				continue;
			}
			$indexed = [];
			foreach ( (array) $t['indexes'] as $ix ) {
				$indexed[ strtolower( explode( ',', $ix )[0] ) ] = true;   // leading column of each index
			}
			$small = (int) $t['rows'] <= self::SMALL_TABLE;
			foreach ( $t['columns'] as $c ) {
				$n = strtolower( $c['name'] );
				if ( ! preg_match( '/^(var)?char|^text|^tinytext|^mediumtext/i', $c['type'] ) || ! preg_match( '/(name|_nm|nm_|title|^number|number_code|slug|subject|program|riding|district|org)/', $n ) ) {
					continue;
				}
				if ( isset( $indexed[ $n ] ) || $small ) {
					$out[] = [ $t['name'], $c['name'], $small && ! isset( $indexed[ $n ] ), (string) $t['description'] ];
				}
			}
		}
		// Bigger, better-described tables first: they are the ones people mean.
		usort( $out, static fn( $a, $b ) => strcmp( $a[0], $b[0] ) );
		return $out;
	}

	private static function esc_like( string $s ): string {
		return addcslashes( $s, '%_\\' );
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
