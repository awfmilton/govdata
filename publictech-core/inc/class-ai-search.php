<?php
/**
 * AI search and plain-English search over every table in grantconts. Read-only.
 *
 *   POST /publictech/v1/ask   { question, mode: "ai" | "nlp" }
 *   GET  /publictech/v1/ask/status
 *
 * AI search (Gemini, model PUBLICTECH_AI_MODEL, key PUBLICTECH_GEMINI_API_KEY in wp-config): the model is given the
 * question and the schema catalog (grantconts.ai_schema_catalog: tables, columns, indexes, category codes; no data
 * rows) and returns ONE read-only query plus a high-level explanation written from the schema. The query runs
 * here; its rows go to the visitor and are never sent to the model. Questions about what was said in Parliament go
 * to the Hansard search (hansard.govdata.ca) instead of SQL.
 *
 * Read-only, three ways: the database account (pt_read) has SELECT only; the query must pass validate_sql()
 * (one SELECT/WITH statement, tables from the catalog, no writes, locks, files or system schemas); it runs inside
 * START TRANSACTION READ ONLY with a 12-second MAX_EXECUTION_TIME and at most 100 rows.
 *
 * Quotas (owner, 2026-11-30): anonymous visitors and free accounts get ONE AI question each, tracked by IP and by
 * account, and all free questions together are capped at 50 a day; Newsroom 50 a day; Institutional unlimited; Analyst 10 a day; trials of paid tiers 10 a day, with a
 * countdown nudge after every answer (owner, 2026-11-30). IPs
 * and CIDR ranges in the pt_ai_blocked_ips option are refused. Plain-English search (mode "nlp") never calls the
 * model and is free, subject to the site throttle.
 *
 * Non-commercial data (owner, 2026-12-05): a question whose query reads any table from a publisher that allows
 * non-commercial use only (Access_Tiers::is_nc_table: Parliament, IRB, CBSA, IRCC web pages), or that goes to the
 * Hansard search, never counts toward a tier quota, mixed queries included, and is answered even when the person's
 * quota is used up. The decision is made after validate_sql, from the tables the query actually reads. The same
 * throttle applies to everyone on every tier: NC_DAILY such questions a day per account or IP, plus the site
 * throttle and the IP block list.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class AI_Search {

	public const OPT_BLOCKED     = 'pt_ai_blocked_ips';
	public const FREE_DAILY_CAP  = 50;
	public const ROW_LIMIT       = 100;
	public const QUERY_TIMEOUT_MS = 12000;
	public const DEFAULT_MODEL   = 'gemini-4-neon';

	/** How long an AI answer stays available to the chart builder (its rows, at most ROW_LIMIT). */
	public const ANSWER_TTL      = 30 * DAY_IN_SECONDS;

	/** Non-commercial questions a day per account or IP: the same anti-bot throttle on every tier. */
	public const NC_DAILY        = 50;
	public const NC_NOTE_ONLY    = 'This question used only non-commercial data, so it did not count toward your limit.';
	public const NC_NOTE_MIXED   = 'This question used non-commercial data, so it did not count toward your limit.';
	public const NC_STATUS_NOTE  = 'Questions about Parliament, refugee claims and border data are always free and never count toward your limit.';

	/*
	 * No bulk export (owner rule, 2026-11-30): AI search is for insights and the related raw data, not downloads.
	 * It may describe tables (size, structure) and query anything, but it never returns a whole table, a large share
	 * of one, or batches that add up to one. Enforced here, not left to the model.
	 */
	public const RAW_SHARE_MAX    = 0.25;   // a raw (non-aggregate) result may hold at most this share of its table
	public const RAW_SMALL_TABLE  = 20;     // ... and at most this many rows when the table is small
	public const RAW_BUDGET_30D   = 2000;   // raw rows per person (account or IP) per table in 30 days
	public const BULK_MESSAGE     = 'AI search is for insights and the raw data behind them, not for downloading tables. This query would return a large share of a table, so only its size is shown. Ask a narrower question or a summary (totals, counts, top 10). Need the whole dataset? Buy the cleaned version in the govdata.ca Data Store (/data-store/), or download the original free from the official government source (/docs/data-sources/).';

	/** Questions a day per account; null = unlimited. Tiers not listed get the free allowance. */
	public const AI_TIER_DAILY = [
		'institutional' => null,
		'newsroom'      => 50,
		'analyst'       => 10,
		'trial'         => 10,      // any running trial of a paid tier
	];

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		add_action( 'admin_menu', [ $this, 'admin_menu' ] );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pt_ai_usage';
	}

	/** Usage log; created on first use. */
	public static function install(): void {
		global $wpdb;
		if ( get_option( 'pt_ai_usage_db' ) === '3' ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created DATETIME NOT NULL,
			day DATE NOT NULL,
			ip_hash CHAR(64) NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			tier VARCHAR(32) NOT NULL,
			free TINYINT(1) NOT NULL DEFAULT 0,
			mode VARCHAR(8) NOT NULL,
			question TEXT NOT NULL,
			action VARCHAR(16) NOT NULL DEFAULT '',
			query TEXT NULL,
			status VARCHAR(32) NOT NULL,
			rows_returned INT NOT NULL DEFAULT 0,
			raw TINYINT(1) NOT NULL DEFAULT 0,
			main_table VARCHAR(64) NOT NULL DEFAULT '',
			nc TINYINT(1) NOT NULL DEFAULT 0,
			ms INT NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY day_free (day, free),
			KEY ip_hash (ip_hash),
			KEY user_day (user_id, day),
			KEY raw_table (main_table, raw, created)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'pt_ai_usage_db', '3', false );
	}

	public function routes(): void {
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/ask', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'ask' ],
		] );
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/ask/cached', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'ask_cached' ],
		] );
		// A recorded answer, for the chart builder ("Chart this" on an AI answer). Signed-in accounts only.
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/ask/answer/(?P<qid>[a-f0-9]{32})', [
			'methods'             => 'GET',
			'permission_callback' => static fn( \WP_REST_Request $r ) => is_user_logged_in() && Security::verify_request( $r ),
			'callback'            => [ $this, 'answer' ],
		] );
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/ask/status', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'status' ],
		] );
	}

	/* ---------- who may ask ---------- */

	private static function ip_hash( string $ip ): string {
		return hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
	}

	/** True when $ip is listed in the block list (single addresses or CIDR ranges, IPv4 or IPv6). */
	public static function is_blocked( string $ip ): bool {
		$list = preg_split( '/[\s,]+/', (string) get_option( self::OPT_BLOCKED, '' ), -1, PREG_SPLIT_NO_EMPTY );
		$bin  = @inet_pton( $ip );
		if ( false === $bin ) {
			return false;
		}
		foreach ( (array) $list as $entry ) {
			[ $net, $bits ] = array_pad( explode( '/', $entry, 2 ), 2, null );
			$nb = @inet_pton( $net );
			if ( false === $nb || strlen( $nb ) !== strlen( $bin ) ) {
				continue;
			}
			$bits = null === $bits ? strlen( $nb ) * 8 : max( 0, min( strlen( $nb ) * 8, (int) $bits ) );
			$bytes = intdiv( $bits, 8 );
			if ( substr( $bin, 0, $bytes ) !== substr( $nb, 0, $bytes ) ) {
				continue;
			}
			$rem = $bits % 8;
			if ( $rem && ( ( ord( $bin[ $bytes ] ) ^ ord( $nb[ $bytes ] ) ) & ( 0xFF << ( 8 - $rem ) ) & 0xFF ) ) {
				continue;
			}
			return true;
		}
		return false;
	}

	/** The tier that governs AI questions: trials of paid tiers count as free. */
	private static function ai_tier( int $uid ): string {
		if ( ! $uid ) {
			return 'anonymous';
		}
		$tiers = Access_Tiers::instance();
		$tier  = $tiers->user_tier( $uid );
		if ( $tiers->active_trial( $uid ) ) {
			return 'trial';
		}
		return $tier;
	}

	/** For a trial account: which tier, until when, and its AI questions left today; null otherwise. */
	private function trial_info( int $uid, ?int $remaining ): ?array {
		$trial = $uid ? Access_Tiers::instance()->active_trial( $uid ) : null;
		if ( ! $trial ) {
			return null;
		}
		$label = (string) ( Access_Tiers::instance()->tiers()[ $trial['tier'] ]['label'] ?? ucfirst( $trial['tier'] ) );
		$limit = (int) self::AI_TIER_DAILY['trial'];
		$left  = max( 0, (int) $remaining );
		return [
			'tier' => $label, 'expires' => gmdate( 'Y-m-d', (int) $trial['expires'] ), 'limit' => $limit, 'remaining' => $left,
			'pricing' => self::pricing_url(),
			'message' => 0 === $left
				? sprintf(
					/* translators: 1: tier name, 2: daily limit */
					__( 'You’re on a free trial of %1$s, and you’ve used all %2$d of today’s AI questions. Subscribe to keep asking: AI search costs us for every question.', 'publictech-core' ),
					$label, $limit )
				: sprintf(
					/* translators: 1: tier name, 2: questions left, 3: daily limit, 4: trial end date */
					_n( 'You’re on a free trial of %1$s. You have %2$d of %3$d AI questions left today (trial ends %4$s). Subscribe to keep asking without the trial limit.',
						'You’re on a free trial of %1$s. You have %2$d of %3$d AI questions left today (trial ends %4$s). Subscribe to keep asking without the trial limit.', $left, 'publictech-core' ),
					$label, $left, $limit, gmdate( 'j M Y', (int) $trial['expires'] ) ),
		];
	}

	/**
	 * Can this visitor ask an AI question now? -> [ok, reason, remaining|null, free].
	 * reason: blocked | free_used | free_cap | tier_cap | not_configured
	 */
	public function allowance( int $uid, string $ip ): array {
		global $wpdb;
		self::install();
		$t     = self::table();
		$tier  = self::ai_tier( $uid );
		$today = gmdate( 'Y-m-d' );
		if ( self::is_blocked( $ip ) ) {
			return [ false, 'blocked', 0, false, $tier ];
		}
		if ( array_key_exists( $tier, self::AI_TIER_DAILY ) ) {
			$cap = self::AI_TIER_DAILY[ $tier ];
			if ( null === $cap ) {
				return [ true, '', null, false, $tier ];
			}
			$used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE user_id = %d AND day = %s AND mode = 'ai' AND " . self::COUNTED . "", $uid, $today ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $used < $cap ? [ true, '', $cap - $used, false, $tier ] : [ false, 'tier_cap', 0, false, $tier ];
		}
		// Free: one question per IP and per account, ever; and 50 free questions a day across the site.
		$h    = self::ip_hash( $ip );
		$used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE free = 1 AND mode = 'ai' AND " . self::COUNTED . " AND ( ip_hash = %s OR ( %d > 0 AND user_id = %d ) )", $h, $uid, $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $used > 0 ) {
			return [ false, 'free_used', 0, true, $tier ];
		}
		$today_free = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE day = %s AND free = 1 AND mode = 'ai' AND " . self::COUNTED, $today ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $today_free >= self::FREE_DAILY_CAP ) {
			return [ false, 'free_cap', 0, true, $tier ];
		}
		return [ true, '', 1, true, $tier ];
	}

	/** SQL condition for usage rows that count toward a quota: answered, not non-commercial, not turned away. */
	private const COUNTED = "status NOT IN ('refused', 'paywall', 'cache', 'similar_offered') AND nc = 0";

	/**
	 * May this visitor ask a non-commercial question now? The same throttle on every tier: NC_DAILY a day per account
	 * or IP, counting non-commercial answers and questions turned away after planning ('paywall').
	 */
	public function nc_allowance( int $uid, string $ip ): bool {
		global $wpdb;
		self::install();
		$t    = self::table();
		$used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE day = %s AND mode = 'ai' AND ( nc = 1 OR status = 'paywall' ) AND status NOT IN ('refused', 'cache', 'similar_offered') AND ( ip_hash = %s OR ( %d > 0 AND user_id = %d ) )", gmdate( 'Y-m-d' ), self::ip_hash( $ip ), $uid, $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return ! self::is_blocked( $ip ) && $used < self::NC_DAILY;
	}

	/** Where the paywall sends people. No pricing page exists yet (2026-11-30); filter it once one does. */
	public static function pricing_url(): string {
		return (string) apply_filters( 'publictech_pricing_url', home_url( '/profile/' ) );
	}

	public static function configured(): bool {
		return '' !== self::api_key();
	}

	private static function api_key(): string {
		return defined( 'PUBLICTECH_GEMINI_API_KEY' ) ? (string) PUBLICTECH_GEMINI_API_KEY : '';
	}

	private static function model(): string {
		$m = defined( 'PUBLICTECH_AI_MODEL' ) ? (string) PUBLICTECH_AI_MODEL : self::DEFAULT_MODEL;
		return preg_match( '/^[a-z0-9.\-]+$/', $m ) ? $m : self::DEFAULT_MODEL;
	}

	public static function paywall_message( string $reason, string $tier = '' ): string {
		switch ( $reason ) {
			case 'blocked':
				return __( 'AI search is not available from this network.', 'publictech-core' );
			case 'free_cap':
				return __( 'Today’s free AI questions have all been used. AI search isn’t free: it costs us for every question. Choose a paid tier to keep asking, or try plain-English search, which is free.', 'publictech-core' );
			case 'tier_cap':
				if ( 'trial' === $tier ) {
					return sprintf( __( 'You’re on a free trial, and you’ve used all %d of today’s AI questions. Subscribe to keep asking: AI search costs us for every question.', 'publictech-core' ), (int) self::AI_TIER_DAILY['trial'] );
				}
				return sprintf(
					/* translators: %d: daily limit */
					__( 'You’ve asked the %d AI questions your tier allows today. Questions reset at midnight UTC; the Institutional tier has no daily limit.', 'publictech-core' ),
					(int) ( self::AI_TIER_DAILY[ $tier ] ?? 0 ) );
			case 'not_configured':
				return __( 'AI search is being set up. Plain-English search works now.', 'publictech-core' );
			default:
				return __( 'You’ve used your free AI question. AI search isn’t free: every question costs us to run. Choose a paid tier to ask more. Plain-English search stays free.', 'publictech-core' );
		}
	}

	public function status( \WP_REST_Request $req ): \WP_REST_Response {
		$uid = get_current_user_id();
		[ $ok, $reason, $remaining, $free, $tier ] = $this->allowance( $uid, client_ip() );
		if ( ! self::configured() ) {
			[ $ok, $reason ] = [ false, 'not_configured' ];
		}
		return new \WP_REST_Response( [
			'ai'        => $ok, 'reason' => $reason, 'remaining' => $remaining, 'free' => $free, 'tier' => $tier,
			'message'   => $ok ? '' : self::paywall_message( $reason, $tier ), 'row_limit' => self::ROW_LIMIT,
			'trial'     => 'trial' === $tier ? $this->trial_info( $uid, $remaining ) : null,
			'nc_note'   => __( self::NC_STATUS_NOTE, 'publictech-core' ), // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		] );
	}

	/* ---------- asking ---------- */

	public function ask( \WP_REST_Request $req ): \WP_REST_Response {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			return new \WP_REST_Response( [ 'error' => 'rate_limited', 'message' => $gate->get_error_message() ], 429 );
		}
		$body     = (array) $req->get_json_params();
		$question = trim( sanitize_textarea_field( (string) ( $body['question'] ?? '' ) ) );
		$mode     = 'ai' === ( $body['mode'] ?? '' ) ? 'ai' : 'nlp';
		if ( '' === $question || mb_strlen( $question ) > 600 ) {
			return new \WP_REST_Response( [ 'error' => 'question', 'message' => __( 'Ask a question of up to 600 characters.', 'publictech-core' ) ], 400 );
		}
		$uid   = get_current_user_id();
		$ip    = client_ip();
		$fresh = ! empty( $body['fresh'] );
		if ( self::is_blocked( $ip ) ) {
			return new \WP_REST_Response( [ 'error' => 'blocked', 'message' => self::paywall_message( 'blocked' ) ], 403 );
		}
		$qc_on = class_exists( Query_Cache::class );
		if ( 'nlp' === $mode ) {
			$t0       = microtime( true );
			$only     = preg_match( '/^[a-z0-9_]{1,64}$/', (string) ( $body['table'] ?? '' ) ) ? (string) $body['table'] : '';
			$nlp_tier = Access_Tiers::instance()->user_tier( $uid ?: null );
			$nlp_norm = $qc_on ? Query_Cache::normalize_question( $question ) : '';
			$nlp_key  = $qc_on ? Query_Cache::exact_key( 'nlp', $nlp_norm . '|' . $only ) : '';
			if ( $qc_on && ! $fresh ) {
				$hit = Query_Cache::instance()->get_exact( 'nlp', $nlp_key );
				if ( $hit && ! empty( $hit['fresh'] ) && is_array( $hit['payload'] ?? null ) ) {
					$out   = $hit['payload'];
					$as_of = class_exists( Data_Versions::class ) ? Data_Versions::as_of( (array) ( $hit['versions'] ?? [] ) ) : '';
					$out['cache'] = [
						'how'        => 'exact',
						'note'       => Query_Cache::status_line( 'exact', $as_of ),
						'data_as_of' => $as_of,
					];
					Query_Cache::instance()->touch( (int) ( $hit['id'] ?? 0 ) );
					$this->log( $uid, $ip, $nlp_tier, false, 'nlp', $question, (string) ( $out['action'] ?? '' ), null, 'cache', (int) ( $hit['row_count'] ?? 0 ), $t0 );
					return new \WP_REST_Response( $out, 200 );
				}
			}
			$out = NLP_Search::instance()->answer( $question, $only );
			if ( $qc_on && ! isset( $out['error'] ) && ! Query_Cache::has_personal_info( $question ) ) {
				$src_alias  = Riding_Cache_Warmer::source_alias();
				$nlp_tables = [];
				$nlp_rows   = 0;
				foreach ( (array) ( $out['sections'] ?? [] ) as $sec ) {
					if ( is_array( $sec ) ) {
						$tname = strtolower( trim( (string) ( $sec['table'] ?? '' ) ) );
						if ( '' !== $tname && preg_match( '/^[a-z0-9_]{1,64}$/', $tname ) ) {
							$nlp_tables[ $src_alias . '.' . $tname ] = true;
						}
						$nlp_rows += count( (array) ( $sec['rows'] ?? [] ) );
					}
				}
				if ( $nlp_tables ) {
					try {
						Query_Cache::instance()->store( 'nlp', $nlp_key, [
							'question'  => $question,
							'norm'      => $nlp_norm,
							'sig'       => Query_Cache::hard_signature( $question ),
							'refs'      => array_keys( $nlp_tables ),
							'payload'   => $out,
							'row_count' => $nlp_rows,
						] );
					} catch ( \Throwable $e ) {
						error_log( '[publictech] nlp cache store: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
					}
				}
			}
			$this->log( $uid, $ip, $nlp_tier, false, 'nlp', $question, $out['action'] ?? '', $out['query'] ?? null, isset( $out['error'] ) ? 'error' : 'ok', count( (array) ( $out['rows'] ?? [] ) ), $t0 );
			return new \WP_REST_Response( $out, isset( $out['error'] ) ? 422 : 200 );
		}

		$t0          = microtime( true );
		$ai_norm     = $qc_on ? Query_Cache::normalize_question( $question ) : '';
		$ai_key      = $qc_on ? Query_Cache::exact_key( 'ai', $ai_norm ) : '';
		$has_pii     = $qc_on ? Query_Cache::has_personal_info( $question ) : false;
		$ai_vec      = null;
		$ai_embedded = false;

		if ( $qc_on && ! $fresh ) {
			$hit = Query_Cache::instance()->get_exact( 'ai', $ai_key );
			if ( $hit && ! empty( $hit['fresh'] ) ) {
				return $this->serve_cached_ai( $hit, 'exact', $uid, $ip, $t0, $question );
			}
			if ( ! $has_pii ) {
				$ai_vec      = Query_Cache::instance()->embed( $question );
				$ai_embedded = true;
				if ( is_array( $ai_vec ) && $ai_vec ) {
					$sim = Query_Cache::instance()->find_similar( $question, $ai_vec );
					if ( is_array( $sim ) && ! empty( $sim['id'] ) ) {
						$sim_versions = ( isset( $sim['versions'] ) && is_array( $sim['versions'] ) )
							? $sim['versions']
							: ( ( $se = Query_Cache::instance()->get( (int) $sim['id'] ) ) ? (array) ( $se['versions'] ?? [] ) : [] );
						$as_of    = class_exists( Data_Versions::class ) ? Data_Versions::as_of( $sim_versions ) : '';
						$asked_at = self::nice_date( (string) ( $sim['created'] ?? '' ) );
						$sim_q    = (string) ( $sim['question'] ?? '' );
						$sim_end  = preg_match( '/[?.!]$/u', rtrim( $sim_q ) ) ? '' : '.';   // no "?." when the question ends a sentence
						$tier_now = self::ai_tier( $uid );
						$free_now = ! array_key_exists( $tier_now, self::AI_TIER_DAILY );
						$this->log( $uid, $ip, $tier_now, $free_now, 'ai', $question, 'similar', null, 'similar_offered', 0, $t0 );
						return new \WP_REST_Response( [
							'mode'    => 'ai',
							'action'  => 'similar',
							'similar' => [
								'cache_id'   => (int) $sim['id'],
								'question'   => $sim_q,
								'asked_at'   => $asked_at,
								'data_as_of' => $as_of,
							],
							'message' => sprintf(
								/* translators: %s: similar question previously asked */
								__( 'Similar question answered before: %s Use it?', 'publictech-core' ),
								rtrim( $sim_q ) . $sim_end
							),
						], 200 );
					}
				}
			}
		}

		if ( ! self::configured() ) {
			return new \WP_REST_Response( [ 'error' => 'not_configured', 'message' => self::paywall_message( 'not_configured' ) ], 503 );
		}
		[ $ok, $reason, $remaining, $free, $tier ] = $this->allowance( $uid, $ip );
		// Quota used up: the question may still be answered if it turns out to use non-commercial data (decided after
		// planning, from the tables the query reads). Otherwise it is turned away with the paywall message, uncounted.
		$nc_only = ! $ok && in_array( $reason, [ 'free_used', 'free_cap', 'tier_cap' ], true ) && $this->nc_allowance( $uid, $ip );
		if ( ! $ok && ! $nc_only ) {
			return $this->paywall_response( $reason, $tier, $uid );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$catalog = $this->catalog();
		if ( ! $catalog ) {
			return new \WP_REST_Response( [ 'error' => 'unavailable', 'message' => __( 'Search is temporarily unavailable.', 'publictech-core' ) ], 503 );
		}
		$plan = $this->plan( $question, $catalog );
		if ( is_wp_error( $plan ) ) {
			// A model failure is not charged to the visitor's allowance.
			$this->log( $uid, $ip, $tier, $free, 'ai', $question, '', null, 'refused', 0, $t0 );
			return new \WP_REST_Response( [ 'error' => 'model', 'message' => __( 'The AI could not plan a query for that question. Try rephrasing it.', 'publictech-core' ) ], 502 );
		}
		$out = [
			'mode'        => 'ai',
			'action'      => $plan['action'],
			'title'       => (string) ( $plan['title'] ?? '' ),
			'explanation' => (string) ( $plan['explanation'] ?? '' ),
			'columns_explained' => array_slice( (array) ( $plan['columns'] ?? [] ), 0, 40 ),
			'caveats'     => array_slice( array_map( 'strval', (array) ( $plan['caveats'] ?? [] ) ), 0, 6 ),
			'row_limit'   => self::ROW_LIMIT,
		];
		if ( 'sql' === $plan['action'] ) {
			$sql = self::validate_sql( (string) ( $plan['sql'] ?? '' ), $catalog );
			$res = is_wp_error( $sql ) ? $sql : self::run_sql( $sql );
			if ( is_wp_error( $res ) ) {
				// One repair: the model sees the error message only (never data) and may correct its query.
				$detail = 'pt_sql' === $res->get_error_code() ? 'it failed the read-only check (' . $res->get_error_message() . ')' : 'the database said: ' . self::last_db_error();
				$fix    = $this->plan( $question, $catalog, [ (string) ( $plan['_raw'] ?? '' ), $detail ] );
				if ( ! is_wp_error( $fix ) && 'sql' === ( $fix['action'] ?? '' ) ) {
					$plan = $fix;
					foreach ( [ 'title', 'explanation' ] as $k ) {
						$out[ $k ] = (string) ( $fix[ $k ] ?? $out[ $k ] );
					}
					$out['columns_explained'] = array_slice( (array) ( $fix['columns'] ?? [] ), 0, 40 );
					$out['caveats']           = array_slice( array_map( 'strval', (array) ( $fix['caveats'] ?? [] ) ), 0, 6 );
					$sql = self::validate_sql( (string) ( $fix['sql'] ?? '' ), $catalog );
					$res = is_wp_error( $sql ) ? $sql : self::run_sql( $sql );
				}
			}
			if ( is_wp_error( $res ) ) {
				$rejected = 'pt_sql' === $res->get_error_code();
				$out += [ 'error' => $rejected ? 'query_rejected' : 'query_failed',
					'message' => $rejected ? __( 'The query the AI designed was not a safe read-only query, so it was not run. Try rephrasing.', 'publictech-core' ) : $res->get_error_message(),
					'query' => is_string( $sql ) ? $sql : (string) ( $plan['sql'] ?? '' ) ];
				$nc = self::nc_scope( self::sql_tables( $out['query'], $catalog ) );
				if ( $nc_only && '' === $nc ) {
					$this->log( $uid, $ip, $tier, $free, 'ai', $question, 'sql', $out['query'], 'paywall', 0, $t0 );
					return $this->paywall_response( $reason, $tier, $uid );
				}
				if ( '' !== $nc && ! $nc_only && ! $this->nc_allowance( $uid, $ip ) ) {
					$nc = '';      // over the everyone-throttle: an ordinary question
				}
				$this->log( $uid, $ip, $tier, $free, 'ai', $question, 'sql', $out['query'], $rejected ? 'rejected' : 'failed', 0, $t0, false, '', '' !== $nc );
				$out += self::nc_fields( $nc );
				$out['trial'] = 'trial' === $tier ? $this->trial_info( $uid, $this->allowance( $uid, $ip )[2] ) : null;
				return new \WP_REST_Response( $out, 422 );
			}
			$out['query'] = $sql;
			$nc_tables    = self::sql_tables( $sql, $catalog );
			if ( $nc_only && '' === self::nc_scope( $nc_tables ) ) {
				$this->log( $uid, $ip, $tier, $free, 'ai', $question, 'sql', $sql, 'paywall', 0, $t0 );
				return $this->paywall_response( $reason, $tier, $uid );
			}
			$main         = self::main_table( $sql );
			$raw          = ! self::is_aggregate( $sql );
			if ( $raw && ! $this->raw_allowed( $main, count( $res['rows'] ), $catalog, $uid, $ip ) ) {
				$nc = $this->nc_decide( $nc_tables, $nc_only, $uid, $ip );
				$out += [ 'withheld' => true, 'message' => __( self::BULK_MESSAGE, 'publictech-core' ), // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
					'withheld_rows' => count( $res['rows'] ), 'fields' => $res['fields'], 'rows' => [] ] + self::nc_fields( $nc );
				$this->log( $uid, $ip, $tier, $free, 'ai', $question, 'sql', $sql, 'withheld', 0, $t0, true, $main, '' !== $nc );
				$out['trial'] = 'trial' === $tier ? $this->trial_info( $uid, $this->allowance( $uid, $ip )[2] ) : null;
				$out['ms']    = (int) round( ( microtime( true ) - $t0 ) * 1000 );
				return new \WP_REST_Response( $out );
			}
			$out += $res;
			$out['_raw_table'] = $raw ? $main : '';
		} elseif ( 'hansard' === $plan['action'] ) {
			$nc_tables = [ 'op_hansards_statement' => 'grantconts' ];      // House of Commons debates
			$out      += $this->run_hansard( (array) ( $plan['hansard'] ?? [] ) );
		} elseif ( 'describe' === $plan['action'] ) {
			$nc_tables = [];
			foreach ( (array) ( $plan['describe_tables'] ?? [] ) as $dt ) {
				$nc_tables[ strtolower( (string) $dt ) ] = self::table_db( (string) $dt, $catalog );
			}
			if ( $nc_only && '' === self::nc_scope( $nc_tables ) ) {
				$this->log( $uid, $ip, $tier, $free, 'ai', $question, 'describe', null, 'paywall', 0, $t0 );
				return $this->paywall_response( $reason, $tier, $uid );
			}
			$out += self::describe( (array) ( $plan['describe_tables'] ?? [] ), $catalog );
		} else {
			if ( $nc_only ) {
				$this->log( $uid, $ip, $tier, $free, 'ai', $question, (string) $plan['action'], null, 'paywall', 0, $t0 );
				return $this->paywall_response( $reason, $tier, $uid );
			}
			$out['message'] = (string) ( $plan['explanation'] ?? __( 'This question can’t be answered from govdata’s data.', 'publictech-core' ) );
			$out['rows']    = [];
			$out['fields']  = [];
		}
		$raw_table = (string) ( $out['_raw_table'] ?? '' );
		unset( $out['_raw_table'] );
		$nc   = $this->nc_decide( $nc_tables ?? [], $nc_only, $uid, $ip );
		$out += self::nc_fields( $nc );
		$this->log( $uid, $ip, $tier, $free, 'ai', $question, $plan['action'], $out['query'] ?? null, 'ok', count( (array) ( $out['rows'] ?? [] ) ), $t0, '' !== $raw_table, $raw_table, '' !== $nc );
		$after = $this->allowance( $uid, $ip );
		$out['remaining'] = $after[2];
		// A free (non-commercial) answer is not followed by a sales nudge: its note already says it did not count.
		$out['next']      = $after[0] || '' !== $nc ? '' : self::paywall_message( $after[1], $tier );
		$out['trial']     = 'trial' === $tier ? $this->trial_info( $uid, $after[2] ) : null;
		$out['ms']        = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( 'sql' === $plan['action'] && ! empty( $out['rows'] ) && empty( $out['withheld'] ) ) {
			$out['query_id'] = self::remember_answer( $uid, $out, [ 'question' => $question ] );
		}
		if ( $qc_on && 'sql' === $plan['action'] && empty( $out['withheld'] ) && empty( $out['error'] ) && ! $has_pii ) {
			if ( ! $ai_embedded ) {
				$ai_vec = Query_Cache::instance()->embed( $question );
			}
			$src_alias   = Riding_Cache_Warmer::source_alias();
			$bills_alias = class_exists( Bills_DB::class ) ? Bills_DB::ALIAS : 'pt-bills';
			$refs        = [];
			foreach ( (array) ( $nc_tables ?? [] ) as $tname => $tdb ) {
				$refs[] = ( 'bills' === $tdb ? $bills_alias : $src_alias ) . '.' . $tname;
			}
			$stored_rows = array_slice( array_values( (array) ( $out['rows'] ?? [] ) ), 0, self::ROW_LIMIT );
			try {
				Query_Cache::instance()->store( 'ai', $ai_key, [
					'question'  => $question,
					'norm'      => $ai_norm,
					'sig'       => Query_Cache::hard_signature( $question ),
					'embedding' => is_array( $ai_vec ) ? $ai_vec : null,
					'sql'       => (string) ( $out['query'] ?? '' ),
					'refs'      => $refs,
					'payload'   => [
						'title'             => (string) ( $out['title'] ?? '' ),
						'explanation'       => (string) ( $out['explanation'] ?? '' ),
						'columns_explained' => (array) ( $out['columns_explained'] ?? [] ),
						'caveats'           => (array) ( $out['caveats'] ?? [] ),
						'fields'            => array_values( (array) ( $out['fields'] ?? [] ) ),
						'rows'              => $stored_rows,
						'query'             => (string) ( $out['query'] ?? '' ),
						'action'            => 'sql',
						'raw_table'         => $raw_table,
					],
					'row_count' => count( $stored_rows ),
				] );
			} catch ( \Throwable $e ) {
				error_log( '[publictech] ai cache store: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
		return new \WP_REST_Response( $out );
	}

	/** "2026-12-06 06:20:04" (UTC) => "December 6, 2026"; '' when unparseable. */
	private static function nice_date( string $utc ): string {
		$ts = '' !== $utc ? strtotime( $utc . ' UTC' ) : false;
		return false !== $ts ? gmdate( 'F j, Y', $ts ) : '';
	}

	/** POST /ask/cached { cache_id }: serve a fresh cached AI answer chosen from a similar-question offer. */
	public function ask_cached( \WP_REST_Request $req ): \WP_REST_Response {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			return new \WP_REST_Response( [ 'error' => 'rate_limited', 'message' => $gate->get_error_message() ], 429 );
		}
		$uid = get_current_user_id();
		$ip  = client_ip();
		if ( self::is_blocked( $ip ) ) {
			return new \WP_REST_Response( [ 'error' => 'blocked', 'message' => self::paywall_message( 'blocked' ) ], 403 );
		}
		$t0 = microtime( true );
		if ( ! class_exists( Query_Cache::class ) ) {
			return new \WP_REST_Response( [ 'error' => 'gone', 'message' => __( 'That cached answer is no longer available. Ask the question again.', 'publictech-core' ) ], 404 );
		}
		$body  = (array) $req->get_json_params();
		$cid   = (int) ( $body['cache_id'] ?? 0 );
		$entry = $cid > 0 ? Query_Cache::instance()->get( $cid ) : null;
		if ( ! is_array( $entry ) || 'ai' !== ( $entry['kind'] ?? '' ) ) {
			return new \WP_REST_Response( [ 'error' => 'gone', 'message' => __( 'That cached answer is no longer available. Ask the question again.', 'publictech-core' ) ], 404 );
		}
		if ( empty( $entry['fresh'] ) ) {
			return new \WP_REST_Response( [ 'error' => 'stale', 'message' => __( 'The data has changed since that answer. Ask again for a fresh one.', 'publictech-core' ) ], 409 );
		}
		return $this->serve_cached_ai( $entry, 'similar', $uid, $ip, $t0 );
	}

	/** Serve a fresh cached AI answer (exact hit or chosen similar answer) with anti-bulk and nc rules applied. */
	private function serve_cached_ai( array $entry, string $how, int $uid, string $ip, float $t0, string $logged_question = '' ): \WP_REST_Response {
		$payload   = is_array( $entry['payload'] ?? null ) ? $entry['payload'] : [];
		$rows      = array_slice( array_values( (array) ( $payload['rows'] ?? [] ) ), 0, self::ROW_LIMIT );
		$fields    = array_values( (array) ( $payload['fields'] ?? [] ) );
		$raw_table = (string) ( $payload['raw_table'] ?? '' );
		$query     = (string) ( $payload['query'] ?? ( $entry['sql_text'] ?? '' ) );
		$log_q     = '' !== $logged_question ? $logged_question : (string) ( $entry['question'] ?? '' );
		$tier      = self::ai_tier( $uid );
		$free      = ! array_key_exists( $tier, self::AI_TIER_DAILY );

		$bills_alias = class_exists( Bills_DB::class ) ? Bills_DB::ALIAS : 'pt-bills';
		$nc_tables   = [];
		foreach ( (array) ( $entry['refs'] ?? [] ) as $ref ) {
			$ref = (string) $ref;
			if ( str_contains( $ref, '.' ) ) {
				[ $alias, $tname ] = explode( '.', $ref, 2 );
			} else {
				$alias = '';
				$tname = $ref;
			}
			$tname = strtolower( trim( $tname ) );
			if ( '' !== $tname ) {
				$nc_tables[ $tname ] = ( $bills_alias === $alias || 'govdata_bills' === $alias || 'bills' === $alias ) ? 'bills' : 'grantconts';
			}
		}
		$nc = self::nc_scope( $nc_tables );

		$versions = (array) ( $entry['versions'] ?? [] );
		$as_of    = class_exists( Data_Versions::class ) ? Data_Versions::as_of( $versions ) : '';
		$asked_at = self::nice_date( (string) ( $entry['created'] ?? '' ) );

		$out = [
			'mode'              => 'ai',
			'action'            => 'sql',
			'title'             => (string) ( $payload['title'] ?? '' ),
			'explanation'       => (string) ( $payload['explanation'] ?? '' ),
			'columns_explained' => array_slice( (array) ( $payload['columns_explained'] ?? [] ), 0, 40 ),
			'caveats'           => array_slice( array_map( 'strval', (array) ( $payload['caveats'] ?? [] ) ), 0, 6 ),
			'row_limit'         => self::ROW_LIMIT,
			'query'             => $query,
			'cache'             => [
				'how'        => $how,
				'note'       => Query_Cache::status_line( $how, $as_of ),
				'asked_at'   => $asked_at,
				'data_as_of' => $as_of,
			],
		];

		if ( '' !== $raw_table ) {
			$catalog = $this->catalog() ?: [ 'tables' => [] ];
			if ( ! $this->raw_allowed( $raw_table, count( $rows ), $catalog, $uid, $ip ) ) {
				$out += [
					'withheld'      => true,
					'message'       => __( self::BULK_MESSAGE, 'publictech-core' ), // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
					'withheld_rows' => count( $rows ),
					'fields'        => $fields,
					'rows'          => [],
				] + self::nc_fields( $nc );
				$this->log( $uid, $ip, $tier, $free, 'ai', $log_q, 'sql', $query, 'withheld', 0, $t0, true, $raw_table, '' !== $nc );
				$out['trial'] = 'trial' === $tier ? $this->trial_info( $uid, $this->allowance( $uid, $ip )[2] ) : null;
				$out['ms']    = (int) round( ( microtime( true ) - $t0 ) * 1000 );
				return new \WP_REST_Response( $out );
			}
		}

		$out['fields'] = $fields;
		$out['rows']   = $rows;
		$out          += self::nc_fields( $nc );
		Query_Cache::instance()->touch( (int) ( $entry['id'] ?? 0 ) );
		$this->log( $uid, $ip, $tier, $free, 'ai', $log_q, 'sql', $query, 'cache', count( $rows ), $t0, '' !== $raw_table, $raw_table, '' !== $nc );
		$after            = $this->allowance( $uid, $ip );
		$out['remaining'] = $after[2];
		$out['next']      = $after[0] || '' !== $nc ? '' : self::paywall_message( $after[1], $tier );
		$out['trial']     = 'trial' === $tier ? $this->trial_info( $uid, $after[2] ) : null;
		$out['ms']        = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! empty( $out['rows'] ) ) {
			$out['query_id'] = self::remember_answer( $uid, $out, [ 'question' => $log_q, 'refs' => (array) ( $entry['refs'] ?? [] ) ] );
		}
		return new \WP_REST_Response( $out );
	}

	/**
	 * Keep an answer's rows on the server so the chart builder can chart it (/chart-builder/?fromAI=<query_id>).
	 * The id is random and signed, so it cannot be guessed; reading it back needs a signed-in account.
	 */
	public static function remember_answer( int $uid, array $out, array $extra = [] ): string {
		$qid = substr( hash_hmac( 'sha256', $uid . '|' . (string) ( $out['query'] ?? '' ) . '|' . bin2hex( random_bytes( 8 ) ), wp_salt( 'auth' ) . '|pt-ai-answer' ), 0, 32 );
		set_transient( 'pt_ai_ans_' . $qid, [
			'title'  => (string) ( $out['title'] ?? '' ),
			'fields' => array_values( (array) ( $out['fields'] ?? [] ) ),
			'rows'   => array_slice( array_values( (array) $out['rows'] ), 0, self::ROW_LIMIT ),
			'query'  => (string) ( $out['query'] ?? '' ),
			'nc'     => $out['nc'] ?? false,
			'at'     => gmdate( 'c' ),
			// For a shared page (Shared_Queries): what was asked and how the answer explains itself.
			'question'          => (string) ( $extra['question'] ?? '' ),
			'refs'              => array_values( array_map( 'strval', (array) ( $extra['refs'] ?? [] ) ) ),
			'explanation'       => (string) ( $out['explanation'] ?? '' ),
			'caveats'           => array_values( array_map( 'strval', (array) ( $out['caveats'] ?? [] ) ) ),
			'columns_explained' => array_values( (array) ( $out['columns_explained'] ?? [] ) ),
		], self::ANSWER_TTL );
		return $qid;
	}

	/** GET /ask/answer/{qid}: a recorded answer's title, fields and rows. */
	public function answer( \WP_REST_Request $req ): \WP_REST_Response {
		$a = get_transient( 'pt_ai_ans_' . (string) $req['qid'] );
		if ( ! is_array( $a ) ) {
			return new \WP_REST_Response( [ 'error' => 'gone', 'message' => __( 'That answer is no longer stored. Ask the question again, then chart it.', 'publictech-core' ) ], 404 );
		}
		return new \WP_REST_Response( $a );
	}

	private function log( int $uid, string $ip, string $tier, bool $free, string $mode, string $q, string $action, ?string $query, string $status, int $rows, float $t0, bool $raw = false, string $main_table = '', bool $nc = false ): void {
		global $wpdb;
		self::install();
		$wpdb->insert( self::table(), [
			'created' => gmdate( 'Y-m-d H:i:s' ), 'day' => gmdate( 'Y-m-d' ), 'ip_hash' => self::ip_hash( $ip ),
			'user_id' => $uid, 'tier' => $tier, 'free' => $free ? 1 : 0, 'mode' => $mode,
			'question' => mb_substr( $q, 0, 600 ), 'action' => $action, 'query' => $query ? mb_substr( $query, 0, 4000 ) : null,
			'status' => $status, 'rows_returned' => $rows, 'ms' => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
			'raw' => $raw ? 1 : 0, 'main_table' => substr( $main_table, 0, 64 ), 'nc' => $nc ? 1 : 0,
		] );
	}

	/** The 402 the visitor gets when their quota is used up and the question did not use non-commercial data. */
	private function paywall_response( string $reason, string $tier, int $uid ): \WP_REST_Response {
		return new \WP_REST_Response( [ 'error' => 'paywall', 'reason' => $reason, 'message' => self::paywall_message( $reason, $tier ),
			'nc_note' => __( self::NC_STATUS_NOTE, 'publictech-core' ), // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
			'pricing' => self::pricing_url(), 'trial' => 'trial' === $tier ? $this->trial_info( $uid, 0 ) : null ], 402 );
	}

	/* ---------- non-commercial data ---------- */

	/**
	 * Tables a query reads, as [lower-case name => 'grantconts'|'bills'], from FROM and JOIN (CTE names left out).
	 * Works on any text, valid or not, so a rejected query is judged by what it tried to read.
	 */
	public static function sql_tables( string $sql, array $catalog ): array {
		$bare = preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"\\\\]|\\\\.)*\"/s", "''", $sql );
		preg_match_all( '/\bWITH\s+(?:RECURSIVE\s+)?`?(\w+)`?\s+AS\b|,\s*`?(\w+)`?\s+AS\s*\(/i', (string) $bare, $ctes );
		$cte = array_change_key_case( array_flip( array_filter( array_merge( $ctes[1], $ctes[2] ) ) ) );
		preg_match_all( '/\b(?:FROM|JOIN)\s+(?!\()`?(\w+)`?(?:\s*\.\s*`?(\w+)`?)?/i', (string) $bare, $refs, PREG_SET_ORDER );
		$out = [];
		foreach ( $refs as $r ) {
			$qual = isset( $r[2] ) && '' !== $r[2];
			$name = strtolower( $qual ? $r[2] : $r[1] );
			if ( isset( $cte[ $name ] ) || 'dual' === $name ) {
				continue;
			}
			$out[ $name ] = $qual && 'govdata_bills' === strtolower( $r[1] ) ? 'bills' : self::table_db( $name, $catalog );
		}
		return $out;
	}

	/** 'bills' when the catalog places the table in govdata_bills, else 'grantconts'. */
	private static function table_db( string $name, array $catalog ): string {
		foreach ( (array) ( $catalog['tables'] ?? [] ) as $t ) {
			if ( strtolower( (string) $t['name'] ) === strtolower( $name ) ) {
				return 'bills' === ( $t['db'] ?? '' ) ? 'bills' : 'grantconts';
			}
		}
		return 'grantconts';
	}

	/** 'only' when every table is non-commercial, 'mixed' when some are, '' when none (or no tables). */
	public static function nc_scope( array $tables ): string {
		$n = 0;
		foreach ( $tables as $name => $db ) {
			$n += Access_Tiers::is_nc_table( (string) $name, (string) $db ) ? 1 : 0;
		}
		return 0 === $n ? '' : ( count( $tables ) === $n ? 'only' : 'mixed' );
	}

	/**
	 * The scope that applies to this answer: '' when the query used no non-commercial table, or when the person is
	 * over the everyone-throttle and still has quota (the question then counts as an ordinary one).
	 */
	private function nc_decide( array $tables, bool $nc_only, int $uid, string $ip ): string {
		$nc = self::nc_scope( $tables );
		if ( '' !== $nc && ! $nc_only && ! $this->nc_allowance( $uid, $ip ) ) {
			return '';
		}
		return $nc;
	}

	/** Response fields telling the visitor the question was free. */
	public static function nc_fields( string $scope ): array {
		if ( '' === $scope ) {
			return [ 'nc' => false ];
		}
		return [ 'nc' => $scope, 'nc_note' => 'only' === $scope ? __( self::NC_NOTE_ONLY, 'publictech-core' ) : __( self::NC_NOTE_MIXED, 'publictech-core' ) ]; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
	}

	/* ---------- the catalog ---------- */

	/** Schema catalog (tables, columns, indexes, category codes), cached 12 hours. */
	/**
	 * Tables the AI may query: grantconts (govdata-serving) plus, unless $grantconts_only, the bill tables in
	 * govdata_bills (DreamHost), each marked 'db' => 'bills'. A query may use tables from one database only.
	 */
	public function catalog( bool $grantconts_only = false ): ?array {
		$c = $this->grantconts_catalog();
		if ( ! $c || $grantconts_only ) {
			return $c;
		}
		$bills = Bills_DB::is_configured() ? Bills_DB::ai_catalog() : [];
		if ( $bills ) {
			$c['tables'] = array_merge( $c['tables'], $bills );
		}
		return $c;
	}

	private function grantconts_catalog(): ?array {
		$c = get_transient( 'pt_ai_catalog' );
		if ( is_array( $c ) && $c ) {
			return $c;
		}
		try {
			$rows = publictech_db( Riding_Cache_Warmer::source_alias() )->select( "SELECT payload FROM ai_schema_catalog WHERE k = 'catalog'" );
			$c    = $rows ? json_decode( (string) $rows[0]['payload'], true ) : null;
		} catch ( \Throwable $e ) {
			error_log( '[publictech] ai catalog: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$c = null;
		}
		if ( is_array( $c ) && ! empty( $c['tables'] ) ) {
			set_transient( 'pt_ai_catalog', $c, 12 * HOUR_IN_SECONDS );
			return $c;
		}
		return null;
	}

	/** The catalog as compact text for the prompt: one block per table. */
	private static function catalog_text( array $catalog ): string {
		$out = [];
		foreach ( $catalog['tables'] as $t ) {
			$cols = [];
			foreach ( $t['columns'] as $c ) {
				$s = $c['name'] . ' ' . $c['type'] . ( ! empty( $c['key'] ) ? ' [' . $c['key'] . ']' : '' );
				if ( ! empty( $c['values'] ) ) {
					$s .= ' {' . implode( '|', array_map( 'strval', $c['values'] ) ) . '}';
				}
				if ( ! empty( $c['comment'] ) ) {
					$s .= ' -- ' . $c['comment'];
				}
				$cols[] = $s;
			}
			$out[] = '## ' . $t['name'] . ' (database ' . ( 'bills' === ( $t['db'] ?? '' ) ? 'govdata_bills' : 'grantconts' ) . ', ' . $t['kind'] . ', ~' . number_format( (int) $t['rows'] ) . ' rows)'
				. ( $t['description'] ? "\n" . $t['description'] : '' )
				. "\ncolumns: " . implode( '; ', $cols )
				. ( $t['indexes'] ? "\nindexes: " . implode( '; ', $t['indexes'] ) : '' );
		}
		return implode( "\n\n", $out );
	}

	/* ---------- the model ---------- */

	private const SYSTEM = <<<'TXT'
You design ONE read-only query that answers a question about Canadian public data held by govdata.ca, and you
explain it at a high level. You will NOT see the query's results: they go straight to the person who asked. So
write the explanation from the schema only (what the query selects, how to read each column, what it leaves out),
never invent figures, names or findings, and never claim what the data shows.

Choose one action:
- "sql": a single MySQL 8 SELECT (or WITH ... SELECT) over the tables in the catalog below. The catalog spans two
  databases on different servers: grantconts (grants, aid, lobbying, MPs, Hansard, raw parliamentary tables) and
  govdata_bills (bills, their text, House votes with vote_type, how each MP and party voted, debate links, Acts
  amended, tags and AI notes). One query may use tables from ONE database only; they cannot be joined. For bills
  and votes prefer govdata_bills (it says what each vote was about: use bill_votes.on_bill = 1 for votes on the
  bill itself, and bill_tags.tag = 'immigration' for immigration bills). When a query lists individual bills from
  govdata_bills, add a column bill_page = CONCAT('https://www.govdata.ca/bill/', b.slug, '/') so readers can open
  each bill's page. Match a person by surname or
  partial name with LIKE on both politicians.name and politicians.current_name (people change names). In govdata_bills only, search bill text,
  titles and AI notes with MATCH(...) AGAINST('...' IN BOOLEAN MODE) on the FULLTEXT indexes listed.
  Rules: read-only; no semicolons or comments; only tables in the catalog; give every output column a unique,
  readable alias in snake_case; end with ORDER BY and LIMIT 100 or less; prefer indexed columns and aggregates
  for large tables; amounts are CAD unless a column says otherwise; for current grant agreements use
  master_table with amendment_number IS NULL; never search Hansard text (content_en, content_fr) with LIKE,
  REGEXP or MATCH: use the "hansard" action for what was said.
- "hansard": for questions about what was said in the House of Commons or in committee (1994 on, English and
  French). Fill hansard.q with search words ("exact phrase" in double quotes, word* for prefixes, OR, -exclude),
  and any of speaker_name, party, from, to (YYYY-MM-DD), kind (house or committee), lang (en or fr).
- "cannot_answer": the data cannot answer it. Say why in the explanation, and what govdata does hold that is close.

Dates and periods: much of the data is reported by period, not by day (federal fiscal years run April 1 to March 31,
written 2021-22; some tables are by quarter or calendar year). When the question names a date or period that does not
line up with the data's periods (for example "since August 15, 2021"):
- include the period that contains the date, and say in a caveat exactly which part of it falls before the date
  (for example "2021-22 starts April 1, 2021, so it includes about 4.5 months before August 15, 2021");
- if the question asks for one amount ("how much", "total", "since"), also return the total across the periods, as a
  separate summary row (WITH ROLLUP or a UNION ALL total row) or a total column, so the reader does not add it up;
- never present a period total as if it started on the requested date.

Explanation: 2 to 4 short plain sentences for a non-technical reader. In "columns", one plain line per output
column saying what it means and its unit. In "caveats", real limits (coverage dates, matching rules, what a
count includes). Title: under 70 characters, naming what the table shows.

No bulk export: you may describe tables (what they hold, size, columns) and query anything, but never design a
query that lists a whole table or most of it, pages through one (no OFFSET), or walks it in id ranges. A request
to export, download, dump or list "all" rows of a table is answered with "describe" (what the table holds and how
big it is) and an explanation that govdata's AI search is for insights, not bulk download. Prefer summaries
(counts, totals, averages, top N) and, for raw rows, a specific filtered slice.
- "describe": questions about the data itself (which tables exist, their size, their columns). Fill
  describe_tables with the table names; the site answers from the catalog without running a query.

Joins: compare key columns directly (never CAST or CONVERT a join key; if two text columns have different
collations, add COLLATE utf8mb4_unicode_ci to one side). Keep queries simple enough to finish in a few seconds.

Respond with ONE JSON object and nothing else:
{"action": "sql" | "hansard" | "describe" | "cannot_answer", "title": string, "sql": string, "describe_tables": [string],
 "hansard": {"q": string, "speaker_name": string, "party": string, "from": string, "to": string, "kind": string, "lang": string},
 "explanation": string, "columns": [{"name": string, "meaning": string}], "caveats": [string]}
TXT;

	/**
	 * Ask the model for a plan. $repair = [previous plan JSON, error message]: the error text (never any data) goes
	 * back once so the model can correct a query that was rejected or failed.
	 */
	private function plan( string $question, array $catalog, ?array $repair = null ) {
		$contents = [ [ 'role' => 'user', 'parts' => [ [ 'text' => $question ] ] ] ];
		if ( $repair ) {
			$contents[] = [ 'role' => 'model', 'parts' => [ [ 'text' => $repair[0] ] ] ];
			$contents[] = [ 'role' => 'user', 'parts' => [ [ 'text' => 'That query was not run: ' . $repair[1] . '. Return a corrected plan as the same JSON object.' ] ] ];
		}
		$body = [
			'systemInstruction' => [ 'parts' => [ [ 'text' => self::SYSTEM . "\n\nToday is " . gmdate( 'Y-m-d' ) . ".\n\n# Catalog\n\n" . self::catalog_text( $catalog ) ] ] ],
			'contents'          => $contents,
			'generationConfig'  => [ 'temperature' => 0.2, 'maxOutputTokens' => 8192, 'responseMimeType' => 'application/json',
				'thinkingConfig' => [ 'thinkingBudget' => 1024 ] ],
		];
		$res = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/models/' . self::model() . ':generateContent', [
			'timeout' => 120,
			'headers' => [ 'Content-Type' => 'application/json', 'x-goog-api-key' => self::api_key() ],
			'body'    => wp_json_encode( $body ),
		] );
		if ( is_wp_error( $res ) ) {
			error_log( '[publictech] ai model: ' . $res->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$parts = (array) ( $data['candidates'][0]['content']['parts'] ?? [] );
		$text  = (string) ( end( $parts )['text'] ?? '' );
		$text  = trim( preg_replace( '/^```(?:json)?\s*|\s*```$/', '', trim( $text ) ) );
		$plan = json_decode( (string) $text, true );
		if ( 200 !== $code || ! is_array( $plan ) || empty( $plan['action'] ) ) {
			error_log( '[publictech] ai model HTTP ' . $code . ': ' . substr( (string) wp_remote_retrieve_body( $res ), 0, 300 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return new \WP_Error( 'pt_ai_model', 'model failed' );
		}
		$plan['_raw'] = $text;
		return $plan;
	}

	/* ---------- read-only SQL ---------- */

	/**
	 * Accept only one read-only SELECT/WITH over catalog tables; returns the query (LIMIT forced to <= 100) or WP_Error.
	 * Defence in depth: the database account can only SELECT anyway.
	 */
	public static function validate_sql( string $sql, array $catalog ) {
		self::$sql_db = 'grantconts';
		$sql = trim( preg_replace( '/;\s*$/', '', trim( $sql ) ) );
		if ( '' === $sql || strlen( $sql ) > 8000 ) {
			return new \WP_Error( 'pt_sql', 'empty or too long' );
		}
		if ( preg_match( '/;|--|#|\/\*/', $sql ) ) {
			return new \WP_Error( 'pt_sql', 'multiple statements or comments' );
		}
		if ( ! preg_match( '/^\s*(SELECT|WITH)\b/i', $sql ) ) {
			return new \WP_Error( 'pt_sql', 'not a SELECT' );
		}
		$bare = preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"\\\\]|\\\\.)*\"/s", "''", $sql );   // ignore words inside string literals
		if ( preg_match( '/\b(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|RENAME|GRANT|REVOKE|CALL|HANDLER|LOAD|LOCK|UNLOCK|INTO|OUTFILE|DUMPFILE|LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|IS_FREE_LOCK|SHUTDOWN|KILL|EXECUTE|PREPARE|DEALLOCATE|SHARE|NOWAIT|SKIP\s+LOCKED)\b/i', $bare, $m ) ) {
			return new \WP_Error( 'pt_sql', 'forbidden keyword ' . strtoupper( $m[1] ) );
		}
		if ( preg_match( '/\bFOR\s+UPDATE\b|\bSET\s+@|@@/i', $bare ) ) {
			return new \WP_Error( 'pt_sql', 'locking or variables' );
		}
		if ( preg_match( '/\b(information_schema|mysql|performance_schema|sys)\s*\./i', $bare ) ) {
			return new \WP_Error( 'pt_sql', 'system schema' );
		}
		if ( preg_match( '/\bcontent_(en|fr)\b\s*(NOT\s+)?(LIKE|RLIKE|REGEXP)\b/i', $bare ) ) {
			return new \WP_Error( 'pt_sql', 'Hansard text search belongs to the Hansard action' );
		}
		if ( preg_match( '/\bOFFSET\b|\bLIMIT\s+\d+\s*,/i', $bare ) ) {
			return new \WP_Error( 'pt_sql', 'paging (OFFSET) is not allowed: no bulk export' );
		}
		$is_agg = self::is_aggregate( $bare );
		if ( ! $is_agg ) {
			$where = self::outer_where( $bare );
			if ( '' === $where ) {
				return new \WP_Error( 'pt_sql', 'unfiltered listing of a table: no bulk export' );
			}
			if ( self::where_is_bulk( $where ) ) {
				return new \WP_Error( 'pt_sql', 'a filter that only walks ids or is always true: no bulk export' );
			}
		}
		$known = [];
		foreach ( $catalog['tables'] as $t ) {
			$known[ strtolower( $t['name'] ) ] = 'bills' === ( $t['db'] ?? '' ) ? 'bills' : 'grantconts';
		}
		$dbs = [];
		preg_match_all( '/\bWITH\s+(?:RECURSIVE\s+)?`?(\w+)`?\s+AS\b|,\s*`?(\w+)`?\s+AS\s*\(/i', $bare, $ctes );
		$cte = array_change_key_case( array_flip( array_filter( array_merge( $ctes[1], $ctes[2] ) ) ) );
		preg_match_all( '/\b(?:FROM|JOIN)\s+(?!\()`?(\w+)`?(?:\s*\.\s*`?(\w+)`?)?/i', $bare, $refs, PREG_SET_ORDER );
		foreach ( $refs as $r ) {
			$name = strtolower( isset( $r[2] ) && '' !== $r[2] ? $r[2] : $r[1] );
			if ( isset( $r[2] ) && '' !== $r[2] && ! in_array( strtolower( $r[1] ), [ 'grantconts', 'govdata_bills' ], true ) ) {
				return new \WP_Error( 'pt_sql', 'other database ' . $r[1] );
			}
			if ( ! isset( $known[ $name ] ) && ! isset( $cte[ $name ] ) && 'dual' !== $name ) {
				return new \WP_Error( 'pt_sql', 'unknown table ' . $name );
			}
			if ( isset( $known[ $name ] ) && ! isset( $cte[ $name ] ) ) {
				$dbs[ $known[ $name ] ] = true;
			}
		}
		if ( count( $dbs ) > 1 ) {
			return new \WP_Error( 'pt_sql', 'tables from grantconts and govdata_bills cannot be joined in one query (different servers): use tables from one database' );
		}
		$db = $dbs ? (string) array_key_first( $dbs ) : 'grantconts';
		if ( 'bills' !== $db && preg_match( '/\bMATCH\s*\(/i', $bare ) ) {
			return new \WP_Error( 'pt_sql', 'full-text MATCH is only for govdata_bills tables; use the hansard action for what was said' );
		}
		self::$sql_db = $db;
		// Database prefixes are not needed (each query runs on its own server); drop them.
		$sql = preg_replace( '/\b(?:grantconts|govdata_bills)`?\s*\.\s*`?(?=\w)/i', '', $sql );
		// Force a LIMIT of at most ROW_LIMIT on the outer query.
		if ( preg_match( '/\bLIMIT\s+(\d+)\s*$/i', $sql, $lm ) ) {
			if ( (int) $lm[1] > self::ROW_LIMIT ) {
				$sql = preg_replace( '/\bLIMIT\s+\d+\s*$/i', 'LIMIT ' . self::ROW_LIMIT, $sql );
			}
		} else {
			$sql .= ' LIMIT ' . self::ROW_LIMIT;
		}
		return $sql;
	}

	/** Summaries (aggregates, GROUP BY, DISTINCT) are insights, not raw rows. */
	public static function is_aggregate( string $sql ): bool {
		return (bool) preg_match( '/\b(COUNT|SUM|AVG|MIN|MAX|GROUP_CONCAT|STDDEV|STDDEV_POP|VARIANCE|VAR_POP|BIT_OR|JSON_ARRAYAGG)\s*\(|\bGROUP\s+BY\b|\bSELECT\s+DISTINCT\b/i', $sql );
	}

	/** The WHERE clause of the outermost query (text after the last top-level WHERE), or ''. */
	public static function outer_where( string $sql ): string {
		$depth = 0;
		$pos   = -1;
		$len   = strlen( $sql );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $sql[ $i ];
			if ( '(' === $c ) {
				$depth++;
			} elseif ( ')' === $c ) {
				$depth--;
			} elseif ( 0 === $depth && preg_match( '/\GWHERE\b/Ai', $sql, $m, 0, $i ) && ( 0 === $i || ! ctype_alnum( $sql[ $i - 1 ] ) ) ) {
				$pos = $i + 5;
			}
		}
		if ( $pos < 0 ) {
			return '';
		}
		$rest = substr( $sql, $pos );
		return trim( (string) preg_replace( '/\b(GROUP\s+BY|ORDER\s+BY|HAVING|LIMIT|WINDOW)\b.*$/is', '', $rest ) );
	}

	/** True when every condition only ranges over an id-like column, lists many ids, or is always true. */
	public static function where_is_bulk( string $where ): bool {
		$where = trim( $where );
		while ( preg_match( '/^\((.*)\)$/s', $where, $wm ) && substr_count( $wm[1], '(' ) === substr_count( $wm[1], ')' ) ) {
			$where = trim( $wm[1] );               // drop one matching pair of outer parentheses
		}
		$parts = preg_split( '/\s+(?:AND|OR)\s+/i', $where );
		$idcol = '(?:`?\w+`?\.)?`?(?:id|rid|src_row|row_?num|\w*_id|\w*_num|comlog_id|reg_id_enr)`?';
		foreach ( (array) $parts as $p ) {
			$whole = trim( $p );
			$p     = trim( $p, " ()\t\n" );
			if ( '' === $p ) {
				continue;
			}
			$trivial = preg_match( '/^(1\s*=\s*1|TRUE|1|\'[^\']*\'\s*=\s*\'[^\']*\'|' . $idcol . '\s*>=?\s*0|.+\s+IS\s+NOT\s+NULL)$/i', $p );
			$range   = preg_match( '/^' . $idcol . '\s*(>|>=|<|<=)\s*\d+$/i', $p ) || preg_match( '/^' . $idcol . '\s+(NOT\s+)?BETWEEN\s+\d+$/i', $p ) || preg_match( '/^\d+$/', $p );
			$idlist  = preg_match( '/^\(*' . $idcol . '\s+IN\s*\(([\d\s,]+)\)\)*$/i', $whole, $m ) && substr_count( $m[1], ',' ) >= 9;
			if ( ! $trivial && ! $range && ! $idlist ) {
				return false;      // at least one real condition
			}
		}
		return true;
	}

	/** The first table in FROM (the one a raw result mostly comes from). */
	public static function main_table( string $sql ): string {
		return preg_match( '/\bFROM\s+(?!\()`?(?:(?:grantconts|govdata_bills)`?\.`?)?(\w+)`?/i', $sql, $m ) ? strtolower( $m[1] ) : '';
	}

	/**
	 * After a raw query ran: may these rows be shown? False when they are a large share of their table, or when this
	 * person has already received RAW_BUDGET_30D raw rows from that table in 30 days.
	 */
	private function raw_allowed( string $table, int $n, array $catalog, int $uid, string $ip ): bool {
		global $wpdb;
		if ( '' === $table || 0 === $n ) {
			return true;
		}
		$rows = 0;
		foreach ( $catalog['tables'] as $t ) {
			if ( strtolower( $t['name'] ) === $table ) {
				$rows = (int) $t['rows'];
				break;
			}
		}
		if ( $rows > 0 && $n >= max( self::RAW_SMALL_TABLE, (int) ceil( self::RAW_SHARE_MAX * $rows ) ) ) {
			return false;
		}
		if ( $rows > 0 && $rows <= 4 * self::RAW_SMALL_TABLE && $n >= self::RAW_SMALL_TABLE ) {
			return false;
		}
		self::install();
		$t    = self::table();
		$used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(rows_returned), 0) FROM $t WHERE raw = 1 AND main_table = %s AND status IN ('ok', 'cache') AND created > %s AND ( ip_hash = %s OR ( %d > 0 AND user_id = %d ) )", $table, gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), self::ip_hash( $ip ), $uid, $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $used + $n <= self::RAW_BUDGET_30D;
	}

	/** "describe": answer from the catalog only (no query): what each named table holds and its size. */
	private static function describe( array $names, array $catalog ): array {
		$want = array_flip( array_map( 'strtolower', array_slice( array_map( 'strval', $names ), 0, 20 ) ) );
		$rows = [];
		foreach ( $catalog['tables'] as $t ) {
			if ( $want && ! isset( $want[ strtolower( $t['name'] ) ] ) ) {
				continue;
			}
			$rows[] = [ 'table' => $t['name'], 'holds' => $t['description'], 'approx_rows' => (int) $t['rows'],
				'columns' => count( $t['columns'] ), 'column_names' => implode( ', ', array_slice( array_column( $t['columns'], 'name' ), 0, 40 ) ) ];
		}
		return [ 'fields' => [ 'table', 'holds', 'approx_rows', 'columns', 'column_names' ], 'rows' => array_slice( $rows, 0, self::ROW_LIMIT ), 'query' => 'catalog' ];
	}

	private static string $last_db_error = '';

	/** Database of the last query validate_sql() accepted: grantconts or bills. */
	private static string $sql_db = 'grantconts';

	/** The last database error message (schema-level text only), for the model's one repair attempt. */
	public static function last_db_error(): string {
		return self::$last_db_error;
	}

	/** Run a validated query read-only, with a time limit; -> [fields, rows] or WP_Error. */
	public static function run_sql( string $sql, ?string $db = null ) {
		self::$last_db_error = '';
		try {
			$alias = 'bills' === ( $db ?? self::$sql_db ) ? Bills_DB::ALIAS : Riding_Cache_Warmer::source_alias();
			$pdo   = Multi_DB::instance()->connection( $alias )->pdo();
			$pdo->exec( 'SET SESSION MAX_EXECUTION_TIME = ' . self::QUERY_TIMEOUT_MS );
			$pdo->exec( 'START TRANSACTION READ ONLY' );
			try {
				$st   = $pdo->query( $sql );
				$rows = [];
				while ( count( $rows ) < self::ROW_LIMIT && ( $row = $st->fetch( \PDO::FETCH_ASSOC ) ) ) {
					$rows[] = array_map( static fn( $v ) => is_string( $v ) && strlen( $v ) > 2000 ? substr( $v, 0, 2000 ) . '…' : $v, $row );
				}
				$fields = [];
				for ( $i = 0; $i < $st->columnCount(); $i++ ) {
					$fields[] = (string) ( $st->getColumnMeta( $i )['name'] ?? ( 'col' . $i ) );
				}
				$st->closeCursor();
			} finally {
				$pdo->exec( 'ROLLBACK' );
				$pdo->exec( 'SET SESSION MAX_EXECUTION_TIME = 0' );
			}
			return [ 'fields' => $fields, 'rows' => $rows ];
		} catch ( \Throwable $e ) {
			$msg = $e->getMessage();
			// Schema-level text only: drop any data value an error might quote ("... value: 'abc'", "entry 'x'").
			$clean = preg_replace( '/^SQLSTATE\[\w+\]:?\s*/', '', $msg );
			$clean = preg_replace( "/((?:value|entry|string|for)\s*:?\s*)'[^']*'/i", "$1'?'", (string) $clean );
			self::$last_db_error = mb_substr( (string) $clean, 0, 300 );
			error_log( '[publictech] ai sql: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( false !== stripos( $msg, 'maximum statement execution time' ) ) {
				return new \WP_Error( 'pt_sql_timeout', __( 'The query took too long and was stopped. Try a narrower question (a year, a province, a department).', 'publictech-core' ) );
			}
			return new \WP_Error( 'pt_sql_error', __( 'The database could not run the query the AI designed. Try rephrasing.', 'publictech-core' ) );
		}
	}

	/** Hansard action: query hansard.govdata.ca (up to 5 pages of 20). */
	private function run_hansard( array $h ): array {
		$params = array_filter( [
			'q'    => (string) ( $h['q'] ?? '' ),
			'party' => (string) ( $h['party'] ?? '' ),
			'from' => (string) ( $h['from'] ?? '' ),
			'to'   => (string) ( $h['to'] ?? '' ),
			'kind' => in_array( $h['kind'] ?? '', [ 'house', 'committee' ], true ) ? $h['kind'] : '',
			'lang' => 'fr' === ( $h['lang'] ?? '' ) ? 'fr' : 'en',
		] );
		$name = trim( (string) ( $h['speaker_name'] ?? '' ) );
		if ( '' !== $name ) {
			$sp = json_decode( (string) wp_remote_retrieve_body( wp_remote_get( Hansard::SITE . '/search.php?' . http_build_query( [ 'speakers' => $name, 'lang' => $params['lang'] ] ), [ 'timeout' => 10 ] ) ), true );
			if ( ! empty( $sp['speakers'][0]['id'] ) ) {
				$params['speaker'] = (int) $sp['speakers'][0]['id'];
			}
		}
		$rows = [];
		for ( $page = 1; $page <= 5 && count( $rows ) < self::ROW_LIMIT; $page++ ) {
			$r = json_decode( (string) wp_remote_retrieve_body( wp_remote_get( Hansard::SITE . '/search.php?' . http_build_query( $params + [ 'page' => $page ] ), [ 'timeout' => 15 ] ) ), true );
			if ( empty( $r['results'] ) ) {
				break;
			}
			foreach ( $r['results'] as $x ) {
				$rows[] = [ 'date' => $x['date'], 'speaker' => $x['speaker'], 'party' => $x['party'], 'sitting' => $x['title'],
					'topic' => $x['topic'], 'excerpt' => html_entity_decode( wp_strip_all_tags( (string) $x['snippet'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'link' => $x['url'] ];
			}
			if ( count( $r['results'] ) < 20 ) {
				break;
			}
		}
		return [ 'fields' => [ 'date', 'speaker', 'party', 'sitting', 'topic', 'excerpt', 'link' ], 'rows' => array_slice( $rows, 0, self::ROW_LIMIT ),
			'query' => 'hansard.govdata.ca/search.php?' . http_build_query( $params ),
			'search_url' => Hansard::url( array_intersect_key( $params, array_flip( [ 'q', 'speaker', 'party', 'from', 'to', 'kind', 'lang' ] ) ) ) ];
	}

	/* ---------- admin: block list and usage ---------- */

	public function admin_menu(): void {
		add_management_page( 'AI search', 'AI search', 'manage_options', 'pt-ai-search', [ $this, 'admin_page' ] );
	}

	public function admin_page(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::install();
		if ( isset( $_POST['pt_ai_blocked'] ) && check_admin_referer( 'pt_ai_admin' ) ) {
			$lines = preg_split( '/[\s,]+/', sanitize_textarea_field( wp_unslash( (string) $_POST['pt_ai_blocked'] ) ), -1, PREG_SPLIT_NO_EMPTY );
			$valid = array_values( array_filter( (array) $lines, static fn( $l ) => false !== @inet_pton( explode( '/', $l )[0] ) ) );
			update_option( self::OPT_BLOCKED, implode( "\n", $valid ), false );
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( 'Saved %d blocked addresses or ranges.', count( $valid ) ) ) . '</p></div>';
		}
		$t     = self::table();
		$today = gmdate( 'Y-m-d' );
		$free  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE day = %s AND free = 1 AND mode = 'ai' AND status <> 'refused'", $today ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$recent = $wpdb->get_results( "SELECT created, tier, free, mode, status, rows_returned, ms, LEFT(ip_hash, 10) ip, user_id, question FROM $t ORDER BY id DESC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		echo '<div class="wrap"><h1>AI search</h1>';
		echo '<p>Model: <code>' . esc_html( self::model() ) . '</code> · key ' . ( self::configured() ? 'configured' : '<strong>not configured</strong> (define PUBLICTECH_GEMINI_API_KEY in wp-config.php)' ) . '</p>';
		echo '<p>Free AI questions today: <strong>' . (int) $free . ' of ' . (int) self::FREE_DAILY_CAP . '</strong> (UTC day). Newsroom: 50 a day per account. Institutional: unlimited.</p>';
		echo '<h2>Blocked IP addresses</h2><form method="post">';
		wp_nonce_field( 'pt_ai_admin' );
		echo '<p>One address or CIDR range per line (IPv4 or IPv6), for example <code>203.0.113.7</code> or <code>198.51.100.0/24</code>. Blocked addresses can use neither AI nor plain-English search.</p>';
		echo '<textarea name="pt_ai_blocked" rows="8" cols="60" class="code">' . esc_textarea( (string) get_option( self::OPT_BLOCKED, '' ) ) . '</textarea>';
		submit_button( 'Save block list' );
		echo '</form><h2>Recent questions</h2><p>IP addresses are stored only as a keyed hash.</p><table class="widefat striped"><thead><tr><th>When (UTC)</th><th>Tier</th><th>Free</th><th>Mode</th><th>Status</th><th>Rows</th><th>ms</th><th>IP hash</th><th>User</th><th>Question</th></tr></thead><tbody>';
		foreach ( (array) $recent as $r ) {
			echo '<tr>';
			foreach ( [ 'created', 'tier', 'free', 'mode', 'status', 'rows_returned', 'ms', 'ip', 'user_id', 'question' ] as $k ) {
				echo '<td>' . esc_html( (string) $r[ $k ] ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}
}
