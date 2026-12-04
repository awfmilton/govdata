<?php
/**
 * /agents/ and /agents.md come from one source: every Markdown heading and link is on the page, and the files are clean.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Agents;
use PublicTech\Core\Markdown;

final class AgentsTest extends TestCase {

	private const BASE = 'https://www.govdata.ca/';

	public static function setUpBeforeClass(): void {
		$root = dirname( __DIR__, 3 );
		require_once $root . '/publictech-core/inc/class-markdown.php';
		require_once $root . '/publictech-core/inc/class-agents.php';
	}

	private function md(): string {
		return Agents::markdown( self::BASE, '2026-11-30' );
	}

	public function test_every_heading_in_the_markdown_is_on_the_page(): void {
		$html = Agents::html( self::BASE, '2026-11-30' );
		$this->assertSame( Markdown::render( $this->md() ), $html );
		preg_match_all( '/^#{1,4} (.+)$/m', $this->md(), $m );
		$this->assertGreaterThan( 8, count( $m[1] ) );
		foreach ( $m[1] as $heading ) {
			$this->assertStringContainsString( esc_html( $heading ), $html, "Heading missing from the page: $heading" );
		}
	}

	public function test_required_topics_are_covered(): void {
		$md = $this->md();
		foreach ( [ 'MCP', 'REST', 'AI search', 'Plain-English search', 'No bulk export', 'Rate limits', 'Data sources and licences', 'Attribution', 'Terms for automated access', 'Robots policy', 'alex@tbay.tk', 'publictech-mcp/v1/rpc' ] as $needle ) {
			$this->assertStringContainsString( $needle, $md );
		}
	}

	public function test_placeholders_are_filled_and_house_style_holds(): void {
		$md = $this->md();
		$this->assertStringNotContainsString( '{{', $md );
		$this->assertStringContainsString( 'https://www.govdata.ca/agents/', $md );
		$this->assertStringContainsString( '2026-11-30', $md );
		$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', file_get_contents( Agents::source_path() ), 'no em or en dashes' );
		$this->assertDoesNotMatchRegularExpression( '/\b\d{1,3}(\.\d{1,3}){3}\b/', $md, 'no IP addresses' );
	}

	public function test_pointer_names_agents_md_and_mcp(): void {
		foreach ( [ '', 'Claude', 'Gemini' ] as $for ) {
			$p = Agents::pointer( self::BASE, $for );
			$this->assertStringContainsString( 'Read https://www.govdata.ca/agents.md', $p );
			$this->assertStringContainsString( 'https://www.govdata.ca/wp-json/publictech-mcp/v1/rpc', $p );
			$this->assertLessThan( 900, strlen( $p ) );
		}
	}
}
