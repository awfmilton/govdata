<?php
/**
 * Unit tests for the pure static helpers in \PublicTech\Core\Ridings.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Ridings;

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-ridings.php';

final class RidingsTest extends TestCase {

	public function test_order_for_date_boundaries(): void {
		$this->assertSame( 2003, Ridings::order_for_date( '2015-10-18' ) );
		$this->assertSame( 2013, Ridings::order_for_date( '2015-10-19' ) );
		$this->assertSame( 2013, Ridings::order_for_date( '2025-04-27' ) );
		$this->assertSame( 2023, Ridings::order_for_date( '2025-04-28' ) );
		$this->assertSame( 2023, Ridings::order_for_date( '2030-01-01' ) );
		$this->assertSame( 1987, Ridings::order_for_date( '1997-06-01' ) );
		$this->assertSame( 1996, Ridings::order_for_date( '1997-06-02' ) );
		$this->assertSame( 2003, Ridings::order_for_date( '2004-06-28' ) );
		$this->assertSame( 1987, Ridings::order_for_date( '1980-01-01' ) );
		$this->assertSame( 0, Ridings::order_for_date( '' ) );
		$this->assertSame( 0, Ridings::order_for_date( 'not a date' ) );
		$this->assertSame( 0, Ridings::order_for_date( '2025-02-30' ) );
	}

	public function test_official_name(): void {
		$this->assertSame(
			'Bonavista—Gander—Grand Falls—Windsor',
			Ridings::official_name( 'Bonavista--Gander--Grand Falls--Windsor' )
		);
		$this->assertSame(
			'Brantford—Brant',
			Ridings::official_name( 'Brantford -- Brant' )
		);
		$this->assertSame(
			'Thunder Bay—Rainy River',
			Ridings::official_name( '  Thunder   Bay--Rainy   River  ' )
		);
	}

	public function test_normalize_person_name(): void {
		$this->assertSame(
			Ridings::normalize_person_name( "Ya'ara Saks" ),
			Ridings::normalize_person_name( "Ya\u{2019}ara Saks" )
		);
		$this->assertSame(
			Ridings::normalize_person_name( 'Jim Belanger' ),
			Ridings::normalize_person_name( 'Jim Bélanger' )
		);
		$this->assertSame(
			Ridings::normalize_person_name( 'Jean Yves Duclos' ),
			Ridings::normalize_person_name( 'Jean-Yves Duclos' )
		);
		$this->assertSame( 'a b smith', Ridings::normalize_person_name( 'A.B.  Smith' ) );
	}

	public function test_match_politician(): void {
		$candidates = [
			[ 'id' => 101, 'name' => 'Jim Bélanger' ],
			[ 'id' => 202, 'name' => 'John Smith' ],
			[ 'id' => 203, 'name' => 'John Smith' ],
			[ 'id' => 304, 'name' => "Ya\u{2019}ara Saks" ],
			[ 'id' => 304, 'name' => "Ya'ara Saks" ],
		];

		$this->assertSame( 101, Ridings::match_politician( 'Jim Belanger', $candidates ) );
		$this->assertSame( 0, Ridings::match_politician( 'Nobody Here', $candidates ) );
		$this->assertSame( 0, Ridings::match_politician( 'John Smith', $candidates ) );
		$this->assertSame( 304, Ridings::match_politician( "Ya'ara Saks", $candidates ) );
		$this->assertSame( 0, Ridings::match_politician( '   ', $candidates ) );
	}

	public function test_is_valid_code(): void {
		$this->assertTrue( Ridings::is_valid_code( '35055' ) );
		$this->assertTrue( Ridings::is_valid_code( '10001' ) );
		$this->assertFalse( Ridings::is_valid_code( '' ) );
		$this->assertFalse( Ridings::is_valid_code( '3505' ) );
		$this->assertFalse( Ridings::is_valid_code( '350550' ) );
		$this->assertFalse( Ridings::is_valid_code( '3505a' ) );
		$this->assertFalse( Ridings::is_valid_code( ' 35055' ) );
	}

	public function test_directory_statuses(): void {
		$this->assertSame( [ 'pt_former' ], Ridings::directory_statuses( 'former' ) );
		$this->assertSame( [ 'pt_former' ], Ridings::directory_statuses( 'former', 'Smith' ) );
		$this->assertSame( [ 'publish', 'pt_former' ], Ridings::directory_statuses( 'all' ) );
		$this->assertSame( [ 'publish' ], Ridings::directory_statuses( '' ) );
		$this->assertSame( [ 'publish' ], Ridings::directory_statuses( 'sitting', '   ' ) );
		$this->assertSame( [ 'publish', 'pt_former' ], Ridings::directory_statuses( '', 'Smith' ) );
	}

	public function test_boundary_label(): void {
		foreach ( [ 1987, 1996, 2003, 2013, 2023 ] as $order ) {
			$label = Ridings::boundary_label( $order );
			$this->assertNotSame( '', $label );
			$this->assertStringContainsString( (string) $order, $label );
			$this->assertStringNotContainsString( "\u{2014}", $label );
			$this->assertStringNotContainsString( "\u{2013}", $label );
		}
		$this->assertSame( '', Ridings::boundary_label( 1999 ) );
		$this->assertSame( '', Ridings::boundary_label( 0 ) );
	}

	public function test_order_short(): void {
		$this->assertSame( '2023 order', Ridings::order_short( 2023 ) );
		$this->assertSame( '2013 order', Ridings::order_short( 2013 ) );
		$this->assertSame( '', Ridings::order_short( 0 ) );
	}
}
