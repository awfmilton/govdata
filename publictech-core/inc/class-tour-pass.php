<?php
/**
 * Tour pass: lets an anonymous visitor take the multi-page product tour without hitting the 5-page sign-in prompt.
 *
 *   POST /publictech/v1/tour/start  issues a signed, short-lived cookie (pt_tour_pass, 30 minutes) bound to the
 *                                   visitor id (Access_Gate's pt_vid cookie) and a hash of the client IP.
 *                                   At most MAX_PER_DAY passes per IP a day (counted in a transient keyed by the
 *                                   IP hash); asking again while a valid pass is held does not count.
 *   POST /publictech/v1/tour/end    deletes the cookie (the tour's JS also deletes it on Exit / Finish).
 *
 * Access_Gate::is_exempt() runs the publictech_gate_exempt filter; a request for one of the overview tour's own
 * data pages (ROUTE) carrying a valid pass is exempt, and because Access_Gate::gate() returns before counting exempt
 * requests, tour page views are not recorded toward the anonymous allowance. Any other page opened during the tour
 * counts as usual, so a pass cannot be used to read the site ungated. Page widgets still need their page pass, which
 * the page itself carries as usual.
 *
 * Token: "<expiry>.<mac>", mac = first 32 hex of HMAC-SHA256("tour|<expiry>|<vid>|<ip hash>", wp_salt('auth')|pt-tour).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Tour_Pass {

	public const COOKIE      = 'pt_tour_pass';
	public const TTL         = 30 * 60;          // seconds
	public const MAX_PER_DAY = 2;

	/**
	 * The data pages the overview tour opens (tour-steps.js). A pass exempts only these paths, so it cannot be used
	 * to read other data pages without counting. Filter: publictech_tour_pass_paths. Keep in step with tour-steps.js.
	 */
	public const ROUTE = [ '/mp/melanie-joly/', '/country/haiti/', '/data-explorer/' ];

	private static ?self $instance = null;

	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		add_filter( 'publictech_gate_exempt', [ $this, 'gate_exempt' ] );
	}

	/* ---------- pure signing (unit-tested) ---------- */

	/** Hash of the client IP (the raw IP is never stored or put in a cookie). */
	public static function ip_hash( string $ip, string $key ): string {
		return substr( hash_hmac( 'sha256', 'ip|' . $ip, $key ), 0, 16 );
	}

	public static function mac( int $exp, string $vid, string $ip_hash, string $key ): string {
		return substr( hash_hmac( 'sha256', 'tour|' . $exp . '|' . $vid . '|' . $ip_hash, $key ), 0, 32 );
	}

	/** A pass valid until $now + TTL for this visitor id and IP hash. */
	public static function mint( string $vid, string $ip_hash, int $now, string $key ): string {
		$exp = $now + self::TTL;
		return $exp . '.' . self::mac( $exp, $vid, $ip_hash, $key );
	}

	/** True when $token was minted for this visitor id and IP hash with this key and has not expired. */
	public static function verify( string $token, string $vid, string $ip_hash, int $now, string $key ): bool {
		if ( '' === $vid || ! preg_match( '/^(\d{1,12})\.([a-f0-9]{32})$/D', $token, $m ) ) {
			return false;
		}
		$exp = (int) $m[1];
		if ( $exp < $now || $exp > $now + self::TTL ) {    // expired, or an expiry no pass was ever minted with
			return false;
		}
		return hash_equals( self::mac( $exp, $vid, $ip_hash, $key ), $m[2] );
	}

	/** Is $path (a request path, query string allowed) one of the tour's pages? Trailing slash optional. */
	public static function covers( string $path, array $route ): bool {
		$path = '/' . trim( (string) strtok( $path, '?#' ), '/' ) . '/';
		foreach ( $route as $r ) {
			if ( '/' . trim( (string) $r, '/' ) . '/' === $path || ( '/' === $r && '/' === $path ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- WordPress wiring ---------- */

	private static function key(): string {
		return wp_salt( 'auth' ) . '|pt-tour';
	}

	private function who(): array {
		return [ Access_Gate::instance()->visitor_id(), self::ip_hash( client_ip(), self::key() ) ];
	}

	/** Does the current request carry a valid tour pass? */
	public function has_valid_pass(): bool {
		$token = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( '' === $token ) {
			return false;
		}
		[ $vid, $iph ] = $this->who();
		return self::verify( $token, $vid, $iph, time(), self::key() );
	}

	/** publictech_gate_exempt: the tour's own pages, opened during the tour, are neither gated nor counted. */
	public function gate_exempt( $exempt ): bool {
		if ( $exempt ) {
			return true;
		}
		$path  = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
		$home  = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '' !== $home && '/' !== $home && 0 === strpos( $path, rtrim( $home, '/' ) ) ) {
			$path = substr( $path, strlen( rtrim( $home, '/' ) ) );   // WordPress in a sub-directory
		}
		$route = (array) apply_filters( 'publictech_tour_pass_paths', self::ROUTE );
		return self::covers( $path, $route ) && $this->has_valid_pass();
	}

	public function routes(): void {
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/tour/start', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'rest_start' ],
			'permission_callback' => '__return_true',
		] );
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/tour/end', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'rest_end' ],
			'permission_callback' => '__return_true',
		] );
	}

	public function rest_start(): \WP_REST_Response {
		nocache_headers();
		if ( is_user_logged_in() ) {
			return new \WP_REST_Response( [ 'ok' => true, 'needed' => false ], 200 );   // signed-in visitors have no page limit
		}
		if ( $this->has_valid_pass() ) {
			return new \WP_REST_Response( [ 'ok' => true, 'reused' => true ], 200 );
		}
		[ $vid, $iph ] = $this->who();
		$count_key = 'pt_tour_n_' . $iph;
		$count     = (int) get_transient( $count_key );
		if ( $count >= self::MAX_PER_DAY ) {
			return new \WP_REST_Response( [
				'ok'      => false,
				'error'   => 'tour_pass_limit',
				'message' => __( 'The tour can run twice a day without counting toward your free pages. You can still take it; pages you open will count as usual.', 'publictech-core' ),
			], 429 );
		}
		set_transient( $count_key, $count + 1, DAY_IN_SECONDS );
		$now   = time();
		$token = self::mint( $vid, $iph, $now, self::key() );
		$this->set_cookie( $token, $now + self::TTL );
		return new \WP_REST_Response( [ 'ok' => true, 'expires' => $now + self::TTL ], 200 );
	}

	public function rest_end(): \WP_REST_Response {
		nocache_headers();
		$this->set_cookie( '', time() - HOUR_IN_SECONDS );
		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	private function set_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		// Not HttpOnly on purpose: the tour's script deletes it the moment the visitor exits, even offline.
		setcookie( self::COOKIE, $value, [
			'expires'  => $expires,
			'path'     => COOKIEPATH ?: '/',
			'domain'   => COOKIE_DOMAIN ?: '',
			'secure'   => is_ssl(),
			'httponly' => false,
			'samesite' => 'Lax',
		] );
	}
}
