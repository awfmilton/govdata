<?php
/**
 * Sources panel and attribution line shared by the Immigration page templates.
 *
 * Expects: $pt_imm_p (payload), $pt_imm_dataset (name used in the credit line), $pt_imm_notes (extra sentences).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Terms;

$pt_imm_src  = (array) ( $pt_imm_p['sources'] ?? [] );
$pt_imm_date = substr( (string) ( $pt_imm_p['generated_at'] ?? gmdate( 'Y-m-d' ) ), 0, 10 );
?>
<div class="panel corner" id="sources" style="margin-top:14px">
	<div class="hd"><h3>◇ <?php esc_html_e( 'Sources', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'OFFICIAL PUBLISHERS', 'publictech-terminal' ); ?></span></div>
	<div class="bd">
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<?php foreach ( $pt_imm_src as $pt_s ) : ?>
				<li><a href="<?php echo esc_url( (string) $pt_s[2] ); ?>" rel="noopener"><?php echo esc_html( (string) $pt_s[0] ); ?></a> — <?php echo esc_html( (string) $pt_s[1] ); ?><?php if ( ! empty( $pt_s[3] ) ) : ?> <span class="pt-cty-sub">(<?php echo esc_html( sprintf( 'published' === ( $pt_s[4] ?? '' ) ? __( 'updated by the publisher %s', 'publictech-terminal' ) : __( 'retrieved %s', 'publictech-terminal' ), (string) $pt_s[3] ) ); ?>)</span><?php endif; ?></li>
			<?php endforeach; ?>
		</ul>
		<?php foreach ( (array) ( $pt_imm_notes ?? [] ) as $pt_n ) : ?>
			<p class="pt-cty-note"><?php echo esc_html( (string) $pt_n ); ?></p>
		<?php endforeach; ?>
		<?php echo \PublicTech\Core\Access_Tiers::nc_notice(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside; '' on pages without non-commercial data ?>
		<p class="pt-cty-note pt-imm-credit">
			<?php echo esc_html( Terms::credit_line( (string) $pt_imm_dataset, $pt_imm_date ) ); ?>.
			<?php esc_html_e( 'Original data: Government of Canada (Open Government Licence – Canada) and the publishers above.', 'publictech-terminal' ); ?>
			<a href="<?php echo esc_url( home_url( '/attribution/' ) ); ?>"><?php esc_html_e( 'How to credit this data', 'publictech-terminal' ); ?></a> ·
			<a href="<?php echo esc_url( home_url( '/docs/immigration/' ) ); ?>"><?php esc_html_e( 'How these pages are built', 'publictech-terminal' ); ?></a>
		</p>
	</div>
</div>
