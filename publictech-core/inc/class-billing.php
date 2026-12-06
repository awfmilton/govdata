<?php
/**
 * Billing through Bolt (owner, 2026-11-30): paid tiers are monthly subscriptions sold by tbay.tk LLC, in US dollars,
 * with checkout hosted by Bolt (Bolt Subscriptions: one plan per tier, Bolt-hosted checkout links, Bolt runs renewals
 * and retries). This class:
 *
 *   - holds the Bolt settings: keys from ~/govdata-private/bolt-secrets.php (outside the web root, mode 600; written by
 *     tools/billing/install-bolt-keys.sh), checkout links per tier and the plan -> tier map (Tools > Billing);
 *   - receives Bolt webhooks at POST /publictech/v1/bolt/webhook: verifies X-Bolt-Hmac-Sha256 (base64 HMAC-SHA256 of
 *     the raw body with the signing secret), ignores duplicates, matches the buyer to a WordPress account by email,
 *     and sets the account's tier (pt_tier) from subscription events;
 *   - keeps a grace period after a failed renewal while Bolt retries, then drops the account to Free (daily cron).
 *
 * Bolt's webhook payload shape is read tolerantly (several documented field names). Until it has been confirmed
 * against real sandbox events, every event is logged in full (Tools > Billing) and events that cannot be matched to
 * an account or a tier change nothing.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Billing {

	public const OPT_LINKS    = 'pt_bolt_checkout_links';   // [tier => url]
	public const OPT_PLAN_MAP = 'pt_bolt_plan_map';         // "plan id or SKU = tier" per line
	public const META_STATUS  = 'pt_billing_status';        // active | trialing | past_due | paused | canceled | ended
	public const META_SUB     = 'pt_billing_subscription';
	public const META_GRACE   = 'pt_billing_grace_until';
	public const GRACE_DAYS   = 7;
	public const PAID_TIERS   = [ 'analyst', 'newsroom', 'institutional' ];
	public const CRON_HOOK    = 'pt_billing_grace_check';

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		self::load_secrets();
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		add_action( 'admin_menu', [ $this, 'admin_menu' ] );
		add_action( self::CRON_HOOK, [ $this, 'end_expired_grace' ] );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
			}
		} );
		add_filter( 'publictech_pricing_url', static fn() => home_url( '/pricing/' ) );
	}

	/** Keys live outside the web root: ~/govdata-private/bolt-secrets.php (defines PUBLICTECH_BOLT_*). */
	private static function load_secrets(): void {
		$f = dirname( rtrim( ABSPATH, '/' ) ) . '/govdata-private/bolt-secrets.php';
		if ( ! defined( 'PUBLICTECH_BOLT_SIGNING_SECRET' ) && is_readable( $f ) ) {
			require_once $f;
		}
	}

	public static function signing_secret(): string {
		return defined( 'PUBLICTECH_BOLT_SIGNING_SECRET' ) ? (string) PUBLICTECH_BOLT_SIGNING_SECRET : '';
	}

	public static function environment(): string {
		return defined( 'PUBLICTECH_BOLT_ENV' ) && 'production' === PUBLICTECH_BOLT_ENV ? 'production' : 'sandbox';
	}

	/** Bolt-hosted checkout link for a tier, or '' when checkout is not set up yet. */
	public static function checkout_url( string $tier ): string {
		$links = (array) get_option( self::OPT_LINKS, [] );
		$url   = (string) ( $links[ $tier ] ?? '' );
		return ( '' !== $url && preg_match( '#^https://[a-z0-9.-]*bolt(app)?\.com/#i', $url ) ) ? $url : '';
	}

	public static function checkout_open(): bool {
		return '' !== self::signing_secret() && '' !== self::checkout_url( 'analyst' ) . self::checkout_url( 'newsroom' ) . self::checkout_url( 'institutional' );
	}

	/**
	 * What a tier includes, in plain words, straight from the tier settings and AI quotas (so the pricing page can
	 * never disagree with the limits the site applies).
	 *
	 * @return string[]
	 */
	public static function tier_features( string $slug, array $def ): array {
		$n   = static fn( $v ) => number_format_i18n( (int) $v );
		$out = [];
		$out[] = 'anonymous' === $slug ? __( '5 data pages a day without an account', 'publictech-core' ) : __( 'No page limit', 'publictech-core' );
		/* translators: %s: rows */
		$out[] = sprintf( __( 'Up to %s rows per query in the Data Explorer', 'publictech-core' ), $n( $def['max_rows'] ?? 0 ) );
		/* translators: 1: per minute, 2: per day */
		$out[] = sprintf( __( '%1$s requests a minute, %2$s a day', 'publictech-core' ), $n( $def['rpm'] ?? 0 ), $n( $def['rpd'] ?? 0 ) );
		$ai = AI_Search::AI_TIER_DAILY;
		if ( array_key_exists( $slug, $ai ) ) {
			$out[] = null === $ai[ $slug ] ? __( 'Unlimited AI search questions', 'publictech-core' )
				/* translators: %s: questions a day */
				: sprintf( __( '%s AI search questions a day', 'publictech-core' ), $n( $ai[ $slug ] ) );
		} else {
			$out[] = __( 'One free AI search question', 'publictech-core' );
		}
		$out[] = __( 'Free plain-English search across every table', 'publictech-core' );
		$out[] = ! empty( $def['charts.create'] ) ? __( 'Build, save and share charts', 'publictech-core' ) : __( 'Browse the chart gallery', 'publictech-core' );
		$groups = Access_Tiers::mcp_groups( $def );
		if ( in_array( 'pages', $groups, true ) ) {
			/* translators: %s: calls a day */
			$out[] = sprintf( __( 'API key for AI agents: MCP documentation and pre-computed page tools, %s calls a day', 'publictech-core' ), $n( $def['mcp_daily'] ?? 0 ) );
		}
		if ( in_array( 'data', $groups, true ) ) {
			if ( null !== ( $def['mcp_data_monthly'] ?? null ) ) {
				/* translators: %s: calls a month */
				$out[] = sprintf( __( 'MCP live data tools: %s calls a month', 'publictech-core' ), $n( $def['mcp_data_monthly'] ) );
			} else {
				/* translators: 1: calls a day, 2: calls a month */
				$out[] = sprintf( __( 'All MCP tools and the data API by key: %1$s calls a day, %2$s a month', 'publictech-core' ), $n( $def['mcp_daily'] ?? 0 ), $n( $def['mcp_monthly'] ?? 0 ) );
			}
		}
		$out[] = __( 'Hansard: free, always', 'publictech-core' );
		return $out;
	}

	/* ---------- pure helpers (unit-tested) ---------- */

	/** Bolt signs the raw body: base64( HMAC-SHA256( body, signing secret ) ) in X-Bolt-Hmac-Sha256. */
	public static function signature_valid( string $raw, string $header, string $secret ): bool {
		if ( '' === $secret || '' === $header ) {
			return false;
		}
		return hash_equals( base64_encode( hash_hmac( 'sha256', $raw, $secret, true ) ), trim( $header ) );
	}

	/** "plan_or_sku = tier" lines -> [key => tier], only known paid tiers. */
	public static function parse_plan_map( string $text ): array {
		$out = [];
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			if ( preg_match( '/^\s*([^=#\s][^=]*?)\s*=\s*([a-z]+)\s*$/', $line, $m ) && in_array( $m[2], self::PAID_TIERS, true ) ) {
				$out[ $m[1] ] = $m[2];
			}
		}
		return $out;
	}

	/**
	 * Read a Bolt webhook body into [type, event_id, email, plan_keys[], subscription_id, status].
	 * Tolerant of the documented shapes: {type, data:{...}}, {event, object:{...}}, nested subscription objects.
	 */
	public static function parse_event( array $b ): array {
		$type = (string) ( $b['type'] ?? $b['event'] ?? $b['event_type'] ?? '' );
		$d    = (array) ( $b['data'] ?? $b['object'] ?? $b['payload'] ?? [] );
		$sub  = (array) ( $d['subscription'] ?? ( isset( $d['plan'] ) || isset( $d['plan_id'] ) ? $d : [] ) );
		$plan = (array) ( $sub['plan'] ?? [] );
		$prod = (array) ( $plan['product'] ?? $sub['product'] ?? [] );
		$email = (string) ( $sub['email'] ?? $d['email'] ?? $d['consumer']['email'] ?? $d['customer']['email'] ?? $d['shopper']['email'] ?? '' );
		$keys = array_values( array_filter( array_map( 'strval', [
			$sub['plan_id'] ?? null, $plan['id'] ?? null, $plan['sku'] ?? null, $prod['sku'] ?? null, $prod['id'] ?? null, $d['sku'] ?? null,
		] ) ) );
		return [
			'type'            => $type,
			'event_id'        => (string) ( $b['id'] ?? $b['event_id'] ?? $d['id'] ?? '' ),
			'email'           => strtolower( trim( $email ) ),
			'plan_keys'       => $keys,
			'subscription_id' => (string) ( $sub['id'] ?? $d['subscription_id'] ?? '' ),
			'status'          => (string) ( $sub['status'] ?? '' ),
		];
	}

	/** What an event does to an account: [action, tier]. action: grant | grace | suspend | end | none. */
	public static function decide( array $ev, array $plan_map ): array {
		$tier = '';
		foreach ( $ev['plan_keys'] as $k ) {
			if ( isset( $plan_map[ $k ] ) ) {
				$tier = $plan_map[ $k ];
				break;
			}
		}
		switch ( $ev['type'] ) {
			case 'subscription_created':
			case 'subscription_renewed':
			case 'subscription_unpaused':
				return $tier ? [ 'grant', $tier ] : [ 'none', '' ];
			case 'subscription_payment_failed':
				return [ 'grace', $tier ];
			case 'subscription_paused':
				return [ 'suspend', '' ];
			case 'subscription_ended':
				return [ 'end', '' ];
			case 'subscription_canceled':
				// Canceled at period end: access continues until subscription_ended arrives.
				return [ 'none', '' ];
			default:
				return [ 'none', '' ];
		}
	}

	/* ---------- webhook ---------- */

	public function routes(): void {
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/bolt/webhook', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => '__return_true',   // authenticated by the HMAC signature below
			'callback'            => [ $this, 'webhook' ],
		] );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_billing_events';
	}

	private static function install(): void {
		global $wpdb;
		if ( '1' === get_option( 'pt_billing_db' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			received DATETIME NOT NULL,
			body_hash CHAR(64) NOT NULL,
			event_type VARCHAR(64) NOT NULL DEFAULT '',
			event_id VARCHAR(128) NOT NULL DEFAULT '',
			email VARCHAR(190) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			action VARCHAR(16) NOT NULL DEFAULT '',
			tier VARCHAR(32) NOT NULL DEFAULT '',
			outcome VARCHAR(64) NOT NULL DEFAULT '',
			body MEDIUMTEXT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY body_hash (body_hash),
			KEY received (received)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'pt_billing_db', '1', false );
	}

	public function webhook( \WP_REST_Request $req ): \WP_REST_Response {
		global $wpdb;
		$raw = (string) $req->get_body();
		if ( ! self::signature_valid( $raw, (string) $req->get_header( 'x_bolt_hmac_sha256' ), self::signing_secret() ) ) {
			return new \WP_REST_Response( [ 'ok' => false, 'error' => 'signature' ], 401 );
		}
		self::install();
		$hash = hash( 'sha256', $raw );
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE body_hash = %s', $hash ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return new \WP_REST_Response( [ 'ok' => true, 'duplicate' => true ] );   // Bolt retries; process once
		}
		$body = json_decode( $raw, true );
		$ev   = self::parse_event( is_array( $body ) ? $body : [] );
		[ $action, $tier ] = self::decide( $ev, self::parse_plan_map( (string) get_option( self::OPT_PLAN_MAP, '' ) ) );
		$user    = '' !== $ev['email'] ? get_user_by( 'email', $ev['email'] ) : false;
		$uid     = $user ? (int) $user->ID : 0;
		$outcome = $this->apply( $uid, $action, $tier, $ev );
		$wpdb->insert( self::table(), [
			'received' => gmdate( 'Y-m-d H:i:s' ), 'body_hash' => $hash, 'event_type' => substr( $ev['type'], 0, 64 ),
			'event_id' => substr( $ev['event_id'], 0, 128 ), 'email' => substr( $ev['email'], 0, 190 ), 'user_id' => $uid,
			'action' => $action, 'tier' => $tier, 'outcome' => $outcome, 'body' => $raw,
		] );
		return new \WP_REST_Response( [ 'ok' => true, 'outcome' => $outcome ] );
	}

	private function apply( int $uid, string $action, string $tier, array $ev ): string {
		if ( 'none' === $action ) {
			return 'logged';
		}
		if ( ! $uid ) {
			return 'no_account_for_email';
		}
		if ( '' !== $ev['subscription_id'] ) {
			update_user_meta( $uid, self::META_SUB, $ev['subscription_id'] );
		}
		switch ( $action ) {
			case 'grant':
				update_user_meta( $uid, Access_Tiers::META_TIER, $tier );
				update_user_meta( $uid, self::META_STATUS, 'trialing' === $ev['status'] ? 'trialing' : 'active' );
				delete_user_meta( $uid, self::META_GRACE );
				return 'tier_set:' . $tier;
			case 'grace':
				update_user_meta( $uid, self::META_STATUS, 'past_due' );
				if ( ! get_user_meta( $uid, self::META_GRACE, true ) ) {
					update_user_meta( $uid, self::META_GRACE, time() + self::GRACE_DAYS * DAY_IN_SECONDS );
				}
				return 'grace_started';
			case 'suspend':
				update_user_meta( $uid, Access_Tiers::META_TIER, 'free' );
				update_user_meta( $uid, self::META_STATUS, 'paused' );
				return 'tier_set:free (paused)';
			case 'end':
				update_user_meta( $uid, Access_Tiers::META_TIER, 'free' );
				update_user_meta( $uid, self::META_STATUS, 'ended' );
				delete_user_meta( $uid, self::META_GRACE );
				return 'tier_set:free (ended)';
		}
		return 'logged';
	}

	/** Daily: accounts whose renewal failed and whose grace period ran out go back to Free. */
	public function end_expired_grace(): void {
		$users = get_users( [ 'meta_key' => self::META_GRACE, 'meta_value' => time(), 'meta_compare' => '<', 'meta_type' => 'NUMERIC', 'fields' => 'ID' ] );
		foreach ( $users as $uid ) {
			update_user_meta( (int) $uid, Access_Tiers::META_TIER, 'free' );
			update_user_meta( (int) $uid, self::META_STATUS, 'ended' );
			delete_user_meta( (int) $uid, self::META_GRACE );
		}
	}

	/* ---------- admin: Tools > Billing ---------- */

	public function admin_menu(): void {
		add_management_page( 'Billing (Bolt)', 'Billing (Bolt)', 'manage_options', 'pt-billing', [ $this, 'admin_page' ] );
	}

	public function admin_page(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::install();
		if ( isset( $_POST['pt_billing_save'] ) && check_admin_referer( 'pt_billing' ) ) {
			$links = [];
			foreach ( self::PAID_TIERS as $t ) {
				$u = esc_url_raw( wp_unslash( (string) ( $_POST[ 'link_' . $t ] ?? '' ) ) );
				if ( '' !== $u ) {
					$links[ $t ] = $u;
				}
			}
			update_option( self::OPT_LINKS, $links, false );
			update_option( self::OPT_PLAN_MAP, sanitize_textarea_field( wp_unslash( (string) ( $_POST['plan_map'] ?? '' ) ) ), false );
			echo '<div class="notice notice-success"><p>Saved.</p></div>';
		}
		$links = (array) get_option( self::OPT_LINKS, [] );
		echo '<div class="wrap"><h1>Billing (Bolt) — tbay.tk LLC</h1>';
		echo '<p>Environment: <code>' . esc_html( self::environment() ) . '</code> · signing secret ' . ( self::signing_secret() ? 'installed' : '<strong>not installed</strong> (run tools/billing/install-bolt-keys.sh)' ) . ' · checkout ' . ( self::checkout_open() ? 'open' : '<strong>closed</strong>' ) . '</p>';
		echo '<p>Webhook URL to enter in Bolt (Administration › Developers › Webhooks, all events): <code>' . esc_html( rest_url( PUBLICTECH_CORE_REST_NS . '/bolt/webhook' ) ) . '</code></p>';
		echo '<form method="post">';
		wp_nonce_field( 'pt_billing' );
		echo '<h2>Checkout links (from Bolt: GET /v1/subscriptions/plans → checkout_link)</h2><table class="form-table">';
		foreach ( self::PAID_TIERS as $t ) {
			echo '<tr><th>' . esc_html( ucfirst( $t ) ) . '</th><td><input type="url" class="regular-text code" name="link_' . esc_attr( $t ) . '" value="' . esc_attr( (string) ( $links[ $t ] ?? '' ) ) . '"></td></tr>';
		}
		echo '</table><h2>Plan → tier</h2><p>One per line: <code>&lt;Bolt plan id or product SKU&gt; = analyst|newsroom|institutional</code></p>';
		echo '<textarea name="plan_map" rows="5" cols="70" class="code">' . esc_textarea( (string) get_option( self::OPT_PLAN_MAP, '' ) ) . '</textarea>';
		echo '<p><button class="button button-primary" name="pt_billing_save" value="1">Save</button></p></form>';
		$rows = $wpdb->get_results( 'SELECT received, event_type, email, user_id, action, tier, outcome FROM ' . self::table() . ' ORDER BY id DESC LIMIT 50', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		echo '<h2>Recent webhook events</h2><table class="widefat striped"><thead><tr><th>Received (UTC)</th><th>Event</th><th>Email</th><th>User</th><th>Action</th><th>Tier</th><th>Outcome</th></tr></thead><tbody>';
		foreach ( (array) $rows as $r ) {
			echo '<tr>';
			foreach ( $r as $v ) {
				echo '<td>' . esc_html( (string) $v ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}
}
