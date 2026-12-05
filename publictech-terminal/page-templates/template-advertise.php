<?php
/**
 * Template Name: PT - Advertise (Pricing)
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
	: __( 'Start with a free account', 'publictech-terminal' );

$pt_policy_url = class_exists( 'GovAds\\Policy' )
	? GovAds\Policy::policy_url()
	: home_url( '/docs/advertising-policy/' );

$pt_zone_names = [
	'global_footer'         => __( 'Site footer', 'publictech-terminal' ),
	'dashboard_below_hero'  => __( 'Home page banner', 'publictech-terminal' ),
	'riding_report_sidebar' => __( 'Riding reports', 'publictech-terminal' ),
	'entity_report_sidebar' => __( 'Organisation reports', 'publictech-terminal' ),
];

$pt_format_cad = static function ( float $price ): string {
	// Plain "CAD 199": independent of the store's currency symbol settings.
	return 'CAD ' . number_format( $price, floor( $price ) === $price ? 0 : 2 );
};

$pt_checkout_plans = class_exists( 'GovAds\\Checkout' ) ? GovAds\Checkout::plans() : [];
$pt_default_plans  = [];

if ( ! empty( $pt_checkout_plans ) ) {
	foreach ( $pt_checkout_plans as $cp ) {
		$slug        = (string) ( $cp['slug'] ?? '' );
		$days        = max( 1, (int) ( $cp['days'] ?? 30 ) );
		$impressions = max( 0, (int) ( $cp['impressions'] ?? 0 ) );
		$max_ads     = max( 0, (int) ( $cp['max_ads'] ?? 0 ) );
		$zones       = is_array( $cp['zones'] ?? null ) ? $cp['zones'] : [];

		$zone_labels = [];
		foreach ( $zones as $z ) {
			$zone_labels[] = $pt_zone_names[ $z ] ?? $z;
		}
		$placements_line = empty( $zone_labels )
			? __( 'All ad placements', 'publictech-terminal' )
			: sprintf(
				/* translators: %s: comma-separated list of placement names */
				__( 'Placements: %s', 'publictech-terminal' ),
				implode( ', ', $zone_labels )
			);

		$features = [
			$impressions > 0
				? sprintf(
					/* translators: %s: formatted impression count */
					__( 'Up to %s impressions', 'publictech-terminal' ),
					number_format_i18n( $impressions )
				)
				: __( 'Unlimited impressions', 'publictech-terminal' ),
			$max_ads > 0
				? sprintf(
					/* translators: %d: number of active ads */
					_n( '%d active ad', '%d active ads', $max_ads, 'publictech-terminal' ),
					$max_ads
				)
				: __( 'Unlimited active ads', 'publictech-terminal' ),
			$placements_line,
			__( 'Self-serve dashboard', 'publictech-terminal' ),
			__( 'Impression and click tracking', 'publictech-terminal' ),
		];

		$pt_default_plans[] = [
			'name'      => (string) ( $cp['name'] ?? '' ),
			'price'     => $pt_format_cad( (float) ( $cp['price'] ?? 0 ) ),
			'period'    => sprintf(
				/* translators: %d: number of days in the plan run */
				__( ' for %d days', 'publictech-terminal' ),
				$days
			),
			'tagline'   => 'growth' === $slug
				? __( 'For brands that want placement across all ad zones.', 'publictech-terminal' )
				: __( 'For small businesses and organisations testing a fixed run.', 'publictech-terminal' ),
			'featured'  => 'growth' === $slug,
			'features'  => $features,
			'cta_url'   => $pt_cta_url,
			'cta_label' => $pt_cta_label,
		];
	}
} else {
	$pt_default_plans = [
		[
			'name'      => __( 'Starter', 'publictech-terminal' ),
			'price'     => $pt_format_cad( 199.0 ),
			'period'    => __( ' for 30 days', 'publictech-terminal' ),
			'tagline'   => __( 'For small businesses and organisations testing a fixed run.', 'publictech-terminal' ),
			'featured'  => false,
			'features'  => [
				__( 'Up to 25,000 impressions', 'publictech-terminal' ),
				__( '1 active ad', 'publictech-terminal' ),
				__( 'Placements: Site footer', 'publictech-terminal' ),
				__( 'Self-serve dashboard', 'publictech-terminal' ),
				__( 'Impression and click tracking', 'publictech-terminal' ),
			],
			'cta_url'   => $pt_cta_url,
			'cta_label' => $pt_cta_label,
		],
		[
			'name'      => __( 'Growth', 'publictech-terminal' ),
			'price'     => $pt_format_cad( 549.0 ),
			'period'    => __( ' for 30 days', 'publictech-terminal' ),
			'tagline'   => __( 'For brands that want placement across all ad zones.', 'publictech-terminal' ),
			'featured'  => true,
			'features'  => [
				__( 'Up to 100,000 impressions', 'publictech-terminal' ),
				__( '5 active ads', 'publictech-terminal' ),
				__( 'All ad placements', 'publictech-terminal' ),
				__( 'Self-serve dashboard', 'publictech-terminal' ),
				__( 'Impression and click tracking', 'publictech-terminal' ),
			],
			'cta_url'   => $pt_cta_url,
			'cta_label' => $pt_cta_label,
		],
	];
}

