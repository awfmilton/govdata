<?php
/**
 * Hero and section links shared by the Immigration page templates.
 *
 * Expects: $pt_imm_key (payload key of this page), $pt_imm_title, $pt_imm_lede, $pt_imm_p (payload or []),
 * $pt_imm_asof (plain-language "data as of" line).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Immigration_Pages;

$pt_imm_nav = [
	'overview'       => __( 'Overview', 'publictech-terminal' ),
	'pr_countries'   => __( 'Permanent residents by country', 'publictech-terminal' ),
	'temporary'      => __( 'Students and workers', 'publictech-terminal' ),
	'refugee_claims' => __( 'Refugee claims', 'publictech-terminal' ),
	'asylum'         => __( 'Asylum seekers', 'publictech-terminal' ),
	'express_entry'  => __( 'Express Entry', 'publictech-terminal' ),
	'law_parliament' => __( 'Law and Parliament', 'publictech-terminal' ),
	'jobs'           => __( 'Jobs by immigrant status', 'publictech-terminal' ),
];
$pt_imm_ip = Immigration_Pages::instance();
?>
<div class="hero corner" style="margin-bottom:14px">
	<div style="position:relative;z-index:1">
		<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">
			<?php $pt_imm_home = $pt_imm_ip->url( 'overview' ); ?>
			<?php if ( $pt_imm_home && 'overview' !== $pt_imm_key ) : ?><a href="<?php echo esc_url( $pt_imm_home ); ?>" style="color:inherit">◇ <?php esc_html_e( 'Immigration', 'publictech-terminal' ); ?></a><?php else : ?>◇ <?php esc_html_e( 'Immigration', 'publictech-terminal' ); ?><?php endif; ?>
			· <?php esc_html_e( 'Canada', 'publictech-terminal' ); ?>
		</div>
		<h2 style="margin:0 0 6px;font-size:26px;font-weight:700;letter-spacing:0.02em"><?php echo esc_html( $pt_imm_title ); ?></h2>
		<div style="color:var(--ink-1);font-size:13px;line-height:1.6;max-width:760px"><?php echo esc_html( $pt_imm_lede ); ?></div>
		<div class="mono pt-imm-asof"><?php echo esc_html( $pt_imm_asof ); ?><?php if ( ! empty( $pt_imm_p['generated_at'] ) ) : ?> · <?php esc_html_e( 'BUILT', 'publictech-terminal' ); ?> <?php echo esc_html( substr( (string) $pt_imm_p['generated_at'], 0, 10 ) ); ?><?php endif; ?></div>
		<nav class="pt-imm-nav mono" aria-label="<?php esc_attr_e( 'Immigration pages', 'publictech-terminal' ); ?>">
			<?php foreach ( $pt_imm_nav as $pt_k => $pt_label ) :
				$pt_u = $pt_imm_ip->url( $pt_k );
				if ( $pt_k === $pt_imm_key ) : ?>
					<span class="on" aria-current="page"><?php echo esc_html( $pt_label ); ?></span>
				<?php elseif ( $pt_u ) : ?>
					<a href="<?php echo esc_url( $pt_u ); ?>"><?php echo esc_html( $pt_label ); ?></a>
				<?php endif;
			endforeach; ?>
			<a href="<?php echo esc_url( home_url( '/countries/' ) ); ?>"><?php esc_html_e( 'Country pages', 'publictech-terminal' ); ?></a>
			<a href="<?php echo esc_url( home_url( '/foreign-workers/' ) ); ?>"><?php esc_html_e( 'Foreign worker approvals (LMIA)', 'publictech-terminal' ); ?></a>
		</nav>
	</div>
</div>
<?php if ( ! $pt_imm_p ) : ?>
	<div class="panel corner"><div class="hd"><h3>◇ <?php esc_html_e( 'Figures being compiled', 'publictech-terminal' ); ?></h3></div>
	<div class="bd pt-cty-note"><?php esc_html_e( 'These figures are rebuilt from the published sources whenever they change. Please check back shortly.', 'publictech-terminal' ); ?></div></div>
<?php endif; ?>
