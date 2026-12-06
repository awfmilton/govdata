<?php
/**
 * One federal bill in the Parliament of Canada: status, stages, official and AI-written summaries,
 * amended acts, recorded House of Commons votes, debate sittings and tags.
 *
 * Routed by \PublicTech\Core\Bill_Pages (/bill/<session>/<number>/).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Bill_Pages;

$pt_bp   = Bill_Pages::instance();
$pt_slug = Bill_Pages::slug();
$pt_b    = '' !== $pt_slug ? ( $pt_bp->bill( $pt_slug ) ?? [] ) : [];

require PUBLICTECH_TERMINAL_DIR . 'parts/bills-assets.php';
get_header();

if ( ! $pt_b ) :
	?>
	<main id="pt-main" tabindex="-1">
	<section class="view active pt-country pt-imm pt-bills" data-pt-view="bill">
		<div class="panel corner" style="margin-bottom:14px">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Bill not found', 'publictech-terminal' ); ?></h3></div>
			<div class="bd">
				<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'We could not find a bill at this address, or the bill database is temporarily unavailable.', 'publictech-terminal' ); ?></p>
				<p class="pt-cty-note"><a href="<?php echo esc_url( Bill_Pages::index_url() ); ?>"><?php esc_html_e( 'Browse all federal bills', 'publictech-terminal' ); ?></a></p>
			</div>
		</div>
	</section>
	</main>
	<?php
	get_footer();
	return;
endif;

$pt_num      = (string) ( $pt_b['number'] ?? '' );
$pt_session  = (string) ( $pt_b['session'] ?? '' );
$pt_title    = (string) ( $pt_b['title'] ?? '' );
$pt_long     = (string) ( $pt_b['title_long'] ?? '' );
$pt_chamber  = (string) ( $pt_b['chamber'] ?? '' );
$pt_sponsor  = is_array( $pt_b['sponsor'] ?? null ) ? $pt_b['sponsor'] : null;
$pt_stages   = (array) ( $pt_b['stages'] ?? [] );
$pt_ai       = is_array( $pt_b['ai'] ?? null ) ? $pt_b['ai'] : null;
$pt_label    = is_array( $pt_b['label'] ?? null ) ? $pt_b['label'] : null;
$pt_acts     = (array) ( $pt_b['acts'] ?? [] );
$pt_tags_all = (array) ( $pt_b['tags'] ?? [] );
$pt_votes    = (array) ( $pt_b['votes'] ?? [] );
$pt_debates  = (array) ( $pt_b['debates'] ?? [] );
$pt_sittings = (array) ( $pt_debates['sittings'] ?? [] );
$pt_sp_house = (int) ( $pt_debates['house'] ?? 0 );
$pt_sp_comm  = (int) ( $pt_debates['committee'] ?? 0 );
$pt_sp_total = $pt_sp_house + $pt_sp_comm;
$pt_synced   = substr( (string) ( $pt_b['synced_at'] ?? '' ), 0, 10 );

$pt_on_bill_votes = array_values( array_filter( $pt_votes, static fn( $v ) => ! empty( $v['on_bill'] ) ) );
$pt_inline_votes  = array_slice( $pt_on_bill_votes, -Bill_Pages::INLINE_VOTES );
$pt_chart_votes   = [];

$pt_paras = static function ( string $text ): array {
	$parts = preg_split( '/\R{2,}/', trim( $text ) );
	return array_values( array_filter( array_map( 'trim', (array) $parts ), static fn( $p ) => '' !== $p ) );
};

$pt_lines = static function ( string $text ): array {
	$parts = preg_split( '/\R+/', trim( $text ) );
	return array_values( array_filter( array_map( 'trim', (array) $parts ), static fn( $p ) => '' !== $p ) );
};

$pt_hero_tags = [];
if ( ! empty( $pt_b['type_label'] ) ) {
	$pt_hero_tags[] = (string) $pt_b['type_label'];
}
if ( '' !== $pt_session ) {
	$pt_hero_tags[] = Bill_Pages::session_label( $pt_session );
}
if ( 'C' === $pt_chamber ) {
	$pt_hero_tags[] = __( 'Origin: House of Commons', 'publictech-terminal' );
} elseif ( 'S' === $pt_chamber ) {
	$pt_hero_tags[] = __( 'Origin: Senate', 'publictech-terminal' );
}

$pt_lmia_crumb = [
	[ __( 'Parliament', 'publictech-terminal' ), null ],
	[ __( 'Bills', 'publictech-terminal' ), Bill_Pages::index_url() ],
	[
		/* translators: %s: bill number such as C-3 */
		sprintf( __( 'Bill %s', 'publictech-terminal' ), $pt_num ),
		null,
	],
];
/* translators: 1: bill number, 2: bill short title */
$pt_lmia_title = sprintf( __( 'Bill %1$s: %2$s', 'publictech-terminal' ), $pt_num, $pt_title );
$pt_lmia_tags  = $pt_hero_tags;
$pt_lmia_lede  = '' !== $pt_long ? $pt_long : $pt_title;
/* translators: %s: sync date YYYY-MM-DD */
$pt_lmia_asof  = '' !== $pt_synced ? sprintf( __( 'LEGISINFO · SYNCED %s', 'publictech-terminal' ), $pt_synced ) : __( 'LEGISINFO', 'publictech-terminal' );

