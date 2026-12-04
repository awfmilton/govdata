<?php
/**
 * Small Gemini client for batch jobs (WP-CLI): one structured-JSON request with retries. The key comes from
 * PUBLICTECH_GEMINI_API_KEY (~/govdata-private/ai-secrets.php); the model from PUBLICTECH_AI_MODEL.
 * Callers send public material only, never a visitor's question or query results.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Gemini {

	public static function model(): string {
		$m = defined( 'PUBLICTECH_AI_MODEL' ) ? (string) PUBLICTECH_AI_MODEL : AI_Search::DEFAULT_MODEL;
		return preg_match( '/^[a-z0-9.\-]+$/', $m ) ? $m : AI_Search::DEFAULT_MODEL;
	}

	public static function configured(): bool {
		return defined( 'PUBLICTECH_GEMINI_API_KEY' ) && '' !== (string) PUBLICTECH_GEMINI_API_KEY;
	}

	/**
	 * @param array<string,mixed> $schema Gemini response schema (OBJECT).
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function json( string $system, string $user, array $schema, int $max_tokens = 2048, int $thinking = 512 ) {
		if ( ! self::configured() ) {
			return new \WP_Error( 'pt_gemini', 'Gemini key not configured' );
		}
		$body = [
			'systemInstruction' => [ 'parts' => [ [ 'text' => $system ] ] ],
			'contents'          => [ [ 'role' => 'user', 'parts' => [ [ 'text' => $user ] ] ] ],
			'generationConfig'  => [ 'temperature' => 0.2, 'maxOutputTokens' => $max_tokens, 'responseMimeType' => 'application/json',
				'responseSchema' => $schema, 'thinkingConfig' => [ 'thinkingBudget' => $thinking ] ],
		];
		$code = 0;
		for ( $try = 1; $try <= 3; $try++ ) {
			$res  = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/models/' . self::model() . ':generateContent', [
				'timeout' => 120,
				'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => (string) PUBLICTECH_GEMINI_API_KEY ],
				'body'    => wp_json_encode( $body ),
			] );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( 200 === $code ) {
				$data  = json_decode( (string) wp_remote_retrieve_body( $res ), true );
				$parts = (array) ( $data['candidates'][0]['content']['parts'] ?? [] );
				$text  = (string) ( end( $parts )['text'] ?? '' );
				$out   = json_decode( trim( (string) preg_replace( '/^```(?:json)?\s*|\s*```$/', '', trim( $text ) ) ), true );
				if ( is_array( $out ) ) {
					return $out;
				}
				$code = -1;
			}
			if ( in_array( $code, [ 0, -1, 429, 500, 502, 503, 504 ], true ) && $try < 3 ) {
				sleep( 4 * $try );
				continue;
			}
			break;
		}
		return new \WP_Error( 'pt_gemini', 'model HTTP ' . $code );
	}

	/**
	 * House style: no em or en dashes, except inside the given protected strings (official riding names such as
	 * "Kitchener—Conestoga"). Ranges become "to", other dashes a comma.
	 *
	 * @param list<string> $keep
	 * @return array{0:string,1:int} [text, number of fixes]
	 */
	public static function no_dashes( string $text, array $keep = [] ): array {
		$hold = [];
		foreach ( array_filter( array_unique( $keep ) ) as $i => $k ) {
			if ( preg_match( '/[—–]/u', $k ) && false !== mb_strpos( $text, $k ) ) {
				$hold[ "\x01" . $i . "\x01" ] = $k;
				$text                         = str_replace( $k, "\x01" . $i . "\x01", $text );
			}
		}
		$n    = preg_match_all( '/[—–]/u', $text );
		$text = (string) preg_replace( '/(\d)\s*[—–]\s*(\d)/u', '$1 to $2', $text );
		$text = (string) preg_replace( '/\s*[—–]\s*/u', ', ', $text );
		$text = (string) preg_replace( '/,\s*([,.;:])/u', '$1', $text );
		return [ strtr( $text, $hold ), (int) $n ];
	}

	/**
	 * Batch job for WP-CLI: send items to Gemini in groups and write one JSON line per result.
	 *
	 *   wp govdata-gemini batch --system=<file> --schema=<file> --in=<items.jsonl> --out=<results.jsonl> [--size=150]
	 *
	 * Each input line is a JSON object with an "id". A group is sent as {"items":[...]} after the prompt; the model must
	 * answer {"results":[{"id":...,...}]} matching --schema (the schema of ONE result object). Results whose id was not
	 * in the group are dropped; ids the model skipped are retried once, then reported. Resumable: ids already in --out
	 * are skipped.
	 */
	public static function cli_batch( $args, $assoc ): void {
		foreach ( [ 'system', 'schema', 'in', 'out' ] as $k ) {
			if ( empty( $assoc[ $k ] ) ) {
				\WP_CLI::error( "--$k is required" );
			}
		}
		$prompt = (string) file_get_contents( $assoc['system'] );
		$one    = json_decode( (string) file_get_contents( $assoc['schema'] ), true );
		if ( ! $prompt || ! is_array( $one ) ) {
			\WP_CLI::error( 'prompt or schema file unreadable' );
		}
		$schema = [ 'type' => 'OBJECT', 'properties' => [ 'results' => [ 'type' => 'ARRAY', 'items' => $one ] ], 'required' => [ 'results' ] ];
		$done   = [];
		if ( is_readable( $assoc['out'] ) ) {
			foreach ( file( $assoc['out'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $l ) {
				$r = json_decode( $l, true );
				if ( isset( $r['id'] ) ) {
					$done[ (string) $r['id'] ] = true;
				}
			}
		}
		$items = [];
		foreach ( file( $assoc['in'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $l ) {
			$r = json_decode( $l, true );
			if ( isset( $r['id'] ) && ! isset( $done[ (string) $r['id'] ] ) ) {
				$items[] = $r;
			}
		}
		$size = max( 1, min( 400, (int) ( $assoc['size'] ?? 150 ) ) );
		$out  = fopen( $assoc['out'], 'a' );
		$miss = [];
		$n    = 0;
		foreach ( array_chunk( $items, $size ) as $g => $group ) {
			foreach ( [ $group, null ] as $attempt => $send ) {
				if ( null === $send ) {
					$send = array_values( array_filter( $group, static fn( $it ) => isset( $miss[ (string) $it['id'] ] ) ) );
					if ( ! $send ) {
						break;
					}
				}
				$res = self::json( $prompt, wp_json_encode( [ 'items' => $send ], JSON_UNESCAPED_UNICODE ), $schema, 32768, 1024 );
				$want = array_flip( array_map( static fn( $it ) => (string) $it['id'], $send ) );
				if ( ! is_wp_error( $res ) ) {
					foreach ( (array) ( $res['results'] ?? [] ) as $r ) {
						$id = (string) ( $r['id'] ?? '' );
						if ( isset( $want[ $id ] ) ) {
							fwrite( $out, wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) . "\n" );
							unset( $want[ $id ], $miss[ $id ] );
							++$n;
						}
					}
				}
				foreach ( array_keys( $want ) as $id ) {
					$miss[ (string) $id ] = true;
				}
			}
			\WP_CLI::log( sprintf( 'group %d: %d results so far, %d missing', $g + 1, $n, count( $miss ) ) );
		}
		fclose( $out );
		\WP_CLI::success( "$n results written; " . count( $miss ) . ' ids without a result' . ( $miss ? ': ' . implode( ',', array_slice( array_keys( $miss ), 0, 20 ) ) : '' ) );
	}
}
