<?php
/**
 * Shell for WooCommerce views that are not pages (shop, product, product category).
 * Cart, checkout and account are normal pages and use index.php.
 *
 * @package PublicTech\Terminal
 */
defined( 'ABSPATH' ) || exit;

get_header();
?>
<main id="pt-main" tabindex="-1" class="pt-shell pt-store">
	<?php woocommerce_content(); ?>
	<aside class="panel corner pt-store-foot">
		<div class="bd">
			<p><?php echo pt_store_policy_line(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the helper. ?></p>
			<p class="pt-store-licence"><?php esc_html_e( 'Contains information licensed under the Open Government Licence – Canada.', 'publictech-terminal' ); ?></p>
		</div>
	</aside>
</main>
<?php
get_footer();
