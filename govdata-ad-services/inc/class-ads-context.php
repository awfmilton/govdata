<?php
/**
 * Page context, contextual targeting, signed context tokens, and inventory counts.
 *
 * Page context is built solely from the queried WordPress object, never from
 * visitor state (no cookies, IP address, or user data). Pure static helpers
 * have no WordPress runtime dependency so they can be unit tested directly.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Context {

	/** Supported targeting dimensions. */
	public const DIMENSIONS = [
		'province',
		'riding',
		'org',
		'topic',
	];

	/** Federal riding two-digit prefix to two-letter province or territory code. */
	public const PREFIX_TO_PROVINCE = [
		'10' => 'nl',
		'11' => 'pe',
		'12' => 'ns',
		'13' => 'nb',
		'24' => 'qc',
		'35' => 'on',
		'46' => 'mb',
		'47' => 'sk',
		'48' => 'ab',
		'59' => 'bc',
		'60' => 'yt',
		'61' => 'nt',
		'62' => 'nu',
	];

	/** Two-letter province or territory codes to display names. */
	public const PROVINCE_LABELS = [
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

	/** Supported page topics to display labels. */
	public const TOPIC_LABELS = [
		'home'          => 'Home page',
		'riding_report' => 'Riding reports',
		'entity_report' => 'Organisation reports',
		'chart'         => 'Chart pages',
		'other'         => 'Other pages',
	];

	private const CATALOG_TRANSIENT = 'govads_targets_catalog_v1';
	private const MAX_INVENTORY_ROWS = 12;

	private static ?self $instance = null;

	/** @var array<string,string> Per-request cache of URL path to topic slug. */
	private static array $path_topic_cache = [];

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	// ── Pure static helpers ───────────────────────────────────────────────────

	/**
	 * Map a 5-digit Canadian federal riding number to its two-letter province code.
	 * Returns '' for invalid or unknown riding numbers.
	 */
	public static function province_for_riding( string $fed ): string {
		$clean = trim( $fed );
		if ( ! preg_match( '/^\d{5}$/', $clean ) ) {
			return '';
		}
		$prefix = substr( $clean, 0, 2 );
		return self::PREFIX_TO_PROVINCE[ $prefix ] ?? '';
	}

	/**
	 * Keep only known dimensions and valid, unique values in original order.
	 * Drops empty dimensions so run-of-site normalizes to [].
	 *
	 * @param array<string,mixed> $raw Raw context or targets array.
	 * @return array<string,string[]>
	 */
	public static function normalize( array $raw ): array {
		$out = [];

		foreach ( self::DIMENSIONS as $dim ) {
			if ( ! array_key_exists( $dim, $raw ) ) {
				continue;
			}
			$items = is_array( $raw[ $dim ] ) ? $raw[ $dim ] : ( is_scalar( $raw[ $dim ] ) ? [ $raw[ $dim ] ] : [] );
			$valid = [];

			foreach ( $items as $item ) {
				if ( ! is_scalar( $item ) ) {
					continue;
				}
				$val = self::normalize_value( $dim, (string) $item );
				if ( '' !== $val && ! in_array( $val, $valid, true ) ) {
					$valid[] = $val;
				}
			}

			if ( ! empty( $valid ) ) {
				$out[ $dim ] = $valid;
			}
		}

		return $out;
	}

	/**
	 * Check whether a page context matches a campaign's target rules.
	 *
	 * Empty targets match any page (run of site). Multiple values within a
	 * dimension are ORed; multiple targeted dimensions are ANDed. If a targeted
	 * dimension has no value in the page context, returns false.
	 *
	 * @param array<string,mixed> $targets Campaign targets.
	 * @param array<string,mixed> $ctx     Verified page context.
	 */
	public static function matches( array $targets, array $ctx ): bool {
		$norm_targets = self::normalize( $targets );
		if ( empty( $norm_targets ) ) {
			return true;
		}

		$norm_ctx = self::normalize( $ctx );

		foreach ( $norm_targets as $dim => $wanted ) {
			if ( empty( $wanted ) ) {
				continue;
			}
			if ( empty( $norm_ctx[ $dim ] ) ) {
				return false;
			}
			if ( empty( array_intersect( $wanted, $norm_ctx[ $dim ] ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sign a context array using HMAC-SHA256 over canonical JSON with sorted keys.
	 *
	 * @param array<string,mixed> $ctx    Page context.
	 * @param string              $secret Shared HMAC secret.
	 */
	public static function sign( array $ctx, string $secret ): string {
		if ( '' === $secret ) {
			return '';
		}
		$canonical = self::normalize( $ctx );
		ksort( $canonical, SORT_STRING );
		$json = (string) wp_json_encode( $canonical );
		return hash_hmac( 'sha256', $json, $secret );
	}

	/**
	 * Verify a signed context array against an HMAC-SHA256 signature.
	 *
	 * @param array<string,mixed> $ctx    Page context.
	 * @param string              $sig    Hex signature.
	 * @param string              $secret Shared HMAC secret.
	 */
	public static function verify( array $ctx, string $sig, string $secret ): bool {
		if ( '' === $secret || '' === $sig ) {
			return false;
		}
		$expected = self::sign( $ctx, $secret );
		return '' !== $expected && hash_equals( $expected, $sig );
	}

	/**
	 * Pure URL-to-topic classifier for URLs without WordPress lookups.
	 * Root path maps to 'home'; all other paths map to 'other'.
	 */
	public static function topic_for_url( string $url ): string {
		$trimmed = trim( $url );
		if ( '' === $trimmed ) {
			return 'other';
		}

		$path = parse_url( $trimmed, PHP_URL_PATH );
		if ( false === $path ) {
			return 'other';
		}
		if ( null === $path || '' === $path || '/' === $path ) {
			return 'home';
		}
		if ( '' === trim( $path, '/' ) ) {
			return 'home';
		}

		return 'other';
	}

	/** Return the human-readable label for a topic slug. */
	public static function topic_label( string $topic ): string {
		return self::TOPIC_LABELS[ $topic ] ?? self::TOPIC_LABELS['other'];
	}

	/** Return the human-readable name for a two-letter province code. */
	public static function province_label( string $code ): string {
		return self::PROVINCE_LABELS[ $code ] ?? strtoupper( $code );
	}

	// ── WordPress runtime helpers ─────────────────────────────────────────────

	/**
	 * Riding number for a riding report page, resolved the same way the template does:
	 * page meta pt_riding_number, else pt_riding_slug through the riding cache, else the
	 * seeded sample page (Thunder Bay to Rainy River) when the page has neither.
	 */
	public static function riding_number_for_page( int $post_id ): string {
		$fed = trim( (string) get_post_meta( $post_id, 'pt_riding_number', true ) );
		if ( '' !== $fed || ! class_exists( '\PublicTech\Core\Riding_Cache' ) ) {
			return $fed;
		}
		$rc      = \PublicTech\Core\Riding_Cache::instance();
		$slug    = (string) get_post_meta( $post_id, 'pt_riding_slug', true );
		$payload = '' !== $slug ? $rc->report_by_slug( $slug ) : $rc->report_by_slug( 'Thunder Bay–Rainy River' );
		return trim( (string) ( $payload['riding']['number'] ?? '' ) );
	}

	/**
	 * Build the page context solely from the queried WordPress object.
	 * Returns [] on non-commercial pages where ads are never allowed.
	 *
	 * @return array<string,string[]>
	 */
	public static function current(): array {
		if ( class_exists( __NAMESPACE__ . '\\Policy' ) && Policy::is_nc_request() ) {
			return [];
		}

		if ( function_exists( 'is_front_page' ) && is_front_page() ) {
			return [ 'topic' => [ 'home' ] ];
		}

		$obj = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
		if ( $obj instanceof \WP_Post ) {
			if ( 'user-chart' === $obj->post_type ) {
				return [ 'topic' => [ 'chart' ] ];
			}

			if ( 'page' === $obj->post_type ) {
				$tpl = (string) get_post_meta( $obj->ID, '_wp_page_template', true );

				if ( 'page-templates/template-dashboard.php' === $tpl ) {
					return [ 'topic' => [ 'home' ] ];
				}

				if ( 'page-templates/template-riding-report.php' === $tpl ) {
					$ctx = [ 'topic' => [ 'riding_report' ] ];
					$fed = self::riding_number_for_page( (int) $obj->ID );
					if ( '' !== $fed ) {
						$ctx['riding'] = [ $fed ];
						$prov          = self::province_for_riding( $fed );
						if ( '' !== $prov ) {
							$ctx['province'] = [ $prov ];
						}
					}
					return self::normalize( $ctx );
				}

				if ( 'page-templates/template-entity-report.php' === $tpl ) {
					$ctx  = [ 'topic' => [ 'entity_report' ] ];
					$slug = trim( (string) get_post_meta( $obj->ID, 'pt_entity_slug', true ) );
					if ( '' === $slug ) {
						$slug = (string) $obj->post_name;
					}
					if ( '' !== $slug ) {
						$ctx['org'] = [ $slug ];
					}
					return self::normalize( $ctx );
				}
			}
		}

		return [ 'topic' => [ 'other' ] ];
	}

	/**
	 * Classify a recorded page_url into a topic using WordPress page lookups,
	 * cached once per distinct path per request.
	 */
	public static function topic_for_path( string $url ): string {
		$basic = self::topic_for_url( $url );
		if ( 'home' === $basic ) {
			return 'home';
		}

		$path = parse_url( trim( $url ), PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return 'other';
		}

		$norm = trim( $path, '/' );
		if ( '' === $norm ) {
			return 'home';
		}

		if ( array_key_exists( $norm, self::$path_topic_cache ) ) {
			return self::$path_topic_cache[ $norm ];
		}

		$topic = 'other';

		if ( function_exists( 'get_page_by_path' ) ) {
			$page = get_page_by_path( $norm, OBJECT, 'page' );
			if ( $page instanceof \WP_Post ) {
				$front_id = (int) get_option( 'page_on_front', 0 );
				$tpl      = (string) get_post_meta( $page->ID, '_wp_page_template', true );

				if ( ( $front_id > 0 && $front_id === (int) $page->ID )
					|| 'page-templates/template-dashboard.php' === $tpl ) {
					$topic = 'home';
				} elseif ( 'page-templates/template-riding-report.php' === $tpl ) {
					$topic = 'riding_report';
				} elseif ( 'page-templates/template-entity-report.php' === $tpl ) {
					$topic = 'entity_report';
				}
			} elseif ( function_exists( 'url_to_postid' ) ) {
				$pid = (int) url_to_postid( $url );
				if ( $pid > 0 && 'user-chart' === get_post_type( $pid ) ) {
					$topic = 'chart';
				}
			}
		}

		self::$path_topic_cache[ $norm ] = $topic;
		return $topic;
	}

	/**
	 * Increment daily inventory counts for a /serve request (no personal data).
	 * Records (zone, 'all', 'all') plus each verified (zone, dim, val) up to 12 rows.
	 *
	 * @param string               $zone_slug Requested zone slug.
	 * @param array<string,string[]> $ctx     Verified, normalized page context.
	 */
	public static function record_inventory( string $zone_slug, array $ctx ): void {
		$zone = substr( sanitize_key( $zone_slug ), 0, 64 );
		if ( '' === $zone ) {
			return;
		}

		$pairs = [ [ 'all', 'all' ] ];
		foreach ( $ctx as $dim => $vals ) {
			if ( ! is_array( $vals ) ) {
				continue;
			}
			foreach ( $vals as $val ) {
				if ( count( $pairs ) >= self::MAX_INVENTORY_ROWS ) {
					break 2;
				}
				$pairs[] = [ (string) $dim, (string) $val ];
			}
		}

		global $wpdb;
		$table = DB::table( 'inventory' );
		$today = gmdate( 'Y-m-d' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		foreach ( $pairs as [ $dim, $val ] ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}` (stat_date, zone, dim, val, requests)
					 VALUES (%s, %s, %s, %s, 1)
					 ON DUPLICATE KEY UPDATE requests = requests + 1",
					$today,
					$zone,
					substr( $dim, 0, 16 ),
					substr( $val, 0, 64 )
				)
			);
		}
		// phpcs:enable
	}

	// ── REST API ──────────────────────────────────────────────────────────────

	public function register_routes(): void {
		register_rest_route(
			GOVADS_REST_NS,
			'/me/targets',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => static fn(): bool => current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' ),
				'callback'            => [ $this, 'rest_get_targets' ],
			]
		);
	}

	/**
	 * Return available targeting dimensions, labels, and 30-day inventory counts.
	 * Cached for 10 minutes in a transient.
	 */
	public function rest_get_targets(): \WP_REST_Response {
		$cached = get_transient( self::CATALOG_TRANSIENT );
		if ( is_array( $cached ) ) {
			return new \WP_REST_Response( $cached, 200 );
		}

		global $wpdb;
		$inv_table = DB::table( 'inventory' );
		$date_from = gmdate( 'Y-m-d', strtotime( '-30 days' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$inv_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT dim, val, SUM(requests) AS reqs
				 FROM `{$inv_table}`
				 WHERE stat_date >= %s
				 GROUP BY dim, val",
				$date_from
			),
			ARRAY_A
		);
		// phpcs:enable

		$counts = [];
		foreach ( $inv_rows ?: [] as $row ) {
			$d                    = (string) ( $row['dim'] ?? '' );
			$v                    = (string) ( $row['val'] ?? '' );
			$counts[ $d ][ $v ]   = (int) ( $row['reqs'] ?? 0 );
		}

		$provinces = [];
		foreach ( self::PROVINCE_LABELS as $code => $label ) {
			$provinces[] = [
				'value'        => $code,
				'label'        => $label,
				'requests_30d' => (int) ( $counts['province'][ $code ] ?? 0 ),
			];
		}

		$topics = [];
		foreach ( self::TOPIC_LABELS as $slug => $label ) {
			$topics[] = [
				'value'        => $slug,
				'label'        => $label,
				'requests_30d' => (int) ( $counts['topic'][ $slug ] ?? 0 ),
			];
		}

		$ridings      = [];
		$seen_ridings = [];
		$riding_pages = get_posts(
			[
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 400,
				'no_found_rows'  => true,
				'orderby'        => 'title',
				'order'          => 'ASC',
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_key'       => '_wp_page_template',
				'meta_value'     => 'page-templates/template-riding-report.php',
				// phpcs:enable
			]
		);
		foreach ( $riding_pages as $p ) {
			$fed = self::riding_number_for_page( (int) $p->ID );
			if ( '' === self::province_for_riding( $fed ) || isset( $seen_ridings[ $fed ] ) ) {
				continue;
			}
			$seen_ridings[ $fed ] = true;
			$label                = trim( (string) get_post_meta( $p->ID, 'pt_riding_name', true ) );
			if ( '' === $label ) {
				$label = (string) $p->post_title;
			}
			$ridings[] = [
				'value'        => $fed,
				'label'        => $label,
				'requests_30d' => (int) ( $counts['riding'][ $fed ] ?? 0 ),
			];
		}

		$orgs         = [];
		$seen_orgs    = [];
		$entity_pages = get_posts(
			[
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'no_found_rows'  => true,
				'orderby'        => 'title',
				'order'          => 'ASC',
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_key'       => '_wp_page_template',
				'meta_value'     => 'page-templates/template-entity-report.php',
				// phpcs:enable
			]
		);
		foreach ( $entity_pages as $p ) {
			$raw_slug = trim( (string) get_post_meta( $p->ID, 'pt_entity_slug', true ) );
			if ( '' === $raw_slug ) {
				$raw_slug = (string) $p->post_name;
			}
			$slug = self::normalize_value( 'org', $raw_slug );
			if ( '' === $slug || isset( $seen_orgs[ $slug ] ) ) {
				continue;
			}
			$seen_orgs[ $slug ] = true;
			$orgs[]             = [
				'value'        => $slug,
				'label'        => (string) ( $p->post_title ?: $slug ),
				'requests_30d' => (int) ( $counts['org'][ $slug ] ?? 0 ),
			];
		}

		$payload = [
			'dimensions'         => [
				'province' => $provinces,
				'riding'   => $ridings,
				'org'      => $orgs,
				'topic'    => $topics,
			],
			'total_requests_30d' => (int) ( $counts['all']['all'] ?? 0 ),
		];

		set_transient( self::CATALOG_TRANSIENT, $payload, 10 * MINUTE_IN_SECONDS );
		return new \WP_REST_Response( $payload, 200 );
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	private static function normalize_value( string $dim, string $raw ): string {
		$val = strtolower( trim( $raw ) );
		if ( '' === $val ) {
			return '';
		}

		return match ( $dim ) {
			'province' => isset( self::PROVINCE_LABELS[ $val ] ) ? $val : '',
			'riding'   => '' !== self::province_for_riding( $val ) ? $val : '',
			'topic'    => isset( self::TOPIC_LABELS[ $val ] ) ? $val : '',
			'org'      => ( preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $val ) ? $val : '' ),
			default    => '',
		};
	}
}
