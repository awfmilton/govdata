<?php
/**
 * Foreign worker approvals (LMIA): map of approved and refused positions by riding and employer, employer search,
 * Canada and provinces by period, the riding table, and notes.
 *
 * Routed by \PublicTech\Core\Lmia_Pages (/foreign-workers/). Figures come from grantconts.lmia_report ('summary',
 * 'ridings'), built by database/lmia (run.py aggregate). The map (MapLibre GL + PMTiles) and the table are redrawn in
 * the browser by assets/js/lmia.js when the year, stream or measure changes; the table is rendered here first, for
 * readers without JavaScript and for search engines.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Lmia_Pages;

require_once PUBLICTECH_TERMINAL_DIR . 'parts/lmia-lib.php';

$pt_lp   = Lmia_Pages::instance();
$pt_s    = $pt_lp->summary() ?? [];
$pt_rd   = $pt_lp->ridings() ?? [];
$pt_yrs  = array_map( 'intval', (array) ( $pt_s['years'] ?? [] ) );
$pt_full = array_map( 'intval', (array) ( $pt_s['full_years'] ?? [] ) );
$pt_ydef = $pt_full ? max( $pt_full ) : 0;
$pt_tiles = Lmia_Pages::tiles();
$pt_ca   = (array) ( $pt_s['by_period']['CA'] ?? [] );
$pt_xx   = (array) ( $pt_s['by_period']['XX'] ?? [] );
$pt_cay  = (array) ( $pt_ca[ (string) $pt_ydef ] ?? [] );
$pt_cpop = (int) ( $pt_s['canada']['population_2021'] ?? 0 );
$pt_inr  = (array) ( $pt_s['canada']['in_ridings'] ?? [] );
$pt_latest = (string) ( $pt_s['latest_period'] ?? '' );

// Riding rows for the default year (index of the year in [0, years...]).
$pt_yi   = array_search( $pt_ydef, array_merge( [ 0 ], $pt_yrs ), true );
$pt_rows = [];
foreach ( $pt_rd as $pt_f => $pt_r ) {
	$pt_a = (int) ( $pt_r['v']['all'][0][ $pt_yi ] ?? 0 );
	$pt_x = (int) ( $pt_r['v']['all'][1][ $pt_yi ] ?? 0 );
	$pt_rows[] = [ (string) $pt_f, (string) $pt_r['name'], (string) $pt_r['prov'], $pt_a, $pt_r['pop'] ? $pt_a * 1000 / $pt_r['pop'] : null, $pt_x, (int) ( $pt_r['e'][ $pt_yi ] ?? 0 ), (string) $pt_r['slug'] ];
}
usort( $pt_rows, static fn( $a, $b ) => ( $b[4] <=> $a[4] ) ?: strcmp( $a[1], $b[1] ) );

$pt_lmia_map   = true;
$pt_lmia_crumb = [ [ __( 'Immigration', 'publictech-terminal' ), home_url( '/immigration/' ) ], [ __( 'Foreign worker approvals', 'publictech-terminal' ), null ] ];
$pt_lmia_title = __( 'Foreign worker approvals (LMIA)', 'publictech-terminal' );
$pt_lmia_lede  = __( 'Before most employers in Canada can hire a temporary foreign worker, they need an approval from Employment and Social Development Canada (ESDC), called a Labour Market Impact Assessment (LMIA). ESDC publishes the employers it approved and refused every quarter. This map shows those lists by federal riding and by employer. The numbers are positions an employer may fill, not workers who arrived.', 'publictech-terminal' );
$pt_lmia_asof  = $pt_s ? sprintf( __( 'ESDC EMPLOYER LISTS 2014 TO %1$s · BUILT %2$s', 'publictech-terminal' ), strtoupper( pt_lmia_period( $pt_latest ) ), substr( (string) $pt_s['generated_at'], 0, 10 ) ) : '';
$pt_lmia_s     = $pt_s;
$pt_lmia_mail  = Lmia_Pages::mailto( 'Foreign worker approvals map: correction' );

require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-assets.php';
get_header();
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-lmia" data-pt-view="lmia-map">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<?php if ( ! $pt_s ) : ?>
		<div class="panel corner"><div class="hd"><h3>◇ <?php esc_html_e( 'Figures being compiled', 'publictech-terminal' ); ?></h3></div>
		<div class="bd pt-cty-note"><?php esc_html_e( 'These figures are rebuilt from ESDC\'s lists whenever they change. Please check back shortly.', 'publictech-terminal' ); ?></div></div>
	<?php else : ?>

	<div class="kpis" style="margin-bottom:14px" id="ptLmiaKpis">
		<div class="kpi corner">
			<div class="lab" data-k="lab-a"><?php echo esc_html( sprintf( __( 'Positions approved, %d', 'publictech-terminal' ), $pt_ydef ) ); ?></div>
			<div class="val" data-k="a"><?php echo esc_html( pt_lmia_n( $pt_cay[0] ?? 0 ) ); ?></div>
			<div class="delta dim" data-k="a-sub"><?php esc_html_e( 'Canada, all streams', 'publictech-terminal' ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab" data-k="lab-r"><?php echo esc_html( sprintf( __( 'Positions refused, %d', 'publictech-terminal' ), $pt_ydef ) ); ?></div>
			<div class="val" data-k="r"><?php echo esc_html( pt_lmia_n( $pt_cay[1] ?? 0 ) ); ?></div>
			<div class="delta dim" data-k="r-sub"><?php esc_html_e( 'Canada, all streams', 'publictech-terminal' ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab" data-k="lab-e"><?php echo esc_html( sprintf( __( 'Employers approved, %d', 'publictech-terminal' ), $pt_ydef ) ); ?></div>
			<div class="val" data-k="e"><?php echo esc_html( pt_lmia_n( $pt_cay[2] ?? 0 ) ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'with at least one approval', 'publictech-terminal' ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab" data-k="lab-p"><?php echo esc_html( sprintf( __( 'Per 1,000 residents, %d', 'publictech-terminal' ), $pt_ydef ) ); ?></div>
			<div class="val" data-k="p"><?php echo esc_html( $pt_cpop ? pt_lmia_rate( (int) ( $pt_inr[ (string) $pt_ydef ] ?? 0 ) * 1000 / $pt_cpop ) : '-' ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'approved positions placed in a riding', 'publictech-terminal' ); ?></div>
		</div>
	</div>

	<div class="panel corner" id="lmia-map" style="margin-bottom:14px" data-pt-share="off">
		<div class="hd"><h3>◇ <span id="ptLmiaMapTitle"><?php echo esc_html( sprintf( __( 'Approved positions per 1,000 residents by riding, %d', 'publictech-terminal' ), $pt_ydef ) ); ?></span></h3><span class="meta"><?php esc_html_e( '2023 RIDINGS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-imm-controls pt-lmia-controls">
				<label class="pt-imm-ctl"><span class="pt-cty-sub"><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></span>
					<select id="ptLmiaYear" class="pt-cty-filter pt-imm-select">
						<option value="0"><?php esc_html_e( 'All years', 'publictech-terminal' ); ?></option>
						<?php foreach ( array_reverse( $pt_yrs ) as $pt_y ) : ?><option value="<?php echo (int) $pt_y; ?>"<?php selected( $pt_y, $pt_ydef ); ?>><?php echo esc_html( pt_lmia_year( $pt_y, $pt_full ) ); ?></option><?php endforeach; ?>
					</select></label>
				<label class="pt-imm-ctl"><span class="pt-cty-sub"><?php esc_html_e( 'Stream', 'publictech-terminal' ); ?></span>
					<select id="ptLmiaStream" class="pt-cty-filter pt-imm-select">
						<?php foreach ( [ 'all', 'hw', 'lw', 'ag', 'gt', 'pr', 'na' ] as $pt_k ) : ?><option value="<?php echo esc_attr( $pt_k ); ?>"><?php echo esc_html( pt_lmia_stream( $pt_k ) ); ?></option><?php endforeach; ?>
					</select></label>
				<div class="pt-cty-toggle mono" role="group" aria-label="<?php esc_attr_e( 'Decision', 'publictech-terminal' ); ?>">
					<button type="button" data-pt-lmia-m="a" class="on" aria-pressed="true"><?php esc_html_e( 'Approved', 'publictech-terminal' ); ?></button>
					<button type="button" data-pt-lmia-m="r" aria-pressed="false"><?php esc_html_e( 'Refused', 'publictech-terminal' ); ?></button>
				</div>
				<div class="pt-cty-toggle mono" role="group" aria-label="<?php esc_attr_e( 'Riding shading', 'publictech-terminal' ); ?>">
					<button type="button" data-pt-lmia-u="rate" class="on" aria-pressed="true"><?php esc_html_e( 'Per 1,000 residents', 'publictech-terminal' ); ?></button>
					<button type="button" data-pt-lmia-u="n" aria-pressed="false"><?php esc_html_e( 'Positions', 'publictech-terminal' ); ?></button>
				</div>
			</div>
			<div class="pt-imm-controls pt-lmia-controls">
				<label class="pt-lmia-check"><input type="checkbox" id="ptLmiaShowRid" checked> <?php esc_html_e( 'Ridings', 'publictech-terminal' ); ?></label>
				<label class="pt-lmia-check"><input type="checkbox" id="ptLmiaShowEmp" checked> <?php esc_html_e( 'Employers', 'publictech-terminal' ); ?></label>
				<div class="pt-lmia-search" role="search">
					<label for="ptLmiaQ" class="screen-reader-text"><?php esc_html_e( 'Find an employer', 'publictech-terminal' ); ?></label>
					<input type="search" id="ptLmiaQ" class="pt-cty-filter" placeholder="<?php esc_attr_e( 'Find an employer by name', 'publictech-terminal' ); ?>" autocomplete="off" aria-controls="ptLmiaHits">
					<ul id="ptLmiaHits" class="pt-lmia-hits" role="listbox" hidden></ul>
				</div>
			</div>
			<div class="pt-lmia-mapwrap">
				<div id="ptLmiaMap" class="pt-lmia-map" aria-label="<?php esc_attr_e( 'Map of foreign worker approvals by riding and employer', 'publictech-terminal' ); ?>" role="region">
					<noscript><p class="pt-cty-note" style="padding:12px"><?php esc_html_e( 'The map needs JavaScript. The table below has the same figures by riding.', 'publictech-terminal' ); ?></p></noscript>
				</div>
				<aside id="ptLmiaPanel" class="pt-lmia-panel" hidden aria-live="polite">
					<button type="button" class="pt-lmia-close" aria-label="<?php esc_attr_e( 'Close', 'publictech-terminal' ); ?>">×</button>
					<div id="ptLmiaPanelBody"></div>
				</aside>
				<div id="ptLmiaLegend" class="pt-lmia-legend mono"></div>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Click a riding for its figures, or a dot for the employers at that place. A dot\'s size shows the positions for the year, stream and decision chosen above. Sole proprietors are placed at the centre of their postal area.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive and Negative LMIA Employers Lists; Elections Canada 2023 ridings; base map Protomaps, © OpenStreetMap contributors', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="lmia-canada" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Canada: positions approved and refused by period', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'POSITIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'Each bar is one ESDC file: a year for 2014 to 2016, January to June for 2017, then quarters. Bars are not all the same length of time.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls">
				<label class="pt-imm-ctl"><span class="pt-cty-sub"><?php esc_html_e( 'Area', 'publictech-terminal' ); ?></span>
					<select id="ptLmiaArea" class="pt-cty-filter pt-imm-select">
						<option value="CA"><?php esc_html_e( 'Canada', 'publictech-terminal' ); ?></option>
						<?php foreach ( (array) $pt_s['provinces'] as $pt_p ) : ?><option value="<?php echo esc_attr( (string) $pt_p ); ?>"><?php echo esc_html( pt_lmia_prov( (string) $pt_p ) ); ?></option><?php endforeach; ?>
						<option value="XX"><?php esc_html_e( 'Employers outside Canada', 'publictech-terminal' ); ?></option>
					</select></label>
			</div>
			<div class="chart-host" id="ptLmiaPeriods" style="height:300px"></div>
			<div id="ptLmiaPeriodsKey" class="pt-imm-legend"></div>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive and Negative LMIA Employers Lists', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="lmia-ridings" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptLmiaTableTitle"><?php echo esc_html( sprintf( __( 'Ridings, %d', 'publictech-terminal' ), $pt_ydef ) ); ?></span></h3><span class="meta"><?php esc_html_e( '343 RIDINGS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-imm-controls">
				<input type="search" class="pt-cty-filter" data-pt-filter="#ptLmiaRidings" placeholder="<?php esc_attr_e( 'Filter ridings', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter ridings', 'publictech-terminal' ); ?>">
				<button type="button" id="ptLmiaCsv" class="pt-cty-tag pt-imm-csv"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button>
			</div>
			<div class="pt-cty-scroll" style="max-height:560px">
			<table class="pt-cty-table compact sortable" id="ptLmiaRidings">
				<thead><tr>
					<th data-sort="text"><?php esc_html_e( 'Riding', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Province', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'Approved positions', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'Per 1,000 residents', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'Refused positions', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'Employers approved', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pt_rows as $pt_r ) : ?>
					<tr data-name="<?php echo esc_attr( mb_strtolower( $pt_r[1] ) ); ?>" data-fed="<?php echo esc_attr( $pt_r[0] ); ?>">
						<td data-v="<?php echo esc_attr( $pt_r[1] ); ?>"><a href="<?php echo esc_url( Lmia_Pages::riding_url( $pt_r[0], $pt_r[7] ) ); ?>"><?php echo esc_html( $pt_r[1] ); ?></a></td>
						<td class="mono"><?php echo esc_html( $pt_r[2] ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_r[3]; ?>"><?php echo esc_html( pt_lmia_n( $pt_r[3] ) ); ?></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) ( $pt_r[4] ?? 0 ) ); ?>"><?php echo esc_html( pt_lmia_rate( $pt_r[4] ) ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_r[5]; ?>"><?php echo esc_html( pt_lmia_n( $pt_r[5] ) ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_r[6]; ?>"><?php echo esc_html( pt_lmia_n( $pt_r[6] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Per 1,000 residents uses each riding\'s 2021 census population. Click a column heading to sort.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php esc_html_e( 'Source: ESDC Positive and Negative LMIA Employers Lists; 2023 Representation Order', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="lmia-top" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Employers with the most approved positions, all years', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'POSITIONS', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-cty-scroll">
			<table class="pt-cty-table compact" id="ptLmiaTop">
				<thead><tr><th><?php esc_html_e( 'Employer', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Approved positions', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Refused positions', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) ( $pt_s['top_employers'] ?? [] ) as $pt_e ) : ?>
					<tr><td><a href="<?php echo esc_url( Lmia_Pages::employer_url( (int) $pt_e[0], (string) ( $pt_e[5] ?? '' ) ) ); ?>"><?php echo esc_html( (string) $pt_e[1] ); ?></a></td>
					<td class="mono"><?php echo esc_html( pt_lmia_n( $pt_e[3] ) ); ?></td><td class="mono"><?php echo esc_html( pt_lmia_n( $pt_e[4] ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Many of the largest are farms and farm labour contractors: one approval can cover many seasonal positions.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="lmia-nc-link" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Employers found non-compliant', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'GOVERNMENT OF CANADA LIST', 'publictech-terminal' ); ?></span></div>
		<div class="bd"><p class="pt-cty-note" style="margin:0"><?php esc_html_e( 'The Government of Canada also publishes the employers it found did not meet the programs\' conditions, with the reasons and penalties.', 'publictech-terminal' ); ?> <a href="<?php echo esc_url( Lmia_Pages::noncompliant_url() ); ?>"><?php esc_html_e( 'See the full list, with links to the employers\' LMIA pages', 'publictech-terminal' ); ?></a>.</p></div>
	</div>

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-notes.php'; ?>

	<?php endif; ?>
</section>
</main>

<?php if ( $pt_s ) : ?>
<script id="ptLmiaData" type="application/json"><?php
echo wp_json_encode( [
	'page'       => 'map',
	'rest'       => esc_url_raw( rest_url( PUBLICTECH_CORE_REST_NS . '/lmia/' ) ),
	'base'       => esc_url_raw( Lmia_Pages::map_url() ),
	'tiles'      => $pt_tiles,
	'years'      => $pt_yrs,
	'fullYears'  => $pt_full,
	'year'       => $pt_ydef,
	'latest'     => $pt_latest,
	'periods'    => (array) ( $pt_s['periods'] ?? [] ),
	'byPeriod'   => (array) ( $pt_s['by_period'] ?? [] ),
	'canadaPop'  => $pt_cpop,
	'inRidings'  => $pt_inr,
	'streams'    => array_map( 'pt_lmia_stream', array_combine( [ 'all', 'hw', 'lw', 'ag', 'gt', 'pr', 'na', 'ot' ], [ 'all', 'hw', 'lw', 'ag', 'gt', 'pr', 'na', 'ot' ] ) ),
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>
<?php endif; ?>

<?php get_footer(); ?>
