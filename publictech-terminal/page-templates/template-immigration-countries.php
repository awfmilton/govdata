<?php
/**
 * Template Name: PT — Immigration: Permanent Residents by Country
 *
 * Permanent residents by country and year since 1964 (the same series as the country pages): a ranking table for
 * any year (sortable, searchable), one country's series, and the leading countries of each decade.
 *
 * Every number comes from the 'pr_countries' payload (grantconts.imm_report). The year switch and the country
 * picker redraw from that payload in the browser. Data: govdata.ca — Permanent residents by country, see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip    = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'pr_countries' ) ?? [];
$pt_p     = $pt_imm_p;
$pt_years = (array) ( $pt_p['years'] ?? [] );
$pt_last  = (int) ( $pt_p['last_full_year'] ?? 0 );
$pt_rows  = (array) ( $pt_p['countries'] ?? [] );
$pt_tot   = [];
foreach ( (array) ( $pt_p['totals'] ?? [] ) as $pt_t ) { $pt_tot[ (int) $pt_t[0] ] = $pt_t; }
$pt_n     = static fn( $v ): string => null === $v ? '—' : number_format( (float) $v );
$pt_basis = [
	'citizenship'              => __( 'country of citizenship', 'publictech-terminal' ),
	'birth'                    => __( 'country of birth', 'publictech-terminal' ),
	'last_permanent_residence' => __( 'country of last permanent residence', 'publictech-terminal' ),
];

/* Server-rendered ranking for the latest complete year (the year switch re-renders the same rows in the browser). */
$pt_i    = array_search( $pt_last, $pt_years, true );
$pt_rank = [];
if ( false !== $pt_i ) {
	foreach ( $pt_rows as $pt_r ) {
		$pt_v = $pt_r[3][ $pt_i ] ?? null;
		if ( $pt_v ) { $pt_rank[] = [ $pt_r, (int) $pt_v ]; }
	}
	usort( $pt_rank, static fn( $a, $b ) => $b[1] <=> $a[1] );
}

