<?php
/**
 * @package PublicTech\Terminal
 */
defined( 'ABSPATH' ) || exit;
?>
<footer class="pt-footer">
	<?php do_action( 'govads_zone', 'global_footer' ); ?>
	<div class="rail">
		<div class="l">
			<span>© <?php echo esc_html( gmdate( 'Y' ) ); ?> <?php echo esc_html( \PublicTech\Core\Company::NAME ); ?> · <?php echo esc_html( \PublicTech\Core\Company::sentence() ); ?></span>
			<?php wp_nav_menu( [ 'theme_location' => 'utility', 'container' => false, 'fallback_cb' => '__return_empty_string' ] ); ?>
		</div>
		<div class="r">
			<span><?php esc_html_e( 'PublicTech Terminal · v', 'publictech-terminal' ); echo esc_html( PUBLICTECH_TERMINAL_VERSION ); ?></span>
		</div>
	</div>
	<?php
	// Documentation and policies: always linked, whatever the utility menu holds.
	$pt_legal = [
		'/docs/'           => __( 'Docs', 'publictech-terminal' ),
		'/terms/'          => __( 'Terms', 'publictech-terminal' ),
		'/docs/privacy-policy/' => __( 'Privacy', 'publictech-terminal' ),
		'/acceptable-use/' => __( 'Acceptable use', 'publictech-terminal' ),
		'/attribution/'    => __( 'Attribution', 'publictech-terminal' ),
	];
	?>
	<style>.pt-footer-legal{display:flex;flex-wrap:wrap;gap:6px 16px;padding:8px 18px;border-top:1px solid var(--line);background:var(--bg-1);font-family:"JetBrains Mono",monospace;font-size:11px}.pt-footer-legal a{color:var(--ink-2);text-decoration:none}.pt-footer-legal a:hover,.pt-footer-legal a:focus{color:var(--accent);text-decoration:underline}</style>
	<nav class="pt-footer-legal" aria-label="<?php esc_attr_e( 'Documentation and policies', 'publictech-terminal' ); ?>">
		<?php foreach ( $pt_legal as $pt_path => $pt_label ) : ?>
			<a href="<?php echo esc_url( home_url( $pt_path ) ); ?>"><?php echo esc_html( $pt_label ); ?></a>
		<?php endforeach; ?>
		<?php // Analytics opt-out (privacy policy): a cookie the analytics endpoint honours. ?>
		<a href="#" id="pt-track-toggle" data-on="<?php esc_attr_e( 'Stop tracking', 'publictech-terminal' ); ?>" data-off="<?php esc_attr_e( 'Resume tracking', 'publictech-terminal' ); ?>"><?php echo \PublicTech\Core\Analytics::opted_out() ? esc_html__( 'Resume tracking', 'publictech-terminal' ) : esc_html__( 'Stop tracking', 'publictech-terminal' ); ?></a>
	</nav>
	<script>
	(function () {
		var a = document.getElementById('pt-track-toggle');
		if (!a) return;
		var off = function () { return /(?:^|;\s*)pt_no_track=1(?:;|$)/.test(document.cookie); };
		var label = function () { a.textContent = off() ? a.getAttribute('data-off') : a.getAttribute('data-on'); };
		label();
		a.addEventListener('click', function (e) {
			e.preventDefault();
			var secure = location.protocol === 'https:' ? '; Secure' : '';
			document.cookie = off() ? 'pt_no_track=; Max-Age=0; Path=/; SameSite=Lax' + secure
				: 'pt_no_track=1; Max-Age=31536000; Path=/; SameSite=Lax' + secure;
			label();
			a.setAttribute('aria-live', 'polite');
		});
	})();
	</script>
</footer>
<?php wp_footer(); ?>
</body>
</html>
