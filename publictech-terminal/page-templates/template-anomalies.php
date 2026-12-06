<?php
/**
 * Template Name: Statistical Anomalies
 *
 * Computer-generated statistical anomalies in the federal grants and contributions data, by department
 * (PublicTech\Core\Anomalies): first digits against Benford's law, and agreements bunched in March. Shown
 * apart from the human-filed audit flags, with a methods note. None of it is evidence of wrongdoing.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Anomalies;

add_action( 'wp_enqueue_scripts', static function () {
	wp_enqueue_style( 'publictech-flags', PUBLICTECH_TERMINAL_URL . 'assets/css/flags.css', [], PUBLICTECH_TERMINAL_VERSION );
} );
add_action( 'wp_head', static function () {
	printf( '<meta name="description" content="%s">' . "\n", esc_attr__( 'Computer-generated statistical anomalies in federal grants and contributions, by department: Benford first-digit tests and fiscal-year-end (March) peaks. Not evidence of wrongdoing.', 'publictech-terminal' ) );
} );

$pt_all   = Anomalies::open();
$pt_orgs  = array_values( array_unique( array_map( static fn( $r ) => (string) $r['org'], $pt_all ) ) );
$pt_pick  = isset( $_GET['dept'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['dept'] ) ) : '';
$pt_pick  = in_array( $pt_pick, $pt_orgs, true ) ? $pt_pick : '';
$pt_rows  = '' === $pt_pick ? $pt_all : array_values( array_filter( $pt_all, static fn( $r ) => $r['org'] === $pt_pick ) );
$pt_by    = [];
foreach ( $pt_rows as $r ) {
	$pt_by[ (string) $r['org'] ][] = $r;
}
$pt_last  = get_option( Anomalies::LAST_OPTION );
$pt_month = [ 'J', 'F', 'M', 'A', 'M', 'J', 'J', 'A', 'S', 'O', 'N', 'D' ];

/** Bars: observed (filled) and expected (dashed line), each scaled to the larger of the two series. */
$pt_bars = static function ( array $obs, array $exp, string $cls, array $labels ): void {
	$max = max( 0.0001, max( array_merge( array_map( 'floatval', $obs ), array_map( 'floatval', $exp ) ) ) );
	echo '<div class="pt-anom-bars ' . esc_attr( $cls ) . '" aria-hidden="true">';
	foreach ( $obs as $i => $o ) {
		$e = (float) ( $exp[ $i ] ?? 0 );
		printf(
			'<div class="pt-anom-bar"><div class="o" style="height:%1$.1f%%"></div>%2$s</div>',
			100 * (float) $o / $max,
			$e > 0 ? sprintf( '<div class="e" style="bottom:%.1f%%"></div>', 100 * $e / $max ) : ''
		);
	}
	echo '</div><div class="pt-anom-axis ' . esc_attr( $cls ) . '" aria-hidden="true">';
	foreach ( $labels as $l ) {
		echo '<span>' . esc_html( (string) $l ) . '</span>';
	}
	echo '</div>';
};

/** One anomaly. */
$pt_render = static function ( array $r ) use ( $pt_bars, $pt_month ): void {
	$pt_d = (array) $r['detail'];
	?>
			<div class="pt-anom-row" id="anomaly-<?php echo (int) $r['id']; ?>">
				<h3><?php echo esc_html( Anomalies::test_label( (string) $r['test'] ) ); ?> · <?php echo esc_html( Anomalies::fy_label( (int) $r['fy'] ) ); ?></h3>
				<p><?php echo esc_html( Anomalies::describe( $r ) ); ?></p>
				<?php
				if ( 'benford_first_digit' === $r['test'] && ! empty( $pt_d['observed'] ) ) {
					$pt_bars( (array) $pt_d['observed'], (array) ( $pt_d['expected'] ?? [] ), 'd9', range( 1, 9 ) );
					echo '<p class="pt-anom-key"><span class="k-o"></span>' . esc_html__( 'share of values starting with each digit', 'publictech-terminal' ) . '<span class="k-e"></span>' . esc_html__( 'Benford\'s law', 'publictech-terminal' ) . '</p>';
				} elseif ( 'march_spike' === $r['test'] && ! empty( $pt_d['months'] ) ) {
					// Fiscal-year order, April to March.
					$pt_m   = array_values( (array) $pt_d['months'] );
					$pt_fy  = array_merge( array_slice( $pt_m, 3 ), array_slice( $pt_m, 0, 3 ) );
					$pt_tot = max( 1, array_sum( $pt_fy ) );
					$pt_obs = array_map( static fn( $v ) => $v / $pt_tot, $pt_fy );
					$pt_exp = array_fill( 0, 12, 0.0 );
					$pt_exp[11] = (float) ( $pt_d['baseline'] ?? 0 );
					$pt_bars( $pt_obs, $pt_exp, 'm12', array_merge( array_slice( $pt_month, 3 ), array_slice( $pt_month, 0, 3 ) ) );
					echo '<p class="pt-anom-key"><span class="k-o"></span>' . esc_html__( 'share of the year\'s agreements by start month, April to March', 'publictech-terminal' ) . '<span class="k-e"></span>' . esc_html__( 'usual March share', 'publictech-terminal' ) . '</p>';
				}
				?>
				<div class="pt-anom-stats"><?php
					echo esc_html( sprintf(
						/* translators: 1: test statistic name and value, 2: adjusted p-value, 3: first seen date */
						__( '%1$s · adjusted p %2$s · first seen %3$s', 'publictech-terminal' ),
						'benford_first_digit' === $r['test'] ? sprintf( 'chi-square %s', number_format( (float) $r['statistic'], 1 ) ) : sprintf( 'z %s', number_format( (float) $r['statistic'], 1 ) ),
						(float) $r['p_adjusted'] < 0.0001 ? '< 0.0001' : number_format( (float) $r['p_adjusted'], 4 ),
						mysql2date( get_option( 'date_format' ), (string) $r['first_seen'] )
					) );
				?></div>
			</div>
	<?php
};

