<?php
/**
 * Partner sites and API key management (admin only).
 *
 * @package GovAds
 */

defined( 'ABSPATH' ) || exit;

if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ), '', [ 'response' => 403 ] );
}

$auth      = GovAds\Auth::instance();
$flash_key = 'govads_partner_new_key_' . get_current_user_id();
$new_key   = get_transient( $flash_key );
if ( false !== $new_key ) {
	delete_transient( $flash_key );
}

$partners = $auth->partners();
$now      = time();
?>
<div class="wrap govads-admin-wrap">
	<h1><?php esc_html_e( 'Partner sites', 'govdata-ad-services' ); ?></h1>
	<p class="description">
		<?php esc_html_e( 'Add each partner site that will display ads from this network. Each site installs the govdata-ads-client plugin and enters its key in Settings, GovData Ads Client.', 'govdata-ad-services' ); ?>
	</p>

	<?php if ( isset( $_GET['revoked'] ) ) : // phpcs:ignore WordPress.Security ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Partner key revoked immediately.', 'govdata-ad-services' ); ?></p></div>
	<?php endif; ?>

	<?php
	if ( isset( $_GET['error'] ) ) : // phpcs:ignore WordPress.Security
		$err_code = sanitize_key( (string) $_GET['error'] ); // phpcs:ignore WordPress.Security
		$err_msg  = match ( $err_code ) {
			'missing_label'   => __( 'Please enter a partner label.', 'govdata-ad-services' ),
			'invalid_partner' => __( 'That partner site could not be updated.', 'govdata-ad-services' ),
			default           => __( 'The request could not be completed.', 'govdata-ad-services' ),
		};
		?>
		<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $err_msg ); ?></p></div>
	<?php endif; ?>

	<?php if ( is_array( $new_key ) && ! empty( $new_key['raw'] ) ) : ?>
	<div class="govads-key-notice">
		<p style="margin:0 0 8px">
			<strong><?php esc_html_e( 'Copy this key now. It will not be shown again.', 'govdata-ad-services' ); ?></strong>
			<?php if ( 'rotated' === ( $new_key['action'] ?? '' ) ) : ?>
				<?php esc_html_e( 'The old key keeps working for 24 hours.', 'govdata-ad-services' ); ?>
			<?php endif; ?>
		</p>
		<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
			<input type="text" id="govads-new-key" class="regular-text code" style="min-width:440px"
				value="<?php echo esc_attr( (string) $new_key['raw'] ); ?>" readonly onclick="this.select()">
			<button type="button" class="button button-secondary" id="govads-copy-key">
				<?php esc_html_e( 'Copy', 'govdata-ad-services' ); ?>
			</button>
			<span id="govads-copy-status" aria-live="polite" style="font-size:12px;color:#1a7e31"></span>
		</div>
	</div>
	<script>
	(function () {
		var btn = document.getElementById('govads-copy-key');
		var input = document.getElementById('govads-new-key');
		var status = document.getElementById('govads-copy-status');
		if (!btn || !input) { return; }
		btn.addEventListener('click', function () {
			var text = input.value;
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(function () {
					if (status) { status.textContent = '<?php echo esc_js( __( 'Copied.', 'govdata-ad-services' ) ); ?>'; }
				});
			} else {
				input.focus();
				input.select();
				document.execCommand('copy');
				if (status) { status.textContent = '<?php echo esc_js( __( 'Copied.', 'govdata-ad-services' ) ); ?>'; }
			}
		});
	})();
	</script>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Add Partner Site', 'govdata-ad-services' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'govads_partner_create' ); ?>
		<input type="hidden" name="action" value="govads_partner_create">
		<table class="form-table">
			<tr>
				<th><label for="partner_label"><?php esc_html_e( 'Label', 'govdata-ad-services' ); ?> *</label></th>
				<td>
					<input type="text" id="partner_label" name="partner_label" class="regular-text"
						placeholder="<?php esc_attr_e( 'e.g. Example Civic News', 'govdata-ad-services' ); ?>" required>
				</td>
			</tr>
			<tr>
				<th><label for="partner_site_url"><?php esc_html_e( 'Site URL', 'govdata-ad-services' ); ?></label></th>
				<td>
					<input type="url" id="partner_site_url" name="partner_site_url" class="regular-text"
						placeholder="https://partner-site.ca">
					<p class="description"><?php esc_html_e( 'The host from this URL is added to the allowed hostnames automatically.', 'govdata-ad-services' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="partner_hosts"><?php esc_html_e( 'Allowed hostnames', 'govdata-ad-services' ); ?></label></th>
				<td>
					<textarea id="partner_hosts" name="partner_hosts" rows="4" class="regular-text code"
						placeholder="partner-site.ca&#10;staging.partner-site.ca"></textarea>
					<p class="description"><?php esc_html_e( 'One hostname per line. Exact match (with automatic www. support). Wildcards are not allowed.', 'govdata-ad-services' ); ?></p>
				</td>
			</tr>
		</table>
		<?php submit_button( __( 'Add Partner', 'govdata-ad-services' ) ); ?>
	</form>

	<hr>
	<h2><?php esc_html_e( 'Registered Partners', 'govdata-ad-services' ); ?></h2>

	<?php if ( empty( $partners ) ) : ?>
		<p><?php esc_html_e( 'No partner sites added yet.', 'govdata-ad-services' ); ?></p>
	<?php else : ?>
	<table class="widefat striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Label', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Partner ID', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Allowed Hosts', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Status', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Created', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Last Used', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Rotated', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'govdata-ad-services' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $partners as $pid => $p ) :
				$pid_str      = (string) ( $p['pid'] ?? $pid );
				$active       = ! empty( $p['active'] );
				$hosts        = is_array( $p['hosts'] ?? null ) ? $p['hosts'] : [];
				$last_used_ts = (int) ( $p['last_used'] ?? 0 );
				$last_used    = $last_used_ts > 0
					? gmdate( 'Y-m-d H:i', $last_used_ts ) . ' UTC'
					: __( 'Never', 'govdata-ad-services' );
				$rotated_at   = (string) ( $p['rotated_at'] ?? '' );
				$prev_expires = (int) ( $p['prev_expires'] ?? 0 );
				?>
			<tr>
				<td>
					<strong><?php echo esc_html( (string) ( $p['label'] ?? '' ) ); ?></strong>
					<?php if ( ! empty( $p['site_url'] ) ) : ?>
						<br><a href="<?php echo esc_url( (string) $p['site_url'] ); ?>" target="_blank" rel="noopener noreferrer">
							<?php echo esc_html( (string) $p['site_url'] ); ?>
						</a>
					<?php endif; ?>
				</td>
				<td><code>p_<?php echo esc_html( $pid_str ); ?></code></td>
				<td><?php echo ! empty( $hosts ) ? esc_html( implode( ', ', $hosts ) ) : esc_html__( 'None', 'govdata-ad-services' ); ?></td>
				<td>
					<?php if ( $active ) : ?>
						<span class="govads-status approved"><?php esc_html_e( 'Active', 'govdata-ad-services' ); ?></span>
					<?php else : ?>
						<span class="govads-status rejected"><?php esc_html_e( 'Revoked', 'govdata-ad-services' ); ?></span>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( (string) ( $p['created'] ?? '' ) ); ?></td>
				<td><?php echo esc_html( $last_used ); ?></td>
				<td>
					<?php
					if ( '' !== $rotated_at ) {
						echo esc_html( $rotated_at );
						if ( $active && $prev_expires > $now ) {
							echo '<br><small class="description">' . esc_html__( 'Old key active for grace period', 'govdata-ad-services' ) . '</small>';
						}
					} else {
						esc_html_e( 'Never', 'govdata-ad-services' );
					}
					?>
				</td>
				<td>
					<?php if ( $active ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 4px 4px 0"
							onsubmit="return confirm('<?php echo esc_js( __( 'Rotate this key? The old key will keep working for 24 hours.', 'govdata-ad-services' ) ); ?>')">
							<?php wp_nonce_field( 'govads_partner_rotate_' . $pid_str ); ?>
							<input type="hidden" name="action" value="govads_partner_rotate">
							<input type="hidden" name="partner_pid" value="<?php echo esc_attr( $pid_str ); ?>">
							<button type="submit" class="button button-small"><?php esc_html_e( 'Rotate', 'govdata-ad-services' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 0 4px 0"
							onsubmit="return confirm('<?php echo esc_js( __( 'Revoke this partner key immediately? Ads on that site will stop serving.', 'govdata-ad-services' ) ); ?>')">
							<?php wp_nonce_field( 'govads_partner_revoke_' . $pid_str ); ?>
							<input type="hidden" name="action" value="govads_partner_revoke">
							<input type="hidden" name="partner_pid" value="<?php echo esc_attr( $pid_str ); ?>">
							<button type="submit" class="button button-small"><?php esc_html_e( 'Revoke', 'govdata-ad-services' ); ?></button>
						</form>
					<?php else : ?>
						<span class="description"><?php echo esc_html( (string) ( $p['revoked_at'] ?? '' ) ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>

	<hr>
	<h2><?php esc_html_e( 'Zone Slugs for Partner Configuration', 'govdata-ad-services' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Share these active zone slugs with partner site operators for the [govdata_ad zone="..."] shortcode.', 'govdata-ad-services' ); ?></p>
	<?php
	$zones = get_posts(
		[
			'post_type'      => 'govads_zone',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'no_found_rows'  => true,
		]
	);
	$active_zones = [];
	foreach ( $zones as $z ) {
		$slug = (string) get_post_meta( $z->ID, 'govads_zone_slug', true );
		if ( '' !== $slug && ! GovAds\Policy::is_nc_zone( $slug ) ) {
			$active_zones[] = [
				'title' => $z->post_title,
				'slug'  => $slug,
				'sizes' => GovAds\Policy::normalize_sizes( get_post_meta( $z->ID, 'govads_zone_sizes', true ) ),
			];
		}
	}
	if ( ! empty( $active_zones ) ) :
		?>
	<table class="widefat striped" style="max-width:600px">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Zone', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Slug', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Sizes', 'govdata-ad-services' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $active_zones as $z ) : ?>
			<tr>
				<td><?php echo esc_html( $z['title'] ); ?></td>
				<td><code><?php echo esc_html( $z['slug'] ); ?></code></td>
				<td><?php echo esc_html( implode( ', ', $z['sizes'] ) ); ?></td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php else : ?>
	<p><?php esc_html_e( 'No active zones created yet.', 'govdata-ad-services' ); ?></p>
	<?php endif; ?>
</div>
