<?php
/**
 * Template Name: PT — Immigration: Students and Temporary Workers
 *
 * Study permits and work permits (Temporary Foreign Worker Program, International Mobility Program, humanitarian
 * and compassionate): permits that took effect each month and year since 2015, holders on 31 December since 2000,
 * and the top countries of citizenship.
 *
 * Every number comes from the 'temporary' payload (grantconts.imm_report). Data: govdata.ca — Students and
 * temporary workers, see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip    = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'temporary' ) ?? [];
$pt_t     = $pt_imm_p;
$pt_last  = (int) ( $pt_t['last_full_year'] ?? 0 );
$pt_prog  = (array) ( $pt_t['programs'] ?? [] );
$pt_n     = static fn( $v ): string => null === $v ? '—' : number_format( (float) $v );
$pt_pct   = static fn( $v ): string => null === $v ? '—' : ( ( $v > 0 ? '+' : '' ) . number_format( (float) $v, 1 ) . '%' );
$pt_short = [ 'study' => __( 'Study', 'publictech-terminal' ), 'tfwp' => 'TFWP', 'imp' => 'IMP', 'hc' => __( 'Humanitarian', 'publictech-terminal' ) ];
$pt_ann   = [];
foreach ( (array) ( $pt_t['annual'] ?? [] ) as $pt_k => $pt_rows ) {
	foreach ( (array) $pt_rows as $pt_r ) { $pt_ann[ (int) $pt_r[0] ][ $pt_k ] = $pt_r[1]; }
}
krsort( $pt_ann );
$pt_hold = [];
foreach ( (array) ( $pt_t['holders'] ?? [] ) as $pt_k => $pt_rows ) {
	foreach ( (array) $pt_rows as $pt_r ) { $pt_hold[ (int) $pt_r[0] ][ $pt_k ] = $pt_r; }
}
krsort( $pt_hold );
$pt_ytd0 = is_array( $pt_t['ytd']['study'] ?? null ) ? $pt_t['ytd']['study'] : null;

$pt_imm_key   = 'temporary';
$pt_imm_title = __( 'Students and temporary workers', 'publictech-terminal' );
$pt_imm_lede  = __( 'Study permits and work permits issued to people from other countries: how many took effect each month and year since 2015, how many people held one on 31 December since 2000, and where they come from.', 'publictech-terminal' );
$pt_imm_asof  = $pt_t ? sprintf( __( 'IRCC MONTHLY DATA TO %s', 'publictech-terminal' ), substr( (string) ( $pt_t['latest_month'] ?? '' ), 0, 7 ) ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm" data-pt-view="immigration-temporary" data-pt-tour-page="immigration-temporary">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_t ) : ?>
	<div class="kpis" style="margin-bottom:14px">
		<?php foreach ( [ 'study', 'tfwp', 'imp', 'hc' ] as $pt_k ) :
			$pt_f = (array) ( $pt_t['top_flows'][ $pt_k ] ?? [] );
			$pt_y = is_array( $pt_t['ytd'][ $pt_k ] ?? null ) ? $pt_t['ytd'][ $pt_k ] : null; ?>
			<div class="kpi<?php echo 'study' === $pt_k ? ' corner' : ''; ?>">
				<div class="lab"><?php echo esc_html( sprintf( '%s, %d', $pt_prog[ $pt_k ] ?? $pt_k, (int) ( $pt_f['year'] ?? 0 ) ) ); ?></div>
				<div class="val"><?php echo esc_html( $pt_n( $pt_f['total'] ?? null ) ); ?></div>
				<div class="delta dim"><?php echo esc_html( $pt_y ? sprintf( __( '%1$s in %2$d so far vs the same months of %3$d', 'publictech-terminal' ), $pt_pct( $pt_y['change_pct'] ), (int) $pt_y['year'], (int) $pt_y['year'] - 1 ) : __( 'permits that took effect', 'publictech-terminal' ) ); ?></div>
			</div>
		<?php endforeach; ?>
	</div>

	<div class="panel corner" id="monthly" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Permits that took effect, by month', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'IRCC · PERMITS PER MONTH', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="chart-host lg" id="ptImmMonthly" style="height:300px"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'A permit is counted in the month it took effect, so one person can be counted more than once (a renewal, or a study permit followed by a work permit). The four lines are not added together.', 'publictech-terminal' ); ?></p>
			<details class="pt-imm-details"><summary><?php esc_html_e( 'Table: per calendar year', 'publictech-terminal' ); ?></summary>
				<div class="pt-cty-scroll" style="max-height:320px">
				<table class="pt-cty-table compact">
					<thead><tr><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><?php foreach ( $pt_short as $pt_lab ) : ?><th><?php echo esc_html( $pt_lab ); ?></th><?php endforeach; ?></tr></thead>
					<tbody><?php foreach ( $pt_ann as $pt_y => $pt_v ) : ?><tr><td class="mono"><?php echo (int) $pt_y; ?></td><?php foreach ( array_keys( $pt_short ) as $pt_k ) : ?><td class="mono"><?php echo esc_html( $pt_n( $pt_v[ $pt_k ] ?? null ) ); ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
				</table>
				</div>
				<p class="pt-cty-note"><?php esc_html_e( 'Complete calendar years only.', 'publictech-terminal' ); ?></p>
			</details>
		</div>
	</div>

	<div class="panel corner" id="holders" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'People holding a permit on 31 December', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'IRCC · YEAR-END HOLDERS', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="chart-host" id="ptImmHolders" style="height:280px"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'Study permits: IRCC’s count of unique persons. TFWP and IMP: the sum of IRCC’s country rows (rounded to the nearest 5; its printed totals are within 0.5% of these). Each program is counted separately, so someone holding permits under two programs appears in both. No humanitarian year-end series is published.', 'publictech-terminal' ); ?></p>
			<details class="pt-imm-details"><summary><?php esc_html_e( 'Table: every year', 'publictech-terminal' ); ?></summary>
				<div class="pt-cty-scroll" style="max-height:320px">
				<table class="pt-cty-table compact">
					<thead><tr><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Study (unique persons)', 'publictech-terminal' ); ?></th><th>TFWP</th><th>IMP</th></tr></thead>
					<tbody><?php foreach ( $pt_hold as $pt_y => $pt_v ) : ?><tr><td class="mono"><?php echo (int) $pt_y; ?></td>
						<td class="mono"><?php echo esc_html( $pt_n( $pt_v['study'][1] ?? ( $pt_v['study'][2] ?? null ) ) ); ?></td>
						<td class="mono"><?php echo esc_html( $pt_n( $pt_v['tfwp'][2] ?? null ) ); ?></td>
						<td class="mono"><?php echo esc_html( $pt_n( $pt_v['imp'][2] ?? null ) ); ?></td></tr><?php endforeach; ?></tbody>
				</table>
				</div>
			</details>
		</div>
	</div>

	<div class="panel corner" id="top-countries" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php printf( esc_html__( 'Top countries of citizenship, %d', 'publictech-terminal' ), $pt_last ); ?></h3>
			<span class="meta"><?php esc_html_e( 'PERMITS THAT TOOK EFFECT', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd pt-imm-grid4">
			<?php foreach ( [ 'study', 'tfwp', 'imp', 'hc' ] as $pt_k ) : $pt_f = (array) ( $pt_t['top_flows'][ $pt_k ] ?? [] ); ?>
				<div>
					<h4 class="pt-cty-h4" style="margin-top:0"><?php echo esc_html( $pt_prog[ $pt_k ] ?? $pt_k ); ?></h4>
					<table class="pt-cty-table compact">
						<thead><tr><th><?php esc_html_e( 'Country', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Permits', 'publictech-terminal' ); ?></th><th>%</th></tr></thead>
						<tbody><?php foreach ( array_slice( (array) ( $pt_f['rows'] ?? [] ), 0, 10 ) as $pt_r ) : ?><tr><td><a href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_r[0] ) ); ?>"><?php echo esc_html( (string) $pt_r[1] ); ?></a></td><td class="mono"><?php echo esc_html( $pt_n( $pt_r[2] ) ); ?></td><td class="mono"><?php echo esc_html( null === $pt_r[3] ? '—' : number_format( (float) $pt_r[3], 1 ) ); ?></td></tr><?php endforeach; ?></tbody>
					</table>
				</div>
			<?php endforeach; ?>
		</div>
		<div class="bd" style="padding-top:0">
			<?php $pt_h = (array) ( $pt_t['top_holders']['study'] ?? [] ); ?>
			<h4 class="pt-cty-h4"><?php printf( esc_html__( 'Holders on 31 December %d', 'publictech-terminal' ), (int) ( $pt_h['year'] ?? 0 ) ); ?></h4>
			<div class="pt-imm-grid4">
			<?php foreach ( [ 'study', 'tfwp', 'imp' ] as $pt_k ) : $pt_h = (array) ( $pt_t['top_holders'][ $pt_k ] ?? [] ); ?>
				<div>
					<div class="mono pt-cty-sub" style="margin-bottom:4px"><?php echo esc_html( $pt_prog[ $pt_k ] ?? $pt_k ); ?> · <?php echo esc_html( $pt_n( $pt_h['total'] ?? null ) ); ?></div>
					<table class="pt-cty-table compact">
						<tbody><?php foreach ( array_slice( (array) ( $pt_h['rows'] ?? [] ), 0, 5 ) as $pt_r ) : ?><tr><td><a href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_r[0] ) ); ?>"><?php echo esc_html( (string) $pt_r[1] ); ?></a></td><td class="mono"><?php echo esc_html( $pt_n( $pt_r[2] ) ); ?></td><td class="mono"><?php echo esc_html( null === $pt_r[3] ? '—' : number_format( (float) $pt_r[3], 1 ) . '%' ); ?></td></tr><?php endforeach; ?></tbody>
					</table>
				</div>
			<?php endforeach; ?>
			</div>
		</div>
	</div>

	<div class="panel corner" id="all-countries" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php printf( esc_html__( 'Every country, %d', 'publictech-terminal' ), $pt_last ); ?></h3>
			<span class="meta"><?php esc_html_e( 'PERMITS THAT TOOK EFFECT', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<input type="search" id="ptImmTempFilter" class="pt-cty-filter" data-pt-filter="#ptImmTempTable" placeholder="<?php esc_attr_e( 'Filter countries…', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter countries', 'publictech-terminal' ); ?>">
			<div class="pt-cty-scroll" style="max-height:480px">
			<table class="pt-cty-table sortable" id="ptImmTempTable">
				<thead><tr><th data-sort="text"><?php esc_html_e( 'Country', 'publictech-terminal' ); ?></th><?php foreach ( $pt_short as $pt_lab ) : ?><th data-sort="num"><?php echo esc_html( $pt_lab ); ?></th><?php endforeach; ?></tr></thead>
				<tbody>
				<?php foreach ( (array) ( $pt_t['countries'] ?? [] ) as $pt_r ) : ?>
					<tr data-name="<?php echo esc_attr( strtolower( (string) $pt_r[1] ) ); ?>">
						<td data-v="<?php echo esc_attr( (string) $pt_r[1] ); ?>"><a href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_r[0] ) ); ?>"><?php echo esc_html( (string) $pt_r[1] ); ?></a></td>
						<?php for ( $pt_c = 2; $pt_c <= 5; $pt_c++ ) : ?><td class="mono" data-v="<?php echo (int) $pt_r[ $pt_c ]; ?>"><?php echo esc_html( $pt_n( $pt_r[ $pt_c ] ) ); ?></td><?php endfor; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( '“—”: no permit recorded, or a count of 1 to 4 that IRCC does not publish. Each country page shows its own series since 2015.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<?php
	$pt_imm_dataset = __( 'Students and temporary workers', 'publictech-terminal' );
	$pt_imm_notes   = [ __( 'Temporary Foreign Worker Program (TFWP): work permits that need a labour market impact assessment. International Mobility Program (IMP): permits that do not, such as post-graduation, spousal, working-holiday and emergency programs (Ukraine, 2022 on). Humanitarian and compassionate work permits go mostly to refugee claimants. Many permit holders later become permanent residents.', 'publictech-terminal' ) ];
	require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-sources.php';
	?>
	<?php endif; ?>
</section>
</main>

<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [
	'page'     => 'temporary',
	'programs' => $pt_prog,
	'monthly'  => $pt_t['monthly'] ?? new \stdClass(),
	'holders'  => $pt_t['holders'] ?? new \stdClass(),
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
