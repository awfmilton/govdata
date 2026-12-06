<?php
/**
 * Settings page: Settings -> GovData Ads Client.
 *
 * Uses the WordPress Settings API with manage_options capability checks.
 * The partner API key is stored with autoload disabled and is never echoed
 * back to the browser.
 *
 * @package GovAdsClient
 */

namespace GovAdsClient;

defined( 'ABSPATH' ) || exit;

final class Settings {

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'admin_menu', [ $this, 'add_page' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_post_gac_test_connection', [ $this, 'handle_test_connection' ] );
	}

	public function add_page(): void {
		add_options_page(
			__( 'GovData Ads Client', 'govdata-ads-client' ),
			__( 'GovData Ads Client', 'govdata-ads-client' ),
			'manage_options',
			'govdata-ads-client',
			[ $this, 'render_page' ]
		);
	}

	public function register_settings(): void {
		register_setting(
			'gac_settings',
			'gac_hub_url',
			[
				'type'              => 'string',
				'default'           => Payload::DEFAULT_HUB_URL,
				'sanitize_callback' => [ $this, 'sanitize_hub_url' ],
			]
		);

		register_setting(
			'gac_settings',
			'gac_api_key',
			[
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => [ $this, 'sanitize_api_key' ],
			]
		);

		register_setting(
			'gac_settings',
			'gac_excluded_categories',
			[
				'type'              => 'array',
				'default'           => [],
				'sanitize_callback' => [ $this, 'sanitize_slug_list' ],
			]
		);

		register_setting(
			'gac_settings',
			'gac_excluded_tags',
			[
				'type'              => 'array',
				'default'           => [],
				'sanitize_callback' => [ $this, 'sanitize_slug_list' ],
			]
		);

		add_settings_section(
			'gac_connection',
			__( 'Connection', 'govdata-ads-client' ),
			'__return_empty_string',
			'govdata-ads-client'
		);

		add_settings_field(
			'gac_hub_url',
			__( 'Hub URL', 'govdata-ads-client' ),
			[ $this, 'field_hub_url' ],
			'govdata-ads-client',
			'gac_connection'
		);

		add_settings_field(
			'gac_api_key',
			__( 'API Key', 'govdata-ads-client' ),
			[ $this, 'field_api_key' ],
			'govdata-ads-client',
			'gac_connection'
		);

		add_settings_section(
			'gac_exclusions',
			__( 'Page Exclusions', 'govdata-ads-client' ),
			'__return_empty_string',
			'govdata-ads-client'
		);

		add_settings_field(
			'gac_excluded_categories',
			__( 'Excluded Categories', 'govdata-ads-client' ),
			[ $this, 'field_excluded_categories' ],
			'govdata-ads-client',
			'gac_exclusions'
		);

		add_settings_field(
			'gac_excluded_tags',
			__( 'Excluded Tags', 'govdata-ads-client' ),
			[ $this, 'field_excluded_tags' ],
			'govdata-ads-client',
			'gac_exclusions'
		);
	}

	public function sanitize_hub_url( mixed $value ): string {
		$raw = trim( (string) $value );
		if ( '' === $raw ) {
			return Payload::DEFAULT_HUB_URL;
		}

		$valid = Payload::validate_hub_url( $raw );
		if ( '' === $valid ) {
			add_settings_error(
				'gac_hub_url',
				'gac_invalid_hub_url',
				__( 'Hub URL must use https (http is only allowed for localhost).', 'govdata-ads-client' ),
				'error'
			);
			$existing = (string) get_option( 'gac_hub_url', Payload::DEFAULT_HUB_URL );
			return Payload::validate_hub_url( $existing ) ?: Payload::DEFAULT_HUB_URL;
		}

		return $valid;
	}

