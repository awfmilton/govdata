<?php
/**
 * Template Name: PT — Advertiser Registration
 *
 * Self-serve advertiser registration. Creates an unverified account via
 * /govads/v1/register and sends an email confirmation link. Already-logged-in
 * users are redirected to the advertiser portal.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

// Logged-in users do not need to register.
if ( is_user_logged_in() ) {
	wp_safe_redirect( home_url( '/ad-services/' ) );
	exit;
}

$pt_policy_url = class_exists( 'GovAds\\Policy' )
	? GovAds\Policy::policy_url()
	: home_url( '/docs/advertising-policy/' );
$pt_terms_url  = home_url( '/docs/terms-of-use/' );

$pt_captcha_key = ( class_exists( '\\PublicTech\\Core\\Captcha' ) && method_exists( '\\PublicTech\\Core\\Captcha', 'site_key' ) )
	? (string) \PublicTech\Core\Captcha::site_key()
	: '';

$pt_ads_css_path = get_stylesheet_directory() . '/assets/css/ad-services.css';
$pt_ads_css_ver  = PUBLICTECH_TERMINAL_VERSION . ( file_exists( $pt_ads_css_path ) ? '.' . filemtime( $pt_ads_css_path ) : '' );
$pt_reg_js_path  = get_stylesheet_directory() . '/assets/js/ad-register.js';
$pt_reg_js_ver   = PUBLICTECH_TERMINAL_VERSION . ( file_exists( $pt_reg_js_path ) ? '.' . filemtime( $pt_reg_js_path ) : '' );

wp_enqueue_style(
	'govads-ad-services',
	get_stylesheet_directory_uri() . '/assets/css/ad-services.css',
	[],
	$pt_ads_css_ver
);

if ( '' !== $pt_captcha_key ) {
	wp_enqueue_script(
		'google-recaptcha',
		'https://www.google.com/recaptcha/api.js?render=' . rawurlencode( $pt_captcha_key ),
		[],
		null,
		[ 'strategy' => 'defer', 'in_footer' => true ]
	);
}

wp_enqueue_script(
	'govads-register',
	get_stylesheet_directory_uri() . '/assets/js/ad-register.js',
	[],
	$pt_reg_js_ver,
	[ 'strategy' => 'defer', 'in_footer' => true ]
);

wp_localize_script( 'govads-register', 'GOVADS_REG', [
	'rest'       => esc_url_raw( rest_url( 'govads/v1' ) ),
	'nonce'      => wp_create_nonce( 'wp_rest' ),
	'loginUrl'   => wp_login_url( home_url( '/ad-services/' ) ),
	'portalUrl'  => esc_url( home_url( '/ad-services/' ) ),
	'captchaKey' => $pt_captcha_key,
] );

// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$pt_verify_failed = isset( $_GET['verify'] ) && 'failed' === sanitize_key( (string) wp_unslash( $_GET['verify'] ) );

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active" data-pt-view="ad-register">
	<div class="ads-gate">
		<div class="panel corner ads-gate-panel">
			<div class="hd">
				<h3>◇ <?php esc_html_e( 'Create Advertiser Account', 'publictech-terminal' ); ?></h3>
				<span class="meta">GOVDATA AD SERVICES</span>
			</div>
			<div class="bd">
				<?php if ( $pt_verify_failed ) : ?>
					<div class="ads-notice error" style="margin-bottom:16px">
						<?php esc_html_e( 'That confirmation link is not valid or has expired. Please register again or contact us.', 'publictech-terminal' ); ?>
					</div>
				<?php endif; ?>

				<p style="margin:0 0 20px;color:var(--ink-1);font-size:13px;line-height:1.6">
					<?php esc_html_e( 'Reach engaged Canadians researching federal spending and public data. Create an account and confirm your email to get started.', 'publictech-terminal' ); ?>
				</p>

				<form id="adsRegForm" class="ads-form" novalidate>
					<div class="ads-hp" aria-hidden="true">
						<label for="regWebsite"><?php esc_html_e( 'Leave this empty', 'publictech-terminal' ); ?></label>
						<input type="text" id="regWebsite" name="website" tabindex="-1" autocomplete="off" value="">
					</div>

					<div class="ads-form-row">
						<label class="full">
							<?php esc_html_e( 'Full Name', 'publictech-terminal' ); ?> *
							<input type="text" id="regName" autocomplete="name" required>
						</label>
					</div>
					<div class="ads-form-row">
						<label class="full">
							<?php esc_html_e( 'Company or Organization', 'publictech-terminal' ); ?>
							<input type="text" id="regCompany" autocomplete="organization">
						</label>
					</div>
					<div class="ads-form-row">
						<label class="full">
							<?php esc_html_e( 'Email', 'publictech-terminal' ); ?> *
							<input type="email" id="regEmail" autocomplete="email" required>
						</label>
					</div>
					<div class="ads-form-row">
						<label class="full">
							<?php esc_html_e( 'Password', 'publictech-terminal' ); ?> *
							<input type="password" id="regPassword" autocomplete="new-password" minlength="10" required>
							<span class="ads-help">
								<?php esc_html_e( 'At least 10 characters.', 'publictech-terminal' ); ?>
							</span>
						</label>
					</div>

					<div class="ads-form-row">
						<label class="ads-check full">
							<input type="checkbox" id="regTerms" required>
							<span>
								<?php
								printf(
									/* translators: %s: terms of use link */
									esc_html__( 'I agree to the %s.', 'publictech-terminal' ),
									'<a href="' . esc_url( $pt_terms_url ) . '" target="_blank" rel="noopener">'
									. esc_html__( 'terms of use', 'publictech-terminal' ) . '</a>'
								);
								?>
							</span>
						</label>
					</div>

					<div class="ads-form-row">
						<label class="ads-check full">
							<input type="checkbox" id="regPolicy" required>
							<span>
								<?php
								printf(
									/* translators: %s: advertising policy link */
									esc_html__( 'I have read the %s. I will not submit political or issue ads.', 'publictech-terminal' ),
									'<a href="' . esc_url( $pt_policy_url ) . '" target="_blank" rel="noopener">'
									. esc_html__( 'advertising policy', 'publictech-terminal' ) . '</a>'
								);
								?>
							</span>
						</label>
					</div>

					<div class="ads-notice" id="adsRegMsg" style="display:none"></div>

					<div class="ads-form-actions">
						<button type="submit" class="cta" id="adsRegSubmit" style="flex:1">
							<?php esc_html_e( 'Create Account', 'publictech-terminal' ); ?>
						</button>
					</div>
				</form>

				<p style="margin:16px 0 0;font-size:11px;color:var(--ink-2)">
					<?php
					printf(
						/* translators: %s: sign-in link */
						esc_html__( 'Already have an account? %s', 'publictech-terminal' ),
						'<a href="' . esc_url( wp_login_url( home_url( '/ad-services/' ) ) ) . '" style="color:var(--accent)">'
						. esc_html__( 'Sign in', 'publictech-terminal' ) . '</a>'
					);
					?>
				</p>
			</div>
		</div>
	</div>
</section>
</main>

<?php get_footer(); ?>
