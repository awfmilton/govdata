<?php
/**
 * The two kinds of flag, side by side: human-filed data-quality flags (/flags/) and computer-generated
 * statistical anomalies (/anomalies/). Shared by both listings. Set $pt_split_current to 'flags' or 'anomalies'.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

$pt_split_current = $pt_split_current ?? '';
$pt_split_flags   = \PublicTech\Core\CPT::open_flag_count();
$pt_split_anoms   = \PublicTech\Core\Anomalies::open_counts();
?>
<nav class="pt-flags-split" aria-label="<?php esc_attr_e( 'Kinds of flag', 'publictech-terminal' ); ?>">
	<a href="<?php echo esc_url( (string) get_post_type_archive_link( 'audit-flag' ) ); ?>"<?php echo 'flags' === $pt_split_current ? ' aria-current="page"' : ''; ?>>
		<div class="lab"><span class="pt-flag-badge human"><?php esc_html_e( 'Filed by people', 'publictech-terminal' ); ?></span></div>
		<div class="val"><?php echo esc_html( number_format_i18n( $pt_split_flags ) ); ?></div>
		<div class="sub"><?php esc_html_e( 'Open data-quality flags: problems found in published government files, with the source cited.', 'publictech-terminal' ); ?></div>
	</a>
	<a href="<?php echo esc_url( home_url( '/anomalies/' ) ); ?>"<?php echo 'anomalies' === $pt_split_current ? ' aria-current="page"' : ''; ?>>
		<div class="lab"><span class="pt-flag-badge machine"><?php esc_html_e( 'Computer-generated', 'publictech-terminal' ); ?></span></div>
		<div class="val"><?php echo esc_html( number_format_i18n( (int) $pt_split_anoms['total'] ) ); ?></div>
		<div class="sub"><?php esc_html_e( 'Statistical anomalies in the grants data: patterns worth a look, not evidence of wrongdoing.', 'publictech-terminal' ); ?></div>
	</a>
</nav>
