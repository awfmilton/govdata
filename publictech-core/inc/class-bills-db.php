<?php
/**
 * Bills database connection (pt-bills): the govdata_bills MySQL database on DreamHost that holds the bill
 * records, text, votes, AI summaries and search indexes copied from govdata-serving.
 *
 * The login lives outside the web root in ~/govdata-private/bills-db.php (mode 600), written by
 * tools/bills/install-bills-db.sh, which defines PUBLICTECH_BILLS_DB = [host, port, name, user, pass].
 * This class only registers the alias with Multi_DB; nothing here holds or prints a secret.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Bills_DB {

	public const ALIAS = 'pt-bills';

	public static function register(): void {
		add_filter( 'publictech_db_connections', [ self::class, 'add_connection' ] );
	}

	private static function load_secrets(): void {
		$f = dirname( rtrim( ABSPATH, '/' ) ) . '/govdata-private/bills-db.php';
		if ( ! defined( 'PUBLICTECH_BILLS_DB' ) && is_readable( $f ) ) {
			require_once $f;
		}
	}

	public static function is_configured(): bool {
		self::load_secrets();
		return defined( 'PUBLICTECH_BILLS_DB' ) && is_array( PUBLICTECH_BILLS_DB ) && ! empty( PUBLICTECH_BILLS_DB['pass'] );
	}

	/**
	 * @param array<string,array<string,mixed>> $defs
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_connection( $defs ): array {
		$defs = is_array( $defs ) ? $defs : [];
		if ( isset( $defs[ self::ALIAS ] ) || ! self::is_configured() ) {
			return $defs;
		}
		$c                    = PUBLICTECH_BILLS_DB;
		$defs[ self::ALIAS ] = [
			'host'          => (string) ( $c['host'] ?? '' ),
			'port'          => (int) ( $c['port'] ?? 3306 ),
			'name'          => (string) ( $c['name'] ?? 'govdata_bills' ),
			'user'          => (string) ( $c['user'] ?? '' ),
			'pass'          => (string) $c['pass'],
			'query_timeout' => 15000,
		];
		return $defs;
	}
}
