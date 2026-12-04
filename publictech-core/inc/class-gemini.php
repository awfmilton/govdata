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
}
