<?php
/**
 * @package PublicTech\Terminal
 */
defined( 'ABSPATH' ) || exit;

get_header();
?>
<main id="pt-main" tabindex="-1" class="pt-shell">
	<?php if ( is_search() ) : ?>
		<h1 style="margin:0 0 14px;font-size:22px;font-weight:700"><?php
			/* translators: %s: search query */
			printf( esc_html__( 'Search results for: %s', 'publictech-terminal' ), esc_html( get_search_query() ) );
		?></h1>
		<?php
		do_action( 'publictech_search_results_before', (string) get_search_query() );
		if ( have_posts() ) :
			while ( have_posts() ) :
				the_post();
				$pt_post_id   = get_the_ID();
				$pt_post_type = (string) get_post_type( $pt_post_id );

				if ( 'member-parliament' === $pt_post_type ) {
					$pt_riding_name = ( class_exists( \PublicTech\Core\Ridings::class ) && method_exists( \PublicTech\Core\Ridings::class, 'display_riding_name' ) )
						? \PublicTech\Core\Ridings::display_riding_name( $pt_post_id )
						: (string) ( get_post_meta( $pt_post_id, 'pt_mp_district', true ) ?: get_post_meta( $pt_post_id, 'riding', true ) );
					$pt_is_former   = class_exists( \PublicTech\Core\Ridings::class ) ? \PublicTech\Core\Ridings::is_former( $pt_post_id ) : false;
					if ( '' !== $pt_riding_name ) {
						$pt_type_label = $pt_is_former
							/* translators: %s: riding name */
							? sprintf( __( 'Former Member of Parliament for %s', 'publictech-terminal' ), $pt_riding_name )
							/* translators: %s: riding name */
							: sprintf( __( 'Member of Parliament for %s', 'publictech-terminal' ), $pt_riding_name );
					} else {
						$pt_type_label = $pt_is_former
							? __( 'Former Member of Parliament', 'publictech-terminal' )
							: __( 'Member of Parliament', 'publictech-terminal' );
					}
				} else {
					$pt_type_obj   = get_post_type_object( $pt_post_type );
					$pt_type_label = ( $pt_type_obj && isset( $pt_type_obj->labels->singular_name ) )
						? (string) $pt_type_obj->labels->singular_name
						: $pt_post_type;
				}

				$pt_excerpt = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_excerpt() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				?>
				<article <?php post_class( 'panel corner' ); ?> style="margin-bottom:12px">
					<div class="hd"><h3>◇ <a style="color:var(--accent)" href="<?php echo esc_url( get_permalink() ); ?>"><?php the_title(); ?></a></h3></div>
					<div class="bd">
						<div class="dim" style="font-size:12px;margin-bottom:<?php echo '' !== $pt_excerpt ? '6px' : '0'; ?>"><?php echo esc_html( $pt_type_label ); ?></div>
						<?php if ( '' !== $pt_excerpt ) : ?>
							<p style="margin:0;font-size:13px;line-height:1.6"><?php echo esc_html( $pt_excerpt ); ?></p>
						<?php endif; ?>
					</div>
				</article>
				<?php
			endwhile;
			the_posts_pagination();
		else :
			?>
			<div class="pt-error"><?php esc_html_e( 'No results for that search.', 'publictech-terminal' ); ?></div>
			<?php
		endif;
	elseif ( have_posts() ) :
		while ( have_posts() ) :
			the_post();
			?>
			<article <?php post_class( 'panel corner' ); ?>>
				<div class="hd"><h3>◇ <?php the_title(); ?></h3></div>
				<div class="bd"><?php the_content(); ?></div>
			</article>
			<?php
		endwhile;
		the_posts_pagination();
	else :
		?>
		<div class="pt-error"><?php esc_html_e( 'Nothing here yet.', 'publictech-terminal' ); ?></div>
		<?php
	endif;
	?>
</main>
<?php
get_footer();
