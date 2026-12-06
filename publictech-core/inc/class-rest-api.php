<?php
/**
 * Custom REST namespace `publictech/v1` — the JSON streaming layer that
 * powers the front-end. Every route enforces:
 *
 *   1. Nonce or bearer-token authentication.
 *   2. Tier-based throttling.
 *   3. Schema-allowlist resolution (free-tier users cannot reach paid schemas).
 *   4. Read-only enforcement against the multi-DB layer.
 *
 * Heavy result sets (stream/rows) stream chunked JSON to avoid buffering.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class REST_API {
	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register' ] );
	}

	public function register(): void {
		$auth = [ Security::class, 'verify_request' ];

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/status', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'status' ],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/mp/search', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'mp_search' ],
			'args'                => [
				'q'        => [ 'type' => 'string',  'default' => '' ],
				'party'    => [ 'type' => 'array',   'default' => [], 'items' => [ 'type' => 'string' ] ],
				'region'   => [ 'type' => 'array',   'default' => [], 'items' => [ 'type' => 'string' ] ],
				'postal'   => [ 'type' => 'string',  'default' => '' ],
				'spend_gt' => [ 'type' => 'integer', 'default' => 0 ],
				'spend_lt' => [ 'type' => 'integer', 'default' => PHP_INT_MAX ],
				'page'     => [ 'type' => 'integer', 'default' => 1, 'minimum' => 1 ],
				'per_page' => [ 'type' => 'integer', 'default' => 24, 'minimum' => 1, 'maximum' => 120 ],
				'sort'     => [ 'type' => 'string',  'default' => 'spend DESC' ],
				'status'   => [ 'type' => 'string',  'default' => '', 'enum' => [ '', 'former', 'all' ] ],
			],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/stream/(?P<schema>[a-z0-9\-]+)/(?P<table>[a-z0-9_]+)', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => [ Access_Gate::class, 'stream_permission' ],
			'callback'            => [ $this, 'stream_rows' ],
		] );

		// Query builder: column discovery (reveals alias keys only, no data — safe as public).
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/schema/(?P<schema>[a-z0-9\-]+)/(?P<table>[a-z0-9_]+)', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'schema_columns' ],
		] );

		// NLP fallback slot: deterministic Compromise.js failed → future LLM hook.
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/nlp/query', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => $auth,
			'callback'            => [ $this, 'nlp_query' ],
		] );

		// reCAPTCHA v3 token verification (used by admin test button + data-explorer).
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/captcha/verify', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => $auth,
			'callback'            => [ $this, 'captcha_verify' ],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/map/country/(?P<cc>[A-Za-z]{2})', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'map_country_detail' ],
			'args'                => [
				'cc' => [ 'type' => 'string', 'sanitize_callback' => static fn( $v ) => strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', $v ), 0, 2 ) ) ],
			],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/mp/(?P<id>\d+)/spend', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => [ Access_Gate::class, 'widget_permission' ],
			'callback'            => [ $this, 'mp_spend' ],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/mp/(?P<id>\d+)/parliament', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => [ Access_Gate::class, 'widget_permission' ],
			'callback'            => [ $this, 'mp_parliament' ],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/ai/query', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => $auth,
			'callback'            => [ $this, 'ai_query' ],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/trial/start', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => static fn( \WP_REST_Request $r ) => is_user_logged_in() && Security::verify_request( $r ),
			'callback'            => [ $this, 'trial_start' ],
			'args'                => [ 'tier' => [ 'type' => 'string', 'required' => true, 'enum' => Access_Tiers::TRIAL_TIERS ] ],
		] );
		register_rest_route( PUBLICTECH_CORE_REST_NS, '/customizer/save', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => static fn() => is_user_logged_in(),
			'callback'            => [ $this, 'customizer_save' ],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/queries', [
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => static fn() => is_user_logged_in(),
				'callback'            => [ $this, 'queries_list' ],
			],
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => static fn() => is_user_logged_in(),
				'callback'            => [ $this, 'queries_save' ],
			],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/queries/(?P<id>[A-Za-z0-9_-]+)', [
			'methods'             => \WP_REST_Server::DELETABLE,
			'permission_callback' => static fn() => is_user_logged_in(),
			'callback'            => [ $this, 'queries_delete' ],
		] );

		register_rest_route( PUBLICTECH_CORE_REST_NS, '/export/(?P<id>[A-Za-z0-9_-]+)', [
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => $auth,
			'callback'            => [ $this, 'export_query_csv' ],
		] );
	}

	/* ---------- handlers ---------- */

	public function status( \WP_REST_Request $req ): \WP_REST_Response {
		// Public shape: only ok-flags and latency, never error strings or hostnames.
		$public_health = [];
		foreach ( Multi_DB::instance()->health() as $alias => $row ) {
			$public_health[ $alias ] = [
				'ok'         => (bool) $row['ok'],
				'latency_ms' => isset( $row['latency_ms'] ) ? (float) $row['latency_ms'] : null,
			];
		}
		$resp = rest_ensure_response( [
			'build'  => PUBLICTECH_CORE_VERSION,
			'time'   => gmdate( 'c' ),
			'health' => $public_health,
			'tier'   => Access_Tiers::instance()->user_tier( get_current_user_id() ?: null ),
		] );
		$resp->header( 'Cache-Control', 'public, max-age=10' );
		return $resp;
	}

	public function mp_search( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			return $gate;
		}

		// Parse sort parameter into WP_Query orderby args.
		// Posts without total_spend meta (new MPs) are included but sink to the bottom.
		$sort = sanitize_text_field( (string) $req['sort'] );

		// FILTERS. These are ANDed onto whatever the sort adds (see the end of the switch). They used to be merged INTO
		// the sort's `relation => OR` group, where "total_spend EXISTS OR NOT EXISTS" is always true, so every filter was
		// silently ignored for three of the four sorts. The postal filter also matched a meta key (`postal_codes`) no
		// post has; a postal code now resolves to the riding(s) it lies in and matches the MP's riding number.
		$filters = [];
		$postal  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $req['postal'] ) ?? '' );
		$ridings = strlen( $postal ) >= 3 ? $this->ridings_for_postal( $postal ) : null;   // null: lookup unavailable, skip
		if ( null !== $ridings ) {
			$filters[] = $ridings
				? [ 'key' => 'pt_riding_number', 'value' => $ridings, 'compare' => 'IN' ]
				: [ 'key' => 'pt_riding_number', 'value' => '__no_riding__', 'compare' => '=' ];   // unknown code: no matches
		}
		if ( (int) $req['spend_gt'] > 0 ) {
			$filters[] = [ 'key' => 'total_spend', 'value' => (int) $req['spend_gt'], 'compare' => '>=', 'type' => 'NUMERIC' ];
		}
		if ( (int) $req['spend_lt'] > 0 && (int) $req['spend_lt'] < PHP_INT_MAX ) {
			$filters[] = [ 'key' => 'total_spend', 'value' => (int) $req['spend_lt'], 'compare' => '<=', 'type' => 'NUMERIC' ];
		}
		$meta_q = [];

		switch ( $sort ) {
			case 'name ASC':
				$orderby = 'title';
				$order   = 'ASC';
				break;
			case 'modified DESC':
				$orderby = 'modified';
				$order   = 'DESC';
				break;
			case 'riding ASC':
				$orderby = [ 'riding_clause' => 'ASC', 'title' => 'ASC' ];
				$order   = 'ASC';
				$meta_q  = array_merge(
					[ 'relation' => 'OR',
					  'riding_clause' => [ 'key' => 'pt_mp_district', 'compare' => 'EXISTS' ],
					  [ 'key' => 'pt_mp_district', 'compare' => 'NOT EXISTS' ],
					],
					array_values( $meta_q )
				);
				break;
			case 'year ASC':
				$orderby = [ 'year_clause' => 'ASC', 'title' => 'ASC' ];
				$order   = 'ASC';
				$meta_q  = array_merge(
					[ 'relation' => 'OR',
					  'year_clause' => [ 'key' => 'mp_term_start', 'compare' => 'EXISTS', 'type' => 'DATE' ],
					  [ 'key' => 'mp_term_start', 'compare' => 'NOT EXISTS' ],
					],
					array_values( $meta_q )
				);
				break;
			case 'spend DESC':
			default:
				// Include MPs without total_spend meta (treat as 0, sort to bottom).
				$orderby = [ 'spend_clause' => 'DESC', 'title' => 'ASC' ];
				$order   = 'DESC';
				$meta_q  = array_merge(
					[ 'relation' => 'OR',
					  'spend_clause' => [ 'key' => 'total_spend', 'compare' => 'EXISTS', 'type' => 'NUMERIC' ],
					  [ 'key' => 'total_spend', 'compare' => 'NOT EXISTS' ],
					],
					array_values( $meta_q )
				);
				break;
		}

		// The sort group (if any) stays an OR of EXISTS / NOT EXISTS so MPs without the sort key still list; the filters
		// must hold for every row, so they sit beside it under AND. Named sort clauses still work for orderby when nested.
		if ( $filters ) {
			$meta_q = array_merge( [ 'relation' => 'AND' ], $meta_q ? [ $meta_q ] : [], $filters );
		}

		$args = [
			'post_type'      => 'member-parliament',
			'post_status'    => class_exists( Ridings::class )
				? Ridings::directory_statuses( (string) $req['status'], (string) $req['q'] )
				: [ 'publish' ],
			'posts_per_page' => (int) $req['per_page'],
			'paged'          => (int) $req['page'],
			's'              => sanitize_text_field( (string) $req['q'] ),
			// Hydrate full posts so WP_Query primes the post, meta, and term
			// caches in a few queries up front. With 'fields' => 'ids' (the
			// previous setting) shape_mp() re-queried meta + terms + permalink
			// per row — ~3N queries on the busiest endpoint on the site.
			'update_post_meta_cache' => true,
			'update_post_term_cache' => true,
			'orderby'        => $orderby,
			'order'          => $order,
			'tax_query'      => array_filter( [
				$req['party']  ? [ 'taxonomy' => 'mp_party',  'field' => 'slug', 'terms' => array_map( 'sanitize_title', (array) $req['party'] ) ] : null,
				$req['region'] ? [ 'taxonomy' => 'mp_region', 'field' => 'slug', 'terms' => array_map( 'sanitize_title', (array) $req['region'] ) ] : null,
			] ),
			'meta_query'     => $meta_q ?: [],
		];

		$q    = new \WP_Query( $args );
		$rows = array_map( fn( \WP_Post $p ) => $this->shape_mp( $p->ID ), $q->posts );

		return rest_ensure_response( [
			'total'    => (int) $q->found_posts,
			'page'     => (int) $req['page'],
			'per_page' => (int) $req['per_page'],
			'rows'     => $rows,
		] );
	}

	/**
	 * Current-Representation-Order riding numbers a postal code (6 characters) or prefix (3-5, e.g. an FSA "P7B")
	 * lies in, from pcbfr. A code can straddle ridings, so this is a list. Null when the lookup itself failed, so the
	 * caller can skip the filter instead of answering "no MPs". Cached per code for a day.
	 *
	 * @return string[]|null
	 */
	private function ridings_for_postal( string $postal ): ?array {
		$key = 'pt_postal_ridings_' . $postal;
		$hit = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$exact = 6 === strlen( $postal );
		try {
			$rows = publictech_db( 'pt-grantconts-01' )->select(
				'SELECT DISTINCT p.`riding_number` FROM `pcbfr` p
				 JOIN `representation_orders` o ON o.`id` = p.`ro_id` AND o.`effective_end` IS NULL
				 WHERE p.`postal_code` ' . ( $exact ? '= ?' : 'LIKE ?' ) . ' AND p.`riding_number` IS NOT NULL LIMIT 50',
				[ $exact ? $postal : $postal . '%' ]
			);
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] postal riding lookup failed: ' . $e->getMessage() );
			return null;
		}
		$out = array_values( array_unique( array_map( static fn( $r ) => (string) $r['riding_number'], $rows ) ) );
		set_transient( $key, $out, DAY_IN_SECONDS );
		return $out;
	}

	public function stream_rows( \WP_REST_Request $req ): void {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			wp_send_json( $gate->get_error_data() + [ 'message' => $gate->get_error_message() ], 429 );
			return;
		}

		// Optional reCAPTCHA v3 check — only enforced when a secret key is configured.
		$captcha_token = sanitize_text_field( (string) $req->get_param( 'captcha' ) );
		if ( $captcha_token && ! Captcha::verify( $captcha_token, 'data_explorer_search' ) ) {
			wp_send_json( [ 'message' => 'Bot check failed. Please try again.' ], 403 );
			return;
		}

		$schema = sanitize_key( (string) $req['schema'] );
		$table  = sanitize_key( (string) $req['table'] );
		$tier   = Access_Tiers::instance()->quota( get_current_user_id() ?: null );

		if ( '*' !== $tier['schemas'] && ! in_array( $schema, (array) $tier['schemas'], true ) ) {
			wp_send_json( [ 'message' => 'Schema not included in your tier.' ], 403 );
			return;
		}

		$columns = apply_filters( "publictech_columns_{$schema}_{$table}", [], $schema, $table );
		if ( ! $columns ) {
			wp_send_json( [ 'message' => 'No exposed columns for this table.' ], 404 );
			return;
		}

		$filters = json_decode( (string) $req->get_param( 'filters' ), true ) ?: [];
		$limit   = max( 1, min( (int) ( $req['limit'] ?? 100 ), (int) $tier['max_rows'] ) );
		$offset  = max( 0, (int) ( $req['offset'] ?? 0 ) );
		$order   = (string) ( $req['order'] ?? '' );

		if ( class_exists( Query_Cache::class ) && $limit <= Query_Cache::QB_MAX_ROWS ) {
			$spec = [
				'schema'  => $schema,
				'table'   => $table,
				'filters' => is_array( $filters ) ? $filters : [],
				'order'   => $order,
				'offset'  => $offset,
			];
			$qkey = Query_Cache::qb_key( $spec );
			$hit  = Query_Cache::instance()->get_exact( 'qb', $qkey );
			if ( $hit && ! empty( $hit['fresh'] ) && is_array( $hit['payload'] ?? null ) ) {
				$complete  = ! empty( $hit['complete'] );
				$row_count = (int) ( $hit['row_count'] ?? 0 );
				if ( $complete || $row_count >= $limit ) {
					$rows  = array_slice( (array) ( $hit['payload']['rows'] ?? [] ), 0, $limit );
					$as_of = class_exists( Data_Versions::class ) ? Data_Versions::as_of( (array) ( $hit['versions'] ?? [] ) ) : '';
					$note  = (string) preg_replace( '/[^\x20-\x7E]/', '', Query_Cache::status_line( 'qb', $as_of ) );
					Query_Cache::instance()->touch( (int) ( $hit['id'] ?? 0 ) );
					if ( ! headers_sent() ) {
						header( 'Content-Type: application/json; charset=utf-8' );
						header( 'X-Accel-Buffering: no' );
						header( 'Cache-Control: private, no-store' );
						header( 'Vary: Authorization, Cookie' );
						header( 'X-PT-Cache: hit' );
						header( 'X-PT-Cache-Note: ' . $note );
					}
					echo wp_json_encode( array_values( $rows ) );
					exit;
				}
			}

			try {
				$stmt = publictech_db( $schema )->find( $table, $filters, $columns, $order, $limit, $offset );
				$rows = $stmt->fetchAll( \PDO::FETCH_ASSOC );
			} catch ( \Throwable $e ) {
				error_log( '[PublicTech] stream_rows failed: ' . $e->getMessage() );
				wp_send_json( [ 'message' => 'Stream failed.' ], 500 );
				exit;
			}
			if ( ! headers_sent() ) {
				header( 'Content-Type: application/json; charset=utf-8' );
				header( 'X-Accel-Buffering: no' );
				header( 'Cache-Control: private, no-store' );
				header( 'Vary: Authorization, Cookie' );
			}
			echo wp_json_encode( $rows );
			try {
				Query_Cache::instance()->store( 'qb', $qkey, [
					'spec'          => $spec,
					'refs'          => [ $schema . '.' . $table ],
					'payload'       => [ 'rows' => $rows ],
					'row_count'     => count( $rows ),
					'complete'      => count( $rows ) < $limit,
					'fetched_limit' => $limit,
				] );
			} catch ( \Throwable $e ) {
				error_log( '[PublicTech] qb cache store failed: ' . $e->getMessage() );
			}
			exit;
		}

		try {
			$stmt = publictech_db( $schema )->find( $table, $filters, $columns, $order, $limit, $offset );
			stream_json_rows( $stmt );
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] stream_rows failed: ' . $e->getMessage() );
			wp_send_json( [ 'message' => 'Stream failed.' ], 500 );
		}
		exit;
	}

	/**
	 * Return the allowlisted column aliases for a schema/table pair.
	 * Response: { columns: [ { alias: string, label: string } ] }
	 * Used by the query builder to populate column dropdowns without exposing data.
	 *
	 * GET /publictech/v1/schema/{schema}/{table}
	 */
	public function schema_columns( \WP_REST_Request $req ): \WP_REST_Response {
		$schema = sanitize_key( (string) $req['schema'] );
		$table  = sanitize_key( (string) $req['table'] );
		$cols   = self::columns_for( $schema, $table );

		if ( ! $cols ) {
			return new \WP_REST_Response( [ 'message' => 'No exposed columns for this table.' ], 404 );
		}

		$resp = rest_ensure_response( [ 'columns' => $cols ] );
		$resp->header( 'Cache-Control', 'public, max-age=300' );
		return $resp;
	}

	/**
	 * Build the [{alias,label}] column payload for a schema/table pair.
	 *
	 * Shared by the REST endpoint above AND the data-explorer template, which
	 * inlines the result into the page so the column list renders instantly
	 * (no REST round-trip — the endpoint costs ~0.3s of WP bootstrap per call).
	 *
	 * @return array<int,array{alias:string,label:string}>
	 */
	public static function columns_for( string $schema, string $table ): array {
		$columns = apply_filters( "publictech_columns_{$schema}_{$table}", [], $schema, $table );
		if ( ! $columns ) {
			return [];
		}

		// Domain-specific friendly labels sourced from nlp-schema-metadata.json and
		// the column alias map in mu-plugins/01-publictech-schemas.php.
		$label_overrides = [
			'id'                       => 'Record ID',
			'ref_number'               => 'Reference Number',
			'agreement_type'           => 'Agreement Type',
			'agreement_number'         => 'Agreement Number',
			'agreement_value'          => 'Agreement Value ($)',
			'agreement_start_date'     => 'Start Date',
			'agreement_end_date'       => 'End Date',
			'year'                     => 'Year',
			'fiscal_year'              => 'Fiscal Year',
			'agreement_title_en'       => 'Agreement Title',
			'description_eng'          => 'Description',
			'expected_results_en'      => 'Expected Results',
			'coverage'                 => 'Coverage',
			'recipient_type'           => 'Recipient Type',
			'recipient_legal_name'     => 'Recipient (Legal Name)',
			'recipient_operating_name' => 'Recipient (Operating Name)',
			'recipient_country'        => 'Country',
			'recipient_province'       => 'Province / Territory',
			'recipient_city'           => 'City',
			'recipient_postal_code'    => 'Postal Code',
			'federal_riding_name_en'   => 'Federal Riding',
			'federal_riding_number'    => 'Riding Number',
			'prog_name_en'             => 'Program Name',
			'prog_purpose_en'          => 'Program Purpose',
			'naics_identifier'         => 'NAICS Code',
			'owner_org_en'             => 'Funding Department',
			'owner_org_title'          => 'Department Title',
			'mp_id'                    => 'MP ID',
			'first_name'               => 'First Name',
			'last_name'                => 'Last Name',
			'district_name'            => 'District / Riding',
			'party'                    => 'Party',
			'province'                 => 'Province',
			'postal_code'              => 'Postal Code',
			'email'                    => 'Email',
			'photo_url'                => 'Photo URL',
			'riding_number'            => 'Riding Number',
			'riding_slug'              => 'Riding Slug',
			'riding_name_en'           => 'Riding Name (EN)',
			'riding_name_fr'           => 'Riding Name (FR)',
			'total_value'              => 'Total Value ($)',
			'agreement_count'          => 'Agreement Count',
			'first_year'               => 'First Year',
			'last_year'                => 'Last Year',
			'generated_at'             => 'Generated At',
			'recipient_id'             => 'Recipient ID',
			'program_id'               => 'Program ID',
			'location_id'              => 'Location ID',
			'naics_id'                 => 'NAICS ID',
			'recipient_type_code'      => 'Recipient Type Code',
			'recipient_business_number' => 'Business Number',
			'unique_fed'               => 'Unique FED',
			'pop_weight'               => 'Population Weight',
		];

		$cols = [];
		foreach ( array_keys( $columns ) as $alias ) {
			$cols[] = [
				'alias' => $alias,
				'label' => $label_overrides[ $alias ] ?? ucwords( str_replace( '_', ' ', $alias ) ),
			];
		}

		return $cols;
	}

	/**
	 * NLP query fallback — receives an Intent Blueprint from the client-side
	 * Compromise.js router when no deterministic pattern matched.
	 *
	 * The AI hook slot below is the ONLY thing that changes when an LLM is added.
	 * The LLM must return: { "filters": [{"col":"alias","op":"=","val":"value"}], "source":"ai" }
	 * using column aliases from the publictech_columns_* filters for the given table.
	 *
	 * POST /publictech/v1/nlp/query
	 */
	public function nlp_query( \WP_REST_Request $req ): \WP_REST_Response {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			return new \WP_REST_Response(
				[ 'code' => 'rate_limited', 'message' => $gate->get_error_message(), 'filters' => null ],
				429
			);
		}

		$params      = $req->get_json_params();
		$ai_fallback = (bool) ( $params['ai_fallback'] ?? true );

		if ( ! $ai_fallback ) {
			// Deterministic path must be resolved client-side; should not reach here.
			return new \WP_REST_Response(
				[ 'code' => 'error', 'message' => 'Deterministic intent should be resolved client-side.', 'filters' => null ],
				400
			);
		}

		// ══════════════════════════════════════════════════════════════════════
		// FUTURE AI HOOK SLOT
		// To activate the AI layer, replace the return below with your LLM call.
		//
		// Available context:
		//   $raw_text = sanitize_text_field( $params['parameters']['raw_text'] ?? '' );
		//   $schema   = sanitize_key( $params['schema'] ?? 'pt-grantconts-01' );
		//   $table    = sanitize_key( $params['table']  ?? 'master_table' );
		//
		// Fetch column aliases for the prompt:
		//   $columns = apply_filters( "publictech_columns_{$schema}_{$table}", [] );
		//   $aliases = array_keys( $columns );
		//
		// Call your LLM with $raw_text + $aliases, parse the JSON response, and
		// return it in this exact format (frontend requires zero changes):
		//   return rest_ensure_response( [ 'filters' => $filter_array, 'source' => 'ai' ] );
		// ══════════════════════════════════════════════════════════════════════
		return new \WP_REST_Response( [
			'code'    => 'ai_unavailable',
			'filters' => null,
			'message' => 'Pattern not recognized. The AI query layer is not yet configured.',
		], 503 );
	}

	/**
	 * Verify a reCAPTCHA v3 token and return the score.
	 * Used by the admin test button and by data-explorer.js pre-search check.
	 *
	 * POST /publictech/v1/captcha/verify
	 * Body: { token: string, action: string }
	 * Response: { passed: bool, score: float|null }
	 */
	public function captcha_verify( \WP_REST_Request $req ): \WP_REST_Response {
		$params = $req->get_json_params();
		$token  = sanitize_text_field( (string) ( $params['token']  ?? '' ) );
		$action = sanitize_key( (string) ( $params['action'] ?? '' ) );

		if ( '' === $token ) {
			return new \WP_REST_Response( [ 'passed' => false, 'score' => null, 'message' => 'No token provided.' ], 400 );
		}

		$secret = (string) get_option( Captcha::OPT_SECRET_KEY, '' );
		if ( '' === $secret ) {
			return new \WP_REST_Response( [ 'passed' => true, 'score' => null, 'message' => 'Captcha not configured — skipped.' ] );
		}

		$response = wp_remote_post( 'https://www.google.com/recaptcha/api/siteverify', [
			'timeout' => 5,
			'body'    => [ 'secret' => $secret, 'response' => $token ],
		] );

		if ( is_wp_error( $response ) ) {
			return new \WP_REST_Response( [ 'passed' => true, 'score' => null, 'message' => 'Verify request failed.' ], 503 );
		}

		$data      = json_decode( wp_remote_retrieve_body( $response ), true );
		$score     = isset( $data['score'] ) ? (float) $data['score'] : null;
		$threshold = (float) get_option( Captcha::OPT_THRESHOLD, 0.5 );
		$passed    = $score !== null && $score >= $threshold;

		return rest_ensure_response( [ 'passed' => $passed, 'score' => $score ] );
	}

	public function mp_spend( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			return $gate;
		}
		$mp_id = absint( $req['id'] );
		if ( $mp_id <= 0 || 'member-parliament' !== get_post_type( $mp_id ) ) {
			return new \WP_Error( 'pt_not_found', 'Member not found.', [ 'status' => 404 ] );
		}
		$ext_id = (string) get_post_meta( $mp_id, 'external_mp_id', true );

		// Fallback for new MPs whose external_mp_id wasn't set until the next warm.
		if ( '' === $ext_id ) {
			$op_pol_id = (int) get_post_meta( $mp_id, 'op_politician_id', true );
			if ( $op_pol_id > 0 ) {
				try {
					$row = publictech_db( MP_Finance_Warmer::source_alias() )->select_row(
						"SELECT m.mp_id
						   FROM mp_persons p
						   JOIN mps m ON m.mp_persons_id = p.id
						  WHERE p.op_politician_id = ? AND m.mp_id LIKE 'MP%'
						  LIMIT 1",
						[ $op_pol_id ]
					);
					$ext_id = $row['mp_id'] ?? '';
				} catch ( \Throwable $e ) {
					// Non-fatal — fall through to the 404 below.
				}
			}
		}

		if ( '' === $ext_id ) {
			return new \WP_Error( 'pt_not_found', 'Member not linked to finance schema.', [ 'status' => 404 ] );
		}
		try {
			$rows = publictech_db( MP_Finance_Warmer::cache_alias() )->select(
				'SELECT `fiscal_year`, `category`, `total`
				   FROM `mp_expenditure_periods`
				  WHERE `mp_id` = ?
				  ORDER BY `fiscal_year` ASC, `category` ASC',
				[ $ext_id ]
			);
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] mp_spend failed: ' . $e->getMessage() );
			return new \WP_Error( 'pt_db_error', 'Spending data temporarily unavailable.', [ 'status' => 503 ] );
		}
		$resp = rest_ensure_response( $rows );
		$resp->header( 'Cache-Control', 'public, max-age=300' );
		return $resp;
	}

	/**
	 * Legacy endpoint of the old AI console (POST /ai/query {prompt}). It now hands the question to AI search
	 * (AI_Search::ask, POST /ask), so old pages, bookmarks and external clients get real, read-only answers under the
	 * same quotas, bulk-export rules and paywall. Response keeps the old shape: {sql, rows, schema, notice}.
	 */
	public function ai_query( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$prompt = sanitize_textarea_field( (string) $req->get_param( 'prompt' ) );
		$inner  = new \WP_REST_Request( 'POST', '/' . PUBLICTECH_CORE_REST_NS . '/ask' );
		$inner->set_header( 'content-type', 'application/json' );
		$inner->set_body( (string) wp_json_encode( [ 'question' => $prompt, 'mode' => 'ai' ] ) );
		$res  = AI_Search::instance()->ask( $inner );
		$d    = (array) $res->get_data();
		$rows = (array) ( $d['rows'] ?? [] );
		$note = isset( $d['error'] ) || ! empty( $d['withheld'] ) ? (string) ( $d['message'] ?? '' ) : '';
		if ( '' === $note && ! $rows ) {
			$note = (string) ( $d['explanation'] ?? __( 'No rows matched.', 'publictech-core' ) );
		}
		return new \WP_REST_Response( [
			'sql'         => (string) ( $d['query'] ?? '' ),
			'rows'        => $rows,
			'schema'      => 'grantconts',
			'notice'      => $note,
			'title'       => (string) ( $d['title'] ?? '' ),
			'explanation' => (string) ( $d['explanation'] ?? '' ),
		], 200 );
	}

	public function customizer_save( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$uid = get_current_user_id();
		$raw = (array) $req->get_json_params();

		// Hard cap payload size before we look at the shape; user_meta is not a junk drawer.
		if ( strlen( wp_json_encode( $raw ) ) > 2048 ) {
			return new \WP_Error( 'pt_payload_too_large', 'Customizer payload too large.', [ 'status' => 413 ] );
		}

		// Whitelist + per-key validation. Anything not on the list is dropped silently.
		$valid_curve = [ 'monotone', 'linear', 'step' ];
		$valid_grid  = [ 'off', 'dotted', 'solid' ];
		$valid_bar   = [ 'solid', 'stripe', 'outline' ];
		$valid_font  = [ 'Montserrat', 'JetBrains Mono', 'Georgia' ];

		$clean = [];
		if ( isset( $raw['accent'] ) && is_string( $raw['accent'] ) ) {
			$hex = sanitize_hex_color( $raw['accent'] );
			if ( $hex ) {
				$clean['accent'] = $hex;
			}
		}
		if ( isset( $raw['curve'] ) && in_array( $raw['curve'], $valid_curve, true ) ) { $clean['curve'] = $raw['curve']; }
		if ( isset( $raw['grid']  ) && in_array( $raw['grid'],  $valid_grid,  true ) ) { $clean['grid']  = $raw['grid']; }
		if ( isset( $raw['bar']   ) && in_array( $raw['bar'],   $valid_bar,   true ) ) { $clean['bar']   = $raw['bar']; }
		if ( isset( $raw['font']  ) && in_array( $raw['font'],  $valid_font,  true ) ) { $clean['font']  = $raw['font']; }
		if ( isset( $raw['stroke'] ) ) { $clean['stroke'] = max( 0.5, min( 6.0,  (float) $raw['stroke'] ) ); }
		if ( isset( $raw['marker'] ) ) { $clean['marker'] = max( 0,   min( 12,   (int)   $raw['marker'] ) ); }
		if ( isset( $raw['area']   ) ) { $clean['area']   = max( 0,   min( 1.0,  (float) $raw['area']   ) ); }
		if ( isset( $raw['anim']   ) ) { $clean['anim']   = (bool) $raw['anim']; }

		update_user_meta( $uid, 'pt_chart_theme', wp_json_encode( $clean ) );
		return rest_ensure_response( [ 'ok' => true, 'theme' => $clean ] );
	}

	/* ---------- saved queries + CSV export ---------- */

	/**
	 * Saved-query store. Each query lives under the calling user's user_meta
	 * pt_saved_queries: { id => { id, title, schema, table, filters, order, created } }.
	 * Per-user isolation is enforced by the user_meta scope itself; the export
	 * handler additionally re-checks ownership before running.
	 */
	public function queries_list( \WP_REST_Request $req ): \WP_REST_Response {
		$uid     = get_current_user_id();
		$queries = get_user_meta( $uid, 'pt_saved_queries', true );
		return rest_ensure_response( is_array( $queries ) ? array_values( $queries ) : [] );
	}

	public function queries_save( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$uid   = get_current_user_id();
		$body  = (array) $req->get_json_params();
		$title = sanitize_text_field( (string) ( $body['title']  ?? '' ) );
		$schema= sanitize_key(         (string) ( $body['schema'] ?? '' ) );
		$table = sanitize_key(         (string) ( $body['table']  ?? '' ) );
		if ( '' === $title || '' === $schema || '' === $table ) {
			return new \WP_Error( 'pt_bad_request', 'title, schema, and table are required.', [ 'status' => 400 ] );
		}
		$columns = apply_filters( "publictech_columns_{$schema}_{$table}", [], $schema, $table );
		if ( ! $columns ) {
			return new \WP_Error( 'pt_unknown_table', 'Unknown schema/table.', [ 'status' => 404 ] );
		}
		$tier = Access_Tiers::instance()->quota( $uid );
		if ( '*' !== $tier['schemas'] && ! in_array( $schema, (array) $tier['schemas'], true ) ) {
			return new \WP_Error( 'pt_tier_locked', 'Schema not included in your tier.', [ 'status' => 403 ] );
		}

		$query = [
			'id'      => substr( bin2hex( random_bytes( 8 ) ), 0, 16 ),
			'title'   => $title,
			'schema'  => $schema,
			'table'   => $table,
			'filters' => is_array( $body['filters'] ?? null ) ? $body['filters'] : [],
			'order'   => sanitize_text_field( (string) ( $body['order'] ?? '' ) ),
			'created' => gmdate( 'c' ),
			'runs'    => 0,
		];

		$store = get_user_meta( $uid, 'pt_saved_queries', true );
		$store = is_array( $store ) ? $store : [];
		// Cap stored queries so user_meta can't be DoS'd. Oldest wins on overflow.
		if ( count( $store ) >= 200 ) {
			array_shift( $store );
		}
		$store[ $query['id'] ] = $query;
		update_user_meta( $uid, 'pt_saved_queries', $store );
		return rest_ensure_response( $query );
	}

	public function queries_delete( \WP_REST_Request $req ): \WP_REST_Response {
		$uid   = get_current_user_id();
		$qid   = sanitize_text_field( (string) $req['id'] );
		$store = get_user_meta( $uid, 'pt_saved_queries', true );
		if ( is_array( $store ) && isset( $store[ $qid ] ) ) {
			unset( $store[ $qid ] );
			update_user_meta( $uid, 'pt_saved_queries', $store );
		}
		return rest_ensure_response( [ 'ok' => true ] );
	}

	/**
	 * Stream a saved query's result set as CSV. The query is resolved against
	 * the calling user's saved-query store (ownership-enforced by scope), the
	 * schema/table is whitelisted via the same publictech_columns_* filter the
	 * stream endpoint uses, and tier max_rows clamps the result count.
	 */
	public function export_query_csv( \WP_REST_Request $req ): void {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			wp_send_json( $gate->get_error_data() + [ 'message' => $gate->get_error_message() ], 429 );
			return;
		}

		$uid   = get_current_user_id();
		if ( ! $uid ) {
			wp_send_json( [ 'message' => 'Authentication required.' ], 401 );
			return;
		}
		$qid   = sanitize_text_field( (string) $req['id'] );
		$store = get_user_meta( $uid, 'pt_saved_queries', true );
		$query = is_array( $store ) ? ( $store[ $qid ] ?? null ) : null;
		if ( ! $query ) {
			wp_send_json( [ 'message' => 'Query not found.' ], 404 );
			return;
		}

		$tier  = Access_Tiers::instance()->quota( $uid );
		if ( '*' !== $tier['schemas'] && ! in_array( $query['schema'], (array) $tier['schemas'], true ) ) {
			wp_send_json( [ 'message' => 'Schema not included in your tier.' ], 403 );
			return;
		}

		$columns = apply_filters( "publictech_columns_{$query['schema']}_{$query['table']}", [], $query['schema'], $query['table'] );
		if ( ! $columns ) {
			wp_send_json( [ 'message' => 'No exposed columns for this table.' ], 404 );
			return;
		}

		// Bump the run counter, then stream.
		$store[ $qid ]['runs'] = (int) ( $store[ $qid ]['runs'] ?? 0 ) + 1;
		update_user_meta( $uid, 'pt_saved_queries', $store );

		$filename = sanitize_file_name( $query['title'] ?: 'export' ) . '-' . gmdate( 'Ymd' ) . '.csv';
		$limit    = (int) $tier['max_rows'];

		try {
			$stmt = publictech_db( $query['schema'] )->find(
				$query['table'],
				(array) $query['filters'],
				$columns,
				(string) $query['order'],
				$limit
			);
			stream_csv_rows( $stmt, $filename );
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] export_query_csv failed: ' . $e->getMessage() );
			wp_send_json( [ 'message' => 'Export failed.' ], 500 );
		}
		exit;
	}

	/**
	 * Parliamentary activity for a single MP.
	 *
	 * Sources (all read from pt-grantconts-01):
	 *   mandates    — mp_mandates + op_core_riding (confirmed tables)
	 *   votes       — op_votes_membervote + op_votes_vote (OpenParliament import)
	 *   bills       — op_bills_bill + op_core_session (OpenParliament import)
	 *   committees  — op_committees_committeemembership + op_committees_committee
	 *   elections   — op_elections_electionresult + op_elections_election
	 *
	 * Each data category is wrapped in its own try/catch — a missing table or
	 * wrong column returns an empty array for that category without breaking the rest.
	 *
	 * The join key throughout is op_politician_id (WP post meta → op_core_politician.id).
	 *
	 * GET /publictech/v1/mp/{id}/parliament
	 */
	public function mp_parliament( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			return $gate;
		}
		$mp_id = absint( $req['id'] );
		if ( $mp_id <= 0 || 'member-parliament' !== get_post_type( $mp_id ) ) {
			return new \WP_Error( 'pt_not_found', 'Member not found.', [ 'status' => 404 ] );
		}

		$op_pol_id = (int) get_post_meta( $mp_id, 'op_politician_id', true );

		// No OP link — return empty payload rather than 404 so the page renders cleanly.
		if ( $op_pol_id <= 0 ) {
			$resp = rest_ensure_response( [
				'mandates'       => [],
				'votes'          => null,
				'recent_votes'   => [],
				'bills'          => [],
				'committees'     => [],
				'elections'      => [],
				'op_politician_id' => 0,
			] );
			$resp->header( 'Cache-Control', 'public, max-age=300' );
			return $resp;
		}

		$db = publictech_db( 'pt-grantconts-01' );

		// ── 1. Electoral mandates ──────────────────────────────────────────────
		$mandates = [];
		try {
			$mandates = $db->select(
				'SELECT
				     mm.parliament,
				     mm.start_date,
				     mm.end_date,
				     mm.party,
				     r.name_en AS riding_name,
				     r.province
				 FROM mp_persons p
				 JOIN mp_mandates mm ON mm.mp_id = p.id
				 LEFT JOIN op_core_riding r ON r.id = mm.riding_id
				 WHERE p.op_politician_id = ?
				 ORDER BY COALESCE(mm.start_date, \'1900-01-01\') DESC',
				[ $op_pol_id ]
			);
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] mp_parliament mandates: ' . $e->getMessage() );
		}

		// ── 2. Vote aggregate ──────────────────────────────────────────────────
		// Uses op_bills_membervote (col: vote) — the grantconts import does not
		// include the separate op_votes_* tables from newer OpenParliament exports.
		$vote_summary = null;
		try {
			$rows = $db->select(
				'SELECT
				     COUNT(*)                                   AS total_votes,
				     SUM(CASE WHEN vote = \'Y\' THEN 1 ELSE 0 END) AS yea,
				     SUM(CASE WHEN vote = \'N\' THEN 1 ELSE 0 END) AS nay,
				     SUM(CASE WHEN vote = \'P\' THEN 1 ELSE 0 END) AS paired,
				     0                                         AS abstained
				 FROM op_bills_membervote
				 WHERE politician_id = ?',
				[ $op_pol_id ]
			);
			if ( $rows && isset( $rows[0] ) ) {
				$vote_summary = $rows[0];
			}
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] mp_parliament vote_summary: ' . $e->getMessage() );
		}

		// ── 3. Recent individual votes ─────────────────────────────────────────
		$recent_votes = [];
		try {
			$recent_votes = $db->select(
				'SELECT
				     vq.number          AS vote_number,
				     vq.date            AS vote_date,
				     vq.description_en  AS vote_description,
				     CASE WHEN vq.result = \'Y\' THEN 1 ELSE 0 END AS agreed,
				     vq.yea_total,
				     vq.nay_total,
				     mv.vote            AS ballot,
				     b.number           AS bill_number,
				     b.short_title_en   AS bill_name
				 FROM op_bills_membervote mv
				 JOIN op_bills_votequestion vq ON vq.id = mv.votequestion_id
				 LEFT JOIN op_bills_bill b ON b.id = vq.bill_id
				 WHERE mv.politician_id = ?
				 ORDER BY vq.date DESC
				 LIMIT 25',
				[ $op_pol_id ]
			);
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] mp_parliament recent_votes: ' . $e->getMessage() );
		}

		// ── 4. Bills introduced ────────────────────────────────────────────────
		$bills = [];
		try {
			$bills = $db->select(
				'SELECT
				     b.number,
				     b.name_en        AS name,
				     b.short_title_en,
				     b.introduced,
				     b.status_code    AS status,
				     b.law,
				     s.parliamentnum,
				     s.sessnum
				 FROM op_bills_bill b
				 LEFT JOIN op_core_session s ON s.id = b.session_id
				 WHERE b.sponsor_politician_id = ?
				 ORDER BY b.introduced DESC
				 LIMIT 50',
				[ $op_pol_id ]
			);
		} catch ( \Throwable $e ) {
			error_log( '[PublicTech] mp_parliament bills: ' . $e->getMessage() );
		}

		// ── 5. Committee memberships ───────────────────────────────────────────
		// op_committees_committeemembership is not present in this DB import.
		// Return empty — the template already handles this gracefully.
		$committees = [];

		// ── 6. Election results (popular vote) ─────────────────────────────────
		$elections = [];
		try {
			$elections = $db->select(
				'SELECT
				     er.votes,
				     er.fraction,
				     er.elected,
				     er.candidate_name,
				     er.party_name,
				     e.date       AS election_date,
				     e.byelection,
				     r.name_en   AS riding_name
				 FROM op_elections_electionresult er
				 JOIN op_elections_election e ON e.id = er.election_id
				 LEFT JOIN op_core_riding r ON r.id = e.riding_id
				 WHERE er.politician_id = ?
				 ORDER BY e.date DESC',
				[ $op_pol_id ]
			);
		} catch ( \Throwable $e ) {
			// Table may not exist — silent fallback.
		}

		$resp = rest_ensure_response( [
			'op_politician_id' => $op_pol_id,
			'mandates'         => $mandates,
			'votes'            => $vote_summary,
			'recent_votes'     => $recent_votes,
			'bills'            => $bills,
			'committees'       => $committees,
			'elections'        => $elections,
		] );
		$resp->header( 'Cache-Control', 'public, max-age=3600' );
		return $resp;
	}

	/* ---------- shaping ---------- */

	private function shape_mp( int $post_id ): array {
		$party_terms = wp_get_object_terms( $post_id, 'mp_party',  [ 'fields' => 'names' ] );
		$region_terms = wp_get_object_terms( $post_id, 'mp_region', [ 'fields' => 'names' ] );
		return [
			'id'      => $post_id,
			'name'    => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'slug'    => get_post_field( 'post_name', $post_id ),
			'party'   => $party_terms[0] ?? '',
			'region'  => $region_terms[0] ?? '',
			'riding'  => ( class_exists( Ridings::class ) && method_exists( Ridings::class, 'display_riding_name' ) )
				? Ridings::display_riding_name( $post_id )
				: (string) ( get_post_meta( $post_id, 'pt_mp_district', true ) ?: get_post_meta( $post_id, 'riding', true ) ),
			'spend'   => (int) get_post_meta( $post_id, 'total_spend', true ),
			'flags'   => (int) get_post_meta( $post_id, 'open_flags', true ),
			'votes'   => (int) get_post_meta( $post_id, 'votes_cast', true ),
			'permalink' => get_permalink( $post_id ),
			'photo'     => (string) ( get_the_post_thumbnail_url( $post_id, 'pt-mp-card' ) ?: get_post_meta( $post_id, 'pt_mp_photo_url', true ) ),
			'former'    => class_exists( Ridings::class ) ? Ridings::is_former( $post_id ) : ( 'draft' === get_post_status( $post_id ) ),
			'term_end'  => (string) get_post_meta( $post_id, 'mp_term_end', true ),
		];
	}

	/* ── Map: country detail ──────────────────────────────────────────────── */

	/**
	 * GET /map/country/{cc} — spending breakdown for a recipient country.
	 * Queries grantconts directly (read-only). Results cached 1 hour.
	 */
	public function map_country_detail( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		if ( ( $gate = Throttle::instance()->enforce_rest( $req ) ) instanceof \WP_Error ) {
			return $gate;
		}

		$cc       = strtoupper( trim( (string) $req['cc'] ) );
		$cache_key = 'pt_map_ctry_' . $cc;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			$resp = rest_ensure_response( $cached );
			$resp->header( 'Cache-Control', 'public, max-age=3600' );
			return $resp;
		}

		try {
			$db = publictech_db( \PublicTech\Core\Riding_Cache_Warmer::source_alias() );

			/* Totals */
			$totals = $db->select(
				'SELECT SUM(GREATEST(`agreement_value`, 0)) AS total_spend,
				        COUNT(*) AS total_count
				 FROM `master_table`
				 WHERE `amendment_number` IS NULL AND UPPER(TRIM(`recipient_country`)) = ?',
				[ $cc ]
			);
			if ( empty( $totals[0]['total_count'] ) || (int) $totals[0]['total_count'] === 0 ) {
				return new \WP_Error( 'pt_not_found', 'No data for this country.', [ 'status' => 404 ] );
			}

			/* By fiscal year */
			$by_year = $db->select(
				'SELECT `fiscal_year`,
				        SUM(GREATEST(`agreement_value`, 0)) AS spend,
				        COUNT(*) AS cnt
				 FROM `master_table`
				 WHERE `amendment_number` IS NULL AND UPPER(TRIM(`recipient_country`)) = ?
				   AND `fiscal_year` IS NOT NULL AND `fiscal_year` != \'\'
				 GROUP BY `fiscal_year`
				 ORDER BY `fiscal_year` DESC
				 LIMIT 20',
				[ $cc ]
			);

			/* Top programs */
			$programs = $db->select(
				'SELECT `prog_name_en`                           AS name,
				        MAX(`prog_purpose_en`)                   AS purpose,
				        MAX(`owner_org_title`)                   AS department,
				        SUM(GREATEST(`agreement_value`, 0))      AS spend,
				        COUNT(*)                                 AS cnt
				 FROM `master_table`
				 WHERE `amendment_number` IS NULL AND UPPER(TRIM(`recipient_country`)) = ?
				   AND `prog_name_en` IS NOT NULL AND `prog_name_en` != \'\'
				 GROUP BY `prog_name_en`
				 ORDER BY spend DESC
				 LIMIT 12',
				[ $cc ]
			);

			/* Recent large agreements */
			$recent = $db->select(
				'SELECT `agreement_title_en` AS title,
				        `recipient_legal_name` AS recipient,
				        `fiscal_year`,
				        `agreement_value`      AS value,
				        `prog_name_en`         AS program,
				        `description_eng`      AS description
				 FROM `master_table`
				 WHERE `amendment_number` IS NULL AND UPPER(TRIM(`recipient_country`)) = ?
				   AND `agreement_value` > 0
				 ORDER BY `agreement_value` DESC
				 LIMIT 10',
				[ $cc ]
			);

		} catch ( \Throwable $e ) {
			return new \WP_Error( 'pt_db_error', 'Database unavailable.', [ 'status' => 503 ] );
		}

		/* Get country name from Map_Cache ISO table */
		$name = $cc;
		if ( class_exists( '\\PublicTech\\Core\\Map_Cache' ) ) {
			$iso = \PublicTech\Core\Map_Cache::alpha2_to_iso();
			if ( isset( $iso[ $cc ] ) ) {
				$name = $iso[ $cc ][1];
			}
		}

		$out = [
			'cc'              => $cc,
			'name'            => $name,
			'total_spend'     => (float) ( $totals[0]['total_spend'] ?? 0 ),
			'total_count'     => (int)   ( $totals[0]['total_count'] ?? 0 ),
			'by_fiscal_year'  => array_map( static fn( $r ) => [
				'year'  => (string) $r['fiscal_year'],
				'spend' => (float)  $r['spend'],
				'count' => (int)    $r['cnt'],
			], $by_year ),
			'top_programs'    => array_map( static fn( $r ) => [
				'name'       => (string) $r['name'],
				'purpose'    => (string) ( $r['purpose'] ?? '' ),
				'department' => (string) ( $r['department'] ?? '' ),
				'spend'      => (float)  $r['spend'],
				'count'      => (int)    $r['cnt'],
			], $programs ),
			'recent'          => array_map( static fn( $r ) => [
				'title'       => (string) ( $r['title']       ?? '' ),
				'recipient'   => one_language( (string) ( $r['recipient']   ?? '' ) ),
				'fiscal_year' => (string) ( $r['fiscal_year'] ?? '' ),
				'value'       => (float)  $r['value'],
				'program'     => (string) ( $r['program']     ?? '' ),
				'description' => (string) ( $r['description'] ?? '' ),
			], $recent ),
		];

		set_transient( $cache_key, $out, HOUR_IN_SECONDS );
		$resp = rest_ensure_response( $out );
		$resp->header( 'Cache-Control', 'public, max-age=3600' );
		return $resp;
	}

	/** Start the account's one free trial of a paid tier (see Access_Tiers::start_trial). */
	public function trial_start( \WP_REST_Request $req ): \WP_REST_Response|\WP_Error {
		$res = Access_Tiers::instance()->start_trial( get_current_user_id(), (string) $req['tier'] );
		return is_wp_error( $res ) ? $res : rest_ensure_response( [ 'ok' => true, 'tier' => $res['tier'], 'expires' => gmdate( 'c', $res['expires'] ) ] );
	}
}
