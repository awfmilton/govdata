<?php
/**
 * Central policy rules for GovData Ad Services.
 *
 * Holds non-commercial zone and page checks, creative type gating (HTML5),
 * political and issue term detection, size normalisation, cookieless visitor
 * keying, tracking opt-out checks, approval gating, and lifecycle hooks.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Policy {

	/**
	 * Zones placed exclusively on pages that show non-commercial public data
	 * (MP profiles and the MP directory). Retired: never rendered, served,
	 * or offered to advertisers.
	 */
	public const NC_ZONES = [
		'mp_profile_sidebar',
		'mp_profile_mid_content',
		'archive_after_search',
		'archive_sidebar',
		'archive_before_pagination',
	];

	/** Default list of political and issue terms checked during moderation. */
	private const DEFAULT_POLITICAL_TERMS = [
		'election',
		'elections',
		'elect',
		're-elect',
		'vote',
		'voting',
		'ballot',
		'candidate',
		'nomination',
		'riding association',
		'electoral district association',
		'official agent',
		'authorized by',
		'paid for by',
		'third party advertiser',
		'party',
		'liberal',
		'liberals',
		'conservative',
		'conservatives',
		'ndp',
		'new democrat',
		'new democrats',
		'bloc quebecois',
		'bloc québécois',
		'green party',
		"people's party",
		'ppc',
		'mp',
		'mpp',
		'mla',
		'senator',
		'prime minister',
		'premier',
		'petition',
		'referendum',
		'leadership',
		'donate',
		'donation',
		'advocacy',
		'lobby',
		'bill c',
		'legislation',
		'carbon tax',
		'pipeline',
		'abortion',
		'immigration policy',
		'gun control',
		'firearms ban',
	];

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'template_redirect',     [ $this, 'maybe_redirect_removed_pages' ] );
		add_action( 'template_redirect',     [ $this, 'maybe_handle_verify_link' ] );
		add_action( 'save_post_govads_zone', [ $this, 'flush_zone_cache' ], 10, 1 );
		add_action( 'trashed_post',          [ $this, 'flush_zone_cache_if_zone' ], 10, 1 );
		add_action( 'before_delete_post',    [ $this, 'flush_zone_cache_if_zone' ], 10, 1 );
		add_action( 'deleted_post',          [ $this, 'flush_zone_cache_deleted' ], 10, 2 );
	}

	/** Whether a zone slug is retired because it sits on non-commercial pages. */
	public static function is_nc_zone( string $slug ): bool {
		return in_array( $slug, self::NC_ZONES, true );
	}

	/**
	 * Whether the current request displays data from a publisher that forbids
	 * commercial use (House of Commons, LEGISinfo, IRB, CBSA, IRCC web pages).
	 *
	 * Note for Phase 2: contextual targeting must exclude these same page types
	 * so ads are never targeted to or served on non-commercial data pages.
	 */
	public static function is_nc_request(): bool {
		$is_nc = ( class_exists( '\PublicTech\Core\Access_Tiers' )
			&& method_exists( '\PublicTech\Core\Access_Tiers', 'nc_page_key' )
			&& '' !== (string) \PublicTech\Core\Access_Tiers::nc_page_key() )
			|| ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( 'member-parliament' ) );

		return (bool) apply_filters( 'govads_is_nc_request', $is_nc );
	}

	/** Whether HTML5 creatives are allowed (disabled until sandboxed iframe and moderator preview exist). */
	public static function html5_enabled(): bool {
		return (bool) apply_filters( 'govads_allow_html5', false );
	}

	/**
	 * Scan creative fields for political and issue terms.
	 *
	 * Pure function (only calls apply_filters on the term list). Performs
	 * case-insensitive whole-word matching and also matches Bill C numbers
	 * (bill\s*c-?\d+). Returns a sorted unique list of matched terms.
	 *
	 * @param array<int|string,mixed> $fields Strings such as title, URLs, HTML, alt text.
	 * @return string[]
	 */
	public static function political_flags( array $fields ): array {
		$parts = [];
		foreach ( $fields as $field ) {
			if ( is_scalar( $field ) ) {
				$text = trim( (string) $field );
				if ( '' !== $text ) {
					$parts[] = $text;
				}
			}
		}

		if ( empty( $parts ) ) {
			return [];
		}

		$haystack = implode( "\n", $parts );
		$terms    = (array) apply_filters( 'govads_political_terms', self::DEFAULT_POLITICAL_TERMS );
		$matched  = [];
		$lower    = static function ( string $s ): string {
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		};

		foreach ( $terms as $term ) {
			$term = trim( (string) $term );
			if ( '' === $term ) {
				continue;
			}
			if ( preg_match( '/\b' . preg_quote( $term, '/' ) . '\b/iu', $haystack ) ) {
				$matched[] = $lower( $term );
			}
		}

		if ( preg_match_all( '/\bbill\s*c-?\d+\b/iu', $haystack, $matches ) ) {
			foreach ( $matches[0] as $hit ) {
				$clean     = (string) preg_replace( '/\s+/u', ' ', trim( $hit ) );
				$matched[] = $lower( $clean );
			}
		}

		$matched = array_values( array_unique( $matched ) );
		sort( $matched, SORT_STRING );

		return $matched;
	}

	/**
	 * Collect political flags for a stored govads_ad post.
	 *
	 * @return string[]
	 */
	public static function ad_political_flags( int $ad_id ): array {
		$post = get_post( $ad_id );
		return self::political_flags(
			[
				$post ? $post->post_title : '',
				(string) get_post_meta( $ad_id, 'govads_ad_target_url', true ),
				(string) get_post_meta( $ad_id, 'govads_ad_image_url', true ),
				(string) get_post_meta( $ad_id, 'govads_ad_alt', true ),
				(string) get_post_meta( $ad_id, 'govads_ad_html', true ),
				(string) get_post_meta( $ad_id, 'govads_ad_sponsor_name', true ),
				(string) get_post_meta( $ad_id, 'govads_ad_sponsor_text', true ),
			]
		);
	}

	/**
	 * Check whether an ad is blocked from approval.
	 *
	 * Returns [ 'code' => '', 'message' => '', 'flags' => [] ] when approval is allowed.
	 *
	 * @return array{ code: string, message: string, flags: string[] }
	 */
	public static function approval_block( int $ad_id, bool $override_flags = false ): array {
		$type = (string) ( get_post_meta( $ad_id, 'govads_ad_type', true ) ?: 'image' );
		if ( 'html5' === $type && ! self::html5_enabled() ) {
			return [
				'code'    => 'html5_disabled',
				'message' => __( 'HTML5 ads cannot be approved while HTML5 creatives are disabled.', 'govdata-ad-services' ),
				'flags'   => [],
			];
		}

		$post        = get_post( $ad_id );
		$ad_owner    = $post ? (int) $post->post_author : 0;
		$campaign_id = (int) get_post_meta( $ad_id, 'govads_ad_campaign_id', true );
		$camp_owner  = Access::campaign_owner( $campaign_id );
		if ( ! Access::may_attach( $camp_owner, $ad_owner ) ) {
			return [
				'code'    => 'no_campaign',
				'message' => __( 'This ad is not attached to a campaign owned by the advertiser.', 'govdata-ad-services' ),
				'flags'   => [],
			];
		}

		if ( 'image' === $type ) {
			$image_id  = (int) get_post_meta( $ad_id, 'govads_ad_image_id', true );
			$image_url = $image_id > 0 ? (string) wp_get_attachment_url( $image_id ) : '';
			$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$img_host  = strtolower( (string) wp_parse_url( $image_url, PHP_URL_HOST ) );
			if ( $image_id <= 0 || '' === $image_url || '' === $site_host || $img_host !== $site_host ) {
				return [
					'code'    => 'no_image',
					'message' => __( 'This image ad does not have a valid uploaded image on this site.', 'govdata-ad-services' ),
					'flags'   => [],
				];
			}
		} elseif ( 'sponsored_chart' === $type ) {
			$chart_id = (int) get_post_meta( $ad_id, 'govads_ad_chart_id', true );
			if ( ! class_exists( __NAMESPACE__ . '\\Sponsored' ) || ! Sponsored::chart_is_open( $chart_id ) ) {
				return [
					'code'    => 'chart_not_open',
					'message' => __( 'This chart is not published or uses data that does not allow commercial ads.', 'govdata-ad-services' ),
					'flags'   => [],
				];
			}
			$stored_hash = (string) get_post_meta( $ad_id, 'govads_ad_chart_hash', true );
			$live_hash   = Sponsored::current_chart_hash( $chart_id );
			if ( '' === $stored_hash || ! hash_equals( $stored_hash, $live_hash ) ) {
				return [
					'code'    => 'chart_changed',
					'message' => __( 'The chart changed after this ad was submitted. Ask the advertiser to review and submit it again.', 'govdata-ad-services' ),
					'flags'   => [],
				];
			}
		}

		$attested        = (string) get_post_meta( $ad_id, 'govads_ad_attested_at', true );
		$attested_by     = (int) get_post_meta( $ad_id, 'govads_ad_attested_by', true );
		$author_is_staff = $ad_owner > 0 && user_can( $ad_owner, 'edit_others_posts' );
		if ( '' === $attested || ( $attested_by !== $ad_owner && ! $author_is_staff ) ) {
			return [
				'code'    => 'not_attested',
				'message' => __( 'The advertiser has not confirmed that this ad follows the advertising policy.', 'govdata-ad-services' ),
				'flags'   => [],
			];
		}

		$max_ads = (int) get_post_meta( $campaign_id, 'govads_campaign_max_ads', true );
		$status  = (string) get_post_meta( $ad_id, 'govads_ad_status', true );
		if ( $max_ads > 0 && 'approved' !== $status && class_exists( 'GovAds\Delivery' ) ) {
			if ( Delivery::active_ad_count( $campaign_id ) >= $max_ads ) {
				return [
					'code'    => 'ad_limit',
					'message' => sprintf(
						/* translators: %d: maximum number of active ads allowed by the campaign plan */
						__( "This campaign's plan allows %d active ads. Pause one first.", 'govdata-ad-services' ),
						$max_ads
					),
					'flags'   => [],
				];
			}
		}

		$flags = self::ad_political_flags( $ad_id );
		if ( ! empty( $flags ) && ! $override_flags ) {
			return [
				'code'    => 'flagged',
				'message' => __( 'This ad matched political or issue terms. Review it carefully and confirm override to approve.', 'govdata-ad-services' ),
				'flags'   => $flags,
			];
		}

		return [
			'code'    => '',
			'message' => '',
			'flags'   => $flags,
		];
	}

	/**
	 * Normalise stored zone sizes into a unique, ordered list of valid Renderer::SIZES keys.
	 *
	 * Pure function. Accepts an array, a JSON array/string, a comma-separated string,
	 * or malformed data (never calls unserialize). Falls back to ['300x250'].
	 *
	 * @param mixed $raw Raw meta value.
	 * @return string[]
	 */
	public static function normalize_sizes( mixed $raw ): array {
		$candidates = [];

		if ( is_array( $raw ) ) {
			$candidates = $raw;
		} elseif ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			if ( '' !== $trimmed ) {
				if ( '[' === $trimmed[0] || '"' === $trimmed[0] ) {
					$decoded = json_decode( $trimmed, true );
					if ( is_array( $decoded ) ) {
						$candidates = $decoded;
					} elseif ( is_string( $decoded ) ) {
						$candidates = [ $decoded ];
					}
				}
				if ( empty( $candidates ) ) {
					$candidates = explode( ',', $trimmed );
				}
			}
		}

		$valid = [];
		foreach ( $candidates as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$size = strtolower( trim( (string) $item ) );
			if ( isset( Renderer::SIZES[ $size ] ) && ! in_array( $size, $valid, true ) ) {
				$valid[] = $size;
			}
		}

		return ! empty( $valid ) ? $valid : [ '300x250' ];
	}

	/**
	 * Derive a daily rotating visitor key for short-lived dedup transients.
	 *
	 * Pure function. Never stored in any database table.
	 */
	public static function visitor_key( string $ip, string $user_agent, string $date, string $secret ): string {
		return hash_hmac( 'sha256', $ip . '|' . $user_agent, $secret . '|' . $date );
	}

	/** Whether the visitor opted out via pt_no_track cookie, Sec-GPC, or DNT. */
	public static function tracking_opted_out(): bool {
		if ( isset( $_COOKIE['pt_no_track'] ) && '1' === (string) $_COOKIE['pt_no_track'] ) {
			return true;
		}
		if ( isset( $_SERVER['HTTP_SEC_GPC'] ) && '1' === trim( (string) $_SERVER['HTTP_SEC_GPC'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return true;
		}
		if ( isset( $_SERVER['HTTP_DNT'] ) && '1' === trim( (string) $_SERVER['HTTP_DNT'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return true;
		}
		return false;
	}

	/** URL of the public advertising policy page. */
	public static function policy_url(): string {
		return home_url( '/docs/advertising-policy/' );
	}

	// ── Hooks ─────────────────────────────────────────────────────────────────

	/** Redirect 404 requests for the removed /ad-intelligence page to /advertise/. */
	public function maybe_redirect_removed_pages(): void {
		if ( ! is_404() ) {
			return;
		}
		$uri  = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( 'ad-intelligence' === trim( $path, '/' ) ) {
			wp_safe_redirect( home_url( '/advertise/' ), 301 );
			exit;
		}
	}

	/** Handle advertiser email verification links (?govads_verify=<uid>.<token>). */
	public function maybe_handle_verify_link(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['govads_verify'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		$raw = sanitize_text_field( wp_unslash( (string) $_GET['govads_verify'] ) );
		$url = Frontend_REST::instance()->handle_verify_link( $raw );
		wp_safe_redirect( $url );
		exit;
	}

	/** Flush cached zone metadata and ad pool transients for a zone post. */
	public function flush_zone_cache( int $post_id ): void {
		$slug = (string) get_post_meta( $post_id, 'govads_zone_slug', true );
		if ( '' !== $slug ) {
			delete_transient( 'govads_zone_' . sanitize_key( $slug ) );
		}
		delete_transient( 'govads_pool_' . $post_id );
		delete_transient( 'govads_pool_' . $post_id . '_h5' );
		delete_transient( 'govads_pool_v2_' . $post_id );
		delete_transient( 'govads_pool_v2_' . $post_id . '_h5' );
	}

	/** Flush zone transients when a zone post is trashed or about to be deleted. */
	public function flush_zone_cache_if_zone( int $post_id ): void {
		if ( 'govads_zone' === get_post_type( $post_id ) ) {
			$this->flush_zone_cache( $post_id );
		}
	}

	/** Flush zone transients after a zone post is deleted. */
	public function flush_zone_cache_deleted( int $post_id, ?\WP_Post $post = null ): void {
		if ( $post && 'govads_zone' === $post->post_type ) {
			$this->flush_zone_cache( $post_id );
		}
	}
}
