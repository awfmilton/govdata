<?php
/**
 * One employer in ESDC's Labour Market Impact Assessment (LMIA) lists: approved and refused positions by year,
 * stream and occupation, and the places it was listed at.
 *
 * Routed by \PublicTech\Core\Lmia_Pages (/foreign-workers/employer/{id}-{slug}/). Every figure comes from the
 * employer's payload in grantconts.lmia_employer_report (database/lmia, run.py aggregate). Sole proprietors (and
 * employers not yet checked) are shown by postal area only, and their pages carry noindex.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Lmia_Pages;

require_once PUBLICTECH_TERMINAL_DIR . 'parts/lmia-lib.php';

$pt_lp    = Lmia_Pages::instance();
$pt_e     = $pt_lp->employer( Lmia_Pages::employer_id() ) ?? [];
$pt_s     = $pt_lp->summary() ?? [];
$pt_full  = array_map( 'intval', (array) ( $pt_s['full_years'] ?? [] ) );
$pt_names = $pt_lp->riding_names();
$pt_name  = (string) ( $pt_e['name'] ?? '' );
$pt_fsa   = ! empty( $pt_e['fsa_only'] );
$pt_years = (array) ( $pt_e['years'] ?? [] );
$pt_url   = Lmia_Pages::employer_url( (int) $pt_e['id'], (string) $pt_e['slug'] );
$pt_yfirst = $pt_years ? (int) $pt_years[0][0] : 0;
$pt_ylast  = $pt_years ? (int) end( $pt_years )[0] : 0;
$pt_also   = method_exists( $pt_lp, 'also_appears' ) ? $pt_lp->also_appears( (int) $pt_e['id'], $pt_name ) : [];
$pt_nc     = $pt_lp->nc_for( (int) $pt_e['id'] );
$pt_ncr    = $pt_nc ? $pt_lp->nc_reasons() : [];
$pt_recs   = $pt_lp->records( (int) $pt_e['id'], ! empty( $pt_e['fsa_only'] ) );
$pt_nreg   = $pt_lp->names_registry( (int) $pt_e['id'], ! empty( $pt_e['fsa_only'] ) );

$pt_tags = [];
if ( ! empty( $pt_e['numbered'] ) ) {
	$pt_tags[] = __( 'Numbered company', 'publictech-terminal' );
}
if ( ! empty( $pt_e['person'] ) ) {
	$pt_tags[] = __( 'Sole proprietor (business in a person\'s name)', 'publictech-terminal' );
}
$pt_provs = array_values( array_unique( array_map( static fn( $l ) => (string) $l[0], (array) ( $pt_e['locations'] ?? [] ) ) ) );

$pt_lmia_crumb = [ [ __( 'Immigration', 'publictech-terminal' ), home_url( '/immigration/' ) ], [ __( 'Foreign worker approvals', 'publictech-terminal' ), Lmia_Pages::map_url() ], [ __( 'Employer', 'publictech-terminal' ), null ] ];
$pt_lmia_title = $pt_name;
$pt_lmia_tags  = $pt_tags;
$pt_lmia_lede  = sprintf(
	__( 'ESDC\'s lists show this name on Labour Market Impact Assessments (LMIAs) from %1$d to %2$d: %3$s positions approved and %4$s refused. An approved LMIA lets an employer offer a job to a temporary foreign worker. It is not a count of workers hired.', 'publictech-terminal' ),
	$pt_yfirst, $pt_ylast, pt_lmia_n( $pt_e['approved'] ?? 0 ), pt_lmia_n( $pt_e['refused'] ?? 0 )
);
if ( ! empty( $pt_e['operating_names'] ) ) {
	$pt_lmia_lede .= ' ' . sprintf( __( 'Also listed as: %s.', 'publictech-terminal' ), rtrim( implode( '; ', array_map( 'strval', (array) $pt_e['operating_names'] ) ), '. ' ) );
}
$pt_lmia_asof  = sprintf( __( 'EMPLOYER %1$d · %2$s · BUILT %3$s', 'publictech-terminal' ), (int) $pt_e['id'], strtoupper( implode( ', ', array_map( 'pt_lmia_prov', $pt_provs ) ) ), substr( (string) ( $pt_s['generated_at'] ?? '' ), 0, 10 ) );
$pt_lmia_s     = $pt_s;
$pt_lmia_mail  = Lmia_Pages::mailto( sprintf( 'LMIA employer %1$d %2$s: correction', (int) $pt_e['id'], $pt_name ), "Page: $pt_url\n\nWhat is wrong:\n" );
// A name listed in several provinces, or next to a numbered company ("Tim Hortons o/a 1827359 Alberta Ltd."), is
// often a brand used by several separate businesses (franchise owners); ESDC publishes no business numbers.
$pt_multi = count( array_diff( $pt_provs, [ 'XX' ] ) ) > 1
	|| (bool) array_filter( (array) ( $pt_e['operating_names'] ?? [] ), static fn( $o ) => (bool) preg_match( '/^\s*\d[\d\s-]{4,}/', (string) $o ) );
$pt_multi_note = __( 'This page is headed with the name ESDC listed. A franchise operator is authorised to use the brand name, so rows under one brand name can belong to separate franchise companies. Where ESDC gives the company that applied (often a numbered or legal company name), it is shown in the records below. ESDC does not publish business numbers.', 'publictech-terminal' );
$pt_lmia_extra = [ __( 'This page combines every row in ESDC\'s lists whose employer name matches this one after cleaning (see the notes on names above). It does not use any other register, so it cannot tell two businesses with the same name apart.', 'publictech-terminal' ) ];

require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-assets.php';
get_header();

$pt_streams_y = [];
foreach ( (array) ( $pt_e['year_streams'] ?? [] ) as $pt_ys ) {
	$pt_streams_y[ (int) $pt_ys[0] ][ (string) $pt_ys[1] ] = (int) $pt_ys[2];
}
$pt_scols = array_values( array_intersect( [ 'hw', 'lw', 'ag', 'gt', 'pr', 'na', 'ot' ], array_map( static fn( $s ) => (string) $s[0], (array) ( $pt_e['streams'] ?? [] ) ) ) );
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-lmia" data-pt-view="lmia-employer">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<?php if ( $pt_multi ) : ?>
		<div class="panel corner" style="margin-bottom:14px"><div class="bd"><p class="pt-cty-note" style="margin:0"><?php echo esc_html( $pt_multi_note ); ?></p></div></div>
	<?php endif; ?>

	<?php if ( $pt_nc ) : ?>
	<div class="panel corner" id="lmia-employer-nc" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'On the list of employers found non-compliant', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'AS PUBLISHED', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<?php echo \PublicTech\Core\Access_Tiers::nc_notice( Lmia_Pages::nc_key(), 'pt-cty-note' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?>
			<?php foreach ( $pt_nc as $pt_n ) : $pt_cs = array_filter( explode( ',', (string) $pt_n['reason_codes'] ) ); ?>
				<div class="pt-lmia-nc">
					<p class="pt-cty-note" style="margin-top:0"><?php echo esc_html( sprintf( __( 'The Government of Canada lists an employer with this name and address as non-compliant: %1$s (%2$s), %3$s.', 'publictech-terminal' ), (string) $pt_n['operating_name'] === (string) $pt_n['legal_name'] ? (string) $pt_n['legal_name'] : $pt_n['operating_name'] . ', ' . $pt_n['legal_name'], (string) $pt_n['address'], (string) ( $pt_n['decision_date'] ?: $pt_n['decision_text'] ) ) ); ?><?php if ( ! empty( $pt_n['removed_at'] ) ) : ?> <?php esc_html_e( 'This entry is no longer on the list.', 'publictech-terminal' ); ?><?php endif; ?></p>
					<table class="pt-cty-table compact"><tbody>
						<tr><td><?php esc_html_e( 'Date of final decision', 'publictech-terminal' ); ?></td><td class="mono"><?php echo esc_html( (string) ( $pt_n['decision_date'] ?: $pt_n['decision_text'] ) ); ?></td></tr>
						<tr><td><?php esc_html_e( 'Reasons', 'publictech-terminal' ); ?></td><td><?php if ( ! $pt_cs ) : ?>-<?php endif; ?><?php foreach ( $pt_cs as $pt_c ) : ?><div><?php echo esc_html( ( '*' === $pt_c ? '' : $pt_c . '. ' ) . (string) ( $pt_ncr[ $pt_c ][0] ?? $pt_c ) ); ?></div><?php endforeach; ?></td></tr>
						<tr><td><?php esc_html_e( 'Penalty', 'publictech-terminal' ); ?></td><td><?php echo esc_html( (string) $pt_n['penalty'] ); ?></td></tr>
						<tr><td><?php esc_html_e( 'Status', 'publictech-terminal' ); ?></td><td><?php echo esc_html( (string) $pt_n['status'] ); ?></td></tr>
					</tbody></table>
					<p class="pt-cty-note"><?php echo esc_html( sprintf( __( 'Matched to this page by %s. A name match is not a confirmation that the two are the same business.', 'publictech-terminal' ), (string) $pt_n['match_method'] ) ); ?></p>
				</div>
			<?php endforeach; ?>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: Immigration, Refugees and Citizenship Canada,', 'publictech-terminal' ); ?> <a href="https://www.canada.ca/en/immigration-refugees-citizenship/services/work-canada/employers-non-compliant.html" rel="noopener"><?php esc_html_e( 'Employers who have been found non-compliant', 'publictech-terminal' ); ?></a> (<?php esc_html_e( 'reproduced for non-commercial use under the canada.ca terms', 'publictech-terminal' ); ?>) · <a href="<?php echo esc_url( Lmia_Pages::noncompliant_url() ); ?>"><?php esc_html_e( 'All non-compliant employers', 'publictech-terminal' ); ?></a></p>
		</div>
	</div>
	<?php endif; ?>

	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner">
			<div class="lab"><?php esc_html_e( 'Positions approved', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( pt_lmia_n( $pt_e['approved'] ?? 0 ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( sprintf( __( '%1$d to %2$d', 'publictech-terminal' ), $pt_yfirst, $pt_ylast ) ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Positions refused', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( pt_lmia_n( $pt_e['refused'] ?? 0 ) ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'negative LMIAs', 'publictech-terminal' ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Years on the lists', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( (string) count( $pt_years ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( sprintf( _n( '%s occupation', '%s occupations', (int) ( $pt_e['noc_count'] ?? 0 ), 'publictech-terminal' ), pt_lmia_n( $pt_e['noc_count'] ?? 0 ) ) ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php echo esc_html( $pt_fsa ? __( 'Postal areas', 'publictech-terminal' ) : __( 'Locations', 'publictech-terminal' ) ); ?></div>
			<div class="val"><?php echo esc_html( pt_lmia_n( $pt_e['location_count'] ?? 0 ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( implode( ', ', $pt_provs ) ); ?></div>
		</div>
	</div>

	<div class="panel corner" id="lmia-employer-years" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Positions approved and refused by year', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'POSITIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="chart-host" id="ptLmiaEmpYears" style="height:240px"></div>
			<div id="ptLmiaEmpYearsKey" class="pt-imm-legend"></div>
			<div class="pt-imm-controls" style="margin-top:10px"><button type="button" class="pt-cty-tag pt-imm-csv" data-pt-lmia-csv="#ptLmiaEmpTable"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button></div>
			<div class="pt-cty-scroll">
			<table class="pt-cty-table compact" id="ptLmiaEmpTable">
				<thead><tr>
					<th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved', 'publictech-terminal' ); ?></th>
					<?php foreach ( $pt_scols as $pt_c ) : ?><th><?php echo esc_html( pt_lmia_stream( $pt_c ) ); ?></th><?php endforeach; ?>
					<th><?php esc_html_e( 'Refused', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved LMIAs', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( array_reverse( $pt_years ) as $pt_y ) : ?>
					<tr><td class="mono"><?php echo esc_html( pt_lmia_year( (int) $pt_y[0], $pt_full ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_y[1] ) ); ?></td>
					<?php foreach ( $pt_scols as $pt_c ) : ?><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_streams_y[ (int) $pt_y[0] ][ $pt_c ] ?? 0 ) ); ?></td><?php endforeach; ?>
					<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_y[2] ) ); ?></td><td class="mono"><?php echo esc_html( (int) $pt_y[0] >= 2017 ? pt_lmia_n( $pt_y[3] ) : '-' ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Stream columns are approved positions. One approved LMIA can cover several positions. The 2014 to 2016 files give neither the stream nor the number of LMIAs.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive and Negative LMIA Employers Lists', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<?php if ( ! empty( $pt_e['nocs'] ) ) : ?>
	<div class="panel corner" id="lmia-employer-nocs" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Occupations', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'NOC', 'publictech-terminal' ); ?></span></div>
		<div class="bd"><div class="pt-cty-scroll" style="max-height:480px">
			<table class="pt-cty-table compact">
				<thead><tr><th><?php esc_html_e( 'Occupation', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Code', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Refused', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody><?php foreach ( (array) $pt_e['nocs'] as $pt_n ) : ?>
					<tr><td><?php echo esc_html( (string) $pt_n[2] ); ?></td><td class="mono"><?php echo esc_html( sprintf( '%s (NOC %s)', (string) $pt_n[1], (string) $pt_n[0] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_n[3] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_n[4] ) ); ?></td></tr>
				<?php endforeach; ?></tbody>
			</table>
		</div>
		<?php if ( (int) ( $pt_e['noc_count'] ?? 0 ) > count( (array) $pt_e['nocs'] ) ) : ?><p class="pt-cty-note"><?php echo esc_html( sprintf( __( 'The %1$d occupations with the most positions, of %2$d.', 'publictech-terminal' ), count( (array) $pt_e['nocs'] ), (int) $pt_e['noc_count'] ) ); ?></p><?php endif; ?>
		<p class="pt-cty-note"><?php esc_html_e( 'ESDC used the 2011 occupation codes until 2022 and the 2021 codes from 2023. Some early files give no occupation.', 'publictech-terminal' ); ?></p></div>
	</div>
	<?php endif; ?>

	<div class="panel corner" id="lmia-employer-places" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php echo esc_html( $pt_fsa ? __( 'Postal areas', 'publictech-terminal' ) : __( 'Locations', 'publictech-terminal' ) ); ?></h3><span class="meta"><?php esc_html_e( 'AS PUBLISHED BY ESDC', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<?php if ( $pt_fsa ) : ?><p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'This business is in a person\'s name, or has not been checked yet, so only the postal area (the first 3 characters of the postal code) is shown, not the address.', 'publictech-terminal' ); ?></p><?php endif; ?>
			<div class="pt-cty-scroll" style="max-height:520px">
			<table class="pt-cty-table compact">
				<thead><tr>
					<th><?php esc_html_e( 'Place', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Province', 'publictech-terminal' ); ?></th>
					<th><?php echo esc_html( $pt_fsa ? __( 'Postal area', 'publictech-terminal' ) : __( 'Postal code', 'publictech-terminal' ) ); ?></th>
					<th><?php esc_html_e( 'Riding', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Refused', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'First and last list', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody><?php foreach ( (array) ( $pt_e['locations'] ?? [] ) as $pt_l ) :
					$pt_pc  = (string) $pt_l[2];
					$pt_pcs = 6 === strlen( $pt_pc ) ? substr( $pt_pc, 0, 3 ) . ' ' . substr( $pt_pc, 3 ) : $pt_pc;
					$pt_rn  = $pt_l[7] ? ( $pt_names[ (string) $pt_l[7] ] ?? null ) : null;
					?>
					<tr><td><?php echo esc_html( '' !== (string) $pt_l[1] ? (string) $pt_l[1] : '-' ); ?></td><td class="mono"><?php echo esc_html( 'XX' === $pt_l[0] ? __( 'Outside Canada', 'publictech-terminal' ) : (string) $pt_l[0] ); ?></td>
					<td class="mono"><?php echo esc_html( '' !== $pt_pcs ? $pt_pcs : '-' ); ?></td>
					<td><?php if ( $pt_rn ) : ?><a href="<?php echo esc_url( Lmia_Pages::riding_url( (string) $pt_l[7], (string) $pt_rn[1] ) ); ?>"><?php echo esc_html( (string) $pt_rn[0] ); ?></a><?php else : ?>-<?php endif; ?></td>
					<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_l[3] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_l[4] ) ); ?></td>
					<td class="mono"><?php echo esc_html( $pt_l[5] === $pt_l[6] ? pt_lmia_period( (string) $pt_l[5] ) : pt_lmia_period( (string) $pt_l[5] ) . ' to ' . pt_lmia_period( (string) $pt_l[6] ) ); ?></td></tr>
				<?php endforeach; ?></tbody>
			</table>
			</div>
			<?php if ( (int) ( $pt_e['location_count'] ?? 0 ) > count( (array) ( $pt_e['locations'] ?? [] ) ) ) : ?><p class="pt-cty-note"><?php echo esc_html( sprintf( __( 'The %1$d places with the most positions, of %2$d.', 'publictech-terminal' ), count( (array) $pt_e['locations'] ), (int) $pt_e['location_count'] ) ); ?></p><?php endif; ?>
			<p class="pt-cty-note"><?php esc_html_e( 'The address ESDC published can be a head office rather than the workplace.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<?php $pt_names = (array) ( $pt_nreg['names'] ?? [] ); $pt_reg = (array) ( $pt_nreg['registry'] ?? [] ); ?>
	<?php if ( $pt_names ) : ?>
	<div class="panel corner" id="lmia-employer-names" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Names as ESDC listed them, and registry records', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'OPEN REGISTRIES', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'Each name below is written exactly as in ESDC\'s lists, split where ESDC wrote "o/a" (operating as) or a similar word. Registry records are companies in open government registries with the same name: Corporations Canada (federal corporations) and, for names listed in British Columbia, OrgBook BC. A registry record shows who holds that name in the registry. It does not say which company applied for an LMIA, and several companies can share a name.', 'publictech-terminal' ); ?></p>
			<?php foreach ( $pt_names as $pt_nm ) : ?>
				<div class="pt-lmia-name">
					<div><strong><?php echo esc_html( (string) $pt_nm['listed_name'] ); ?></strong> <span class="pt-cty-sub"><?php echo esc_html( sprintf( _n( '%1$s row, %2$s, %3$s', '%1$s rows, %2$s, %3$s', (int) $pt_nm['source_rows'], 'publictech-terminal' ), pt_lmia_n( $pt_nm['source_rows'] ), $pt_nm['first_year'] === $pt_nm['last_year'] ? (string) $pt_nm['first_year'] : $pt_nm['first_year'] . ' to ' . $pt_nm['last_year'], str_replace( ',', ', ', (string) $pt_nm['provinces'] ) ) ); ?></span></div>
					<?php
					$pt_parts = [ [ __( 'Name as listed', 'publictech-terminal' ), (string) $pt_nm['legal_part'], (string) $pt_nm['legal_key'] ] ];
					if ( '' !== (string) $pt_nm['operating_part'] ) {
						$pt_parts = [ [ __( 'First name ESDC gave', 'publictech-terminal' ), (string) $pt_nm['legal_part'], (string) $pt_nm['legal_key'] ], [ __( 'Name after "operating as"', 'publictech-terminal' ), (string) $pt_nm['operating_part'], (string) $pt_nm['operating_key'] ] ];
					}
					foreach ( $pt_parts as $pt_p ) :
						$pt_rr = (array) ( $pt_reg[ $pt_p[2] ] ?? [] );
						?>
						<div class="pt-lmia-part"><span class="pt-cty-sub"><?php echo esc_html( $pt_p[0] ); ?>:</span> <?php echo esc_html( $pt_p[1] ); ?>
						<?php if ( empty( $pt_nreg['checked'] ) ) : ?>
							<div class="pt-cty-sub"><?php esc_html_e( 'Not looked up in a registry: sole proprietor, or not checked yet.', 'publictech-terminal' ); ?></div>
						<?php elseif ( $pt_multi && $pt_p[2] === (string) ( $pt_nreg['group_key'] ?? '' ) ) : ?>
							<div class="pt-cty-sub"><?php esc_html_e( 'Not looked up: this is the brand name the page is grouped under, which several businesses may use. Registry companies with this name, such as the brand\'s owner, are not shown, because they may not be the business that applied.', 'publictech-terminal' ); ?></div>
						<?php elseif ( ! $pt_rr ) : ?>
							<div class="pt-cty-sub"><?php esc_html_e( 'No open registry record found.', 'publictech-terminal' ); ?></div>
						<?php else : foreach ( $pt_rr as $pt_g ) : ?>
							<div class="pt-lmia-reg"><?php echo esc_html( 'corpcan' === $pt_g['source'] ? __( 'Registry record (Corporations Canada):', 'publictech-terminal' ) : __( 'Registry record (OrgBook BC):', 'publictech-terminal' ) ); ?>
								<a href="<?php echo esc_url( (string) $pt_g['url'] ); ?>" rel="noopener"><?php echo esc_html( (string) $pt_g['name'] ); ?></a>,
								<?php echo esc_html( 'corpcan' === $pt_g['source'] ? sprintf( __( 'corporation number %s', 'publictech-terminal' ), (string) $pt_g['record_id'] ) : sprintf( __( 'registration %s', 'publictech-terminal' ), (string) $pt_g['record_id'] ) ); ?>,
								<?php echo esc_html( trim( (string) $pt_g['status'] . ( '' !== (string) $pt_g['status_detail'] ? ' (' . $pt_g['status_detail'] . ')' : '' ) ) ); ?><?php if ( ! empty( $pt_g['registered_date'] ) ) : ?>, <?php echo esc_html( sprintf( 'corpcan' === $pt_g['source'] ? __( 'incorporated or amalgamated %s', 'publictech-terminal' ) : __( 'registered %s', 'publictech-terminal' ), (string) $pt_g['registered_date'] ) ); ?><?php endif; ?><?php if ( '' !== (string) $pt_g['office_city'] ) : ?>, <?php echo esc_html( sprintf( __( 'registered office %1$s, %2$s', 'publictech-terminal' ), (string) $pt_g['office_city'], (string) $pt_g['office_province'] ) ); ?><?php endif; ?>
								<span class="pt-cty-sub">(<?php echo esc_html( 'exact' === $pt_g['match_type'] ? __( 'exact name match', 'publictech-terminal' ) : __( 'same name once capitals, accents, punctuation and legal endings are removed', 'publictech-terminal' ) ); ?>; <?php echo esc_html( sprintf( __( 'retrieved %s', 'publictech-terminal' ), substr( (string) $pt_g['fetched_at'], 0, 10 ) ) ); ?>)</span>
							</div>
						<?php endforeach; endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Registries: Corporations Canada, Federal Corporations (Open Government Licence - Canada); OrgBook BC (Open Government Licence - British Columbia). Directors are not shown: they are not in the open files. Other provinces\' company registries are not open data, so a company incorporated in Ontario, Alberta or another province shows no record here. Quebec\'s enterprise register is not used: its open data licence does not allow this use.', 'publictech-terminal' ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( $pt_recs ) : ?>
	<div class="panel corner" id="lmia-employer-records" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Records in ESDC\'s lists', 'publictech-terminal' ); ?></h3><span class="meta"><?php echo esc_html( sprintf( __( '%s ROWS', 'publictech-terminal' ), pt_lmia_n( count( $pt_recs ) ) ) ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php echo esc_html( $pt_fsa ? __( 'Every row ESDC published under this name, newest first. Only the postal area is shown, not the address.', 'publictech-terminal' ) : __( 'Every row ESDC published under this name, newest first, with the name and address exactly as ESDC wrote them.', 'publictech-terminal' ) ); ?></p>
			<div class="pt-imm-controls">
				<input type="search" class="pt-cty-filter" data-pt-filter="#ptLmiaRecs" placeholder="<?php esc_attr_e( 'Filter rows', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter rows', 'publictech-terminal' ); ?>">
				<button type="button" class="pt-cty-tag pt-imm-csv" data-pt-lmia-csv="#ptLmiaRecs"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button>
			</div>
			<div class="pt-cty-scroll" style="max-height:560px">
			<table class="pt-cty-table compact" id="ptLmiaRecs">
				<thead><tr>
					<th><?php esc_html_e( 'Period', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Decision', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Name as listed', 'publictech-terminal' ); ?></th><th><?php echo esc_html( $pt_fsa ? __( 'Place and postal area', 'publictech-terminal' ) : __( 'Address as listed', 'publictech-terminal' ) ); ?></th>
					<th><?php esc_html_e( 'Stream', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Occupation', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Positions', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pt_recs as $pt_r ) :
					$pt_per  = pt_lmia_period( 0 === (int) $pt_r['quarter'] ? (string) $pt_r['year'] : ( 2 === (int) $pt_r['span_quarters'] ? $pt_r['year'] . 'H1' : $pt_r['year'] . 'Q' . $pt_r['quarter'] ) );
					$pt_addr = $pt_fsa ? trim( (string) $pt_r['city'] . ', ' . $pt_r['province'] . ( $pt_r['fsa'] ? ' ' . $pt_r['fsa'] : '' ), ', ' ) : ( '' !== (string) $pt_r['address_raw'] ? (string) $pt_r['address_raw'] : trim( $pt_r['city'] . ', ' . $pt_r['province'], ', ' ) );
					$pt_st   = null === $pt_r['stream'] ? 'na' : ( [ 'High Wage' => 'hw', 'Low Wage' => 'lw', 'Primary Agriculture' => 'ag', 'Global Talent' => 'gt', 'Permanent Resident only' => 'pr' ][ (string) $pt_r['stream'] ] ?? 'ot' );
					?>
					<tr data-name="<?php echo esc_attr( mb_strtolower( $pt_r['employer_raw'] . ' ' . $pt_addr . ' ' . $pt_r['noc_title'] . ' ' . $pt_per ) ); ?>">
						<td class="mono"><?php echo esc_html( $pt_per ); ?></td>
						<td><?php echo esc_html( 'positive' === $pt_r['outcome'] ? __( 'Approved', 'publictech-terminal' ) : __( 'Refused', 'publictech-terminal' ) ); ?></td>
						<td><?php echo esc_html( (string) $pt_r['employer_raw'] ); ?></td>
						<td><?php echo esc_html( $pt_r['foreign_address'] ? $pt_addr . ' (' . __( 'outside Canada', 'publictech-terminal' ) . ')' : $pt_addr ); ?></td>
						<td><?php echo esc_html( pt_lmia_stream( $pt_st ) ); ?></td>
						<td><?php echo esc_html( $pt_r['noc_code'] ? $pt_r['noc_code'] . ' ' . $pt_r['noc_title'] : '-' ); ?></td>
						<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_r['positions'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<?php if ( count( $pt_recs ) >= 1000 ) : ?><p class="pt-cty-note"><?php esc_html_e( 'The 1,000 newest rows are shown.', 'publictech-terminal' ); ?></p><?php endif; ?>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive and Negative LMIA Employers Lists (Open Government Licence - Canada)', 'publictech-terminal' ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( $pt_also ) : ?>
	<div class="panel corner" id="lmia-employer-also" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Also appears in', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'NAME MATCHES', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
				<?php foreach ( $pt_also as $pt_a ) : ?>
					<li><?php if ( ! empty( $pt_a['url'] ) ) : ?><a href="<?php echo esc_url( (string) $pt_a['url'] ); ?>"><?php echo esc_html( (string) $pt_a['text'] ); ?></a><?php else : ?><?php echo esc_html( (string) $pt_a['text'] ); ?><?php endif; ?>
					<span class="pt-cty-sub">(<?php echo esc_html( (string) $pt_a['how'] ); ?>)</span></li>
				<?php endforeach; ?>
			</ul>
			<p class="pt-cty-note"><?php esc_html_e( 'These are matches on the name only. An organisation with the same name may not be the same organisation.', 'publictech-terminal' ); ?><?php if ( $pt_multi ) : ?> <?php esc_html_e( 'This name may be used by several separate businesses, so a match says nothing about which of them, or whether any of them, is the organisation listed there.', 'publictech-terminal' ); ?><?php endif; ?></p>
		</div>
	</div>
	<?php endif; ?>

	<p class="pt-cty-note" style="margin:0 0 14px"><a href="<?php echo esc_url( $pt_lmia_mail, [ 'mailto' ] ); ?>"><?php esc_html_e( 'Report an error on this page', 'publictech-terminal' ); ?></a> · <a href="<?php echo esc_url( Lmia_Pages::map_url() ); ?>"><?php esc_html_e( 'Back to the map', 'publictech-terminal' ); ?></a></p>

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-notes.php'; ?>
</section>
</main>

<script id="ptLmiaData" type="application/json"><?php
echo wp_json_encode( [
	'page'      => 'employer',
	'years'     => $pt_years,
	'fullYears' => $pt_full,
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
