<?php
/**
 * Immigration pages: eight WordPress page templates (publictech-terminal/page-templates/template-immigration*.php)
 * that the owner applies to ordinary Pages. Every figure is precomputed on govdata-serving by
 * database/immigration/govdata_imm/imm_pages.py (`run.py imm-pages`, and after each immigration, Parliament or
 * monthly country load) into grantconts.imm_report; this class only reads those JSON payloads (read-only
 * connection, 6-hour transients, misses cached for 15 minutes), links the pages to each other, and marks them as
 * data pages for the access gate.
 *
 * Data: govdata.ca — Immigration pages (grantconts.imm_report), see /attribution/.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Immigration_Pages {

	/** Payload key => page template (relative to the theme). Keep in sync with imm_pages.KEYS. */
	public const TEMPLATES = [
		'overview'       => 'page-templates/template-immigration.php',
		'pr_countries'   => 'page-templates/template-immigration-countries.php',
		'temporary'      => 'page-templates/template-immigration-temporary.php',
		'refugee_claims' => 'page-templates/template-immigration-refugee-claims.php',
		'express_entry'  => 'page-templates/template-immigration-express-entry.php',
		'law_parliament' => 'page-templates/template-immigration-law.php',
		'jobs'           => 'page-templates/template-immigration-jobs.php',
		'asylum'         => 'page-templates/template-immigration-asylum.php',
	];

	/** Payloads are rebuilt on the database host when the data reloads; a page reads at most a 6-hour-old copy. */
	private const TTL = 6 * HOUR_IN_SECONDS;

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	/** @var array<string,?array> per-request memo */
	private array $memo = [];

	/** @var array<string,string>|null key => permalink of the published page using that template */
	private ?array $urls = null;

	private function __construct() {
		add_filter( 'publictech_gate_is_data_page', [ $this, 'is_data_page' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_action( 'save_post_page', [ $this, 'forget_urls' ] );
	}

	/* ---------- request ---------- */

	/** Payload key of the template on the current page, or ''. */
	public static function current_key(): string {
		if ( ! function_exists( 'is_page' ) || ! is_page() ) {
			return '';
		}
		$tpl = (string) get_page_template_slug( get_queried_object_id() );
		$key = array_search( $tpl, self::TEMPLATES, true );
		return false === $key ? '' : (string) $key;
	}

	public function is_data_page( bool $is ): bool {
		return $is || '' !== self::current_key();
	}

	public function body_class( array $classes ): array {
		if ( '' !== self::current_key() ) {
			$classes[] = 'pt-country-page';
			$classes[] = 'pt-imm-page';
		}
		return $classes;
	}

	/* ---------- data ---------- */

	/** One imm_report payload, decoded; null when absent or the database is unreachable. */
	public function payload( string $key ): ?array {
		if ( ! isset( self::TEMPLATES[ $key ] ) ) {
			return null;
		}
		if ( array_key_exists( $key, $this->memo ) ) {
			return $this->memo[ $key ];
		}
		$cache_key = 'pt_imm_' . md5( $key );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $this->memo[ $key ] = $cached ?: null;
		}
		$data = null;
		try {
			$db   = publictech_db( Riding_Cache_Warmer::source_alias() );
			$rows = $db->select( 'SELECT `payload` FROM `imm_report` WHERE `report_key` = ?', [ $key ] );
			if ( ! empty( $rows[0]['payload'] ) ) {
				$decoded = json_decode( (string) $rows[0]['payload'], true );
				$data    = is_array( $decoded ) ? $decoded : null;
			}
			// Cache misses too (as []), briefly, so a missing table cannot be used to hammer the database.
			set_transient( $cache_key, $data ?? [], $data ? self::TTL : 15 * MINUTE_IN_SECONDS );
		} catch ( \Throwable $e ) {
			error_log( '[publictech] immigration payload ' . $key . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		return $this->memo[ $key ] = $data;
	}

	/** Delete the cached payloads (after a manual rebuild): wp eval '\PublicTech\Core\Immigration_Pages::purge();' */
	public static function purge(): void {
		foreach ( array_keys( self::TEMPLATES ) as $key ) {
			delete_transient( 'pt_imm_' . md5( $key ) );
		}
	}

	/* ---------- links ---------- */

	/**
	 * Permalink of the published page that uses the template for $key, or null while the owner has not created it.
	 * The pages are ordinary WordPress Pages, so their slugs are whatever the owner chose.
	 */
	public function url( string $key ): ?string {
		if ( null === $this->urls ) {
			$this->urls = [];
			$cached     = get_transient( 'pt_imm_urls' );
			if ( is_array( $cached ) ) {
				$this->urls = $cached;
			} else {
				foreach ( self::TEMPLATES as $k => $tpl ) {
					$ids = get_posts( [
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
					if ( $ids ) {
						$this->urls[ $k ] = (string) get_permalink( (int) $ids[0] );
					}
				}
				set_transient( 'pt_imm_urls', $this->urls, HOUR_IN_SECONDS );
			}
		}
		return $this->urls[ $key ] ?? null;
	}

	public function forget_urls(): void {
		delete_transient( 'pt_imm_urls' );
		$this->urls = null;
	}

	/** Country page URL (/country/<slug>/), or null for a place with no page. */
	public static function country_url( ?string $slug ): ?string {
		return ( null === $slug || '' === $slug ) ? null : Country_Reports::url( $slug );
	}

	/** Hansard search on govdata.ca: /hansard/?q=... or /hansard/?bill=<parl-session>/<number>. */
	public static function hansard_url( array $args ): string {
		return add_query_arg( array_map( 'rawurlencode', $args ), home_url( '/hansard/' ) );
	}
}
