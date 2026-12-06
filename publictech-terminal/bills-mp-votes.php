<?php
/**
 * One MP's recorded House of Commons votes on federal bills.
 *
 * Routed by \PublicTech\Core\Bill_Pages (/bills/votes/<politician_id>/). Data comes from
 * Bill_Pages::mp_votes().
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Bill_Pages;

$pt_bp  = Bill_Pages::instance();
$pt_pid = Bill_Pages::mp_pid();
$pt_all = ! empty( $_GET['all'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public view toggle
$pt_mp  = $pt_bp->mp_votes( $pt_pid, $pt_all ) ?? [];

$pt_name    = (string) ( $pt_mp['name'] ?? '' );
$pt_mp_url  = (string) ( $pt_mp['mp_url'] ?? '' );
$pt_former  = ! empty( $pt_mp['former'] );
$pt_totals  = (array) ( $pt_mp['totals'] ?? [] );
$pt_rows    = (array) ( $pt_mp['rows'] ?? [] );

$pt_t_votes   = (int) ( $pt_totals['votes'] ?? 0 );
$pt_t_yea     = (int) ( $pt_totals['yea'] ?? 0 );
$pt_t_nay     = (int) ( $pt_totals['nay'] ?? 0 );
$pt_t_paired  = (int) ( $pt_totals['paired'] ?? 0 );
$pt_t_absent  = (int) ( $pt_totals['absent'] ?? 0 );
$pt_t_dissent = (int) ( $pt_totals['dissent'] ?? 0 );

$pt_base_url = Bill_Pages::mp_votes_url( $pt_pid );
$pt_all_url  = add_query_arg( 'all', '1', $pt_base_url );

$pt_lmia_crumb = [
	[ __( 'Parliament', 'publictech-terminal' ), null ],
	[ __( 'Bills', 'publictech-terminal' ), Bill_Pages::index_url() ],
	[ $pt_name, $pt_mp_url ?: null ],
];
/* translators: %s: Member of Parliament name */
$pt_lmia_title = sprintf( __( 'Recorded votes on bills: %s', 'publictech-terminal' ), $pt_name );
$pt_lmia_tags  = $pt_former ? [ __( 'Former MP', 'publictech-terminal' ) ] : [];
$pt_lmia_lede  = $pt_all
	? __( 'All recorded House of Commons votes cast by this member on federal bills since 2006, including amendments and procedural motions. Most stages pass without a recorded division.', 'publictech-terminal' )
	: __( 'Recorded House of Commons votes cast by this member on federal bills themselves since 2006, such as second reading, third reading and report stage concurrence. Most stages pass without a recorded division.', 'publictech-terminal' );
/* translators: %s: formatted count of recorded votes */
$pt_lmia_asof  = sprintf( __( 'HOUSE OF COMMONS · %s RECORDED VOTES', 'publictech-terminal' ), number_format_i18n( $pt_t_votes ) );