get_header();
?>
<main id="pt-main" tabindex="-1">
<section class="view active pt-flags" data-pt-view="anomalies">
	<h1><?php esc_html_e( 'Statistical anomalies', 'publictech-terminal' ); ?></h1>
	<p class="pt-flags-lede"><?php esc_html_e( 'Patterns in the federal grants and contributions data that a computer test found unusual, by department. They are worth a look, nothing more. A statistical anomaly is not evidence of wrongdoing: most have ordinary explanations, such as programs that pay fixed amounts or sign agreements on a yearly cycle.', 'publictech-terminal' ); ?></p>

	<?php $pt_split_current = 'anomalies'; require PUBLICTECH_TERMINAL_DIR . 'parts/flags-split.php'; ?>

	<div class="panel corner" style="border-color:var(--warn)">
		<div class="hd"><h3>◇ <?php esc_html_e( 'How to read this page', 'publictech-terminal' ); ?></h3><span class="meta"><span class="pt-flag-badge machine"><?php esc_html_e( 'Computer-generated', 'publictech-terminal' ); ?></span></span></div>
		<div class="bd pt-flags-note">
			<p><?php esc_html_e( 'Nobody has reviewed these one by one. They come from two tests run every week on the Government of Canada\'s published grants and contributions (original agreements, $10 or more):', 'publictech-terminal' ); ?></p>
			<ul style="margin:0 0 8px;padding-left:18px">
				<li><?php esc_html_e( 'First digits: in many kinds of naturally occurring amounts, about 30% start with 1 and under 5% with 9 (Benford\'s law). A department whose amounts start with other digits far more often than that is listed.', 'publictech-terminal' ); ?></li>
				<li><?php esc_html_e( 'March: the federal fiscal year ends on 31 March. A department that starts many more agreements in March than in its other years, or that starts a large share of all its agreements in March, is listed.', 'publictech-terminal' ); ?></li>
			</ul>
			<p><?php esc_html_e( 'Fixed grant amounts (for example $1,000 or $5,000 per recipient) do not follow Benford\'s law, and many programs approve funding near the end of the fiscal year by design. The full method is at the bottom of this page.', 'publictech-terminal' ); ?></p>
		</div>
	</div>

	<?php if ( $pt_orgs ) : ?>
	<form class="pt-anom-filter" method="get" action="<?php echo esc_url( get_permalink() ); ?>">
		<label for="pt-anom-dept"><?php esc_html_e( 'Department', 'publictech-terminal' ); ?></label>
		<select id="pt-anom-dept" name="dept">
			<option value=""><?php echo esc_html( sprintf( __( 'All departments (%s)', 'publictech-terminal' ), number_format_i18n( count( $pt_orgs ) ) ) ); ?></option>
			<?php foreach ( $pt_orgs as $pt_o ) : ?><option value="<?php echo esc_attr( $pt_o ); ?>"<?php selected( $pt_pick, $pt_o ); ?>><?php echo esc_html( \PublicTech\Core\one_language( $pt_o ) ); ?></option><?php endforeach; ?>
		</select>
		<button type="submit"><?php esc_html_e( 'Show', 'publictech-terminal' ); ?></button>
	</form>
	<?php endif; ?>

	<?php if ( ! $pt_by ) : ?>
		<div class="panel corner"><div class="bd pt-flags-note"><p><?php esc_html_e( 'No statistical anomalies are open right now.', 'publictech-terminal' ); ?></p></div></div>
	<?php endif; ?>

	<?php foreach ( $pt_by as $pt_org => $pt_list ) : ?>
		<div class="panel corner pt-anom-dept">
			<div class="hd"><h2><?php echo esc_html( \PublicTech\Core\one_language( $pt_org ) ); ?></h2><span class="meta"><?php echo esc_html( number_format_i18n( count( $pt_list ) ) ); ?></span></div>
			<div class="bd">
			<?php
			// Department-wide results first; first-digit results for single years are folded away, because a
			// department that differs over all years usually differs in most of them too.
			$pt_years = array_values( array_filter( $pt_list, static fn( $r ) => 'benford_first_digit' === $r['test'] && (int) $r['fy'] > 0 ) );
			$pt_top   = array_values( array_filter( $pt_list, static fn( $r ) => ! ( 'benford_first_digit' === $r['test'] && (int) $r['fy'] > 0 ) ) );
			foreach ( $pt_top as $r ) {
				$pt_render( $r );
			}
			if ( $pt_years ) : ?>
				<details class="pt-anom-years"<?php echo $pt_top ? '' : ' open'; ?>>
					<summary><?php echo esc_html( sprintf(
						/* translators: %s: number of fiscal years */
						_n( 'First digits differ from Benford\'s law in %s fiscal year', 'First digits differ from Benford\'s law in %s fiscal years', count( $pt_years ), 'publictech-terminal' ),
						number_format_i18n( count( $pt_years ) )
					) ); ?></summary>
					<?php foreach ( $pt_years as $r ) { $pt_render( $r ); } ?>
				</details>
			<?php endif; ?>
			</div>
		</div>
	<?php endforeach; ?>

	<div class="panel corner" id="methods">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Methods', 'publictech-terminal' ); ?></h3></div>
		<div class="bd pt-flags-note">
			<p><?php esc_html_e( 'Data: the Government of Canada\'s proactive disclosure of grants and contributions (Open Government Licence - Canada), as loaded on this site. Original agreements only (amendments left out), agreement values of $10 or more, grouped by the department that reported them and by the fiscal year (April to March) of the agreement start date. Complete fiscal years from 2018-19 are tested; earlier years hold a tenth or less of the agreements of later years, so their patterns mostly reflect which records were carried over. House of Commons expense data is never tested.', 'publictech-terminal' ); ?></p>
			<p><?php esc_html_e( 'First digits (Benford\'s law). For each department and fiscal year, and for each department over all years, with at least 300 values: the share of values starting with each digit 1 to 9 is compared with Benford\'s expected share, log10(1 + 1/d). Listed when both (1) the mean absolute deviation is above 0.015, the level Mark Nigrini (Benford\'s Law, 2012) calls nonconformity for first digits, and (2) the chi-square test with 8 degrees of freedom is significant after the correction below. With thousands of values the chi-square test alone flags tiny differences, so the deviation must also be large.', 'publictech-terminal' ); ?></p>
			<p><?php esc_html_e( 'March. For each department and fiscal year with at least 100 agreements: the share that start in March is compared with the same department\'s March share in all its other years (at least 300 agreements). Listed when the share is at least 1.5 times the usual share, at least 5 percentage points higher, and significant in a one-sided binomial test after the correction below. Separately, a department\'s March share over all years (at least 300 agreements) is compared with an even spread over the year (31 of 365 days, about 8.5%); listed when it is at least twice that and significant.', 'publictech-terminal' ); ?></p>
			<p><?php esc_html_e( 'Many tests at once. Every test in a run is corrected together with the Benjamini-Hochberg method, keeping the expected share of false discoveries at 1% (q = 0.01). The adjusted p-value is shown with each anomaly.', 'publictech-terminal' ); ?></p>
			<p><?php esc_html_e( 'Updates. The tests run every week. An anomaly that no longer meets the thresholds after a data update is removed from this page.', 'publictech-terminal' ); ?>
			<?php if ( is_array( $pt_last ) && ! empty( $pt_last['at'] ) ) :
				echo ' ' . esc_html( sprintf(
					/* translators: 1: date, 2: number of tests, 3: first fiscal year, 4: last fiscal year */
					__( 'Last run %1$s: %2$s tests on fiscal years %3$s to %4$s.', 'publictech-terminal' ),
					mysql2date( get_option( 'date_format' ), (string) $pt_last['at'] ),
					number_format_i18n( (int) ( $pt_last['tested'] ?? 0 ) ),
					Anomalies::fy_label( (int) ( $pt_last['fiscal_years'][0] ?? 0 ) ),
					Anomalies::fy_label( (int) ( $pt_last['fiscal_years'][1] ?? 0 ) )
				) );
			endif; ?></p>
		</div>
	</div>
</section>
</main>
<?php
get_footer();
