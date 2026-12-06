<?php
/**
 * MCP tools catalog, in groups (owner, 2026-12-06). Each account's tier lists the groups it may call
 * (Access_Tiers::tiers() mcp_groups) and how many calls a day it may make (mcp_daily); every call counts.
 *
 *   info   How to use the MCP and the API, and the site's policies. Any client, no key, not counted.
 *   key    The caller's own plan and today's usage. Read-only.
 *   pages  Pre-computed pages: the stored payloads the site already renders (Immigration, countries, foreign aid,
 *          LMIA, MP page summaries, public charts). Read-only; no live SQL, no stream, no AI search.
 *   data   Live data tools (search, stream, health). Institutional today; give a tier 'data' to open them.
 *
 * READ-ONLY, always: no tool writes anything about the caller or any other user (meta, tokens, tier, trial,
 * terms, saved queries, charts, alerts), creates users, or rotates keys. Terms are accepted by a person on the
 * website (Profile, API key), never through MCP. tests/php/unit/McpReadOnlyTest.php checks this file and the server.
 *
 * Arguments are JSON-schema typed; data results are capped to the caller's tier row count.
 *
 * @package PublicTech\MCP
 */

namespace PublicTech\MCP;

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Access_Tiers;
use PublicTech\Core\Country_Reports;
use PublicTech\Core\Immigration_Pages;
use PublicTech\Core\Lmia_Pages;
use PublicTech\Core\Public_Summary;
use PublicTech\Core\Site_Docs;
use PublicTech\Core\Terms;

final class Tools {
	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	/** The groups, in the order tools/list shows them. */
	public const GROUPS = [ 'info', 'key', 'pages', 'data' ];

	/** Tool => group. A tool not listed here does not exist. */
	public const TOOL_GROUPS = [
		'list_docs'          => 'info',
		'get_doc'            => 'info',
		'get_terms'          => 'info',
		'get_policy'         => 'info',
		'get_agents_guide'   => 'info',
		'account.limits'     => 'key',
		'pages.list'         => 'pages',
		'page.immigration'   => 'pages',
		'page.country'       => 'pages',
		'page.countries'     => 'pages',
		'page.foreign_aid'   => 'pages',
		'page.lmia'          => 'pages',
		'page.mp'            => 'pages',
		'charts.public'      => 'pages',
		'chart.public'       => 'pages',
		'mp.search'          => 'data',
		'mp.spending'        => 'data',
		'transactions.stream' => 'data',
		'grants.search'      => 'data',
		'schemas.health'     => 'data',
	];

	/** Documentation tools: any client, no key. */
	public const OPEN_TOOLS = [ 'list_docs', 'get_doc', 'get_terms', 'get_policy', 'get_agents_guide' ];

	/** Policies get_policy serves: name => docs slug, or a WordPress page slug prefixed "page:". */
	public const POLICIES = [
		'terms'          => 'terms-of-use',
		'acceptable-use' => 'acceptable-use',
		'privacy'        => 'privacy-policy',
		'ai-usage'       => 'ai-usage-policy',
		'attribution'    => 'attribution',
		'advertising'    => 'advertising-policy',
		'data-licences'  => 'data-sources',
		'tiers'          => 'tiers-and-limits',
		'api-and-mcp'    => 'api-and-mcp',
		'store'          => 'page:store-policy',
	];

	/** Immigration page keys (Immigration_Pages::TEMPLATES). */
	private static function imm_keys(): array {
		return class_exists( Immigration_Pages::class ) ? array_keys( Immigration_Pages::TEMPLATES )
			: [ 'overview', 'pr_countries', 'temporary', 'refugee_claims', 'express_entry', 'law_parliament', 'jobs', 'asylum' ];
	}

	/** Group of a tool; unknown tools are 'data' (the most restricted), and then fail as unknown. */
	public static function group( string $name ): string {
		return self::TOOL_GROUPS[ $name ] ?? 'data';
	}

	/** Tools that need accepted terms: everything that returns govdata data (pages and data). */
	public static function is_data_tool( string $name ): bool {
		return in_array( self::group( $name ), [ 'pages', 'data' ], true );
	}

