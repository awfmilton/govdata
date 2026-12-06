<?php
/**
 * Parliamentary activity panels for the MP profile page.
 *
 * Renders HTML skeletons with data-pt-parl-* attributes for mandates, votes,
 * committees and elections. JavaScript in single-member-parliament.php fetches
 * /publictech/v1/mp/{id}/parliament and injects those panels at runtime.
 * Sponsored bills are server-rendered from the bills database (Bill_Pages).
 *
 * Expects the including template to have set:
 *   $mp_id     (int)  WordPress post ID of the member-parliament post.
 *
 * Data shown:
 *   • Electoral mandate history  — mp_mandates + op_core_riding
 *   • Vote record                — op_votes_membervote + op_votes_vote
 *   • Bills sponsored: sourced from the bills database (Bill_Pages::mp_sponsored)
 *   • Committee memberships      — op_committees_committeemembership
 *   • Election results           — op_elections_electionresult (if available)
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

$pt_mp_id = isset( $mp_id ) ? (int) $mp_id : 0;
if ( $pt_mp_id <= 0 ) {
	return;
}

$pt_op_pol_id = (int) get_post_meta( $pt_mp_id, 'op_politician_id', true );
?>

<div id="pt-parliament" data-mp-id="<?php echo esc_attr( $pt_mp_id ); ?>" style="margin-top:24px">

	<?php if ( ! $pt_op_pol_id ) : ?>
		<div class="panel corner">
			<div class="hd"><h3>◇ <?php esc_html_e( 'Parliamentary Record', 'publictech-terminal' ); ?></h3><span class="meta">OP</span></div>
			<div class="bd" style="font-size:12px;color:var(--ink-2);line-height:1.6">
				<?php esc_html_e( 'Parliamentary record not yet linked to the OpenParliament dataset for this member.', 'publictech-terminal' ); ?>
			</div>
		</div>
	<?php return; endif; ?>

	<!-- ── Electoral Mandate History ──────────────────────────────────────── -->
	<div class="panel corner" id="pt-parl-mandates">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Electoral Mandate History', 'publictech-terminal' ); ?></h3>
			<span class="meta" id="pt-mandates-meta">OP · LOADING</span>
		</div>
		<div class="bd" id="pt-mandates-body">
			<div class="pt-parl-loading dim mono" style="font-size:11px"><?php esc_html_e( 'Loading…', 'publictech-terminal' ); ?></div>
		</div>
	</div>

	<!-- ── Vote Record ────────────────────────────────────────────────────── -->
	<div class="panel corner" id="pt-parl-votes" style="margin-top:18px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Parliamentary Vote Record', 'publictech-terminal' ); ?></h3>
			<span class="meta">
				<?php if ( class_exists( \PublicTech\Core\Bill_Pages::class ) ) : ?>
					<a href="<?php echo esc_url( \PublicTech\Core\Bill_Pages::mp_votes_url( $pt_op_pol_id ) ); ?>" style="color:var(--accent);margin-right:10px"><?php esc_html_e( 'All votes on bills', 'publictech-terminal' ); ?></a>
				<?php endif; ?>
				<span id="pt-votes-meta">OP · LOADING</span>
			</span>
		</div>
		<div class="bd" id="pt-votes-body">
			<div class="pt-parl-loading dim mono" style="font-size:11px"><?php esc_html_e( 'Loading…', 'publictech-terminal' ); ?></div>
		</div>
	</div>

	<!-- Bills sponsored (server-rendered from the bills database) -->
	<?php
	$pt_has_bill_pages = class_exists( \PublicTech\Core\Bill_Pages::class );
	$pt_bills          = $pt_has_bill_pages ? \PublicTech\Core\Bill_Pages::instance()->mp_sponsored( $pt_op_pol_id ) : [];
	$pt_bills_n        = count( $pt_bills );
	?>
	<div class="panel corner" id="pt-parl-bills" style="margin-top:18px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Bills sponsored', 'publictech-terminal' ); ?></h3>
			<span class="meta" id="pt-bills-meta"><?php
				/* translators: %s: count of bills sponsored by this member */
				echo esc_html( sprintf( _n( 'LEGISINFO · %s BILL', 'LEGISINFO · %s BILLS', $pt_bills_n, 'publictech-terminal' ), number_format_i18n( $pt_bills_n ) ) );
			?></span>
		</div>
		<div class="bd" id="pt-bills-body">
			<?php if ( $pt_bills ) : ?>
				<div style="overflow-x:auto">
					<table class="pt-data-table" style="width:100%;border-collapse:collapse;font-size:11px">
						<thead>
							<tr>
								<th style="text-align:left;padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2)"><?php esc_html_e( 'Number', 'publictech-terminal' ); ?></th>
								<th style="text-align:left;padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2)"><?php esc_html_e( 'Title', 'publictech-terminal' ); ?></th>
								<th style="text-align:left;padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2)"><?php esc_html_e( 'Session', 'publictech-terminal' ); ?></th>
								<th style="text-align:left;padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2)"><?php esc_html_e( 'Introduced', 'publictech-terminal' ); ?></th>
								<th style="text-align:left;padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2)"><?php esc_html_e( 'Outcome', 'publictech-terminal' ); ?></th>
								<th style="text-align:left;padding:4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2)"><?php esc_html_e( 'Hansard', 'publictech-terminal' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $pt_bills as $pt_b ) :
							$pt_b_num    = (string) ( $pt_b['number'] ?? '' );
							$pt_b_sess   = (string) ( $pt_b['session'] ?? '' );
							$pt_b_title  = (string) ( $pt_b['title'] ?? $pt_b_num );
							$pt_b_url    = (string) ( $pt_b['url'] ?? '' );
							$pt_b_intro  = (string) ( $pt_b['introduced'] ?? '' );
							$pt_b_out    = (string) ( $pt_b['outcome_label'] ?? '' );
							$pt_b_is_law = 'law' === ( $pt_b['outcome'] ?? '' );
							$pt_b_debate = \PublicTech\Core\Bill_Pages::hansard_search_url( $pt_b_sess, $pt_b_num );
							?>
							<tr>
								<td style="padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);font-family:'JetBrains Mono',monospace;white-space:nowrap">
									<?php if ( '' !== $pt_b_url ) : ?>
										<a href="<?php echo esc_url( $pt_b_url ); ?>"><?php echo esc_html( $pt_b_num ); ?></a>
									<?php else : ?>
										<?php echo esc_html( $pt_b_num ); ?>
									<?php endif; ?>
								</td>
								<td style="padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);max-width:360px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?php echo esc_attr( $pt_b_title ); ?>"><?php echo esc_html( $pt_b_title ); ?></td>
								<td style="padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);white-space:nowrap"><?php echo esc_html( '' !== $pt_b_sess ? $pt_b_sess : '-' ); ?></td>
								<td style="padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);white-space:nowrap"><?php echo esc_html( '' !== $pt_b_intro ? $pt_b_intro : '-' ); ?></td>
								<td style="padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:<?php echo $pt_b_is_law ? 'var(--pos)' : 'var(--ink-2)'; ?>;white-space:nowrap"><?php echo esc_html( '' !== $pt_b_out ? $pt_b_out : '-' ); ?></td>
								<td style="padding:4px 0;border-bottom:1px solid var(--ink-3);white-space:nowrap"><a href="<?php echo esc_url( $pt_b_debate ); ?>"><?php esc_html_e( 'Debate', 'publictech-terminal' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<p class="dim mono" style="font-size:11px;margin:0"><?php esc_html_e( 'No sponsored bills found in the bills database.', 'publictech-terminal' ); ?></p>
			<?php endif; ?>
			<?php if ( $pt_has_bill_pages ) : ?>
				<p class="dim" style="font-size:11px;margin:10px 0 0">
					<a href="<?php echo esc_url( \PublicTech\Core\Bill_Pages::mp_votes_url( $pt_op_pol_id ) ); ?>" style="color:var(--accent)"><?php esc_html_e( 'All recorded votes by this MP on bills', 'publictech-terminal' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
	</div>

	<!-- ── Committee Memberships ──────────────────────────────────────────── -->
	<div class="panel corner" id="pt-parl-committees" style="margin-top:18px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Committee Memberships', 'publictech-terminal' ); ?></h3>
			<span class="meta" id="pt-committees-meta">OP · LOADING</span>
		</div>
		<div class="bd" id="pt-committees-body">
			<div class="pt-parl-loading dim mono" style="font-size:11px"><?php esc_html_e( 'Loading…', 'publictech-terminal' ); ?></div>
		</div>
	</div>

	<!-- ── Election Results (popular vote) ────────────────────────────────── -->
	<div class="panel corner" id="pt-parl-elections" style="margin-top:18px;display:none">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Election Results', 'publictech-terminal' ); ?></h3>
			<span class="meta" id="pt-elections-meta">EC</span>
		</div>
		<div class="bd" id="pt-elections-body"></div>
	</div>

</div><!-- #pt-parliament -->
