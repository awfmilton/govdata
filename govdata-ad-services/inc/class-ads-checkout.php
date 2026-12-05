<?php
/**
 * WooCommerce checkout integration for self-serve ad plans.
 *
 * Sells fixed-run ad plans in CAD without changing the store's USD currency
 * option or touching tax settings. Enforces review-before-payment, prevents
 * mixing ad plans with data store products in the same cart, activates paid
 * campaigns on order completion, and cancels them on refund or deletion.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Checkout {

	/** Product category slug that holds all ad plan products. */
	public const CATEGORY_SLUG = 'ad-plans';

	/** Active ad zones that a plan may grant (filtered against Policy::NC_ZONES). */
	public const AD_ZONES = [
		'dashboard_below_hero',
		'riding_report_sidebar',
		'entity_report_sidebar',
		'global_footer',
		'zz_test_zone',
	];

	private static ?self $instance = null;

	/** @var array<int,array<string,mixed>>|null */
	private static ?array $plans_cache = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_filter( 'woocommerce_currency',                    [ $this, 'filter_currency' ], 99 );
		// The store also sells in USD, so a bare "$" for CAD would be ambiguous.
		add_filter( 'woocommerce_currency_symbol', static fn( $symbol, $currency ) => 'CAD' === $currency ? 'CA$' : $symbol, 99, 2 );
		add_filter( 'woocommerce_add_to_cart_validation',      [ $this, 'validate_add_to_cart' ], 10, 3 );
		add_filter( 'woocommerce_add_cart_item_data',          [ $this, 'add_cart_item_data' ], 10, 2 );
		add_filter( 'woocommerce_get_item_data',               [ $this, 'display_cart_item_data' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'save_order_item_meta' ], 10, 4 );
		add_action( 'woocommerce_after_checkout_validation',   [ $this, 'validate_checkout' ], 10, 2 );

		add_action( 'woocommerce_order_status_processing',     [ $this, 'activate_order' ], 10, 1 );
		add_action( 'woocommerce_order_status_completed',      [ $this, 'activate_order' ], 10, 1 );

		add_action( 'woocommerce_order_status_refunded',       [ $this, 'stop_order' ], 10, 1 );
		add_action( 'woocommerce_order_status_cancelled',      [ $this, 'stop_order' ], 10, 1 );
		add_action( 'woocommerce_order_fully_refunded',        [ $this, 'stop_order' ], 10, 1 );
		add_action( 'woocommerce_before_trash_order',          [ $this, 'stop_order' ], 10, 1 );
		add_action( 'woocommerce_before_delete_order',         [ $this, 'stop_order' ], 10, 1 );

		add_action( 'rest_api_init',                           [ $this, 'register_routes' ] );
	}

	// ── Public API ────────────────────────────────────────────────────────────

	/**
	 * Return all published ad plans sorted by price ascending, cached per request.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function plans(): array {
		if ( null !== self::$plans_cache ) {
			return self::$plans_cache;
		}

		if ( ! function_exists( 'wc_get_products' ) ) {
			return [];
		}

		$products = wc_get_products(
			[
				'status'   => 'publish',
				'category' => [ self::CATEGORY_SLUG ],
				'limit'    => 50,
				'return'   => 'objects',
			]
		);

		$valid_zones = self::valid_zones();
		$plans       = [];

		foreach ( $products as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$slug = sanitize_key( (string) $product->get_meta( '_govads_plan', true ) );
			if ( '' === $slug ) {
				continue;
			}

			$plans[] = [
				'product_id'  => (int) $product->get_id(),
				'slug'        => $slug,
				'name'        => (string) $product->get_name(),
				'price'       => (float) $product->get_price(),
				'currency'    => 'CAD',
				'days'        => max( 1, (int) $product->get_meta( '_govads_days', true ) ),
				'impressions' => max( 0, (int) $product->get_meta( '_govads_impressions', true ) ),
				'max_ads'     => max( 0, (int) $product->get_meta( '_govads_max_ads', true ) ),
				'zones'       => self::parse_zones( (string) $product->get_meta( '_govads_zones', true ), $valid_zones ),
			];
		}

		usort( $plans, static fn( array $a, array $b ): int => $a['price'] <=> $b['price'] );

		self::$plans_cache = $plans;
		return self::$plans_cache;
	}

	/**
	 * Build the nonce-signed cart URL that attaches a campaign to a plan product.
	 */
	public static function cart_url( int $campaign_id, int $product_id ): string {
		$base = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' );

		return add_query_arg(
			[
				'add-to-cart'     => $product_id,
				'govads_campaign' => $campaign_id,
				'_govads_nonce'   => wp_create_nonce( 'govads_buy_' . $campaign_id ),
			],
			$base
		);
	}

	/**
	 * Whether a WooCommerce product is an ad plan product.
	 */
	public static function is_plan_product( int $product_id ): bool {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return false;
		}

		$slug = trim( (string) $product->get_meta( '_govads_plan', true ) );
		if ( '' === $slug ) {
			return false;
		}

		return has_term( self::CATEGORY_SLUG, 'product_cat', $product_id );
	}

	/**
	 * Validate whether a user may purchase a plan for the given campaign.
	 *
	 * Returns an empty string when eligible, or a plain-language error message.
	 */
	public static function campaign_purchase_error( int $user_id, int $campaign_id ): string {
		if ( $user_id <= 0 ) {
			return __( 'Please sign in to buy an ad plan.', 'govdata-ad-services' );
		}

		$campaign = get_post( $campaign_id );
		if ( ! $campaign || 'govads_campaign' !== $campaign->post_type || 'trash' === $campaign->post_status ) {
			return __( 'That campaign could not be found.', 'govdata-ad-services' );
		}

		if ( ! self::user_can_manage_campaign( $user_id, $campaign_id ) ) {
			return __( 'You do not have permission to buy a plan for this campaign.', 'govdata-ad-services' );
		}

		$paid_at = trim( (string) get_post_meta( $campaign_id, 'govads_campaign_paid_at', true ) );
		if ( '' !== $paid_at ) {
			return __( 'This campaign has already been paid for.', 'govdata-ad-services' );
		}

		$status = (string) ( get_post_meta( $campaign_id, 'govads_campaign_status', true ) ?: 'draft' );
		if ( 'draft' !== $status ) {
			return __( 'Only draft campaigns can be purchased.', 'govdata-ad-services' );
		}

		$approved_ads = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'     => 'govads_ad_campaign_id',
						'value'   => $campaign_id,
						'compare' => '=',
						'type'    => 'NUMERIC',
					],
					[
						'key'     => 'govads_ad_status',
						'value'   => 'approved',
						'compare' => '=',
					],
				],
				// phpcs:enable
			]
		);

		if ( empty( $approved_ads ) ) {
			return __( 'This campaign needs at least one approved ad before you can buy a plan.', 'govdata-ad-services' );
		}

		return '';
	}

	// ── Pure helpers ──────────────────────────────────────────────────────────

	/**
	 * Active ad zones allowed for plans (excludes Policy::NC_ZONES).
	 *
	 * @return string[]
	 */
	public static function valid_zones(): array {
		return array_values( array_diff( self::AD_ZONES, Policy::NC_ZONES ) );
	}

	/**
	 * Check whether adding a product conflicts with items already in the cart.
	 *
	 * Ad plans cannot be combined with any other item in the cart, and non-plan
	 * products cannot be added when the cart already holds a plan.
	 *
	 * @param int[] $cart_product_ids Product IDs currently in the cart.
	 * @param int   $adding_id        Product ID being added.
	 * @param int[] $plan_ids         Known ad plan product IDs.
	 * @return string '' when allowed, 'mixed' when blocked.
	 */
	public static function cart_conflict( array $cart_product_ids, int $adding_id, array $plan_ids ): string {
		if ( empty( $cart_product_ids ) ) {
			return '';
		}

		$plan_lookup = [];
		foreach ( $plan_ids as $pid ) {
			$plan_lookup[ (int) $pid ] = true;
		}

		if ( isset( $plan_lookup[ $adding_id ] ) ) {
			return 'mixed';
		}

		foreach ( $cart_product_ids as $cid ) {
			if ( isset( $plan_lookup[ (int) $cid ] ) ) {
				return 'mixed';
			}
		}

		return '';
	}

	/**
	 * Compute the start and end dates (Y-m-d) for a paid campaign flight.
	 *
	 * Start is the later of today and the requested start date (falling back to
	 * today when empty or invalid). End is start + days - 1.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function flight_dates( string $start_ymd, string $today_ymd, int $days ): array {
		$today_dt = self::parse_ymd( $today_ymd ) ?? new \DateTimeImmutable( 'today', new \DateTimeZone( 'UTC' ) );
		$start_dt = self::parse_ymd( $start_ymd );

		if ( null === $start_dt || $start_dt < $today_dt ) {
			$start_dt = $today_dt;
		}

		$span   = max( 1, $days ) - 1;
		$end_dt = $start_dt->modify( '+' . $span . ' days' );

		return [
			$start_dt->format( 'Y-m-d' ),
			$end_dt->format( 'Y-m-d' ),
		];
	}

	/**
	 * Parse a comma-separated list of zone slugs against an allowed list.
	 *
	 * Trims whitespace, lowercases in sanitize_key style, drops invalid and
	 * non-commercial zones, removes duplicates, and keeps original order.
	 *
	 * @param string   $csv   Comma-separated zone slugs.
	 * @param string[] $valid Allowed zone slugs.
	 * @return string[]
	 */
	public static function parse_zones( string $csv, array $valid ): array {
		$trimmed_csv = trim( $csv );
		if ( '' === $trimmed_csv ) {
			return [];
		}

		$allowed = [];
		foreach ( $valid as $v ) {
			if ( ! is_scalar( $v ) ) {
				continue;
			}
			$slug = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', trim( (string) $v ) ) );
			if ( '' !== $slug && ! Policy::is_nc_zone( $slug ) ) {
				$allowed[ $slug ] = true;
			}
		}

		$result = [];
		foreach ( explode( ',', $trimmed_csv ) as $part ) {
			$slug = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', trim( $part ) ) );
			if ( '' !== $slug && isset( $allowed[ $slug ] ) && ! in_array( $slug, $result, true ) ) {
				$result[] = $slug;
			}
		}

		return $result;
	}

	// ── WooCommerce hooks ─────────────────────────────────────────────────────

	/**
	 * Switch currency to CAD when the cart contains an ad plan or on a single plan page.
	 */
	public function filter_currency( string $currency ): string {
		static $in_filter = false;
		if ( $in_filter ) {
			return $currency;
		}

		$in_filter = true;
		try {
			if ( function_exists( 'is_product' ) && is_product() ) {
				$product_id = (int) get_queried_object_id();
				if ( $product_id > 0 && self::is_plan_product( $product_id ) ) {
					return 'CAD';
				}
			}

			if ( function_exists( 'WC' ) && WC()->cart && did_action( 'woocommerce_cart_loaded_from_session' ) ) {
				foreach ( WC()->cart->get_cart() as $item ) {
					$pid = (int) ( $item['product_id'] ?? 0 );
					if ( $pid > 0 && self::is_plan_product( $pid ) ) {
						return 'CAD';
					}
				}
			}
		} finally {
			$in_filter = false;
		}

		return $currency;
	}

	/**
	 * Block mixed carts and enforce signed portal URLs + campaign checks for plans.
	 */
	public function validate_add_to_cart( bool $passed, int $product_id, int $quantity ): bool {
		if ( ! $passed ) {
			return false;
		}

		$is_plan  = self::is_plan_product( $product_id );
		$cart_ids = [];
		$plan_ids = [];

		if ( $is_plan ) {
			$plan_ids[] = $product_id;
		}

		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				$cid = (int) ( $item['product_id'] ?? 0 );
				if ( $cid > 0 ) {
					$cart_ids[] = $cid;
					if ( self::is_plan_product( $cid ) ) {
						$plan_ids[] = $cid;
					}
				}
			}
		}

		if ( '' !== self::cart_conflict( $cart_ids, $product_id, $plan_ids ) ) {
			if ( $is_plan ) {
				wc_add_notice(
					__( 'Ad plans must be purchased on their own. Please finish or empty your cart first.', 'govdata-ad-services' ),
					'error'
				);
			} else {
				wc_add_notice(
					__( 'Your cart has an ad plan. Please finish or empty your cart before adding other products.', 'govdata-ad-services' ),
					'error'
				);
			}
			return false;
		}

		if ( ! $is_plan ) {
			return true;
		}

		if ( ! is_user_logged_in() ) {
			wc_add_notice( __( 'Please sign in to buy an ad plan.', 'govdata-ad-services' ), 'error' );
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$campaign_id = isset( $_REQUEST['govads_campaign'] ) ? absint( wp_unslash( $_REQUEST['govads_campaign'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce = isset( $_REQUEST['_govads_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_govads_nonce'] ) ) : '';

		if ( $campaign_id <= 0 || '' === $nonce || ! wp_verify_nonce( $nonce, 'govads_buy_' . $campaign_id ) ) {
			wc_add_notice(
				__( 'Please start your ad plan purchase from the advertiser portal.', 'govdata-ad-services' ),
				'error'
			);
			return false;
		}

		$error = self::campaign_purchase_error( get_current_user_id(), $campaign_id );
		if ( '' !== $error ) {
			wc_add_notice( $error, 'error' );
			return false;
		}

		return true;
	}

	/**
	 * Attach the campaign ID to the cart item for ad plan products.
	 *
	 * @param array<string,mixed> $cart_item_data Existing cart item data.
	 * @param int                 $product_id     Product ID being added.
	 * @return array<string,mixed>
	 */
	public function add_cart_item_data( array $cart_item_data, int $product_id ): array {
		if ( ! self::is_plan_product( $product_id ) ) {
			return $cart_item_data;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$campaign_id = isset( $_REQUEST['govads_campaign'] ) ? absint( wp_unslash( $_REQUEST['govads_campaign'] ) ) : 0;
		if ( $campaign_id > 0 ) {
			$cart_item_data['govads_campaign_id'] = $campaign_id;
		}

		return $cart_item_data;
	}

	/**
	 * Show the linked campaign name on the cart and checkout line item.
	 *
	 * @param array<int,array<string,string>> $item_data Existing display rows.
	 * @param array<string,mixed>             $cart_item Cart item array.
	 * @return array<int,array<string,string>>
	 */
	public function display_cart_item_data( array $item_data, array $cart_item ): array {
		if ( empty( $cart_item['govads_campaign_id'] ) ) {
			return $item_data;
		}

		$campaign_id = (int) $cart_item['govads_campaign_id'];
		$title       = get_the_title( $campaign_id );

		$item_data[] = [
			'key'   => __( 'Campaign', 'govdata-ad-services' ),
			'value' => $title ? $title : sprintf(
				/* translators: %d: campaign ID */
				__( 'Campaign #%d', 'govdata-ad-services' ),
				$campaign_id
			),
		];

		return $item_data;
	}

	/**
	 * Persist the campaign ID onto the WooCommerce order line item.
	 *
	 * @param \WC_Order_Item_Product $item          Order line item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array<string,mixed>    $values        Cart item values.
	 * @param \WC_Order              $order         Order object.
	 */
	public function save_order_item_meta( $item, string $cart_item_key, array $values, $order ): void {
		if ( ! empty( $values['govads_campaign_id'] ) ) {
			$item->add_meta_data( '_govads_campaign_id', (int) $values['govads_campaign_id'], true );
		}
	}

	/**
	 * Re-validate every ad plan line at checkout submission time.
	 *
	 * @param array<string,mixed> $data   Posted checkout data.
	 * @param \WP_Error           $errors Checkout error bag.
	 */
	public function validate_checkout( array $data, \WP_Error $errors ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$user_id = get_current_user_id();

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product_id = (int) ( $cart_item['product_id'] ?? 0 );
			if ( ! self::is_plan_product( $product_id ) ) {
				continue;
			}

			$campaign_id = (int) ( $cart_item['govads_campaign_id'] ?? 0 );
			if ( $campaign_id <= 0 ) {
				$errors->add(
					'govads_missing_campaign',
					__( 'Your ad plan is missing a campaign. Please start again from the advertiser portal.', 'govdata-ad-services' )
				);
				continue;
			}

			$error = self::campaign_purchase_error( $user_id, $campaign_id );
			if ( '' !== $error ) {
				$errors->add( 'govads_campaign_invalid', $error );
			}
		}
	}

	/**
	 * Activate paid ad campaigns for a processing or completed order (HPOS-safe).
	 */
	public function activate_order( int $order_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$customer_id = (int) $order->get_customer_id();
		$valid_zones = self::valid_zones();
		$flushed     = false;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$campaign_id = (int) $item->get_meta( '_govads_campaign_id', true );
			if ( $campaign_id <= 0 ) {
				continue;
			}

			$product_id = (int) $item->get_product_id();
			if ( ! self::is_plan_product( $product_id ) ) {
				continue;
			}

			$campaign = get_post( $campaign_id );
			if ( ! $campaign || 'govads_campaign' !== $campaign->post_type ) {
				$order->add_order_note(
					sprintf(
						/* translators: %d: campaign ID */
						__( 'Ad campaign %d was not found and could not be activated.', 'govdata-ad-services' ),
						$campaign_id
					)
				);
				continue;
			}

			if ( $customer_id <= 0 || $customer_id !== (int) $campaign->post_author ) {
				$order->add_order_note(
					sprintf(
						/* translators: %d: campaign ID */
						__( 'Skipped activating ad campaign %d because the order customer does not own the campaign.', 'govdata-ad-services' ),
						$campaign_id
					)
				);
				continue;
			}

			$existing_order_id = (int) get_post_meta( $campaign_id, 'govads_campaign_order_id', true );
			if ( $existing_order_id === $order_id ) {
				continue;
			}
			if ( $existing_order_id > 0 ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: campaign ID, 2: existing order ID */
						__( 'Skipped activating ad campaign %1$d because it is already linked to order #%2$d.', 'govdata-ad-services' ),
						$campaign_id,
						$existing_order_id
					)
				);
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}

			$plan_slug   = sanitize_key( (string) $product->get_meta( '_govads_plan', true ) );
			$impressions = max( 0, (int) $product->get_meta( '_govads_impressions', true ) );
			$max_ads     = max( 0, (int) $product->get_meta( '_govads_max_ads', true ) );
			$zones       = self::parse_zones( (string) $product->get_meta( '_govads_zones', true ), $valid_zones );
			$days        = max( 1, (int) $product->get_meta( '_govads_days', true ) );

			$current_start = (string) get_post_meta( $campaign_id, 'govads_campaign_start_date', true );
			$today_ymd     = wp_date( 'Y-m-d' );
			[ $start_ymd, $end_ymd ] = self::flight_dates( $current_start, $today_ymd, $days );

			update_post_meta( $campaign_id, 'govads_campaign_order_id',       $order_id );
			update_post_meta( $campaign_id, 'govads_campaign_paid_at',        current_time( 'mysql', true ) );
			update_post_meta( $campaign_id, 'govads_campaign_plan',           $plan_slug );
			update_post_meta( $campaign_id, 'govads_campaign_impression_cap', $impressions );
			update_post_meta( $campaign_id, 'govads_campaign_max_ads',        $max_ads );
			update_post_meta( $campaign_id, 'govads_campaign_zones',          $zones );
			update_post_meta( $campaign_id, 'govads_campaign_status',         'active' );
			update_post_meta( $campaign_id, 'govads_campaign_start_date',     $start_ymd );
			update_post_meta( $campaign_id, 'govads_campaign_end_date',       $end_ymd );

			$order->add_order_note(
				sprintf(
					/* translators: 1: campaign ID, 2: start date, 3: end date */
					__( 'Ad campaign %1$d is active from %2$s to %3$s.', 'govdata-ad-services' ),
					$campaign_id,
					$start_ymd,
					$end_ymd
				)
			);

			$flushed = true;
		}

		if ( $flushed ) {
			Renderer::instance()->flush_pools();
		}
	}

	/**
	 * Cancel campaigns linked to a refunded, cancelled, trashed, or deleted order.
	 */
	public function stop_order( int $order_id ): void {
		if ( $order_id <= 0 ) {
			return;
		}

		$campaign_ids = get_posts(
			[
				'post_type'      => 'govads_campaign',
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_key'       => 'govads_campaign_order_id',
				'meta_value'     => (string) $order_id,
				// phpcs:enable
			]
		);

		if ( empty( $campaign_ids ) ) {
			return;
		}

		$now     = current_time( 'mysql', true );
		$order   = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		$flushed = false;

		foreach ( $campaign_ids as $campaign_id ) {
			$campaign_id = (int) $campaign_id;
			$current     = (string) get_post_meta( $campaign_id, 'govads_campaign_status', true );
			if ( 'cancelled' === $current && '' !== (string) get_post_meta( $campaign_id, 'govads_campaign_stopped_at', true ) ) {
				continue;
			}

			update_post_meta( $campaign_id, 'govads_campaign_status',     'cancelled' );
			update_post_meta( $campaign_id, 'govads_campaign_stopped_at', $now );

			if ( $order instanceof \WC_Order ) {
				$order->add_order_note(
					sprintf(
						/* translators: %d: campaign ID */
						__( 'Ad campaign %d was cancelled because the order was refunded, cancelled, or removed.', 'govdata-ad-services' ),
						$campaign_id
					)
				);
			}

			$flushed = true;
		}

		if ( $flushed ) {
			Renderer::instance()->flush_pools();
		}
	}

	// ── REST API ──────────────────────────────────────────────────────────────

	public function register_routes(): void {
		$perm = static fn(): bool => current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' );

		register_rest_route(
			GOVADS_REST_NS,
			'/me/plans',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $perm,
				'callback'            => [ $this, 'rest_get_plans' ],
			]
		);

		register_rest_route(
			GOVADS_REST_NS,
			'/me/campaigns/(?P<id>\d+)/checkout',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => $perm,
				'callback'            => [ $this, 'rest_create_checkout' ],
				'args'                => [
					'id'         => [
						'type'     => 'integer',
						'required' => true,
					],
					'product_id' => [
						'type'     => 'integer',
						'required' => true,
					],
				],
			]
		);
	}

	public function rest_get_plans(): \WP_REST_Response {
		return new \WP_REST_Response( self::plans(), 200 );
	}

	public function rest_create_checkout( \WP_REST_Request $req ): \WP_REST_Response {
		$campaign_id = (int) $req->get_param( 'id' );
		$product_id  = (int) $req->get_param( 'product_id' );
		$user_id     = get_current_user_id();

		if ( ! self::user_can_manage_campaign( $user_id, $campaign_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		if ( ! self::is_plan_product( $product_id ) || 'publish' !== get_post_status( $product_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_a_plan' ], 400 );
		}

		$error = self::campaign_purchase_error( $user_id, $campaign_id );
		if ( '' !== $error ) {
			return new \WP_REST_Response(
				[
					'error'   => 'cannot_buy',
					'message' => $error,
				],
				400
			);
		}

		return new \WP_REST_Response(
			[
				'url' => self::cart_url( $campaign_id, $product_id ),
			],
			200
		);
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	private static function user_can_manage_campaign( int $user_id, int $campaign_id ): bool {
		if ( class_exists( __NAMESPACE__ . '\\Access' ) && method_exists( __NAMESPACE__ . '\\Access', 'user_can_manage_campaign' ) ) {
			return Access::user_can_manage_campaign( $user_id, $campaign_id );
		}

		$campaign = get_post( $campaign_id );
		if ( ! $campaign || 'govads_campaign' !== $campaign->post_type || 'trash' === $campaign->post_status ) {
			return false;
		}

		return (int) $campaign->post_author === $user_id || user_can( $user_id, 'edit_others_posts' );
	}

	private static function parse_ymd( string $ymd ): ?\DateTimeImmutable {
		$trimmed = trim( $ymd );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $trimmed ) ) {
			return null;
		}

		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $trimmed, new \DateTimeZone( 'UTC' ) );
		if ( false === $dt || $dt->format( 'Y-m-d' ) !== $trimmed ) {
			return null;
		}

		return $dt;
	}
}
