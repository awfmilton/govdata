<?php
/**
 * Notes and sources panel shared by the federal bills pages.
 *
 * Optional inputs: $pt_bills_mail (mailto: URL for corrections), $pt_bills_extra (list of extra notes).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Access_Tiers;
use PublicTech\Core\Bill_Pages;

$pt_bn_mail = isset( $pt_bills_mail ) && '' !== (string) $pt_bills_mail
	? (string) $pt_bills_mail
	: 'mailto:' . Bill_Pages::MAIL . '?subject=' . rawurlencode( 'Federal bills pages: correction' );
?>
<div class="panel corner" id="bills-notes" style="margin-bottom:14px">
	<div class="hd"><h3>◇ <?php esc_html_e( 'What these pages show, and sources', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'PARLIAMENT OF CANADA', 'publictech-terminal' ); ?></span></div>
	<div class="bd">
		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Recorded votes and legislative stages', 'publictech-terminal' ); ?></h4>
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<li><?php esc_html_e( 'Recorded divisions only: most bills pass or fail stages on a voice vote or "on division", which leaves no record of how individual MPs voted. Only recorded House of Commons divisions from 2006 onward are listed here.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( '"Did not vote" covers any reason an MP did not cast a vote, including absence on parliamentary business, illness, leave or abstaining.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Paired members: two MPs from opposing sides can agree to abstain together so a vote\'s margin is unchanged. Paired votes are counted separately from yeas, nays and non-votes.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Party at the time: each MP is grouped under the party or caucus they belonged to on the day of the vote, not a party they joined later.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( '"Voted against most of own party" is shown when an MP cast a yea or nay vote opposite to the majority of their party\'s yea and nay votes on that division.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Stages and dates: bill titles, types, sponsors, reading dates, Royal Assent dates and statute citations come from LEGISinfo.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Debate: speeches are linked to a bill by openparliament.ca. Only speeches from the day the bill was introduced onward are listed, because the same bill number is reused in each session and a reinstated bill keeps its earlier debate on the earlier bill\'s page.', 'publictech-terminal' ); ?></li>
		</ul>

		<h4 class="pt-lmia-h4"><?php esc_html_e( 'AI-written summaries and immigration labels', 'publictech-terminal' ); ?></h4>
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<li><?php esc_html_e( 'AI notes: where shown, plain-language summaries, main changes, stated intent and debate summaries are generated with Gemini from the bill text, official summaries and parliamentary debate. They may contain mistakes or omissions; the official bill text on LEGISinfo is the authority.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Immigration labels: shown as "AI-assisted label" until reviewed. "Expands" means the bill makes it easier to come to, stay in or become a citizen of Canada; "restricts" means it makes that harder; "mixed" means it does both; "neutral" means immigration administration that is neither. A person at govdata.ca reviews labels, and reviewed labels say so with the review date.', 'publictech-terminal' ); ?></li>
		</ul>

		<?php foreach ( (array) ( $pt_bills_extra ?? [] ) as $pt_bx ) : ?>
			<p class="pt-cty-note"><?php echo esc_html( (string) $pt_bx ); ?></p>
		<?php endforeach; ?>

		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Corrections', 'publictech-terminal' ); ?></h4>
		<p class="pt-cty-note" style="margin-top:0">
			<?php esc_html_e( 'If something here is wrong, please email', 'publictech-terminal' ); ?>
			<a href="<?php echo esc_url( $pt_bn_mail, [ 'mailto' ] ); ?>"><?php echo esc_html( Bill_Pages::MAIL ); ?></a>.
			<?php esc_html_e( 'Nothing you send is stored on this site.', 'publictech-terminal' ); ?>
		</p>

		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Sources', 'publictech-terminal' ); ?></h4>
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<li><a href="https://www.parl.ca/legisinfo/" rel="noopener"><?php esc_html_e( 'LEGISinfo', 'publictech-terminal' ); ?></a>, <?php esc_html_e( 'Parliament of Canada (bills, stages, summaries and statute citations)', 'publictech-terminal' ); ?></li>
			<li><a href="https://www.ourcommons.ca/Members/en/votes" rel="noopener"><?php esc_html_e( 'House of Commons recorded votes', 'publictech-terminal' ); ?></a>, <?php esc_html_e( 'Parliament of Canada', 'publictech-terminal' ); ?></li>
			<li><a href="https://openparliament.ca/" rel="noopener">openparliament.ca</a>, <?php esc_html_e( 'parliamentary bill and vote records', 'publictech-terminal' ); ?></li>
			<li><a href="https://hansard.govdata.ca/en/" rel="noopener">hansard.govdata.ca</a>, <?php esc_html_e( 'House of Commons and committee debates', 'publictech-terminal' ); ?></li>
		</ul>

		<?php echo Access_Tiers::nc_notice( Bill_Pages::NC_KEY, 'pt-cty-note' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?>

		<p class="pt-cty-note pt-imm-credit">
			<?php esc_html_e( 'Source: govdata.ca, Federal bills and recorded House votes, compiled from LEGISinfo and House of Commons records.', 'publictech-terminal' ); ?>
			<a href="<?php echo esc_url( home_url( '/attribution/' ) ); ?>"><?php esc_html_e( 'How to credit this data', 'publictech-terminal' ); ?></a>
		</p>
	</div>
</div>
