<?php
/**
 * Hero shared by the foreign worker approvals (LMIA) pages.
 *
 * Expects: $pt_lmia_crumb (array of [label, url|null]), $pt_lmia_title, $pt_lmia_lede, $pt_lmia_asof, $pt_lmia_tags (optional).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="hero corner" style="margin-bottom:14px">
	<div style="position:relative;z-index:1">
		<div class="mono uc pt-lmia-crumb">
			<?php foreach ( (array) $pt_lmia_crumb as $pt_i => $pt_c ) : ?>
				<?php echo $pt_i ? ' · ' : '◇ '; ?>
				<?php if ( ! empty( $pt_c[1] ) ) : ?><a href="<?php echo esc_url( (string) $pt_c[1] ); ?>"><?php echo esc_html( (string) $pt_c[0] ); ?></a><?php else : ?><?php echo esc_html( (string) $pt_c[0] ); ?><?php endif; ?>
			<?php endforeach; ?>
		</div>
		<h2 class="pt-lmia-h"><?php echo esc_html( (string) $pt_lmia_title ); ?></h2>
		<?php if ( ! empty( $pt_lmia_tags ) ) : ?>
			<div class="pt-imm-links" style="margin:2px 0 8px"><?php foreach ( (array) $pt_lmia_tags as $pt_t ) : ?><span class="pt-cty-tag"><?php echo esc_html( (string) $pt_t ); ?></span><?php endforeach; ?></div>
		<?php endif; ?>
		<div class="pt-lmia-lede"><?php echo esc_html( (string) $pt_lmia_lede ); ?></div>
		<?php if ( ! empty( $pt_lmia_asof ) ) : ?><div class="mono pt-imm-asof"><?php echo esc_html( (string) $pt_lmia_asof ); ?></div><?php endif; ?>
	</div>
</div>
