<?php
/**
 * Federal bill pages, bills index, recorded vote pages and MP vote records:
 *
 *   /bill/<session>/<number>/                  one bill (bill.php)
 *   /bill/<session>/<number>/vote/<division>/  one recorded House vote on that bill (bill-vote.php)
 *   /bills/                                    searchable, filterable bills index and CSV download (bills-index.php)
 *   /bills/votes/<politician_id>/              one MP's recorded votes on bills (bills-mp-votes.php)
 *
 * No WordPress posts: rewrite rules route these URLs to theme templates, and all data comes from the
 * govdata_bills MySQL database (Multi_DB alias Bills_DB::ALIAS). All queries are prepared and read-only,
 * cached in transients with short miss caching, and fail soft on database errors.
 *
 * Data: LEGISinfo (Parliament of Canada), House of Commons recorded divisions and openparliament.ca
 * (non-commercial use only).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Bill_Pages {

	public const QV              = 'pt_bill';
	public const QV_VOTE         = 'pt_bill_vote';
	public const QV_INDEX        = 'pt_bills_index';
	public const QV_MP           = 'pt_bills_mp';
	public const NC_KEY          = 'bills';
	public const TTL             = 21600; // 6 * HOUR_IN_SECONDS.
	public const PER_PAGE        = 50;
	public const INLINE_VOTES    = 6;
	public const CSV_MAX         = 10000;
	public const SITEMAP_PAGE    = 2000;
	public const REWRITE_VERSION = '1';
	public const MAIL            = 'alex@tbay.tk';

	private const MISS_TTL = 900; // 15 minutes.

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/** @var array<string,mixed> per-request memo */
	private array $memo = [];

	private function __construct() {
		add_action( 'init', [ $this, 'register_rewrites' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( 'template_redirect', [ $this, 'early_canonical' ], 0 );
		add_action( 'template_redirect', [ $this, 'resolve' ], 5 );
		add_action( 'template_redirect', [ $this, 'maybe_csv' ], 6 );
		add_filter( 'template_include', [ $this, 'template' ] );
		add_filter( 'document_title_parts', [ $this, 'title' ] );
		add_action( 'wp_head', [ $this, 'head' ], 2 );
		add_filter( 'wp_robots', [ $this, 'robots' ] );
		add_filter( 'redirect_canonical', [ $this, 'no_canonical_guess' ] );
		add_filter( 'publictech_force_assets', [ $this, 'force_assets' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_filter( 'publictech_gate_is_data_page', [ $this, 'gate_is_data_page' ] );
		add_filter( 'publictech_nc_page_key', [ $this, 'nc_page_key' ] );
		add_filter( 'publictech_site_card_description', [ $this, 'site_card_description' ] );
		add_action( 'rest_api_init', [ $this, 'rest' ] );
		add_filter( 'wp_rest_search_handlers', [ $this, 'rest_search_handlers' ] );
		add_action( 'publictech_search_results_before', [ $this, 'render_search_panel' ] );
		add_action( 'init', [ $this, 'sitemaps' ], 20 );
	}

	/* ---------- rewrites and query vars ---------- */

	public function add_query_vars( array $vars ): array {
		$vars[] = self::QV;
		$vars[] = self::QV_VOTE;
		$vars[] = self::QV_INDEX;
		$vars[] = self::QV_MP;
		return $vars;
	}

	public function register_rewrites(): void {
		add_rewrite_rule(
			'^bill/(\d{1,2}-\d/[a-zA-Z]-\d{1,4}[a-zA-Z]?)/vote/(\d{1,9})/?$',
			'index.php?' . self::QV . '=$matches[1]&' . self::QV_VOTE . '=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^bill/(\d{1,2}-\d/[a-zA-Z]-\d{1,4}[a-zA-Z]?)/?$',
			'index.php?' . self::QV . '=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^bills/votes/(\d{1,9})/?$',
			'index.php?' . self::QV_MP . '=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^bills/?$',
			'index.php?' . self::QV_INDEX . '=1',
			'top'
		);
		if ( get_option( 'pt_bill_rewrite_v' ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'pt_bill_rewrite_v', self::REWRITE_VERSION, false );
		}
	}

	/* ---------- request helpers ---------- */

	public static function slug(): string {
		$raw = (string) get_query_var( self::QV );
		if ( '' === $raw ) {
			return '';
		}
		$parsed = self::parse_slug( $raw );
		return $parsed ? strtolower( $parsed['session'] . '/' . $parsed['number'] ) : '';
	}

	public static function vote_number(): int {
		$n = (int) get_query_var( self::QV_VOTE );
		return $n > 0 ? $n : 0;
	}

	public static function mp_pid(): int {
		$n = (int) get_query_var( self::QV_MP );
		return $n > 0 ? $n : 0;
	}

	public static function is_bill(): bool {
		return '' !== self::slug();
	}

	public static function is_vote(): bool {
		return '' !== self::slug() && self::vote_number() > 0;
	}

	public static function is_index(): bool {
		return '1' === (string) get_query_var( self::QV_INDEX );
	}

	public static function is_mp_votes(): bool {
		return self::mp_pid() > 0;
	}

	public static function is_bills_page(): bool {
		return self::is_bill()
			|| self::is_index()
			|| self::is_mp_votes()
			|| ( class_exists( Bill_Labels::class ) && Bill_Labels::is_review() );
	}

	/* ---------- URL helpers (pure) ---------- */

	public static function url( string $slug ): string {
		return home_url( '/bill/' . strtolower( trim( $slug, '/' ) ) . '/' );
	}

	public static function vote_url( string $slug, int $division ): string {
		return home_url( '/bill/' . strtolower( trim( $slug, '/' ) ) . '/vote/' . $division . '/' );
	}

	/**
	 * Bills index URL with non-empty query arguments attached.
	 *
	 * @param array<string,mixed> $args
	 */
	public static function index_url( array $args = [] ): string {
		$base = home_url( '/bills/' );
		$keep = [];
		foreach ( $args as $k => $v ) {
			if ( null === $v || '' === $v || 0 === $v || '0' === $v || false === $v ) {
				continue;
			}
			$keep[ (string) $k ] = $v;
		}
		return $keep ? (string) add_query_arg( $keep, $base ) : $base;
	}

	public static function mp_votes_url( int $pid ): string {
		return home_url( '/bills/votes/' . $pid . '/' );
	}

	public static function hansard_page_url( string $path ): string {
		if ( '' === $path || str_starts_with( $path, '/' ) || str_contains( $path, '..' ) || str_contains( $path, '//' ) ) {
			return '';
		}
		if ( ! preg_match( '/\A[a-z0-9\/_#.-]+\z/', $path ) ) {
			return '';
		}
		return 'https://hansard.govdata.ca/en/' . $path;
	}

	public static function hansard_search_url( string $session, string $number ): string {
		return (string) add_query_arg(
			[
				'bill' => $session . '/' . strtoupper( $number ),
				'sort' => 'oldest',
			],
			home_url( '/hansard/' )
		);
	}

	public static function legisinfo_url( string $session, string $number ): string {
		return 'https://www.parl.ca/legisinfo/en/bill/' . rawurlencode( $session ) . '/' . rawurlencode( strtolower( $number ) );
	}

	public static function commons_vote_url( string $session, int $division ): string {
		$parts = explode( '-', $session, 2 );
		$parl  = (int) ( $parts[0] ?? 0 );
		$sess  = (int) ( $parts[1] ?? 0 );
		if ( $parl <= 0 || $sess <= 0 || $division <= 0 ) {
			return '';
		}
		return 'https://www.ourcommons.ca/Members/en/votes/' . $parl . '/' . $sess . '/' . $division;
	}

	public static function justice_laws_url( string $act ): string {
		return 'https://laws-lois.justice.gc.ca/Search/Search.aspx?txtS3archA11='
			. rawurlencode( '"' . $act . '"' )
			. '&ddC0nt3ntTyp3=Acts';
	}

	public static function statute_url( int $year, int $chapter ): string {
		if ( $year < 2001 || $chapter <= 0 ) {
			return '';
		}
		return 'https://laws-lois.justice.gc.ca/eng/AnnualStatutes/' . $year . '_' . $chapter . '/';
	}

	/**
	 * House style: source text (Hansard headings, division wording, titles) is shown without em or en dashes.
	 * A dash between numbers becomes " to ", any other becomes ": " (as in "Bill C-21: Time Allocation Motion").
	 */
	public static function undash( string $s ): string {
		if ( ! preg_match( '/[\x{2013}\x{2014}]/u', $s ) ) {
			return $s;
		}
		$s = (string) preg_replace( '/(\d)\s*[\x{2013}\x{2014}]\s*(\d)/u', '$1 to $2', $s );
		return (string) preg_replace( '/\s*[\x{2013}\x{2014}]\s*/u', ': ', $s );
	}

	/** mailto: link for corrections. */
	public static function mailto( string $subject, string $body = '' ): string {
		return 'mailto:' . self::MAIL . '?subject=' . rawurlencode( $subject ) . ( '' !== $body ? '&body=' . rawurlencode( $body ) : '' );
	}

	/* ---------- pure helpers ---------- */

	/**
	 * Parse a bill slug such as "45-1/c-3", "45-1/C-3", or "45-1/c-3/".
	 *
	 * @return array{session:string,number:string}|null
	 */
	public static function parse_slug( string $s ): ?array {
		$s = strtolower( trim( $s, '/' ) );
		if ( 1 !== substr_count( $s, '/' ) ) {
			return null;
		}
		[ $session, $number ] = explode( '/', $s, 2 );
		if ( ! preg_match( '/\A\d{1,2}-\d\z/', $session ) || ! preg_match( '/\A[a-z]-\d{1,4}[a-z]?\z/', $number ) ) {
			return null;
		}
		return [
			'session' => $session,
			'number'  => strtoupper( $number ),
		];
	}

	/** Classify LEGISinfo's bill_type string into government, private, senate or other. */
	public static function type_of( string $bill_type ): string {
		$t = trim( $bill_type );
		if ( '' === $t ) {
			return 'other';
		}
		if ( false !== stripos( $t, 'Government' ) ) {
			return 'government';
		}
		if ( false !== stripos( $t, 'Private Member' ) ) {
			return 'private';
		}
		if ( 0 === stripos( $t, 'Senate' ) ) {
			return 'senate';
		}
		return 'other';
	}

	public static function type_label( string $type ): string {
		return match ( $type ) {
			'government' => 'Government bill',
			'private'    => 'Private member’s bill',
			'senate'     => 'Senate public or private bill',
			default      => 'Bill',
		};
	}

	public static function outcome_label( string $o ): string {
		return match ( $o ) {
			'law'           => 'Became law',
			'active'        => 'Before Parliament',
			'died'          => 'Died on the order paper',
			'defeated'      => 'Defeated',
			'not_proceeded' => 'Not proceeded with',
			'pro_forma'     => 'Pro forma bill',
			default         => 'Unknown',
		};
	}

	public static function vote_type_label( string $t ): string {
		return match ( $t ) {
			'second_reading'     => 'Second reading',
			'third_reading'      => 'Third reading',
			'report_concurrence' => 'Report stage concurrence',
			'senate_amendments'  => 'Senate amendments',
			'report_amendment'   => 'Report stage amendment',
			'amendment'          => 'Amendment',
			'subamendment'       => 'Subamendment',
			'time_allocation'    => 'Time allocation',
			'previous_question'  => 'Previous question',
			'committee_report'   => 'Committee report',
			default              => 'Other motion',
		};
	}

	public static function vote_label( string $v ): string {
		return match ( strtoupper( trim( $v ) ) ) {
			'Y'     => 'Yea',
			'N'     => 'Nay',
			'P'     => 'Paired',
			'A'     => 'Did not vote',
			default => '',
		};
	}

	private static function ordinal( int $n ): string {
		$mod100 = $n % 100;
		if ( $mod100 >= 11 && $mod100 <= 13 ) {
			return $n . 'th';
		}
		return match ( $n % 10 ) {
			1       => $n . 'st',
			2       => $n . 'nd',
			3       => $n . 'rd',
			default => $n . 'th',
		};
	}

	public static function session_label( string $session ): string {
		if ( ! preg_match( '/\A(\d{1,2})-(\d)\z/', trim( $session ), $m ) ) {
			return $session;
		}
		return self::ordinal( (int) $m[1] ) . ' Parliament, ' . self::ordinal( (int) $m[2] ) . ' session';
	}

	private static function parse_ymd_ts( ?string $ymd ): ?int {
		$s = trim( (string) $ymd );
		if ( '' === $s || str_starts_with( $s, '0000-00-00' ) ) {
			return null;
		}
		$ts = strtotime( preg_match( '/\A\d{4}-\d{2}-\d{2}(?:\s+\d{2}:\d{2}:\d{2})?\z/', $s ) ? $s . ' UTC' : $s );
		return false === $ts ? null : $ts;
	}

	public static function fmt_date( ?string $ymd ): string {
		$ts = self::parse_ymd_ts( $ymd );
		return null === $ts ? '' : gmdate( 'F j, Y', $ts );
	}

	public static function stance_label( string $s ): string {
		return match ( $s ) {
			'expands'    => 'expands',
			'restricts'  => 'restricts',
			'mixed'      => 'mixed',
			'procedural' => 'neutral',
			default      => '',
		};
	}

	public static function direction_label( string $d ): string {
		return match ( $d ) {
			'increase' => 'mentions raising numbers or eligibility',
			'decrease' => 'mentions lowering numbers or removing people',
			'both'     => 'mentions both raising and lowering numbers',
			default    => '',
		};
	}

	/**
	 * Build a structured immigration label from a bill_insights row, or null when unlabelled or unrelated.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>|null
	 */
	public static function label_from_row( array $row ): ?array {
		$stance = trim( (string) ( $row['imm_stance'] ?? '' ) );
		if ( '' === $stance || 'unrelated' === $stance ) {
			return null;
		}
		$stance_lbl = self::stance_label( $stance );
		if ( '' === $stance_lbl ) {
			return null;
		}
		$direction = trim( (string) ( $row['imm_direction'] ?? '' ) );
		$label     = [
			'stance'          => $stance,
			'stance_label'    => $stance_lbl,
			'direction'       => $direction,
			'direction_label' => self::direction_label( $direction ),
			'evidence'        => trim( (string) ( $row['imm_evidence'] ?? '' ) ),
			'method'          => trim( (string) ( $row['imm_method'] ?? '' ) ),
			'reviewed'        => ! empty( $row['imm_reviewed'] ),
			'reviewed_at'     => trim( (string) ( $row['imm_reviewed_at'] ?? '' ) ),
		];
		$label['text'] = self::label_text( $label );
		return $label;
	}

	/** @param array<string,mixed> $label */
	public static function label_text( array $label ): string {
		$sl = (string) ( $label['stance_label'] ?? self::stance_label( (string) ( $label['stance'] ?? '' ) ) );
		if ( ! empty( $label['reviewed'] ) ) {
			$date = self::fmt_date( (string) ( $label['reviewed_at'] ?? '' ) );
			return '' !== $date
				? 'Immigration: ' . $sl . ', reviewed by govdata.ca on ' . $date
				: 'Immigration: ' . $sl . ', reviewed by govdata.ca';
		}
		return 'Immigration: ' . $sl . ', AI-assisted label, not yet reviewed by a person';
	}

	/** @param array<string,mixed> $label */
	public static function label_short( array $label ): string {
		$sl = (string) ( $label['stance_label'] ?? self::stance_label( (string) ( $label['stance'] ?? '' ) ) );
		if ( ! empty( $label['reviewed'] ) ) {
			$ts = self::parse_ymd_ts( (string) ( $label['reviewed_at'] ?? '' ) );
			return null !== $ts
				? $sl . ' (reviewed ' . gmdate( 'M j, Y', $ts ) . ')'
				: $sl . ' (reviewed)';
		}
		return $sl . ' (AI, not reviewed)';
	}

	/**
	 * Sanitize bills index GET filters against fixed allowlists.
	 *
	 * @param array<string,mixed> $raw
	 * @return array{q:string,session:string,type:string,status:string,party:int,tag:string,sort:string,dir:'asc'|'desc',page:int}
	 */
	public static function sanitize_filters( array $raw ): array {
		$q = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) ( $raw['q'] ?? '' ) ) ) ?? '' );
		$q = mb_substr( $q, 0, 80 );

		$session = trim( (string) ( $raw['session'] ?? '' ) );
		if ( ! preg_match( '/\A\d{1,2}-\d\z/', $session ) ) {
			$session = '';
		}

		$type = strtolower( trim( (string) ( $raw['type'] ?? '' ) ) );
		if ( ! in_array( $type, [ 'government', 'private', 'senate' ], true ) ) {
			$type = '';
		}

		$status = strtolower( trim( (string) ( $raw['status'] ?? '' ) ) );
		if ( ! in_array( $status, [ 'law', 'active', 'died', 'defeated', 'not_proceeded', 'pro_forma' ], true ) ) {
			$status = '';
		}

		$party = max( 0, (int) ( $raw['party'] ?? 0 ) );

		$tag = strtolower( trim( sanitize_text_field( (string) ( $raw['tag'] ?? '' ) ) ) );
		$tag = mb_substr( $tag, 0, 100 );

		$sort = strtolower( trim( (string) ( $raw['sort'] ?? '' ) ) );
		if ( ! in_array( $sort, [ 'introduced', 'number', 'session', 'title', 'outcome', 'votes' ], true ) ) {
			$sort = 'introduced';
		}

		$dir_raw = strtolower( trim( (string) ( $raw['dir'] ?? '' ) ) );
		$dir     = 'asc' === $dir_raw ? 'asc' : 'desc';

		$page = max( 1, (int) ( $raw['page'] ?? 1 ) );

		return [
			'q'       => $q,
			'session' => $session,
			'type'    => $type,
			'status'  => $status,
			'party'   => $party,
			'tag'     => $tag,
			'sort'    => $sort,
			'dir'     => $dir,
			'page'    => $page,
		];
	}

	/**
	 * Format one RFC 4180 CSV line with spreadsheet formula neutralisation.
	 *
	 * @param array<int,mixed> $cells
	 */
	public static function csv_line( array $cells ): string {
		$out = [];
		foreach ( $cells as $cell ) {
			$s = csv_safe_cell( null === $cell ? '' : (string) $cell );
			if ( false !== strpbrk( $s, "\",\r\n" ) ) {
				$s = '"' . str_replace( '"', '""', $s ) . '"';
			}
			$out[] = $s;
		}
		return implode( ',', $out ) . "\r\n";
	}

	/* ---------- request lifecycle ---------- */

	/**
	 * Case and trailing-slash fixes need no database: redirect before Access_Gate::gate (priority 1), so a visitor
	 * is not counted twice for /bill/45-1/C-3 and /bill/45-1/c-3/.
	 */
	public function early_canonical(): void {
		$canon = '';
		if ( self::is_vote() ) {
			$canon = self::vote_url( self::slug(), self::vote_number() );
		} elseif ( self::is_bill() ) {
			$canon = self::url( self::slug() );
		} elseif ( self::is_mp_votes() ) {
			$canon = self::mp_votes_url( self::mp_pid() );
		} elseif ( self::is_index() ) {
			$canon = self::index_url();
		}
		if ( '' === $canon ) {
			return;
		}
		$req_uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path    = (string) wp_parse_url( $req_uri, PHP_URL_PATH );
		if ( rawurldecode( $path ) === (string) wp_parse_url( $canon, PHP_URL_PATH ) ) {
			return;
		}
		$qs = (string) wp_parse_url( $req_uri, PHP_URL_QUERY );
		wp_safe_redirect( $canon . ( '' !== $qs ? '?' . $qs : '' ), 301 );
		exit;
	}

	/** Unknown bill, vote or MP: real 404. Non-canonical slug or missing trailing slash: 301. */
	public function resolve(): void {
		$canon = null;
		if ( self::is_vote() ) {
			$v = $this->vote( self::slug(), self::vote_number() );
			if ( ! $v ) {
				$this->not_found();
				return;
			}
			$canon = self::vote_url( (string) $v['bill']['slug'], (int) $v['number'] );
		} elseif ( self::is_bill() ) {
			$b = $this->bill( self::slug() );
			if ( ! $b ) {
				$this->not_found();
				return;
			}
			$canon = self::url( (string) $b['slug'] );
		} elseif ( self::is_mp_votes() ) {
			$all = ! empty( $_GET['all'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$m   = $this->mp_votes( self::mp_pid(), $all );
			if ( ! $m ) {
				$this->not_found();
				return;
			}
			$canon = self::mp_votes_url( self::mp_pid() );
		} elseif ( self::is_index() ) {
			$canon = self::index_url();
		}

		if ( $canon ) {
			$req_uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$path    = (string) wp_parse_url( $req_uri, PHP_URL_PATH );
			$cpath   = (string) wp_parse_url( $canon, PHP_URL_PATH );
			if ( rawurldecode( $path ) !== $cpath ) {
				$qs = (string) wp_parse_url( $req_uri, PHP_URL_QUERY );
				if ( '' !== $qs ) {
					$canon .= ( str_contains( $canon, '?' ) ? '&' : '?' ) . $qs;
				}
				wp_safe_redirect( $canon, 301 );
				exit;
			}
		}
	}

	private function not_found(): void {
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/** Stream the filtered bills index as CSV when ?format=csv is requested on /bills/. */
	public function maybe_csv(): void {
		if ( ! self::is_index() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$format = isset( $_GET['format'] ) ? strtolower( trim( (string) wp_unslash( $_GET['format'] ) ) ) : '';
		if ( 'csv' !== $format ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filters = self::sanitize_filters( wp_unslash( $_GET ) );
		$rows    = $this->list_all( $filters );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="govdata-bills.csv"' );

		echo "\xEF\xBB\xBF";
		echo "# Source: govdata.ca bills index, from LEGISinfo and House of Commons data (non-commercial use only)\r\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV cells escaped via csv_line() / csv_safe_cell().
		echo self::csv_line( [ 'Bill', 'Session', 'Title', 'Type', 'Sponsor', 'Party', 'Introduced', 'Outcome', 'Royal assent', 'Recorded votes', 'URL' ] );
		foreach ( $rows as $r ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV cells escaped via csv_line() / csv_safe_cell().
			echo self::csv_line( [
				$r['number'],
				$r['session'],
				$r['title'],
				$r['type_label'],
				$r['sponsor_name'],
				$r['party'],
				$r['introduced'],
				$r['outcome_label'],
				$r['royal_assent'],
				(string) $r['votes'],
				$r['url'],
			] );
		}
		exit;
	}

	public function template( string $template ): string {
		if ( self::is_vote() && $this->vote( self::slug(), self::vote_number() ) ) {
			return locate_template( 'bill-vote.php' ) ?: $template;
		}
		if ( self::is_bill() && ! self::is_vote() && $this->bill( self::slug() ) ) {
			return locate_template( 'bill.php' ) ?: $template;
		}
		if ( self::is_index() ) {
			return locate_template( 'bills-index.php' ) ?: $template;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::is_mp_votes() && $this->mp_votes( self::mp_pid(), ! empty( $_GET['all'] ) ) ) {
			return locate_template( 'bills-mp-votes.php' ) ?: $template;
		}
		return $template;
	}

	public function title( array $parts ): array {
		if ( self::is_vote() && ( $v = $this->vote( self::slug(), self::vote_number() ) ) ) {
			$b              = $v['bill'];
			$parts['title'] = sprintf( 'Vote %d on Bill %s (%s): %s', (int) $v['number'], (string) $b['number'], (string) $b['session'], (string) $v['type_label'] );
		} elseif ( self::is_bill() && ! self::is_vote() && ( $b = $this->bill( self::slug() ) ) ) {
			$parts['title'] = sprintf( 'Bill %s (%s): %s', (string) $b['number'], (string) $b['session'], (string) $b['title'] );
		} elseif ( self::is_index() ) {
			$parts['title'] = 'Federal bills: search and filter';
		} elseif ( self::is_mp_votes() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$m = $this->mp_votes( self::mp_pid(), ! empty( $_GET['all'] ) );
			if ( $m ) {
				$parts['title'] = sprintf( 'Recorded votes on bills: %s', (string) $m['name'] );
			}
		}
		return $parts;
	}

	private function is_filtered_or_paged_index(): bool {
		if ( ! self::is_index() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$f = self::sanitize_filters( wp_unslash( $_GET ) );
		return '' !== $f['q']
			|| '' !== $f['session']
			|| '' !== $f['type']
			|| '' !== $f['status']
			|| $f['party'] > 0
			|| '' !== $f['tag']
			|| 'introduced' !== $f['sort']
			|| 'desc' !== $f['dir']
			|| $f['page'] > 1;
	}

	private function page_description(): string {
		if ( self::is_vote() && ( $v = $this->vote( self::slug(), self::vote_number() ) ) ) {
			$b = $v['bill'];
			return sprintf(
				'Recorded House vote %d on Bill %s (%s), %s: %s, %s (%d yea, %d nay).',
				(int) $v['number'],
				(string) $b['number'],
				(string) $b['session'],
				(string) $b['title'],
				(string) $v['type_label'],
				strtolower( (string) $v['result_label'] ),
				(int) $v['yea'],
				(int) $v['nay']
			);
		}
		if ( self::is_bill() && ! self::is_vote() && ( $b = $this->bill( self::slug() ) ) ) {
			$nv     = count( (array) ( $b['votes'] ?? [] ) );
			$v_text = 1 === $nv ? '1 recorded House vote' : number_format_i18n( $nv ) . ' recorded House votes';
			$intro  = self::fmt_date( (string) ( $b['introduced'] ?? '' ) );
			if ( '' !== $intro ) {
				return sprintf(
					'Bill %s (%s), %s: %s, %s, introduced %s, with %s.',
					(string) $b['number'],
					(string) $b['session'],
					(string) $b['title'],
					(string) $b['type_label'],
					lcfirst( (string) $b['outcome_label'] ),
					$intro,
					$v_text
				);
			}
			return sprintf(
				'Bill %s (%s), %s: %s, %s, with %s.',
				(string) $b['number'],
				(string) $b['session'],
				(string) $b['title'],
				(string) $b['type_label'],
				lcfirst( (string) $b['outcome_label'] ),
				$v_text
			);
		}
		if ( self::is_index() ) {
			return 'Search and filter federal bills in the Parliament of Canada from 1994 to the current session by title, session, type, status, party and topic.';
		}
		if ( self::is_mp_votes() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$m = $this->mp_votes( self::mp_pid(), ! empty( $_GET['all'] ) );
			if ( $m ) {
				return sprintf(
					'Recorded House of Commons votes on federal bills by %s: %s recorded votes, with yea, nay, paired and party dissent counts.',
					(string) $m['name'],
					number_format_i18n( (int) $m['totals']['votes'] )
				);
			}
		}
		return '';
	}

	public function head(): void {
		if ( ! self::is_bill() && ! self::is_index() && ! self::is_mp_votes() ) {
			return;
		}
		$canon = '';
		if ( self::is_vote() && ( $v = $this->vote( self::slug(), self::vote_number() ) ) ) {
			$canon = self::vote_url( (string) $v['bill']['slug'], (int) $v['number'] );
		} elseif ( self::is_bill() && ! self::is_vote() && ( $b = $this->bill( self::slug() ) ) ) {
			$canon = self::url( (string) $b['slug'] );
		} elseif ( self::is_mp_votes() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $this->mp_votes( self::mp_pid(), ! empty( $_GET['all'] ) ) ) {
				$canon = self::mp_votes_url( self::mp_pid() );
			}
		} elseif ( self::is_index() && ! $this->is_filtered_or_paged_index() ) {
			$canon = self::index_url();
		}

		$pub_summary = ( class_exists( Public_Summary::class ) && method_exists( Public_Summary::class, 'current' ) )
			? (string) Public_Summary::current()
			: '';
		if ( '' === $pub_summary ) {
			$desc = $this->page_description();
			if ( '' !== $desc ) {
				echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
			}
		}
		if ( '' !== $canon ) {
			echo '<link rel="canonical" href="' . esc_url( $canon ) . '">' . "\n";
		}
	}

	public function site_card_description( $desc ) {
		if ( '' !== (string) $desc ) {
			return $desc;
		}
		$d = $this->page_description();
		return '' !== $d ? $d : $desc;
	}

	public function robots( array $robots ): array {
		if ( $this->is_filtered_or_paged_index() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'], $robots['max-image-preview'] );
		}
		return $robots;
	}

	public function no_canonical_guess( $url ) {
		return self::is_bills_page() ? false : $url;
	}

	public function force_assets( bool $force ): bool {
		return $force || self::is_bills_page();
	}

	public function body_class( array $classes ): array {
		if ( self::is_bills_page() ) {
			$classes[] = 'pt-country-page';
			$classes[] = 'pt-imm-page';
			$classes[] = 'pt-bills-page';
		}
		return $classes;
	}

	public function gate_is_data_page( $is_data ): bool {
		if ( $is_data ) {
			return true;
		}
		if ( self::is_index() ) {
			return true;
		}
		if ( self::is_vote() ) {
			return null !== $this->vote( self::slug(), self::vote_number() );
		}
		if ( self::is_bill() ) {
			return null !== $this->bill( self::slug() );
		}
		if ( self::is_mp_votes() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return null !== $this->mp_votes( self::mp_pid(), ! empty( $_GET['all'] ) );
		}
		return false;
	}

	public function nc_page_key( $key ) {
		if ( '' !== (string) $key ) {
			return $key;
		}
		return self::is_bills_page() ? self::NC_KEY : $key;
	}

	/* ---------- data ---------- */

	/**
	 * Transient-cached read from pt-bills. Misses (null or empty array) are cached briefly.
	 * Database errors are logged and return null without caching the error.
	 */
	private function cached( string $cache_key, callable $load, int $ttl = self::TTL ): mixed {
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) && array_key_exists( 'v', $cached ) ) {
			return $cached['v'];
		}
		try {
			$data = $load( publictech_db( Bills_DB::ALIAS ) );
			set_transient( $cache_key, [ 'v' => $data ], ( null !== $data && [] !== $data ) ? $ttl : self::MISS_TTL );
			return $data;
		} catch ( \Throwable $e ) {
			error_log( '[publictech] bills ' . $cache_key . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return null;
		}
	}

	/**
	 * Cached map of every MP post (publish and pt_former) keyed by op_politician_id.
	 *
	 * @return array<int,array{name:string,url:string,former:bool,post_id:int}>
	 */
	private function mp_map(): array {
		if ( isset( $this->memo['mp_map'] ) ) {
			return $this->memo['mp_map'];
		}
		$cached = get_transient( 'pt_bill_mp_map' );
		if ( is_array( $cached ) ) {
			return $this->memo['mp_map'] = $cached;
		}
		$map = [];
		try {
			global $wpdb;
			$former = ( class_exists( Ridings::class ) && defined( Ridings::class . '::STATUS_FORMER' ) )
				? Ridings::STATUS_FORMER
				: 'pt_former';
			$sql    = $wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status, m.meta_value AS pid
				 FROM {$wpdb->posts} p
				 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = %s AND p.post_status IN (%s, %s) AND m.meta_value REGEXP '^[0-9]+$'",
				'op_politician_id',
				'member-parliament',
				'publish',
				$former
			);
			$rows   = $wpdb->get_results( $sql, ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$pid       = (int) $r['pid'];
				$post_id   = (int) $r['ID'];
				$is_former = ( $r['post_status'] === $former );
				if ( isset( $map[ $pid ] ) && ! $map[ $pid ]['former'] && $is_former ) {
					continue;
				}
				$name        = trim( wp_strip_all_tags( html_entity_decode( (string) $r['post_title'], ENT_QUOTES, 'UTF-8' ) ) );
				$map[ $pid ] = [
					'name'    => $name,
					'url'     => (string) get_permalink( $post_id ),
					'former'  => $is_former,
					'post_id' => $post_id,
				];
			}
			set_transient( 'pt_bill_mp_map', $map, 43200 ); // 12 hours.
		} catch ( \Throwable $e ) {
			error_log( '[publictech] bills mp_map: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return [];
		}
		return $this->memo['mp_map'] = $map;
	}

	/** @return array{name:string,url:string,former:bool,post_id:int}|null */
	public function mp_link( int $pid ): ?array {
		if ( $pid <= 0 ) {
			return null;
		}
		$map = $this->mp_map();
		return $map[ $pid ] ?? null;
	}

	/** Full bill payload, or null when not found or the database is unreachable. */
	public function bill( string $slug ): ?array {
		$parsed = self::parse_slug( $slug );
		if ( ! $parsed ) {
			return null;
		}
		$canon = strtolower( $parsed['session'] . '/' . $parsed['number'] );
		$mkey  = 'bill:' . $canon;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}

		$data = $this->cached( 'pt_bill_' . md5( $canon ), function ( $db ) use ( $canon ): ?array {
			$sql_with_party = 'SELECT b.*, p.name AS pol_name, p.current_name AS pol_current_name,
					pt.short_en AS party_short, pt.name_en AS party_name
				FROM bills b
				LEFT JOIN politicians p ON p.politician_id = b.sponsor_politician_id
				LEFT JOIN parties pt ON pt.party_id = b.sponsor_party_id
				WHERE b.slug = ? LIMIT 1';
			$sql_no_party   = 'SELECT b.*, p.name AS pol_name, p.current_name AS pol_current_name
				FROM bills b
				LEFT JOIN politicians p ON p.politician_id = b.sponsor_politician_id
				WHERE b.slug = ? LIMIT 1';
			try {
				$rows = $db->select( $sql_with_party, [ $canon ] );
			} catch ( \Throwable $e ) {
				$rows = $db->select( $sql_no_party, [ $canon ] );
			}
			if ( empty( $rows[0] ) ) {
				return null;
			}
			$b       = $rows[0];
			$bill_id = (int) $b['id'];

			// 2. Insights.
			$ins_rows = $db->select( 'SELECT * FROM bill_insights WHERE bill_id = ? LIMIT 1', [ $bill_id ] );
			$ins      = $ins_rows[0] ?? null;

			// 3. Acts amended.
			$acts = [];
			foreach ( $db->select( 'SELECT act FROM bill_acts_amended WHERE bill_id = ? ORDER BY act', [ $bill_id ] ) as $ar ) {
				$acts[] = (string) $ar['act'];
			}

			// 4. Tags.
			$tags = [];
			foreach ( $db->select( 'SELECT kind, tag, source FROM bill_tags WHERE bill_id = ? ORDER BY kind, tag', [ $bill_id ] ) as $tr ) {
				$tags[] = [
					'kind'   => (string) $tr['kind'],
					'tag'    => (string) $tr['tag'],
					'source' => (string) $tr['source'],
				];
			}

			// 5. Recorded votes on the bill (oldest first).
			$vote_rows = $db->select(
				'SELECT id, vote_number, vote_date, description_en, result, yea, nay, paired, vote_type, on_bill
				 FROM bill_votes WHERE bill_id = ? ORDER BY vote_date ASC, vote_number ASC, id ASC',
				[ $bill_id ]
			);

			// 6. Party counts for every vote on this bill.
			$parties_by_vote = [];
			if ( $vote_rows ) {
				$pv_rows = $db->select(
					'SELECT mv.vote_id, mv.party_id, mv.vote, COUNT(*) AS n, pt.short_en, pt.name_en
					 FROM bill_member_votes mv
					 JOIN bill_votes v ON v.id = mv.vote_id
					 LEFT JOIN parties pt ON pt.party_id = mv.party_id
					 WHERE v.bill_id = ?
					 GROUP BY mv.vote_id, mv.party_id, mv.vote, pt.short_en, pt.name_en',
					[ $bill_id ]
				);
				$by_vote = [];
				foreach ( $pv_rows as $pr ) {
					$vid   = (int) $pr['vote_id'];
					$pname = trim( (string) ( ( $pr['short_en'] ?? '' ) ?: ( $pr['name_en'] ?? '' ) ) );
					if ( '' === $pname ) {
						$pname = 'Not stated';
					}
					if ( ! isset( $by_vote[ $vid ][ $pname ] ) ) {
						$by_vote[ $vid ][ $pname ] = [
							'party'  => $pname,
							'yea'    => 0,
							'nay'    => 0,
							'paired' => 0,
							'absent' => 0,
						];
					}
					$cnt = (int) $pr['n'];
					match ( strtoupper( (string) $pr['vote'] ) ) {
						'Y'     => $by_vote[ $vid ][ $pname ]['yea']    += $cnt,
						'N'     => $by_vote[ $vid ][ $pname ]['nay']    += $cnt,
						'P'     => $by_vote[ $vid ][ $pname ]['paired'] += $cnt,
						default => $by_vote[ $vid ][ $pname ]['absent'] += $cnt,
					};
				}
				foreach ( $by_vote as $vid => $pmap ) {
					$plist = array_values( $pmap );
					usort( $plist, static function ( array $a, array $c ): int {
						$ta = $a['yea'] + $a['nay'] + $a['paired'] + $a['absent'];
						$tc = $c['yea'] + $c['nay'] + $c['paired'] + $c['absent'];
						return ( $tc <=> $ta ) ?: strcasecmp( $a['party'], $c['party'] );
					} );
					$parties_by_vote[ $vid ] = $plist;
				}
			}

			$session = (string) $b['session_code'];
			$number  = strtoupper( (string) $b['number'] );

			$votes = [];
			foreach ( $vote_rows as $vr ) {
				$vid     = (int) $vr['id'];
				$div     = (int) $vr['vote_number'];
				$res     = strtoupper( (string) $vr['result'] );
				$votes[] = [
					'id'           => $vid,
					'number'       => $div,
					'date'         => (string) $vr['vote_date'],
					'type'         => (string) $vr['vote_type'],
					'type_label'   => self::vote_type_label( (string) $vr['vote_type'] ),
					'on_bill'      => ! empty( $vr['on_bill'] ),
					'description'  => self::undash( (string) ( $vr['description_en'] ?? '' ) ),
					'result'       => $res,
					'result_label' => 'Y' === $res ? 'Passed' : 'Defeated',
					'yea'          => (int) $vr['yea'],
					'nay'          => (int) $vr['nay'],
					'paired'       => (int) $vr['paired'],
					'url'          => self::vote_url( $canon, $div ),
					'commons_url'  => self::commons_vote_url( $session, $div ),
					'parties'      => $parties_by_vote[ $vid ] ?? [],
				];
			}

			// openparliament also links speeches from before the bill existed (the same number in an earlier session, or
			// the earlier life of a reinstated bill): only debate from the bill's own first reading on is shown.
			$since = (string) ( $b['introduced'] ?? '' );
			// 7. Debate sittings (grouped by date, doc_type and page path, oldest first, at most 300).
			$sitting_rows = $db->select(
				"SELECT DATE(spoken_at) AS d, doc_type,
				        SUBSTRING_INDEX(COALESCE(hansard_path, ''), '#', 1) AS page_path,
				        MIN(hansard_path) AS first_path,
				        SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(heading, '') ORDER BY spoken_at, link_id SEPARATOR '\n'), '\n', 1) AS first_heading,
				        COUNT(*) AS speeches
				 FROM bill_debates
				 WHERE bill_id = ? AND ( ? = '' OR spoken_at >= ? )
				 GROUP BY DATE(spoken_at), doc_type, SUBSTRING_INDEX(COALESCE(hansard_path, ''), '#', 1)
				 ORDER BY d ASC, doc_type ASC, page_path ASC
				 LIMIT 300",
				[ $bill_id, $since, $since ]
			);
			$sittings     = [];
			foreach ( $sitting_rows as $sr ) {
				$dt         = 'E' === (string) $sr['doc_type'] ? 'E' : 'D';
				$sittings[] = [
					'date'       => (string) ( $sr['d'] ?? '' ),
					'doc_type'   => $dt,
					'kind_label' => 'E' === $dt ? 'Committee meeting' : 'House sitting',
					'heading'    => self::undash( (string) ( $sr['first_heading'] ?? '' ) ),
					'speeches'   => (int) $sr['speeches'],
					'url'        => self::hansard_page_url( (string) ( $sr['first_path'] ?? '' ) ),
				];
			}

			// 8. Debate speech totals.
			$house_speeches = 0;
			$comm_speeches  = 0;
			foreach ( $db->select( "SELECT doc_type, COUNT(*) AS n FROM bill_debates WHERE bill_id = ? AND ( ? = '' OR spoken_at >= ? ) GROUP BY doc_type", [ $bill_id, $since, $since ] ) as $dr ) {
				if ( 'E' === (string) $dr['doc_type'] ) {
					$comm_speeches = (int) $dr['n'];
				} else {
					$house_speeches += (int) $dr['n'];
				}
			}

			// Assemble bill metadata.
			$bill_type   = (string) ( $b['bill_type'] ?? '' );
			$type        = self::type_of( $bill_type );
			$title_short = self::undash( trim( (string) ( $b['title_short'] ?? '' ) ) );
			$title_long  = self::undash( trim( (string) ( $b['title_long'] ?? '' ) ) );
			$title       = '' !== $title_short ? $title_short : $title_long;

			$pid      = ! empty( $b['sponsor_politician_id'] ) ? (int) $b['sponsor_politician_id'] : 0;
			$mp       = $pid > 0 ? $this->mp_link( $pid ) : null;
			$pol_name = trim( (string) ( ( $b['pol_current_name'] ?? '' ) ?: ( $b['pol_name'] ?? '' ) ) );
			$sp_name  = trim( (string) ( $b['sponsor_name'] ?? '' ) );
			if ( '' === $sp_name ) {
				$sp_name = '' !== $pol_name ? $pol_name : ( $mp ? $mp['name'] : '' );
			}
			$sp_role  = trim( (string) ( $b['sponsor_role'] ?? '' ) );
			$sp_party = trim( (string) ( ( $b['party_short'] ?? '' ) ?: ( $b['party_name'] ?? '' ) ) );
			$sponsor  = ( '' === $sp_name && 0 === $pid && '' === $sp_role ) ? null : [
				'name'          => $sp_name,
				'politician_id' => $pid > 0 ? $pid : null,
				'role'          => $sp_role,
				'party'         => $sp_party,
				'url'           => $mp ? $mp['url'] : '',
				'former'        => $mp ? (bool) $mp['former'] : false,
			];

			$stat_year = (int) ( $b['statute_year'] ?? 0 );
			$stat_chap = (int) ( $b['statute_chapter'] ?? 0 );
			$statute   = ( $stat_year > 0 && $stat_chap > 0 ) ? sprintf( 'S.C. %d, c. %d', $stat_year, $stat_chap ) : '';

			$stage_defs = [
				'house_1r'     => 'First reading in the House',
				'house_2r'     => 'Second reading in the House',
				'house_3r'     => 'Third reading in the House',
				'senate_1r'    => 'First reading in the Senate',
				'senate_2r'    => 'Second reading in the Senate',
				'senate_3r'    => 'Third reading in the Senate',
				'royal_assent' => 'Royal assent',
			];
			$stages     = [];
			$ord        = 0;
			foreach ( $stage_defs as $sk => $slbl ) {
				$sd = trim( (string) ( $b[ $sk ] ?? '' ) );
				if ( '' !== $sd && ! str_starts_with( $sd, '0000-00-00' ) ) {
					$stages[] = [ 'key' => $sk, 'label' => $slbl, 'date' => $sd, '_i' => $ord ];
				}
				++$ord;
			}
			usort( $stages, static fn( array $a, array $c ): int => ( $a['date'] <=> $c['date'] ) ?: ( $a['_i'] <=> $c['_i'] ) );
			$stages = array_map( static fn( array $s ): array => [ 'key' => $s['key'], 'label' => $s['label'], 'date' => $s['date'] ], $stages );

			$ai = null;
			if ( is_array( $ins ) ) {
				$sum = trim( (string) ( $ins['ai_summary'] ?? '' ) );
				$int = trim( (string) ( $ins['ai_intent'] ?? '' ) );
				$chg = trim( (string) ( $ins['ai_changes'] ?? '' ) );
				$deb = trim( (string) ( $ins['ai_debate'] ?? '' ) );
				if ( '' !== $sum || '' !== $int || '' !== $chg || '' !== $deb ) {
					$changes = [];
					if ( '' !== $chg ) {
						foreach ( preg_split( '/\r?\n/', $chg ) ?: [] as $line ) {
							$line = (string) preg_replace( '/\A-\s+/', '', trim( $line ) );
							if ( '' !== $line ) {
								$changes[] = $line;
							}
						}
					}
					$ai = [
						'summary' => $sum,
						'intent'  => $int,
						'changes' => $changes,
						'debate'  => $deb,
						'model'   => (string) ( $ins['ai_model'] ?? '' ),
						'at'      => (string) ( $ins['ai_at'] ?? '' ),
					];
				}
			}

			$outcome = (string) ( $b['outcome'] ?? 'unknown' );

			return [
				'id'                 => $bill_id,
				'session'            => $session,
				'number'             => $number,
				'slug'               => $canon,
				'parliament'         => (int) $b['parliament'],
				'sess'               => (int) $b['session'],
				'chamber'            => 'S' === strtoupper( (string) $b['chamber'] ) ? 'S' : 'C',
				'bill_type'          => $bill_type,
				'type'               => $type,
				'type_label'         => self::type_label( $type ),
				'title'              => $title,
				'title_long'         => $title_long,
				'title_short'        => $title_short,
				'sponsor'            => $sponsor,
				'status'             => (string) ( $b['status'] ?? '' ),
				'major_stage'        => (string) ( $b['major_stage'] ?? '' ),
				'outcome'            => $outcome,
				'outcome_label'      => self::outcome_label( $outcome ),
				'introduced'         => (string) ( $b['introduced'] ?? '' ),
				'royal_assent'       => (string) ( $b['royal_assent'] ?? '' ),
				'statute'            => $statute,
				'statute_url'        => self::statute_url( $stat_year, $stat_chap ),
				'summary_legisinfo'  => trim( (string) ( $b['summary_legisinfo'] ?? '' ) ),
				'has_text'           => ! empty( $b['has_text'] ),
				'text_words'         => (int) ( $b['text_words'] ?? 0 ),
				'stages'             => $stages,
				'ai'                 => $ai,
				'label'              => is_array( $ins ) ? self::label_from_row( $ins ) : null,
				'acts'               => $acts,
				'tags'               => $tags,
				'votes'              => $votes,
				'debates'            => [
					'house'     => $house_speeches,
					'committee' => $comm_speeches,
					'sittings'  => $sittings,
				],
				'legisinfo_url'      => self::legisinfo_url( $session, $number ),
				'hansard_search_url' => self::hansard_search_url( $session, $number ),
				'url'                => self::url( $canon ),
				'synced_at'          => (string) ( $b['synced_at'] ?? '' ),
			];
		} );

		return $this->memo[ $mkey ] = is_array( $data ) ? $data : null;
	}

	/** One recorded vote on a bill, with bill metadata (without votes/debates) and member votes. */
	public function vote( string $slug, int $division ): ?array {
		if ( $division <= 0 ) {
			return null;
		}
		$parsed = self::parse_slug( $slug );
		if ( ! $parsed ) {
			return null;
		}
		$mkey = 'vote:' . strtolower( $parsed['session'] . '/' . $parsed['number'] ) . ':' . $division;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		$bill = $this->bill( $slug );
		if ( ! $bill ) {
			return $this->memo[ $mkey ] = null;
		}
		$found = null;
		foreach ( $bill['votes'] as $v ) {
			if ( (int) $v['number'] === $division ) {
				$found = $v;
				break;
			}
		}
		if ( ! $found ) {
			return $this->memo[ $mkey ] = null;
		}
		$bill_trim = $bill;
		unset( $bill_trim['votes'], $bill_trim['debates'] );
		$found['bill']    = $bill_trim;
		$found['members'] = $this->vote_members( (int) $found['id'] );
		return $this->memo[ $mkey ] = $found;
	}

	/**
	 * Every MP's recorded vote in one division, sorted by party then name.
	 *
	 * @return list<array{politician_id:int,name:string,party:string,vote:string,vote_label:string,dissent:bool,url:string}>
	 */
	public function vote_members( int $vote_id ): array {
		if ( $vote_id <= 0 ) {
			return [];
		}
		$mkey = 'vm:' . $vote_id;
		if ( isset( $this->memo[ $mkey ] ) ) {
			return $this->memo[ $mkey ];
		}
		$data = $this->cached( 'pt_bill_vm_' . $vote_id, function ( $db ) use ( $vote_id ): array {
			$rows = $db->select(
				'SELECT mv.politician_id, mv.vote, mv.dissent,
				        p.current_name, p.name AS pol_name,
				        pt.short_en, pt.name_en
				 FROM bill_member_votes mv
				 LEFT JOIN politicians p ON p.politician_id = mv.politician_id
				 LEFT JOIN parties pt ON pt.party_id = mv.party_id
				 WHERE mv.vote_id = ?',
				[ $vote_id ]
			);
			$out  = [];
			foreach ( $rows as $r ) {
				$pid  = (int) $r['politician_id'];
				$mp   = $this->mp_link( $pid );
				$name = trim( (string) ( ( $r['current_name'] ?? '' ) ?: ( $r['pol_name'] ?? '' ) ) );
				if ( '' === $name && $mp ) {
					$name = $mp['name'];
				}
				$party = trim( (string) ( ( $r['short_en'] ?? '' ) ?: ( $r['name_en'] ?? '' ) ) );
				if ( '' === $party ) {
					$party = 'Not stated';
				}
				$vcode = strtoupper( (string) $r['vote'] );
				$out[] = [
					'politician_id' => $pid,
					'name'          => $name,
					'party'         => $party,
					'vote'          => $vcode,
					'vote_label'    => self::vote_label( $vcode ),
					'dissent'       => ! empty( $r['dissent'] ),
					'url'           => $mp ? $mp['url'] : '',
				];
			}
			usort( $out, static fn( array $a, array $c ): int => strcasecmp( $a['party'], $c['party'] ) ?: strcasecmp( $a['name'], $c['name'] ) );
			return $out;
		} );
		return $this->memo[ $mkey ] = is_array( $data ) ? $data : [];
	}

	/**
	 * Build WHERE clause and parameter list from sanitized filters.
	 *
	 * @param array{q:string,session:string,type:string,status:string,party:int,tag:string,sort:string,dir:'asc'|'desc',page:int} $f
	 * @return array{0:string,1:list<mixed>}
	 */
	private function build_where( array $f, bool $include_party = true ): array {
		$where  = [];
		$params = [];

		if ( '' !== $f['q'] ) {
			$parsed = self::parse_slug( $f['q'] );
			if ( $parsed ) {
				$where[]  = 'b.slug = ?';
				$params[] = strtolower( $parsed['session'] . '/' . $parsed['number'] );
			} elseif ( preg_match( '/\A(?:bill\s+)?([cs])-?(\d{1,4}[a-z]?)\z/i', $f['q'], $m ) ) {
				$where[]  = 'b.number = ?';
				$params[] = strtoupper( $m[1] ) . '-' . strtoupper( $m[2] );
			} else {
				$words = array_values( array_filter(
					preg_split( '/[^\p{L}\p{N}]+/u', $f['q'] ) ?: [],
					static fn( string $w ): bool => mb_strlen( $w ) >= 3
				) );
				if ( $words ) {
					$ft       = implode( ' ', array_map( static fn( string $w ): string => '+' . $w . '*', array_slice( $words, 0, 12 ) ) );
					$where[]  = 'MATCH(b.title_long, b.title_short, b.summary_legisinfo) AGAINST (? IN BOOLEAN MODE)';
					$params[] = $ft;
				} else {
					$like     = '%' . str_replace( [ '\\', '%', '_' ], [ '\\\\', '\\%', '\\_' ], $f['q'] ) . '%';
					$where[]  = '(b.title_short LIKE ? OR b.title_long LIKE ?)';
					$params[] = $like;
					$params[] = $like;
				}
			}
		}

		if ( '' !== $f['session'] ) {
			$where[]  = 'b.session_code = ?';
			$params[] = $f['session'];
		}

		if ( 'government' === $f['type'] ) {
			$where[] = "b.bill_type LIKE '%Government%'";
		} elseif ( 'private' === $f['type'] ) {
			$where[] = "b.bill_type LIKE '%Private Member%'";
		} elseif ( 'senate' === $f['type'] ) {
			$where[] = "b.bill_type LIKE 'Senate%' AND b.bill_type NOT LIKE '%Government%'";
		}

		if ( '' !== $f['status'] ) {
			$where[]  = 'b.outcome = ?';
			$params[] = $f['status'];
		}

		if ( $f['party'] > 0 && $include_party ) {
			$where[]  = 'b.sponsor_party_id = ?';
			$params[] = $f['party'];
		}

		if ( '' !== $f['tag'] ) {
			$where[]  = 'EXISTS (SELECT 1 FROM bill_tags bt WHERE bt.bill_id = b.id AND bt.tag = ?)';
			$params[] = $f['tag'];
		}

		return [ $where ? 'WHERE ' . implode( ' AND ', $where ) : '', $params ];
	}

	/** Allowlisted ORDER BY fragment from sanitized sort and dir. */
	private static function build_order( string $sort, string $dir ): string {
		$d = 'asc' === $dir ? 'ASC' : 'DESC';
		return match ( $sort ) {
			'number'  => "LEFT(b.number, 1) {$d}, CAST(SUBSTRING(b.number, 3) AS UNSIGNED) {$d}, b.number {$d}, b.id {$d}",
			'session' => "b.parliament {$d}, b.session {$d}, b.introduced {$d}, b.id {$d}",
			'title'   => "COALESCE(NULLIF(b.title_short, ''), b.title_long) {$d}, b.id {$d}",
			'outcome' => "b.outcome {$d}, b.introduced DESC, b.id {$d}",
			'votes'   => "votes {$d}, b.introduced DESC, b.id {$d}",
			default   => "(b.introduced IS NULL) ASC, b.introduced {$d}, b.id {$d}",
		};
	}

	/**
	 * Convert a bill list SQL row into the standard row array shape.
	 *
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	private function format_row( array $r ): array {
		$slug   = (string) $r['slug'];
		$number = strtoupper( (string) $r['number'] );
		$type   = self::type_of( (string) ( $r['bill_type'] ?? '' ) );
		$title  = self::undash( trim( (string) ( $r['title_short'] ?? '' ) ) );
		if ( '' === $title ) {
			$title = self::undash( trim( (string) ( $r['title_long'] ?? '' ) ) );
		}
		$pid      = ! empty( $r['sponsor_politician_id'] ) ? (int) $r['sponsor_politician_id'] : 0;
		$mp       = $pid > 0 ? $this->mp_link( $pid ) : null;
		$pol_name = trim( (string) ( ( $r['pol_current_name'] ?? '' ) ?: ( $r['pol_name'] ?? '' ) ) );
		$sp_name  = trim( (string) ( $r['sponsor_name'] ?? '' ) );
		if ( '' === $sp_name ) {
			$sp_name = '' !== $pol_name ? $pol_name : ( $mp ? $mp['name'] : '' );
		}
		$party   = trim( (string) ( ( $r['party_short'] ?? '' ) ?: ( $r['party_name'] ?? '' ) ) );
		$outcome = (string) ( $r['outcome'] ?? 'unknown' );

		return [
			'slug'          => $slug,
			'session'       => (string) $r['session_code'],
			'number'        => $number,
			'title'         => $title,
			'type'          => $type,
			'type_label'    => self::type_label( $type ),
			'sponsor_name'  => $sp_name,
			'sponsor_url'   => $mp ? $mp['url'] : '',
			'party'         => $party,
			'introduced'    => (string) ( $r['introduced'] ?? '' ),
			'outcome'       => $outcome,
			'outcome_label' => self::outcome_label( $outcome ),
			'royal_assent'  => (string) ( $r['royal_assent'] ?? '' ),
			'votes'         => (int) ( $r['votes'] ?? 0 ),
			'url'           => self::url( $slug ),
		];
	}

	/**
	 * Execute a filtered list query, retrying without the sponsor_party_id join if that column is absent.
	 *
	 * @param array{q:string,session:string,type:string,status:string,party:int,tag:string,sort:string,dir:'asc'|'desc',page:int} $f
	 * @return array{rows:list<array<string,mixed>>,total:int}
	 */
	private function query_list( array $f, int $limit, int $offset, bool $need_total ): array {
		$limit  = max( 1, (int) $limit );
		$offset = max( 0, (int) $offset );
		$order  = self::build_order( $f['sort'], $f['dir'] );

		try {
			$db = publictech_db( Bills_DB::ALIAS );
			[ $where, $params ] = $this->build_where( $f, true );
			$sql = "SELECT b.id, b.slug, b.session_code, b.number, b.bill_type, b.title_short, b.title_long,
					b.sponsor_name, b.sponsor_politician_id, b.introduced, b.outcome, b.royal_assent,
					p.current_name AS pol_current_name, p.name AS pol_name,
					pt.short_en AS party_short, pt.name_en AS party_name,
					(SELECT COUNT(*) FROM bill_votes bv WHERE bv.bill_id = b.id AND bv.on_bill = 1) AS votes
				FROM bills b
				LEFT JOIN politicians p ON p.politician_id = b.sponsor_politician_id
				LEFT JOIN parties pt ON pt.party_id = b.sponsor_party_id
				{$where}
				ORDER BY {$order}
				LIMIT {$limit} OFFSET {$offset}";
			try {
				$raw_rows = $db->select( $sql, $params );
				$total    = 0;
				if ( $need_total ) {
					$cnt   = $db->select( "SELECT COUNT(*) AS n FROM bills b {$where}", $params );
					$total = (int) ( $cnt[0]['n'] ?? 0 );
				}
			} catch ( \Throwable $e ) {
				// Retry once without sponsor_party_id in case that column has not been added yet.
				if ( $f['party'] > 0 ) {
					return [ 'rows' => [], 'total' => 0 ];
				}
				[ $where, $params ] = $this->build_where( $f, false );
				$sql_fb   = "SELECT b.id, b.slug, b.session_code, b.number, b.bill_type, b.title_short, b.title_long,
						b.sponsor_name, b.sponsor_politician_id, b.introduced, b.outcome, b.royal_assent,
						p.current_name AS pol_current_name, p.name AS pol_name,
						(SELECT COUNT(*) FROM bill_votes bv WHERE bv.bill_id = b.id AND bv.on_bill = 1) AS votes
					FROM bills b
					LEFT JOIN politicians p ON p.politician_id = b.sponsor_politician_id
					{$where}
					ORDER BY {$order}
					LIMIT {$limit} OFFSET {$offset}";
				$raw_rows = $db->select( $sql_fb, $params );
				$total    = 0;
				if ( $need_total ) {
					$cnt   = $db->select( "SELECT COUNT(*) AS n FROM bills b {$where}", $params );
					$total = (int) ( $cnt[0]['n'] ?? 0 );
				}
			}

			$rows = [];
			foreach ( $raw_rows as $r ) {
				$rows[] = $this->format_row( $r );
			}
			return [ 'rows' => $rows, 'total' => $total ];
		} catch ( \Throwable $e ) {
			error_log( '[publictech] bills list: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return [ 'rows' => [], 'total' => 0 ];
		}
	}

	/**
	 * Paged, filtered bills list for the index page.
	 *
	 * @param array<string,mixed> $filters
	 * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int,filters:array<string,mixed>}
	 */
	public function list( array $filters ): array {
		$f      = self::sanitize_filters( $filters );
		$offset = ( $f['page'] - 1 ) * self::PER_PAGE;
		$res    = $this->query_list( $f, self::PER_PAGE, $offset, true );
		$pages  = $res['total'] > 0 ? (int) ceil( $res['total'] / self::PER_PAGE ) : 1;
		return [
			'rows'    => $res['rows'],
			'total'   => $res['total'],
			'page'    => $f['page'],
			'pages'   => $pages,
			'filters' => $f,
		];
	}

	/**
	 * Unpaged filtered bills list for CSV export (at most CSV_MAX rows).
	 *
	 * @param array<string,mixed> $filters
	 * @return list<array<string,mixed>>
	 */
	public function list_all( array $filters ): array {
		$f   = self::sanitize_filters( $filters );
		$res = $this->query_list( $f, self::CSV_MAX, 0, false );
		return $res['rows'];
	}

	/**
	 * Filter dropdown options for the bills index, cached 12 hours.
	 *
	 * @return array{sessions:list<string>,parties:list<array{id:int,name:string}>,tags:list<array{tag:string,n:int}>}
	 */
	public function filter_options(): array {
		if ( isset( $this->memo['filter_opts'] ) ) {
			return $this->memo['filter_opts'];
		}
		$data = $this->cached( 'pt_bill_filter_opts', static function ( $db ): array {
			$sessions = [];
			foreach ( $db->select( 'SELECT DISTINCT session_code, parliament, session FROM bills ORDER BY parliament DESC, session DESC' ) as $r ) {
				$sessions[] = (string) $r['session_code'];
			}

			$parties = [];
			try {
				$prows = $db->select(
					"SELECT pt.party_id AS id, COALESCE(NULLIF(pt.short_en, ''), pt.name_en) AS name
					 FROM parties pt
					 WHERE EXISTS (SELECT 1 FROM bills b WHERE b.sponsor_party_id = pt.party_id)
					 ORDER BY name ASC"
				);
				foreach ( $prows as $r ) {
					$parties[] = [
						'id'   => (int) $r['id'],
						'name' => (string) $r['name'],
					];
				}
			} catch ( \Throwable $e ) {
				$parties = [];
			}

			$tags = [];
			foreach ( $db->select( 'SELECT tag, COUNT(DISTINCT bill_id) AS n FROM bill_tags GROUP BY tag HAVING COUNT(DISTINCT bill_id) >= 3 ORDER BY n DESC, tag ASC LIMIT 60' ) as $r ) {
				$tags[] = [
					'tag' => (string) $r['tag'],
					'n'   => (int) $r['n'],
				];
			}

			return [
				'sessions' => $sessions,
				'parties'  => $parties,
				'tags'     => $tags,
			];
		}, 43200 );

		$out = is_array( $data ) ? $data : [ 'sessions' => [], 'parties' => [], 'tags' => [] ];
		return $this->memo['filter_opts'] = $out;
	}

	/**
	 * Search bills by query string using the same matching logic as list().
	 *
	 * @return array{rows:list<array<string,mixed>>,total:int}
	 */
	public function search( string $q, int $limit = 20, int $offset = 0 ): array {
		$f = self::sanitize_filters( [ 'q' => $q ] );
		if ( '' === $f['q'] ) {
			return [ 'rows' => [], 'total' => 0 ];
		}
		$limit  = max( 1, min( 100, $limit ) );
		$offset = max( 0, $offset );
		return $this->query_list( $f, $limit, $offset, true );
	}

	/**
	 * Bills sponsored by one politician, newest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function mp_sponsored( int $pid ): array {
		if ( $pid <= 0 ) {
			return [];
		}
		$mkey = 'mpsp:' . $pid;
		if ( isset( $this->memo[ $mkey ] ) ) {
			return $this->memo[ $mkey ];
		}
		$data = $this->cached( 'pt_bill_mpsp_' . $pid, function ( $db ) use ( $pid ): array {
			$sql = 'SELECT b.id, b.slug, b.session_code, b.number, b.bill_type, b.title_short, b.title_long,
					b.sponsor_name, b.sponsor_politician_id, b.introduced, b.outcome, b.royal_assent,
					p.current_name AS pol_current_name, p.name AS pol_name,
					pt.short_en AS party_short, pt.name_en AS party_name,
					(SELECT COUNT(*) FROM bill_votes bv WHERE bv.bill_id = b.id AND bv.on_bill = 1) AS votes
				FROM bills b
				LEFT JOIN politicians p ON p.politician_id = b.sponsor_politician_id
				LEFT JOIN parties pt ON pt.party_id = b.sponsor_party_id
				WHERE b.sponsor_politician_id = ?
				ORDER BY (b.introduced IS NULL) ASC, b.introduced DESC, b.id DESC';
			try {
				$raw = $db->select( $sql, [ $pid ] );
			} catch ( \Throwable $e ) {
				$sql_fb = 'SELECT b.id, b.slug, b.session_code, b.number, b.bill_type, b.title_short, b.title_long,
						b.sponsor_name, b.sponsor_politician_id, b.introduced, b.outcome, b.royal_assent,
						p.current_name AS pol_current_name, p.name AS pol_name,
						(SELECT COUNT(*) FROM bill_votes bv WHERE bv.bill_id = b.id AND bv.on_bill = 1) AS votes
					FROM bills b
					LEFT JOIN politicians p ON p.politician_id = b.sponsor_politician_id
					WHERE b.sponsor_politician_id = ?
					ORDER BY (b.introduced IS NULL) ASC, b.introduced DESC, b.id DESC';
				$raw    = $db->select( $sql_fb, [ $pid ] );
			}
			$rows = [];
			foreach ( $raw as $r ) {
				$rows[] = $this->format_row( $r );
			}
			return $rows;
		} );
		return $this->memo[ $mkey ] = is_array( $data ) ? $data : [];
	}

	/**
	 * Recorded House votes on bills for one politician (newest first), or null when the politician has no recorded vote.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mp_votes( int $pid, bool $all ): ?array {
		if ( $pid <= 0 ) {
			return null;
		}
		$mkey = 'mpv:' . $pid . ':' . ( $all ? '1' : '0' );
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		$data = $this->cached( 'pt_bill_mpv_' . $pid . '_' . ( $all ? '1' : '0' ), function ( $db ) use ( $pid, $all ): ?array {
			$on_bill_sql = $all ? '' : 'AND v.on_bill = 1';
			$vote_rows   = $db->select(
				"SELECT v.id AS vote_id, v.vote_date, v.vote_number, v.vote_type, v.on_bill, v.result,
				        b.slug, b.number, b.session_code, b.title_short, b.title_long,
				        mv.vote, mv.dissent,
				        pt.short_en, pt.name_en
				 FROM bill_member_votes mv
				 JOIN bill_votes v ON v.id = mv.vote_id
				 JOIN bills b ON b.id = v.bill_id
				 LEFT JOIN parties pt ON pt.party_id = mv.party_id
				 WHERE mv.politician_id = ? {$on_bill_sql}
				 ORDER BY v.vote_date DESC, v.vote_number DESC, v.id DESC",
				[ $pid ]
			);

			if ( ! $vote_rows ) {
				if ( $all ) {
					return null;
				}
				$any = $db->select(
					'SELECT 1 AS ok FROM bill_member_votes mv
					 JOIN bill_votes v ON v.id = mv.vote_id
					 JOIN bills b ON b.id = v.bill_id
					 WHERE mv.politician_id = ? LIMIT 1',
					[ $pid ]
				);
				if ( ! $any ) {
					return null;
				}
			}

			$pol_rows = $db->select( 'SELECT name, current_name FROM politicians WHERE politician_id = ? LIMIT 1', [ $pid ] );
			$mp       = $this->mp_link( $pid );
			$name     = '';
			if ( ! empty( $pol_rows[0] ) ) {
				$name = trim( (string) ( ( $pol_rows[0]['current_name'] ?? '' ) ?: ( $pol_rows[0]['name'] ?? '' ) ) );
			}
			if ( '' === $name && $mp ) {
				$name = $mp['name'];
			}

			$totals = [
				'votes'   => 0,
				'yea'     => 0,
				'nay'     => 0,
				'paired'  => 0,
				'absent'  => 0,
				'dissent' => 0,
			];
			$rows   = [];
			foreach ( $vote_rows as $r ) {
				$slug  = (string) $r['slug'];
				$div   = (int) $r['vote_number'];
				$title = self::undash( trim( (string) ( $r['title_short'] ?? '' ) ) );
				if ( '' === $title ) {
					$title = self::undash( trim( (string) ( $r['title_long'] ?? '' ) ) );
				}
				$vcode   = strtoupper( (string) $r['vote'] );
				$dissent = ! empty( $r['dissent'] );
				$party   = trim( (string) ( ( $r['short_en'] ?? '' ) ?: ( $r['name_en'] ?? '' ) ) );
				if ( '' === $party ) {
					$party = 'Not stated';
				}
				$res = strtoupper( (string) $r['result'] );

				++$totals['votes'];
				match ( $vcode ) {
					'Y'     => ++$totals['yea'],
					'N'     => ++$totals['nay'],
					'P'     => ++$totals['paired'],
					default => ++$totals['absent'],
				};
				if ( $dissent ) {
					++$totals['dissent'];
				}

				$rows[] = [
					'date'         => (string) $r['vote_date'],
					'vote_id'      => (int) $r['vote_id'],
					'division'     => $div,
					'slug'         => $slug,
					'number'       => strtoupper( (string) $r['number'] ),
					'session'      => (string) $r['session_code'],
					'title'        => $title,
					'bill_url'     => self::url( $slug ),
					'vote_url'     => self::vote_url( $slug, $div ),
					'type'         => (string) $r['vote_type'],
					'type_label'   => self::vote_type_label( (string) $r['vote_type'] ),
					'on_bill'      => ! empty( $r['on_bill'] ),
					'vote'         => $vcode,
					'vote_label'   => self::vote_label( $vcode ),
					'result_label' => 'Y' === $res ? 'Passed' : 'Defeated',
					'party'        => $party,
					'dissent'      => $dissent,
				];
			}

			return [
				'name'   => $name,
				'mp_url' => $mp ? $mp['url'] : '',
				'former' => $mp ? (bool) $mp['former'] : false,
				'totals' => $totals,
				'rows'   => $rows,
			];
		} );

		return $this->memo[ $mkey ] = is_array( $data ) ? $data : null;
	}

	/**
	 * Every bill with an immigration label, keyed by lower-case bill slug (1 hour cache).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function imm_labels(): array {
		if ( isset( $this->memo['imm_labels'] ) ) {
			return $this->memo['imm_labels'];
		}
		$data = $this->cached( 'pt_bill_imm_labels', static function ( $db ): array {
			$rows = $db->select(
				"SELECT b.slug, i.*
				 FROM bill_insights i
				 JOIN bills b ON b.id = i.bill_id
				 WHERE i.imm_stance IS NOT NULL AND i.imm_stance <> '' AND i.imm_stance <> 'unrelated'"
			);
			$out  = [];
			foreach ( $rows as $r ) {
				$lbl = self::label_from_row( $r );
				if ( $lbl ) {
					$out[ strtolower( (string) $r['slug'] ) ] = $lbl;
				}
			}
			return $out;
		}, 3600 );
		return $this->memo['imm_labels'] = is_array( $data ) ? $data : [];
	}

	/** Delete cached payloads for one bill (when given), the immigration labels map and filter options. */
	public function purge( string $slug = '' ): void {
		if ( '' !== $slug ) {
			$parsed = self::parse_slug( $slug );
			$canon  = $parsed ? strtolower( $parsed['session'] . '/' . $parsed['number'] ) : strtolower( trim( $slug, '/' ) );
			if ( '' !== $canon ) {
				delete_transient( 'pt_bill_' . md5( $canon ) );
			}
		}
		delete_transient( 'pt_bill_imm_labels' );
		delete_transient( 'pt_bill_filter_opts' );
		delete_transient( 'pt_bill_sm_n' );
		$this->memo = [];
	}

	/* ---------- REST and site search ---------- */

	public function rest(): void {
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/bills/search', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'rest_search' ],
			'args'                => [
				'q' => [
					'type'     => 'string',
					'required' => false,
					'default'  => '',
				],
			],
		] );
	}

	/** Public bill search endpoint: up to 20 matches, cached 1 hour per query. */
	public function rest_search( \WP_REST_Request $req ): \WP_REST_Response {
		$q = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $req['q'] ) ) ?? '' );
		$q = mb_substr( $q, 0, 80 );
		if ( mb_strlen( $q ) < 2 ) {
			$r = new \WP_REST_Response( [ 'results' => [] ] );
			$r->header( 'Cache-Control', 'public, max-age=3600' );
			return $r;
		}
		$ck  = 'pt_bill_s_' . md5( mb_strtolower( $q ) );
		$hit = get_transient( $ck );
		if ( ! is_array( $hit ) ) {
			$res = $this->search( $q, 20, 0 );
			$hit = [];
			foreach ( $res['rows'] as $row ) {
				$hit[] = [
					'slug'          => $row['slug'],
					'number'        => $row['number'],
					'session'       => $row['session'],
					'title'         => $row['title'],
					'outcome_label' => $row['outcome_label'],
					'url'           => $row['url'],
				];
			}
			set_transient( $ck, $hit, 3600 );
		}
		$r = new \WP_REST_Response( [ 'results' => $hit ] );
		$r->header( 'Cache-Control', 'public, max-age=3600' );
		return $r;
	}

	public function rest_search_handlers( array $handlers ): array {
		if ( class_exists( Bill_Search_Handler::class ) ) {
			$handlers[] = new Bill_Search_Handler( $this );
		}
		return $handlers;
	}

	/** Render a matching bills panel at the top of WordPress site search results. */
	public function render_search_panel( $query ): void {
		$q = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $query ) ) ?? '' );
		$q = mb_substr( $q, 0, 80 );
		if ( mb_strlen( $q ) < 2 ) {
			return;
		}
		$res = $this->search( $q, 8, 0 );
		if ( empty( $res['rows'] ) ) {
			return;
		}
		$more_url = self::index_url( [ 'q' => $q ] );
		?>
		<section class="panel corner pt-bills-search-panel" aria-label="<?php esc_attr_e( 'Bills', 'publictech-core' ); ?>">
			<div class="hd">
				<h3>&#9671; <?php esc_html_e( 'Bills', 'publictech-core' ); ?></h3>
				<span class="meta">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: count of matching bills */
							_n( '%s matching bill', '%s matching bills', (int) $res['total'], 'publictech-core' ),
							number_format_i18n( (int) $res['total'] )
						)
					);
					?>
				</span>
			</div>
			<div class="bd">
				<ul class="pt-bills-search-list">
					<?php foreach ( $res['rows'] as $row ) : ?>
						<li>
							<a href="<?php echo esc_url( (string) $row['url'] ); ?>">
								<strong><?php echo esc_html( sprintf( 'Bill %s (%s)', (string) $row['number'], (string) $row['session'] ) ); ?></strong>:
								<?php echo esc_html( (string) $row['title'] ); ?>
							</a>
							<span class="pt-cty-tag"><?php echo esc_html( (string) $row['outcome_label'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
				<p class="pt-cty-note">
					<a href="<?php echo esc_url( $more_url ); ?>"><?php esc_html_e( 'All matching bills', 'publictech-core' ); ?></a>
				</p>
			</div>
		</section>
		<?php
	}

	/* ---------- sitemaps (WordPress core /wp-sitemap.xml) ---------- */

	public function sitemaps(): void {
		if ( ! function_exists( 'wp_register_sitemap_provider' ) || ! class_exists( '\WP_Sitemaps_Provider' ) ) {
			return;
		}
		wp_register_sitemap_provider( 'bills', new Bill_Sitemap( $this ) );
	}

	/**
	 * One sitemap page: page 1 starts with index_url(), followed by bills ordered by id.
	 *
	 * @return array<int,array{loc:string}>
	 */
	public function sitemap_urls( int $page ): array {
		$page = max( 1, $page );
		$out  = [];
		try {
			$db = publictech_db( Bills_DB::ALIAS );
			if ( 1 === $page ) {
				$out[]  = [ 'loc' => self::index_url() ];
				$limit  = self::SITEMAP_PAGE - 1;
				$offset = 0;
			} else {
				$limit  = self::SITEMAP_PAGE;
				$offset = ( $page - 1 ) * self::SITEMAP_PAGE - 1;
			}
			$rows = $db->select( 'SELECT slug FROM bills ORDER BY id ASC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset );
			foreach ( $rows as $r ) {
				$out[] = [ 'loc' => self::url( (string) $r['slug'] ) ];
			}
		} catch ( \Throwable $e ) {
			error_log( '[publictech] bills sitemap: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		return $out;
	}

	public function sitemap_pages(): int {
		$n = get_transient( 'pt_bill_sm_n' );
		if ( false === $n ) {
			$n = 0;
			try {
				$rows = publictech_db( Bills_DB::ALIAS )->select( 'SELECT COUNT(*) AS n FROM bills' );
				$n    = (int) ( $rows[0]['n'] ?? 0 );
			} catch ( \Throwable $e ) {
				$n = 0;
			}
			set_transient( 'pt_bill_sm_n', $n, 86400 );
		}
		return max( 1, (int) ceil( ( (int) $n + 1 ) / self::SITEMAP_PAGE ) );
	}
}

if ( class_exists( '\WP_REST_Search_Handler' ) ) {
	/** WordPress core REST search handler: /wp-json/wp/v2/search?type=bill&search=... */
	final class Bill_Search_Handler extends \WP_REST_Search_Handler {

		/** @var array<string,array<string,mixed>> */
		private array $found = [];

		public function __construct( private Bill_Pages $pages ) {
			$this->type     = 'bill';
			$this->subtypes = [ 'bill' ];
		}

		/**
		 * Search bills and return matching slugs and total count.
		 *
		 * @return array{ids:list<string>,total:int}
		 */
		public function search_items( \WP_REST_Request $request ) {
			$q        = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) ( $request['search'] ?? '' ) ) ) ?? '' );
			$q        = mb_substr( $q, 0, 80 );
			$per_page = max( 1, min( 100, (int) ( $request['per_page'] ?? 10 ) ) );
			$page     = max( 1, (int) ( $request['page'] ?? 1 ) );
			$offset   = ( $page - 1 ) * $per_page;

			if ( '' !== $q ) {
				if ( mb_strlen( $q ) < 2 ) {
					return [
						self::RESULT_IDS   => [],
						self::RESULT_TOTAL => 0,
					];
				}
				$res   = $this->pages->search( $q, $per_page, $offset );
				$rows  = $res['rows'];
				$total = $res['total'];
			} else {
				$list  = $this->pages->list( [ 'page' => $page ] );
				$rows  = array_slice( $list['rows'], 0, $per_page );
				$total = $list['total'];
			}

			$ids = [];
			foreach ( $rows as $row ) {
				$slug                 = (string) $row['slug'];
				$this->found[ $slug ] = $row;
				$ids[]                = $slug;
			}

			return [
				self::RESULT_IDS   => $ids,
				self::RESULT_TOTAL => $total,
			];
		}

		/**
		 * Prepare one search result item for the REST response.
		 *
		 * @param string|int   $id
		 * @param list<string> $fields
		 * @return array<string,mixed>
		 */
		public function prepare_item( $id, array $fields ) {
			$slug = (string) $id;
			$row  = $this->found[ $slug ] ?? null;
			if ( ! $row ) {
				$bill = $this->pages->bill( $slug );
				if ( $bill ) {
					$row = [
						'slug'    => $bill['slug'],
						'number'  => $bill['number'],
						'session' => $bill['session'],
						'title'   => $bill['title'],
						'url'     => $bill['url'],
					];
				}
			}
			if ( ! $row ) {
				return [];
			}

			$data = [];
			if ( in_array( 'id', $fields, true ) ) {
				$data['id'] = (string) $row['slug'];
			}
			if ( in_array( 'title', $fields, true ) ) {
				$data['title'] = sprintf( 'Bill %s (%s): %s', (string) $row['number'], (string) $row['session'], (string) $row['title'] );
			}
			if ( in_array( 'url', $fields, true ) ) {
				$data['url'] = (string) $row['url'];
			}
			if ( in_array( 'type', $fields, true ) ) {
				$data['type'] = $this->type;
			}
			if ( in_array( 'subtype', $fields, true ) ) {
				$data['subtype'] = 'bill';
			}
			return $data;
		}

		/**
		 * Prepare links for the search result item.
		 *
		 * @param string|int $id
		 * @return array<string,mixed>
		 */
		public function prepare_item_links( $id ) {
			return [];
		}
	}
}

if ( class_exists( '\WP_Sitemaps_Provider' ) ) {
	/** WordPress core sitemap provider: /wp-sitemap-bills-1.xml onward. */
	final class Bill_Sitemap extends \WP_Sitemaps_Provider {

		public function __construct( private Bill_Pages $pages ) {
			$this->name        = 'bills';
			$this->object_type = 'bills';
		}

		public function get_url_list( $page_num, $object_subtype = '' ) {
			return $this->pages->sitemap_urls( (int) $page_num );
		}

		public function get_max_num_pages( $object_subtype = '' ) {
			return $this->pages->sitemap_pages();
		}
	}
}
