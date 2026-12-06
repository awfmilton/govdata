<?php
/**
 * Ad selection, token generation, and HTML rendering.
 *
 * Handles zone lookup (5-minute transient), ad pool selection (60-second
 * transient for weighted-random pool), delivery and contextual targeting
 * enforcement, sponsored-chart serving, and HMAC impression token generation.
 * The PHP layer only renders the placeholder div; the JS loader fills it
 * asynchronously after page load, preventing any render-blocking.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	/** Height in pixels reserved above the creative for the external Sponsored bar. */
	public const LABEL_H = 22;

	/** Standard IAB sizes [width, height]. */
	public const SIZES = [
		'300x250' => [ 300, 250 ],
		'728x90'  => [ 728,  90 ],
		'160x600' => [ 160, 600 ],
		'300x600' => [ 300, 600 ],
		'970x90'  => [ 970,  90 ],
		'320x50'  => [ 320,  50 ],
		'336x280' => [ 336, 280 ],
		'250x250' => [ 250, 250 ],
		'120x600' => [ 120, 600 ],
	];

	private static ?self $instance = null;

	/** @var array<string,string> Per-request cache of campaign decisions keyed by campaign_id:zone_slug:ctx_hash. */
	private array $decision_cache = [];

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {}

	/**
	 * Echo the layout-reserved placeholder div for a zone.
	 * Called by do_action('govads_zone', $slug). No-op if zone does not exist
	 * or is retired for non-commercial pages.
	 */
	public function render_zone( string $zone_slug ): void {
		if ( Policy::is_nc_zone( $zone_slug ) ) {
			return;
		}

		$zone = $this->get_zone( $zone_slug );
		if ( ! $zone ) {
			return;
		}

		$ctx      = class_exists( __NAMESPACE__ . '\\Context' ) ? Context::current() : [];
		$ctx_json = (string) wp_json_encode( $ctx );
		$ctx_sig  = ( '' !== GOVADS_HMAC_KEY && class_exists( __NAMESPACE__ . '\\Context' ) )
			? Context::sign( $ctx, GOVADS_HMAC_KEY )
			: '';

		$extra_attrs = (array) apply_filters( 'govads_slot_attrs', [], $zone_slug );
		$extra_html  = '';
		foreach ( $extra_attrs as $k => $v ) {
			$key = sanitize_key( (string) $k );
			if ( '' === $key || ! is_scalar( $v ) ) {
				continue;
			}
			$extra_html .= sprintf( ' data-%s="%s"', $key, esc_attr( (string) $v ) );
		}

		if ( 'chart_sponsor' === $zone_slug ) {
			printf(
				'<div class="govads-slot" role="region" aria-label="%s" data-zone="%s" data-zone-id="%d" data-ctx="%s" data-ctx-sig="%s"%s style="max-width:100%%;height:auto;">%s</div>' . "\n",
				esc_attr__( 'Advertisement', 'govdata-ad-services' ),
				esc_attr( $zone_slug ),
				(int) $zone['id'],
				esc_attr( $ctx_json ),
				esc_attr( $ctx_sig ),
				$extra_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				$this->noscript_fallback( $zone_slug ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			);
			return;
		}

		$primary_size = $zone['sizes'][0] ?? '300x250';
		$dims         = self::SIZES[ $primary_size ] ?? [ 300, 250 ];
		$w            = (int) $dims[0];
		$h            = (int) $dims[1];
		$total_h      = $h + self::LABEL_H;

		printf(
			'<div class="govads-slot" role="region" aria-label="%s" data-zone="%s" data-zone-id="%d" data-w="%d" data-h="%d" data-ctx="%s" data-ctx-sig="%s"%s style="width:%dpx;max-width:100%%;height:%dpx;">%s</div>' . "\n",
			esc_attr__( 'Advertisement', 'govdata-ad-services' ),
			esc_attr( $zone_slug ),
			(int) $zone['id'],
			$w,
			$h,
			esc_attr( $ctx_json ),
			esc_attr( $ctx_sig ),
			$extra_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$w,
			$total_h,
			$this->noscript_fallback( $zone_slug ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	/**
	 * Select an ad for the given zone and return its REST payload.
	 * Returns null if the zone is unknown, retired, restricted, or no eligible ads exist.
	 *
	 * @param string              $zone_slug Zone slug.
	 * @param string              $site_key  Partner site key hash, or '' for own site.
	 * @param array<string,mixed> $ctx       Verified page context (empty when unverified).
	 * @param int                 $chart_id  User-chart post ID for chart_sponsor zone.
	 * @return array<string,mixed>|null
	 */
	public function select_for_zone( string $zone_slug, string $site_key = '', array $ctx = [], int $chart_id = 0 ): array|null {
		if ( Policy::is_nc_zone( $zone_slug ) ) {
			return null;
		}

		$test_only = (bool) apply_filters( 'govads_serve_test_only', 'zz_test_zone' === $zone_slug, $zone_slug );
		// A partner marked as a test partner (flag set only by staff tooling) may also receive the test zone.
		$test_partner = false;
		if ( $test_only && str_starts_with( $site_key, 'p_' ) && class_exists( __NAMESPACE__ . '\\Auth' ) ) {
			$partner      = Auth::instance()->partner( substr( $site_key, 2 ) );
			$test_partner = ! empty( $partner['test'] );
		}
		if ( $test_only && ! $test_partner && ! current_user_can( 'edit_others_posts' ) && ! current_user_can( 'govads_submit_ads' ) ) {
			return null;
		}

		$zone = $this->get_zone( $zone_slug );
		if ( ! $zone ) {
			return null;
		}

		$norm_ctx = class_exists( __NAMESPACE__ . '\\Context' ) ? Context::normalize( $ctx ) : [];
		$ctx_hash = md5( (string) wp_json_encode( $norm_ctx ) );

		if ( 'chart_sponsor' === $zone_slug ) {
			return $this->select_sponsored_chart( $zone, $site_key, $norm_ctx, $ctx_hash, $chart_id );
		}

		$pool = $this->get_ad_pool( $zone['id'], $zone['sizes'] );
		if ( empty( $pool ) ) {
			return null;
		}

		$now      = time();
		$eligible = [];
		foreach ( $pool as $entry ) {
			if ( ! is_array( $entry ) || count( $entry ) < 2 ) {
				continue;
			}
			$cid = (int) $entry[1];
			if ( '' === $this->campaign_decision_for( $cid, $zone_slug, $norm_ctx, $ctx_hash, $now ) ) {
				$eligible[] = $entry;
			}
		}

		if ( empty( $eligible ) ) {
			return null;
		}

		$picked = $eligible[ array_rand( $eligible ) ];
		$ad_id  = (int) $picked[0];
		$ad     = get_post( $ad_id );
		if ( ! $ad ) {
			return null;
		}

		$meta        = get_post_meta( $ad_id );
		$size        = (string) ( $meta['govads_ad_size'][0] ?? '300x250' );
		$dims        = self::SIZES[ $size ] ?? [ 300, 250 ];
		$ad_type     = (string) ( $meta['govads_ad_type'][0] ?? 'image' );
		$campaign_id = (int) ( $meta['govads_ad_campaign_id'][0] ?? 0 );

		if ( 'sponsored_chart' === $ad_type ) {
			return null;
		}
		if ( 'html5' === $ad_type && ! Policy::html5_enabled() ) {
			return null;
		}

		$image_id  = (int) ( $meta['govads_ad_image_id'][0] ?? 0 );
		$image_url = $this->local_attachment_url( $image_id );
		if ( 'image' === $ad_type && '' === $image_url ) {
			return null;
		}

		return [
			'ad_id'            => $ad_id,
			'zone_id'          => $zone['id'],
			'campaign_id'      => $campaign_id,
			'size'             => $size,
			'width'            => $dims[0],
			'height'           => $dims[1],
			'label_h'          => self::LABEL_H,
			'type'             => $ad_type,
			// Raw values: JSON is not HTML. The loader escapes every value it inserts.
			'image_url'        => esc_url_raw( $image_url ),
			'alt'              => sanitize_text_field( (string) ( $meta['govads_ad_alt'][0] ?? '' ) ),
			'html'             => ( 'html5' === $ad_type && Policy::html5_enabled() )
				? wp_kses_post( (string) ( $meta['govads_ad_html'][0] ?? '' ) )
				: null,
			'target_url'       => esc_url_raw( (string) ( $meta['govads_ad_target_url'][0] ?? '' ) ),
			'impression_token' => $this->generate_token( $ad_id, $zone['id'], $site_key ),
		];
	}

	/**
	 * Generate a time-limited HMAC impression token.
	 * Payload: base64(ad_id:zone_id:timestamp:site_key:hmac).
	 *
	 * The site key hash is baked into the token so /track can attribute the
	 * event cryptographically: partner pages never see the raw API key.
	 */
	public function generate_token( int $ad_id, int $zone_id, string $site_key = '' ): string {
		$ts      = time();
		$payload = "$ad_id:$zone_id:$ts:$site_key";
		$sig     = hash_hmac( 'sha256', $payload, GOVADS_HMAC_KEY );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( "$payload:$sig" );
	}

	/**
	 * Verify an impression token and return the site key hash it was issued
	 * for ('' = our own site), or false when the token is invalid/expired.
	 *
	 * The validity window is filterable: partner sites embed the token at
	 * page-render time, so it must survive lazy slots scrolled into view
	 * long after load. Own-site tokens are single-use per event type (Tracker::single_use_key); partner
	 * tokens are bounded by session dedup + IP rate limits.
	 */
	public function verify_token( string $token, int $ad_id, int $zone_id ): string|false {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$decoded = base64_decode( $token, true );
		if ( false === $decoded ) {
			return false;
		}
		$parts = explode( ':', $decoded, 5 );
		if ( 5 !== count( $parts ) ) {
			return false;
		}
		[ $t_ad, $t_zone, $ts, $site_key, $sig ] = $parts;
		if ( (int) $t_ad !== $ad_id || (int) $t_zone !== $zone_id ) {
			return false;
		}
		$ttl = (int) apply_filters( 'govads_token_ttl', HOUR_IN_SECONDS );
		if ( abs( time() - (int) $ts ) > $ttl ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', "$t_ad:$t_zone:$ts:$site_key", GOVADS_HMAC_KEY );
		return hash_equals( $expected, $sig ) ? $site_key : false;
	}

	/** Delete the ad-pool transients for all published zones (status changes). */
	public function flush_pools(): void {
		$zone_ids = get_posts(
			[
				'post_type'      => 'govads_zone',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			]
		);
		foreach ( $zone_ids as $zid ) {
			delete_transient( 'govads_pool_' . $zid );
			delete_transient( 'govads_pool_' . $zid . '_h5' );
			delete_transient( 'govads_pool_v2_' . $zid );
			delete_transient( 'govads_pool_v2_' . $zid . '_h5' );
			delete_transient( 'govads_pool_v2_' . $zid . '_sc' );
		}
	}

	// Private helpers.

	/**
	 * Evaluate campaign delivery and contextual targeting, cached per request
	 * by campaign, zone, and context hash.
	 *
	 * @param array<string,string[]> $norm_ctx Verified, normalized page context.
	 */
	private function campaign_decision_for( int $cid, string $zone_slug, array $norm_ctx, string $ctx_hash, int $now ): string {
		$key = $cid . ':' . $zone_slug . ':' . $ctx_hash;
		if ( array_key_exists( $key, $this->decision_cache ) ) {
			return $this->decision_cache[ $key ];
		}

		$state    = Delivery::campaign_state( $cid );
		$served   = Delivery::served( $cid );
		$decision = Delivery::campaign_decision( $state, $served, $now, $zone_slug );

		if ( '' === $decision && class_exists( __NAMESPACE__ . '\\Context' ) && ! Context::matches( $state['targets'], $norm_ctx ) ) {
			$decision = 'target_mismatch';
		}

		$this->decision_cache[ $key ] = $decision;
		return $decision;
	}

	/**
	 * Select a sponsored_chart ad for the chart_sponsor zone.
	 *
	 * @param array<string,mixed>    $zone     Zone array.
	 * @param string                 $site_key Site key hash.
	 * @param array<string,string[]> $norm_ctx Verified, normalized context.
	 * @param string                 $ctx_hash Context cache key hash.
	 * @param int                    $chart_id Requested user-chart post ID.
	 * @return array<string,mixed>|null
	 */
	private function select_sponsored_chart( array $zone, string $site_key, array $norm_ctx, string $ctx_hash, int $chart_id ): array|null {
		if ( $chart_id <= 0 || ! class_exists( __NAMESPACE__ . '\\Sponsored' ) || ! method_exists( __NAMESPACE__ . '\\Sponsored', 'is_servable' ) ) {
			return null;
		}

		$pool = $this->get_sponsored_chart_pool( (int) $zone['id'] );
		if ( empty( $pool ) ) {
			return null;
		}

		$now            = time();
		$eligible       = [];
		$servable_cache = [];

		foreach ( $pool as $entry ) {
			if ( ! is_array( $entry ) || count( $entry ) < 3 ) {
				continue;
			}
			$ad_id       = (int) $entry[0];
			$cid         = (int) $entry[1];
			$ad_chart_id = (int) $entry[2];

			if ( $ad_chart_id !== $chart_id ) {
				continue;
			}
			if ( '' !== $this->campaign_decision_for( $cid, 'chart_sponsor', $norm_ctx, $ctx_hash, $now ) ) {
				continue;
			}
			if ( ! array_key_exists( $ad_id, $servable_cache ) ) {
				$servable_cache[ $ad_id ] = (bool) Sponsored::is_servable( $ad_id );
			}
			if ( ! $servable_cache[ $ad_id ] ) {
				continue;
			}
			$eligible[] = $entry;
		}

		if ( empty( $eligible ) ) {
			return null;
		}

		$picked = $eligible[ array_rand( $eligible ) ];
		$ad_id  = (int) $picked[0];
		$ad     = get_post( $ad_id );
		if ( ! $ad ) {
			return null;
		}

		$meta        = get_post_meta( $ad_id );
		$campaign_id = (int) ( $meta['govads_ad_campaign_id'][0] ?? 0 );

		return [
			'ad_id'            => $ad_id,
			'zone_id'          => (int) $zone['id'],
			'campaign_id'      => $campaign_id,
			'size'             => 'chart',
			'width'            => 0,
			'height'           => 0,
			'label_h'          => self::LABEL_H,
			'type'             => 'sponsored_chart',
			'chart_id'         => $chart_id,
			'sponsor_name'     => sanitize_text_field( (string) ( $meta['govads_ad_sponsor_name'][0] ?? '' ) ),
			'sponsor_text'     => sanitize_text_field( (string) ( $meta['govads_ad_sponsor_text'][0] ?? '' ) ),
			'target_url'       => esc_url_raw( (string) ( $meta['govads_ad_target_url'][0] ?? '' ) ),
			'impression_token' => $this->generate_token( $ad_id, (int) $zone['id'], $site_key ),
		];
	}

	/** Look up zone by slug. Cached 5 minutes. */
	private function get_zone( string $slug ): array|null {
		$cache_key = 'govads_zone_' . sanitize_key( $slug );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : null;
		}

		$posts = get_posts(
			[
				'post_type'      => 'govads_zone',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_key'       => 'govads_zone_slug',
				'meta_value'     => $slug,
				// phpcs:enable WordPress.DB.SlowDBQuery
			]
		);

		if ( empty( $posts ) ) {
			set_transient( $cache_key, false, 5 * MINUTE_IN_SECONDS );
			return null;
		}

		$zone_id = $posts[0]->ID;
		$sizes   = Policy::normalize_sizes( get_post_meta( $zone_id, 'govads_zone_sizes', true ) );
		$result  = [
			'id'        => $zone_id,
			'slug'      => $slug,
			'label'     => (string) ( get_post_meta( $zone_id, 'govads_zone_label', true ) ?: $slug ),
			'sizes'     => $sizes,
			'placement' => (string) ( get_post_meta( $zone_id, 'govads_zone_placement', true ) ?: 'sidebar' ),
		];

		set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Build a weighted pool of [ad_id, campaign_id] pairs for a display zone.
	 * Only approved non-sponsored-chart ads matching the zone size, attached to
	 * a paid active campaign owned by the same author, with a locally hosted
	 * image attachment, and within the campaign's max_ads limit are included.
	 * Cached 60 seconds.
	 *
	 * @param string[] $sizes Allowed IAB sizes for the zone, e.g. ['300x250'].
	 * @return array<int,array{0:int,1:int}>
	 */
	private function get_ad_pool( int $zone_id, array $sizes ): array {
		$allow_html5 = Policy::html5_enabled();
		$cache_key   = 'govads_pool_v2_' . $zone_id . ( $allow_html5 ? '_h5' : '' );
		$cached      = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$today = gmdate( 'Y-m-d' );

		$ads = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'     => 'govads_ad_status',
						'value'   => 'approved',
						'compare' => '=',
					],
					[
						'key'     => 'govads_ad_size',
						'value'   => array_values( array_filter( array_map( 'strval', $sizes ) ) ) ?: [ '300x250' ],
						'compare' => 'IN',
					],
					[
						'relation' => 'OR',
						[ 'key' => 'govads_ad_start_date', 'compare' => 'NOT EXISTS' ],
						[ 'key' => 'govads_ad_start_date', 'value' => '', 'compare' => '=' ],
						[ 'key' => 'govads_ad_start_date', 'value' => $today, 'compare' => '<=', 'type' => 'DATE' ],
					],
					[
						'relation' => 'OR',
						[ 'key' => 'govads_ad_end_date', 'compare' => 'NOT EXISTS' ],
						[ 'key' => 'govads_ad_end_date', 'value' => '', 'compare' => '=' ],
						[ 'key' => 'govads_ad_end_date', 'value' => $today, 'compare' => '>=', 'type' => 'DATE' ],
					],
				],
				// phpcs:enable WordPress.DB.SlowDBQuery
			]
		);

		$campaign_states  = [];
		$campaign_allowed = [];
		$pool             = [];

		foreach ( $ads as $ad ) {
			$type = (string) ( get_post_meta( $ad->ID, 'govads_ad_type', true ) ?: 'image' );
			if ( 'sponsored_chart' === $type ) {
				continue;
			}
			if ( ! $allow_html5 && 'html5' === $type ) {
				continue;
			}

			$campaign_id = (int) get_post_meta( $ad->ID, 'govads_ad_campaign_id', true );
			if ( $campaign_id <= 0 ) {
				continue;
			}

			if ( ! array_key_exists( $campaign_id, $campaign_states ) ) {
				$campaign_states[ $campaign_id ] = Delivery::campaign_state( $campaign_id );
			}
			$state = $campaign_states[ $campaign_id ];

			if ( $state['owner'] <= 0 || $state['owner'] !== (int) $ad->post_author ) {
				continue;
			}
			if ( 'active' !== $state['status'] || ! $state['paid'] ) {
				continue;
			}

			$image_id = (int) get_post_meta( $ad->ID, 'govads_ad_image_id', true );
			if ( '' === $this->local_attachment_url( $image_id ) ) {
				continue;
			}

			if ( $state['max_ads'] > 0 ) {
				if ( ! array_key_exists( $campaign_id, $campaign_allowed ) ) {
					$campaign_allowed[ $campaign_id ] = $this->allowed_campaign_ad_ids( $campaign_id, $state['max_ads'] );
				}
				if ( ! in_array( (int) $ad->ID, $campaign_allowed[ $campaign_id ], true ) ) {
					continue;
				}
			}

			$weight = max( 1, (int) get_post_meta( $ad->ID, 'govads_ad_weight', true ) );
			for ( $i = 0; $i < $weight; $i++ ) {
				$pool[] = [ (int) $ad->ID, $campaign_id ];
			}
		}

		set_transient( $cache_key, $pool, 60 );
		return $pool;
	}

	/**
	 * Build a weighted pool of [ad_id, campaign_id, chart_id] triples for chart_sponsor.
	 * Includes only approved sponsored_chart ads (size 'chart'), without requiring
	 * image attachments. Cached 60 seconds.
	 *
	 * @return array<int,array{0:int,1:int,2:int}>
	 */
	private function get_sponsored_chart_pool( int $zone_id ): array {
		$cache_key = 'govads_pool_v2_' . $zone_id . '_sc';
		$cached    = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$today = gmdate( 'Y-m-d' );

		$ads = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// phpcs:disable WordPress.DB.SlowDBQuery
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'     => 'govads_ad_status',
						'value'   => 'approved',
						'compare' => '=',
					],
					[
						'key'     => 'govads_ad_type',
						'value'   => 'sponsored_chart',
						'compare' => '=',
					],
					[
						'key'     => 'govads_ad_size',
						'value'   => 'chart',
						'compare' => '=',
					],
					[
						'relation' => 'OR',
						[ 'key' => 'govads_ad_start_date', 'compare' => 'NOT EXISTS' ],
						[ 'key' => 'govads_ad_start_date', 'value' => '', 'compare' => '=' ],
						[ 'key' => 'govads_ad_start_date', 'value' => $today, 'compare' => '<=', 'type' => 'DATE' ],
					],
					[
						'relation' => 'OR',
						[ 'key' => 'govads_ad_end_date', 'compare' => 'NOT EXISTS' ],
						[ 'key' => 'govads_ad_end_date', 'value' => '', 'compare' => '=' ],
						[ 'key' => 'govads_ad_end_date', 'value' => $today, 'compare' => '>=', 'type' => 'DATE' ],
					],
				],
				// phpcs:enable WordPress.DB.SlowDBQuery
			]
		);

		$campaign_states  = [];
		$campaign_allowed = [];
		$pool             = [];

		foreach ( $ads as $ad ) {
			$campaign_id = (int) get_post_meta( $ad->ID, 'govads_ad_campaign_id', true );
			$ad_chart_id = (int) get_post_meta( $ad->ID, 'govads_ad_chart_id', true );
			if ( $campaign_id <= 0 || $ad_chart_id <= 0 ) {
				continue;
			}

			if ( ! array_key_exists( $campaign_id, $campaign_states ) ) {
				$campaign_states[ $campaign_id ] = Delivery::campaign_state( $campaign_id );
			}
			$state = $campaign_states[ $campaign_id ];

			if ( $state['owner'] <= 0 || $state['owner'] !== (int) $ad->post_author ) {
				continue;
			}
			if ( 'active' !== $state['status'] || ! $state['paid'] ) {
				continue;
			}

			if ( $state['max_ads'] > 0 ) {
				if ( ! array_key_exists( $campaign_id, $campaign_allowed ) ) {
					$campaign_allowed[ $campaign_id ] = $this->allowed_campaign_ad_ids( $campaign_id, $state['max_ads'] );
				}
				if ( ! in_array( (int) $ad->ID, $campaign_allowed[ $campaign_id ], true ) ) {
					continue;
				}
			}

			$weight = max( 1, (int) get_post_meta( $ad->ID, 'govads_ad_weight', true ) );
			for ( $i = 0; $i < $weight; $i++ ) {
				$pool[] = [ (int) $ad->ID, $campaign_id, $ad_chart_id ];
			}
		}

		set_transient( $cache_key, $pool, 60 );
		return $pool;
	}

	/**
	 * Return the oldest $max_ads approved ad IDs belonging to a campaign.
	 *
	 * @return int[]
	 */
	private function allowed_campaign_ad_ids( int $campaign_id, int $max_ads ): array {
		$all_ids = get_posts(
			[
				'post_type'      => 'govads_ad',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => [
					'date' => 'ASC',
					'ID'   => 'ASC',
				],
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
				// phpcs:enable WordPress.DB.SlowDBQuery
			]
		);

		return Delivery::limit_ads( array_map( 'intval', $all_ids ), $max_ads );
	}

	/**
	 * Return the attachment URL if $image_id is a valid attachment hosted on this site,
	 * or '' otherwise.
	 */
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

	/** <noscript> fallback: filterable house-ad link. */
	private function noscript_fallback( string $zone_slug ): string {
		$url = (string) apply_filters( 'govads_noscript_url', '', $zone_slug );
		if ( ! $url ) {
			return '';
		}
		return '<noscript><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener sponsored">'
			. esc_html__( 'Advertisement', 'govdata-ad-services' )
			. '</a></noscript>';
	}
}
