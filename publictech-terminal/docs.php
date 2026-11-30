<?php
/**
 * /docs/ and /docs/<slug>/ — documentation and policies, rendered from Markdown in publictech-core/docs/.
 *
 * Routed by \PublicTech\Core\Site_Docs. Open to everyone: no access gate, no account. The Markdown is rendered by
 * \PublicTech\Core\Markdown, which escapes any HTML in the source.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Markdown;
use PublicTech\Core\Site_Docs;
use PublicTech\Core\Terms;

$pt_docs_all = Site_Docs::instance()->all();
$pt_doc      = Site_Docs::instance()->current();

add_action( 'wp_enqueue_scripts', static function () {
	wp_enqueue_style( 'publictech-docs', PUBLICTECH_TERMINAL_URL . 'assets/css/docs.css', [], PUBLICTECH_TERMINAL_VERSION );
} );
if ( $pt_doc ) {
	add_action( 'wp_head', static function () use ( $pt_doc ) {
		printf( '<link rel="alternate" type="text/markdown" href="%s">' . "\n", esc_url( home_url( '/docs/' . $pt_doc['slug'] . '.md' ) ) );
		printf( '<meta name="description" content="%s">' . "\n", esc_attr( $pt_doc['summary'] ) );
	} );
}

// Group the index by section.
$pt_groups = [];
foreach ( $pt_docs_all as $pt_d ) {
	$pt_groups[ $pt_d['section'] ][] = $pt_d;
}

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-docs" data-pt-view="docs">

<?php if ( ! $pt_doc ) : ?>

	<div class="hero corner" style="margin-bottom:18px">
		<div style="position:relative;z-index:1">
			<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">◇ <?php esc_html_e( 'Documentation · Policies', 'publictech-terminal' ); ?></div>
			<h2 style="margin:0 0 6px;font-size:26px;font-weight:700;letter-spacing:0.02em"><?php esc_html_e( 'How govdata.ca works, and the rules for using it', 'publictech-terminal' ); ?></h2>
			<div style="color:var(--ink-1);font-size:13px;line-height:1.6;max-width:780px">
				<?php esc_html_e( 'Guides to every page, the tiers and their limits, where the data comes from, and the policies. Everything here is open to everyone, with no account. AI agents can read the same pages as Markdown or JSON.', 'publictech-terminal' ); ?>
			</div>
		</div>
	</div>

	<div class="pt-docs-machine panel corner">
		<div class="bd">
			<strong><?php esc_html_e( 'For AI agents and developers:', 'publictech-terminal' ); ?></strong>
			<a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>">/llms.txt</a> ·
			<a href="<?php echo esc_url( rest_url( PUBLICTECH_CORE_REST_NS . '/docs' ) ); ?>"><?php esc_html_e( 'docs index (JSON)', 'publictech-terminal' ); ?></a> ·
			<a href="<?php echo esc_url( home_url( '/docs/api-and-mcp/' ) ); ?>"><?php esc_html_e( 'API and MCP', 'publictech-terminal' ); ?></a>.
			<?php
			/* translators: %s: terms version */
			printf( esc_html__( 'Data access needs an API key and acceptance of the terms (version %s).', 'publictech-terminal' ), esc_html( Terms::VERSION ) );
			?>
		</div>
	</div>

	<?php foreach ( Site_Docs::SECTIONS as $pt_key => $pt_label ) : ?>
		<?php if ( empty( $pt_groups[ $pt_key ] ) ) { continue; } ?>
		<div class="panel corner pt-docs-group">
			<div class="hd"><h3>◇ <?php echo esc_html( $pt_label ); ?></h3><span class="meta"><?php echo esc_html( number_format_i18n( count( $pt_groups[ $pt_key ] ) ) ); ?></span></div>
			<div class="bd">
				<ul class="pt-docs-list">
					<?php foreach ( $pt_groups[ $pt_key ] as $pt_d ) : ?>
						<li>
							<a href="<?php echo esc_url( home_url( '/docs/' . $pt_d['slug'] . '/' ) ); ?>"><?php echo esc_html( $pt_d['title'] ); ?></a>
							<?php if ( 'draft' === $pt_d['status'] ) : ?><span class="pt-docs-badge"><?php esc_html_e( 'draft', 'publictech-terminal' ); ?></span><?php endif; ?>
							<span class="pt-docs-sum"><?php echo esc_html( $pt_d['summary'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
	<?php endforeach; ?>

<?php else : ?>

	<nav class="pt-docs-crumbs mono" aria-label="<?php esc_attr_e( 'Breadcrumb', 'publictech-terminal' ); ?>">
		<a href="<?php echo esc_url( home_url( '/docs/' ) ); ?>"><?php esc_html_e( 'Docs', 'publictech-terminal' ); ?></a>
		<span aria-hidden="true">/</span>
		<span><?php echo esc_html( Site_Docs::SECTIONS[ $pt_doc['section'] ] ?? '' ); ?></span>
	</nav>

	<article class="panel corner pt-doc">
		<div class="bd">
			<?php if ( 'draft' === $pt_doc['status'] ) : ?>
				<div class="pt-doc-draft" role="note"><?php esc_html_e( 'Draft for review by a lawyer. It applies as published until a reviewed version replaces it.', 'publictech-terminal' ); ?></div>
			<?php endif; ?>
			<div class="pt-doc-body">
				<?php echo Markdown::render( $pt_doc['markdown'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- Markdown::render escapes the source ?>
			</div>
			<p class="pt-doc-meta mono">
				<?php
				/* translators: %s: date */
				printf( esc_html__( 'Updated %s', 'publictech-terminal' ), esc_html( $pt_doc['updated'] ) );
				if ( '' !== $pt_doc['version'] ) {
					/* translators: %s: version */
					echo ' · ' . esc_html( sprintf( __( 'Version %s', 'publictech-terminal' ), $pt_doc['version'] ) );
				}
				?>
				· <a href="<?php echo esc_url( home_url( '/docs/' . $pt_doc['slug'] . '.md' ) ); ?>"><?php esc_html_e( 'Markdown', 'publictech-terminal' ); ?></a>
				· <a href="<?php echo esc_url( rest_url( PUBLICTECH_CORE_REST_NS . '/docs/' . $pt_doc['slug'] ) ); ?>">JSON</a>
			</p>
		</div>
	</article>

	<nav class="panel corner pt-docs-group" aria-label="<?php esc_attr_e( 'All documents', 'publictech-terminal' ); ?>">
		<div class="hd"><h3>◇ <?php esc_html_e( 'All documents', 'publictech-terminal' ); ?></h3></div>
		<div class="bd">
			<ul class="pt-docs-list pt-docs-list-compact">
				<?php foreach ( $pt_docs_all as $pt_d ) : ?>
					<li<?php echo $pt_d['slug'] === $pt_doc['slug'] ? ' aria-current="page"' : ''; ?>><a href="<?php echo esc_url( home_url( '/docs/' . $pt_d['slug'] . '/' ) ); ?>"><?php echo esc_html( $pt_d['title'] ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</div>
	</nav>

<?php endif; ?>

</section>
</main>

<?php get_footer();
