<?php
/**
 * Renders one recorded House of Commons vote on a bill: heading, description, links, party chart host,
 * party breakdown table and (when $pt_bv_full is true) a filterable, sortable, CSV-exportable MP table.
 *
 * Expects:
 *   $pt_bv         (array) vote payload from Bill_Pages
 *   $pt_bv_members (array) list of MP vote rows (may be [])
 *   $pt_bv_bill    (array) bill payload
 *   $pt_bv_full    (bool)  whether to show the individual MP table
 * Optional:
 *   $pt_bv_open    (bool)  whether the MP table <details> starts open (default: Bill_Pages::is_vote())
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Bill_Pages;

$pt_bv         = (array) ( $pt_bv ?? [] );
$pt_bv_members = (array) ( $pt_bv_members ?? [] );
$pt_bv_bill    = (array) ( $pt_bv_bill ?? [] );
$pt_bv_full    = ! empty( $pt_bv_full );
$pt_bv_open    = isset( $pt_bv_open ) ? (bool) $pt_bv_open : Bill_Pages::is_vote();

if ( ! $pt_bv ) {
	return;
}

$pt_bv_id      = (int) ( $pt_bv['id'] ?? 0 );
$pt_bv_num     = (int) ( $pt_bv['number'] ?? 0 );
$pt_bv_date    = Bill_Pages::fmt_date( (string) ( $pt_bv['date'] ?? '' ) );
$pt_bv_parties = (array) ( $pt_bv['parties'] ?? [] );
$pt_bv_chart_h = ( count( $pt_bv_parties ) * 24 ) + 40;
$pt_bv_passed  = 'Y' === (string) ( $pt_bv['result'] ?? '' );
$pt_bv_tbl_id  = 'ptBillMembers-' . $pt_bv_id;
?>
<div class="pt-bills-vote" id="vote-<?php echo (int) $pt_bv_num; ?>">
	<div class="pt-bills-vote-hd">
		<strong><?php echo esc_html( (string) ( $pt_bv['type_label'] ?? '' ) ); ?></strong>
		<?php if ( $pt_bv_num > 0 ) : ?>
			<span class="mono pt-cty-sub">
				<?php
				/* translators: %d: House of Commons division number */
				echo esc_html( sprintf( __( 'Division %d', 'publictech-terminal' ), $pt_bv_num ) );
				?>
			</span>
		<?php endif; ?>
		<?php if ( '' !== $pt_bv_date ) : ?>
			<span class="mono pt-cty-sub"><?php echo esc_html( $pt_bv_date ); ?></span>
		<?php endif; ?>
		<span class="pt-cty-tag <?php echo $pt_bv_passed ? 't-trade' : 't-sanctions'; ?>"><?php echo esc_html( (string) ( $pt_bv['result_label'] ?? '' ) ); ?></span>
		<span class="mono pt-bills-vote-tally">
			<?php
			/* translators: 1: yea count, 2: nay count, 3: paired count */
			echo esc_html(
				sprintf(
					__( '%1$s yea to %2$s nay, %3$s paired', 'publictech-terminal' ),
					number_format_i18n( (int) ( $pt_bv['yea'] ?? 0 ) ),
					number_format_i18n( (int) ( $pt_bv['nay'] ?? 0 ) ),
					number_format_i18n( (int) ( $pt_bv['paired'] ?? 0 ) )
				)
			);
			?>
		</span>
	</div>

	<?php if ( ! empty( $pt_bv['description'] ) ) : ?>
		<p class="pt-cty-note pt-bills-vote-desc"><?php echo esc_html( (string) $pt_bv['description'] ); ?></p>
	<?php endif; ?>

	<div class="pt-bills-vote-links pt-cty-note">
		<?php if ( ! empty( $pt_bv['url'] ) ) : ?>
			<a href="<?php echo esc_url( (string) $pt_bv['url'] ); ?>">
				<?php echo Bill_Pages::is_vote() ? esc_html__( 'Permalink to this vote', 'publictech-terminal' ) : esc_html__( 'Vote page', 'publictech-terminal' ); ?>
			</a>
		<?php endif; ?>
		<?php if ( ! empty( $pt_bv['url'] ) && ! empty( $pt_bv['commons_url'] ) ) : ?>
			·
		<?php endif; ?>
		<?php if ( ! empty( $pt_bv['commons_url'] ) ) : ?>
			<a href="<?php echo esc_url( (string) $pt_bv['commons_url'] ); ?>" rel="noopener"><?php esc_html_e( 'House of Commons page', 'publictech-terminal' ); ?></a>
		<?php endif; ?>
	</div>

	<?php if ( $pt_bv_parties ) : ?>
		<div class="chart-host" id="ptBillVote-<?php echo (int) $pt_bv_id; ?>" style="height:<?php echo (int) $pt_bv_chart_h; ?>px"></div>
		<div id="ptBillVoteKey-<?php echo (int) $pt_bv_id; ?>" class="pt-imm-legend"></div>

		<div class="pt-cty-scroll pt-bills-party-wrap">
			<table class="pt-cty-table compact">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Party', 'publictech-terminal' ); ?></th>
						<th><?php esc_html_e( 'Yea', 'publictech-terminal' ); ?></th>
						<th><?php esc_html_e( 'Nay', 'publictech-terminal' ); ?></th>
						<th><?php esc_html_e( 'Paired', 'publictech-terminal' ); ?></th>
						<th><?php esc_html_e( 'Did not vote', 'publictech-terminal' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $pt_bv_parties as $pt_p ) : ?>
						<tr>
							<td><?php echo esc_html( (string) ( $pt_p['party'] ?? '' ) ); ?></td>
							<td class="mono"><?php echo esc_html( number_format_i18n( (int) ( $pt_p['yea'] ?? 0 ) ) ); ?></td>
							<td class="mono"><?php echo esc_html( number_format_i18n( (int) ( $pt_p['nay'] ?? 0 ) ) ); ?></td>
							<td class="mono"><?php echo esc_html( number_format_i18n( (int) ( $pt_p['paired'] ?? 0 ) ) ); ?></td>
							<td class="mono"><?php echo esc_html( number_format_i18n( (int) ( $pt_p['absent'] ?? 0 ) ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>

	<?php if ( $pt_bv_full ) : ?>
		<details class="pt-imm-details pt-bills-members"<?php echo $pt_bv_open ? ' open' : ''; ?>>
			<summary>
				<?php
				/* translators: %s: formatted count of MPs recorded on this vote */
				echo esc_html(
					sprintf(
						_n(
							'How each MP voted (%s MP)',
							'How each MP voted (%s MPs)',
							count( $pt_bv_members ),
							'publictech-terminal'
						),
						number_format_i18n( count( $pt_bv_members ) )
					)
				);
				?>
			</summary>
			<?php if ( $pt_bv_members ) : ?>
				<div class="pt-imm-controls">
					<input
						type="search"
						class="pt-cty-filter"
						data-pt-filter="#<?php echo esc_attr( $pt_bv_tbl_id ); ?>"
						placeholder="<?php esc_attr_e( 'Filter by MP, party or vote', 'publictech-terminal' ); ?>"
						aria-label="<?php esc_attr_e( 'Filter MPs on this vote', 'publictech-terminal' ); ?>"
					>
					<button
						type="button"
						class="pt-cty-tag pt-imm-csv"
						data-pt-bills-csv="#<?php echo esc_attr( $pt_bv_tbl_id ); ?>"
					><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></button>
				</div>
				<div class="pt-cty-scroll" style="max-height:520px">
					<table class="pt-cty-table compact sortable" id="<?php echo esc_attr( $pt_bv_tbl_id ); ?>">
						<thead>
							<tr>
								<th data-sort="text"><?php esc_html_e( 'MP', 'publictech-terminal' ); ?></th>
								<th data-sort="text"><?php esc_html_e( 'Party', 'publictech-terminal' ); ?></th>
								<th data-sort="text"><?php esc_html_e( 'Vote', 'publictech-terminal' ); ?></th>
								<th data-sort="text"><?php esc_html_e( 'Party line', 'publictech-terminal' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $pt_bv_members as $pt_m ) :
								$pt_m_name    = (string) ( $pt_m['name'] ?? '' );
								$pt_m_party   = (string) ( $pt_m['party'] ?? '' );
								$pt_m_vlabel  = (string) ( $pt_m['vote_label'] ?? '' );
								$pt_m_dissent = ! empty( $pt_m['dissent'] );
								$pt_m_url     = (string) ( $pt_m['url'] ?? '' );
								$pt_m_search  = mb_strtolower(
									$pt_m_name . ' ' . $pt_m_party . ' ' . $pt_m_vlabel . ( $pt_m_dissent ? ' voted against most of own party' : '' )
								);
								?>
								<tr data-name="<?php echo esc_attr( $pt_m_search ); ?>">
									<td data-v="<?php echo esc_attr( $pt_m_name ); ?>">
										<?php if ( '' !== $pt_m_url ) : ?>
											<a href="<?php echo esc_url( $pt_m_url ); ?>"><?php echo esc_html( $pt_m_name ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $pt_m_name ); ?>
										<?php endif; ?>
									</td>
									<td data-v="<?php echo esc_attr( $pt_m_party ); ?>"><?php echo esc_html( $pt_m_party ); ?></td>
									<td data-v="<?php echo esc_attr( $pt_m_vlabel ); ?>"><?php echo esc_html( $pt_m_vlabel ); ?></td>
									<td data-v="<?php echo $pt_m_dissent ? '1' : '0'; ?>">
										<?php if ( $pt_m_dissent ) : ?>
											<span class="pt-cty-tag t-tax"><?php esc_html_e( 'Voted against most of own party', 'publictech-terminal' ); ?></span>
										<?php else : ?>
											-
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<p class="pt-cty-note"><?php esc_html_e( 'Individual MP vote records are not available for this division.', 'publictech-terminal' ); ?></p>
			<?php endif; ?>
		</details>
	<?php endif; ?>
</div>