$pt_default_plans[] = [
	'name'      => __( 'Enterprise', 'publictech-terminal' ),
	'price'     => __( 'Custom', 'publictech-terminal' ),
	'period'    => '',
	'tagline'   => __( 'For agencies and high-volume campaigns.', 'publictech-terminal' ),
	'featured'  => false,
	'features'  => [
		__( 'Custom impression volume', 'publictech-terminal' ),
		__( 'Custom active ad limits', 'publictech-terminal' ),
		__( 'Network-wide placement', 'publictech-terminal' ),
		__( 'Dedicated support', 'publictech-terminal' ),
		__( 'Custom reporting', 'publictech-terminal' ),
	],
	'cta_url'   => 'mailto:alex@tbay.tk',
	'cta_label' => __( 'Contact us', 'publictech-terminal' ),
];

/*
 * Rate card. Filterable so pricing can be tuned without a code edit:
 *   add_filter( 'govads_rate_card', fn() => [ ... ] );
 */
$pt_plans = (array) apply_filters( 'govads_rate_card', $pt_default_plans );

$pt_zones = [
	[ 'Dashboard Leaderboard', '970x90',  __( 'Top of the home page, below the hero.', 'publictech-terminal' ) ],
	[ 'Riding Report Sidebar', '300x250', __( 'On every federal riding spending report.', 'publictech-terminal' ) ],
	[ 'Entity Report Sidebar', '300x250', __( 'On every organisation funding page.', 'publictech-terminal' ) ],
	[ 'Global Footer',         '728x90',  __( 'At the bottom of most pages. Never on pages that show House of Commons, IRB or CBSA data.', 'publictech-terminal' ) ],
];
$pt_zone_count = count( $pt_zones );

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active" data-pt-view="advertise">

	<!-- HERO -->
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

	<!-- WHY -->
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

	<!-- PRICING -->
	<div id="ads-pricing" style="margin-bottom:8px">
		<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.2em;margin-bottom:6px;text-align:center">◇ <?php esc_html_e( 'Pricing', 'publictech-terminal' ); ?></div>
		<h2 style="text-align:center;font-size:22px;margin:0 0 8px;color:var(--ink-0)"><?php esc_html_e( 'Simple, transparent plans', 'publictech-terminal' ); ?></h2>
		<p style="text-align:center;color:var(--ink-2);font-size:13px;line-height:1.6;max-width:720px;margin:0 auto 20px">
			<?php
			printf(
				/* translators: %s: advertising policy link */
				esc_html__( 'Prices in Canadian dollars. Taxes are added at checkout where they apply. You pay only after a person approves your first ad. Each plan is a one-time purchase for a fixed run, not a subscription. All sales are final; if your ad does not run as promised, tell us and we will fix it, for example by extending your run. Read the %s.', 'publictech-terminal' ),
				'<a href="' . esc_url( $pt_policy_url ) . '" style="color:var(--accent);text-decoration:underline">'
				. esc_html__( 'advertising policy', 'publictech-terminal' ) . '</a>'
			);
			?>
		</p>
	</div>

	<div class="ads-pricing-grid">
		<?php foreach ( $pt_plans as $plan ) : ?>
			<?php
			$plan_cta_url   = ! empty( $plan['cta_url'] ) ? (string) $plan['cta_url'] : $pt_cta_url;
			$plan_cta_label = ! empty( $plan['cta_label'] ) ? (string) $plan['cta_label'] : $pt_cta_label;
			?>
			<div class="ads-plan panel corner<?php echo ! empty( $plan['featured'] ) ? ' featured' : ''; ?>">
				<?php if ( ! empty( $plan['featured'] ) ) : ?>
					<div class="ads-plan-badge"><?php esc_html_e( 'Most Popular', 'publictech-terminal' ); ?></div>
				<?php endif; ?>
				<div class="bd">
					<div class="ads-plan-name"><?php echo esc_html( (string) $plan['name'] ); ?></div>
					<div class="ads-plan-price"><?php echo esc_html( (string) $plan['price'] ); ?><span><?php echo esc_html( (string) $plan['period'] ); ?></span></div>
					<div class="ads-plan-tagline"><?php echo esc_html( (string) $plan['tagline'] ); ?></div>
					<ul class="ads-plan-features">
						<?php foreach ( (array) $plan['features'] as $feat ) : ?>
							<li><?php echo esc_html( (string) $feat ); ?></li>
						<?php endforeach; ?>
					</ul>
					<a class="cta<?php echo ! empty( $plan['featured'] ) ? '' : ' ghost'; ?>" style="width:100%;justify-content:center" href="<?php echo esc_url( $plan_cta_url ); ?>">
						<?php echo esc_html( $plan_cta_label ); ?>
					</a>
				</div>
			</div>
		<?php endforeach; ?>
	</div>

	<!-- ZONES -->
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

	<!-- HOW ADS WORK HERE -->
	<div class="panel corner" style="margin:18px 0">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'How ads work here', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'STANDARDS', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<ul style="margin:0;padding-left:20px;color:var(--ink-1);font-size:13px;line-height:1.8">
				<li><?php esc_html_e( 'Every ad is labelled "Sponsored" and reviewed by a person before it runs.', 'publictech-terminal' ); ?></li>
				<li><?php esc_html_e( 'You pay after your first ad is approved.', 'publictech-terminal' ); ?></li>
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

	<!-- FINAL CTA -->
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
