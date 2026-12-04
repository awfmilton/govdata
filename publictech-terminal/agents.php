<?php
/**
 * /agents/ — everything govdata.ca tells AI agents, for people.
 *
 * Routed by \PublicTech\Core\Agents. The body is publictech-core/agents/agents.md rendered by
 * \PublicTech\Core\Markdown: the same text agents get at /agents.md. Read-only, open to everyone.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Agents;
use PublicTech\Core\Terms;

add_action( 'wp_enqueue_scripts', static function () {
	wp_enqueue_style( 'publictech-docs', PUBLICTECH_TERMINAL_URL . 'assets/css/docs.css', [], PUBLICTECH_TERMINAL_VERSION );
} );
add_action( 'wp_head', static function () {
	printf( '<link rel="alternate" type="text/markdown" href="%s">' . "\n", esc_url( home_url( '/agents.md' ) ) );
	printf( '<meta name="description" content="%s">' . "\n", esc_attr__( 'How AI agents use govdata.ca: MCP server, REST API, limits, no bulk export, attribution, terms and contact.', 'publictech-terminal' ) );
} );

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-docs" data-pt-view="agents">

	<div class="hero corner" style="margin-bottom:18px">
		<div style="position:relative;z-index:1">
			<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">◇ <?php esc_html_e( 'AI agents', 'publictech-terminal' ); ?></div>
			<div style="color:var(--ink-1);font-size:13px;line-height:1.6;max-width:780px">
				<?php esc_html_e( 'Everything govdata.ca tells AI agents, on one page. Agents get the same text as Markdown.', 'publictech-terminal' ); ?>
			</div>
		</div>
	</div>

	<div class="pt-docs-machine panel corner">
		<div class="bd">
			<strong><?php esc_html_e( 'For AI agents:', 'publictech-terminal' ); ?></strong>
			<a href="<?php echo esc_url( home_url( '/agents.md' ) ); ?>">/agents.md</a> ·
			<a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>">/llms.txt</a> ·
			<a href="<?php echo esc_url( home_url( '/docs/' ) ); ?>"><?php esc_html_e( 'all documents', 'publictech-terminal' ); ?></a>
		</div>
	</div>

	<article class="panel corner pt-doc">
		<div class="bd">
			<div class="pt-doc-body">
				<?php echo Agents::html( home_url( '/' ), Terms::VERSION ); // phpcs:ignore WordPress.Security.EscapeOutput -- Markdown::render escapes the source ?>
			</div>
			<p class="pt-doc-meta mono">
				<a href="<?php echo esc_url( home_url( '/agents.md' ) ); ?>"><?php esc_html_e( 'Markdown', 'publictech-terminal' ); ?></a>
			</p>
		</div>
	</article>

</section>
</main>

<?php get_footer();