	/** What a group needs, said in each tool description. */
	private static function need( string $group ): string {
		return match ( $group ) {
			'info'  => 'Open to everyone, no key.',
			'key'   => 'Needs an API key from any govdata.ca account (free included). Read-only.',
			'pages' => 'Needs an API key from any govdata.ca account (free included) and terms accepted on the website. Pre-computed page data, read-only. Counts toward your daily MCP calls.',
			default => 'Needs an API key from a tier with MCP live data tools (' . implode( ', ', Access_Tiers::instance()->data_tier_labels() ) . ') and terms accepted on the website. Results are capped by your tier\'s rows per query. Counts toward your monthly live-data calls (Analyst, Newsroom) or your daily and monthly MCP calls (Institutional).',
		};
	}

	/** @return array<int,array<string,mixed>> */
	public function doc_definitions(): array {
		$none = [ 'type' => 'object', 'properties' => new \stdClass() ];
		return [
			[ 'name' => 'list_docs', 'description' => 'List govdata.ca documentation and policies (slug, title, summary, updated, urls).', 'inputSchema' => $none ],
			[
				'name'        => 'get_doc',
				'description' => 'Get one govdata.ca document as Markdown with its metadata (how to use the site, the API and the MCP, and the policies).',
				'inputSchema' => [ 'type' => 'object', 'required' => [ 'slug' ], 'properties' => [ 'slug' => [ 'type' => 'string', 'description' => 'Document slug from list_docs, e.g. "api-and-mcp".' ] ] ],
			],
			[ 'name' => 'get_terms', 'description' => 'Read this first. The terms of use, acceptable use policy, attribution policy and AI usage policy, with the current terms version. Your user accepts the terms on the website (Profile, API key); MCP cannot accept them.', 'inputSchema' => $none ],
			[
				'name'        => 'get_policy',
				'description' => 'One of the site\'s policies as text: ' . implode( ', ', array_keys( self::POLICIES ) ) . '.',
				'inputSchema' => [ 'type' => 'object', 'required' => [ 'name' ], 'properties' => [ 'name' => [ 'type' => 'string', 'enum' => array_keys( self::POLICIES ) ] ] ],
			],
			[ 'name' => 'get_agents_guide', 'description' => 'The guide for AI agents and developers: how to use govdata.ca through the MCP and the API, step by step.', 'inputSchema' => $none ],
		];
	}

