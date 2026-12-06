<?php
/**
 * Public summaries for gated data pages, and registration-wall markup for search engines.
 *
 * The gate is a registration wall, not a paywall: after a few pages, visitors are asked to create a FREE account,
 * which only stops bots and scrapers. Nothing on a data page is ever charged for.
 *
 * Owner decision (2026-12-04): search engines index the full data pages (verified crawlers already bypass the page
 * gate, Access_Gate::is_verified_crawler). Google's structured-data rules cover registration walls as well as
 * paywalls ("requires a subscription or registration"; otherwise showing crawlers more than visitors is "cloaking"):
 * https://developers.google.com/search/docs/appearance/structured-data/paywalled-content. So every gated data page
 * carries schema.org markup saying the body needs registration (isAccessibleForFree false, hasPart with cssSelector
 * .pt-paywalled; Google's property and class names, not a charge). Visitors who hit the gate see the page's
 * public summary above the sign-in prompt, so they still learn something. The summary is also the meta description.
 * Account pages (profile, checkout, billing) are never indexed: they are not data pages and robots.txt disallows them.
 *
 * Summaries are written by Gemini from a block of verified facts per page:
 *   wp govdata-summaries generate --type=<mp|imm|entity|country|lmia_riding|lmia_employer|riding|bill|all>
 *       [--ids=<keys or post ids>] [--limit=N] [--min-approved=100] [--group=20] [--force] [--dry-run]
 *   wp govdata-summaries sample --type=<type> [--n=10]
 *   wp govdata-summaries stats
 *
 * House style: no em or en dashes, except inside official riding names (Gemini::no_dashes keeps those).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Public_Summary {

	public const META       = 'pt_public_summary';
	public const META_HASH  = 'pt_public_summary_hash';
	public const META_AT    = 'pt_public_summary_at';
	public const META_FIXES = 'pt_public_summary_fixes';
	public const META_MODEL = 'pt_public_summary_model';
	public const VERSION    = 's3';
	public const DB_VERSION = '1';
	public const DB_OPTION  = 'pt_page_summaries_db_v';

	private const POST_TYPES  = [ 'mp', 'imm', 'entity' ];
	private const TABLE_TYPES = [ 'country', 'lmia_riding', 'lmia_employer', 'riding', 'bill' ];
	private const ALL_ORDER   = [ 'mp', 'imm', 'entity', 'country', 'lmia_riding', 'riding', 'bill', 'lmia_employer' ];

	private const PROVINCES = [
		'AB' => 'Alberta',
		'BC' => 'British Columbia',
		'MB' => 'Manitoba',
		'NB' => 'New Brunswick',
		'NL' => 'Newfoundland and Labrador',
		'NS' => 'Nova Scotia',
		'NT' => 'Northwest Territories',
		'NU' => 'Nunavut',
		'ON' => 'Ontario',
		'PE' => 'Prince Edward Island',
		'QC' => 'Quebec',
		'SK' => 'Saskatchewan',
		'YT' => 'Yukon',
	];

	private const LMIA_STREAMS = [
		'hw' => 'high-wage',
		'lw' => 'low-wage',
		'ag' => 'agricultural',
		'gt' => 'Global Talent',
		'pr' => 'permanent residence',
		'na' => 'not stated',
		'ot' => 'other',
	];

	private static ?self $instance = null;

	/** @var array<string,string> Per-request memo for table-backed summaries. */
	private static array $key_memo = [];

	private static ?bool $table_exists = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'admin_init', [ $this, 'install' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_action( 'wp_head', [ $this, 'head' ], 4 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'govdata-summaries generate', [ $this, 'cli' ] );
			\WP_CLI::add_command( 'govdata-summaries sample', [ $this, 'cli_sample' ] );
			\WP_CLI::add_command( 'govdata-summaries stats', [ $this, 'cli_stats' ] );
			\WP_CLI::add_command( 'govdata-gemini batch', [ Gemini::class, 'cli_batch' ] );
			\WP_CLI::add_command( 'govdata-gemini video', [ Gemini::class, 'cli_video' ] );
			\WP_CLI::add_command( 'govdata-gemini ask', [ Gemini::class, 'cli_ask' ] );
		}
	}

	/* ------------------------------------------------------------------ table install */

	public function install(): void {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
	page_key VARCHAR(120) NOT NULL,
	type VARCHAR(20) NOT NULL,
	summary TEXT NOT NULL,
	facts_hash CHAR(40) NOT NULL,
	dash_fixes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
	model VARCHAR(60) NOT NULL DEFAULT '',
	updated_at DATETIME NOT NULL,
	PRIMARY KEY  (page_key),
	KEY type (type)
) {$charset};";

		dbDelta( $sql );
		update_option( self::DB_OPTION, self::DB_VERSION, true );
		self::$table_exists = true;
		self::$key_memo     = [];
	}

	private static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_page_summaries';
	}

	private static function has_table(): bool {
		if ( null !== self::$table_exists ) {
			return self::$table_exists;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}
		$table              = self::table_name();
		self::$table_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
		return self::$table_exists;
	}

	/* ------------------------------------------------------------------ request + output */

	private function gated_page(): bool {
		return ! is_admin() && Access_Gate::instance()->is_data_page() && ! is_front_page();
	}

	/** The registration-walled part (Google calls it paywalled): the whole page body of a gated data page. */
	public function body_class( array $classes ): array {
		if ( $this->gated_page() ) {
			$classes[] = 'pt-paywalled';
		}
		return $classes;
	}

	public static function summary( int $post_id ): string {
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}
		return trim( (string) get_post_meta( $post_id, self::META, true ) );
	}

	public static function for_key( string $page_key ): string {
		$page_key = trim( $page_key );
		if ( '' === $page_key ) {
			return '';
		}
		if ( array_key_exists( $page_key, self::$key_memo ) ) {
			return self::$key_memo[ $page_key ];
		}
		if ( ! self::has_table() ) {
			return self::$key_memo[ $page_key ] = '';
		}
		global $wpdb;
		$table = self::table_name();
		$val   = $wpdb->get_var(
			$wpdb->prepare( "SELECT summary FROM {$table} WHERE page_key = %s LIMIT 1", $page_key )
		);
		return self::$key_memo[ $page_key ] = trim( (string) ( $val ?? '' ) );
	}

	public static function current_key(): string {
		if ( class_exists( Country_Reports::class ) ) {
			if ( Country_Reports::is_index() ) {
				return 'country_index';
			}
			if ( Country_Reports::is_aid() ) {
				return 'foreign_aid';
			}
			$slug = Country_Reports::slug();
			if ( '' !== $slug ) {
				return 'country:' . $slug;
			}
		}
		if ( class_exists( Lmia_Pages::class ) ) {
			$fed = Lmia_Pages::riding_number();
			if ( '' !== $fed ) {
				return 'lmia_riding:' . $fed;
			}
			$eid = Lmia_Pages::employer_id();
			if ( $eid > 0 ) {
				return 'lmia_employer:' . $eid;
			}
		}
		if ( class_exists( Ridings::class ) ) {
			$r = Ridings::instance();
			if ( $r->is_vacant_request() ) {
				$code = $r->request_code();
				if ( '' !== $code ) {
					return 'riding:' . $code;
				}
			}
		}
		if ( class_exists( Bill_Pages::class ) && Bill_Pages::is_bill() && ! Bill_Pages::is_vote() ) {
			$slug = Bill_Pages::slug();
			if ( '' !== $slug ) {
				$b = Bill_Pages::instance()->bill( $slug );
				if ( is_array( $b ) && ! empty( $b['id'] ) ) {
					return 'bill:' . (int) $b['id'];
				}
			}
		}
		return '';
	}

	public static function current(): string {
		$key = self::current_key();
		if ( '' !== $key ) {
			return self::for_key( $key );
		}
		if ( function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_queried_object_id' ) ) {
			$id = (int) get_queried_object_id();
			if ( $id > 0 && self::is_summarised_post( $id ) ) {
				return self::summary( $id );
			}
		}
		return '';
	}

	private static function is_summarised_post( int $post_id ): bool {
		if ( function_exists( 'get_post_type' ) && 'member-parliament' === get_post_type( $post_id ) ) {
			return true;
		}
		if ( function_exists( 'get_page_template_slug' ) ) {
			$tpl = (string) get_page_template_slug( $post_id );
			if ( 'page-templates/template-entity-report.php' === $tpl ) {
				return true;
			}
			if ( class_exists( Immigration_Pages::class ) && in_array( $tpl, Immigration_Pages::TEMPLATES, true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function current_url(): string {
		$key = self::current_key();
		if ( 'country_index' === $key ) {
			return home_url( '/countries/' );
		}
		if ( 'foreign_aid' === $key ) {
			return home_url( '/foreign-aid/' );
		}
		if ( str_starts_with( $key, 'country:' ) ) {
			$slug = substr( $key, 8 );
			return class_exists( Country_Reports::class )
				? Country_Reports::url( $slug )
				: home_url( '/country/' . rawurlencode( $slug ) . '/' );
		}
		if ( str_starts_with( $key, 'lmia_riding:' ) ) {
			$fed = substr( $key, 12 );
			if ( class_exists( Lmia_Pages::class ) ) {
				$r    = Lmia_Pages::instance()->riding( $fed );
				$slug = is_array( $r ) ? (string) ( $r['slug'] ?? '' ) : '';
				return Lmia_Pages::riding_url( $fed, $slug );
			}
			return home_url( '/foreign-workers/riding/' . $fed . '/' );
		}
		if ( str_starts_with( $key, 'lmia_employer:' ) ) {
			$eid = (int) substr( $key, 14 );
			if ( class_exists( Lmia_Pages::class ) ) {
				$e    = Lmia_Pages::instance()->employer( $eid );
				$slug = is_array( $e ) ? (string) ( $e['slug'] ?? '' ) : '';
				return Lmia_Pages::employer_url( $eid, $slug );
			}
			return home_url( '/foreign-workers/employer/' . $eid . '/' );
		}
		if ( str_starts_with( $key, 'riding:' ) ) {
			$code = substr( $key, 7 );
			return class_exists( Ridings::class )
				? Ridings::url( $code )
				: home_url( '/riding/' . $code . '/' );
		}
		if ( str_starts_with( $key, 'bill:' ) && class_exists( Bill_Pages::class ) ) {
			$slug = Bill_Pages::slug();
			if ( '' !== $slug ) {
				return Bill_Pages::url( $slug );
			}
		}
		if ( function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_queried_object_id' ) && function_exists( 'get_permalink' ) ) {
			$id   = (int) get_queried_object_id();
			$link = $id > 0 ? get_permalink( $id ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				return $link;
			}
		}
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return home_url( '' !== $path ? $path : '/' );
	}

	private static function current_title(): string {
		$key = self::current_key();
		if ( '' !== $key ) {
			$parts = (array) apply_filters( 'document_title_parts', [ 'title' => '' ] );
			$title = trim( (string) ( $parts['title'] ?? '' ) );
			if ( '' !== $title ) {
				return $title;
			}
		} elseif ( function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_queried_object_id' ) && function_exists( 'get_the_title' ) ) {
			$id = (int) get_queried_object_id();
			if ( $id > 0 ) {
				$title = trim( html_entity_decode( (string) get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( '' !== $title ) {
					return $title;
				}
			}
		}
		return function_exists( 'wp_get_document_title' ) ? (string) wp_get_document_title() : '';
	}

	public function head(): void {
		if ( ! $this->gated_page() ) {
			return;
		}
		$summary = self::current();
		if ( '' !== $summary ) {
			echo '<meta name="description" content="' . esc_attr( $summary ) . '">' . "\n";
		}
		$ld = [
			'@context'            => 'https://schema.org',
			'@type'               => 'WebPage',
			'name'                => wp_get_document_title(),
			'url'                 => self::current_url(),
			'isAccessibleForFree' => false,
			'hasPart'             => [ '@type' => 'WebPageElement', 'isAccessibleForFree' => false, 'cssSelector' => '.pt-paywalled' ],
			'publisher'           => [ '@type' => 'Organization', 'name' => 'govdata.ca' ],
		];
		if ( '' !== $summary ) {
			$ld['description'] = $summary;
		}
		echo '<script type="application/ld+json">' . wp_json_encode( $ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
	}

	/** Summary block for the sign-in prompt (Access_Gate::render_prompt). */
	public static function prompt_block(): string {
		$s = self::current();
		if ( '' === $s ) {
			return '';
		}
		return '<section class="pt-gate-summary"><p class="kicker">' . esc_html( self::current_title() ) . '</p><p>' . esc_html( $s ) . '</p></section>';
	}

	/* ------------------------------------------------------------------ pure facts builders */

	/**
	 * House style in the facts themselves: payload labels such as "2020–2025" would otherwise invite Gemini to copy the
	 * dash. Every string value goes through Gemini::no_dashes, keeping official riding names intact.
	 *
	 * @param array<mixed> $facts
	 * @param list<string> $keep
	 * @return array<mixed>
	 */
	public static function clean_facts( array $facts, array $keep ): array {
		foreach ( $facts as $k => $v ) {
			if ( is_array( $v ) ) {
				$facts[ $k ] = self::clean_facts( $v, $keep );
			} elseif ( is_string( $v ) && preg_match( '/[\x{2013}\x{2014}]/u', $v ) && ! in_array( $v, $keep, true ) ) {
				$facts[ $k ] = Gemini::no_dashes( $v, $keep )[0];
			}
		}
		return $facts;
	}

	private static function province_name( string $code ): ?string {
		$clean = trim( $code );
		if ( '' === $clean ) {
			return null;
		}
		$upper = strtoupper( $clean );
		if ( isset( self::PROVINCES[ $upper ] ) ) {
			return self::PROVINCES[ $upper ];
		}
		return $clean;
	}

	/**
	 * Collect official riding names from a facts array so Gemini::no_dashes() keeps dashes inside them.
	 *
	 * @param array<string,mixed> $facts
	 * @return list<string>
	 */
	public static function keep_names( array $facts, string $type = '' ): array {
		$names = [];
		if ( ! empty( $facts['riding'] ) && is_string( $facts['riding'] ) ) {
			$names[] = trim( $facts['riding'] );
		}
		if ( ! empty( $facts['ridings_held'] ) && is_array( $facts['ridings_held'] ) ) {
			foreach ( $facts['ridings_held'] as $term ) {
				if ( is_array( $term ) && ! empty( $term['riding'] ) && is_string( $term['riding'] ) ) {
					$names[] = trim( $term['riding'] );
				}
			}
		}
		if ( ! empty( $facts['name'] ) && is_string( $facts['name'] ) ) {
			$is_riding_type = in_array( $type, [ 'riding', 'lmia_riding' ], true );
			$page_hint      = isset( $facts['page'] ) && is_string( $facts['page'] )
				&& str_contains( strtolower( $facts['page'] ), 'riding' );
			$looks_riding   = '' === $type && ! isset( $facts['riding'] ) && ! isset( $facts['party'] )
				&& ( $page_hint || ! isset( $facts['page'] ) );
			if ( $is_riding_type || $looks_riding ) {
				$names[] = trim( $facts['name'] );
			}
		}
		return array_values( array_unique( array_filter( $names, static fn( $v ) => '' !== $v ) ) );
	}

	/**
	 * Pure facts builder for a federal riding record from Ridings::get().
	 * Deliberately excludes the current MP so the summary stays stable when the member changes.
	 *
	 * @param array<string,mixed> $riding Record from Ridings::get().
	 * @param array<string,mixed> $extra  Optional [ 'vacant' => bool, 'last_member' => ?string, 'last_member_until' => ?string ].
	 * @return array<string,mixed>
	 */
	public static function riding_facts( array $riding, array $extra = [] ): array {
		$name = trim( (string) ( $riding['name_en'] ?? '' ) );
		if ( '' === $name ) {
			return [];
		}

		$pop     = isset( $riding['population'] ) ? (int) $riding['population'] : 0;
		$bound   = trim( (string) ( $riding['boundary'] ?? '' ) );
		$stats   = is_array( $riding['stats'] ?? null ) ? $riding['stats'] : [];
		$sources = [ 'Elections Canada' ];
		if ( $pop > 0 ) {
			$sources[] = 'Statistics Canada (2021 census)';
		}

		$facts = [
			'page'            => 'Canadian federal riding',
			'name'            => $name,
			'province'        => self::province_name( (string) ( $riding['province'] ?? '' ) ),
			'population_2021' => $pop > 0 ? $pop : null,
			'boundaries'      => '' !== $bound ? $bound : null,
		];

		if ( ! empty( $extra['vacant'] ) ) {
			$facts['seat_vacant'] = true;
			$last_member          = trim( (string) ( $extra['last_member'] ?? '' ) );
			$last_until           = trim( (string) ( $extra['last_member_until'] ?? '' ) );
			if ( '' !== $last_member ) {
				$facts['last_member'] = $last_member;
			}
			if ( '' !== $last_until ) {
				$facts['last_member_until'] = $last_until;
			}
		}

		$g = is_array( $stats['grants'] ?? null ) ? $stats['grants'] : null;
		if ( $g ) {
			$g_total = (int) round( (float) ( $g['total_value'] ?? 0 ) );
			$g_count = (int) ( $g['agreement_count'] ?? 0 );
			if ( $g_count > 0 || 0 !== $g_total ) {
				$facts['federal_grants'] = array_filter( [
					'total_dollars' => $g_total,
					'agreements'    => $g_count > 0 ? $g_count : null,
					'first_year'    => (int) ( $g['first_year'] ?? 0 ) ?: null,
					'last_year'     => (int) ( $g['last_year'] ?? 0 ) ?: null,
					'source'        => 'Government of Canada grants and contributions disclosures',
				], static fn( $v ) => null !== $v );
				$sources[]               = 'Government of Canada grants and contributions disclosures';
			}
		}

		$l = is_array( $stats['lmia'] ?? null ) ? $stats['lmia'] : null;
		if ( $l && (int) ( $l['approved'] ?? 0 ) > 0 ) {
			$ly            = (int) ( $l['latest_year'] ?? 0 );
			$facts['lmia'] = array_filter( [
				'positions_approved_since_2014'  => (int) $l['approved'],
				'latest_full_year'               => $ly > 0 ? $ly : null,
				'positions_approved_latest_year' => $ly > 0 ? (int) ( $l['latest_approved'] ?? 0 ) : null,
				'source'                         => 'ESDC Labour Market Impact Assessment lists',
			], static fn( $v ) => null !== $v );
			$sources[]     = 'ESDC Labour Market Impact Assessment lists';
		}

		$facts['source'] = implode( '; ', $sources );
		return array_filter( $facts, static fn( $v ) => null !== $v );
	}

	/**
	 * Pure facts builder for an LMIA riding payload (grantconts.lmia_report 'riding:<fed>').
	 * Never includes employer names.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public static function lmia_riding_facts( array $payload ): array {
		$name = trim( (string) ( $payload['name'] ?? '' ) );
		if ( '' === $name ) {
			return [];
		}

		$pop  = (int) ( $payload['pop'] ?? 0 );
		$cpop = (int) ( $payload['canada_pop'] ?? 0 );
		$full = array_values( array_filter( array_map( 'intval', (array) ( $payload['full_years'] ?? [] ) ), static fn( $y ) => $y > 0 ) );
		$ly   = $full ? max( $full ) : 0;
		$by   = (array) ( $payload['by_year'] ?? [] );
		$cby  = (array) ( $payload['canada_by_year'] ?? [] );

		$latest = null;
		if ( $ly > 0 && isset( $by[ $ly ] ) ) {
			$lyv         = (array) $by[ $ly ];
			$ly_approved = (int) ( $lyv[0] ?? 0 );
			$latest      = array_filter( [
				'year'                      => $ly,
				'positions_approved'        => $ly_approved,
				'per_1000_residents'        => $pop > 0 ? round( $ly_approved * 1000 / $pop, 1 ) : null,
				'canada_per_1000_residents' => ( $cpop > 0 && isset( $cby[ $ly ] ) ) ? round( (int) $cby[ $ly ] * 1000 / $cpop, 1 ) : null,
			], static fn( $v ) => null !== $v );
		}

		$top_stream = null;
		$byst       = (array) ( $payload['by_stream'] ?? [] );
		if ( $byst ) {
			$best_code = null;
			$best_pos  = 0;
			foreach ( $byst as $code => $vals ) {
				$pos = (int) ( ( (array) $vals )[0] ?? 0 );
				if ( $pos > $best_pos ) {
					$best_pos  = $pos;
					$best_code = (string) $code;
				}
			}
			if ( null !== $best_code && $best_pos > 0 ) {
				$top_stream = [
					'stream'             => self::LMIA_STREAMS[ $best_code ] ?? $best_code,
					'positions_approved' => $best_pos,
				];
			}
		}

		$approved           = (int) ( $payload['approved'] ?? 0 );
		$refused            = (int) ( $payload['refused'] ?? 0 );
		$approved_employers = (int) ( $payload['approved_employers'] ?? 0 );
		$employer_count     = (int) ( $payload['employer_count'] ?? 0 );

		$facts = [
			'page'                          => 'Foreign worker approvals (LMIA) in a federal riding',
			'name'                          => $name,
			'province'                      => self::province_name( (string) ( $payload['prov'] ?? '' ) ),
			'population_2021'               => $pop > 0 ? $pop : null,
			'positions_approved_since_2014' => $approved > 0 ? $approved : null,
			'positions_refused_since_2014'  => $refused > 0 ? $refused : null,
			'approved_employers_since_2014' => $approved_employers > 0 ? $approved_employers : null,
			'employer_count'                => $employer_count > 0 ? $employer_count : null,
			'latest_full_year'              => $latest,
			'top_stream'                    => $top_stream,
			'source'                        => 'ESDC Positive and Negative LMIA Employers Lists',
		];

		return array_filter( $facts, static fn( $v ) => null !== $v );
	}

	/**
	 * Pure facts builder for an LMIA employer payload (grantconts.lmia_employer_report).
	 * Returns [] for sole proprietors (individuals).
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public static function lmia_employer_facts( array $payload ): array {
		if ( ! empty( $payload['person'] ) || ! empty( $payload['is_person'] ) ) {
			return [];
		}
		$name = trim( (string) ( $payload['name'] ?? '' ) );
		if ( '' === $name ) {
			return [];
		}

		$yrs = [];
		foreach ( (array) ( $payload['years'] ?? [] ) as $row ) {
			$r = (array) $row;
			$y = (int) ( $r[0] ?? 0 );
			if ( $y > 0 && ( count( $r ) < 2 || (int) ( $r[1] ?? 0 ) > 0 || (int) ( $r[2] ?? 0 ) > 0 ) ) {
				$yrs[] = $y;
			}
		}

		$raw_streams = (array) ( $payload['streams'] ?? [] );
		usort( $raw_streams, static fn( $a, $b ) => (int) ( ( (array) $b )[1] ?? 0 ) <=> (int) ( ( (array) $a )[1] ?? 0 ) );
		$streams = [];
		foreach ( array_slice( $raw_streams, 0, 3 ) as $s ) {
			$s    = (array) $s;
			$code = trim( (string) ( $s[0] ?? '' ) );
			if ( '' === $code ) {
				continue;
			}
			$pos = isset( $s[1] ) ? (int) $s[1] : null;
			if ( null !== $pos && $pos <= 0 ) {
				continue;
			}
			$entry = [ 'stream' => self::LMIA_STREAMS[ $code ] ?? $code ];
			if ( null !== $pos ) {
				$entry['positions_approved'] = $pos;
			}
			$streams[] = $entry;
		}

		$primary_location = null;
		$locations        = (array) ( $payload['locations'] ?? [] );
		if ( ! empty( $locations[0] ) && is_array( $locations[0] ) ) {
			$loc       = $locations[0];
			$prov_code = trim( (string) ( $loc[0] ?? '' ) );
			$city      = trim( (string) ( $loc[1] ?? '' ) );
			$prov      = 'XX' === strtoupper( $prov_code ) ? 'Outside Canada' : self::province_name( $prov_code );
			$loc_parts = array_filter( [
				'city'     => '' !== $city ? $city : null,
				'province' => $prov,
			], static fn( $v ) => null !== $v );
			if ( $loc_parts ) {
				$primary_location = $loc_parts;
			}
		}

		$approved  = (int) ( $payload['approved'] ?? 0 );
		$refused   = (int) ( $payload['refused'] ?? 0 );
		$noc_count = (int) ( $payload['noc_count'] ?? 0 );
		$loc_count = (int) ( $payload['location_count'] ?? 0 );

		$facts = [
			'page'               => 'Foreign worker approvals (LMIA) for one employer',
			'employer'           => $name,
			'positions_approved' => $approved > 0 ? $approved : null,
			'positions_refused'  => $refused > 0 ? $refused : null,
			'first_year'         => $yrs ? min( $yrs ) : null,
			'last_year'          => $yrs ? max( $yrs ) : null,
			'main_streams'       => $streams ?: null,
			'occupations_count'  => $noc_count > 0 ? $noc_count : null,
			'locations_count'    => $loc_count > 0 ? $loc_count : null,
			'primary_location'   => $primary_location,
			'source'             => 'ESDC Positive and Negative LMIA Employers Lists',
		];

		return array_filter( $facts, static fn( $v ) => null !== $v );
	}

	/**
	 * Pure facts builder for an entity funding snapshot (Entity_Reports::cached_snapshot() or build_snapshot()).
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	public static function entity_facts( array $snapshot ): array {
		$data   = is_array( $snapshot['payload'] ?? null ) ? $snapshot['payload'] : $snapshot;
		$name   = trim( (string) ( $data['entity_name'] ?? $snapshot['name'] ?? '' ) );
		$totals = is_array( $data['totals'] ?? null ) ? $data['totals'] : [];
		if ( '' === $name || ! $totals ) {
			return [];
		}

		$total_funding = (int) round( (float) ( $totals['total_funding'] ?? $snapshot['total'] ?? 0 ) );
		$agreements    = (int) ( $totals['agreement_count'] ?? $snapshot['count'] ?? 0 );
		if ( $agreements <= 0 && 0 === $total_funding ) {
			return [];
		}

		$peak = null;
		if ( is_array( $totals['peak_year'] ?? null ) && (int) ( $totals['peak_year']['year'] ?? 0 ) > 0 ) {
			$peak = [
				'year'          => (int) $totals['peak_year']['year'],
				'total_dollars' => (int) round( (float) ( $totals['peak_year']['total'] ?? 0 ) ),
			];
		}

		$by_prog = (array) ( $data['by_program'] ?? [] );
		usort( $by_prog, static fn( $a, $b ) => (float) ( ( (array) $b )['total'] ?? 0 ) <=> (float) ( ( (array) $a )['total'] ?? 0 ) );
		$top_programs = [];
		foreach ( array_slice( $by_prog, 0, 3 ) as $p ) {
			$p     = (array) $p;
			$pname = trim( (string) ( $p['program'] ?? '' ) );
			$ptot  = (int) round( (float) ( $p['total'] ?? 0 ) );
			if ( '' !== $pname && 0 !== $ptot ) {
				$top_programs[] = [
					'program'       => $pname,
					'total_dollars' => $ptot,
				];
			}
		}

		$by_dept = (array) ( $data['by_department'] ?? [] );
		usort( $by_dept, static fn( $a, $b ) => (float) ( ( (array) $b )['total'] ?? 0 ) <=> (float) ( ( (array) $a )['total'] ?? 0 ) );
		$top_departments = [];
		foreach ( array_slice( $by_dept, 0, 2 ) as $d ) {
			$d     = (array) $d;
			$dname = trim( (string) ( $d['department'] ?? '' ) );
			$dtot  = (int) round( (float) ( $d['total'] ?? 0 ) );
			if ( '' !== $dname && 0 !== $dtot ) {
				$top_departments[] = [
					'department'    => $dname,
					'total_dollars' => $dtot,
				];
			}
		}

		$facts = [
			'page'                  => 'Federal grants and contributions to an organisation',
			'organisation'          => $name,
			'total_funding_dollars' => $total_funding,
			'agreements'            => $agreements > 0 ? $agreements : null,
			'first_year'            => (int) ( $totals['first_year'] ?? 0 ) ?: null,
			'last_year'             => (int) ( $totals['last_year'] ?? 0 ) ?: null,
			'peak_year'             => $peak,
			'top_programs'          => $top_programs ?: null,
			'top_departments'       => $top_departments ?: null,
			'source'                => 'Government of Canada Grants and Contributions open data',
		];

		return array_filter( $facts, static fn( $v ) => null !== $v );
	}

	/**
	 * Pure facts builder for one federal bill from a Bill_Pages::bill() array.
	 * Never includes AI summaries, immigration labels or tags; removes em and en dashes.
	 *
	 * @param array<string,mixed> $bill
	 * @return array<string,mixed>
	 */
	public static function bill_facts( array $bill ): array {
		$number = trim( (string) ( $bill['number'] ?? '' ) );
		if ( '' === $number ) {
			return [];
		}

		$session_raw = trim( (string) ( $bill['session'] ?? '' ) );
		$session     = null;
		if ( '' !== $session_raw ) {
			if ( class_exists( Bill_Pages::class ) && method_exists( Bill_Pages::class, 'session_label' ) ) {
				$session = Bill_Pages::session_label( $session_raw ) ?: null;
			} elseif ( preg_match( '/^(\d+)-(\d+)$/', $session_raw, $m ) ) {
				$ord = static function ( int $n ): string {
					$mod100 = $n % 100;
					if ( $mod100 >= 11 && $mod100 <= 13 ) {
						return $n . 'th';
					}
					return $n . match ( $n % 10 ) {
						1       => 'st',
						2       => 'nd',
						3       => 'rd',
						default => 'th',
					};
				};
				$session = $ord( (int) $m[1] ) . ' Parliament, ' . $ord( (int) $m[2] ) . ' session';
			} else {
				$session = $session_raw;
			}
		}

		$title      = trim( (string) ( $bill['title'] ?? $bill['title_short'] ?? $bill['title_long'] ?? '' ) );
		$long_title = trim( (string) ( $bill['title_long'] ?? '' ) );
		$sponsor    = is_array( $bill['sponsor'] ?? null ) ? $bill['sponsor'] : [];

		$on_bill_count = 0;
		$newest_vote   = null;
		foreach ( (array) ( $bill['votes'] ?? [] ) as $v ) {
			if ( ! is_array( $v ) || empty( $v['on_bill'] ) ) {
				continue;
			}
			++$on_bill_count;
			$v_date = (string) ( $v['date'] ?? '' );
			$v_num  = (int) ( $v['number'] ?? 0 );
			$v_id   = (int) ( $v['id'] ?? 0 );
			if ( null === $newest_vote
				|| $v_date > (string) ( $newest_vote['date'] ?? '' )
				|| ( $v_date === (string) ( $newest_vote['date'] ?? '' ) && $v_num > (int) ( $newest_vote['number'] ?? 0 ) )
				|| ( $v_date === (string) ( $newest_vote['date'] ?? '' ) && $v_num === (int) ( $newest_vote['number'] ?? 0 ) && $v_id > (int) ( $newest_vote['id'] ?? 0 ) )
			) {
				$newest_vote = $v;
			}
		}

		$last_vote = null;
		if ( null !== $newest_vote ) {
			$last_vote = array_filter( [
				'date'   => trim( (string) ( $newest_vote['date'] ?? '' ) ) ?: null,
				'stage'  => trim( (string) ( $newest_vote['type_label'] ?? $newest_vote['type'] ?? '' ) ) ?: null,
				'result' => trim( (string) ( $newest_vote['result_label'] ?? $newest_vote['result'] ?? '' ) ) ?: null,
				'yea'    => isset( $newest_vote['yea'] ) ? (int) $newest_vote['yea'] : null,
				'nay'    => isset( $newest_vote['nay'] ) ? (int) $newest_vote['nay'] : null,
			], static fn( $val ) => null !== $val );
			if ( ! $last_vote ) {
				$last_vote = null;
			}
		}

		$acts = [];
		foreach ( (array) ( $bill['acts'] ?? [] ) as $act ) {
			$a = trim( (string) $act );
			if ( '' !== $a ) {
				$acts[] = $a;
				if ( count( $acts ) >= 3 ) {
					break;
				}
			}
		}

		$debates  = is_array( $bill['debates'] ?? null ) ? $bill['debates'] : [];
		$speeches = (int) ( $debates['house'] ?? 0 ) + (int) ( $debates['committee'] ?? 0 );

		$facts = [
			'bill_number'            => $number,
			'session'                => $session,
			'title'                  => '' !== $title ? $title : null,
			'long_title'             => ( '' !== $long_title && $long_title !== $title ) ? $long_title : null,
			'bill_type'              => trim( (string) ( $bill['type_label'] ?? $bill['bill_type'] ?? '' ) ) ?: null,
			'sponsor'                => trim( (string) ( $sponsor['name'] ?? '' ) ) ?: null,
			'sponsor_party'          => trim( (string) ( $sponsor['party'] ?? '' ) ) ?: null,
			'introduced'             => trim( (string) ( $bill['introduced'] ?? '' ) ) ?: null,
			'outcome'                => trim( (string) ( $bill['outcome_label'] ?? $bill['outcome'] ?? '' ) ) ?: null,
			'latest_stage'           => trim( (string) ( $bill['major_stage'] ?? '' ) ) ?: null,
			'royal_assent'           => trim( (string) ( $bill['royal_assent'] ?? '' ) ) ?: null,
			'statute'                => trim( (string) ( $bill['statute'] ?? '' ) ) ?: null,
			'recorded_votes_on_bill' => $on_bill_count > 0 ? $on_bill_count : null,
			'last_vote_on_bill'      => $last_vote,
			'acts_amended'           => $acts ?: null,
			'debate_speeches'        => $speeches > 0 ? $speeches : null,
			'source'                 => 'LEGISinfo and House of Commons recorded divisions',
		];

		$facts = array_filter( $facts, static fn( $v ) => null !== $v );
		$facts = self::clean_facts( $facts, [] );
		if ( isset( $facts['long_title'], $facts['title'] ) && $facts['long_title'] === $facts['title'] ) {
			unset( $facts['long_title'] );
		}
		return $facts;
	}

	/** Verified facts for one MP page: post meta, taxonomies, riding terms and, when available, the bills database. */
	public function mp_facts( int $id ): array {
		$term = static function ( string $tax ) use ( $id ) {
			$t = get_the_terms( $id, $tax );
			return $t && ! is_wp_error( $t ) ? html_entity_decode( $t[0]->name, ENT_QUOTES ) : null;
		};
		$m = static fn( string $k ) => ( '' !== ( $v = (string) get_post_meta( $id, $k, true ) ) ) ? $v : null;

		$riding = null;
		if ( class_exists( Ridings::class ) && method_exists( Ridings::class, 'display_riding_name' ) ) {
			$dn     = (string) Ridings::display_riding_name( $id );
			$riding = '' !== trim( $dn ) ? $dn : null;
		}
		if ( null === $riding ) {
			$riding = $m( 'pt_mp_district' ) ?? $m( 'riding' );
		}

		$is_former    = class_exists( Ridings::class ) && Ridings::is_former( $id );
		$ridings_held = null;
		if ( class_exists( Ridings::class ) ) {
			$raw_terms = array_slice( Ridings::instance()->terms_for_post( $id ), 0, 5 );
			if ( $raw_terms ) {
				$held = [];
				foreach ( $raw_terms as $rt ) {
					$entry = array_filter( [
						'riding'     => trim( (string) ( $rt['riding_name'] ?? '' ) ),
						'boundaries' => Ridings::order_short( (int) ( $rt['rep_order'] ?? 0 ) ),
						'party'      => trim( (string) ( $rt['party'] ?? '' ) ),
						'from'       => trim( (string) ( $rt['start_date'] ?? '' ) ),
						'to'         => '' !== trim( (string) ( $rt['end_date'] ?? '' ) ) ? trim( (string) $rt['end_date'] ) : 'present',
					], static fn( $v ) => '' !== $v && null !== $v );
					if ( ! empty( $entry['riding'] ) ) {
						$held[] = $entry;
					}
				}
				if ( $held ) {
					$ridings_held = $held;
				}
			}
		}

		$facts = [
			'page'            => 'Canadian Member of Parliament profile',
			'name'            => html_entity_decode( get_the_title( $id ), ENT_QUOTES ),
			'status'          => $is_former ? 'former MP' : null,
			'party'           => $term( 'mp_party' ),
			'riding'          => $riding,
			'province'        => $term( 'mp_region' ),
			'term_start'      => $m( 'mp_term_start' ),
			'term_end'        => $m( 'mp_term_end' ),
			'ridings_held'    => $ridings_held,
			'office_spending' => null,
		];
		// A former MP's spending must fall in the term: two records imported from an old roster (Morneau, Levitt) carry
		// figures to December 2025, years after they left. Leave spending out when it ends over a year after the term.
		$spend_to_year = (int) substr( (string) $m( 'finance_data_to' ), -4 );
		$term_end_year = (int) substr( (string) $m( 'mp_term_end' ), 0, 4 );
		$spend_ok      = ! ( $is_former && $spend_to_year && $term_end_year && $spend_to_year > $term_end_year + 1 );
		if ( $spend_ok && $m( 'total_spend' ) ) {
			$facts['office_spending'] = array_filter( [
				'total_dollars'     => (int) $m( 'total_spend' ),
				'travel_dollars'    => $m( 'travel_spend' ) ? (int) $m( 'travel_spend' ) : null,
				'contracts_dollars' => $m( 'contracts_n' ) ? (int) $m( 'contracts_n' ) : null, // contracts_n holds contract spending in dollars (MP finance warmer)
				'from'              => $m( 'finance_data_from' ),
				'to'                => $m( 'finance_data_to' ),
				'source'            => "House of Commons Members' Expenditures Reports",
			], static fn( $v ) => null !== $v );
		}
		$pid = (int) get_post_meta( $id, 'op_politician_id', true );
		if ( $pid && class_exists( Bills_DB::class ) && Bills_DB::is_configured() ) {
			try {
				$p  = Multi_DB::instance()->connection( Bills_DB::ALIAS )->pdo();
				$sv = $p->prepare(
					"SELECT COUNT(*) n, SUM(mv.vote='Y') y, SUM(mv.vote='N') nn, MIN(v.vote_date) f, MAX(v.vote_date) t
					 FROM bill_member_votes mv JOIN bill_votes v ON v.id=mv.vote_id
					 WHERE mv.politician_id = ? AND v.on_bill = 1"
				);
				$sv->execute( [ $pid ] );
				$v  = $sv->fetch();
				$ss = $p->prepare( "SELECT COUNT(*) n, SUM(outcome='law') law FROM bills WHERE sponsor_politician_id = ?" );
				$ss->execute( [ $pid ] );
				$s                             = $ss->fetch();
				// "62 recorded votes on bills", never "votes on 62 bills": one bill can have several recorded votes.
				$facts['house_recorded_votes'] = (int) ( $v['n'] ?? 0 ) ? [ 'recorded_votes_on_bills' => (int) $v['n'], 'voted_yea' => (int) $v['y'], 'voted_nay' => (int) $v['nn'], 'first_vote' => $v['f'], 'last_vote' => $v['t'], 'note' => 'counts recorded House votes, not bills' ] : null;
				$facts['bills_sponsored']      = (int) ( $s['n'] ?? 0 ) ? [ 'bills' => (int) $s['n'], 'became_law' => (int) $s['law'] ] : null;
			} catch ( \Throwable $e ) {
				// The summary is still useful without the bill record.
			}
		}
		$facts['source'] = 'House of Commons, Parliament of Canada';
		return array_filter( $facts, static fn( $v ) => null !== $v );
	}

	/* ------------------------------------------------------------------ prompts */

	private const RULES = <<<'TXT'
Rules:
- Use ONLY the facts in the JSON you are given for each item. Do not add anything you know from elsewhere. Do not guess. Leave out any fact that is null or missing.
- 2 or 3 plain sentences, at most 320 characters in total per summary. Canadian spelling.
- Neutral and factual: no praise, criticism, adjectives about performance, or comparisons the facts do not state.
- Money: write it like "$941,572". Counts: write them like "12,345". Dates: write them like "October 19, 2015", never "2015-10-19". Periods: use the from/to given (for example "from October 2021 to September 2025").
- Do not use he, she, his or her. Repeat the subject's name or surname, or say "the MP" when writing about an MP.
- Never use em dashes or en dashes ("—" or "–") anywhere, EXCEPT inside an official riding name exactly as given in the facts. Use commas or periods instead.
- Do not mention govdata.ca, sign-in, accounts or this page.
- Return a JSON object {"results":[{"id":"...","summary":"..."}]} with one entry for every item id you were given.
TXT;

	private const TYPE_INTROS = [
		'mp'            => 'You write short public summaries shown at the top of data pages about Canadian Members of Parliament (sitting and former). They are what search engines and visitors who are not signed in see. When status is "former MP", state that the person is a former MP.',
		'imm'           => 'You write short public summaries shown at the top of Canadian immigration data pages (permanent residents, temporary residents, refugee claims, Express Entry, legislation, jobs and asylum). They are what search engines and visitors who are not signed in see.',
		'entity'        => 'You write short public summaries shown at the top of data pages about federal grants and contributions awarded to an organisation in Canada. They are what search engines and visitors who are not signed in see.',
		'country'       => 'You write short public summaries shown at the top of data pages about a country\'s ties with Canada (immigration, foreign aid, laws and Parliament), the countries index, or Canada\'s foreign aid overview. They are what search engines and visitors who are not signed in see.',
		'lmia_riding'   => 'You write short public summaries shown at the top of data pages about temporary foreign worker approvals (Labour Market Impact Assessments, LMIAs) in a Canadian federal riding. Make clear that an approval is permission to hire, not a count of workers who arrived. They are what search engines and visitors who are not signed in see.',
		'lmia_employer' => 'You write short public summaries shown at the top of data pages about temporary foreign worker approvals (Labour Market Impact Assessments, LMIAs) for one employer in Canada. Make clear that an approval is permission to hire, not a count of workers hired. They are what search engines and visitors who are not signed in see.',
		'riding'        => 'You write short public summaries shown at the top of data pages about a Canadian federal riding. Describe the riding itself (population, boundaries, federal grants, LMIA approvals, and vacancy if the seat is vacant), not its current MP. They are what search engines and visitors who are not signed in see.',
		'bill'          => 'You write short public summaries shown at the top of data pages about one federal bill in the Parliament of Canada: what it is, who sponsored it, how far it got and how the House voted. Do not describe the bill as good or bad. They are what search engines and visitors who are not signed in see.',
	];

	public static function system_prompt( string $type ): string {
		$intro = self::TYPE_INTROS[ $type ] ?? self::TYPE_INTROS['mp'];
		return $intro . "\n\n" . self::RULES;
	}

	/* ------------------------------------------------------------------ generation CLI */

	/**
	 * Generate public summaries with Gemini.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Page type to summarise.
	 * ---
	 * default: mp
	 * options:
	 *   - mp
	 *   - imm
	 *   - entity
	 *   - country
	 *   - lmia_riding
	 *   - lmia_employer
	 *   - riding
	 *   - bill
	 *   - all
	 * ---
	 *
	 * [--ids=<ids>]
	 * : Comma list of keys or post ids.
	 *
	 * [--limit=<n>]
	 * : At most this many pages per type.
	 *
	 * [--min-approved=<n>]
	 * : Minimum approved positions for lmia_employer.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--group=<n>]
	 * : Items per Gemini request (max 40).
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--force]
	 * : Redo pages whose facts have not changed.
	 *
	 * [--dry-run]
	 * : Print the facts that would be sent; call nothing.
	 */
	public function cli( $args, $assoc ): void {
		$type = (string) ( $assoc['type'] ?? 'mp' );
		if ( 'all' !== $type && ! in_array( $type, self::ALL_ORDER, true ) ) {
			\WP_CLI::error( 'Unknown --type: ' . $type );
		}

		$this->install();

		$ids_filter   = ! empty( $assoc['ids'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['ids'] ) ) ) ) : [];
		$limit        = max( 0, (int) ( $assoc['limit'] ?? 0 ) );
		$min_approved = max( 0, (int) ( $assoc['min-approved'] ?? 100 ) );
		$group_size   = max( 1, min( 40, (int) ( $assoc['group'] ?? 20 ) ) );
		$force        = ! empty( $assoc['force'] );
		$dry_run      = ! empty( $assoc['dry-run'] );

		$types = 'all' === $type ? self::ALL_ORDER : [ $type ];
		foreach ( $types as $t ) {
			$this->generate_type( $t, $ids_filter, $limit, $min_approved, $group_size, $force, $dry_run );
		}
	}

	/**
	 * Print a random sample of stored summaries for one type.
	 *
	 * ## OPTIONS
	 *
	 * --type=<type>
	 * : Page type.
	 * ---
	 * options:
	 *   - mp
	 *   - imm
	 *   - entity
	 *   - country
	 *   - lmia_riding
	 *   - lmia_employer
	 *   - riding
	 *   - bill
	 * ---
	 *
	 * [--n=<n>]
	 * : Number of summaries to print.
	 * ---
	 * default: 10
	 * ---
	 */
	public function cli_sample( $args, $assoc ): void {
		$type = (string) ( $assoc['type'] ?? '' );
		if ( ! in_array( $type, self::ALL_ORDER, true ) ) {
			\WP_CLI::error( 'Unknown --type: ' . $type );
		}
		$n = max( 1, min( 200, (int) ( $assoc['n'] ?? 10 ) ) );

		if ( in_array( $type, self::POST_TYPES, true ) ) {
			$q = $this->post_query_for_type( $type );
			if ( ! $q ) {
				\WP_CLI::log( 'No summaries stored for ' . $type . '.' );
				return;
			}
			$q['posts_per_page'] = $n;
			$q['orderby']        = 'rand';
			$q['meta_query']     = array_merge( (array) ( $q['meta_query'] ?? [] ), [
				[
					'key'     => self::META,
					'value'   => '',
					'compare' => '!=',
				],
			] );
			$ids = get_posts( $q );
			foreach ( $ids as $pid ) {
				$pid   = (int) $pid;
				$title = html_entity_decode( (string) get_the_title( $pid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				\WP_CLI::log( sprintf( '%d | %s | %s', $pid, $title, self::summary( $pid ) ) );
			}
			return;
		}

		if ( ! self::has_table() ) {
			\WP_CLI::log( 'Summary table is not installed yet.' );
			return;
		}
		global $wpdb;
		$table = self::table_name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT page_key, summary FROM {$table} WHERE type = %s AND summary != '' ORDER BY RAND() LIMIT %d",
				$type,
				$n
			),
			ARRAY_A
		);
		$lmia_names = ( 'lmia_riding' === $type && class_exists( Lmia_Pages::class ) ) ? Lmia_Pages::instance()->riding_names() : [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$key   = (string) $row['page_key'];
			$label = $key;
			if ( 'riding' === $type && str_starts_with( $key, 'riding:' ) && class_exists( Ridings::class ) ) {
				$r     = Ridings::instance()->get( substr( $key, 7 ), Ridings::CURRENT_ORDER );
				$label = is_array( $r ) && ! empty( $r['name_en'] ) ? (string) $r['name_en'] : $key;
			} elseif ( 'lmia_riding' === $type && str_starts_with( $key, 'lmia_riding:' ) ) {
				$fed   = substr( $key, 12 );
				$label = (string) ( $lmia_names[ $fed ][0] ?? $key );
			}
			\WP_CLI::log( sprintf( '%s | %s | %s', $key, $label, trim( (string) $row['summary'] ) ) );
		}
	}

	/**
	 * Report stored summary counts, total pages (where cheap) and dash fixes per type.
	 */
	public function cli_stats( $args, $assoc ): void {
		global $wpdb;
		$has_table   = self::has_table();
		$table       = self::table_name();
		$sum_written = 0;
		$sum_fixes   = 0;

		foreach ( self::ALL_ORDER as $type ) {
			$with  = 0;
			$total = null;
			$fixes = 0;

			if ( in_array( $type, self::POST_TYPES, true ) ) {
				$q = $this->post_query_for_type( $type );
				if ( $q ) {
					$q['posts_per_page'] = -1;
					$all_ids             = array_map( 'intval', get_posts( $q ) );
					$total               = count( $all_ids );
					if ( $all_ids ) {
						$in   = implode( ',', array_fill( 0, count( $all_ids ), '%d' ) );
						$with = (int) $wpdb->get_var(
							$wpdb->prepare(
								// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value != '' AND post_id IN ({$in})",
								self::META,
								...$all_ids
							)
						);
						$fixes = (int) $wpdb->get_var(
							$wpdb->prepare(
								// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								"SELECT COALESCE(SUM(CAST(meta_value AS UNSIGNED)), 0) FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$in})",
								self::META_FIXES,
								...$all_ids
							)
						);
					}
				}
			} else {
				if ( $has_table ) {
					$row = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT COUNT(*) AS n, COALESCE(SUM(dash_fixes), 0) AS fixes FROM {$table} WHERE type = %s AND summary != ''",
							$type
						),
						ARRAY_A
					);
					$with  = (int) ( $row['n'] ?? 0 );
					$fixes = (int) ( $row['fixes'] ?? 0 );
				}
				$total = $this->cheap_total_for_table_type( $type );
			}

			$sum_written += $with;
			$sum_fixes   += $fixes;
			\WP_CLI::log( sprintf(
				'%-14s | summaries: %6d / %-6s | dash fixes: %d',
				$type,
				$with,
				null !== $total ? (string) $total : '-',
				$fixes
			) );
		}

		\WP_CLI::success( sprintf( 'total summaries: %d | total dash fixes: %d', $sum_written, $sum_fixes ) );
	}

	/* ------------------------------------------------------------------ generation internals */

	/**
	 * @param list<string> $ids_filter
	 */
	private function generate_type( string $type, array $ids_filter, int $limit, int $min_approved, int $group_size, bool $force, bool $dry_run ): void {
		$items   = $this->collect_items( $type, $ids_filter, $limit, $min_approved );
		$model   = Gemini::model();
		$is_post = in_array( $type, self::POST_TYPES, true );
		$hashes  = $is_post ? [] : $this->load_table_hashes( $type );

		$pending = [];
		$done    = 0;
		$skipped = 0;
		$failed  = 0;
		$fixes   = 0;

		foreach ( $items as $key => $facts ) {
			$key   = (string) $key;
			$facts = self::clean_facts( $facts, self::keep_names( $facts, $type ) );
			$json  = (string) wp_json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
			$hash = sha1( self::VERSION . $model . $type . $json );

			$stored_hash = $is_post
				? (string) get_post_meta( (int) $key, self::META_HASH, true )
				: (string) ( $hashes[ $key ] ?? '' );

			if ( ! $force && $stored_hash === $hash ) {
				++$skipped;
				continue;
			}
			if ( $dry_run ) {
				\WP_CLI::log( "[$type:$key] " . $json );
				continue;
			}
			$pending[ $key ] = [ 'facts' => $facts, 'hash' => $hash ];
		}

		if ( ! $dry_run && $pending ) {
			$system = self::system_prompt( $type );
			$schema = [
				'type'       => 'OBJECT',
				'properties' => [
					'results' => [
						'type'  => 'ARRAY',
						'items' => [
							'type'       => 'OBJECT',
							'properties' => [
								'id'      => [ 'type' => 'STRING' ],
								'summary' => [ 'type' => 'STRING' ],
							],
							'required'   => [ 'id', 'summary' ],
						],
					],
				],
				'required'   => [ 'results' ],
			];
			$total_pending = count( $pending );

			foreach ( array_chunk( $pending, $group_size, true ) as $chunk ) {
				$payload_items = [];
				foreach ( $chunk as $k => $entry ) {
					$payload_items[] = [ 'id' => (string) $k, 'facts' => $entry['facts'] ];
				}
				$want = array_fill_keys( array_map( 'strval', array_keys( $chunk ) ), true );

				$out = Gemini::json(
					$system,
					"Items:\n" . wp_json_encode( [ 'items' => $payload_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					$schema,
					8192,
					512
				);

				if ( ! is_wp_error( $out ) ) {
					foreach ( (array) ( $out['results'] ?? [] ) as $row ) {
						$rid     = (string) ( $row['id'] ?? '' );
						$raw_sum = trim( (string) ( $row['summary'] ?? '' ) );
						if ( isset( $want[ $rid ] ) && '' !== $raw_sum ) {
							unset( $want[ $rid ] );
							[ $text, $n ] = Gemini::no_dashes( $raw_sum, self::keep_names( $chunk[ $rid ]['facts'], $type ) );
							$fixes       += $n;
							$this->store_summary( $type, $rid, $text, $chunk[ $rid ]['hash'], $n, $model );
							++$done;
							if ( 0 === $done % 25 || $done <= 3 ) {
								\WP_CLI::log( sprintf( '[%s %d/%d] %s: %s', $type, $done, $total_pending, $rid, $text ) );
							}
						}
					}
				}

				// Retry any missing ids once, one by one.
				foreach ( array_keys( $want ) as $miss_id ) {
					$miss_id = (string) $miss_id;
					$retry   = Gemini::json(
						$system,
						"Items:\n" . wp_json_encode( [ 'items' => [ [ 'id' => $miss_id, 'facts' => $chunk[ $miss_id ]['facts'] ] ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						$schema,
						8192,
						512
					);
					$got = '';
					if ( ! is_wp_error( $retry ) ) {
						foreach ( (array) ( $retry['results'] ?? [] ) as $row ) {
							if ( (string) ( $row['id'] ?? '' ) === $miss_id && '' !== trim( (string) ( $row['summary'] ?? '' ) ) ) {
								$got = trim( (string) $row['summary'] );
								break;
							}
						}
					}
					if ( '' === $got ) {
						++$failed;
						\WP_CLI::warning( "[$type:$miss_id] " . ( is_wp_error( $retry ) ? $retry->get_error_message() : 'missing or empty summary' ) );
						continue;
					}
					[ $text, $n ] = Gemini::no_dashes( $got, self::keep_names( $chunk[ $miss_id ]['facts'], $type ) );
					$fixes       += $n;
					$this->store_summary( $type, $miss_id, $text, $chunk[ $miss_id ]['hash'], $n, $model );
					++$done;
					if ( 0 === $done % 25 || $done <= 3 ) {
						\WP_CLI::log( sprintf( '[%s %d/%d] %s: %s', $type, $done, $total_pending, $miss_id, $text ) );
					}
				}
			}
		}

		\WP_CLI::success( sprintf( 'type %s: done %d, skipped %d (unchanged), failed %d, dash fixes %d', $type, $done, $skipped, $failed, $fixes ) );
	}

	private function store_summary( string $type, string $key, string $summary, string $hash, int $fixes, string $model ): void {
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( in_array( $type, self::POST_TYPES, true ) ) {
			$pid = (int) $key;
			update_post_meta( $pid, self::META, $summary );
			update_post_meta( $pid, self::META_HASH, $hash );
			update_post_meta( $pid, self::META_AT, $now );
			update_post_meta( $pid, self::META_FIXES, $fixes );
			update_post_meta( $pid, self::META_MODEL, $model );
			return;
		}
		global $wpdb;
		$table = self::table_name();
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (page_key, type, summary, facts_hash, dash_fixes, model, updated_at)
				 VALUES (%s, %s, %s, %s, %d, %s, %s)
				 ON DUPLICATE KEY UPDATE
					type = VALUES(type),
					summary = VALUES(summary),
					facts_hash = VALUES(facts_hash),
					dash_fixes = VALUES(dash_fixes),
					model = VALUES(model),
					updated_at = VALUES(updated_at)",
				$key,
				$type,
				$summary,
				$hash,
				$fixes,
				$model,
				$now
			)
		);
		self::$key_memo[ $key ] = $summary;
	}

	/**
	 * @return array<string,string> page_key => facts_hash
	 */
	private function load_table_hashes( string $type ): array {
		if ( ! self::has_table() ) {
			return [];
		}
		global $wpdb;
		$table = self::table_name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT page_key, facts_hash FROM {$table} WHERE type = %s", $type ),
			ARRAY_A
		);
		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $r ) {
			$out[ (string) $r['page_key'] ] = (string) $r['facts_hash'];
		}
		return $out;
	}

	/**
	 * Collect [ key => facts ] for one page type.
	 *
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_items( string $type, array $ids_filter, int $limit, int $min_approved ): array {
		return match ( $type ) {
			'mp'            => $this->collect_mp( $ids_filter, $limit ),
			'imm'           => $this->collect_imm( $ids_filter, $limit ),
			'entity'        => $this->collect_entity( $ids_filter, $limit ),
			'country'       => $this->collect_country( $ids_filter, $limit ),
			'lmia_riding'   => $this->collect_lmia_riding( $ids_filter, $limit ),
			'lmia_employer' => $this->collect_lmia_employer( $ids_filter, $limit, $min_approved ),
			'riding'        => $this->collect_riding( $ids_filter, $limit ),
			'bill'          => $this->collect_bill( $ids_filter, $limit ),
			default         => [],
		};
	}

	/**
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_mp( array $ids_filter, int $limit ): array {
		$statuses = class_exists( Ridings::class ) ? [ 'publish', Ridings::STATUS_FORMER ] : [ 'publish' ];
		$q        = [
			'post_type'      => 'member-parliament',
			'post_status'    => $statuses,
			'fields'         => 'ids',
			'posts_per_page' => $limit > 0 ? $limit : -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		];
		if ( $ids_filter ) {
			$pids = array_values( array_filter( array_map( 'intval', $ids_filter ) ) );
			if ( ! $pids ) {
				return [];
			}
			$q['post__in'] = $pids;
		}
		$out = [];
		foreach ( get_posts( $q ) as $id ) {
			$facts = $this->mp_facts( (int) $id );
			if ( $facts ) {
				$out[ (string) (int) $id ] = $facts;
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_imm( array $ids_filter, int $limit ): array {
		if ( ! class_exists( Immigration_Pages::class ) || ! class_exists( Summary_Facts_Imm::class ) ) {
			\WP_CLI::warning( 'Immigration_Pages or Summary_Facts_Imm not available; skipping imm.' );
			return [];
		}
		$imm = Immigration_Pages::instance();
		$out = [];
		foreach ( Immigration_Pages::TEMPLATES as $imm_key => $tpl ) {
			$pids = get_posts( [
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'meta_key'       => '_wp_page_template', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $tpl,                // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			] );
			if ( ! $pids ) {
				continue;
			}
			$pid = (int) $pids[0];
			if ( $ids_filter && ! in_array( (string) $pid, $ids_filter, true ) && ! in_array( $imm_key, $ids_filter, true ) ) {
				continue;
			}
			$payload = $imm->payload( $imm_key );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			$facts = Summary_Facts_Imm::imm( $imm_key, $payload );
			if ( $facts ) {
				$out[ (string) $pid ] = $facts;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_entity( array $ids_filter, int $limit ): array {
		if ( ! class_exists( Entity_Reports::class ) ) {
			\WP_CLI::warning( 'Entity_Reports not available; skipping entity.' );
			return [];
		}
		$pids = get_posts( [
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'meta_key'       => '_wp_page_template',                         // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => 'page-templates/template-entity-report.php', // phpcs:ignore WordPress.DB.SlowDBQuery
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		] );
		$out = [];
		foreach ( $pids as $pid ) {
			$pid  = (int) $pid;
			$slug = sanitize_title( (string) get_post_meta( $pid, 'pt_entity_slug', true ) );
			if ( '' === $slug ) {
				$slug = sanitize_title( (string) get_post_field( 'post_name', $pid ) );
			}
			if ( $ids_filter && ! in_array( (string) $pid, $ids_filter, true ) && ! in_array( $slug, $ids_filter, true ) ) {
				continue;
			}
			$snap = Entity_Reports::cached_snapshot( $slug );
			if ( ! is_array( $snap ) ) {
				continue;
			}
			$facts = self::entity_facts( $snap );
			if ( $facts ) {
				$out[ (string) $pid ] = $facts;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_country( array $ids_filter, int $limit ): array {
		if ( ! class_exists( Country_Reports::class ) || ! class_exists( Summary_Facts_Imm::class ) ) {
			\WP_CLI::warning( 'Country_Reports or Summary_Facts_Imm not available; skipping country.' );
			return [];
		}
		$cr    = Country_Reports::instance();
		$index = $cr->index();
		$keys  = [];

		if ( $ids_filter ) {
			foreach ( $ids_filter as $raw ) {
				if ( 'country_index' === $raw || 'foreign_aid' === $raw || str_starts_with( $raw, 'country:' ) ) {
					$keys[] = $raw;
				} else {
					$slug = sanitize_title( $raw );
					if ( '' !== $slug ) {
						$keys[] = 'country:' . $slug;
					}
				}
			}
		} else {
			$keys[] = 'country_index';
			$keys[] = 'foreign_aid';
			foreach ( self::extract_country_slugs( $index ) as $slug ) {
				$keys[] = 'country:' . $slug;
			}
		}

		$keys = array_values( array_unique( $keys ) );
		$out  = [];
		foreach ( $keys as $key ) {
			$facts = [];
			if ( 'country_index' === $key ) {
				if ( is_array( $index ) ) {
					$facts = Summary_Facts_Imm::country_index( $index );
				}
			} elseif ( 'foreign_aid' === $key ) {
				$aid = $cr->aid();
				if ( is_array( $aid ) ) {
					$facts = Summary_Facts_Imm::foreign_aid( $aid );
				}
			} elseif ( str_starts_with( $key, 'country:' ) ) {
				$slug    = substr( $key, 8 );
				$payload = $cr->country( $slug );
				if ( is_array( $payload ) ) {
					$facts = Summary_Facts_Imm::country( $payload );
				}
			}
			if ( $facts ) {
				$out[ $key ] = $facts;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Extract country slugs from a Country_Reports::index() payload.
	 *
	 * @param mixed $index
	 * @return list<string>
	 */
	private static function extract_country_slugs( mixed $index ): array {
		if ( ! is_array( $index ) ) {
			return [];
		}
		$list  = is_array( $index['countries'] ?? null ) ? $index['countries'] : ( is_array( $index['items'] ?? null ) ? $index['items'] : [] );
		$slugs = [];
		foreach ( $list as $k => $row ) {
			if ( is_array( $row ) && ! empty( $row['slug'] ) ) {
				$slug = sanitize_title( (string) $row['slug'] );
				if ( '' !== $slug ) {
					$slugs[] = $slug;
				}
			} elseif ( is_string( $k ) && preg_match( '/^[a-z0-9-]+$/', $k ) ) {
				$slugs[] = $k;
			}
		}
		return array_values( array_unique( $slugs ) );
	}

	/**
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_lmia_riding( array $ids_filter, int $limit ): array {
		if ( ! class_exists( Lmia_Pages::class ) ) {
			\WP_CLI::warning( 'Lmia_Pages not available; skipping lmia_riding.' );
			return [];
		}
		$lp = Lmia_Pages::instance();
		if ( $ids_filter ) {
			$feds = [];
			foreach ( $ids_filter as $raw ) {
				$fed = str_starts_with( $raw, 'lmia_riding:' ) ? substr( $raw, 12 ) : $raw;
				if ( preg_match( '/^\d{5}$/', $fed ) ) {
					$feds[] = $fed;
				}
			}
		} else {
			$feds = array_map( 'strval', array_keys( $lp->riding_names() ) );
			sort( $feds );
		}

		$out = [];
		foreach ( $feds as $fed ) {
			$payload = $lp->riding( $fed );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			$facts = self::lmia_riding_facts( $payload );
			if ( $facts ) {
				$out[ 'lmia_riding:' . $fed ] = $facts;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_lmia_employer( array $ids_filter, int $limit, int $min_approved ): array {
		if ( ! class_exists( Lmia_Pages::class ) ) {
			\WP_CLI::warning( 'Lmia_Pages not available; skipping lmia_employer.' );
			return [];
		}
		$lp  = Lmia_Pages::instance();
		$ids = [];

		if ( $ids_filter ) {
			foreach ( $ids_filter as $raw ) {
				$id = (int) ( str_starts_with( $raw, 'lmia_employer:' ) ? substr( $raw, 14 ) : $raw );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
			if ( $limit > 0 ) {
				$ids = array_slice( $ids, 0, $limit );
			}
		} else {
			try {
				$db  = publictech_db( Riding_Cache_Warmer::source_alias() );
				$sql = 'SELECT employer_id FROM lmia_employer_report WHERE is_person = 0 AND approved_positions >= ? ORDER BY approved_positions DESC, employer_id';
				if ( $limit > 0 ) {
					$sql .= ' LIMIT ' . $limit;
				}
				foreach ( $db->select( $sql, [ $min_approved ] ) as $row ) {
					$eid = (int) ( $row['employer_id'] ?? 0 );
					if ( $eid > 0 ) {
						$ids[] = $eid;
					}
				}
			} catch ( \Throwable $e ) {
				\WP_CLI::warning( 'Could not list lmia_employer ids: ' . $e->getMessage() );
				return [];
			}
		}

		$out = [];
		foreach ( $ids as $eid ) {
			$payload = $lp->employer( $eid );
			if ( ! is_array( $payload ) || ! empty( $payload['person'] ) || ! empty( $payload['is_person'] ) ) {
				continue;
			}
			$facts = self::lmia_employer_facts( $payload );
			if ( $facts ) {
				$out[ 'lmia_employer:' . $eid ] = $facts;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_riding( array $ids_filter, int $limit ): array {
		if ( ! class_exists( Ridings::class ) ) {
			\WP_CLI::warning( 'Ridings not available; skipping riding.' );
			return [];
		}
		$ridings = Ridings::instance();

		if ( $ids_filter ) {
			$codes = [];
			foreach ( $ids_filter as $raw ) {
				$code = str_starts_with( $raw, 'riding:' ) ? substr( $raw, 7 ) : $raw;
				if ( Ridings::is_valid_code( $code ) ) {
					$codes[] = $code;
				}
			}
		} else {
			global $wpdb;
			$t_ridings = $wpdb->prefix . 'pt_ridings';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_ridings ) ) !== $t_ridings ) {
				\WP_CLI::warning( 'Ridings table is not installed yet; skipping riding.' );
				return [];
			}
			$codes = array_map(
				'strval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT code FROM {$t_ridings} WHERE rep_order = %d ORDER BY code ASC",
						Ridings::CURRENT_ORDER
					)
				)
			);
		}

		$out = [];
		foreach ( $codes as $code ) {
			$r = $ridings->get( $code, Ridings::CURRENT_ORDER );
			if ( ! is_array( $r ) ) {
				continue;
			}
			$vacant = ( 0 === $ridings->current_holder( $code ) );
			$extra  = [
				'vacant'            => $vacant,
				'last_member'       => null,
				'last_member_until' => null,
			];
			if ( $vacant ) {
				$lt = $ridings->last_term( $code );
				if ( is_array( $lt ) ) {
					$extra['last_member']       = '' !== trim( (string) ( $lt['mp_name'] ?? '' ) ) ? (string) $lt['mp_name'] : null;
					$extra['last_member_until'] = '' !== trim( (string) ( $lt['end_date'] ?? '' ) ) ? (string) $lt['end_date'] : null;
				}
			}
			$facts = self::riding_facts( $r, $extra );
			if ( $facts ) {
				$out[ 'riding:' . $code ] = $facts;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Collect bill facts for CLI summary generation.
	 *
	 * @param list<string> $ids_filter
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_bill( array $ids_filter, int $limit ): array {
		if ( ! class_exists( Bill_Pages::class ) || ! class_exists( Bills_DB::class ) || ! Bills_DB::is_configured() ) {
			\WP_CLI::warning( 'Bill_Pages or Bills_DB not available; skipping bill.' );
			return [];
		}

		$slugs = [];
		try {
			$db = publictech_db( Bills_DB::ALIAS );
			if ( $ids_filter ) {
				$ids = [];
				foreach ( $ids_filter as $raw ) {
					$id = (int) ( str_starts_with( $raw, 'bill:' ) ? substr( $raw, 5 ) : $raw );
					if ( $id > 0 ) {
						$ids[] = $id;
					}
				}
				$ids = array_values( array_unique( $ids ) );
				if ( ! $ids ) {
					return [];
				}
				if ( $limit > 0 ) {
					$ids = array_slice( $ids, 0, $limit );
				}
				$in   = implode( ',', array_fill( 0, count( $ids ), '?' ) );
				$rows = $db->select( "SELECT id, slug FROM bills WHERE id IN ({$in}) ORDER BY introduced DESC, id DESC", $ids );
			} else {
				$sql = 'SELECT id, slug FROM bills ORDER BY introduced DESC, id DESC';
				if ( $limit > 0 ) {
					$sql .= ' LIMIT ' . $limit;
				}
				$rows = $db->select( $sql );
			}
			foreach ( $rows as $row ) {
				$id   = (int) ( $row['id'] ?? 0 );
				$slug = trim( (string) ( $row['slug'] ?? '' ) );
				if ( $id > 0 && '' !== $slug ) {
					$slugs[ $id ] = $slug;
				}
			}
		} catch ( \Throwable $e ) {
			\WP_CLI::warning( 'Could not list bills: ' . $e->getMessage() );
			return [];
		}

		$bp  = Bill_Pages::instance();
		$out = [];
		foreach ( $slugs as $id => $slug ) {
			$bill = $bp->bill( $slug );
			if ( ! is_array( $bill ) ) {
				continue;
			}
			$facts = self::bill_facts( $bill );
			if ( $facts ) {
				$out[ 'bill:' . $id ] = $facts;
				if ( $limit > 0 && count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Base get_posts() args for post-backed summary types.
	 *
	 * @return array<string,mixed>|null
	 */
	private function post_query_for_type( string $type ): ?array {
		if ( 'mp' === $type ) {
			$statuses = class_exists( Ridings::class ) ? [ 'publish', Ridings::STATUS_FORMER ] : [ 'publish' ];
			return [
				'post_type'     => 'member-parliament',
				'post_status'   => $statuses,
				'fields'        => 'ids',
				'no_found_rows' => true,
			];
		}
		if ( 'imm' === $type ) {
			if ( ! class_exists( Immigration_Pages::class ) ) {
				return null;
			}
			return [
				'post_type'     => 'page',
				'post_status'   => 'publish',
				'fields'        => 'ids',
				'no_found_rows' => true,
				'meta_query'    => [
					[
						'key'     => '_wp_page_template',
						'value'   => array_values( Immigration_Pages::TEMPLATES ),
						'compare' => 'IN',
					],
				],
			];
		}
		if ( 'entity' === $type ) {
			return [
				'post_type'     => 'page',
				'post_status'   => 'publish',
				'fields'        => 'ids',
				'no_found_rows' => true,
				'meta_query'    => [
					[
						'key'   => '_wp_page_template',
						'value' => 'page-templates/template-entity-report.php',
					],
				],
			];
		}
		return null;
	}

	private function cheap_total_for_table_type( string $type ): ?int {
		if ( 'country' === $type && class_exists( Country_Reports::class ) ) {
			$idx = Country_Reports::instance()->index();
			return is_array( $idx ) ? 2 + count( self::extract_country_slugs( $idx ) ) : null;
		}
		if ( 'lmia_riding' === $type && class_exists( Lmia_Pages::class ) ) {
			return count( Lmia_Pages::instance()->riding_names() );
		}
		if ( 'riding' === $type && class_exists( Ridings::class ) ) {
			global $wpdb;
			$t = $wpdb->prefix . 'pt_ridings';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE rep_order = %d", Ridings::CURRENT_ORDER ) );
			}
			return null;
		}
		if ( 'lmia_employer' === $type && class_exists( Riding_Cache_Warmer::class ) ) {
			try {
				$rows = publictech_db( Riding_Cache_Warmer::source_alias() )->select( 'SELECT COUNT(*) AS n FROM lmia_employer_report WHERE is_person = 0' );
				return isset( $rows[0]['n'] ) ? (int) $rows[0]['n'] : null;
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		if ( 'bill' === $type && class_exists( Bills_DB::class ) && Bills_DB::is_configured() ) {
			try {
				$rows = publictech_db( Bills_DB::ALIAS )->select( 'SELECT COUNT(*) AS n FROM bills' );
				return isset( $rows[0]['n'] ) ? (int) $rows[0]['n'] : null;
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		return null;
	}
}
