<?php
/**
 * Staff immigration label review queue.
 *
 * Routed by \PublicTech\Core\Bill_Labels (/bills/review/; requires edit_others_posts).
 * Decisions post to admin-post.php with action Bill_Labels::ACTION and nonce Bill_Labels::NONCE.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Bill_Labels;
use PublicTech\Core\Bill_Pages;
use PublicTech\Core\Bills_DB;

$pt_raw_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'pending'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- staff queue view filter
$pt_status     = in_array( $pt_raw_status, [ 'pending', 'reviewed', 'all' ], true ) ? $pt_raw_status : 'pending';
$pt_page       = max( 1, isset( $_GET['page'] ) ? absint( $_GET['page'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- staff queue pagination

$pt_done_id = isset( $_GET['done'] ) ? absint( $_GET['done'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice
$pt_err     = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice

$pt_queue   = Bill_Labels::instance()->queue( $pt_status, $pt_page );
$pt_rows    = (array) ( $pt_queue['rows'] ?? [] );
$pt_total   = (int) ( $pt_queue['total'] ?? 0 );
$pt_page    = max( 1, (int) ( $pt_queue['page'] ?? $pt_page ) );
$pt_pages   = max( 1, (int) ( $pt_queue['pages'] ?? 1 ) );
$pt_counts  = (array) ( $pt_queue['counts'] ?? [] );
$pt_pend_n  = (int) ( $pt_counts['pending'] ?? 0 );
$pt_rev_n   = (int) ( $pt_counts['reviewed'] ?? 0 );
$pt_all_n   = $pt_pend_n + $pt_rev_n;
$pt_missing = ! empty( $pt_queue['schema_missing'] );

$pt_done_bill = null;
if ( $pt_done_id > 0 ) {
	foreach ( $pt_rows as $pt_r ) {
		if ( (int) ( $pt_r['bill_id'] ?? 0 ) === $pt_done_id ) {
			$pt_done_bill = [
				'number' => (string) ( $pt_r['number'] ?? '' ),
				'url'    => (string) ( $pt_r['url'] ?? '' ),
			];
			break;
		}
	}
	if ( ! $pt_done_bill && function_exists( 'publictech_db' ) && class_exists( Bills_DB::class ) ) {
		try {
			$pt_hit = publictech_db( Bills_DB::ALIAS )->select(
				'SELECT slug, number FROM bills WHERE id = ? LIMIT 1',
				[ $pt_done_id ]
			);
			if ( ! empty( $pt_hit[0]['slug'] ) && ! empty( $pt_hit[0]['number'] ) ) {
				$pt_done_bill = [
					'number' => (string) $pt_hit[0]['number'],
					'url'    => Bill_Pages::url( (string) $pt_hit[0]['slug'] ),
				];
			}
		} catch ( \Throwable $pt_e ) {
			$pt_done_bill = null;
		}
	}
}

$pt_stance_labels = [
	'expands'    => __( 'expands', 'publictech-terminal' ),
	'restricts'  => __( 'restricts', 'publictech-terminal' ),
	'mixed'      => __( 'mixed', 'publictech-terminal' ),
	'procedural' => __( 'neutral (procedural)', 'publictech-terminal' ),
	'unrelated'  => __( 'not about immigration (unrelated)', 'publictech-terminal' ),
];

$pt_dir_labels = [
	'increase' => __( 'increase (raising numbers or eligibility)', 'publictech-terminal' ),
	'decrease' => __( 'decrease (lowering numbers or removing people)', 'publictech-terminal' ),
	'both'     => __( 'both (raising and lowering numbers)', 'publictech-terminal' ),
	'none'     => __( 'none (no direction)', 'publictech-terminal' ),
];

$pt_err_messages = [
	'no_label' => __( 'That bill does not have an immigration label record to review.', 'publictech-terminal' ),
	'db_error' => __( 'Could not save your decision because of a database error. Please try again.', 'publictech-terminal' ),
	'invalid'  => __( 'The submitted form values were not valid. Check the decision, stance and direction and try again.', 'publictech-terminal' ),
];

$pt_lmia_crumb = [
	[ __( 'Parliament', 'publictech-terminal' ), null ],
	[ __( 'Bills', 'publictech-terminal' ), Bill_Pages::index_url() ],
	[ __( 'Immigration label review', 'publictech-terminal' ), null ],
];
$pt_lmia_title = __( 'Immigration label review', 'publictech-terminal' );
$pt_lmia_tags  = [ __( 'Staff only', 'publictech-terminal' ) ];
$pt_lmia_lede  = __( 'Your decision replaces the AI label, is shown on the bill page with today\'s date, and is never overwritten by the AI or the weekly sync.', 'publictech-terminal' );
/* translators: 1: pending count, 2: reviewed count */
$pt_lmia_asof  = sprintf( __( '%1$s PENDING · %2$s REVIEWED', 'publictech-terminal' ), number_format_i18n( $pt_pend_n ), number_format_i18n( $pt_rev_n ) );

