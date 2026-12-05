<?php
/**
 * Idempotently create or update the GovData Ad Services WooCommerce plan products.
 *
 * Usage:
 *   wp eval-file database/create-ad-products.php
 *   wp eval-file database/create-ad-products.php draft
 *
 * Matches existing products by _govads_plan meta so it is safe to re-run.
 * Never changes the store currency option or tax settings.
 *
 * @package GovAds
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( "Run this script with: wp eval-file database/create-ad-products.php [draft]\n" );
}

$log = static function ( string $message ): void {
	if ( class_exists( 'WP_CLI' ) ) {
		WP_CLI::log( $message );
	} else {
		echo $message . "\n";
	}
};

if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Product_Simple' ) ) {
	if ( class_exists( 'WP_CLI' ) ) {
		WP_CLI::error( 'WooCommerce is not active. Activate WooCommerce before running this script.' );
	}
	fwrite( STDERR, "WooCommerce is not active.\n" );
	exit( 1 );
}

$first_arg = ( isset( $args ) && is_array( $args ) && isset( $args[0] ) ) ? strtolower( trim( (string) $args[0] ) ) : '';
$status    = ( 'draft' === $first_arg ) ? 'draft' : 'publish';

// Ensure the ad-plans product category exists.
$cat_slug = 'ad-plans';
$term     = term_exists( $cat_slug, 'product_cat' );
if ( ! $term ) {
	$created_term = wp_insert_term(
		'Ad plans',
		'product_cat',
		[
			'slug'        => $cat_slug,
			'description' => 'Self-serve advertising plans for govdata.ca.',
		]
	);
	if ( is_wp_error( $created_term ) ) {
		if ( class_exists( 'WP_CLI' ) ) {
			WP_CLI::error( 'Could not create product category ad-plans: ' . $created_term->get_error_message() );
		}
		fwrite( STDERR, 'Could not create product category: ' . $created_term->get_error_message() . "\n" );
		exit( 1 );
	}
	$cat_id = (int) $created_term['term_id'];
	$log( sprintf( 'Created product category "Ad plans" (%s, term ID %d).', $cat_slug, $cat_id ) );
} else {
	$cat_id = (int) ( is_array( $term ) ? $term['term_id'] : $term );
	$log( sprintf( 'Found product category "Ad plans" (%s, term ID %d).', $cat_slug, $cat_id ) );
}

$plan_defs = [
	[
		'slug'              => 'starter',
		'name'              => 'Ad plan: Starter (30 days)',
		'price'             => '199',
		'impressions'       => 25000,
		'max_ads'           => 1,
		'zones'             => 'global_footer',
		'days'              => 30,
		'short_description' => 'One-time 30-day advertising run on govdata.ca. Includes up to 25,000 impressions, 1 active ad, and placement in the global footer zone. Prices in Canadian dollars.',
	],
	[
		'slug'              => 'growth',
		'name'              => 'Ad plan: Growth (30 days)',
		'price'             => '549',
		'impressions'       => 100000,
		'max_ads'           => 5,
		'zones'             => '',
		'days'              => 30,
		'short_description' => 'One-time 30-day advertising run on govdata.ca. Includes up to 100,000 impressions, up to 5 active ads, and placement across all ad zones. Prices in Canadian dollars.',
	],
];

$created_count = 0;
$updated_count = 0;

foreach ( $plan_defs as $def ) {
	$existing_ids = get_posts(
		[
			'post_type'      => 'product',
			'post_status'    => [ 'publish', 'draft', 'pending', 'private' ],
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_govads_plan',
			'meta_value'     => $def['slug'],
		]
	);

	$is_update = false;
	$product   = null;
	if ( ! empty( $existing_ids ) ) {
		$loaded = wc_get_product( (int) $existing_ids[0] );
		if ( $loaded instanceof WC_Product_Simple ) {
			$product   = $loaded;
			$is_update = true;
		}
	}

	if ( ! $product ) {
		$product = new WC_Product_Simple();
	}

	$product->set_name( $def['name'] );
	$product->set_status( $status );
	$product->set_catalog_visibility( 'hidden' );
	$product->set_regular_price( $def['price'] );
	$product->set_virtual( true );
	$product->set_downloadable( false );
	$product->set_sold_individually( true );
	$product->set_tax_status( 'taxable' );
	$product->set_tax_class( '' );
	$product->set_category_ids( [ $cat_id ] );
	$product->set_short_description( $def['short_description'] );

	$product->update_meta_data( '_govads_plan',        $def['slug'] );
	$product->update_meta_data( '_govads_impressions', $def['impressions'] );
	$product->update_meta_data( '_govads_max_ads',     $def['max_ads'] );
	$product->update_meta_data( '_govads_zones',       $def['zones'] );
	$product->update_meta_data( '_govads_days',        $def['days'] );

	$product_id = $product->save();

	if ( $is_update ) {
		$updated_count++;
		$action = 'Updated';
	} else {
		$created_count++;
		$action = 'Created';
	}

	$log(
		sprintf(
			'%s product #%d: %s (slug=%s, price=%s CAD, impressions=%d, max_ads=%d, zones=%s, days=%d, status=%s)',
			$action,
			$product_id,
			$def['name'],
			$def['slug'],
			$def['price'],
			$def['impressions'],
			$def['max_ads'],
			'' === $def['zones'] ? 'all' : $def['zones'],
			$def['days'],
			$status
		)
	);
}

$log(
	sprintf(
		'Summary: %d created, %d updated, status=%s.',
		$created_count,
		$updated_count,
		$status
	)
);
