<?php
/**
 * One recorded House of Commons vote on a federal bill: party breakdown chart and table,
 * plus the full MP-by-MP vote list.
 *
 * Routed by \PublicTech\Core\Bill_Pages (/bill/<session>/<number>/vote/<division>/).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Bill_Pages;

$pt_bp   = Bill_Pages::instance();
$pt_slug = Bill_Pages::slug();
$pt_div  = Bill_Pages::vote_number();
$pt_v    = ( '' !== $pt_slug && $pt_div > 0 ) ? ( $pt_bp->vote( $pt_slug, $pt_div ) ?? [] ) : [];
$pt_b    = is_array( $pt_v['bill'] ?? null ) ? $pt_v['bill'] : [];

require PUBLICTECH_TERMINAL_DIR . 'parts/bills-assets.php';
get_header();

if ( ! $pt_v || ! $pt_b ) :
	?>
	<main id="pt-main" tabindex="-1">
	<section class="view active pt-country pt-imm pt-bills" data-pt-view="bill-vote">
		<div class="panel corner" style="margin-bottom:14px">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Vote not found', 'publictech-terminal' ); ?></h3></div>
			<div class="bd">
				<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'We could not find a recorded vote at this address, or the bill database is temporarily unavailable.', 'publictech-terminal' ); ?></p>
				<p class="pt-cty-note">
					<?php if ( '' !== $pt_slug ) : ?>
						<a href="<?php echo esc_url( Bill_Pages::url( $pt_slug ) ); ?>"><?php esc_html_e( 'Back to the bill', 'publictech-terminal' ); ?></a> ·
					<?php endif; ?>
					<a href="<?php echo esc_url( Bill_Pages::index_url() ); ?>"><?php esc_html_e( 'Browse all federal bills', 'publictech-terminal' ); ?></a>
				</p>
			</div>
		</div>
	</section>
	</main>
	<?php
	get_footer();
	return;
endif;

$pt_num     = (string) ( $pt_b['number'] ?? '' );
$pt_session = (string) ( $pt_b['session'] ?? '' );
$pt_vnum    = (int) ( $pt_v['number'] ?? 0 );
$pt_vdate   = substr( (string) ( $pt_v['date'] ?? '' ), 0, 10 );

$pt_lmia_crumb = [
	[ __( 'Parliament', 'publictech-terminal' ), null ],
	[ __( 'Bills', 'publictech-terminal' ), Bill_Pages::index_url() ],
	[
		/* translators: %s: bill number such as C-3 */
		sprintf( __( 'Bill %s', 'publictech-terminal' ), $pt_num ),
		(string) ( $pt_b['url'] ?? '' ),
	],
	[
		/* translators: %d: division number */
		sprintf( __( 'Vote %d', 'publictech-terminal' ), $pt_vnum ),
		null,
	],
];

/* translators: 1: division number, 2: bill number, 3: vote type label */
$pt_lmia_title = sprintf( __( 'Vote %1$d on Bill %2$s: %3$s', 'publictech-terminal' ), $pt_vnum, $pt_num, (string) ( $pt_v['type_label'] ?? '' ) );
$pt_lmia_tags  = array_values(
	array_filter(
		[
			(string) ( $pt_v['result_label'] ?? '' ),
			'' !== $pt_session ? Bill_Pages::session_label( $pt_session ) : '',
			'' !== $pt_vdate ? Bill_Pages::fmt_date( $pt_vdate ) : '',
		]
	)
);
/* translators: 1: division number, 2: bill number, 3: bill title, 4: result label, 5: yea count, 6: nay count, 7: paired count */
$pt_lmia_lede = sprintf(
	__( 'Recorded House of Commons division %1$d on Bill %2$s (%3$s): %4$s, %5$s yea to %6$s nay, %7$s paired.', 'publictech-terminal' ),
	$pt_vnum,
	$pt_num,
	(string) ( $pt_b['title'] ?? '' ),
	(string) ( $pt_v['result_label'] ?? '' ),
	number_format_i18n( (int) ( $pt_v['yea'] ?? 0 ) ),
	number_format_i18n( (int) ( $pt_v['nay'] ?? 0 ) ),
	number_format_i18n( (int) ( $pt_v['paired'] ?? 0 ) )
);
/* translators: 1: division number, 2: vote date YYYY-MM-DD */
$pt_lmia_asof = sprintf( __( 'HOUSE OF COMMONS · DIVISION %1$d · %2$s', 'publictech-terminal' ), $pt_vnum, '' !== $pt_vdate ? $pt_vdate : '-' );

$pt_bills_mail = 'mailto:' . Bill_Pages::MAIL
	. '?subject=' . rawurlencode( sprintf( 'Vote %1$d on Bill %2$s (%3$s): correction', $pt_vnum, $pt_num, $pt_session ) )
	. '&body=' . rawurlencode( "Page: " . (string) ( $pt_v['url'] ?? '' ) . "\n\nWhat is wrong:\n" );

$pt_bv         = $pt_v;
$pt_bv_members = (array) ( $pt_v['members'] ?? [] );
$pt_bv_bill    = $pt_b;
$pt_bv_full    = true;
$pt_bv_open    = true;

$pt_chart_votes = [
	[
		'id'      => (int) ( $pt_v['id'] ?? 0 ),
		'parties' => array_map(
			static fn( $p ) => [
				(string) ( $p['party'] ?? '' ),
				(int) ( $p['yea'] ?? 0 ),
				(int) ( $p['nay'] ?? 0 ),
				(int) ( $p['paired'] ?? 0 ),
			],
			(array) ( $pt_v['parties'] ?? [] )
		),
	],
];
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-bills" data-pt-view="bill-vote">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<div class="panel corner" id="bill-vote-detail" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Vote breakdown by party and MP', 'publictech-terminal' ); ?></h3>
			<span class="meta">
				<?php
				/* translators: %d: division number */
				echo esc_html( sprintf( __( 'DIVISION %d', 'publictech-terminal' ), $pt_vnum ) );
				?>
			</span>
		</div>
		<div class="bd">
			<?php require PUBLICTECH_TERMINAL_DIR . 'parts/bill-vote.php'; ?>
		</div>
	</div>

	<p class="pt-cty-note" style="margin:0 0 14px">
		<a href="<?php echo esc_url( (string) ( $pt_b['url'] ?? Bill_Pages::url( $pt_slug ) ) ); ?>">
			<?php
			/* translators: %s: bill number such as C-3 */
			echo esc_html( sprintf( __( 'Back to Bill %s', 'publictech-terminal' ), $pt_num ) );
			?>
		</a>
		·
		<a href="<?php echo esc_url( $pt_bills_mail, [ 'mailto' ] ); ?>"><?php esc_html_e( 'Report an error on this page', 'publictech-terminal' ); ?></a>
		·
		<a href="<?php echo esc_url( Bill_Pages::index_url() ); ?>"><?php esc_html_e( 'All federal bills', 'publictech-terminal' ); ?></a>
	</p>

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/bills-notes.php'; ?>
</section>
</main>

<script id="ptBillsData" type="application/json"><?php
echo wp_json_encode(
	[
		'page'  => 'vote',
		'votes' => $pt_chart_votes,
	],
	JSON_HEX_TAG | JSON_HEX_AMP
);
?></script>

<?php get_footer(); ?>
