<?php
/**
 * Impression and click event recording.
 *
 * Every HMAC token issued by /serve is single-use per event type across all
 * sites (govdata.ca and partner sites) and expires after govads_token_ttl.
 * Events are also deduplicated per visitor (impressions 1 hour, clicks 10
 * seconds) using a daily rotating HMAC visitor key when no partner session id
 * is sent, and rate-limited per IP (300 events/minute) or per partner.
 *
 * Stored event fields: ad id, zone id, campaign id, partner site key ("p_<pid>"
 * or empty for govdata.ca), masked IP (last IPv4 octet or IPv6 suffix zeroed),
 * user agent, page URL, referrer, click target, and partner session id when
 * sent. user_id is always stored as 0 and the daily visitor key is never
 * written to the database. Raw rows are kept for 90 days and then purged by
 * the daily rollup.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Tracker {

	/** Default case-insensitive substrings identifying bots and automated clients. */
	private const DEFAULT_BOT_PATTERNS = [
		'bot',
		'crawl',
		'spider',
		'slurp',
		'headless',
		'lighthouse',
		'pagespeed',
		'preview',
		'facebookexternalhit',
		'embedly',
		'quora link preview',
		'whatsapp',
		'telegrambot',
		'discordbot',
		'slackbot',
		'linkedinbot',
		'twitterbot',
		'bingpreview',
		'curl',
		'wget',
		'python-requests',
		'python-urllib',
		'go-http-client',
		'java/',
		'okhttp',
		'axios',
		'node-fetch',
		'phantomjs',
		'puppeteer',
		'playwright',
		'selenium',
	];

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {}

	/**
	 * Whether a User-Agent string belongs to a bot, crawler, previewer, or HTTP library.
	 * Pure helper: returns true for an empty UA or any case-insensitive match in govads_bot_patterns.
	 */
	public static function is_bot( string $user_agent ): bool {
		$ua = trim( $user_agent );
		if ( '' === $ua ) {
			return true;
		}
		$lower    = strtolower( $ua );
		$patterns = (array) apply_filters( 'govads_bot_patterns', self::DEFAULT_BOT_PATTERNS );
		foreach ( $patterns as $pattern ) {
			$needle = strtolower( trim( (string) $pattern ) );
			if ( '' !== $needle && str_contains( $lower, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	public function record_impression( int $ad_id, int $zone_id, array $ctx ): bool {
		// Deduplicate: one impression per token for every site, plus one per ad per visitor per hour.
		if ( ! $this->dedup_ok( 'imptok', $ad_id, $this->single_use_key( $ctx ), (int) apply_filters( 'govads_token_ttl', HOUR_IN_SECONDS ) + 60 )
			|| ! $this->dedup_ok( 'imp', $ad_id, $this->dedup_identity( $ctx ) ) ) {
			return false;
		}
		global $wpdb;
		$row = $this->build_row( $ad_id, $zone_id, $ctx );
		$ok  = (bool) $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			DB::table( 'impressions' ),
			$row,
			$this->row_formats( $row )
		);
		if ( $ok ) {
			$campaign_id = (int) $row['campaign_id'];
			if ( $campaign_id > 0 ) {
				Delivery::record( $campaign_id, 'impression' );
			}
			do_action( 'govads_impression_recorded', $ad_id, $zone_id, $campaign_id, (string) $row['site_key'] );
		}
		return $ok;
	}

	public function record_click( int $ad_id, int $zone_id, array $ctx ): bool {
		// One click per token for every site, plus a short per-visitor window for double-clicks and beacon retries.
		if ( ! $this->dedup_ok( 'clktok', $ad_id, $this->single_use_key( $ctx ), (int) apply_filters( 'govads_token_ttl', HOUR_IN_SECONDS ) + 60 )
			|| ! $this->dedup_ok( 'clk', $ad_id, $this->dedup_identity( $ctx ), 10 ) ) {
			return false;
		}
		global $wpdb;
		$row               = $this->build_row( $ad_id, $zone_id, $ctx );
		$row['target_url'] = esc_url_raw( substr( (string) ( $ctx['target_url'] ?? '' ), 0, 1000 ) );
		// The clicks table has no user_agent or referrer columns.
		unset( $row['user_agent'], $row['referrer'] );
		$ok                = (bool) $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			DB::table( 'clicks' ),
			$row,
			$this->row_formats( $row )
		);
		if ( $ok && (int) $row['campaign_id'] > 0 ) {
			Delivery::record( (int) $row['campaign_id'], 'click' );
		}
		return $ok;
	}

	public function rate_limit_ok( string $ip ): bool {
		$limit = (int) apply_filters( 'govads_rate_limit_per_minute', 300, $ip );
		$key   = 'govads_rl_' . md5( $ip ) . '_' . (int) floor( time() / MINUTE_IN_SECONDS );
		return $this->increment_rate_bucket( $key, max( 1, $limit ) );
	}

	/**
	 * Enforce a per-minute request cap for a partner site.
	 *
	 * Uses wp_cache_incr() when a persistent external object cache is active.
	 * Falls back to a transient otherwise (limitation: without a persistent
	 * object cache, transient read-modify-write is not atomic under concurrent
	 * requests, so brief bursts may slightly exceed the per-minute limit).
	 */
	public function partner_rate_limit_ok( string $pid, int $limit ): bool {
		$bucket = (int) floor( time() / MINUTE_IN_SECONDS );
		$key    = 'govads_prl_' . sanitize_key( $pid ) . '_' . $bucket;
		return $this->increment_rate_bucket( $key, max( 1, $limit ) );
	}

	// Private helpers.

	private function increment_rate_bucket( string $key, int $limit ): bool {
		$ttl = MINUTE_IN_SECONDS + 5;

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'govads_rl', $ttl );
			$hits = wp_cache_incr( $key, 1, 'govads_rl' );
			if ( false === $hits ) {
				wp_cache_set( $key, 1, 'govads_rl', $ttl );
				$hits = 1;
			}
			return (int) $hits <= $limit;
		}

		// Limitation: transient get/set is not atomic without an external object cache.
		$hits = (int) get_transient( $key );
		if ( $hits >= $limit ) {
			return false;
		}
		set_transient( $key, $hits + 1, $ttl );
		return true;
	}

	private function build_row( int $ad_id, int $zone_id, array $ctx ): array {
		$campaign_id = (int) get_post_meta( $ad_id, 'govads_ad_campaign_id', true );
		$session_id  = sanitize_text_field( substr( (string) ( $ctx['session_id'] ?? '' ), 0, 64 ) );
		return [
			'ad_id'       => $ad_id,
			'zone_id'     => $zone_id,
			'campaign_id' => $campaign_id,
			'site_key'    => sanitize_text_field( substr( (string) ( $ctx['site_key'] ?? '' ), 0, 64 ) ),
			'session_id'  => $session_id,
			'user_id'     => 0,
			'ip_address'  => $this->anonymize_ip( $this->client_ip() ),
			'user_agent'  => substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 500 ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			'page_url'    => esc_url_raw( substr( (string) ( $ctx['page_url'] ?? '' ), 0, 1000 ) ),
			'referrer'    => esc_url_raw( substr( (string) ( $ctx['referrer'] ?? '' ), 0, 1000 ) ),
			// UTC on purpose: the database clock is not UTC, and stats, rollup and pacing all use UTC days.
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
		];
	}

	/** wpdb formats for a row, derived from its keys (integer ids, everything else text). */
	private function row_formats( array $row ): array {
		$ints = [ 'ad_id', 'zone_id', 'campaign_id', 'user_id' ];
		return array_map( static fn( $k ) => in_array( $k, $ints, true ) ? '%d' : '%s', array_keys( $row ) );
	}

	/**
	 * Identity used only for short-lived dedup transients.
	 * Uses a partner-supplied session_id when present; otherwise derives a
	 * daily rotating HMAC visitor key (never stored in the database).
	 */
	private function dedup_identity( array $ctx ): string {
		$sid = sanitize_text_field( (string) ( $ctx['session_id'] ?? '' ) );
		if ( '' !== $sid ) {
			return $sid;
		}
		$ua = substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 500 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return Policy::visitor_key( $this->client_ip(), $ua, gmdate( 'Y-m-d' ), GOVADS_HMAC_KEY );
	}

	/**
	 * Dedup key that makes every issued token single-use per event type, for
	 * both govdata.ca and partner sites.
	 */
	private function single_use_key( array $ctx ): string {
		return (string) ( $ctx['token'] ?? '' );
	}

	private function dedup_ok( string $type, int $ad_id, string $identity, int $ttl = HOUR_IN_SECONDS ): bool {
		if ( '' === $identity ) {
			return true;
		}
		$key = 'govads_' . $type . '_' . md5( $ad_id . ':' . $identity );
		if ( get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, $ttl );
		return true;
	}

	private function client_ip(): string {
		return (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	private function anonymize_ip( string $ip ): string {
		if ( '' === $ip ) {
			return '';
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$parts    = explode( '.', $ip );
			$parts[3] = '0';
			return implode( '.', $parts );
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
			if ( false !== $bin ) {
				$masked = substr( $bin, 0, 6 ) . str_repeat( "\0", 10 );
				$out    = @inet_ntop( $masked ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
				return false !== $out ? (string) $out : '';
			}
		}
		return '';
	}
}
