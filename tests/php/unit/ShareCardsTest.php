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

	public function test_hansard_paths(): void {
		foreach ( [
			'/en/house/2025-06-20' => '/en/house/2025-06-20',
			'/fr/house/2025-06-20/' => '/fr/house/2025-06-20',
			'/en/house/2025-06-20?x=1#s4851361' => '/en/house/2025-06-20',
			'/en/committee/fina/45-1-12' => '/en/committee/fina/45-1-12',
			'/fr/committee/ethi-special/44-1-3' => '/fr/committee/ethi-special/44-1-3',
			'/en/committee/some-committee/x-1234567' => '/en/committee/some-committee/x-1234567',
		] as $in => $out ) {
			$this->assertSame( $out, Share_Cards::clean_hansard_path( $in ), $in );
		}
		foreach ( [
			'', '/', 'en/house/2025-06-20', '//evil.example/en/house/2025-06-20', 'https://hansard.govdata.ca/en/house/2025-06-20',
			'https://evil.example/en/house/2025-06-20', 'javascript:alert(1)', '/en/house/../../etc/passwd', '/en/house/2025-06-20/..',
			'/en/house/2025-06-20.html', '/en/house/2025-06-20.html.gz', '/en/house/2025-6-20', '/en/house/2025-06-20/extra',
			'/de/house/2025-06-20', '/en/', '/en/search', '/en/?speaker=9899', '/search.php', '/lib.php', '/en/house/2025-06-20%0d%0a',
			"/en/house/2025-06-20\n", "/en/house/2025-06-20\n/x", '/en/committee/FINA/45-1-12', '/en/committee/fina/45-1', '/en/committee/fina/../45-1-12',
			'/en/committee//45-1-12', '/en/committee/fina/45-1-12/x', '/en/committee/-fina/45-1-12', '\\evil.example\\en\\house\\2025-06-20',
			'/wp-admin/', '/s/AbCdEf23/', '/' . str_repeat( 'a', 300 ),
		] as $bad ) {
			$this->assertNull( Share_Cards::clean_hansard_path( $bad ), var_export( $bad, true ) );
		}
	}

	public function test_requests_by_host(): void {
		$this->assertSame(
			[ 'host' => 'hansard.govdata.ca', 'path' => '/en/house/2025-06-20', 'key' => 's4851361', 'kind' => 'speech' ],
			Share_Cards::clean_request( 'hansard.govdata.ca', '/en/house/2025-06-20', 's4851361', 'speech' )
		);
		$this->assertSame(
			[ 'host' => '', 'path' => '/country/haiti/', 'key' => 'chart-x', 'kind' => 'chart' ],
			Share_Cards::clean_request( '', '/country/haiti/', 'chart-x', 'chart' )
		);
		foreach ( [
			[ 'evil.example', '/en/house/2025-06-20', 's1', 'speech' ],
			[ 'hansard.govdata.ca.evil.example', '/en/house/2025-06-20', 's1', 'speech' ],
			[ 'HANSARD.govdata.ca', '/en/house/2025-06-20', 's1', 'speech' ],
			[ 'hansard.govdata.ca ', '/en/house/2025-06-20', 's1', 'speech' ],
			[ 'www.govdata.ca', '/country/haiti/', 'chart-x', 'chart' ],
			[ 'hansard.govdata.ca', '/country/haiti/', 's1', 'speech' ],
			[ 'hansard.govdata.ca', '/en/house/2025-06-20', 's1', 'chart' ],
			[ 'hansard.govdata.ca', '/en/house/2025-06-20', 'chart-x', 'speech' ],
			[ 'hansard.govdata.ca', '/en/house/2025-06-20', 's1x', 'speech' ],
			[ 'hansard.govdata.ca', '/en/house/2025-06-20', "s1\n", 'speech' ],
			[ 'hansard.govdata.ca', '/en/house/2025-06-20', 's12345678901', 'speech' ],
			[ '', '/country/haiti/', 'chart-x', 'speech' ],
			[ '', '/en/house/2025-06-20', 's1', 'speech' ],
		] as $a ) {
			$this->assertNull( Share_Cards::clean_request( ...$a ), implode( ' | ', $a ) );
		}
	}

	public function test_hansard_links_point_at_hansard(): void {
		$this->assertSame( 'https://hansard.govdata.ca/en/house/2025-06-20#s4851361', Share_Cards::target_url( '/en/house/2025-06-20', 's4851361', 'hansard.govdata.ca' ) );
		$this->assertSame( 'https://hansard.govdata.ca/en/house/2025-06-20?pt_share=s4851361', Share_Cards::capture_url( [ 'host' => 'hansard.govdata.ca', 'path' => '/en/house/2025-06-20', 'skey' => 's4851361' ] ) );
	}
}
