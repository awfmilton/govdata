<?php
/**
 * Partner site API key generation, storage, rotation, revocation, and verification.
 *
 * Raw keys use the format gak_<pid>_<secret>, where pid is 8 lowercase hex
 * characters and secret is 40 alphanumeric characters. Only the SHA-256 hash of
 * secret|pid is stored. Attribution uses site_key "p_<pid>" (empty string means
 * govdata.ca itself). Pure static helpers require no WordPress runtime.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Auth {

	public const OPTION_KEY = 'govads_partners';

	private const DEFAULT_RATE_PER_MIN = 600;
	private const ROTATION_GRACE_SECS  = 86400; // 24 hours.
	private const LAST_USED_THROTTLE   = 600;   // 10 minutes.
	private const SECRET_ALPHABET      = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {}

	// Pure static helpers.

	/**
	 * Parse a raw partner API key (gak_<pid>_<secret>).
	 *
	 * @return array{ pid: string, secret: string }|null
	 */
	public static function parse_key( string $raw ): ?array {
		if ( 1 !== preg_match( '/^gak_([0-9a-f]{8})_([A-Za-z0-9]{40})\z/', $raw, $m ) ) {
			return null;
		}
		return [
			'pid'    => $m[1],
			'secret' => $m[2],
		];
	}

	/**
	 * Hash a partner secret bound to its public partner ID.
	 */
	public static function hash_secret( string $secret, string $pid ): string {
		return hash( 'sha256', $secret . '|' . $pid );
	}

	/**
	 * Whether a hostname is permitted by the partner's allowlist.
	 *
	 * Exact match, case-insensitive, also allowing a leading "www." difference.
	 * Wildcards are never matched.
	 *
	 * @param string   $host  Hostname to test.
	 * @param string[] $hosts Partner allowlist.
	 */
	public static function host_allowed( string $host, array $hosts ): bool {
		$norm = self::normalize_host( $host );
		if ( '' === $norm || empty( $hosts ) ) {
			return false;
		}

		$bare = str_starts_with( $norm, 'www.' ) ? substr( $norm, 4 ) : $norm;

		foreach ( $hosts as $allowed ) {
			if ( ! is_scalar( $allowed ) ) {
				continue;
			}
			$a = self::normalize_host( (string) $allowed );
			if ( '' === $a ) {
				continue;
			}
			$a_bare = str_starts_with( $a, 'www.' ) ? substr( $a, 4 ) : $a;
			if ( $a === $norm || ( '' !== $bare && $a_bare === $bare ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract a normalized lowercase hostname from an Origin header or HTTP(S) URL.
	 * Returns '' when the input is empty or not a valid HTTP(S) URL.
	 */
	public static function origin_host( string $origin_or_url ): string {
		$trimmed = trim( $origin_or_url );
		if ( '' === $trimmed || 1 !== preg_match( '#^https?://#i', $trimmed ) ) {
			return '';
		}
		$parts = parse_url( $trimmed );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! is_string( $parts['host'] ) ) {
			return '';
		}
		return self::normalize_host( $parts['host'] );
	}

	/**
	 * Extract the 8-hex partner ID from a site_key ("p_<pid>"), or '' if not a partner key.
	 */
	public static function pid_from_site_key( string $site_key ): string {
		if ( 1 === preg_match( '/^p_([0-9a-f]{8})\z/', $site_key, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Normalize a list of hostnames and optionally merge the host from a site URL.
	 *
	 * @param array<int,mixed> $raw_hosts Raw host entries.
	 * @param string           $site_url  Optional site URL whose host is added automatically.
	 * @return string[]
	 */
	public static function normalize_hosts( array $raw_hosts, string $site_url = '' ): array {
		$out = [];

		$site_host = self::origin_host( $site_url );
		if ( '' !== $site_host ) {
			$out[] = $site_host;
		}

		foreach ( $raw_hosts as $entry ) {
			if ( ! is_scalar( $entry ) ) {
				continue;
			}
			$text = trim( (string) $entry );
			if ( '' === $text ) {
				continue;
			}
			$host = preg_match( '#^https?://#i', $text )
				? self::origin_host( $text )
				: self::normalize_host( $text );
			if ( '' !== $host && ! in_array( $host, $out, true ) ) {
				$out[] = $host;
			}
		}

		return $out;
	}

	// WordPress partner management.

	/**
	 * Create a new partner site and return its public ID and one-time raw key.
	 *
	 * @param string   $label        Partner display label.
	 * @param string   $site_url     Partner site URL.
	 * @param string[] $hosts        Allowed hostnames (site URL host is added automatically).
	 * @param int      $rate_per_min Per-minute request cap for /serve.
	 * @return array{ pid: string, raw: string }
	 */
	public function create_partner( string $label, string $site_url = '', array $hosts = [], int $rate_per_min = self::DEFAULT_RATE_PER_MIN ): array {
		$partners = $this->partners();

		do {
			$pid = bin2hex( random_bytes( 4 ) );
		} while ( isset( $partners[ $pid ] ) );

		$secret      = $this->generate_secret();
		$raw         = 'gak_' . $pid . '_' . $secret;
		$clean_url   = esc_url_raw( $site_url );
		$clean_hosts = self::normalize_hosts( $hosts, $clean_url );

		$partners[ $pid ] = [
			'pid'          => $pid,
			'label'        => sanitize_text_field( $label ),
			'site_url'     => $clean_url,
			'hosts'        => $clean_hosts,
			'hash'         => self::hash_secret( $secret, $pid ),
			'prev_hash'    => '',
			'prev_expires' => 0,
			'active'       => true,
			'created'      => gmdate( 'Y-m-d H:i:s' ),
			'rotated_at'   => '',
			'revoked_at'   => '',
			'rate_per_min' => max( 1, $rate_per_min ),
			'last_used'    => 0,
		];

		update_option( self::OPTION_KEY, $partners, false );

		return [
			'pid' => $pid,
			'raw' => $raw,
		];
	}

	/**
	 * Rotate a partner's secret. The old secret continues working for 24 hours.
	 * Returns [ 'raw' => string ] or [] if the partner does not exist or is inactive.
	 *
	 * @return array{ raw?: string }
	 */
	public function rotate( string $pid ): array {
		$partners = $this->partners();
		if ( ! isset( $partners[ $pid ] ) || empty( $partners[ $pid ]['active'] ) ) {
			return [];
		}

		$secret = $this->generate_secret();
		$raw    = 'gak_' . $pid . '_' . $secret;

		$partners[ $pid ]['prev_hash']    = (string) ( $partners[ $pid ]['hash'] ?? '' );
		$partners[ $pid ]['prev_expires'] = time() + self::ROTATION_GRACE_SECS;
		$partners[ $pid ]['hash']         = self::hash_secret( $secret, $pid );
		$partners[ $pid ]['rotated_at']   = gmdate( 'Y-m-d H:i:s' );

		update_option( self::OPTION_KEY, $partners, false );

		return [ 'raw' => $raw ];
	}

	/**
	 * Immediately revoke a partner key and clear any grace-period previous hash.
	 */
	public function revoke( string $pid ): void {
		$partners = $this->partners();
		if ( ! isset( $partners[ $pid ] ) ) {
			return;
		}

		$partners[ $pid ]['active']       = false;
		$partners[ $pid ]['prev_hash']    = '';
		$partners[ $pid ]['prev_expires'] = 0;
		$partners[ $pid ]['revoked_at']   = gmdate( 'Y-m-d H:i:s' );

		update_option( self::OPTION_KEY, $partners, false );
	}

	/**
	 * Verify a raw partner API key. Returns the partner record when active and
	 * the secret matches the current hash or an unexpired previous hash.
	 *
	 * @return array<string,mixed>|null
	 */
	public function verify( string $raw ): ?array {
		$parsed = self::parse_key( $raw );
		if ( null === $parsed ) {
			return null;
		}

		$partner = $this->partner( $parsed['pid'] );
		if ( null === $partner || empty( $partner['active'] ) ) {
			return null;
		}

		$candidate    = self::hash_secret( $parsed['secret'], $parsed['pid'] );
		$current_hash = (string) ( $partner['hash'] ?? '' );
		$matched      = '' !== $current_hash && hash_equals( $current_hash, $candidate );

		if ( ! $matched ) {
			$prev_hash    = (string) ( $partner['prev_hash'] ?? '' );
			$prev_expires = (int) ( $partner['prev_expires'] ?? 0 );
			if ( '' !== $prev_hash && $prev_expires > time() && hash_equals( $prev_hash, $candidate ) ) {
				$matched = true;
			}
		}

		if ( ! $matched ) {
			return null;
		}

		$now       = time();
		$last_used = (int) ( $partner['last_used'] ?? 0 );
		if ( ( $now - $last_used ) >= self::LAST_USED_THROTTLE ) {
			$pid = $parsed['pid'];
			add_action( 'shutdown', fn() => $this->bump_last_used( $pid, $now ) );
		}

		return $partner;
	}

	/**
	 * Return a single partner record by pid, or null if not found.
	 *
	 * @return array<string,mixed>|null
	 */
	public function partner( string $pid ): ?array {
		$partners = $this->partners();
		if ( isset( $partners[ $pid ] ) && is_array( $partners[ $pid ] ) ) {
			return $partners[ $pid ];
		}
		return null;
	}

	/**
	 * Return all partner records keyed by pid.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function partners(): array {
		$raw = get_option( self::OPTION_KEY, [] );
		return is_array( $raw ) ? $raw : [];
	}

	/**
	 * Human-readable site label for a tracking site_key.
	 * Empty string maps to "govdata.ca".
	 */
	public function label_for_site_key( string $site_key ): string {
		if ( '' === $site_key ) {
			return 'govdata.ca';
		}
		$pid = self::pid_from_site_key( $site_key );
		if ( '' !== $pid ) {
			$partner = $this->partner( $pid );
			if ( null !== $partner ) {
				$label = trim( (string) ( $partner['label'] ?? '' ) );
				if ( '' !== $label ) {
					return $label;
				}
			}
		}
		return $site_key;
	}

	// Private helpers.

	private static function normalize_host( string $raw ): string {
		$h = rtrim( strtolower( trim( $raw ) ), '.' );
		if ( '' === $h || str_contains( $h, '*' ) ) {
			return '';
		}
		if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*$/', $h ) ) {
			return '';
		}
		return $h;
	}

	private function generate_secret(): string {
		$max = strlen( self::SECRET_ALPHABET ) - 1;
		$out = '';
		for ( $i = 0; $i < 40; $i++ ) {
			$out .= self::SECRET_ALPHABET[ random_int( 0, $max ) ];
		}
		return $out;
	}

	private function bump_last_used( string $pid, int $ts ): void {
		$partners = $this->partners();
		if ( ! isset( $partners[ $pid ] ) || ! is_array( $partners[ $pid ] ) ) {
			return;
		}
		$current = (int) ( $partners[ $pid ]['last_used'] ?? 0 );
		if ( ( $ts - $current ) < self::LAST_USED_THROTTLE ) {
			return;
		}
		$partners[ $pid ]['last_used'] = $ts;
		update_option( self::OPTION_KEY, $partners, false );
	}
}
