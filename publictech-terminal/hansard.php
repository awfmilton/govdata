<?php
/**
 * /hansard/ — search House of Commons debates and committee evidence, 1994 onward, in English or French.
 *
 * Routed by \PublicTech\Core\Hansard. The form is rendered here; results come from
 * https://hansard.govdata.ca/search.php, called by assets/js/hansard.js from the visitor's browser. Without
 * JavaScript the form submits to the search page on hansard.govdata.ca itself.
 *
 * Free for personal use, always: no access gate, no account.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Hansard;

// Prefill from links on MP, bill and country pages (?q=, ?speaker=, ?bill=, ?kind=, ?sort=, ?lang=).
$pt_get = static fn( string $k ): string => isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
$pt_q    = $pt_get( 'q' );
$pt_lang = 'fr' === $pt_get( 'lang' ) ? 'fr' : 'en';
$pt_kind = in_array( $pt_get( 'kind' ), [ 'house', 'committee' ], true ) ? $pt_get( 'kind' ) : '';
$pt_sort = in_array( $pt_get( 'sort' ), [ 'newest', 'oldest' ], true ) ? $pt_get( 'sort' ) : '';

add_action( 'wp_enqueue_scripts', static function () {
	wp_enqueue_style( 'publictech-hansard', PUBLICTECH_TERMINAL_URL . 'assets/css/hansard.css', [], PUBLICTECH_TERMINAL_VERSION );
	wp_enqueue_script( 'publictech-hansard', PUBLICTECH_TERMINAL_URL . 'assets/js/hansard.js', [], PUBLICTECH_TERMINAL_VERSION, true );
	wp_add_inline_script( 'publictech-hansard', 'window.PT_HANSARD=' . wp_json_encode( [ 'api' => Hansard::SITE . '/search.php', 'site' => Hansard::SITE ] ) . ';', 'before' );
} );

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-hansard" data-pt-view="hansard">

	<div class="pt-hs-free">
		<strong><?php esc_html_e( 'Hansard is always free: no account, no subscription and no page limit, and that will not change.', 'publictech-terminal' ); ?></strong>
		<span lang="fr"><?php echo esc_html( 'Le hansard est toujours gratuit, sans compte ni abonnement.' ); ?></span>
		<?php echo \PublicTech\Core\Access_Tiers::nc_notice( 'hansard' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?>
	</div>

	<div class="hero corner" style="margin-bottom:18px">
		<div style="position:relative;z-index:1">
			<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">◇ <?php esc_html_e( 'Parliament · Hansard', 'publictech-terminal' ); ?></div>
			<h2 style="margin:0 0 6px;font-size:26px;font-weight:700;letter-spacing:0.02em"><?php esc_html_e( 'Search what was said in the House', 'publictech-terminal' ); ?></h2>
			<div style="color:var(--ink-1);font-size:13px;line-height:1.6;max-width:780px">
				<?php esc_html_e( 'Every House of Commons debate since January 1994, and committee evidence since 2006, in English and French: 3.9 million statements. Search by words or exact phrases, and narrow by speaker, party, date or bill. Each result links to the full transcript of that sitting.', 'publictech-terminal' ); ?>
			</div>
		</div>
	</div>

	<div class="panel corner">
		<div class="bd">
			<form class="pt-hs-form" id="pt-hs-form" method="get" action="<?php echo esc_url( Hansard::SITE . '/' . $pt_lang . '/' ); ?>" role="search">
				<div class="pt-hs-row">
					<input type="search" name="q" id="pt-hs-q" value="<?php echo esc_attr( $pt_q ); ?>" placeholder="<?php esc_attr_e( 'Words or "exact phrase"', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Search Hansard', 'publictech-terminal' ); ?>" autocomplete="off">
					<button type="submit" class="btn btn-primary"><?php esc_html_e( 'Search', 'publictech-terminal' ); ?></button>
				</div>
				<div class="pt-hs-row pt-hs-filters">
					<label><?php esc_html_e( 'Language', 'publictech-terminal' ); ?>
						<select name="lang" id="pt-hs-lang">
							<option value="en"<?php selected( $pt_lang, 'en' ); ?>>English</option>
							<option value="fr"<?php selected( $pt_lang, 'fr' ); ?>>Français</option>
						</select></label>
					<label class="pt-hs-speaker"><?php esc_html_e( 'Speaker', 'publictech-terminal' ); ?>
						<input type="text" id="pt-hs-speaker-name" placeholder="<?php esc_attr_e( 'Any', 'publictech-terminal' ); ?>" autocomplete="off" list="pt-hs-speakers">
						<input type="hidden" name="speaker" id="pt-hs-speaker" value="<?php echo esc_attr( $pt_get( 'speaker' ) ); ?>">
						<datalist id="pt-hs-speakers"></datalist></label>
					<label><?php esc_html_e( 'Party', 'publictech-terminal' ); ?>
						<select name="party" id="pt-hs-party"><option value=""><?php esc_html_e( 'Any', 'publictech-terminal' ); ?></option></select></label>
					<label><?php esc_html_e( 'From', 'publictech-terminal' ); ?><input type="date" name="from" id="pt-hs-from" min="1994-01-01" value="<?php echo esc_attr( $pt_get( 'from' ) ); ?>"></label>
					<label><?php esc_html_e( 'To', 'publictech-terminal' ); ?><input type="date" name="to" id="pt-hs-to" min="1994-01-01" value="<?php echo esc_attr( $pt_get( 'to' ) ); ?>"></label>
					<label><?php esc_html_e( 'Source', 'publictech-terminal' ); ?>
						<select name="kind" id="pt-hs-kind">
							<option value=""><?php esc_html_e( 'House and committees', 'publictech-terminal' ); ?></option>
							<option value="house"<?php selected( $pt_kind, 'house' ); ?>><?php esc_html_e( 'House only', 'publictech-terminal' ); ?></option>
							<option value="committee"<?php selected( $pt_kind, 'committee' ); ?>><?php esc_html_e( 'Committees only', 'publictech-terminal' ); ?></option>
						</select></label>
					<label><?php esc_html_e( 'Sort', 'publictech-terminal' ); ?>
						<select name="sort" id="pt-hs-sort">
							<option value=""><?php esc_html_e( 'Relevance', 'publictech-terminal' ); ?></option>
							<option value="newest"<?php selected( $pt_sort, 'newest' ); ?>><?php esc_html_e( 'Newest', 'publictech-terminal' ); ?></option>
							<option value="oldest"<?php selected( $pt_sort, 'oldest' ); ?>><?php esc_html_e( 'Oldest', 'publictech-terminal' ); ?></option>
						</select></label>
				</div>
				<input type="hidden" name="bill" id="pt-hs-bill" value="<?php echo esc_attr( $pt_get( 'bill' ) ); ?>">
				<p class="pt-hs-tips"><?php esc_html_e( 'Tips: "exact phrase" · immigra* matches words starting that way · OR between two words · -word leaves it out.', 'publictech-terminal' ); ?></p>
				<div class="pt-hs-chips" id="pt-hs-chips"></div>
			</form>
		</div>
	</div>

	<div class="pt-hs-status mono" id="pt-hs-status" aria-live="polite"></div>
	<div class="pt-hs-results" id="pt-hs-results"></div>
	<div class="pt-hs-pager" id="pt-hs-pager"></div>

	<p class="pt-hs-source">
		<?php esc_html_e( 'Source: House of Commons of Canada (ourcommons.ca), via openparliament.ca. Reproduced for non-commercial use with attribution. Search and transcripts are served from hansard.govdata.ca.', 'publictech-terminal' ); ?>
	</p>
</section>
</main>

<?php get_footer();
