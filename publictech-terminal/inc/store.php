<?php
/**
 * Data Store (WooCommerce) glue: digital-only tidy-ups, the store policy link, and the store stylesheet.
 *
 * Everything the staff change day to day (products, prices, orders, downloads) is a normal WooCommerce setting.
 * This file only removes what a digital-only store does not need and adds the policy line.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

/** True on any page that WooCommerce draws: shop, product, category, cart, checkout, account. */
function pt_store_is_store_page(): bool {
	if ( ! function_exists( 'is_woocommerce' ) ) {
		return false;
	}
	return is_woocommerce() || is_cart() || is_checkout() || is_account_page();
}

/** Address of the store policy page. */
function pt_store_policy_url(): string {
	return home_url( '/store-policy/' );
}

/** The refund line, with a link to the policy. Same words on every product and at checkout. */
function pt_store_policy_line(): string {
	return sprintf(
		/* translators: 1: email link, 2: policy link */
		esc_html__( 'All sales are final. We do not give refunds, but if anything is wrong with your file, tell us at %1$s and we will fix it and send you a corrected copy. Read the %2$s.', 'publictech-terminal' ),
		'<a href="mailto:alex@tbay.tk">alex@tbay.tk</a>',
		'<a href="' . esc_url( pt_store_policy_url() ) . '">' . esc_html__( 'store policy', 'publictech-terminal' ) . '</a>'
	);
}

add_action( 'wp_enqueue_scripts', static function () {
	if ( ! pt_store_is_store_page() && ! is_page( 'store-policy' ) ) {
		return;
	}
	wp_enqueue_style(
		'publictech-store',
		PUBLICTECH_TERMINAL_URL . 'assets/css/store.css',
		[ 'publictech-terminal-responsive' ],
		PUBLICTECH_TERMINAL_VERSION
	);
}, 20 );

// Stylesheets WooCommerce ships would fight the terminal look. Ours replaces them.
add_filter( 'woocommerce_enqueue_styles', static function ( array $styles ): array {
	unset( $styles['woocommerce-general'], $styles['woocommerce-layout'], $styles['woocommerce-smallscreen'] );
	return $styles;
} );

add_action( 'after_setup_theme', static function () {
	add_theme_support( 'woocommerce', [
		'thumbnail_image_width'         => 480,
		'single_image_width'            => 720,
		'product_grid'                  => [ 'default_columns' => 3, 'min_columns' => 1, 'max_columns' => 4 ],
	] );
}, 20 );

// Digital-only store: no reviews, no related products, no ordering menu, one copy per order.
add_filter( 'woocommerce_product_tabs', static function ( array $tabs ): array {
	unset( $tabs['reviews'], $tabs['additional_information'] );
	return $tabs;
}, 98 );
add_filter( 'woocommerce_is_sold_individually', '__return_true' );
add_action( 'wp', static function () {
	remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20 );
	remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_upsell_display', 15 );
	remove_action( 'woocommerce_before_shop_loop', 'woocommerce_catalog_ordering', 30 );
	remove_action( 'woocommerce_before_shop_loop', 'woocommerce_result_count', 20 );
} );
add_filter( 'woocommerce_cart_needs_shipping', '__return_false' );
add_filter( 'woocommerce_cart_needs_shipping_address', '__return_false' );
add_filter( 'woocommerce_enable_order_notes_field', '__return_false' );
add_filter( 'woocommerce_product_get_sku', '__return_empty_string' );
add_filter( 'wc_product_sku_enabled', '__return_false' );

// Checkout asks only what a digital sale needs: name, email, country.
add_filter( 'woocommerce_checkout_fields', static function ( array $fields ): array {
	foreach ( [ 'billing_company', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_postcode', 'billing_state', 'billing_phone' ] as $key ) {
		unset( $fields['billing'][ $key ] );
	}
	unset( $fields['shipping'] );
	return $fields;
} );

// My account: orders, downloads, details, log out. No shipping or billing address screens.
add_filter( 'woocommerce_account_menu_items', static function ( array $items ): array {
	unset( $items['edit-address'] );
	return $items;
} );

// Send buyers straight to the cart after they add a product.
add_filter( 'woocommerce_add_to_cart_redirect', static function () {
	return function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' );
} );

// The policy line on every product page, under the buy button.
add_action( 'woocommerce_single_product_summary', static function () {
	echo '<p class="pt-store-policy">' . pt_store_policy_line() . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built with escaped parts above.
}, 45 );

// And in the checkout terms line: link the store policy page.
add_filter( 'woocommerce_get_terms_and_conditions_checkbox_text', static function () {
	return sprintf(
		/* translators: %s: link to the store policy */
		__( 'I have read and agree to the %s. I understand that all sales are final.', 'publictech-terminal' ),
		'<a href="' . esc_url( pt_store_policy_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'store policy', 'publictech-terminal' ) . '</a>'
	);
} );


/** The store policy page reads like the site's docs pages. */
add_filter( 'body_class', static function ( array $classes ): array {
	if ( is_page( 'store-policy' ) ) {
		$classes[] = 'pt-store-doc';
	}
	return $classes;
} );

/** House style (no en dashes): "From $19.00" instead of "$19.00 – $39.00" for products with several prices. */
add_filter( 'woocommerce_format_price_range', static function ( $price, $from, $to ) {
	/* translators: %s: lowest price */
	return sprintf( esc_html__( 'From %s', 'publictech-terminal' ), is_numeric( $from ) ? wc_price( $from ) : $from );
}, 10, 3 );
