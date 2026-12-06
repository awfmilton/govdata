<?php
/**
 * Unit tests for GovAds\Archive pure static helpers.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use GovAds\Archive;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-context.php';
require_once dirname( __DIR__, 3 ) . '/govdata-ad-services/inc/class-ads-archive.php';

final class GovAdsArchiveTest extends TestCase {

	public function test_impression_range_boundaries(): void {
		$this->assertSame( 'Fewer than 1,000', Archive::impression_range( -10 ) );
		$this->assertSame( 'Fewer than 1,000', Archive::impression_range( 0 ) );
		$this->assertSame( 'Fewer than 1,000', Archive::impression_range( 999 ) );
		$this->assertSame( '1,000 to 10,000', Archive::impression_range( 1000 ) );
		$this->assertSame( '1,000 to 10,000', Archive::impression_range( 9999 ) );
		$this->assertSame( '10,000 to 50,000', Archive::impression_range( 10000 ) );
		$this->assertSame( '10,000 to 50,000', Archive::impression_range( 49999 ) );
		$this->assertSame( '50,000 to 100,000', Archive::impression_range( 50000 ) );
		$this->assertSame( '50,000 to 100,000', Archive::impression_range( 99999 ) );
		$this->assertSame( '100,000 to 500,000', Archive::impression_range( 100000 ) );
		$this->assertSame( '100,000 to 500,000', Archive::impression_range( 499999 ) );
		$this->assertSame( 'More than 500,000', Archive::impression_range( 500000 ) );
		$this->assertSame( 'More than 500,000', Archive::impression_range( 99999999 ) );
	}

	public function test_zone_label_and_format_zones(): void {
		$this->assertSame( 'Home page banner', Archive::zone_label( 'dashboard_below_hero' ) );
		$this->assertSame( 'Riding reports', Archive::zone_label( 'riding_report_sidebar' ) );
		$this->assertSame( 'Organisation reports', Archive::zone_label( 'entity_report_sidebar' ) );
		$this->assertSame( 'Site footer', Archive::zone_label( 'global_footer' ) );
		$this->assertSame( 'Chart pages', Archive::zone_label( 'chart_sponsor' ) );
		$this->assertSame( 'Partner sidebar', Archive::zone_label( 'partner_sidebar' ) );
		$this->assertSame( '', Archive::zone_label( '   ' ) );

		$this->assertSame(
			'Home page banner, Site footer',
			Archive::format_zones( [ 'dashboard_below_hero', 'global_footer', 'dashboard_below_hero', '' ] )
		);
		$this->assertSame( 'Not recorded', Archive::format_zones( [] ) );
	}

	public function test_format_targets(): void {
		$this->assertSame( 'All pages', Archive::format_targets( [] ) );
		$this->assertSame( 'All pages', Archive::format_targets( [ 'province' => [], 'topic' => [] ] ) );

		$this->assertSame(
			'Province: Ontario, Quebec; Topic: Riding reports',
			Archive::format_targets(
				[
					'province' => [ 'on', 'qc', 'on' ],
					'topic'    => [ 'riding_report' ],
				]
			)
		);

		$this->assertSame(
			'Riding: 35001; Organisation: acme-group',
			Archive::format_targets(
				[
					'riding' => [ '35001' ],
					'org'    => [ 'acme-group' ],
				]
			)
		);
	}

	public function test_ad_type_label(): void {
		$this->assertSame( 'Image', Archive::ad_type_label( 'image' ) );
		$this->assertSame( 'Image', Archive::ad_type_label( '' ) );
		$this->assertSame( 'Sponsored chart', Archive::ad_type_label( 'sponsored_chart' ) );
		$this->assertSame( 'HTML5', Archive::ad_type_label( 'html5' ) );
		$this->assertSame( 'Custom unit', Archive::ad_type_label( 'custom_unit' ) );
	}

	public function test_is_test_row(): void {
		$this->assertTrue( Archive::is_test_row( 'ZZ TEST banner', 'Acme Corp' ) );
		$this->assertTrue( Archive::is_test_row( 'Normal ad', 'ZZ Test Advertiser' ) );
		$this->assertFalse( Archive::is_test_row( 'Normal ad', 'Acme Corp' ) );
		$this->assertFalse( Archive::is_test_row( 'Pizza ZZ deal', 'Bistro' ) );
	}

	public function test_is_local_image_url(): void {
		$this->assertTrue( Archive::is_local_image_url( 'https://govdata.ca/wp-content/uploads/govads/a.png', 'https://govdata.ca' ) );
		$this->assertTrue( Archive::is_local_image_url( 'https://GOVDATA.CA/wp-content/uploads/govads/a.png', 'https://govdata.ca/' ) );
		$this->assertFalse( Archive::is_local_image_url( 'https://evil.example/a.png', 'https://govdata.ca' ) );
		$this->assertFalse( Archive::is_local_image_url( 'javascript:alert(1)', 'https://govdata.ca' ) );
		$this->assertFalse( Archive::is_local_image_url( '', 'https://govdata.ca' ) );
	}

	public function test_csv_safe(): void {
		$this->assertSame( "'=SUM(A1:A2)", Archive::csv_safe( '=SUM(A1:A2)' ) );
		$this->assertSame( "'+cmd", Archive::csv_safe( '+cmd' ) );
		$this->assertSame( "'-cmd", Archive::csv_safe( '-cmd' ) );
		$this->assertSame( "'@mention", Archive::csv_safe( '@mention' ) );
		$this->assertSame( '-42.5', Archive::csv_safe( '-42.5' ) );
		$this->assertSame( 'Ontario', Archive::csv_safe( 'Ontario' ) );
		$this->assertSame( '', Archive::csv_safe( '' ) );
	}
}
