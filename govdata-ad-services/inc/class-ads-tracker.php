<?php
/**
 * Impression and click event recording.
 *
 * A token served to our own site counts at most one impression and one click
 * (tokens are HMAC-signed by /serve and expire after govads_token_ttl; partner
 * tokens may be shared by cached pages, so they are not single-use). Events are
 * also deduplicated per visitor (impressions 1 hour, clicks 10 seconds) using a
 * daily rotating HMAC visitor key when no partner session id is sent, and
 * rate-limited per IP (300 events/minute).
 *
 * Stored event fields: ad id, zone id, campaign id, partner site key hash,
 * masked IP (last IPv4 octet or IPv6 suffix zeroed), user agent, page URL,
 * referrer, click target, and partner session id when sent (empty for own-site
 * traffic). user_id is always stored as 0 and the daily visitor key is never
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
		// Deduplicate: one impression per own-site token (D20), and one per ad per visitor per hour.
		if ( ! $this->dedup_ok( 'imptok', $ad_id, $this->single_use_key( $ctx ), (int) apply_filters( 'govads_token_ttl', HOUR_IN_SECONDS ) + 60 )
			|| ! $this->dedup_ok( 'imp', $ad_id, $this->dedup_identity( $ctx ) ) ) {
			return false;
		}
		global $wpdb;
		$row = $this->build_row( $ad_id, $zone_id, $ctx );
		$ok  = (bool) $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			DB::table( 'impressions' ),
			$row,
			$this->row_formats()
		);
		if ( $ok && (int) $row['campaign_id'] > 0 ) {
			Delivery::record( (int) $row['campaign_id'], 'impression' );
		}
		return $ok;
	}

	public function record_click( int $ad_id, int $zone_id, array $ctx ): bool {
		// One click per own-site token (D20), plus a short per-visitor window for double-clicks and beacon retries.
		if ( ! $this->dedup_ok( 'clktok', $ad_id, $this->single_use_key( $ctx ), (int) apply_filters( 'govads_token_ttl', HOUR_IN_SECONDS ) + 60 )
			|| ! $this->dedup_ok( 'clk', $ad_id, $this->dedup_identity( $ctx ), 10 ) ) {
			return false;
		}
		global $wpdb;
		$row               = $this->build_row( $ad_id, $zone_id, $ctx );
		$row['target_url'] = esc_url_raw( substr( (string) ( $ctx['target_url'] ?? '' ), 0, 1000 ) );
		$ok                = (bool) $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			DB::table( 'clicks' ),
			$row,
			array_merge( $this->row_formats(), [ '%s' ] )
		);
		if ( $ok && (int) $row['campaign_id'] > 0 ) {
			Delivery::record( (int) $row['campaign_id'], 'click' );
		}
		return $ok;
	}

	public function rate_limit_ok( string $ip ): bool {
		$key  = 'govads_rl_' . md5( $ip );
		$hits = (int) get_transient( $key );
		if ( $hits >= (int) apply_filters( 'govads_rate_limit_per_minute', 300, $ip ) ) {
			return false;
		}
		set_transient( $key, $hits + 1, MINUTE_IN_SECONDS );
		return true;
	}

	// ── Private helpers ───────────────────────────────────────────────────────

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
		];
	}

	private function row_formats(): array {
		return [ '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ];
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
	 * Dedup key that makes a token single-use, for tokens our own loader fetched from /serve (site_key '').
	 * Partner-site tokens are embedded in page HTML that may be cached and shared by many visitors, so they
	 * are not single-use ('' = no token dedup); they stay bounded by session dedup and the IP rate limit.
	 */
	private function single_use_key( array $ctx ): string {
		return '' === (string) ( $ctx['site_key'] ?? '' ) ? (string) ( $ctx['token'] ?? '' ) : '';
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
