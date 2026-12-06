<?php
/**
 * Terms acceptance gate for API tokens and MCP, and the attribution object data responses carry.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Terms;
use PublicTech\MCP\Server;
use PublicTech\MCP\Tools;

final class TermsGateTest extends TestCase {

	public static function setUpBeforeClass(): void {
		$root = dirname( __DIR__, 3 );
		require_once $root . '/publictech-core/inc/class-access-tiers.php';
		require_once $root . '/publictech-core/inc/class-markdown.php';
		require_once $root . '/publictech-core/inc/class-site-docs.php';
		require_once $root . '/publictech-core/inc/class-terms.php';
		require_once $root . '/publictech-mcp/src/class-tools.php';
		require_once $root . '/publictech-mcp/src/class-server.php';
	}

	protected function setUp(): void {
		$GLOBALS['pt_test_user_meta'] = [];
	}

	public function test_version_is_a_date_string(): void {
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}/', Terms::VERSION );
	}

	public function test_refusal_until_current_version_accepted(): void {
		foreach ( [ null, '', '2000-01-01', Terms::VERSION . ' ', strtoupper( Terms::VERSION ) . 'x' ] as $v ) {
			$r = Terms::refusal( $v );
			$this->assertNotNull( $r, var_export( $v, true ) );
			$this->assertSame( 'pt_terms_required', $r['code'] );
			$this->assertSame( 403, $r['data']['status'] );
			$this->assertSame( Terms::VERSION, $r['data']['terms_version'] );
			$this->assertStringContainsString( 'get_terms', $r['message'] );
			// Terms are accepted by a person on the website; MCP cannot accept them (owner, 2026-12-06).
			$this->assertStringContainsString( 'on the website', $r['message'] );
			$this->assertStringNotContainsString( 'accept_terms', $r['message'] );
		}
		$this->assertNull( Terms::refusal( Terms::VERSION ) );
	}

	public function test_accept_records_version_and_timestamp(): void {
		$this->assertFalse( Terms::has_accepted( 7 ) );
		$res = Terms::accept( 7, Terms::VERSION, 'mcp', true );
		$this->assertIsArray( $res );
		$this->assertTrue( $res['accepted'] );
		$this->assertSame( Terms::VERSION, get_user_meta( 7, Terms::META_VERSION, true ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T/', (string) get_user_meta( 7, Terms::META_ACCEPTED, true ) );
		$this->assertSame( 'mcp', get_user_meta( 7, Terms::META_CHANNEL, true ) );
		$this->assertTrue( Terms::has_accepted( 7 ) );
		$this->assertFalse( Terms::has_accepted( 8 ), 'acceptance is per user' );
	}

	public function test_accept_rejects_wrong_version_and_anonymous(): void {
		$wrong = Terms::accept( 7, '1999-01-01', 'rest', true );
		$this->assertInstanceOf( \WP_Error::class, $wrong );
		$this->assertSame( 409, $wrong->get_error_data()['status'] );
		$this->assertFalse( Terms::has_accepted( 7 ) );
		$anon = Terms::accept( 0, Terms::VERSION );
		$this->assertInstanceOf( \WP_Error::class, $anon );
		$this->assertSame( 401, $anon->get_error_data()['status'] );
	}

	/** Owner rule: an AI agent must pause and get its user's acceptance; acceptance without it is refused. */
	public function test_accept_requires_the_users_confirmation(): void {
		$res = Terms::accept( 7, Terms::VERSION, 'mcp' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'pt_terms_user_confirmation', $res->get_error_code() );
		$this->assertSame( 428, $res->get_error_data()['status'] );
		$this->assertFalse( Terms::has_accepted( 7 ) );
		$this->assertStringContainsString( 'confirmed_by_user', Terms::required_message() );
	}

	public function test_old_acceptance_is_not_enough_after_a_version_bump(): void {
		update_user_meta( 9, Terms::META_VERSION, '2020-01-01' );
		$this->assertFalse( Terms::has_accepted( 9 ) );
		$this->assertNotNull( Terms::refusal( Terms::accepted_version( 9 ) ) );
	}

	public function test_open_routes(): void {
		foreach ( [ '/publictech/v1/docs', '/publictech/v1/docs/terms-of-use', '/publictech/v1/terms', '/publictech/v1/terms/accept', '/publictech/v1/status', '/wp/v2/posts', '/govads/v1/serve' ] as $r ) {
			$this->assertTrue( Terms::is_open_route( $r ), $r );
		}
		foreach ( [ '/publictech/v1/stream/pt-grantconts-01/master_table', '/publictech/v1/export/abc', '/publictech/v1/ask', '/publictech/v1/mp/12/spend', '/publictech/v1/docsx', '/publictech/v1/nlp/query', '/publictech/v1' ] as $r ) {
			$this->assertFalse( Terms::is_open_route( $r ), $r );
		}
	}

	public function test_mcp_open_methods_and_tools(): void {
		foreach ( [ [ 'initialize', '' ], [ 'ping', '' ], [ 'tools/list', '' ], [ 'tools/call', 'list_docs' ], [ 'tools/call', 'get_doc' ], [ 'tools/call', 'get_terms' ] ] as [ $m, $t ] ) {
			$this->assertTrue( Server::is_open( $m, $t ), "{$m} {$t}" );
		}
		foreach ( [ [ 'tools/call', 'accept_terms' ], [ 'tools/call', 'grants.search' ], [ 'tools/call', 'transactions.stream' ], [ 'resources/read', '' ], [ 'tools/call', '' ] ] as [ $m, $t ] ) {
			$this->assertFalse( Server::is_open( $m, $t ), "{$m} {$t}" );
		}
	}

	public function test_every_data_tool_is_gated(): void {
		foreach ( Tools::instance()->definitions() as $def ) {
			$this->assertTrue( Tools::is_data_tool( $def['name'] ), $def['name'] . ' must require accepted terms' );
		}
		foreach ( Tools::instance()->page_definitions() as $def ) {
			if ( 'key' !== Tools::group( $def['name'] ) ) {
				$this->assertTrue( Tools::is_data_tool( $def['name'] ), $def['name'] . ' must require accepted terms' );
			}
		}
		foreach ( [ 'list_docs', 'get_doc', 'get_terms', 'get_policy', 'get_agents_guide', 'account.limits' ] as $t ) {
			$this->assertFalse( Tools::is_data_tool( $t ), $t );
		}
		$this->assertTrue( Tools::is_data_tool( 'some.future_tool' ), 'unknown tools default to gated' );
		$names = array_column( Tools::instance()->doc_definitions(), 'name' );
		$this->assertSame( [ 'list_docs', 'get_doc', 'get_terms', 'get_policy', 'get_agents_guide' ], $names );
	}

	public function test_initialize_notice(): void {
		$n = Server::notice();
		$this->assertStringContainsString( 'Read get_terms first', $n );
		$this->assertStringContainsString( Terms::VERSION, $n );
		$this->assertStringContainsString( 'bulk export', $n );
		$this->assertStringContainsString( 'EVERY function', $n );
		$this->assertStringContainsString( 'Institutional', $n );
	}

	public function test_attribution_object(): void {
		$a = Terms::attribution( 'Federal grants and contributions', 'https://govdata.ca/', [], '2026-11-30' );
		$this->assertTrue( $a['required'] );
		$this->assertSame( 'Source: govdata.ca — Federal grants and contributions, retrieved 2026-11-30', $a['text'] );
		$this->assertSame( 'https://govdata.ca/', $a['url'] );
		$this->assertNotEmpty( $a['original_sources'] );
		$this->assertSame( 'Data: govdata.ca — Federal grants and contributions, retrieved 2026-11-30, https://govdata.ca/ (see https://govdata.test/attribution/)', $a['code_comment'] );
		$this->assertStringContainsString( '<dataset>, retrieved <YYYY-MM-DD>', $a['code_comment_template'] );
		$this->assertStringContainsString( 'EVERY function', $a['instructions'] );

		$g = Tools::attribution_for( 'grants.search', [] );
		$this->assertStringStartsWith( 'Source: govdata.ca — Federal grants and contributions, retrieved ', $g['text'] );
		$this->assertContains( 'House of Commons of Canada', Tools::attribution_for( 'mp.spending', [] )['original_sources'] );
	}
}
