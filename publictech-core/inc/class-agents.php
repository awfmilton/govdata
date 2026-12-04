<?php
/**
 * Everything govdata.ca tells AI agents, from one source: publictech-core/agents/agents.md.
 *
 *   /agents/                       HTML page (theme template agents.php), the Markdown rendered by Markdown
 *   /agents.md, /agents/agents.md  the Markdown itself, text/markdown, CORS *  (also /AGENTS.md: the common convention)
 *   /CLAUDE.md, /claude.md         short pointer for Claude
 *   /GEMINI.md                     short pointer for Gemini
 *   /.well-known/agents.md         short pointer
 *
 * The source holds {{base}} and {{terms_version}}; both outputs fill them in with the same function, so the page and
 * the file cannot drift apart. Robots: a comment line is added to robots.txt (no crawl rule changes).
 * Open to everyone: no key, no gate.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Agents {

	public const QV = 'pt_agents';

	/** Query var value => rewrite pattern. Patterns are case-insensitive where the convention has several spellings. */
	private const ROUTES = [
		'page'    => '^agents/?$',
		'md'      => '^(?i:agents\.md)$',
		'md_dir'  => '^agents/agents\.md$',
		'claude'  => '^(?i:claude\.md)$',
		'gemini'  => '^(?i:gemini\.md)$',
		'wellkn'  => '^\.well-known/agents\.md$',
	];

	private const REWRITE_VERSION = '1';
	private const CACHE_SECONDS   = 3600;

	/** Contact shown in the pointer files; the full contact is in agents.md. */
	public const CONTACT = 'alex@tbay.tk';

	private static ?self $instance = null;

	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'init', [ $this, 'register_rewrites' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( 'template_redirect', [ $this, 'early_routes' ], 0 );   // before Access_Gate (priority 1)
		add_filter( 'template_include', [ $this, 'template' ] );
		add_filter( 'document_title_parts', [ $this, 'title' ] );
		add_filter( 'publictech_gate_is_data_page', [ $this, 'not_data_page' ], 99 );
		add_filter( 'publictech_gate_exempt', [ $this, 'exempt' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_filter( 'robots_txt', [ $this, 'robots_txt' ], 5 );
	}

	/* ---------- the single source ---------- */

	public static function source_path(): string {
		return ( defined( 'PUBLICTECH_CORE_DIR' ) ? PUBLICTECH_CORE_DIR : dirname( __DIR__ ) . '/' ) . 'agents/agents.md';
	}

	/** agents.md with {{base}} and {{terms_version}} filled in. This exact text is the file and the page. */
	public static function markdown( string $base, string $terms_version ): string {
		$raw = str_replace( [ "\r\n", "\r" ], "\n", (string) file_get_contents( self::source_path() ) );
		return rtrim( strtr( $raw, [
			'{{base}}'          => rtrim( $base, '/' ),
			'{{terms_version}}' => $terms_version,
		] ) ) . "\n";
	}

	/** The HTML body of /agents/: the same Markdown, rendered. */
	public static function html( string $base, string $terms_version ): string {
		return Markdown::render( self::markdown( $base, $terms_version ) );
	}

	/** Short pointer for an agent that looks for its own convention file. */
	public static function pointer( string $base, string $for = '' ): string {
		$base = rtrim( $base, '/' );
		$who  = '' === $for ? 'AI agents' : $for;
		return "# govdata.ca: instructions for {$who}\n\n"
			. "govdata.ca is Canadian public data, linked and searchable (grants, Members of Parliament, Hansard, immigration, aid).\n\n"
			. "Read {$base}/agents.md before you do anything else. It has the rules, limits and attribution you must follow.\n\n"
			. "- MCP endpoint (JSON-RPC over HTTP POST): {$base}/wp-json/publictech-mcp/v1/rpc\n"
			. "- Human page: {$base}/agents/\n"
			. '- Contact: ' . self::CONTACT . "\n";
	}

	/* ---------- routing ---------- */

	public function add_query_vars( array $vars ): array {
		return array_merge( $vars, [ self::QV ] );
	}

	public function register_rewrites(): void {
		foreach ( self::ROUTES as $key => $pattern ) {
			add_rewrite_rule( $pattern, 'index.php?' . self::QV . '=' . $key, 'top' );
		}
		if ( get_option( 'pt_agents_rewrite_v' ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'pt_agents_rewrite_v', self::REWRITE_VERSION, false );
		}
	}

	public static function is_agents(): bool {
		return '' !== (string) get_query_var( self::QV );
	}

	/** Text routes are answered before any template or gate. */
	public function early_routes(): void {
		$route = (string) get_query_var( self::QV );
		$base  = home_url( '/' );
		switch ( $route ) {
			case 'md':
			case 'md_dir':
				$this->send_text( self::markdown( $base, Terms::VERSION ) );
			case 'claude':
				$this->send_text( self::pointer( $base, 'Claude' ) );
			case 'gemini':
				$this->send_text( self::pointer( $base, 'Gemini' ) );
			case 'wellkn':
				$this->send_text( self::pointer( $base ) );
		}
	}

	private function send_text( string $body ): never {
		status_header( 200 );
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: public, max-age=' . self::CACHE_SECONDS );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- Markdown, served as text
		exit;
	}

	public function template( string $template ): string {
		return 'page' === (string) get_query_var( self::QV ) ? ( locate_template( 'agents.php' ) ?: $template ) : $template;
	}

	public function title( array $parts ): array {
		if ( 'page' === (string) get_query_var( self::QV ) ) {
			$parts['title'] = __( 'govdata.ca for AI agents', 'publictech-core' );
		}
		return $parts;
	}

	public function not_data_page( bool $is ): bool {
		return self::is_agents() ? false : $is;
	}

	public function exempt( bool $exempt ): bool {
		return $exempt || self::is_agents();
	}

	public function body_class( array $classes ): array {
		if ( self::is_agents() ) {
			$classes[] = 'pt-docs-page';
		}
		return $classes;
	}

	/** A comment line only: crawl rules stay as they are. */
	public function robots_txt( string $out ): string {
		$base = rtrim( home_url( '/' ), '/' );
		return "# AI agents: read {$base}/agents.md (human page: {$base}/agents/). The rules there apply to all automated access.\n" . $out;
	}
}
