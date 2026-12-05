<?php
/**
 * Template Name: PT: Immigration Asylum Seekers
 *
 * Asylum seekers: the asylum system end to end. Claims made (IRCC open data, by type of office and province), people
 * intercepted by the RCMP between ports of entry, Immigration and Refugee Board decisions and pending claims, outcomes
 * for people who entered between ports of entry, Refugee Appeal Division appeals, CBSA removals, and federal spending.
 * Claims by country of alleged persecution and acceptance rates stay on the Refugee claims page, which this page links to.
 *
 * Every figure comes from the 'asylum' payload (grantconts.imm_report), built by
 * database/immigration/govdata_imm/imm_pages.py from imm_fact, imm_asylum and irb_rpd_claims. The selectors redraw the
 * charts in the browser from the same payload (assets/js/immigration.js, asylum()).
 *
 * Data: govdata.ca, Asylum seekers (IRCC, RCMP via IRCC, IRB, CBSA, Public Accounts, GC InfoBase), see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip    = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'asylum' ) ?? [];
$pt_a     = ! empty( $pt_imm_p['available'] ) ? $pt_imm_p : [];
$pt_cl    = (array) ( $pt_a['claims'] ?? [] );
$pt_mon   = [ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ];
$pt_ml    = static fn( string $m ): string => '' === $m ? '' : ( $pt_mon[ (int) substr( $m, 5, 2 ) - 1 ] ?? '' ) . ' ' . substr( $m, 0, 4 );
$pt_n     = static fn( $v ): string => null === $v ? '' : number_format( (float) $v );
$pt_first = $pt_ml( (string) ( $pt_cl['first'] ?? '' ) );
$pt_last  = $pt_ml( (string) ( $pt_cl['latest'] ?? '' ) );
$pt_years = (array) ( $pt_cl['years'] ?? [] );
$pt_rcmp  = (array) ( $pt_a['rcmp'] ?? [] );
$pt_rm    = (array) ( $pt_rcmp['months'] ?? [] );
$pt_vol   = (array) ( $pt_a['irb_monthly'] ?? [] );
$pt_rem   = (array) ( $pt_a['removals'] ?? [] );
$pt_ref   = $pt_ip->url( 'refugee_claims' );

/* Headline figures: the months published so far this year against the same months a year earlier. */
$pt_kpi = [];
if ( $pt_cl ) {
	$pt_lm   = (string) $pt_cl['latest'];
	$pt_ly   = (int) substr( $pt_lm, 0, 4 );
	$pt_lmo  = (int) substr( $pt_lm, 5, 2 );
	$pt_sum  = static function ( array $months, array $series, int $year, int $upto ): int {
		$t = 0;
		foreach ( $months as $i => $m ) {
			if ( (int) substr( (string) $m, 0, 4 ) === $year && (int) substr( (string) $m, 5, 2 ) <= $upto ) {
				foreach ( $series as $s ) { $t += (int) ( $s[ $i ] ?? 0 ); }
			}
		}
		return $t;
	};
	$pt_span = 1 === $pt_lmo ? $pt_mon[0] : sprintf( __( 'January to %s', 'publictech-terminal' ), $pt_mon[ $pt_lmo - 1 ] );
	$pt_c1   = $pt_sum( (array) $pt_cl['months'], (array) $pt_cl['monthly'], $pt_ly, $pt_lmo );
	$pt_c0   = $pt_sum( (array) $pt_cl['months'], (array) $pt_cl['monthly'], $pt_ly - 1, $pt_lmo );
	$pt_kpi[] = [ sprintf( __( 'Asylum claimants, %1$s %2$d', 'publictech-terminal' ), $pt_span, $pt_ly ), $pt_n( $pt_c1 ), sprintf( __( '%1$s in the same months of %2$d', 'publictech-terminal' ), $pt_n( $pt_c0 ), $pt_ly - 1 ) ];
	if ( $pt_rm ) {
		$pt_tot = [];
		foreach ( $pt_rm as $pt_i => $pt_m ) { $pt_tot[] = (int) ( $pt_rcmp['total'][ $pt_i ][0] ?? 0 ); }
		$pt_r1 = $pt_sum( $pt_rm, [ $pt_tot ], $pt_ly, $pt_lmo );
		$pt_r0 = $pt_sum( $pt_rm, [ $pt_tot ], $pt_ly - 1, $pt_lmo );
		$pt_kpi[] = [ sprintf( __( 'RCMP interceptions between ports of entry, %1$s %2$d', 'publictech-terminal' ), $pt_span, $pt_ly ), $pt_n( $pt_r1 ), sprintf( __( '%1$s in the same months of %2$d', 'publictech-terminal' ), $pt_n( $pt_r0 ), $pt_ly - 1 ) ];
	}
}
if ( ! empty( $pt_vol['months'] ) ) {
	$pt_vi    = count( $pt_vol['months'] ) - 1;
	$pt_kpi[] = [ __( 'Refugee protection claims pending at the IRB', 'publictech-terminal' ), $pt_n( $pt_vol['rpd_pending'][ $pt_vi ] ?? null ), sprintf( __( 'end of %s', 'publictech-terminal' ), $pt_ml( (string) $pt_vol['months'][ $pt_vi ] ) ) ];
}
if ( ! empty( $pt_rem['years'] ) ) {
	$pt_ry = end( $pt_rem['years'] );
	$pt_ti = array_search( 'Non compliance (s. 41), refugee claimants', (array) $pt_rem['types'], true );
	if ( false !== $pt_ti ) {
		$pt_kpi[] = [ sprintf( __( 'Removals of people who had claimed asylum, %d', 'publictech-terminal' ), (int) $pt_ry[0] ), $pt_n( $pt_ry[1][ $pt_ti ] ?? null ), sprintf( __( 'of %s removals enforced by the CBSA', 'publictech-terminal' ), $pt_n( $pt_ry[2] ?? null ) ) ];
	}
}
$pt_srcline = static fn( string $s ): string => sprintf( __( 'Source: %s', 'publictech-terminal' ), $s );

