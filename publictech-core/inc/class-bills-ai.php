<?php
/**
 * Bill insights written by Gemini, from public bill material only (never a visitor's question or query results):
 * plain-language summary, stated intent, main changes, debate summary by party, immigration stance and direction with
 * a verbatim supporting sentence, and topic / affected-group tags.
 *
 *   wp govdata-bills summarize [--tag=immigration] [--ids=1,2] [--limit=N] [--force] [--dry-run]
 *
 * Results go to bill_insights (ai_* columns, imm_ai_stance and imm_ai_direction always, and imm_* unless a person
 * already reviewed them or imm_method is 'human') and bill_tags (source 'ai'). A bill is skipped when its input has
 * not changed since the last run (ai_input_hash), unless --force.
 * House style: no em dashes or en dashes. The model is told so, and anything that slips through is rewritten.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Bills_AI {

	public const PROMPT_VERSION = 'b1';

	private const TEXT_CHARS   = 60000;
	private const SPEECHES     = 12;
	private const SPEECH_CHARS = 1500;

	private const SYSTEM = <<<'TXT'
You write neutral, factual notes about Canadian federal bills for govdata.ca, a public data site read by people of every political view.

Rules:
- Use only the material provided. Do not add outside facts, predictions or opinions. If the material does not say something, leave it out.
- Plain language a general reader understands. Short sentences. Canadian spelling.
- Never use em dashes or en dashes (the characters "—" and "–"). Use commas, colons, periods or parentheses instead. Hyphens inside words (e.g. "long-term") are fine.
- Do not praise or criticise the bill, its sponsor or any party. Report what each party said, attributed to that party.
- "intent" is the purpose the bill itself states (preamble, summary or title), not your judgement of motives.
- Every quote you return must be copied exactly, word for word, from the material provided.

Immigration fields describe what the bill does, not anyone's motives:
- imm_stance:
  - "expands": makes it easier or possible for more people to come to, stay in or become citizens of Canada (new or larger streams, fewer barriers, more protections for newcomers).
  - "restricts": makes it harder (new barriers, more grounds for refusal or removal, lower intake, stricter conditions, faster removal).
  - "mixed": does clear examples of both.
  - "procedural": about immigration administration but neither easier nor harder for newcomers (reorganisation, renaming, data sharing, fees administration, reporting).
  - "unrelated": not about immigration, refugees or citizenship.
- imm_direction: "increase" if the bill mentions raising numbers, admissions or eligibility; "decrease" if it mentions lowering them or removing people; "both"; or "none".
- imm_evidence: one sentence copied exactly from the bill text or summary that best supports imm_stance. Empty string when imm_stance is "unrelated".

Tags: short lowercase phrases, at most 6 topics and 6 affected groups (e.g. topics "refugee claims", "citizenship", "temporary foreign workers", "criminal inadmissibility"; groups "refugee claimants", "international students", "employers").
TXT;

	private \PDO $db;
	private Connection $src;

	/** @var callable(string):void */
	private $log;

	public function __construct( ?callable $log = null ) {
		$this->log = $log ?? static function ( string $m ): void {};
		$this->db  = Multi_DB::instance()->connection( Bills_DB::ALIAS )->pdo();
		$this->db->exec( 'SET SESSION MAX_EXECUTION_TIME=0' );
		$this->src = Multi_DB::instance()->connection( 'pt-grantconts-01' );
	}

	private function log( string $m ): void {
		( $this->log )( $m );
	}

	public static function model(): string {
		$m = defined( 'PUBLICTECH_AI_MODEL' ) ? (string) PUBLICTECH_AI_MODEL : AI_Search::DEFAULT_MODEL;
		return preg_match( '/^[a-z0-9.\-]+$/', $m ) ? $m : AI_Search::DEFAULT_MODEL;
	}

	/**
	 * @param array{tag?:string,ids?:list<int>,limit?:int,force?:bool,dry_run?:bool} $o
	 * @return array{done:int,skipped:int,failed:int,dash_fixes:int,unverified:int}
	 */
	public function run( array $o ): array {
		$where  = [];
		$params = [];
		if ( ! empty( $o['tag'] ) ) {
			$where[]  = 'b.id IN (SELECT bill_id FROM bill_tags WHERE tag = ?)';
			$params[] = $o['tag'];
		}
		if ( ! empty( $o['ids'] ) ) {
			$where[] = 'b.id IN (' . implode( ',', array_map( 'intval', $o['ids'] ) ) . ')';
		}
		$sql = 'SELECT b.id FROM bills b' . ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' ) . ' ORDER BY b.introduced DESC, b.id';
		if ( ! empty( $o['limit'] ) ) {
			$sql .= ' LIMIT ' . (int) $o['limit'];
		}
		$st = $this->db->prepare( $sql );
		$st->execute( $params );
		$ids = array_map( 'intval', $st->fetchAll( \PDO::FETCH_COLUMN ) );

		$stats = [ 'done' => 0, 'skipped' => 0, 'failed' => 0, 'dash_fixes' => 0, 'unverified' => 0 ];
		foreach ( $ids as $i => $id ) {
			$input = $this->input( $id );
			$hash  = sha1( self::PROMPT_VERSION . self::model() . $input['text'] );
			$prev  = $this->db->query( 'SELECT ai_input_hash FROM bill_insights WHERE bill_id=' . $id )->fetchColumn();
			if ( empty( $o['force'] ) && $prev === $hash ) {
				++$stats['skipped'];
				continue;
			}
			if ( ! empty( $o['dry_run'] ) ) {
				$this->log( sprintf( '[%d/%d] %s: %s chars of input (dry run)', $i + 1, count( $ids ), $input['slug'], number_format( strlen( $input['text'] ) ) ) );
				continue;
			}
			$t   = microtime( true );
			$out = $this->ask( $input['text'] );
			if ( is_wp_error( $out ) ) {
				++$stats['failed'];
				$this->log( sprintf( '[%d/%d] %s: FAILED %s', $i + 1, count( $ids ), $input['slug'], $out->get_error_message() ) );
				continue;
			}
			[ $out, $fixes ] = self::no_dashes( $out );
			$stats['dash_fixes'] += $fixes;
			$verified            = self::quote_in( (string) ( $out['imm_evidence'] ?? '' ), $input['text'] );
			if ( ! $verified && '' !== trim( (string) ( $out['imm_evidence'] ?? '' ) ) ) {
				++$stats['unverified'];
				$out['imm_evidence'] = '';
			}
			$this->save( $id, $out, $hash );
			++$stats['done'];
			$this->log( sprintf( '[%d/%d] %s: %s / %s%s (%.1fs)', $i + 1, count( $ids ), $input['slug'], $out['imm_stance'] ?? '?', $out['imm_direction'] ?? '?',
				$fixes ? ", $fixes dash fix" . ( $fixes > 1 ? 'es' : '' ) : '', microtime( true ) - $t ) );
		}
		return $stats;
	}

	/* ------------------------------------------------------------------ input */

	/** @return array{slug:string,text:string} */
	private function input( int $id ): array {
		$b = $this->db->query( 'SELECT * FROM bills WHERE id=' . $id )->fetch();
		$t = $this->db->query( 'SELECT summary_en, text_en FROM bill_texts WHERE bill_id=' . $id )->fetch() ?: [];

		$lines   = [];
		$lines[] = "# Bill {$b['number']} ({$b['session_code']}, Parliament {$b['parliament']} session {$b['session']})";
		$lines[] = 'Long title: ' . $b['title_long'];
		if ( $b['title_short'] ) {
			$lines[] = 'Short title: ' . $b['title_short'];
		}
		$lines[] = 'Type: ' . ( $b['bill_type'] ?: 'unknown' ) . ( $b['sponsor_name'] ? '; sponsor: ' . $b['sponsor_name'] . ( $b['sponsor_role'] ? " ({$b['sponsor_role']})" : '' ) : '' );
		$stages  = [];
		foreach ( [ 'house_1r' => 'House 1st reading', 'house_2r' => 'House 2nd reading', 'house_3r' => 'House 3rd reading', 'senate_1r' => 'Senate 1st reading', 'senate_2r' => 'Senate 2nd reading', 'senate_3r' => 'Senate 3rd reading', 'royal_assent' => 'Royal assent' ] as $k => $label ) {
			if ( $b[ $k ] ) {
				$stages[] = "$label {$b[$k]}";
			}
		}
		$lines[] = 'Stages: ' . ( $stages ? implode( '; ', $stages ) : 'none recorded' ) . '. Outcome: ' . $b['outcome'] . '. Status: ' . $b['status'];
		$acts    = $this->db->query( 'SELECT act FROM bill_acts_amended WHERE bill_id=' . $id )->fetchAll( \PDO::FETCH_COLUMN );
		if ( $acts ) {
			$lines[] = 'Acts amended (from the title): ' . implode( '; ', $acts );
		}
		if ( $b['summary_legisinfo'] ) {
			$lines[] = "\n## LEGISinfo summary\n" . $b['summary_legisinfo'];
		}
		if ( ! empty( $t['summary_en'] ) ) {
			$lines[] = "\n## Summary printed with the bill\n" . trim( wp_strip_all_tags( (string) $t['summary_en'] ) );
		}
		if ( ! empty( $t['text_en'] ) ) {
			$text    = trim( wp_strip_all_tags( (string) $t['text_en'] ) );
			$cut     = mb_strlen( $text ) > self::TEXT_CHARS;
			$lines[] = "\n## Bill text" . ( $cut ? ' (first ' . number_format( self::TEXT_CHARS ) . ' characters of ' . number_format( mb_strlen( $text ) ) . ')' : '' ) . "\n" . ( $cut ? mb_substr( $text, 0, self::TEXT_CHARS ) : $text );
		} else {
			$lines[] = "\n## Bill text\nNot available. Rely on the titles, summaries and debates.";
		}

		// Votes on the bill itself, with each party's position.
		$votes = $this->db->query( "SELECT v.id, v.vote_date, v.vote_type, v.result, v.yea, v.nay,
				GROUP_CONCAT(CONCAT(COALESCE(p.short_en, p.name_en), ' ', pv.vote) ORDER BY p.short_en SEPARATOR ', ') parties
			FROM bill_votes v LEFT JOIN bill_party_votes pv ON pv.vote_id=v.id LEFT JOIN parties p ON p.party_id=pv.party_id
			WHERE v.bill_id=$id AND v.on_bill=1 GROUP BY v.id ORDER BY v.vote_date" )->fetchAll();
		if ( $votes ) {
			$lines[] = "\n## Recorded House votes on the bill (Y yea, N nay)";
			foreach ( $votes as $v ) {
				$lines[] = "- {$v['vote_date']} " . str_replace( '_', ' ', $v['vote_type'] ) . ': ' . ( 'Y' === $v['result'] ? 'passed' : ( 'N' === $v['result'] ? 'defeated' : $v['result'] ) ) . " {$v['yea']} to {$v['nay']}" . ( $v['parties'] ? "; parties: {$v['parties']}" : '' );
			}
		}

		// A sample of the debate: longest speeches, spread over stages and parties.
		$cands = $this->db->query( "SELECT d.statement_id, d.stage, d.spoken_at, d.who, COALESCE(p.short_en, p.name_en, '') party, d.wordcount
			FROM bill_debates d LEFT JOIN parties p ON p.party_id=d.party_id
			WHERE d.bill_id=$id AND d.doc_type='D' AND d.wordcount >= 150 ORDER BY d.wordcount DESC LIMIT 200" )->fetchAll();
		$pick = [];
		$seen = [];
		foreach ( $cands as $c ) {
			$key = $c['stage'] . '|' . $c['party'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$pick[]       = $c;
			if ( count( $pick ) >= self::SPEECHES ) {
				break;
			}
		}
		if ( $pick ) {
			$texts = [];
			foreach ( $this->src->select( 'SELECT id, content_en FROM op_hansards_statement WHERE id IN (' . implode( ',', array_map( static fn( $p ) => (int) $p['statement_id'], $pick ) ) . ')' ) as $r ) {
				$texts[ (int) $r['id'] ] = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $r['content_en'] ) ) );
			}
			usort( $pick, static fn( $a, $b ) => strcmp( (string) $a['spoken_at'], (string) $b['spoken_at'] ) );
			$lines[] = "\n## House debate (sample of speeches, each shortened)";
			foreach ( $pick as $p ) {
				$body = $texts[ (int) $p['statement_id'] ] ?? '';
				if ( '' === $body ) {
					continue;
				}
				$lines[] = '- ' . substr( (string) $p['spoken_at'], 0, 10 ) . ( $p['stage'] ? ", stage {$p['stage']}" : '' ) . ", {$p['who']}" . ( $p['party'] ? " ({$p['party']})" : '' ) . ': ' . ( mb_strlen( $body ) > self::SPEECH_CHARS ? mb_substr( $body, 0, self::SPEECH_CHARS ) . ' [...]' : $body );
			}
		}
		return [ 'slug' => (string) $b['slug'], 'text' => implode( "\n", $lines ) ];
	}

	/* ------------------------------------------------------------------ model */

	private static function schema(): array {
		$s = [ 'type' => 'STRING' ];
		return [
			'type'       => 'OBJECT',
			'properties' => [
				'summary'       => $s + [ 'description' => '3 to 5 plain sentences on what the bill does.' ],
				'intent'        => $s + [ 'description' => 'The purpose the bill states, one or two sentences.' ],
				'intent_quote'  => $s + [ 'description' => 'Exact words from the material stating that purpose, or empty.' ],
				'changes'       => [ 'type' => 'ARRAY', 'items' => $s, 'description' => 'The main changes, 2 to 8 short items.' ],
				'debate'        => $s + [ 'description' => 'What each party said in the debate sample and how it voted, attributed by party. Empty if no debate or votes.' ],
				'imm_stance'    => [ 'type' => 'STRING', 'enum' => [ 'expands', 'restricts', 'mixed', 'procedural', 'unrelated' ] ],
				'imm_direction' => [ 'type' => 'STRING', 'enum' => [ 'increase', 'decrease', 'both', 'none' ] ],
				'imm_evidence'  => $s,
				'topics'        => [ 'type' => 'ARRAY', 'items' => $s ],
				'groups'        => [ 'type' => 'ARRAY', 'items' => $s ],
			],
			'required'   => [ 'summary', 'intent', 'intent_quote', 'changes', 'debate', 'imm_stance', 'imm_direction', 'imm_evidence', 'topics', 'groups' ],
		];
	}

	/** @return array<string,mixed>|\WP_Error */
	private function ask( string $material ) {
		$key = defined( 'PUBLICTECH_GEMINI_API_KEY' ) ? (string) PUBLICTECH_GEMINI_API_KEY : '';
		if ( '' === $key ) {
			return new \WP_Error( 'pt_bills_ai', 'Gemini key not configured' );
		}
		$body = [
			'systemInstruction' => [ 'parts' => [ [ 'text' => self::SYSTEM ] ] ],
			'contents'          => [ [ 'role' => 'user', 'parts' => [ [ 'text' => $material ] ] ] ],
			'generationConfig'  => [ 'temperature' => 0.2, 'maxOutputTokens' => 4096, 'responseMimeType' => 'application/json',
				'responseSchema' => self::schema(), 'thinkingConfig' => [ 'thinkingBudget' => 1024 ] ],
		];
		for ( $try = 1; $try <= 3; $try++ ) {
			$res = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/models/' . self::model() . ':generateContent', [
				'timeout' => 180,
				'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ],
				'body'    => wp_json_encode( $body ),
			] );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( 200 === $code ) {
				$data  = json_decode( (string) wp_remote_retrieve_body( $res ), true );
				$parts = (array) ( $data['candidates'][0]['content']['parts'] ?? [] );
				$text  = (string) ( end( $parts )['text'] ?? '' );
				$out   = json_decode( trim( preg_replace( '/^```(?:json)?\s*|\s*```$/', '', trim( $text ) ) ), true );
				if ( is_array( $out ) && isset( $out['summary'], $out['imm_stance'] ) ) {
					return $out;
				}
				$code = -1;
			}
			if ( in_array( $code, [ 0, -1, 429, 500, 502, 503, 504 ], true ) && $try < 3 ) {
				sleep( 5 * $try );
				continue;
			}
			return new \WP_Error( 'pt_bills_ai', 'model HTTP ' . $code );
		}
		return new \WP_Error( 'pt_bills_ai', 'model failed' );
	}

	/**
	 * Replace em and en dashes in every string: a spaced dash or a dash between words becomes ", ", a dash between
	 * numbers (ranges) becomes " to ".
	 *
	 * @param array<string,mixed> $out
	 * @return array{0:array<string,mixed>,1:int}
	 */
	public static function no_dashes( array $out ): array {
		$fixes = 0;
		$fix   = static function ( $v ) use ( &$fix, &$fixes ) {
			if ( is_array( $v ) ) {
				return array_map( $fix, $v );
			}
			if ( ! is_string( $v ) || ! preg_match( '/[—–]/u', $v ) ) {
				return $v;
			}
			++$fixes;
			$v = preg_replace( '/(\d)\s*[—–]\s*(\d)/u', '$1 to $2', $v );
			$v = preg_replace( '/\s*[—–]\s*/u', ', ', $v );
			return preg_replace( '/,\s*([,.;:])/u', '$1', $v );
		};
		foreach ( $out as $k => $v ) {
			if ( 'imm_evidence' !== $k && 'intent_quote' !== $k ) { // quotes stay verbatim
				$out[ $k ] = $fix( $v );
			}
		}
		return [ $out, $fixes ];
	}

	/** True when $quote appears in $material, ignoring spacing, case and quote-mark style. */
	public static function quote_in( string $quote, string $material ): bool {
		$norm = static fn( string $s ) => trim( preg_replace( '/\s+/u', ' ', mb_strtolower( str_replace( [ '’', '‘', '“', '”' ], [ "'", "'", '"', '"' ], $s ) ) ) );
		$q    = rtrim( $norm( $quote ), ' .' );
		return '' !== $q && mb_strlen( $q ) >= 12 && false !== mb_strpos( $norm( $material ), $q );
	}

	/* ------------------------------------------------------------------ save */

	/** @param array<string,mixed> $o */
	private function save( int $id, array $o, string $hash ): void {
		$changes = implode( "\n", array_map( static fn( $c ) => '- ' . trim( (string) $c ), (array) ( $o['changes'] ?? [] ) ) );
		$intent  = trim( (string) $o['intent'] ) . ( '' !== trim( (string) ( $o['intent_quote'] ?? '' ) ) ? "\n\"" . trim( (string) $o['intent_quote'] ) . '"' : '' );
		$st      = $this->db->prepare( "INSERT INTO bill_insights (bill_id, imm_stance, imm_direction, imm_evidence, imm_method,
				imm_ai_stance, imm_ai_direction,
				ai_summary, ai_intent, ai_changes, ai_debate, ai_model, ai_prompt_version, ai_input_hash, ai_at)
			VALUES (?,?,?,?, 'ai', ?,?, ?,?,?,?,?,?,?, UTC_TIMESTAMP())
			ON DUPLICATE KEY UPDATE
				imm_stance       = IF(imm_reviewed=1 OR imm_method='human', imm_stance, VALUES(imm_stance)),
				imm_direction    = IF(imm_reviewed=1 OR imm_method='human', imm_direction, VALUES(imm_direction)),
				imm_evidence     = IF(imm_reviewed=1 OR imm_method='human', imm_evidence, VALUES(imm_evidence)),
				imm_method       = IF(imm_reviewed=1 OR imm_method='human', imm_method, 'ai'),
				imm_ai_stance    = VALUES(imm_ai_stance),
				imm_ai_direction = VALUES(imm_ai_direction),
				ai_summary=VALUES(ai_summary), ai_intent=VALUES(ai_intent), ai_changes=VALUES(ai_changes), ai_debate=VALUES(ai_debate),
				ai_model=VALUES(ai_model), ai_prompt_version=VALUES(ai_prompt_version), ai_input_hash=VALUES(ai_input_hash), ai_at=VALUES(ai_at)" );
		$st->execute( [ $id, $o['imm_stance'], $o['imm_direction'], (string) $o['imm_evidence'] ?: null,
			$o['imm_stance'], $o['imm_direction'],
			trim( (string) $o['summary'] ), $intent, $changes, trim( (string) $o['debate'] ) ?: null,
			self::model(), self::PROMPT_VERSION, $hash ] );

		$this->db->prepare( "DELETE FROM bill_tags WHERE bill_id=? AND source='ai'" )->execute( [ $id ] );
		$ins = $this->db->prepare( "INSERT IGNORE INTO bill_tags (bill_id, kind, tag, source) VALUES (?,?,?,'ai')" );
		foreach ( [ 'topic' => 'topics', 'group' => 'groups' ] as $kind => $field ) {
			foreach ( array_slice( (array) ( $o[ $field ] ?? [] ), 0, 6 ) as $tag ) {
				$tag = mb_substr( trim( mb_strtolower( (string) $tag ) ), 0, 100 );
				if ( '' !== $tag ) {
					$ins->execute( [ $id, $kind, $tag ] );
				}
			}
		}
	}
}
