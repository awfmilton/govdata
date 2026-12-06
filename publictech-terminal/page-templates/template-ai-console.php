<?php
/**
 * Template Name: PT — AI Console
 *
 * Ask a question of every govdata table. Two ways, both read-only, wired by assets/js/ask.js to
 * POST /publictech/v1/ask (\PublicTech\Core\AI_Search):
 *   - Search (free): plain-English search, no AI model; names, bill numbers and postal codes across every table.
 *   - Ask AI: the AI designs one read-only query from the schema and explains it; it never sees the results.
 *     One free question per visitor (50 a day site-wide), then a paid tier.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', static function () {
	wp_enqueue_script( 'publictech-ask', PUBLICTECH_TERMINAL_URL . 'assets/js/ask.js', [], PUBLICTECH_TERMINAL_VERSION, true );
	wp_add_inline_script( 'publictech-ask', 'window.PT_ASK=' . wp_json_encode( [
		'rest'  => esc_url_raw( rest_url( PUBLICTECH_CORE_REST_NS ) ),
		'nonce' => wp_create_nonce( 'wp_rest' ),
		'pricing' => \PublicTech\Core\AI_Search::pricing_url(),
		'chart'   => home_url( '/chart-builder/' ),
	] ) . ';', 'before' );
} );

get_header(); ?>

<main id="pt-main" tabindex="-1">
	<section class="view active" data-pt-view="ai">
		<div class="ai-grid">
			<div>
				<div class="ai-prompt corner">
					<div class="ph"><span class="pulse"></span><?php esc_html_e( 'ASK THE DATA · EVERY TABLE · READ-ONLY', 'publictech-terminal' ); ?></div>
					<label for="askInput" class="screen-reader-text"><?php esc_html_e( 'Your question', 'publictech-terminal' ); ?></label>
					<textarea class="ai-input" id="askInput" maxlength="600" placeholder="<?php esc_attr_e( 'e.g. Which ten departments gave the most in grants to Ontario recipients in 2024-2025?', 'publictech-terminal' ); ?>"></textarea>
					<div class="ai-actions" style="gap:8px;flex-wrap:wrap">
						<span class="hint" id="askStatus" aria-live="polite"></span>
						<button class="run" id="askNlp" type="button" style="background:transparent;border:1px solid var(--accent);color:var(--accent)">⌕ <?php esc_html_e( 'Search (free)', 'publictech-terminal' ); ?></button>
						<button class="run" id="askAi" type="button">✦ <?php esc_html_e( 'Ask AI', 'publictech-terminal' ); ?></button>
					</div>
					<div class="suggestions">
						<?php foreach ( [
							__( 'Which ten departments gave the most in grants to Ontario recipients in 2024-2025?', 'publictech-terminal' ),
							__( 'MPs who voted against their own caucus most often since 2021', 'publictech-terminal' ),
							__( 'Organizations that lobbied MPs most often about Bill C-69', 'publictech-terminal' ),
							__( 'What did MPs say about the carbon tax in 2019?', 'publictech-terminal' ),
						] as $pt_sug ) : ?>
							<button type="button" class="sug" data-ask="<?php echo esc_attr( $pt_sug ); ?>" style="text-align:left;font:inherit;color:inherit;background:none;cursor:pointer"><div class="lab">// <?php esc_html_e( 'Try', 'publictech-terminal' ); ?></div><?php echo esc_html( $pt_sug ); ?></button>
						<?php endforeach; ?>
					</div>
				</div>

				<div class="resp-card">
					<div class="hd"><div class="tt">◇ <?php esc_html_e( 'Answer', 'publictech-terminal' ); ?></div></div>
					<div class="bd">
						<div id="askOut" aria-live="polite"><div class="dim"><?php esc_html_e( 'Ask a question to see results. Search is free and finds names, bill numbers and postal codes in every table. Ask AI answers full questions.', 'publictech-terminal' ); ?></div></div>
					</div>
				</div>
			</div>

			<aside class="ai-side">
				<div class="panel corner">
					<div class="hd"><h3>◇ <?php esc_html_e( 'How it works', 'publictech-terminal' ); ?></h3></div>
					<div class="bd" style="font-size:11px;color:var(--ink-1);line-height:1.6">
						<p style="margin:0 0 8px"><?php esc_html_e( 'Ask AI: the AI reads a description of every table (names, columns, codes), designs one database query, and explains how to read it. It never sees the results: the rows come straight from the database to you, as they are.', 'publictech-terminal' ); ?></p>
						<p style="margin:0 0 8px"><?php esc_html_e( 'Both searches are read-only: the database account can only read, every query is checked before it runs, and it runs in a read-only transaction with a time limit. Results are capped at 100 rows.', 'publictech-terminal' ); ?></p>
						<p style="margin:0 0 8px"><?php esc_html_e( 'It is for insights and the raw data behind them, not for downloading tables: it can describe any table (what it holds, its size, its columns) and query anything, but it will not return a whole table, a large share of one, pages of one, or batches that add up to one.', 'publictech-terminal' ); ?></p>
						<p style="margin:0"><?php esc_html_e( 'Questions about what was said in Parliament search the full Hansard, which is free for personal use, always.', 'publictech-terminal' ); ?></p>
					</div>
				</div>
				<div class="panel corner">
					<div class="hd"><h3>◇ <?php esc_html_e( 'AI questions', 'publictech-terminal' ); ?></h3></div>
					<div class="bd" style="font-size:11px;color:var(--ink-1);line-height:1.6">
						<?php esc_html_e( 'AI search isn’t free: every question costs us to run. Everyone can try one question. Newsroom: 50 questions a day. Institutional: unlimited. Plain-English search is free.', 'publictech-terminal' ); ?>
						<br><a href="<?php echo esc_url( \PublicTech\Core\AI_Search::pricing_url() ); ?>"><?php esc_html_e( 'See plans →', 'publictech-terminal' ); ?></a>
					</div>
				</div>
			</aside>
		</div>
	</section>
</main>

<?php get_footer();
