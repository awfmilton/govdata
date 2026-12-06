<?php
/**
 * Unit tests for \PublicTech\Core\Ridings::resolve_2013().
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Ridings;

require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-ridings.php';

final class RidingNames2013Test extends TestCase {

	/** @var array<string,string> Small inline 2013-order fixture. */
	private const LIST_2013 = [
		'10006' => "St. John's East",
		'12006' => "Halifax West\u{2014}Peggy\u{2019}s Cove",
		'24051' => "Montmagny\u{2014}L'Islet\u{2014}Kamouraska\u{2014}Rivi\u{00E8}re-du-Loup",
		'35105' => "Thunder Bay\u{2014}Rainy River",
		'35118' => 'York Centre',
		'35120' => "York South\u{2014}Weston",
	];

	public function test_case_a_list_match_by_edid_and_name(): void {
		$res = Ridings::resolve_2013( '35118', 'York Centre', '', false, self::LIST_2013 );
		$this->assertSame(
			[
				'code' => '35118',
				'name' => 'York Centre',
				'how'  => 'list',
			],
			$res
		);
	}

	public function test_case_b_unique_name_match_when_edid_differs_or_empty(): void {
		$res = Ridings::resolve_2013( '35120', 'York Centre', '', false, self::LIST_2013 );
		$this->assertSame(
			[
				'code' => '35118',
				'name' => 'York Centre',
				'how'  => 'name',
			],
			$res
		);

		$res_empty = Ridings::resolve_2013( '', 'Thunder Bay--Rainy River', '', false, self::LIST_2013 );
		$this->assertSame(
			[
				'code' => '35105',
				'name' => "Thunder Bay\u{2014}Rainy River",
				'how'  => 'name',
			],
			$res_empty
		);
	}

	public function test_case_c_levitt_district_match_when_newest(): void {
		$res = Ridings::resolve_2013( '35120', 'North York', 'York Centre', true, self::LIST_2013 );
		$this->assertSame(
			[
				'code' => '35118',
				'name' => 'York Centre',
				'how'  => 'district',
			],
			$res
		);
	}

	public function test_case_c_not_applied_when_not_newest(): void {
		$res = Ridings::resolve_2013( '35120', 'North York', 'York Centre', false, self::LIST_2013 );
		$this->assertSame(
			[
				'code' => '',
				'name' => 'North York',
				'how'  => 'op',
			],
			$res
		);
	}

	public function test_case_d_op_fallback_converts_double_hyphens(): void {
		$res = Ridings::resolve_2013( '99999', 'Old Town--New Harbour', 'Unknown Riding', true, self::LIST_2013 );
		$this->assertSame(
			[
				'code' => '',
				'name' => "Old Town\u{2014}New Harbour",
				'how'  => 'op',
			],
			$res
		);
	}

	public function test_accents_apostrophes_and_double_hyphen_names(): void {
		$res_accents = Ridings::resolve_2013(
			'24051',
			"Montmagny--L\u{2019}Islet--Kamouraska--Riviere-du-Loup",
			'',
			false,
			self::LIST_2013
		);
		$this->assertSame(
			[
				'code' => '24051',
				'name' => "Montmagny\u{2014}L'Islet\u{2014}Kamouraska\u{2014}Rivi\u{00E8}re-du-Loup",
				'how'  => 'list',
			],
			$res_accents
		);

		$res_curly = Ridings::resolve_2013(
			'',
			"Halifax West--Peggy's Cove",
			'',
			false,
			self::LIST_2013
		);
		$this->assertSame(
			[
				'code' => '12006',
				'name' => "Halifax West\u{2014}Peggy\u{2019}s Cove",
				'how'  => 'name',
			],
			$res_curly
		);

		$res_apostrophe = Ridings::resolve_2013(
			'10006',
			"St. John\u{2019}s East",
			'',
			false,
			self::LIST_2013
		);
		$this->assertSame(
			[
				'code' => '10006',
				'name' => "St. John's East",
				'how'  => 'list',
			],
			$res_apostrophe
		);

		$res_district_apostrophe = Ridings::resolve_2013(
			'99999',
			'Renamed Riding',
			"Halifax West--Peggy's Cove",
			true,
			self::LIST_2013
		);
		$this->assertSame(
			[
				'code' => '12006',
				'name' => "Halifax West\u{2014}Peggy\u{2019}s Cove",
				'how'  => 'district',
			],
			$res_district_apostrophe
		);
	}

	public function test_ambiguous_list_names_fall_back_to_op(): void {
		$ambiguous = [
			'10001' => 'Centre',
			'10002' => 'Centre',
		];
		$res = Ridings::resolve_2013( '99999', 'Centre', 'Centre', true, $ambiguous );
		$this->assertSame(
			[
				'code' => '',
				'name' => 'Centre',
				'how'  => 'op',
			],
			$res
		);
	}
}
