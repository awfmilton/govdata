<?php
/**
 * Tour pass: signing, binding to the visitor and IP hash, and expiry.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Tour_Pass;

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-tour-pass.php';

final class TourPassTest extends TestCase {

	private const KEY = 'test-salt|pt-tour';
	private const VID = '0123456789abcdef0123456789abcdef';
	private const NOW = 1_800_000_000;

	private function iph( string $ip = '203.0.113.7' ): string {
		return Tour_Pass::ip_hash( $ip, self::KEY );
	}

	public function test_minted_pass_verifies_for_the_same_visitor(): void {
		$t = Tour_Pass::mint( self::VID, $this->iph(), self::NOW, self::KEY );
		$this->assertMatchesRegularExpression( '/^\d+\.[a-f0-9]{32}$/', $t );
		$this->assertTrue( Tour_Pass::verify( $t, self::VID, $this->iph(), self::NOW, self::KEY ) );
	}

	public function test_pass_lasts_thirty_minutes_and_no_longer(): void {
		$this->assertSame( 1800, Tour_Pass::TTL );
		$t = Tour_Pass::mint( self::VID, $this->iph(), self::NOW, self::KEY );
		$this->assertTrue( Tour_Pass::verify( $t, self::VID, $this->iph(), self::NOW + Tour_Pass::TTL - 1, self::KEY ) );
		$this->assertTrue( Tour_Pass::verify( $t, self::VID, $this->iph(), self::NOW + Tour_Pass::TTL, self::KEY ) );
		$this->assertFalse( Tour_Pass::verify( $t, self::VID, $this->iph(), self::NOW + Tour_Pass::TTL + 1, self::KEY ) );
		$this->assertFalse( Tour_Pass::verify( $t, self::VID, $this->iph(), self::NOW + 86400, self::KEY ) );
	}

	public function test_expiry_cannot_be_extended(): void {
		$t = Tour_Pass::mint( self::VID, $this->iph(), self::NOW, self::KEY );
		[ $exp, $mac ] = explode( '.', $t );
		$this->assertFalse( Tour_Pass::verify( ( (int) $exp + 3600 ) . '.' . $mac, self::VID, $this->iph(), self::NOW, self::KEY ) );
	}

	public function test_a_correctly_signed_but_too_long_pass_is_refused(): void {
		// Even with the key, a pass whose expiry lies beyond now + TTL was never minted here.
		$exp = self::NOW + 10 * Tour_Pass::TTL;
		$t   = $exp . '.' . Tour_Pass::mac( $exp, self::VID, $this->iph(), self::KEY );
		$this->assertFalse( Tour_Pass::verify( $t, self::VID, $this->iph(), self::NOW, self::KEY ) );
	}

	public function test_pass_is_bound_to_visitor_ip_and_key(): void {
		$t = Tour_Pass::mint( self::VID, $this->iph(), self::NOW, self::KEY );
		$this->assertFalse( Tour_Pass::verify( $t, 'ffffffffffffffffffffffffffffffff', $this->iph(), self::NOW, self::KEY ), 'other visitor id' );
		$this->assertFalse( Tour_Pass::verify( $t, self::VID, $this->iph( '198.51.100.9' ), self::NOW, self::KEY ), 'other IP' );
		$this->assertFalse( Tour_Pass::verify( $t, self::VID, $this->iph(), self::NOW, 'another-salt|pt-tour' ), 'other key' );
		$this->assertFalse( Tour_Pass::verify( $t, '', $this->iph(), self::NOW, self::KEY ), 'no visitor id' );
	}

	public function test_tampered_or_malformed_passes_are_refused(): void {
		$t   = Tour_Pass::mint( self::VID, $this->iph(), self::NOW, self::KEY );
		$bad = substr( $t, 0, -1 ) . ( '0' === substr( $t, -1 ) ? '1' : '0' );
		foreach ( [ $bad, '', 'abc', '123', '123.', '.' . str_repeat( 'a', 32 ), strtoupper( $t ), $t . 'a', $t . "\n", ' ' . $t ] as $case ) {
			$this->assertFalse( Tour_Pass::verify( $case, self::VID, $this->iph(), self::NOW, self::KEY ), var_export( $case, true ) );
		}
	}

	public function test_ip_hash_is_stable_and_does_not_reveal_the_ip(): void {
		$this->assertSame( $this->iph(), $this->iph() );
		$this->assertNotSame( $this->iph(), $this->iph( '203.0.113.8' ) );
		$this->assertStringNotContainsString( '203.0.113.7', $this->iph() );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{16}$/', $this->iph() );
	}

	public function test_pass_only_covers_the_tours_own_pages(): void {
		$route = Tour_Pass::ROUTE;
		foreach ( [ '/mp/melanie-joly/', '/mp/melanie-joly', '/country/haiti/', '/data-explorer/?x=1', '/data-explorer/#bills' ] as $ok ) {
			$this->assertTrue( Tour_Pass::covers( $ok, $route ), $ok );
		}
		foreach ( [ '/mp/pierre-poilievre/', '/country/ukraine/', '/stream/', '/', '/mp/', '/mp/melanie-joly/extra/', '/data-explorer-x/' ] as $no ) {
			$this->assertFalse( Tour_Pass::covers( $no, $route ), $no );
		}
		$this->assertTrue( Tour_Pass::covers( '/', [ '/' ] ) );
		$this->assertFalse( Tour_Pass::covers( '/anything/', [] ) );
	}

	public function test_daily_limit_is_two(): void {
		$this->assertSame( 2, Tour_Pass::MAX_PER_DAY );
	}
}
