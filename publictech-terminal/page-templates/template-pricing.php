<?php
/**
 * Template Name: PT — Pricing
 *
 * The tiers, side by side, built from Access_Tiers (prices, limits) and AI_Search (AI quotas) so this page always
 * matches what the site applies. Prices in US dollars; sold by tbay.tk LLC; checkout through Bolt (/checkout/).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Access_Tiers;
use PublicTech\Core\Billing;
use PublicTech\Core\Company;

$pt_tiers   = Access_Tiers::instance()->tiers();
$pt_uid     = get_current_user_id();
$pt_current = Access_Tiers::instance()->user_tier( $pt_uid ?: null );
$pt_show    = [ 'free', 'analyst', 'newsroom', 'institutional' ];
$pt_blurb   = [
	'free'          => __( 'A free account: no page limit, the free searches, and one AI question.', 'publictech-terminal' ),
	'analyst'       => __( 'For researchers and engaged citizens who want more rows, daily AI questions and some live data for their AI agents.', 'publictech-terminal' ),
	'newsroom'      => __( 'For journalists and teams: much larger queries, 50 AI questions a day and more live data for AI agents.', 'publictech-terminal' ),
	'institutional' => __( 'For organisations: the largest limits, unlimited AI questions, and the data API and every MCP tool for your programs and AI agents.', 'publictech-terminal' ),
];

get_header(); ?>

<main id="pt-main" tabindex="-1">
<section class="view active" data-pt-view="pricing">
	<div class="hero corner" style="margin-bottom:18px">
		<div style="position:relative;z-index:1">
			<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">◇ <?php esc_html_e( 'Pricing', 'publictech-terminal' ); ?></div>
			<h2 style="margin:0 0 6px;font-size:26px;font-weight:700"><?php esc_html_e( 'Plans for every kind of reader', 'publictech-terminal' ); ?></h2>
			<p style="color:var(--ink-1);font-size:13px;line-height:1.6;max-width:780px;margin:0">
				<?php
				/* translators: 1: company, 2: city */
				printf( esc_html__( 'Prices are in US dollars, billed monthly. Plans are sold by %1$s, %2$s, and paid securely through Bolt. Cancel any time; payments are not refunded.', 'publictech-terminal' ), esc_html( Company::NAME ), esc_html( Company::CITY ) );
				?>
				<?php echo esc_html( Access_Tiers::hansard_note() ); ?>
			</p>
		</div>
	</div>

	<div class="pt-plan-grid">
		<?php foreach ( $pt_show as $pt_slug ) :
			$pt_def   = (array) ( $pt_tiers[ $pt_slug ] ?? [] );
			$pt_price = (int) ( $pt_def['price_monthly'] ?? 0 );
			$pt_paid  = in_array( $pt_slug, Billing::PAID_TIERS, true );
			?>
			<div class="panel corner pt-plan-card"<?php echo 'institutional' === $pt_slug ? ' style="border-color:var(--accent)"' : ''; ?>>
				<div class="bd">
					<div class="mono uc" style="font-size:11px;letter-spacing:0.16em;color:var(--accent)"><?php echo esc_html( (string) ( $pt_def['label'] ?? ucfirst( $pt_slug ) ) ); ?></div>
					<div style="margin:8px 0 2px"><span style="font-size:30px;font-weight:700">$<?php echo esc_html( number_format_i18n( $pt_price ) ); ?></span> <span class="dim" style="font-size:12px"><?php echo $pt_price ? esc_html__( 'USD / month', 'publictech-terminal' ) : esc_html__( 'free', 'publictech-terminal' ); ?></span></div>
					<p style="font-size:12px;line-height:1.55;color:var(--ink-1);min-height:3.2em"><?php echo esc_html( $pt_blurb[ $pt_slug ] ); ?></p>
					<ul style="list-style:none;padding:0;margin:10px 0 14px;font-size:12px;line-height:1.7">
						<?php foreach ( Billing::tier_features( $pt_slug, $pt_def ) as $pt_f ) : ?>
							<li><span aria-hidden="true" style="color:var(--accent)">▸</span> <?php echo esc_html( $pt_f ); ?></li>
						<?php endforeach; ?>
					</ul>
					<?php if ( $pt_slug === $pt_current ) : ?>
						<span class="btn" aria-disabled="true"><?php esc_html_e( 'Your plan', 'publictech-terminal' ); ?></span>
					<?php elseif ( 'free' === $pt_slug ) : ?>
						<?php if ( ! $pt_uid ) : ?>
							<a class="btn" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create a free account', 'publictech-terminal' ); ?></a>
						<?php endif; ?>
					<?php elseif ( $pt_paid ) : ?>
						<a class="btn btn-primary" href="<?php echo esc_url( add_query_arg( 'tier', $pt_slug, home_url( '/checkout/' ) ) ); ?>"><?php
							/* translators: %s: plan name */
							printf( esc_html__( 'Choose %s', 'publictech-terminal' ), esc_html( (string) $pt_def['label'] ) );
						?></a>
						<?php if ( in_array( $pt_slug, Access_Tiers::TRIAL_TIERS, true ) ) : ?>
							<div class="dim" style="font-size:11px;margin-top:8px"><?php
								/* translators: %d: days */
								printf( esc_html__( 'Or try it free for %d days from your Profile, once per account, no card needed.', 'publictech-terminal' ), (int) Access_Tiers::TRIAL_DAYS );
							?></div>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>
		<?php // Enterprise: quoted per company, for usage above Institutional. Not sold online. ?>
		<div class="panel corner pt-plan-card pt-plan-enterprise">
			<div class="bd">
				<div class="mono uc" style="font-size:11px;letter-spacing:0.16em;color:var(--accent)"><?php esc_html_e( 'Enterprise', 'publictech-terminal' ); ?></div>
				<div style="margin:8px 0 2px"><span style="font-size:30px;font-weight:700"><?php esc_html_e( 'Quoted', 'publictech-terminal' ); ?></span></div>
				<p style="font-size:12px;line-height:1.55;color:var(--ink-1);min-height:3.2em"><?php esc_html_e( 'For organisations that need more than Institutional: more MCP and API calls a day or a month, larger queries, or terms of their own. Each plan is quoted for the company.', 'publictech-terminal' ); ?></p>
				<ul style="list-style:none;padding:0;margin:10px 0 14px;font-size:12px;line-height:1.7">
					<li><span aria-hidden="true" style="color:var(--accent)">▸</span> <?php esc_html_e( 'Everything in Institutional', 'publictech-terminal' ); ?></li>
					<li><span aria-hidden="true" style="color:var(--accent)">▸</span> <?php esc_html_e( 'MCP and API volumes above 30,000 calls a day or 100,000 a month', 'publictech-terminal' ); ?></li>
					<li><span aria-hidden="true" style="color:var(--accent)">▸</span> <?php esc_html_e( 'Price and limits agreed with each company', 'publictech-terminal' ); ?></li>
				</ul>
				<a class="btn" href="<?php echo esc_url( 'mailto:' . Access_Tiers::ENTERPRISE_CONTACT . '?subject=' . rawurlencode( 'govdata.ca Enterprise plan' ) ); ?>"><?php esc_html_e( 'Contact us', 'publictech-terminal' ); ?></a>
				<div class="dim" style="font-size:11px;margin-top:8px"><?php echo esc_html( Access_Tiers::ENTERPRISE_CONTACT ); ?></div>
			</div>
		</div>
	</div>

	<div class="panel corner" style="margin-top:18px">
		<div class="hd"><h3>◇ <?php esc_html_e( 'Good to know', 'publictech-terminal' ); ?></h3></div>
		<div class="bd" style="font-size:12px;line-height:1.7;color:var(--ink-1)">
			<p style="margin:0 0 8px"><?php esc_html_e( 'Every plan is read-only and for insights: AI search returns at most 100 rows per question and never exports whole tables. Need a complete dataset? Buy the cleaned version in the Data Store, or download the original free from the official source.', 'publictech-terminal' ); ?>
				<a href="<?php echo esc_url( home_url( '/data-store/' ) ); ?>"><?php esc_html_e( 'Data Store', 'publictech-terminal' ); ?></a> ·
				<a href="<?php echo esc_url( home_url( '/docs/data-sources/' ) ); ?>"><?php esc_html_e( 'Official sources', 'publictech-terminal' ); ?></a></p>
			<p style="margin:0 0 8px"><?php
				/* translators: 1: company, 2: address */
				printf( esc_html__( 'Seller: %1$s, %2$s. Payments are processed by Bolt; govdata never sees or stores your card number.', 'publictech-terminal' ), esc_html( Company::NAME ), esc_html( Company::ADDRESS ) );
			?></p>
			<p style="margin:0"><a href="<?php echo esc_url( home_url( '/docs/tiers-and-limits/' ) ); ?>"><?php esc_html_e( 'Full details of every limit', 'publictech-terminal' ); ?></a> · <a href="<?php echo esc_url( home_url( '/terms/' ) ); ?>"><?php esc_html_e( 'Terms of use', 'publictech-terminal' ); ?></a> · <a href="<?php echo esc_url( home_url( '/privacy-policy/' ) ); ?>"><?php esc_html_e( 'Privacy', 'publictech-terminal' ); ?></a></p>
		</div>
	</div>
</section>
</main>
<style>
.pt-plan-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
.pt-plan-card .btn{display:inline-block}
section[data-pt-view="pricing"] a:not(.btn){color:var(--accent)}
</style>

<?php get_footer();
