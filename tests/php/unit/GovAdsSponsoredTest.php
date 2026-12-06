<?php
/**
 * Unit tests for GovAds\Sponsored and GovAds\Preview pure static helpers.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Preview;
use GovAds\Sponsored;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-renderer.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-policy.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-sponsored.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-preview.php';

final class GovAdsSponsoredTest extends TestCase {

	public function test_source_is_open_accepts_allowlisted_open_endpoints(): void {
		$this->assertTrue(
			Sponsored::source_is_open(
				[
					'type'     => 'rest',
					'endpoint' => '/publictech/v1/stream/grantconts/contracts',
				]
			)
		);
		$this->assertTrue(
			Sponsored::source_is_open(
				[
					'type'     => 'endpoint',
					'endpoint' => '/publictech/v1/riding/35001',
				]
			)
		);
		$this->assertTrue(
			Sponsored::source_is_open(
				[
					'type'     => 'rest',
					'endpoint' => '/publictech/v1/map/riding-totals',
				]
			)
		);
		$this->assertTrue(
			Sponsored::source_is_open(
				[
					'type'     => 'rest',
					'endpoint' => '/publictech/v1/entity/health-canada',
				]
			)
		);
		$this->assertTrue(
			Sponsored::source_is_open(
				[
					'type'     => 'rest',
					'endpoint' => '/publictech/v1/dashboard/stats',
				]
			)
		);
	}

	public function test_source_is_open_rejects_static_nc_and_traversal_sources(): void {
		$this->assertFalse(
			Sponsored::source_is_open(
				[
					'type' => 'static',
					'rows' => [ [ 'a' => 1 ] ],
				]
			)
		);
		$this->assertFalse(
			Sponsored::source_is_open(
				[
					'type'     => 'ai',
					'query_id' => 'abcdef1234',
				]
			)
		);

		$blocked = [
			'/publictech/v1/mp/12345',
			'/publictech/v1/hansard/debates',
			'/publictech/v1/schema/tables',
			'/publictech/v1/lmia/employers',
			'/publictech/v1/ask',
			'/publictech/v1/map/country',
			'/publictech/v1/map/country-totals',
			'/publictech/v1/stream/grantconts/../hansard/debates',
			'/publictech/v1/riding/../../mp/1',
			'/publictech/v1/stream/grantconts/',
			'https://evil.example/publictech/v1/riding/35001',
			'',
		];

		foreach ( $blocked as $endpoint ) {
			$this->assertFalse(
				Sponsored::source_is_open(
					[
						'type'     => 'rest',
						'endpoint' => $endpoint,
					]
				),
				'Expected endpoint to be rejected: ' . $endpoint
			);
		}
	}

	public function test_spec_hash_is_stable_and_changes_on_spec_or_source_edit(): void {
		$spec   = '{"version":1,"data":{"type":"bar"}}';
		$source = '{"type":"rest","endpoint":"/publictech/v1/riding/35001"}';

		$hash1 = Sponsored::spec_hash( $spec, $source );
		$hash2 = Sponsored::spec_hash( $spec, $source );

		$this->assertSame( 64, strlen( $hash1 ) );
		$this->assertSame( $hash1, $hash2 );

		$changed_spec = Sponsored::spec_hash( '{"version":1,"data":{"type":"line"}}', $source );
		$this->assertNotSame( $hash1, $changed_spec );

		$changed_source = Sponsored::spec_hash( $spec, '{"type":"rest","endpoint":"/publictech/v1/riding/35002"}' );
		$this->assertNotSame( $hash1, $changed_source );
	}

	public function test_preview_token_valid_expired_tampered_and_wrong_salt(): void {
		$ad_id   = 42;
		$now     = 1765000000;
		$expires = $now + Preview::TTL_SECONDS;
		$salt    = 'salt-initial-01';
		$secret  = 'test-hmac-secret';

		$salt_lookup = static fn( int $id ): string => $id === $ad_id ? $salt : '';

		$token = Preview::make_token( $ad_id, $expires, $salt, $secret );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_\-]+$/', $token );

		// Valid before and at expiry.
		$this->assertSame( $ad_id, Preview::parse_token( $token, $salt_lookup, $secret, $now ) );
		$this->assertSame( $ad_id, Preview::parse_token( $token, $salt_lookup, $secret, $expires ) );

		// Expired after expiry timestamp.
		$this->assertSame( 0, Preview::parse_token( $token, $salt_lookup, $secret, $expires + 1 ) );

		// Tampered token fails verification.
		$tampered = $token;
		$pos      = (int) floor( strlen( $tampered ) / 2 );
		$tampered[ $pos ] = 'A' === $tampered[ $pos ] ? 'B' : 'A';
		$this->assertSame( 0, Preview::parse_token( $tampered, $salt_lookup, $secret, $now ) );
		$this->assertSame( 0, Preview::parse_token( 'not!valid!base64', $salt_lookup, $secret, $now ) );

		// Wrong or rotated salt fails verification.
		$wrong_salt = static fn( int $id ): string => 'salt-rotated-02';
		$this->assertSame( 0, Preview::parse_token( $token, $wrong_salt, $secret, $now ) );

		// Missing salt or wrong secret fails verification.
		$empty_salt = static fn( int $id ): string => '';
		$this->assertSame( 0, Preview::parse_token( $token, $empty_salt, $secret, $now ) );
		$this->assertSame( 0, Preview::parse_token( $token, $salt_lookup, 'other-secret', $now ) );
	}
}
