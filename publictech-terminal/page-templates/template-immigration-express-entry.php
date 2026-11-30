<?php
/**
 * Template Name: PT — Immigration: Express Entry Rounds
 *
 * Every Express Entry round of invitations since 2015: date, round type, invitations issued and the lowest
 * Comprehensive Ranking System (CRS) score invited; invitations per year by type; and the pool's CRS distribution.
 *
 * Every number comes from the 'express_entry' payload (grantconts.imm_report). Data: govdata.ca — Express Entry
 * rounds, see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip    = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'express_entry' ) ?? [];
$pt_e     = $pt_imm_p;
$pt_n     = static fn( $v ): string => null === $v ? '—' : number_format( (float) $v );
$pt_lat   = (array) ( $pt_e['latest'] ?? [] );
$pt_types = (array) ( $pt_e['types'] ?? [] );
$pt_yr    = (array) ( $pt_e['by_year'] ?? [] );
$pt_pool  = is_array( $pt_e['pool'] ?? null ) ? $pt_e['pool'] : null;
$pt_round = (string) ( $pt_e['round_url'] ?? '' );

$pt_imm_key   = 'express_entry';
$pt_imm_title = __( 'Express Entry rounds of invitations', 'publictech-terminal' );
$pt_imm_lede  = __( 'Express Entry is how IRCC selects most skilled-worker immigrants: candidates in the pool get a Comprehensive Ranking System (CRS) score, and each round invites those at or above a cut-off to apply for permanent residence. Every round since 2015.', 'publictech-terminal' );
$pt_imm_asof  = $pt_e ? sprintf( __( 'LATEST ROUND %1$s · RETRIEVED %2$s', 'publictech-terminal' ), (string) ( $pt_lat[1] ?? '' ), (string) ( $pt_e['fetched_at'] ?? '' ) ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm" data-pt-view="immigration-express-entry" data-pt-tour-page="immigration-express-entry">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_e && $pt_lat ) : $pt_ly = $pt_yr ? end( $pt_yr ) : null; ?>
	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner"><div class="lab"><?php esc_html_e( 'Latest round', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( (string) $pt_lat[1] ); ?></div><div class="delta dim"><?php echo esc_html( sprintf( '#%s · %s', (string) $pt_lat[0], (string) $pt_lat[2] ) ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Invitations · CRS cut-off', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( $pt_n( $pt_lat[4] ) . ' · ' . $pt_n( $pt_lat[5] ) ); ?></div><div class="delta dim"><?php esc_html_e( 'in the latest round', 'publictech-terminal' ); ?></div></div>
		<?php if ( $pt_ly ) : ?><div class="kpi"><div class="lab"><?php printf( esc_html__( 'Invitations in %d', 'publictech-terminal' ), (int) $pt_ly[0] ); ?></div><div class="val"><?php echo esc_html( $pt_n( $pt_ly[2] ) ); ?></div><div class="delta dim"><?php printf( esc_html__( 'in %d rounds so far', 'publictech-terminal' ), (int) $pt_ly[1] ); ?></div></div><?php endif; ?>
		<div class="kpi"><div class="lab"><?php printf( esc_html__( 'All rounds since %s', 'publictech-terminal' ), esc_html( substr( (string) ( $pt_e['first_date'] ?? '' ), 0, 4 ) ) ); ?></div><div class="val"><?php echo esc_html( $pt_n( $pt_e['total_invitations'] ?? null ) ); ?></div><div class="delta dim"><?php printf( esc_html__( 'invitations in %s rounds', 'publictech-terminal' ), esc_html( $pt_n( count( (array) $pt_e['draws'] ) ) ) ); ?></div></div>
	</div>

	<div class="panel corner" id="cutoffs" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'CRS cut-off of every round', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'LOWEST SCORE INVITED · DOT SIZE = INVITATIONS', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="chart-host lg" id="ptImmEe" style="height:340px"></div>
			<div class="legend mono pt-imm-legend" id="ptImmEeLegend"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'Provincial Nominee rounds invite candidates who already have a provincial nomination (worth 600 points), so their cut-offs sit far above the others. Round types are grouped by govdata.ca from IRCC’s round names; the table below shows each name as IRCC published it.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<div class="pt-cty-two" style="margin-bottom:14px">
		<div class="panel corner" id="per-year">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Invitations per year, by round type', 'publictech-terminal' ); ?></h3></div>
			<div class="bd">
				<div class="chart-host" id="ptImmEeYears" style="height:260px"></div>
				<div class="pt-cty-scroll" style="max-height:300px;margin-top:8px">
				<table class="pt-cty-table compact">
					<thead><tr><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Rounds', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Invitations', 'publictech-terminal' ); ?></th><?php foreach ( $pt_types as $pt_t ) : ?><th><?php echo esc_html( (string) $pt_t ); ?></th><?php endforeach; ?></tr></thead>
					<tbody><?php foreach ( array_reverse( $pt_yr ) as $pt_r ) : ?><tr><td class="mono"><?php echo (int) $pt_r[0]; ?></td><td class="mono"><?php echo (int) $pt_r[1]; ?></td><td class="mono"><?php echo esc_html( $pt_n( $pt_r[2] ) ); ?></td><?php foreach ( (array) $pt_r[3] as $pt_v ) : ?><td class="mono"><?php echo esc_html( $pt_v ? $pt_n( $pt_v ) : '—' ); ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
				</table>
				</div>
			</div>
		</div>
		<div class="panel corner" id="pool">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Candidates in the pool, by CRS score', 'publictech-terminal' ); ?></h3><?php if ( $pt_pool ) : ?><span class="meta"><?php echo esc_html( sprintf( __( 'AS OF %s', 'publictech-terminal' ), (string) $pt_pool['as_of'] ) ); ?></span><?php endif; ?></div>
			<div class="bd">
				<?php if ( $pt_pool ) : ?>
					<div class="chart-host" id="ptImmEePool" style="height:260px"></div>
					<p class="pt-cty-note"><?php printf( esc_html__( '%1$s candidates in the pool on %2$s, as published with round #%3$s. The bands are IRCC’s.', 'publictech-terminal' ), esc_html( $pt_n( $pt_pool['total'] ) ), esc_html( (string) $pt_pool['as_of'] ), esc_html( (string) $pt_pool['draw'] ) ); ?></p>
					<h4 class="pt-cty-h4"><?php esc_html_e( 'Size of the pool over time', 'publictech-terminal' ); ?></h4>
					<div class="chart-host" id="ptImmEePoolSize" style="height:180px"></div>
				<?php else : ?>
					<p class="pt-cty-note"><?php esc_html_e( 'IRCC has not published a pool distribution with the recent rounds.', 'publictech-terminal' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<div class="panel corner" id="rounds" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Every round', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'NEWEST FIRST', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<input type="search" id="ptImmEeFilter" class="pt-cty-filter" data-pt-filter="#ptImmEeTable" placeholder="<?php esc_attr_e( 'Filter by round name or year…', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter rounds', 'publictech-terminal' ); ?>">
			<div class="pt-cty-scroll" style="max-height:520px">
			<table class="pt-cty-table compact sortable" id="ptImmEeTable">
				<thead><tr><th data-sort="num">#</th><th data-sort="text"><?php esc_html_e( 'Date', 'publictech-terminal' ); ?></th><th data-sort="text"><?php esc_html_e( 'Round (IRCC’s name)', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Invitations', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'CRS cut-off', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $pt_e['draws'] as $pt_d ) : ?>
					<tr data-name="<?php echo esc_attr( strtolower( $pt_d[1] . ' ' . $pt_d[2] . ' ' . $pt_d[3] ) ); ?>">
						<td class="mono" data-v="<?php echo (int) $pt_d[0]; ?>"><a href="<?php echo esc_url( $pt_round . rawurlencode( (string) $pt_d[0] ) ); ?>" rel="noopener"><?php echo esc_html( (string) $pt_d[0] ); ?></a></td>
						<td class="mono" data-v="<?php echo esc_attr( (string) $pt_d[1] ); ?>"><?php echo esc_html( (string) $pt_d[1] ); ?></td>
						<td data-v="<?php echo esc_attr( (string) $pt_d[2] ); ?>"><?php echo esc_html( (string) $pt_d[2] ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_d[4]; ?>"><?php echo esc_html( $pt_n( $pt_d[4] ) ); ?></td>
						<td class="mono" data-v="<?php echo (int) $pt_d[5]; ?>"><?php echo esc_html( $pt_n( $pt_d[5] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'The round number links to IRCC’s page for that round. An invitation is not an admission: invited candidates still apply, and those approved appear in the permanent-resident figures, mostly a year or more later.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<?php
	$pt_imm_dataset = __( 'Express Entry rounds', 'publictech-terminal' );
	$pt_imm_notes   = [];
	require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-sources.php';
	?>
	<?php endif; ?>
</section>
</main>

<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [
	'page'       => 'express_entry',
	'draws'      => $pt_e['draws'] ?? [],
	'types'      => $pt_types,
	'byYear'     => $pt_yr,
	'pool'       => $pt_pool,
	'poolSeries' => $pt_e['pool_series'] ?? [],
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
