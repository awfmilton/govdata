<?php
/**
 * Smoke tests on the tier catalog shape. We mostly want to catch a tier
 * definition that breaks the throttle math (missing rpm/rpd) or accidentally
 * grants MCP access to free.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AccessTiersTest extends TestCase {

	private function load_tiers(): array {
		// Replay just the array literal from class-access-tiers.php so we can
		// validate it without needing the full WP/Singleton bootstrap.
		require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-access-tiers.php';
		$tiers = new \ReflectionMethod( '\PublicTech\Core\Access_Tiers', 'tiers' );
		$tiers->setAccessible( true );
		return $tiers->invoke( \PublicTech\Core\Access_Tiers::instance() );
	}

	public function test_every_tier_declares_required_keys(): void {
		foreach ( $this->load_tiers() as $slug => $def ) {
			foreach ( [ 'label', 'rpm', 'rpd', 'max_rows', 'schemas', 'mcp', 'concurrent' ] as $k ) {
				$this->assertArrayHasKey( $k, $def, "Tier '{$slug}' is missing '{$k}'." );
			}
			$this->assertIsInt( $def['rpm'],         "Tier '{$slug}' rpm must be int." );
			$this->assertIsInt( $def['rpd'],         "Tier '{$slug}' rpd must be int." );
			$this->assertIsInt( $def['max_rows'],    "Tier '{$slug}' max_rows must be int." );
			$this->assertGreaterThanOrEqual( 0, $def['rpm'] );
			$this->assertGreaterThanOrEqual( $def['rpm'], $def['rpd'], "Tier '{$slug}' rpd cannot be below rpm." );
			$this->assertGreaterThan( 0, $def['max_rows'] );
		}
	}

	/** Owner rule: Hansard text is free for personal use, always, and every tier says so. */
	public function test_every_tier_says_hansard_is_free(): void {
		foreach ( $this->load_tiers() as $slug => $def ) {
			$this->assertSame( 'free', $def['hansard'] ?? null, "Tier '{$slug}' must mark Hansard as free." );
			$this->assertContains( \PublicTech\Core\Access_Tiers::hansard_note(), $def['notes'] ?? [], "Tier '{$slug}' must carry the Hansard note." );
		}
		$this->assertStringContainsString( 'always free', \PublicTech\Core\Access_Tiers::hansard_note() );
	}

	public function test_anonymous_and_free_cannot_use_mcp(): void {
		$tiers = $this->load_tiers();
		$this->assertFalse( $tiers['anonymous']['mcp'] ?? true, 'Anonymous must not have MCP.' );
		$this->assertFalse( $tiers['free']['mcp']      ?? true, 'Free must not have MCP.' );
	}

	/** MCP (owner, 2026-12-06): free gets docs and pre-computed pages; Analyst and Newsroom live data on a monthly budget. */
	public function test_mcp_groups_and_limits(): void {
		$tiers = $this->load_tiers();
		$this->assertSame( [ 'info' ], $tiers['anonymous']['mcp_groups'] );
		$this->assertSame( 0, $tiers['anonymous']['mcp_daily'] );
		$this->assertContains( 'pages', $tiers['free']['mcp_groups'] );
		$this->assertNotContains( 'data', $tiers['free']['mcp_groups'], 'free must not get live data tools.' );
		$this->assertSame( 200, $tiers['free']['mcp_daily'] );
		foreach ( [ 'analyst' => [ 1_000, 100 ], 'newsroom' => [ 5_000, 500 ] ] as $slug => [ $day, $data ] ) {
			$this->assertContains( 'data', $tiers[ $slug ]['mcp_groups'], "{$slug} gets the live data tools." );
			$this->assertSame( $day, $tiers[ $slug ]['mcp_daily'] );
			$this->assertSame( $data, $tiers[ $slug ]['mcp_data_monthly'] );
			$this->assertNull( $tiers[ $slug ]['mcp_monthly'] );
			$this->assertFalse( $tiers[ $slug ]['mcp'], "{$slug} has no data API by key." );
		}
		$this->assertSame( 30_000, $tiers['institutional']['mcp_daily'] );
		$this->assertSame( 100_000, $tiers['institutional']['mcp_monthly'] );
		$this->assertNull( $tiers['institutional']['mcp_data_monthly'] );
		$this->assertTrue( $tiers['institutional']['mcp'] );
		foreach ( $tiers as $slug => $def ) {
			$this->assertIsInt( $def['mcp_daily'], "{$slug} needs a daily MCP limit." );
			$this->assertArrayHasKey( 'mcp_monthly', $def, $slug );
			$this->assertArrayHasKey( 'mcp_data_monthly', $def, $slug );
		}
	}

	/** Only staff may change a tier from the profile screen (the self-upgrade hole, fixed 2026-12-06). */
	public function test_tier_is_only_saved_by_staff(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 3 ) . '/publictech-core/inc/class-access-tiers.php' );
		$this->assertMatchesRegularExpression( "/isset\\( \\\$_POST\\['pt_tier'\\] \\) && current_user_can\\( 'edit_users' \\)/", $src );
	}

	public function test_paid_tiers_strictly_dominate_free(): void {
		$tiers = $this->load_tiers();
		$free  = $tiers['free'];
		foreach ( [ 'analyst', 'newsroom', 'institutional' ] as $paid ) {
			$this->assertGreaterThan( $free['rpm'],      $tiers[ $paid ]['rpm'],      "{$paid} rpm > free." );
			$this->assertGreaterThan( $free['rpd'],      $tiers[ $paid ]['rpd'],      "{$paid} rpd > free." );
			$this->assertGreaterThan( $free['max_rows'], $tiers[ $paid ]['max_rows'], "{$paid} max_rows > free." );
		}
	}
}
