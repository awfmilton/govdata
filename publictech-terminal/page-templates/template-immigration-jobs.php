<?php
/**
 * Template Name: PT: Immigration Jobs
 *
 * Jobs by immigrant status: five charts, a table and the notes, from Statistics Canada's Labour Force Survey
 * (table 14-10-0471-01). Every figure comes from the 'jobs' payload (grantconts.imm_report), built by
 * database/immigration/govdata_imm/imm_pages.py. The selectors redraw the charts and the table in the browser from
 * the same payload (assets/js/immigration.js, jobs()).
 *
 * Data: govdata.ca, Jobs by immigrant status (Statistics Canada 14-10-0471-01), see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip    = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'jobs' ) ?? [];
$pt_j     = ( ! empty( $pt_imm_p['available'] ) && ! empty( $pt_imm_p['windows'] ) ) ? $pt_imm_p : [];
$pt_src   = (array) ( $pt_j['source'] ?? [] );
$pt_lab   = (array) ( $pt_j['labels'] ?? [] );
$pt_win   = (array) ( $pt_j['windows'] ?? [] );
$pt_wdef  = isset( $pt_win['3y'] ) ? '3y' : (string) array_key_first( $pt_win );
$pt_wnames = [ '1y' => __( '1 year', 'publictech-terminal' ), '3y' => __( '3 years', 'publictech-terminal' ), '5y' => __( '5 years', 'publictech-terminal' ), '10y' => __( '10 years', 'publictech-terminal' ) ];
$pt_mon   = [ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ];
$pt_ml    = static fn( string $m ): string => ( $pt_mon[ (int) substr( $m, 5, 2 ) - 1 ] ?? '' ) . ' ' . substr( $m, 0, 4 );
$pt_fmtk     = static function ( $v, bool $sign = false ): string {
	if ( null === $v ) { return ''; }
	$v = (float) $v;
	return ( $v < 0 ? '-' : ( $sign && $v > 0 ? '+' : '' ) ) . number_format( abs( $v ), 1 ) . 'k';
};
$pt_pct   = static fn( $v ): string => null === $v ? '' : number_format( (float) $v, 1 ) . '%';
$pt_ages  = (array) ( $pt_j['ages'] ?? [] );
$pt_agel  = static fn( string $a ): string => [ '15 years and over' => __( '15 and over', 'publictech-terminal' ), '15 to 24 years' => __( '15 to 24', 'publictech-terminal' ), '25 to 54 years' => __( '25 to 54', 'publictech-terminal' ), '55 years and over' => __( '55 and over', 'publictech-terminal' ) ][ $a ] ?? $a;
$pt_cw    = (array) ( $pt_win[ $pt_wdef ] ?? [] );
$pt_from  = $pt_cw ? $pt_ml( (string) $pt_cw['from'] ) : '';
$pt_to    = $pt_cw ? $pt_ml( (string) $pt_cw['to'] ) : '';
$pt_latest = $pt_src ? $pt_ml( (string) ( $pt_src['latest'] ?? '' ) ) : '';
$pt_first  = $pt_src ? $pt_ml( (string) ( $pt_src['first'] ?? '' ) ) : '';
$pt_notes  = array_values( array_filter( (array) ( $pt_src['notes'] ?? [] ), 'is_string' ) );
$pt_effect = '';
foreach ( $pt_notes as $pt_x ) { if ( false !== stripos( $pt_x, 'population effect' ) ) { $pt_effect = $pt_x; } }
$pt_table  = (string) ( $pt_src['table'] ?? '14-10-0471-01' );
$pt_srcline = sprintf( __( 'Source: Statistics Canada, table %s', 'publictech-terminal' ), $pt_table );
$pt_groups = [ 'born', 'landed', 'remainder', 'total' ];
$pt_gdef   = 'born';

$pt_imm_key   = 'jobs';
$pt_imm_title = __( 'Jobs by immigrant status', 'publictech-terminal' );
$pt_imm_lede  = __( 'The Labour Force Survey is Statistics Canada\'s monthly survey of households. It estimates how many people are working, by age and by whether they were born in Canada. This page shows employment, population and employment rates for people born in Canada, landed immigrants and others, from 2006 to the latest month.', 'publictech-terminal' );
$pt_imm_asof  = $pt_j ? sprintf( __( 'STATISTICS CANADA TABLE %1$s · LATEST MONTH %2$s', 'publictech-terminal' ), $pt_table, strtoupper( $pt_latest ) ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header();

/** Controls shared by several panels: window buttons, group select. */
$pt_win_buttons = static function () use ( $pt_win, $pt_wnames, $pt_wdef ) {
	echo '<div class="pt-cty-toggle mono" role="group" aria-label="' . esc_attr__( 'Period', 'publictech-terminal' ) . '">';
	foreach ( array_keys( $pt_win ) as $pt_w ) {
		printf( '<button type="button" data-pt-jobs-win="%1$s" class="%2$s" aria-pressed="%3$s">%4$s</button>', esc_attr( (string) $pt_w ), (string) $pt_w === $pt_wdef ? 'on' : '', (string) $pt_w === $pt_wdef ? 'true' : 'false', esc_html( $pt_wnames[ $pt_w ] ?? (string) $pt_w ) );
	}
	echo '</div>';
};
$pt_group_select = static function ( string $id ) use ( $pt_groups, $pt_lab, $pt_gdef ) {
	echo '<label class="pt-imm-ctl"><span class="pt-cty-sub">' . esc_html__( 'Group', 'publictech-terminal' ) . '</span> <select id="' . esc_attr( $id ) . '" data-pt-jobs-grp class="pt-cty-filter pt-imm-select" aria-label="' . esc_attr__( 'Group', 'publictech-terminal' ) . '">';
	foreach ( $pt_groups as $pt_g ) {
		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $pt_g ), $pt_g === $pt_gdef ? ' selected' : '', esc_html( (string) ( $pt_lab[ $pt_g ] ?? $pt_g ) ) );
	}
	echo '</select></label>';
};
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-jobs" data-pt-view="immigration-jobs" data-pt-tour-page="immigration-jobs">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_j && $pt_cw ) : ?>

	<div class="panel corner" id="jobs-waterfall" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Change in employment, split into population and employment rate', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'THOUSANDS OF PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note pt-imm-line" id="ptJobsWfLine" style="margin-top:0"><?php esc_html_e( 'Employment at the start of the period, the change from population and from the employment rate in each age group, and employment at the end.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls"><?php $pt_win_buttons(); $pt_group_select( 'ptJobsGrpWf' ); ?></div>
			<div class="chart-host" id="ptJobsWf" style="height:380px"></div>
			<?php if ( $pt_effect ) : ?><p class="pt-cty-note"><?php echo esc_html( $pt_effect ); ?></p><?php endif; ?>
			<p class="pt-cty-note"><?php esc_html_e( 'Each age group is split on its own, so the steps add up to the same total change as the "15 and over" row in the table below, but divide it between population and employment rate differently.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="jobs-rate" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptJobsRateTitle"><?php echo esc_html( sprintf( __( 'Employment rate by group, %1$s to %2$s', 'publictech-terminal' ), $pt_first, $pt_latest ) ); ?></span></h3><span class="meta"><?php esc_html_e( 'PERCENT', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'The share of people in each group who are employed, by month. Move over the chart for the values.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls">
				<label class="pt-imm-ctl"><span class="pt-cty-sub"><?php esc_html_e( 'Age', 'publictech-terminal' ); ?></span> <select id="ptJobsAge" class="pt-cty-filter pt-imm-select" aria-label="<?php esc_attr_e( 'Age group', 'publictech-terminal' ); ?>">
					<?php foreach ( $pt_ages as $pt_a ) : ?><option value="<?php echo esc_attr( (string) $pt_a ); ?>"<?php echo '15 years and over' === $pt_a ? ' selected' : ''; ?>><?php echo esc_html( $pt_agel( (string) $pt_a ) ); ?></option><?php endforeach; ?>
				</select></label>
			</div>
			<div class="chart-host" id="ptJobsRate" style="height:320px"></div>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="jobs-change" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Population and employment change by group', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'THOUSANDS OF PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note pt-imm-line" id="ptJobsChLine" style="margin-top:0"><?php echo esc_html( sprintf( __( 'The change in population and in employment for each group, people 15 and over, %1$s to %2$s.', 'publictech-terminal' ), $pt_from, $pt_to ) ); ?></p>
			<div class="pt-imm-controls"><?php $pt_win_buttons(); ?></div>
			<div class="chart-host" id="ptJobsCh" style="height:360px"></div>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="jobs-age" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptJobsAgeTitle"><?php echo esc_html( sprintf( __( 'Population by age group, %1$s and %2$s', 'publictech-terminal' ), $pt_from, $pt_to ) ); ?></span></h3><span class="meta"><?php esc_html_e( 'THOUSANDS OF PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note pt-imm-line" id="ptJobsAgeLine" style="margin-top:0"><?php esc_html_e( 'The population of the selected group in each age group, at the start and at the end of the period.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls"><?php $pt_win_buttons(); $pt_group_select( 'ptJobsGrpAge' ); ?></div>
			<div class="chart-host" id="ptJobsAgeChart" style="height:300px"></div>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="jobs-groups" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptJobsGrpTitle"><?php echo esc_html( sprintf( __( 'Change in employment by group, %1$s to %2$s', 'publictech-terminal' ), $pt_from, $pt_to ) ); ?></span></h3><span class="meta"><?php esc_html_e( 'THOUSANDS OF PEOPLE', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'The change in employment for each group, people 15 and over.', 'publictech-terminal' ); ?></p>
			<div class="pt-imm-controls"><?php $pt_win_buttons(); ?></div>
			<div class="chart-host" id="ptJobsGroups" style="height:260px"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'Derived: all people minus landed immigrants minus people born in Canada.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note"><?php esc_html_e( 'No error bars are drawn: the table publishes no error margins.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="jobs-table" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <span id="ptJobsTableTitle"><?php echo esc_html( sprintf( __( 'Employment, population and employment rate by group and age, %1$s to %2$s', 'publictech-terminal' ), $pt_from, $pt_to ) ); ?></span></h3><span class="meta"><?php esc_html_e( 'THOUSANDS OF PEOPLE, PERCENT', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<div class="pt-imm-controls"><?php $pt_win_buttons(); ?><button type="button" id="ptJobsCsv" class="pt-cty-tag pt-imm-csv"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button></div>
			<div class="pt-cty-scroll" style="max-height:560px">
			<table class="pt-cty-table compact" id="ptJobsTable">
				<thead><tr>
					<th><?php esc_html_e( 'Group', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Age', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Employment, start', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Employment, end', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Employment change', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Population, start', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Population, end', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Population change', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Employment rate, start', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Employment rate, end', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Population effect', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Employment rate effect', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pt_groups as $pt_g ) : foreach ( $pt_ages as $pt_a ) : $pt_r = $pt_cw['groups'][ $pt_g ][ $pt_a ] ?? null; if ( ! $pt_r ) { continue; } ?>
					<tr><td><?php echo esc_html( (string) ( $pt_lab[ $pt_g ] ?? $pt_g ) ); ?></td><td class="mono"><?php echo esc_html( $pt_agel( (string) $pt_a ) ); ?></td>
					<td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['employment_from'] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['employment_to'] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['employment_change'], true ) ); ?></td>
					<td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['population_from'] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['population_to'] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['population_change'], true ) ); ?></td>
					<td class="mono"><?php echo esc_html( $pt_pct( $pt_r['rate_from'] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_pct( $pt_r['rate_to'] ) ); ?></td>
					<td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['population_effect'], true ) ); ?></td><td class="mono"><?php echo esc_html( $pt_fmtk( $pt_r['rate_effect'], true ) ); ?></td></tr>
				<?php endforeach; endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Values are in thousands of people (536.0k is 536,000 people) and rates are in percent. Start and end are the same calendar month. The two effects add up to the employment change.', 'publictech-terminal' ); ?></p>
			<p class="pt-cty-note pt-imm-srcline"><?php echo esc_html( $pt_srcline ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="sources" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Notes and sources', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'STATISTICS CANADA', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
				<?php foreach ( $pt_notes as $pt_x ) : ?><li><?php echo esc_html( $pt_x ); ?></li><?php endforeach; ?>
			</ul>
			<p class="pt-cty-note"><?php esc_html_e( 'Source:', 'publictech-terminal' ); ?> <a href="<?php echo esc_url( (string) ( $pt_src['url'] ?? '' ) ); ?>" rel="noopener"><?php echo esc_html( sprintf( '%1$s, table %2$s, %3$s', (string) ( $pt_src['publisher'] ?? 'Statistics Canada' ), $pt_table, (string) ( $pt_src['title'] ?? '' ) ) ); ?></a>.</p>
			<p class="pt-cty-note"><?php echo esc_html( sprintf( __( 'Latest data: %1$s. First month: %2$s.', 'publictech-terminal' ), $pt_latest, $pt_first ) ); ?></p>
			<p class="pt-cty-note pt-imm-credit">
				<?php esc_html_e( 'Original data: Statistics Canada (Statistics Canada Open Licence).', 'publictech-terminal' ); ?>
				<a href="<?php echo esc_url( home_url( '/attribution/' ) ); ?>"><?php esc_html_e( 'How to credit this data', 'publictech-terminal' ); ?></a> ·
				<a href="<?php echo esc_url( home_url( '/docs/immigration/' ) ); ?>"><?php esc_html_e( 'How these pages are built', 'publictech-terminal' ); ?></a>
			</p>
		</div>
	</div>
	<?php endif; ?>
</section>
</main>

<?php if ( $pt_j ) : ?>
<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [ 'page' => 'jobs', 'jobs' => $pt_j, 'defaultWindow' => $pt_wdef ], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>
<?php endif; ?>

<?php get_footer(); ?>
