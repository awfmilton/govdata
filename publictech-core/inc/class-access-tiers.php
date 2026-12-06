<?php
/**
 * Paid access tier registry.
 *
 * Each tier defines a request budget (requests/minute, requests/day),
 * max row payload per response, allowed schemas, and whether the tier may
 * use the MCP server for long-form AI queries. Tiers map to WooCommerce
 * subscription products via the `pt_tier` user meta key written by the
 * billing layer; visitors with no subscription resolve to the free tier.
 *
 * The Throttle class consults these definitions on every request.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Access_Tiers {
	private static ?self $instance = null;

	public const META_TIER  = 'pt_tier';
	public const META_TOKEN = 'pt_mcp_token';

	/* Free trial of a paid tier: once per account, no card, reverts automatically when it ends. */
	public const META_TRIAL_TIER    = 'pt_trial_tier';
	public const META_TRIAL_EXPIRES = 'pt_trial_expires';
	public const META_TRIAL_USED    = 'pt_trial_used';
	public const TRIAL_DAYS         = 14;
	public const TRIAL_TIERS        = [ 'analyst', 'newsroom' ];

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'show_user_profile',        [ $this, 'render_admin_token_box' ] );
		add_action( 'edit_user_profile',        [ $this, 'render_admin_token_box' ] );
		add_action( 'personal_options_update',  [ $this, 'maybe_rotate_token' ] );
		add_action( 'edit_user_profile_update', [ $this, 'maybe_rotate_token' ] );
	}

	/**
	 * Tier catalog. Override at runtime via the `publictech_tiers` filter.
	 *
	 * @return array<string,array{
	 *   label:string, price_monthly:int,
	 *   rpm:int, rpd:int, max_rows:int,
	 *   schemas:array<int,string>|string,
	 *   mcp:bool, concurrent:int,
	 *   mcp_groups:array<int,string>, mcp_daily:int,
	 *   charts.create:bool
	 * }>
	 *
	 * MCP (owner, 2026-12-06):
	 *   mcp         the data API by key and the MCP's live data tools (the "data" group). Institutional only.
	 *   mcp_groups  the MCP tool groups this tier may call (\PublicTech\MCP\Tools::GROUPS):
	 *                 info   how to use the MCP and the API, and the site's policies (no key needed)
	 *                 key    the caller's own plan and usage (read-only)
	 *                 pages  pre-computed pages: the stored payloads the site renders, read-only (no live SQL)
	 *                 data   live data tools (search, stream); also needs mcp = true for the data API by key
	 *               Opening fuller tools to a tier later is adding 'data' here (and setting mcp = true).
	 *   mcp_daily   MCP calls a day per account (tools/call and resources/read), counted on every tier.
	 */
	public function tiers(): array {
		$defaults = [
			// Unauthenticated visitors. Intentionally tight to discourage drive-by scraping (100 rows a query, 10 a minute,
			// 200 a day); grantconts is included so the Data Explorer works for visitors. Signed-in free users get the next bucket.
			'anonymous' => [
				'label' => 'Anonymous', 'price_monthly' => 0,
				'rpm' => 10, 'rpd' => 200, 'max_rows' => 100,
				'schemas' => [ 'pt-grantconts-01', 'pt-finance-01' ],
				'mcp' => false, 'concurrent' => 1,
				'mcp_groups' => [ 'info' ], 'mcp_daily' => 0,
				'charts.create' => false,
			],
			'free' => [
				'label' => 'Free', 'price_monthly' => 0,
				'rpm' => 20, 'rpd' => 500, 'max_rows' => 500,
				'schemas' => [ 'pt-grantconts-01', 'pt-finance-01', 'pt-grants-02' ],
				'mcp' => false, 'concurrent' => 1,
				'mcp_groups' => [ 'info', 'key', 'pages' ], 'mcp_daily' => 200,
				'charts.create' => true,    // owner, 2026-12-06: every signed-in account may build and save charts
			],
			'analyst' => [
				'label' => 'Analyst', 'price_monthly' => 19,
				'rpm' => 120, 'rpd' => 10_000, 'max_rows' => 5_000,
				'schemas' => '*', 'mcp' => false, 'concurrent' => 3,   // API and MCP: Institutional only (owner, 2026-11-30)
				'mcp_groups' => [ 'info', 'key', 'pages' ], 'mcp_daily' => 1_000,
				'charts.create' => true,
			],
			'newsroom' => [
				'label' => 'Newsroom', 'price_monthly' => 79,
				'rpm' => 600, 'rpd' => 100_000, 'max_rows' => 50_000,
				'schemas' => '*', 'mcp' => false, 'concurrent' => 8,   // API and MCP: Institutional only (owner, 2026-11-30)
				'mcp_groups' => [ 'info', 'key', 'pages' ], 'mcp_daily' => 5_000,
				'charts.create' => true,
			],
			'institutional' => [
				'label' => 'Institutional', 'price_monthly' => 499,
				'rpm' => 3_000, 'rpd' => 1_000_000, 'max_rows' => 250_000,
				'schemas' => '*', 'mcp' => true, 'concurrent' => 32,
				'mcp_groups' => [ 'info', 'key', 'pages', 'data' ], 'mcp_daily' => 100_000,
				'charts.create' => true,
			],
		];
		// Owner rule: Hansard text is free for personal use, always, on every tier. Each tier carries the note so any
		// surface that lists a tier (profile, header, upgrade prompts, Data Store) can show it.
		foreach ( $defaults as &$pt_tier_def ) {
			$pt_tier_def['hansard'] = 'free';
			$pt_tier_def['notes']   = [ self::hansard_note() ];
		}
		unset( $pt_tier_def );
		return apply_filters( 'publictech_tiers', $defaults );
	}

	/** The MCP tool groups a tier may call (see tiers()). */
	public static function mcp_groups( array $quota ): array {
		return array_values( array_map( 'strval', (array) ( $quota['mcp_groups'] ?? [ 'info' ] ) ) );
	}

	/**
	 * Count one MCP call for this account today (UTC) and say whether it is within the tier's mcp_daily.
	 * Returns [allowed, used (this call included when allowed), limit]. A refused call is not counted.
	 */
	public function mcp_use( int $user_id ): array {
		$limit = (int) ( $this->quota( $user_id )['mcp_daily'] ?? 0 );
		$key   = 'pt_mcp_n_' . $user_id . '_' . gmdate( 'Ymd' );
		$used  = (int) get_transient( $key );
		if ( $used >= $limit ) {
			return [ false, $used, $limit ];
		}
		set_transient( $key, $used + 1, DAY_IN_SECONDS + HOUR_IN_SECONDS );
		return [ true, $used + 1, $limit ];
	}

	/** MCP calls this account has made today (UTC), without counting one. */
	public function mcp_used( int $user_id ): int {
		return (int) get_transient( 'pt_mcp_n_' . $user_id . '_' . gmdate( 'Ymd' ) );
	}

	/**
	 * The sentence every tier carries: Hansard and other data whose terms allow non-commercial use only is always free.
	 * Hansard needs no account (hansard.govdata.ca and /hansard/ are never gated).
	 */
	public static function hansard_note(): string {
		return __( 'Hansard, votes, bills and other data whose terms allow non-commercial use only are always free, on every plan, and never behind a paywall. Hansard needs no account.', 'publictech-core' );
	}

	/* ---------- non-commercial sources: the notice on every page that shows them ---------- */

	/**
	 * Publishers whose terms allow non-commercial reproduction only: key => [name as used in a sentence, terms page].
	 * Verified 2026-12-05 (see docs/data-sources.md). OGL, Statistics Canada, OECD and Wikidata data allow commercial
	 * use and are not listed. Add a publisher here, then add its key to NC_PAGES.
	 */
	public const NC_SOURCES = [
		'commons'  => [ 'the House of Commons', 'https://www.ourcommons.ca/en/important-notices' ],
		'parl'     => [ 'LEGISinfo (Parliament of Canada)', 'https://www.parl.ca/ImportantNotices-e.html' ],
		'irb'      => [ 'the Immigration and Refugee Board', 'https://irb-cisr.gc.ca/en/terms-conditions' ],
		'ircc_web' => [ 'IRCC web pages on Canada.ca', 'https://www.canada.ca/en/transparency/terms.html' ],
		'cbsa'     => [ 'the Canada Border Services Agency', 'https://www.cbsa-asfc.gc.ca/help-aide/in-ai-eng.html' ],
	];

	/**
	 * Page => the non-commercial publishers whose data it shows. Page keys come from nc_page_key().
	 *   mp             MP profile: votes, bills, Hansard links, committees, House expense reports
	 *   hansard        /hansard/ search (never gated, no account needed)
	 *   imm_overview   Immigration overview: refugee claims headline (IRB), bill counts
	 *   imm_law        Immigration "Law and Parliament": bills and recorded votes
	 *   imm_refugee    Immigration "Refugee claims": IRB statistics pages
	 *   imm_asylum     Immigration "Asylum seekers": IRCC asylum pages, IRB statistics, CBSA removals
	 *   imm_ee         Immigration "Express Entry": rounds from IRCC's Canada.ca page (no open-data record found)
	 *   country        Country page: Parliament section (bills, votes, Hansard), refugee claims (IRB)
	 *   country_index  /countries/: refugee claims and bill counts by country
	 *   foreign_aid    /foreign-aid/: bills about aid and their recorded votes
	 *   lmia_nc        LMIA pages that list non-compliant employers (IRCC Canada.ca page); the LMIA code selects it
	 */
	public const NC_PAGES = [
		'mp'            => [ 'commons', 'parl' ],
		'hansard'       => [ 'commons' ],
		'imm_overview'  => [ 'irb', 'commons', 'parl' ],
		'imm_law'       => [ 'commons', 'parl' ],
		'imm_refugee'   => [ 'irb' ],
		'imm_asylum'    => [ 'ircc_web', 'irb', 'cbsa' ],
		'imm_ee'        => [ 'ircc_web' ],
		'country'       => [ 'commons', 'parl', 'irb' ],
		'country_index' => [ 'irb', 'parl' ],
		'foreign_aid'   => [ 'commons', 'parl' ],
		'lmia_nc'       => [ 'ircc_web' ],
	];

	/**
	 * Database tables holding data from an NC_SOURCES publisher (grantconts), matched by name. Every table in the
	 * govdata_bills database (LEGISinfo bills, texts and House votes) is non-commercial too: see is_nc_table().
	 * AI search questions that read these never count toward a tier quota (owner, 2026-12-05).
	 *   op_*            openparliament (House of Commons: Hansard, votes, bills, committees, members)
	 *   parl_*          House divisions, LEGISinfo bills, Parlinfo people
	 *   hoc_*           House of Commons Members' Expenditures Reports
	 *   mp_*, mps       House member data and precomputed MP payloads (mp_hansard_report, mp_expenditure_*)
	 *   irb_*           Immigration and Refugee Board statistics pages
	 *   imm_asylum*     IRCC asylum pages, IRB, CBSA removals
	 *   imm_ee_draws    Express Entry rounds (IRCC Canada.ca page)
	 *   imm_bill_tags   immigration bills (LEGISinfo)
	 *   imm_report, cty_report   precomputed page payloads that include the above
	 *   lmia_noncompliant*       employers found non-compliant (IRCC Canada.ca web page)
	 */
	public const NC_TABLE_PATTERN = '/^(op_\w+|parl_\w+|hoc_\w+|mp_\w+|mps|irb_\w+|imm_asylum\w*|imm_ee_draws|imm_bill_tags|imm_report|cty_report|lmia_noncompliant\w*)$/';

	/** Is this table's data from a non-commercial publisher? $db 'bills' = the govdata_bills database. */
	public static function is_nc_table( string $table, string $db = 'grantconts' ): bool {
		return 'bills' === $db || (bool) preg_match( self::NC_TABLE_PATTERN, strtolower( trim( $table, '` ' ) ) );
	}

	/** Pages that never ask for an account (the "you may be asked to sign up" sentence would be wrong there). */
	private const NC_OPEN_PAGES = [ 'hansard' ];

	/** Immigration payload key => NC_PAGES key. */
	private const NC_IMM_KEYS = [
		'overview'       => 'imm_overview',
		'law_parliament' => 'imm_law',
		'refugee_claims' => 'imm_refugee',
		'asylum'         => 'imm_asylum',
		'express_entry'  => 'imm_ee',
	];

	/** NC_PAGES key of the current request, or ''. Filter publictech_nc_page_key to add pages. */
	public static function nc_page_key(): string {
		$key = '';
		if ( class_exists( Hansard::class ) && Hansard::is_hansard() ) {
			$key = 'hansard';
		} elseif ( function_exists( 'is_singular' ) && is_singular( 'member-parliament' ) ) {
			$key = 'mp';
		} elseif ( class_exists( Immigration_Pages::class ) && isset( self::NC_IMM_KEYS[ Immigration_Pages::current_key() ] ) ) {
			$key = self::NC_IMM_KEYS[ Immigration_Pages::current_key() ];
		} elseif ( class_exists( Country_Reports::class ) ) {
			if ( Country_Reports::is_aid() ) {
				$key = 'foreign_aid';
			} elseif ( Country_Reports::is_index() ) {
				$key = 'country_index';
			} elseif ( '' !== Country_Reports::slug() ) {
				$key = 'country';
			}
		}
		$key = (string) apply_filters( 'publictech_nc_page_key', $key );
		return isset( self::NC_PAGES[ $key ] ) ? $key : '';
	}

	/**
	 * The notice for a page: which publishers allow non-commercial use only, and that their data is always free here.
	 * Returns '' for a page with no such data. $page defaults to the current request.
	 */
	public static function nc_notice( ?string $page = null, string $class = '' ): string {
		$page = $page ?? self::nc_page_key();
		$keys = self::NC_PAGES[ $page ] ?? [];
		$links = [];
		$sources = self::NC_SOURCES;      // a variable: NC_PAGES may be filtered or extended before NC_SOURCES is
		foreach ( $keys as $k ) {
			if ( array_key_exists( $k, $sources ) ) {
				[ $name, $url ] = $sources[ $k ];
				$links[] = '<a href="' . esc_url( $url ) . '" rel="noopener" target="_blank">' . esc_html( $name ) . '</a>';
			}
		}
		if ( ! $links ) {
			return '';
		}
		$last = array_pop( $links );
		$list = $links ? implode( ', ', $links ) . ' ' . esc_html__( 'and', 'publictech-core' ) . ' ' . $last : $last;
		$open = in_array( $page, self::NC_OPEN_PAGES, true );
		$text = sprintf(
			/* translators: %s: linked list of publishers */
			$open ? esc_html__( 'Hansard comes from %s, whose terms allow non-commercial use only.', 'publictech-core' )
				: esc_html__( 'Some data on this page comes from %s, whose terms allow non-commercial use only.', 'publictech-core' ),
			$list
		);
		$text .= ' ' . esc_html__( 'It is always free on govdata.ca, on every plan, and never behind a paywall.', 'publictech-core' ) . ' ';
		$text .= $open
			? esc_html__( 'No account is needed.', 'publictech-core' )
			: esc_html__( 'You may be asked to create a free account. That only stops bots and automated scrapers.', 'publictech-core' );
		return '<p class="pt-nc-note' . ( $class ? ' ' . esc_attr( $class ) : '' ) . '" role="note" data-pt-nc="' . esc_attr( $page ) . '">' . $text . '</p>';
	}

	/**
	 * Resolve the current tier slug for a user (or the anonymous viewer).
	 */
	public function user_tier( ?int $user_id ): string {
		if ( ! $user_id ) {
			return 'anonymous';
		}
		$slug = (string) get_user_meta( $user_id, self::META_TIER, true );
		$slug = isset( $this->tiers()[ $slug ] ) ? $slug : 'free';
		if ( 'free' === $slug ) {
			$trial = $this->active_trial( $user_id );
			if ( $trial ) {
				return $trial['tier'];
			}
		}
		return $slug;
	}

	/** The user's running trial as [tier, expires], or null. Expired trials simply stop applying. */
	public function active_trial( int $user_id ): ?array {
		$tier = (string) get_user_meta( $user_id, self::META_TRIAL_TIER, true );
		$exp  = (int) get_user_meta( $user_id, self::META_TRIAL_EXPIRES, true );
		if ( $tier && $exp > time() && isset( $this->tiers()[ $tier ] ) ) {
			return [ 'tier' => $tier, 'expires' => $exp ];
		}
		return null;
	}

	/**
	 * Start a free trial of a paid tier. One trial per account (whichever tier), no payment details.
	 *
	 * @return array|\WP_Error [tier, expires] on success.
	 */
	public function start_trial( int $user_id, string $tier ): array|\WP_Error {
		if ( ! in_array( $tier, self::TRIAL_TIERS, true ) ) {
			return new \WP_Error( 'pt_trial_tier', __( 'That tier has no free trial.', 'publictech-core' ), [ 'status' => 400 ] );
		}
		if ( get_user_meta( $user_id, self::META_TRIAL_USED, true ) ) {
			return new \WP_Error( 'pt_trial_used', __( 'This account has already used its free trial.', 'publictech-core' ), [ 'status' => 409 ] );
		}
		$paid = (string) get_user_meta( $user_id, self::META_TIER, true );
		if ( $paid && 'free' !== $paid && isset( $this->tiers()[ $paid ] ) ) {
			return new \WP_Error( 'pt_trial_paid', __( 'This account already has a paid tier.', 'publictech-core' ), [ 'status' => 409 ] );
		}
		$exp = time() + self::TRIAL_DAYS * DAY_IN_SECONDS;
		update_user_meta( $user_id, self::META_TRIAL_TIER, $tier );
		update_user_meta( $user_id, self::META_TRIAL_EXPIRES, $exp );
		update_user_meta( $user_id, self::META_TRIAL_USED, gmdate( 'c' ) . ' ' . $tier );
		return [ 'tier' => $tier, 'expires' => $exp ];
	}

	public function quota( ?int $user_id ): array {
		return $this->tiers()[ $this->user_tier( $user_id ) ];
	}

	/**
	 * Look up the user owning a given MCP bearer token.
	 *
	 * Performance: tokens are reverse-indexed in their own options row
	 * (pt_tok_<short_hash>) so resolution is an O(1) options-table read
	 * instead of a full-table scan over wp_usermeta.meta_value (unindexed).
	 * The full sha256 is also stored as the value to guard against
	 * collisions on the short hash.
	 */
	public function resolve_token( string $token ): ?int {
		if ( strlen( $token ) < 32 || ! ctype_alnum( str_replace( '_', '', $token ) ) ) {
			return null;
		}
		$full  = hash( 'sha256', $token );
		$short = substr( $full, 0, 16 );
		$row   = get_option( 'pt_tok_' . $short, null );
		if ( ! is_array( $row ) || ! hash_equals( (string) ( $row['hash'] ?? '' ), $full ) ) {
			return null;
		}
		return (int) ( $row['uid'] ?? 0 ) ?: null;
	}

	/**
	 * Store/rotate a token reverse-index entry, removing the prior one if any.
	 */
	public function index_token( int $user_id, string $plain ): void {
		$old = (string) get_user_meta( $user_id, self::META_TOKEN, true );
		if ( $old ) {
			delete_option( 'pt_tok_' . substr( $old, 0, 16 ) );
		}
		$full  = hash( 'sha256', $plain );
		$short = substr( $full, 0, 16 );
		update_user_meta( $user_id, self::META_TOKEN, $full );
		update_option( 'pt_tok_' . $short, [ 'uid' => $user_id, 'hash' => $full ], false );
	}

	public function render_admin_token_box( \WP_User $user ): void {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$tier   = $this->user_tier( $user->ID );
		$tiers  = $this->tiers();
		$has    = (bool) get_user_meta( $user->ID, self::META_TOKEN, true );
		wp_nonce_field( 'pt_token_' . $user->ID, '_pt_token_nonce' );
		?>
		<h2><?php esc_html_e( 'PublicTech Access', 'publictech-core' ); ?></h2>
		<table class="form-table" role="presentation">
			<?php if ( current_user_can( 'edit_users' ) ) : // Only staff set tiers; a member must never upgrade their own account here. ?>
			<tr>
				<th><label for="pt_tier"><?php esc_html_e( 'Tier', 'publictech-core' ); ?></label></th>
				<td>
					<select name="pt_tier" id="pt_tier">
						<?php foreach ( $tiers as $slug => $def ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $tier, $slug ); ?>>
								<?php echo esc_html( $def['label'] . ' — ' . $def['rpm'] . ' rpm / ' . $def['rpd'] . ' rpd' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<?php endif; ?>
			<tr>
				<th><?php esc_html_e( 'MCP Token', 'publictech-core' ); ?></th>
				<td>
					<label><input type="checkbox" name="pt_rotate_token" value="1" /> <?php echo $has ? esc_html__( 'Rotate token', 'publictech-core' ) : esc_html__( 'Generate token', 'publictech-core' ); ?></label>
					<p class="description"><?php esc_html_e( 'The plaintext token will be shown once after save.', 'publictech-core' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	public function maybe_rotate_token( int $user_id ): void {
		// bbPress fires personal_options_update from its front-end profile form, which has no box of ours: skip it
		// instead of failing the nonce check (which would stop the forum profile from saving).
		if ( ! current_user_can( 'edit_user', $user_id ) || empty( $_POST['_pt_token_nonce'] ) ) {
			return;
		}
		check_admin_referer( 'pt_token_' . $user_id, '_pt_token_nonce' );

		if ( isset( $_POST['pt_tier'] ) && current_user_can( 'edit_users' ) ) {
			$tier = sanitize_key( wp_unslash( $_POST['pt_tier'] ) );
			if ( isset( $this->tiers()[ $tier ] ) ) {
				update_user_meta( $user_id, self::META_TIER, $tier );
			}
		}
		if ( ! empty( $_POST['pt_rotate_token'] ) ) {
			$plain = 'pt_' . bin2hex( random_bytes( 24 ) );
			$this->index_token( $user_id, $plain );
			set_transient( 'pt_token_show_' . $user_id, $plain, 120 );
		}
	}
}

add_action( 'admin_notices', static function () {
	$uid   = get_current_user_id();
	$token = $uid ? get_transient( 'pt_token_show_' . $uid ) : false;
	if ( ! $token ) {
		return;
	}
	delete_transient( 'pt_token_show_' . $uid );
	printf(
		'<div class="notice notice-success"><p><strong>%s</strong> <code>%s</code></p></div>',
		esc_html__( 'New MCP token (copy now; will not be shown again):', 'publictech-core' ),
		esc_html( $token )
	);
} );
