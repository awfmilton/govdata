<?php
/**
 * Semantic and exact query cache for AI search, NLP search and the Query Builder.
 *
 * Stores read-only query results in {prefix}pt_query_cache along with the table refs and
 * Data_Versions snapshots active when the result was computed. An entry is only fresh when
 * every ref's current version equals its stored version and none is 'unknown'.
 *
 * Privacy: shared across visitors for public data only. No user ID, IP address or session
 * is stored. Questions containing personal information (email addresses, phone numbers or
 * 9-digit SIN-like numbers) are never embedded and never cached. Only question text is
 * sent to the embedding model; query results never leave the server.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Query_Cache {

	// Tuned 2026-12-06 on 30 labelled pairs (gemini-embedding-2, 768 dims): entity and topic swaps score as high as
	// paraphrases (Ontario vs Quebec 0.970, approvals vs refusals 0.968), so no threshold separates them. Similar answers
	// are therefore only OFFERED, never served silently; 0.95 keeps offers rare (3/15 paraphrases, 2/15 swaps).
	public const THRESHOLD       = 0.95;
	public const MAX_BYTES       = 1048576;     // 1 MB per entry payload.
	public const MAX_ENTRIES     = 20000;
	public const MAX_TOTAL_BYTES = 268435456;   // 256 MB total payload budget.
	public const QB_MAX_ROWS     = 5000;
	public const EMBED_MODEL     = 'gemini-embedding-2';
	public const DIMS            = 768;
	public const CRON_HOOK       = 'pt_query_cache_evict';

	private const AGE_DAYS        = 30;
	private const EMBED_TIMEOUT   = 8;
	private const SIMILAR_SCAN    = 200;
	private const DB_OPTION       = 'pt_query_cache_db';
	private const DB_VERSION      = '1';
	private const VALID_KINDS     = [ 'ai', 'nlp', 'qb' ];

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'admin_init', [ self::class, 'install' ] );
		add_action( 'init', [ $this, 'schedule_cron' ] );
		add_action( self::CRON_HOOK, [ $this, 'evict' ] );
	}

	public function schedule_cron(): void {
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::CRON_HOOK );
		}
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_query_cache';
	}

	/**
	 * Create or upgrade {prefix}pt_query_cache.
	 * Guarded by an option version; called from admin_init, CLI, and lazily before writes.
	 */
	public static function install(): void {
		global $wpdb;
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kind VARCHAR(8) NOT NULL,
			qkey CHAR(40) NOT NULL,
			question TEXT NULL,
			norm TEXT NULL,
			sig CHAR(40) NOT NULL DEFAULT '',
			embedding MEDIUMBLOB NULL,
			dims SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			sql_text MEDIUMTEXT NULL,
			spec TEXT NULL,
			refs TEXT NOT NULL,
			versions TEXT NOT NULL,
			payload LONGTEXT NOT NULL,
			row_count INT UNSIGNED NOT NULL DEFAULT 0,
			complete TINYINT(1) NOT NULL DEFAULT 1,
			fetched_limit INT UNSIGNED NOT NULL DEFAULT 0,
			bytes INT UNSIGNED NOT NULL DEFAULT 0,
			created DATETIME NOT NULL,
			refreshed DATETIME NOT NULL,
			last_hit DATETIME NULL,
			hits INT UNSIGNED NOT NULL DEFAULT 0,
			shared TINYINT(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY kind_key (kind, qkey),
			KEY kind_sig (kind, sig),
			KEY lru (shared, last_hit)
		) {$wpdb->get_charset_collate()};" );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/* ───────────────────────── pure static helpers ───────────────────────── */

	/**
	 * Normalise a visitor question for exact-match lookup:
	 * lowercase, unify quotes, collapse whitespace, trim, drop trailing ? . ! and spaces.
	 */
	public static function normalize_question( string $q ): string {
		$q = str_replace(
			[ "\u{2018}", "\u{2019}", "\u{201A}", "\u{201B}", "\u{2032}", "\u{201C}", "\u{201D}", "\u{201E}", "\u{201F}", "\u{2033}", "\u{00AB}", "\u{00BB}" ],
			[ "'", "'", "'", "'", "'", '"', '"', '"', '"', '"', '"', '"' ],
			$q
		);
		$q = mb_strtolower( $q, 'UTF-8' );
		$q = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $q );
		$q = trim( $q );
		$q = (string) preg_replace( '/[\s?.!]+$/u', '', $q );
		return trim( $q );
	}

	/**
	 * Deterministic SHA-1 key for an exact-match cache entry.
	 */
	public static function exact_key( string $kind, string $norm ): string {
		return sha1( strtolower( trim( $kind ) ) . "\0" . $norm );
	}

	/**
	 * Deterministic SHA-1 key for a normalised Query Builder specification.
	 *
	 * Ignores filter order and extraneous whitespace, while preserving filter values,
	 * schema, table, sort order and offset.
	 *
	 * @param array<string,mixed> $spec
	 */
	public static function qb_key( array $spec ): string {
		$schema = trim( (string) ( $spec['schema'] ?? '' ) );
		$table  = strtolower( trim( (string) ( $spec['table'] ?? '' ) ) );

		$filters = [];
		foreach ( (array) ( $spec['filters'] ?? [] ) as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$col = strtolower( trim( (string) ( $f['col'] ?? '' ) ) );
			$op  = strtolower( trim( (string) ( $f['op'] ?? '' ) ) );
			$raw = $f['val'] ?? '';
			if ( is_array( $raw ) ) {
				$val = array_map(
					static fn( $v ) => is_string( $v ) ? trim( $v ) : $v,
					array_values( $raw )
				);
			} elseif ( is_string( $raw ) ) {
				$val = trim( $raw );
			} elseif ( is_null( $raw ) || is_bool( $raw ) ) {
				$val = $raw;
			} else {
				$val = trim( (string) $raw );
			}
			$filters[] = [
				'col' => $col,
				'op'  => $op,
				'val' => $val,
			];
		}

		usort(
			$filters,
			static function ( array $a, array $b ): int {
				return ( $a['col'] <=> $b['col'] )
					?: ( $a['op'] <=> $b['op'] )
					?: ( (string) wp_json_encode( $a['val'] ) <=> (string) wp_json_encode( $b['val'] ) );
			}
		);

		$order_raw = strtolower( trim( (string) preg_replace( '/\s+/', ' ', (string) ( $spec['order'] ?? '' ) ) ) );
		$order     = '';
		if ( '' !== $order_raw ) {
			$parts = explode( ' ', $order_raw, 2 );
			$dir   = isset( $parts[1] ) && 'desc' === $parts[1] ? 'desc' : 'asc';
			$order = $parts[0] . ' ' . $dir;
		}

		$canonical = [
			'schema'  => $schema,
			'table'   => $table,
			'filters' => $filters,
			'order'   => $order,
			'offset'  => max( 0, (int) ( $spec['offset'] ?? 0 ) ),
		];

		return sha1( (string) wp_json_encode( $canonical ) );
	}

	/**
	 * Hard signature of factual constraints in a question: numbers (including years and
	 * decimals), federal bill codes (e.g. C-69, S-215) and Canadian postal codes.
	 *
	 * Two questions with different hard signatures are never offered as semantic matches.
	 * An input with no hard tokens hashes to sha1('').
	 */
	public static function hard_signature( string $q ): string {
		$q = trim( $q );
		if ( '' === $q ) {
			return sha1( '' );
		}
		$work   = mb_strtolower( $q, 'UTF-8' );
		$tokens = [];

		// 1. Canadian postal codes (A1A 1A1, A1A-1A1, A1A1A1). Mask out so digits are not re-captured.
		$work = (string) preg_replace_callback(
			'/\b([a-z]\d[a-z])[\s-]?(\d[a-z]\d)\b/',
			static function ( array $m ) use ( &$tokens ): string {
				$tokens[] = 'pc:' . $m[1] . $m[2];
				return ' ';
			},
			$work
		);

		// 2. Federal bill codes (C-69, S-215, "bill c 69"). Mask out so the bill number is not re-captured.
		$work = (string) preg_replace_callback(
			'/\b(?:bill\s+)?([cs])\s*-\s*(\d+)\b|\bbill\s+([cs])\s+(\d+)\b/',
			static function ( array $m ) use ( &$tokens ): string {
				$letter   = '' !== $m[1] ? $m[1] : $m[3];
				$num      = '' !== $m[2] ? $m[2] : $m[4];
				$num      = ltrim( $num, '0' );
				$tokens[] = 'bill:' . $letter . '-' . ( '' !== $num ? $num : '0' );
				return ' ';
			},
			$work
		);

		// 3. Numbers: years, integers, comma-grouped amounts, decimals.
		if ( preg_match_all( '/\d+(?:,\d{3})*(?:\.\d+)?/', $work, $matches ) ) {
			foreach ( $matches[0] as $raw ) {
				$num = str_replace( ',', '', $raw );
				if ( str_contains( $num, '.' ) ) {
					$num = rtrim( rtrim( $num, '0' ), '.' );
				}
				if ( '' !== $num ) {
					$tokens[] = 'num:' . $num;
				}
			}
		}

		if ( ! $tokens ) {
			return sha1( '' );
		}
		$tokens = array_values( array_unique( $tokens ) );
		sort( $tokens, SORT_STRING );
		return sha1( implode( '|', $tokens ) );
	}

	/**
	 * True when text contains an email address, a North American phone number, or a
	 * 9-digit SIN-like number. Years, dollar amounts, bill numbers and postal codes return false.
	 */
	public static function has_personal_info( string $text ): bool {
		if ( '' === trim( $text ) ) {
			return false;
		}
		// Email addresses.
		if ( preg_match( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text ) ) {
			return true;
		}
		// North American phone numbers: 613-555-0199, (613) 555 0199, +1 613 555 0199, 6135550199.
		// Negative lookbehind for '$' avoids flagging large bare dollar figures.
		if ( preg_match( '/(?<![\d,$])(?:\+?1[\s.\-]?)?(?:\(\d{3}\)|\d{3})[\s.\-]?\d{3}[\s.\-]?\d{4}(?![\d,]|(?:\.\d))/', $text ) ) {
			return true;
		}
		// 9-digit SIN-like numbers: 123 456 789, 123-456-789, 123456789.
		if ( preg_match( '/(?<![\d,$])\d{3}(?:[\s\-]\d{3}[\s\-]\d{3}|\d{6})(?![\d,]|(?:\.\d))/', $text ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Pack a float vector into little-endian IEEE 754 float32 binary.
	 *
	 * @param array<int,int|float> $vec
	 */
	public static function pack_vector( array $vec ): string {
		if ( ! $vec ) {
			return '';
		}
		return pack( 'g*', ...array_map( 'floatval', array_values( $vec ) ) );
	}

	/**
	 * Unpack little-endian IEEE 754 float32 binary into a 0-indexed float list.
	 *
	 * @return list<float>
	 */
	public static function unpack_vector( string $bin ): array {
		$len = strlen( $bin );
		if ( 0 === $len || 0 !== $len % 4 ) {
			return [];
		}
		$unpacked = unpack( 'g*', $bin );
		return is_array( $unpacked ) ? array_values( array_map( 'floatval', $unpacked ) ) : [];
	}

	/**
	 * Cosine similarity between two equal-length vectors; returns 0.0 for empty,
	 * mismatched or zero-norm inputs.
	 *
	 * @param array<int,int|float> $a
	 * @param array<int,int|float> $b
	 */
	public static function cosine( array $a, array $b ): float {
		$n = count( $a );
		if ( 0 === $n || $n !== count( $b ) ) {
			return 0.0;
		}
		$dot = 0.0;
		$na  = 0.0;
		$nb  = 0.0;
		for ( $i = 0; $i < $n; $i++ ) {
			$va   = (float) $a[ $i ];
			$vb   = (float) $b[ $i ];
			$dot += $va * $vb;
			$na  += $va * $va;
			$nb  += $vb * $vb;
		}
		if ( $na <= 0.0 || $nb <= 0.0 ) {
			return 0.0;
		}
		return $dot / ( sqrt( $na ) * sqrt( $nb ) );
	}

	/**
	 * Visitor-facing status line for a cache hit.
	 *
	 * @param string $how   'exact' | 'similar' | 'qb'
	 * @param string $as_of Formatted date from Data_Versions::as_of(), or ''.
	 */
	public static function status_line( string $how, string $as_of = '' ): string {
		switch ( $how ) {
			case 'similar':
				$line = __( 'Answered from a similar question asked before; the data has not changed since.', 'publictech-core' );
				break;
			case 'qb':
				$line = __( 'Answered from a recent identical query; the data has not changed since.', 'publictech-core' );
				break;
			case 'exact':
			default:
				$line = __( 'Answered from a recent identical question; the data has not changed since.', 'publictech-core' );
				break;
		}
		$as_of = trim( $as_of );
		if ( '' !== $as_of ) {
			$line .= ' ' . sprintf(
				/* translators: %s: formatted date such as December 5, 2026 */
				__( 'Data as of %s.', 'publictech-core' ),
				$as_of
			);
		}
		return $line;
	}

	/**
	 * Verify whether every stored table version still matches current versions and none is 'unknown'.
	 *
	 * @param array<int,string>         $refs
	 * @param array<string,string>      $stored_versions
	 * @param array<string,string>|null $current_versions Optional pre-fetched current versions (for tests).
	 */
	public static function is_fresh( array $refs, array $stored_versions, ?array $current_versions = null ): bool {
		$clean_refs = array_values( array_unique( array_filter( array_map(
			static fn( $r ) => trim( (string) $r ),
			$refs
		) ) ) );
		if ( ! $clean_refs || ! $stored_versions ) {
			return false;
		}
		$current = $current_versions ?? Data_Versions::versions_for( $clean_refs );
		if ( count( $current ) !== count( $stored_versions ) ) {
			return false;
		}
		foreach ( $clean_refs as $ref ) {
			if ( ! isset( $stored_versions[ $ref ], $current[ $ref ] ) ) {
				return false;
			}
			if ( 'unknown' === $stored_versions[ $ref ] || 'unknown' === $current[ $ref ] ) {
				return false;
			}
			if ( $stored_versions[ $ref ] !== $current[ $ref ] ) {
				return false;
			}
		}
		foreach ( $stored_versions as $ref => $ver ) {
			if ( 'unknown' === $ver || ! isset( $current[ $ref ] ) || $current[ $ref ] !== $ver ) {
				return false;
			}
		}
		return true;
	}

	/* ───────────────────────── instance API ───────────────────────── */

	/**
	 * Fetch an entry by (kind, qkey), decoding payload/refs/versions and computing freshness.
	 * Stale entries are returned with fresh => false and are not deleted here.
	 *
	 * @return array<string,mixed>|null
	 */
	public function get_exact( string $kind, string $qkey ): ?array {
		global $wpdb;
		if ( ! in_array( $kind, self::VALID_KINDS, true ) || '' === $qkey || get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return null;
		}
		$t   = self::table();
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM $t WHERE kind = %s AND qkey = %s LIMIT 1", $kind, $qkey ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate_row( $row ) : null;
	}

	/**
	 * Fetch an entry by primary key id, decoding payload/refs/versions and computing freshness.
	 *
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 || get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return null;
		}
		$t   = self::table();
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM $t WHERE id = %d LIMIT 1", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate_row( $row ) : null;
	}

	/**
	 * Find the best fresh AI cache entry with the same hard signature and cosine >= THRESHOLD.
	 * Freshness is checked only for candidates above THRESHOLD, starting from the highest cosine.
	 *
	 * @param string               $question Visitor question text.
	 * @param array<int,int|float> $vec      Normalised embedding vector for the question.
	 * @return array{id:int,question:string,created:string,similarity:float}|null
	 */
	public function find_similar( string $question, array $vec ): ?array {
		global $wpdb;
		if ( ! $vec || self::has_personal_info( $question ) || get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return null;
		}
		$sig  = self::hard_signature( $question );
		$t    = self::table();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, question, created, embedding, dims, refs, versions
				FROM $t
				WHERE kind = 'ai' AND sig = %s AND embedding IS NOT NULL
				ORDER BY refreshed DESC
				LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sig,
				self::SIMILAR_SCAN
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			return null;
		}

		$target_dims = count( $vec );
		$candidates  = [];
		foreach ( $rows as $row ) {
			$cand_vec = self::unpack_vector( (string) ( $row['embedding'] ?? '' ) );
			if ( count( $cand_vec ) !== $target_dims ) {
				continue;
			}
			$sim = self::cosine( $vec, $cand_vec );
			if ( $sim >= self::THRESHOLD ) {
				$candidates[] = [
					'sim' => $sim,
					'row' => $row,
				];
			}
		}
		if ( ! $candidates ) {
			return null;
		}

		usort( $candidates, static fn( array $a, array $b ): int => $b['sim'] <=> $a['sim'] );

		foreach ( $candidates as $cand ) {
			$row      = $cand['row'];
			$refs     = json_decode( (string) ( $row['refs'] ?? '[]' ), true );
			$versions = json_decode( (string) ( $row['versions'] ?? '{}' ), true );
			if ( ! is_array( $refs ) || ! is_array( $versions ) ) {
				continue;
			}
			if ( self::is_fresh( $refs, $versions ) ) {
				return [
					'id'         => (int) $row['id'],
					'question'   => (string) ( $row['question'] ?? '' ),
					'created'    => (string) ( $row['created'] ?? '' ),
					'similarity' => round( (float) $cand['sim'], 6 ),
				];
			}
		}

		return null;
	}

	/**
	 * Embed a question with Gemini's embedding model and normalise the vector to unit length.
	 * Returns null on personal info, missing API key, network/HTTP error or malformed response.
	 * Never logs the question text.
	 *
	 * @return list<float>|null
	 */
	public function embed( string $text ): ?array {
		$text = trim( $text );
		if ( '' === $text || self::has_personal_info( $text ) ) {
			return null;
		}
		$key = defined( 'PUBLICTECH_GEMINI_API_KEY' ) ? (string) PUBLICTECH_GEMINI_API_KEY : '';
		if ( '' === $key ) {
			return null;
		}
		$body = [
			'content'              => [ 'parts' => [ [ 'text' => $text ] ] ],
			'taskType'             => 'SEMANTIC_SIMILARITY',
			'outputDimensionality' => self::DIMS,
		];
		$res = wp_remote_post(
			'https://generativelanguage.googleapis.com/v1beta/models/' . self::EMBED_MODEL . ':embedContent',
			[
				'timeout' => self::EMBED_TIMEOUT,
				'headers' => [
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $key,
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$data   = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$values = $data['embedding']['values'] ?? null;
		if ( ! is_array( $values ) || ! $values ) {
			return null;
		}

		$vec   = [];
		$sumsq = 0.0;
		foreach ( $values as $v ) {
			if ( ! is_numeric( $v ) ) {
				return null;
			}
			$f      = (float) $v;
			$vec[]  = $f;
			$sumsq += $f * $f;
		}
		$norm = sqrt( $sumsq );
		if ( $norm <= 0.0 ) {
			return null;
		}
		foreach ( $vec as $i => $f ) {
			$vec[ $i ] = $f / $norm;
		}
		return $vec;
	}

	/**
	 * Upsert a cache entry by (kind, qkey).
	 *
	 * Refuses entries with personal info in the question or payloads over MAX_BYTES.
	 * On update, resets refreshed and preserves created, hits, last_hit and shared.
	 *
	 * @param string              $kind 'ai' | 'nlp' | 'qb'
	 * @param string              $qkey 40-char SHA-1 key
	 * @param array<string,mixed> $data Keys: question, norm, sig, embedding, sql, spec, refs,
	 *                                  payload, row_count, complete, fetched_limit.
	 * @return int Row ID on success, 0 when refused or failed.
	 */
	public function store( string $kind, string $qkey, array $data ): int {
		global $wpdb;
		if ( ! in_array( $kind, self::VALID_KINDS, true ) ) {
			return 0;
		}
		$qkey = trim( $qkey );
		if ( '' === $qkey || strlen( $qkey ) > 40 ) {
			return 0;
		}

		$question = array_key_exists( 'question', $data ) && null !== $data['question'] ? (string) $data['question'] : null;
		if ( null !== $question && self::has_personal_info( $question ) ) {
			return 0;
		}
		$norm = array_key_exists( 'norm', $data ) && null !== $data['norm']
			? (string) $data['norm']
			: ( null !== $question ? self::normalize_question( $question ) : null );
		if ( null !== $norm && self::has_personal_info( $norm ) ) {
			return 0;
		}

		$payload_json = wp_json_encode( $data['payload'] ?? [] );
		if ( false === $payload_json ) {
			return 0;
		}
		$bytes = strlen( $payload_json );
		if ( $bytes > self::MAX_BYTES ) {
			return 0;
		}

		$refs = array_values( array_unique( array_filter( array_map(
			static fn( $r ) => trim( (string) $r ),
			(array) ( $data['refs'] ?? [] )
		) ) ) );
		$versions      = Data_Versions::versions_for( $refs );
		$refs_json     = (string) wp_json_encode( $refs );
		$versions_json = (string) wp_json_encode( $versions );

		$sig = isset( $data['sig'] )
			? (string) $data['sig']
			: ( null !== $question ? self::hard_signature( $question ) : '' );
		$sig = substr( $sig, 0, 40 );

		$emb_hex = null;
		$dims    = 0;
		if ( ! empty( $data['embedding'] ) && is_array( $data['embedding'] ) ) {
			$packed = self::pack_vector( $data['embedding'] );
			if ( '' !== $packed ) {
				$emb_hex = bin2hex( $packed );
				$dims    = count( $data['embedding'] );
			}
		}

		$sql_text = null;
		if ( array_key_exists( 'sql', $data ) && null !== $data['sql'] ) {
			$sql_text = (string) $data['sql'];
		} elseif ( array_key_exists( 'sql_text', $data ) && null !== $data['sql_text'] ) {
			$sql_text = (string) $data['sql_text'];
		}

		$spec_json = null;
		if ( array_key_exists( 'spec', $data ) && null !== $data['spec'] ) {
			$spec_json = is_array( $data['spec'] ) ? (string) wp_json_encode( $data['spec'] ) : (string) $data['spec'];
		}

		$row_count     = max( 0, (int) ( $data['row_count'] ?? 0 ) );
		$complete      = array_key_exists( 'complete', $data ) ? ( $data['complete'] ? 1 : 0 ) : 1;
		$fetched_limit = max( 0, (int) ( $data['fetched_limit'] ?? 0 ) );
		$now           = gmdate( 'Y-m-d H:i:s' );

		self::install();
		$t = self::table();

		$cols   = [];
		$vals   = [];
		$params = [];

		$add_str = static function ( string $col, ?string $val ) use ( &$cols, &$vals, &$params ): void {
			$cols[] = $col;
			if ( null === $val ) {
				$vals[] = 'NULL';
			} else {
				$vals[]   = '%s';
				$params[] = $val;
			}
		};
		$add_int = static function ( string $col, int $val ) use ( &$cols, &$vals, &$params ): void {
			$cols[]   = $col;
			$vals[]   = '%d';
			$params[] = $val;
		};

		$add_str( 'kind', $kind );
		$add_str( 'qkey', $qkey );
		$add_str( 'question', $question );
		$add_str( 'norm', $norm );
		$add_str( 'sig', $sig );

		$cols[] = 'embedding';
		if ( null === $emb_hex ) {
			$vals[] = 'NULL';
		} else {
			$vals[]   = 'UNHEX(%s)';
			$params[] = $emb_hex;
		}

		$add_int( 'dims', $dims );
		$add_str( 'sql_text', $sql_text );
		$add_str( 'spec', $spec_json );
		$add_str( 'refs', $refs_json );
		$add_str( 'versions', $versions_json );
		$add_str( 'payload', $payload_json );
		$add_int( 'row_count', $row_count );
		$add_int( 'complete', $complete );
		$add_int( 'fetched_limit', $fetched_limit );
		$add_int( 'bytes', $bytes );
		$add_str( 'created', $now );
		$add_str( 'refreshed', $now );

		$col_sql = implode( ', ', $cols );
		$val_sql = implode( ', ', $vals );

		$sql = "INSERT INTO $t ($col_sql) VALUES ($val_sql)
			ON DUPLICATE KEY UPDATE
				id = LAST_INSERT_ID(id),
				question = VALUES(question),
				norm = VALUES(norm),
				sig = VALUES(sig),
				embedding = VALUES(embedding),
				dims = VALUES(dims),
				sql_text = VALUES(sql_text),
				spec = VALUES(spec),
				refs = VALUES(refs),
				versions = VALUES(versions),
				payload = VALUES(payload),
				row_count = VALUES(row_count),
				complete = VALUES(complete),
				fetched_limit = VALUES(fetched_limit),
				bytes = VALUES(bytes),
				refreshed = VALUES(refreshed)";

		$ok = $wpdb->query( $wpdb->prepare( $sql, ...$params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		if ( $id > 0 ) {
			return $id;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM $t WHERE kind = %s AND qkey = %s LIMIT 1", $kind, $qkey ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Record a cache hit (increment hits and set last_hit to UTC now).
	 */
	public function touch( int $id ): void {
		global $wpdb;
		if ( $id <= 0 || get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return;
		}
		$t = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $t SET hits = hits + 1, last_hit = %s WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s' ),
				$id
			)
		);
	}

	/**
	 * Mark a cache entry as shared (shared = 1) so eviction never removes it.
	 *
	 * @return int Number of rows updated.
	 */
	public function mark_shared( string $kind, string $qkey ): int {
		global $wpdb;
		$kind = strtolower( trim( $kind ) );
		$qkey = trim( $qkey );
		if ( ! in_array( $kind, self::VALID_KINDS, true ) || '' === $qkey || get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return 0;
		}
		$t   = self::table();
		$res = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $t SET shared = 1 WHERE kind = %s AND qkey = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$kind,
				$qkey
			)
		);
		return false === $res ? 0 : (int) $res;
	}

	/**
	 * Evict stale unshared entries (not hit or refreshed for 30 days), then evict oldest
	 * unshared entries by LRU until within MAX_ENTRIES and MAX_TOTAL_BYTES.
	 * Shared entries (shared = 1) are never evicted.
	 *
	 * @return array{aged:int,lru:int,remaining:int,bytes:int}
	 */
	public function evict(): array {
		global $wpdb;
		if ( get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return [
				'aged'      => 0,
				'lru'       => 0,
				'remaining' => 0,
				'bytes'     => 0,
			];
		}
		$t      = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::AGE_DAYS * 86400 );
		$aged   = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $t WHERE shared = 0 AND refreshed < %s AND (last_hit IS NULL OR last_hit < %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff,
				$cutoff
			)
		);

		$lru    = 0;
		$totals = $wpdb->get_row( "SELECT COUNT(*) AS cnt, COALESCE(SUM(bytes), 0) AS total_bytes FROM $t", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cnt    = (int) ( $totals['cnt'] ?? 0 );
		$bytes  = (int) ( $totals['total_bytes'] ?? 0 );

		while ( $cnt > self::MAX_ENTRIES || $bytes > self::MAX_TOTAL_BYTES ) {
			$batch = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, bytes FROM $t WHERE shared = 0 ORDER BY COALESCE(last_hit, refreshed) ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					500
				),
				ARRAY_A
			);
			if ( ! $batch ) {
				break;
			}
			$delete_ids = [];
			foreach ( $batch as $row ) {
				if ( $cnt <= self::MAX_ENTRIES && $bytes <= self::MAX_TOTAL_BYTES ) {
					break;
				}
				$delete_ids[] = (int) $row['id'];
				--$cnt;
				$bytes = max( 0, $bytes - (int) $row['bytes'] );
			}
			if ( ! $delete_ids ) {
				break;
			}
			$placeholders = implode( ', ', array_fill( 0, count( $delete_ids ), '%d' ) );
			$deleted      = (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM $t WHERE shared = 0 AND id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					...$delete_ids
				)
			);
			$lru += $deleted;
			if ( 0 === $deleted ) {
				break;
			}
		}

		$final = $wpdb->get_row( "SELECT COUNT(*) AS cnt, COALESCE(SUM(bytes), 0) AS total_bytes FROM $t", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return [
			'aged'      => $aged,
			'lru'       => $lru,
			'remaining' => (int) ( $final['cnt'] ?? 0 ),
			'bytes'     => (int) ( $final['total_bytes'] ?? 0 ),
		];
	}

	/* ───────────────────────── WP-CLI ───────────────────────── */

	/**
	 * Register WP-CLI commands using closures so WP-CLI never constructs this class.
	 *
	 *   wp govdata-qcache stats
	 *   wp govdata-qcache evict
	 *   wp govdata-qcache purge [--kind=<ai|nlp|qb>]
	 *   wp govdata-qcache tune --pairs=<jsonl>
	 */
	public static function register_cli(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\WP_CLI::add_command(
			'govdata-qcache stats',
			static function ( $args, $assoc ): void {
				self::cli_stats( $args, $assoc );
			}
		);
		\WP_CLI::add_command(
			'govdata-qcache evict',
			static function ( $args, $assoc ): void {
				self::cli_evict( $args, $assoc );
			}
		);
		\WP_CLI::add_command(
			'govdata-qcache purge',
			static function ( $args, $assoc ): void {
				self::cli_purge( $args, $assoc );
			}
		);
		\WP_CLI::add_command(
			'govdata-qcache tune',
			static function ( $args, $assoc ): void {
				self::cli_tune( $args, $assoc );
			}
		);
	}

	/**
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_stats( array $args, array $assoc ): void {
		global $wpdb;
		self::install();
		$t    = self::table();
		$rows = $wpdb->get_results(
			"SELECT kind, COUNT(*) AS entries, COALESCE(SUM(bytes), 0) AS bytes,
				COALESCE(SUM(shared), 0) AS shared, COALESCE(SUM(hits), 0) AS hits,
				MIN(created) AS oldest, MAX(created) AS newest
			FROM $t
			GROUP BY kind
			ORDER BY kind ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( ! $rows ) {
			\WP_CLI::log( 'Query cache is empty.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'kind', 'entries', 'bytes', 'shared', 'hits', 'oldest', 'newest' ] );

		$tot = $wpdb->get_row(
			"SELECT COUNT(*) AS entries, COALESCE(SUM(bytes), 0) AS bytes,
				COALESCE(SUM(shared), 0) AS shared, COALESCE(SUM(hits), 0) AS hits,
				MIN(created) AS oldest, MAX(created) AS newest
			FROM $t", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		\WP_CLI::log( sprintf(
			'Total: %d entries, %d bytes, %d shared, %d hits, oldest %s, newest %s.',
			(int) ( $tot['entries'] ?? 0 ),
			(int) ( $tot['bytes'] ?? 0 ),
			(int) ( $tot['shared'] ?? 0 ),
			(int) ( $tot['hits'] ?? 0 ),
			(string) ( $tot['oldest'] ?? '-' ),
			(string) ( $tot['newest'] ?? '-' )
		) );
	}

	/**
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_evict( array $args, array $assoc ): void {
		self::install();
		$res = self::instance()->evict();
		\WP_CLI::success( sprintf(
			'Evicted %d aged and %d LRU entries; %d remaining (%d bytes).',
			$res['aged'],
			$res['lru'],
			$res['remaining'],
			$res['bytes']
		) );
	}

	/**
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_purge( array $args, array $assoc ): void {
		global $wpdb;
		self::install();
		$t    = self::table();
		$kind = isset( $assoc['kind'] ) ? strtolower( trim( (string) $assoc['kind'] ) ) : '';
		if ( '' !== $kind ) {
			if ( ! in_array( $kind, self::VALID_KINDS, true ) ) {
				\WP_CLI::error( 'Invalid --kind value. Use ai, nlp or qb.' );
			}
			$deleted = (int) $wpdb->query(
				$wpdb->prepare( "DELETE FROM $t WHERE shared = 0 AND kind = %s", $kind ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			\WP_CLI::success( sprintf( 'Purged %d unshared %s cache entries (shared entries preserved).', $deleted, $kind ) );
			return;
		}
		$deleted = (int) $wpdb->query(
			$wpdb->prepare( "DELETE FROM $t WHERE shared = %d", 0 ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		\WP_CLI::success( sprintf( 'Purged %d unshared cache entries (shared entries preserved).', $deleted ) );
	}

	/**
	 * Evaluate semantic similarity thresholds against a JSONL file of labelled test pairs:
	 * {"a":"...","b":"...","same":true|false}
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_tune( array $args, array $assoc ): void {
		$path = (string) ( $assoc['pairs'] ?? '' );
		if ( '' === $path || ! is_readable( $path ) ) {
			\WP_CLI::error( '--pairs=<file> is required and must be readable.' );
		}
		$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( ! $lines ) {
			\WP_CLI::error( 'Pairs file is empty.' );
		}

		$cache   = self::instance();
		$vectors = [];
		$scored  = [];
		$total_same = 0;
		$total_diff = 0;

		foreach ( $lines as $idx => $line ) {
			$pair = json_decode( $line, true );
			if ( ! is_array( $pair ) || ! isset( $pair['a'], $pair['b'], $pair['same'] ) ) {
				\WP_CLI::warning( sprintf( 'Skipping invalid JSONL line %d.', $idx + 1 ) );
				continue;
			}
			$a    = (string) $pair['a'];
			$b    = (string) $pair['b'];
			$same = (bool) $pair['same'];

			foreach ( [ $a, $b ] as $text ) {
				if ( ! array_key_exists( $text, $vectors ) ) {
					$vec = $cache->embed( $text );
					if ( null === $vec ) {
						\WP_CLI::error( sprintf( 'Embedding failed on line %d (check PUBLICTECH_GEMINI_API_KEY).', $idx + 1 ) );
					}
					$vectors[ $text ] = $vec;
				}
			}

			$sig_match = self::hard_signature( $a ) === self::hard_signature( $b );
			$cos       = self::cosine( $vectors[ $a ], $vectors[ $b ] );
			$scored[]  = [
				'same'      => $same,
				'sig_match' => $sig_match,
				'cos'       => $cos,
			];
			if ( $same ) {
				++$total_same;
			} else {
				++$total_diff;
			}

			\WP_CLI::log( sprintf(
				'%-4s  sig=%-3s  cos=%.4f  | %s  <->  %s',
				$same ? 'SAME' : 'DIFF',
				$sig_match ? 'yes' : 'no',
				$cos,
				$a,
				$b
			) );
		}

		if ( ! $scored ) {
			\WP_CLI::error( 'No valid pairs found.' );
		}

		\WP_CLI::log( '' );
		$best_zero_false = null;
		$best_true_count = 0;

		for ( $t_int = 85; $t_int <= 99; $t_int++ ) {
			$th        = $t_int / 100.0;
			$true_acc  = 0;
			$false_acc = 0;
			foreach ( $scored as $s ) {
				$accepted = $s['sig_match'] && $s['cos'] >= $th;
				if ( ! $accepted ) {
					continue;
				}
				if ( $s['same'] ) {
					++$true_acc;
				} else {
					++$false_acc;
				}
			}
			\WP_CLI::log( sprintf(
				'threshold=%.2f  true_accepted=%d/%d  false_accepted=%d/%d',
				$th,
				$true_acc,
				$total_same,
				$false_acc,
				$total_diff
			) );
			if ( 0 === $false_acc && null === $best_zero_false ) {
				$best_zero_false = $th;
				$best_true_count = $true_acc;
			}
		}

		if ( null !== $best_zero_false ) {
			\WP_CLI::success( sprintf(
				'Lowest threshold with zero false matches: %.2f (%d/%d true matches accepted).',
				$best_zero_false,
				$best_true_count,
				$total_same
			) );
		} else {
			\WP_CLI::warning( 'No threshold between 0.85 and 0.99 achieved zero false matches.' );
		}
	}

	/* ───────────────────────── internal helpers ───────────────────────── */

	/**
	 * Decode JSON fields and compute freshness for a raw DB row.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function hydrate_row( array $row ): array {
		$refs     = json_decode( (string) ( $row['refs'] ?? '[]' ), true );
		$versions = json_decode( (string) ( $row['versions'] ?? '{}' ), true );
		$payload  = json_decode( (string) ( $row['payload'] ?? 'null' ), true );
		$spec     = isset( $row['spec'] ) && '' !== (string) $row['spec']
			? json_decode( (string) $row['spec'], true )
			: null;

		$refs     = is_array( $refs ) ? array_values( array_map( 'strval', $refs ) ) : [];
		$versions = is_array( $versions ) ? $versions : [];

		return [
			'id'            => (int) $row['id'],
			'kind'          => (string) $row['kind'],
			'qkey'          => (string) $row['qkey'],
			'question'      => isset( $row['question'] ) ? (string) $row['question'] : null,
			'norm'          => isset( $row['norm'] ) ? (string) $row['norm'] : null,
			'sig'           => (string) ( $row['sig'] ?? '' ),
			'dims'          => (int) ( $row['dims'] ?? 0 ),
			'sql_text'      => isset( $row['sql_text'] ) ? (string) $row['sql_text'] : null,
			'spec'          => $spec,
			'refs'          => $refs,
			'versions'      => $versions,
			'payload'       => $payload,
			'row_count'     => (int) ( $row['row_count'] ?? 0 ),
			'complete'      => ! empty( $row['complete'] ),
			'fetched_limit' => (int) ( $row['fetched_limit'] ?? 0 ),
			'bytes'         => (int) ( $row['bytes'] ?? 0 ),
			'created'       => (string) ( $row['created'] ?? '' ),
			'refreshed'     => (string) ( $row['refreshed'] ?? '' ),
			'last_hit'      => isset( $row['last_hit'] ) ? (string) $row['last_hit'] : null,
			'hits'          => (int) ( $row['hits'] ?? 0 ),
			'shared'        => ! empty( $row['shared'] ),
			'fresh'         => self::is_fresh( $refs, $versions ),
		];
	}
}
