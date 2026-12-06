<?php
/**
 * Bills sync: copies bills, their latest text, House votes, MP and party votes and debate links from the serving
 * database (pt-grantconts-01, read-only) into the govdata_bills database on DreamHost (pt-bills), where they are
 * indexed for search and shown on bill pages.
 *
 *   wp govdata-bills schema              create or update the tables (safe to repeat)
 *   wp govdata-bills sync [--only=a,b]   copy what changed: bills,texts,votes,member_votes,party_votes,debates,derive
 *   wp govdata-bills status              row counts and last sync times
 *
 * Every step is incremental or an upsert, so the weekly cron job and a manual run can be repeated safely.
 * Source queries are paged by key (never one huge result) to keep memory low on both servers.
 * Tables written here are copies; bill_insights, bill_label_reviews, bill_tags (source ai/human) and reviewed
 * labels are never touched by the sync, so AI summaries and human reviews survive every run.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Bills_Sync {

	private const SRC  = 'pt-grantconts-01';
	private const PAGE = 5000;

	/** @var callable(string):void */
	private $log;

	private \PDO $dst;
	private Connection $src;

	public function __construct( ?callable $log = null ) {
		$this->log = $log ?? static function ( string $m ): void {};
		$this->dst = Multi_DB::instance()->connection( Bills_DB::ALIAS )->pdo();
		$this->dst->exec( 'SET SESSION MAX_EXECUTION_TIME=0' );
		$this->src = Multi_DB::instance()->connection( self::SRC );
	}

	public static function register_cli(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'govdata-bills', new class() {
				/** Create or update the bill tables. */
				public function schema(): void {
					( new Bills_Sync( [ \WP_CLI::class, 'log' ] ) )->ensure_schema();
					\WP_CLI::success( 'Schema ready.' );
				}
				/**
				 * Copy changes from the serving database.
				 *
				 * [--only=<steps>]
				 * : Comma list of bills,texts,votes,member_votes,party_votes,debates,derive.
				 */
				public function sync( $args, $assoc ): void {
					$only = isset( $assoc['only'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc['only'] ) ) ) : [];
					$s    = new Bills_Sync( [ \WP_CLI::class, 'log' ] );
					$s->ensure_schema();
					$s->run( $only );
					\WP_CLI::success( 'Sync complete.' );
				}
				/**
				 * Write AI insights (Gemini) for bills.
				 *
				 * [--tag=<tag>]
				 * : Only bills with this tag, e.g. immigration.
				 * [--ids=<ids>]
				 * : Comma list of bill ids.
				 * [--limit=<n>]
				 * : At most this many bills.
				 * [--force]
				 * : Redo bills whose input has not changed.
				 * [--dry-run]
				 * : Show what would be sent, call nothing.
				 */
				public function summarize( $args, $assoc ): void {
					$r = ( new Bills_AI( [ \WP_CLI::class, 'log' ] ) )->run( [
						'tag'     => $assoc['tag'] ?? '',
						'ids'     => isset( $assoc['ids'] ) ? array_map( 'intval', explode( ',', (string) $assoc['ids'] ) ) : [],
						'limit'   => (int) ( $assoc['limit'] ?? 0 ),
						'force'   => isset( $assoc['force'] ),
						'dry_run' => isset( $assoc['dry-run'] ),
					] );
					\WP_CLI::success( sprintf( 'done %d, skipped %d (unchanged), failed %d; dash fixes %d; evidence dropped (not verbatim) %d',
						$r['done'], $r['skipped'], $r['failed'], $r['dash_fixes'], $r['unverified'] ) );
				}
				/** Row counts and last sync times. */
				public function status(): void {
					foreach ( ( new Bills_Sync() )->status() as $k => $v ) {
						\WP_CLI::log( str_pad( $k, 22 ) . $v );
					}
				}
			} );
		}
	}

	private function log( string $m ): void {
		( $this->log )( $m );
	}

	/* ------------------------------------------------------------------ schema */

	public function ensure_schema(): void {
		$tables = [
			'bills' => "CREATE TABLE IF NOT EXISTS bills (
				id INT UNSIGNED NOT NULL AUTO_INCREMENT,
				session_code VARCHAR(6) NOT NULL,
				parliament TINYINT UNSIGNED NOT NULL,
				session TINYINT UNSIGNED NOT NULL,
				number VARCHAR(16) NOT NULL,
				slug VARCHAR(40) NOT NULL,
				legisinfo_id INT UNSIGNED NULL,
				op_bill_id INT NULL,
				chamber CHAR(1) NULL,
				bill_type VARCHAR(40) NULL,
				is_government TINYINT(1) NOT NULL DEFAULT 0,
				title_long TEXT NULL,
				title_short VARCHAR(600) NULL,
				sponsor_name VARCHAR(200) NULL,
				sponsor_politician_id INT NULL,
				sponsor_party_id INT NULL,
				sponsor_role VARCHAR(400) NULL,
				status VARCHAR(300) NULL,
				major_stage VARCHAR(40) NULL,
				outcome ENUM('law','defeated','died','not_proceeded','active','pro_forma','unknown') NOT NULL DEFAULT 'unknown',
				introduced DATE NULL,
				house_1r DATE NULL, house_2r DATE NULL, house_3r DATE NULL,
				senate_1r DATE NULL, senate_2r DATE NULL, senate_3r DATE NULL,
				royal_assent DATE NULL,
				statute_year SMALLINT UNSIGNED NULL,
				statute_chapter SMALLINT UNSIGNED NULL,
				latest_event_at DATETIME NULL,
				summary_legisinfo MEDIUMTEXT NULL,
				has_text TINYINT(1) NOT NULL DEFAULT 0,
				text_words INT UNSIGNED NULL,
				source_fetched_at DATETIME NULL,
				synced_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY uq_session_number (session_code, number),
				UNIQUE KEY uq_slug (slug),
				UNIQUE KEY uq_legisinfo (legisinfo_id),
				UNIQUE KEY uq_op (op_bill_id),
				KEY idx_sponsor (sponsor_politician_id),
				KEY idx_sponsor_party (sponsor_party_id),
				KEY idx_outcome (outcome, introduced),
				KEY idx_introduced (introduced),
				FULLTEXT KEY ft_titles (title_long, title_short, summary_legisinfo)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_texts' => "CREATE TABLE IF NOT EXISTS bill_texts (
				bill_id INT UNSIGNED NOT NULL,
				docid INT NOT NULL,
				version_created DATETIME NULL,
				text_en LONGTEXT NULL,
				text_fr LONGTEXT NULL,
				summary_en MEDIUMTEXT NULL,
				summary_fr MEDIUMTEXT NULL,
				synced_at DATETIME NOT NULL,
				PRIMARY KEY (bill_id),
				FULLTEXT KEY ft_text_en (text_en),
				FULLTEXT KEY ft_summary_en (summary_en)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'politicians' => "CREATE TABLE IF NOT EXISTS politicians (
				politician_id INT NOT NULL,
				name VARCHAR(200) NOT NULL,
				current_name VARCHAR(200) NULL,
				slug VARCHAR(120) NULL,
				PRIMARY KEY (politician_id),
				KEY idx_name (name),
				KEY idx_current_name (current_name)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'parties' => "CREATE TABLE IF NOT EXISTS parties (
				party_id INT NOT NULL,
				name_en VARCHAR(200) NULL,
				short_en VARCHAR(100) NULL,
				PRIMARY KEY (party_id)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_votes' => "CREATE TABLE IF NOT EXISTS bill_votes (
				id INT NOT NULL,
				bill_id INT UNSIGNED NULL,
				session_code VARCHAR(6) NOT NULL,
				vote_number INT NOT NULL,
				vote_date DATE NOT NULL,
				description_en TEXT NULL,
				result CHAR(1) NOT NULL,
				yea SMALLINT NOT NULL,
				nay SMALLINT NOT NULL,
				paired SMALLINT NOT NULL,
				vote_type VARCHAR(30) NOT NULL DEFAULT 'other',
				on_bill TINYINT(1) NOT NULL DEFAULT 0,
				synced_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY idx_bill (bill_id, vote_date),
				KEY idx_date (vote_date),
				KEY idx_type (vote_type)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_member_votes' => "CREATE TABLE IF NOT EXISTS bill_member_votes (
				vote_id INT NOT NULL,
				politician_id INT NOT NULL,
				member_id INT NOT NULL,
				party_id INT NULL,
				vote CHAR(1) NOT NULL,
				dissent TINYINT(1) NOT NULL DEFAULT 0,
				PRIMARY KEY (vote_id, politician_id),
				KEY idx_politician (politician_id, vote_id)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_party_votes' => "CREATE TABLE IF NOT EXISTS bill_party_votes (
				vote_id INT NOT NULL,
				party_id INT NOT NULL,
				vote CHAR(1) NOT NULL,
				disagreement DOUBLE NULL,
				PRIMARY KEY (vote_id, party_id)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_debates' => "CREATE TABLE IF NOT EXISTS bill_debates (
				link_id INT NOT NULL,
				bill_id INT UNSIGNED NOT NULL,
				statement_id INT NOT NULL,
				spoken_at DATETIME NULL,
				doc_type CHAR(1) NULL,
				stage VARCHAR(20) NULL,
				politician_id INT NULL,
				party_id INT NULL,
				who VARCHAR(300) NULL,
				heading VARCHAR(500) NULL,
				wordcount INT NULL,
				hansard_path VARCHAR(200) NULL,
				PRIMARY KEY (link_id),
				KEY idx_bill (bill_id, spoken_at),
				KEY idx_politician (politician_id),
				KEY idx_statement (statement_id)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_acts_amended' => "CREATE TABLE IF NOT EXISTS bill_acts_amended (
				bill_id INT UNSIGNED NOT NULL,
				act VARCHAR(300) NOT NULL,
				PRIMARY KEY (bill_id, act),
				KEY idx_act (act)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_tags' => "CREATE TABLE IF NOT EXISTS bill_tags (
				bill_id INT UNSIGNED NOT NULL,
				kind VARCHAR(20) NOT NULL,
				tag VARCHAR(100) NOT NULL,
				source ENUM('rule','ai','human') NOT NULL DEFAULT 'rule',
				PRIMARY KEY (bill_id, kind, tag),
				KEY idx_tag (kind, tag)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_insights' => "CREATE TABLE IF NOT EXISTS bill_insights (
				bill_id INT UNSIGNED NOT NULL,
				imm_stance ENUM('expands','restricts','mixed','procedural','unrelated') NULL,
				imm_direction ENUM('increase','decrease','both','none') NULL,
				imm_evidence TEXT NULL,
				imm_method ENUM('rule','ai','human') NULL,
				imm_reviewed TINYINT(1) NOT NULL DEFAULT 0,
				imm_reviewed_at DATETIME NULL,
				imm_reviewed_by INT UNSIGNED NULL,
				imm_reviewer VARCHAR(100) NULL,
				imm_review_note VARCHAR(500) NULL,
				imm_ai_stance ENUM('expands','restricts','mixed','procedural','unrelated') NULL,
				imm_ai_direction ENUM('increase','decrease','both','none') NULL,
				ai_summary TEXT NULL,
				ai_intent TEXT NULL,
				ai_changes TEXT NULL,
				ai_debate TEXT NULL,
				ai_model VARCHAR(60) NULL,
				ai_prompt_version VARCHAR(20) NULL,
				ai_input_hash CHAR(40) NULL,
				ai_at DATETIME NULL,
				PRIMARY KEY (bill_id),
				KEY idx_imm (imm_stance, imm_direction),
				FULLTEXT KEY ft_ai (ai_summary, ai_intent, ai_changes, ai_debate)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'bill_label_reviews' => "CREATE TABLE IF NOT EXISTS bill_label_reviews (
				id INT UNSIGNED NOT NULL AUTO_INCREMENT,
				bill_id INT UNSIGNED NOT NULL,
				decision VARCHAR(10) NOT NULL,
				old_stance VARCHAR(12) NULL,
				old_direction VARCHAR(12) NULL,
				new_stance VARCHAR(12) NULL,
				new_direction VARCHAR(12) NULL,
				note VARCHAR(500) NULL,
				reviewer_id INT UNSIGNED NOT NULL,
				reviewer VARCHAR(100) NOT NULL,
				at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY idx_bill (bill_id, at)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",

			'sync_state' => "CREATE TABLE IF NOT EXISTS sync_state (
				k VARCHAR(60) NOT NULL,
				v TEXT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (k)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
		];
		foreach ( $tables as $name => $sql ) {
			$this->dst->exec( $sql );
		}
		$migrations = [
			[ 'politicians', 'current_name', 'ALTER TABLE politicians ADD COLUMN current_name VARCHAR(200) NULL AFTER name, ADD KEY idx_current_name (current_name)' ],
			[ 'bills', 'sponsor_party_id', 'ALTER TABLE bills ADD COLUMN sponsor_party_id INT NULL AFTER sponsor_politician_id, ADD KEY idx_sponsor_party (sponsor_party_id)' ],
			[ 'bill_insights', 'imm_reviewed_by', 'ALTER TABLE bill_insights ADD COLUMN imm_reviewed_by INT UNSIGNED NULL AFTER imm_reviewed_at' ],
			[ 'bill_insights', 'imm_reviewer', 'ALTER TABLE bill_insights ADD COLUMN imm_reviewer VARCHAR(100) NULL AFTER imm_reviewed_by' ],
			[ 'bill_insights', 'imm_review_note', 'ALTER TABLE bill_insights ADD COLUMN imm_review_note VARCHAR(500) NULL AFTER imm_reviewer' ],
			[ 'bill_insights', 'imm_ai_stance', "ALTER TABLE bill_insights ADD COLUMN imm_ai_stance ENUM('expands','restricts','mixed','procedural','unrelated') NULL AFTER imm_review_note" ],
			[ 'bill_insights', 'imm_ai_direction', "ALTER TABLE bill_insights ADD COLUMN imm_ai_direction ENUM('increase','decrease','both','none') NULL AFTER imm_ai_stance" ],
		];
		$check = $this->dst->prepare( 'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?' );
		foreach ( $migrations as [ $table, $col, $alter ] ) {
			$check->execute( [ $table, $col ] );
			if ( ! (int) $check->fetchColumn() ) {
				$this->dst->exec( $alter );
			}
		}
		$this->log( 'Schema: ' . count( $tables ) . ' tables present.' );
	}

	/* ------------------------------------------------------------------ helpers */

	private function state( string $k, ?string $default = null ): ?string {
		$st = $this->dst->prepare( 'SELECT v FROM sync_state WHERE k=?' );
		$st->execute( [ $k ] );
		$v = $st->fetchColumn();
		return false === $v ? $default : (string) $v;
	}

	private function set_state( string $k, string $v ): void {
		$st = $this->dst->prepare( 'INSERT INTO sync_state (k,v,updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE v=VALUES(v), updated_at=VALUES(updated_at)' );
		$st->execute( [ $k, $v ] );
	}

	/**
	 * Multi-row INSERT … ON DUPLICATE KEY UPDATE of every non-key column.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @param list<string>              $keys Columns not updated on duplicate.
	 */
	private function upsert( string $table, array $rows, array $keys ): int {
		if ( ! $rows ) {
			return 0;
		}
		$cols   = array_keys( $rows[0] );
		$ph     = '(' . implode( ',', array_fill( 0, count( $cols ), '?' ) ) . ')';
		$update = [];
		foreach ( $cols as $c ) {
			if ( ! in_array( $c, $keys, true ) ) {
				$update[] = "`$c`=VALUES(`$c`)";
			}
		}
		$sql  = "INSERT INTO `$table` (`" . implode( '`,`', $cols ) . '`) VALUES ' . implode( ',', array_fill( 0, count( $rows ), $ph ) );
		$sql .= $update ? ' ON DUPLICATE KEY UPDATE ' . implode( ',', $update ) : '';
		$vals = [];
		foreach ( $rows as $r ) {
			foreach ( $cols as $c ) {
				$vals[] = $r[ $c ];
			}
		}
		$this->dst->prepare( $sql )->execute( $vals );
		return count( $rows );
	}

	/**
	 * Page through a source query by an integer key. $sql must contain "{after}" in its WHERE and "ORDER BY <key>",
	 * and select the key as $key_col.
	 *
	 * @param callable(list<array<string,mixed>>):void $each
	 */
	private function page( string $sql, string $key_col, int $after, callable $each, int $size = self::PAGE ): int {
		$n = 0;
		for ( ;; ) {
			$rows = $this->src->select( str_replace( '{after}', (string) $after, $sql ) . ' LIMIT ' . (int) $size );
			if ( ! $rows ) {
				break;
			}
			$each( $rows );
			$n    += count( $rows );
			$after = (int) end( $rows )[ $key_col ];
			if ( count( $rows ) < $size ) {
				break;
			}
		}
		return $n;
	}

	private static function d( $v ): ?string {
		return $v ? substr( (string) $v, 0, 10 ) : null;
	}

	/* ------------------------------------------------------------------ run */

	/** @param list<string> $only */
	public function run( array $only = [] ): void {
		$steps = [ 'lookups', 'bills', 'texts', 'votes', 'member_votes', 'party_votes', 'debates', 'derive' ];
		foreach ( $steps as $step ) {
			if ( $only && ! in_array( $step, $only, true ) && 'lookups' !== $step ) {
				continue;
			}
			$t = microtime( true );
			$n = $this->{ 'sync_' . $step }();
			$this->set_state( 'last_' . $step, gmdate( 'Y-m-d H:i:s' ) . ' rows=' . $n );
			$this->log( sprintf( '%-13s %8s rows  %5.1fs', $step, number_format( $n ), microtime( true ) - $t ) );
		}
		$this->set_state( 'last_sync', gmdate( 'Y-m-d H:i:s' ) );
		if ( class_exists( Data_Versions::class ) ) {
			Data_Versions::bump( 'bills', [ Bills_DB::ALIAS . '.%' ], 'bills sync' );
		}
	}

	private function sync_lookups(): int {
		$n  = $this->page( 'SELECT id, name, slug FROM op_core_politician WHERE id > {after} ORDER BY id', 'id', 0, function ( $rows ) {
			$this->upsert( 'politicians', array_map( static fn( $r ) => [ 'politician_id' => (int) $r['id'], 'name' => $r['name'], 'slug' => $r['slug'] ], $rows ), [ 'politician_id' ] );
		} );
		$n += $this->page( 'SELECT id, name_en, short_name_en FROM op_core_party WHERE id > {after} ORDER BY id', 'id', 0, function ( $rows ) {
			$this->upsert( 'parties', array_map( static fn( $r ) => [ 'party_id' => (int) $r['id'], 'name_en' => $r['name_en'], 'short_en' => $r['short_name_en'] ], $rows ), [ 'party_id' ] );
		} );
		return $n + $this->current_names();
	}

	/**
	 * openparliament keeps the name an MP was first elected under (e.g. "Michelle Rempel"); govdata's MP pages carry
	 * the current one ("Michelle Rempel Garner") with op_politician_id. Copy it so searches find either.
	 */
	private function current_names(): int {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT p.post_title AS name, m.meta_value AS pid FROM {$wpdb->posts} p
			JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'op_politician_id'
			WHERE p.post_type = 'member-parliament' AND p.post_status = 'publish' AND m.meta_value REGEXP '^[0-9]+$'", ARRAY_A );
		$st = $this->dst->prepare( 'UPDATE politicians SET current_name = ? WHERE politician_id = ?' );
		$n  = 0;
		foreach ( (array) $rows as $r ) {
			$name = trim( wp_strip_all_tags( html_entity_decode( (string) $r['name'], ENT_QUOTES ) ) );
			if ( '' !== $name ) {
				$st->execute( [ $name, (int) $r['pid'] ] );
				$n += $st->rowCount();
			}
		}
		return $n;
	}

	/** Bills: full upsert every run (about 7,200 rows); LEGISinfo first, then openparliament-only bills. */
	private function sync_bills(): int {
		$now = gmdate( 'Y-m-d H:i:s' );
		$sql = "SELECT p.legisinfo_id, p.parliament, p.session, p.number_code, p.is_government, p.long_title_en, p.short_title_en,
				p.status_en, p.sponsor_name, p.sponsor_title_en, p.originating_chamber, p.house_1r, p.house_2r, p.house_3r,
				p.senate_1r, p.senate_2r, p.senate_3r, p.royal_assent, p.statute_year, p.statute_chapter, p.latest_event_at, p.fetched_at,
				JSON_UNQUOTE(JSON_EXTRACT(p.raw_json,'$.BillDocumentTypeNameEn')) AS bill_type,
				JSON_UNQUOTE(JSON_EXTRACT(p.raw_json,'$.LatestCompletedMajorStageNameEn')) AS major_stage,
				JSON_UNQUOTE(JSON_EXTRACT(p.raw_json,'$.ShortLegislativeSummaryEn')) AS short_summary,
				JSON_EXTRACT(p.raw_json,'$.IsSessionOngoing') AS ongoing,
				JSON_EXTRACT(p.raw_json,'$.IsProForma') AS pro_forma,
				b.id AS op_id, b.status_code AS op_status, b.sponsor_politician_id, b.introduced AS op_introduced
			FROM parl_bills p LEFT JOIN op_bills_bill b ON b.legisinfo_id = p.legisinfo_id
			WHERE p.legisinfo_id > {after} ORDER BY p.legisinfo_id";
		$n = $this->page( $sql, 'legisinfo_id', 0, function ( $rows ) use ( $now ) {
			$out = [];
			foreach ( $rows as $r ) {
				$num   = (string) $r['number_code'];
				$sess  = (int) $r['parliament'] . '-' . (int) $r['session'];
				$btype = $r['bill_type'] ?: null;
				$out[] = [
					'session_code'          => $sess,
					'parliament'            => (int) $r['parliament'],
					'session'               => (int) $r['session'],
					'number'                => $num,
					'slug'                  => $sess . '/' . strtolower( $num ),
					'legisinfo_id'          => (int) $r['legisinfo_id'],
					'op_bill_id'            => null !== $r['op_id'] ? (int) $r['op_id'] : null,
					'chamber'               => 0 === stripos( $num, 'S-' ) ? 'S' : 'C',
					'bill_type'             => $btype,
					'is_government'         => self::is_government_type( $btype ),
					'title_long'            => $r['long_title_en'],
					'title_short'           => $r['short_title_en'] ?: null,
					'sponsor_name'          => $r['sponsor_name'],
					'sponsor_politician_id' => null !== $r['sponsor_politician_id'] ? (int) $r['sponsor_politician_id'] : null,
					'sponsor_role'          => $r['sponsor_title_en'],
					'status'                => $r['status_en'],
					'major_stage'           => $r['major_stage'] ?: null,
					'outcome'               => self::outcome( $r['royal_assent'], (string) $r['op_status'], 'true' === (string) $r['ongoing'], 'true' === (string) $r['pro_forma'], (string) $r['status_en'] ),
					'introduced'            => self::d( $r['house_1r'] ?: ( $r['senate_1r'] ?: $r['op_introduced'] ) ),
					'house_1r'              => self::d( $r['house_1r'] ),
					'house_2r'              => self::d( $r['house_2r'] ),
					'house_3r'              => self::d( $r['house_3r'] ),
					'senate_1r'             => self::d( $r['senate_1r'] ),
					'senate_2r'             => self::d( $r['senate_2r'] ),
					'senate_3r'             => self::d( $r['senate_3r'] ),
					'royal_assent'          => self::d( $r['royal_assent'] ),
					'statute_year'          => $r['statute_year'] ? (int) $r['statute_year'] : null,
					'statute_chapter'       => $r['statute_chapter'] ? (int) $r['statute_chapter'] : null,
					'latest_event_at'       => $r['latest_event_at'],
					'summary_legisinfo'     => ( $r['short_summary'] && 'null' !== $r['short_summary'] ) ? trim( wp_strip_all_tags( (string) $r['short_summary'] ) ) : null,
					'source_fetched_at'     => $r['fetched_at'],
					'synced_at'             => $now,
				];
			}
			$this->upsert( 'bills', $out, [ 'session_code', 'number' ] );
		}, 1000 );

		// openparliament bills LEGISinfo does not have (mostly early 2000s).
		$n += $this->page( "SELECT id, session_id, number, name_en, short_title_en, privatemember, law, introduced, status_code, sponsor_politician_id, institution
			FROM op_bills_bill WHERE legisinfo_id IS NULL AND id > {after} ORDER BY id", 'id', 0, function ( $rows ) use ( $now ) {
			$out = [];
			foreach ( $rows as $r ) {
				[ $parl, $sess ] = array_map( 'intval', explode( '-', (string) $r['session_id'] ) + [ 0, 0 ] );
				$btype           = $r['privatemember'] ? 'Private Member’s Bill' : null;
				$out[]           = [
					'session_code' => (string) $r['session_id'], 'parliament' => $parl, 'session' => $sess,
					'number' => (string) $r['number'], 'slug' => $r['session_id'] . '/' . strtolower( (string) $r['number'] ),
					'legisinfo_id' => null, 'op_bill_id' => (int) $r['id'], 'chamber' => (string) $r['institution'] ?: null,
					'bill_type' => $btype, 'is_government' => self::is_government_type( $btype ),
					'title_long' => $r['name_en'], 'title_short' => $r['short_title_en'] ?: null,
					'sponsor_name' => null, 'sponsor_politician_id' => $r['sponsor_politician_id'] ? (int) $r['sponsor_politician_id'] : null,
					'sponsor_role' => null, 'status' => $r['status_code'], 'major_stage' => null,
					'outcome' => $r['law'] ? 'law' : self::outcome( null, (string) $r['status_code'], false, false, '' ),
					'introduced' => self::d( $r['introduced'] ), 'house_1r' => null, 'house_2r' => null, 'house_3r' => null,
					'senate_1r' => null, 'senate_2r' => null, 'senate_3r' => null, 'royal_assent' => null,
					'statute_year' => null, 'statute_chapter' => null, 'latest_event_at' => null, 'summary_legisinfo' => null,
					'source_fetched_at' => null, 'synced_at' => $now,
				];
			}
			$this->upsert( 'bills', $out, [ 'session_code', 'number' ] );
		}, 1000 );
		return $n;
	}

	private static function is_government_type( ?string $bill_type ): int {
		return ( null !== $bill_type && false !== stripos( $bill_type, 'Government' ) ) ? 1 : 0;
	}

	private static function outcome( $royal_assent, string $op_status, bool $ongoing, bool $pro_forma, string $status ): string {
		if ( $royal_assent || 'RoyalAssentGiven' === $op_status ) {
			return 'law';
		}
		if ( $pro_forma || 'ProForma' === $op_status ) {
			return 'pro_forma';
		}
		if ( 'BillDefeated' === $op_status || false !== stripos( $status, 'defeated' ) ) {
			return 'defeated';
		}
		if ( 'WillNotBeProceededWith' === $op_status || false !== stripos( $status, 'not be proceeded' ) ) {
			return 'not_proceeded';
		}
		if ( $ongoing ) {
			return 'active';
		}
		return '' === $op_status && '' === $status ? 'unknown' : 'died';
	}

	/** op bill id => our bill id. */
	private function op_map(): array {
		$m = [];
		foreach ( $this->dst->query( 'SELECT id, op_bill_id FROM bills WHERE op_bill_id IS NOT NULL' ) as $r ) {
			$m[ (int) $r['op_bill_id'] ] = (int) $r['id'];
		}
		return $m;
	}

	/** Latest text per bill; only bills whose latest document changed are copied. */
	private function sync_texts(): int {
		$map  = $this->op_map();
		$have = [];
		foreach ( $this->dst->query( 'SELECT bill_id, docid FROM bill_texts' ) as $r ) {
			$have[ (int) $r['bill_id'] ] = (int) $r['docid'];
		}
		// Latest version per bill: list ids first (small), then fetch changed ones a few at a time.
		$latest = [];
		$this->page( 'SELECT t.id, t.bill_id, t.docid, t.created FROM op_bills_billtext t WHERE t.id > {after} ORDER BY t.id', 'id', 0, function ( $rows ) use ( &$latest ) {
			foreach ( $rows as $r ) {
				$b = (int) $r['bill_id'];
				if ( ! isset( $latest[ $b ] ) || $r['created'] > $latest[ $b ]['created'] || ( $r['created'] === $latest[ $b ]['created'] && (int) $r['id'] > $latest[ $b ]['id'] ) ) {
					$latest[ $b ] = [ 'id' => (int) $r['id'], 'docid' => (int) $r['docid'], 'created' => $r['created'] ];
				}
			}
		} );
		$todo = [];
		foreach ( $latest as $op => $v ) {
			if ( isset( $map[ $op ] ) && ( $have[ $map[ $op ] ] ?? null ) !== $v['docid'] ) {
				$todo[] = $v['id'];
			}
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$n   = 0;
		foreach ( array_chunk( $todo, 5 ) as $ids ) {
			$rows = $this->src->select( 'SELECT bill_id, docid, created, text_en, text_fr, summary_en, summary_fr FROM op_bills_billtext WHERE id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')' );
			$out  = [];
			foreach ( $rows as $r ) {
				$out[] = [
					'bill_id' => $map[ (int) $r['bill_id'] ], 'docid' => (int) $r['docid'], 'version_created' => $r['created'],
					'text_en' => $r['text_en'], 'text_fr' => $r['text_fr'] ?: null,
					'summary_en' => $r['summary_en'] ?: null, 'summary_fr' => $r['summary_fr'] ?: null, 'synced_at' => $now,
				];
			}
			foreach ( $out as $row ) { // one row per statement: a budget bill alone can be several MB
				$n += $this->upsert( 'bill_texts', [ $row ], [ 'bill_id' ] );
			}
			if ( 0 === $n % 500 ) {
				$this->log( "  texts: $n / " . count( $todo ) );
			}
		}
		$this->dst->exec( "UPDATE bills b JOIN bill_texts t ON t.bill_id=b.id SET b.has_text=1,
			b.text_words = ROUND((CHAR_LENGTH(t.text_en) - CHAR_LENGTH(REPLACE(t.text_en,' ','')))+1)" );
		return $n;
	}

	/** House recorded votes on bills; new ones appended, all re-typed. */
	private function sync_votes(): int {
		$map   = $this->op_map();
		$after = (int) $this->dst->query( 'SELECT COALESCE(MAX(id),0) FROM bill_votes' )->fetchColumn();
		$now   = gmdate( 'Y-m-d H:i:s' );
		return $this->page( 'SELECT id, bill_id, session_id, number, date, description_en, result, yea_total, nay_total, paired_total
			FROM op_bills_votequestion WHERE bill_id IS NOT NULL AND id > {after} ORDER BY id', 'id', $after, function ( $rows ) use ( $map, $now ) {
			$out = [];
			foreach ( $rows as $r ) {
				$type  = self::vote_type( (string) $r['description_en'] );
				$out[] = [
					'id' => (int) $r['id'], 'bill_id' => $map[ (int) $r['bill_id'] ] ?? null, 'session_code' => $r['session_id'],
					'vote_number' => (int) $r['number'], 'vote_date' => $r['date'], 'description_en' => $r['description_en'],
					'result' => $r['result'], 'yea' => (int) $r['yea_total'], 'nay' => (int) $r['nay_total'], 'paired' => (int) $r['paired_total'],
					'vote_type' => $type, 'on_bill' => in_array( $type, [ 'second_reading', 'third_reading', 'report_concurrence', 'senate_amendments' ], true ) ? 1 : 0,
					'synced_at' => $now,
				];
			}
			$this->upsert( 'bill_votes', $out, [ 'id' ] );
		}, 1000 );
	}

	/**
	 * What a recorded division was about, from its wording. Order matters: amendments to a reading motion mention
	 * the reading too, so they are checked first.
	 */
	public static function vote_type( string $d ): string {
		$s = strtolower( preg_replace( '/\s+/', ' ', $d ) );
		$checks = [
			'previous_question'  => '/this question be now put|previous question/',
			'time_allocation'    => '/time allocation|not more than (one|\w+) further (sitting )?(day|hours)|be allotted to the consideration/',
			'senate_amendments'  => '/senate amendment|amendments? (numbered .* )?made by the senate|message be sent to the senate|respecting senate amendments/',
			'subamendment'       => '/sub-?amendment/',
			'amendment'          => '/that the motion be amended|\(amendment\)|reasoned amendment|decline to give (second|third) reading|be not now read|hoist/',
			'report_amendment'   => '/report stage amendment|\(motion \d+\)|be amended by (deleting|replacing|adding|inserting|restoring)|restor(e|ing) clause|in clause \d+, be amended|be amended in clause/',
			'report_concurrence' => '/concurred in at (the )?report stage|concurrence at report stage|report stage.*concurr|be concurred in/',
			'third_reading'      => '/read a third time|3rd reading|third reading/',
			'second_reading'     => '/read a second time|2nd reading|second reading|referred to .*committee before second reading/',
			'committee_report'   => '/report of the standing committee|committee report/',
		];
		foreach ( $checks as $type => $re ) {
			if ( preg_match( $re, $s ) ) {
				return $type;
			}
		}
		return 'other';
	}

	private function sync_member_votes(): int {
		$after = (int) $this->state( 'member_votes_after', '0' );
		$party = [];
		foreach ( $this->src->select( 'SELECT id, party_id FROM op_core_electedmember' ) as $r ) {
			$party[ (int) $r['id'] ] = (int) $r['party_id'];
		}
		$max = $after;
		$n   = $this->page( 'SELECT mv.id, mv.votequestion_id, mv.politician_id, mv.member_id, mv.vote, mv.dissent
			FROM op_bills_membervote mv JOIN op_bills_votequestion v ON v.id = mv.votequestion_id
			WHERE v.bill_id IS NOT NULL AND mv.id > {after} ORDER BY mv.id', 'id', $after, function ( $rows ) use ( $party, &$max ) {
			$out = [];
			foreach ( $rows as $r ) {
				$out[] = [
					'vote_id' => (int) $r['votequestion_id'], 'politician_id' => (int) $r['politician_id'], 'member_id' => (int) $r['member_id'],
					'party_id' => $party[ (int) $r['member_id'] ] ?? null, 'vote' => $r['vote'], 'dissent' => (int) $r['dissent'],
				];
				$max   = max( $max, (int) $r['id'] );
			}
			$this->upsert( 'bill_member_votes', $out, [ 'vote_id', 'politician_id' ] );
		}, 10000 );
		$this->set_state( 'member_votes_after', (string) $max );
		return $n;
	}

	private function sync_party_votes(): int {
		$after = (int) $this->state( 'party_votes_after', '0' );
		$max   = $after;
		$n     = $this->page( 'SELECT pv.id, pv.votequestion_id, pv.party_id, pv.vote, pv.disagreement
			FROM op_bills_partyvote pv JOIN op_bills_votequestion v ON v.id = pv.votequestion_id
			WHERE v.bill_id IS NOT NULL AND pv.id > {after} ORDER BY pv.id', 'id', $after, function ( $rows ) use ( &$max ) {
			$this->upsert( 'bill_party_votes', array_map( static fn( $r ) => [
				'vote_id' => (int) $r['votequestion_id'], 'party_id' => (int) $r['party_id'], 'vote' => $r['vote'],
				'disagreement' => null !== $r['disagreement'] ? (float) $r['disagreement'] : null,
			], $rows ), [ 'vote_id', 'party_id' ] );
			$max = max( $max, (int) end( $rows )['id'] );
		}, 10000 );
		$this->set_state( 'party_votes_after', (string) $max );
		return $n;
	}

	/** Links from speeches to bills (not the speech text), with a path on hansard.govdata.ca. */
	private function sync_debates(): int {
		$map   = $this->op_map();
		$after = (int) $this->state( 'debates_after', '0' );
		$party = [];
		foreach ( $this->src->select( 'SELECT id, party_id FROM op_core_electedmember' ) as $r ) {
			$party[ (int) $r['id'] ] = (int) $r['party_id'];
		}
		$cslug = [];
		foreach ( $this->src->select( 'SELECT m.evidence_id, m.number, m.session_id, c.slug FROM op_committees_committeemeeting m JOIN op_committees_committee c ON c.id = m.committee_id WHERE m.evidence_id IS NOT NULL' ) as $r ) {
			$cslug[ (int) $r['evidence_id'] ] = 'committee/' . self::hs_slug( (string) $r['slug'] ) . '/' . ( $r['session_id'] ?: 'x' ) . '-' . $r['number'];
		}
		$max = $after;
		$n   = $this->page( 'SELECT sb.id, sb.bill_id, sb.statement_id, s.time, s.member_id, s.politician_id, s.who_en, s.h2_en, s.h3_en,
				s.wordcount, s.bill_debated_id, s.bill_debate_stage, s.document_id, d.document_type, d.date, d.session_id AS doc_session
			FROM op_hansards_statement_bills sb JOIN op_hansards_statement s ON s.id = sb.statement_id
			JOIN op_hansards_document d ON d.id = s.document_id
			WHERE sb.id > {after} ORDER BY sb.id', 'id', $after, function ( $rows ) use ( $map, $party, $cslug, &$max ) {
			$out = [];
			foreach ( $rows as $r ) {
				$max = max( $max, (int) $r['id'] );
				if ( ! isset( $map[ (int) $r['bill_id'] ] ) ) {
					continue;
				}
				if ( 'D' === $r['document_type'] ) {
					$path = $r['date'] ? 'house/' . $r['date'] : null;
				} else {
					$path = $cslug[ (int) $r['document_id'] ] ?? null;
				}
				$out[] = [
					'link_id' => (int) $r['id'], 'bill_id' => $map[ (int) $r['bill_id'] ], 'statement_id' => (int) $r['statement_id'],
					'spoken_at' => $r['time'], 'doc_type' => $r['document_type'],
					'stage' => ( (int) $r['bill_debated_id'] === (int) $r['bill_id'] ) ? $r['bill_debate_stage'] : null,
					'politician_id' => $r['politician_id'] ? (int) $r['politician_id'] : null,
					'party_id' => $r['member_id'] ? ( $party[ (int) $r['member_id'] ] ?? null ) : null,
					'who' => mb_substr( (string) $r['who_en'], 0, 300 ) ?: null,
					'heading' => mb_substr( trim( (string) ( $r['h3_en'] ?: $r['h2_en'] ) ), 0, 500 ) ?: null,
					'wordcount' => null !== $r['wordcount'] ? (int) $r['wordcount'] : null,
					'hansard_path' => $path ? $path . '#s' . (int) $r['statement_id'] : null,
				];
			}
			$this->upsert( 'bill_debates', $out, [ 'link_id' ] );
		}, 5000 );
		$this->set_state( 'debates_after', (string) $max );
		return $n;
	}

	/** Same rule as hansard-site build_site.py slugify(). */
	private static function hs_slug( string $s ): string {
		$s = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ), '-' );
		return '' === $s ? 'committee' : $s;
	}

	/* ------------------------------------------------------------------ derived (rules, no AI) */

	private function sync_derive(): int {
		// Re-type every vote (rules may have improved since the vote was copied).
		$n = 0;
		foreach ( $this->dst->query( 'SELECT id, description_en, vote_type FROM bill_votes' )->fetchAll() as $r ) {
			$t = self::vote_type( (string) $r['description_en'] );
			if ( $t !== $r['vote_type'] ) {
				$this->dst->prepare( 'UPDATE bill_votes SET vote_type=?, on_bill=? WHERE id=?' )
					->execute( [ $t, in_array( $t, [ 'second_reading', 'third_reading', 'report_concurrence', 'senate_amendments' ], true ) ? 1 : 0, $r['id'] ] );
				++$n;
			}
		}
		// Acts amended, from the long title.
		$this->dst->exec( 'DELETE FROM bill_acts_amended' );
		$rows = [];
		foreach ( $this->dst->query( 'SELECT id, title_long FROM bills WHERE title_long IS NOT NULL' ) as $r ) {
			foreach ( self::acts_amended( (string) $r['title_long'] ) as $act ) {
				$rows[] = [ 'bill_id' => (int) $r['id'], 'act' => $act ];
				if ( count( $rows ) >= 1000 ) {
					$n   += $this->upsert( 'bill_acts_amended', $rows, [ 'bill_id', 'act' ] );
					$rows = [];
				}
			}
		}
		$n += $this->upsert( 'bill_acts_amended', $rows, [ 'bill_id', 'act' ] );
		return $n + $this->sync_sponsor_parties() + $this->tag_by_rules();
	}

	/**
	 * Set bills.sponsor_party_id from op_core_electedmember using the membership covering the bill's introduced date,
	 * or the membership that ended last before it. Updates only rows whose value changes.
	 */
	private function sync_sponsor_parties(): int {
		$members = [];
		foreach ( $this->src->select( 'SELECT politician_id, party_id, start_date, end_date FROM op_core_electedmember WHERE politician_id IS NOT NULL AND party_id IS NOT NULL' ) as $r ) {
			$members[ (int) $r['politician_id'] ][] = [
				'party_id' => (int) $r['party_id'],
				'start'    => self::d( $r['start_date'] ),
				'end'      => self::d( $r['end_date'] ),
			];
		}

		$upd = $this->dst->prepare( 'UPDATE bills SET sponsor_party_id = ? WHERE id = ?' );
		$n   = 0;
		foreach ( $this->dst->query( 'SELECT id, sponsor_politician_id, introduced, sponsor_party_id FROM bills WHERE sponsor_politician_id IS NOT NULL AND introduced IS NOT NULL' ) as $r ) {
			$pid   = (int) $r['sponsor_politician_id'];
			$intro = (string) $r['introduced'];
			$party = null;

			if ( ! empty( $members[ $pid ] ) ) {
				$best_cover = null;
				$best_prev  = null;
				foreach ( $members[ $pid ] as $m ) {
					if ( null !== $m['start'] && $m['start'] <= $intro && ( null === $m['end'] || $m['end'] >= $intro ) ) {
						if ( null === $best_cover || $m['start'] > $best_cover['start'] ) {
							$best_cover = $m;
						}
					} elseif ( null !== $m['end'] && $m['end'] < $intro ) {
						if ( null === $best_prev || $m['end'] > $best_prev['end'] || ( $m['end'] === $best_prev['end'] && (string) $m['start'] > (string) $best_prev['start'] ) ) {
							$best_prev = $m;
						}
					}
				}
				if ( null !== $best_cover ) {
					$party = $best_cover['party_id'];
				} elseif ( null !== $best_prev ) {
					$party = $best_prev['party_id'];
				}
			}

			$cur = null !== $r['sponsor_party_id'] ? (int) $r['sponsor_party_id'] : null;
			if ( $party !== $cur ) {
				$upd->execute( [ $party, (int) $r['id'] ] );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Rule-based topic tags (source 'rule'); AI and human tags are never touched. Immigration: the bill amends an
	 * immigration or citizenship Act, or its title or LEGISinfo summary is about immigration, refugees, citizenship,
	 * asylum, deportation or temporary foreign workers.
	 */
	private function tag_by_rules(): int {
		$this->dst->exec( "DELETE FROM bill_tags WHERE source='rule' AND kind='topic' AND tag='immigration'" );
		$acts = "'Immigration and Refugee Protection Act','Citizenship Act','Immigration Act','Department of Citizenship and Immigration Act',"
			. "'Balanced Refugee Reform Act','Protecting Canada''s Immigration System Act','Strengthening Canadian Citizenship Act'";
		$re   = 'immigra|refugee|citizenship|asylum|deport|foreign worker|temporary resident|permanent resident';
		return (int) $this->dst->exec( "INSERT IGNORE INTO bill_tags (bill_id, kind, tag, source)
			SELECT DISTINCT b.id, 'topic', 'immigration', 'rule' FROM bills b
			LEFT JOIN bill_acts_amended a ON a.bill_id = b.id AND a.act IN ($acts)
			WHERE a.bill_id IS NOT NULL
			   OR CONCAT_WS(' ', b.title_long, b.title_short) REGEXP '$re'
			   OR b.summary_legisinfo REGEXP '$re'" );
	}

	/**
	 * Acts named after "to amend" in a long title, e.g. "An Act to amend the Immigration and Refugee Protection Act
	 * and the Citizenship Act" => [Immigration and Refugee Protection Act, Citizenship Act]. Criminal Code and
	 * Constitution Acts included.
	 *
	 * @return list<string>
	 */
	public static function acts_amended( string $title ): array {
		$t = preg_replace( '/\s+/u', ' ', str_replace( [ '’', '‘' ], "'", $title ) );
		if ( ! preg_match_all( '/\bamend(?:ing|ments? to)?\s+(.+?)(?=\s+(?:to (?!amend)|in order to|in consequence|respecting|so as to|with respect to|regarding|concerning)\b|[;(]|\s+and to (?!amend)|$)/iu', $t, $m ) ) {
			return [];
		}
		$acts = [];
		// A name is capitalised words (joined by and/of/for/on/the/in/to/de/la/du) ending at the first "Act" or "Code".
		$word = '(?!(?:Act|Code)\\b)[A-Z][\\w\'\\-.]*';
		$name = '/' . $word . '(?:\\s+(?:(?:and|of|for|on|the|in|to|de|des|la|du|et)\\s+)*' . $word . ')*\\s+(?:Act(?:,\\s*\\d{4})?|Code)\\b|\\bCriminal Code\\b/u';
		foreach ( $m[1] as $chunk ) {
			$chunk = preg_replace( '/\\s+and (?:other|certain other|related) Acts?\\b.*$/iu', '', $chunk );
			if ( preg_match_all( $name, $chunk, $mm ) ) {
				foreach ( $mm[0] as $a ) {
					$acts[ trim( $a ) ] = true;
				}
			}
		}
		return array_keys( $acts );
	}

	/* ------------------------------------------------------------------ status */

	/** @return array<string,string> */
	public function status(): array {
		$out = [];
		foreach ( [ 'bills', 'bill_texts', 'bill_votes', 'bill_member_votes', 'bill_party_votes', 'bill_debates', 'bill_acts_amended', 'bill_tags', 'bill_insights', 'politicians', 'parties' ] as $t ) {
			try {
				$out[ $t ] = number_format( (int) $this->dst->query( "SELECT COUNT(*) FROM `$t`" )->fetchColumn() );
			} catch ( \Throwable $e ) {
				$out[ $t ] = 'missing';
			}
		}
		try {
			foreach ( $this->dst->query( 'SELECT k, v FROM sync_state ORDER BY k' ) as $r ) {
				$out[ $r['k'] ] = (string) $r['v'];
			}
			$out['size_mb'] = (string) $this->dst->query( 'SELECT ROUND(SUM(data_length+index_length)/1048576) FROM information_schema.tables WHERE table_schema=DATABASE()' )->fetchColumn();
		} catch ( \Throwable $e ) {
			$out['sync_state'] = 'missing';
		}
		return $out;
	}
}
