<?php
/**
 * Foreign worker approvals (LMIA) in one federal riding (2023 boundaries): by year and stream, the rate per 1,000
 * residents against Canada, the employers and occupations with the most approved positions.
 *
 * Routed by \PublicTech\Core\Lmia_Pages (/foreign-workers/riding/{number}-{slug}/). Every figure comes from the
 * 'riding:<number>' payload in grantconts.lmia_report (database/lmia, run.py aggregate).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Lmia_Pages;

require_once PUBLICTECH_TERMINAL_DIR . 'parts/lmia-lib.php';

$pt_lp   = Lmia_Pages::instance();
$pt_r    = $pt_lp->riding( Lmia_Pages::riding_number() ) ?? [];
$pt_s    = $pt_lp->summary() ?? [];
$pt_yrs  = array_map( 'intval', (array) ( $pt_r['years'] ?? [] ) );
$pt_full = array_map( 'intval', (array) ( $pt_r['full_years'] ?? [] ) );
$pt_by   = (array) ( $pt_r['by_year'] ?? [] );
$pt_pop  = (int) ( $pt_r['pop'] ?? 0 );
$pt_cpop = (int) ( $pt_r['canada_pop'] ?? 0 );
$pt_cby  = (array) ( $pt_r['canada_by_year'] ?? [] );
$pt_ly   = $pt_full ? max( $pt_full ) : 0;
$pt_lyv  = (array) ( $pt_by[ (string) $pt_ly ] ?? [ 0, 0, 0, 0 ] );
$pt_rate = static fn( $n, $pop ) => $pop ? $n * 1000 / $pop : null;
$pt_name = (string) ( $pt_r['name'] ?? '' );
$pt_url  = Lmia_Pages::riding_url( (string) $pt_r['fed'], (string) $pt_r['slug'] );

$pt_lmia_crumb = [ [ __( 'Immigration', 'publictech-terminal' ), home_url( '/immigration/' ) ], [ __( 'Foreign worker approvals', 'publictech-terminal' ), Lmia_Pages::map_url() ], [ pt_lmia_prov( (string) $pt_r['prov'] ), null ] ];
$pt_lmia_title = $pt_name;
$pt_lmia_lede  = sprintf(
	__( 'Positions that employers in %1$s were approved or refused to fill with temporary foreign workers, from ESDC\'s Labour Market Impact Assessment (LMIA) lists, 2014 to %2$s. Employers are placed in the riding by the postal code ESDC published. An approval is permission to hire, not a count of workers who arrived.', 'publictech-terminal' ),
	$pt_name, pt_lmia_period( (string) ( $pt_s['latest_period'] ?? '' ) )
);
$pt_lmia_asof  = sprintf( __( 'FEDERAL RIDING %1$s · 2021 POPULATION %2$s · BUILT %3$s', 'publictech-terminal' ), (string) $pt_r['fed'], pt_lmia_n( $pt_pop ), substr( (string) ( $pt_r['generated_at'] ?? '' ), 0, 10 ) );
$pt_lmia_s     = $pt_s;
$pt_lmia_mail  = Lmia_Pages::mailto( sprintf( 'LMIA riding %1$s %2$s: correction', (string) $pt_r['fed'], $pt_name ), "Page: $pt_url\n\nWhat is wrong:\n" );

require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-assets.php';
get_header();
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-lmia" data-pt-view="lmia-riding">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner">
			<div class="lab"><?php echo esc_html( sprintf( __( 'Positions approved, %d', 'publictech-terminal' ), $pt_ly ) ); ?></div>
			<div class="val"><?php echo esc_html( pt_lmia_n( $pt_lyv[0] ?? 0 ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( sprintf( __( '%s since 2014', 'publictech-terminal' ), pt_lmia_n( $pt_r['approved'] ?? 0 ) ) ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php echo esc_html( sprintf( __( 'Per 1,000 residents, %d', 'publictech-terminal' ), $pt_ly ) ); ?></div>
			<div class="val"><?php echo esc_html( pt_lmia_rate( $pt_rate( (int) ( $pt_lyv[0] ?? 0 ), $pt_pop ) ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( sprintf( __( 'Canada: %s', 'publictech-terminal' ), pt_lmia_rate( $pt_rate( (int) ( $pt_cby[ (string) $pt_ly ] ?? 0 ), $pt_cpop ) ) ) ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php echo esc_html( sprintf( __( 'Positions refused, %d', 'publictech-terminal' ), $pt_ly ) ); ?></div>
			<div class="val"><?php echo esc_html( pt_lmia_n( $pt_lyv[1] ?? 0 ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( sprintf( __( '%s since 2014', 'publictech-terminal' ), pt_lmia_n( $pt_r['refused'] ?? 0 ) ) ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php echo esc_html( sprintf( __( 'Employers approved, %d', 'publictech-terminal' ), $pt_ly ) ); ?></div>
			<div class="val"><?php echo esc_html( pt_lmia_n( $pt_lyv[2] ?? 0 ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( sprintf( __( '%s employers since 2014', 'publictech-terminal' ), pt_lmia_n( $pt_r['employer_count'] ?? 0 ) ) ); ?></div>
		</div>
	</div>

	<div class="panel corner" id="lmia-riding-years" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Approved positions by year and stream', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'POSITIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="chart-host" id="ptLmiaRidYears" style="height:300px"></div>
			<div id="ptLmiaRidYearsKey" class="pt-imm-legend"></div>
			<?php if ( $pt_yrs && ! in_array( max( $pt_yrs ), $pt_full, true ) ) : ?><p class="pt-cty-note"><?php echo esc_html( sprintf( __( '%d is part of a year: the lists published so far.', 'publictech-terminal' ), max( $pt_yrs ) ) ); ?></p><?php endif; ?>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive LMIA Employers Lists', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="lmia-riding-rate" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php echo esc_html( sprintf( __( 'Approved positions per 1,000 residents: %s and Canada', 'publictech-terminal' ), $pt_name ) ); ?></h3><span class="meta"><?php esc_html_e( 'PER 1,000 RESIDENTS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="chart-host" id="ptLmiaRidRate" style="height:260px"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'Both use 2021 census population. Canada counts approved positions that could be placed in a riding.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive LMIA Employers Lists; 2023 Representation Order', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="lmia-riding-table" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'By year', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'POSITIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-imm-controls"><button type="button" class="pt-cty-tag pt-imm-csv" data-pt-lmia-csv="#ptLmiaRidTable"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button></div>
			<div class="pt-cty-scroll">
			<table class="pt-cty-table compact" id="ptLmiaRidTable">
				<thead><tr>
					<th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved positions', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Refused positions', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Employers approved', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Employers refused', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Per 1,000 residents', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Canada per 1,000', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( array_reverse( $pt_yrs ) as $pt_y ) : $pt_v = (array) ( $pt_by[ (string) $pt_y ] ?? [ 0, 0, 0, 0 ] ); ?>
					<tr><td class="mono"><?php echo esc_html( pt_lmia_year( $pt_y, $pt_full ) ); ?></td>
					<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_v[0] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_v[1] ) ); ?></td>
					<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_v[2] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_v[3] ) ); ?></td>
					<td class="mono"><?php echo esc_html( pt_lmia_rate( $pt_rate( (int) $pt_v[0], $pt_pop ) ) ); ?></td>
					<td class="mono"><?php echo esc_html( pt_lmia_rate( $pt_rate( (int) ( $pt_cby[ (string) $pt_y ] ?? 0 ), $pt_cpop ) ) ); ?></td></tr>
				<?php endforeach; ?>
					<tr class="pt-lmia-total"><td><?php esc_html_e( 'All years', 'publictech-terminal' ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_r['approved'] ?? 0 ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_r['refused'] ?? 0 ) ); ?></td>
					<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_r['approved_employers'] ?? 0 ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_r['refused_employers'] ?? 0 ) ); ?></td><td></td><td></td></tr>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'An employer is counted once per year however many approvals it had. Refusals for April to June 2021 are missing: ESDC\'s file for that quarter is a copy of the April to June 2020 file, so it was not counted.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive and Negative LMIA Employers Lists', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<?php
	$pt_byst = (array) ( $pt_r['by_stream'] ?? [] );
	if ( $pt_byst ) :
		uasort( $pt_byst, static fn( $a, $b ) => $b[0] <=> $a[0] );
		?>
	<div class="panel corner" id="lmia-riding-streams" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'By stream, all years', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'POSITIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd"><div class="pt-cty-scroll">
			<table class="pt-cty-table compact">
				<thead><tr><th><?php esc_html_e( 'Stream', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved positions', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Refused positions', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Employers approved', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody><?php foreach ( $pt_byst as $pt_k => $pt_v ) : ?>
					<tr><td><?php echo esc_html( pt_lmia_stream( (string) $pt_k ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_v[0] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_v[1] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_v[2] ) ); ?></td></tr>
				<?php endforeach; ?></tbody>
			</table>
		</div></div>
	</div>
	<?php endif; ?>

	<div class="pt-cty-two" style="margin-bottom:14px">
		<div class="panel corner" id="lmia-riding-employers">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Employers with the most approved positions, all years', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'POSITIONS', 'publictech-terminal' ); ?></span></div>
			<div class="bd"><div class="pt-cty-scroll" style="max-height:520px">
				<table class="pt-cty-table compact">
					<thead><tr><th><?php esc_html_e( 'Employer', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Refused', 'publictech-terminal' ); ?></th></tr></thead>
					<tbody><?php foreach ( (array) ( $pt_r['top_employers'] ?? [] ) as $pt_e ) : ?>
						<tr><td><a href="<?php echo esc_url( Lmia_Pages::employer_url( (int) $pt_e[0], (string) ( $pt_e[5] ?? '' ) ) ); ?>"><?php echo esc_html( (string) $pt_e[1] ); ?></a></td>
						<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_e[3] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_e[4] ) ); ?></td></tr>
					<?php endforeach; ?></tbody>
				</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Positions at the employer\'s addresses in this riding only. An employer\'s page has all its locations.', 'publictech-terminal' ); ?></p></div>
		</div>
		<div class="panel corner" id="lmia-riding-nocs">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Occupations with the most approved positions, all years', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'NOC', 'publictech-terminal' ); ?></span></div>
			<div class="bd"><div class="pt-cty-scroll" style="max-height:520px">
				<table class="pt-cty-table compact">
					<thead><tr><th><?php esc_html_e( 'Occupation', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Code', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved', 'publictech-terminal' ); ?></th></tr></thead>
					<tbody><?php foreach ( (array) ( $pt_r['top_nocs'] ?? [] ) as $pt_n ) : ?>
						<tr><td><?php echo esc_html( (string) $pt_n[2] ); ?></td><td class="mono"><?php echo esc_html( sprintf( '%s (NOC %s)', (string) $pt_n[1], (string) $pt_n[0] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_n[3] ) ); ?></td></tr>
					<?php endforeach; ?></tbody>
				</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'ESDC used the 2011 occupation codes (NOC 2011) until 2022 and the 2021 codes from 2023, so the same job can appear twice, once under each code.', 'publictech-terminal' ); ?></p></div>
		</div>
	</div>

	<p class="pt-cty-note" style="margin:0 0 14px"><a href="<?php echo esc_url( add_query_arg( 'riding', (string) $pt_r['fed'], Lmia_Pages::map_url() ) ); ?>"><?php esc_html_e( 'See this riding on the map', 'publictech-terminal' ); ?></a> · <a href="<?php echo esc_url( $pt_lmia_mail, [ 'mailto' ] ); ?>"><?php esc_html_e( 'Report an error on this page', 'publictech-terminal' ); ?></a></p>

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-notes.php'; ?>
</section>
</main>

<script id="ptLmiaData" type="application/json"><?php
echo wp_json_encode( [
	'page'      => 'riding',
	'years'     => $pt_yrs,
	'fullYears' => $pt_full,
	'byYear'    => $pt_by,
	'byYS'      => (array) ( $pt_r['by_year_stream'] ?? [] ),
	'pop'       => $pt_pop,
	'canada'    => $pt_cby,
	'canadaPop' => $pt_cpop,
	'name'      => $pt_name,
	'streams'   => array_map( 'pt_lmia_stream', array_combine( [ 'hw', 'lw', 'ag', 'gt', 'pr', 'na', 'ot' ], [ 'hw', 'lw', 'ag', 'gt', 'pr', 'na', 'ot' ] ) ),
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
