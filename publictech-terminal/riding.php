<?php
/**
 * Vacant seat riding page (/riding/{code}/).
 *
 * Loaded by \PublicTech\Core\Ridings via template_include when a 2023-order
 * federal riding has no sitting Member of Parliament.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

$pt_ridings = class_exists( \PublicTech\Core\Ridings::class ) ? \PublicTech\Core\Ridings::instance() : null;
$pt_code    = $pt_ridings ? $pt_ridings->request_code() : '';
$pt_riding  = ( $pt_ridings && '' !== $pt_code ) ? $pt_ridings->get( $pt_code ) : null;

if ( ! is_array( $pt_riding ) ) {
	if ( '' !== locate_template( '404.php' ) ) {
		get_template_part( '404' );
	} else {
		get_header();
		echo '<main id="pt-main" tabindex="-1" class="pt-shell"><div class="pt-error">' . esc_html__( 'Riding not found.', 'publictech-terminal' ) . '</div></main>';
		get_footer();
	}
	return;
}

get_header(); ?>

<main id="pt-main" tabindex="-1">
	<section class="view active" data-pt-view="riding">

		<div class="hero corner" style="margin-bottom:18px">
			<div style="position:relative;z-index:1">
				<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">
					<?php
					/* translators: %s: 5-digit federal riding code */
					printf( esc_html__( '◇ Federal riding · %s', 'publictech-terminal' ), esc_html( $pt_code ) );
					?>
				</div>
				<h1 style="margin:0 0 8px;font-size:26px;font-weight:700;letter-spacing:0.02em">
					<?php echo esc_html( (string) $pt_riding['name_en'] ); ?>
				</h1>
				<p style="color:var(--ink-1);font-size:13px;line-height:1.6;max-width:640px;margin:0">
					<?php esc_html_e( 'This seat is currently vacant. It stays vacant until a by-election or a general election. Until then, this page shows the riding\'s information.', 'publictech-terminal' ); ?>
				</p>
			</div>
		</div>

		<?php
		$pt_riding_holder  = 0;
		$pt_riding_context = 'vacant';
		require PUBLICTECH_TERMINAL_DIR . 'parts/riding-section.php';

		$pt_terms            = $pt_ridings->terms_for_riding( $pt_code );
		$pt_history_mode     = 'riding';
		$pt_history_title    = '';
		$pt_history_fallback = '';
		require PUBLICTECH_TERMINAL_DIR . 'parts/riding-history.php';

		if ( class_exists( \PublicTech\Core\Access_Tiers::class ) ) {
			echo \PublicTech\Core\Access_Tiers::nc_notice( 'riding', 'pt-nc-mp' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
		}
		?>

	</section>
</main>

<?php get_footer();
