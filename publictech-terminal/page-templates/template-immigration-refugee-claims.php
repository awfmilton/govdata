<?php
/**
 * Template Name: PT — Immigration: Refugee Claims
 *
 * Refugee protection claims at the Immigration and Refugee Board (Refugee Protection Division), 2013 to the current
 * year: claims referred, accepted, rejected, abandoned, withdrawn and pending; acceptance rates; claims by country of
 * alleged persecution.
 *
 * Every number comes from the 'refugee_claims' payload (grantconts.imm_report). The period switch redraws the country
 * table from that payload. Data: govdata.ca — Refugee claims, see /attribution/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_ip    = Immigration_Pages::instance();
$pt_imm_p = $pt_ip->payload( 'refugee_claims' ) ?? [];
$pt_r     = $pt_imm_p;
$pt_nat   = (array) ( $pt_r['national'] ?? [] );
$pt_n     = static fn( $v ): string => null === $v ? '—' : number_format( (float) $v );
$pt_cell  = static fn( $v ): string => null === $v ? '<5' : number_format( (int) $v );
$pt_rate  = static fn( $v, $approx = false ): string => null === $v ? '—' : ( $approx ? '≈' : '' ) . number_format( (float) $v, 1 ) . '%';
$pt_full  = array_values( array_filter( $pt_nat, static fn( $x ) => ! empty( $x[11] ) ) );
$pt_lastf = $pt_full ? end( $pt_full ) : null;
$pt_cur   = ( $pt_nat && empty( end( $pt_nat )[11] ) ) ? end( $pt_nat ) : null;
$pt_per   = (array) ( $pt_r['periods'] ?? [] );
$pt_def   = '';
foreach ( $pt_per as $pt_x ) { if ( empty( $pt_x['partial'] ) ) { $pt_def = (string) $pt_x['key']; break; } }

$pt_imm_key   = 'refugee_claims';
$pt_imm_title = __( 'Refugee claims', 'publictech-terminal' );
$pt_imm_lede  = __( 'Claims for refugee protection made in Canada and sent to the Immigration and Refugee Board: how many arrive each year, how the Board decides them, how many are waiting, and the countries claimants say they fear persecution in.', 'publictech-terminal' );
$pt_imm_asof  = $pt_r ? sprintf( __( 'IRB TABLES TO %1$s · RETRIEVED %2$s', 'publictech-terminal' ), $pt_cur ? strtoupper( (string) $pt_cur[1] ) : (string) ( $pt_lastf[0] ?? '' ), (string) ( $pt_r['fetched_at'] ?? '' ) ) : '';

require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-assets.php';
get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm" data-pt-view="immigration-refugee-claims" data-pt-tour-page="immigration-refugees">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-hero.php'; ?>

	<?php if ( $pt_r && $pt_lastf ) : ?>
	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner"><div class="lab"><?php printf( esc_html__( 'Claims referred, %d', 'publictech-terminal' ), (int) $pt_lastf[0] ); ?></div><div class="val"><?php echo esc_html( $pt_n( $pt_lastf[2] ) ); ?></div><div class="delta dim"><?php echo esc_html( $pt_cur ? sprintf( __( '%1$s in %2$s', 'publictech-terminal' ), $pt_n( $pt_cur[2] ), (string) $pt_cur[1] ) : '' ); ?></div></div>
		<div class="kpi"><div class="lab"><?php printf( esc_html__( 'Claims finalized, %d', 'publictech-terminal' ), (int) $pt_lastf[0] ); ?></div><div class="val"><?php echo esc_html( $pt_n( $pt_lastf[7] ) ); ?></div><div class="delta dim"><?php printf( esc_html__( '%1$s accepted · %2$s rejected', 'publictech-terminal' ), esc_html( $pt_n( $pt_lastf[3] ) ), esc_html( $pt_n( $pt_lastf[4] ) ) ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Accepted, of claims decided on the merits', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( $pt_rate( $pt_lastf[9] ) ); ?></div><div class="delta dim"><?php printf( esc_html__( '%1$s of all finalized claims (%2$d)', 'publictech-terminal' ), esc_html( $pt_rate( $pt_lastf[10] ) ), (int) $pt_lastf[0] ); ?></div></div>
		<div class="kpi"><div class="lab"><?php esc_html_e( 'Claims pending', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( $pt_n( ( $pt_cur ?: $pt_lastf )[8] ) ); ?></div><div class="delta dim"><?php echo esc_html( $pt_cur ? sprintf( __( 'end of %s', 'publictech-terminal' ), (string) $pt_cur[1] ) : sprintf( __( 'end of %d', 'publictech-terminal' ), (int) $pt_lastf[0] ) ); ?></div></div>
	</div>

	<div class="panel corner" id="trend" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php printf( esc_html__( 'Claims per year, %1$d–%2$d', 'publictech-terminal' ), (int) ( $pt_r['years'][0] ?? 0 ), (int) ( $pt_r['years'][1] ?? 0 ) ); ?></h3>
			<span class="meta"><?php esc_html_e( 'IRB · REFUGEE PROTECTION DIVISION', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="pt-cty-two">
				<div><div class="mono pt-cty-sub"><?php esc_html_e( 'Claims referred, decided and pending', 'publictech-terminal' ); ?></div><div class="chart-host" id="ptImmIrb" style="height:270px"></div></div>
				<div><div class="mono pt-cty-sub"><?php esc_html_e( 'Acceptance rate (%)', 'publictech-terminal' ); ?></div><div class="chart-host" id="ptImmIrbRate" style="height:270px"></div></div>
			</div>
			<p class="pt-cty-note"><?php esc_html_e( 'Complete calendar years; the current year is in the table only. “Referred”: new claims sent to the Board that year. “Finalized” = accepted + rejected + abandoned + withdrawn or otherwise closed, in that year, whenever the claim was made. “Pending”: claims waiting at the end of the period.', 'publictech-terminal' ); ?></p>
			<div class="pt-cty-scroll" style="max-height:380px;margin-top:10px">
			<table class="pt-cty-table compact">
				<thead><tr><th><?php esc_html_e( 'Year', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Referred', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Accepted', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Rejected', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Abandoned', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Withdrawn / other', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Finalized', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Pending', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Accepted (merits)', 'publictech-terminal' ); ?></th><th><?php esc_html_e( 'Accepted (all finalized)', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( array_reverse( $pt_nat ) as $pt_x ) : ?>
					<tr><td class="mono"><?php echo esc_html( (string) $pt_x[0] . ( empty( $pt_x[11] ) ? ' (' . (string) $pt_x[1] . ')' : '' ) ); ?></td>
					<?php for ( $pt_c = 2; $pt_c <= 8; $pt_c++ ) : ?><td class="mono"><?php echo esc_html( $pt_n( $pt_x[ $pt_c ] ) ); ?></td><?php endfor; ?>
					<td class="mono"><?php echo esc_html( $pt_rate( $pt_x[9] ) ); ?></td><td class="mono"><?php echo esc_html( $pt_rate( $pt_x[10] ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</div>
	</div>

	<div class="panel corner" id="countries" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'By country of alleged persecution', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'CLAIMS AND DECISIONS', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="pt-imm-controls">
				<div class="pt-cty-toggle mono" role="group" aria-label="<?php esc_attr_e( 'Period', 'publictech-terminal' ); ?>">
					<?php foreach ( $pt_per as $pt_x ) : ?><button type="button" data-pt-irb-period="<?php echo esc_attr( (string) $pt_x['key'] ); ?>" class="<?php echo (string) $pt_x['key'] === $pt_def ? 'on' : ''; ?>"><?php echo esc_html( (string) $pt_x['label'] ); ?></button><?php endforeach; ?>
				</div>
				<input type="search" id="ptImmIrbFilter" class="pt-cty-filter" data-pt-filter="#ptImmIrbTable" placeholder="<?php esc_attr_e( 'Filter countries…', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter countries', 'publictech-terminal' ); ?>">
			</div>
			<div class="pt-cty-scroll" style="max-height:520px">
			<table class="pt-cty-table sortable" id="ptImmIrbTable">
				<thead><tr><th data-sort="text"><?php esc_html_e( 'Country', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Referred', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Accepted', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Rejected', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Abandoned', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Withdrawn / other', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Pending at end', 'publictech-terminal' ); ?></th><th data-sort="num"><?php esc_html_e( 'Accepted (merits)', 'publictech-terminal' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) ( $pt_r['tables'][ $pt_def ] ?? [] ) as $pt_x ) : ?>
					<tr data-name="<?php echo esc_attr( strtolower( (string) $pt_x[1] ) ); ?>">
						<td data-v="<?php echo esc_attr( (string) $pt_x[1] ); ?>"><?php if ( $pt_x[0] ) : ?><a href="<?php echo esc_url( (string) Immigration_Pages::country_url( $pt_x[0] ) ); ?>"><?php echo esc_html( (string) $pt_x[1] ); ?></a><?php else : echo esc_html( (string) $pt_x[1] ); endif; ?></td>
						<?php for ( $pt_c = 2; $pt_c <= 7; $pt_c++ ) : ?><td class="mono" data-v="<?php echo (int) $pt_x[ $pt_c ]; ?>"><?php echo esc_html( $pt_n( $pt_x[ $pt_c ] ) ); ?></td><?php endfor; ?>
						<td class="mono" data-v="<?php echo esc_attr( (string) ( null === $pt_x[8] ? -1 : (float) $pt_x[8] ) ); ?>"><?php echo esc_html( $pt_rate( $pt_x[8], ! empty( $pt_x[9] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="pt-cty-note"><?php printf( esc_html__( 'The IRB leaves counts of 1 to 4 blank; they count as 0 in these sums, and a rate marked ≈ includes such a blank. A rate is shown only when at least %d claims were decided on the merits (accepted + rejected). Claims are by the country the claimant fears persecution in, which is usually but not always their country of citizenship. “Unknown”, “(Blank)” and “Stateless” are the IRB’s own rows.', 'publictech-terminal' ), (int) ( $pt_r['min_decided'] ?? 20 ) ); ?></p>
		</div>
	</div>

	<div class="panel corner" id="top-trend" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Claims referred: the eight largest countries of the last five years', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'CLAIMS PER YEAR', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<div class="chart-host lg" id="ptImmIrbTop" style="height:300px"></div>
			<p class="pt-cty-note"><?php esc_html_e( 'The current, incomplete year is included as the last point of each line.', 'publictech-terminal' ); ?>
			<a href="<?php echo esc_url( Immigration_Pages::hansard_url( [ 'q' => 'refugee claimants' ] ) ); ?>"><?php esc_html_e( 'What MPs said about refugee claimants (Hansard) →', 'publictech-terminal' ); ?></a></p>
		</div>
	</div>

	<?php
	$pt_imm_dataset = __( 'Refugee claims', 'publictech-terminal' );
	$pt_imm_notes   = [ __( 'Accepted claimants become protected persons and can apply for permanent residence; they appear in the permanent-resident figures (category “Protected Person in Canada”) only when they do. Resettled refugees selected abroad do not make a claim and are not counted here.', 'publictech-terminal' ) ];
	require PUBLICTECH_TERMINAL_DIR . 'parts/immigration-sources.php';
	?>
	<?php endif; ?>
</section>
</main>

<script id="ptImmData" type="application/json"><?php
echo wp_json_encode( [
	'page'     => 'refugee_claims',
	'national' => $pt_nat,
	'tables'   => $pt_r['tables'] ?? new \stdClass(),
	'trend'    => $pt_r['trend'] ?? [],
	'complete' => $pt_r['complete_years'] ?? [],
	'countryUrl' => home_url( '/country/' ),
], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
