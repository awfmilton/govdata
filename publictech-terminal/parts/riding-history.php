<?php
/**
 * Historical riding or member terms table.
 *
 * Expects the including template to set:
 *   $pt_terms             array   List of term arrays from Ridings::terms_for_post() or terms_for_riding().
 *   $pt_history_mode      string  'mp' or 'riding'.
 *   $pt_history_title     string  Optional custom panel heading.
 *   $pt_history_fallback  string  Optional riding name shown when $pt_terms is empty.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

$pt_terms            = isset( $pt_terms ) && is_array( $pt_terms ) ? $pt_terms : [];
$pt_history_mode     = ( isset( $pt_history_mode ) && 'riding' === $pt_history_mode ) ? 'riding' : 'mp';
$pt_history_title    = isset( $pt_history_title ) ? trim( (string) $pt_history_title ) : '';
$pt_history_fallback = isset( $pt_history_fallback ) ? trim( (string) $pt_history_fallback ) : '';

$pt_default_title = ( 'riding' === $pt_history_mode )
	? __( 'Members for this riding', 'publictech-terminal' )
	: __( 'Ridings represented', 'publictech-terminal' );
$pt_heading_text  = '' !== $pt_history_title ? ltrim( $pt_history_title, "◇ \t" ) : $pt_default_title;

$pt_term_count = count( $pt_terms );
$pt_meta_label = $pt_term_count > 0
	/* translators: %s: number of terms */
	? sprintf( _n( '%s TERM', '%s TERMS', $pt_term_count, 'publictech-terminal' ), number_format_i18n( $pt_term_count ) )
	: __( 'HISTORY', 'publictech-terminal' );

