<?php
/**
 * Unit tests for GovAds\Auth pure static helpers.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Auth;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-auth.php';

final class GovAdsAuthTest extends TestCase {

	public function test_parse_key_valid_and_invalid_formats(): void {
		$secret = 'AbCdEf0123456789GhIjKlMnOpQrStUvWxYz0123'; // 40 chars.
		$raw    = 'gak_0123abcd_' . $secret;

		$parsed = Auth::parse_key( $raw );
		$this->assertSame(
			[
				'pid'    => '0123abcd',
				'secret' => $secret,
			],
			$parsed
		);

		// Wrong prefix.
		$this->assertNull( Auth::parse_key( 'gads_0123abcd_' . $secret ) );
		$this->assertNull( Auth::parse_key( '0123abcd_' . $secret ) );

		// Bad pid: uppercase hex, non-hex, too short, too long.
		$this->assertNull( Auth::parse_key( 'gak_0123ABCD_' . $secret ) );
		$this->assertNull( Auth::parse_key( 'gak_0123abcg_' . $secret ) );
		$this->assertNull( Auth::parse_key( 'gak_0123abc_' . $secret ) );
		$this->assertNull( Auth::parse_key( 'gak_0123abcde_' . $secret ) );

		// Short, long, or invalid-character secret.
		$this->assertNull( Auth::parse_key( 'gak_0123abcd_' . substr( $secret, 0, 39 ) ) );
		$this->assertNull( Auth::parse_key( 'gak_0123abcd_' . $secret . 'X' ) );
		$this->assertNull( Auth::parse_key( 'gak_0123abcd_' . substr( $secret, 0, 39 ) . '-' ) );

		// Extra parts or trailing newline.
		$this->assertNull( Auth::parse_key( 'gak_0123abcd_' . $secret . '_extra' ) );
		$this->assertNull( Auth::parse_key( $raw . "\n" ) );
	}

	public function test_hash_secret_is_stable_and_differs_by_pid(): void {
		$secret = 'AbCdEf0123456789GhIjKlMnOpQrStUvWxYz0123';

		$h1 = Auth::hash_secret( $secret, '0123abcd' );
		$h2 = Auth::hash_secret( $secret, '0123abcd' );
		$h3 = Auth::hash_secret( $secret, '89abcdef' );
		$h4 = Auth::hash_secret( 'DifferentSecret0123456789012345678901234', '0123abcd' );

		$this->assertSame( 64, strlen( $h1 ) );
		$this->assertSame( $h1, $h2 );
		$this->assertNotSame( $h1, $h3 );
		$this->assertNotSame( $h1, $h4 );
	}

	public function test_host_allowed_exact_case_www_subdomains_and_empty(): void {
		$this->assertTrue( Auth::host_allowed( 'example.com', [ 'example.com' ] ) );
		$this->assertTrue( Auth::host_allowed( 'EXAMPLE.COM', [ 'example.com' ] ) );
		$this->assertTrue( Auth::host_allowed( 'example.com', [ 'Example.Com' ] ) );

		// Leading www. difference is allowed in either direction.
		$this->assertTrue( Auth::host_allowed( 'www.example.com', [ 'example.com' ] ) );
		$this->assertTrue( Auth::host_allowed( 'example.com', [ 'www.example.com' ] ) );
		$this->assertTrue( Auth::host_allowed( 'WWW.Example.Com', [ 'example.com' ] ) );

		// Subdomains and wildcards are rejected.
		$this->assertFalse( Auth::host_allowed( 'sub.example.com', [ 'example.com' ] ) );
		$this->assertFalse( Auth::host_allowed( 'www.sub.example.com', [ 'example.com' ] ) );
		$this->assertFalse( Auth::host_allowed( 'sub.example.com', [ '*.example.com' ] ) );

		// Empty list or empty host returns false.
		$this->assertFalse( Auth::host_allowed( 'example.com', [] ) );
		$this->assertFalse( Auth::host_allowed( '', [ 'example.com' ] ) );
	}

	public function test_origin_host_parses_origins_urls_and_rejects_garbage(): void {
		$this->assertSame( 'example.com', Auth::origin_host( 'https://example.com' ) );
		$this->assertSame( 'example.com', Auth::origin_host( 'https://EXAMPLE.COM:8443' ) );
		$this->assertSame( 'www.news.example.ca', Auth::origin_host( 'https://www.news.example.ca/2026/budget?page=2#top' ) );
		$this->assertSame( 'localhost', Auth::origin_host( 'http://localhost:8080/test' ) );

		$this->assertSame( '', Auth::origin_host( '' ) );
		$this->assertSame( '', Auth::origin_host( 'null' ) );
		$this->assertSame( '', Auth::origin_host( 'not a url' ) );
		$this->assertSame( '', Auth::origin_host( 'javascript:alert(1)' ) );
		$this->assertSame( '', Auth::origin_host( '//example.com/path' ) );
		$this->assertSame( '', Auth::origin_host( 'ftp://example.com' ) );
		$this->assertSame( '', Auth::origin_host( 'https://*.example.com' ) );
	}
}
