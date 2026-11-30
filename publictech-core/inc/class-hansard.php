<?php
/**
 * /hansard/ — search the House of Commons debates and committee evidence (1994 onward, English and French).
 *
 * The search itself runs on hansard.govdata.ca (DreamHost: SQLite FTS5 index + static transcript pages, built on
 * govdata-serving by database/hansard/build_site.py). This page is only the search form; the visitor's browser
 * calls https://hansard.govdata.ca/search.php directly, so WordPress and the database server do no searching.
 *
 * Owner rule: Hansard text is free for personal use, always. Hansard pages never count toward the anonymous
 * data-page allowance (Access_Gate), and every paid tier says Hansard access is always free (Access_Tiers).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Hansard {

	public const QV = 'pt_hansard';

	/** Where search and transcripts live. */
	public const SITE = 'https://hansard.govdata.ca';

	/** Bump when the rewrite rules change; the rules are flushed once per value. */
	private const REWRITE_VERSION = '1';

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'init', [ $this, 'register_rewrites' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_filter( 'template_include', [ $this, 'template' ] );
		add_filter( 'document_title_parts', [ $this, 'title' ] );
		add_filter( 'publictech_force_assets', [ $this, 'force_assets' ] );
		// Free, always: never a gated data page, and exempt even if another filter marks it as one.
		add_filter( 'publictech_gate_is_data_page', [ $this, 'not_data_page' ], 99 );
		add_filter( 'publictech_gate_exempt', [ $this, 'exempt' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = self::QV;
		return $vars;
	}

	public function register_rewrites(): void {
		add_rewrite_rule( '^hansard/?$', 'index.php?' . self::QV . '=1', 'top' );
		if ( get_option( 'pt_hansard_rewrite_v' ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'pt_hansard_rewrite_v', self::REWRITE_VERSION, false );
		}
	}

	public static function is_hansard(): bool {
		return '1' === (string) get_query_var( self::QV );
	}

	public function template( string $template ): string {
		return self::is_hansard() ? ( locate_template( 'hansard.php' ) ?: $template ) : $template;
	}

	public function title( array $parts ): array {
		if ( self::is_hansard() ) {
			$parts['title'] = __( 'Hansard: search the House of Commons debates', 'publictech-core' );
		}
		return $parts;
	}

	public function force_assets( bool $force ): bool {
		return $force || self::is_hansard();
	}

	public function not_data_page( bool $is ): bool {
		return self::is_hansard() ? false : $is;
	}

	public function exempt( bool $exempt ): bool {
		return $exempt || self::is_hansard();
	}

	public function body_class( array $classes ): array {
		if ( self::is_hansard() ) {
			$classes[] = 'pt-hansard-page';
		}
		return $classes;
	}

	/* ---------- links used by MP, bill and country pages ---------- */

	/** /hansard/ with a prefilled search. Keys: q, speaker, bill (<session>/<number>), kind, sort. */
	public static function url( array $args = [] ): string {
		$args = array_filter( $args, static fn( $v ) => null !== $v && '' !== $v );
		return add_query_arg( array_map( 'rawurlencode', $args ), home_url( '/hansard/' ) );
	}

	/** Statements by one MP (openparliament politician id, the MP post's op_politician_id meta). */
	public static function speaker_url( int $op_politician_id ): string {
		return $op_politician_id > 0 ? self::url( [ 'speaker' => $op_politician_id, 'sort' => 'newest' ] ) : '';
	}

	/** Debate on one bill: session like "45-1", number like "C-5". */
	public static function bill_url( string $session, string $number ): string {
		$session = trim( $session );
		$number  = strtoupper( trim( $number ) );
		if ( ! preg_match( '/^\d{2}-\d$/', $session ) || ! preg_match( '/^[CS]-\d{1,4}[A-Z]?$/', $number ) ) {
			return '';
		}
		return self::url( [ 'bill' => $session . '/' . $number, 'sort' => 'oldest' ] );
	}

	/** Where a country is mentioned in the House: an exact-phrase search for its name. */
	public static function mention_url( string $name ): string {
		$name = trim( str_replace( '"', '', $name ) );
		return '' === $name ? '' : self::url( [ 'q' => '"' . $name . '"', 'kind' => 'house', 'sort' => 'newest' ] );
	}

	/** The one sentence every paid tier carries (owner rule). */
	public static function free_note(): string {
		return Access_Tiers::hansard_note();
	}
}
