<?php
/**
 * Unlisted, signed ad preview pages (/ad-preview/<token>/) for GovData Ad Services.
 *
 * Advertisers and staff can generate a 14-day preview link for any ad
 * (pending, approved, paused, or rejected) and revoke old links at any time.
 * Preview pages render the creative server-side inside a realistic mock of its
 * placement with no ad loader and no tracking.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Preview {

	public const QUERY_VAR   = 'govads_preview';
	public const TTL_SECONDS = 1209600; // 14 days.

	private const REWRITE_VERSION_OPTION = 'govads_preview_rewrite_v';
	private const REWRITE_VERSION        = 1;

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'init', [ $this, 'register_rewrite' ] );
		add_filter( 'query_vars', [ $this, 'add_query_var' ] );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'template_redirect', [ $this, 'maybe_render' ], 5 );
		add_filter( 'wp_robots', [ $this, 'filter_robots' ] );
		add_filter( 'govads_is_nc_request', [ $this, 'suppress_live_ads' ] );
	}

	// Pure static token helpers.

	/**
	 * Mint a base64url-encoded signed preview token: base64url(ad_id.expires.hmac).
	 * Pure function.
	 */
	public static function make_token( int $ad_id, int $expires, string $salt, string $secret ): string {
		$payload = $ad_id . '.' . $expires;
		$hmac    = hash_hmac( 'sha256', $payload . '.' . $salt, $secret );
		return self::base64url_encode( $payload . '.' . $hmac );
	}

	/**
	 * Verify a preview token and return the ad ID, or 0 if invalid, expired,
	 * tampered, or revoked (salt mismatch). Pure function.
	 *
	 * @param callable $salt_for_ad Receives (int $ad_id) and returns its salt string.
	 */
	public static function parse_token( string $token, callable $salt_for_ad, string $secret, int $now ): int {
		if ( '' === $token || '' === $secret ) {
			return 0;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\-]+$/', $token ) ) {
			return 0;
		}

		$decoded = self::base64url_decode( $token );
		if ( false === $decoded ) {
			return 0;
		}

		$parts = explode( '.', $decoded, 3 );
		if ( 3 !== count( $parts ) ) {
			return 0;
		}

		[ $ad_str, $exp_str, $sig ] = $parts;
		if ( ! ctype_digit( $ad_str ) || ! ctype_digit( $exp_str ) || '' === $sig ) {
			return 0;
		}

		$ad_id   = (int) $ad_str;
		$expires = (int) $exp_str;
		if ( $ad_id <= 0 || $expires < $now ) {
			return 0;
		}

		$salt = (string) $salt_for_ad( $ad_id );
		if ( '' === $salt ) {
			return 0;
		}

		$expected = hash_hmac( 'sha256', $ad_id . '.' . $expires . '.' . $salt, $secret );
		return hash_equals( $expected, $sig ) ? $ad_id : 0;
	}

	// WordPress hooks.

	public function register_rewrite(): void {
		add_rewrite_rule(
			'^ad-preview/([A-Za-z0-9_\-]+)/?$',
			'index.php?' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);

		if ( (int) get_option( self::REWRITE_VERSION_OPTION, 0 ) < self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_VERSION_OPTION, self::REWRITE_VERSION, true );
		}
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Keep the live ad loader and footer ad slots off preview pages.
	 */
	public function suppress_live_ads( bool $is_nc ): bool {
		if ( $this->is_preview_request() ) {
			return true;
		}
		return $is_nc;
	}

	/**
	 * @param array<string,bool> $robots
	 * @return array<string,bool>
	 */
	public function filter_robots( array $robots ): array {
		if ( $this->is_preview_request() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	public function register_routes(): void {
		$perm = static fn(): bool => current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' );

		register_rest_route(
			GOVADS_REST_NS,
			'/me/ads/(?P<id>\d+)/preview',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => $perm,
				'callback'            => [ $this, 'rest_preview' ],
				'args'                => [
					'id'     => [ 'type' => 'integer', 'required' => true ],
					'action' => [ 'type' => 'string',  'default'  => '', 'sanitize_callback' => 'sanitize_key' ],
				],
			]
		);
	}

	public function rest_preview( \WP_REST_Request $req ): \WP_REST_Response {
		$ad_id = (int) $req->get_param( 'id' );
		$uid   = get_current_user_id();

		if ( ! Access::user_can_manage_ad( $uid, $ad_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$secret = defined( 'GOVADS_HMAC_KEY' ) ? (string) GOVADS_HMAC_KEY : '';
		if ( '' === $secret ) {
			return new \WP_REST_Response( [ 'error' => 'not_configured' ], 503 );
		}

		$action = sanitize_key( (string) ( $req->get_param( 'action' ) ?? '' ) );
		$salt   = (string) get_post_meta( $ad_id, 'govads_preview_salt', true );
		if ( 'revoke' === $action || '' === $salt ) {
			$salt = bin2hex( random_bytes( 16 ) );
			update_post_meta( $ad_id, 'govads_preview_salt', $salt );
		}

		$expires = time() + self::TTL_SECONDS;
		$token   = self::make_token( $ad_id, $expires, $salt, $secret );

		return new \WP_REST_Response(
			[
				'url'     => home_url( '/ad-preview/' . $token . '/' ),
				'expires' => gmdate( 'c', $expires ),
			],
			200
		);
	}

	public function maybe_render(): void {
		$token = (string) get_query_var( self::QUERY_VAR );
		if ( '' === $token ) {
			return;
		}

		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Cache-Control: private, no-store, max-age=0', true );

		$secret = defined( 'GOVADS_HMAC_KEY' ) ? (string) GOVADS_HMAC_KEY : '';
		$ad_id  = self::parse_token(
			$token,
			static fn( int $id ): string => (string) get_post_meta( $id, 'govads_preview_salt', true ),
			$secret,
			time()
		);

		$ad = $ad_id > 0 ? get_post( $ad_id ) : null;
		if ( ! $ad || 'govads_ad' !== $ad->post_type || 'trash' === $ad->post_status ) {
			$this->render_404();
			return;
		}

		status_header( 200 );

		// Load only the zone stylesheet for visual fidelity; never load the ad loader script.
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				wp_dequeue_script( 'govads-loader' );
				wp_enqueue_style(
					'govads-zones',
					GOVADS_URL . 'assets/css/govads-zones.css',
					[],
					GOVADS_VERSION
				);
			},
			99
		);

		add_action(
			'wp_head',
			static function (): void {
				echo '<meta name="robots" content="noindex, nofollow">' . "\n";
			},
			1
		);

		$this->render_page( $ad );
		exit;
	}

	// Page rendering.

	private function render_page( \WP_Post $ad ): void {
		$ad_id      = (int) $ad->ID;
		$ad_type    = (string) ( get_post_meta( $ad_id, 'govads_ad_type', true ) ?: 'image' );
		$status     = (string) ( get_post_meta( $ad_id, 'govads_ad_status', true ) ?: 'pending' );
		$size       = (string) ( get_post_meta( $ad_id, 'govads_ad_size', true ) ?: '300x250' );
		$target_url = (string) get_post_meta( $ad_id, 'govads_ad_target_url', true );

		get_header();
		?>
		<style>
			.govads-prev-wrap { max-width: 1120px; margin: 24px auto; padding: 0 16px; }
			.govads-prev-banner {
				background: #f59e0b;
				color: #111827;
				border: 3px solid #92400e;
				border-radius: 6px;
				padding: 18px 22px;
				margin-bottom: 24px;
				font: 700 18px/1.4 "Montserrat", system-ui, sans-serif;
				letter-spacing: 0.02em;
			}
			.govads-prev-meta {
				margin-top: 8px;
				font: 500 13px/1.4 system-ui, sans-serif;
				color: #1f2937;
			}
			.govads-prev-stage {
				background: var(--bg-1, #11141d);
				border: 1px solid var(--line, #243042);
				border-radius: 6px;
				padding: 24px;
			}
			.govads-prev-heading {
				margin: 0 0 16px;
				padding-bottom: 12px;
				border-bottom: 1px solid var(--line, #243042);
			}
			.govads-prev-heading h2 { margin: 0 0 6px; font-size: 20px; }
			.govads-prev-heading p { margin: 0; color: var(--ink-1, #a8b3c2); font-size: 13px; }
			.govads-prev-grid {
				display: flex;
				flex-wrap: wrap;
				gap: 24px;
				align-items: flex-start;
			}
			.govads-prev-main { flex: 1 1 520px; min-width: 0; }
			.govads-prev-side { flex: 0 0 auto; max-width: 100%; }
			.govads-prev-faux {
				background: var(--bg-2, #161a26);
				border: 1px solid var(--line, #243042);
				border-radius: 4px;
				padding: 18px;
				margin-top: 16px;
			}
			.govads-prev-bar {
				height: 14px;
				background: var(--line, #243042);
				border-radius: 3px;
				margin-bottom: 12px;
				opacity: 0.7;
			}
			.govads-prev-bar.tall { height: 120px; }
			.govads-prev-bar.short { width: 55%; }
			.govads-prev-bar.med { width: 80%; }
			.govads-prev-slot-center { display: flex; justify-content: center; margin: 16px 0; }
			.govads-prev-sponsor-box { padding: 14px 16px; color: var(--ink-0, #e5e7eb); font-size: 14px; line-height: 1.5; }
			.govads-prev-sponsor-box p { margin: 0 0 8px; }
			.govads-prev-sponsor-box p:last-child { margin-bottom: 0; }
			.govads-prev-sponsor-note { font-size: 12px; color: var(--ink-1, #a8b3c2); }
		</style>
		<main id="pt-main" tabindex="-1">
			<div class="govads-prev-wrap">
				<div class="govads-prev-banner" role="alert">
					<div><?php esc_html_e( 'AD PREVIEW, NOT LIVE. This ad is not running on govdata.ca.', 'govdata-ad-services' ); ?></div>
					<div class="govads-prev-meta">
						<?php
						printf(
							/* translators: 1: ad title, 2: status, 3: size or type */
							esc_html__( 'Ad: %1$s | Status: %2$s | Format: %3$s', 'govdata-ad-services' ),
							esc_html( $ad->post_title ),
							esc_html( $status ),
							esc_html( 'sponsored_chart' === $ad_type ? __( 'Sponsored chart', 'govdata-ad-services' ) : $size )
						);
						?>
					</div>
				</div>

				<div class="govads-prev-stage">
					<?php
					if ( 'sponsored_chart' === $ad_type ) {
						$this->render_sponsored_chart_mock( $ad_id, $target_url );
					} elseif ( in_array( $size, [ '970x90', '728x90', '320x50' ], true ) ) {
						$this->render_banner_mock( $ad_id, $size, $target_url );
					} else {
						$this->render_sidebar_mock( $ad_id, $size, $target_url );
					}
					?>
				</div>
			</div>
		</main>
		<?php
		get_footer();
	}

	private function render_banner_mock( int $ad_id, string $size, string $target_url ): void {
		?>
		<div class="govads-prev-heading">
			<h2><?php esc_html_e( 'Sample page placement (wide banner)', 'govdata-ad-services' ); ?></h2>
			<p><?php esc_html_e( 'Faux layout showing how this banner sits below a page heading or above the footer.', 'govdata-ad-services' ); ?></p>
		</div>
		<div class="govads-prev-slot-center">
			<?php $this->render_image_slot( $ad_id, $size, $target_url ); ?>
		</div>
		<div class="govads-prev-faux" aria-hidden="true">
			<div class="govads-prev-bar short"></div>
			<div class="govads-prev-bar tall"></div>
			<div class="govads-prev-bar med"></div>
			<div class="govads-prev-bar"></div>
		</div>
		<?php
	}

	private function render_sidebar_mock( int $ad_id, string $size, string $target_url ): void {
		?>
		<div class="govads-prev-heading">
			<h2><?php esc_html_e( 'Sample page placement (sidebar)', 'govdata-ad-services' ); ?></h2>
			<p><?php esc_html_e( 'Faux layout showing how this unit sits beside a report data panel.', 'govdata-ad-services' ); ?></p>
		</div>
		<div class="govads-prev-grid">
			<div class="govads-prev-main">
				<div class="govads-prev-faux" style="margin-top:0" aria-hidden="true">
					<div class="govads-prev-bar short"></div>
					<div class="govads-prev-bar tall"></div>
					<div class="govads-prev-bar med"></div>
					<div class="govads-prev-bar"></div>
					<div class="govads-prev-bar short"></div>
				</div>
			</div>
			<div class="govads-prev-side">
				<?php $this->render_image_slot( $ad_id, $size, $target_url ); ?>
			</div>
		</div>
		<?php
	}

	private function render_sponsored_chart_mock( int $ad_id, string $target_url ): void {
		$chart_id     = (int) get_post_meta( $ad_id, 'govads_ad_chart_id', true );
		$chart_post   = $chart_id > 0 ? get_post( $chart_id ) : null;
		$chart_title  = ( $chart_post && 'user-chart' === $chart_post->post_type )
			? get_the_title( $chart_post )
			: __( 'Selected public chart', 'govdata-ad-services' );
		$chart_url    = ( $chart_post && 'user-chart' === $chart_post->post_type )
			? (string) get_permalink( $chart_post )
			: '';
		$sponsor_name = (string) get_post_meta( $ad_id, 'govads_ad_sponsor_name', true );
		$sponsor_text = (string) get_post_meta( $ad_id, 'govads_ad_sponsor_text', true );
		?>
		<div class="govads-prev-heading">
			<h2>
				<?php if ( '' !== $chart_url ) : ?>
					<a href="<?php echo esc_url( $chart_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $chart_title ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $chart_title ); ?>
				<?php endif; ?>
			</h2>
			<p><?php esc_html_e( 'Sample chart page placement showing how the sponsor panel sits below the chart.', 'govdata-ad-services' ); ?></p>
		</div>

		<div class="govads-prev-faux" style="margin-top:0;margin-bottom:20px" aria-hidden="true">
			<div class="govads-prev-bar short"></div>
			<div class="govads-prev-bar tall"></div>
			<div class="govads-prev-bar med"></div>
		</div>

		<div class="govads-slot" role="region" aria-label="<?php esc_attr_e( 'Advertisement', 'govdata-ad-services' ); ?>" style="width:100%">
			<div class="govads-label" style="height:<?php echo (int) Renderer::LABEL_H; ?>px;line-height:<?php echo (int) Renderer::LABEL_H; ?>px">
				<?php esc_html_e( 'Sponsored', 'govdata-ad-services' ); ?>
			</div>
			<div class="govads-prev-sponsor-box">
				<p class="govads-sponsor">
					<strong>
						<?php
						printf(
							/* translators: %s: sponsor name */
							esc_html__( 'Sponsored by %s.', 'govdata-ad-services' ),
							esc_html( $sponsor_name )
						);
						?>
					</strong>
					<?php echo ' ' . esc_html( $sponsor_text ); ?>
					<?php if ( '' !== $target_url ) : ?>
						<a href="<?php echo esc_url( $target_url ); ?>" target="_blank" rel="noopener noreferrer sponsored">
							<?php
							printf(
								/* translators: %s: sponsor name */
								esc_html__( 'Visit %s', 'govdata-ad-services' ),
								esc_html( $sponsor_name )
							);
							?>
						</a>
					<?php endif; ?>
				</p>
				<p class="govads-prev-sponsor-note">
					<?php esc_html_e( "The sponsor did not create or change this chart's data.", 'govdata-ad-services' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	private function render_image_slot( int $ad_id, string $size, string $target_url ): void {
		$dims      = Renderer::SIZES[ $size ] ?? [ 300, 250 ];
		$w         = (int) $dims[0];
		$h         = (int) $dims[1];
		$image_id  = (int) get_post_meta( $ad_id, 'govads_ad_image_id', true );
		$image_url = $this->local_attachment_url( $image_id );
		$alt       = trim( (string) get_post_meta( $ad_id, 'govads_ad_alt', true ) );
		if ( '' === $alt ) {
			$alt = __( 'Advertisement', 'govdata-ad-services' );
		}
		?>
		<div class="govads-slot" role="region" aria-label="<?php esc_attr_e( 'Advertisement', 'govdata-ad-services' ); ?>" style="width:<?php echo $w; ?>px;max-width:100%">
			<div class="govads-label" style="height:<?php echo (int) Renderer::LABEL_H; ?>px;line-height:<?php echo (int) Renderer::LABEL_H; ?>px">
				<?php esc_html_e( 'Sponsored', 'govdata-ad-services' ); ?>
			</div>
			<div class="govads-creative" style="width:100%;height:auto;aspect-ratio:<?php echo $w; ?> / <?php echo $h; ?>">
				<?php if ( '' !== $image_url && '' !== $target_url ) : ?>
					<a class="govads-link" href="<?php echo esc_url( $target_url ); ?>" target="_blank" rel="noopener noreferrer sponsored">
						<img src="<?php echo esc_url( $image_url ); ?>" alt="<?php echo esc_attr( $alt ); ?>" width="<?php echo $w; ?>" height="<?php echo $h; ?>">
					</a>
				<?php elseif ( '' !== $image_url ) : ?>
					<img src="<?php echo esc_url( $image_url ); ?>" alt="<?php echo esc_attr( $alt ); ?>" width="<?php echo $w; ?>" height="<?php echo $h; ?>">
				<?php else : ?>
					<div style="padding:16px;font-size:13px;color:var(--ink-1,#a8b3c2)">
						<?php esc_html_e( 'No local image attachment is available for this ad.', 'govdata-ad-services' ); ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private function render_404(): void {
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		status_header( 404 );
		nocache_headers();

		$template = get_404_template();
		if ( $template && is_file( $template ) ) {
			include $template;
		} else {
			get_header();
			echo '<main id="pt-main" tabindex="-1"><section class="view active"><h1>'
				. esc_html__( 'Preview not found', 'govdata-ad-services' )
				. '</h1><p>'
				. esc_html__( 'This preview link is invalid or has expired.', 'govdata-ad-services' )
				. '</p></section></main>';
			get_footer();
		}
		exit;
	}

	// Private helpers.

	private function is_preview_request(): bool {
		return function_exists( 'get_query_var' ) && '' !== (string) get_query_var( self::QUERY_VAR );
	}

	private function local_attachment_url( int $image_id ): string {
		if ( $image_id <= 0 ) {
			return '';
		}
		$url = wp_get_attachment_url( $image_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$img_host  = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $site_host || '' === $img_host || strtolower( $site_host ) !== strtolower( $img_host ) ) {
			return '';
		}
		return $url;
	}

	private static function base64url_encode( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	private static function base64url_decode( string $data ): string|false {
		$padded = strtr( $data, '-_', '+/' );
		$rem    = strlen( $padded ) % 4;
		if ( $rem > 0 ) {
			$padded .= str_repeat( '=', 4 - $rem );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return base64_decode( $padded, true );
	}
}