$pt_bills_mail = 'mailto:' . Bill_Pages::MAIL
	. '?subject=' . rawurlencode( sprintf( 'Bill %1$s (%2$s): correction', $pt_num, $pt_session ) )
	. '&body=' . rawurlencode( "Page: " . (string) ( $pt_b['url'] ?? '' ) . "\n\nWhat is wrong:\n" );
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-bills" data-pt-view="bill">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<?php if ( $pt_label ) : ?>
		<div class="pt-bills-label<?php echo ! empty( $pt_label['reviewed'] ) ? ' is-reviewed' : ''; ?>" id="bill-label">
			<div class="pt-bills-label-text"><?php echo esc_html( Bill_Pages::label_text( $pt_label ) ); ?></div>
			<?php if ( ! empty( $pt_label['evidence'] ) ) : ?>
				<p class="pt-bills-evidence">"<?php echo esc_html( (string) $pt_label['evidence'] ); ?>"</p>
			<?php endif; ?>
			<p class="pt-cty-note" style="margin-top:4px">
				<?php esc_html_e( 'Immigration labels show whether a bill expands (makes it easier to come to, stay in or become a citizen of Canada), restricts (makes it harder), has mixed effects, or is neutral administration. See the notes below for details.', 'publictech-terminal' ); ?>
			</p>
		</div>
	<?php endif; ?>

	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner">
			<div class="lab"><?php esc_html_e( 'Status', 'publictech-terminal' ); ?></div>
			<div class="val pt-bills-kpi-text"><?php echo esc_html( (string) ( $pt_b['outcome_label'] ?? '' ) ); ?></div>
			<div class="delta dim"><?php echo esc_html( (string) ( $pt_b['type_label'] ?? '' ) ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Introduced', 'publictech-terminal' ); ?></div>
			<div class="val pt-bills-kpi-text"><?php echo esc_html( '' !== (string) ( $pt_b['introduced'] ?? '' ) ? Bill_Pages::fmt_date( (string) $pt_b['introduced'] ) : '-' ); ?></div>
			<div class="delta dim"><?php echo esc_html( '' !== $pt_session ? Bill_Pages::session_label( $pt_session ) : '-' ); ?></div>
		</div>
		<?php if ( ! empty( $pt_b['royal_assent'] ) ) : ?>
			<div class="kpi">
				<div class="lab"><?php esc_html_e( 'Royal assent', 'publictech-terminal' ); ?></div>
				<div class="val pt-bills-kpi-text"><?php echo esc_html( Bill_Pages::fmt_date( (string) $pt_b['royal_assent'] ) ); ?></div>
				<div class="delta dim"><?php echo esc_html( ! empty( $pt_b['statute'] ) ? (string) $pt_b['statute'] : __( 'Became law', 'publictech-terminal' ) ); ?></div>
			</div>
		<?php else : ?>
			<div class="kpi">
				<div class="lab"><?php esc_html_e( 'Latest stage', 'publictech-terminal' ); ?></div>
				<div class="val pt-bills-kpi-text"><?php echo esc_html( ! empty( $pt_b['major_stage'] ) ? (string) $pt_b['major_stage'] : '-' ); ?></div>
				<div class="delta dim"><?php echo esc_html( (string) ( $pt_b['outcome_label'] ?? '' ) ); ?></div>
			</div>
		<?php endif; ?>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Recorded House votes', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( count( $pt_votes ) ) ); ?></div>
			<div class="delta dim">
				<?php
				/* translators: %s: count of recorded votes directly on the bill */
				echo esc_html(
					sprintf(
						_n(
							'%s vote on the bill itself',
							'%s votes on the bill itself',
							count( $pt_on_bill_votes ),
							'publictech-terminal'
						),
						number_format_i18n( count( $pt_on_bill_votes ) )
					)
				);
				?>
			</div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Speeches in debate', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_sp_total ) ); ?></div>
			<div class="delta dim">
				<?php
				/* translators: 1: House speeches count, 2: committee speeches count */
				echo esc_html(
					sprintf(
						__( '%1$s House, %2$s committee', 'publictech-terminal' ),
						number_format_i18n( $pt_sp_house ),
						number_format_i18n( $pt_sp_comm )
					)
				);
				?>
			</div>
		</div>
	</div>

	<div class="panel corner" id="bill-status" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Status and stages', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'LEGISINFO', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<dl class="pt-bills-meta-dl">
				<dt><?php esc_html_e( 'Sponsor', 'publictech-terminal' ); ?></dt>
				<dd>
					<?php if ( $pt_sponsor && ! empty( $pt_sponsor['name'] ) ) : ?>
						<?php if ( ! empty( $pt_sponsor['url'] ) ) : ?>
							<a href="<?php echo esc_url( (string) $pt_sponsor['url'] ); ?>"><?php echo esc_html( (string) $pt_sponsor['name'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( (string) $pt_sponsor['name'] ); ?>
						<?php endif; ?>
						<?php if ( ! empty( $pt_sponsor['role'] ) ) : ?>
							<span class="pt-cty-sub">(<?php echo esc_html( (string) $pt_sponsor['role'] ); ?>)</span>
						<?php endif; ?>
						<?php if ( ! empty( $pt_sponsor['party'] ) ) : ?>
							· <?php echo esc_html( (string) $pt_sponsor['party'] ); ?>
						<?php endif; ?>
					<?php else : ?>
						<?php esc_html_e( 'Not listed', 'publictech-terminal' ); ?>
					<?php endif; ?>
				</dd>

				<?php if ( ! empty( $pt_b['status'] ) ) : ?>
					<dt><?php esc_html_e( 'LEGISinfo status', 'publictech-terminal' ); ?></dt>
					<dd><?php echo esc_html( (string) $pt_b['status'] ); ?></dd>
				<?php endif; ?>

				<?php if ( ! empty( $pt_b['statute'] ) ) : ?>
					<dt><?php esc_html_e( 'Statute citation', 'publictech-terminal' ); ?></dt>
					<dd class="mono">
						<?php if ( ! empty( $pt_b['statute_url'] ) ) : ?>
							<a href="<?php echo esc_url( (string) $pt_b['statute_url'] ); ?>" rel="noopener"><?php echo esc_html( (string) $pt_b['statute'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( (string) $pt_b['statute'] ); ?>
						<?php endif; ?>
					</dd>
				<?php endif; ?>
			</dl>

			<?php if ( $pt_stages ) : ?>
				<h4 class="pt-lmia-h4"><?php esc_html_e( 'Stages', 'publictech-terminal' ); ?></h4>
				<ol class="pt-bills-stages">
					<?php foreach ( $pt_stages as $pt_st ) : ?>
						<li>
							<time class="mono" datetime="<?php echo esc_attr( (string) ( $pt_st['date'] ?? '' ) ); ?>"><?php echo esc_html( Bill_Pages::fmt_date( (string) ( $pt_st['date'] ?? '' ) ) ); ?></time>
							<span><?php echo esc_html( (string) ( $pt_st['label'] ?? '' ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>

			<div class="pt-imm-links" style="margin-top:12px">
				<?php if ( ! empty( $pt_b['legisinfo_url'] ) ) : ?>
					<a class="pt-cty-tag" href="<?php echo esc_url( (string) $pt_b['legisinfo_url'] ); ?>" rel="noopener"><?php esc_html_e( 'View bill on LEGISinfo', 'publictech-terminal' ); ?></a>
				<?php endif; ?>
				<?php if ( ! empty( $pt_b['hansard_search_url'] ) ) : ?>
					<a class="pt-cty-tag" href="<?php echo esc_url( (string) $pt_b['hansard_search_url'] ); ?>"><?php esc_html_e( 'Search debates in Hansard', 'publictech-terminal' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<?php if ( $pt_ai || ! empty( $pt_b['summary_legisinfo'] ) ) : ?>
		<div class="panel corner" id="bill-summary" style="margin-bottom:14px">
			<div class="hd">
				<h3>◇ <?php echo $pt_ai ? esc_html__( 'What the bill does', 'publictech-terminal' ) : esc_html__( 'Official summary (LEGISinfo)', 'publictech-terminal' ); ?></h3>
				<span class="meta"><?php echo $pt_ai ? esc_html__( 'SUMMARY', 'publictech-terminal' ) : esc_html__( 'LEGISINFO', 'publictech-terminal' ); ?></span>
			</div>
			<div class="bd">
				<?php if ( $pt_ai ) : ?>
					<div class="pt-bills-ai">
						<div class="pt-bills-kicker"><?php esc_html_e( 'AI-written summary of the bill text', 'publictech-terminal' ); ?></div>
						<?php if ( ! empty( $pt_ai['summary'] ) ) : ?>
							<?php foreach ( $pt_paras( (string) $pt_ai['summary'] ) as $pt_p ) : ?>
								<p><?php echo esc_html( $pt_p ); ?></p>
							<?php endforeach; ?>
						<?php endif; ?>

						<?php if ( ! empty( $pt_ai['changes'] ) ) : ?>
							<h4 class="pt-lmia-h4"><?php esc_html_e( 'Main changes', 'publictech-terminal' ); ?></h4>
							<ul class="pt-cty-list pt-bills-changes">
								<?php foreach ( (array) $pt_ai['changes'] as $pt_ch ) : ?>
									<li><?php echo esc_html( (string) $pt_ch ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>

						<?php if ( ! empty( $pt_ai['intent'] ) ) : ?>
							<h4 class="pt-lmia-h4"><?php esc_html_e( 'Stated intent', 'publictech-terminal' ); ?></h4>
							<?php foreach ( $pt_lines( (string) $pt_ai['intent'] ) as $pt_il ) : ?>
								<p><?php echo esc_html( $pt_il ); ?></p>
							<?php endforeach; ?>
						<?php endif; ?>
					</div>

					<?php if ( ! empty( $pt_ai['debate'] ) ) : ?>
						<div class="pt-bills-ai">
							<div class="pt-bills-kicker"><?php esc_html_e( 'AI-written summary of the debate', 'publictech-terminal' ); ?></div>
							<?php foreach ( $pt_paras( (string) $pt_ai['debate'] ) as $pt_dp ) : ?>
								<p><?php echo esc_html( $pt_dp ); ?></p>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>

					<p class="pt-bills-note-ai">
						<?php
						$pt_ai_model = (string) ( $pt_ai['model'] ?? '' );
						$pt_ai_date  = ! empty( $pt_ai['at'] ) ? Bill_Pages::fmt_date( substr( (string) $pt_ai['at'], 0, 10 ) ) : '';
						if ( '' !== $pt_ai_model && '' !== $pt_ai_date ) {
							/* translators: 1: AI model name, 2: date generated */
							echo esc_html( sprintf( __( 'Generated with %1$s on %2$s. AI-written text may contain mistakes or omissions; the official bill text on LEGISinfo is the authority.', 'publictech-terminal' ), $pt_ai_model, $pt_ai_date ) );
						} elseif ( '' !== $pt_ai_model ) {
							/* translators: %s: AI model name */
							echo esc_html( sprintf( __( 'Generated with %s. AI-written text may contain mistakes or omissions; the official bill text on LEGISinfo is the authority.', 'publictech-terminal' ), $pt_ai_model ) );
						} else {
							esc_html_e( 'AI-written text may contain mistakes or omissions; the official bill text on LEGISinfo is the authority.', 'publictech-terminal' );
						}
						?>
					</p>
				<?php endif; ?>

				<?php if ( ! empty( $pt_b['summary_legisinfo'] ) ) : ?>
					<div class="pt-bills-official<?php echo $pt_ai ? ' has-ai' : ''; ?>">
						<?php if ( $pt_ai ) : ?>
							<h4 class="pt-lmia-h4"><?php esc_html_e( 'Official summary (LEGISinfo)', 'publictech-terminal' ); ?></h4>
						<?php endif; ?>
						<?php foreach ( $pt_paras( (string) $pt_b['summary_legisinfo'] ) as $pt_sp ) : ?>
							<p class="pt-cty-note"><?php echo esc_html( $pt_sp ); ?></p>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( $pt_acts ) : ?>
		<div class="panel corner" id="bill-acts" style="margin-bottom:14px">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Acts amended', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'JUSTICE LAWS', 'publictech-terminal' ); ?></span></div>
			<div class="bd">
				<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
					<?php foreach ( $pt_acts as $pt_act ) : ?>
						<li>
							<?php echo esc_html( (string) $pt_act ); ?>
							(<a href="<?php echo esc_url( Bill_Pages::justice_laws_url( (string) $pt_act ) ); ?>" rel="noopener"><?php esc_html_e( 'search Justice Laws', 'publictech-terminal' ); ?></a>)
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
	<?php endif; ?>

	<div class="panel corner" id="bill-votes" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Recorded House votes', 'publictech-terminal' ); ?></h3>
			<span class="meta">
				<?php
				/* translators: %s: count of recorded divisions */
				echo esc_html( sprintf( _n( '%s DIVISION', '%s DIVISIONS', count( $pt_votes ), 'publictech-terminal' ), number_format_i18n( count( $pt_votes ) ) ) );
				?>
			</span>
		</div>
		<div class="bd">
			<?php if ( $pt_votes ) : ?>
				<div class="pt-imm-controls">
					<button type="button" class="pt-cty-tag pt-imm-csv" data-pt-bills-csv="#ptBillVotesTable"><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button>
				</div>
				<div class="pt-cty-scroll" style="max-height:420px">
					<table class="pt-cty-table compact sortable" id="ptBillVotesTable">
						<thead>
							<tr>
								<th data-sort="text"><?php esc_html_e( 'Date', 'publictech-terminal' ); ?></th>
								<th data-sort="num"><?php esc_html_e( 'Division', 'publictech-terminal' ); ?></th>
								<th data-sort="text"><?php esc_html_e( 'Stage', 'publictech-terminal' ); ?></th>
								<th data-sort="text"><?php esc_html_e( 'Result', 'publictech-terminal' ); ?></th>
								<th data-sort="num"><?php esc_html_e( 'Yea', 'publictech-terminal' ); ?></th>
								<th data-sort="num"><?php esc_html_e( 'Nay', 'publictech-terminal' ); ?></th>
								<th><?php esc_html_e( 'Details', 'publictech-terminal' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $pt_votes as $pt_vrow ) :
								$pt_vdate = substr( (string) ( $pt_vrow['date'] ?? '' ), 0, 10 );
								?>
								<tr>
									<td class="mono" data-v="<?php echo esc_attr( $pt_vdate ); ?>"><?php echo esc_html( '' !== $pt_vdate ? $pt_vdate : '-' ); ?></td>
									<td class="mono" data-v="<?php echo (int) ( $pt_vrow['number'] ?? 0 ); ?>"><?php echo esc_html( number_format_i18n( (int) ( $pt_vrow['number'] ?? 0 ) ) ); ?></td>
									<td data-v="<?php echo esc_attr( (string) ( $pt_vrow['type_label'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_vrow['type_label'] ?? '' ) ); ?></td>
									<td data-v="<?php echo esc_attr( (string) ( $pt_vrow['result_label'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_vrow['result_label'] ?? '' ) ); ?></td>
									<td class="mono" data-v="<?php echo (int) ( $pt_vrow['yea'] ?? 0 ); ?>"><?php echo esc_html( number_format_i18n( (int) ( $pt_vrow['yea'] ?? 0 ) ) ); ?></td>
									<td class="mono" data-v="<?php echo (int) ( $pt_vrow['nay'] ?? 0 ); ?>"><?php echo esc_html( number_format_i18n( (int) ( $pt_vrow['nay'] ?? 0 ) ) ); ?></td>
									<td>
										<?php if ( ! empty( $pt_vrow['url'] ) ) : ?>
											<a href="<?php echo esc_url( (string) $pt_vrow['url'] ); ?>"><?php esc_html_e( 'Vote page', 'publictech-terminal' ); ?></a>
										<?php else : ?>
											-
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<?php
				foreach ( $pt_inline_votes as $pt_bv ) :
					$pt_bv_members = $pt_bp->vote_members( (int) ( $pt_bv['id'] ?? 0 ) );
					$pt_bv_bill    = $pt_b;
					$pt_bv_full    = true;
					$pt_bv_open    = false;
					$pt_chart_votes[] = [
						'id'      => (int) ( $pt_bv['id'] ?? 0 ),
						'parties' => array_map(
							static fn( $p ) => [
								(string) ( $p['party'] ?? '' ),
								(int) ( $p['yea'] ?? 0 ),
								(int) ( $p['nay'] ?? 0 ),
								(int) ( $p['paired'] ?? 0 ),
							],
							(array) ( $pt_bv['parties'] ?? [] )
						),
					];
					require PUBLICTECH_TERMINAL_DIR . 'parts/bill-vote.php';
				endforeach;
				?>

				<?php if ( count( $pt_votes ) > count( $pt_inline_votes ) ) : ?>
					<p class="pt-cty-note">
						<?php esc_html_e( 'Procedural motions, amendments and any earlier votes not expanded above are on their own vote pages linked in the table.', 'publictech-terminal' ); ?>
					</p>
				<?php endif; ?>
			<?php else : ?>
				<p class="pt-cty-note" style="margin-top:0">
					<?php esc_html_e( 'No recorded House of Commons divisions are listed for this bill. Most bills pass or fail stages on a voice vote or "on division", which leaves no individual vote record.', 'publictech-terminal' ); ?>
				</p>
			<?php endif; ?>
		</div>
	</div>

	<div class="panel corner" id="bill-debates" style="margin-bottom:14px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Debate in the House and in committee', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'HANSARD', 'publictech-terminal' ); ?></span></div>
		<div class="bd">
			<p class="pt-cty-note" style="margin-top:0">
				<?php
				/* translators: 1: House speeches count, 2: committee speeches count */
				echo esc_html(
					sprintf(
						__( '%1$s speeches in the House of Commons and %2$s speeches in committee.', 'publictech-terminal' ),
						number_format_i18n( $pt_sp_house ),
						number_format_i18n( $pt_sp_comm )
					)
				);
				?>
			</p>
			<?php if ( $pt_sittings ) : ?>
				<div class="pt-cty-scroll" style="max-height:460px;margin-top:8px">
					<table class="pt-cty-table compact">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Date', 'publictech-terminal' ); ?></th>
								<th><?php esc_html_e( 'Forum', 'publictech-terminal' ); ?></th>
								<th><?php esc_html_e( 'Heading', 'publictech-terminal' ); ?></th>
								<th><?php esc_html_e( 'Speeches', 'publictech-terminal' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $pt_sittings as $pt_sit ) :
								$pt_sdate = substr( (string) ( $pt_sit['date'] ?? '' ), 0, 10 );
								$pt_shdg  = (string) ( $pt_sit['heading'] ?? '' );
								$pt_surl  = (string) ( $pt_sit['url'] ?? '' );
								?>
								<tr>
									<td class="mono" data-v="<?php echo esc_attr( $pt_sdate ); ?>"><?php echo esc_html( '' !== $pt_sdate ? $pt_sdate : '-' ); ?></td>
									<td><?php echo esc_html( (string) ( $pt_sit['kind_label'] ?? '' ) ); ?></td>
									<td>
										<?php if ( '' !== $pt_surl ) : ?>
											<a href="<?php echo esc_url( $pt_surl ); ?>" rel="noopener"><?php echo esc_html( '' !== $pt_shdg ? $pt_shdg : __( 'View transcript', 'publictech-terminal' ) ); ?></a>
										<?php else : ?>
											<?php echo esc_html( '' !== $pt_shdg ? $pt_shdg : '-' ); ?>
										<?php endif; ?>
									</td>
									<td class="mono"><?php echo esc_html( number_format_i18n( (int) ( $pt_sit['speeches'] ?? 0 ) ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php if ( count( $pt_sittings ) >= 300 ) : ?>
					<p class="pt-cty-note"><?php esc_html_e( 'The first 300 sittings are shown here.', 'publictech-terminal' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( ! empty( $pt_b['hansard_search_url'] ) ) : ?>
				<p class="pt-cty-note">
					<a href="<?php echo esc_url( (string) $pt_b['hansard_search_url'] ); ?>"><?php esc_html_e( 'Search all debates on this bill in Hansard', 'publictech-terminal' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
	</div>

	<?php if ( $pt_tags_all ) : ?>
		<div class="panel corner" id="bill-tags" style="margin-bottom:14px">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Tags', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'TOPICS', 'publictech-terminal' ); ?></span></div>
			<div class="bd">
				<div class="pt-imm-links">
					<?php
					foreach ( $pt_tags_all as $pt_tg ) :
						$pt_tname = (string) ( $pt_tg['tag'] ?? '' );
						if ( '' === $pt_tname ) {
							continue;
						}
						$pt_is_ai = 'ai' === strtolower( (string) ( $pt_tg['source'] ?? '' ) );
						?>
						<a class="pt-cty-tag" href="<?php echo esc_url( Bill_Pages::index_url( [ 'tag' => $pt_tname ] ) ); ?>">
							<?php echo esc_html( $pt_tname ); ?>
							<?php if ( $pt_is_ai ) : ?>
								<span class="pt-cty-sub"><?php esc_html_e( 'AI', 'publictech-terminal' ); ?></span>
							<?php endif; ?>
						</a>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
	<?php endif; ?>

	<p class="pt-cty-note" style="margin:0 0 14px">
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
		'page'  => 'bill',
		'votes' => $pt_chart_votes,
	],
	JSON_HEX_TAG | JSON_HEX_AMP
);
?></script>

<?php get_footer(); ?>
