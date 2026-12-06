<?php
/**
 * Data-versions registry and MySQL freshness probes for the semantic query cache.
 *
 * A table version is MySQL's information_schema.TABLES.UPDATE_TIME for that table on its
 * connection, or, when NULL (unchanged since the server started), "start:" plus the server
 * start time derived from SHOW GLOBAL STATUS 'Uptime'. Loaders that run on the web host
 * (bills sync, riding cache warm, MP finance warm, ridings sync) also record explicit
 * bumps in {prefix}pt_data_versions via Data_Versions::bump(); when a registry pattern
 * covers a ref, "|bump:<datetime>" is appended so a bump always invalidates cached entries.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Data_Versions {

	public const PROBE_TTL   = 120;
	private const CACHE_GRP  = 'pt_dv';
	private const DB_OPTION  = 'pt_data_versions_db';
	private const DB_VERSION = '1';

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Register WordPress lifecycle hooks (admin_init table installer).
	 */
	public static function register(): void {
		self::instance();
	}

	private function __construct() {
		add_action( 'admin_init', [ self::class, 'install' ] );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_data_versions';
	}

	/**
	 * Create or upgrade the {prefix}pt_data_versions registry table.
	 * Guarded by an option version; called from admin_init, CLI, and lazily before writes.
	 */
	public static function install(): void {
		global $wpdb;
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			source_key VARCHAR(64) NOT NULL,
			refs TEXT NOT NULL,
			version DATETIME NOT NULL,
			note VARCHAR(255) NOT NULL DEFAULT '',
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (source_key)
		) {$wpdb->get_charset_collate()};" );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Split a "alias.table" ref into [ alias, lowercase table ].
	 *
	 * Splits at the last dot when the alias part contains a dash or the table part has no
	 * dot (Multi_DB aliases look like "pt-grantconts-01"). Refs without a dot return
	 * [ '', lowercase ref ].
	 *
	 * @return array{0:string,1:string}
	 */
	public static function split_ref( string $ref ): array {
		$ref = trim( $ref );
		if ( '' === $ref ) {
			return [ '', '' ];
		}
		$last = strrpos( $ref, '.' );
		if ( false === $last || 0 === $last ) {
			return [ '', strtolower( ltrim( $ref, '.' ) ) ];
		}
		$alias = substr( $ref, 0, $last );
		$table = substr( $ref, $last + 1 );
		if ( str_contains( $alias, '-' ) || ! str_contains( $table, '.' ) ) {
			return [ $alias, strtolower( $table ) ];
		}
		return [ '', strtolower( $ref ) ];
	}

	/**
	 * Test whether a registry ref pattern (exact or trailing '%') covers a concrete ref.
	 */
	public static function pattern_matches( string $pattern, string $ref ): bool {
		$pattern = trim( $pattern );
		if ( '' === $pattern ) {
			return false;
		}
		[ $ra, $rt ] = self::split_ref( $ref );
		$norm_ref    = '' !== $ra ? $ra . '.' . $rt : $rt;
		if ( '' === $norm_ref ) {
			return false;
		}
		if ( str_ends_with( $pattern, '%' ) ) {
			$prefix = substr( $pattern, 0, -1 );
			return str_starts_with( strtolower( $norm_ref ), strtolower( $prefix ) );
		}
		[ $pa, $pt ] = self::split_ref( $pattern );
		$norm_pat    = '' !== $pa ? $pa . '.' . $pt : $pt;
		return strtolower( $norm_ref ) === strtolower( $norm_pat );
	}

	/**
	 * Probe all tables on a Multi_DB connection alias.
	 *
	 * Cached per alias for 120 seconds in both the object cache and a transient.
	 * Returns [] on any connection or query error so callers treat refs on that
	 * alias as 'unknown' (never fresh).
	 *
	 * @return array<string,string> Map of lowercase table name => version string.
	 */
	public static function probe( string $alias ): array {
		$alias = trim( $alias );
		if ( '' === $alias ) {
			return [];
		}
		$cache_key = self::probe_cache_key( $alias );
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $cache_key, self::CACHE_GRP );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				if ( function_exists( 'wp_cache_set' ) ) {
					wp_cache_set( $cache_key, $cached, self::CACHE_GRP, self::PROBE_TTL );
				}
				return $cached;
			}
		}

		try {
			$pdo        = Multi_DB::instance()->connection( $alias )->pdo();
			$uptime_row = $pdo->query( "SHOW GLOBAL STATUS LIKE 'Uptime'" )->fetch( \PDO::FETCH_ASSOC );
			$has_uptime = is_array( $uptime_row ) && isset( $uptime_row['Value'] ) && is_numeric( $uptime_row['Value'] );
			$uptime     = $has_uptime ? max( 0, (int) $uptime_row['Value'] ) : -1;

			$stmt    = $pdo->query( 'SELECT table_name AS t, update_time AS u, UNIX_TIMESTAMP() AS now_ts FROM information_schema.tables WHERE table_schema = DATABASE()' );
			$rows    = $stmt ? $stmt->fetchAll( \PDO::FETCH_ASSOC ) : [];
			$now_ts  = ( $rows && isset( $rows[0]['now_ts'] ) && is_numeric( $rows[0]['now_ts'] ) ) ? (int) $rows[0]['now_ts'] : time();
			$start_v = 'unknown';
			if ( $uptime >= 0 ) {
				// Bucket start time to the nearest minute to avoid 1-second jitter between NOW() and integer Uptime.
				$start_ts = (int) ( round( ( $now_ts - $uptime ) / 60 ) * 60 );
				$start_v  = 'start:' . gmdate( 'Y-m-d H:i:00', $start_ts );
			}

			$out = [];
			foreach ( $rows as $r ) {
				$tname = strtolower( (string) ( $r['t'] ?? '' ) );
				if ( '' === $tname ) {
					continue;
				}
				$u             = isset( $r['u'] ) ? trim( (string) $r['u'] ) : '';
				$out[ $tname ] = '' !== $u ? $u : $start_v;
			}
		} catch ( \Throwable $e ) {
			return [];
		}

		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $cache_key, $out, self::CACHE_GRP, self::PROBE_TTL );
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, $out, self::PROBE_TTL );
		}
		return $out;
	}

	/**
	 * Resolve effective versions for a list of "alias.table" refs.
	 *
	 * Each ref maps to its probe version plus "|bump:<datetime>" when a registry row
	 * matches it, or "unknown" when the alias is unreachable or the table is absent.
	 *
	 * @param array<int,string> $refs
	 * @return array<string,string>
	 */
	public static function versions_for( array $refs ): array {
		$out      = [];
		$probes   = [];
		$registry = self::registry();

		foreach ( $refs as $raw_ref ) {
			$ref = trim( (string) $raw_ref );
			if ( '' === $ref ) {
				continue;
			}
			[ $alias, $table ] = self::split_ref( $ref );
			if ( '' === $alias || '' === $table ) {
				$out[ $ref ] = 'unknown';
				continue;
			}
			if ( ! array_key_exists( $alias, $probes ) ) {
				$probes[ $alias ] = self::probe( $alias );
			}
			$base = $probes[ $alias ][ $table ] ?? 'unknown';
			if ( '' === $base || 'unknown' === $base ) {
				$out[ $ref ] = 'unknown';
				continue;
			}
			$bump = self::latest_bump_for( $ref, $registry );
			$out[ $ref ] = '' !== $bump ? $base . '|bump:' . $bump : $base;
		}

		return $out;
	}

	/**
	 * Upsert a data-version bump for a loader source and clear probe caches for its aliases.
	 *
	 * @param string            $source Loader source key (e.g. 'bills', 'riding_cache').
	 * @param array<int,string> $refs   List of "alias.table" patterns ('%' allowed at the end).
	 * @param string            $note   Optional human-readable note.
	 */
	public static function bump( string $source, array $refs, string $note = '' ): void {
		global $wpdb;
		$source = substr( sanitize_key( $source ), 0, 64 );
		if ( '' === $source ) {
			return;
		}
		self::install();

		$clean_refs = array_values( array_unique( array_filter( array_map(
			static fn( $r ) => trim( (string) $r ),
			$refs
		) ) ) );
		$clean_note = mb_substr( sanitize_text_field( $note ), 0, 255 );
		$now        = gmdate( 'Y-m-d H:i:s' );
		$t          = self::table();

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $t (source_key, refs, version, note, updated_at)
				VALUES (%s, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE
					refs = VALUES(refs),
					version = VALUES(version),
					note = VALUES(note),
					updated_at = VALUES(updated_at)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$source,
				(string) wp_json_encode( $clean_refs ),
				$now,
				$clean_note,
				$now
			)
		);

		$aliases  = [];
		$clear_all = false;
		foreach ( $clean_refs as $ref ) {
			$stripped = rtrim( $ref, '%' );
			if ( '' === $stripped ) {
				$clear_all = true;
				continue;
			}
			[ $alias ] = self::split_ref( $ref );
			if ( '' !== $alias && ! str_contains( $alias, '%' ) ) {
				$aliases[ $alias ] = true;
			} else {
				$clear_all = true;
			}
		}
		if ( $clear_all && class_exists( Multi_DB::class ) ) {
			foreach ( Multi_DB::instance()->aliases() as $a ) {
				$aliases[ $a ] = true;
			}
		}
		foreach ( array_keys( $aliases ) as $alias ) {
			self::clear_probe_cache( $alias );
		}
	}

	/**
	 * Read all rows from the data-versions registry table.
	 *
	 * @return array<int,array{source_key:string,refs:array<int,string>,version:string,note:string,updated_at:string}>
	 */
	public static function registry(): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			return [];
		}
		$t    = self::table();
		$rows = $wpdb->get_results( "SELECT source_key, refs, version, note, updated_at FROM $t ORDER BY source_key ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = [];
		foreach ( (array) $rows as $row ) {
			$decoded = json_decode( (string) ( $row['refs'] ?? '[]' ), true );
			$out[]   = [
				'source_key' => (string) ( $row['source_key'] ?? '' ),
				'refs'       => is_array( $decoded ) ? array_values( array_map( 'strval', $decoded ) ) : [],
				'version'    => (string) ( $row['version'] ?? '' ),
				'note'       => (string) ( $row['note'] ?? '' ),
				'updated_at' => (string) ( $row['updated_at'] ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * Format the newest dated version as "December 5, 2026", or '' when no dated version exists.
	 *
	 * Server start times ("start:...") and "unknown" entries are ignored because they reflect
	 * database restarts or outages rather than data updates. Explicit "|bump:<datetime>" parts
	 * and MySQL UPDATE_TIME timestamps are both considered.
	 *
	 * @param array<string,string> $versions
	 */
	public static function as_of( array $versions ): string {
		$newest = 0;
		$start  = 0;   // tables unchanged since the database server started: their data is as of that time at least
		foreach ( $versions as $ver ) {
			foreach ( explode( '|', (string) $ver ) as $part ) {
				$part = trim( $part );
				if ( str_starts_with( $part, 'start:' ) ) {
					$st    = strtotime( trim( substr( $part, 6 ) ) . ' UTC' );
					$start = false !== $st ? max( $start, $st ) : $start;
					continue;
				}
				if ( '' === $part || 'unknown' === $part ) {
					continue;
				}
				if ( str_starts_with( $part, 'bump:' ) ) {
					$part = trim( substr( $part, 5 ) );
				}
				if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}(?:[\sT]\d{2}:\d{2}:\d{2})?/', $part ) ) {
					continue;
				}
				$ts = strtotime( $part . ' UTC' );
				if ( false !== $ts && $ts > $newest ) {
					$newest = $ts;
				}
			}
		}
		$newest = max( $newest, $start );
		return $newest > 0 ? gmdate( 'F j, Y', $newest ) : '';
	}

	/**
	 * Register WP-CLI commands using closures so WP-CLI never constructs this class.
	 *
	 *   wp govdata-data-versions list
	 *   wp govdata-data-versions bump <source> [--refs=a,b] [--note=<text>]
	 */
	public static function register_cli(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\WP_CLI::add_command(
			'govdata-data-versions list',
			static function ( $args, $assoc ): void {
				self::cli_list( $args, $assoc );
			}
		);
		\WP_CLI::add_command(
			'govdata-data-versions bump',
			static function ( $args, $assoc ): void {
				self::cli_bump( $args, $assoc );
			}
		);
	}

	/**
	 * WP-CLI: list registered data-version sources.
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_list( array $args, array $assoc ): void {
		self::install();
		$rows = self::registry();
		if ( ! $rows ) {
			\WP_CLI::log( 'No data versions recorded yet.' );
			return;
		}
		$display = array_map(
			static fn( array $r ): array => [
				'source_key' => $r['source_key'],
				'version'    => $r['version'],
				'refs'       => implode( ', ', $r['refs'] ),
				'note'       => $r['note'],
				'updated_at' => $r['updated_at'],
			],
			$rows
		);
		\WP_CLI\Utils\format_items( 'table', $display, [ 'source_key', 'version', 'refs', 'note', 'updated_at' ] );
	}

	/**
	 * WP-CLI: bump a source's version timestamp.
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc
	 */
	private static function cli_bump( array $args, array $assoc ): void {
		self::install();
		$source = isset( $args[0] ) ? trim( (string) $args[0] ) : '';
		if ( '' === $source ) {
			\WP_CLI::error( 'Usage: wp govdata-data-versions bump <source> [--refs=alias.table,...] [--note=...]' );
		}
		$refs = [];
		if ( isset( $assoc['refs'] ) && '' !== trim( (string) $assoc['refs'] ) ) {
			$refs = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['refs'] ) ) ) );
		} else {
			$key = sanitize_key( $source );
			foreach ( self::registry() as $row ) {
				if ( $row['source_key'] === $key ) {
					$refs = $row['refs'];
					break;
				}
			}
			if ( ! $refs ) {
				\WP_CLI::error( '--refs is required when registering a new source.' );
			}
		}
		$note = (string) ( $assoc['note'] ?? '' );
		self::bump( $source, $refs, $note );
		\WP_CLI::success( sprintf( 'Bumped %s (%d refs).', sanitize_key( $source ), count( $refs ) ) );
	}

	private static function probe_cache_key( string $alias ): string {
		return 'pt_dv_' . md5( $alias );
	}

	private static function clear_probe_cache( string $alias ): void {
		$key = self::probe_cache_key( $alias );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $key, self::CACHE_GRP );
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( $key );
		}
	}

	/**
	 * Find the newest bump timestamp among registry entries covering $ref.
	 *
	 * @param array<int,array{source_key:string,refs:array<int,string>,version:string,note:string,updated_at:string}> $registry
	 */
	private static function latest_bump_for( string $ref, array $registry ): string {
		$best = '';
		foreach ( $registry as $entry ) {
			$ver = (string) ( $entry['version'] ?? '' );
			if ( '' === $ver ) {
				continue;
			}
			foreach ( (array) ( $entry['refs'] ?? [] ) as $pattern ) {
				if ( self::pattern_matches( (string) $pattern, $ref ) ) {
					if ( '' === $best || strcmp( $ver, $best ) > 0 ) {
						$best = $ver;
					}
					break;
				}
			}
		}
		return $best;
	}
}
