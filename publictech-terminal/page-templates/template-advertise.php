<?php
/**
 * Template Name: PT — Advertise (Pricing)
 *
 * Public marketing and pricing landing page for GovData Ad Services.
 * CTAs route to /advertiser-register (or /ad-services if already logged in).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

$pt_ads_css_path = get_stylesheet_directory() . '/assets/css/ad-services.css';
$pt_ads_css_ver  = PUBLICTECH_TERMINAL_VERSION . ( file_exists( $pt_ads_css_path ) ? '.' . filemtime( $pt_ads_css_path ) : '' );

wp_enqueue_style(
	'govads-ad-services',
	get_stylesheet_directory_uri() . '/assets/css/ad-services.css',
	[],
	$pt_ads_css_ver
);

$pt_cta_url   = is_user_logged_in() ? home_url( '/ad-services/' ) : home_url( '/advertiser-register/' );
$pt_cta_label = is_user_logged_in()
	? __( 'Go to Your Dashboard', 'publictech-terminal' )
	: __( 'Start Advertising', 'publictech-terminal' );

$pt_policy_url = class_exists( 'GovAds\\Policy' )
	? GovAds\Policy::policy_url()
	: home_url( '/docs/advertising-policy/' );

/*
 * Rate card. Filterable so pricing can be tuned without a code edit:
 *   add_filter( 'govads_rate_card', fn() => [ ... ] );
 */
$pt_plans = (array) apply_filters( 'govads_rate_card', [
	[
		'name'     => __( 'Starter', 'publictech-terminal' ),
		'price'    => '$199',
		'period'   => __( '/ month', 'publictech-terminal' ),
		'tagline'  => __( 'For small businesses testing the waters.', 'publictech-terminal' ),
		'featured' => false,
		'features' => [
			__( 'Up to 25,000 impressions / mo', 'publictech-terminal' ),
			__( '1 active ad', 'publictech-terminal' ),
			__( 'Footer zone', 'publictech-terminal' ),
			__( 'Self-serve dashboard', 'publictech-terminal' ),
			__( 'Impression and click tracking', 'publictech-terminal' ),
		],
	],
	[
		'name'     => __( 'Growth', 'publictech-terminal' ),
		'price'    => '$549',
		'period'   => __( '/ month', 'publictech-terminal' ),
		'tagline'  => __( 'For brands that want premium placement.', 'publictech-terminal' ),
		'featured' => true,
		'features' => [
			__( 'Up to 100,000 impressions / mo', 'publictech-terminal' ),
			__( '5 active ads', 'publictech-terminal' ),
			__( 'All zones', 'publictech-terminal' ),
			__( 'Campaign scheduling', 'publictech-terminal' ),
			__( 'Priority approval', 'publictech-terminal' ),
			__( 'Full performance analytics', 'publictech-terminal' ),
		],
	],
	[
		'name'     => __( 'Enterprise', 'publictech-terminal' ),
		'price'    => __( 'Custom', 'publictech-terminal' ),
		'period'   => '',
		'tagline'  => __( 'For agencies and high-volume campaigns.', 'publictech-terminal' ),
		'featured' => false,
		'features' => [
			__( 'Unlimited impressions', 'publictech-terminal' ),
			__( 'Unlimited ads and campaigns', 'publictech-terminal' ),
			__( 'Network-wide placement', 'publictech-terminal' ),
			__( 'Dedicated account manager', 'publictech-terminal' ),
			__( 'Custom reporting and API access', 'publictech-terminal' ),
		],
	],
] );

