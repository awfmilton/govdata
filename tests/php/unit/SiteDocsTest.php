<?php
/**
 * Site documentation: every shipped doc parses and renders safely, and the index, REST and llms.txt shapes hold.
 *
 * @package PublicTech\Tests
 */

declare( strict_types=1 );

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Markdown;
use PublicTech\Core\Site_Docs;
use PublicTech\Core\Terms;

final class SiteDocsTest extends TestCase {

	public static function setUpBeforeClass(): void {
		$root = dirname( __DIR__, 3 );
		require_once $root . '/publictech-core/inc/class-access-tiers.php';
		require_once $root . '/publictech-core/inc/class-markdown.php';
		require_once $root . '/publictech-core/inc/class-site-docs.php';
		require_once $root . '/publictech-core/inc/class-terms.php';
	}

	/** @return array<string,array<string,mixed>> */
	private function docs(): array {
		return Site_Docs::instance()->all();
	}

	public function test_every_markdown_file_is_a_valid_doc(): void {
		$files = glob( Site_Docs::dir() . '*.md' );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$doc = Site_Docs::parse( (string) file_get_contents( $file ) );
			$this->assertNotNull( $doc, basename( $file ) . ' lacks required front matter' );
			$this->assertSame( basename( $file, '.md' ), $doc['slug'], basename( $file ) . ': slug must match the file name' );
			$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $doc['updated'], $doc['slug'] . ': updated must be a date' );
			$this->assertArrayHasKey( $doc['section'], Site_Docs::SECTIONS );
		}
		$this->assertCount( count( $files ), $this->docs(), 'every file is loaded, slugs unique' );
	}

	public function test_required_topics_exist(): void {
		foreach ( [ 'overview', 'home-dashboard', 'data-explorer', 'ai-search', 'plain-english-search', 'hansard', 'mp-pages',
			'country-pages', 'foreign-aid', 'spending-map', 'funding-reports', 'charts', 'forum', 'profile', 'tiers-and-limits',
			'data-sources', 'api-and-mcp', 'attribution', 'acceptable-use', 'privacy-policy', 'terms-of-use', 'ai-usage-policy' ] as $slug ) {
			$this->assertArrayHasKey( $slug, $this->docs(), $slug );
		}
	}

	public function test_policies_are_published_without_draft_notices_and_aliases_resolve(): void {
		foreach ( [ 'terms-of-use', 'acceptable-use', 'attribution', 'privacy-policy', 'ai-usage-policy' ] as $slug ) {
			$doc = $this->docs()[ $slug ];
			$this->assertSame( 'published', $doc['status'], $slug );
			$this->assertStringNotContainsStringIgnoringCase( 'lawyer', $doc['markdown'], $slug );
			$this->assertStringNotContainsStringIgnoringCase( 'draft for', $doc['markdown'], $slug );
		}
		foreach ( Site_Docs::ALIASES as $slug ) {
			$this->assertArrayHasKey( $slug, $this->docs() );
		}
		foreach ( Terms::POLICY_DOCS as $slug ) {
			$this->assertArrayHasKey( $slug, $this->docs() );
		}
	}

	public function test_terms_version_matches_docs(): void {
		$this->assertSame( Terms::VERSION, $this->docs()['terms-of-use']['version'] );
		foreach ( [ 'terms-of-use', 'api-and-mcp', 'ai-usage-policy' ] as $slug ) {
			$this->assertStringContainsString( Terms::VERSION, $this->docs()[ $slug ]['markdown'], $slug . ' must name the current terms version' );
		}
	}

	public function test_every_doc_renders_without_raw_html_and_internal_links_resolve(): void {
		$slugs = array_keys( $this->docs() );
		foreach ( $this->docs() as $slug => $doc ) {
			$html = Markdown::render( $doc['markdown'] );
			$this->assertNotSame( '', trim( $html ), $slug );
			$this->assertStringNotContainsString( '<script', $html, $slug );
			$this->assertSame( 1, substr_count( $html, '<h1 ' ), $slug . ' must have exactly one H1' );
			// Tables are always inside the scroll wrapper.
			$this->assertSame( substr_count( $html, '<table>' ), substr_count( $html, '<div class="pt-doc-table"' ), $slug );
			// Tags open and close in balance.
			foreach ( [ 'ul', 'ol', 'li', 'table', 'tr', 'p', 'blockquote', 'pre', 'strong', 'em', 'a' ] as $tag ) {
				$this->assertSame( preg_match_all( '#<' . $tag . '[\s>]#', $html ), substr_count( $html, '</' . $tag . '>' ), "{$slug}: <{$tag}> balance" );
			}
			preg_match_all( '#href="/docs/([a-z0-9\-]+)/#', $html, $m );
			foreach ( $m[1] as $target ) {
				$this->assertContains( $target, $slugs, "{$slug} links to missing doc {$target}" );
			}
			// No leftover Markdown link syntax (a link that failed to parse).
			$this->assertDoesNotMatchRegularExpression( '#\]\((/|https?://)#', strip_tags( $html ), $slug );
		}
	}

	public function test_slug_validation_rejects_traversal(): void {
		foreach ( [ '../wp-config', 'a/b', '', 'UPPER', '.hidden', str_repeat( 'a', 65 ) ] as $bad ) {
			$this->assertFalse( Site_Docs::valid_slug( $bad ), $bad );
			$this->assertNull( Site_Docs::instance()->get( $bad ) );
		}
		$this->assertTrue( Site_Docs::valid_slug( 'terms-of-use' ) );
	}

	public function test_index_entry_shape(): void {
		$e = Site_Docs::index_entry( $this->docs()['hansard'], 'https://govdata.ca/' );
		$this->assertSame( [ 'slug', 'title', 'summary', 'updated', 'audience', 'section', 'urls' ], array_keys( $e ) );
		$this->assertSame( 'https://govdata.ca/docs/hansard/', $e['urls']['html'] );
		$this->assertSame( 'https://govdata.ca/docs/hansard.md', $e['urls']['markdown'] );
		$this->assertSame( 'https://govdata.ca/wp-json/publictech/v1/docs/hansard', $e['urls']['api'] );
		$full = Site_Docs::full_entry( $this->docs()['hansard'], 'https://govdata.ca/' );
		$this->assertStringStartsWith( '# Hansard', $full['markdown'] );
		$this->assertSame( 'text/markdown', $full['format'] );
	}

	public function test_llms_txt_lists_docs_terms_and_access_rule(): void {
		$txt = Site_Docs::llms_txt( $this->docs(), 'https://govdata.ca/', Terms::VERSION, Terms::mcp_tier_labels() );
		$this->assertStringStartsWith( "# govdata.ca\n", $txt );
		$this->assertStringContainsString( 'version ' . Terms::VERSION, $txt );
		$this->assertStringContainsString( 'Institutional', $txt, 'lists the tiers the code gives MCP access' );
		$this->assertStringContainsString( 'accept_terms', $txt );
		$this->assertStringContainsString( 'No bulk export', $txt );
		$this->assertStringContainsString( 'Source: govdata.ca — <page or dataset>, retrieved <date>', $txt );
		$this->assertStringContainsString( 'EVERY function', $txt );
		foreach ( array_keys( $this->docs() ) as $slug ) {
			$this->assertStringContainsString( "https://govdata.ca/docs/{$slug}.md", $txt );
		}
		$this->assertStringNotContainsString( '//docs', $txt );
	}
}
