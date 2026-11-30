<?php
/**
 * MP page: votes beside words, and lobbying beside what the member later said.
 *
 * Expects $mp_id (the member-parliament post). Reads \PublicTech\Core\Hansard::mp_report(), precomputed weekly by
 * database/hansard/mp_links.py from House divisions, Hansard and the Registry of Lobbyists.
 *
 * Wording rule: these are events in time order, not influence. Say what happened and when; never imply cause.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Hansard;

if ( ! class_exists( Hansard::class ) ) {
	return;
}
$pt_op_id = (int) get_post_meta( $mp_id, 'op_politician_id', true );
$pt_hr    = Hansard::mp_report( $pt_op_id );
if ( ! $pt_hr ) {
	return;
}
$pt_bills   = (array) ( $pt_hr['bills'] ?? [] );
$pt_lobby   = (array) ( $pt_hr['lobbying'] ?? [] );
$pt_lbills  = (array) ( $pt_hr['lobby_bills'] ?? [] );
$pt_shown   = 25;
$pt_td      = 'padding:5px 8px 5px 0;border-bottom:1px solid var(--ink-3);vertical-align:top';
$pt_th      = 'text-align:left;padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2);font-weight:normal';
$pt_bill_label = static function ( string $key ): string {             // "45-1/C-5" -> "C-5 (45-1)"
	$p = explode( '/', $key, 2 );
	return count( $p ) === 2 ? $p[1] . ' (' . $p[0] . ')' : $key;
};
$pt_votes_html = static function ( array $votes ): string {          // [date, Y|N|P, A|N|?, against caucus 0|1]
	if ( ! $votes ) {
		return '<span class="dim">' . esc_html__( 'no recorded vote', 'publictech-terminal' ) . '</span>';
	}
	$names = [ 'Y' => __( 'Yea', 'publictech-terminal' ), 'N' => __( 'Nay', 'publictech-terminal' ), 'P' => __( 'Paired', 'publictech-terminal' ) ];
	$res   = [ 'A' => __( 'agreed to', 'publictech-terminal' ), 'N' => __( 'negatived', 'publictech-terminal' ) ];
	$out   = [];
	foreach ( $votes as $v ) {
		[ $date, $vote, $result, $against ] = array_pad( (array) $v, 4, '' );
		$colour = 'Y' === $vote ? 'var(--pos)' : ( 'N' === $vote ? 'var(--neg)' : 'var(--ink-2)' );
		$out[]  = '<b style="color:' . $colour . '">' . esc_html( $names[ $vote ] ?? '?' ) . '</b> ' . esc_html( (string) $date )
			. ( isset( $res[ $result ] ) ? ' <span class="dim">(' . esc_html( $res[ $result ] ) . ')</span>' : '' )
			. ( $against ? ' <span style="color:var(--warn)">· ' . esc_html__( 'against own caucus', 'publictech-terminal' ) . '</span>' : '' );
	}
	return implode( '<br>', $out );
};
$pt_against = 0;
$pt_nvotes  = 0;
foreach ( $pt_bills as $b ) {
	foreach ( (array) $b['votes'] as $v ) {
		$pt_nvotes++;
		$pt_against += ! empty( $v[3] ) ? 1 : 0;
	}
}
?>

<div class="panel corner pt-mp-bills-record" id="bills-record">
	<div class="hd">
		<h3>◇ <?php esc_html_e( 'Bills: how this member voted and what they said', 'publictech-terminal' ); ?></h3>
		<span class="meta"><?php esc_html_e( 'HOUSE DIVISIONS · HANSARD', 'publictech-terminal' ); ?></span>
	</div>
	<div class="bd">
		<?php if ( $pt_bills ) : ?>
			<p class="dim" style="font-size:12px;margin:0 0 8px;line-height:1.6"><?php
				printf(
					/* translators: 1: bills, 2: recorded votes, 3: votes against the member's caucus majority */
					esc_html__( '%1$s bills with a recorded vote or a statement by this member. %2$s recorded votes on bills, %3$s of them against the majority of the member’s own caucus.', 'publictech-terminal' ),
					esc_html( number_format_i18n( (int) ( $pt_hr['bills_total'] ?? count( $pt_bills ) ) ) ),
					esc_html( number_format_i18n( $pt_nvotes ) ),
					esc_html( number_format_i18n( $pt_against ) )
				);
			?></p>
			<div style="overflow-x:auto"><table class="pt-data-table" style="width:100%;border-collapse:collapse;font-size:11px">
				<thead><tr>
					<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Bill', 'publictech-terminal' ); ?></th>
					<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Votes', 'publictech-terminal' ); ?></th>
					<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Statements on it', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pt_bills as $i => $b ) :
					$pt_key = (string) $b['key'];
					if ( $i === $pt_shown ) : ?>
				</tbody><tbody class="pt-more" hidden>
					<?php endif; ?>
					<tr>
						<td style="<?php echo esc_attr( $pt_td ); ?>;max-width:320px"><span class="mono"><?php echo esc_html( $pt_bill_label( $pt_key ) ); ?></span> <?php echo esc_html( (string) $b['title'] ); ?></td>
						<td style="<?php echo esc_attr( $pt_td ); ?>;white-space:nowrap"><?php echo wp_kses_post( $pt_votes_html( (array) $b['votes'] ) ); ?></td>
						<td style="<?php echo esc_attr( $pt_td ); ?>;white-space:nowrap"><?php if ( (int) $b['statements'] > 0 ) : ?>
							<a href="<?php echo esc_url( Hansard::speaker_bill_url( $pt_op_id, $pt_key ) ); ?>"><?php echo esc_html( number_format_i18n( (int) $b['statements'] ) ); ?> →</a>
						<?php else : ?><span class="dim">0</span><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php if ( count( $pt_bills ) > $pt_shown ) : ?>
				<button type="button" class="btn" style="margin-top:8px" onclick="this.previousElementSibling.querySelectorAll('.pt-more').forEach(function(t){t.hidden=false});this.remove()"><?php
					/* translators: %s: number of further bills */
					printf( esc_html__( 'Show %s more', 'publictech-terminal' ), esc_html( number_format_i18n( count( $pt_bills ) - $pt_shown ) ) );
				?></button>
			<?php endif; ?>
			<p class="dim" style="font-size:10px;margin:8px 0 0;line-height:1.6"><?php esc_html_e( '“Against own caucus” means the member voted differently from most members of their caucus in that division. Statements are House and committee interventions linked to the bill by openparliament.ca. Votes from the 38th Parliament (2004) on.', 'publictech-terminal' ); ?></p>
		<?php else : ?>
			<p class="dim" style="font-size:12px;margin:0"><?php esc_html_e( 'No recorded votes or statements on bills for this member.', 'publictech-terminal' ); ?></p>
		<?php endif; ?>
	</div>