$pt_has_ridings  = class_exists( \PublicTech\Core\Ridings::class );
$pt_current_ord  = $pt_has_ridings ? \PublicTech\Core\Ridings::CURRENT_ORDER : 2023;
$pt_th_style     = 'text-align:left;padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2)';
$pt_td_style     = 'padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3)';
$pt_date_style   = $pt_td_style . ';color:var(--ink-2);white-space:nowrap';
?>
<div class="panel corner" id="riding-history" style="margin-top:14px">
	<div class="hd">
		<h3>◇ <?php echo esc_html( $pt_heading_text ); ?></h3>
		<span class="meta"><?php echo esc_html( $pt_meta_label ); ?></span>
	</div>
	<div class="bd">
		<?php if ( empty( $pt_terms ) ) : ?>
			<?php if ( '' !== $pt_history_fallback ) : ?>
				<p style="font-size:12px;margin:0 0 6px;line-height:1.5">
					<?php
					/* translators: %s: riding name */
					printf( esc_html__( 'Riding on record: %s.', 'publictech-terminal' ), esc_html( $pt_history_fallback ) );
					?>
				</p>
			<?php endif; ?>
			<p class="dim" style="font-size:12px;margin:0;line-height:1.5">
				<?php
				if ( 'riding' === $pt_history_mode ) {
					esc_html_e( 'No term dates are on record for this riding yet.', 'publictech-terminal' );
				} else {
					esc_html_e( 'No term dates are on record for this member yet.', 'publictech-terminal' );
				}
				?>
			</p>
		<?php else : ?>
			<div style="overflow-x:auto">
				<table style="width:100%;border-collapse:collapse;font-size:12px">
					<thead>
						<tr>
							<?php if ( 'mp' === $pt_history_mode ) : ?>
								<th style="<?php echo esc_attr( $pt_th_style ); ?>"><?php esc_html_e( 'Riding', 'publictech-terminal' ); ?></th>
								<th style="<?php echo esc_attr( $pt_th_style ); ?>"><?php esc_html_e( 'Boundaries', 'publictech-terminal' ); ?></th>
							<?php else : ?>
								<th style="<?php echo esc_attr( $pt_th_style ); ?>"><?php esc_html_e( 'Member', 'publictech-terminal' ); ?></th>
							<?php endif; ?>
							<th style="<?php echo esc_attr( $pt_th_style ); ?>"><?php esc_html_e( 'Party', 'publictech-terminal' ); ?></th>
							<th style="<?php echo esc_attr( $pt_th_style ); ?>"><?php esc_html_e( 'From', 'publictech-terminal' ); ?></th>
							<th style="<?php echo esc_attr( $pt_th_style ); ?>"><?php esc_html_e( 'To', 'publictech-terminal' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $pt_terms as $pt_t ) :
							$pt_t_code  = (string) ( $pt_t['code'] ?? '' );
							$pt_t_order = (int) ( $pt_t['rep_order'] ?? 0 );
							$pt_t_rname = (string) ( $pt_t['riding_name'] ?? '' );
							$pt_t_party = (string) ( $pt_t['party'] ?? '' );
							$pt_t_start = (string) ( $pt_t['start_date'] ?? '' );
							$pt_t_end   = (string) ( $pt_t['end_date'] ?? '' );

							$pt_from_str = '';
							if ( '' !== $pt_t_start ) {
								$pt_from_ts  = strtotime( $pt_t_start );
								$pt_from_str = false !== $pt_from_ts ? date_i18n( 'M j, Y', $pt_from_ts ) : $pt_t_start;
							}
							if ( '' === $pt_t_end ) {
								$pt_to_str = __( 'Present', 'publictech-terminal' );
							} else {
								$pt_to_ts  = strtotime( $pt_t_end );
								$pt_to_str = false !== $pt_to_ts ? date_i18n( 'M j, Y', $pt_to_ts ) : $pt_t_end;
							}
							?>
							<tr>
								<?php if ( 'mp' === $pt_history_mode ) :
									$pt_ord_short = $pt_has_ridings
										? \PublicTech\Core\Ridings::order_short( $pt_t_order )
										: ( $pt_t_order > 0 ? sprintf( __( '%d order', 'publictech-terminal' ), $pt_t_order ) : '' );
									?>
									<td style="<?php echo esc_attr( $pt_td_style ); ?>">
										<?php if ( $pt_has_ridings && $pt_t_order === $pt_current_ord && '' !== $pt_t_code ) : ?>
											<a style="color:var(--accent)" href="<?php echo esc_url( \PublicTech\Core\Ridings::url( $pt_t_code ) ); ?>"><?php echo esc_html( $pt_t_rname ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $pt_t_rname ); ?>
										<?php endif; ?>
									</td>
									<td style="<?php echo esc_attr( $pt_td_style ); ?>;color:var(--ink-2)"><?php echo esc_html( $pt_ord_short ); ?></td>
								<?php else :
									$pt_m_name = (string) ( $pt_t['mp_name'] ?? '' );
									$pt_m_url  = (string) ( $pt_t['mp_url'] ?? '' );
									?>
									<td style="<?php echo esc_attr( $pt_td_style ); ?>">
										<?php if ( '' !== $pt_m_url && '' !== $pt_m_name ) : ?>
											<a style="color:var(--accent)" href="<?php echo esc_url( $pt_m_url ); ?>"><?php echo esc_html( $pt_m_name ); ?></a>
										<?php else : ?>
											<?php echo esc_html( '' !== $pt_m_name ? $pt_m_name : __( 'Unknown member', 'publictech-terminal' ) ); ?>
										<?php endif; ?>
									</td>
								<?php endif; ?>
								<td style="<?php echo esc_attr( $pt_td_style ); ?>"><?php echo esc_html( $pt_t_party ); ?></td>
								<td style="<?php echo esc_attr( $pt_date_style ); ?>"><?php echo esc_html( $pt_from_str ); ?></td>
								<td style="<?php echo esc_attr( $pt_date_style ); ?>"><?php echo esc_html( $pt_to_str ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<p class="dim" style="font-size:11px;margin:10px 0 0;line-height:1.5">
				<?php
				if ( 'mp' === $pt_history_mode ) {
					esc_html_e( 'Boundaries are the representation order in force when each term began. Current riding figures are shown on the page of the riding\'s current MP.', 'publictech-terminal' );
				} else {
					esc_html_e( 'Terms in this riding under its 2023 boundaries.', 'publictech-terminal' );
				}
				?>
			</p>

			<?php
			if ( 'mp' === $pt_history_mode && $pt_has_ridings ) :
				$pt_newest      = $pt_terms[0];
				$pt_newest_code = (string) ( $pt_newest['code'] ?? '' );
				$pt_newest_ord  = (int) ( $pt_newest['rep_order'] ?? 0 );
				$pt_newest_end  = (string) ( $pt_newest['end_date'] ?? '' );
				if ( '' !== $pt_newest_end
					&& $pt_newest_ord === $pt_current_ord
					&& '' !== $pt_newest_code
					&& 0 === \PublicTech\Core\Ridings::instance()->current_holder( $pt_newest_code )
				) :
					?>
					<p style="font-size:12px;margin:8px 0 0;line-height:1.5">
						<?php esc_html_e( 'This seat is currently vacant.', 'publictech-terminal' ); ?>
						<a style="color:var(--accent)" href="<?php echo esc_url( \PublicTech\Core\Ridings::url( $pt_newest_code ) ); ?>"><?php esc_html_e( 'See the riding page', 'publictech-terminal' ); ?></a>.
					</p>
				<?php endif; ?>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</div>
