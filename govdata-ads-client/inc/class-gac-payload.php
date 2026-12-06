<?php
/**
 * Pure payload sanitizing and hub URL / host validation helpers.
 *
 * Usable without a full WordPress bootstrap so unit tests can load this file
 * directly.
 *
 * @package GovAdsClient
 */

namespace GovAdsClient;

defined( 'ABSPATH' ) || exit;

final class Payload {

	public const DEFAULT_HUB_URL = 'https://www.govdata.ca';
	public const ZONE_REGEX      = '/^[a-z0-9_]{1,40}$/';

	private function __construct() {}

	/**
	 * Extract a lowercase hostname from a URL or bare host string.
	 * Returns '' when the input is empty or not a valid hostname.
	 */
	public static function extract_host( string $url_or_host ): string {
		$value = trim( $url_or_host );
		if ( '' === $value ) {
			return '';
		}

		$candidate = str_contains( $value, '://' ) ? $value : 'https://' . ltrim( $value, '/' );
		$host      = parse_url( $candidate, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}

		$host = rtrim( strtolower( $host ), '.' );
		if ( '' === $host || strlen( $host ) > 253 ) {
			return '';
		}
		if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $host ) || str_contains( $host, '..' ) ) {
			return '';
		}

		return $host;
	}

	/**
	 * Validate a configured hub URL.
	 * Requires https, except http is allowed when the host is localhost.
	 * Returns the normalized URL without trailing slash, or '' if invalid.
	 */
	public static function validate_hub_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		$clean = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url, [ 'https', 'http' ] ) : $url;
		if ( ! is_string( $clean ) || '' === $clean ) {
			return '';
		}

		$parts = parse_url( $clean );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = self::extract_host( (string) $parts['host'] );
		if ( '' === $host ) {
			return '';
		}

		if ( 'https' !== $scheme && ! ( 'http' === $scheme && 'localhost' === $host ) ) {
			return '';
		}

		if ( ! filter_var( $clean, FILTER_VALIDATE_URL ) ) {
			return '';
		}

		return rtrim( $clean, '/' );
	}

	/**
	 * Validate a zone slug against the allowed pattern.
	 */
	public static function is_valid_zone( string $zone ): bool {
		return 1 === preg_match( self::ZONE_REGEX, $zone );
	}

	/**
	 * Whitelist and sanitize a hub /serve payload for partner display.
	 *
	 * Only type 'image' is accepted (sponsored charts are not served to
	 * partners). Both image_url and target_url must be https URLs, and
	 * image_url must be hosted on the configured hub host.
	 *
	 * @param array<string,mixed> $raw      Decoded JSON body from the hub.
	 * @param string              $hub_host Optional hub host or hub URL override.
	 * @return array<string,mixed>|null
	 */
	public static function sanitize( array $raw, string $hub_host = '' ): ?array {
		$ad_id = self::parse_int( $raw['ad_id'] ?? null );
		if ( null === $ad_id || $ad_id <= 0 ) {
			return null;
		}

		$zone_id = array_key_exists( 'zone_id', $raw ) ? self::parse_int( $raw['zone_id'] ) : 0;
		if ( null === $zone_id || $zone_id < 0 ) {
			return null;
		}

		$campaign_id = array_key_exists( 'campaign_id', $raw ) ? self::parse_int( $raw['campaign_id'] ) : 0;
		if ( null === $campaign_id || $campaign_id < 0 ) {
			return null;
		}

		if ( ! isset( $raw['type'] ) || 'image' !== $raw['type'] ) {
			return null;
		}

		$width  = self::parse_int( $raw['width'] ?? null );
		$height = self::parse_int( $raw['height'] ?? null );
		if ( null === $width || $width < 1 || $width > 1000 ) {
			return null;
		}
		if ( null === $height || $height < 1 || $height > 1000 ) {
			return null;
		}

		if ( array_key_exists( 'label_h', $raw ) ) {
			$label_h = self::parse_int( $raw['label_h'] );
			if ( null === $label_h || $label_h < 0 || $label_h > 100 ) {
				return null;
			}
		} else {
			$label_h = 22;
		}

		$expected_host = self::resolve_hub_host( $hub_host );
		if ( '' === $expected_host ) {
			return null;
		}

		$image_url = self::sanitize_https_url( $raw['image_url'] ?? null );
		if ( '' === $image_url ) {
			return null;
		}
		$image_host = self::extract_host( $image_url );
		if ( '' === $image_host || $image_host !== $expected_host ) {
			return null;
		}

		$target_url = self::sanitize_https_url( $raw['target_url'] ?? null );
		if ( '' === $target_url ) {
			return null;
		}

		if ( array_key_exists( 'alt', $raw ) && null !== $raw['alt'] && ! is_string( $raw['alt'] ) ) {
			return null;
		}
		$alt = sanitize_text_field( (string) ( $raw['alt'] ?? '' ) );
		$alt = function_exists( 'mb_substr' ) ? mb_substr( $alt, 0, 150, 'UTF-8' ) : substr( $alt, 0, 150 );

		if ( ! isset( $raw['impression_token'] ) || ! is_string( $raw['impression_token'] ) ) {
			return null;
		}
		$token = $raw['impression_token'];
		if ( '' === $token || strlen( $token ) > 512 || 1 !== preg_match( '/^[A-Za-z0-9+\/=]+$/', $token ) ) {
			return null;
		}

		return [
			'ad_id'            => $ad_id,
			'zone_id'          => $zone_id,
			'campaign_id'      => $campaign_id,
			'size'             => sprintf( '%dx%d', $width, $height ),
			'width'            => $width,
			'height'           => $height,
			'label_h'          => $label_h,
			'type'             => 'image',
			'image_url'        => $image_url,
			'alt'              => $alt,
			'target_url'       => $target_url,
			'impression_token' => $token,
		];
	}

	private static function resolve_hub_host( string $hub_host ): string {
		if ( '' !== $hub_host ) {
			return self::extract_host( $hub_host );
		}
		$configured = function_exists( 'get_option' )
			? (string) get_option( 'gac_hub_url', self::DEFAULT_HUB_URL )
			: self::DEFAULT_HUB_URL;
		if ( '' === $configured ) {
			$configured = self::DEFAULT_HUB_URL;
		}
		return self::extract_host( $configured );
	}

	private static function sanitize_https_url( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$url = trim( $value );
		if ( '' === $url || preg_match( '/[\s<>"\']/', $url ) ) {
			return '';
		}

		$clean = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url, [ 'https' ] ) : $url;
		if ( ! is_string( $clean ) || '' === $clean ) {
			return '';
		}

		$parts = parse_url( $clean );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return '';
		}
		if ( '' === self::extract_host( (string) $parts['host'] ) ) {
			return '';
		}
		if ( ! filter_var( $clean, FILTER_VALIDATE_URL ) ) {
			return '';
		}

		return $clean;
	}

	private static function parse_int( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value ) ) {
			return (int) $value;
		}
		return null;
	}
}
