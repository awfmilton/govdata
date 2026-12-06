<?php
/**
 * Public summaries for gated data pages, and registration-wall markup for search engines.
 *
 * The gate is a registration wall, not a paywall: after a few pages, visitors are asked to create a FREE account,
 * which only stops bots and scrapers. Nothing on a data page is ever charged for.
 *
 * Owner decision (2026-12-04): search engines index the full data pages (verified crawlers already bypass the page
 * gate, Access_Gate::is_verified_crawler). Google's structured-data rules cover registration walls as well as
 * paywalls ("requires a subscription or registration"; otherwise showing crawlers more than visitors is "cloaking"):
 * https://developers.google.com/search/docs/appearance/structured-data/paywalled-content. So every gated data page
 * carries schema.org markup saying the body needs registration (isAccessibleForFree false, hasPart with cssSelector
 * .pt-paywalled; Google's property and class names, not a charge). Visitors who hit the gate see the page's
 * public summary above the sign-in prompt, so they still learn something. The summary is also the meta description.
 * Account pages (profile, checkout, billing) are never indexed: they are not data pages and robots.txt disallows them.
 *
 * Summaries are written by Gemini from a block of verified facts per page:
 *   wp govdata-summaries generate [--type=mp] [--ids=1,2] [--limit=N] [--force] [--dry-run]
 * House style: no em or en dashes, except inside official riding names (Gemini::no_dashes keeps those).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Public_Summary {

	public const META      = 'pt_public_summary';
	public const META_HASH = 'pt_public_summary_hash';
	public const META_AT   = 'pt_public_summary_at';
	public const VERSION   = 's2';

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_action( 'wp_head', [ $this, 'head' ], 4 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'govdata-summaries generate', [ $this, 'cli' ] );
			\WP_CLI::add_command( 'govdata-gemini batch', [ Gemini::class, 'cli_batch' ] );
			\WP_CLI::add_command( 'govdata-gemini video', [ Gemini::class, 'cli_video' ] );
			\WP_CLI::add_command( 'govdata-gemini ask', [ Gemini::class, 'cli_ask' ] );
		}
	}

	private function gated_page(): bool {
		return ! is_admin() && Access_Gate::instance()->is_data_page() && ! is_front_page();
	}

	/** The registration-walled part (Google calls it paywalled): the whole page body of a gated data page. */
	public function body_class( array $classes ): array {
		if ( $this->gated_page() ) {
			$classes[] = 'pt-paywalled';
		}
		return $classes;
	}

	public static function summary( int $post_id ): string {
		return trim( (string) get_post_meta( $post_id, self::META, true ) );
	}

	public function head(): void {
		if ( ! $this->gated_page() ) {
			return;
		}
		$id      = is_singular() ? (int) get_queried_object_id() : 0;
		$summary = $id ? self::summary( $id ) : '';
		if ( '' !== $summary ) {
			echo '<meta name="description" content="' . esc_attr( $summary ) . '">' . "\n";
		}
		$ld = [
			'@context'            => 'https://schema.org',
			'@type'               => 'WebPage',
			'name'                => wp_get_document_title(),
			'url'                 => $id ? get_permalink( $id ) : home_url( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ) ),
			'isAccessibleForFree' => false,
			'hasPart'             => [ '@type' => 'WebPageElement', 'isAccessibleForFree' => false, 'cssSelector' => '.pt-paywalled' ],
			'publisher'           => [ '@type' => 'Organization', 'name' => 'govdata.ca' ],
		];
		if ( '' !== $summary ) {
			$ld['description'] = $summary;
		}
		echo '<script type="application/ld+json">' . wp_json_encode( $ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
	}

	/** Summary block for the sign-in prompt (Access_Gate::render_prompt). */
	public static function prompt_block(): string {
		$id = is_singular() ? (int) get_queried_object_id() : 0;
		$s  = $id ? self::summary( $id ) : '';
		if ( '' === $s ) {
			return '';
		}
		return '<section class="pt-gate-summary"><p class="kicker">' . esc_html( get_the_title( $id ) ) . '</p><p>' . esc_html( $s ) . '</p></section>';
	}

	/* ------------------------------------------------------------------ generation */

	private const SYSTEM = <<<'TXT'
You write the short public summary shown at the top of a govdata.ca data page about a Canadian Member of Parliament. It is what search engines and visitors who are not signed in see.