require PUBLICTECH_TERMINAL_DIR . 'parts/bills-assets.php';
get_header();
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-bills" data-pt-view="bills-review">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<?php if ( $pt_missing ) : ?>
		<div class="panel corner" style="margin-bottom:14px">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Review tables not ready', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'SCHEMA', 'publictech-terminal' ); ?></span></div>
			<div class="bd">
				<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'The label review columns or history table are missing in the bills database. Run the bills schema update before recording review decisions.', 'publictech-terminal' ); ?></p>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( $pt_done_id > 0 ) : ?>
		<div class="panel corner pt-bills-label is-reviewed" role="status" style="margin-bottom:14px">
			<div class="bd">
				<p class="pt-cty-note" style="margin:0">
					<?php if ( $pt_done_bill && '' !== $pt_done_bill['url'] ) : ?>
						<?php
						/* translators: %s: bill number linked to its bill page */
						printf(
							esc_html__( 'Saved: bill %s.', 'publictech-terminal' ),
							'<a href="' . esc_url( $pt_done_bill['url'] ) . '">' . esc_html( $pt_done_bill['number'] ) . '</a>'
						);
						?>
					<?php else : ?>
						<?php
						/* translators: %d: numeric bill ID */
						echo esc_html( sprintf( __( 'Saved: bill #%d.', 'publictech-terminal' ), $pt_done_id ) );
						?>
					<?php endif; ?>
				</p>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $pt_err ) : ?>
		<div class="panel corner" role="alert" style="margin-bottom:14px">
			<div class="bd">
				<p class="pt-cty-note" style="margin:0;color:var(--neg)"><?php echo esc_html( $pt_err_messages[ $pt_err ] ?? __( 'Could not save your decision. Please try again.', 'publictech-terminal' ) ); ?></p>
			</div>
		</div>
	<?php endif; ?>

	<div class="pt-imm-links" style="margin-bottom:14px">
		<?php
		$pt_tabs = [
			'pending'  => sprintf(
				/* translators: %s: pending bills count */
				__( 'Pending (%s)', 'publictech-terminal' ),
				number_format_i18n( $pt_pend_n )
			),
			'reviewed' => sprintf(
				/* translators: %s: reviewed bills count */
				__( 'Reviewed (%s)', 'publictech-terminal' ),
				number_format_i18n( $pt_rev_n )
			),
			'all'      => sprintf(
				/* translators: %s: total bills count */
				__( 'All (%s)', 'publictech-terminal' ),
				number_format_i18n( $pt_all_n )
			),
		];
		foreach ( $pt_tabs as $pt_tk => $pt_tlabel ) :
			$pt_turl = Bill_Labels::url( [ 'status' => $pt_tk ] );
			if ( $pt_tk === $pt_status ) :
				?>
				<span class="pt-cty-tag t-immigration" aria-current="page"><?php echo esc_html( $pt_tlabel ); ?></span>
			<?php else : ?>
				<a class="pt-cty-tag" href="<?php echo esc_url( $pt_turl ); ?>"><?php echo esc_html( $pt_tlabel ); ?></a>
			<?php endif; ?>
		<?php endforeach; ?>
	</div>

	<?php if ( ! $pt_rows ) : ?>
		<div class="panel corner" style="margin-bottom:14px">
			<div class="bd"><p class="pt-cty-empty"><?php esc_html_e( 'No bills in this queue.', 'publictech-terminal' ); ?></p></div>
		</div>
	<?php else : ?>
		<?php foreach ( $pt_rows as $pt_row ) :
			$pt_bid      = (int) ( $pt_row['bill_id'] ?? 0 );
			$pt_stance   = (string) ( $pt_row['stance'] ?? '' );
			$pt_dir      = (string) ( $pt_row['direction'] ?? '' );
			$pt_ai_st    = (string) ( $pt_row['ai_stance'] ?? '' );
			$pt_ai_dir   = (string) ( $pt_row['ai_direction'] ?? '' );
			$pt_reviewed = ! empty( $pt_row['reviewed'] );
			$pt_history  = (array) ( $pt_row['history'] ?? [] );
			$pt_differs  = '' !== $pt_ai_st && ( $pt_ai_st !== $pt_stance || $pt_ai_dir !== $pt_dir );
			?>
			<article class="panel corner pt-bills-card" id="bill-<?php echo (int) $pt_bid; ?>" style="margin-bottom:14px">
				<div class="hd">
					<h3>◇ <a href="<?php echo esc_url( (string) ( $pt_row['url'] ?? '' ) ); ?>"><?php
						/* translators: 1: bill number, 2: parliamentary session */
						echo esc_html( sprintf( __( 'Bill %1$s (%2$s)', 'publictech-terminal' ), (string) ( $pt_row['number'] ?? '' ), (string) ( $pt_row['session'] ?? '' ) ) );
					?></a>: <?php echo esc_html( (string) ( $pt_row['title'] ?? '' ) ); ?></h3>
					<span class="meta"><?php echo esc_html( strtoupper( (string) ( $pt_row['outcome_label'] ?? '' ) ) ); ?></span>
				</div>
				<div class="bd">
					<?php if ( ! empty( $pt_row['ai_summary'] ) ) : ?>
						<div class="pt-bills-kicker"><?php esc_html_e( 'AI summary', 'publictech-terminal' ); ?></div>
						<div class="pt-bills-ai"><?php echo esc_html( (string) $pt_row['ai_summary'] ); ?></div>
					<?php endif; ?>

					<?php if ( ! empty( $pt_row['ai_intent'] ) ) : ?>
						<div class="pt-bills-kicker"><?php esc_html_e( 'AI intent', 'publictech-terminal' ); ?></div>
						<div class="pt-bills-ai"><?php echo nl2br( esc_html( (string) $pt_row['ai_intent'] ) ); ?></div>
					<?php endif; ?>

					<div class="pt-bills-label<?php echo $pt_reviewed ? ' is-reviewed' : ''; ?>" style="margin-top:10px">
						<div>
							<strong><?php esc_html_e( 'Current label:', 'publictech-terminal' ); ?></strong>
							<?php if ( '' !== $pt_stance ) : ?>
								<?php echo esc_html( $pt_stance_labels[ $pt_stance ] ?? $pt_stance ); ?>
								<?php if ( '' !== $pt_dir ) : ?>
									(<?php echo esc_html( $pt_dir_labels[ $pt_dir ] ?? $pt_dir ); ?>)
								<?php endif; ?>
							<?php else : ?>
								<?php esc_html_e( 'Removed (no immigration label)', 'publictech-terminal' ); ?>
							<?php endif; ?>
							<?php if ( ! empty( $pt_row['method'] ) ) : ?>
								<span class="pt-cty-sub"> · <?php
									/* translators: %s: labelling method such as ai, rule or human */
									echo esc_html( sprintf( __( 'method: %s', 'publictech-terminal' ), (string) $pt_row['method'] ) );
								?></span>
							<?php endif; ?>
						</div>
						<?php if ( $pt_reviewed ) : ?>
							<div class="pt-cty-note" style="margin-top:4px"><?php
								/* translators: 1: reviewer name, 2: review date */
								echo esc_html( sprintf( __( 'Reviewed by %1$s on %2$s.', 'publictech-terminal' ), (string) ( $pt_row['reviewer'] ?: __( 'staff', 'publictech-terminal' ) ), Bill_Pages::fmt_date( (string) ( $pt_row['reviewed_at'] ?? '' ) ) ?: (string) ( $pt_row['reviewed_at'] ?? '' ) ) );
							?><?php if ( ! empty( $pt_row['note'] ) ) : ?> <?php
								/* translators: %s: reviewer note */
								echo esc_html( sprintf( __( 'Note: %s', 'publictech-terminal' ), (string) $pt_row['note'] ) );
							?><?php endif; ?></div>
						<?php endif; ?>
						<?php if ( ! empty( $pt_row['evidence'] ) ) : ?>
							<div class="pt-cty-note" style="margin-top:4px"><strong><?php esc_html_e( 'Reason:', 'publictech-terminal' ); ?></strong> "<?php echo esc_html( (string) $pt_row['evidence'] ); ?>"</div>
						<?php endif; ?>
						<?php if ( $pt_differs ) : ?>
							<div class="pt-cty-note" style="margin-top:4px"><?php
								/* translators: 1: AI original stance, 2: AI original direction */
								echo esc_html( sprintf( __( 'AI original label: %1$s (%2$s).', 'publictech-terminal' ), $pt_stance_labels[ $pt_ai_st ] ?? $pt_ai_st, $pt_dir_labels[ $pt_ai_dir ] ?? ( $pt_ai_dir ?: __( 'none', 'publictech-terminal' ) ) ) );
							?></div>
						<?php endif; ?>
					</div>

					<?php if ( $pt_history ) : ?>
						<details class="pt-imm-details" style="margin-top:10px">
							<summary><?php
								/* translators: %d: number of past review decisions */
								echo esc_html( sprintf( _n( 'Review history (%d decision)', 'Review history (%d decisions)', count( $pt_history ), 'publictech-terminal' ), count( $pt_history ) ) );
							?></summary>
							<div class="pt-cty-scroll" style="max-height:240px;margin-top:6px">
								<table class="pt-cty-table compact">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Date', 'publictech-terminal' ); ?></th>
											<th><?php esc_html_e( 'Reviewer', 'publictech-terminal' ); ?></th>
											<th><?php esc_html_e( 'Decision', 'publictech-terminal' ); ?></th>
											<th><?php esc_html_e( 'Previous', 'publictech-terminal' ); ?></th>
											<th><?php esc_html_e( 'New', 'publictech-terminal' ); ?></th>
											<th><?php esc_html_e( 'Note', 'publictech-terminal' ); ?></th>
										</tr>
									</thead>
									<tbody>
									<?php foreach ( $pt_history as $pt_h ) : ?>
										<tr>
											<td class="mono"><?php echo esc_html( (string) ( $pt_h['at'] ?? '' ) ); ?></td>
											<td><?php echo esc_html( (string) ( $pt_h['reviewer'] ?? '' ) ); ?></td>
											<td><?php echo esc_html( (string) ( $pt_h['decision'] ?? '' ) ); ?></td>
											<td><?php echo esc_html( trim( (string) ( $pt_h['old_stance'] ?? '' ) . ( ! empty( $pt_h['old_direction'] ) ? ' / ' . $pt_h['old_direction'] : '' ) ) ?: '-' ); ?></td>
											<td><?php echo esc_html( trim( (string) ( $pt_h['new_stance'] ?? '' ) . ( ! empty( $pt_h['new_direction'] ) ? ' / ' . $pt_h['new_direction'] : '' ) ) ?: '-' ); ?></td>
											<td><?php echo esc_html( (string) ( $pt_h['note'] ?? '' ) ); ?></td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						</details>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
						<input type="hidden" name="action" value="<?php echo esc_attr( Bill_Labels::ACTION ); ?>">
						<?php wp_nonce_field( Bill_Labels::NONCE ); ?>
						<input type="hidden" name="bill_id" value="<?php echo (int) $pt_bid; ?>">
						<input type="hidden" name="status" value="<?php echo esc_attr( $pt_status ); ?>">

						<div class="pt-bills-actions">
							<fieldset style="border:0;padding:0;margin:0;display:flex;flex-wrap:wrap;gap:12px">
								<legend class="pt-cty-sub" style="margin-bottom:4px"><?php esc_html_e( 'Decision', 'publictech-terminal' ); ?></legend>
								<label for="pt-dec-confirm-<?php echo (int) $pt_bid; ?>">
									<input type="radio" id="pt-dec-confirm-<?php echo (int) $pt_bid; ?>" name="decision" value="confirm" checked>
									<?php esc_html_e( 'Confirm label', 'publictech-terminal' ); ?>
								</label>
								<label for="pt-dec-change-<?php echo (int) $pt_bid; ?>">
									<input type="radio" id="pt-dec-change-<?php echo (int) $pt_bid; ?>" name="decision" value="change">
									<?php esc_html_e( 'Change label', 'publictech-terminal' ); ?>
								</label>
								<label for="pt-dec-remove-<?php echo (int) $pt_bid; ?>">
									<input type="radio" id="pt-dec-remove-<?php echo (int) $pt_bid; ?>" name="decision" value="remove">
									<?php esc_html_e( 'Remove label', 'publictech-terminal' ); ?>
								</label>
							</fieldset>

							<div>
								<label for="pt-stance-<?php echo (int) $pt_bid; ?>"><?php esc_html_e( 'Stance', 'publictech-terminal' ); ?></label>
								<select id="pt-stance-<?php echo (int) $pt_bid; ?>" name="stance">
									<?php foreach ( Bill_Labels::STANCES as $pt_s ) : ?>
										<option value="<?php echo esc_attr( $pt_s ); ?>" <?php selected( $pt_stance, $pt_s ); ?>><?php echo esc_html( $pt_stance_labels[ $pt_s ] ?? $pt_s ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>

							<div>
								<label for="pt-dir-<?php echo (int) $pt_bid; ?>"><?php esc_html_e( 'Direction', 'publictech-terminal' ); ?></label>
								<select id="pt-dir-<?php echo (int) $pt_bid; ?>" name="direction">
									<?php foreach ( Bill_Labels::DIRECTIONS as $pt_d ) : ?>
										<option value="<?php echo esc_attr( $pt_d ); ?>" <?php selected( $pt_dir, $pt_d ); ?>><?php echo esc_html( $pt_dir_labels[ $pt_d ] ?? $pt_d ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>

						<div style="margin-top:8px">
							<label for="pt-note-<?php echo (int) $pt_bid; ?>" class="pt-cty-sub"><?php esc_html_e( 'Note (optional, up to 500 characters)', 'publictech-terminal' ); ?></label>
							<textarea id="pt-note-<?php echo (int) $pt_bid; ?>" name="note" rows="2" maxlength="<?php echo (int) Bill_Labels::NOTE_MAX; ?>" style="width:100%;margin-top:4px"><?php echo esc_textarea( (string) ( $pt_row['note'] ?? '' ) ); ?></textarea>
						</div>

						<div style="margin-top:8px">
							<button type="submit" class="pt-cty-tag"><?php esc_html_e( 'Save decision', 'publictech-terminal' ); ?></button>
						</div>
					</form>
				</div>
			</article>
		<?php endforeach; ?>
	<?php endif; ?>

	<?php if ( $pt_pages > 1 ) : ?>
		<nav class="pt-bills-pager" aria-label="<?php esc_attr_e( 'Review queue pages', 'publictech-terminal' ); ?>">
			<?php if ( $pt_page > 1 ) : ?>
				<a class="pt-cty-tag" href="<?php echo esc_url( Bill_Labels::url( array_filter( [ 'status' => $pt_status, 'page' => $pt_page - 1 > 1 ? $pt_page - 1 : '' ] ) ) ); ?>"><?php esc_html_e( 'Previous', 'publictech-terminal' ); ?></a>
			<?php else : ?>
				<span class="pt-cty-sub"><?php esc_html_e( 'Previous', 'publictech-terminal' ); ?></span>
			<?php endif; ?>
			<span class="mono pt-cty-sub"><?php
				/* translators: 1: current page number, 2: total number of pages */
				echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'publictech-terminal' ), number_format_i18n( $pt_page ), number_format_i18n( $pt_pages ) ) );
			?></span>
			<?php if ( $pt_page < $pt_pages ) : ?>
				<a class="pt-cty-tag" href="<?php echo esc_url( Bill_Labels::url( [ 'status' => $pt_status, 'page' => $pt_page + 1 ] ) ); ?>"><?php esc_html_e( 'Next', 'publictech-terminal' ); ?></a>
			<?php else : ?>
				<span class="pt-cty-sub"><?php esc_html_e( 'Next', 'publictech-terminal' ); ?></span>
			<?php endif; ?>
		</nav>
	<?php endif; ?>
</section>
</main>

<?php get_footer(); ?>
