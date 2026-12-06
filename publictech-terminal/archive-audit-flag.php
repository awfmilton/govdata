<?php
/**
 * /flags/ lists every published audit flag: data-quality problems people found in published government data, each
 * citing its source. Computer-generated statistical anomalies are listed separately at /anomalies/.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', static function () {
	wp_enqueue_style( 'publictech-flags', PUBLICTECH_TERMINAL_URL . 'assets/css/flags.css', [], PUBLICTECH_TERMINAL_VERSION );
} );
add_filter( 'document_title_parts', static function ( array $t ): array {
	$t['title'] = __( 'Audit flags', 'publictech-terminal' );
	return $t;
} );
add_action( 'wp_head', static function () {
	printf( '<meta name="description" content="%s">' . "\n", esc_attr__( 'Data-quality problems found in published Government of Canada data, each with its source.', 'publictech-terminal' ) );
} );

get_header();
?>
<main id="pt-main" tabindex="-1">
<section class="view active pt-flags" data-pt-view="flags">
	<h1><?php esc_html_e( 'Audit flags', 'publictech-terminal' ); ?></h1>
	<p class="pt-flags-lede"><?php esc_html_e( 'Problems found in the government files this site republishes: duplicated files, missing headings, totals that do not add up, invalid values. Each flag names the dataset and links to the source, so anyone can check it. A flag is about the data as published. It is not a finding about any person or organisation named in the data.', 'publictech-terminal' ); ?></p>

	<?php $pt_split_current = 'flags'; require PUBLICTECH_TERMINAL_DIR . 'parts/flags-split.php'; ?>

	<div class="panel corner">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Flags filed by people', 'publictech-terminal' ); ?></h3><span class="meta"><?php echo esc_html( number_format_i18n( (int) $GLOBALS['wp_query']->found_posts ) ); ?></span></div>
		<div class="bd">
			<?php if ( have_posts() ) : ?>
				<ul class="pt-flag-list">
				<?php while ( have_posts() ) : the_post();
					$pt_id        = get_the_ID();
					$pt_dataset   = (string) get_post_meta( $pt_id, 'dataset', true );
					$pt_publisher = (string) get_post_meta( $pt_id, 'publisher', true );
					$pt_resolved  = 'resolved' === get_post_meta( $pt_id, 'flag_state', true );
					?>
					<li class="pt-flag-item">
						<h2><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
						<div class="pt-flag-meta">
							<span class="pt-flag-badge <?php echo $pt_resolved ? 'resolved' : 'human'; ?>"><?php echo $pt_resolved ? esc_html__( 'Resolved', 'publictech-terminal' ) : esc_html__( 'Open', 'publictech-terminal' ); ?></span>
							<?php echo esc_html( implode( ' · ', array_filter( [ $pt_publisher, $pt_dataset, get_the_date() ] ) ) ); ?>
						</div>
						<?php if ( has_excerpt() ) : ?><p class="pt-flag-excerpt"><?php echo esc_html( get_the_excerpt() ); ?></p><?php endif; ?>
					</li>
				<?php endwhile; ?>
				</ul>
			<?php else : ?>
				<p class="pt-flags-note"><?php esc_html_e( 'No flags have been filed yet.', 'publictech-terminal' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<div class="panel corner">
		<div class="hd"><h3>◇ <?php esc_html_e( 'About flags', 'publictech-terminal' ); ?></h3></div>
		<div class="bd pt-flags-note">
			<p><?php esc_html_e( 'Flags are filed by govdata.ca while loading the data, and by readers. Where a problem affects our own figures, we work around it and say so on the page that uses the data. We also report each problem to the publisher; when the publisher fixes it, the flag is marked resolved and stays listed.', 'publictech-terminal' ); ?></p>
			<p><?php
				printf(
					/* translators: %s: link to the anomalies page */
					esc_html__( 'Statistical anomalies are different: the computer finds them by testing patterns in the grants data, and they are listed on their own page, %s.', 'publictech-terminal' ),
					'<a href="' . esc_url( home_url( '/anomalies/' ) ) . '">' . esc_html__( 'Statistical anomalies', 'publictech-terminal' ) . '</a>'
				);
			?></p>
		</div>
	</div>
</section>
</main>
<?php
get_footer();