Rules:
- Use ONLY the facts in the JSON you are given. Do not add anything you know from elsewhere. Do not guess. Leave out any fact that is null or missing.
- 2 or 3 plain sentences, at most 320 characters in total. Canadian spelling.
- Neutral and factual: no praise, criticism, adjectives about performance, or comparisons the facts do not state.
- Money: write it like "$941,572". Dates: write them like "October 19, 2015", never "2015-10-19". Periods: use the from/to given (for example "from October 2021 to September 2025").
- Do not use he, she, his or her. Repeat the person's surname or say "the MP".
- Never use em dashes or en dashes ("—" or "–") anywhere, EXCEPT inside a riding name exactly as given in the facts (official riding names such as "Kitchener—Conestoga" contain them). Use commas or periods instead.
- Do not mention govdata.ca, sign-in, accounts or this page.
TXT;

	/**
	 * Generate public summaries with Gemini.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Page type. Only mp for now.
	 * ---
	 * default: mp
	 * ---
	 *
	 * [--ids=<ids>]
	 * : Comma list of post ids.
	 *
	 * [--limit=<n>]
	 * : At most this many pages.
	 *
	 * [--force]
	 * : Redo pages whose facts have not changed.
	 *
	 * [--dry-run]
	 * : Print the facts that would be sent; call nothing.
	 */
	public function cli( $args, $assoc ): void {
		$q = [ 'post_type' => 'member-parliament', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => (int) ( $assoc['limit'] ?? -1 ) ?: -1, 'orderby' => 'ID', 'order' => 'ASC' ];
		if ( ! empty( $assoc['ids'] ) ) {
			$q['post__in'] = array_map( 'intval', explode( ',', (string) $assoc['ids'] ) );
		}
		$ids    = get_posts( $q );
		$schema = [ 'type' => 'OBJECT', 'properties' => [ 'summary' => [ 'type' => 'STRING' ] ], 'required' => [ 'summary' ] ];
		$done   = $skipped = $failed = $fixes = 0;
		foreach ( $ids as $i => $id ) {
			$facts = $this->mp_facts( (int) $id );
			$json  = wp_json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
			$hash  = sha1( self::VERSION . Gemini::model() . $json );
			if ( empty( $assoc['force'] ) && get_post_meta( $id, self::META_HASH, true ) === $hash ) {
				++$skipped;
				continue;
			}
			if ( ! empty( $assoc['dry-run'] ) ) {
				\WP_CLI::log( "[$id] " . $json );
				continue;
			}
			$out = Gemini::json( self::SYSTEM, "Facts:\n" . $json, $schema, 2048, 256 );
			if ( is_wp_error( $out ) || '' === trim( (string) ( $out['summary'] ?? '' ) ) ) {
				++$failed;
				\WP_CLI::warning( "[$id] " . ( is_wp_error( $out ) ? $out->get_error_message() : 'empty summary' ) );
				continue;
			}
			[ $text, $n ] = Gemini::no_dashes( trim( (string) $out['summary'] ), [ (string) ( $facts['riding'] ?? '' ) ] );
			$fixes       += $n;
			update_post_meta( $id, self::META, $text );
			update_post_meta( $id, self::META_HASH, $hash );
			update_post_meta( $id, self::META_AT, gmdate( 'Y-m-d H:i:s' ) );
			++$done;
			if ( 0 === $done % 25 || $i < 3 ) {
				\WP_CLI::log( sprintf( '[%d/%d] %s: %s', $i + 1, count( $ids ), get_the_title( $id ), $text ) );
			}
		}
		\WP_CLI::success( "done $done, skipped $skipped (unchanged), failed $failed, dash fixes $fixes" );
	}

	/** Verified facts for one MP page: post meta, taxonomies and, when available, the bills database. */
	public function mp_facts( int $id ): array {
		$term = static function ( string $tax ) use ( $id ) {
			$t = get_the_terms( $id, $tax );
			return $t && ! is_wp_error( $t ) ? html_entity_decode( $t[0]->name, ENT_QUOTES ) : null;
		};
		$m     = static fn( string $k ) => ( '' !== ( $v = (string) get_post_meta( $id, $k, true ) ) ) ? $v : null;
		$facts = [
			'name'          => html_entity_decode( get_the_title( $id ), ENT_QUOTES ),
			'party'         => $term( 'mp_party' ),
			'riding'        => $m( 'pt_mp_district' ) ?? $m( 'riding' ),
			'province'      => $term( 'mp_region' ),
			'term_start'    => $m( 'mp_term_start' ),
			'term_end'      => $m( 'mp_term_end' ),
			'office_spending' => null,
		];
		if ( $m( 'total_spend' ) ) {
			$facts['office_spending'] = [
				'total_dollars'  => (int) $m( 'total_spend' ),
				'travel_dollars' => $m( 'travel_spend' ) ? (int) $m( 'travel_spend' ) : null,
				'contracts_dollars' => $m( 'contracts_n' ) ? (int) $m( 'contracts_n' ) : null, // contracts_n holds contract spending in dollars (MP finance warmer)
				'from'           => $m( 'finance_data_from' ),
				'to'             => $m( 'finance_data_to' ),
				'source'         => 'House of Commons Members\' Expenditures Reports',
			];
		}
		$pid = (int) get_post_meta( $id, 'op_politician_id', true );
		if ( $pid && Bills_DB::is_configured() ) {
			try {
				$p = Multi_DB::instance()->connection( Bills_DB::ALIAS )->pdo();
				$v = $p->query( "SELECT COUNT(*) n, SUM(mv.vote='Y') y, SUM(mv.vote='N') nn, MIN(v.vote_date) f, MAX(v.vote_date) t
					FROM bill_member_votes mv JOIN bill_votes v ON v.id=mv.vote_id WHERE mv.politician_id=$pid AND v.on_bill=1" )->fetch();
				$s = $p->query( "SELECT COUNT(*) n, SUM(outcome='law') law FROM bills WHERE sponsor_politician_id=$pid" )->fetch();
				$facts['house_votes_on_bills'] = (int) $v['n'] ? [ 'votes' => (int) $v['n'], 'yea' => (int) $v['y'], 'nay' => (int) $v['nn'], 'from' => $v['f'], 'to' => $v['t'] ] : null;
				$facts['bills_sponsored']      = (int) $s['n'] ? [ 'bills' => (int) $s['n'], 'became_law' => (int) $s['law'] ] : null;
			} catch ( \Throwable $e ) {
				// The summary is still useful without the bill record.
			}
		}
		return array_filter( $facts, static fn( $v ) => null !== $v );
	}
}
