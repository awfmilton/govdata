<?php
/**
 * Foreign worker approvals (LMIA) pages:
 *
 *   /foreign-workers/                              map of approvals by riding and employer, search, notes
 *   /foreign-workers/riding/{number}-{slug}/       one 2023 federal riding
 *   /foreign-workers/employer/{id}-{slug}/         one employer
 *
 * No WordPress posts: rewrite rules route the three URL shapes to theme templates (lmia-map.php, lmia-riding.php,
 * lmia-employer.php), and every figure comes from payloads built on govdata-serving by database/lmia (run.py
 * aggregate) into grantconts.lmia_report and lmia_employer_report. Read-only connection, 12-hour transients, misses
 * cached for 15 minutes. All pages are free (no access gate).
 *
 * Map tiles (PMTiles, built by database/lmia/tiles) live in /tiles/ on the web host; tiles/current.json names the
 * current files.
 *
 * Data: ESDC Positive and Negative LMIA Employers Lists (Open Government Licence - Canada).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Lmia_Pages {

	public const QV          = 'pt_lmia';
	public const QV_RIDING   = 'pt_lmia_riding';
	public const QV_EMPLOYER = 'pt_lmia_employer';
	public const BASE        = 'foreign-workers';
	public const MAIL        = 'alex@tbay.tk';

	/** Bump when the rewrite rules change; the rules are flushed once per value. */
	private const REWRITE_VERSION = '2';

	/** Payloads change when ESDC publishes (quarterly); a page reads at most a 12-hour-old copy. */
	private const TTL = 12 * HOUR_IN_SECONDS;

	/** Employers per sitemap page (WordPress core sitemaps). */
	private const SITEMAP_PAGE = 2000;

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	/** @var array<string,mixed> per-request memo */
	private array $memo = [];

	private function __construct() {
		add_action( 'init', [ $this, 'register_rewrites' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( 'template_redirect', [ $this, 'resolve' ], 5 );
		add_filter( 'template_include', [ $this, 'template' ] );
		add_filter( 'document_title_parts', [ $this, 'title' ] );
		add_filter( 'publictech_force_assets', [ $this, 'force_assets' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_filter( 'wp_robots', [ $this, 'robots' ] );
		add_action( 'wp_head', [ $this, 'head' ], 2 );
		add_filter( 'redirect_canonical', [ $this, 'no_canonical_guess' ] );
		add_action( 'rest_api_init', [ $this, 'rest' ] );
		add_filter( 'rest_pre_serve_request', [ $this, 'gzip_rest' ], 30, 4 );
		add_action( 'init', [ $this, 'sitemaps' ], 20 );
		add_filter( 'publictech_nc_page_key', [ $this, 'nc_page_key' ] );
	}

	/**
	 * Pages showing IRCC's list of non-compliant employers (canada.ca terms: non-commercial use only):
	 * /foreign-workers/non-compliant/ and every employer page with a non-compliance panel. Registering them makes
	 * Access_Tiers::nc_notice() render the notice and keeps ads off (the ad plugin checks nc_page_key()).
	 * Access_Tiers::NC_PAGES has no LMIA entry yet: until 'lmia_nc' => [ 'ircc_web' ] is added there, the existing
	 * 'imm_ee' entry is used, which has exactly the same source (IRCC web pages on Canada.ca).
	 */
	public static function nc_key(): string {
		return isset( Access_Tiers::NC_PAGES['lmia_nc'] ) ? 'lmia_nc' : 'imm_ee';
	}

	public function nc_page_key( $key ) {
		if ( '' !== (string) $key ) {
			return $key;
		}
		if ( self::is_noncompliant() ) {
			return self::nc_key();
		}
		$id = self::employer_id();
		if ( $id > 0 && $this->employer( $id ) && $this->nc_for( $id ) ) {
			return self::nc_key();
		}
		return $key;
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = self::QV;
		$vars[] = self::QV_RIDING;
		$vars[] = self::QV_EMPLOYER;
		return $vars;
	}

	public function register_rewrites(): void {
		add_rewrite_rule( '^' . self::BASE . '/?$', 'index.php?' . self::QV . '=map', 'top' );
		add_rewrite_rule( '^' . self::BASE . '/non-compliant/?$', 'index.php?' . self::QV . '=noncompliant', 'top' );
		add_rewrite_rule( '^' . self::BASE . '/riding/(\d{5})(?:-[a-z0-9-]*)?/?$', 'index.php?' . self::QV_RIDING . '=$matches[1]', 'top' );
		add_rewrite_rule( '^' . self::BASE . '/employer/(\d{1,9})(?:-[a-z0-9-]*)?/?$', 'index.php?' . self::QV_EMPLOYER . '=$matches[1]', 'top' );
		if ( get_option( 'pt_lmia_rewrite_v' ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'pt_lmia_rewrite_v', self::REWRITE_VERSION, false );
		}
	}

	/* ---------- request ---------- */

	public static function is_map(): bool {
		return 'map' === (string) get_query_var( self::QV );
	}

	public static function is_noncompliant(): bool {
		return 'noncompliant' === (string) get_query_var( self::QV );
	}

	public static function riding_number(): string {
		$v = (string) get_query_var( self::QV_RIDING );
		return preg_match( '/^\d{5}$/', $v ) ? $v : '';
	}

	public static function employer_id(): int {
		return (int) get_query_var( self::QV_EMPLOYER );
	}

	public static function is_lmia_page(): bool {
		return self::is_map() || self::is_noncompliant() || '' !== self::riding_number() || self::employer_id() > 0;
	}

	/** Unknown riding or employer: a real 404. Known one at a non-canonical slug: 301 to the canonical URL. */
	public function resolve(): void {
		$canon = null;
		if ( '' !== self::riding_number() ) {
			$r = $this->riding( self::riding_number() );
			if ( ! $r ) {
				$this->not_found();
				return;
			}
			$canon = self::riding_url( (string) $r['fed'], (string) $r['slug'] );
		} elseif ( self::employer_id() > 0 ) {
			$e = $this->employer( self::employer_id() );
			if ( ! $e ) {
				$this->not_found();
				return;
			}
			$canon = self::employer_url( (int) $e['id'], (string) $e['slug'] );
		}
		if ( $canon ) {
			$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( rawurldecode( $path ) !== (string) wp_parse_url( $canon, PHP_URL_PATH ) ) {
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

	/** WordPress would otherwise "guess" a post for an unknown slug and redirect there. */
	public function no_canonical_guess( $url ) {
		return self::is_lmia_page() ? false : $url;
	}

	public function template( string $template ): string {
		if ( self::is_map() ) {
			return locate_template( 'lmia-map.php' ) ?: $template;
		}
		if ( self::is_noncompliant() ) {
			return locate_template( 'lmia-noncompliant.php' ) ?: $template;
		}
		if ( '' !== self::riding_number() && $this->riding( self::riding_number() ) ) {
			return locate_template( 'lmia-riding.php' ) ?: $template;
		}
		if ( self::employer_id() > 0 && $this->employer( self::employer_id() ) ) {
			return locate_template( 'lmia-employer.php' ) ?: $template;
		}
		return $template;
	}

	public function title( array $parts ): array {
		if ( self::is_map() ) {
			$parts['title'] = __( 'Foreign worker approvals (LMIA) by riding and employer', 'publictech-core' );
		} elseif ( self::is_noncompliant() ) {
			$parts['title'] = __( 'Employers found non-compliant (foreign worker programs)', 'publictech-core' );
		} elseif ( '' !== self::riding_number() && ( $r = $this->riding( self::riding_number() ) ) ) {
			/* translators: %s: riding name */
			$parts['title'] = sprintf( __( '%s: foreign worker approvals (LMIA)', 'publictech-core' ), (string) $r['name'] );
		} elseif ( self::employer_id() > 0 && ( $e = $this->employer( self::employer_id() ) ) ) {
			/* translators: %s: employer name */
			$parts['title'] = sprintf( __( '%s: foreign worker approvals (LMIA)', 'publictech-core' ), (string) $e['name'] );
		}
		return $parts;
	}

	public function force_assets( bool $force ): bool {
		return $force || self::is_lmia_page();
	}

	public function body_class( array $classes ): array {
		if ( self::is_lmia_page() ) {
			$classes[] = 'pt-country-page';
			$classes[] = 'pt-imm-page';
			$classes[] = 'pt-lmia-page';
		}
		return $classes;
	}

	/** Sole proprietors' pages stay out of search engines (they are people). */
	public function robots( array $robots ): array {
		if ( self::employer_id() > 0 && ( $e = $this->employer( self::employer_id() ) ) && ! empty( $e['fsa_only'] ) ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'], $robots['max-image-preview'] );
		}
		return $robots;
	}

	public function head(): void {
		if ( ! self::is_lmia_page() ) {
			return;
		}
		$url  = '';
		$desc = '';
		if ( self::is_noncompliant() ) {
			$url  = self::noncompliant_url();
			$desc = __( 'Every employer on the Government of Canada\'s public list of employers found non-compliant with the temporary foreign worker programs: decision date, reasons, penalty and status, as published, with a link to each employer\'s LMIA record when the name and address match.', 'publictech-core' );
		} elseif ( self::is_map() ) {
			$url  = self::map_url();
			$desc = __( 'Map of the employers that ESDC approved or refused to hire temporary foreign workers (Labour Market Impact Assessments), by federal riding and employer, 2014 to the latest quarter.', 'publictech-core' );
		} elseif ( '' !== self::riding_number() && ( $r = $this->riding( self::riding_number() ) ) ) {
			$url  = self::riding_url( (string) $r['fed'], (string) $r['slug'] );
			$desc = ( class_exists( Public_Summary::class ) && method_exists( Public_Summary::class, 'for_key' ) )
				? Public_Summary::for_key( 'lmia_riding:' . (string) $r['fed'] )
				: '';
			if ( '' === $desc ) {
				$desc = sprintf(
					/* translators: 1: riding, 2: positions, 3: refused positions */
					__( '%1$s: %2$s foreign worker positions approved and %3$s refused in Labour Market Impact Assessments since 2014, by year, stream, employer and occupation.', 'publictech-core' ),
					(string) $r['name'], number_format_i18n( (int) $r['approved'] ), number_format_i18n( (int) $r['refused'] )
				);
			}
		} elseif ( self::employer_id() > 0 && ( $e = $this->employer( self::employer_id() ) ) ) {
			$url  = self::employer_url( (int) $e['id'], (string) $e['slug'] );
			$desc = ( class_exists( Public_Summary::class ) && method_exists( Public_Summary::class, 'for_key' ) )
				? Public_Summary::for_key( 'lmia_employer:' . (int) $e['id'] )
				: '';
			if ( '' === $desc ) {
				$desc = sprintf(
					/* translators: 1: employer, 2: positions, 3: refused positions */
					__( '%1$s in ESDC\'s Labour Market Impact Assessment lists: %2$s positions approved and %3$s refused, by year, stream, occupation and location.', 'publictech-core' ),
					(string) $e['name'], number_format_i18n( (int) $e['approved'] ), number_format_i18n( (int) $e['refused'] )
				);
			}
		}
		if ( $desc ) {
			echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
		}
		if ( $url ) {
			echo '<link rel="canonical" href="' . esc_url( $url ) . '">' . "\n";
		}
	}

	/* ---------- data ---------- */

	public function summary(): ?array {
		return $this->report( 'summary' );
	}

	/** Riding snapshot payload, or null. */
	public function riding( string $fed ): ?array {
		return preg_match( '/^\d{5}$/', $fed ) ? $this->report( 'riding:' . $fed ) : null;
	}

	/** Shading data for the map: fed => {name, prov, pop, slug, v: [[year, stream, approved, refused, employers a, employers r]]}. */
	public function ridings(): ?array {
		$p = $this->report( 'ridings' );
		return $p['ridings'] ?? null;
	}

	/** fed number => [name, slug] for the 343 ridings. */
	public function riding_names(): array {
		if ( isset( $this->memo['names'] ) ) {
			return $this->memo['names'];
		}
		$rows = $this->cached( 'pt_lmia_names', static function ( $db ) {
			$out = [];
			foreach ( $db->select( 'SELECT fed_num, name_en, slug FROM lmia_ridings' ) as $r ) {
				$out[ (string) $r['fed_num'] ] = [ (string) $r['name_en'], (string) $r['slug'] ];
			}
			return $out ?: null;
		} );
		return $this->memo['names'] = $rows ?? [];
	}

	/** Employer payload (with 'slug'), or null. */
	public function employer( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$key = 'emp:' . $id;
		if ( array_key_exists( $key, $this->memo ) ) {
			return $this->memo[ $key ];
		}
		$data = $this->cached( 'pt_lmia_e_' . $id, static function ( $db ) use ( $id ) {
			$rows = $db->select( 'SELECT `slug`, `payload` FROM `lmia_employer_report` WHERE `employer_id` = ?', [ $id ] );
			if ( empty( $rows[0]['payload'] ) ) {
				return null;
			}
			$p = json_decode( (string) $rows[0]['payload'], true );
			if ( ! is_array( $p ) ) {
				return null;
			}
			$p['slug'] = (string) $rows[0]['slug'];
			return $p;
		} );
		return $this->memo[ $key ] = $data;
	}

	/** One lmia_report payload, decoded; null when absent or the database is unreachable. */
	private function report( string $key ): ?array {
		if ( array_key_exists( $key, $this->memo ) ) {
			return $this->memo[ $key ];
		}
		$data = $this->cached( 'pt_lmia_' . md5( $key ), static function ( $db ) use ( $key ) {
			$rows = $db->select( 'SELECT `payload` FROM `lmia_report` WHERE `report_key` = ?', [ $key ] );
			if ( empty( $rows[0]['payload'] ) ) {
				return null;
			}
			$p = json_decode( (string) $rows[0]['payload'], true );
			return is_array( $p ) ? $p : null;
		} );
		return $this->memo[ $key ] = $data;
	}

	/**
	 * "Also appears in": the same name in federal grants or the Registry of Lobbyists (database/lmia links.py).
	 * Name matches only; each item says how it was matched. Sole proprietors are never matched.
	 *
	 * @return list<array{text:string,how:string,url:string}>
	 */
	public function also_appears( int $id, string $name ): array {
		$rows = $this->cached( 'pt_lmia_l_' . $id, static function ( $db ) use ( $id ) {
			$r = $db->select( 'SELECT source, match_type, matched_name, records, first_year, last_year FROM lmia_employer_links WHERE employer_id = ?', [ $id ] );
			return $r ?: null;
		} ) ?? [];
		$out = [];
		foreach ( $rows as $r ) {
			$years = $r['first_year'] ? ( $r['first_year'] === $r['last_year'] ? (string) $r['first_year'] : $r['first_year'] . ' to ' . $r['last_year'] ) : '';
			$how   = 'exact' === $r['match_type']
				? __( 'exact name match', 'publictech-core' )
				: sprintf( __( 'normalised name match: "%s" is the same name once capitals, accents, punctuation and legal endings are removed', 'publictech-core' ), (string) $r['matched_name'] );
			if ( 'grants' === $r['source'] ) {
				$out[] = [
					'text' => sprintf( _n( 'An organisation with the same name appears in federal grants and contributions: %1$s record%3$s', 'An organisation with the same name appears in federal grants and contributions: %1$s records%3$s', (int) $r['records'], 'publictech-core' ), number_format_i18n( (int) $r['records'] ), '', $years ? ', ' . $years : '' ),
					'how'  => $how,
					'url'  => 'https://search.open.canada.ca/grants/?search_text=' . rawurlencode( '"' . (string) $r['matched_name'] . '"' ),
				];
			} else {
				$out[] = [
					'text' => sprintf( _n( 'An organisation with the same name appears in the Registry of Lobbyists: %1$s registration%3$s', 'An organisation with the same name appears in the Registry of Lobbyists: %1$s registrations%3$s', (int) $r['records'], 'publictech-core' ), number_format_i18n( (int) $r['records'] ), '', $years ? ', ' . $years : '' ),
					'how'  => $how,
					'url'  => 'https://lobbycanada.gc.ca/en/',
				];
			}
		}
		return $out;
	}

	/* ---------- non-compliant employers (IRCC public list, database/lmia noncompliant.py) ---------- */

	/** code => [reason as IRCC states it, provision]. */
	public function nc_reasons(): array {
		$rows = $this->cached( 'pt_lmia_ncr', static function ( $db ) {
			$out = [];
			foreach ( $db->select( 'SELECT code, reason, provision FROM lmia_noncompliant_reasons' ) as $r ) {
				$out[ (string) $r['code'] ] = [ (string) $r['reason'], (string) $r['provision'] ];
			}
			return $out ?: null;
		} );
		return $rows ?? [];
	}

	/** Rows still on the list (removed rows are kept in the table but not shown), newest decision first. */
	public function nc_all(): array {
		return $this->cached( 'pt_lmia_nca', static function ( $db ) {
			$r = $db->select(
				'SELECT n.operating_name, n.legal_name, n.address, n.city, n.province, n.reason_codes, n.decision_date, n.decision_text, n.penalty,
				        n.penalty_amount, n.ban_years, n.status, n.employer_id, n.match_method, n.first_seen, e.slug
				 FROM lmia_noncompliant n LEFT JOIN lmia_employer_report e ON e.employer_id = n.employer_id
				 WHERE n.removed_at IS NULL ORDER BY n.decision_date DESC, n.legal_name'
			);
			return $r ?: null;
		} ) ?? [];
	}

	public function nc_meta(): array {
		return $this->report( 'noncompliant_meta' ) ?? [];
	}

	/** Non-compliance rows matched to one employer (including rows no longer on the list, marked). */
	public function nc_for( int $id ): array {
		return $this->cached( 'pt_lmia_nc_' . $id, static function ( $db ) use ( $id ) {
			$r = $db->select(
				'SELECT operating_name, legal_name, address, reason_codes, decision_date, decision_text, penalty, status, match_method, removed_at
				 FROM lmia_noncompliant WHERE employer_id = ? ORDER BY decision_date DESC',
				[ $id ]
			);
			return $r ?: null;
		} ) ?? [];
	}

	/* ---------- records and registry (database/lmia registry.py) ---------- */

	/**
	 * ESDC's rows for one employer, newest first (at most 1,000). Sole proprietors and unchecked employers: postal area
	 * only, no street address.
	 */
	public function records( int $id, bool $fsa_only ): array {
		return $this->cached( 'pt_lmia_rec_' . $id, static function ( $db ) use ( $id, $fsa_only ) {
			$rows = $db->select(
				"SELECT r.outcome, r.year, r.quarter, r.span_quarters, r.province, r.stream, r.employer_raw, r.address_raw, r.city,
				        r.postal_code, r.fsa, r.foreign_address, r.noc_version, r.noc_code, r.noc_title, r.lmias, r.positions
				 FROM lmia_rows r JOIN lmia_files f ON f.id = r.file_id AND f.status = 'loaded'
				 WHERE r.employer_id = ? ORDER BY r.year DESC, r.quarter DESC, r.employer_raw, r.positions DESC LIMIT 1000",
				[ $id ]
			);
			if ( $fsa_only ) {
				foreach ( $rows as &$r ) {
					$r['address_raw'] = '';
					$r['postal_code'] = '';
				}
				unset( $r );
			}
			return $rows ?: null;
		} ) ?? [];
	}

	/** Distinct listed names with their legal and operating parts, and registry records for each part (not for sole proprietors). */
	public function names_registry( int $id, bool $person ): array {
		return $this->cached( 'pt_lmia_nr_' . $id, static function ( $db ) use ( $id, $person ) {
			$names = $db->select( 'SELECT listed_name, legal_part, operating_part, legal_key, operating_key, source_rows, provinces, first_year, last_year
				FROM lmia_names WHERE employer_id = ? ORDER BY source_rows DESC LIMIT 100', [ $id ] );
			$keys = [];
			foreach ( $names as $n ) {
				foreach ( [ 'legal_key', 'operating_key' ] as $k ) {
					if ( '' !== (string) $n[ $k ] ) {
						$keys[ (string) $n[ $k ] ] = true;
					}
				}
			}
			$reg = [];
			if ( ! $person && $keys ) {
				$in   = implode( ',', array_fill( 0, count( $keys ), '?' ) );
				$rows = $db->select( "SELECT name_key, source, record_id, name, status, status_detail, registered_date, office_city, office_province,
					business_number, entity_type, match_type, url, fetched_at FROM lmia_registry WHERE name_key IN ($in) ORDER BY source, name LIMIT 300", array_keys( $keys ) );
				foreach ( $rows as $r ) {
					$reg[ (string) $r['name_key'] ][] = $r;
				}
			}
			$gk = $db->select( 'SELECT name_key FROM lmia_employers WHERE employer_id = ?', [ $id ] );
			return [ 'names' => $names, 'registry' => $reg, 'checked' => ! $person, 'group_key' => (string) ( $gk[0]['name_key'] ?? '' ) ];
		} ) ?? [ 'names' => [], 'registry' => [], 'checked' => false ];
	}

	/** Transient-cached read; misses are cached too (as []), briefly, so bad ids cannot hammer the database. */
	private function cached( string $cache_key, callable $load ): ?array {
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached ?: null;
		}
		$data = null;
		try {
			$data = $load( publictech_db( Riding_Cache_Warmer::source_alias() ) );
			set_transient( $cache_key, $data ?? [], $data ? self::TTL : 15 * MINUTE_IN_SECONDS );
		} catch ( \Throwable $e ) {
			error_log( '[publictech] lmia ' . $cache_key . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		return $data;
	}

	/** Tile file URLs from /tiles/current.json: ['employers' => url, 'ridings' => url, 'basemap' => url, 'built_at' => ...]. */
	public static function tiles(): array {
		$file = ABSPATH . 'tiles/current.json';
		if ( ! is_readable( $file ) ) {
			return [];
		}
		$j = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $j ) ) {
			return [];
		}
		$out = [];
		foreach ( [ 'employers', 'ridings', 'basemap' ] as $k ) {
			if ( ! empty( $j[ $k ] ) && preg_match( '/^[a-z0-9._-]+\.pmtiles$/i', (string) $j[ $k ] ) ) {
				$out[ $k ] = home_url( '/tiles/' . $j[ $k ] );
			}
		}
		// Base map fonts and icons: a pinned copy of protomaps/basemaps-assets (OFL fonts, MIT icons), see its NOTICE.txt.
		if ( is_dir( ABSPATH . 'tiles/basemap-assets/fonts' ) ) {
			$out['assets'] = home_url( '/tiles/basemap-assets/' );
		}
		$out['built_at']       = (string) ( $j['built_at'] ?? '' );
		$out['basemap_source'] = (string) ( $j['basemap_source'] ?? '' );
		return $out;
	}

	/* ---------- REST ---------- */

	public function rest(): void {
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/lmia/search', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'rest_search' ],
			'args'                => [ 'q' => [ 'type' => 'string', 'required' => true ] ],
		] );
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/lmia/ridings', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => function () {
				$r = new \WP_REST_Response( [ 'ridings' => $this->ridings() ?? new \stdClass() ] );
				$r->header( 'Cache-Control', 'public, max-age=21600' );
				return $r;
			},
		] );
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/lmia/riding/(?P<fed>\d{5})', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => function ( \WP_REST_Request $req ) {
				$p = $this->riding( (string) $req['fed'] );
				if ( ! $p ) {
					return new \WP_Error( 'not_found', 'Unknown riding', [ 'status' => 404 ] );
				}
				$p['url'] = self::riding_url( (string) $p['fed'], (string) $p['slug'] );
				foreach ( [ 'top_employers' ] as $k ) {
					$p[ $k ] = array_slice( (array) ( $p[ $k ] ?? [] ), 0, 10 );
				}
				$r = new \WP_REST_Response( $p );
				$r->header( 'Cache-Control', 'public, max-age=21600' );
				return $r;
			},
		] );
	}

	/** The web host does not compress JSON: compress this class's REST answers (the riding table is ~230 KB). */
	public function gzip_rest( $served, $result, $request, $server ) {
		if ( $served || ! $request instanceof \WP_REST_Request || ! str_starts_with( $request->get_route(), '/' . PUBLICTECH_CORE_REST_NS . '/lmia/' )
			|| ! function_exists( 'gzencode' ) || headers_sent() || false === stripos( (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' ), 'gzip' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return $served;
		}
		$json = wp_json_encode( $server->response_to_data( $result, false ) );
		if ( ! is_string( $json ) || strlen( $json ) < 2048 ) {
			return $served;
		}
		header( 'Content-Encoding: gzip' );
		header( 'Vary: Accept-Encoding' );
		echo gzencode( $json, 6 ); // phpcs:ignore WordPress.Security.EscapeOutput
		return true;
	}

	/** Employer name search: up to 20 matches by approved positions. Cached per query for an hour. */
	public function rest_search( \WP_REST_Request $req ) {
		$q = trim( preg_replace( '/\s+/', ' ', (string) $req['q'] ) );
		$q = mb_substr( $q, 0, 80 );
		if ( mb_strlen( $q ) < 2 ) {
			return new \WP_REST_Response( [ 'results' => [] ] );
		}
		$ck  = 'pt_lmia_s_' . md5( mb_strtolower( $q ) );
		$hit = get_transient( $ck );
		if ( ! is_array( $hit ) ) {
			$hit = [];
			try {
				$db = publictech_db( Riding_Cache_Warmer::source_alias() );
				// Boolean full-text: every word must appear (prefix match on each); words under 3 letters are skipped by
				// InnoDB, so a name prefix (LIKE on the normalised key) is tried as well.
				$words = array_filter( preg_split( '/[^\p{L}\p{N}]+/u', $q ) ?: [], static fn( $w ) => mb_strlen( $w ) >= 3 );
				$rows  = [];
				if ( $words ) {
					$ft   = implode( ' ', array_map( static fn( $w ) => '+' . $w . '*', $words ) );
					$rows = $db->select(
						'SELECT e.employer_id, e.name_display, e.operating_names, e.provinces, e.approved_positions, e.refused_positions, e.person_name, r.slug
						 FROM lmia_employers e JOIN lmia_employer_report r ON r.employer_id = e.employer_id
						 WHERE MATCH(e.name_display, e.operating_names) AGAINST (? IN BOOLEAN MODE)
						 ORDER BY e.approved_positions DESC LIMIT 20',
						[ $ft ]
					);
				}
				if ( count( $rows ) < 20 ) {
					$key  = strtolower( remove_accents( $q ) );
					$key  = trim( preg_replace( '/[^a-z0-9]+/', ' ', $key ) );
					$more = '' === $key ? [] : $db->select(
						'SELECT e.employer_id, e.name_display, e.operating_names, e.provinces, e.approved_positions, e.refused_positions, e.person_name, r.slug
						 FROM lmia_employers e JOIN lmia_employer_report r ON r.employer_id = e.employer_id
						 WHERE e.name_key LIKE ? ORDER BY e.approved_positions DESC LIMIT 20',
						[ $key . '%' ]
					);
					$seen = array_column( $rows, 'employer_id' );
					foreach ( $more as $m ) {
						if ( count( $rows ) < 20 && ! in_array( $m['employer_id'], $seen, true ) ) {
							$rows[] = $m;
						}
					}
				}
				foreach ( $rows as $r ) {
					$hit[] = [
						'id'       => (int) $r['employer_id'],
						'name'     => (string) $r['name_display'],
						'also'     => (string) ( $r['operating_names'] ?? '' ),
						'prov'     => (string) $r['provinces'],
						'approved' => (int) $r['approved_positions'],
						'refused'  => (int) $r['refused_positions'],
						'url'      => self::employer_url( (int) $r['employer_id'], (string) $r['slug'] ),
					];
				}
				set_transient( $ck, $hit, HOUR_IN_SECONDS );
			} catch ( \Throwable $e ) {
				error_log( '[publictech] lmia search: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				return new \WP_Error( 'unavailable', 'Search is unavailable', [ 'status' => 503 ] );
			}
		}
		$r = new \WP_REST_Response( [ 'results' => $hit ] );
		$r->header( 'Cache-Control', 'public, max-age=3600' );
		return $r;
	}

	/* ---------- sitemaps (WordPress core /wp-sitemap.xml) ---------- */

	public function sitemaps(): void {
		if ( ! function_exists( 'wp_register_sitemap_provider' ) || ! class_exists( '\WP_Sitemaps_Provider' ) ) {
			return;
		}
		wp_register_sitemap_provider( 'lmia', new Lmia_Sitemap( $this ) );
	}

	/** @return array<int,array{loc:string}> one sitemap page: page 1 holds the map and ridings, then employers. */
	public function sitemap_urls( int $page ): array {
		$out = [];
		try {
			$db = publictech_db( Riding_Cache_Warmer::source_alias() );
			if ( 1 === $page ) {
				$out[] = [ 'loc' => self::map_url() ];
				$out[] = [ 'loc' => self::noncompliant_url() ];
				foreach ( $db->select( 'SELECT fed_num, slug FROM lmia_ridings ORDER BY fed_num' ) as $r ) {
					$out[] = [ 'loc' => self::riding_url( (string) $r['fed_num'], (string) $r['slug'] ) ];
				}
				return $out;
			}
			$rows = $db->select(
				'SELECT employer_id, slug FROM lmia_employer_report WHERE is_person = 0 AND employer_id IN (SELECT employer_id FROM lmia_employers WHERE person_name = 0) ORDER BY employer_id LIMIT ' . self::SITEMAP_PAGE . ' OFFSET ' . ( ( $page - 2 ) * self::SITEMAP_PAGE )
			);
			foreach ( $rows as $r ) {
				$out[] = [ 'loc' => self::employer_url( (int) $r['employer_id'], (string) $r['slug'] ) ];
			}
		} catch ( \Throwable $e ) {
			error_log( '[publictech] lmia sitemap: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		return $out;
	}

	public function sitemap_pages(): int {
		$n = get_transient( 'pt_lmia_sm_n' );
		if ( false === $n ) {
			$n = 0;
			try {
				$rows = publictech_db( Riding_Cache_Warmer::source_alias() )->select( 'SELECT COUNT(*) AS n FROM lmia_employers WHERE person_name = 0' );
				$n    = (int) ( $rows[0]['n'] ?? 0 );
			} catch ( \Throwable $e ) {
				$n = 0;
			}
			set_transient( 'pt_lmia_sm_n', $n, DAY_IN_SECONDS );
		}
		return 1 + (int) ceil( (int) $n / self::SITEMAP_PAGE );
	}

	/* ---------- links ---------- */

	public static function map_url(): string {
		return home_url( '/' . self::BASE . '/' );
	}

	public static function noncompliant_url(): string {
		return home_url( '/' . self::BASE . '/non-compliant/' );
	}

	public static function riding_url( string $fed, string $slug = '' ): string {
		return home_url( '/' . self::BASE . '/riding/' . $fed . ( '' !== $slug ? '-' . $slug : '' ) . '/' );
	}

	public static function employer_url( int $id, string $slug = '' ): string {
		return home_url( '/' . self::BASE . '/employer/' . $id . ( '' !== $slug ? '-' . $slug : '' ) . '/' );
	}

	/** mailto: link for corrections. */
	public static function mailto( string $subject, string $body = '' ): string {
		return 'mailto:' . self::MAIL . '?subject=' . rawurlencode( $subject ) . ( '' !== $body ? '&body=' . rawurlencode( $body ) : '' );
	}

	/** Delete cached payloads after a rebuild: wp eval '\PublicTech\Core\Lmia_Pages::purge();' (employer pages expire on their own). */
	public static function purge(): void {
		foreach ( [ 'summary', 'ridings', 'noncompliant_meta' ] as $k ) {
			delete_transient( 'pt_lmia_' . md5( $k ) );
		}
		delete_transient( 'pt_lmia_nca' );
		delete_transient( 'pt_lmia_ncr' );
		for ( $p = 10; $p <= 62; $p++ ) {
			for ( $n = 1; $n <= 125; $n++ ) {
				delete_transient( 'pt_lmia_' . md5( sprintf( 'riding:%02d%03d', $p, $n ) ) );
			}
		}
		delete_transient( 'pt_lmia_sm_n' );
	}
}

if ( class_exists( '\WP_Sitemaps_Provider' ) ) {
	/** WordPress core sitemap provider: /wp-sitemap-lmia-1.xml (map and ridings), -2.xml onward (employers). */
	final class Lmia_Sitemap extends \WP_Sitemaps_Provider {
		public function __construct( private Lmia_Pages $pages ) {
			$this->name        = 'lmia';
			$this->object_type = 'lmia';
		}
		public function get_url_list( $page_num, $object_subtype = '' ) {
			return $this->pages->sitemap_urls( (int) $page_num );
		}
		public function get_max_num_pages( $object_subtype = '' ) {
			return $this->pages->sitemap_pages();
		}
	}
}
