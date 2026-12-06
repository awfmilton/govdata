<?php
/**
 * Template Name: PT — Immigration: Law and Parliament
 *
 * Immigration and citizenship bills since 1994 (LEGISinfo, tagged by title), the recorded House votes on them with
 * each caucus's vote, and the amendment history of the immigration acts and regulations (Justice Laws), with links
 * to the debates in Hansard.
 *
 * Every number comes from the 'law_parliament' payload (grantconts.imm_report). Data: govdata.ca — Immigration law
 * and Parliament, see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip    = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'law_parliament' ) ?? [];
$pt_l     = $pt_imm_p;
$pt_n     = static fn( $v ): string => null === $v ? '—' : number_format( (float) $v );
$pt_bills      = (array) ( $pt_l['bills'] ?? [] );
$pt_divs       = (array) ( $pt_l['divisions'] ?? [] );
$pt_has_bills  = class_exists( \PublicTech\Core\Bill_Pages::class );
$pt_imm_labels = $pt_has_bills ? \PublicTech\Core\Bill_Pages::instance()->imm_labels() : [];
$pt_laws  = (array) ( $pt_l['laws'] ?? [] );
$pt_cov   = (array) ( $pt_l['coverage'] ?? [] );
$pt_passed = count( array_filter( $pt_bills, static fn( $b ) => ! empty( $b['royal_assent'] ) ) );
$pt_gov    = count( array_filter( $pt_bills, static fn( $b ) => ! empty( $b['government'] ) ) );

$pt_imm_key   = 'law_parliament';
$pt_imm_title = __( 'Immigration law and Parliament', 'publictech-terminal' );
$pt_imm_lede  = __( 'The bills about immigration, refugees and citizenship put before Parliament since 1994, how the House of Commons voted on them, and how often the immigration acts and regulations have been amended.', 'publictech-terminal' );
$pt_imm_asof  = $pt_l ? sprintf( __( 'VOTES TO %1$s · LAWS CURRENT TO %2$s', 'publictech-terminal' ), (string) ( $pt_cov['divisions_to'] ?? '' ), (string) ( $pt_cov['laws_current_to'] ?? '' ) ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm" data-pt-view="immigration-law" data-pt-tour-page="immigration-law">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_l ) : ?>
	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner"><div class="lab"><?php esc_html_e( 'Immigration and citizenship bills', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( $pt_n( count( $pt_bills ) ) ); ?></div><div class="delta dim"><?php printf( esc_html__( 'since %s · %d government bills', 'publictech-terminal' ), esc_html( substr( (string) ( $pt_cov['bills_from'] ?? '' ), 0, 4 ) ), (int) $pt_gov ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Became law', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( $pt_n( $pt_passed ) ); ?></div><div class="delta dim"><?php esc_html_e( 'received Royal Assent', 'publictech-terminal' ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Recorded House votes on them', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( $pt_n( count( $pt_divs ) ) ); ?></div><div class="delta dim"><?php printf( esc_html__( 'votes recorded since %s', 'publictech-terminal' ), esc_html( substr( (string) ( $pt_cov['divisions_from'] ?? '' ), 0, 4 ) ) ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Acts and regulations followed', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( $pt_n( count( $pt_laws ) ) ); ?></div><div class="delta dim"><?php printf( esc_html__( 'Justice Laws, current to %s', 'publictech-terminal' ), esc_html( (string) ( $pt_cov['laws_current_to'] ?? '' ) ) ); ?></div></div>
	</div>

	<div class="panel corner" id="bills" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Bills', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'LEGISINFO · NEWEST SESSION FIRST', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<input type="search" id="ptImmBillFilter" class="pt-cty-filter" data-pt-filter="#ptImmBills" placeholder="<?php esc_attr_e( 'Filter by number, title or sponsor…', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter bills', 'publictech-terminal' ); ?>">
			<div class="pt-cty-scroll" style="max-height:560px">
			<table class="pt-cty-table compact sortable" id="ptImmBills">
				<thead><tr><th data-sort="text"><?php esc_html_e( 'Session', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Bill', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Title', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Sponsor', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Introduced', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Outcome', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Immigration label', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Votes', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Debate', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $pt_bills as $pt_b ) :
					$pt_slug  = strtolower( (string) $pt_b['session'] . '/' . (string) $pt_b['number'] );
					$pt_label = $pt_has_bills ? ( $pt_imm_labels[ $pt_slug ] ?? null ) : null;
					?>
					<tr data-name="<?php echo esc_attr( strtolower( $pt_b['session'] . ' ' . $pt_b['number'] . ' ' . $pt_b['title'] . ' ' . ( $pt_b['sponsor'] ?? '' ) ) ); ?>">
						<td class="mono" data-v="<?php echo esc_attr( sprintf( '%02d-%d', ...array_map( 'intval', explode( '-', (string) $pt_b['session'] ) ) ) ); ?>"><?php echo esc_html( (string) $pt_b['session'] ); ?></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) $pt_b['number'] ); ?>"><?php if ( $pt_has_bills ) : ?><a href="<?php echo esc_url( \PublicTech\Core\Bill_Pages::url( $pt_slug ) ); ?>"><?php echo esc_html( (string) $pt_b['number'] ); ?></a><?php echo ! empty( $pt_b['government'] ) ? ' <span class="pt-cty-sub">' . esc_html__( 'gov.', 'publictech-terminal' ) . '</span>' : ''; ?> <a class="pt-cty-sub" href="<?php echo esc_url( (string) $pt_b['legisinfo'] ); ?>" rel="noopener"><?php esc_html_e( 'LEGISinfo', 'publictech-terminal' ); ?></a><?php else : ?><a href="<?php echo esc_url( (string) $pt_b['legisinfo'] ); ?>" rel="noopener"><?php echo esc_html( (string) $pt_b['number'] ); ?></a><?php echo ! empty( $pt_b['government'] ) ? ' <span class="pt-cty-sub">' . esc_html__( 'gov.', 'publictech-terminal' ) . '</span>' : ''; ?><?php endif; ?></td>
						<td data-v="<?php echo esc_attr( (string) $pt_b['title'] ); ?>"><?php echo esc_html( (string) $pt_b['title'] ); ?></td>
						<td data-v="<?php echo esc_attr( (string) ( $pt_b['sponsor'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_b['sponsor'] ?? '—' ) ); ?></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) ( $pt_b['introduced'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_b['introduced'] ?? '—' ) ); ?></td>
						<td data-v="<?php echo esc_attr( $pt_b['royal_assent'] ? '0' : '1' ); ?>"><?php echo $pt_b['royal_assent'] ? '<span class="pt-cty-tag t-trade">' . esc_html( sprintf( __( 'Royal Assent %s', 'publictech-terminal' ), (string) $pt_b['royal_assent'] ) ) . '</span>' : esc_html( (string) ( $pt_b['status'] ?? '—' ) ); ?></td>
						<td data-v="<?php echo esc_attr( is_array( $pt_label ) && ! empty( $pt_label['stance'] ) ? (string) $pt_label['stance'] : 'zz' ); ?>"><?php echo is_array( $pt_label ) ? esc_html( \PublicTech\Core\Bill_Pages::label_short( $pt_label ) ) : '-'; ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_b['divisions']; ?>"><?php echo (int) $pt_b['divisions'] ?: '—'; ?></td>
						<td><a href="<?php echo esc_url( Immigration_Pages::hansard_url( [ 'bill' => (string) $pt_b['hansard'], 'sort' => 'oldest' ] ) ); ?>"><?php esc_html_e( 'Hansard', 'publictech-terminal' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'A bill is listed when its title names immigration, immigrants, refugees, citizenship or deportation (an automatic tag, not reviewed one by one), so a bill that changes immigration law under another title, such as a budget bill, is not listed, and a bill that only mentions the Immigration and Refugee Protection Act in its title is. Most bills never reach a recorded vote: they die on the order paper or pass on division without one. The immigration label indicates whether the bill expands, restricts, has mixed effects on, or is neutral on immigration; labels start as AI-assisted and show the review date once reviewed by govdata.ca.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="votes" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Recorded House votes on these bills', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'HOUSE OF COMMONS · BY CAUCUS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-cty-scroll" style="max-height:620px">
			<?php foreach ( $pt_divs as $pt_d ) : ?>
				<div class="pt-cty-bill">
					<div><span class="mono pt-cty-sub"><?php echo esc_html( (string) $pt_d['date'] ); ?></span> · <a href="<?php echo esc_url( (string) $pt_d['url'] ); ?>" rel="noopener"><?php echo esc_html( sprintf( __( 'Vote %1$d-%2$d no. %3$d', 'publictech-terminal' ), (int) $pt_d['key'][0], (int) $pt_d['key'][1], (int) $pt_d['key'][2] ) ); ?></a> · <b><?php echo esc_html( (string) $pt_d['result'] ); ?></b> <span class="mono"><?php echo esc_html( sprintf( '%d–%d', (int) $pt_d['yeas'], (int) $pt_d['nays'] ) ); ?></span></div>
					<div class="pt-cty-div"><?php echo esc_html( (string) $pt_d['subject'] ); ?></div>
					<?php if ( ! empty( $pt_d['caucus'] ) ) : ?>
						<div class="pt-imm-caucus mono">
							<?php foreach ( (array) $pt_d['caucus'] as $pt_c ) : ?><span><?php echo esc_html( sprintf( __( '%1$s: %2$d yea, %3$d nay', 'publictech-terminal' ), (string) $pt_c[0], (int) $pt_c[1], (int) $pt_c[2] ) ); ?></span><?php endforeach; ?>
						</div>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			</div>
			<p class="pt-cty-note"><?php printf( esc_html__( 'House of Commons recorded divisions since %s, matched to the bill they concern. Each caucus line counts its members’ yeas and nays; paired members are not counted. Each MP’s vote is on their MP page.', 'publictech-terminal' ), esc_html( (string) ( $pt_cov['divisions_from'] ?? '' ) ) ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="amendments" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'How often the immigration laws change', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'JUSTICE LAWS · HISTORY NOTES', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="chart-host lg" id="ptImmAmend" style="height:280px"></div>
			<div class="legend mono pt-imm-legend" id="ptImmAmendLegend"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'For each year, the number of sections of the act or regulation (as it reads today) whose history note cites an amending statute or regulation made that year. A section amended twice by one statute counts once; a section later repealed or replaced is no longer in today’s text, so earlier years are undercounted. Citations of the Revised Statutes of 1985 and of older session statutes are left out of the chart.', 'publictech-terminal' ); ?></p>
			<div class="pt-cty-scroll" style="max-height:none;margin-top:10px">
			<table class="pt-cty-table compact">
				<thead><tr><th><?php esc_html_e( 'Act or regulation', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Kind', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Sections with a history note', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Last amended', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Current to', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Debate', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $pt_laws as $pt_w ) : ?>
					<tr><td><a href="<?php echo esc_url( (string) $pt_w['url'] ); ?>" rel="noopener"><?php echo esc_html( (string) $pt_w['title'] ); ?></a></td><td><?php echo esc_html( 'act' === $pt_w['kind'] ? __( 'Act', 'publictech-terminal' ) : __( 'Regulation', 'publictech-terminal' ) ); ?></td><td class="mono"><?php echo esc_html( $pt_w['provisions'] ? $pt_n( $pt_w['provisions'] ) : '—' ); ?></td><td class="mono"><?php echo esc_html( (string) ( $pt_w['last_amended'] ?? '—' ) ); ?></td><td class="mono"><?php echo esc_html( (string) ( $pt_w['current_to'] ?? '—' ) ); ?></td>
					<td><?php if ( 'act' === $pt_w['kind'] ) : ?><a href="<?php echo esc_url( Immigration_Pages::hansard_url( [ 'q' => '"' . $pt_w['title'] . '"' ] ) ); ?>"><?php esc_html_e( 'Hansard', 'publictech-terminal' ); ?></a><?php endif; ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<?php foreach ( $pt_laws as $pt_w ) : if ( empty( $pt_w['amenders'] ) || count( (array) $pt_w['amenders'] ) < 2 ) { continue; } ?>
				<details class="pt-imm-details">
					<summary><?php printf( esc_html__( 'What amended the %1$s (%2$d instruments)', 'publictech-terminal' ), esc_html( (string) $pt_w['title'] ), count( (array) $pt_w['amenders'] ) ); ?></summary>
					<div class="pt-cty-scroll" style="max-height:340px">
					<table class="pt-cty-table compact">
						<thead><tr><th><?php esc_html_e( 'Amending instrument', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Sections citing it', 'publictech-terminal' ); ?></th></tr></thead>
						<tbody><?php foreach ( (array) $pt_w['amenders'] as $pt_a ) : ?><tr><td><?php if ( ! empty( $pt_a[4] ) ) : ?><a href="<?php echo esc_url( (string) $pt_a[4] ); ?>" rel="noopener"><?php echo esc_html( (string) $pt_a[0] ); ?></a><?php else : echo esc_html( (string) $pt_a[0] ); endif; ?></td><td class="mono"><?php echo esc_html( (string) ( $pt_a[2] ?? '—' ) ); ?></td><td class="mono"><?php echo (int) $pt_a[3]; ?></td></tr><?php endforeach; ?></tbody>
					</table>
					</div>
				</details>
			<?php endforeach; ?>
		</div>
	</div>

	<div class="panel corner" id="hansard" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'In the House: search the debates', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'HANSARD · 1994 ONWARD · ALWAYS FREE', 'publictech-terminal' ); ?></span></div>
		<div class="bd pt-imm-links">
			<?php foreach ( [ 'immigration levels', 'refugee claimants', 'international students', 'temporary foreign workers', 'Express Entry', 'citizenship', 'asylum seekers', 'family reunification' ] as $pt_q ) : ?>
				<a class="pt-cty-tag" href="<?php echo esc_url( Immigration_Pages::hansard_url( [ 'q' => '"' . $pt_q . '"' ] ) ); ?>"><?php echo esc_html( $pt_q ); ?></a>
			<?php endforeach; ?>
		</div>
	</div>

	<?php
	$pt_imm_dataset = __( 'Immigration law and Parliament', 'publictech-terminal' );
	$pt_imm_notes   = [];
	require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-sources.php';
	?>
	<?php endif; ?>
</section>
</main>

<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [
	'page'   => 'law_parliament',
	'years'  => $pt_l['amend_years'] ?? [],
	'laws'   => $pt_l['amend_laws'] ?? [],
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
