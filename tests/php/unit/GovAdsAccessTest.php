<?php
/**
 * Unit tests for GovAds\Access and GovAds\Media pure helper methods.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Access;
use GovAds\Media;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-renderer.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-policy.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-access.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-media.php';

final class GovAdsAccessTest extends TestCase {

	public function test_may_attach_requires_positive_equal_owners(): void {
		$this->assertTrue( Access::may_attach( 42, 42 ) );
		$this->assertFalse( Access::may_attach( 42, 99 ) );
		$this->assertFalse( Access::may_attach( 0, 0 ) );
		$this->assertFalse( Access::may_attach( 0, 42 ) );
		$this->assertFalse( Access::may_attach( 42, 0 ) );
		$this->assertFalse( Access::may_attach( -1, -1 ) );
	}

	public function test_delay_needed_returns_remaining_microseconds_or_zero(): void {
		$this->assertSame( 0, Access::delay_needed( 100.0, 101.5, 1.5 ) );
		$this->assertSame( 0, Access::delay_needed( 100.0, 102.25, 1.5 ) );
		$this->assertEqualsWithDelta( 1100000, Access::delay_needed( 100.0, 100.4, 1.5 ), 1000 );
		$this->assertSame( 0, Access::delay_needed( 100.0, 100.0, 0.0 ) );
	}

	public function test_media_size_matches_exact_and_double_scale(): void {
		$this->assertTrue( Media::size_matches( 300, 250, '300x250' ) );
		$this->assertTrue( Media::size_matches( 600, 500, '300x250' ) );
		$this->assertTrue( Media::size_matches( 728, 90, '728x90' ) );
		$this->assertTrue( Media::size_matches( 1456, 180, '728x90' ) );

		$this->assertFalse( Media::size_matches( 301, 250, '300x250' ) );
		$this->assertFalse( Media::size_matches( 728, 90, '300x250' ) );
		$this->assertFalse( Media::size_matches( 300, 250, '999x999' ) );
		$this->assertFalse( Media::size_matches( 0, 0, '300x250' ) );
	}

	public function test_media_allowed_mime_accepts_only_png_jpeg_and_webp(): void {
		$this->assertTrue( Media::allowed_mime( 'image/png' ) );
		$this->assertTrue( Media::allowed_mime( 'image/jpeg' ) );
		$this->assertTrue( Media::allowed_mime( 'image/webp' ) );
		$this->assertTrue( Media::allowed_mime( 'IMAGE/PNG' ) );

		$this->assertFalse( Media::allowed_mime( 'image/gif' ) );
		$this->assertFalse( Media::allowed_mime( 'image/svg+xml' ) );
		$this->assertFalse( Media::allowed_mime( 'application/pdf' ) );
		$this->assertFalse( Media::allowed_mime( 'text/html' ) );
		$this->assertFalse( Media::allowed_mime( '' ) );
	}
}