require PUBLICTECH_TERMINAL_DIR . 'parts/bills-assets.php';
get_header();
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-bills" data-pt-view="bills-mp-votes">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner">
			<div class="lab"><?php esc_html_e( 'Recorded votes', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_t_votes ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( $pt_all ? __( 'all bill votes', 'publictech-terminal' ) : __( 'votes on bills themselves', 'publictech-terminal' ) ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Yea', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_t_yea ) ); ?></div>
			<div class="delta dim"><?php
				/* translators: %s: number of paired votes */
				echo esc_html( sprintf( __( '%s paired', 'publictech-terminal' ), number_format_i18n( $pt_t_paired ) ) );
			?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Nay', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_t_nay ) ); ?></div>
			<div class="delta dim"><?php
				/* translators: %s: number of recorded divisions where the MP did not vote */
				echo esc_html( sprintf( __( '%s did not vote', 'publictech-terminal' ), number_format_i18n( $pt_t_absent ) ) );
			?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Against own party', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_t_dissent ) ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'voted against party majority', 'publictech-terminal' ); ?></div>
		</div>
	</div>

	<div class="pt-imm-links" style="margin-bottom:14px">
		<?php if ( $pt_all ) : ?>
			<a class="pt-cty-tag" href="<?php echo esc_url( $pt_base_url ); ?>"><?php esc_html_e( 'Votes on bills themselves', 'publictech-terminal' ); ?></a>
			<span class="pt-cty-tag t-immigration" aria-current="page"><?php esc_html_e( 'All recorded votes on bills, including amendments and procedure', 'publictech-terminal' ); ?></span>
		<?php else : ?>
			<span class="pt-cty-tag t-immigration" aria-current="page"><?php esc_html_e( 'Votes on bills themselves', 'publictech-terminal' ); ?></span>
			<a class="pt-cty-tag" href="<?php echo esc_url( $pt_all_url ); ?>"><?php esc_html_e( 'All recorded votes on bills, including amendments and procedure', 'publictech-terminal' ); ?></a>
		<?php endif; ?>
		<?php if ( $pt_mp_url ) : ?>
			<a class="pt-cty-tag" href="<?php echo esc_url( $pt_mp_url ); ?>"><?php esc_html_e( 'MP profile', 'publictech-terminal' ); ?></a>
		<?php endif; ?>
	</div>

	<div class="panel corner" id="bills-mp-votes" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Recorded votes, newest first', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php
				/* translators: %s: number of rows shown */
				echo esc_html( sprintf( __( '%s VOTES', 'publictech-terminal' ), number_format_i18n( count( $pt_rows ) ) ) );
			?></span>
		</div>
		<div class="bd">
			<div class="pt-imm-controls">
				<input type="search" class="pt-cty-filter" data-pt-filter="#ptBillsMpVotes" placeholder="<?php esc_attr_e( 'Filter by bill, title, stage or vote', 'publictech-terminal' ); ?>" aria-label="<?php esc_attr_e( 'Filter recorded votes', 'publictech-terminal' ); ?>">
				<button type="button" class="pt-cty-tag pt-imm-csv" data-pt-bills-csv="#ptBillsMpVotes"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button>
			</div>
			<div class="pt-cty-scroll" style="max-height:680px">
			<table class="pt-cty-table compact sortable" id="ptBillsMpVotes">
				<thead>
					<tr>
						<th data-sort="text"><?php esc_html_e( 'Date', 'publictech-terminal' ); ?></th>
						<th data-sort="text"><?php esc_html_e( 'Bill', 'publictech-terminal' ); ?></th>
						<th data-sort="text"><?php esc_html_e( 'Title', 'publictech-terminal' ); ?></th>
						<th data-sort="text"><?php esc_html_e( 'Stage', 'publictech-terminal' ); ?></th>
						<th data-sort="text"><?php esc_html_e( 'Vote', 'publictech-terminal' ); ?></th>
						<th data-sort="text"><?php esc_html_e( 'Result', 'publictech-terminal' ); ?></th>
						<th data-sort="text"><?php esc_html_e( 'Party at the time', 'publictech-terminal' ); ?></th>
						<th data-sort="text"><?php esc_html_e( 'Against own party', 'publictech-terminal' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $pt_rows ) : ?>
					<tr><td colspan="8" class="pt-cty-empty"><?php esc_html_e( 'No recorded votes in this view.', 'publictech-terminal' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $pt_rows as $pt_r ) :
						$pt_dn = mb_strtolower(
							trim(
								(string) ( $pt_r['number'] ?? '' ) . ' '
								. (string) ( $pt_r['title'] ?? '' ) . ' '
								. (string) ( $pt_r['type_label'] ?? '' ) . ' '
								. (string) ( $pt_r['vote_label'] ?? '' )
							)
						);
						?>
						<tr data-name="<?php echo esc_attr( $pt_dn ); ?>">
							<td class="mono" data-v="<?php echo esc_attr( (string) ( $pt_r['date'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['date'] ?? '' ) ); ?></td>
							<td class="mono" data-v="<?php echo esc_attr( (string) ( $pt_r['number'] ?? '' ) ); ?>"><a href="<?php echo esc_url( (string) ( $pt_r['bill_url'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['number'] ?? '' ) ); ?></a> <span class="pt-cty-sub"><?php echo esc_html( (string) ( $pt_r['session'] ?? '' ) ); ?></span></td>
							<td data-v="<?php echo esc_attr( (string) ( $pt_r['title'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['title'] ?? '' ) ); ?></td>
							<td data-v="<?php echo esc_attr( (string) ( $pt_r['type_label'] ?? '' ) ); ?>"><a href="<?php echo esc_url( (string) ( $pt_r['vote_url'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['type_label'] ?? '' ) ); ?></a></td>
							<td class="mono" data-v="<?php echo esc_attr( (string) ( $pt_r['vote_label'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['vote_label'] ?? '' ) ); ?></td>
							<td data-v="<?php echo esc_attr( (string) ( $pt_r['result_label'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['result_label'] ?? '' ) ); ?></td>
							<td data-v="<?php echo esc_attr( (string) ( $pt_r['party'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['party'] ?? '' ) ); ?></td>
							<td data-v="<?php echo ! empty( $pt_r['dissent'] ) ? '1' : '0'; ?>"><?php echo ! empty( $pt_r['dissent'] ) ? esc_html__( 'Yes', 'publictech-terminal' ) : ''; ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			</div>
		</div>
	</div>

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/bills-notes.php'; ?>
</section>
</main>

<script id="ptBillsData" type="application/json"><?php
echo wp_json_encode( [ 'page' => 'mp' ], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
