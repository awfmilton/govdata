<?php
/**
 * Voluntary public ad archive for GovData Ad Services.
 *
 * Snapshots every ad on its first recorded impression into a permanent archive
 * table, refreshes delivery totals and metadata nightly, publishes a searchable
 * public archive at /ad-archive/ with a CSV download at /ad-archive.csv, and
 * provides an admin page for settings, manual refresh, and legal-reason hiding.
 *
 * Pure static helpers have no WordPress runtime dependency so they can be unit
 * tested directly.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Archive {

	public const QUERY_VAR              = 'govads_archive';
	public const DB_VERSION_OPTION      = 'govads_archive_db_version';
	public const DB_VERSION             = 1;
	public const SHOW_SPEND_OPTION      = 'govads_archive_show_spend';
	public const CRON_HOOK              = 'govads_archive_refresh';
	private const REWRITE_VERSION_OPTION = 'govads_archive_rewrite_v';
	private const REWRITE_VERSION        = 1;
	private const PER_PAGE               = 50;

	/** Plain-language placement labels for known zone slugs. */
	public const ZONE_LABELS = [
		'dashboard_below_hero'  => 'Home page banner',
		'riding_report_sidebar' => 'Riding reports',
		'entity_report_sidebar' => 'Organisation reports',
		'global_footer'         => 'Site footer',
		'chart_sponsor'         => 'Chart pages',
	];

	/** Fallback province names when Context is not loaded. */
	private const PROVINCE_LABELS = [
		'nl' => 'Newfoundland and Labrador',
		'pe' => 'Prince Edward Island',
		'ns' => 'Nova Scotia',
		'nb' => 'New Brunswick',
		'qc' => 'Quebec',
		'on' => 'Ontario',
		'mb' => 'Manitoba',
		'sk' => 'Saskatchewan',
		'ab' => 'Alberta',
		'bc' => 'British Columbia',
		'yt' => 'Yukon',
		'nt' => 'Northwest Territories',
		'nu' => 'Nunavut',
	];

	/** Fallback topic labels when Context is not loaded. */
	private const TOPIC_LABELS = [
		'home'          => 'Home page',
		'riding_report' => 'Riding reports',
		'entity_report' => 'Organisation reports',
		'chart'         => 'Chart pages',
		'other'         => 'Other pages',
	];

	private static ?self $instance = null;

	/** @var array<int,bool> Per-request cache of ad IDs already confirmed in the archive table. */
	private static array $seen_ads = [];

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'init', [ $this, 'maybe_install' ], 6 );
		add_action( 'init', [ $this, 'register_rewrite' ] );
		add_action( 'init', [ $this, 'maybe_schedule_cron' ] );
		add_filter( 'query_vars', [ $this, 'add_query_var' ] );
		add_action( 'template_redirect', [ $this, 'maybe_render' ], 5 );

		add_action( 'govads_impression_recorded', [ $this, 'on_impression_recorded' ], 10, 4 );
		add_action( self::CRON_HOOK, [ $this, 'refresh' ] );

		add_action( 'admin_menu', [ $this, 'register_admin_menu' ], 20 );
		add_action( 'admin_post_govads_archive_save_settings', [ $this, 'handle_save_settings' ] );
		add_action( 'admin_post_govads_archive_refresh_now', [ $this, 'handle_refresh_now' ] );
		add_action( 'admin_post_govads_archive_toggle_hide', [ $this, 'handle_toggle_hide' ] );
	}

	// ── Pure static helpers ───────────────────────────────────────────────────

	/**
	 * Convert a raw impression count into a public display range.
	 * Pure function.
	 */
	public static function impression_range( int $n ): string {
		if ( $n < 1000 ) {
			return 'Fewer than 1,000';
		}
		if ( $n < 10000 ) {
			return '1,000 to 10,000';
		}
		if ( $n < 50000 ) {
			return '10,000 to 50,000';
		}
		if ( $n < 100000 ) {
			return '50,000 to 100,000';
		}
		if ( $n < 500000 ) {
			return '100,000 to 500,000';
		}
		return 'More than 500,000';
	}

	/**
	 * Convert a zone slug into a plain-language placement label.
	 * Pure function.
	 */
	public static function zone_label( string $slug ): string {
		$clean = strtolower( trim( $slug ) );
		if ( '' === $clean ) {
			return '';
		}
		if ( isset( self::ZONE_LABELS[ $clean ] ) ) {
			return self::ZONE_LABELS[ $clean ];
		}
		return ucfirst( str_replace( [ '_', '-' ], ' ', $clean ) );
	}

	/**
	 * Format a list of zone slugs into a comma-separated plain-language string.
	 * Pure function.
	 *
	 * @param array<int,mixed> $zones List of zone slugs.
	 */
	public static function format_zones( array $zones ): string {
		$labels = [];
		foreach ( $zones as $zone ) {
			if ( ! is_scalar( $zone ) ) {
				continue;
			}
			$label = self::zone_label( (string) $zone );
			if ( '' !== $label && ! in_array( $label, $labels, true ) ) {
				$labels[] = $label;
			}
		}
		return ! empty( $labels ) ? implode( ', ', $labels ) : 'Not recorded';
	}

	/**
	 * Format a campaign targets map into plain words ("All pages" when none).
	 * Pure function.
	 *
	 * @param array<string,mixed> $targets Target dimensions and values.
	 */
	public static function format_targets( array $targets ): string {
		$dim_order = [
			'province' => 'Province',
			'riding'   => 'Riding',
			'org'      => 'Organisation',
			'topic'    => 'Topic',
		];

		$parts = [];
		foreach ( $dim_order as $dim => $heading ) {
			if ( empty( $targets[ $dim ] ) ) {
				continue;
			}
			$raw_vals = is_array( $targets[ $dim ] ) ? $targets[ $dim ] : [ $targets[ $dim ] ];
			$labels   = [];

			foreach ( $raw_vals as $val ) {
				if ( ! is_scalar( $val ) ) {
					continue;
				}
				$clean = strtolower( trim( (string) $val ) );
				if ( '' === $clean ) {
					continue;
				}
				$label = match ( $dim ) {
					'province' => class_exists( __NAMESPACE__ . '\\Context' )
						? Context::province_label( $clean )
						: ( self::PROVINCE_LABELS[ $clean ] ?? strtoupper( $clean ) ),
					'topic'    => class_exists( __NAMESPACE__ . '\\Context' )
						? Context::topic_label( $clean )
						: ( self::TOPIC_LABELS[ $clean ] ?? ucfirst( str_replace( '_', ' ', $clean ) ) ),
					default    => $clean,
				};
				if ( '' !== $label && ! in_array( $label, $labels, true ) ) {
					$labels[] = $label;
				}
			}

			if ( ! empty( $labels ) ) {
				$parts[] = $heading . ': ' . implode( ', ', $labels );
			}
		}

		return ! empty( $parts ) ? implode( '; ', $parts ) : 'All pages';
	}

	/**
	 * Plain-language label for an ad format type.
	 * Pure function.
	 */
	public static function ad_type_label( string $type ): string {
		$clean = strtolower( trim( $type ) );
		return match ( $clean ) {
			'image', ''       => 'Image',
			'sponsored_chart' => 'Sponsored chart',
			'html5'           => 'HTML5',
			default           => ucfirst( str_replace( [ '_', '-' ], ' ', $clean ) ),
		};
	}

	/**
	 * Whether a row looks like an internal test object (title or advertiser starts with "ZZ ").
	 * Pure function.
	 */
	public static function is_test_row( string $title, string $advertiser_name ): bool {
		return str_starts_with( ltrim( $title ), 'ZZ ' )
			|| str_starts_with( ltrim( $advertiser_name ), 'ZZ ' );
	}

	/**
	 * Whether an image URL is hosted on our own domain (http/https, exact host match).
	 * Pure function.
	 */
	public static function is_local_image_url( string $image_url, string $site_url ): bool {
		$img_trim  = trim( $image_url );
		$site_trim = trim( $site_url );
		if ( '' === $img_trim || '' === $site_trim ) {
			return false;
		}

		$img_scheme = strtolower( (string) parse_url( $img_trim, PHP_URL_SCHEME ) );
		if ( ! in_array( $img_scheme, [ 'http', 'https' ], true ) ) {
			return false;
		}

		$img_host  = strtolower( (string) parse_url( $img_trim, PHP_URL_HOST ) );
		$site_host = strtolower( (string) parse_url( $site_trim, PHP_URL_HOST ) );

		return '' !== $img_host && '' !== $site_host && $img_host === $site_host;
	}

	/**
	 * Guard a CSV cell against spreadsheet formula injection.
	 * Delegates to PublicTech\Core\csv_safe_cell when available.
	 * Pure function.
	 */
	public static function csv_safe( string $value ): string {
		if ( function_exists( '\PublicTech\Core\csv_safe_cell' ) ) {
			return \PublicTech\Core\csv_safe_cell( $value );
		}
		if ( '' === $value ) {
			return $value;
		}
		if ( preg_match( '/^-?\d+(?:\.\d+)?$/', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^[=+\-@\t\r]/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	// ── Table installation and cron ───────────────────────────────────────────

	/** Return the prefixed archive table name. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'govads_archive';
	}

	/** Install or upgrade the archive table on init when version option is below 1. */
	public function maybe_install(): void {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) >= self::DB_VERSION ) {
			return;
		}

		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$table} (
			ad_id           BIGINT UNSIGNED NOT NULL,
			campaign_id     BIGINT UNSIGNED NOT NULL DEFAULT 0,
			advertiser_name VARCHAR(200)    NOT NULL DEFAULT '',
			ad_type         VARCHAR(32)     NOT NULL DEFAULT 'image',
			title           VARCHAR(255)    NOT NULL DEFAULT '',
			image_url       VARCHAR(1000)   NOT NULL DEFAULT '',
			sponsor_text    VARCHAR(500)    NOT NULL DEFAULT '',
			target_url      VARCHAR(1000)   NOT NULL DEFAULT '',
			first_served    DATETIME        NOT NULL,
			last_served     DATETIME        NOT NULL,
			zones           TEXT            NOT NULL,
			targets         TEXT            NOT NULL,
			impressions     BIGINT UNSIGNED NOT NULL DEFAULT 0,
			sites           TEXT            NOT NULL,
			hidden          TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			hidden_reason   VARCHAR(500)    NOT NULL DEFAULT '',
			updated_at      DATETIME        NOT NULL,
			PRIMARY KEY  (ad_id),
			KEY idx_first_served (first_served),
			KEY idx_last_served  (last_served),
			KEY idx_hidden       (hidden),
			KEY idx_campaign     (campaign_id)
		) {$charset};";

		dbDelta( $sql );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
	}

	/** Schedule the daily archive refresh cron if not already scheduled. */
	public function maybe_schedule_cron(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:00:00' ), 'daily', self::CRON_HOOK );
		}
	}

	// ── First-impression capture and nightly refresh ──────────────────────────

	/**
	 * Snapshot an ad into the archive on its first recorded impression.
	 * Uses a per-request static cache, one indexed lookup, and INSERT IGNORE.
	 * Never throws or blocks tracking.
	 */
	public function on_impression_recorded( int $ad_id, int $zone_id = 0, int $campaign_id = 0, string $site_key = '' ): void {
		try {
			if ( $ad_id <= 0 || isset( self::$seen_ads[ $ad_id ] ) ) {
				return;
			}
			if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < self::DB_VERSION ) {
				return;
			}

			global $wpdb;
			$table = self::table();

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM `{$table}` WHERE ad_id = %d LIMIT 1",
					$ad_id
				)
			);
			// phpcs:enable

			if ( null !== $exists ) {
				self::$seen_ads[ $ad_id ] = true;
				return;
			}

			$ad = get_post( $ad_id );
			if ( ! $ad || 'govads_ad' !== $ad->post_type ) {
				self::$seen_ads[ $ad_id ] = true;
				return;
			}

			if ( $campaign_id <= 0 ) {
				$campaign_id = (int) get_post_meta( $ad_id, 'govads_ad_campaign_id', true );
			}

			$author_id       = (int) $ad->post_author;
			$advertiser_name = $this->resolve_advertiser_name( $author_id );
			$ad_type         = (string) ( get_post_meta( $ad_id, 'govads_ad_type', true ) ?: 'image' );
			$title           = (string) $ad->post_title;
			$target_url      = esc_url_raw( (string) get_post_meta( $ad_id, 'govads_ad_target_url', true ) );
			$image_url       = '';
			$sponsor_text    = '';

			if ( 'sponsored_chart' === $ad_type ) {
				$s_name       = trim( (string) get_post_meta( $ad_id, 'govads_ad_sponsor_name', true ) );
				$s_text       = trim( (string) get_post_meta( $ad_id, 'govads_ad_sponsor_text', true ) );
				$sponsor_text = '' !== $s_name
					? ( 'Sponsored by ' . $s_name . '.' . ( '' !== $s_text ? ' ' . $s_text : '' ) )
					: $s_text;
			} else {
				$image_id  = (int) get_post_meta( $ad_id, 'govads_ad_image_id', true );
				$candidate = $image_id > 0
					? (string) wp_get_attachment_url( $image_id )
					: (string) get_post_meta( $ad_id, 'govads_ad_image_url', true );
				if ( self::is_local_image_url( $candidate, home_url() ) ) {
					$image_url = esc_url_raw( $candidate );
				}
			}

			$zones = [];
			if ( $zone_id > 0 ) {
				$slug = sanitize_key( (string) get_post_meta( $zone_id, 'govads_zone_slug', true ) );
				if ( '' !== $slug ) {
					$zones[] = $slug;
				}
			}

			$targets = [];
			if ( $campaign_id > 0 ) {
				$raw_targets = get_post_meta( $campaign_id, 'govads_campaign_targets', true );
				if ( is_array( $raw_targets ) ) {
					$targets = class_exists( __NAMESPACE__ . '\\Context' )
						? Context::normalize( $raw_targets )
						: $raw_targets;
				}
			}

			$site_label = $this->site_label( $site_key );
			$sites      = '' !== $site_label ? [ $site_label ] : [ 'govdata.ca' ];
			$now        = gmdate( 'Y-m-d H:i:s' );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO `{$table}`
					 (ad_id, campaign_id, advertiser_name, ad_type, title, image_url, sponsor_text, target_url,
					  first_served, last_served, zones, targets, impressions, sites, hidden, hidden_reason, updated_at)
					 VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, 0, '', %s)",
					$ad_id,
					$campaign_id,
					$this->truncate( $advertiser_name, 200 ),
					$this->truncate( $ad_type, 32 ),
					$this->truncate( $title, 255 ),
					$this->truncate( $image_url, 1000 ),
					$this->truncate( $sponsor_text, 500 ),
					$this->truncate( $target_url, 1000 ),
					$now,
					$now,
					(string) wp_json_encode( $zones ),
					(string) wp_json_encode( ! empty( $targets ) ? $targets : new \stdClass() ),
					1,
					(string) wp_json_encode( $sites ),
					$now
				)
			);
			// phpcs:enable

			self::$seen_ads[ $ad_id ] = true;
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Refresh last_served, zones, impressions, sites, and targets for archived
	 * ads from the daily rollup and raw impression tables.
	 *
	 * @param int $limit Maximum number of archive rows to update in one run.
	 * @return int Number of rows refreshed.
	 */
	public function refresh( int $limit = 500 ): int {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < self::DB_VERSION ) {
			return 0;
		}

		global $wpdb;
		$limit       = max( 1, $limit );
		$table       = self::table();
		$daily_table = DB::table( 'daily_stats' );
		$imp_table   = DB::table( 'impressions' );
		$now         = gmdate( 'Y-m-d H:i:s' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ad_id, campaign_id, first_served, last_served, zones, targets, impressions, sites
				 FROM `{$table}`
				 ORDER BY updated_at ASC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( empty( $rows ) ) {
			return 0;
		}

		$updated = 0;

		foreach ( $rows as $row ) {
			$ad_id       = (int) $row['ad_id'];
			$campaign_id = (int) $row['campaign_id'];

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$daily_agg = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(impressions), 0) AS imp, MAX(stat_date) AS max_date
					 FROM `{$daily_table}`
					 WHERE ad_id = %d",
					$ad_id
				),
				ARRAY_A
			);

			$daily_imp  = (int) ( $daily_agg['imp'] ?? 0 );
			$daily_date = (string) ( $daily_agg['max_date'] ?? '' );

			if ( '' !== $daily_date ) {
				$next_day = gmdate( 'Y-m-d', strtotime( $daily_date . ' +1 day UTC' ) ) . ' 00:00:00';
				$raw_unrolled = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM `{$imp_table}` WHERE ad_id = %d AND created_at >= %s",
						$ad_id,
						$next_day
					)
				);
			} else {
				$raw_unrolled = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM `{$imp_table}` WHERE ad_id = %d",
						$ad_id
					)
				);
			}

			$raw_max_created = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT MAX(created_at) FROM `{$imp_table}` WHERE ad_id = %d",
					$ad_id
				)
			);

			$zone_ids_daily = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT zone_id FROM `{$daily_table}` WHERE ad_id = %d AND zone_id > 0",
					$ad_id
				)
			);
			$zone_ids_raw = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT zone_id FROM `{$imp_table}` WHERE ad_id = %d AND zone_id > 0",
					$ad_id
				)
			);

			$site_keys_daily = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT site_key FROM `{$daily_table}` WHERE ad_id = %d",
					$ad_id
				)
			);
			$site_keys_raw = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT site_key FROM `{$imp_table}` WHERE ad_id = %d",
					$ad_id
				)
			);
			// phpcs:enable

			$impressions = max( (int) $row['impressions'], $daily_imp + $raw_unrolled );

			$last_served = (string) $row['last_served'];
			if ( '' !== $raw_max_created && $raw_max_created > $last_served ) {
				$last_served = $raw_max_created;
			}
			if ( '' !== $daily_date ) {
				$daily_end = $daily_date . ' 23:59:59';
				if ( substr( $last_served, 0, 10 ) < $daily_date ) {
					$last_served = $daily_end;
				}
			}

			$existing_zones = json_decode( (string) $row['zones'], true );
			$zones          = is_array( $existing_zones ) ? array_values( array_filter( array_map( 'sanitize_key', $existing_zones ) ) ) : [];
			$all_zone_ids   = array_unique( array_map( 'intval', array_merge( $zone_ids_daily ?: [], $zone_ids_raw ?: [] ) ) );
			foreach ( $all_zone_ids as $zid ) {
				if ( $zid <= 0 ) {
					continue;
				}
				$slug = sanitize_key( (string) get_post_meta( $zid, 'govads_zone_slug', true ) );
				if ( '' !== $slug && ! in_array( $slug, $zones, true ) ) {
					$zones[] = $slug;
				}
			}

			$existing_sites = json_decode( (string) $row['sites'], true );
			$sites          = is_array( $existing_sites ) ? array_values( array_filter( array_map( 'strval', $existing_sites ) ) ) : [];
			$all_site_keys  = array_unique( array_map( 'strval', array_merge( $site_keys_daily ?: [], $site_keys_raw ?: [] ) ) );
			foreach ( $all_site_keys as $sk ) {
				$label = $this->site_label( $sk );
				if ( '' !== $label && ! in_array( $label, $sites, true ) ) {
					$sites[] = $label;
				}
			}
			if ( empty( $sites ) ) {
				$sites = [ 'govdata.ca' ];
			}

			$targets_json = (string) $row['targets'];
			if ( $campaign_id > 0 && 'govads_campaign' === get_post_type( $campaign_id ) ) {
				$raw_targets = get_post_meta( $campaign_id, 'govads_campaign_targets', true );
				if ( is_array( $raw_targets ) ) {
					$norm         = class_exists( __NAMESPACE__ . '\\Context' )
						? Context::normalize( $raw_targets )
						: $raw_targets;
					$targets_json = (string) wp_json_encode( ! empty( $norm ) ? $norm : new \stdClass() );
				} else {
					$targets_json = '{}';
				}
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$table}`
					 SET last_served = %s,
					     zones       = %s,
					     targets     = %s,
					     impressions = %d,
					     sites       = %s,
					     updated_at  = %s
					 WHERE ad_id = %d",
					$last_served,
					(string) wp_json_encode( $zones ),
					$targets_json,
					$impressions,
					(string) wp_json_encode( $sites ),
					$now,
					$ad_id
				)
			);
			// phpcs:enable

			$updated++;
		}

		return $updated;
	}

	// ── Rewrite rules and public endpoints ────────────────────────────────────

	public function register_rewrite(): void {
		add_rewrite_rule(
			'^ad-archive/?$',
			'index.php?' . self::QUERY_VAR . '=page',
			'top'
		);
		add_rewrite_rule(
			'^ad-archive\.csv$',
			'index.php?' . self::QUERY_VAR . '=csv',
			'top'
		);

		if ( (int) get_option( self::REWRITE_VERSION_OPTION, 0 ) < self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_VERSION_OPTION, self::REWRITE_VERSION, true );
		}
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public function maybe_render(): void {
		$mode = (string) get_query_var( self::QUERY_VAR );
		if ( '' === $mode ) {
			return;
		}

		if ( 'csv' === $mode ) {
			$this->render_csv();
			exit;
		}

		if ( 'page' === $mode ) {
			$this->render_public_page();
			exit;
		}
	}

	private function render_public_page(): void {
		status_header( 200 );
		header( 'Cache-Control: public, max-age=600', true );

		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				$rel_path = '/assets/css/ad-services.css';
				if ( is_file( get_stylesheet_directory() . $rel_path ) ) {
					wp_enqueue_style(
						'govads-portal',
						get_stylesheet_directory_uri() . $rel_path,
						[],
						GOVADS_VERSION
					);
				} elseif ( is_file( get_template_directory() . $rel_path ) ) {
					wp_enqueue_style(
						'govads-portal',
						get_template_directory_uri() . $rel_path,
						[],
						GOVADS_VERSION
					);
				}
			},
			20
		);

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		$q     = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['q'] ) ) : '';
		$year  = isset( $_GET['year'] ) ? (int) $_GET['year'] : 0;
		$sort  = isset( $_GET['sort'] ) ? sanitize_key( (string) $_GET['sort'] ) : 'last_served';
		$dir   = isset( $_GET['dir'] ) ? strtolower( sanitize_key( (string) $_GET['dir'] ) ) : 'desc';
		$paged = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable

		if ( $year < 2000 || $year > 2100 ) {
			$year = 0;
		}
		if ( ! in_array( $dir, [ 'asc', 'desc' ], true ) ) {
			$dir = 'desc';
		}

		$result     = $this->query_public_rows( $q, $year, $sort, $dir, $paged, self::PER_PAGE );
		$rows       = $result['rows'];
		$total      = $result['total'];
		$total_page = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$years      = $this->available_years();
		$show_spend = (bool) get_option( self::SHOW_SPEND_OPTION, false );
		$site_url   = home_url();
		$policy_url = class_exists( __NAMESPACE__ . '\\Policy' ) ? Policy::policy_url() : home_url( '/docs/advertising-policy/' );

		$csv_args = [];
		if ( '' !== $q ) {
			$csv_args['q'] = $q;
		}
		if ( $year > 0 ) {
			$csv_args['year'] = $year;
		}
		$csv_url = add_query_arg( $csv_args, home_url( '/ad-archive.csv' ) );

		$base_url = home_url( '/ad-archive/' );
		$sort_url = static function ( string $col ) use ( $base_url, $q, $year, $sort, $dir ): string {
			$next_dir = ( $sort === $col && 'desc' === $dir ) ? 'asc' : 'desc';
			$args     = [
				'sort' => $col,
				'dir'  => $next_dir,
			];
			if ( '' !== $q ) {
				$args['q'] = $q;
			}
			if ( $year > 0 ) {
				$args['year'] = $year;
			}
			return add_query_arg( $args, $base_url );
		};

		$sort_indicator = static function ( string $col ) use ( $sort, $dir ): string {
			if ( $sort !== $col ) {
				return '';
			}
			return 'asc' === $dir ? ' ^' : ' v';
		};

		get_header();
		?>
		<style>
			.govads-arch-wrap { max-width: 1280px; margin: 24px auto; padding: 0 16px; }
			.govads-arch-intro { margin: 0 0 16px; line-height: 1.6; max-width: 78ch; }
			.govads-arch-filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin: 0 0 18px; }
			.govads-arch-filters label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; }
			.govads-arch-filters input[type="search"],
			.govads-arch-filters select { padding: 6px 10px; min-width: 180px; }
			.govads-arch-actions { display: flex; gap: 10px; align-items: center; margin-left: auto; }
			.govads-arch-table-wrap { overflow-x: auto; }
			.govads-arch-thumb { max-width: 160px; width: auto; height: auto; display: block; border: 1px solid var(--line, #243042); border-radius: 3px; }
			.govads-arch-sponsor { font-size: 12px; line-height: 1.45; max-width: 240px; }
			.govads-arch-sub { font-size: 11px; color: var(--ink-2, #7a869a); margin-top: 2px; word-break: break-all; }
			.govads-arch-pager { display: flex; justify-content: space-between; align-items: center; margin-top: 16px; flex-wrap: wrap; gap: 10px; }
			.govads-arch-pager a { margin: 0 6px; }
		</style>
		<main id="pt-main" tabindex="-1">
			<div class="govads-arch-wrap">
				<div class="panel corner">
					<div class="hd">
						<h1><?php esc_html_e( 'Public Ad Archive', 'govdata-ad-services' ); ?></h1>
					</div>
					<div class="bd">
						<p class="govads-arch-intro">
							<?php esc_html_e( 'This archive lists every ad that has run on govdata.ca and on partner sites, from the day it first served. We publish it voluntarily so readers can see who advertises here. We do not accept political or issue ads, so none appear here. Impressions are shown as ranges.', 'govdata-ad-services' ); ?>
							<a href="<?php echo esc_url( $policy_url ); ?>"><?php esc_html_e( 'Read our advertising policy', 'govdata-ad-services' ); ?></a>.
						</p>

						<form class="govads-arch-filters" method="get" action="<?php echo esc_url( $base_url ); ?>">
							<label>
								<span><?php esc_html_e( 'Search advertiser', 'govdata-ad-services' ); ?></span>
								<input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Advertiser name or company', 'govdata-ad-services' ); ?>">
							</label>
							<label>
								<span><?php esc_html_e( 'Year', 'govdata-ad-services' ); ?></span>
								<select name="year">
									<option value=""><?php esc_html_e( 'All years', 'govdata-ad-services' ); ?></option>
									<?php foreach ( $years as $y ) : ?>
										<option value="<?php echo esc_attr( (string) $y ); ?>" <?php selected( $year, $y ); ?>>
											<?php echo esc_html( (string) $y ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</label>
							<button type="submit" class="cta"><?php esc_html_e( 'Filter', 'govdata-ad-services' ); ?></button>
							<?php if ( '' !== $q || $year > 0 ) : ?>
								<a href="<?php echo esc_url( $base_url ); ?>"><?php esc_html_e( 'Clear', 'govdata-ad-services' ); ?></a>
							<?php endif; ?>
							<div class="govads-arch-actions">
								<a class="cta" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Download CSV', 'govdata-ad-services' ); ?></a>
							</div>
						</form>

						<?php if ( empty( $rows ) ) : ?>
							<p><?php esc_html_e( 'No ads match these filters yet.', 'govdata-ad-services' ); ?></p>
						<?php else : ?>
							<div class="govads-arch-table-wrap">
								<table class="ads-table">
									<thead>
										<tr>
											<th><a href="<?php echo esc_url( $sort_url( 'advertiser' ) ); ?>"><?php echo esc_html__( 'Advertiser', 'govdata-ad-services' ) . esc_html( $sort_indicator( 'advertiser' ) ); ?></a></th>
											<th><a href="<?php echo esc_url( $sort_url( 'ad' ) ); ?>"><?php echo esc_html__( 'Ad', 'govdata-ad-services' ) . esc_html( $sort_indicator( 'ad' ) ); ?></a></th>
											<th><a href="<?php echo esc_url( $sort_url( 'format' ) ); ?>"><?php echo esc_html__( 'Format', 'govdata-ad-services' ) . esc_html( $sort_indicator( 'format' ) ); ?></a></th>
											<th><?php esc_html_e( 'Creative', 'govdata-ad-services' ); ?></th>
											<th><a href="<?php echo esc_url( $sort_url( 'first_served' ) ); ?>"><?php echo esc_html__( 'First served', 'govdata-ad-services' ) . esc_html( $sort_indicator( 'first_served' ) ); ?></a></th>
											<th><a href="<?php echo esc_url( $sort_url( 'last_served' ) ); ?>"><?php echo esc_html__( 'Last served', 'govdata-ad-services' ) . esc_html( $sort_indicator( 'last_served' ) ); ?></a></th>
											<th><?php esc_html_e( 'Placements', 'govdata-ad-services' ); ?></th>
											<th><?php esc_html_e( 'Targets', 'govdata-ad-services' ); ?></th>
											<th><?php esc_html_e( 'Sites', 'govdata-ad-services' ); ?></th>
											<th><a href="<?php echo esc_url( $sort_url( 'impressions' ) ); ?>"><?php echo esc_html__( 'Impressions', 'govdata-ad-services' ) . esc_html( $sort_indicator( 'impressions' ) ); ?></a></th>
											<?php if ( $show_spend ) : ?>
												<th><?php esc_html_e( 'Spend', 'govdata-ad-services' ); ?></th>
											<?php endif; ?>
										</tr>
									</thead>
									<tbody>
										<?php
										foreach ( $rows as $row ) :
											$ad_type     = (string) ( $row['ad_type'] ?? 'image' );
											$image_url   = (string) ( $row['image_url'] ?? '' );
											$sponsor_txt = (string) ( $row['sponsor_text'] ?? '' );
											$target_url  = (string) ( $row['target_url'] ?? '' );
											$target_host = '' !== $target_url ? (string) wp_parse_url( $target_url, PHP_URL_HOST ) : '';
											$zones_arr   = json_decode( (string) ( $row['zones'] ?? '[]' ), true );
											$targets_arr = json_decode( (string) ( $row['targets'] ?? '{}' ), true );
											$sites_arr   = json_decode( (string) ( $row['sites'] ?? '[]' ), true );
											$sites_str   = is_array( $sites_arr ) && ! empty( $sites_arr )
												? implode( ', ', array_map( 'strval', $sites_arr ) )
												: 'govdata.ca';
											?>
											<tr>
												<td><?php echo esc_html( (string) $row['advertiser_name'] ); ?></td>
												<td>
													<div><?php echo esc_html( (string) $row['title'] ); ?></div>
													<?php if ( '' !== $target_host ) : ?>
														<div class="govads-arch-sub"><?php echo esc_html( $target_host ); ?></div>
													<?php endif; ?>
												</td>
												<td><?php echo esc_html( self::ad_type_label( $ad_type ) ); ?></td>
												<td>
													<?php if ( 'sponsored_chart' === $ad_type ) : ?>
														<div class="govads-arch-sponsor"><?php echo esc_html( $sponsor_txt ); ?></div>
													<?php elseif ( self::is_local_image_url( $image_url, $site_url ) ) : ?>
														<img class="govads-arch-thumb" src="<?php echo esc_url( $image_url ); ?>" alt="<?php echo esc_attr( (string) $row['title'] ); ?>" loading="lazy" decoding="async">
													<?php else : ?>
														<span class="govads-arch-sub"><?php esc_html_e( 'Image unavailable', 'govdata-ad-services' ); ?></span>
													<?php endif; ?>
												</td>
												<td><?php echo esc_html( substr( (string) $row['first_served'], 0, 10 ) ); ?></td>
												<td><?php echo esc_html( substr( (string) $row['last_served'], 0, 10 ) ); ?></td>
												<td><?php echo esc_html( self::format_zones( is_array( $zones_arr ) ? $zones_arr : [] ) ); ?></td>
												<td><?php echo esc_html( self::format_targets( is_array( $targets_arr ) ? $targets_arr : [] ) ); ?></td>
												<td><?php echo esc_html( $sites_str ); ?></td>
												<td><?php echo esc_html( self::impression_range( (int) $row['impressions'] ) ); ?></td>
												<?php if ( $show_spend ) : ?>
													<td><?php echo esc_html( $this->campaign_spend( (int) $row['campaign_id'] ) ); ?></td>
												<?php endif; ?>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>

							<div class="govads-arch-pager">
								<span>
									<?php
									printf(
										/* translators: 1: current page, 2: total pages, 3: total ads */
										esc_html__( 'Page %1$d of %2$d (%3$d ads)', 'govdata-ad-services' ),
										(int) $paged,
										(int) $total_page,
										(int) $total
									);
									?>
								</span>
								<div>
									<?php
									$pager_args = [
										'sort' => $sort,
										'dir'  => $dir,
									];
									if ( '' !== $q ) {
										$pager_args['q'] = $q;
									}
									if ( $year > 0 ) {
										$pager_args['year'] = $year;
									}
									if ( $paged > 1 ) :
										$prev_url = add_query_arg( array_merge( $pager_args, [ 'paged' => $paged - 1 ] ), $base_url );
										?>
										<a href="<?php echo esc_url( $prev_url ); ?>"><?php esc_html_e( 'Previous', 'govdata-ad-services' ); ?></a>
									<?php endif; ?>
									<?php
									if ( $paged < $total_page ) :
										$next_url = add_query_arg( array_merge( $pager_args, [ 'paged' => $paged + 1 ] ), $base_url );
										?>
										<a href="<?php echo esc_url( $next_url ); ?>"><?php esc_html_e( 'Next', 'govdata-ad-services' ); ?></a>
									<?php endif; ?>
								</div>
							</div>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</main>
		<?php
		get_footer();
	}

	private function render_csv(): void {
		status_header( 200 );
		header( 'X-Robots-Tag: noindex', true );
		header( 'Cache-Control: public, max-age=600', true );
		header( 'Content-Type: text/csv; charset=utf-8', true );
		header( 'Content-Disposition: attachment; filename="govdata-ad-archive.csv"', true );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		$q    = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['q'] ) ) : '';
		$year = isset( $_GET['year'] ) ? (int) $_GET['year'] : 0;
		// phpcs:enable
		if ( $year < 2000 || $year > 2100 ) {
			$year = 0;
		}

		$result     = $this->query_public_rows( $q, $year, 'last_served', 'desc', 1, 0 );
		$rows       = $result['rows'];
		$show_spend = (bool) get_option( self::SHOW_SPEND_OPTION, false );
		$site_url   = home_url();

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			return;
		}

		$write_row = static function ( array $cells ) use ( $out ): void {
			$safe = [];
			foreach ( $cells as $cell ) {
				$safe[] = self::csv_safe( (string) $cell );
			}
			fputcsv( $out, $safe );
		};

		$headers = [
			'ad_id',
			'advertiser',
			'title',
			'format',
			'image_url',
			'sponsor_text',
			'target_url',
			'first_served',
			'last_served',
			'placements',
			'targets',
			'sites',
			'impressions_range',
		];
		if ( $show_spend ) {
			$headers[] = 'spend';
		}
		$write_row( $headers );

		foreach ( $rows as $row ) {
			$ad_type     = (string) ( $row['ad_type'] ?? 'image' );
			$raw_img     = (string) ( $row['image_url'] ?? '' );
			$safe_img    = self::is_local_image_url( $raw_img, $site_url ) ? $raw_img : '';
			$zones_arr   = json_decode( (string) ( $row['zones'] ?? '[]' ), true );
			$targets_arr = json_decode( (string) ( $row['targets'] ?? '{}' ), true );
			$sites_arr   = json_decode( (string) ( $row['sites'] ?? '[]' ), true );
			$sites_str   = is_array( $sites_arr ) && ! empty( $sites_arr )
				? implode( ', ', array_map( 'strval', $sites_arr ) )
				: 'govdata.ca';

			$line = [
				(string) $row['ad_id'],
				(string) $row['advertiser_name'],
				(string) $row['title'],
				self::ad_type_label( $ad_type ),
				$safe_img,
				(string) ( $row['sponsor_text'] ?? '' ),
				(string) ( $row['target_url'] ?? '' ),
				substr( (string) $row['first_served'], 0, 10 ),
				substr( (string) $row['last_served'], 0, 10 ),
				self::format_zones( is_array( $zones_arr ) ? $zones_arr : [] ),
				self::format_targets( is_array( $targets_arr ) ? $targets_arr : [] ),
				$sites_str,
				self::impression_range( (int) $row['impressions'] ),
			];

			if ( $show_spend ) {
				$line[] = $this->campaign_spend( (int) $row['campaign_id'] );
			}

			$write_row( $line );
		}

		fclose( $out );
	}

	// ── Admin submenu and handlers ────────────────────────────────────────────

	public function register_admin_menu(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_submenu_page(
			'govads',
			__( 'Ad archive', 'govdata-ad-services' ),
			__( 'Ad archive', 'govdata-ad-services' ),
			'manage_options',
			'govads-archive',
			[ $this, 'page_admin_archive' ]
		);
	}

	public function page_admin_archive(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		global $wpdb;
		$table      = self::table();
		$show_spend = (bool) get_option( self::SHOW_SPEND_OPTION, false );
		$rows       = [];

		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) >= self::DB_VERSION ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ad_id, campaign_id, advertiser_name, ad_type, title, first_served, last_served, impressions, hidden, hidden_reason
					 FROM `{$table}`
					 ORDER BY last_served DESC
					 LIMIT %d",
					200
				),
				ARRAY_A
			) ?: [];
			// phpcs:enable
		}
		?>
		<div class="wrap govads-admin-wrap">
			<h1><?php esc_html_e( 'Ad archive', 'govdata-ad-services' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Public transparency page:', 'govdata-ad-services' ); ?>
				<a href="<?php echo esc_url( home_url( '/ad-archive/' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( home_url( '/ad-archive/' ) ); ?></a>
			</p>

			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Archive settings saved.', 'govdata-ad-services' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['refreshed'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					printf(
						/* translators: %d: number of archive rows refreshed */
						esc_html__( 'Archive refreshed (%d rows updated).', 'govdata-ad-services' ),
						(int) $_GET['refreshed'] // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					);
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Row visibility updated.', 'govdata-ad-services' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['error'] ) && 'reason_required' === sanitize_key( (string) $_GET['error'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Please enter a reason before hiding or unhiding an archive row.', 'govdata-ad-services' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Settings', 'govdata-ad-services' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'govads_archive_settings' ); ?>
				<input type="hidden" name="action" value="govads_archive_save_settings">
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Spend column', 'govdata-ad-services' ); ?></th>
						<td>
							<label for="govads_archive_show_spend">
								<input type="checkbox" id="govads_archive_show_spend" name="show_spend" value="1" <?php checked( $show_spend ); ?>>
								<?php esc_html_e( 'Show spend column in the public archive and CSV', 'govdata-ad-services' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Shows what each advertiser paid. Off unless the owner decides to publish it.', 'govdata-ad-services' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'govdata-ad-services' ) ); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Manual refresh', 'govdata-ad-services' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:20px">
				<?php wp_nonce_field( 'govads_archive_refresh_now' ); ?>
				<input type="hidden" name="action" value="govads_archive_refresh_now">
				<p class="description"><?php esc_html_e( 'Update impression counts, dates, placements, targets, and sites from the rollup and raw event tables now.', 'govdata-ad-services' ); ?></p>
				<?php submit_button( __( 'Refresh now', 'govdata-ad-services' ), 'secondary', 'submit', false ); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Archived ads', 'govdata-ad-services' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Archive rows are permanent. Hide a row for legal reasons only, and record the reason.', 'govdata-ad-services' ); ?></p>

			<?php if ( empty( $rows ) ) : ?>
				<p><?php esc_html_e( 'No ads have been archived yet.', 'govdata-ad-services' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Ad ID', 'govdata-ad-services' ); ?></th>
							<th><?php esc_html_e( 'Advertiser', 'govdata-ad-services' ); ?></th>
							<th><?php esc_html_e( 'Ad', 'govdata-ad-services' ); ?></th>
							<th><?php esc_html_e( 'Dates', 'govdata-ad-services' ); ?></th>
							<th><?php esc_html_e( 'Impressions', 'govdata-ad-services' ); ?></th>
							<th><?php esc_html_e( 'Visibility', 'govdata-ad-services' ); ?></th>
							<th><?php esc_html_e( 'Hide / Unhide', 'govdata-ad-services' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $rows as $r ) :
							$ad_id     = (int) $r['ad_id'];
							$is_hidden = 1 === (int) $r['hidden'];
							?>
							<tr>
								<td><?php echo esc_html( (string) $ad_id ); ?></td>
								<td><?php echo esc_html( (string) $r['advertiser_name'] ); ?></td>
								<td>
									<strong><?php echo esc_html( (string) $r['title'] ); ?></strong>
									(<?php echo esc_html( self::ad_type_label( (string) $r['ad_type'] ) ); ?>)
								</td>
								<td>
									<?php echo esc_html( substr( (string) $r['first_served'], 0, 10 ) ); ?>
									<?php esc_html_e( 'to', 'govdata-ad-services' ); ?>
									<?php echo esc_html( substr( (string) $r['last_served'], 0, 10 ) ); ?>
								</td>
								<td>
									<?php echo esc_html( number_format_i18n( (int) $r['impressions'] ) ); ?>
									<br><small><?php echo esc_html( self::impression_range( (int) $r['impressions'] ) ); ?></small>
								</td>
								<td>
									<?php if ( $is_hidden ) : ?>
										<span class="govads-status rejected"><?php esc_html_e( 'Hidden', 'govdata-ad-services' ); ?></span>
									<?php else : ?>
										<span class="govads-status approved"><?php esc_html_e( 'Visible', 'govdata-ad-services' ); ?></span>
									<?php endif; ?>
									<?php if ( '' !== (string) $r['hidden_reason'] ) : ?>
										<p style="margin:4px 0 0;font-size:12px"><?php echo esc_html( (string) $r['hidden_reason'] ); ?></p>
									<?php endif; ?>
								</td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( 'govads_archive_hide_' . $ad_id ); ?>
										<input type="hidden" name="action" value="govads_archive_toggle_hide">
										<input type="hidden" name="ad_id" value="<?php echo esc_attr( (string) $ad_id ); ?>">
										<input type="hidden" name="hide" value="<?php echo $is_hidden ? '0' : '1'; ?>">
										<input type="text" name="reason" required
											placeholder="<?php esc_attr_e( 'Required reason', 'govdata-ad-services' ); ?>"
											style="width:180px;margin-bottom:4px;font-size:12px">
										<button type="submit" class="button button-small">
											<?php echo $is_hidden ? esc_html__( 'Unhide', 'govdata-ad-services' ) : esc_html__( 'Hide', 'govdata-ad-services' ); ?>
										</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	public function handle_save_settings(): void {
		check_admin_referer( 'govads_archive_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$show_spend = ! empty( $_POST['show_spend'] );
		update_option( self::SHOW_SPEND_OPTION, $show_spend ? 1 : 0, false );

		wp_safe_redirect( admin_url( 'admin.php?page=govads-archive&saved=1' ) );
		exit;
	}

	public function handle_refresh_now(): void {
		check_admin_referer( 'govads_archive_refresh_now' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		$count = $this->refresh( 500 );
		wp_safe_redirect( admin_url( 'admin.php?page=govads-archive&refreshed=' . $count ) );
		exit;
	}

	public function handle_toggle_hide(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		$ad_id  = (int) ( $_POST['ad_id'] ?? 0 );
		$hide   = ! empty( $_POST['hide'] ) ? 1 : 0;
		$reason = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['reason'] ?? '' ) ) ) );
		// phpcs:enable

		check_admin_referer( 'govads_archive_hide_' . $ad_id );

		if ( $ad_id <= 0 || '' === $reason ) {
			wp_safe_redirect( admin_url( 'admin.php?page=govads-archive&error=reason_required' ) );
			exit;
		}

		global $wpdb;
		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET hidden = %d, hidden_reason = %s, updated_at = %s WHERE ad_id = %d",
				$hide,
				$this->truncate( $reason, 500 ),
				gmdate( 'Y-m-d H:i:s' ),
				$ad_id
			)
		);
		// phpcs:enable

		wp_safe_redirect( admin_url( 'admin.php?page=govads-archive&updated=1' ) );
		exit;
	}

	// ── Private query and lookup helpers ──────────────────────────────────────

	/**
	 * Query visible public archive rows with optional search, year, sort, and paging.
	 *
	 * @return array{ rows: array<int,array<string,mixed>>, total: int }
	 */
	private function query_public_rows( string $q, int $year, string $sort, string $dir, int $paged, int $per_page ): array {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < self::DB_VERSION ) {
			return [ 'rows' => [], 'total' => 0 ];
		}

		global $wpdb;
		$table  = self::table();
		$where  = [ 'hidden = 0' ];
		$params = [];

		if ( (bool) apply_filters( 'govads_archive_hide_test', true ) ) {
			$where[]  = 'title NOT LIKE %s';
			$params[] = 'ZZ %';
			$where[]  = 'advertiser_name NOT LIKE %s';
			$params[] = 'ZZ %';
		}

		if ( '' !== $q ) {
			$where[]  = 'advertiser_name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $q ) . '%';
		}

		if ( $year > 0 ) {
			$where[]  = 'first_served <= %s';
			$params[] = sprintf( '%04d-12-31 23:59:59', $year );
			$where[]  = 'last_served >= %s';
			$params[] = sprintf( '%04d-01-01 00:00:00', $year );
		}

		$where_sql = implode( ' AND ', $where );

		$sort_map = [
			'advertiser'   => 'advertiser_name',
			'ad'           => 'title',
			'format'       => 'ad_type',
			'first_served' => 'first_served',
			'last_served'  => 'last_served',
			'impressions'  => 'impressions',
		];
		$order_col = $sort_map[ $sort ] ?? 'last_served';
		$order_dir = 'asc' === $dir ? 'ASC' : 'DESC';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where_sql}";
		$total     = empty( $params )
			? (int) $wpdb->get_var( $count_sql )
			: (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$params ) );

		if ( $total <= 0 ) {
			return [ 'rows' => [], 'total' => 0 ];
		}

		$select_sql = "SELECT ad_id, campaign_id, advertiser_name, ad_type, title, image_url, sponsor_text, target_url,
		                      first_served, last_served, zones, targets, impressions, sites
		               FROM `{$table}`
		               WHERE {$where_sql}
		               ORDER BY {$order_col} {$order_dir}, ad_id DESC";

		if ( $per_page > 0 ) {
			$offset      = ( max( 1, $paged ) - 1 ) * $per_page;
			$select_sql .= ' LIMIT %d OFFSET %d';
			$row_params  = array_merge( $params, [ $per_page, $offset ] );
			$rows        = $wpdb->get_results( $wpdb->prepare( $select_sql, ...$row_params ), ARRAY_A ) ?: [];
		} else {
			$rows = empty( $params )
				? ( $wpdb->get_results( $select_sql, ARRAY_A ) ?: [] )
				: ( $wpdb->get_results( $wpdb->prepare( $select_sql, ...$params ), ARRAY_A ) ?: [] );
		}
		// phpcs:enable

		return [
			'rows'  => $rows,
			'total' => $total,
		];
	}

	/**
	 * Distinct years present in visible archive rows, descending.
	 *
	 * @return int[]
	 */
	private function available_years(): array {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < self::DB_VERSION ) {
			return [];
		}

		global $wpdb;
		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$range = $wpdb->get_row(
			"SELECT MIN(YEAR(first_served)) AS min_y, MAX(YEAR(last_served)) AS max_y
			 FROM `{$table}`
			 WHERE hidden = 0",
			ARRAY_A
		);
		// phpcs:enable

		$min_y = (int) ( $range['min_y'] ?? 0 );
		$max_y = (int) ( $range['max_y'] ?? 0 );
		if ( $min_y < 2000 || $max_y < $min_y || $max_y > 2100 ) {
			return [];
		}

		$years = [];
		for ( $y = $max_y; $y >= $min_y; $y-- ) {
			$years[] = $y;
		}
		return $years;
	}

	private function resolve_advertiser_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return __( 'Unknown advertiser', 'govdata-ad-services' );
		}
		$company = trim( (string) get_user_meta( $user_id, 'govads_company', true ) );
		if ( '' !== $company ) {
			return $company;
		}
		$user = get_user_by( 'id', $user_id );
		if ( $user && '' !== trim( (string) $user->display_name ) ) {
			return trim( (string) $user->display_name );
		}
		return __( 'Unknown advertiser', 'govdata-ad-services' );
	}

	private function site_label( string $site_key ): string {
		if ( class_exists( __NAMESPACE__ . '\\Auth' ) ) {
			$auth = Auth::instance();
			if ( method_exists( $auth, 'label_for_site_key' ) ) {
				return (string) $auth->label_for_site_key( $site_key );
			}
		}
		return '' === $site_key ? 'govdata.ca' : $site_key;
	}

	private function campaign_spend( int $campaign_id ): string {
		if ( $campaign_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return '';
		}
		$order_id = (int) get_post_meta( $campaign_id, 'govads_campaign_order_id', true );
		if ( $order_id <= 0 ) {
			return '';
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}
		$currency = trim( (string) $order->get_currency() );
		$total    = number_format( (float) $order->get_total(), 2, '.', '' );
		return '' !== $currency ? $currency . ' ' . $total : $total;
	}

	private function truncate( string $value, int $max_len ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $max_len, 'UTF-8' );
		}
		return substr( $value, 0, $max_len );
	}
}