$pt_imm_key   = 'pr_countries';
$pt_imm_title = __( 'Permanent residents by country', 'publictech-terminal' );
$pt_imm_lede  = sprintf( __( 'New permanent residents of Canada by country, every year from 1964 to %d: rank the countries for any year, follow one country over time, and compare the decades.', 'publictech-terminal' ), $pt_last );
$pt_imm_asof  = $pt_p ? sprintf( __( 'COMPLETE YEARS TO %d', 'publictech-terminal' ), $pt_last ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm" data-pt-view="immigration-countries" data-pt-tour-page="immigration-countries">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_p ) : ?>
	<div class="panel corner" id="ranking" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Ranking for one year', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'PERMANENT RESIDENTS · PEOPLE', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="pt-imm-controls">
				<label class="mono pt-cty-sub" for="ptImmYear"><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></label>
				<select id="ptImmYear" class="pt-cty-filter pt-imm-select">
					<?php foreach ( array_reverse( $pt_years ) as $pt_y ) : ?><option value="<?php echo (int) $pt_y; ?>" <?php selected( (int) $pt_y, $pt_last ); ?>><?php echo (int) $pt_y; ?></option><?php endforeach; ?>
				</select>
				<input type="search" id="ptImmRankFilter" class="pt-cty-filter" placeholder="<?php esc_attr_e( 'Filter countries…', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter countries', 'publictech-terminal' ); ?>">
			</div>
			<p class="pt-cty-note" id="ptImmYearNote" style="margin-top:0">
				<?php $pt_t = $pt_tot[ $pt_last ] ?? null; if ( $pt_t ) {
					printf( esc_html__( '%1$d: %2$s permanent residents in the per-country source, %3$s of them attributed to a country with a page. %4$s were stateless, of no stated country, or listed under a regional group or a place with no page. Basis: %5$s.', 'publictech-terminal' ), $pt_last, esc_html( $pt_n( $pt_t[1] ) ), esc_html( $pt_n( $pt_t[2] ) ), esc_html( $pt_n( $pt_t[3] ) ), esc_html( $pt_basis[ $pt_t[4] ] ?? (string) $pt_t[4] ) );
				} ?>
			</p>
			<div class="pt-cty-scroll" style="max-height:520px">
			<table class="pt-cty-table sortable" id="ptImmRank">
				<thead><tr>
					<th data-sort="num"><?php esc_html_e( 'Rank', 'publictech-terminal' ); ?></th>
					<th data-sort="text"><?php esc_html_e( 'Country', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'People', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'Share of the year', 'publictech-terminal' ); ?></th>
					<th data-sort="num"><?php esc_html_e( 'Year before', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pt_rank as $pt_k => [ $pt_r, $pt_v ] ) :
					$pt_prev = $pt_r[3][ $pt_i - 1 ] ?? null;
					$pt_sh   = ! empty( $pt_t[1] ) ? 100 * $pt_v / $pt_t[1] : null; ?>
					<tr data-name="<?php echo esc_attr( strtolower( (string) $pt_r[1] ) ); ?>">
						<td class="mono" data-v="<?php echo (int) $pt_k + 1; ?>"><?php echo (int) $pt_k + 1; ?></td>
						<td data-v="<?php echo esc_attr( (string) $pt_r[1] ); ?>"><a href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_r[0] ) ); ?>"><?php echo esc_html( (string) $pt_r[1] ); ?></a><?php echo $pt_r[2] ? ' <span class="pt-cty-sub">' . esc_html__( 'historical', 'publictech-terminal' ) . '</span>' : ''; ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_v; ?>"><?php echo esc_html( $pt_n( $pt_v ) ); ?></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) (float) $pt_sh ); ?>"><?php echo esc_html( null === $pt_sh ? '—' : number_format( $pt_sh, 2 ) . '%' ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_prev; ?>"><?php echo esc_html( $pt_n( $pt_prev ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Click a heading to sort. Share is the country’s part of all permanent residents in the per-country source that year.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="country" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'One country since 1964', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'PEOPLE PER YEAR', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="pt-imm-controls">
				<label class="mono pt-cty-sub" for="ptImmCountry"><?php esc_html_e( 'Country', 'publictech-terminal' ); ?></label>
				<select id="ptImmCountry" class="pt-cty-filter pt-imm-select">
					<?php $pt_def = $pt_rank ? (string) $pt_rank[0][0][0] : ''; foreach ( $pt_rows as $pt_r ) : ?><option value="<?php echo esc_attr( (string) $pt_r[0] ); ?>" <?php selected( (string) $pt_r[0], $pt_def ); ?>><?php echo esc_html( (string) $pt_r[1] ); ?></option><?php endforeach; ?>
				</select>
				<a id="ptImmCountryLink" class="mono pt-cty-sub" href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_def ) ); ?>"><?php esc_html_e( 'Open the country page →', 'publictech-terminal' ); ?></a>
			</div>
			<div class="chart-host lg" id="ptImmCountryChart" style="height:280px"></div>
			<div class="kvs" id="ptImmCountryStats" style="max-width:640px"></div>
		</div>
	</div>

	<div class="panel corner" id="decades" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Leading countries by decade', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'TOP 10 · PEOPLE IN THE PERIOD', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="pt-cty-scroll" style="max-height:none">
			<table class="pt-cty-table compact pt-imm-decades">
				<thead><tr><th><?php esc_html_e( 'Rank', 'publictech-terminal' ); ?></th>
				<?php foreach ( (array) ( $pt_p['decades'] ?? [] ) as $pt_d ) : ?><th><?php echo esc_html( (string) $pt_d['label'] ); ?><?php echo $pt_d['partial'] ? '*' : ''; ?><br><span class="pt-cty-sub"><?php echo esc_html( $pt_n( $pt_d['total'] ) ); ?></span></th><?php endforeach; ?>
				</tr></thead>
				<tbody>
				<?php for ( $pt_k = 0; $pt_k < 10; $pt_k++ ) : ?>
					<tr><td class="mono"><?php echo (int) $pt_k + 1; ?></td>
					<?php foreach ( (array) ( $pt_p['decades'] ?? [] ) as $pt_d ) : $pt_c = $pt_d['top'][ $pt_k ] ?? null; ?>
						<td><?php if ( $pt_c ) : ?><a href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_c[0] ) ); ?>"><?php echo esc_html( (string) $pt_c[1] ); ?></a><br><span class="mono pt-cty-sub"><?php echo esc_html( $pt_n( $pt_c[2] ) . ' · ' . number_format( (float) $pt_c[3], 1 ) . '%' ); ?></span><?php endif; ?></td>
					<?php endforeach; ?></tr>
				<?php endfor; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Under each period: all permanent residents in the per-country source. * The 1960s start in 1964 and the current decade is not complete. Percentages are shares of each period’s total.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="gaps" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Coverage and known gaps', 'publictech-terminal' ); ?></h3></div>
		<div class="bd">
			<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
				<li><?php esc_html_e( 'No per-country figures exist here for 1960 to 1963; the national total does (see the overview).', 'publictech-terminal' ); ?></li>
				<li><?php printf( esc_html__( '1964–1979 come from the printed Immigration Statistics reports (MP22-1). They list the larger source countries only and count people by country of last permanent residence, citizenship or birth. Each year uses the basis that lists the most countries and adds up exactly to the printed total. No table by country of birth was found for %s.', 'publictech-terminal' ), esc_html( implode( ', ', array_map( 'intval', (array) ( $pt_p['mp22_birth_missing'] ?? [] ) ) ) ?: '—' ) ); ?></li>
				<li><?php esc_html_e( 'From 1980: IRCC, by country of citizenship (the 1980–2015 table to 2014, IRCC open data from 2015, rounded to the nearest 5 with counts of 1 to 4 left out).', 'publictech-terminal' ); ?></li>
				<li><?php esc_html_e( 'Former states (the USSR, Yugoslavia, Czechoslovakia) are kept as themselves, never split among their successors. Stateless people and people with no stated country are in no country’s figure: they are in the “Not attributed” column below (the largest year is 1980).', 'publictech-terminal' ); ?></li>
			</ul>
			<details class="pt-imm-details"><summary><?php esc_html_e( 'Table: totals and basis per year', 'publictech-terminal' ); ?></summary>
				<div class="pt-cty-scroll" style="max-height:320px">
				<table class="pt-cty-table compact">
					<thead><tr><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Per-country source', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'In countries with a page', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Not attributed', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Statistics Canada', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Basis', 'publictech-terminal' ); ?></th></tr></thead>
					<tbody><?php foreach ( array_reverse( (array) ( $pt_p['totals'] ?? [] ) ) as $pt_t ) : ?><tr><td class="mono"><?php echo (int) $pt_t[0]; ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_t[1] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_t[2] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_t[3] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_t[5] ) ); ?></td><td><?php echo esc_html( $pt_basis[ $pt_t[4] ] ?? '—' ); ?></td></tr><?php endforeach; ?></tbody>
				</table>
				</div>
			</details>
		</div>
	</div>

	<?php
	$pt_imm_dataset = __( 'Permanent residents by country', 'publictech-terminal' );
	$pt_imm_notes   = [];
	require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-sources.php';
	?>
	<?php endif; ?>
</section>
</main>

<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [
	'page'      => 'pr_countries',
	'years'     => $pt_years,
	'countries' => $pt_rows,
	'totals'    => $pt_p['totals'] ?? [],
	'countryUrl' => home_url( '/country/' ),
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
