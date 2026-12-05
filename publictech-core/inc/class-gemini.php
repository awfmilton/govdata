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

	/**
	 * Video with Gemini Omni (Interactions API), for WP-CLI:
	 *
	 *   wp govdata-gemini video --prompt-file=<txt> --out=<mp4> [--images=a.png,b.jpg] [--video=in.mp4]
	 *       [--duration=4] [--aspect=9:16] [--resolution=1080p] [--model=gemini-omni-1.2-flash]
	 *
	 * --images are reference images (up to 6); --video is a clip to edit (15 seconds or less). The prompt is plain text.
	 */
	public static function cli_video( $args, $assoc ): void {
		foreach ( [ 'prompt-file', 'out' ] as $k ) {
			if ( empty( $assoc[ $k ] ) ) {
				\WP_CLI::error( "--$k is required" );
			}
		}
		$key = defined( 'PUBLICTECH_GEMINI_API_KEY' ) ? (string) PUBLICTECH_GEMINI_API_KEY : '';
		if ( '' === $key ) {
			\WP_CLI::error( 'Gemini key not configured' );
		}
		$model  = preg_match( '/^[a-z0-9.\-]+$/', (string) ( $assoc['model'] ?? '' ) ) ? (string) $assoc['model'] : 'gemini-omni-1.2-flash';
		$input  = [];
		$mime   = [ 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'mp4' => 'video/mp4' ];
		$add    = static function ( string $path, string $type ) use ( &$input, $mime ) {
			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( ! is_readable( $path ) || ! isset( $mime[ $ext ] ) ) {
				\WP_CLI::error( "unreadable or unsupported file: $path" );
			}
			$input[] = [ 'type' => $type, 'mime_type' => $mime[ $ext ], 'data' => base64_encode( (string) file_get_contents( $path ) ) ];
		};
		if ( ! empty( $assoc['video'] ) ) {
			$add( (string) $assoc['video'], 'video' );
		}
		foreach ( array_filter( explode( ',', (string) ( $assoc['images'] ?? '' ) ) ) as $img ) {
			$add( trim( $img ), 'image' );
		}
		$input[] = [ 'type' => 'text', 'text' => (string) file_get_contents( (string) $assoc['prompt-file'] ) ];
		$format  = [ 'type' => 'video', 'aspect_ratio' => (string) ( $assoc['aspect'] ?? '9:16' ), 'resolution' => (string) ( $assoc['resolution'] ?? '1080p' ) ];
		if ( empty( $assoc['video'] ) ) {
			$format['duration'] = max( 3, min( 15, (int) ( $assoc['duration'] ?? 6 ) ) ) . 's';
		}
		$body = [ 'model' => $model, 'input' => [ [ 'type' => 'user_input', 'content' => $input ] ], 'response_format' => $format ];
		$t    = microtime( true );
		$res  = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/interactions', [
			'timeout' => 900,
			'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ],
			'body'    => wp_json_encode( $body ),
		] );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			\WP_CLI::error( 'HTTP ' . $code . ': ' . ( is_wp_error( $res ) ? $res->get_error_message() : substr( (string) wp_remote_retrieve_body( $res ), 0, 600 ) ) );
		}
		$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		foreach ( (array) ( $j['steps'] ?? [] ) as $step ) {
			foreach ( (array) ( $step['content'] ?? [] ) as $c ) {
				if ( 'video' === ( $c['type'] ?? '' ) && ! empty( $c['data'] ) ) {
					file_put_contents( (string) $assoc['out'], base64_decode( (string) $c['data'] ) );
					\WP_CLI::success( sprintf( 'saved %s (%d bytes) in %ds, status %s', $assoc['out'], filesize( (string) $assoc['out'] ), microtime( true ) - $t, $j['status'] ?? '?' ) );
					return;
				}
			}
		}
		\WP_CLI::error( 'no video in the response (status ' . ( $j['status'] ?? '?' ) . ')' );
	}

	/**
	 * One-off multimodal request, for WP-CLI:
	 *
	 *   wp govdata-gemini ask --prompt-file=<txt> --out=<file> [--files=a.png,b.mp3,c.php] [--model=gemini-3.8-flash]
	 *       [--json] [--search] [--max-tokens=<n>] [--thinking=<n>] [--base=<dir>] [--timeout=<s>]
	 *
	 * Media files (png, jpg, webp, mp3, wav, ogg, aac, flac, mp4, pdf) are sent inline before the prompt. Text files
	 * (txt, md, php, js, css, json, sql, html, csv, yml, xml) are sent as text parts headed "=== FILE: <name> ===",
	 * with the name relative to --base when given. --files may also be "@list.txt", one path per line. With --json the
	 * reply is requested as JSON. With --search the model may use Google Search grounding; the sources it used are
	 * written to <out>.sources.json. The text of the first candidate is written to --out. Public material only.
	 */
	public static function cli_ask( $args, $assoc ): void {
		foreach ( [ 'prompt-file', 'out' ] as $k ) {
			if ( empty( $assoc[ $k ] ) ) {
				\WP_CLI::error( "--$k is required" );
			}
		}
		$key = defined( 'PUBLICTECH_GEMINI_API_KEY' ) ? (string) PUBLICTECH_GEMINI_API_KEY : '';
		if ( '' === $key ) {
			\WP_CLI::error( 'Gemini key not configured' );
		}
		$model = (string) preg_replace( '#^models/#', '', (string) ( $assoc['model'] ?? '' ) );
		$model = preg_match( '/^[a-z0-9.\-]+$/', $model ) ? $model : 'gemini-3.8-flash';
		$mime  = [ 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'mp3' => 'audio/mp3', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'aac' => 'audio/aac', 'flac' => 'audio/flac', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf' ];
		$text  = [ 'txt', 'md', 'php', 'js', 'css', 'json', 'sql', 'html', 'csv', 'yml', 'yaml', 'xml' ];
		$base  = isset( $assoc['base'] ) ? rtrim( (string) $assoc['base'], '/' ) . '/' : '';
		$list  = (string) ( $assoc['files'] ?? '' );
		$files = 0 === strpos( $list, '@' ) && is_readable( substr( $list, 1 ) )
			? (array) file( substr( $list, 1 ), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES )
			: explode( ',', $list );
		$parts = [];
		foreach ( array_filter( array_map( 'trim', $files ) ) as $f ) {
			$ext = strtolower( pathinfo( $f, PATHINFO_EXTENSION ) );
			if ( ! is_readable( $f ) || ( ! isset( $mime[ $ext ] ) && ! in_array( $ext, $text, true ) ) ) {
				\WP_CLI::error( "unreadable or unsupported file: $f" );
			}
			$name = '' !== $base && 0 === strpos( $f, $base ) ? substr( $f, strlen( $base ) ) : basename( $f );
			if ( isset( $mime[ $ext ] ) ) {
				$parts[] = [ 'text' => "=== ATTACHMENT: $name ===" ];
				$parts[] = [ 'inline_data' => [ 'mime_type' => $mime[ $ext ], 'data' => base64_encode( (string) file_get_contents( $f ) ) ] ];
			} else {
				$parts[] = [ 'text' => "=== FILE: $name ===\n" . (string) file_get_contents( $f ) . "\n=== END FILE: $name ===" ];
			}
		}
		$parts[] = [ 'text' => (string) file_get_contents( (string) $assoc['prompt-file'] ) ];
		$body    = [ 'contents' => [ [ 'role' => 'user', 'parts' => $parts ] ] ];
		$gen     = [];
		if ( isset( $assoc['json'] ) ) {
			$gen['responseMimeType'] = 'application/json';
		}
		if ( ! empty( $assoc['max-tokens'] ) ) {
			$gen['maxOutputTokens'] = max( 256, min( 65536, (int) $assoc['max-tokens'] ) );
		}
		if ( isset( $assoc['thinking'] ) ) {
			$gen['thinkingConfig'] = [ 'thinkingBudget' => (int) $assoc['thinking'] ];
		}
		if ( $gen ) {
			$body['generationConfig'] = $gen;
		}
		if ( isset( $assoc['search'] ) ) {
			$body['tools'] = [ [ 'google_search' => new \stdClass() ] ];
		}
		$t    = microtime( true );
		$res  = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', [
			'timeout' => max( 30, min( 1800, (int) ( $assoc['timeout'] ?? 600 ) ) ),
			'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ],
			'body'    => wp_json_encode( $body ),
		] );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			\WP_CLI::error( 'HTTP ' . $code . ': ' . ( is_wp_error( $res ) ? $res->get_error_message() : substr( (string) wp_remote_retrieve_body( $res ), 0, 600 ) ) );
		}
		$j    = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$cand = (array) ( $j['candidates'][0] ?? [] );
		$out  = '';
		foreach ( (array) ( $cand['content']['parts'] ?? [] ) as $p ) {
			if ( empty( $p['thought'] ) ) {
				$out .= (string) ( $p['text'] ?? '' );
			}
		}
		file_put_contents( (string) $assoc['out'], $out );
		if ( isset( $assoc['search'] ) ) {
			$gm  = (array) ( $cand['groundingMetadata'] ?? [] );
			$src = [
				'queries' => (array) ( $gm['webSearchQueries'] ?? [] ),
				'sources' => array_map( static fn( $c ) => [ 'title' => (string) ( $c['web']['title'] ?? '' ), 'uri' => (string) ( $c['web']['uri'] ?? '' ) ], (array) ( $gm['groundingChunks'] ?? [] ) ),
			];
			file_put_contents( (string) $assoc['out'] . '.sources.json', wp_json_encode( $src, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		}
		$use = (array) ( $j['usageMetadata'] ?? [] );
		\WP_CLI::success( sprintf( 'saved %s (%d bytes) with %s in %ds; finish %s; tokens in %d, out %d', $assoc['out'], strlen( $out ), $j['modelVersion'] ?? $model, microtime( true ) - $t,
			$cand['finishReason'] ?? '?', (int) ( $use['promptTokenCount'] ?? 0 ), (int) ( $use['candidatesTokenCount'] ?? 0 ) ) );
	}
}
