<?php
/**
 * Federal riding records and historical MP terms.
 *
 * Keeps a site-local copy of Canada's federal electoral districts across
 * representation orders (1987 through 2023) and the historical terms held in
 * them, synced from grantconts. Sitting MPs are published `member-parliament`
 * posts; former MPs use the public `pt_former` status so their pages stay
 * reachable and searchable while `publish` keeps meaning sitting MPs.
 *
 * Current 2023 ridings live at /riding/<code>/ and redirect (301) to the
 * sitting MP's profile (#riding) when held, or render `riding.php` when vacant.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Ridings {

	public const STATUS_FORMER   = 'pt_former';
	public const QV              = 'pt_riding';
	public const CURRENT_ORDER   = 2023;
	public const DB_VERSION      = '1';
	public const CRON_HOOK       = 'pt_ridings_sync';
	public const REWRITE_VERSION = '1';
	/** Synthetic op_member_id offset for split segments; op ids are far below it, INT UNSIGNED max is 4294967295, and at most 4 boundaries exist. */
	public const SPLIT_OFFSET    = 1000000000;

	private static ?self $instance = null;

	/** @var array<string,mixed> Per-request memo cache. */
	private array $memo = [];

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'init', [ $this, 'on_init' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( self::CRON_HOOK, [ $this, 'run_cron_sync' ] );
		add_action( 'admin_init', [ $this, 'install' ] );
		add_action( 'template_redirect', [ $this, 'handle_redirects' ], 0 );
		add_filter( 'template_include', [ $this, 'template' ] );
		add_filter( 'document_title_parts', [ $this, 'title' ] );
		add_action( 'wp_head', [ $this, 'head' ], 1 );
		add_filter( 'redirect_canonical', [ $this, 'no_canonical_guess' ] );
		add_filter( 'publictech_gate_is_data_page', [ $this, 'gate_is_data_page' ] );
		add_filter( 'publictech_nc_page_key', [ $this, 'nc_page_key' ] );
		add_action( 'pre_get_posts', [ $this, 'filter_directory_query' ] );
		add_filter( 'wp_sitemaps_posts_query_args', [ $this, 'sitemap_post_status' ], 10, 2 );
		add_filter( 'rest_post_search_query', [ $this, 'rest_search_post_status' ], 10, 2 );
		// The vacant riding page renders the grants charts, so it needs the chart scripts (Asset_Pipeline::needs_d3()).
		add_filter( 'publictech_force_assets', fn( $force ) => $force || $this->is_vacant_request() );
	}

	/**
	 * Register WP-CLI commands when running under WP-CLI.
	 */
	public static function register_cli(): void {
		// Closures: given [ class, method ], WP-CLI would try to construct the class, and the constructor is private.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'govdata-ridings sync', static fn( $a, $o ) => self::cli_sync( (array) $a, (array) $o ) );
			\WP_CLI::add_command( 'govdata-ridings migrate-former', static fn( $a, $o ) => self::cli_migrate_former( (array) $a, (array) $o ) );
			\WP_CLI::add_command( 'govdata-ridings status', static fn( $a, $o ) => self::cli_status( (array) $a, (array) $o ) );
			\WP_CLI::add_command( 'govdata-ridings reports', static fn( $a, $o ) => self::cli_reports( (array) $a, (array) $o ) );
		}
	}

	/* ---------- WordPress hooks ---------- */

	public function on_init(): void {
		register_post_status( self::STATUS_FORMER, [
			'label'                     => __( 'Former MP', 'publictech-core' ),
			'public'                    => true,
			'publicly_queryable'        => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			/* translators: %s: count of former MP posts */
			'label_count'               => _n_noop(
				'Former MP <span class="count">(%s)</span>',
				'Former MPs <span class="count">(%s)</span>',
				'publictech-core'
			),
		] );

		add_rewrite_rule( '^riding/(\d{5})(?:-[a-z0-9-]*)?/?$', 'index.php?' . self::QV . '=$matches[1]', 'top' );
		if ( get_option( 'pt_ridings_rewrite_v' ) !== self::REWRITE_VERSION ) {
			// Flush after every module has added its rules on init (a flush during init would save a partial set).
			add_action( 'wp_loaded', static function (): void {
				flush_rewrite_rules( false );
				update_option( 'pt_ridings_rewrite_v', self::REWRITE_VERSION, false );
			} );
		}

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = self::QV;
		return $vars;
	}

	public function run_cron_sync(): void {
		try {
			$this->sync( false );
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] ridings sync failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/**
	 * Handle /riding/<code>/ requests and legacy riding-report page redirects.
	 * Runs at priority 0 (before Access_Gate at priority 1) so redirects are never counted.
	 */
	public function handle_redirects(): void {
		$code = $this->request_code();
		if ( '' !== $code ) {
			$riding = $this->get( $code );
			if ( null === $riding ) {
				global $wp_query;
				$wp_query->set_404();
				status_header( 404 );
				nocache_headers();
				return;
			}

			$holder = $this->current_holder( $code );
			if ( $holder > 0 ) {
				wp_safe_redirect( get_permalink( $holder ) . '#riding', 301 );
				exit;
			}

			$canon = self::url( $code );
			$path  = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( rawurldecode( $path ) !== (string) wp_parse_url( $canon, PHP_URL_PATH ) ) {
				wp_safe_redirect( $canon, 301 );
				exit;
			}
			return;
		}

		if ( is_page() && is_page_template( 'page-templates/template-riding-report.php' ) ) {
			$report_code = $this->resolve_report_page_code( (int) get_queried_object_id() );
			if ( '' !== $report_code && null !== $this->get( $report_code ) ) {
				wp_safe_redirect( self::url( $report_code ), 301 );
				exit;
			}
		}
	}

	public function template( string $template ): string {
		if ( $this->is_vacant_request() ) {
			return locate_template( 'riding.php' ) ?: $template;
		}
		return $template;
	}

	public function title( array $parts ): array {
		if ( $this->is_vacant_request() ) {
			$r = $this->get( $this->request_code() );
			if ( $r ) {
				/* translators: %s: federal riding name */
				$parts['title'] = sprintf( __( '%s: federal riding', 'publictech-core' ), (string) $r['name_en'] );
			}
		}
		return $parts;
	}

	public function head(): void {
		if ( ! $this->is_vacant_request() ) {
			return;
		}
		$code = $this->request_code();
		$r    = $this->get( $code );
		if ( ! $r ) {
			return;
		}
		$has_summary = class_exists( Public_Summary::class )
			&& method_exists( Public_Summary::class, 'for_key' )
			&& method_exists( Public_Summary::class, 'current' )
			&& '' !== Public_Summary::current();
		if ( ! $has_summary ) {
			$desc = sprintf(
				/* translators: 1: riding name, 2: province code */
				__( '%1$s (%2$s) federal riding. This seat is currently vacant. Federal grants and contributions, foreign worker approvals and the riding\'s past members.', 'publictech-core' ),
				(string) $r['name_en'],
				(string) $r['province']
			);
			echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
		}
		echo '<link rel="canonical" href="' . esc_url( self::url( $code ) ) . '">' . "\n";
	}

	public function no_canonical_guess( $url ) {
		return '' !== $this->request_code() ? false : $url;
	}

	public function gate_is_data_page( bool $is ): bool {
		return $this->is_vacant_request() ? true : $is;
	}

	public function nc_page_key( $key ) {
		if ( '' === (string) $key && $this->is_vacant_request() ) {
			return 'riding';
		}
		return $key;
	}

	public function filter_directory_query( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( $query->is_post_type_archive( 'member-parliament' ) || $query->is_tax( [ 'mp_party', 'mp_region' ] ) ) {
			$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$query->set( 'post_status', self::directory_statuses( $status ) );
		}
	}

	public function sitemap_post_status( array $args, string $post_type ): array {
		if ( 'member-parliament' === $post_type ) {
			$args['post_status'] = [ 'publish', self::STATUS_FORMER ];
		}
		return $args;
	}

	public function rest_search_post_status( array $args, $request ): array {
		$args['post_status'] = [ 'publish', self::STATUS_FORMER ];
		return $args;
	}

	/* ---------- pure static helpers ---------- */

	/**
	 * Map a YYYY-MM-DD date to the federal representation order in force on that date.
	 * Returns 0 for empty or invalid dates. Dates before 1988-11-21 map to 1987.
	 */
	public static function order_for_date( string $ymd ): int {
		$ymd = trim( $ymd );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) ) {
			return 0;
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return 0;
		}
		if ( $ymd >= '2025-04-28' ) {
			return 2023;
		}
		if ( $ymd >= '2015-10-19' ) {
			return 2013;
		}
		if ( $ymd >= '2004-06-28' ) {
			return 2003;
		}
		if ( $ymd >= '1997-06-02' ) {
			return 1996;
		}
		return 1987;
	}

	/**
	 * Plain-language description of a federal representation order, or '' when unknown.
	 */
	public static function boundary_label( int $order ): string {
		return match ( $order ) {
			1987    => __( '1987 representation order: 295 ridings, used in the 1988 and 1993 general elections', 'publictech-core' ),
			1996    => __( '1996 representation order: 301 ridings, used in the 1997 and 2000 general elections', 'publictech-core' ),
			2003    => __( '2003 representation order: 308 ridings, used in the 2004, 2006, 2008 and 2011 general elections', 'publictech-core' ),
			2013    => __( '2013 representation order: 338 ridings, used in the 2015, 2019 and 2021 general elections', 'publictech-core' ),
			2023    => __( '2023 representation order: 343 ridings, first used in the April 28, 2025 general election', 'publictech-core' ),
			default => '',
		};
	}

	/**
	 * Short label for a representation order (e.g. "2023 order"), or '' when invalid.
	 */
	public static function order_short( int $order ): string {
		if ( $order <= 0 ) {
			return '';
		}
		/* translators: %d: representation order year */
		return sprintf( __( '%d order', 'publictech-core' ), $order );
	}

	/**
	 * Convert openparliament double-hyphen riding names to official em dashes and collapse spaces.
	 */
	public static function official_name( string $name ): string {
		$name = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$name = (string) preg_replace( '/\s*--\s*/u', "\u{2014}", $name );
		$name = (string) preg_replace( '/\s+/u', ' ', $name );
		return trim( $name );
	}

	/**
	 * Normalize a person's name for deterministic matching across sources.
	 */
	public static function normalize_person_name( string $name ): string {
		$s = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( function_exists( 'remove_accents' ) ) {
			$s = remove_accents( $s );
		} else {
			$s = strtr( $s, [
				'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE',
				'Ç' => 'C', 'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I',
				'Î' => 'I', 'Ï' => 'I', 'Ð' => 'D', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O',
				'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O', 'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U',
				'Ý' => 'Y', 'Þ' => 'TH', 'ß' => 'ss', 'Œ' => 'OE', 'Š' => 'S', 'Ž' => 'Z', 'Ÿ' => 'Y',
				'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
				'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i',
				'î' => 'i', 'ï' => 'i', 'ð' => 'd', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o',
				'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
				'ý' => 'y', 'þ' => 'th', 'ÿ' => 'y', 'œ' => 'oe', 'š' => 's', 'ž' => 'z',
				'Ć' => 'C', 'ć' => 'c', 'Č' => 'C', 'č' => 'c', 'Đ' => 'D', 'đ' => 'd', 'Ğ' => 'G',
				'ğ' => 'g', 'İ' => 'I', 'ı' => 'i', 'Ł' => 'L', 'ł' => 'l', 'Ń' => 'N', 'ń' => 'n',
				'Ř' => 'R', 'ř' => 'r', 'Ś' => 'S', 'ś' => 's', 'Ş' => 'S', 'ş' => 's', 'Ť' => 'T',
				'ť' => 't', 'Ź' => 'Z', 'ź' => 'z', 'Ż' => 'Z', 'ż' => 'z',
			] );
		}
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		$s = (string) preg_replace( "/['\x{2019}\x{2018}`]/u", '', $s );
		$s = (string) preg_replace( '/[\-\x{2013}\x{2014}.]+/u', ' ', $s );
		$s = (string) preg_replace( '/\s+/u', ' ', $s );
		return trim( $s );
	}

	/**
	 * Match a post title to a unique candidate politician id by normalized name.
	 *
	 * @param string                                      $title      Post title.
	 * @param array<int,array{id:int|string,name:string}> $candidates Candidate rows.
	 */
	public static function match_politician( string $title, array $candidates ): int {
		$needle = self::normalize_person_name( $title );
		if ( '' === $needle ) {
			return 0;
		}
		$matched = [];
		foreach ( $candidates as $c ) {
			$id = (int) ( $c['id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			if ( self::normalize_person_name( (string) ( $c['name'] ?? '' ) ) === $needle ) {
				$matched[ $id ] = true;
			}
		}
		return 1 === count( $matched ) ? (int) array_key_first( $matched ) : 0;
	}

	public static function is_valid_code( string $code ): bool {
		return (bool) preg_match( '/^\d{5}$/', $code );
	}

	/**
	 * Post statuses for the MP directory and search endpoints.
	 *
	 * @return string[]
	 */
	public static function directory_statuses( string $status, string $q = '' ): array {
		if ( 'former' === $status ) {
			return [ self::STATUS_FORMER ];
		}
		if ( 'all' === $status || '' !== trim( $q ) ) {
			return [ 'publish', self::STATUS_FORMER ];
		}
		return [ 'publish' ];
	}

	public static function url( string $code ): string {
		return home_url( '/riding/' . $code . '/' );
	}

	public static function is_former( int $post_id ): bool {
		return in_array( get_post_status( $post_id ), [ self::STATUS_FORMER, 'draft' ], true );
	}

	/**
	 * Resolve a 2013-order term segment's riding code and official name against
	 * the Elections Canada 2013 Representation Order list.
	 *
	 * @param array<string|int,string> $list Map of 5-digit code => official English name.
	 * @return array{code:string,name:string,how:string}
	 */
	public static function resolve_2013(
		string $edid_code,
		string $op_name,
		string $post_district,
		bool $newest_2013_term_of_person,
		array $list
	): array {
		$edid_code   = trim( $edid_code );
		$op_official = self::official_name( $op_name );
		$op_norm     = self::normalize_person_name( $op_official );

		if ( '' !== $edid_code && isset( $list[ $edid_code ] ) && '' !== $op_norm ) {
			$list_name = (string) $list[ $edid_code ];
			if ( self::normalize_person_name( self::official_name( $list_name ) ) === $op_norm ) {
				return [
					'code' => $edid_code,
					'name' => $list_name,
					'how'  => 'list',
				];
			}
		}

		if ( '' !== $op_norm ) {
			$matches = [];
			foreach ( $list as $lcode => $lname ) {
				if ( self::normalize_person_name( self::official_name( (string) $lname ) ) === $op_norm ) {
					$matches[] = [ (string) $lcode, (string) $lname ];
				}
			}
			if ( 1 === count( $matches ) ) {
				return [
					'code' => $matches[0][0],
					'name' => $matches[0][1],
					'how'  => 'name',
				];
			}
		}

		if ( $newest_2013_term_of_person ) {
			$dist_norm = self::normalize_person_name( self::official_name( $post_district ) );
			if ( '' !== $dist_norm ) {
				$matches = [];
				foreach ( $list as $lcode => $lname ) {
					if ( self::normalize_person_name( self::official_name( (string) $lname ) ) === $dist_norm ) {
						$matches[] = [ (string) $lcode, (string) $lname ];
					}
				}
				if ( 1 === count( $matches ) ) {
					return [
						'code' => $matches[0][0],
						'name' => $matches[0][1],
						'how'  => 'district',
					];
				}
			}
		}

		return [
			'code' => '',
			'name' => $op_official,
			'how'  => 'op',
		];
	}

	/**
	 * Riding name to display for an MP post:
	 * published MP => current 2023 riding name_en; former MP => newest term's
	 * riding_name; else meta pt_mp_district (then meta riding); '' when unknown.
	 */
	public static function display_riding_name( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		$self = self::instance();
		$mkey = 'display_riding:' . $post_id;
		if ( array_key_exists( $mkey, $self->memo ) ) {
			return (string) $self->memo[ $mkey ];
		}

		if ( self::is_former( $post_id ) ) {
			$terms = $self->terms_for_post( $post_id );
			if ( ! empty( $terms[0]['riding_name'] ) ) {
				return $self->memo[ $mkey ] = (string) $terms[0]['riding_name'];
			}
		} elseif ( 'publish' === get_post_status( $post_id ) ) {
			$r = $self->riding_for_post( $post_id );
			if ( is_array( $r ) && ! empty( $r['name_en'] ) ) {
				return $self->memo[ $mkey ] = (string) $r['name_en'];
			}
		}

		$meta = trim( (string) get_post_meta( $post_id, 'pt_mp_district', true ) );
		if ( '' !== $meta ) {
			return $self->memo[ $mkey ] = $meta;
		}
		$meta = trim( (string) get_post_meta( $post_id, 'riding', true ) );
		return $self->memo[ $mkey ] = $meta;
	}

	/* ---------- instance reads ---------- */

	/**
	 * Fetch one riding record from the site table, memoized per request.
	 *
	 * @return array<string,mixed>|null
	 */
	public function get( string $code, int $order = self::CURRENT_ORDER ): ?array {
		if ( ! self::is_valid_code( $code ) || $order <= 0 ) {
			return null;
		}
		$mkey = 'get:' . $code . ':' . $order;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		if ( ! $this->tables_exist() ) {
			return $this->memo[ $mkey ] = null;
		}
		global $wpdb;
		$t   = $this->ridings_table();
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE code = %s AND rep_order = %d LIMIT 1", $code, $order ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return $this->memo[ $mkey ] = null;
		}
		$stats = [];
		if ( ! empty( $row['stats'] ) ) {
			$decoded = json_decode( (string) $row['stats'], true );
			if ( is_array( $decoded ) ) {
				$stats = $decoded;
			}
		}
		$rep_order = (int) $row['rep_order'];
		return $this->memo[ $mkey ] = [
			'id'              => (int) $row['id'],
			'code'            => (string) $row['code'],
			'rep_order'       => $rep_order,
			'name_en'         => (string) $row['name_en'],
			'name_fr'         => (string) $row['name_fr'],
			'province'        => (string) $row['province'],
			'population'      => null !== $row['population'] ? (int) $row['population'] : null,
			'population_year' => null !== $row['population_year'] ? (int) $row['population_year'] : null,
			'lmia_slug'       => (string) $row['lmia_slug'],
			'stats'           => $stats,
			'boundary'        => self::boundary_label( $rep_order ),
			'url'             => self::CURRENT_ORDER === $rep_order ? self::url( (string) $row['code'] ) : '',
		];
	}

	/**
	 * Sitting MP post ID for a 2023 riding, or 0 when vacant.
	 */
	public function current_holder( string $code ): int {
		if ( ! self::is_valid_code( $code ) ) {
			return 0;
		}
		$mkey = 'holder:' . $code;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		global $wpdb;
		if ( $this->tables_exist() ) {
			$t    = $this->terms_table();
			$pids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT mp_post_id FROM {$t} WHERE code = %s AND rep_order = %d AND end_date IS NULL AND mp_post_id > 0 ORDER BY start_date DESC, id DESC",
					$code,
					self::CURRENT_ORDER
				)
			);
			foreach ( (array) $pids as $pid ) {
				$pid = (int) $pid;
				if ( $pid > 0 && 'publish' === get_post_status( $pid ) ) {
					return $this->memo[ $mkey ] = $pid;
				}
			}
		}

		$fallback = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				 WHERE p.post_type = %s AND p.post_status = %s AND pm.meta_value = %s
				 ORDER BY p.ID ASC LIMIT 1",
				'pt_riding_number',
				'member-parliament',
				'publish',
				$code
			)
		);
		if ( $fallback > 0 && 'publish' === get_post_status( $fallback ) ) {
			return $this->memo[ $mkey ] = $fallback;
		}
		return $this->memo[ $mkey ] = 0;
	}

	/**
	 * Current 2023 riding for a published MP post, or null for former posts or when unresolved.
	 *
	 * @return array<string,mixed>|null
	 */
	public function riding_for_post( int $post_id ): ?array {
		if ( $post_id <= 0 ) {
			return null;
		}
		$mkey = 'post_riding:' . $post_id;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return $this->memo[ $mkey ] = null;
		}

		global $wpdb;
		if ( $this->tables_exist() ) {
			$t    = $this->terms_table();
			$code = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT code FROM {$t} WHERE mp_post_id = %d AND rep_order = %d AND end_date IS NULL ORDER BY start_date DESC, id DESC LIMIT 1",
					$post_id,
					self::CURRENT_ORDER
				)
			);
			if ( self::is_valid_code( $code ) ) {
				$r = $this->get( $code, self::CURRENT_ORDER );
				if ( null !== $r ) {
					return $this->memo[ $mkey ] = $r;
				}
			}

			$pol_id = (int) get_post_meta( $post_id, 'op_politician_id', true );
			if ( $pol_id > 0 ) {
				$code = (string) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT code FROM {$t} WHERE op_politician_id = %d AND rep_order = %d AND end_date IS NULL ORDER BY start_date DESC, id DESC LIMIT 1",
						$pol_id,
						self::CURRENT_ORDER
					)
				);
				if ( self::is_valid_code( $code ) ) {
					$r = $this->get( $code, self::CURRENT_ORDER );
					if ( null !== $r ) {
						return $this->memo[ $mkey ] = $r;
					}
				}
			}
		}

		$meta_code = trim( (string) get_post_meta( $post_id, 'pt_riding_number', true ) );
		if ( self::is_valid_code( $meta_code ) ) {
			$r = $this->get( $meta_code, self::CURRENT_ORDER );
			if ( null !== $r ) {
				return $this->memo[ $mkey ] = $r;
			}
		}

		return $this->memo[ $mkey ] = null;
	}

	/**
	 * Historical terms for an MP post, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function terms_for_post( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return [];
		}
		$mkey = 'post_terms:' . $post_id;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		if ( ! $this->tables_exist() ) {
			return $this->memo[ $mkey ] = [];
		}
		global $wpdb;
		$t      = $this->terms_table();
		$pol_id = (int) get_post_meta( $post_id, 'op_politician_id', true );
		if ( $pol_id > 0 ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$t} WHERE mp_post_id = %d OR op_politician_id = %d ORDER BY start_date DESC, id DESC",
					$post_id,
					$pol_id
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$t} WHERE mp_post_id = %d ORDER BY start_date DESC, id DESC",
					$post_id
				),
				ARRAY_A
			);
		}
		$out = array_map( [ $this, 'shape_term' ], is_array( $rows ) ? $rows : [] );
		return $this->memo[ $mkey ] = $out;
	}

	/**
	 * Terms in a riding (code, order), newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function terms_for_riding( string $code, int $order = self::CURRENT_ORDER ): array {
		if ( ! self::is_valid_code( $code ) || $order <= 0 ) {
			return [];
		}
		$mkey = 'riding_terms:' . $code . ':' . $order;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		$riding = $this->get( $code, $order );
		if ( null === $riding || ! $this->tables_exist() ) {
			return $this->memo[ $mkey ] = [];
		}
		global $wpdb;
		$t    = $this->terms_table();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE riding_id = %d ORDER BY start_date DESC, id DESC",
				(int) $riding['id']
			),
			ARRAY_A
		);
		$out = array_map( [ $this, 'shape_term' ], is_array( $rows ) ? $rows : [] );
		return $this->memo[ $mkey ] = $out;
	}

	/**
	 * Most recently ended term in a 2023 riding, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function last_term( string $code ): ?array {
		if ( ! self::is_valid_code( $code ) ) {
			return null;
		}
		$mkey = 'last_term:' . $code;
		if ( array_key_exists( $mkey, $this->memo ) ) {
			return $this->memo[ $mkey ];
		}
		$riding = $this->get( $code, self::CURRENT_ORDER );
		if ( null === $riding || ! $this->tables_exist() ) {
			return $this->memo[ $mkey ] = null;
		}
		global $wpdb;
		$t   = $this->terms_table();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE riding_id = %d AND end_date IS NOT NULL ORDER BY end_date DESC, start_date DESC, id DESC LIMIT 1",
				(int) $riding['id']
			),
			ARRAY_A
		);
		return $this->memo[ $mkey ] = is_array( $row ) ? $this->shape_term( $row ) : null;
	}

	public function request_code(): string {
		$v = (string) get_query_var( self::QV );
		return self::is_valid_code( $v ) ? $v : '';
	}

	public function is_vacant_request(): bool {
		$code = $this->request_code();
		return '' !== $code && null !== $this->get( $code ) && 0 === $this->current_holder( $code );
	}

	/* ---------- write paths ---------- */

	/**
	 * Create or upgrade the two riding tables when DB_VERSION advances.
	 */
	public function install(): void {
		if ( get_option( 'pt_ridings_db_v' ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset       = $wpdb->get_charset_collate();
		$ridings_table = $this->ridings_table();
		$terms_table   = $this->terms_table();

		$sql_ridings = "CREATE TABLE {$ridings_table} (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	code CHAR(5) NOT NULL,
	rep_order SMALLINT UNSIGNED NOT NULL,
	name_en VARCHAR(200) NOT NULL,
	name_fr VARCHAR(200) NOT NULL DEFAULT '',
	province CHAR(2) NOT NULL DEFAULT '',
	population INT UNSIGNED NULL,
	population_year SMALLINT UNSIGNED NULL,
	lmia_slug VARCHAR(100) NOT NULL DEFAULT '',
	stats LONGTEXT NULL,
	updated_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY code_order (code,rep_order),
	KEY rep_order (rep_order)
) {$charset};";

		$sql_terms = "CREATE TABLE {$terms_table} (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	op_member_id INT UNSIGNED NOT NULL,
	op_politician_id INT UNSIGNED NOT NULL,
	mp_post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	riding_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	code CHAR(5) NOT NULL DEFAULT '',
	rep_order SMALLINT UNSIGNED NOT NULL,
	riding_name VARCHAR(200) NOT NULL,
	province CHAR(2) NOT NULL DEFAULT '',
	party VARCHAR(100) NOT NULL DEFAULT '',
	start_date DATE NOT NULL,
	end_date DATE NULL,
	updated_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY op_member (op_member_id),
	KEY politician (op_politician_id),
	KEY post (mp_post_id),
	KEY riding (riding_id,end_date)
) {$charset};";

		dbDelta( $sql_ridings );
		dbDelta( $sql_terms );

		update_option( 'pt_ridings_db_v', self::DB_VERSION, true );
		$this->memo = [];
	}

	/**
	 * Rebuild both site tables from grantconts.
	 *
	 * @return array<string,mixed>
	 */
	public function sync( bool $dry = false ): array {
		if ( ! $dry ) {
			$this->install();
		}

		$db     = publictech_db( Riding_Cache_Warmer::source_alias() );
		$rows_a = $db->select( 'SELECT fed_num, province, name_en, population_2021, slug FROM lmia_ridings' );
		$rows_b = $db->select( 'SELECT edid, name_fr FROM op_core_riding WHERE current = 1 AND edid IS NOT NULL' );
		$rows_c = $db->select(
			"SELECT e.id AS op_member_id, e.politician_id, e.start_date, e.end_date, r.edid, r.name_en, r.name_fr,
			        r.province, COALESCE(NULLIF(p.short_name_en, ''), p.name_en, '') AS party
			 FROM op_core_electedmember e
			 JOIN op_core_riding r ON r.id = e.riding_id
			 LEFT JOIN op_core_party p ON p.id = e.party_id"
		);

		if ( count( $rows_a ) < 300 || count( $rows_c ) < 1000 ) {
			$msg = sprintf(
				'Source row count too low (lmia_ridings: %d, op_core_electedmember: %d); sync aborted.',
				count( $rows_a ),
				count( $rows_c )
			);
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				\WP_CLI::error( $msg );
			}
			return [ 'error' => $msg ];
		}

		$fr_by_code = [];
		foreach ( $rows_b as $rb ) {
			$code = $this->format_edid( $rb['edid'] ?? null );
			if ( '' !== $code && ! empty( $rb['name_fr'] ) ) {
				$fr_by_code[ $code ] = (string) $rb['name_fr'];
			}
		}

		$ridings = [];
		$a_codes = [];
		foreach ( $rows_a as $ra ) {
			$code = trim( (string) ( $ra['fed_num'] ?? '' ) );
			if ( ! self::is_valid_code( $code ) ) {
				continue;
			}
			$a_codes[ $code ] = true;
			$pop              = null !== ( $ra['population_2021'] ?? null ) ? (int) $ra['population_2021'] : null;
			$ridings[ $code . ':' . self::CURRENT_ORDER ] = [
				'code'            => $code,
				'rep_order'       => self::CURRENT_ORDER,
				'name_en'         => (string) ( $ra['name_en'] ?? '' ),
				'name_fr'         => (string) ( $fr_by_code[ $code ] ?? '' ),
				'province'        => (string) ( $ra['province'] ?? '' ),
				'population'      => $pop,
				'population_year' => null !== $pop ? 2021 : null,
				'lmia_slug'       => (string) ( $ra['slug'] ?? '' ),
				'stats'           => null,
				'_latest_start'   => '',
			];
		}

		$boundaries   = [ '1997-06-02', '2004-06-28', '2015-10-19', '2025-04-28' ];
		$parsed_terms = [];
		foreach ( $rows_c as $rc ) {
			$start = trim( (string) ( $rc['start_date'] ?? '' ) );
			if ( self::order_for_date( $start ) <= 0 ) {
				continue;
			}
			$code        = $this->format_edid( $rc['edid'] ?? null );
			$end         = trim( (string) ( $rc['end_date'] ?? '' ) );
			$end         = '' === $end ? null : $end;
			$raw_name_en = (string) ( $rc['name_en'] ?? '' );
			$raw_name_fr = (string) ( $rc['name_fr'] ?? '' );
			$province    = (string) ( $rc['province'] ?? '' );
			$party       = (string) ( $rc['party'] ?? '' );
			$member_id   = (int) $rc['op_member_id'];
			$pol_id      = (int) $rc['politician_id'];

			$crossed = [];
			foreach ( $boundaries as $boundary ) {
				if ( $start >= $boundary || ( null !== $end && $end <= $boundary ) ) {
					continue;
				}
				if ( '2025-04-28' === $boundary ) {
					if ( '' === $code || ! isset( $a_codes[ $code ] ) ) {
						continue;
					}
					$a_norm = self::normalize_person_name( (string) $ridings[ $code . ':' . self::CURRENT_ORDER ]['name_en'] );
					if ( '' === $a_norm || self::normalize_person_name( self::official_name( $raw_name_en ) ) !== $a_norm ) {
						continue;
					}
				}
				$crossed[] = $boundary;
			}

			$seg_starts = array_merge( [ $start ], $crossed );
			$seg_count  = count( $seg_starts );
			for ( $k = 0; $k < $seg_count; $k++ ) {
				$seg_start = $seg_starts[ $k ];
				$seg_end   = ( $k + 1 < $seg_count ) ? $seg_starts[ $k + 1 ] : $end;
				$seg_order = self::order_for_date( $seg_start );
				if ( $seg_order <= 0 ) {
					continue;
				}

				$parsed_terms[] = [
					'op_member_id'     => $member_id + ( $k * self::SPLIT_OFFSET ),
					'op_politician_id' => $pol_id,
					'code'             => $code,
					'rep_order'        => $seg_order,
					'raw_name_en'      => $raw_name_en,
					'raw_name_fr'      => $raw_name_fr,
					'province'         => $province,
					'party'            => $party,
					'start_date'       => $seg_start,
					'end_date'         => $seg_end,
				];
			}
		}

		// Map politician_id -> published or former member-parliament post ID (prefer publish).
		global $wpdb;
		$post_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_status, pm.meta_value AS pol_id
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				 WHERE p.post_type = %s AND p.post_status IN (%s, %s) AND pm.meta_value != ''",
				'op_politician_id',
				'member-parliament',
				'publish',
				self::STATUS_FORMER
			),
			ARRAY_A
		);
		$pol_to_post = [];
		$pol_status  = [];
		foreach ( is_array( $post_rows ) ? $post_rows : [] as $pr ) {
			$pol = (int) $pr['pol_id'];
			$pid = (int) $pr['ID'];
			$st  = (string) $pr['post_status'];
			if ( $pol <= 0 || $pid <= 0 ) {
				continue;
			}
			if ( ! isset( $pol_to_post[ $pol ] ) || ( 'publish' === $st && 'publish' !== $pol_status[ $pol ] ) ) {
				$pol_to_post[ $pol ] = $pid;
				$pol_status[ $pol ]  = $st;
			}
		}

		// Load pt_mp_district for mapped posts in one prepared query for 2013-order resolution.
		$post_districts = [];
		$mapped_pids    = array_values( array_unique( $pol_to_post ) );
		if ( $mapped_pids ) {
			$in            = implode( ',', array_fill( 0, count( $mapped_pids ), '%d' ) );
			$district_rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$wpdb->prepare(
					"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$in})",
					'pt_mp_district',
					...$mapped_pids
				),
				ARRAY_A
			);
			foreach ( is_array( $district_rows ) ? $district_rows : [] as $dr ) {
				$val = trim( (string) $dr['meta_value'] );
				$pid = (int) $dr['post_id'];
				if ( '' !== $val && ! isset( $post_districts[ $pid ] ) ) {
					$post_districts[ $pid ] = $val;
				}
			}
		}

		// Load Elections Canada 2013 Representation Order list once (if present).
		$list_2013 = [];
		$ro_file   = ( defined( 'PUBLICTECH_CORE_DIR' ) ? PUBLICTECH_CORE_DIR : dirname( __DIR__ ) . '/' ) . 'data/fed-2013-ro.php';
		if ( file_exists( $ro_file ) ) {
			$loaded = require $ro_file;
			if ( is_array( $loaded ) ) {
				$list_2013 = $loaded;
			}
		}

		// Identify each politician's newest 2013-order segment.
		$newest_2013_idx = [];
		if ( $list_2013 ) {
			foreach ( $parsed_terms as $idx => $pt ) {
				if ( 2013 !== (int) $pt['rep_order'] ) {
					continue;
				}
				$pol = (int) $pt['op_politician_id'];
				if ( $pol <= 0 ) {
					continue;
				}
				if ( ! isset( $newest_2013_idx[ $pol ] ) ) {
					$newest_2013_idx[ $pol ] = $idx;
					continue;
				}
				$cur = $parsed_terms[ $newest_2013_idx[ $pol ] ];
				$cmp = strcmp( (string) $pt['start_date'], (string) $cur['start_date'] );
				if ( $cmp > 0 ) {
					$newest_2013_idx[ $pol ] = $idx;
				} elseif ( 0 === $cmp ) {
					$pt_end  = null === $pt['end_date'] ? '9999-99-99' : (string) $pt['end_date'];
					$cur_end = null === $cur['end_date'] ? '9999-99-99' : (string) $cur['end_date'];
					if ( $pt_end > $cur_end || ( $pt_end === $cur_end && (int) $pt['op_member_id'] > (int) $cur['op_member_id'] ) ) {
						$newest_2013_idx[ $pol ] = $idx;
					}
				}
			}
		}

		$names_2013 = [
			'list'     => 0,
			'name'     => 0,
			'district' => 0,
			'op'       => 0,
		];

		foreach ( $parsed_terms as $idx => &$pt ) {
			$seg_order = (int) $pt['rep_order'];
			if ( 2013 === $seg_order && $list_2013 ) {
				$pol_id        = (int) $pt['op_politician_id'];
				$mp_post_id    = (int) ( $pol_to_post[ $pol_id ] ?? 0 );
				$post_district = $mp_post_id > 0 ? (string) ( $post_districts[ $mp_post_id ] ?? '' ) : '';
				$is_newest     = ( $pol_id > 0 && isset( $newest_2013_idx[ $pol_id ] ) && $newest_2013_idx[ $pol_id ] === $idx );

				$res                    = self::resolve_2013( (string) $pt['code'], (string) $pt['raw_name_en'], $post_district, $is_newest, $list_2013 );
				$pt['code']             = $res['code'];
				$pt['resolved_name_en'] = $res['name'];
				++$names_2013[ $res['how'] ];

				if ( '' !== $res['code'] ) {
					$rkey    = $res['code'] . ':2013';
					$name_fr = 'district' !== $res['how'] ? self::official_name( (string) $pt['raw_name_fr'] ) : '';
					if ( ! isset( $ridings[ $rkey ] ) ) {
						$ridings[ $rkey ] = [
							'code'            => $res['code'],
							'rep_order'       => 2013,
							'name_en'         => $res['name'],
							'name_fr'         => $name_fr,
							'province'        => (string) $pt['province'],
							'population'      => null,
							'population_year' => null,
							'lmia_slug'       => '',
							'stats'           => null,
							'_latest_start'   => (string) $pt['start_date'],
						];
					} else {
						$ridings[ $rkey ]['name_en'] = $res['name'];
						if ( '' !== $name_fr && ( '' === $ridings[ $rkey ]['name_fr'] || (string) $pt['start_date'] >= $ridings[ $rkey ]['_latest_start'] ) ) {
							$ridings[ $rkey ]['name_fr'] = $name_fr;
						}
						if ( (string) $pt['start_date'] >= $ridings[ $rkey ]['_latest_start'] ) {
							$ridings[ $rkey ]['_latest_start'] = (string) $pt['start_date'];
						}
					}
				}
			} else {
				$seg_code = (string) $pt['code'];
				if ( '' !== $seg_code && ( self::CURRENT_ORDER !== $seg_order || ! isset( $a_codes[ $seg_code ] ) ) ) {
					$rkey = $seg_code . ':' . $seg_order;
					if ( ! isset( $ridings[ $rkey ] ) || (string) $pt['start_date'] >= $ridings[ $rkey ]['_latest_start'] ) {
						$ridings[ $rkey ] = [
							'code'            => $seg_code,
							'rep_order'       => $seg_order,
							'name_en'         => self::official_name( (string) $pt['raw_name_en'] ),
							'name_fr'         => self::official_name( (string) $pt['raw_name_fr'] ),
							'province'        => (string) $pt['province'],
							'population'      => null,
							'population_year' => null,
							'lmia_slug'       => '',
							'stats'           => null,
							'_latest_start'   => (string) $pt['start_date'],
						];
					}
				}
			}
		}
		unset( $pt );

		// Assemble stats JSON for 2023 ridings.
		foreach ( $ridings as $rkey => &$r ) {
			if ( self::CURRENT_ORDER === (int) $r['rep_order'] ) {
				$r['stats'] = wp_json_encode( $this->build_stats( (string) $r['code'] ) );
			}
		}
		unset( $r );

		$now           = gmdate( 'Y-m-d H:i:s' );
		$t_ridings     = $this->ridings_table();
		$t_terms       = $this->terms_table();
		$riding_id_map = [];

		if ( ! $dry ) {
			foreach ( $ridings as $r ) {
				$vals = [
					$wpdb->prepare( '%s', $r['code'] ),
					$wpdb->prepare( '%d', $r['rep_order'] ),
					$wpdb->prepare( '%s', $r['name_en'] ),
					$wpdb->prepare( '%s', $r['name_fr'] ),
					$wpdb->prepare( '%s', $r['province'] ),
					null === $r['population'] ? 'NULL' : $wpdb->prepare( '%d', $r['population'] ),
					null === $r['population_year'] ? 'NULL' : $wpdb->prepare( '%d', $r['population_year'] ),
					$wpdb->prepare( '%s', $r['lmia_slug'] ),
					null === $r['stats'] ? 'NULL' : $wpdb->prepare( '%s', $r['stats'] ),
					$wpdb->prepare( '%s', $now ),
				];
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every non-NULL value above is prepared individually
				$wpdb->query(
					"INSERT INTO {$t_ridings}
					 (code, rep_order, name_en, name_fr, province, population, population_year, lmia_slug, stats, updated_at)
					 VALUES (" . implode( ', ', $vals ) . ")
					 ON DUPLICATE KEY UPDATE
						name_en = VALUES(name_en),
						name_fr = VALUES(name_fr),
						province = VALUES(province),
						population = VALUES(population),
						population_year = VALUES(population_year),
						lmia_slug = VALUES(lmia_slug),
						stats = VALUES(stats),
						updated_at = VALUES(updated_at)"
				);
			}

			$id_rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT id, code, rep_order FROM {$t_ridings} WHERE rep_order > %d", 0 ),
				ARRAY_A
			);
			foreach ( is_array( $id_rows ) ? $id_rows : [] as $ir ) {
				$riding_id_map[ $ir['code'] . ':' . (int) $ir['rep_order'] ] = (int) $ir['id'];
			}
		}

		$terms_linked  = 0;
		$terms_sitting = 0;
		$seen_members  = [];
		$dry_held_2023 = [];

		foreach ( $parsed_terms as $pt ) {
			$pol_id     = (int) $pt['op_politician_id'];
			$mp_post_id = (int) ( $pol_to_post[ $pol_id ] ?? 0 );
			$code       = (string) $pt['code'];
			$order      = (int) $pt['rep_order'];
			$rkey       = '' !== $code ? ( $code . ':' . $order ) : '';
			$riding_id  = '' !== $rkey ? (int) ( $riding_id_map[ $rkey ] ?? 0 ) : 0;

			if ( isset( $pt['resolved_name_en'] ) ) {
				$riding_name = (string) $pt['resolved_name_en'];
			} elseif ( self::CURRENT_ORDER === $order && '' !== $rkey && isset( $ridings[ $rkey ] ) ) {
				$riding_name = (string) $ridings[ $rkey ]['name_en'];
			} else {
				$riding_name = self::official_name( (string) $pt['raw_name_en'] );
			}

			if ( $mp_post_id > 0 ) {
				++$terms_linked;
			}
			if ( null === $pt['end_date'] ) {
				++$terms_sitting;
				if ( self::CURRENT_ORDER === $order && '' !== $code && $mp_post_id > 0 && 'publish' === ( $pol_status[ $pol_id ] ?? '' ) ) {
					$dry_held_2023[ $code ] = true;
				}
			}
			$seen_members[ (int) $pt['op_member_id'] ] = true;

			if ( ! $dry ) {
				$vals = [
					$wpdb->prepare( '%d', $pt['op_member_id'] ),
					$wpdb->prepare( '%d', $pol_id ),
					$wpdb->prepare( '%d', $mp_post_id ),
					$wpdb->prepare( '%d', $riding_id ),
					$wpdb->prepare( '%s', $code ),
					$wpdb->prepare( '%d', $order ),
					$wpdb->prepare( '%s', $riding_name ),
					$wpdb->prepare( '%s', $pt['province'] ),
					$wpdb->prepare( '%s', $pt['party'] ),
					$wpdb->prepare( '%s', $pt['start_date'] ),
					null === $pt['end_date'] ? 'NULL' : $wpdb->prepare( '%s', $pt['end_date'] ),
					$wpdb->prepare( '%s', $now ),
				];
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every non-NULL value above is prepared individually
				$wpdb->query(
					"INSERT INTO {$t_terms}
					 (op_member_id, op_politician_id, mp_post_id, riding_id, code, rep_order, riding_name, province, party, start_date, end_date, updated_at)
					 VALUES (" . implode( ', ', $vals ) . ")
					 ON DUPLICATE KEY UPDATE
						op_politician_id = VALUES(op_politician_id),
						mp_post_id = VALUES(mp_post_id),
						riding_id = VALUES(riding_id),
						code = VALUES(code),
						rep_order = VALUES(rep_order),
						riding_name = VALUES(riding_name),
						province = VALUES(province),
						party = VALUES(party),
						start_date = VALUES(start_date),
						end_date = VALUES(end_date),
						updated_at = VALUES(updated_at)"
				);
			}
		}

		$synced_at = '';
		if ( ! $dry ) {
			// Delete terms whose op_member_id is no longer in C.
			$existing_members = $wpdb->get_col(
				$wpdb->prepare( "SELECT op_member_id FROM {$t_terms} WHERE op_member_id > %d", 0 )
			);
			$stale = [];
			foreach ( is_array( $existing_members ) ? $existing_members : [] as $mid ) {
				$mid = (int) $mid;
				if ( ! isset( $seen_members[ $mid ] ) ) {
					$stale[] = $mid;
				}
			}
			foreach ( array_chunk( $stale, 500 ) as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t_terms} WHERE op_member_id IN ({$in})", ...$chunk ) );
			}

			// Delete older-order ridings no term points to (never delete 2023 ridings in A).
			$wpdb->query(
				$wpdb->prepare(
					"DELETE r FROM {$t_ridings} r
					 LEFT JOIN {$t_terms} t ON t.riding_id = r.id
					 WHERE r.rep_order != %d AND t.id IS NULL",
					self::CURRENT_ORDER
				)
			);

			$synced_at = gmdate( 'c' );
			update_option( 'pt_ridings_synced_at', $synced_at, false );
			$this->memo = [];
		}

		// Counts per order and vacant 2023 ridings.
		$ridings_by_order = [];
		$current_ridings  = [];
		foreach ( $ridings as $r ) {
			$ord                      = (int) $r['rep_order'];
			$ridings_by_order[ $ord ] = ( $ridings_by_order[ $ord ] ?? 0 ) + 1;
			if ( self::CURRENT_ORDER === $ord ) {
				$current_ridings[ (string) $r['code'] ] = (string) $r['name_en'];
			}
		}
		ksort( $ridings_by_order );
		ksort( $current_ridings );

		$vacant = [];
		if ( ! $dry ) {
			foreach ( $current_ridings as $code => $name ) {
				if ( 0 === $this->current_holder( $code ) ) {
					$vacant[] = [ 'code' => $code, 'name' => $name ];
				}
			}
		} else {
			$meta_held = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.meta_value
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
					 WHERE p.post_type = %s AND p.post_status = %s AND pm.meta_value != ''",
					'pt_riding_number',
					'member-parliament',
					'publish'
				)
			);
			$meta_held_set = array_fill_keys( array_map( 'strval', is_array( $meta_held ) ? $meta_held : [] ), true );
			foreach ( $current_ridings as $code => $name ) {
				if ( ! isset( $dry_held_2023[ $code ] ) && ! isset( $meta_held_set[ $code ] ) ) {
					$vacant[] = [ 'code' => $code, 'name' => $name ];
				}
			}
		}

		return [
			'dry'              => $dry,
			'ridings_by_order' => $ridings_by_order,
			'ridings_total'    => count( $ridings ),
			'terms'            => count( $parsed_terms ),
			'terms_linked'     => $terms_linked,
			'terms_sitting'    => $terms_sitting,
			'names_2013'       => $names_2013,
			'vacant'           => $vacant,
			'synced_at'        => $synced_at,
		];
	}

	/**
	 * Migrate draft member-parliament posts for former MPs to the public pt_former status.
	 *
	 * @return array<string,mixed>
	 */
	public function migrate_former( bool $dry = false ): array {
		$db         = publictech_db( Riding_Cache_Warmer::source_alias() );
		$candidates = $db->select(
			'SELECT DISTINCT p.id, p.name FROM op_core_politician p JOIN op_core_electedmember e ON e.politician_id = p.id'
		);
		$sitting_rows = $db->select( 'SELECT DISTINCT politician_id FROM op_core_electedmember WHERE end_date IS NULL' );
		$sitting_pols = [];
		foreach ( $sitting_rows as $sr ) {
			$sitting_pols[ (int) $sr['politician_id'] ] = true;
		}
		$end_rows   = $db->select(
			'SELECT politician_id, MAX(end_date) AS latest_end FROM op_core_electedmember WHERE end_date IS NOT NULL GROUP BY politician_id'
		);
		$latest_end = [];
		foreach ( $end_rows as $er ) {
			$latest_end[ (int) $er['politician_id'] ] = (string) $er['latest_end'];
		}

		$existing_posts = get_posts( [
			'post_type'      => 'member-parliament',
			'post_status'    => [ 'publish', self::STATUS_FORMER ],
			'posts_per_page' => -1,
		] );
		$existing_pols    = [];
		$published_titles = [];
		foreach ( $existing_posts as $ep ) {
			$ep_pol = (int) get_post_meta( $ep->ID, 'op_politician_id', true );
			if ( $ep_pol > 0 ) {
				$existing_pols[ $ep_pol ] = $ep->ID;
			}
			if ( 'publish' === $ep->post_status ) {
				$nt = self::normalize_person_name( (string) $ep->post_title );
				if ( '' !== $nt ) {
					$published_titles[ $nt ] = $ep->ID;
				}
			}
		}

		$drafts = get_posts( [
			'post_type'      => 'member-parliament',
			'post_status'    => 'draft',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		] );

		$counts = [
			'former'     => 0,
			'duplicate'  => 0,
			'sitting'    => 0,
			'unresolved' => 0,
		];
		$changed = [];
		$items   = [];

		foreach ( $drafts as $post ) {
			$post_id = (int) $post->ID;
			$title   = (string) $post->post_title;
			$pol_id  = (int) get_post_meta( $post_id, 'op_politician_id', true );
			$source  = '';

			if ( $pol_id > 0 ) {
				$source = 'meta';
			} else {
				$ext_id = trim( (string) get_post_meta( $post_id, 'external_mp_id', true ) );
				if ( preg_match( '/^MP\d+$/', $ext_id ) ) {
					try {
						$mp_rows = $db->select( 'SELECT op_politician_id FROM mp_persons WHERE ourcommons_id = ? LIMIT 1', [ $ext_id ] );
						if ( ! empty( $mp_rows[0]['op_politician_id'] ) ) {
							$pol_id = (int) $mp_rows[0]['op_politician_id'];
							$source = 'mp_persons';
						}
					} catch ( \Throwable $e ) {
						error_log( '[PublicTech] mp_persons lookup failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
					}
				}
				if ( $pol_id <= 0 ) {
					$matched = self::match_politician( $title, $candidates );
					if ( $matched > 0 ) {
						$pol_id = $matched;
						$source = 'name';
					}
				}
			}

			if ( $pol_id <= 0 ) {
				$outcome = 'unresolved';
			} elseif ( isset( $sitting_pols[ $pol_id ] ) ) {
				$outcome = 'sitting';
			} elseif ( isset( $existing_pols[ $pol_id ] ) || isset( $published_titles[ self::normalize_person_name( $title ) ] ) ) {
				$outcome = 'duplicate';
			} else {
				$outcome                  = 'former';
				$existing_pols[ $pol_id ] = $post_id;
				if ( ! $dry ) {
					if ( 'meta' !== $source ) {
						update_post_meta( $post_id, 'op_politician_id', $pol_id );
					}
					if ( '' === trim( (string) get_post_meta( $post_id, 'mp_term_end', true ) ) && ! empty( $latest_end[ $pol_id ] ) ) {
						update_post_meta( $post_id, 'mp_term_end', $latest_end[ $pol_id ] );
					}
					wp_update_post( [
						'ID'          => $post_id,
						'post_status' => self::STATUS_FORMER,
					] );
					$log_line = sprintf(
						'%s ridings migrate-former: draft to former (politician %d via %s)',
						gmdate( 'Y-m-d' ),
						$pol_id,
						$source
					);
					$prev_log = (string) get_post_meta( $post_id, 'pt_mp_sync_log', true );
					$new_log  = '' === trim( $prev_log ) ? $log_line : rtrim( $prev_log, "\r\n" ) . "\n" . $log_line;
					update_post_meta( $post_id, 'pt_mp_sync_log', $new_log );
					$changed[] = $post_id;
				}
			}

			++$counts[ $outcome ];
			$items[] = [
				'id'            => $post_id,
				'title'         => $title,
				'outcome'       => $outcome,
				'politician_id' => $pol_id,
				'source'        => $source,
			];
		}

		$record = [
			'at'      => gmdate( 'c' ),
			'dry'     => $dry,
			'counts'  => $counts,
			'changed' => $dry ? [] : $changed,
		];
		if ( ! $dry ) {
			// A dry run never overwrites the record of a real run (its 'changed' list is the rollback list).
			update_option( 'pt_former_migration', $record, false );
		}

		return [
			'at'      => $record['at'],
			'dry'     => $dry,
			'counts'  => $counts,
			'changed' => $record['changed'],
			'items'   => $items,
		];
	}

	/* ---------- WP-CLI handlers ---------- */

	public static function cli_sync( array $args, array $assoc ): void {
		$dry = isset( $assoc['dry-run'] );
		$res = self::instance()->sync( $dry );
		if ( isset( $res['error'] ) ) {
			\WP_CLI::error( (string) $res['error'] );
		}

		$prefix = $dry ? '[DRY RUN] ' : '';
		\WP_CLI::log( $prefix . 'Ridings per representation order:' );
		foreach ( (array) $res['ridings_by_order'] as $order => $n ) {
			\WP_CLI::log( sprintf( '  %d: %d', (int) $order, (int) $n ) );
		}
		\WP_CLI::log( sprintf(
			'%sTerms: %d total | %d linked to a post | %d sitting',
			$prefix,
			(int) $res['terms'],
			(int) $res['terms_linked'],
			(int) $res['terms_sitting']
		) );

		if ( isset( $res['names_2013'] ) && is_array( $res['names_2013'] ) ) {
			$n2013 = $res['names_2013'];
			\WP_CLI::log( sprintf(
				'%s2013 names: list=%d | name=%d | district=%d | op=%d',
				$prefix,
				(int) ( $n2013['list'] ?? 0 ),
				(int) ( $n2013['name'] ?? 0 ),
				(int) ( $n2013['district'] ?? 0 ),
				(int) ( $n2013['op'] ?? 0 )
			) );
		}

		$vacant = (array) ( $res['vacant'] ?? [] );
		\WP_CLI::log( sprintf( '%sVacant 2023 ridings: %d', $prefix, count( $vacant ) ) );
		foreach ( $vacant as $v ) {
			\WP_CLI::log( sprintf( '  %s %s', (string) $v['code'], (string) $v['name'] ) );
		}

		\WP_CLI::success( sprintf(
			'%sRidings sync complete (%d ridings, %d terms).',
			$prefix,
			(int) $res['ridings_total'],
			(int) $res['terms']
		) );
	}

	public static function cli_migrate_former( array $args, array $assoc ): void {
		$dry = isset( $assoc['dry-run'] );
		$res = self::instance()->migrate_former( $dry );

		foreach ( (array) $res['items'] as $item ) {
			\WP_CLI::log( sprintf(
				'  %d | %s | %s | politician=%d | source=%s',
				(int) $item['id'],
				(string) $item['title'],
				(string) $item['outcome'],
				(int) $item['politician_id'],
				'' !== (string) $item['source'] ? (string) $item['source'] : 'none'
			) );
		}

		$c = (array) $res['counts'];
		\WP_CLI::success( sprintf(
			'%sformer=%d | duplicate=%d | sitting=%d | unresolved=%d',
			$dry ? '[DRY RUN] ' : '',
			(int) ( $c['former'] ?? 0 ),
			(int) ( $c['duplicate'] ?? 0 ),
			(int) ( $c['sitting'] ?? 0 ),
			(int) ( $c['unresolved'] ?? 0 )
		) );
	}

	public static function cli_status( array $args, array $assoc ): void {
		$self = self::instance();
		global $wpdb;

		if ( ! $self->tables_exist() ) {
			\WP_CLI::log( 'Riding tables are not installed yet.' );
		} else {
			$t_r = $self->ridings_table();
			$t_t = $self->terms_table();

			$by_order = $wpdb->get_results(
				$wpdb->prepare( "SELECT rep_order, COUNT(*) AS n FROM {$t_r} WHERE rep_order > %d GROUP BY rep_order ORDER BY rep_order ASC", 0 ),
				ARRAY_A
			);
			\WP_CLI::log( 'Ridings per representation order:' );
			foreach ( is_array( $by_order ) ? $by_order : [] as $row ) {
				\WP_CLI::log( sprintf( '  %d: %d', (int) $row['rep_order'], (int) $row['n'] ) );
			}

			$t_total   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_t} WHERE id > %d", 0 ) );
			$t_linked  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_t} WHERE mp_post_id > %d", 0 ) );
			$t_sitting = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_t} WHERE end_date IS NULL AND id > %d", 0 ) );
			\WP_CLI::log( sprintf( 'Terms: %d total | %d linked | %d sitting', $t_total, $t_linked, $t_sitting ) );

			$r2023  = $wpdb->get_results(
				$wpdb->prepare( "SELECT code, name_en FROM {$t_r} WHERE rep_order = %d ORDER BY code ASC", self::CURRENT_ORDER ),
				ARRAY_A
			);
			$vacant = [];
			foreach ( is_array( $r2023 ) ? $r2023 : [] as $row ) {
				$code = (string) $row['code'];
				if ( 0 === $self->current_holder( $code ) ) {
					$vacant[] = [ 'code' => $code, 'name' => (string) $row['name_en'] ];
				}
			}
			\WP_CLI::log( sprintf( 'Vacant 2023 ridings: %d', count( $vacant ) ) );
			foreach ( $vacant as $v ) {
				\WP_CLI::log( sprintf( '  %s %s', $v['code'], $v['name'] ) );
			}
		}

		$synced_at = (string) get_option( 'pt_ridings_synced_at', '' );
		\WP_CLI::log( 'Last synced: ' . ( '' !== $synced_at ? $synced_at : 'never' ) );

		$post_counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_status, COUNT(*) AS n
				 FROM {$wpdb->posts}
				 WHERE post_type = %s AND post_status IN (%s, %s, %s)
				 GROUP BY post_status",
				'member-parliament',
				'publish',
				self::STATUS_FORMER,
				'draft'
			),
			ARRAY_A
		);
		$map = [ 'publish' => 0, self::STATUS_FORMER => 0, 'draft' => 0 ];
		foreach ( is_array( $post_counts ) ? $post_counts : [] as $pc ) {
			$map[ (string) $pc['post_status'] ] = (int) $pc['n'];
		}
		\WP_CLI::log( sprintf(
			'MP posts: publish=%d | %s=%d | draft=%d',
			$map['publish'],
			self::STATUS_FORMER,
			$map[ self::STATUS_FORMER ],
			$map['draft']
		) );
	}

	public static function cli_reports( array $args, array $assoc ): void {
		$self = self::instance();
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				 WHERE p.post_type = %s AND pm.meta_value = %s
				 ORDER BY p.ID ASC",
				'_wp_page_template',
				'page',
				'page-templates/template-riding-report.php'
			),
			ARRAY_A
		);

		$pages     = [];
		$published = 0;
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$pid    = (int) $row['ID'];
			$title  = (string) $row['post_title'];
			$status = (string) $row['post_status'];
			$code   = $self->resolve_report_page_code( $pid );
			$target = ( '' !== $code && null !== $self->get( $code ) ) ? self::url( $code ) : 'no redirect';

			if ( 'publish' === $status ) {
				++$published;
			}
			$pages[] = [
				'id'     => $pid,
				'title'  => $title,
				'status' => $status,
				'code'   => $code,
			];
			\WP_CLI::log( sprintf(
				'  %d | %s | %s | code=%s | %s',
				$pid,
				$title,
				$status,
				'' !== $code ? $code : 'none',
				$target
			) );
		}

		update_option( 'pt_riding_reports_record', [
			'at'        => gmdate( 'c' ),
			'count'     => count( $pages ),
			'published' => $published,
			'pages'     => $pages,
		], false );

		\WP_CLI::success( sprintf( '%d riding-report pages (%d published).', count( $pages ), $published ) );
	}

	/* ---------- internals ---------- */

	private function ridings_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_ridings';
	}

	private function terms_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_riding_terms';
	}

	private function tables_exist(): bool {
		if ( array_key_exists( '_tables_exist', $this->memo ) ) {
			return (bool) $this->memo['_tables_exist'];
		}
		global $wpdb;
		$t_r = $this->ridings_table();
		$t_t = $this->terms_table();
		$ok  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_r ) ) === $t_r )
			&& ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_t ) ) === $t_t );
		return $this->memo['_tables_exist'] = $ok;
	}

	/**
	 * Resolve a legacy template-riding-report.php page to a 5-digit riding code.
	 */
	private function resolve_report_page_code( int $page_id ): string {
		$num = trim( (string) get_post_meta( $page_id, 'pt_riding_number', true ) );
		if ( '' !== $num ) {
			return self::is_valid_code( $num ) ? $num : '';
		}
		$slug = trim( (string) get_post_meta( $page_id, 'pt_riding_slug', true ) );
		if ( '' !== $slug ) {
			if ( ! class_exists( Riding_Cache::class ) ) {
				return '';
			}
			$entry = Riding_Cache::instance()->directory_by_slug( $slug );
			$code  = trim( (string) ( $entry['number'] ?? '' ) );
			return self::is_valid_code( $code ) ? $code : '';
		}
		if ( class_exists( Riding_Cache::class ) ) {
			$entry = Riding_Cache::instance()->directory_by_slug( 'Thunder Bay–Rainy River' );
			$code  = trim( (string) ( $entry['number'] ?? '' ) );
			return self::is_valid_code( $code ) ? $code : '';
		}
		return '';
	}

	/**
	 * Shape one row of pt_riding_terms into the public contract format.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function shape_term( array $row ): array {
		$pid     = (int) ( $row['mp_post_id'] ?? 0 );
		$mp_name = '';
		$mp_url  = '';
		if ( $pid > 0 && in_array( get_post_status( $pid ), [ 'publish', self::STATUS_FORMER ], true ) ) {
			$mp_name = html_entity_decode( (string) get_the_title( $pid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$mp_url  = (string) get_permalink( $pid );
		}
		return [
			'code'        => (string) ( $row['code'] ?? '' ),
			'rep_order'   => (int) ( $row['rep_order'] ?? 0 ),
			'riding_name' => (string) ( $row['riding_name'] ?? '' ),
			'province'    => (string) ( $row['province'] ?? '' ),
			'party'       => (string) ( $row['party'] ?? '' ),
			'start_date'  => (string) ( $row['start_date'] ?? '' ),
			'end_date'    => null !== ( $row['end_date'] ?? null ) ? (string) $row['end_date'] : '',
			'riding_id'   => (int) ( $row['riding_id'] ?? 0 ),
			'mp_post_id'  => $pid,
			'mp_name'     => $mp_name,
			'mp_url'      => $mp_url,
		];
	}

	/**
	 * Build the stats payload (grants + lmia) for a 2023 riding.
	 *
	 * @return array{grants:?array<string,mixed>,lmia:?array<string,mixed>}
	 */
	private function build_stats( string $code ): array {
		$grants = null;
		if ( class_exists( Riding_Cache::class ) ) {
			try {
				$rc = Riding_Cache::instance()->report_by_number( $code );
				if ( is_array( $rc ) && isset( $rc['totals'] ) && is_array( $rc['totals'] ) ) {
					$grants = [
						'total_value'     => (float) ( $rc['totals']['total_value'] ?? 0 ),
						'agreement_count' => (int) ( $rc['totals']['agreement_count'] ?? 0 ),
						'first_year'      => (int) ( $rc['totals']['first_year'] ?? 0 ),
						'last_year'       => (int) ( $rc['totals']['last_year'] ?? 0 ),
						'generated_at'    => (string) ( $rc['generated_at'] ?? '' ),
					];
				}
			} catch ( \Throwable $e ) {
				$grants = null;
			}
		}

		$lmia = null;
		if ( class_exists( Lmia_Pages::class ) ) {
			try {
				$lr = Lmia_Pages::instance()->riding( $code );
				if ( is_array( $lr ) ) {
					$by_year     = isset( $lr['by_year'] ) && is_array( $lr['by_year'] ) ? $lr['by_year'] : [];
					$full_years  = isset( $lr['full_years'] ) && is_array( $lr['full_years'] ) ? array_map( 'intval', $lr['full_years'] ) : [];
					$latest_year = 0;
					if ( $full_years ) {
						$latest_year = max( $full_years );
					} elseif ( $by_year ) {
						$latest_year = max( array_map( 'intval', array_keys( $by_year ) ) );
					}
					$latest_approved = 0;
					if ( $latest_year > 0 ) {
						$yr_row = $by_year[ (string) $latest_year ] ?? ( $by_year[ $latest_year ] ?? null );
						if ( is_array( $yr_row ) ) {
							$latest_approved = (int) ( $yr_row['approved'] ?? ( $yr_row[0] ?? 0 ) );
						}
					}
					$lmia = [
						'approved'        => (int) ( $lr['approved'] ?? 0 ),
						'latest_year'     => $latest_year,
						'latest_approved' => $latest_approved,
						'generated_at'    => (string) ( $lr['generated_at'] ?? '' ),
					];
				}
			} catch ( \Throwable $e ) {
				$lmia = null;
			}
		}

		return [
			'grants' => $grants,
			'lmia'   => $lmia,
		];
	}

	private function format_edid( mixed $edid ): string {
		if ( null === $edid || '' === $edid ) {
			return '';
		}
		$n = (int) $edid;
		if ( $n <= 0 ) {
			return '';
		}
		$code = str_pad( (string) $n, 5, '0', STR_PAD_LEFT );
		return self::is_valid_code( $code ) ? $code : '';
	}
}
