<?php
/**
 * Permanent shareable query pages (/q/<code>/).
 *
 * Signed-in users can snapshot an AI search answer, plain-English search result,
 * Query Builder result or saved user chart into an immutable public page with
 * its data, charts, attribution ("Shared by <name>"), CSV download, social card
 * metadata and an option to re-run against current data.
 *
 * Every snapshot is built server-side from the stored answer, cache, or a fresh
 * query; rows, titles and SQL sent by the browser are never trusted.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Shared_Queries {

	public const QV              = 'pt_q_code';
	public const INLINE_ROWS     = 500;
	public const MAX_ROWS        = 5000;
	public const DIR             = 'pt-q';
	public const RERUN_PER_HOUR  = 30;
	public const SHARES_PER_HOUR = 30;
	public const CONSENT_META    = 'pt_share_name_consent';

	private const DB_OPTION       = 'pt_shared_queries_db';
	private const DB_VERSION      = '1';
	private const REWRITE_OPTION  = 'pt_q_rewrite_v';
	private const REWRITE_VERSION = '1';
	private const VALID_KINDS     = [ 'ai', 'nlp', 'qb', 'chart' ];
	private const VALID_STATUSES  = [ 'live', 'unshared', 'removed' ];

	private static ?self $instance = null;

	/** @var array<string,mixed>|null */
	private ?array $current_memo = null;
	private bool $current_loaded = false;
	private bool $view_counted   = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'init', [ $this, 'on_init' ] );
		add_action( 'admin_init', [ self::class, 'install' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'template_redirect', [ $this, 'handle_request' ], 0 );
		add_filter( 'template_include', [ $this, 'template' ] );
		add_filter( 'document_title_parts', [ $this, 'title' ] );
		add_action( 'wp_head', [ $this, 'head' ], 1 );
		add_filter( 'redirect_canonical', [ $this, 'no_canonical_guess' ] );
		add_filter( 'publictech_gate_is_data_page', [ $this, 'gate_is_data_page' ] );
		add_filter( 'publictech_gate_never_block', [ $this, 'gate_never_block' ] );
		add_filter( 'publictech_nc_page_key', [ $this, 'nc_page_key' ] );
		add_filter( 'publictech_force_assets', [ $this, 'force_assets' ] );
		add_filter( 'publictech_force_billboard', [ $this, 'force_assets' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_q_share' ] );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_shared_queries';
	}

	/**
	 * Create or upgrade {prefix}pt_shared_queries.
	 */
	public static function install(): void {
		global $wpdb;
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			code CHAR(10) NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			sharer_name VARCHAR(100) NOT NULL DEFAULT '',
			kind VARCHAR(8) NOT NULL,
			title VARCHAR(200) NOT NULL DEFAULT '',
			question TEXT NULL,
			answer TEXT NULL,
			caveats TEXT NULL,
			columns TEXT NULL,
			sql_text MEDIUMTEXT NULL,
			spec TEXT NULL,
			charts TEXT NULL,
			fields TEXT NOT NULL,
			`rows` LONGTEXT NULL,
			rows_file VARCHAR(64) NOT NULL DEFAULT '',
			row_count INT UNSIGNED NOT NULL DEFAULT 0,
			row_limit INT UNSIGNED NOT NULL DEFAULT 0,
			refs TEXT NOT NULL,
			versions TEXT NOT NULL,
			nc_scope VARCHAR(8) NOT NULL DEFAULT '',
			nc_sources TEXT NULL,
			cache_kind VARCHAR(8) NOT NULL DEFAULT '',
			cache_key CHAR(40) NOT NULL DEFAULT '',
			share_code CHAR(8) NOT NULL DEFAULT '',
			indexable TINYINT(1) NOT NULL DEFAULT 1,
			status VARCHAR(12) NOT NULL DEFAULT 'live',
			removed_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			removed_reason VARCHAR(255) NOT NULL DEFAULT '',
			views INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			KEY user (user_id),
			KEY status (status)
		) {$wpdb->get_charset_collate()};" );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/* ───────────────────────── pure static helpers ───────────────────────── */

	/** Generate a 10-character base62 random code. */
	public static function new_code(): string {
		$chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
		$max   = strlen( $chars ) - 1;
		$out   = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$out .= $chars[ random_int( 0, $max ) ];
		}
		return $out;
	}

	/** Validate a 10-character base62 query code. */
	public static function is_code( string $code ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9]{10}\z/', $code );
	}

	/** Canonical URL of a shared query page. */
	public static function url( string $code ): string {
		return home_url( '/q/' . $code . '/' );
	}

	/**
	 * Validate a public display name for shared query attribution.
	 * 2 to 60 chars after trim, not equal to the login or email, no '@', no URL,
	 * letters/numbers/spaces and . ' - only, and at least one letter or number.
	 */
	public static function valid_display_name( string $name, string $login, string $email ): bool {
		$name = trim( $name );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $name, 'UTF-8' ) : strlen( $name );
		if ( $len < 2 || $len > 60 ) {
			return false;
		}
		if ( str_contains( $name, '@' ) ) {
			return false;
		}
		$lower       = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		$login_lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $login ), 'UTF-8' ) : strtolower( trim( $login ) );
		$email_lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $email ), 'UTF-8' ) : strtolower( trim( $email ) );
		if ( '' !== $login_lower && $lower === $login_lower ) {
			return false;
		}
		if ( '' !== $email_lower && $lower === $email_lower ) {
			return false;
		}
		if ( preg_match( '#https?://|ftp://|\bwww\.#i', $name ) ) {
			return false;
		}
		if ( preg_match( '/[a-z0-9\-]\.(?:com|ca|org|net|gov|edu|io|co|me|info|biz|tv|uk|us|fr|de|ai|app|dev|xyz|news|tk|gg|ly|to|gc)\b/i', $name ) ) {
			return false;
		}
		if ( ! preg_match( "/^[\p{L}\p{N} .'-]+\z/u", $name ) ) {
			return false;
		}
		if ( ! preg_match( '/[\p{L}\p{N}]/u', $name ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Map a list of "alias.table" refs to non-commercial publisher keys from Access_Tiers::NC_SOURCES,
	 * deduplicated and ordered as NC_SOURCES.
	 *
	 * @param array<int,string> $refs
	 * @return array<int,string>
	 */
	public static function nc_sources_for( array $refs ): array {
		$found = [];
		foreach ( $refs as $raw ) {
			$ref = trim( (string) $raw );
			if ( '' === $ref ) {
				continue;
			}
			$last = strrpos( $ref, '.' );
			if ( false !== $last && $last > 0 ) {
				$alias = strtolower( substr( $ref, 0, $last ) );
				$table = strtolower( trim( substr( $ref, $last + 1 ), '` ' ) );
			} else {
				$alias = '';
				$table = strtolower( trim( ltrim( $ref, '.' ), '` ' ) );
			}

			if ( in_array( $alias, [ 'pt-bills', 'govdata_bills', 'bills' ], true ) ) {
				$found['commons'] = true;
				$found['parl']    = true;
				continue;
			}
			if ( '' === $table ) {
				continue;
			}

			if ( preg_match( '/^(?:op|parl|hoc|mp)_\w+\z/', $table ) || 'mps' === $table ) {
				$found['commons'] = true;
				$found['parl']    = true;
			} elseif ( preg_match( '/^irb_\w+\z/', $table ) ) {
				$found['irb'] = true;
			} elseif ( str_starts_with( $table, 'imm_asylum' ) ) {
				$found['ircc_web'] = true;
				$found['irb']      = true;
				$found['cbsa']     = true;
			} elseif ( 'imm_ee_draws' === $table ) {
				$found['ircc_web'] = true;
			} elseif ( 'imm_bill_tags' === $table ) {
				$found['parl'] = true;
			} elseif ( 'imm_report' === $table || 'cty_report' === $table ) {
				$found['irb']     = true;
				$found['commons'] = true;
				$found['parl']    = true;
			} elseif ( str_starts_with( $table, 'lmia_noncompliant' ) ) {
				$found['ircc_web'] = true;
			}
		}

		if ( ! $found ) {
			return [];
		}
		$order = class_exists( Access_Tiers::class )
			? array_keys( Access_Tiers::NC_SOURCES )
			: [ 'commons', 'parl', 'irb', 'ircc_web', 'cbsa' ];
		$out = [];
		foreach ( $order as $key ) {
			if ( isset( $found[ $key ] ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Split a capped snapshot's rows into the inline slice and whether the full set
	 * must also be stored in the gzip file.
	 *
	 * @param array<int,mixed> $rows
	 * @return array{inline:array<int,mixed>,rest:bool}
	 */
	public static function split_rows( array $rows ): array {
		$capped = array_values( array_slice( $rows, 0, self::MAX_ROWS ) );
		return [
			'inline' => array_slice( $capped, 0, self::INLINE_ROWS ),
			'rest'   => count( $capped ) > self::INLINE_ROWS,
		];
	}

	/** Replace em and en dashes in generated copy. */
	public static function no_dashes( string $text ): string {
		$text = str_replace( [ " \u{2014} ", " \u{2013} " ], ', ', $text );
		$text = str_replace( [ "\u{2014}", "\u{2013}" ], ', ', $text );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/* ───────────────────────── WordPress routing & hooks ───────────────────────── */

	public function on_init(): void {
		add_rewrite_rule( '^q/([A-Za-z0-9]{10})/?$', 'index.php?' . self::QV . '=$matches[1]', 'top' );
		if ( get_option( self::REWRITE_OPTION ) !== self::REWRITE_VERSION ) {
			add_action( 'wp_loaded', static function (): void {
				flush_rewrite_rules( false );
				update_option( self::REWRITE_OPTION, self::REWRITE_VERSION, false );
			} );
		}
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = self::QV;
		return $vars;
	}

	public function request_code(): string {
		$raw = (string) get_query_var( self::QV );
		return self::is_code( $raw ) ? $raw : '';
	}

	/**
	 * Set 404 for unknown codes, 410 for unshared/removed records, and count one view for live pages.
	 * Runs at template_redirect priority 0 (before Access_Gate at priority 1).
	 */
	public function handle_request(): void {
		$raw = (string) get_query_var( self::QV );
		if ( '' === $raw ) {
			return;
		}
		$rec = $this->current();
		if ( null === $rec ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		if ( 'live' !== $rec['status'] ) {
			status_header( 410 );
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
			return;
		}
		if ( ! $this->view_counted && ! Share_Cards::is_preview_bot() ) {
			$this->view_counted = true;
			global $wpdb;
			$t = self::table();
			$wpdb->query(
				$wpdb->prepare( "UPDATE {$t} SET views = views + 1 WHERE id = %d", (int) $rec['id'] ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			if ( is_array( $this->current_memo ) ) {
				$this->current_memo['views'] = (int) $this->current_memo['views'] + 1;
			}
		}
	}

	public function template( string $template ): string {
		if ( null !== $this->current() ) {
			return locate_template( 'shared-query.php' ) ?: $template;
		}
		return $template;
	}

	public function title( array $parts ): array {
		$rec = $this->current();
		if ( null === $rec ) {
			return $parts;
		}
		if ( 'live' !== $rec['status'] ) {
			$parts['title'] = 'unshared' === $rec['status']
				? __( 'Query unshared', 'publictech-core' )
				: __( 'Query removed', 'publictech-core' );
			return $parts;
		}
		if ( '' !== (string) $rec['title'] ) {
			$parts['title'] = (string) $rec['title'];
		}
		return $parts;
	}

	public function head(): void {
		$rec = $this->current();
		if ( null === $rec ) {
			return;
		}
		if ( 'live' !== $rec['status'] || empty( $rec['indexable'] ) ) {
			echo '<meta name="robots" content="noindex, nofollow">' . "\n";
		}
		if ( 'live' !== $rec['status'] ) {
			return;
		}
		$title = (string) $rec['title'];
		$desc  = $this->meta_description( $rec );
		$url   = (string) $rec['url'];
		$image = (string) $rec['image'];
		$w     = (int) ( $rec['image_width'] ?? 2400 );
		$h     = (int) ( $rec['image_height'] ?? 1260 );

		echo '<link rel="canonical" href="' . esc_url( $url ) . '">' . "\n";
		echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
		echo '<meta property="og:type" content="article">' . "\n";
		echo '<meta property="og:site_name" content="govdata.ca">' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( $title ) . '">' . "\n";
		echo '<meta property="og:description" content="' . esc_attr( $desc ) . '">' . "\n";
		echo '<meta property="og:url" content="' . esc_url( $url ) . '">' . "\n";
		echo '<meta property="og:image" content="' . esc_url( $image ) . '">' . "\n";
		echo '<meta property="og:image:width" content="' . esc_attr( (string) $w ) . '">' . "\n";
		echo '<meta property="og:image:height" content="' . esc_attr( (string) $h ) . '">' . "\n";
		echo '<meta property="og:image:alt" content="' . esc_attr( $title ) . '">' . "\n";
		echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
		echo '<meta name="twitter:title" content="' . esc_attr( $title ) . '">' . "\n";
		echo '<meta name="twitter:description" content="' . esc_attr( $desc ) . '">' . "\n";
		echo '<meta name="twitter:image" content="' . esc_url( $image ) . '">' . "\n";
	}

	public function no_canonical_guess( $url ) {
		return '' !== (string) get_query_var( self::QV ) ? false : $url;
	}

	public function gate_is_data_page( bool $is ): bool {
		$rec = $this->current();
		return ( null !== $rec && 'live' === $rec['status'] ) ? true : $is;
	}

	public function gate_never_block( bool $never ): bool {
		return null !== $this->current() ? true : $never;
	}

	public function nc_page_key( $key ) {
		$rec = $this->current();
		if ( null !== $rec ) {
			return ( 'live' === $rec['status'] && '' !== (string) $rec['nc_scope'] ) ? 'shared' : '';
		}
		return $key;
	}

	public function force_assets( bool $force ): bool {
		$rec = $this->current();
		return $force || ( null !== $rec && 'live' === $rec['status'] );
	}

	/** Enqueue q-share.js for signed-in users on every front-end page. */
	public function enqueue_q_share(): void {
		if ( ! is_user_logged_in() || is_admin() ) {
			return;
		}
		$file = trailingslashit( get_stylesheet_directory() ) . 'assets/js/q-share.js';
		if ( ! file_exists( $file ) ) {
			return;
		}
		$url = trailingslashit( get_stylesheet_directory_uri() ) . 'assets/js/q-share.js';
		wp_enqueue_script( 'pt-q-share', $url, [], (string) filemtime( $file ), true );
		wp_add_inline_script(
			'pt-q-share',
			'window.PT_Q=' . wp_json_encode( [
				'rest'  => untrailingslashit( esc_url_raw( rest_url( PUBLICTECH_CORE_REST_NS ) ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'  => [
					'share_title'     => __( 'Share this query', 'publictech-core' ),
					'indexable_label' => __( 'Let search engines list this page', 'publictech-core' ),
					'create_btn'      => __( 'Create shareable page', 'publictech-core' ),
					'creating'        => __( 'Creating link...', 'publictech-core' ),
					'consent_prompt'  => __( 'Your page will say: Shared by %s.', 'publictech-core' ),
					'name_label'      => __( 'Public display name', 'publictech-core' ),
					'name_help'       => __( 'Use 2 to 60 characters: letters, numbers, spaces, periods, apostrophes and hyphens. Cannot be your username, email or a link.', 'publictech-core' ),
					'use_name_btn'    => __( 'Use this name', 'publictech-core' ),
					'copy_btn'        => __( 'Copy link', 'publictech-core' ),
					'copied'          => __( 'Copied', 'publictech-core' ),
					'open_page'       => __( 'Open shared page', 'publictech-core' ),
					'close'           => __( 'Close', 'publictech-core' ),
					'error'           => __( 'Could not create the shareable page. Please try again.', 'publictech-core' ),
				],
			] ) . ';',
			'before'
		);
	}

	/**
	 * Memoized record for the current /q/<code>/ request, with JSON fields decoded,
	 * inline rows only (the template never reads the gzip file), plus csv_url,
	 * share_url, image, image_width, image_height, as_of, is_owner and can_remove.
	 *
	 * @return array<string,mixed>|null
	 */
	public function current(): ?array {
		if ( $this->current_loaded ) {
			return $this->current_memo;
		}
		$this->current_loaded = true;
		$code = $this->request_code();
		if ( '' === $code ) {
			return $this->current_memo = null;
		}
		$row = $this->row_by_code( $code );
		if ( null === $row ) {
			return $this->current_memo = null;
		}

		$uid        = get_current_user_id();
		$is_owner   = $uid > 0 && $uid === (int) $row['user_id'];
		$can_remove = current_user_can( 'moderate_comments' );
		$status     = (string) $row['status'];

		if ( 'live' !== $status ) {
			return $this->current_memo = [
				'id'             => (int) $row['id'],
				'code'           => $code,
				'user_id'        => (int) $row['user_id'],
				'sharer_name'    => '',
				'kind'           => (string) $row['kind'],
				'title'          => '',
				'question'       => '',
				'answer'         => '',
				'caveats'        => [],
				'columns'        => [],
				'sql_text'       => '',
				'spec'           => null,
				'charts'         => [],
				'fields'         => [],
				'rows'           => [],
				'row_count'      => 0,
				'row_limit'      => 0,
				'refs'           => [],
				'versions'       => [],
				'nc_scope'       => '',
				'nc_sources'     => [],
				'indexable'      => false,
				'status'         => $status,
				'removed_reason' => (string) $row['removed_reason'],
				'views'          => (int) $row['views'],
				'created_at'     => (string) $row['created_at'],
				'updated_at'     => (string) $row['updated_at'],
				'url'            => self::url( $code ),
				'csv_url'        => '',
				'share_url'      => '',
				'image'          => Share_Cards::default_image(),
				'image_width'    => 2400,
				'image_height'   => 1260,
				'as_of'          => '',
				'is_owner'       => $is_owner,
				'can_remove'     => $can_remove,
			];
		}

		$caveats    = self::decode_array( (string) ( $row['caveats'] ?? '' ) );
		$columns    = self::decode_array( (string) ( $row['columns'] ?? '' ) );
		$spec       = self::decode_nullable_array( (string) ( $row['spec'] ?? '' ) );
		$charts     = self::decode_array( (string) ( $row['charts'] ?? '' ) );
		$fields     = array_values( array_map( 'strval', self::decode_array( (string) ( $row['fields'] ?? '' ) ) ) );
		$rows       = self::decode_array( (string) ( $row['rows'] ?? '' ) );
		$refs       = array_values( array_map( 'strval', self::decode_array( (string) ( $row['refs'] ?? '' ) ) ) );
		$versions   = self::decode_array( (string) ( $row['versions'] ?? '' ) );
		$nc_sources = array_values( array_map( 'strval', self::decode_array( (string) ( $row['nc_sources'] ?? '' ) ) ) );

		$as_of = ( $versions && class_exists( Data_Versions::class ) ) ? Data_Versions::as_of( $versions ) : '';
		if ( '' === $as_of ) {
			$fallback_dt = ( 'chart' === (string) $row['kind'] && is_array( $spec ) && ! empty( $spec['chart_modified'] ) )
				? (string) $spec['chart_modified']
				: (string) $row['created_at'];
			$as_of = self::format_utc_date( $fallback_dt );
		}

		$title      = (string) $row['title'];
		$has_chart  = ! empty( $charts );
		$card_key   = $has_chart ? 'q-chart' : 'q-table';
		$card_kind  = $has_chart ? 'chart' : 'table';
		$card       = Share_Cards::instance()->card_for(
			'/q/' . $code . '/',
			$card_key,
			$card_kind,
			$title,
			$title,
			Share_Cards::is_preview_bot()
		);
		$share_code = '' !== (string) $row['share_code'] ? (string) $row['share_code'] : (string) ( $card['code'] ?? '' );
		$share_url  = '' !== $share_code ? Share_Cards::share_url( $share_code ) : self::url( $code );

		return $this->current_memo = [
			'id'             => (int) $row['id'],
			'code'           => $code,
			'user_id'        => (int) $row['user_id'],
			'sharer_name'    => (string) $row['sharer_name'],
			'kind'           => (string) $row['kind'],
			'title'          => $title,
			'question'       => (string) ( $row['question'] ?? '' ),
			'answer'         => (string) ( $row['answer'] ?? '' ),
			'caveats'        => array_values( array_map( 'strval', $caveats ) ),
			'columns'        => $columns,
			'sql_text'       => (string) ( $row['sql_text'] ?? '' ),
			'spec'           => $spec,
			'charts'         => $charts,
			'fields'         => $fields,
			'rows'           => $rows,
			'row_count'      => (int) $row['row_count'],
			'row_limit'      => (int) $row['row_limit'],
			'refs'           => $refs,
			'versions'       => $versions,
			'nc_scope'       => (string) $row['nc_scope'],
			'nc_sources'     => $nc_sources,
			'share_code'     => $share_code,
			'indexable'      => ! empty( $row['indexable'] ),
			'status'         => $status,
			'removed_reason' => (string) $row['removed_reason'],
			'views'          => (int) $row['views'],
			'created_at'     => (string) $row['created_at'],
			'updated_at'     => (string) $row['updated_at'],
			'url'            => self::url( $code ),
			'csv_url'        => rest_url( PUBLICTECH_CORE_REST_NS . '/q/' . $code . '/csv' ),
			'share_url'      => $share_url,
			'image'          => (string) ( $card['image'] ?? Share_Cards::default_image() ),
			'image_width'    => (int) ( $card['width'] ?? 2400 ),
			'image_height'   => (int) ( $card['height'] ?? 1260 ),
			'as_of'          => $as_of,
			'is_owner'       => $is_owner,
			'can_remove'     => $can_remove,
		];
	}

	/* ───────────────────────── REST routes ───────────────────────── */

	public function register_routes(): void {
		$ns = PUBLICTECH_CORE_REST_NS;

		register_rest_route( $ns, '/q', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => [ $this, 'require_auth_nonce' ],
			'callback'            => [ $this, 'create' ],
		] );

		register_rest_route( $ns, '/q/consent', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => [ $this, 'require_auth_nonce' ],
			'callback'            => [ $this, 'consent' ],
		] );

		register_rest_route( $ns, '/q/mine', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => static fn() => is_user_logged_in(),
			'callback'            => [ $this, 'mine' ],
		] );

		register_rest_route( $ns, '/q/(?P<code>[A-Za-z0-9]{10})/unshare', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => [ $this, 'require_owner' ],
			'callback'            => [ $this, 'unshare' ],
		] );

		register_rest_route( $ns, '/q/(?P<code>[A-Za-z0-9]{10})/remove', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => [ $this, 'require_moderator' ],
			'callback'            => [ $this, 'remove' ],
		] );

		register_rest_route( $ns, '/q/(?P<code>[A-Za-z0-9]{10})/indexable', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => [ $this, 'require_owner' ],
			'callback'            => [ $this, 'set_indexable' ],
		] );

		register_rest_route( $ns, '/q/(?P<code>[A-Za-z0-9]{10})/rerun', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => [ $this, 'require_auth_nonce' ],
			'callback'            => [ $this, 'rerun' ],
		] );

		register_rest_route( $ns, '/q/(?P<code>[A-Za-z0-9]{10})/csv', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'csv' ],
		] );
	}

	/* ---------- permission callbacks ---------- */

	public function require_auth_nonce( \WP_REST_Request $req ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'pt_q_auth', __( 'Sign in to continue.', 'publictech-core' ), [ 'status' => 401 ] );
		}
		$nonce = (string) ( $req->get_header( 'X-WP-Nonce' ) ?: $req->get_param( '_wpnonce' ) );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'pt_q_nonce', __( 'Invalid or missing security token.', 'publictech-core' ), [ 'status' => 403 ] );
		}
		return true;
	}

	public function require_owner( \WP_REST_Request $req ): bool|\WP_Error {
		$auth = $this->require_auth_nonce( $req );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$row = $this->row_by_code( (string) $req['code'] );
		if ( null === $row ) {
			return new \WP_Error( 'pt_q_not_found', __( 'Shared query not found.', 'publictech-core' ), [ 'status' => 404 ] );
		}
		if ( (int) $row['user_id'] !== get_current_user_id() ) {
			return new \WP_Error( 'pt_q_forbidden', __( 'Only the person who shared this query can change it.', 'publictech-core' ), [ 'status' => 403 ] );
		}
		return true;
	}

	public function require_moderator( \WP_REST_Request $req ): bool|\WP_Error {
		$auth = $this->require_auth_nonce( $req );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		if ( ! current_user_can( 'moderate_comments' ) ) {
			return new \WP_Error( 'pt_q_forbidden', __( 'You do not have permission to remove shared queries.', 'publictech-core' ), [ 'status' => 403 ] );
		}
		return true;
	}

	/* ---------- REST handlers ---------- */

	/** POST /q/consent { display_name } */
	public function consent( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$uid  = get_current_user_id();
		$user = get_userdata( $uid );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error( 'pt_q_auth', __( 'Sign in to continue.', 'publictech-core' ), [ 'status' => 401 ] );
		}
		$body = (array) $req->get_json_params();
		$name = trim( sanitize_text_field( (string) ( $body['display_name'] ?? '' ) ) );
		if ( ! self::valid_display_name( $name, (string) $user->user_login, (string) $user->user_email ) ) {
			return new \WP_Error(
				'pt_q_bad_name',
				__( 'Choose a public display name of 2 to 60 characters using letters, numbers, spaces, periods, apostrophes or hyphens. It cannot be your username, email address or a web link.', 'publictech-core' ),
				[ 'status' => 400 ]
			);
		}
		$updated = wp_update_user( [
			'ID'           => $uid,
			'display_name' => $name,
		] );
		if ( is_wp_error( $updated ) ) {
			return new \WP_Error( 'pt_q_name_failed', __( 'Could not update your display name.', 'publictech-core' ), [ 'status' => 500 ] );
		}
		update_user_meta( $uid, self::CONSENT_META, [
			'name' => $name,
			'at'   => gmdate( 'c' ),
		] );
		return new \WP_REST_Response( [
			'ok'           => true,
			'display_name' => $name,
		], 200 );
	}

	/** POST /q { source, ...source fields, indexable } */
	public function create( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$uid  = get_current_user_id();
		$user = get_userdata( $uid );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error( 'pt_q_auth', __( 'Sign in to continue.', 'publictech-core' ), [ 'status' => 401 ] );
		}
		if ( self::needs_consent( $user ) ) {
			return new \WP_REST_Response( [
				'needs_consent' => true,
				'display_name'  => (string) $user->display_name,
			], 200 );
		}

		$body   = (array) $req->get_json_params();
		$source = sanitize_key( (string) ( $body['source'] ?? '' ) );
		if ( ! in_array( $source, self::VALID_KINDS, true ) ) {
			return new \WP_Error( 'pt_q_bad_source', __( 'Unknown share source.', 'publictech-core' ), [ 'status' => 400 ] );
		}

		if ( ! self::allow_rate( 'create', $uid, self::SHARES_PER_HOUR ) ) {
			return new \WP_Error( 'pt_q_rate_limited', __( 'You have created too many shared pages in the past hour. Try again later.', 'publictech-core' ), [ 'status' => 429 ] );
		}

		$indexable = array_key_exists( 'indexable', $body ) ? (bool) $body['indexable'] : true;
		$snap      = match ( $source ) {
			'ai'    => $this->snapshot_ai( $body ),
			'nlp'   => $this->snapshot_nlp( $body ),
			'qb'    => $this->snapshot_qb( $body, $uid ),
			'chart' => $this->snapshot_chart( $body, $uid ),
		};
		if ( is_wp_error( $snap ) ) {
			return $snap;
		}

		$all_rows    = array_values( array_slice( (array) ( $snap['rows'] ?? [] ), 0, self::MAX_ROWS ) );
		$row_count   = count( $all_rows );
		$split       = self::split_rows( $all_rows );
		$inline_rows = $split['inline'];
		$needs_file  = $split['rest'];

		$refs     = array_values( array_unique( array_filter( array_map( 'strval', (array) ( $snap['refs'] ?? [] ) ) ) ) );
		$versions = ( $refs && class_exists( Data_Versions::class ) ) ? Data_Versions::versions_for( $refs ) : [];

		$nc_tables  = self::refs_to_nc_tables( $refs );
		$nc_scope   = ( $nc_tables && class_exists( AI_Search::class ) ) ? AI_Search::nc_scope( $nc_tables ) : '';
		$nc_sources = '' !== $nc_scope ? self::nc_sources_for( $refs ) : [];

		$title      = mb_substr( trim( sanitize_text_field( (string) ( $snap['title'] ?? '' ) ) ), 0, 200 );
		$charts     = (array) ( $snap['charts'] ?? [] );
		$fields     = array_values( array_map( 'strval', (array) ( $snap['fields'] ?? [] ) ) );
		$cache_kind = (string) ( $snap['cache_kind'] ?? '' );
		$cache_key  = (string) ( $snap['cache_key'] ?? '' );
		$now        = gmdate( 'Y-m-d H:i:s' );

		self::install();
		global $wpdb;
		$t    = self::table();
		$code = '';
		$id   = 0;

		for ( $try = 0; $try < 5; $try++ ) {
			$cand = self::new_code();
			$ok   = $wpdb->insert(
				$t,
				[
					'code'           => $cand,
					'user_id'        => $uid,
					'sharer_name'    => mb_substr( trim( (string) $user->display_name ), 0, 100 ),
					'kind'           => $source,
					'title'          => $title,
					'question'       => null !== ( $snap['question'] ?? null ) ? (string) $snap['question'] : null,
					'answer'         => null !== ( $snap['answer'] ?? null ) ? (string) $snap['answer'] : null,
					'caveats'        => ! empty( $snap['caveats'] ) ? (string) wp_json_encode( array_values( (array) $snap['caveats'] ) ) : null,
					'columns'        => ! empty( $snap['columns'] ) ? (string) wp_json_encode( $snap['columns'] ) : null,
					'sql_text'       => null !== ( $snap['sql_text'] ?? null ) ? (string) $snap['sql_text'] : null,
					'spec'           => null !== ( $snap['spec'] ?? null ) ? (string) wp_json_encode( $snap['spec'] ) : null,
					'charts'         => ! empty( $charts ) ? (string) wp_json_encode( $charts ) : null,
					'fields'         => (string) wp_json_encode( $fields ),
					'rows'           => (string) wp_json_encode( $inline_rows ),
					'rows_file'      => '',
					'row_count'      => $row_count,
					'row_limit'      => max( 0, (int) ( $snap['row_limit'] ?? 0 ) ),
					'refs'           => (string) wp_json_encode( $refs ),
					'versions'       => (string) wp_json_encode( $versions ),
					'nc_scope'       => $nc_scope,
					'nc_sources'     => ! empty( $nc_sources ) ? (string) wp_json_encode( $nc_sources ) : null,
					'cache_kind'     => $cache_kind,
					'cache_key'      => $cache_key,
					'share_code'     => '',
					'indexable'      => $indexable ? 1 : 0,
					'status'         => 'live',
					'removed_by'     => 0,
					'removed_reason' => '',
					'views'          => 0,
					'created_at'     => $now,
					'updated_at'     => $now,
				]
			);
			if ( $ok ) {
				$code = $cand;
				$id   = (int) $wpdb->insert_id;
				break;
			}
		}

		if ( '' === $code || $id <= 0 ) {
			return new \WP_Error( 'pt_q_save_failed', __( 'Could not save the shared query.', 'publictech-core' ), [ 'status' => 500 ] );
		}

		$patch = [];
		if ( $needs_file ) {
			$file = $this->write_rows_file( $code, $all_rows );
			if ( is_wp_error( $file ) ) {
				$wpdb->delete( $t, [ 'id' => $id ], [ '%d' ] );
				return $file;
			}
			$patch['rows_file'] = $file;
		}

		$has_chart  = ! empty( $charts );
		$card       = Share_Cards::instance()->card_for(
			'/q/' . $code . '/',
			$has_chart ? 'q-chart' : 'q-table',
			$has_chart ? 'chart' : 'table',
			$title,
			$title,
			false
		);
		$share_code = (string) ( $card['code'] ?? '' );
		if ( '' !== $share_code ) {
			$patch['share_code'] = $share_code;
		}
		if ( $patch ) {
			$wpdb->update( $t, $patch, [ 'id' => $id ] );
		}

		if ( '' !== $cache_kind && '' !== $cache_key && class_exists( Query_Cache::class ) ) {
			Query_Cache::instance()->mark_shared( $cache_kind, $cache_key );
		}

		return new \WP_REST_Response( [
			'code'      => $code,
			'url'       => self::url( $code ),
			'share_url' => '' !== $share_code ? Share_Cards::share_url( $share_code ) : self::url( $code ),
			'title'     => $title,
		], 200 );
	}

	/** POST /q/<code>/unshare (owner only) */
	public function unshare( \WP_REST_Request $req ): \WP_REST_Response {
		global $wpdb;
		$code = (string) $req['code'];
		$t    = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET status = %s, updated_at = %s WHERE code = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'unshared',
				gmdate( 'Y-m-d H:i:s' ),
				$code
			)
		);
		return new \WP_REST_Response( [
			'ok'     => true,
			'code'   => $code,
			'status' => 'unshared',
		], 200 );
	}

	/** POST /q/<code>/remove (moderate_comments only) */
	public function remove( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$code = (string) $req['code'];
		$row  = $this->row_by_code( $code );
		if ( null === $row ) {
			return new \WP_Error( 'pt_q_not_found', __( 'Shared query not found.', 'publictech-core' ), [ 'status' => 404 ] );
		}
		$body   = (array) $req->get_json_params();
		$reason = mb_substr( trim( sanitize_text_field( (string) ( $body['reason'] ?? '' ) ) ), 0, 255 );
		global $wpdb;
		$t = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET status = %s, removed_by = %d, removed_reason = %s, updated_at = %s WHERE code = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'removed',
				get_current_user_id(),
				$reason,
				gmdate( 'Y-m-d H:i:s' ),
				$code
			)
		);
		return new \WP_REST_Response( [
			'ok'     => true,
			'code'   => $code,
			'status' => 'removed',
		], 200 );
	}

	/** POST /q/<code>/indexable { indexable } (owner only) */
	public function set_indexable( \WP_REST_Request $req ): \WP_REST_Response {
		global $wpdb;
		$code      = (string) $req['code'];
		$body      = (array) $req->get_json_params();
		$indexable = ! empty( $body['indexable'] ) ? 1 : 0;
		$t         = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET indexable = %d, updated_at = %s WHERE code = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$indexable,
				gmdate( 'Y-m-d H:i:s' ),
				$code
			)
		);
		return new \WP_REST_Response( [
			'ok'        => true,
			'code'      => $code,
			'indexable' => (bool) $indexable,
		], 200 );
	}

	/** POST /q/<code>/rerun (signed-in users, live records only, never mutates the record) */
	public function rerun( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$uid = get_current_user_id();
		if ( ! self::allow_rate( 'rerun', $uid, self::RERUN_PER_HOUR ) ) {
			return new \WP_Error( 'pt_q_rate_limited', __( 'Too many re-runs in the past hour. Try again later.', 'publictech-core' ), [ 'status' => 429 ] );
		}
		$row = $this->row_by_code( (string) $req['code'] );
		if ( null === $row || 'live' !== (string) $row['status'] ) {
			return new \WP_Error( 'pt_q_not_found', __( 'Shared query not found.', 'publictech-core' ), [ 'status' => 404 ] );
		}

		$kind = (string) $row['kind'];
		$res  = match ( $kind ) {
			'ai'    => $this->rerun_ai( $row ),
			'nlp'   => $this->rerun_nlp( $row ),
			'qb'    => $this->rerun_qb( $row, $uid ),
			'chart' => $this->rerun_chart( $row, $uid ),
			default => new \WP_Error( 'pt_q_bad_kind', __( 'This query cannot be re-run.', 'publictech-core' ), [ 'status' => 400 ] ),
		};
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return new \WP_REST_Response( [
			'fields'    => array_values( (array) $res['fields'] ),
			'rows'      => array_values( (array) $res['rows'] ),
			'ran_at'    => gmdate( 'c' ),
			'row_limit' => (int) $res['row_limit'],
		], 200 );
	}

	/** GET /q/<code>/csv (live records only, all stored rows as UTF-8 BOM CSV) */
	public function csv( \WP_REST_Request $req ): \WP_Error|null {
		$code = (string) $req['code'];
		$row  = $this->row_by_code( $code );
		if ( null === $row || 'live' !== (string) $row['status'] ) {
			return new \WP_Error( 'pt_q_not_found', __( 'Shared query not found.', 'publictech-core' ), [ 'status' => 404 ] );
		}

		$rows   = $this->read_all_rows( $row );
		$fields = array_values( array_map( 'strval', self::decode_array( (string) ( $row['fields'] ?? '' ) ) ) );
		if ( ! $fields && ! empty( $rows[0] ) && is_array( $rows[0] ) ) {
			$fields = array_map( 'strval', array_keys( $rows[0] ) );
		}

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'X-Accel-Buffering: no' );
			header( 'Cache-Control: private, no-store' );
			header( 'Content-Disposition: attachment; filename="govdata-' . $code . '.csv"' );
		}
		$out = fopen( 'php://output', 'wb' );
		if ( false !== $out ) {
			fwrite( $out, "\xEF\xBB\xBF" );
			if ( $fields ) {
				fputcsv( $out, array_map( __NAMESPACE__ . '\\csv_safe_cell', $fields ), ',', '"', '\\' );
			}
			foreach ( $rows as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$line = [];
				foreach ( $fields as $f ) {
					$val    = $r[ $f ] ?? '';
					$cell   = is_scalar( $val ) || null === $val ? (string) $val : (string) wp_json_encode( $val );
					$line[] = csv_safe_cell( $cell );
				}
				fputcsv( $out, $line, ',', '"', '\\' );
				if ( connection_aborted() ) {
					break;
				}
			}
			fclose( $out );
		}
		exit;
	}

	/** GET /q/mine (current user's records) */
	public function mine( \WP_REST_Request $req ): \WP_REST_Response {
		global $wpdb;
		if ( get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return new \WP_REST_Response( [], 200 );
		}
		$t    = self::table();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT code, title, kind, status, created_at, views FROM {$t} WHERE user_id = %d ORDER BY created_at DESC, id DESC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				get_current_user_id()
			),
			ARRAY_A
		);
		$out = [];
		foreach ( (array) $rows as $r ) {
			$c     = (string) $r['code'];
			$out[] = [
				'code'       => $c,
				'url'        => self::url( $c ),
				'title'      => (string) $r['title'],
				'kind'       => (string) $r['kind'],
				'status'     => (string) $r['status'],
				'created_at' => (string) $r['created_at'],
				'views'      => (int) $r['views'],
			];
		}
		return new \WP_REST_Response( $out, 200 );
	}

	/* ───────────────────────── snapshot builders ───────────────────────── */

	/** @return array<string,mixed>|\WP_Error */
	private function snapshot_ai( array $body ): array|\WP_Error {
		$qid = sanitize_text_field( (string) ( $body['query_id'] ?? '' ) );
		if ( ! preg_match( '/^[a-f0-9]{32}\z/', $qid ) ) {
			return new \WP_Error( 'pt_q_bad_qid', __( 'Invalid AI query reference.', 'publictech-core' ), [ 'status' => 400 ] );
		}
		$ans = get_transient( 'pt_ai_ans_' . $qid );
		if ( ! is_array( $ans ) ) {
			return new \WP_Error( 'pt_q_expired', __( 'That AI answer is no longer stored. Run the question again to share it.', 'publictech-core' ), [ 'status' => 404 ] );
		}

		$question = trim( (string) ( $ans['question'] ?? '' ) );
		$sql      = (string) ( $ans['query'] ?? '' );
		$title    = trim( (string) ( $ans['title'] ?? '' ) );
		if ( '' === $title ) {
			$title = '' !== $question ? $question : __( 'AI search result', 'publictech-core' );
		}

		$refs = array_values( array_unique( array_filter( array_map( 'strval', (array) ( $ans['refs'] ?? [] ) ) ) ) );
		if ( ! $refs && '' !== $sql && class_exists( AI_Search::class ) ) {
			$catalog     = AI_Search::instance()->catalog() ?: [ 'tables' => [] ];
			$tables      = AI_Search::sql_tables( $sql, $catalog );
			$src_alias   = Riding_Cache_Warmer::source_alias();
			$bills_alias = class_exists( Bills_DB::class ) ? Bills_DB::ALIAS : 'pt-bills';
			foreach ( $tables as $tname => $tdb ) {
				$refs[] = ( 'bills' === $tdb ? $bills_alias : $src_alias ) . '.' . $tname;
			}
		}

		$cache_key = ( '' !== $question && class_exists( Query_Cache::class ) )
			? Query_Cache::exact_key( 'ai', Query_Cache::normalize_question( $question ) )
			: '';

		return [
			'title'      => $title,
			'question'   => '' !== $question ? $question : null,
			'answer'     => (string) ( $ans['explanation'] ?? '' ),
			'caveats'    => (array) ( $ans['caveats'] ?? [] ),
			'columns'    => (array) ( $ans['columns_explained'] ?? [] ),
			'sql_text'   => '' !== $sql ? $sql : null,
			'spec'       => null,
			'charts'     => [],
			'fields'     => (array) ( $ans['fields'] ?? [] ),
			'rows'       => (array) ( $ans['rows'] ?? [] ),
			'row_limit'  => AI_Search::ROW_LIMIT,
			'refs'       => $refs,
			'cache_kind' => '' !== $cache_key ? 'ai' : '',
			'cache_key'  => $cache_key,
		];
	}

	/** @return array<string,mixed>|\WP_Error */
	private function snapshot_nlp( array $body ): array|\WP_Error {
		$question = trim( sanitize_textarea_field( (string) ( $body['question'] ?? '' ) ) );
		if ( '' === $question || mb_strlen( $question ) > 600 ) {
			return new \WP_Error( 'pt_q_bad_question', __( 'Provide a question of up to 600 characters.', 'publictech-core' ), [ 'status' => 400 ] );
		}
		$only_table = preg_match( '/^[a-z0-9_]{1,64}\z/', (string) ( $body['table'] ?? '' ) ) ? (string) $body['table'] : '';

		$qc_on   = class_exists( Query_Cache::class );
		$nlp_key = $qc_on ? Query_Cache::exact_key( 'nlp', Query_Cache::normalize_question( $question ) . '|' . $only_table ) : '';
		$payload = null;
		$refs    = [];

		if ( $qc_on && '' !== $nlp_key ) {
			$hit = Query_Cache::instance()->get_exact( 'nlp', $nlp_key );
			if ( $hit && ! empty( $hit['fresh'] ) && is_array( $hit['payload'] ?? null ) ) {
				$payload = $hit['payload'];
				$refs    = array_values( array_map( 'strval', (array) ( $hit['refs'] ?? [] ) ) );
			}
		}

		if ( null === $payload ) {
			$payload = NLP_Search::instance()->answer( $question, $only_table );
			if ( isset( $payload['error'] ) ) {
				return new \WP_Error( 'pt_q_nlp_failed', (string) ( $payload['message'] ?? __( 'Search is temporarily unavailable.', 'publictech-core' ) ), [ 'status' => 503 ] );
			}
		}

		if ( ! $refs ) {
			$src_alias = Riding_Cache_Warmer::source_alias();
			foreach ( (array) ( $payload['sections'] ?? [] ) as $sec ) {
				if ( is_array( $sec ) ) {
					$tname = strtolower( trim( (string) ( $sec['table'] ?? '' ) ) );
					if ( '' !== $tname && preg_match( '/^[a-z0-9_]{1,64}\z/', $tname ) ) {
						$refs[] = $src_alias . '.' . $tname;
					}
				}
			}
			$refs = array_values( array_unique( $refs ) );
		}

		$flat = self::flatten_nlp_result( $payload, $only_table );

		return [
			'title'      => $question,
			'question'   => $question,
			'answer'     => $flat['answer'],
			'caveats'    => [],
			'columns'    => [],
			'sql_text'   => null,
			'spec'       => [ 'question' => $question, 'table' => $only_table ],
			'charts'     => [],
			'fields'     => $flat['fields'],
			'rows'       => $flat['rows'],
			'row_limit'  => $flat['row_limit'],
			'refs'       => $refs,
			'cache_kind' => '' !== $nlp_key ? 'nlp' : '',
			'cache_key'  => $nlp_key,
		];
	}

	/** @return array<string,mixed>|\WP_Error */
	private function snapshot_qb( array $body, int $uid ): array|\WP_Error {
		$schema = sanitize_key( (string) ( $body['schema'] ?? '' ) );
		$table  = sanitize_key( (string) ( $body['table'] ?? '' ) );
		if ( '' === $schema || '' === $table ) {
			return new \WP_Error( 'pt_q_bad_qb', __( 'Schema and table are required.', 'publictech-core' ), [ 'status' => 400 ] );
		}

		$tier = Access_Tiers::instance()->quota( $uid );
		if ( '*' !== $tier['schemas'] && ! in_array( $schema, (array) $tier['schemas'], true ) ) {
			return new \WP_Error( 'pt_q_tier_locked', __( 'Schema not included in your tier.', 'publictech-core' ), [ 'status' => 403 ] );
		}

		$columns = apply_filters( "publictech_columns_{$schema}_{$table}", [], $schema, $table );
		if ( ! $columns ) {
			return new \WP_Error( 'pt_q_unknown_table', __( 'No exposed columns for this table.', 'publictech-core' ), [ 'status' => 404 ] );
		}

		$raw_filters = $body['filters'] ?? [];
		if ( is_string( $raw_filters ) ) {
			$raw_filters = json_decode( $raw_filters, true );
		}
		$filters = is_array( $raw_filters ) ? $raw_filters : [];
		$order   = sanitize_text_field( (string) ( $body['order'] ?? '' ) );
		$offset  = max( 0, (int) ( $body['offset'] ?? 0 ) );
		$max_cap = min( self::MAX_ROWS, max( 1, (int) $tier['max_rows'] ) );
		$req_lim = (int) ( $body['limit'] ?? 100 );
		$limit   = max( 1, min( $req_lim > 0 ? $req_lim : 100, $max_cap ) );

		$spec = [
			'schema'  => $schema,
			'table'   => $table,
			'filters' => $filters,
			'order'   => $order,
			'offset'  => $offset,
			'limit'   => $limit,
		];

		$qc_on = class_exists( Query_Cache::class );
		$qkey  = $qc_on ? Query_Cache::qb_key( $spec ) : '';
		$rows  = null;

		if ( $qc_on && '' !== $qkey && $limit <= Query_Cache::QB_MAX_ROWS ) {
			$hit = Query_Cache::instance()->get_exact( 'qb', $qkey );
			if ( $hit && ! empty( $hit['fresh'] ) && is_array( $hit['payload'] ?? null ) ) {
				$complete  = ! empty( $hit['complete'] );
				$row_count = (int) ( $hit['row_count'] ?? 0 );
				if ( $complete || $row_count >= $limit ) {
					$rows = array_slice( (array) ( $hit['payload']['rows'] ?? [] ), 0, $limit );
				}
			}
		}

		if ( null === $rows ) {
			try {
				$stmt = publictech_db( $schema )->find( $table, $filters, $columns, $order, $limit, $offset );
				$rows = $stmt->fetchAll( \PDO::FETCH_ASSOC );
			} catch ( \Throwable $e ) {
				error_log( '[PublicTech] shared query qb run failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				return new \WP_Error( 'pt_q_qb_failed', __( 'Could not run that query right now.', 'publictech-core' ), [ 'status' => 500 ] );
			}
			if ( $qc_on && '' !== $qkey && $limit <= Query_Cache::QB_MAX_ROWS ) {
				try {
					Query_Cache::instance()->store( 'qb', $qkey, [
						'spec'          => $spec,
						'refs'          => [ $schema . '.' . $table ],
						'payload'       => [ 'rows' => $rows ],
						'row_count'     => count( $rows ),
						'complete'      => count( $rows ) < $limit,
						'fetched_limit' => $limit,
					] );
				} catch ( \Throwable $e ) {
					// Cache write failure is non-fatal.
				}
			}
		}

		$fields = ! empty( $rows[0] ) && is_array( $rows[0] ) ? array_keys( $rows[0] ) : array_keys( $columns );
		$col_meta = [];
		if ( class_exists( REST_API::class ) ) {
			foreach ( REST_API::columns_for( $schema, $table ) as $c ) {
				$col_meta[] = [ 'name' => $c['alias'], 'meaning' => $c['label'] ];
			}
		}

		return [
			'title'      => self::readable_table_label( $table ) . ' ' . __( 'query', 'publictech-core' ),
			'question'   => null,
			'answer'     => null,
			'caveats'    => [],
			'columns'    => $col_meta,
			'sql_text'   => null,
			'spec'       => $spec,
			'charts'     => [],
			'fields'     => $fields,
			'rows'       => $rows,
			'row_limit'  => $limit,
			'refs'       => [ $schema . '.' . $table ],
			'cache_kind' => '' !== $qkey ? 'qb' : '',
			'cache_key'  => $qkey,
		];
	}

	/** @return array<string,mixed>|\WP_Error */
	private function snapshot_chart( array $body, int $uid ): array|\WP_Error {
		$chart_id = absint( $body['chart_id'] ?? 0 );
		$post     = $chart_id > 0 ? get_post( $chart_id ) : null;
		if ( ! $post || 'user-chart' !== $post->post_type || 'trash' === $post->post_status ) {
			return new \WP_Error( 'pt_q_chart_not_found', __( 'Chart not found.', 'publictech-core' ), [ 'status' => 404 ] );
		}
		if ( (int) $post->post_author !== $uid ) {
			return new \WP_Error( 'pt_q_chart_forbidden', __( 'You can only share charts you created.', 'publictech-core' ), [ 'status' => 403 ] );
		}

		$spec = Chart_Spec::validate( json_decode( (string) get_post_meta( $chart_id, 'pt_spec', true ), true ) );
		if ( is_wp_error( $spec ) ) {
			return $spec;
		}
		$source = Chart_Spec::validate_source( json_decode( (string) get_post_meta( $chart_id, 'pt_source', true ), true ) );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$resolved = $this->resolve_chart_source( $source );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		// The raw post title: get_the_title() prefixes private charts with "Private:".
		$title = html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $title ) ) {
			$title = __( 'Untitled chart', 'publictech-core' );
		}

		return [
			'title'      => $title,
			'question'   => $resolved['question'] ?? null,
			'answer'     => '' !== trim( (string) $post->post_excerpt ) ? (string) $post->post_excerpt : ( $resolved['answer'] ?? null ),
			'caveats'    => (array) ( $resolved['caveats'] ?? [] ),
			'columns'    => (array) ( $resolved['columns'] ?? [] ),
			'sql_text'   => $resolved['sql_text'] ?? null,
			'spec'       => [
				'chart_id'       => $chart_id,
				'source'         => $source,
				'chart_modified' => get_post_modified_time( 'Y-m-d H:i:s', true, $post ) ?: gmdate( 'Y-m-d H:i:s' ),
			],
			'charts'     => [ $spec ],
			'fields'     => $resolved['fields'],
			'rows'       => $resolved['rows'],
			'row_limit'  => $resolved['row_limit'],
			'refs'       => $resolved['refs'],
			'cache_kind' => '',
			'cache_key'  => '',
		];
	}

	/**
	 * Load rows, fields and refs for a validated Chart_Spec source.
	 *
	 * @param array<string,mixed> $source
	 * @return array<string,mixed>|\WP_Error
	 */
	private function resolve_chart_source( array $source ): array|\WP_Error {
		$type = (string) ( $source['type'] ?? '' );
		if ( 'static' === $type ) {
			$rows   = array_values( (array) ( $source['rows'] ?? [] ) );
			$fields = ! empty( $rows[0] ) && is_array( $rows[0] ) ? array_keys( $rows[0] ) : [];
			return [
				'fields'    => $fields,
				'rows'      => $rows,
				'row_limit' => Chart_Spec::STATIC_ROWS_MAX,
				'refs'      => [],
			];
		}

		if ( 'rest' === $type ) {
			$endpoint = (string) ( $source['endpoint'] ?? '' );
			$sub_req  = new \WP_REST_Request( 'GET', $endpoint );
			$resp     = rest_do_request( $sub_req );
			if ( $resp->is_error() ) {
				return new \WP_Error( 'pt_q_chart_source', __( 'Could not load the chart data.', 'publictech-core' ), [ 'status' => 502 ] );
			}
			$data = $resp->get_data();
			$rows = [];
			if ( is_array( $data ) ) {
				if ( isset( $data['rows'] ) && is_array( $data['rows'] ) ) {
					$rows = array_values( $data['rows'] );
				} elseif ( array_is_list( $data ) ) {
					$rows = $data;
				}
			}
			$fields = ! empty( $rows[0] ) && is_array( $rows[0] ) ? array_keys( $rows[0] ) : [];
			$refs   = self::refs_for_rest_endpoint( $endpoint );
			return [
				'fields'    => $fields,
				'rows'      => array_slice( $rows, 0, self::MAX_ROWS ),
				'row_limit' => self::MAX_ROWS,
				'refs'      => $refs,
			];
		}

		if ( 'ai' === $type ) {
			$qid = (string) ( $source['query_id'] ?? '' );
			$ans = get_transient( 'pt_ai_ans_' . $qid );
			if ( ! is_array( $ans ) ) {
				return new \WP_Error( 'pt_q_expired', __( 'The AI answer for this chart is no longer stored.', 'publictech-core' ), [ 'status' => 404 ] );
			}
			$rows   = array_values( (array) ( $ans['rows'] ?? [] ) );
			$fields = array_values( array_map( 'strval', (array) ( $ans['fields'] ?? [] ) ) );
			$refs   = array_values( array_map( 'strval', (array) ( $ans['refs'] ?? [] ) ) );
			$sql    = (string) ( $ans['query'] ?? '' );
			if ( ! $refs && '' !== $sql && class_exists( AI_Search::class ) ) {
				$catalog     = AI_Search::instance()->catalog() ?: [ 'tables' => [] ];
				$src_alias   = Riding_Cache_Warmer::source_alias();
				$bills_alias = class_exists( Bills_DB::class ) ? Bills_DB::ALIAS : 'pt-bills';
				foreach ( AI_Search::sql_tables( $sql, $catalog ) as $tname => $tdb ) {
					$refs[] = ( 'bills' === $tdb ? $bills_alias : $src_alias ) . '.' . $tname;
				}
			}
			return [
				'fields'    => $fields,
				'rows'      => $rows,
				'row_limit' => AI_Search::ROW_LIMIT,
				'refs'      => $refs,
				'question'  => '' !== (string) ( $ans['question'] ?? '' ) ? (string) $ans['question'] : null,
				'answer'    => '' !== (string) ( $ans['explanation'] ?? '' ) ? (string) $ans['explanation'] : null,
				'caveats'   => (array) ( $ans['caveats'] ?? [] ),
				'columns'   => (array) ( $ans['columns_explained'] ?? [] ),
				'sql_text'  => '' !== $sql ? $sql : null,
			];
		}

		return new \WP_Error( 'pt_q_bad_source', __( 'Unsupported chart data source.', 'publictech-core' ), [ 'status' => 400 ] );
	}

	/* ───────────────────────── rerun helpers ───────────────────────── */

	/** @return array{fields:array,rows:array,row_limit:int}|\WP_Error */
	private function rerun_ai( array $row ): array|\WP_Error {
		$sql = trim( (string) ( $row['sql_text'] ?? '' ) );
		if ( '' === $sql ) {
			return new \WP_Error( 'pt_q_no_sql', __( 'This query does not have a stored SQL statement to re-run.', 'publictech-core' ), [ 'status' => 422 ] );
		}
		$catalog = AI_Search::instance()->catalog();
		if ( ! $catalog ) {
			return new \WP_Error( 'pt_q_unavailable', __( 'Search is temporarily unavailable.', 'publictech-core' ), [ 'status' => 503 ] );
		}
		$validated = AI_Search::validate_sql( $sql, $catalog );
		if ( is_wp_error( $validated ) ) {
			return new \WP_Error( 'pt_q_sql_rejected', __( 'This query can no longer be run against the current schema.', 'publictech-core' ), [ 'status' => 422 ] );
		}
		$res = AI_Search::run_sql( $validated );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'pt_q_sql_failed', $res->get_error_message(), [ 'status' => 502 ] );
		}
		return [
			'fields'    => (array) ( $res['fields'] ?? [] ),
			'rows'      => array_slice( (array) ( $res['rows'] ?? [] ), 0, AI_Search::ROW_LIMIT ),
			'row_limit' => AI_Search::ROW_LIMIT,
		];
	}

	/** @return array{fields:array,rows:array,row_limit:int}|\WP_Error */
	private function rerun_nlp( array $row ): array|\WP_Error {
		$spec     = self::decode_array( (string) ( $row['spec'] ?? '' ) );
		$question = trim( (string) ( $spec['question'] ?? $row['question'] ?? '' ) );
		$table    = preg_match( '/^[a-z0-9_]{1,64}\z/', (string) ( $spec['table'] ?? '' ) ) ? (string) $spec['table'] : '';
		if ( '' === $question ) {
			return new \WP_Error( 'pt_q_bad_spec', __( 'This search cannot be re-run.', 'publictech-core' ), [ 'status' => 422 ] );
		}
		$res = NLP_Search::instance()->answer( $question, $table );
		if ( isset( $res['error'] ) ) {
			return new \WP_Error( 'pt_q_nlp_failed', (string) ( $res['message'] ?? __( 'Search is temporarily unavailable.', 'publictech-core' ) ), [ 'status' => 503 ] );
		}
		$flat = self::flatten_nlp_result( $res, $table );
		return [
			'fields'    => $flat['fields'],
			'rows'      => $flat['rows'],
			'row_limit' => $flat['row_limit'],
		];
	}

	/** @return array{fields:array,rows:array,row_limit:int}|\WP_Error */
	private function rerun_qb( array $row, int $uid ): array|\WP_Error {
		$spec   = self::decode_array( (string) ( $row['spec'] ?? '' ) );
		$schema = sanitize_key( (string) ( $spec['schema'] ?? '' ) );
		$table  = sanitize_key( (string) ( $spec['table'] ?? '' ) );
		if ( '' === $schema || '' === $table ) {
			return new \WP_Error( 'pt_q_bad_spec', __( 'This query cannot be re-run.', 'publictech-core' ), [ 'status' => 422 ] );
		}
		$tier = Access_Tiers::instance()->quota( $uid );
		if ( '*' !== $tier['schemas'] && ! in_array( $schema, (array) $tier['schemas'], true ) ) {
			return new \WP_Error( 'pt_q_tier_locked', __( 'Schema not included in your tier.', 'publictech-core' ), [ 'status' => 403 ] );
		}
		$columns = apply_filters( "publictech_columns_{$schema}_{$table}", [], $schema, $table );
		if ( ! $columns ) {
			return new \WP_Error( 'pt_q_unknown_table', __( 'No exposed columns for this table.', 'publictech-core' ), [ 'status' => 404 ] );
		}
		$filters = is_array( $spec['filters'] ?? null ) ? $spec['filters'] : [];
		$order   = (string) ( $spec['order'] ?? '' );
		$offset  = max( 0, (int) ( $spec['offset'] ?? 0 ) );
		$max_cap = min( self::MAX_ROWS, max( 1, (int) $tier['max_rows'] ) );
		$req_lim = (int) ( $spec['limit'] ?? $row['row_limit'] ?? 100 );
		$limit   = max( 1, min( $req_lim > 0 ? $req_lim : 100, $max_cap ) );

		try {
			$stmt = publictech_db( $schema )->find( $table, $filters, $columns, $order, $limit, $offset );
			$rows = $stmt->fetchAll( \PDO::FETCH_ASSOC );
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] shared query qb rerun failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return new \WP_Error( 'pt_q_qb_failed', __( 'Could not run that query right now.', 'publictech-core' ), [ 'status' => 500 ] );
		}
		$fields = ! empty( $rows[0] ) && is_array( $rows[0] ) ? array_keys( $rows[0] ) : array_keys( $columns );
		return [
			'fields'    => $fields,
			'rows'      => $rows,
			'row_limit' => $limit,
		];
	}

	/** @return array{fields:array,rows:array,row_limit:int}|\WP_Error */
	private function rerun_chart( array $row, int $uid ): array|\WP_Error {
		$spec     = self::decode_array( (string) ( $row['spec'] ?? '' ) );
		$chart_id = absint( $spec['chart_id'] ?? 0 );
		$source   = null;

		if ( $chart_id > 0 ) {
			$post = get_post( $chart_id );
			if ( $post && 'user-chart' === $post->post_type && ( 'publish' === $post->post_status || (int) $post->post_author === $uid ) ) {
				$raw_source = json_decode( (string) get_post_meta( $chart_id, 'pt_source', true ), true );
				$validated  = Chart_Spec::validate_source( $raw_source );
				if ( ! is_wp_error( $validated ) ) {
					$source = $validated;
				}
			}
		}
		if ( null === $source && is_array( $spec['source'] ?? null ) ) {
			$validated = Chart_Spec::validate_source( $spec['source'] );
			if ( ! is_wp_error( $validated ) ) {
				$source = $validated;
			}
		}
		if ( null === $source ) {
			return new \WP_Error( 'pt_q_chart_source', __( 'This chart source is no longer available.', 'publictech-core' ), [ 'status' => 404 ] );
		}

		// If the chart came from an expired AI answer but we kept its SQL, re-run the SQL read-only.
		if ( 'ai' === ( $source['type'] ?? '' ) && ! is_array( get_transient( 'pt_ai_ans_' . (string) ( $source['query_id'] ?? '' ) ) ) && '' !== trim( (string) ( $row['sql_text'] ?? '' ) ) ) {
			return $this->rerun_ai( $row );
		}

		$resolved = $this->resolve_chart_source( $source );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		return [
			'fields'    => $resolved['fields'],
			'rows'      => $resolved['rows'],
			'row_limit' => $resolved['row_limit'],
		];
	}

	/* ───────────────────────── WP-CLI ───────────────────────── */

	/**
	 * Register WP-CLI commands using closures (constructor is private).
	 *
	 *   wp govdata-q list [--status=<live|unshared|removed>] [--user=<id|login>]
	 *   wp govdata-q remove <code> --reason=<text>
	 *   wp govdata-q delete <code> --yes
	 */
	public static function register_cli(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'govdata-q list', static fn( $a, $o ) => self::cli_list( (array) $a, (array) $o ) );
		\WP_CLI::add_command( 'govdata-q remove', static fn( $a, $o ) => self::cli_remove( (array) $a, (array) $o ) );
		\WP_CLI::add_command( 'govdata-q delete', static fn( $a, $o ) => self::cli_delete( (array) $a, (array) $o ) );
	}

	/**
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_list( array $args, array $assoc ): void {
		global $wpdb;
		self::install();
		$t      = self::table();
		$where  = [ '1=1' ];
		$params = [];

		if ( isset( $assoc['status'] ) && '' !== trim( (string) $assoc['status'] ) ) {
			$status = strtolower( trim( (string) $assoc['status'] ) );
			if ( ! in_array( $status, self::VALID_STATUSES, true ) ) {
				\WP_CLI::error( 'Invalid --status. Use live, unshared or removed.' );
			}
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( isset( $assoc['user'] ) && '' !== trim( (string) $assoc['user'] ) ) {
			$raw_u = trim( (string) $assoc['user'] );
			if ( ctype_digit( $raw_u ) ) {
				$uid = (int) $raw_u;
			} else {
				$u   = get_user_by( 'login', $raw_u );
				$uid = $u instanceof \WP_User ? (int) $u->ID : -1;
			}
			$where[]  = 'user_id = %d';
			$params[] = $uid;
		}

		$sql = "SELECT code, user_id, sharer_name, kind, status, row_count, views, indexable, created_at, title
			FROM {$t}
			WHERE " . implode( ' AND ', $where ) . '
			ORDER BY id DESC
			LIMIT 200';

		$rows = $params
			? $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			: $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( ! $rows ) {
			\WP_CLI::log( 'No shared queries found.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'code', 'user_id', 'sharer_name', 'kind', 'status', 'row_count', 'views', 'indexable', 'created_at', 'title' ] );
	}

	/**
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_remove( array $args, array $assoc ): void {
		global $wpdb;
		self::install();
		$code   = trim( (string) ( $args[0] ?? '' ) );
		$reason = mb_substr( trim( sanitize_text_field( (string) ( $assoc['reason'] ?? '' ) ) ), 0, 255 );
		if ( ! self::is_code( $code ) ) {
			\WP_CLI::error( 'Usage: wp govdata-q remove <code> --reason=<text>' );
		}
		if ( '' === $reason ) {
			\WP_CLI::error( '--reason=<text> is required.' );
		}
		$row = self::instance()->row_by_code( $code );
		if ( null === $row ) {
			\WP_CLI::error( sprintf( 'Shared query %s not found.', $code ) );
		}
		$t = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET status = %s, removed_by = 0, removed_reason = %s, updated_at = %s WHERE code = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'removed',
				$reason,
				gmdate( 'Y-m-d H:i:s' ),
				$code
			)
		);
		\WP_CLI::success( sprintf( 'Marked shared query %s as removed.', $code ) );
	}

	/**
	 * Permanently delete a shared query row and its rows_file (staff only, for tests and legal requests).
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_delete( array $args, array $assoc ): void {
		global $wpdb;
		self::install();
		$code = trim( (string) ( $args[0] ?? '' ) );
		if ( ! self::is_code( $code ) ) {
			\WP_CLI::error( 'Usage: wp govdata-q delete <code> --yes' );
		}
		if ( ! isset( $assoc['yes'] ) ) {
			\WP_CLI::error( 'Refusing to delete without --yes.' );
		}
		$self = self::instance();
		$row  = $self->row_by_code( $code );
		if ( null === $row ) {
			\WP_CLI::error( sprintf( 'Shared query %s not found.', $code ) );
		}
		$file = (string) ( $row['rows_file'] ?? '' );
		if ( '' !== $file && preg_match( '/^[A-Za-z0-9]{10}\.json\.gz\z/', $file ) ) {
			$path = $self->dir_path() . $file;
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
		// The page's share cards (rows and pictures in uploads/pt-share), so nothing of the page survives a deletion.
		$cards = 0;
		if ( class_exists( Share_Cards::class ) ) {
			$st    = Share_Cards::table();
			$sdir  = trailingslashit( (string) wp_upload_dir()['basedir'] ) . Share_Cards::DIR . '/';
			$crows = $wpdb->get_results( $wpdb->prepare( "SELECT id, file FROM {$st} WHERE path = %s", '/q/' . $code . '/' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $crows as $cr ) {
				$cf = (string) ( $cr['file'] ?? '' );
				if ( '' !== $cf && preg_match( '/^[A-Za-z0-9]{8}-\d{14}\.png\z/', $cf ) && file_exists( $sdir . $cf ) ) {
					wp_delete_file( $sdir . $cf );
				}
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$st} WHERE id = %d", (int) $cr['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				++$cards;
			}
		}
		$t = self::table();
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$t} WHERE id = %d", (int) $row['id'] ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		// The cache entry stays shared while another record still uses it; otherwise eviction may take it again.
		$ck = (string) ( $row['cache_key'] ?? '' );
		$kd = (string) ( $row['cache_kind'] ?? '' );
		if ( '' !== $ck && '' !== $kd && class_exists( Query_Cache::class ) ) {
			$others = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE cache_kind = %s AND cache_key = %s", $kd, $ck ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 0 === $others ) {
				$qt = $wpdb->prefix . 'pt_query_cache';
				$wpdb->query( $wpdb->prepare( "UPDATE {$qt} SET shared = 0 WHERE kind = %s AND qkey = %s", $kd, $ck ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		\WP_CLI::success( sprintf( 'Deleted shared query %s (and %d share card(s)).', $code, $cards ) );
	}

	/* ───────────────────────── internal helpers ───────────────────────── */

	/** @return array<string,mixed>|null */
	private function row_by_code( string $code ): ?array {
		if ( ! self::is_code( $code ) || get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return null;
		}
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE code = %s LIMIT 1", $code ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	private static function needs_consent( \WP_User $user ): bool {
		$current = trim( (string) $user->display_name );
		if ( ! self::valid_display_name( $current, (string) $user->user_login, (string) $user->user_email ) ) {
			return true;
		}
		$meta = get_user_meta( (int) $user->ID, self::CONSENT_META, true );
		if ( ! is_array( $meta ) || empty( $meta['name'] ) ) {
			return true;
		}
		return (string) $meta['name'] !== $current;
	}

	private static function allow_rate( string $bucket, int $uid, int $limit ): bool {
		$key = 'pt_q_rl_' . $bucket . '_' . $uid . '_' . (int) floor( time() / HOUR_IN_SECONDS );
		$n   = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return false;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS + 60 );
		return true;
	}

	private function dir_path(): string {
		return trailingslashit( wp_upload_dir()['basedir'] ) . self::DIR . '/';
	}

	/**
	 * Write all snapshot rows as gzip-compressed JSON into uploads/pt-q/<code>.json.gz.
	 * Creates index.html and .htaccess ("Require all denied") on first write.
	 *
	 * @param array<int,mixed> $rows
	 * @return string|\WP_Error Basename of the written file.
	 */
	private function write_rows_file( string $code, array $rows ): string|\WP_Error {
		$dir = $this->dir_path();
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'pt_q_dir', __( 'Storage directory is unavailable.', 'publictech-core' ), [ 'status' => 500 ] );
		}
		if ( ! file_exists( $dir . 'index.html' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $dir . 'index.html', '' );
		}
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			$ht = "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $dir . '.htaccess', $ht );
		}

		$json = wp_json_encode( array_values( $rows ) );
		if ( false === $json ) {
			return new \WP_Error( 'pt_q_encode', __( 'Could not encode query rows.', 'publictech-core' ), [ 'status' => 500 ] );
		}
		$gz = gzencode( $json, 6 );
		if ( false === $gz ) {
			return new \WP_Error( 'pt_q_gzip', __( 'Could not compress query rows.', 'publictech-core' ), [ 'status' => 500 ] );
		}

		$file = $code . '.json.gz';
		$tmp  = $dir . $file . '.part';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $tmp, $gz ) ) {
			return new \WP_Error( 'pt_q_write', __( 'Could not write query rows.', 'publictech-core' ), [ 'status' => 500 ] );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		rename( $tmp, $dir . $file );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		@chmod( $dir . $file, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		return $file;
	}

	/**
	 * Read every stored row for CSV download: prefers the gzip file when present, else inline JSON.
	 *
	 * @param array<string,mixed> $row Raw DB row.
	 * @return array<int,array<string,mixed>>
	 */
	private function read_all_rows( array $row ): array {
		$file = (string) ( $row['rows_file'] ?? '' );
		if ( '' !== $file && preg_match( '/^[A-Za-z0-9]{10}\.json\.gz\z/', $file ) ) {
			$path = $this->dir_path() . $file;
			if ( is_readable( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$raw = file_get_contents( $path );
				if ( false !== $raw ) {
					$json = @gzdecode( $raw );
					if ( false !== $json ) {
						$decoded = json_decode( $json, true );
						if ( is_array( $decoded ) ) {
							return $decoded;
						}
					}
				}
			}
		}
		return self::decode_array( (string) ( $row['rows'] ?? '' ) );
	}

	/**
	 * Convert a list of "alias.table" refs into the [table => 'grantconts'|'bills'] map AI_Search::nc_scope() expects.
	 *
	 * @param array<int,string> $refs
	 * @return array<string,string>
	 */
	private static function refs_to_nc_tables( array $refs ): array {
		$bills_alias = class_exists( Bills_DB::class ) ? strtolower( Bills_DB::ALIAS ) : 'pt-bills';
		$out         = [];
		foreach ( $refs as $ref ) {
			$ref = trim( (string) $ref );
			if ( '' === $ref ) {
				continue;
			}
			$last = strrpos( $ref, '.' );
			if ( false !== $last && $last > 0 ) {
				$alias = strtolower( substr( $ref, 0, $last ) );
				$table = strtolower( trim( substr( $ref, $last + 1 ), '` ' ) );
			} else {
				$alias = '';
				$table = strtolower( trim( ltrim( $ref, '.' ), '` ' ) );
			}
			if ( '' !== $table ) {
				$out[ $table ] = in_array( $alias, [ $bills_alias, 'pt-bills', 'govdata_bills', 'bills' ], true ) ? 'bills' : 'grantconts';
			}
		}
		return $out;
	}

	/**
	 * Flatten an NLP_Search::answer() payload into one tabular result set for storage, display and rerun.
	 *
	 * @param array<string,mixed> $out
	 * @return array{fields:array<int,string>,rows:array<int,array<string,mixed>>,answer:string,row_limit:int}
	 */
	private static function flatten_nlp_result( array $out, string $only_table ): array {
		$sections = array_values( array_filter( (array) ( $out['sections'] ?? [] ), 'is_array' ) );
		$notes    = [];
		foreach ( $sections as $sec ) {
			if ( ! empty( $sec['answer'] ) ) {
				$notes[] = (string) $sec['answer'];
			}
		}
		if ( ! empty( $out['explanation'] ) ) {
			$notes[] = (string) $out['explanation'];
		}
		$answer    = implode( "\n\n", array_unique( array_filter( $notes ) ) );
		$row_limit = '' !== $only_table ? AI_Search::ROW_LIMIT : 240;

		if ( ! $sections ) {
			return [ 'fields' => [], 'rows' => [], 'answer' => $answer, 'row_limit' => $row_limit ];
		}
		if ( 1 === count( $sections ) ) {
			$sec    = $sections[0];
			$fields = array_values( array_map( 'strval', (array) ( $sec['fields'] ?? [] ) ) );
			$rows   = array_values( (array) ( $sec['rows'] ?? [] ) );
			return [ 'fields' => $fields, 'rows' => $rows, 'answer' => $answer, 'row_limit' => $row_limit ];
		}

		// Multiple sections with different schemas: preserve every row cleanly under table, section, details.
		$rows = [];
		foreach ( $sections as $sec ) {
			$tbl   = (string) ( $sec['table'] ?? '' );
			$title = (string) ( $sec['title'] ?? $tbl );
			foreach ( (array) ( $sec['rows'] ?? [] ) as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$parts = [];
				foreach ( $r as $k => $v ) {
					if ( null === $v || '' === $v ) {
						continue;
					}
					$parts[] = $k . ': ' . ( is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v ) );
				}
				$rows[] = [
					'table'   => $tbl,
					'section' => $title,
					'details' => implode( '; ', $parts ),
				];
			}
		}
		return [
			'fields'    => [ 'table', 'section', 'details' ],
			'rows'      => $rows,
			'row_limit' => $row_limit,
			'answer'    => $answer,
		];
	}

	private static function readable_table_label( string $table ): string {
		$known = [
			'master_table' => 'Federal grants and contributions',
			'mps'          => 'Members of Parliament',
			'agreements'   => 'Grant agreements',
			'recipients'   => 'Grant recipients',
			'programs'     => 'Federal programs',
			'locations'    => 'Locations',
			'pcbfr'        => 'Postal codes and federal ridings',
		];
		$key = strtolower( $table );
		return $known[ $key ] ?? ucwords( str_replace( '_', ' ', $key ) );
	}

	/**
	 * Infer table refs for known internal REST endpoints used by user charts.
	 *
	 * @return array<int,string>
	 */
	private static function refs_for_rest_endpoint( string $endpoint ): array {
		if ( preg_match( '#/mp/\d+/spend\z#', $endpoint ) ) {
			$alias = class_exists( MP_Finance_Warmer::class ) ? MP_Finance_Warmer::cache_alias() : 'pt-grantconts-01';
			return [ $alias . '.mp_expenditure_periods' ];
		}
		if ( preg_match( '#/mp/\d+/parliament\z#', $endpoint ) ) {
			$alias = class_exists( Riding_Cache_Warmer::class ) ? Riding_Cache_Warmer::source_alias() : 'pt-grantconts-01';
			return [ $alias . '.op_bills_membervote', $alias . '.op_bills_bill', $alias . '.mp_mandates' ];
		}
		if ( preg_match( '#/map/country/[A-Za-z]{2}\z#', $endpoint ) ) {
			$alias = class_exists( Riding_Cache_Warmer::class ) ? Riding_Cache_Warmer::source_alias() : 'pt-grantconts-01';
			return [ $alias . '.master_table' ];
		}
		return [];
	}

	private function meta_description( array $rec ): string {
		$raw = trim( (string) ( $rec['answer'] ?? '' ) );
		if ( '' === $raw ) {
			$raw = trim( (string) ( $rec['question'] ?? '' ) );
		}
		if ( '' === $raw ) {
			/* translators: %s: shared query title */
			$raw = sprintf( __( 'Shared query on govdata.ca: %s.', 'publictech-core' ), (string) $rec['title'] );
		}
		$text = self::no_dashes( wp_strip_all_tags( $raw ) );
		if ( mb_strlen( $text, 'UTF-8' ) > 200 ) {
			$cut  = mb_substr( $text, 0, 197, 'UTF-8' );
			$sp   = mb_strrpos( $cut, ' ', 0, 'UTF-8' );
			$text = ( false !== $sp && $sp > 120 ? mb_substr( $cut, 0, $sp, 'UTF-8' ) : rtrim( $cut ) ) . '...';
		}
		return $text;
	}

	private static function format_utc_date( string $utc ): string {
		$ts = '' !== trim( $utc ) ? strtotime( $utc . ' UTC' ) : false;
		return false !== $ts ? gmdate( 'F j, Y', $ts ) : '';
	}

	/** @return array<mixed> */
	private static function decode_array( string $json ): array {
		if ( '' === $json ) {
			return [];
		}
		$decoded = json_decode( $json, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/** @return array<mixed>|null */
	private static function decode_nullable_array( string $json ): ?array {
		if ( '' === $json ) {
			return null;
		}
		$decoded = json_decode( $json, true );
		return is_array( $decoded ) ? $decoded : null;
	}
}
