<?php
/**
 * WP-CLI commands for the foreign worker approvals (LMIA) map, run on the web host by
 * database/lmia/tiles/build-on-web.sh (weekly cron). Reads grantconts through the read-only Multi_DB connection.
 *
 *   wp govdata-lmia state                     the aggregates' build time (lmia_report), to rebuild only on change
 *   wp govdata-lmia export-tiles --dir=<dir>  employers.geojsonl, ridings.csv and built_at for tippecanoe
 *   wp govdata-lmia persons-export --out=<f>  employers whose sole-proprietor flag is not set yet, as JSONL
 *                                             {"id","name"}: the name exactly as ESDC publishes it, nothing else
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Lmia_CLI {

	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'govdata-lmia state', [ self::class, 'state' ] );
			\WP_CLI::add_command( 'govdata-lmia export-tiles', [ self::class, 'export_tiles' ] );
			\WP_CLI::add_command( 'govdata-lmia persons-export', [ self::class, 'persons_export' ] );
		}
	}

	private static function db() {
		return publictech_db( Riding_Cache_Warmer::source_alias() );
	}

	private static function built_at(): string {
		$r = self::db()->select( "SELECT built_at AS b FROM lmia_report WHERE report_key = 'summary'" );
		return empty( $r[0]['b'] ) ? '' : str_replace( ' ', 'T', (string) $r[0]['b'] ) . 'Z';
	}

	public static function state( $args, $assoc ): void {
		\WP_CLI::line( self::built_at() );
	}

	public static function export_tiles( $args, $assoc ): void {
		$dir = rtrim( (string) ( $assoc['dir'] ?? '' ), '/' );
		if ( '' === $dir || ! is_dir( $dir ) || ! is_writable( $dir ) ) {
			\WP_CLI::error( '--dir must be a writable directory' );
		}
		$built = self::built_at();
		if ( '' === $built ) {
			\WP_CLI::error( 'lmia_report is empty: run the aggregate step on the database host first' );
		}
		$db = self::db();
		// Points: one feature per row of lmia_map_points (props is the tile property object, already JSON).
		$f = fopen( $dir . '/employers.geojsonl.tmp', 'w' );
		$n = 0;
		$last = 0;
		do {
			$rows = $db->select( 'SELECT id, lng, lat, props FROM lmia_map_points WHERE id > ? ORDER BY id LIMIT 20000', [ $last ] );
			foreach ( $rows as $r ) {
				fwrite( $f, '{"type":"Feature","geometry":{"type":"Point","coordinates":[' . (float) $r['lng'] . ',' . (float) $r['lat'] . ']},"properties":' . $r['props'] . "}\n" );
				$last = (int) $r['id'];
				++$n;
			}
		} while ( $rows );
		fclose( $f );
		// Ridings: all-years totals (the page shades by year and stream itself).
		$c = fopen( $dir . '/ridings.csv.tmp', 'w' );
		fputcsv( $c, [ 'fed', 'name', 'prov', 'pop', 'approved', 'refused', 'per1000' ] );
		$rid = $db->select(
			"SELECT r.fed_num, r.name_en, r.province, r.population_2021, COALESCE(a.approved_positions, 0) AS a, COALESCE(a.refused_positions, 0) AS x
			 FROM lmia_ridings r LEFT JOIN lmia_agg_riding a ON a.fed_num = r.fed_num AND a.year = 0 AND a.stream = 'all' ORDER BY r.fed_num"
		);
		foreach ( $rid as $r ) {
			$pop = (int) $r['population_2021'];
			fputcsv( $c, [ $r['fed_num'], $r['name_en'], $r['province'], $pop, (int) $r['a'], (int) $r['x'], $pop ? round( (int) $r['a'] * 1000 / $pop, 2 ) : '' ] );
		}
		fclose( $c );
		if ( $n < 1000 || count( $rid ) !== 343 ) {
			\WP_CLI::error( "export looks wrong ($n points, " . count( $rid ) . ' ridings): not replacing the previous files' );
		}
		rename( $dir . '/employers.geojsonl.tmp', $dir . '/employers.geojsonl' );
		rename( $dir . '/ridings.csv.tmp', $dir . '/ridings.csv' );
		file_put_contents( $dir . '/built_at', $built . "\n" );
		\WP_CLI::success( "$n points, " . count( $rid ) . " ridings, built $built" );
	}

	public static function persons_export( $args, $assoc ): void {
		$out = (string) ( $assoc['out'] ?? '' );
		if ( '' === $out ) {
			\WP_CLI::error( '--out is required' );
		}
		$rows = self::db()->select( 'SELECT employer_id, name_display FROM lmia_employers WHERE person_name IS NULL ORDER BY employer_id' );
		$f    = fopen( $out, 'w' );
		foreach ( $rows as $r ) {
			fwrite( $f, wp_json_encode( [ 'id' => (string) $r['employer_id'], 'name' => (string) $r['name_display'] ], JSON_UNESCAPED_UNICODE ) . "\n" );
		}
		fclose( $f );
		\WP_CLI::success( count( $rows ) . ' names' );
	}
}
