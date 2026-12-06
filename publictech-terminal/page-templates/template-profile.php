<?php
/**
 * Template Name: PT — User Profile
 *
 * Authenticated user's account & preferences page (their own settings, saved
 * queries, MCP token visibility). Distinct from the single-mp.php template
 * which shows a Member of Parliament profile.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

if ( ! is_user_logged_in() ) {
	wp_safe_redirect( wp_login_url( get_permalink() ) );
	exit;
}

if ( ! empty( $_POST['_pt_profile_nonce'] ) && check_admin_referer( 'pt_profile_update', '_pt_profile_nonce' ) ) {
	wp_update_user( [
		'ID'           => get_current_user_id(),
		'display_name' => sanitize_text_field( wp_unslash( $_POST['display_name'] ?? '' ) ),
		'user_email'   => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
		'description'  => sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ),
	] );
	wp_safe_redirect( add_query_arg( 'pt_updated', '1', remove_query_arg( 'pt_updated' ) ) );
	exit;
}

// Developer API key. Every signed-in account may make one (owner, 2026-12-06): what it opens depends on the tier
// (Access_Tiers mcp_groups: free = the MCP's pre-computed page tools; Institutional = everything). The person
// accepts the current terms here, on the website; the MCP itself never writes anything about an account.
if ( is_user_logged_in() && ! empty( $_POST['_pt_token_nonce'] ) && check_admin_referer( 'pt_token_rotate', '_pt_token_nonce' ) ) {
	$pt_uid_key = get_current_user_id();
	if ( ! empty( $_POST['pt_accept_terms'] ) ) {
		\PublicTech\Core\Terms::accept( $pt_uid_key, \PublicTech\Core\Terms::VERSION, 'web', true );
	}
	if ( \PublicTech\Core\Terms::has_accepted( $pt_uid_key ) ) {
		$pt_plain = 'pt_' . bin2hex( random_bytes( 24 ) );
		\PublicTech\Core\Access_Tiers::instance()->index_token( $pt_uid_key, $pt_plain );
		set_transient( 'pt_token_show_' . $pt_uid_key, $pt_plain, 120 );
	} else {
		set_transient( 'pt_token_terms_' . $pt_uid_key, 1, 120 );
	}
	wp_safe_redirect( add_query_arg( 'pt_tab', 'security', remove_query_arg( 'pt_tab' ) ) );
	exit;
}

if ( ! empty( $_POST['_pt_token_revoke_nonce'] ) && check_admin_referer( 'pt_token_revoke', '_pt_token_revoke_nonce' ) ) {
	$pt_uid_revoke = get_current_user_id();
	$pt_old_hash   = (string) get_user_meta( $pt_uid_revoke, \PublicTech\Core\Access_Tiers::META_TOKEN, true );
	if ( $pt_old_hash ) {
		delete_option( 'pt_tok_' . substr( $pt_old_hash, 0, 16 ) );
		delete_user_meta( $pt_uid_revoke, \PublicTech\Core\Access_Tiers::META_TOKEN );
	}
	wp_safe_redirect( add_query_arg( 'pt_tab', 'security', remove_query_arg( 'pt_tab' ) ) );
	exit;
}

$pt_user    = wp_get_current_user();
$pt_tiers   = \PublicTech\Core\Access_Tiers::instance();
$pt_tier    = $pt_tiers->user_tier( $pt_user->ID );
$pt_quota   = $pt_tiers->quota( $pt_user->ID );
$pt_saved_raw = get_user_meta( $pt_user->ID, 'pt_saved_queries', true );
$pt_saved     = is_array( $pt_saved_raw ) ? array_filter( $pt_saved_raw, 'is_array' ) : [];
$pt_initial = strtoupper( substr( $pt_user->display_name, 0, 2 ) );

get_header(); ?>

<main id="pt-main" tabindex="-1">
	<section class="view active" data-pt-view="user">
		<div class="user-grid">
			<aside style="display:flex;flex-direction:column;gap:14px">
				<div class="user-hero corner">
					<div class="av"><?php echo esc_html( $pt_initial ); ?></div>
					<h2 class="uname"><?php echo esc_html( $pt_user->display_name ); ?></h2>
					<div class="handle">@<?php echo esc_html( $pt_user->user_login ); ?></div>
					<div class="role"><?php echo esc_html( $pt_user->user_email ); ?></div>
					<div class="badges">
						<span class="badge"><?php echo esc_html( ucfirst( $pt_tier ) ); ?></span>
						<?php if ( in_array( 'administrator', (array) $pt_user->roles, true ) ) : ?>
							<span class="badge gold">★ Admin</span>
						<?php endif; ?>
					</div>
				</div>

				<div class="panel">
					<div class="hd"><h3>◇ <?php esc_html_e( 'Quota', 'publictech-terminal' ); ?></h3><span class="meta">TIER</span></div>
					<div class="kvs">
						<div class="kv"><span class="k"><?php esc_html_e( 'Requests / min', 'publictech-terminal' ); ?></span><span class="v"><?php echo esc_html( number_format_i18n( (int) $pt_quota['rpm'] ) ); ?></span></div>
						<div class="kv"><span class="k"><?php esc_html_e( 'Requests / day', 'publictech-terminal' ); ?></span><span class="v"><?php echo esc_html( number_format_i18n( (int) $pt_quota['rpd'] ) ); ?></span></div>
						<div class="kv"><span class="k"><?php esc_html_e( 'Max rows / call', 'publictech-terminal' ); ?></span><span class="v"><?php echo esc_html( number_format_i18n( (int) $pt_quota['max_rows'] ) ); ?></span></div>
						<div class="kv"><span class="k"><?php esc_html_e( 'API & MCP', 'publictech-terminal' ); ?></span><span class="v" style="color:var(--pos)"><?php echo $pt_quota['mcp'] ? esc_html__( 'all tools', 'publictech-terminal' ) : esc_html__( 'MCP page tools', 'publictech-terminal' ); ?></span></div>
						<div class="kv"><span class="k"><?php esc_html_e( 'Hansard text', 'publictech-terminal' ); ?></span><span class="v" style="color:var(--pos)"><a href="<?php echo esc_url( home_url( '/hansard/' ) ); ?>" style="color:inherit"><?php esc_html_e( 'always free', 'publictech-terminal' ); ?></a></span></div>
					</div>
					<p class="dim" style="font-size:11px;margin:8px 0 0"><?php echo esc_html( \PublicTech\Core\Access_Tiers::hansard_note() ); ?></p>
				</div>
			</aside>

			<div>
				<div class="settings-tabs" data-pt-tabs="profile">
					<button class="on" data-pt-tab="profile">◇ <?php esc_html_e( 'Profile',       'publictech-terminal' ); ?></button>
					<button data-pt-tab="prefs">◇ <?php esc_html_e( 'Preferences',  'publictech-terminal' ); ?></button>
					<button data-pt-tab="saved">◇ <?php esc_html_e( 'Saved Queries','publictech-terminal' ); ?></button>
					<button data-pt-tab="security">◇ <?php esc_html_e( 'Security',    'publictech-terminal' ); ?></button>
				</div>

				<form method="post" class="panel corner" data-pt-view="profile">
					<?php wp_nonce_field( 'pt_profile_update', '_pt_profile_nonce' ); ?>
					<div class="hd"><h3>◇ <?php esc_html_e( 'Profile Information', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'EDITABLE', 'publictech-terminal' ); ?></span></div>
					<div>
						<div class="setting-row">
							<div><div class="label"><?php esc_html_e( 'Display name', 'publictech-terminal' ); ?></div><div class="desc"><?php esc_html_e( 'Shown on forum posts and audit-flag attributions.', 'publictech-terminal' ); ?></div></div>
							<input type="text" name="display_name" value="<?php echo esc_attr( $pt_user->display_name ); ?>" />
						</div>
						<div class="setting-row">
							<div><div class="label"><?php esc_html_e( 'Contact email', 'publictech-terminal' ); ?></div><div class="desc"><?php esc_html_e( 'Digest summaries and flag-response notifications.', 'publictech-terminal' ); ?></div></div>
							<input type="email" name="email" value="<?php echo esc_attr( $pt_user->user_email ); ?>" />
						</div>
						<div class="setting-row">
							<div><div class="label"><?php esc_html_e( 'Bio', 'publictech-terminal' ); ?></div><div class="desc"><?php esc_html_e( 'Displayed beneath your name on profile and contributions.', 'publictech-terminal' ); ?></div></div>
							<input type="text" name="description" value="<?php echo esc_attr( get_user_meta( $pt_user->ID, 'description', true ) ); ?>" />
						</div>
					</div>
				</form>

				<div class="panel corner" data-pt-view="prefs" style="display:none">
					<div class="hd"><h3>◇ <?php esc_html_e( 'Workspace Preferences', 'publictech-terminal' ); ?></h3><span class="meta">LIVE</span></div>
					<div>
						<div class="setting-row">
							<div><div class="label"><?php esc_html_e( 'Default theme', 'publictech-terminal' ); ?></div><div class="desc"><?php esc_html_e( 'Override the auto-detected system theme.', 'publictech-terminal' ); ?></div></div>
							<select id="pref-theme">
								<option value="dark">Dark (terminal)</option>
								<option value="light">Light (paper)</option>
								<option value="system">Match system</option>
							</select>
						</div>
						<div class="setting-row">
							<div><div class="label"><?php esc_html_e( 'Open chart customizer', 'publictech-terminal' ); ?></div><div class="desc"><?php esc_html_e( 'Recolour every chart you render. Stored against your account.', 'publictech-terminal' ); ?></div></div>
							<button type="button" class="cta" id="pref-open-cust">◈ <?php esc_html_e( 'Open', 'publictech-terminal' ); ?></button>
						</div>
					</div>
				</div>

				<div class="panel corner" data-pt-view="saved" style="display:none">
					<div class="hd"><h3>◇ <?php esc_html_e( 'Saved Queries', 'publictech-terminal' ); ?></h3><span class="meta"><?php echo esc_html( number_format_i18n( count( $pt_saved ) ) ); ?></span></div>
					<div>
						<?php if ( $pt_saved ) : foreach ( $pt_saved as $sq ) : ?>
							<div class="saved-q">
								<div><div class="q"><?php echo esc_html( $sq['title'] ?? '' ); ?></div><div class="schema">// <?php echo esc_html( $sq['schema'] ?? '' ); ?></div></div>
								<div class="date"><?php echo esc_html( $sq['date'] ?? '' ); ?></div>
								<div class="runs"><b><?php echo esc_html( (int) ( $sq['runs'] ?? 0 ) ); ?></b>runs</div>
							</div>
						<?php endforeach; else : ?>
							<div class="setting-row"><div><div class="desc"><?php esc_html_e( 'No saved queries yet. Star a query in the AI Console to save it here.', 'publictech-terminal' ); ?></div></div></div>
						<?php endif; ?>
					</div>
				</div>

				<div class="panel corner" data-pt-view="security" style="display:none">
					<div class="hd"><h3>◇ <?php esc_html_e( 'Developer Settings', 'publictech-terminal' ); ?></h3><span class="meta">API · MCP</span></div>

					<?php
					$pt_has_token = (bool) get_user_meta( $pt_user->ID, \PublicTech\Core\Access_Tiers::META_TOKEN, true );
					$pt_freshly_minted = get_transient( 'pt_token_show_' . $pt_user->ID );
					if ( $pt_freshly_minted ) {
						delete_transient( 'pt_token_show_' . $pt_user->ID );
					}
					?>

					<?php if ( $pt_freshly_minted ) : ?>
						<div class="setting-row" style="background:rgba(0,160,210,0.08);border-left:3px solid var(--accent)">
							<div>
								<div class="label"><?php esc_html_e( 'New API key — copy now', 'publictech-terminal' ); ?></div>
								<div class="desc"><?php esc_html_e( 'This is the only time you will see this key. Store it somewhere safe; we only keep a hash on our side.', 'publictech-terminal' ); ?></div>
							</div>
							<code style="font-family:JetBrains Mono,monospace;font-size:11px;color:var(--accent);word-break:break-all;display:block;padding:8px;background:var(--bg-0);border-radius:3px"><?php echo esc_html( $pt_freshly_minted ); ?></code>
						</div>
					<?php endif; ?>

					<?php
					$pt_terms_ok   = \PublicTech\Core\Terms::has_accepted( $pt_user->ID );
					$pt_terms_miss = get_transient( 'pt_token_terms_' . $pt_user->ID );
					if ( $pt_terms_miss ) {
						delete_transient( 'pt_token_terms_' . $pt_user->ID );
					}
					?>
					<?php /* Every signed-in account may make a key; the tier decides what it opens. */ ?>
						<div class="setting-row pt-key-scope">
							<div class="desc" style="line-height:1.6">
								<?php
								$pt_groups = \PublicTech\Core\Access_Tiers::mcp_groups( $pt_quota );
								$pt_n      = static fn( $v ) => number_format_i18n( (int) $v );
								esc_html_e( 'Your API key opens the MCP’s documentation and policy tools and its pre-computed page tools: the data behind the Immigration, country, foreign aid, LMIA and MP pages, and public charts, read-only.', 'publictech-terminal' );
								echo ' ';
								/* translators: %s: calls a day */
								printf( esc_html__( 'MCP calls a day on your plan: %s.', 'publictech-terminal' ), esc_html( $pt_n( $pt_quota['mcp_daily'] ?? 0 ) ) );
								echo ' ';
								if ( in_array( 'data', $pt_groups, true ) && null !== ( $pt_quota['mcp_data_monthly'] ?? null ) ) {
									/* translators: %s: calls a month */
									printf( esc_html__( 'Live data tools (search and stream, within your rows per query): %s calls a month, counted apart from the daily limit.', 'publictech-terminal' ), esc_html( $pt_n( $pt_quota['mcp_data_monthly'] ) ) );
								} elseif ( in_array( 'data', $pt_groups, true ) ) {
									/* translators: %s: calls a month */
									printf( esc_html__( 'Every MCP tool and the data API by key, up to %s calls a month in total.', 'publictech-terminal' ), esc_html( $pt_n( $pt_quota['mcp_monthly'] ?? 0 ) ) );
								} else {
									esc_html_e( 'Live data tools come with the Analyst, Newsroom and Institutional plans.', 'publictech-terminal' );
								}
								echo ' ';
								/* translators: %s: email address */
								printf( esc_html__( 'Need more? Ask about a quoted Enterprise plan: %s.', 'publictech-terminal' ), esc_html( \PublicTech\Core\Access_Tiers::ENTERPRISE_CONTACT ) );
								echo ' ';
								esc_html_e( 'The MCP is read-only: it never changes anything about your account.', 'publictech-terminal' );
								?>
								<a href="<?php echo esc_url( home_url( '/docs/api-and-mcp/' ) ); ?>"><?php esc_html_e( 'API and MCP guide →', 'publictech-terminal' ); ?></a>
							</div>
						</div>
						<form method="post" class="setting-row">
							<?php wp_nonce_field( 'pt_token_rotate', '_pt_token_nonce' ); ?>
							<div>
								<div class="label"><?php echo $pt_has_token ? esc_html__( 'Rotate API key', 'publictech-terminal' ) : esc_html__( 'Generate API key', 'publictech-terminal' ); ?></div>
								<div class="desc"><?php esc_html_e( 'Used as a Bearer token for the MCP server (/wp-json/publictech-mcp/v1/rpc) and, on tiers with data API access, for /publictech/v1/*. Tier rate limits, daily MCP limits and read-only enforcement apply to every call.', 'publictech-terminal' ); ?></div>
								<?php if ( ! $pt_terms_ok ) : ?>
									<label class="desc" style="display:block;margin-top:6px"><input type="checkbox" name="pt_accept_terms" value="1" required>
										<?php printf(
											/* translators: 1: terms link, 2: version */
											esc_html__( 'I have read and accept the %1$s (version %2$s).', 'publictech-terminal' ),
											'<a href="' . esc_url( home_url( '/docs/terms-of-use/' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'terms of use', 'publictech-terminal' ) . '</a>',
											esc_html( \PublicTech\Core\Terms::VERSION )
										); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?></label>
								<?php endif; ?>
								<?php if ( $pt_terms_miss ) : ?>
									<div class="desc" style="color:var(--warn)"><?php esc_html_e( 'Accept the terms to create a key.', 'publictech-terminal' ); ?></div>
								<?php endif; ?>
							</div>
							<button type="submit" class="cta"><?php echo $pt_has_token ? '↻ ' . esc_html__( 'Rotate', 'publictech-terminal' ) : '＋ ' . esc_html__( 'Generate', 'publictech-terminal' ); ?></button>
						</form>

						<?php if ( $pt_has_token ) : ?>
							<form method="post" class="setting-row">
								<?php wp_nonce_field( 'pt_token_revoke', '_pt_token_revoke_nonce' ); ?>
								<div>
									<div class="label"><?php esc_html_e( 'Revoke API key', 'publictech-terminal' ); ?></div>
									<div class="desc"><?php esc_html_e( 'Immediately invalidate the active key. External clients using it will see 401 on next call.', 'publictech-terminal' ); ?></div>
								</div>
								<button type="submit" class="cta ghost" style="color:var(--neg);border-color:var(--neg)">⊗ <?php esc_html_e( 'Revoke', 'publictech-terminal' ); ?></button>
							</form>
						<?php endif; ?>

						<div class="setting-row">
							<div>
								<div class="label"><?php esc_html_e( 'MCP endpoint', 'publictech-terminal' ); ?></div>
								<div class="desc"><?php esc_html_e( 'Point your MCP-compatible client at this URL. Pass your API key as an Authorization: Bearer header.', 'publictech-terminal' ); ?></div>
							</div>
							<code style="font-family:JetBrains Mono,monospace;font-size:11px;color:var(--ink-0)"><?php echo esc_html( esc_url_raw( rest_url( 'publictech-mcp/v1/rpc' ) ) ); ?></code>
						</div>
				</div>
			</div>
		</div>
	</section>
</main>

<?php get_footer();