	public function sanitize_api_key( mixed $value ): string {
		// Ensure the option row exists with autoload disabled before WordPress writes it.
		if ( false === get_option( 'gac_api_key', false ) ) {
			add_option( 'gac_api_key', '', '', false );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by options.php.
		if ( ! empty( $_POST['gac_clear_api_key'] ) ) {
			return '';
		}

		$clean = sanitize_text_field( trim( (string) $value ) );
		if ( '' === $clean ) {
			return (string) get_option( 'gac_api_key', '' );
		}

		return $clean;
	}

	/**
	 * @return string[]
	 */
	public function sanitize_slug_list( mixed $value ): array {
		return Eligibility::parse_slug_list( $value );
	}

	public function field_hub_url(): void {
		$val = (string) get_option( 'gac_hub_url', Payload::DEFAULT_HUB_URL );
		printf(
			'<input type="url" name="gac_hub_url" class="regular-text" value="%s" placeholder="%s">',
			esc_attr( $val ),
			esc_attr( Payload::DEFAULT_HUB_URL )
		);
		echo '<p class="description">' . esc_html__( 'Base URL of the GovData Ad Services hub. Must use https.', 'govdata-ads-client' ) . '</p>';
	}

	public function field_api_key(): void {
		$has_key = '' !== (string) get_option( 'gac_api_key', '' );
		if ( $has_key ) {
			echo '<p><strong>' . esc_html__( 'A key is saved.', 'govdata-ads-client' ) . '</strong></p>';
		}
		echo '<input type="password" name="gac_api_key" class="regular-text" value="" autocomplete="new-password" placeholder="' . esc_attr__( 'Enter a new partner key to replace', 'govdata-ads-client' ) . '">';
		echo '<p class="description">' . esc_html__( 'Partner key issued by the hub (starts with gak_). Leave blank to keep the saved key.', 'govdata-ads-client' ) . '</p>';
		if ( $has_key ) {
			echo '<p><label><input type="checkbox" name="gac_clear_api_key" value="1"> ' . esc_html__( 'Remove saved key', 'govdata-ads-client' ) . '</label></p>';
		}
	}

	public function field_excluded_categories(): void {
		$slugs = Eligibility::parse_slug_list( get_option( 'gac_excluded_categories', [] ) );
		printf(
			'<input type="text" name="gac_excluded_categories" class="regular-text" value="%s" placeholder="politics, elections">',
			esc_attr( implode( ', ', $slugs ) )
		);
		echo '<p class="description">' . esc_html__( 'Comma-separated category slugs where ads will not be shown.', 'govdata-ads-client' ) . '</p>';
	}

	public function field_excluded_tags(): void {
		$slugs = Eligibility::parse_slug_list( get_option( 'gac_excluded_tags', [] ) );
		printf(
			'<input type="text" name="gac_excluded_tags" class="regular-text" value="%s" placeholder="non-commercial, opinion">',
			esc_attr( implode( ', ', $slugs ) )
		);
		echo '<p class="description">' . esc_html__( 'Comma-separated tag slugs where ads will not be shown.', 'govdata-ads-client' ) . '</p>';
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice from redirect.
		$test_status = isset( $_GET['gac_test'] ) ? sanitize_key( (string) wp_unslash( $_GET['gac_test'] ) ) : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'GovData Ads Client Settings', 'govdata-ads-client' ); ?></h1>

			<?php $this->render_test_notice( $test_status ); ?>

			<form method="post" action="options.php">
				<?php
				settings_fields( 'gac_settings' );
				do_settings_sections( 'govdata-ads-client' );
				submit_button();
				?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Test connection', 'govdata-ads-client' ); ?></h2>
			<p><?php esc_html_e( 'Checks the saved hub URL, API key, and this site host against the hub.', 'govdata-ads-client' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'gac_test_connection' ); ?>
				<input type="hidden" name="action" value="gac_test_connection">
				<?php submit_button( __( 'Test connection', 'govdata-ads-client' ), 'secondary' ); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Placement', 'govdata-ads-client' ); ?></h2>
			<p><?php esc_html_e( 'Place ads using the shortcode or template action:', 'govdata-ads-client' ); ?></p>
			<p><code>[govdata_ad zone="global_footer"]</code></p>
			<p><code>&lt;?php do_action( 'gac_zone', 'global_footer' ); ?&gt;</code></p>
		</div>
		<?php
	}

	public function handle_test_connection(): void {
		check_admin_referer( 'gac_test_connection' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'govdata-ads-client' ) );
		}

		$status = Fetcher::instance()->test_connection();
		$url    = add_query_arg(
			[
				'page'     => 'govdata-ads-client',
				'gac_test' => $status,
			],
			admin_url( 'options-general.php' )
		);

		wp_safe_redirect( $url );
		exit;
	}

	private function render_test_notice( string $status ): void {
		if ( '' === $status ) {
			return;
		}

		$messages = [
			'ok'          => [ 'notice-success', __( 'Connected. The hub accepted your key and site host.', 'govdata-ads-client' ) ],
			'auth'        => [ 'notice-error', __( 'Key refused. Check that your partner API key is active and copied in full.', 'govdata-ads-client' ) ],
			'host'        => [ 'notice-error', __( 'Site host not allowed. Ask the hub administrator to add this site hostname to your partner key.', 'govdata-ads-client' ) ],
			'rate'        => [ 'notice-warning', __( 'Rate limited. Too many requests to the hub right now; try again in a minute.', 'govdata-ads-client' ) ],
			'unreachable' => [ 'notice-error', __( 'Unreachable. Could not reach the hub URL. Check the URL, saved key, and outbound HTTPS access.', 'govdata-ads-client' ) ],
		];

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		[ $class, $text ] = $messages[ $status ];
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $text )
		);
	}
}
