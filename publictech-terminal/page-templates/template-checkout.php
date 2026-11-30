<?php
/**
 * Template Name: PT — Checkout
 *
 * /checkout/?tier=analyst|newsroom|institutional. Signed-in only. Shows the plan, the seller (tbay.tk LLC, Helena,
 * Montana), the price in USD, asks for agreement to the terms, then sends the buyer to the Bolt-hosted checkout for
 * that plan. Bolt's webhook (Billing::webhook) sets the account's tier, matching on the account's email.
 * ?status=thanks is the page Bolt returns to after payment.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Access_Tiers;
use PublicTech\Core\Billing;
use PublicTech\Core\Company;

$pt_tier  = isset( $_GET['tier'] ) ? sanitize_key( wp_unslash( (string) $_GET['tier'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
$pt_tier  = in_array( $pt_tier, Billing::PAID_TIERS, true ) ? $pt_tier : '';
$pt_thank = 'thanks' === ( $_GET['status'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
$pt_user  = wp_get_current_user();
$pt_def   = $pt_tier ? (array) ( Access_Tiers::instance()->tiers()[ $pt_tier ] ?? [] ) : [];
$pt_link  = $pt_tier ? Billing::checkout_url( $pt_tier ) : '';
$pt_here  = add_query_arg( 'tier', $pt_tier, home_url( '/checkout/' ) );

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active" data-pt-view="checkout" style="max-width:720px;margin:0 auto">
	<div class="hero corner" style="margin-bottom:18px">
		<div style="position:relative;z-index:1">
			<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">◇ <?php esc_html_e( 'Checkout', 'publictech-terminal' ); ?></div>
			<h2 style="margin:0;font-size:24px;font-weight:700"><?php echo $pt_thank ? esc_html__( 'Thank you', 'publictech-terminal' ) : esc_html__( 'Subscribe to a plan', 'publictech-terminal' ); ?></h2>
		</div>
	</div>

	<?php if ( $pt_thank ) : ?>
		<div class="panel corner"><div class="bd" style="font-size:13px;line-height:1.7">
			<p style="margin:0 0 8px"><?php
				/* translators: %s: company */
				printf( esc_html__( 'Your payment to %s was received by Bolt. Your plan is applied to your govdata account within a minute or two, as soon as Bolt confirms it to us.', 'publictech-terminal' ), esc_html( Company::NAME ) );
			?></p>
			<p style="margin:0"><?php esc_html_e( 'Your receipt comes from Bolt by email. You can update your card or cancel at any time from your Bolt account.', 'publictech-terminal' ); ?>
				<a href="<?php echo esc_url( home_url( '/profile/' ) ); ?>"><?php esc_html_e( 'Go to your profile →', 'publictech-terminal' ); ?></a></p>
		</div></div>

	<?php elseif ( ! $pt_tier ) : ?>
		<div class="panel corner"><div class="bd"><p style="margin:0"><?php esc_html_e( 'Choose a plan first.', 'publictech-terminal' ); ?> <a href="<?php echo esc_url( home_url( '/pricing/' ) ); ?>"><?php esc_html_e( 'See plans →', 'publictech-terminal' ); ?></a></p></div></div>

	<?php elseif ( ! is_user_logged_in() ) : ?>
		<div class="panel corner"><div class="bd" style="font-size:13px;line-height:1.7">
			<p style="margin:0 0 10px"><?php esc_html_e( 'Sign in or create a free account first, so the plan is applied to your account.', 'publictech-terminal' ); ?></p>
			<a class="btn btn-primary" href="<?php echo esc_url( wp_login_url( $pt_here ) ); ?>"><?php esc_html_e( 'Sign in', 'publictech-terminal' ); ?></a>
			<a class="btn" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create a free account', 'publictech-terminal' ); ?></a>
		</div></div>

	<?php else : ?>
		<div class="panel corner">
			<div class="hd"><h3>◇ <?php echo esc_html( (string) ( $pt_def['label'] ?? '' ) ); ?></h3><span class="meta"><?php echo esc_html( '$' . number_format_i18n( (int) ( $pt_def['price_monthly'] ?? 0 ) ) ); ?> USD / <?php esc_html_e( 'month', 'publictech-terminal' ); ?></span></div>
			<div class="bd" style="font-size:13px;line-height:1.7">
				<ul style="list-style:none;padding:0;margin:0 0 12px">
					<?php foreach ( Billing::tier_features( $pt_tier, $pt_def ) as $pt_f ) : ?>
						<li><span aria-hidden="true" style="color:var(--accent)">▸</span> <?php echo esc_html( $pt_f ); ?></li>
					<?php endforeach; ?>
				</ul>
				<div style="border:1px solid var(--line);padding:10px 12px;margin:0 0 12px">
					<div><strong><?php esc_html_e( 'Seller', 'publictech-terminal' ); ?>:</strong> <?php echo esc_html( Company::NAME ); ?>, <?php echo esc_html( Company::ADDRESS ); ?></div>
					<div><strong><?php esc_html_e( 'Price', 'publictech-terminal' ); ?>:</strong> <?php echo esc_html( '$' . number_format_i18n( (int) ( $pt_def['price_monthly'] ?? 0 ) ) ); ?> <?php esc_html_e( 'US dollars a month, renewing monthly until you cancel', 'publictech-terminal' ); ?></div>
					<div><strong><?php esc_html_e( 'Refunds', 'publictech-terminal' ); ?>:</strong> <?php esc_html_e( 'none. All payments are final; cancelling stops the next renewal.', 'publictech-terminal' ); ?></div>
					<div><strong><?php esc_html_e( 'Payment', 'publictech-terminal' ); ?>:</strong> <?php
						/* translators: %s: company */
						printf( esc_html__( 'processed securely by Bolt on behalf of %s; govdata never sees your card number', 'publictech-terminal' ), esc_html( Company::NAME ) );
					?></div>
					<div><strong><?php esc_html_e( 'Account', 'publictech-terminal' ); ?>:</strong> <?php
						/* translators: %s: email */
						printf( esc_html__( 'use %s at checkout, so the plan is applied to this account', 'publictech-terminal' ), '<code>' . esc_html( $pt_user->user_email ) . '</code>' );
					?></div>
				</div>
				<?php if ( $pt_link ) : ?>
					<label style="display:flex;gap:8px;align-items:flex-start;margin:0 0 12px;font-size:12px">
						<input type="checkbox" id="pt-agree" style="margin-top:3px">
						<span><?php
							printf(
								/* translators: 1: terms link, 2: acceptable use link, 3: privacy link, 4: company */
								esc_html__( 'I agree to the %1$s, the %2$s and the %3$s of %4$s, and to a monthly charge until I cancel, with no refunds.', 'publictech-terminal' ),
								'<a href="' . esc_url( home_url( '/terms/' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Terms of use', 'publictech-terminal' ) . '</a>',
								'<a href="' . esc_url( home_url( '/acceptable-use/' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Acceptable use policy', 'publictech-terminal' ) . '</a>',
								'<a href="' . esc_url( home_url( '/privacy-policy/' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy policy', 'publictech-terminal' ) . '</a>',
								esc_html( Company::NAME )
							);
						?></span>
					</label>
					<a class="btn btn-primary" id="pt-pay" href="<?php echo esc_url( $pt_link ); ?>" aria-disabled="true" style="opacity:.5;pointer-events:none"><?php
						/* translators: %s: company */
						printf( esc_html__( 'Continue to secure payment (Bolt) — pay %s', 'publictech-terminal' ), esc_html( Company::NAME ) );
					?></a>
					<script>
					(function () {
						var c = document.getElementById('pt-agree'), b = document.getElementById('pt-pay');
						if (!c || !b) return;
						c.addEventListener('change', function () {
							b.style.opacity = c.checked ? '1' : '.5';
							b.style.pointerEvents = c.checked ? 'auto' : 'none';
							b.setAttribute('aria-disabled', c.checked ? 'false' : 'true');
						});
					})();
					</script>
				<?php else : ?>
					<p style="margin:0;padding:10px 12px;border:1px solid var(--warn)"><?php esc_html_e( 'Online payment is being set up and opens soon. In the meantime you can try Analyst or Newsroom free for 14 days from your Profile.', 'publictech-terminal' ); ?>
						<a href="<?php echo esc_url( home_url( '/profile/' ) ); ?>"><?php esc_html_e( 'Profile →', 'publictech-terminal' ); ?></a></p>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>
</section>
</main>
<style>section[data-pt-view="checkout"] a:not(.btn){color:var(--accent)}</style>

<?php get_footer();