$pt_imm_key   = 'asylum';
$pt_imm_title = __( 'Asylum seekers', 'publictech-terminal' );
$pt_imm_lede  = __( 'People who ask Canada for protection from inside the country or at its border. This page follows the official figures through each step: claims made and where, people intercepted between ports of entry, decisions and pending claims at the Immigration and Refugee Board, appeals, removals, and federal spending.', 'publictech-terminal' );
$pt_imm_asof  = $pt_cl ? sprintf( __( 'IRCC CLAIMANTS TO %s', 'publictech-terminal' ), strtoupper( $pt_last ) ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-jobs pt-asy" data-pt-view="immigration-asylum" data-pt-tour-page="immigration-asylum">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_a ) : ?>

	<?php if ( $pt_kpi ) : ?>
	<div class="kpis" style="margin-bottom:14px">
		<?php foreach ( $pt_kpi as $pt_i => $pt_k ) : ?>
			<div class="kpi<?php echo 0 === $pt_i ? ' corner' : ''; ?>"><div class="lab"><?php echo esc_html( $pt_k[0] ); ?></div><div class="val"><?php echo esc_html( $pt_k[1] ); ?></div><div class="delta dim"><?php echo esc_html( $pt_k[2] ); ?></div></div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>

	<div class="panel corner" id="asy-steps" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'How a claim moves through the system', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'DEFINITIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<ol class="pt-cty-note pt-asy-steps" style="margin-top:0">
				<li><?php esc_html_e( 'A person asks for protection at an airport, at a land border crossing, or at an IRCC or CBSA office inside Canada. IRCC calls this person an asylum claimant.', 'publictech-terminal' ); ?></li>
				<li><?php esc_html_e( 'An IRCC or CBSA officer decides whether the claim is eligible. An eligible claim is referred to the Immigration and Refugee Board (IRB). The IRB calls the person a refugee claimant.', 'publictech-terminal' ); ?></li>
				<li><?php esc_html_e( 'The IRB\'s Refugee Protection Division decides the claim. A claimant whose claim is accepted becomes a protected person and can apply for permanent residence.', 'publictech-terminal' ); ?></li>
				<li><?php esc_html_e( 'Most rejected claimants can appeal to the IRB\'s Refugee Appeal Division. A person with no right to stay may be removed from Canada by the CBSA.', 'publictech-terminal' ); ?></li>
			</ol>
			<p class="pt-cty-note"><?php esc_html_e( 'Some people enter Canada between official ports of entry, for example on a road with no border post. The RCMP intercepts them, and those who claim asylum are handed to the CBSA or IRCC. Government sources call this an interception between ports of entry; the IRB calls these people irregular border crossers.', 'publictech-terminal' ); ?></p>
			<?php if ( $pt_ref ) : ?><p class="pt-cty-note"><a href="<?php echo esc_url( $pt_ref ); ?>"><?php esc_html_e( 'Claims by country of alleged persecution, and acceptance rates, are on the Refugee claims page →', 'publictech-terminal' ); ?></a></p><?php endif; ?>
		</div>
	</div>

	<?php if ( $pt_cl ) : ?>
	<div class="panel corner" id="asy-claims" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptAsyClaimsTitle"><?php echo esc_html( sprintf( __( 'Asylum claimants by type of office, per year, %1$d to %2$d', 'publictech-terminal' ), (int) substr( (string) $pt_cl['first'], 0, 4 ), (int) substr( (string) $pt_cl['latest'], 0, 4 ) ) ); ?></span></h3><span class="meta"><?php esc_html_e( 'PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'People who made an asylum claim, by where they made it: at an airport, at a land border crossing, or at an office inside Canada.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls">
				<div class="pt-cty-toggle mono" role="group" aria-label="<?php esc_attr_e( 'Period', 'publictech-terminal' ); ?>">
					<button type="button" data-pt-asy-claims="year" class="on" aria-pressed="true"><?php esc_html_e( 'By year', 'publictech-terminal' ); ?></button><button type="button" data-pt-asy-claims="month" aria-pressed="false"><?php esc_html_e( 'By month', 'publictech-terminal' ); ?></button>
				</div>
			</div>
			<div class="chart-host" id="ptAsyClaims" style="height:300px"></div>
			<div class="pt-imm-legend" id="ptAsyClaimsLegend"></div>
			<p class="pt-cty-note"><?php echo esc_html( sprintf( __( 'Airport and Border (a land port of entry) are claims made on arrival. Inland means an IRCC or CBSA office inside Canada. Other Offices are a few claims IRCC does not assign to the other types. The last year runs from January to %s.', 'publictech-terminal' ), $pt_mon[ (int) substr( (string) $pt_cl['latest'], 5, 2 ) - 1 ] ) ); ?></p>
			<p class="pt-cty-note"><?php esc_html_e( 'IRCC rounds each published figure to the nearest 5 and does not show counts from 1 to 4. The totals here add up the rounded figures, so they can differ slightly from IRCC\'s own totals. IRCC says the data is preliminary and may change; the latest file replaces earlier ones.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'IRCC, Asylum Claimants by Claim Office Type, Province / Territory of Claim and Claim Month (open data)', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="asy-provinces" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptAsyProvTitle"><?php esc_html_e( 'Asylum claimants by province or territory where the claim was made', 'publictech-terminal' ); ?></span></h3><span class="meta"><?php esc_html_e( 'PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'Where people made their claim. This is not where they live now: many people move after they claim.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls">
				<label class="pt-imm-ctl"><span class="pt-cty-sub"><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></span> <select id="ptAsyProvYear" class="pt-cty-filter pt-imm-select" aria-label="<?php esc_attr_e( 'Year', 'publictech-terminal' ); ?>">
					<?php foreach ( array_reverse( $pt_years ) as $pt_i => $pt_y ) : ?><option value="<?php echo (int) $pt_y['year']; ?>"<?php echo 0 === $pt_i ? ' selected' : ''; ?>><?php echo esc_html( (string) $pt_y['year'] . ( 12 === (int) $pt_y['months'] ? '' : ' (' . sprintf( __( 'to %s', 'publictech-terminal' ), $pt_mon[ (int) $pt_y['months'] - 1 ] ) . ')' ) ); ?></option><?php endforeach; ?>
				</select></label>
				<button type="button" id="ptAsyProvCsv" class="pt-cty-tag pt-imm-csv"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button>
			</div>
			<div class="chart-host" id="ptAsyProv" style="height:360px"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'Provinces and territories whose monthly figures were all under 5 that year are not shown. Figures are rounded as above.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'IRCC, Asylum Claimants by Claim Office Type, Province / Territory of Claim and Claim Month (open data)', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( $pt_rm ) : ?>
	<div class="panel corner" id="asy-rcmp" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptAsyRcmpTitle"><?php echo esc_html( sprintf( __( 'People intercepted by the RCMP between ports of entry, per month, %1$s to %2$s', 'publictech-terminal' ), $pt_ml( (string) $pt_rm[0] ), $pt_ml( (string) end( $pt_rm ) ) ) ); ?></span></h3><span class="meta"><?php esc_html_e( 'PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'Asylum seekers apprehended by the RCMP after crossing the border away from an official port of entry. The dashed line marks 25 March 2023, when the Additional Protocol to the Safe Third Country Agreement came into force; it extends the agreement to the whole land border, including between ports of entry.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls">
				<label class="pt-imm-ctl"><span class="pt-cty-sub"><?php esc_html_e( 'Province', 'publictech-terminal' ); ?></span> <select id="ptAsyRcmpProv" class="pt-cty-filter pt-imm-select" aria-label="<?php esc_attr_e( 'Province', 'publictech-terminal' ); ?>">
					<option value="Total" selected><?php esc_html_e( 'Canada (published total)', 'publictech-terminal' ); ?></option>
					<?php foreach ( array_keys( (array) ( $pt_rcmp['provinces'] ?? [] ) ) as $pt_p ) : ?><option value="<?php echo esc_attr( (string) $pt_p ); ?>"><?php echo esc_html( (string) $pt_p ); ?></option><?php endforeach; ?>
				</select></label>
			</div>
			<div class="chart-host" id="ptAsyRcmp" style="height:320px"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'These counts are of people intercepted, not claims. IRCC notes that people intercepted who make a claim are also counted in the claimant figures above, under the office that received their claim. Before April 2026 IRCC published exact counts; from April 2026 counts from 1 to 4 are shown as "--" and drawn here as gaps.', 'publictech-terminal' ); ?></p>
			<?php if ( ! empty( $pt_rcmp['total_checks'] ) || ! empty( $pt_rcmp['differences'] ) ) : ?>
			<details class="pt-imm-details"><summary><?php esc_html_e( 'Revisions and differences between IRCC\'s pages', 'publictech-terminal' ); ?></summary>
				<ul class="pt-cty-note pt-cty-list">
					<li><?php esc_html_e( 'Months from September 2023 come from IRCC\'s current page; earlier months from its archived yearly pages (2017 to 2025).', 'publictech-terminal' ); ?></li>
					<?php foreach ( (array) ( $pt_rcmp['total_checks'] ?? [] ) as $pt_x ) : ?><li><?php echo esc_html( sprintf( __( 'Archived page for %s', 'publictech-terminal' ), (string) $pt_x ) ); ?>.</li><?php endforeach; ?>
					<?php foreach ( (array) ( $pt_rcmp['differences'] ?? [] ) as $pt_x ) : ?><li><?php echo esc_html( (string) $pt_x ); ?></li><?php endforeach; ?>
				</ul>
			</details>
			<?php endif; ?>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'IRCC, Asylum claims pages (RCMP interceptions)', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<div class="panel corner" id="asy-irb" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Refugee Protection Division: claims decided and claims pending', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'CLAIMS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-cty-two">
				<div><div class="mono pt-cty-sub" id="ptAsyRpdSub"><?php esc_html_e( 'Claims finalized by outcome, per year', 'publictech-terminal' ); ?></div><div class="chart-host" id="ptAsyRpd" style="height:280px"></div><div class="pt-imm-legend" id="ptAsyRpdLegend"></div></div>
				<div><div class="mono pt-cty-sub" id="ptAsyVolSub"><?php esc_html_e( 'Claims received and finalized, per month', 'publictech-terminal' ); ?></div>
					<div class="pt-cty-toggle mono pt-asy-toggle" role="group" aria-label="<?php esc_attr_e( 'Measure', 'publictech-terminal' ); ?>"><button type="button" data-pt-asy-vol="flow" class="on" aria-pressed="true"><?php esc_html_e( 'Received and finalized', 'publictech-terminal' ); ?></button><button type="button" data-pt-asy-vol="pending" aria-pressed="false"><?php esc_html_e( 'Pending', 'publictech-terminal' ); ?></button></div>
					<div class="chart-host" id="ptAsyVol" style="height:280px"></div></div>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Finalized: accepted, rejected, abandoned, or withdrawn and other closures in that year, whenever the claim was referred. Pending: claims waiting for a decision at the end of the period. The yearly chart shows complete calendar years. The monthly figures come from the IRB\'s volume report, which shows the latest 25 months; govdata keeps each month it has seen, so the series grows over time.', 'publictech-terminal' ); ?></p>
			<?php if ( $pt_ref ) : ?><p class="pt-cty-note"><a href="<?php echo esc_url( $pt_ref ); ?>"><?php esc_html_e( 'Claims by country, acceptance rates and the full yearly table: Refugee claims page →', 'publictech-terminal' ); ?></a></p><?php endif; ?>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'Immigration and Refugee Board of Canada, refugee protection claims statistics and volume reports', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>

	<?php if ( ! empty( $pt_a['ibc']['rows'] ) ) : ?>
	<div class="panel corner" id="asy-ibc" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Claims by people who entered between ports of entry: IRB outcomes per quarter', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'CLAIMS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'Refugee Protection Division decisions on claims by people the IRB counts as irregular border crossers: people who entered Canada between official ports of entry. The IRB has counted them since February 2017.', 'publictech-terminal' ); ?></p>
			<div class="chart-host" id="ptAsyIbc" style="height:280px"></div>
			<div class="pt-imm-legend" id="ptAsyIbcLegend"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'The IRB shows counts under 5 as "--"; they are drawn as zero and left blank in the table. February to March 2017 is a partial quarter.', 'publictech-terminal' ); ?></p>
			<details class="pt-imm-details"><summary><?php esc_html_e( 'Table: claims received, finalized and pending, per quarter', 'publictech-terminal' ); ?></summary>
				<div class="pt-cty-scroll" style="max-height:420px">
				<table class="pt-cty-table compact" id="ptAsyIbcTable">
					<thead><tr><th><?php esc_html_e( 'Quarter', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Received', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Accepted', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Rejected', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Abandoned', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Withdrawn and other', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Finalized', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Pending at end', 'publictech-terminal' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( array_reverse( (array) $pt_a['ibc']['rows'] ) as $pt_x ) : ?>
						<tr><td class="mono"><?php echo esc_html( (string) $pt_x[1] ); ?></td><?php for ( $pt_c = 2; $pt_c <= 8; $pt_c++ ) : ?><td class="mono"><?php echo esc_html( null === $pt_x[ $pt_c ] ? '--' : $pt_n( $pt_x[ $pt_c ] ) ); ?></td><?php endfor; ?></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			</details>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'Immigration and Refugee Board of Canada, irregular border crosser statistics', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( ! empty( $pt_a['rad']['rows'] ) ) : ?>
	<div class="panel corner" id="asy-rad" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Refugee Appeal Division: appeals decided by outcome, per year', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'APPEALS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'Appeals of Refugee Protection Division decisions. The Refugee Appeal Division can confirm the decision, substitute its own decision, or send the claim back to be decided again. Some appeals end without a decision on the merits.', 'publictech-terminal' ); ?></p>
			<div class="chart-host" id="ptAsyRad" style="height:280px"></div>
			<div class="pt-imm-legend" id="ptAsyRadLegend"></div>
			<div class="pt-cty-scroll" style="max-height:380px;margin-top:10px">
			<table class="pt-cty-table compact" id="ptAsyRadTable">
				<thead><tr><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Filed', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Decision confirmed', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Decision substituted', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Sent back', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Ended without a decision on the merits', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Finalized', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Pending at end', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( array_reverse( (array) $pt_a['rad']['rows'] ) as $pt_x ) : $pt_oth = (int) $pt_x[3] + (int) $pt_x[4] + (int) $pt_x[5]; ?>
					<tr><td class="mono"><?php echo esc_html( (string) $pt_x[0] . ( $pt_x[1] ? ' (' . (string) $pt_x[1] . ')' : '' ) ); ?></td>
					<td class="mono"><?php echo esc_html( $pt_n( $pt_x[2] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_x[6] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_x[8] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_x[7] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_oth ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_x[9] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_x[10] ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Ended without a decision on the merits: dismissed for lack of jurisdiction, not perfected (the appeal was not completed), or withdrawn, abandoned and other. Counts under 5 are shown by the IRB as "--" and count as zero here.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'Immigration and Refugee Board of Canada, refugee appeals statistics', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( ! empty( $pt_rem['years'] ) ) : ?>
	<div class="panel corner" id="asy-removals" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Removals enforced by the CBSA, by type of inadmissibility, per year', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'People removed from Canada. "Non compliance (s. 41), refugee claimants" are people who had made an asylum claim; the CBSA reports them separately from people who never claimed.', 'publictech-terminal' ); ?></p>
			<div class="chart-host" id="ptAsyRem" style="height:280px"></div>
			<div class="pt-imm-legend" id="ptAsyRemLegend"></div>
			<p class="pt-cty-note"><?php echo esc_html( sprintf( __( 'Calendar years. %1$d covers January to %2$s only. The labels are the CBSA\'s, with the section of the Immigration and Refugee Protection Act.', 'publictech-terminal' ), (int) ( $pt_rem['current_year'] ?? 0 ), $pt_mon[ max( 0, (int) ( $pt_rem['current_months'] ?? 1 ) - 1 ) ] ) ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'Canada Border Services Agency, removals program statistics', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( ! empty( $pt_a['spending']['fiscal_years'] ) ) : ?>
	<div class="panel corner" id="asy-spending" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Federal spending linked to asylum claimants, per fiscal year', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'MILLIONS OF DOLLARS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-cty-two">
				<div><div class="mono pt-cty-sub"><?php esc_html_e( 'IRCC transfer payments named for asylum claimants (Public Accounts)', 'publictech-terminal' ); ?></div><div class="chart-host" id="ptAsyTp" style="height:280px"></div><div class="pt-imm-legend" id="ptAsyTpLegend"></div></div>
				<div><div class="mono pt-cty-sub"><?php esc_html_e( 'Actual spending by program (Departmental Results Reports)', 'publictech-terminal' ); ?></div><div class="chart-host" id="ptAsyProg" style="height:280px"></div><div class="pt-imm-legend" id="ptAsyProgLegend"></div></div>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Fiscal years run from April to March. The Interim Housing Assistance Program (IHAP) pays provinces and municipalities for housing asylum claimants. The Interim Federal Health Program (IFHP) pays for health care of asylum claimants and some other groups; it appears as a transfer payment in the Public Accounts only from 2025-26 and was counted as operating spending before. A fiscal year with no bar had no such payment line.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note"><?php esc_html_e( 'Program spending is each department\'s own program: IRCC\'s Asylum program, the IRB\'s refugee protection and refugee appeal decisions, and the CBSA\'s Removals program, which covers all removals, not only of people who claimed asylum. The program lists changed in 2018-19, so the older programs are separate lines and are not joined to the new ones. The two charts overlap: IRCC\'s transfer payments are part of its Asylum program.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline( __( 'Public Accounts of Canada, transfer payments (Public Services and Procurement Canada); GC InfoBase, program spending (Treasury Board Secretariat)', 'publictech-terminal' ) ) ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<div class="panel corner" id="asy-table" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Each step, per calendar year', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'PEOPLE, CLAIMS, APPEALS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-imm-controls"><button type="button" id="ptAsyCsv" class="pt-cty-tag pt-imm-csv"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button></div>
			<div class="pt-cty-scroll" style="max-height:560px">
			<table class="pt-cty-table compact" id="ptAsyTable"><thead></thead><tbody></tbody></table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Each column comes from a different publisher and counts a different thing (people, claims or appeals), so the columns do not add up to one another. A blank cell means the source does not cover that year. The newest year is partial; the months covered differ by source.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<?php
	$pt_imm_dataset = __( 'Asylum seekers', 'publictech-terminal' );
	$pt_imm_notes   = [
		__( 'Definitions. Asylum claimant (IRCC): a person who has asked Canada for protection. Refugee claimant (IRB): a person whose claim has been referred to the IRB. Protected person: a person whose claim the IRB accepted. Interception between ports of entry (RCMP), or irregular border crosser (IRB): a person who entered Canada away from an official port of entry and was apprehended.', 'publictech-terminal' ),
		__( 'Counts are of people for IRCC, the RCMP and the CBSA, and of claims or appeals for the IRB. One person can make more than one claim, and claims can be merged, so the numbers do not match exactly from one step to the next.', 'publictech-terminal' ),
		__( 'Publishers revise recent figures. govdata keeps the value each source shows now and records every change it detects; the RCMP section lists differences between IRCC\'s pages.', 'publictech-terminal' ),
		__( 'Licences. IRCC open data, the Public Accounts and GC InfoBase are published under the Open Government Licence – Canada. The IRB, CBSA and IRCC web pages used here are published under the Government of Canada\'s web terms, which allow non-commercial reproduction.', 'publictech-terminal' ),
	];
	require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-sources.php';
	?>
	<?php endif; ?>
</section>
</main>

<?php if ( $pt_a ) : ?>
<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [ 'page' => 'asylum', 'asylum' => $pt_a ], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>
<?php endif; ?>

<?php get_footer(); ?>
