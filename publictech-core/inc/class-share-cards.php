<?php
/**
 * Share links with a picture: every chart, table and book page on the site carries a small share icon (share.js).
 *
 *   1. POST /share {path, key, kind, title} records "this element on this page" and returns a short link,
 *      https://www.govdata.ca/s/{code}/. The same element always gets the same link.
 *   2. POST /share/{code}/render takes a 1200x630 picture of just that element (the page itself, opened with
 *      ?pt_share={key} and a capture signature: share.js then lays the element out as a govdata card) through the
 *      configured screenshot provider, and keeps it in uploads/pt-share/. A picture older than REFRESH_DAYS is
 *      taken again, so a shared chart follows the data.
 *   3. /s/{code}/ is what social sites read: a small page with og:/twitter: tags (title, description, the picture)
 *      that sends people on to the page, scrolled to the element (#share-{key}).
 *
 * Only paths on this site are accepted, the picture is taken of our own page as an anonymous visitor sees it, and
 * renders are rate-limited per visitor and per day so the screenshot quota cannot be run down.
 *
 * One more site is accepted: speeches on https://hansard.govdata.ca (static pages, public, no login), shared by
 * hansard-site/share.js. Those rows carry the host; the picture is taken of the Hansard page opened with
 * ?pt_share=s{statement id} (no capture signature: the page is public), and the link sends people back to
 * hansard.govdata.ca#s{id}. The REST calls are cross-origin from exactly https://hansard.govdata.ca (see cors()).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Share_Cards {

	public const WIDTH  = 1200;
	public const HEIGHT = 630;
	public const SCALE  = 2;
	public const DIR    = 'pt-share';
	public const QV     = 'pt_share_code';
	public const CAPTURE_QUERY = 'pt_share';
	public const KINDS  = [ 'chart', 'table', 'page' ];
	/** The one other site whose pages can be shared, and what can be shared from it. */
	public const HANSARD_HOST  = 'hansard.govdata.ca';
	public const HANSARD_KINDS = [ 'speech' ];
	public const REFRESH_DAYS  = 7;
	public const MAX_BYTES     = 5242880;
	/** Renders allowed per visitor per hour, and in total per day. Link creation is cheaper: per visitor per hour. */
	public const RENDERS_PER_HOUR = 15;
	public const RENDERS_PER_DAY  = 400;
	public const CREATES_PER_HOUR = 60;
	private const DB_VERSION      = '2';
	private const REWRITE_VERSION = '1';

	private static ?self $instance = null;

	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'init', [ $this, 'register_rewrites' ] );
		add_action( 'init', [ $this, 'maybe_install' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( 'template_redirect', [ $this, 'maybe_serve_share_page' ], 1 );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'rest_pre_serve_request', [ $this, 'cors' ], 20, 4 );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_shares';
	}

	public function maybe_install(): void {
		if ( get_option( 'pt_share_db_v' ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code char(8) NOT NULL,
			ukey char(40) NOT NULL,
			host varchar(40) NOT NULL DEFAULT '',
			path varchar(300) NOT NULL,
			skey varchar(120) NOT NULL,
			kind varchar(10) NOT NULL,
			title varchar(200) NOT NULL DEFAULT '',
			page_title varchar(200) NOT NULL DEFAULT '',
			file varchar(80) NOT NULL DEFAULT '',
			captured_at datetime NULL,
			created_at datetime NOT NULL,
			hits int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			UNIQUE KEY ukey (ukey)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'pt_share_db_v', self::DB_VERSION, false );
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = self::QV;
		return $vars;
	}

	public function register_rewrites(): void {
		add_rewrite_rule( '^s/([A-Za-z0-9]{8})/?$', 'index.php?' . self::QV . '=$matches[1]', 'top' );
		if ( get_option( 'pt_share_rewrite_v' ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'pt_share_rewrite_v', self::REWRITE_VERSION, false );
		}
	}

	/* ---------- validation (pure, unit-tested) ---------- */

	/** A path on this site: "/a/b/", no host, no query or fragment, nothing under wp-admin, wp-json or /s/. */
	public static function clean_path( string $path ): ?string {
		$path = (string) preg_replace( '/[?#].*$/s', '', trim( $path ) );
		if ( '' === $path || '/' !== $path[0] || str_starts_with( $path, '//' ) || strlen( $path ) > 300 ) {
			return null;
		}
		if ( ! preg_match( '#^/[A-Za-z0-9\-._~/%]*\z#', $path ) || str_contains( $path, '..' ) ) {
			return null;
		}
		if ( preg_match( '#^/(wp-admin|wp-json|wp-login|wp-content|wp-includes|s/|profile|checkout|xmlrpc)#i', $path ) ) {
			return null;
		}
		return $path;
	}

	/**
	 * A page on hansard.govdata.ca, as the static site serves it: /en/house/2024-03-21 or
	 * /fr/committee/<slug>/<session>-<number> (a trailing slash is dropped). Nothing else: no query, fragment,
	 * extension, "..", or other directory.
	 */
	public static function clean_hansard_path( string $path ): ?string {
		$path = (string) preg_replace( '/[?#].*\z/s', '', $path );   // no trim: whitespace is not a path
		if ( strlen( $path ) > 200 ) {
			return null;
		}
		$path = (string) preg_replace( '#/\z#', '', $path );
		if ( preg_match( '#^/(?:en|fr)/house/\d{4}-\d{2}-\d{2}\z#', $path )
			|| preg_match( '#^/(?:en|fr)/committee/[a-z0-9]+(?:-[a-z0-9]+)*/(?:\d{1,3}-\d{1,2}|x)-\d{1,9}\z#', $path ) ) {
			return $path;
		}
		return null;
	}

	/** The host a share request names: '' (this site) or exactly hansard.govdata.ca; anything else is refused. */
	public static function clean_host( string $host ): ?string {
		if ( '' === $host ) {
			return '';
		}
		return self::HANSARD_HOST === $host ? $host : null;
	}

	/**
	 * Validate one share request: host, path, key and kind cleaned, or null. This site: any page path, key and kind
	 * as before. hansard.govdata.ca: a transcript page path, the key s{statement id}, kind "speech".
	 *
	 * @return array{host:string,path:string,key:string,kind:string}|null
	 */
	public static function clean_request( string $host, string $path, string $key, string $kind ): ?array {
		$host = self::clean_host( $host );
		if ( null === $host ) {
			return null;
		}
		if ( '' === $host ) {
			$path = self::clean_path( $path );
			$key  = self::clean_key( $key );
			$kind = self::clean_kind( $kind );
		} else {
			$path = self::clean_hansard_path( $path );
			$key  = preg_match( '/^s[0-9]{1,10}\z/', $key ) ? $key : null;
			$kind = in_array( $kind, self::HANSARD_KINDS, true ) ? $kind : null;
		}
		return null === $path || null === $key || null === $kind ? null : [ 'host' => $host, 'path' => $path, 'key' => $key, 'kind' => $kind ];
	}

	public static function clean_key( string $key ): ?string {
		return preg_match( '/^[a-z0-9][a-z0-9_-]{0,119}\z/', $key ) ? $key : null;
	}

	public static function clean_kind( string $kind ): ?string {
		return in_array( $kind, self::KINDS, true ) ? $kind : null;
	}

	public static function clean_title( string $title ): string {
		$title = trim( (string) preg_replace( '/\s+/u', ' ', ( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $title ) : strip_tags( $title ) ) ) );
		$title = (string) preg_replace( '/^[◇▸•·\s]+/u', '', $title );
		return mb_substr( $title, 0, 200 );
	}

	public static function is_code( string $code ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9]{8}\z/', $code );
	}

	public static function new_code(): string {
		$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
		$out   = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
		}
		return $out;
	}

	public static function share_url( string $code ): string {
		return home_url( '/s/' . $code . '/' );
	}

	/** Where people land: the page, scrolled to the element. */
	public static function target_url( string $path, string $key, string $host = '' ): string {
		if ( self::HANSARD_HOST === $host ) {
			return 'https://' . self::HANSARD_HOST . $path . '#' . $key;   // the speech's own anchor
		}
		return home_url( $path ) . '#share-' . $key;
	}

	/** The page the picture is taken of: ours with a capture signature, or the public Hansard page as it is. */
	public static function capture_url( array $row ): string {
		if ( self::HANSARD_HOST === ( $row['host'] ?? '' ) ) {
			return 'https://' . self::HANSARD_HOST . $row['path'] . '?' . self::CAPTURE_QUERY . '=' . rawurlencode( (string) $row['skey'] );   // public page: no capture signature
		}
		return Access_Gate::instance()->sign_capture_url( add_query_arg( self::CAPTURE_QUERY, $row['skey'], home_url( $row['path'] ) ) );
	}

	/** Is this request the picture surface (?pt_share=key)? */
	public static function is_capture(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render flag.
		return isset( $_GET[ self::CAPTURE_QUERY ] ) && null !== self::clean_key( sanitize_text_field( wp_unslash( (string) $_GET[ self::CAPTURE_QUERY ] ) ) );
	}

	/* ---------- storage ---------- */

	private function row_by_code( string $code ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE code = %s', $code ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	private function dir_path(): string {
		return trailingslashit( wp_upload_dir()['basedir'] ) . self::DIR . '/';
	}

	private function dir_url(): string {
		return trailingslashit( wp_upload_dir()['baseurl'] ) . self::DIR . '/';
	}

	private function image_url( array $row ): string {
		return '' !== $row['file'] && file_exists( $this->dir_path() . $row['file'] ) ? $this->dir_url() . $row['file'] : '';
	}

	private function fresh( array $row ): bool {
		return '' !== $this->image_url( $row ) && $row['captured_at'] && strtotime( $row['captured_at'] . ' UTC' ) > time() - self::REFRESH_DAYS * DAY_IN_SECONDS;
	}

	/* ---------- rate limits ---------- */

	private static function visitor(): string {
		$ip = function_exists( __NAMESPACE__ . '\\client_ip' ) ? client_ip() : (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		return substr( hash_hmac( 'sha256', $ip . '|' . get_current_user_id(), wp_salt( 'auth' ) . '|pt-share' ), 0, 20 );
	}

	/** Count one use of $what; false when the limit for the window is reached. */
	private static function allow( string $what, int $limit, int $window ): bool {
		$k = 'pt_share_rl_' . md5( $what . '|' . (int) floor( time() / $window ) );
		$n = (int) get_transient( $k );
		if ( $n >= $limit ) {
			return false;
		}
		set_transient( $k, $n + 1, $window );
		return true;
	}

	/* ---------- REST ---------- */

	public function register_routes(): void {
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/share', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'create' ],
			'permission_callback' => '__return_true',
		] );
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/share/(?P<code>[A-Za-z0-9]{8})/render', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'render' ],
			'permission_callback' => '__return_true',
		] );
	}

	/**
	 * CORS for the share endpoints, for exactly https://hansard.govdata.ca (the Hansard pages call them from the
	 * browser). Replaces WordPress's default headers on these two routes only: one named origin, POST only, no
	 * credentials (the calls send no cookies; abuse is held back by the rate limits below, not a nonce, which an
	 * anonymous cross-origin page cannot have).
	 */
	public function cors( $served, $result, $request, $server ) {
		$ns = preg_quote( PUBLICTECH_CORE_REST_NS, '#' );
		if ( ! $request instanceof \WP_REST_Request || ! preg_match( '#^/' . $ns . '/share(?:/[A-Za-z0-9]{8}/render)?\z#', $request->get_route() ) ) {
			return $served;
		}
		foreach ( [ 'Access-Control-Allow-Origin', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers', 'Access-Control-Allow-Credentials', 'Access-Control-Max-Age' ] as $h ) {
			header_remove( $h );
		}
		header( 'Vary: Origin', false );
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? (string) wp_unslash( $_SERVER['HTTP_ORIGIN'] ) : '';
		if ( 'https://' . self::HANSARD_HOST === $origin ) {
			header( 'Access-Control-Allow-Origin: ' . $origin );
			header( 'Access-Control-Allow-Methods: POST, OPTIONS' );
			header( 'Access-Control-Allow-Headers: Content-Type' );
			header( 'Access-Control-Max-Age: 86400' );
		}
		return $served;
	}

	public function create( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$clean = self::clean_request( (string) $req->get_param( 'site' ), (string) $req->get_param( 'path' ), (string) $req->get_param( 'key' ), (string) $req->get_param( 'kind' ) );
		if ( null === $clean ) {
			return new \WP_Error( 'pt_share_invalid', __( 'This cannot be shared.', 'publictech-core' ), [ 'status' => 400 ] );
		}
		[ 'host' => $host, 'path' => $path, 'key' => $key, 'kind' => $kind ] = $clean;
		global $wpdb;
		$ukey = sha1( ( '' === $host ? '' : $host . '|' ) . $path . '|' . $key );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ukey = %s', $ukey ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			if ( ! self::allow( 'c|' . self::visitor(), self::CREATES_PER_HOUR, HOUR_IN_SECONDS ) ) {
				return new \WP_Error( 'pt_share_busy', __( 'Too many share links in a short time. Try again later.', 'publictech-core' ), [ 'status' => 429 ] );
			}
			for ( $try = 0; $try < 5; $try++ ) {
				$code = self::new_code();
				$ok   = $wpdb->insert( self::table(), [
					'code' => $code, 'ukey' => $ukey, 'host' => $host, 'path' => $path, 'skey' => $key, 'kind' => $kind,
					'title' => self::clean_title( (string) $req->get_param( 'title' ) ),
					'page_title' => self::clean_title( (string) $req->get_param( 'page_title' ) ),
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				] );
				if ( $ok ) {
					break;
				}
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ukey = %s', $ukey ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! $row ) {
				return new \WP_Error( 'pt_share_failed', __( 'The share link could not be made.', 'publictech-core' ), [ 'status' => 500 ] );
			}
		}
		return new \WP_REST_Response( [
			'code'  => $row['code'],
			'url'   => self::share_url( $row['code'] ),
			'image' => $this->fresh( $row ) ? $this->image_url( $row ) : '',
		], 200 );
	}

	public function render( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$row = $this->row_by_code( (string) $req['code'] );
		if ( ! $row ) {
			return new \WP_Error( 'pt_share_unknown', __( 'Unknown share link.', 'publictech-core' ), [ 'status' => 404 ] );
		}
		if ( $this->fresh( $row ) ) {
			return new \WP_REST_Response( [ 'ready' => true, 'image' => $this->image_url( $row ) ], 200 );
		}
		if ( ! External_Screenshots::is_configured() ) {
			return new \WP_REST_Response( [ 'ready' => false, 'message' => 'no screenshot provider' ], 200 );
		}
		$lock = 'pt_share_lock_' . $row['code'];
		if ( get_transient( $lock ) ) {
			return new \WP_REST_Response( [ 'ready' => false, 'busy' => true ], 202 );
		}
		if ( ! self::allow( 'r|' . self::visitor(), self::RENDERS_PER_HOUR, HOUR_IN_SECONDS ) || ! self::allow( 'r|all', self::RENDERS_PER_DAY, DAY_IN_SECONDS ) ) {
			return new \WP_REST_Response( [ 'ready' => false, 'limited' => true ], 200 );
		}
		set_transient( $lock, 1, 120 );
		$res = $this->capture( $row );
		delete_transient( $lock );
		return is_wp_error( $res )
			? new \WP_REST_Response( [ 'ready' => false, 'message' => $res->get_error_message() ], 200 )
			: new \WP_REST_Response( [ 'ready' => true, 'image' => $res ], 200 );
	}

	/** Picture of the element through the screenshot provider; returns its URL. */
	public function capture( array $row ): string|\WP_Error {
		$dir = $this->dir_path();
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'pt_share_dir', 'uploads directory unavailable' );
		}
		$url = self::capture_url( $row );
		$res = External_Screenshots::capture( $url, [
			'format'       => 'png',
			'width'        => self::WIDTH,
			'height'       => self::HEIGHT,
			'scale_factor' => self::SCALE,
			'wait_until'   => 'network_idle',
			'delay'        => 3,
			'fresh'        => 'true',
		] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$png = (string) ( $res['body'] ?? '' );
		if ( 200 !== (int) ( $res['code'] ?? 0 ) || strlen( $png ) > self::MAX_BYTES || "\x89PNG\r\n\x1a\n" !== substr( $png, 0, 8 ) ) {
			return new \WP_Error( 'pt_share_capture', sprintf( 'screenshot failed (HTTP %d)', (int) ( $res['code'] ?? 0 ) ) );
		}
		$file = $row['code'] . '-' . gmdate( 'YmdHis' ) . '.png';
		$tmp  = $dir . $file . '.part';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- binary write into our uploads dir.
		if ( false === file_put_contents( $tmp, $png ) ) {
			return new \WP_Error( 'pt_share_write', 'could not write the picture' );
		}
		$info = getimagesize( $tmp );
		if ( false === $info || 'image/png' !== $info['mime'] || $info[0] < 600 || $info[1] < 315 ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'pt_share_image', 'the picture failed validation' );
		}
		rename( $tmp, $dir . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic publish in our dir.
		@chmod( $dir . $file, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		if ( '' !== $row['file'] && $row['file'] !== $file && preg_match( '/^[A-Za-z0-9]{8}-\d{14}\.png\z/', $row['file'] ) ) {
			wp_delete_file( $dir . $row['file'] );
		}
		global $wpdb;
		$wpdb->update( self::table(), [ 'file' => $file, 'captured_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $row['id'] ] );
		return $this->dir_url() . $file;
	}

	/**
	 * Find or create the share row for an element on a site page and return its card metadata.
	 * When $ensure is true (preview bots), captures the picture now or falls back to the default card.
	 *
	 * @return array{code:string,url:string,image:string,width:int,height:int}
	 */
	public function card_for( string $path, string $key, string $kind, string $title = '', string $page_title = '', bool $ensure = false ): array {
		$fallback = [
			'code'   => '',
			'url'    => '',
			'image'  => self::default_image(),
			'width'  => 2400,
			'height' => 1260,
		];
		$clean = self::clean_request( '', $path, $key, $kind );
		if ( null === $clean ) {
			return $fallback;
		}
		$this->maybe_install();
		global $wpdb;
		$ukey = sha1( $clean['path'] . '|' . $clean['key'] );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ukey = %s', $ukey ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			for ( $try = 0; $try < 5; $try++ ) {
				$code = self::new_code();
				$ok   = $wpdb->insert( self::table(), [
					'code'       => $code,
					'ukey'       => $ukey,
					'host'       => '',
					'path'       => $clean['path'],
					'skey'       => $clean['key'],
					'kind'       => $clean['kind'],
					'title'      => self::clean_title( $title ),
					'page_title' => self::clean_title( $page_title ),
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				] );
				if ( $ok ) {
					break;
				}
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ukey = %s', $ukey ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! $row ) {
				return $fallback;
			}
		}

		$image = $this->image_url( $row );
		$w     = self::WIDTH * self::SCALE;
		$h     = self::HEIGHT * self::SCALE;
		if ( '' === $image && $ensure ) {
			$image = $this->ensure_image( $row );
		}
		if ( '' === $image ) {
			$image = self::default_image();
			$w     = 2400;
			$h     = 1260;
		}
		return [
			'code'   => (string) $row['code'],
			'url'    => self::share_url( (string) $row['code'] ),
			'image'  => $image,
			'width'  => $w,
			'height' => $h,
		];
	}

	/** The site's default card picture (2400x1260), used when an element's own picture cannot be made in time. */
	public static function default_image(): string {
		return PUBLICTECH_TERMINAL_URL . 'assets/img/share-default.png';
	}

	/** Link-preview crawlers (X, Facebook, LinkedIn, Slack, Discord, Bluesky, WhatsApp, Telegram, Apple and others). */
	public static function is_preview_bot(): bool {
		$ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return (bool) preg_match( '/twitterbot|facebookexternalhit|facebot|linkedinbot|slackbot|slack-imgproxy|discordbot|telegrambot|whatsapp|bluesky|cardyb|applebot|redditbot|skypeuripreview|embedly|pinterest|mastodon|iframely|googlebot|bingbot|vkshare|xing-contenttabreceiver/i', $ua );
	}

	/**
	 * The element's picture, made now if missing: waits up to 20 s for a picture another request is already making,
	 * otherwise makes it (within the daily render cap). '' when it still could not be made.
	 */
	private function ensure_image( array $row ): string {
		$lock = 'pt_share_lock_' . $row['code'];
		$wait = time() + 20;
		while ( get_transient( $lock ) && time() < $wait ) {
			sleep( 1 );
			$fresh = $this->row_by_code( $row['code'] );
			if ( $fresh && '' !== $this->image_url( $fresh ) ) {
				return $this->image_url( $fresh );
			}
		}
		$fresh = $this->row_by_code( $row['code'] );
		if ( $fresh && '' !== $this->image_url( $fresh ) ) {
			return $this->image_url( $fresh );
		}
		if ( ! External_Screenshots::is_configured() || ! self::allow( 'r|all', self::RENDERS_PER_DAY, DAY_IN_SECONDS ) ) {
			return '';
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		set_transient( $lock, 1, 120 );
		$res = $this->capture( $row );
		delete_transient( $lock );
		return is_wp_error( $res ) ? '' : $res;
	}

	/* ---------- /s/{code}/ ---------- */

	public function maybe_serve_share_page(): void {
		$code = (string) get_query_var( self::QV );
		if ( '' === $code ) {
			return;
		}
		$row = self::is_code( $code ) ? $this->row_by_code( $code ) : null;
		if ( ! $row ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET hits = hits + 1 WHERE id = %d', (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$target = self::target_url( $row['path'], $row['skey'], (string) ( $row['host'] ?? '' ) );
		$image  = $this->image_url( $row );
		$w      = self::WIDTH * self::SCALE;
		$h      = self::HEIGHT * self::SCALE;
		// A link-preview crawler builds the post's card from this one fetch and caches it for days, so it must never
		// get a card without a picture: make the picture now (or wait for the one being made), and if that still fails
		// use the site's default card picture. People who open the link are sent on at once, without waiting.
		if ( '' === $image && self::is_preview_bot() ) {
			$image = $this->ensure_image( $row );
		}
		if ( '' === $image ) {
			$image = self::default_image();
			$w     = 2400;
			$h     = 1260;
		}
		$title  = ( '' !== $row['title'] ? $row['title'] : ( '' !== $row['page_title'] ? $row['page_title'] : 'govdata.ca' ) );
		// A section title alone ("By country", "Immigrants to Canada from this country") needs its page beside it.
		if ( '' !== $row['page_title'] && self::HANSARD_HOST !== ( $row['host'] ?? '' ) && false === mb_stripos( $title, $row['page_title'] ) ) {
			$title .= ' — ' . $row['page_title'];
		}
		$desc   = '' !== $row['page_title'] && $row['page_title'] !== $row['title']
			/* translators: %s: page title */
			? sprintf( __( 'From %s on govdata.ca: Canadian public data, in one place.', 'publictech-core' ), $row['page_title'] )
			: __( 'On govdata.ca: Canadian public data, in one place.', 'publictech-core' );
		if ( self::HANSARD_HOST === ( $row['host'] ?? '' ) ) {
			$desc = '' !== $row['page_title']
				/* translators: %s: sitting or meeting title */
				? sprintf( __( 'From %s. Source: House of Commons Hansard, via govdata.ca.', 'publictech-core' ), $row['page_title'] )
				: __( 'Source: House of Commons Hansard, via govdata.ca.', 'publictech-core' );
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		$m = static fn( string $p, string $c, string $attr = 'property' ) => '<meta ' . $attr . '="' . esc_attr( $p ) . '" content="' . esc_attr( $c ) . '">' . "\n";
		echo "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\">\n";
		echo '<title>' . esc_html( $title . ' — govdata.ca' ) . "</title>\n";
		echo '<link rel="canonical" href="' . esc_url( $target ) . '">' . "\n";
		echo $m( 'og:type', 'website' ) . $m( 'og:site_name', 'govdata.ca' ) . $m( 'og:title', $title ) . $m( 'og:description', $desc ) . $m( 'og:url', self::share_url( $row['code'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $m
		echo $m( 'description', $desc, 'name' ) . $m( 'twitter:title', $title, 'name' ) . $m( 'twitter:description', $desc, 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo $m( 'og:image', $image ) . $m( 'og:image:width', (string) $w ) . $m( 'og:image:height', (string) $h ) . $m( 'og:image:type', 'image/png' ) . $m( 'og:image:alt', $title ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo $m( 'twitter:card', 'summary_large_image', 'name' ) . $m( 'twitter:image', $image, 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<meta http-equiv="refresh" content="0;url=' . esc_attr( $target ) . '">' . "\n";
		echo '<script>location.replace(' . wp_json_encode( $target ) . ');</script>' . "\n";
		echo '</head><body><p><a href="' . esc_url( $target ) . '">' . esc_html( $title ) . '</a> — govdata.ca</p></body></html>';
		exit;
	}
}
