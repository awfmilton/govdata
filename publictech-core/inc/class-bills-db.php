<?php
/**
 * Bills database connection (pt-bills): the govdata_bills MySQL database on DreamHost that holds the bill
 * records, text, votes, AI summaries and search indexes copied from govdata-serving.
 *
 * The login lives outside the web root in ~/govdata-private/bills-db.php (mode 600), written by
 * tools/bills/install-bills-db.sh, which defines PUBLICTECH_BILLS_DB = [host, port, name, user, pass].
 * This class only registers the alias with Multi_DB; nothing here holds or prints a secret.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Bills_DB {

	public const ALIAS = 'pt-bills';

	public static function register(): void {
		add_filter( 'publictech_db_connections', [ self::class, 'add_connection' ] );
	}

	private static function load_secrets(): void {
		$f = dirname( rtrim( ABSPATH, '/' ) ) . '/govdata-private/bills-db.php';
		if ( ! defined( 'PUBLICTECH_BILLS_DB' ) && is_readable( $f ) ) {
			require_once $f;
		}
	}

	public static function is_configured(): bool {
		self::load_secrets();
		return defined( 'PUBLICTECH_BILLS_DB' ) && is_array( PUBLICTECH_BILLS_DB ) && ! empty( PUBLICTECH_BILLS_DB['pass'] );
	}

	/**
	 * @param array<string,array<string,mixed>> $defs
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_connection( $defs ): array {
		$defs = is_array( $defs ) ? $defs : [];
		if ( isset( $defs[ self::ALIAS ] ) || ! self::is_configured() ) {
			return $defs;
		}
		$c                    = PUBLICTECH_BILLS_DB;
		$defs[ self::ALIAS ] = [
			'host'          => (string) ( $c['host'] ?? '' ),
			'port'          => (int) ( $c['port'] ?? 3306 ),
			'name'          => (string) ( $c['name'] ?? 'govdata_bills' ),
			'user'          => (string) ( $c['user'] ?? '' ),
			'pass'          => (string) $c['pass'],
			'query_timeout' => 15000,
		];
		return $defs;
	}

	/** Plain descriptions of the bill tables and key columns, for AI search's catalog. */
	private const DESCRIBE = [
		'bills'             => [ 'One row per federal bill (LEGISinfo, plus older openparliament-only bills), 1994 on. Join other bill tables on bills.id.', [
			'id' => 'bill id used by every bill_* table', 'session_code' => 'parliament-session, e.g. 45-1', 'number' => 'bill number, e.g. C-12 or S-215',
			'slug' => 'session/number in lower case, e.g. 45-1/c-12; the bill\'s page is https://www.govdata.ca/bill/<slug>/', 'bill_type' => 'e.g. House Government Bill, Private Member’s Bill, Senate Public Bill',
			'is_government' => '1 = government bill', 'sponsor_politician_id' => 'joins politicians.politician_id',
			'outcome' => 'law = royal assent; died = session ended first; defeated; not_proceeded; active = still before Parliament; pro_forma',
			'major_stage' => 'furthest major stage completed', 'introduced' => 'date of first reading', 'royal_assent' => 'date it became law',
			'summary_legisinfo' => 'official short legislative summary (may be empty)', 'has_text' => '1 = bill text available in bill_texts',
		] ],
		'bill_texts'        => [ 'Latest published text of each bill, English and French (about 3,500 bills, mostly 2001 on). FULLTEXT on text_en and on summary_en: use MATCH(text_en) AGAINST(\'...\' IN BOOLEAN MODE).', [
			'bill_id' => 'joins bills.id', 'text_en' => 'full bill text (long)', 'summary_en' => 'summary printed with the bill',
		] ],
		'bill_votes'        => [ 'Recorded House of Commons divisions about a bill (2,500+). One row per vote.', [
			'id' => 'vote id; joins bill_member_votes.vote_id and bill_party_votes.vote_id', 'bill_id' => 'joins bills.id', 'vote_date' => 'date of the vote',
			'vote_type' => 'what was voted on: second_reading, third_reading, report_concurrence, senate_amendments (votes on the bill itself) or report_amendment, amendment, subamendment, time_allocation, previous_question, committee_report, other',
			'on_bill' => '1 = a vote on the bill itself (second or third reading, report stage concurrence, Senate amendments); 0 = a vote on an amendment or procedure. Use on_bill = 1 for "voted for the bill".',
			'result' => 'Y = passed, N = defeated', 'yea' => 'number voting yea', 'nay' => 'number voting nay',
		] ],
		'bill_member_votes' => [ 'How each MP voted in each recorded division about a bill (about 820,000 rows).', [
			'vote_id' => 'joins bill_votes.id', 'politician_id' => 'joins politicians.politician_id', 'party_id' => 'joins parties.party_id (party at the time)',
			'vote' => 'Y = yea, N = nay, P = paired, A = abstained or did not vote as recorded', 'dissent' => '1 = voted against most of their own party',
		] ],
		'bill_party_votes'  => [ 'How each party voted as a whole in each division.', [
			'vote_id' => 'joins bill_votes.id', 'party_id' => 'joins parties.party_id', 'vote' => 'Y or N (the party majority)', 'disagreement' => 'share of the party that voted the other way',
		] ],
		'bill_debates'      => [ 'Links from House and committee speeches to the bill they mention (about 106,000). No speech text here: use the hansard action for what was said.', [
			'bill_id' => 'joins bills.id', 'politician_id' => 'joins politicians.politician_id', 'party_id' => 'joins parties.party_id',
			'doc_type' => 'D = House sitting, E = committee evidence', 'stage' => 'debate stage when known: 1, 2, report, 3, senate, other',
			'hansard_path' => 'page and anchor on https://hansard.govdata.ca/en/', 'wordcount' => 'words in the speech',
		] ],
		'bill_acts_amended' => [ 'Acts each bill amends, parsed from its long title (e.g. Immigration and Refugee Protection Act, Criminal Code).', [
			'bill_id' => 'joins bills.id', 'act' => 'name of the Act',
		] ],
		'bill_tags'         => [ 'Topic and affected-group tags. tag = \'immigration\' (kind topic, source rule) marks immigration, refugee and citizenship bills.', [
			'bill_id' => 'joins bills.id', 'kind' => 'topic or group', 'tag' => 'lower-case phrase', 'source' => 'rule (keyword rules), ai (Gemini), human (reviewed)',
		] ],
		'bill_insights'     => [ 'AI-written notes per bill (Gemini, from the bill material; may be wrong, say so in caveats) and the immigration labels. FULLTEXT on (ai_summary, ai_intent, ai_changes, ai_debate).', [
			'bill_id' => 'joins bills.id',
			'imm_stance' => 'expands = easier for people to come, stay or become citizens; restricts = harder; mixed; procedural; unrelated',
			'imm_direction' => 'increase, decrease, both or none: whether the bill mentions raising or lowering numbers or eligibility',
			'imm_evidence' => 'sentence quoted from the bill supporting imm_stance', 'imm_reviewed' => '1 = a person confirmed the immigration label',
			'ai_summary' => 'plain-language summary', 'ai_intent' => 'stated purpose', 'ai_changes' => 'main changes', 'ai_debate' => 'debate summary by party',
		] ],
		'politicians'       => [ 'MPs and other politicians (openparliament ids). name is often the name first elected under; current_name is the name on govdata.ca today. Match people with (name LIKE \'%Rempel%\' OR current_name LIKE \'%Rempel%\'), never an exact full name.', [
			'politician_id' => 'id', 'name' => 'name as openparliament stores it, e.g. Michelle Rempel', 'current_name' => 'current name from govdata.ca MP pages, e.g. Michelle Rempel Garner (sitting and recent MPs)',
		] ],
		'parties'           => [ 'Political parties.', [ 'party_id' => 'id', 'short_en' => 'short name, e.g. Conservative, Liberal, NDP, Bloc' ] ],
	];

	/**
	 * Catalog of the bill tables in the same shape as grantconts.ai_schema_catalog, each table marked db = bills.
	 * Built from information_schema (no data rows), cached 12 hours.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function ai_catalog(): array {
		$c = get_transient( 'pt_ai_catalog_bills' );
		if ( is_array( $c ) ) {
			return $c;
		}
		$out = [];
		try {
			$pdo = Multi_DB::instance()->connection( self::ALIAS )->pdo();
			$rows = [];
			foreach ( $pdo->query( 'SELECT table_name t, table_rows r FROM information_schema.tables WHERE table_schema = DATABASE()' ) as $r ) {
				$rows[ $r['t'] ] = (int) $r['r'];
			}
			$cols = [];
			foreach ( $pdo->query( 'SELECT table_name t, column_name c, column_type ty, column_key k FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position' ) as $r ) {
				$cols[ $r['t'] ][] = $r;
			}
			$idx = [];
			foreach ( $pdo->query( "SELECT table_name t, index_name i, index_type ty, GROUP_CONCAT(column_name ORDER BY seq_in_index) c FROM information_schema.statistics WHERE table_schema = DATABASE() GROUP BY table_name, index_name, index_type" ) as $r ) {
				$idx[ $r['t'] ][] = ( 'FULLTEXT' === $r['ty'] ? 'FULLTEXT ' : '' ) . $r['i'] . '(' . $r['c'] . ')';
			}
			foreach ( self::DESCRIBE as $table => [ $desc, $notes ] ) {
				if ( ! isset( $cols[ $table ] ) ) {
					continue;
				}
				$columns = [];
				foreach ( $cols[ $table ] as $col ) {
					if ( in_array( $col['c'], [ 'synced_at', 'source_fetched_at', 'ai_input_hash', 'ai_prompt_version' ], true ) ) {
						continue;
					}
					$values = [];
					if ( preg_match( "/^enum\\((.*)\\)$/", (string) $col['ty'], $m ) ) {
						$values = str_getcsv( $m[1], ',', "'" );
					}
					$columns[] = [ 'name' => $col['c'], 'type' => preg_replace( '/^enum\\(.*$/', 'enum', (string) $col['ty'] ),
						'key' => $col['k'], 'values' => $values, 'comment' => $notes[ $col['c'] ] ?? '' ];
				}
				$out[] = [ 'name' => $table, 'db' => 'bills', 'kind' => 'table', 'rows' => $rows[ $table ] ?? 0,
					'description' => $desc, 'columns' => $columns, 'indexes' => $idx[ $table ] ?? [] ];
			}
		} catch ( \Throwable $e ) {
			error_log( '[publictech] bills catalog: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return [];
		}
		set_transient( 'pt_ai_catalog_bills', $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}
}