	/** @return array<int,array<string,mixed>> */
	public function page_definitions(): array {
		$none = [ 'type' => 'object', 'properties' => new \stdClass() ];
		return [
			[ 'name' => 'account.limits', 'description' => 'Your plan: tier, the MCP tool groups you may call, and your MCP calls today and the daily limit.', 'inputSchema' => $none ],
			[ 'name' => 'pages.list', 'description' => 'What the page tools can return: Immigration page keys, country slugs, and how to find MP, LMIA and chart ids.', 'inputSchema' => $none ],
			[
				'name'        => 'page.immigration',
				'description' => 'The data behind one govdata.ca Immigration page, as the page shows it (figures, tables, sources).',
				'inputSchema' => [ 'type' => 'object', 'required' => [ 'key' ], 'properties' => [ 'key' => [ 'type' => 'string', 'enum' => self::imm_keys() ] ] ],
			],
			[
				'name'        => 'page.country',
				'description' => 'The data behind one country page (/country/{slug}/): immigration, aid, grants, laws, bills, parliamentarians born there.',
				'inputSchema' => [ 'type' => 'object', 'required' => [ 'slug' ], 'properties' => [ 'slug' => [ 'type' => 'string', 'description' => 'Country slug from pages.list, e.g. "india".' ] ] ],
			],
			[ 'name' => 'page.countries', 'description' => 'The data behind /countries/: every country\'s totals and the cross-country analysis.', 'inputSchema' => $none ],
			[ 'name' => 'page.foreign_aid', 'description' => 'The data behind /foreign-aid/: Canada\'s aid totals, channels, refugee costs and laws.', 'inputSchema' => $none ],
			[
				'name'        => 'page.lmia',
				'description' => 'The data behind the LMIA pages: the national summary (no arguments), one riding (riding: 5-digit federal riding number) or one employer (employer: id).',
				'inputSchema' => [ 'type' => 'object', 'properties' => [ 'riding' => [ 'type' => 'string', 'pattern' => '^[0-9]{5}$' ], 'employer' => [ 'type' => 'integer', 'minimum' => 1 ] ] ],
			],
			[
				'name'        => 'page.mp',
				'description' => 'One Member of Parliament\'s page summary: name, party, riding, record, office spending totals and the public summary.',
				'inputSchema' => [ 'type' => 'object', 'required' => [ 'mp_id' ], 'properties' => [ 'mp_id' => [ 'type' => 'integer', 'description' => 'Post id of the member (in the page URL\'s data, or from charts and links).' ], 'slug' => [ 'type' => 'string', 'description' => 'Or the slug from /mp/{slug}/.' ] ] ],
			],
			[
				'name'        => 'charts.public',
				'description' => 'Charts people have published to the gallery: id, title, description, kind, link. Newest first.',
				'inputSchema' => [ 'type' => 'object', 'properties' => [ 'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ], 'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ] ] ],
			],
			[
				'name'        => 'chart.public',
				'description' => 'One published chart: its spec and its data source (rows when the chart stores them).',
				'inputSchema' => [ 'type' => 'object', 'required' => [ 'id' ], 'properties' => [ 'id' => [ 'type' => 'integer', 'minimum' => 1 ] ] ],
			],
		];
	}

	/** @return array<int,array<string,mixed>> */
	public function definitions(): array {
		return [
			[
				'name'        => 'mp.search',
				'description' => 'Search Members of Parliament by name, party, region or postal-code prefix. Returns id, name, party, region, riding, total_spend, open_flags.',
				'inputSchema' => [
					'type'       => 'object',
					'properties' => [
						'q'        => [ 'type' => 'string',  'description' => 'Free-text search across name and riding.' ],
						'party'    => [ 'type' => 'array',   'items' => [ 'type' => 'string' ] ],
						'region'   => [ 'type' => 'array',   'items' => [ 'type' => 'string' ] ],
						'postal'   => [ 'type' => 'string',  'description' => 'Postal-code prefix, e.g. K1A or V8L.' ],
						'limit'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 25 ],
					],
				],
			],
			[
				'name'        => 'mp.spending',
				'description' => 'Return spending for a Member of Parliament, grouped by fiscal year and category.',
				'inputSchema' => [
					'type'       => 'object',
					'required'   => [ 'mp_id' ],
					'properties' => [
						'mp_id'     => [ 'type' => 'integer', 'description' => 'WordPress post id of the member.' ],
						'from_year' => [ 'type' => 'integer', 'minimum' => 1990, 'maximum' => 2100 ],
						'to_year'   => [ 'type' => 'integer', 'minimum' => 1990, 'maximum' => 2100 ],
					],
				],
			],
			[
				'name'        => 'transactions.stream',
				'description' => 'Stream raw transactions from a configured schema/table. Honour your tier row cap. Filters are applied as ANDed equality constraints.',
				'inputSchema' => [
					'type'       => 'object',
					'required'   => [ 'schema', 'table' ],
					'properties' => [
						'schema'  => [ 'type' => 'string' ],
						'table'   => [ 'type' => 'string' ],
						'filters' => [ 'type' => 'array' ],
						'order'   => [ 'type' => 'string' ],
						'limit'   => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 250000 ],
					],
				],
			],
			[
				'name'        => 'grants.search',
				'description' => 'Search the grants/contributions schema (pt-grants-02). Supports recipient name, region, category, amount range.',
				'inputSchema' => [
					'type'       => 'object',
					'properties' => [
						'recipient' => [ 'type' => 'string' ],
						'region'    => [ 'type' => 'string' ],
						'category'  => [ 'type' => 'string' ],
						'min_cad'   => [ 'type' => 'number' ],
						'max_cad'   => [ 'type' => 'number' ],
						'from_date' => [ 'type' => 'string', 'format' => 'date' ],
						'to_date'   => [ 'type' => 'string', 'format' => 'date' ],
						'limit'     => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100 ],
					],
				],
			],
			[
				'name'        => 'schemas.health',
				'description' => 'Return live connection latency + status for every configured database alias.',
				'inputSchema' => [ 'type' => 'object', 'properties' => [] ],
			],
		];
	}

	public function available( ?int $user_id ): array {
		$groups = $user_id ? Access_Tiers::mcp_groups( Access_Tiers::instance()->quota( $user_id ) ) : [ 'info' ];
		$tools  = array_merge( $this->doc_definitions(), $this->page_definitions(), $this->definitions() );
		$tools  = array_map( static function ( array $t ) use ( $groups ): array {
			$g = self::group( $t['name'] );
			$t['description'] = self::need( $g ) . ( in_array( $g, $groups, true ) ? '' : ' Not on your plan.' ) . ' ' . $t['description']
				. ( 'info' === $g ? '' : ' Keep the attribution object it returns.' );
			return $t;
		}, $tools );
		return [ 'tools' => array_values( $tools ) ];
	}

	/** Documentation and policy tools. */
	private function call_doc_tool( string $name, array $args ): array {
		$docs = Site_Docs::instance();
		$base = home_url( '/' );
		switch ( $name ) {
			case 'list_docs':
				$payload = [
					'terms_version' => Terms::VERSION,
					'notice'        => Server::notice(),
					'docs'          => array_values( array_map( static fn( $d ) => Site_Docs::index_entry( $d, $base ), $docs->all() ) ),
					'policies'      => array_keys( self::POLICIES ),
				];
				break;
			case 'get_doc':
				$doc = $docs->get( sanitize_key( (string) ( $args['slug'] ?? '' ) ) );
				if ( ! $doc ) {
					throw new \RuntimeException( 'No such document. Call list_docs for the slugs.', -32004 );
				}
				$payload = Site_Docs::full_entry( $doc, $base );
				break;
			case 'get_policy':
				$payload = $this->policy( (string) ( $args['name'] ?? '' ), $base );
				break;
			case 'get_agents_guide':
				$file = dirname( Site_Docs::dir() ) . '/agents/agents.md';
				if ( ! is_readable( $file ) ) {
					throw new \RuntimeException( 'The agents guide is not available.', -32004 );
				}
				$payload = [ 'title' => 'govdata.ca for AI agents and developers', 'url' => home_url( '/agents/' ), 'markdown' => (string) file_get_contents( $file ) ]; // phpcs:ignore WordPress.WP.AlternativeFunctions
				break;
			default: // get_terms
				$payload = Terms::payload();
		}
		return [ 'content' => [ [ 'type' => 'text', 'text' => wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ] ] ];
	}

	private function policy( string $name, string $base ): array {
		$ref = self::POLICIES[ sanitize_key( $name ) ] ?? null;
		if ( null === $ref ) {
			throw new \RuntimeException( 'Unknown policy. One of: ' . implode( ', ', array_keys( self::POLICIES ) ) . '.', -32602 );
		}
		if ( str_starts_with( $ref, 'page:' ) ) {
			$page = get_page_by_path( substr( $ref, 5 ) );
			if ( ! $page || 'publish' !== $page->post_status ) {
				throw new \RuntimeException( 'That policy page is not published.', -32004 );
			}
			return [ 'name' => $name, 'title' => get_the_title( $page ), 'url' => get_permalink( $page ), 'text' => trim( wp_strip_all_tags( strip_shortcodes( (string) $page->post_content ) ) ) ];
		}
		$doc = Site_Docs::instance()->get( $ref );
		if ( ! $doc ) {
			throw new \RuntimeException( 'That policy is not available.', -32004 );
		}
		return [ 'name' => $name ] + Site_Docs::full_entry( $doc, $base );
	}

	/** The attribution a data tool's result carries. */
	public static function attribution_for( string $name, array $args ): array {
		$gc   = 'Government of Canada (Open Government Licence – Canada)';
		$hoc  = 'House of Commons of Canada';
		$op   = 'openparliament.ca';
		$home = home_url( '/' );
		return match ( $name ) {
			'mp.search'           => Terms::attribution( 'Members of Parliament directory', home_url( '/directory/' ), [ $hoc, $op ] ),
			'mp.spending'         => Terms::attribution( 'MP expenditures (House of Commons proactive disclosure)', isset( $args['mp_id'] ) && function_exists( 'get_permalink' ) ? ( get_permalink( (int) $args['mp_id'] ) ?: $home ) : $home, [ $hoc ] ),
			'grants.search'       => Terms::attribution( 'Federal grants and contributions', $home, [ $gc ] ),
			'transactions.stream' => Terms::attribution( 'Dataset ' . sanitize_key( (string) ( $args['schema'] ?? '' ) ) . '.' . sanitize_key( (string) ( $args['table'] ?? '' ) ), $home, [ $gc, $hoc, $op ] ),
			'page.immigration'    => Terms::attribution( 'Immigration pages', home_url( '/immigration/' ), [ $gc, 'Statistics Canada', 'Immigration and Refugee Board of Canada (non-commercial use only)', 'Canada Border Services Agency (non-commercial use only)', $hoc ] ),
			'page.country', 'page.countries' => Terms::attribution( 'Country pages', home_url( '/countries/' ), [ $gc, 'OECD', 'Wikidata', 'Immigration and Refugee Board of Canada (non-commercial use only)', $hoc ] ),
			'page.foreign_aid'    => Terms::attribution( 'Foreign aid', home_url( '/foreign-aid/' ), [ $gc, 'OECD', $hoc ] ),
			'page.lmia'           => Terms::attribution( 'LMIA employers', home_url( '/lmia/' ), [ $gc ] ),
			'page.mp'             => Terms::attribution( 'Members of Parliament', isset( $args['mp_id'] ) && function_exists( 'get_permalink' ) ? ( get_permalink( (int) $args['mp_id'] ) ?: $home ) : $home, [ $hoc . ' (non-commercial use only)', $op ] ),
			'charts.public', 'chart.public' => Terms::attribution( 'Public charts', home_url( '/charts/' ), [ $gc, $hoc ] ),
			default               => Terms::attribution( 'govdata.ca data (' . $name . ')', $home, [ $gc, $hoc, $op ] ),
		};
	}

	public function call( ?int $user_id, string $name, array $args, int $row_cap ): array {
		if ( ! isset( self::TOOL_GROUPS[ $name ] ) ) {
			throw new \RuntimeException( 'Unknown tool: ' . $name, -32601 );
		}
		$group = self::group( $name );
		if ( 'info' === $group ) {
			return $this->call_doc_tool( $name, $args );
		}
		$quota = Access_Tiers::instance()->quota( $user_id );

		$payload = match ( $name ) {
			'account.limits'      => $this->limits( (int) $user_id, $quota ),
			'pages.list'          => $this->pages_list(),
			'page.immigration'    => $this->need_payload( Immigration_Pages::instance()->payload( sanitize_key( (string) ( $args['key'] ?? '' ) ) ) ),
			'page.country'        => $this->need_payload( Country_Reports::instance()->country( sanitize_title( (string) ( $args['slug'] ?? '' ) ) ) ),
			'page.countries'      => $this->need_payload( [ 'index' => Country_Reports::instance()->index(), 'analysis' => Country_Reports::instance()->analysis() ] ),
			'page.foreign_aid'    => $this->need_payload( Country_Reports::instance()->aid() ),
			'page.lmia'           => $this->lmia( $args ),
			'page.mp'             => $this->mp_page( $args ),
			'charts.public'       => $this->charts_public( $args ),
			'chart.public'        => $this->chart_public( (int) ( $args['id'] ?? 0 ) ),
			'mp.search'           => $this->mp_search( $args, $row_cap ),
			'mp.spending'         => $this->mp_spending( $args ),
			'transactions.stream' => $this->stream( $args, $row_cap, $quota ),
			'grants.search'       => $this->grants_search( $args, $row_cap ),
			'schemas.health'      => \PublicTech\Core\Multi_DB::instance()->health(),
			default               => throw new \RuntimeException( 'Unknown tool: ' . $name, -32601 ),
		};

		$content = [ [ 'type' => 'text', 'text' => wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ] ];
		if ( 'key' === $group ) {
			return [ 'content' => $content ];
		}
		$attribution = self::attribution_for( $name, $args );
		$content[]   = [ 'type' => 'text', 'text' => 'Attribution (required). Visible credit wherever this data is shown or used: ' . $attribution['text'] . ' <' . $attribution['url'] . '>. Original sources: ' . implode( '; ', $attribution['original_sources'] ) . '. In any code that uses this data, put this comment on every related function, data structure, query, constant and block of text: ' . $attribution['code_comment'] ];
		return [
			'content'     => $content,
			'attribution' => $attribution,
			'_meta'       => [ 'attribution' => $attribution, 'terms_version' => Terms::VERSION ],
		];
	}

	/* ----- pre-computed pages (read-only) ----- */

	private function need_payload( $p ) {
		if ( null === $p || ( is_array( $p ) && ! array_filter( $p, static fn( $v ) => null !== $v ) ) ) {
			throw new \RuntimeException( 'No such page, or its data is being rebuilt. Call pages.list.', -32004 );
		}
		return $p;
	}

	private function limits( int $user_id, array $quota ): array {
		$u = Access_Tiers::instance()->mcp_usage( $user_id );
		return [
			'tier'                    => (string) ( $quota['label'] ?? '' ),
			'mcp_groups'              => Access_Tiers::mcp_groups( $quota ),
			'mcp_calls_today'         => $u['day'][0],
			'mcp_calls_daily'         => $u['day'][1],
			'mcp_calls_this_month'    => $u['month'][0],
			'mcp_calls_monthly'       => $u['month'][1],
			'live_data_calls_this_month' => $u['data_month'][0],
			'live_data_calls_monthly' => $u['data_month'][1],
			'rows_per_query'          => (int) ( $quota['max_rows'] ?? 0 ),
			'requests_per_min'        => (int) ( $quota['rpm'] ?? 0 ),
			'day_resets_at'           => $u['resets']['day'],
			'month_resets_at'         => $u['resets']['month'],
			'note'                    => 'null means no limit of that kind on your plan. Live-data calls on Analyst and Newsroom use their own monthly budget, not the daily limit.',
			'terms_accepted'          => Terms::has_accepted( $user_id ),
			'plans'                   => home_url( '/pricing/' ),
			'enterprise'              => 'Higher volumes: a quoted Enterprise plan, ' . Access_Tiers::ENTERPRISE_CONTACT,
		];
	}

	private function pages_list(): array {
		$ix = Country_Reports::instance()->index();
		return [
			'page.immigration' => self::imm_keys(),
			'page.country'     => array_values( array_map( static fn( $r ) => [ 'slug' => (string) ( $r['slug'] ?? '' ), 'name' => (string) ( $r['name'] ?? '' ) ], (array) ( $ix['countries'] ?? [] ) ) ),
			'page.countries'   => 'no arguments',
			'page.foreign_aid' => 'no arguments',
			'page.lmia'        => 'no arguments for the national summary; riding = 5-digit federal riding number (as in /lmia/riding/{number}-{slug}/); employer = id (as in /lmia/employer/{id}-{slug}/)',
			'page.mp'          => 'mp_id (post id) or slug (as in /mp/{slug}/); the directory is ' . home_url( '/mp/' ),
			'chart.public'     => 'id from charts.public',
		];
	}

	private function lmia( array $a ): array {
		if ( ! class_exists( Lmia_Pages::class ) ) {
			throw new \RuntimeException( 'LMIA pages are not available.', -32004 );
		}
		$p = Lmia_Pages::instance();
		if ( ! empty( $a['employer'] ) ) {
			return $this->need_payload( $p->employer( (int) $a['employer'] ) );
		}
		if ( ! empty( $a['riding'] ) ) {
			return $this->need_payload( $p->riding( (string) $a['riding'] ) );
		}
		return $this->need_payload( $p->summary() );
	}

	private function mp_page( array $a ): array {
		$id = (int) ( $a['mp_id'] ?? 0 );
		if ( ! $id && ! empty( $a['slug'] ) ) {
			$post = get_page_by_path( sanitize_title( (string) $a['slug'] ), OBJECT, 'member-parliament' );
			$id   = $post ? (int) $post->ID : 0;
		}
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'member-parliament' !== $post->post_type || 'publish' !== $post->post_status ) {
			throw new \RuntimeException( 'No such member page.', -32004 );
		}
		$meta = static fn( string $k ) => get_post_meta( $id, $k, true );
		return [
			'id'             => $id,
			'name'           => $post->post_title,
			'url'            => get_permalink( $id ),
			'party'          => wp_get_object_terms( $id, 'mp_party', [ 'fields' => 'names' ] )[0] ?? '',
			'region'         => wp_get_object_terms( $id, 'mp_region', [ 'fields' => 'names' ] )[0] ?? '',
			'riding'         => (string) ( $meta( 'pt_mp_district' ) ?: $meta( 'riding' ) ),
			'caucus_role'    => (string) $meta( 'caucus_role' ),
			'first_elected'  => (string) $meta( 'first_elected' ),
			'tenure'         => (string) $meta( 'tenure' ),
			'committees'     => wp_get_object_terms( $id, 'mp_committee', [ 'fields' => 'names' ] ),
			'office_spending' => [ 'total' => (int) $meta( 'total_spend' ), 'travel' => (int) $meta( 'travel_spend' ), 'from' => (string) $meta( 'finance_data_from' ), 'to' => (string) $meta( 'finance_data_to' ) ],
			'votes_cast'     => (int) $meta( 'votes_cast' ),
			'summary'        => Public_Summary::summary( $id ),
		];
	}

	private function charts_public( array $a ): array {
		$q = new \WP_Query( [
			'post_type'      => 'user-chart',
			'post_status'    => 'publish',
			'posts_per_page' => max( 1, min( 50, (int) ( $a['per_page'] ?? 20 ) ) ),
			'paged'          => max( 1, (int) ( $a['page'] ?? 1 ) ),
			'orderby'        => 'date',
			'order'          => 'DESC',
		] );
		return [
			'total'  => (int) $q->found_posts,
			'charts' => array_map( static fn( \WP_Post $p ) => [
				'id' => $p->ID, 'title' => $p->post_title, 'description' => $p->post_excerpt,
				'kind' => wp_get_object_terms( $p->ID, 'chart_kind', [ 'fields' => 'names' ] )[0] ?? '',
				'url' => get_permalink( $p->ID ), 'published' => get_the_date( 'Y-m-d', $p ),
			], $q->posts ),
		];
	}

	private function chart_public( int $id ): array {
		$p = $id ? get_post( $id ) : null;
		if ( ! $p || 'user-chart' !== $p->post_type || 'publish' !== $p->post_status ) {
			throw new \RuntimeException( 'No such published chart.', -32004 );
		}
		return [
			'id' => $id, 'title' => $p->post_title, 'description' => $p->post_excerpt, 'url' => get_permalink( $id ),
			'spec'   => json_decode( (string) get_post_meta( $id, 'pt_spec', true ), true ),
			'source' => json_decode( (string) get_post_meta( $id, 'pt_source', true ), true ),
		];
	}

	/* ----- implementations ----- */

	private function mp_search( array $a, int $cap ): array {
		$limit = min( (int) ( $a['limit'] ?? 25 ), $cap );
		$args = [
			'post_type'      => 'member-parliament',
			'posts_per_page' => $limit,
			's'              => (string) ( $a['q'] ?? '' ),
		];
		if ( ! empty( $a['party'] ) ) {
			$args['tax_query'][] = [ 'taxonomy' => 'mp_party', 'field' => 'slug', 'terms' => array_map( 'sanitize_title', (array) $a['party'] ) ];
		}
		if ( ! empty( $a['region'] ) ) {
			$args['tax_query'][] = [ 'taxonomy' => 'mp_region', 'field' => 'slug', 'terms' => array_map( 'sanitize_title', (array) $a['region'] ) ];
		}
		if ( ! empty( $a['postal'] ) ) {
			$args['meta_query'][] = [ 'key' => 'postal_codes', 'value' => sanitize_text_field( (string) $a['postal'] ), 'compare' => 'LIKE' ];
		}
		$q = new \WP_Query( $args );
		return [ 'total' => (int) $q->found_posts, 'rows' => array_map( [ $this, 'shape_mp' ], $q->posts ) ];
	}

	private function mp_spending( array $a ): array {
		$mp_id = (int) ( $a['mp_id'] ?? 0 );
		if ( $mp_id <= 0 || 'member-parliament' !== get_post_type( $mp_id ) ) {
			throw new \RuntimeException( 'mp_id is required', -32602 );
		}
		// external_mp_id is a string key (may be non-numeric); the legacy (int)
		// cast silently zeroed valid ids.
		$ext = (string) get_post_meta( $mp_id, 'external_mp_id', true );
		if ( '' === $ext ) {
			throw new \RuntimeException( 'mp_id is not linked to a finance row', -32004 );
		}
		// Served from the precomputed cache DB (mp_expenditure_periods, already
		// aggregated), mirroring REST_API::mp_spend. The old pt-finance-01.
		// expenditures table is no longer populated — see MP-FINANCE-DATA.md.
		$rows = publictech_db( \PublicTech\Core\MP_Finance_Warmer::cache_alias() )->select(
			'SELECT `fiscal_year`, `category`, `total`
			   FROM `mp_expenditure_periods`
			  WHERE `mp_id` = ?
			  ORDER BY `fiscal_year` ASC, `category` ASC',
			[ $ext ]
		);
		// Optional year narrowing. fiscal_year may be "2022" or "2022-2023", so
		// compare on the leading year in PHP rather than in SQL.
		$from = isset( $a['from_year'] ) ? (int) $a['from_year'] : 0;
		$to   = isset( $a['to_year'] )   ? (int) $a['to_year']   : 0;
		if ( $from || $to ) {
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $from, $to ) {
				$yr = (int) substr( (string) ( $r['fiscal_year'] ?? '' ), 0, 4 );
				return ( ! $from || $yr >= $from ) && ( ! $to || $yr <= $to );
			} ) );
		}
		return $rows;
	}

	private function stream( array $a, int $cap, array $quota ): array {
		$schema = sanitize_key( (string) ( $a['schema'] ?? '' ) );
		$table  = sanitize_key( (string) ( $a['table']  ?? '' ) );
		if ( '*' !== $quota['schemas'] && ! in_array( $schema, (array) $quota['schemas'], true ) ) {
			throw new \RuntimeException( 'Schema not included in your tier.', -32003 );
		}
		$cols = apply_filters( "publictech_columns_{$schema}_{$table}", [], $schema, $table );
		if ( ! $cols ) {
			throw new \RuntimeException( "No exposed columns for {$schema}.{$table}", -32004 );
		}
		$limit = min( (int) ( $a['limit'] ?? 1000 ), $cap );
		$stmt  = publictech_db( $schema )->find( $table, (array) ( $a['filters'] ?? [] ), $cols, (string) ( $a['order'] ?? '' ), $limit );
		return $stmt->fetchAll();
	}

	private function grants_search( array $a, int $cap ): array {
		$filters = [];
		$columns = [
			'recipient_name' => '`disbursements`.`recipient_name`',
			'region'         => '`disbursements`.`region`',
			'category'       => '`disbursements`.`category`',
			'amount_cad'     => '`disbursements`.`amount_cad`',
			'awarded_date'   => '`disbursements`.`awarded_date`',
		];
		if ( ! empty( $a['recipient'] ) ) $filters[] = [ 'col' => 'recipient_name', 'op' => 'LIKE', 'val' => '%' . sanitize_text_field( $a['recipient'] ) . '%' ];
		if ( ! empty( $a['region'] ) )    $filters[] = [ 'col' => 'region',         'op' => '=',    'val' => sanitize_text_field( $a['region'] ) ];
		if ( ! empty( $a['category'] ) )  $filters[] = [ 'col' => 'category',       'op' => '=',    'val' => sanitize_text_field( $a['category'] ) ];
		if ( isset( $a['min_cad'] ) )     $filters[] = [ 'col' => 'amount_cad',     'op' => '>=',   'val' => (float) $a['min_cad'] ];
		if ( isset( $a['max_cad'] ) )     $filters[] = [ 'col' => 'amount_cad',     'op' => '<=',   'val' => (float) $a['max_cad'] ];
		if ( ! empty( $a['from_date'] ) && ! empty( $a['to_date'] ) ) {
			$filters[] = [ 'col' => 'awarded_date', 'op' => 'BETWEEN', 'val' => [ $a['from_date'], $a['to_date'] ] ];
		}
		$limit = min( (int) ( $a['limit'] ?? 100 ), $cap );
		$stmt  = publictech_db( 'pt-grants-02' )->find( 'disbursements', $filters, $columns, 'amount_cad DESC', $limit );
		return $stmt->fetchAll();
	}

	private function shape_mp( \WP_Post $p ): array {
		return [
			'id'     => $p->ID,
			'name'   => $p->post_title,
			'party'  => wp_get_object_terms( $p->ID, 'mp_party',  [ 'fields' => 'names' ] )[0] ?? '',
			'region' => wp_get_object_terms( $p->ID, 'mp_region', [ 'fields' => 'names' ] )[0] ?? '',
			'riding' => (string) get_post_meta( $p->ID, 'riding', true ),
			'spend'  => (int) get_post_meta( $p->ID, 'total_spend', true ),
			'flags'  => (int) get_post_meta( $p->ID, 'open_flags',  true ),
			'url'    => get_permalink( $p->ID ),
		];
	}
}
