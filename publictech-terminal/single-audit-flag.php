<?php
/**
 * One audit flag: what was found, in which dataset and file, with a link to the source.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', static function () {
	wp_enqueue_style( 'publictech-flags', PUBLICTECH_TERMINAL_URL . 'assets/css/flags.css', [], PUBLICTECH_TERMINAL_VERSION );
} );
add_action( 'wp_head', static function () {
	if ( has_excerpt() ) {
		printf( '<meta name="description" content="%s">' . "\n", esc_attr( wp_strip_all_tags( get_the_excerpt() ) ) );
	}
} );

get_header();
?>
<main id="pt-main" tabindex="-1">
<section class="view active pt-flags" data-pt-view="flag">
<?php while ( have_posts() ) : the_post();
	$pt_id      = get_the_ID();
	$pt_fields  = [
		'publisher'  => __( 'Publisher', 'publictech-terminal' ),
		'dataset'    => __( 'Dataset', 'publictech-terminal' ),
		'resource'   => __( 'File or resource', 'publictech-terminal' ),
		'txn_id'     => __( 'Record', 'publictech-terminal' ),
	];
	$pt_url      = (string) get_post_meta( $pt_id, 'source_url', true );
	$pt_resolved = 'resolved' === get_post_meta( $pt_id, 'flag_state', true );
	$pt_by_site  = 'site' === get_post_meta( $pt_id, 'filed_by', true );
	?>
	<p class="pt-flag-meta" style="margin:0 0 8px"><a href="<?php echo esc_url( (string) get_post_type_archive_link( 'audit-flag' ) ); ?>" style="color:var(--accent)">← <?php esc_html_e( 'All audit flags', 'publictech-terminal' ); ?></a></p>
	<h1><?php the_title(); ?></h1>
	<p class="pt-flag-meta" style="margin:0 0 14px">
		<span class="pt-flag-badge <?php echo $pt_resolved ? 'resolved' : 'human'; ?>"><?php echo $pt_resolved ? esc_html__( 'Resolved', 'publictech-terminal' ) : esc_html__( 'Open', 'publictech-terminal' ); ?></span>
		<?php
		echo esc_html( sprintf(
			/* translators: 1: who filed it, 2: date */
			__( 'Filed by %1$s on %2$s', 'publictech-terminal' ),
			$pt_by_site ? 'govdata.ca' : get_the_author(),
			get_the_date()
		) );
		?>
	</p>

	<div class="panel corner">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Source', 'publictech-terminal' ); ?></h3></div>
		<div class="bd">
			<dl class="pt-flag-facts">
				<?php foreach ( $pt_fields as $pt_k => $pt_label ) :
					$pt_v = (string) get_post_meta( $pt_id, $pt_k, true );
					if ( '' === $pt_v ) { continue; } ?>
					<dt><?php echo esc_html( $pt_label ); ?></dt><dd><?php echo esc_html( $pt_v ); ?></dd>
				<?php endforeach; ?>
				<?php if ( $pt_url ) : ?>
					<dt><?php esc_html_e( 'Link', 'publictech-terminal' ); ?></dt><dd><a href="<?php echo esc_url( $pt_url ); ?>" rel="noopener"><?php echo esc_html( preg_replace( '#^https?://#', '', $pt_url ) ); ?></a></dd>
				<?php endif; ?>
			</dl>
		</div>
	</div>

	<div class="panel corner">
		<div class="hd"><h3>◇ <?php esc_html_e( 'What we found', 'publictech-terminal' ); ?></h3></div>
		<div class="bd pt-flag-body"><?php the_content(); ?></div>
	</div>

	<p class="pt-flags-note"><?php esc_html_e( 'This flag is about the data as published. It is not a finding about any person or organisation named in the data.', 'publictech-terminal' ); ?></p>
<?php endwhile; ?>
</section>
</main>
<?php
get_footer();
