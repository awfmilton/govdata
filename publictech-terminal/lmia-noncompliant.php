<?php
/**
 * Employers found non-compliant with the temporary foreign worker programs: every row of the Government of Canada's
 * public list (IRCC), as published, with a link to the employer's LMIA page when the name and address match.
 *
 * Routed by \PublicTech\Core\Lmia_Pages (/foreign-workers/non-compliant/). Data: grantconts.lmia_noncompliant
 * (database/lmia, run.py noncompliant, weekly). Source licence: canada.ca terms, non-commercial reproduction; this page
 * is free on every tier.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Lmia_Pages;

require_once PUBLICTECH_TERMINAL_DIR . 'parts/lmia-lib.php';

$pt_lp   = Lmia_Pages::instance();
$pt_rows = $pt_lp->nc_all();
$pt_rsn  = $pt_lp->nc_reasons();
$pt_meta = $pt_lp->nc_meta();
$pt_s    = $pt_lp->summary() ?? [];
$pt_src  = 'https://www.canada.ca/en/immigration-refugees-citizenship/services/work-canada/employers-non-compliant.html';
$pt_fetched = substr( (string) ( $pt_meta['fetched_at'] ?? '' ), 0, 10 );
$pt_matched = count( array_filter( $pt_rows, static fn( $r ) => ! empty( $r['employer_id'] ) ) );

$pt_lmia_crumb = [ [ __( 'Immigration', 'publictech-terminal' ), home_url( '/immigration/' ) ], [ __( 'Foreign worker approvals', 'publictech-terminal' ), Lmia_Pages::map_url() ], [ __( 'Non-compliant employers', 'publictech-terminal' ), null ] ];
$pt_lmia_title = __( 'Employers found non-compliant', 'publictech-terminal' );
$pt_lmia_lede  = __( 'The Government of Canada publishes the employers it found did not meet the conditions of the Temporary Foreign Worker Program or the International Mobility Program, with the reasons, the penalty (a fine, a ban from the programs, or both) and whether the employer can use the programs now. This table repeats that list as published. Where an employer with the same name and address is in ESDC\'s LMIA lists, the name links to its page here.', 'publictech-terminal' );
$pt_lmia_asof  = $pt_fetched ? sprintf( __( 'LIST AS PUBLISHED · RETRIEVED %s', 'publictech-terminal' ), $pt_fetched ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-assets.php';
get_header();
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-lmia" data-pt-view="lmia-noncompliant">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<?php echo \PublicTech\Core\Access_Tiers::nc_notice( Lmia_Pages::nc_key(), 'pt-cty-note' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?>

	<?php if ( ! $pt_rows ) : ?>
		<div class="panel corner"><div class="hd"><h3>◇ <?php esc_html_e( 'List being loaded', 'publictech-terminal' ); ?></h3></div>
		<div class="bd pt-cty-note"><?php esc_html_e( 'The list is copied from the Government of Canada\'s page every week. Please check back shortly.', 'publictech-terminal' ); ?></div></div>
	<?php else : ?>

	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner"><div class="lab"><?php esc_html_e( 'Employers on the list', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( pt_lmia_n( count( $pt_rows ) ) ); ?></div><div class="delta dim"><?php esc_html_e( 'decisions as published', 'publictech-terminal' ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'With a ban', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( pt_lmia_n( count( array_filter( $pt_rows, static fn( $r ) => ! empty( $r['ban_years'] ) ) ) ) ); ?></div><div class="delta dim"><?php esc_html_e( 'from the programs, for a time or for good', 'publictech-terminal' ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Not eligible now', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( pt_lmia_n( count( array_filter( $pt_rows, static fn( $r ) => 0 === stripos( (string) $r['status'], 'Ineligible' ) ) ) ) ); ?></div><div class="delta dim"><?php esc_html_e( 'status on the list', 'publictech-terminal' ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Linked to an LMIA page', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( pt_lmia_n( $pt_matched ) ); ?></div><div class="delta dim"><?php esc_html_e( 'same name and city or province', 'publictech-terminal' ); ?></div></div>
	</div>

	<div class="panel corner" id="lmia-nc" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Employers found non-compliant, newest decision first', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'AS PUBLISHED', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-imm-controls">
				<input type="search" class="pt-cty-filter" data-pt-filter="#ptLmiaNc" placeholder="<?php esc_attr_e( 'Filter by name, city or province', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter employers', 'publictech-terminal' ); ?>">
				<button type="button" class="pt-cty-tag pt-imm-csv" data-pt-lmia-csv="#ptLmiaNc"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button>
			</div>
			<div class="pt-cty-scroll" style="max-height:680px">
			<table class="pt-cty-table compact sortable" id="ptLmiaNc">
				<thead><tr>
					<th data-sort="text"><?php esc_html_e( 'Operating name', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Legal name', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Address', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Reasons', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Date of final decision', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'Penalty', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Status', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'LMIA page', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pt_rows as $pt_r ) :
					$pt_codes = array_filter( explode( ',', (string) $pt_r['reason_codes'] ) );
					?>
					<tr data-name="<?php echo esc_attr( mb_strtolower( $pt_r['operating_name'] . ' ' . $pt_r['legal_name'] . ' ' . $pt_r['address'] ) ); ?>">
						<td><?php echo esc_html( (string) $pt_r['operating_name'] ); ?></td>
						<td><?php echo esc_html( (string) $pt_r['legal_name'] ); ?></td>
						<td><?php echo esc_html( (string) $pt_r['address'] ); ?></td>
						<td class="mono"><?php foreach ( $pt_codes as $pt_i => $pt_c ) : ?><?php echo $pt_i ? ', ' : ''; ?><a href="#lmia-nc-reasons-<?php echo esc_attr( '*' === $pt_c ? 'pre2015' : $pt_c ); ?>"><?php echo esc_html( $pt_c ); ?></a><?php endforeach; ?></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) ( $pt_r['decision_date'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['decision_date'] ?: $pt_r['decision_text'] ) ); ?></td>
						<td data-v="<?php echo esc_attr( (string) (float) ( $pt_r['penalty_amount'] ?? 0 ) ); ?>"><?php echo esc_html( (string) $pt_r['penalty'] ); ?></td>
						<td><?php echo esc_html( (string) $pt_r['status'] ); ?></td>
						<td><?php if ( ! empty( $pt_r['employer_id'] ) ) : ?><a href="<?php echo esc_url( Lmia_Pages::employer_url( (int) $pt_r['employer_id'], (string) ( $pt_r['slug'] ?? '' ) ) ); ?>" title="<?php echo esc_attr( sprintf( __( 'Matched by %s', 'publictech-terminal' ), (string) $pt_r['match_method'] ) ); ?>"><?php esc_html_e( 'LMIA page', 'publictech-terminal' ); ?></a><?php else : ?>-<?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Names, addresses, reasons, penalties and status are copied as the Government of Canada publishes them. A link to an LMIA page means ESDC\'s LMIA lists have an employer with the same name (exactly, or once capitals, accents, punctuation and legal endings are removed) at an address in the same city, or for a legal name in the same province. It is a name match, not a confirmation that the two are the same business. Hover over a link to see how it was matched.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( sprintf( __( 'Source: Immigration, Refugees and Citizenship Canada, "Employers who have been found non-compliant", retrieved %s', 'publictech-terminal' ), $pt_fetched ) ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="lmia-nc-reasons" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Reasons, as the Government of Canada states them', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'IMMIGRATION AND REFUGEE PROTECTION REGULATIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<ol class="pt-cty-note pt-lmia-reasons" style="margin-top:0">
				<?php
				$pt_keys = array_keys( $pt_rsn );
				usort( $pt_keys, static fn( $a, $b ) => ( '*' === $a ? 999 : (int) $a ) <=> ( '*' === $b ? 999 : (int) $b ) );
				foreach ( $pt_keys as $pt_k ) :
					?>
					<li id="lmia-nc-reasons-<?php echo esc_attr( '*' === $pt_k ? 'pre2015' : $pt_k ); ?>" value="<?php echo '*' === $pt_k ? '' : (int) $pt_k; ?>"><strong class="mono"><?php echo esc_html( (string) $pt_k ); ?></strong> <?php echo esc_html( (string) $pt_rsn[ $pt_k ][0] ); ?><?php if ( '' !== $pt_rsn[ $pt_k ][1] ) : ?> <span class="pt-cty-sub"><?php echo esc_html( sprintf( __( 'Provision: %s', 'publictech-terminal' ), (string) $pt_rsn[ $pt_k ][1] ) ); ?></span><?php endif; ?></li>
				<?php endforeach; ?>
			</ol>
		</div>
	</div>

	<?php endif; ?>

	<div class="panel corner" id="lmia-nc-source" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Source and terms', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'CANADA.CA', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'This is a copy of the version available at', 'publictech-terminal' ); ?> <a href="<?php echo esc_url( $pt_src ); ?>" rel="noopener"><?php echo esc_html( $pt_src ); ?></a>: <?php esc_html_e( '"Employers who have been found non-compliant", Immigration, Refugees and Citizenship Canada. It is reproduced for non-commercial purposes under the canada.ca terms and conditions; it is not published under the Open Government Licence. The list is copied every week; employers that leave the list are kept in our records but no longer shown.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note"><?php esc_html_e( 'If something here is wrong, please email', 'publictech-terminal' ); ?> <a href="<?php echo esc_url( Lmia_Pages::mailto( 'Non-compliant employers page: correction' ), [ 'mailto' ] ); ?>"><?php echo esc_html( Lmia_Pages::MAIL ); ?></a>. <?php esc_html_e( 'Nothing you send is stored on this site.', 'publictech-terminal' ); ?></p>
		</div>
	</div>
</section>
</main>

<script id="ptLmiaData" type="application/json"><?php echo wp_json_encode( [ 'page' => 'noncompliant' ] ); ?></script>

<?php get_footer(); ?>
