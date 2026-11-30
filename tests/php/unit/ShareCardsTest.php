<?php
/**
 * Share links: which paths, keys and kinds are accepted, and the link formats.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Share_Cards;

final class ShareCardsTest extends TestCase {

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-share-cards.php';
	}

	public function test_paths_on_this_site_only(): void {
		$this->assertSame( '/country/haiti/', Share_Cards::clean_path( '/country/haiti/' ) );
		$this->assertSame( '/immigration/refugee-claims/', Share_Cards::clean_path( '/immigration/refugee-claims/?x=1#top' ) );
		$this->assertSame( '/study/read/SMITH/study/27/', Share_Cards::clean_path( '/study/read/SMITH/study/27/' ) );
		foreach ( [ '', 'country/haiti/', '//evil.example/x', 'https://evil.example/', '/a/../wp-config.php', '/wp-admin/', '/wp-json/publictech/v1/share',
			'/s/AbCdEf23/', '/profile/', '/checkout/?tier=analyst', '/a b/', '/<script>/', '/' . str_repeat( 'a', 300 ) ] as $bad ) {
			$this->assertNull( Share_Cards::clean_path( $bad ), $bad );
		}
	}

	public function test_keys_kinds_and_codes(): void {
		$this->assertSame( 'chart-ptctyimmchart', Share_Cards::clean_key( 'chart-ptctyimmchart' ) );
		$this->assertSame( 'table-lobbying-2', Share_Cards::clean_key( 'table-lobbying-2' ) );
		foreach ( [ '', '-x', 'Chart', 'a b', 'a/b', str_repeat( 'a', 121 ), "x\n" ] as $bad ) {
			$this->assertNull( Share_Cards::clean_key( $bad ), var_export( $bad, true ) );
		}
		$this->assertSame( 'page', Share_Cards::clean_kind( 'page' ) );
		$this->assertNull( Share_Cards::clean_kind( 'image' ) );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertTrue( Share_Cards::is_code( Share_Cards::new_code() ) );
		}
		$this->assertFalse( Share_Cards::is_code( 'abc' ) );
		$this->assertFalse( Share_Cards::is_code( 'abcd-fgh' ) );
	}

	public function test_titles_are_plain_and_short(): void {
		$this->assertSame( 'Permanent residents per year', Share_Cards::clean_title( "◇ Permanent <b>residents</b>\n per   year" ) );
		$this->assertSame( 200, mb_strlen( Share_Cards::clean_title( str_repeat( 'é', 300 ) ) ) );
	}

	public function test_link_formats(): void {
		$this->assertStringEndsWith( '/s/AbCdEf23/', Share_Cards::share_url( 'AbCdEf23' ) );
		$this->assertStringEndsWith( '/country/haiti/#share-chart-ptctyimmchart', Share_Cards::target_url( '/country/haiti/', 'chart-ptctyimmchart' ) );
	}
}
