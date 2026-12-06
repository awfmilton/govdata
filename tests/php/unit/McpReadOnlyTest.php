<?php
/**
 * The MCP server is read-only (owner, 2026-12-06): no tool, resource or server path may change anything about the
 * calling user or any other user (meta, tokens, tier, trial, terms, saved queries, charts, alerts), create users or
 * issue keys. The only state an MCP call changes is its own rate and usage counters, kept in core
 * (Throttle, Access_Tiers::mcp_use), not in this plugin.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class McpReadOnlyTest extends TestCase {

	/** Functions and methods that write to users, posts, options or the database. */
	private const WRITES = [
		'update_user_meta', 'add_user_meta', 'delete_user_meta', 'update_user_option', 'delete_user_option',
		'wp_update_user', 'wp_insert_user', 'wp_create_user', 'wp_delete_user', 'register_new_user', 'wpmu_create_user',
		'set_role', 'add_role', 'remove_role', 'add_cap', 'remove_cap', 'wp_set_password', 'wp_set_auth_cookie',
		'index_token', 'start_trial', 'Terms::accept', 'maybe_rotate_token',
		'wp_insert_post', 'wp_update_post', 'wp_delete_post', 'wp_trash_post', 'update_post_meta', 'add_post_meta',
		'delete_post_meta', 'wp_set_object_terms', 'update_option', 'add_option', 'delete_option',
		'set_transient', 'delete_transient', 'queries_save', 'queries_delete', 'customizer_save',
		'->insert(', '->update(', '->delete(', '->replace(', '->query(', '->exec(',
	];

	private function sources(): array {
		$dir = dirname( __DIR__, 3 ) . '/publictech-mcp';
		$out = [];
		foreach ( array_merge( glob( $dir . '/src/*.php' ) ?: [], [ $dir . '/publictech-mcp.php' ] ) as $f ) {
			$out[ basename( $f ) ] = (string) file_get_contents( $f );
		}
		return $out;
	}

	public function test_no_mcp_code_writes(): void {
		foreach ( $this->sources() as $file => $src ) {
			$code = (string) preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $src );      // comments may mention them
			foreach ( self::WRITES as $w ) {
				// A call: the name, then "(" (so Terms::accepted_version() is not Terms::accept()).
				$re = '/' . ( ctype_alpha( $w[0] ) ? '(?<![\\w$>])' : '' ) . preg_quote( rtrim( $w, '(' ), '/' ) . '\\s*\\(/';
				$this->assertDoesNotMatchRegularExpression( $re, $code, "{$file} must not call {$w}: MCP is read-only." );
			}
		}
	}

	public function test_no_tool_accepts_terms_or_touches_accounts(): void {
		require_once dirname( __DIR__, 3 ) . '/publictech-mcp/src/class-tools.php';
		$tools = array_keys( \PublicTech\MCP\Tools::TOOL_GROUPS );
		$this->assertNotContains( 'accept_terms', $tools );
		foreach ( $tools as $t ) {
			$this->assertDoesNotMatchRegularExpression( '/(^|[._])(accept|set|save|create|update|delete|rotate|revoke|register|signup|login|start|cancel|write)/i', $t, "Tool {$t} looks like a write." );
		}
		foreach ( \PublicTech\MCP\Tools::TOOL_GROUPS as $t => $g ) {
			$this->assertContains( $g, \PublicTech\MCP\Tools::GROUPS, "Tool {$t} has an unknown group." );
		}
	}

	public function test_free_groups_have_no_live_data(): void {
		require_once dirname( __DIR__, 3 ) . '/publictech-mcp/src/class-tools.php';
		foreach ( [ 'mp.search', 'mp.spending', 'transactions.stream', 'grants.search', 'schemas.health' ] as $t ) {
			$this->assertSame( 'data', \PublicTech\MCP\Tools::group( $t ), "{$t} is a live data tool." );
		}
		$this->assertSame( 'data', \PublicTech\MCP\Tools::group( 'no.such.tool' ), 'Unknown tools default to the most restricted group.' );
		foreach ( \PublicTech\MCP\Tools::OPEN_TOOLS as $t ) {
			$this->assertSame( 'info', \PublicTech\MCP\Tools::group( $t ) );
		}
	}
}