$pt_zones = [
	[ 'Dashboard Leaderboard', '970×90',  __( 'Top of the home page, below the hero.', 'publictech-terminal' ) ],
	[ 'Riding Report Sidebar', '300×250', __( 'On every federal riding spending report.', 'publictech-terminal' ) ],
	[ 'Entity Report Sidebar', '300×250', __( 'On every organisation funding page.', 'publictech-terminal' ) ],
	[ 'Global Footer',         '728×90',  __( 'At the bottom of most pages. Never on pages that show House of Commons, IRB or CBSA data.', 'publictech-terminal' ) ],
];
$pt_zone_count = count( $pt_zones );

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active" data-pt-view="advertise">

	<!-- ── HERO ──────────────────────────────────────────── -->
	<div class="hero corner" style="margin-bottom:18px">
		<div class="hero-grid">
			<div>
				<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.2em;margin-bottom:10px">◇ <?php esc_html_e( 'GovData Ad Services', 'publictech-terminal' ); ?></div>
				<h2><?php esc_html_e( 'Advertise where Canada watches its government.', 'publictech-terminal' ); ?></h2>
				<p class="lede"><?php esc_html_e( 'Reach journalists, researchers, policy professionals, and engaged citizens exploring federal spending, grants, and riding reports. Self-serve, transparent, and measurable.', 'publictech-terminal' ); ?></p>
				<div class="ctas">
					<a class="cta" href="<?php echo esc_url( $pt_cta_url ); ?>">▶ <?php echo esc_html( $pt_cta_label ); ?></a>
					<a class="cta ghost" href="#ads-pricing">◈ <?php esc_html_e( 'View Pricing', 'publictech-terminal' ); ?></a>
				</div>
			</div>
			<div class="hero-stats">
				<div class="hero-stat"><div class="lab"><?php esc_html_e( 'Ad zones', 'publictech-terminal' ); ?></div><div class="val"><?php echo esc_html( (string) $pt_zone_count ); ?></div></div>
				<div class="hero-stat"><div class="lab"><?php esc_html_e( 'Review', 'publictech-terminal' ); ?></div><div class="val"><?php esc_html_e( 'Human', 'publictech-terminal' ); ?></div></div>
				<div class="hero-stat"><div class="lab"><?php esc_html_e( 'Audience', 'publictech-terminal' ); ?></div><div class="val"><?php esc_html_e( 'Contextual', 'publictech-terminal' ); ?></div></div>
				<div class="hero-stat"><div class="lab"><?php esc_html_e( 'Privacy', 'publictech-terminal' ); ?></div><div class="val"><?php esc_html_e( 'No ad cookies', 'publictech-terminal' ); ?></div></div>
			</div>
		</div>
	</div>

	<!-- ── WHY ───────────────────────────────────────────── -->
	<div class="kpis" style="margin-bottom:18px">
		<div class="panel corner"><div class="bd">
			<div class="mono" style="color:var(--accent);font-size:18px;margin-bottom:6px">◎</div>
			<div style="font-weight:600;color:var(--ink-0);margin-bottom:4px"><?php esc_html_e( 'Engaged Audience', 'publictech-terminal' ); ?></div>
			<div style="font-size:12px;color:var(--ink-2);line-height:1.5"><?php esc_html_e( 'Visitors come to research real government data, not to scroll. Your message lands with people who are paying attention.', 'publictech-terminal' ); ?></div>
		</div></div>
		<div class="panel corner"><div class="bd">
			<div class="mono" style="color:var(--accent);font-size:18px;margin-bottom:6px">⚡</div>
			<div style="font-weight:600;color:var(--ink-0);margin-bottom:4px"><?php esc_html_e( 'Fast and Clear', 'publictech-terminal' ); ?></div>
			<div style="font-size:12px;color:var(--ink-2);line-height:1.5"><?php esc_html_e( 'Ads load lazily and never slow the page. Every slot is clearly labelled Sponsored so readers always know what is an ad.', 'publictech-terminal' ); ?></div>
		</div></div>
		<div class="panel corner"><div class="bd">
			<div class="mono" style="color:var(--accent);font-size:18px;margin-bottom:6px">◈</div>
			<div style="font-weight:600;color:var(--ink-0);margin-bottom:4px"><?php esc_html_e( 'Full Transparency', 'publictech-terminal' ); ?></div>
			<div style="font-size:12px;color:var(--ink-2);line-height:1.5"><?php esc_html_e( 'Track impressions and clicks from your own dashboard without ad cookies or third-party trackers.', 'publictech-terminal' ); ?></div>
		</div></div>
		<div class="panel corner"><div class="bd">
			<div class="mono" style="color:var(--accent);font-size:18px;margin-bottom:6px">◐</div>
			<div style="font-weight:600;color:var(--ink-0);margin-bottom:4px"><?php esc_html_e( 'Self-Serve', 'publictech-terminal' ); ?></div>
			<div style="font-size:12px;color:var(--ink-2);line-height:1.5"><?php esc_html_e( 'Create, schedule, pause, and measure your own ads. No sales calls and no waiting: you are in control.', 'publictech-terminal' ); ?></div>
		</div></div>
	</div>

	<!-- ── PRICING ───────────────────────────────────────── -->
	<div id="ads-pricing" style="margin-bottom:8px">
		<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.2em;margin-bottom:6px;text-align:center">◇ <?php esc_html_e( 'Pricing', 'publictech-terminal' ); ?></div>
		<h2 style="text-align:center;font-size:22px;margin:0 0 4px;color:var(--ink-0)"><?php esc_html_e( 'Simple, transparent plans', 'publictech-terminal' ); ?></h2>
		<p style="text-align:center;color:var(--ink-2);font-size:13px;margin:0 0 20px"><?php esc_html_e( 'Cancel anytime. All plans include the self-serve dashboard and full tracking.', 'publictech-terminal' ); ?></p>
	</div>

	<div class="ads-pricing-grid">
		<?php foreach ( $pt_plans as $plan ) : ?>
			<div class="ads-plan panel corner<?php echo $plan['featured'] ? ' featured' : ''; ?>">
				<?php if ( $plan['featured'] ) : ?>
					<div class="ads-plan-badge"><?php esc_html_e( 'Most Popular', 'publictech-terminal' ); ?></div>
				<?php endif; ?>
				<div class="bd">
					<div class="ads-plan-name"><?php echo esc_html( $plan['name'] ); ?></div>
					<div class="ads-plan-price"><?php echo esc_html( $plan['price'] ); ?><span><?php echo esc_html( $plan['period'] ); ?></span></div>
					<div class="ads-plan-tagline"><?php echo esc_html( $plan['tagline'] ); ?></div>
					<ul class="ads-plan-features">
						<?php foreach ( $plan['features'] as $feat ) : ?>
							<li><?php echo esc_html( $feat ); ?></li>
						<?php endforeach; ?>
					</ul>
					<a class="cta<?php echo $plan['featured'] ? '' : ' ghost'; ?>" style="width:100%;justify-content:center" href="<?php echo esc_url( $pt_cta_url ); ?>">
						<?php echo esc_html( $pt_cta_label ); ?>
					</a>
				</div>
			</div>
		<?php endforeach; ?>
	</div>

	<!-- ── ZONES ─────────────────────────────────────────── -->
	<div class="panel corner" style="margin:18px 0">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Available Ad Placements', 'publictech-terminal' ); ?></h3>
			<span class="meta">
				<?php
				printf(
					/* translators: %d: number of active ad zones */
					esc_html( _n( '%d ZONE', '%d ZONES', $pt_zone_count, 'publictech-terminal' ) ),
					(int) $pt_zone_count
				);
				?>
			</span>
		</div>
		<div class="bd">
			<table class="ads-table">
				<thead><tr>
					<th><?php esc_html_e( 'Placement', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Size', 'publictech-terminal' ); ?></th>
					<th><?php esc_html_e( 'Description', 'publictech-terminal' ); ?></th>
				</tr></thead>
				<tbody>
					<?php foreach ( $pt_zones as $z ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $z[0] ); ?></strong></td>
							<td class="mono" style="color:var(--accent)"><?php echo esc_html( $z[1] ); ?></td>
							<td style="color:var(--ink-2)"><?php echo esc_html( $z[2] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>

	<!-- ── HOW ADS WORK HERE ─────────────────────────────── -->
	<div class="panel corner" style="margin:18px 0">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'How ads work here', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'STANDARDS', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<ul style="margin:0;padding-left:20px;color:var(--ink-1);font-size:13px;line-height:1.8">
				<li><?php esc_html_e( 'Every ad is labelled "Sponsored" and reviewed by a person before it runs.', 'publictech-terminal' ); ?></li>
				<li>
					<?php
					printf(
						/* translators: %s: advertising policy link */
						esc_html__( 'We do not accept political or issue ads. Read the %s.', 'publictech-terminal' ),
						'<a href="' . esc_url( $pt_policy_url ) . '" style="color:var(--accent);text-decoration:underline">'
						. esc_html__( 'advertising policy', 'publictech-terminal' ) . '</a>'
					);
					?>
				</li>
				<li><?php esc_html_e( 'No ad cookies, no tracking across sites, and visitors who turn off tracking are not measured.', 'publictech-terminal' ); ?></li>
				<li><?php esc_html_e( 'No ads on pages that show non-commercial government data (House of Commons, IRB, CBSA).', 'publictech-terminal' ); ?></li>
			</ul>
		</div>
	</div>

	<!-- ── FINAL CTA ─────────────────────────────────────── -->
	<div class="panel corner" style="text-align:center;margin-bottom:8px">
		<div class="bd" style="padding:32px">
			<h2 style="margin:0 0 8px;color:var(--ink-0);font-size:20px"><?php esc_html_e( 'Ready to reach an engaged audience?', 'publictech-terminal' ); ?></h2>
			<p style="color:var(--ink-2);font-size:13px;margin:0 0 18px"><?php esc_html_e( 'Create your account and submit your first ad in minutes.', 'publictech-terminal' ); ?></p>
			<a class="cta" href="<?php echo esc_url( $pt_cta_url ); ?>">▶ <?php echo esc_html( $pt_cta_label ); ?></a>
		</div>
	</div>

</section>
</main>

<?php get_footer(); ?>
