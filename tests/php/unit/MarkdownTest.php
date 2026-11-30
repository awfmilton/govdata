<?php
/**
 * The docs Markdown renderer: structure, and that nothing in a document can inject HTML or script.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Markdown;

final class MarkdownTest extends TestCase {

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-markdown.php';
	}

	public function test_front_matter_is_split_from_body(): void {
		[ $meta, $body ] = Markdown::front_matter( "---\ntitle: \"Hello: world\"\nslug: hello\n---\n\n# Hi\n" );
		$this->assertSame( 'Hello: world', $meta['title'] );
		$this->assertSame( 'hello', $meta['slug'] );
		$this->assertSame( "\n# Hi\n", $body );
	}

	public function test_no_front_matter_returns_whole_text(): void {
		[ $meta, $body ] = Markdown::front_matter( "# Hi\n" );
		$this->assertSame( [], $meta );
		$this->assertSame( "# Hi\n", $body );
	}

	public function test_raw_html_is_escaped(): void {
		$html = Markdown::render( "<script>alert(1)</script>\n\n<img src=x onerror=alert(1)>\n\n| a | b |\n|---|---|\n| <b>x</b> | y |" );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_unsafe_link_targets_become_text(): void {
		foreach ( [ 'javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.example/x', 'vbscript:x' ] as $url ) {
			$html = Markdown::render( "[click]({$url})" );
			$this->assertStringNotContainsString( '<a ', $html, $url );
			$this->assertStringContainsString( 'click', $html );
		}
	}

	public function test_link_cannot_break_out_of_attribute(): void {
		$html = Markdown::render( '[x](https://a.example/"onmouseover="alert(1))' );
		$this->assertStringNotContainsString( '"onmouseover', $html );
	}

	public function test_safe_links_render(): void {
		$html = Markdown::render( '[Docs](/docs/) and [site](https://govdata.ca/?a=1&b=2) and [mail](mailto:x@example.com)' );
		$this->assertStringContainsString( '<a href="/docs/">Docs</a>', $html );
		$this->assertStringContainsString( 'href="https://govdata.ca/?a=1&amp;b=2" rel="noopener"', $html );
		$this->assertStringContainsString( 'href="mailto:x@example.com"', $html );
	}

	public function test_blocks(): void {
		$html = Markdown::render( "# Title\n\nSome **bold** and *em* and `<code>`.\n\n- one\n- two\n  - nested\n\n1. first\n2. second\n\n> quote\n\n```php\n<?php echo 1;\n```\n\n---\n" );
		$this->assertStringContainsString( '<h1 id="title">Title</h1>', $html );
		$this->assertStringContainsString( '<strong>bold</strong>', $html );
		$this->assertStringContainsString( '<em>em</em>', $html );
		$this->assertStringContainsString( '<code>&lt;code&gt;</code>', $html );
		$this->assertMatchesRegularExpression( '#<ul>\s*<li>one</li>\s*<li>two<ul>\s*<li>nested</li>\s*</ul>\s*</li>\s*</ul>#', $html );
		$this->assertMatchesRegularExpression( '#<ol>\s*<li>first</li>\s*<li>second</li>\s*</ol>#', $html );
		$this->assertStringContainsString( '<blockquote>', $html );
		$this->assertStringContainsString( '<pre class="pt-doc-code"><code class="language-php">&lt;?php echo 1;</code></pre>', $html );
		$this->assertStringContainsString( '<hr>', $html );
	}

	public function test_tables_are_wrapped_for_scrolling(): void {
		$html = Markdown::render( "| Tier | Price |\n|---|--:|\n| Analyst | $19 |\n" );
		$this->assertStringContainsString( '<div class="pt-doc-table"', $html );
		$this->assertStringContainsString( '<th>Tier</th>', $html );
		$this->assertStringContainsString( '<td style="text-align:right">$19</td>', $html );
	}

	public function test_heading_ids_are_unique(): void {
		$html = Markdown::render( "## Limits\n\n## Limits\n" );
		$this->assertStringContainsString( 'id="limits"', $html );
		$this->assertStringContainsString( 'id="limits-2"', $html );
	}

	public function test_underscores_inside_words_stay(): void {
		$this->assertStringContainsString( 'snake_case_name', Markdown::render( 'a snake_case_name here' ) );
	}
}
