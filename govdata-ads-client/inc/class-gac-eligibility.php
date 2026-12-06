<?php
/**
 * Page eligibility rules and per-post "No ads" meta box.
 *
 * Partners can suppress ads on non-commercial or political pages using the
 * post meta box, excluded categories/tags in Settings, or the
 * gac_page_allows_ads filter.
 *
 * @package GovAdsClient
 */

namespace GovAdsClient;

defined( 'ABSPATH' ) || exit;

final class Eligibility {

	public const META_KEY = '_gac_no_ads';

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'add_meta_boxes', [ $this, 'register_meta_box' ] );
		add_action( 'save_post', [ $this, 'save_meta_box' ] );
	}

	/**
	 * Pure eligibility decision from plain page facts.
	 *
	 * Expected keys: is_admin, is_feed, is_preview, is_404, is_search,
	 * no_ads_meta, in_excluded_term. Any truthy value refuses ads.
	 *
	 * @param array<string,mixed> $facts Plain boolean facts about the request.
	 */
	public static function decide( array $facts ): bool {
		$refusals = [
			'is_admin',
			'is_feed',
			'is_preview',
			'is_404',
			'is_search',
			'no_ads_meta',
			'in_excluded_term',
		];

		foreach ( $refusals as $key ) {
			if ( ! empty( $facts[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * WordPress wrapper that gathers page facts, runs decide(), and applies
	 * the gac_page_allows_ads filter last.
	 */
	public static function page_allows_ads(): bool {
		$excluded_cats = self::parse_slug_list( get_option( 'gac_excluded_categories', [] ) );
		$excluded_tags = self::parse_slug_list( get_option( 'gac_excluded_tags', [] ) );

		$no_ads_meta      = false;
		$in_excluded_term = false;

		if ( is_singular() ) {
			$post_id = (int) get_queried_object_id();
			if ( $post_id > 0 ) {
				$no_ads_meta = '1' === (string) get_post_meta( $post_id, self::META_KEY, true );
				if ( ! empty( $excluded_cats ) && has_term( $excluded_cats, 'category', $post_id ) ) {
					$in_excluded_term = true;
				}
				if ( ! $in_excluded_term && ! empty( $excluded_tags ) && has_term( $excluded_tags, 'post_tag', $post_id ) ) {
					$in_excluded_term = true;
				}
			}
		} else {
			if ( ! empty( $excluded_cats ) && is_category( $excluded_cats ) ) {
				$in_excluded_term = true;
			}
			if ( ! $in_excluded_term && ! empty( $excluded_tags ) && is_tag( $excluded_tags ) ) {
				$in_excluded_term = true;
			}
		}

		$facts = [
			'is_admin'         => is_admin(),
			'is_feed'          => is_feed(),
			'is_preview'       => is_preview(),
			'is_404'           => is_404(),
			'is_search'        => is_search(),
			'no_ads_meta'      => $no_ads_meta,
			'in_excluded_term' => $in_excluded_term,
		];

		$allowed = self::decide( $facts );

		/**
		 * Filter whether GovData ads may render on the current page.
		 *
		 * @param bool                $allowed Result of built-in eligibility checks.
		 * @param array<string,bool>  $facts   Facts evaluated for this request.
		 */
		return (bool) apply_filters( 'gac_page_allows_ads', $allowed, $facts );
	}

	/**
	 * Normalize a stored slug list (array or comma-separated string).
	 *
	 * @param mixed $raw Option value.
	 * @return string[]
	 */
	public static function parse_slug_list( mixed $raw ): array {
		if ( is_string( $raw ) ) {
			$items = explode( ',', $raw );
		} elseif ( is_array( $raw ) ) {
			$items = $raw;
		} else {
			return [];
		}

		$slugs = [];
		foreach ( $items as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$slug = sanitize_key( trim( (string) $item ) );
			if ( '' !== $slug ) {
				$slugs[] = $slug;
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	public function register_meta_box(): void {
		$post_types = get_post_types( [ 'public' => true ], 'names' );
		unset( $post_types['attachment'] );

		foreach ( $post_types as $post_type ) {
			add_meta_box(
				'gac_no_ads_box',
				__( 'GovData Ads', 'govdata-ads-client' ),
				[ $this, 'render_meta_box' ],
				$post_type,
				'side',
				'default'
			);
		}
	}

	public function render_meta_box( \WP_Post $post ): void {
		$checked = '1' === (string) get_post_meta( $post->ID, self::META_KEY, true );
		wp_nonce_field( 'gac_no_ads_save', 'gac_no_ads_nonce' );
		?>
		<label for="gac_no_ads_field">
			<input type="checkbox" id="gac_no_ads_field" name="gac_no_ads" value="1" <?php checked( $checked ); ?>>
			<?php esc_html_e( 'No ads on this page (non-commercial or political content)', 'govdata-ads-client' ); ?>
		</label>
		<?php
	}

	public function save_meta_box( int $post_id ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['gac_no_ads_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( (string) $_POST['gac_no_ads_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'gac_no_ads_save' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! empty( $_POST['gac_no_ads'] ) ) {
			update_post_meta( $post_id, self::META_KEY, '1' );
		} else {
			delete_post_meta( $post_id, self::META_KEY );
		}
	}
}
