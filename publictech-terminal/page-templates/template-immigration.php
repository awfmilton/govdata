<?php
/**
 * Template Name: PT — Immigration Overview
 *
 * Immigration to Canada at a glance: permanent residents per year since 1946 (Statistics Canada), by category since
 * 2015 (IRCC), the top source countries in the latest complete year against 10, 20 and 30 years earlier, and the
 * headline figures of the other Immigration pages (students and workers, refugee claims, Express Entry, law).
 *
 * Every number comes from the 'overview' payload (grantconts.imm_report, built by database/immigration
 * `run.py imm-pages`); this template only formats. Data: govdata.ca — Immigration overview, see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip   = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'overview' ) ?? [];
$pt_o    = $pt_imm_p;
$pt_last = (int) ( $pt_o['last_full_year'] ?? 0 );
$pt_nat  = (array) ( $pt_o['national'] ?? [] );
$pt_n    = static fn( $v ): string => null === $v ? '—' : number_format( (float) $v );
$pt_pct  = static fn( $v ): string => null === $v ? '—' : ( ( $v > 0 ? '+' : '' ) . number_format( (float) $v, 1 ) . '%' );
$pt_month = static function ( ?array $y ): string {
	if ( ! $y ) { return ''; }
	return 1 === (int) $y['months'] ? sprintf( __( 'January %d', 'publictech-terminal' ), (int) $y['year'] )
		: sprintf( __( 'January to %1$s %2$d', 'publictech-terminal' ), date_i18n( 'F', mktime( 0, 0, 0, (int) $y['months'], 1 ) ), (int) $y['year'] );
};
$pt_nat_last = is_array( $pt_o['national_last'] ?? null ) ? $pt_o['national_last'] : null;
$pt_nat_prev = is_array( $pt_o['national_prev'] ?? null ) ? $pt_o['national_prev'] : null;
$pt_cat  = (array) ( $pt_o['categories'] ?? [] );
$pt_tmp  = (array) ( $pt_o['temporary'] ?? [] );
$pt_ref  = (array) ( $pt_o['refugee'] ?? [] );
$pt_ee   = (array) ( $pt_o['express_entry'] ?? [] );
$pt_law  = (array) ( $pt_o['law'] ?? [] );
$pt_ytd  = is_array( $pt_o['ytd'] ?? null ) ? $pt_o['ytd'] : null;

$pt_imm_key   = 'overview';
$pt_imm_title = __( 'Immigration to Canada', 'publictech-terminal' );
$pt_imm_lede  = __( 'How many people Canada admits as permanent residents each year, through which programs and from which countries, with the headline figures for students, temporary workers, refugee claims, Express Entry and the immigration laws.', 'publictech-terminal' );
$pt_imm_asof  = $pt_o ? sprintf( __( 'DATA TO %1$s (IRCC MONTHLY) · %2$s (STATISTICS CANADA)', 'publictech-terminal' ), substr( (string) ( $pt_o['latest_month'] ?? '' ), 0, 7 ), (string) ( $pt_o['national_last_quarter'] ?? '' ) ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm" data-pt-view="immigration-overview" data-pt-tour-page="immigration">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_o ) : ?>
	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner">
			<div class="lab"><?php printf( esc_html__( 'Permanent residents, %d', 'publictech-terminal' ), $pt_last ); ?></div>
			<div class="val"><?php echo esc_html( $pt_n( $pt_nat_last[1] ?? null ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( $pt_nat_prev ? sprintf( __( '%1$s vs %2$d (%3$s)', 'publictech-terminal' ), $pt_pct( $pt_o['national_change_pct'] ?? null ), (int) $pt_nat_prev[0], $pt_n( $pt_nat_prev[1] ) ) : '' ); ?></div>
		</div>
		<?php if ( $pt_ytd ) : ?>
		<div class="kpi">
			<div class="lab"><?php echo esc_html( $pt_month( $pt_ytd ) ); ?></div>
			<div class="val"><?php echo esc_html( $pt_n( $pt_ytd['value'] ) ); ?></div>
			<div class="delta dim"><?php printf( esc_html__( '%1$s vs the same months of %2$d', 'publictech-terminal' ), esc_html( $pt_pct( $pt_ytd['change_pct'] ) ), (int) $pt_ytd['year'] - 1 ); ?></div>
		</div>
		<?php endif; ?>
		<?php $pt_sf = (array) ( $pt_tmp['flows']['study'] ?? [] ); ?>
		<div class="kpi">
			<div class="lab"><?php printf( esc_html__( 'Study permits, %d', 'publictech-terminal' ), (int) ( $pt_sf['year'] ?? 0 ) ); ?></div>
			<div class="val"><?php echo esc_html( $pt_n( $pt_sf['value'] ?? null ) ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'permits that took effect', 'publictech-terminal' ); ?></div>
		</div>
		<?php $pt_rl = (array) ( $pt_ref['last'] ?? [] ); ?>
		<div class="kpi">
			<div class="lab"><?php printf( esc_html__( 'Refugee claims, %d', 'publictech-terminal' ), (int) ( $pt_rl[0] ?? 0 ) ); ?></div>
			<div class="val"><?php echo esc_html( $pt_n( $pt_rl[2] ?? null ) ); ?></div>
			<div class="delta dim"><?php printf( esc_html__( 'referred to the IRB · %s pending at year end', 'publictech-terminal' ), esc_html( $pt_n( $pt_rl[8] ?? null ) ) ); ?></div>
		</div>
	</div>

	<div class="panel corner" id="national" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php printf( esc_html__( 'Permanent residents admitted per year, %1$d–%2$d', 'publictech-terminal' ), (int) ( $pt_nat[0][0] ?? 1946 ), $pt_last ); ?></h3>
			<span class="meta"><?php esc_html_e( 'STATISTICS CANADA 17-10-0040 · PEOPLE', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="chart-host lg" id="ptImmNational" style="height:300px"></div>
			<p class="pt-cty-note">
				<?php
				$pt_pk = (array) ( $pt_o['national_peak'] ?? [] );
				printf( esc_html__( 'Immigrants (new permanent residents) per calendar year, the sum of Statistics Canada’s quarterly estimates. The highest year shown is %1$d, with %2$s. The dashed line marks %3$d, the first year with figures by country.', 'publictech-terminal' ), (int) ( $pt_pk[0] ?? 0 ), esc_html( $pt_n( $pt_pk[1] ?? null ) ), (int) ( $pt_o['per_country_from'] ?? 1964 ) );
				?>
				<?php if ( $pt_ytd ) : printf( ' ' . esc_html__( 'For %1$s, IRCC counts %2$s so far.', 'publictech-terminal' ), esc_html( $pt_month( $pt_ytd ) ), esc_html( $pt_n( $pt_ytd['value'] ) ) ); endif; ?>
			</p>
			<details class="pt-imm-details"><summary><?php esc_html_e( 'Table: every year', 'publictech-terminal' ); ?></summary>
				<div class="pt-cty-scroll" style="max-height:320px">
				<table class="pt-cty-table compact">
					<thead><tr><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Permanent residents', 'publictech-terminal' ); ?></th></tr></thead>
					<tbody><?php foreach ( array_reverse( $pt_nat ) as $pt_r ) : ?><tr><td class="mono"><?php echo (int) $pt_r[0]; ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_r[1] ) ); ?></td></tr><?php endforeach; ?></tbody>
				</table>
				</div>
			</details>
		</div>
	</div>

	<?php if ( ! empty( $pt_cat['years'] ) ) : $pt_cy = (array) $pt_cat['years']; ?>
	<div class="panel corner" id="categories" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php printf( esc_html__( 'By immigration category, %1$d–%2$d', 'publictech-terminal' ), (int) $pt_cy[0], (int) end( $pt_cy ) ); ?></h3>
			<span class="meta"><?php esc_html_e( 'IRCC · PERMANENT RESIDENTS', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="pt-cty-two">
				<div class="chart-host" id="ptImmCats" style="height:260px"></div>
				<div>
					<table class="pt-cty-table compact">
						<thead><tr><th><?php printf( esc_html__( 'Category, %d', 'publictech-terminal' ), (int) $pt_cat['last'] ); ?></th><th><?php esc_html_e( 'People', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Share', 'publictech-terminal' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( (array) $pt_cat['main_last'] as $pt_r ) : ?>
							<tr><td><?php echo esc_html( (string) $pt_r[0] ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_r[1] ) ); ?></td><td class="mono"><?php echo esc_html( null === $pt_r[2] ? '—' : number_format( (float) $pt_r[2], 1 ) . '%' ); ?></td></tr>
						<?php endforeach; ?>
						<tr><td><b><?php esc_html_e( 'All categories', 'publictech-terminal' ); ?></b></td><td class="mono"><b><?php echo esc_html( $pt_n( $pt_cat['total_last'] ) ); ?></b></td><td></td></tr>
						</tbody>
					</table>
				</div>
			</div>
			<p class="pt-cty-note"><?php printf( esc_html__( 'IRCC’s four main classes, as it names them. Category figures start in %d: the earlier tables loaded here give countries, not categories. IRCC rounds each cell to the nearest 5 and leaves out counts of 1 to 4, so these totals can be a few hundred below Statistics Canada’s.', 'publictech-terminal' ), (int) $pt_cy[0] ); ?></p>
			<details class="pt-imm-details"><summary><?php printf( esc_html__( 'Every program, %1$d and %2$d', 'publictech-terminal' ), (int) $pt_cat['last'], (int) $pt_cat['last'] - 1 ); ?></summary>
				<div class="pt-cty-scroll" style="max-height:420px">
				<table class="pt-cty-table compact sortable">
					<thead><tr><th data-sort="text"><?php esc_html_e( 'Class', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Group', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Program', 'publictech-terminal' ); ?></th><th data-sort="num"><?php echo (int) $pt_cat['last']; ?></th><th data-sort="num"><?php esc_html_e( 'Share', 'publictech-terminal' ); ?></th><th data-sort="num"><?php echo (int) $pt_cat['last'] - 1; ?></th><th data-sort="num"><?php echo (int) $pt_cy[0]; ?></th></tr></thead>
					<tbody>
					<?php foreach ( (array) $pt_cat['components'] as $pt_r ) : ?>
						<tr><td><?php echo esc_html( (string) $pt_r[0] ); ?></td><td><?php echo esc_html( (string) $pt_r[1] ); ?></td><td><?php echo esc_html( (string) $pt_r[2] ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_r[3]; ?>"><?php echo esc_html( $pt_n( $pt_r[3] ) ); ?></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) (float) $pt_r[4] ); ?>"><?php echo esc_html( null === $pt_r[4] ? '—' : number_format( (float) $pt_r[4], 1 ) . '%' ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_r[5]; ?>"><?php echo esc_html( $pt_n( $pt_r[5] ) ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_r[6]; ?>"><?php echo esc_html( $pt_r[6] ? $pt_n( $pt_r[6] ) : '—' ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			</details>
		</div>
	</div>
	<?php endif; ?>

	<div class="panel corner" id="top-countries" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php printf( esc_html__( 'Top source countries, %d', 'publictech-terminal' ), $pt_last ); ?></h3>
			<span class="meta"><?php esc_html_e( 'COUNTRY OF CITIZENSHIP · IRCC', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<?php $pt_back = (array) ( $pt_o['top_back'] ?? [] ); ?>
			<div class="pt-cty-scroll" style="max-height:none">
			<table class="pt-cty-table sortable">
				<thead><tr>
					<th data-sort="num"><?php esc_html_e( 'Rank', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Country', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php echo (int) $pt_last; ?></th>
					<th data-sort="num"><?php esc_html_e( 'Share', 'publictech-terminal' ); ?></th>
					<?php foreach ( $pt_back as $pt_y ) : ?><th data-sort="num"><?php echo (int) $pt_y; ?> <span class="pt-cty-sub">(<?php esc_html_e( 'rank', 'publictech-terminal' ); ?>)</span></th><?php endforeach; ?>
				</tr></thead>
				<tbody>
				<?php foreach ( (array) ( $pt_o['top'] ?? [] ) as $pt_r ) : ?>
					<tr>
						<td class="mono" data-v="<?php echo (int) $pt_r[4]; ?>"><?php echo (int) $pt_r[4]; ?></td>
						<td data-v="<?php echo esc_attr( (string) $pt_r[1] ); ?>"><a href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_r[0] ) ); ?>"><?php echo esc_html( (string) $pt_r[1] ); ?></a></td>
						<td class="mono" data-v="<?php echo (int) $pt_r[2]; ?>"><?php echo esc_html( $pt_n( $pt_r[2] ) ); ?></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) (float) $pt_r[3] ); ?>"><?php echo esc_html( null === $pt_r[3] ? '—' : number_format( (float) $pt_r[3], 1 ) . '%' ); ?></td>
						<?php foreach ( (array) $pt_r[5] as $pt_b ) : ?>
							<td class="mono" data-v="<?php echo (int) $pt_b[1]; ?>"><?php echo esc_html( $pt_n( $pt_b[1] ) ); ?><?php if ( $pt_b[2] ) : ?> <span class="pt-cty-sub">#<?php echo (int) $pt_b[2]; ?></span><?php endif; ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php printf( esc_html__( 'Share of all permanent residents IRCC counted by country in %d. Earlier columns: IRCC open data from 2015, IRCC’s 1980–2015 table before, both by country of citizenship; “—” means IRCC published no figure for that country that year. Click a heading to sort.', 'publictech-terminal' ), $pt_last ); ?>
			<?php $pt_u = $pt_ip->url( 'pr_countries' ); if ( $pt_u ) : ?><a href="<?php echo esc_url( $pt_u ); ?>"><?php esc_html_e( 'Every country, every year since 1964 →', 'publictech-terminal' ); ?></a><?php endif; ?></p>
		</div>
	</div>

	<div class="pt-imm-cards" id="more">
		<?php
		$pt_ft = (array) ( $pt_tmp['flows'] ?? [] );
		$pt_rc = (array) ( $pt_ref['current'] ?? [] );
		$pt_el = (array) ( $pt_ee['latest'] ?? [] );
		$pt_cards = [
			'temporary'      => [ __( 'Students and temporary workers', 'publictech-terminal' ), sprintf( __( '%1$d: %2$s study permits, %3$s TFWP and %4$s IMP work permits took effect.', 'publictech-terminal' ), (int) ( $pt_tmp['last_full_year'] ?? 0 ), $pt_n( $pt_ft['study']['value'] ?? null ), $pt_n( $pt_ft['tfwp']['value'] ?? null ), $pt_n( $pt_ft['imp']['value'] ?? null ) ) ],
			'refugee_claims' => [ __( 'Refugee claims', 'publictech-terminal' ), $pt_rc ? sprintf( __( '%1$s: %2$s claims referred, %3$s accepted, %4$s pending.', 'publictech-terminal' ), (string) $pt_rc[1], $pt_n( $pt_rc[2] ), $pt_n( $pt_rc[3] ), $pt_n( $pt_rc[8] ) ) : '' ],
			'express_entry'  => [ __( 'Express Entry rounds', 'publictech-terminal' ), $pt_el ? sprintf( __( '%1$s rounds since %2$s. Latest: %3$s, %4$s invitations, CRS cut-off %5$s.', 'publictech-terminal' ), $pt_n( $pt_ee['rounds'] ?? null ), (string) ( $pt_ee['first_date'] ?? '' ), (string) $pt_el[1], $pt_n( $pt_el[4] ), $pt_n( $pt_el[5] ) ) : '' ],
			'law_parliament' => [ __( 'Immigration law and Parliament', 'publictech-terminal' ), sprintf( __( '%1$s immigration and citizenship bills since 1994 (%2$s passed), %3$s recorded House votes on them, and the amendment history of the acts.', 'publictech-terminal' ), $pt_n( $pt_law['bills'] ?? null ), $pt_n( $pt_law['with_royal_assent'] ?? null ), $pt_n( $pt_law['divisions'] ?? null ) ) ],
			'pr_countries'   => [ __( 'Permanent residents by country', 'publictech-terminal' ), __( 'Rank every country for any year since 1964, follow one country over time, and compare decades.', 'publictech-terminal' ) ],
		];
		foreach ( $pt_cards as $pt_k => $pt_c ) :
			$pt_u = $pt_ip->url( $pt_k ); ?>
			<div class="panel corner pt-imm-card">
				<div class="bd">
					<h4 class="pt-cty-h4" style="margin-top:0"><?php if ( $pt_u ) : ?><a href="<?php echo esc_url( $pt_u ); ?>"><?php echo esc_html( $pt_c[0] ); ?> →</a><?php else : echo esc_html( $pt_c[0] ); endif; ?></h4>
					<p class="pt-cty-note" style="margin:0"><?php echo esc_html( $pt_c[1] ); ?></p>
				</div>
			</div>
		<?php endforeach; ?>
		<div class="panel corner pt-imm-card">
			<div class="bd">
				<h4 class="pt-cty-h4" style="margin-top:0"><a href="<?php echo esc_url( home_url( '/countries/' ) ); ?>"><?php esc_html_e( 'Country pages', 'publictech-terminal' ); ?> →</a></h4>
				<p class="pt-cty-note" style="margin:0"><?php esc_html_e( 'One page per country: immigrants since 1964, permits and claims, aid, laws and the parliamentarians born there.', 'publictech-terminal' ); ?></p>
			</div>
		</div>
	</div>

	<?php
	$pt_imm_dataset = __( 'Immigration overview', 'publictech-terminal' );
	$pt_imm_notes   = [ __( 'National totals: Statistics Canada (exact counts). Categories and countries: IRCC open data, rounded to the nearest 5 with counts of 1 to 4 left out; 1980–2014 by country: IRCC’s 1980–2015 table; 1964–1979 by country: the printed Immigration Statistics reports (MP22-1), transcribed and checked against their printed totals.', 'publictech-terminal' ) ];
	require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-sources.php';
	?>
	<?php endif; ?>
</section>
</main>

<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [
	'page'     => 'overview',
	'national' => $pt_o['national'] ?? [],
	'from'     => $pt_o['per_country_from'] ?? 1964,
	'cats'     => $pt_cat['main'] ?? new \stdClass(),
	'catOrder' => $pt_cat['order'] ?? [],
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
