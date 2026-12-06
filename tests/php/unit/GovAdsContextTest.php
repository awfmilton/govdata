<?php
/**
 * Unit tests for GovAds\Context pure static helpers.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Context;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-context.php';

final class GovAdsContextTest extends TestCase {

	public function test_province_for_riding_maps_valid_numbers_and_rejects_junk(): void {
		$this->assertSame( 'on', Context::province_for_riding( '35107' ) );
		$this->assertSame( 'bc', Context::province_for_riding( '59001' ) );
		$this->assertSame( 'qc', Context::province_for_riding( '24001' ) );
		$this->assertSame( 'nl', Context::province_for_riding( '10001' ) );
		$this->assertSame( 'nu', Context::province_for_riding( '62001' ) );

		$this->assertSame( '', Context::province_for_riding( '' ) );
		$this->assertSame( '', Context::province_for_riding( 'junk' ) );
		$this->assertSame( '', Context::province_for_riding( '3510' ) );
		$this->assertSame( '', Context::province_for_riding( '351070' ) );
		$this->assertSame( '', Context::province_for_riding( '99999' ) );
	}

	public function test_normalize_drops_invalid_values_keeps_order_and_dedupes(): void {
		$raw = [
			'province' => [ 'ON', 'xx', 'bc', 'on', 'qc', '' ],
			'riding'   => [ '35107', 'bad', '99999', '59001', '35107', '1234' ],
			'org'      => [ 'Acme-Corp', 'bad slug!', 'acme-corp', 'canada_post' ],
			'topic'    => [ 'riding_report', 'unknown_topic', 'home', 'riding_report' ],
			'unknown'  => [ 'anything' ],
		];

		$expected = [
			'province' => [ 'on', 'bc', 'qc' ],
			'riding'   => [ '35107', '59001' ],
			'org'      => [ 'acme-corp', 'canada_post' ],
			'topic'    => [ 'riding_report', 'home' ],
		];

		$this->assertSame( $expected, Context::normalize( $raw ) );

		// All-invalid or unknown input normalizes to empty array.
		$this->assertSame(
			[],
			Context::normalize(
				[
					'province' => [ 'zz' ],
					'riding'   => [ 'abc' ],
					'foo'      => [ 'bar' ],
				]
			)
		);
	}

	public function test_matches_handles_run_of_site_or_within_and_across_and_missing_ctx(): void {
		$ctx = [
			'province' => [ 'on' ],
			'riding'   => [ '35107' ],
			'topic'    => [ 'riding_report' ],
		];

		// Empty targets = run of site.
		$this->assertTrue( Context::matches( [], [] ) );
		$this->assertTrue( Context::matches( [], $ctx ) );
		$this->assertTrue( Context::matches( [ 'province' => [], 'topic' => [] ], $ctx ) );

		// OR within a dimension.
		$this->assertTrue( Context::matches( [ 'province' => [ 'bc', 'on' ] ], $ctx ) );
		$this->assertFalse( Context::matches( [ 'province' => [ 'bc', 'qc' ] ], $ctx ) );

		// AND across dimensions.
		$this->assertTrue(
			Context::matches(
				[
					'province' => [ 'on', 'qc' ],
					'topic'    => [ 'riding_report' ],
				],
				$ctx
			)
		);
		$this->assertFalse(
			Context::matches(
				[
					'province' => [ 'on' ],
					'topic'    => [ 'home' ],
				],
				$ctx
			)
		);

		// Targeted dimension missing in page context returns false.
		$this->assertFalse( Context::matches( [ 'org' => [ 'acme-corp' ] ], $ctx ) );
		$this->assertFalse( Context::matches( [ 'province' => [ 'on' ] ], [ 'topic' => [ 'home' ] ] ) );
	}

	public function test_sign_and_verify_round_trip_tamper_detection_and_key_order(): void {
		$secret = 'test-hmac-secret-key';
		$ctx_a  = [
			'province' => [ 'on' ],
			'riding'   => [ '35107' ],
			'topic'    => [ 'riding_report' ],
		];
		$ctx_b  = [
			'topic'    => [ 'riding_report' ],
			'riding'   => [ '35107' ],
			'province' => [ 'on' ],
		];

		$sig = Context::sign( $ctx_a, $secret );
		$this->assertNotSame( '', $sig );
		$this->assertTrue( Context::verify( $ctx_a, $sig, $secret ) );

		// Key order does not matter.
		$this->assertSame( $sig, Context::sign( $ctx_b, $secret ) );
		$this->assertTrue( Context::verify( $ctx_b, $sig, $secret ) );

		// Tampered value fails verification.
		$tampered             = $ctx_a;
		$tampered['province'] = [ 'bc' ];
		$this->assertFalse( Context::verify( $tampered, $sig, $secret ) );

		// Wrong secret or empty signature fails verification.
		$this->assertFalse( Context::verify( $ctx_a, $sig, 'other-secret' ) );
		$this->assertFalse( Context::verify( $ctx_a, '', $secret ) );
		$this->assertFalse( Context::verify( $ctx_a, $sig, '' ) );
	}

	public function test_topic_for_url_classifies_home_and_other_paths(): void {
		$this->assertSame( 'home', Context::topic_for_url( '/' ) );
		$this->assertSame( 'home', Context::topic_for_url( 'https://www.govdata.ca/?x=1' ) );
		$this->assertSame( 'home', Context::topic_for_url( 'https://www.govdata.ca' ) );
		$this->assertSame( 'other', Context::topic_for_url( '/foo/' ) );
		$this->assertSame( 'other', Context::topic_for_url( 'https://www.govdata.ca/tbay-rainy-river/' ) );
		$this->assertSame( 'other', Context::topic_for_url( '' ) );
	}
}
