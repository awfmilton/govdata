<?php
/**
 * Unit tests for GovAdsClient pure static helpers (Payload and Eligibility).
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAdsClient\Eligibility;
use GovAdsClient\Payload;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ads-client/inc/class-gac-payload.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ads-client/inc/class-gac-eligibility.php';

final class GacClientTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pt_test_options'] = [];
	}

	/** @return array<string,mixed> */
	private function valid_raw(): array {
		return [
			'ad_id'            => 42,
			'zone_id'          => 7,
			'campaign_id'      => 12,
			'type'             => 'image',
			'width'            => 728,
			'height'           => 90,
			'label_h'          => 22,
			'image_url'        => 'https://www.govdata.ca/wp-content/uploads/2026/05/banner.png',
			'alt'              => 'Civic data report',
			'target_url'       => 'https://partner.example.ca/report',
			'impression_token' => 'NDI6NzoxNzAwMDAwMDAwOnBfYWJjZDEyMzQ6YWJjZGVmMTIzNDU2',
		];
	}

	public function test_payload_sanitize_accepts_valid_image_ad_and_strips_extra_fields(): void {
		$raw          = $this->valid_raw();
		$raw['extra'] = 'ignored';
		$raw['html']  = '<script>alert(1)</script>';

		$clean = Payload::sanitize( $raw );
		$this->assertIsArray( $clean );
		$this->assertSame( 42, $clean['ad_id'] );
		$this->assertSame( 7, $clean['zone_id'] );
		$this->assertSame( 12, $clean['campaign_id'] );
		$this->assertSame( 'image', $clean['type'] );
		$this->assertSame( '728x90', $clean['size'] );
		$this->assertSame( 728, $clean['width'] );
		$this->assertSame( 90, $clean['height'] );
		$this->assertSame( 22, $clean['label_h'] );
		$this->assertSame( 'https://www.govdata.ca/wp-content/uploads/2026/05/banner.png', $clean['image_url'] );
		$this->assertSame( 'Civic data report', $clean['alt'] );
		$this->assertSame( 'https://partner.example.ca/report', $clean['target_url'] );
		$this->assertSame( $raw['impression_token'], $clean['impression_token'] );
		$this->assertArrayNotHasKey( 'html', $clean );
		$this->assertArrayNotHasKey( 'extra', $clean );
	}

	public function test_payload_sanitize_rejects_non_image_types(): void {
		foreach ( [ 'sponsored_chart', 'html5', '', 'video' ] as $bad_type ) {
			$raw         = $this->valid_raw();
			$raw['type'] = $bad_type;
			$this->assertNull( Payload::sanitize( $raw ), "Expected null for type: {$bad_type}" );
		}
	}

	public function test_payload_sanitize_enforces_https_and_hub_host_on_urls(): void {
		// Non-https image_url.
		$raw              = $this->valid_raw();
		$raw['image_url'] = 'http://www.govdata.ca/banner.png';
		$this->assertNull( Payload::sanitize( $raw ) );

		// Image hosted on a different host than the hub.
		$raw              = $this->valid_raw();
		$raw['image_url'] = 'https://evil.example.com/banner.png';
		$this->assertNull( Payload::sanitize( $raw ) );

		// Custom hub option matches image host.
		$GLOBALS['pt_test_options']['gac_hub_url'] = 'https://hub.example.ca';
		$raw                                       = $this->valid_raw();
		$raw['image_url']                          = 'https://hub.example.ca/uploads/ad.png';
		$this->assertIsArray( Payload::sanitize( $raw ) );

		// Non-https target_url.
		$raw               = $this->valid_raw();
		$raw['image_url']  = 'https://hub.example.ca/uploads/ad.png';
		$raw['target_url'] = 'http://partner.example.ca/report';
		$this->assertNull( Payload::sanitize( $raw ) );

		// javascript: target_url.
		$raw['target_url'] = 'javascript:alert(1)';
		$this->assertNull( Payload::sanitize( $raw ) );
	}

	public function test_payload_sanitize_validates_dimensions_alt_token_and_label_h(): void {
		// Width and height bounds (1..1000).
		foreach ( [ 0, -10, 1001, 'bad' ] as $bad_dim ) {
			$raw          = $this->valid_raw();
			$raw['width'] = $bad_dim;
			$this->assertNull( Payload::sanitize( $raw ) );

			$raw           = $this->valid_raw();
			$raw['height'] = $bad_dim;
			$this->assertNull( Payload::sanitize( $raw ) );
		}

		// Alt text is stripped and truncated to 150 chars.
		$raw        = $this->valid_raw();
		$raw['alt'] = '<b>' . str_repeat( 'a', 200 ) . '</b>';
		$clean      = Payload::sanitize( $raw );
		$this->assertIsArray( $clean );
		$this->assertSame( 150, strlen( $clean['alt'] ) );
		$this->assertSame( str_repeat( 'a', 150 ), $clean['alt'] );

		// Token must be non-empty base64 up to 512 chars.
		$raw                     = $this->valid_raw();
		$raw['impression_token'] = '';
		$this->assertNull( Payload::sanitize( $raw ) );

		$raw['impression_token'] = str_repeat( 'A', 513 );
		$this->assertNull( Payload::sanitize( $raw ) );

		$raw['impression_token'] = 'abc def!@#';
		$this->assertNull( Payload::sanitize( $raw ) );

		// label_h must be an integer.
		$raw            = $this->valid_raw();
		$raw['label_h'] = 'tall';
		$this->assertNull( Payload::sanitize( $raw ) );

		// ad_id must be positive.
		$raw          = $this->valid_raw();
		$raw['ad_id'] = 0;
		$this->assertNull( Payload::sanitize( $raw ) );
	}

	public function test_eligibility_decide_allows_clean_page_and_refuses_every_block_fact(): void {
		$clean = [
			'is_admin'         => false,
			'is_feed'          => false,
			'is_preview'       => false,
			'is_404'           => false,
			'is_search'        => false,
			'no_ads_meta'      => false,
			'in_excluded_term' => false,
		];

		$this->assertTrue( Eligibility::decide( $clean ) );
		$this->assertTrue( Eligibility::decide( [] ) );

		foreach ( array_keys( $clean ) as $key ) {
			$blocked         = $clean;
			$blocked[ $key ] = true;
			$this->assertFalse( Eligibility::decide( $blocked ), "Expected false when {$key} is true" );
		}
	}

	public function test_host_extraction_and_hub_url_validation(): void {
		$this->assertSame( 'www.govdata.ca', Payload::extract_host( 'https://WWW.GovData.ca:443/wp-json/govads/v1/serve' ) );
		$this->assertSame( 'partner.example.ca', Payload::extract_host( 'partner.example.ca/path' ) );
		$this->assertSame( 'localhost', Payload::extract_host( 'http://localhost:8080/' ) );
		$this->assertSame( '', Payload::extract_host( '' ) );
		$this->assertSame( '', Payload::extract_host( 'not a host!' ) );

		$this->assertSame( 'https://www.govdata.ca', Payload::validate_hub_url( 'https://www.govdata.ca/' ) );
		$this->assertSame( 'http://localhost:8080', Payload::validate_hub_url( 'http://localhost:8080/' ) );
		$this->assertSame( '', Payload::validate_hub_url( 'http://www.govdata.ca' ) );
		$this->assertSame( '', Payload::validate_hub_url( 'ftp://www.govdata.ca' ) );
		$this->assertSame( '', Payload::validate_hub_url( 'https://user:pass@www.govdata.ca' ) );
	}
}