</div>

<div class="panel corner pt-mp-lobbying" id="lobbying">
	<div class="hd">
		<h3>◇ <?php esc_html_e( 'Lobbying, and what the member later said in the House', 'publictech-terminal' ); ?></h3>
		<span class="meta"><?php esc_html_e( 'REGISTRY OF LOBBYISTS · HANSARD', 'publictech-terminal' ); ?></span>
	</div>
	<div class="bd">
		<?php if ( $pt_lobby ) : ?>
			<p class="dim" style="font-size:12px;margin:0 0 8px;line-height:1.6"><?php
				printf(
					/* translators: 1: communications, 2: organisations */
					esc_html__( 'Lobbyists reported %1$s communications with this member on behalf of %2$s organizations. For each, the count of the member’s later House and committee statements that name it.', 'publictech-terminal' ),
					esc_html( number_format_i18n( (int) ( $pt_hr['lobbying_communications_total'] ?? 0 ) ) ),
					esc_html( number_format_i18n( (int) ( $pt_hr['lobbying_orgs_total'] ?? count( $pt_lobby ) ) ) )
				);
			?></p>
			<div style="overflow-x:auto"><table class="pt-data-table" style="width:100%;border-collapse:collapse;font-size:11px">
				<thead><tr>
					<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Organization (client)', 'publictech-terminal' ); ?></th>
					<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Communications', 'publictech-terminal' ); ?></th>
					<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Later named it in the House', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pt_lobby as $i => $o ) :
					if ( $i === $pt_shown ) : ?>
				</tbody><tbody class="pt-more" hidden>
					<?php endif; ?>
					<tr>
						<td style="<?php echo esc_attr( $pt_td ); ?>;max-width:320px"><?php echo esc_html( (string) $o['org'] ); ?></td>
						<td style="<?php echo esc_attr( $pt_td ); ?>;white-space:nowrap"><?php echo esc_html( number_format_i18n( (int) $o['communications'] ) ); ?> · <?php echo esc_html( $o['first'] === $o['last'] ? $o['first'] : $o['first'] . ' – ' . $o['last'] ); ?></td>
						<td style="<?php echo esc_attr( $pt_td ); ?>;white-space:nowrap"><?php if ( (int) $o['later_mentions'] > 0 ) : ?>
							<a href="<?php echo esc_url( Hansard::speaker_mention_url( $pt_op_id, (string) $o['search'], (string) $o['first'] ) ); ?>"><?php
								/* translators: 1: statements, 2: date of the first */
								printf( esc_html( _n( '%1$s statement, %2$s →', '%1$s statements, first %2$s →', (int) $o['later_mentions'], 'publictech-terminal' ) ), esc_html( number_format_i18n( (int) $o['later_mentions'] ) ), esc_html( (string) $o['first_mention'] ) );
							?></a>
						<?php elseif ( empty( $o['search'] ) ) : ?><span class="dim"><?php esc_html_e( 'name too short to search', 'publictech-terminal' ); ?></span>
						<?php else : ?><span class="dim"><?php esc_html_e( 'none found', 'publictech-terminal' ); ?></span><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php if ( count( $pt_lobby ) > $pt_shown ) : ?>
				<button type="button" class="btn" style="margin-top:8px" onclick="this.previousElementSibling.querySelectorAll('.pt-more').forEach(function(t){t.hidden=false});this.remove()"><?php
					/* translators: %s: number of further organizations */
					printf( esc_html__( 'Show %s more', 'publictech-terminal' ), esc_html( number_format_i18n( count( $pt_lobby ) - $pt_shown ) ) );
				?></button>
			<?php endif; ?>

			<?php if ( $pt_lbills ) : ?>
				<h4 style="font-size:12px;margin:16px 0 6px"><?php esc_html_e( 'Lobbying that named a bill', 'publictech-terminal' ); ?></h4>
				<div style="overflow-x:auto"><table class="pt-data-table" style="width:100%;border-collapse:collapse;font-size:11px">
					<thead><tr>
						<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Bill', 'publictech-terminal' ); ?></th>
						<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Lobbied by', 'publictech-terminal' ); ?></th>
						<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Member’s votes', 'publictech-terminal' ); ?></th>
						<th style="<?php echo esc_attr( $pt_th ); ?>"><?php esc_html_e( 'Statements on it', 'publictech-terminal' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $pt_lbills as $lb ) : ?>
						<tr>
							<td style="<?php echo esc_attr( $pt_td ); ?>;max-width:260px"><span class="mono"><?php echo esc_html( $pt_bill_label( (string) $lb['key'] ) ); ?></span> <?php echo esc_html( (string) $lb['title'] ); ?></td>
							<td style="<?php echo esc_attr( $pt_td ); ?>;max-width:260px"><?php echo esc_html( implode( '; ', (array) $lb['orgs'] ) ); ?><br><span class="dim"><?php
								/* translators: 1: communications, 2: date range */
								printf( esc_html__( '%1$s communications · %2$s', 'publictech-terminal' ), esc_html( number_format_i18n( (int) $lb['communications'] ) ), esc_html( $lb['first'] === $lb['last'] ? $lb['first'] : $lb['first'] . ' – ' . $lb['last'] ) );
							?></span></td>
							<td style="<?php echo esc_attr( $pt_td ); ?>;white-space:nowrap"><?php echo wp_kses_post( $pt_votes_html( (array) $lb['votes'] ) ); ?></td>
							<td style="<?php echo esc_attr( $pt_td ); ?>;white-space:nowrap"><?php if ( (int) $lb['statements'] > 0 ) : ?>
								<a href="<?php echo esc_url( Hansard::speaker_bill_url( $pt_op_id, (string) $lb['key'] ) ); ?>"><?php echo esc_html( number_format_i18n( (int) $lb['statements'] ) ); ?> →</a>
							<?php else : ?><span class="dim">0</span><?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>

			<p class="dim" style="font-size:10px;margin:8px 0 0;line-height:1.6"><?php esc_html_e( 'These are events in time order, not evidence of influence. Meeting lobbyists is part of an MP’s and a minister’s work. Communications come from monthly reports filed with the Commissioner of Lobbying and are matched to this member by name only where the match is unambiguous during their term. A statement counts when it names the organization (legal suffixes removed) on or after its first communication; abbreviations and informal names are not counted, so the numbers are a minimum. Bills are matched when a report names one (“Bill C-39”) in the session in force on its date.', 'publictech-terminal' ); ?></p>
		<?php else : ?>
			<p class="dim" style="font-size:12px;margin:0"><?php esc_html_e( 'No lobbying communications with this member are recorded in the Registry of Lobbyists (or none could be matched to them unambiguously).', 'publictech-terminal' ); ?></p>
		<?php endif; ?>
	</div>
</div>
