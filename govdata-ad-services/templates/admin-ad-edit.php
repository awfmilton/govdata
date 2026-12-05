<?php
/**
 * Ad submission and edit form.
 *
 * @package GovAds
 */

defined( 'ABSPATH' ) || exit;

$uid      = get_current_user_id();
$edit_id  = isset( $_GET['edit'] ) ? (int) $_GET['edit'] : 0; // phpcs:ignore WordPress.Security
$edit_post = ( $edit_id > 0 && GovAds\Access::user_can_manage_ad( $uid, $edit_id ) )
	? get_post( $edit_id )
	: null;

$ad_owner = $edit_post ? (int) $edit_post->post_author : $uid;
$meta     = $edit_post ? get_post_meta( $edit_post->ID ) : [];
$val      = static function ( string $key ) use ( $meta ): string {
	return isset( $meta[ $key ][0] ) ? (string) $meta[ $key ][0] : '';
};

// List only campaigns owned by the ad author (or current user for a new ad).
$owner_campaigns = get_posts(
	[
		'post_type'      => 'govads_campaign',
		'post_status'    => 'publish',
		'author'         => $ad_owner,
		'posts_per_page' => 50,
		'no_found_rows'  => true,
	]
);

$sizes           = array_keys( GovAds\Renderer::SIZES );
$html5_enabled   = GovAds\Policy::html5_enabled();
$current_img_id  = (int) $val( 'govads_ad_image_id' );
$current_img_url = $current_img_id > 0
	? (string) wp_get_attachment_url( $current_img_id )
	: $val( 'govads_ad_image_url' );
$attested_at     = $val( 'govads_ad_attested_at' );
$staff_conf_at   = $val( 'govads_ad_staff_confirmed_at' );
$staff_conf_by   = (int) $val( 'govads_ad_staff_confirmed_by' );
$staff_user      = $staff_conf_by > 0 ? get_user_by( 'id', $staff_conf_by ) : null;
?>
<div class="wrap govads-admin-wrap">
	<h1><?php echo $edit_post ? esc_html__( 'Edit Ad', 'govdata-ad-services' ) : esc_html__( 'Submit New Ad', 'govdata-ad-services' ); ?></h1>

	<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security ?>
		<div class="notice notice-success is-dismissible"><p>
			<?php esc_html_e( 'Ad submitted for review. You will receive an email when it is approved.', 'govdata-ad-services' ); ?>
		</p></div>
	<?php endif; ?>
	<?php
	if ( isset( $_GET['error'] ) ) : // phpcs:ignore WordPress.Security
		$err_code = sanitize_key( (string) $_GET['error'] ); // phpcs:ignore WordPress.Security
		$err_msg  = match ( $err_code ) {
			'html5_disabled'       => __( 'HTML5 ads are disabled right now. Please submit an image ad.', 'govdata-ad-services' ),
			'attestation_required' => __( 'Please confirm that this ad follows the advertising policy and is not a political or issue ad.', 'govdata-ad-services' ),
			'campaign_forbidden'   => __( 'Please choose a campaign owned by the ad author.', 'govdata-ad-services' ),
			'image_invalid'        => __( 'Please enter a valid uploaded ad image attachment ID that belongs to the ad author and matches the selected size.', 'govdata-ad-services' ),
			default                => __( 'Please fill in all required fields.', 'govdata-ad-services' ),
		};
		?>
		<div class="notice notice-error is-dismissible"><p>
			<?php echo esc_html( $err_msg ); ?>
		</p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'govads_ad_save' ); ?>
		<input type="hidden" name="action" value="govads_save_ad">
		<input type="hidden" name="ad_id" value="<?php echo $edit_post ? esc_attr( (string) $edit_post->ID ) : '0'; ?>">

		<table class="form-table">
			<tr>
				<th><label for="ad_title"><?php esc_html_e( 'Ad Name', 'govdata-ad-services' ); ?> *</label></th>
				<td><input type="text" id="ad_title" name="ad_title" class="regular-text"
					value="<?php echo $edit_post ? esc_attr( $edit_post->post_title ) : ''; ?>" required></td>
			</tr>
			<tr>
				<th><label for="ad_type"><?php esc_html_e( 'Ad Type', 'govdata-ad-services' ); ?></label></th>
				<td>
					<select id="ad_type" name="ad_type">
						<option value="image" <?php selected( $val( 'govads_ad_type' ) ?: 'image', 'image' ); ?>><?php esc_html_e( 'Image Banner', 'govdata-ad-services' ); ?></option>
						<?php if ( $html5_enabled ) : ?>
							<option value="html5" <?php selected( $val( 'govads_ad_type' ), 'html5' ); ?>><?php esc_html_e( 'HTML5 / Rich Media', 'govdata-ad-services' ); ?></option>
						<?php endif; ?>
					</select>
					<?php if ( ! $html5_enabled ) : ?>
						<p class="description"><?php esc_html_e( 'HTML5 creatives are disabled right now. Only image banners are accepted.', 'govdata-ad-services' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr id="row_image_id">
				<th><label for="ad_image_id"><?php esc_html_e( 'Image attachment ID', 'govdata-ad-services' ); ?> *</label></th>
				<td>
					<input type="number" id="ad_image_id" name="ad_image_id" class="small-text" min="1"
						value="<?php echo $current_img_id > 0 ? esc_attr( (string) $current_img_id ) : ''; ?>" required>
					<a href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>" target="_blank" rel="noopener" style="margin-left:8px">
						<?php esc_html_e( 'Open Media Library', 'govdata-ad-services' ); ?>
					</a>
					<p class="description"><?php esc_html_e( 'Attachment ID of an ad image uploaded by the advertiser matching the selected IAB size (or 2x retina).', 'govdata-ad-services' ); ?></p>
					<?php if ( '' !== $current_img_url ) : ?>
						<div style="margin-top:8px">
							<img src="<?php echo esc_url( $current_img_url ); ?>" alt="<?php echo esc_attr( $val( 'govads_ad_alt' ) ); ?>"
								style="max-width:480px;height:auto;display:block;border:1px solid #ddd;">
						</div>
					<?php endif; ?>
				</td>
			</tr>
			<tr id="row_alt">
				<th><label for="ad_alt"><?php esc_html_e( 'Alt Text', 'govdata-ad-services' ); ?></label></th>
				<td>
					<input type="text" id="ad_alt" name="ad_alt" class="large-text" maxlength="150"
						value="<?php echo esc_attr( $val( 'govads_ad_alt' ) ); ?>">
					<p class="description"><?php esc_html_e( 'Short description of the image for screen readers (up to 150 characters).', 'govdata-ad-services' ); ?></p>
				</td>
			</tr>
			<?php if ( $html5_enabled ) : ?>
			<tr id="row_html" style="display:none">
				<th><label for="ad_html"><?php esc_html_e( 'HTML Content', 'govdata-ad-services' ); ?></label></th>
				<td><textarea id="ad_html" name="ad_html" rows="6" class="large-text"><?php echo esc_textarea( $val( 'govads_ad_html' ) ); ?></textarea></td>
			</tr>
			<?php endif; ?>
			<tr>
				<th><label for="ad_target_url"><?php esc_html_e( 'Destination URL', 'govdata-ad-services' ); ?> *</label></th>
				<td>
					<input type="url" id="ad_target_url" name="ad_target_url" class="large-text"
						value="<?php echo esc_attr( esc_url( $val( 'govads_ad_target_url' ) ) ); ?>" required>
					<p class="description"><?php esc_html_e( 'Where users land after clicking your ad.', 'govdata-ad-services' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="ad_size"><?php esc_html_e( 'Ad Size (IAB)', 'govdata-ad-services' ); ?></label></th>
				<td>
					<select id="ad_size" name="ad_size">
						<?php foreach ( $sizes as $sz ) : ?>
							<option value="<?php echo esc_attr( $sz ); ?>" <?php selected( $val( 'govads_ad_size' ) ?: '300x250', $sz ); ?>>
								<?php echo esc_html( $sz ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="ad_campaign_id"><?php esc_html_e( 'Campaign', 'govdata-ad-services' ); ?> *</label></th>
				<td>
					<select id="ad_campaign_id" name="ad_campaign_id" required>
						<option value=""><?php esc_html_e( 'Select a campaign', 'govdata-ad-services' ); ?></option>
						<?php foreach ( $owner_campaigns as $c ) : ?>
							<option value="<?php echo esc_attr( (string) $c->ID ); ?>"
								<?php selected( (int) $val( 'govads_ad_campaign_id' ), $c->ID ); ?>>
								<?php echo esc_html( $c->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=govads-campaigns' ) ); ?>" style="margin-left:8px">
						<?php esc_html_e( '+ New Campaign', 'govdata-ad-services' ); ?>
					</a>
				</td>
			</tr>
			<tr>
				<th><label for="ad_start_date"><?php esc_html_e( 'Start Date', 'govdata-ad-services' ); ?></label></th>
				<td><input type="date" id="ad_start_date" name="ad_start_date" value="<?php echo esc_attr( $val( 'govads_ad_start_date' ) ); ?>"></td>
			</tr>
			<tr>
				<th><label for="ad_end_date"><?php esc_html_e( 'End Date', 'govdata-ad-services' ); ?></label></th>
				<td><input type="date" id="ad_end_date" name="ad_end_date" value="<?php echo esc_attr( $val( 'govads_ad_end_date' ) ); ?>"></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Advertising Policy', 'govdata-ad-services' ); ?> *</th>
				<td>
					<label for="ad_attest_policy">
						<input type="checkbox" id="ad_attest_policy" name="ad_attest_policy" value="1" required>
						<?php
						printf(
							/* translators: %s: advertising policy URL */
							wp_kses(
								__( 'This ad follows the <a href="%s" target="_blank" rel="noopener">advertising policy</a>. It is not a political or issue ad.', 'govdata-ad-services' ),
								[
									'a' => [
										'href'   => [],
										'target' => [],
										'rel'    => [],
									],
								]
							),
							esc_url( GovAds\Policy::policy_url() )
						);
						?>
					</label>
					<?php if ( $edit_post ) : ?>
						<p class="description">
							<strong><?php esc_html_e( 'Advertiser confirmation:', 'govdata-ad-services' ); ?></strong>
							<?php echo '' !== $attested_at ? esc_html( $attested_at . ' UTC' ) : esc_html__( 'Not yet confirmed by advertiser.', 'govdata-ad-services' ); ?>
						</p>
						<?php if ( '' !== $staff_conf_at ) : ?>
							<p class="description">
								<strong><?php esc_html_e( 'Staff confirmation:', 'govdata-ad-services' ); ?></strong>
								<?php
								echo esc_html(
									$staff_conf_at . ' UTC' . ( $staff_user ? ' (' . $staff_user->display_name . ')' : '' )
								);
								?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<?php
		if ( $edit_post ) :
			$status = (string) get_post_meta( $edit_post->ID, 'govads_ad_status', true );
			?>
		<p>
			<?php esc_html_e( 'Status:', 'govdata-ad-services' ); ?>
			<span class="govads-status <?php echo esc_attr( $status ); ?>"><?php echo esc_html( $status ); ?></span>
		</p>
		<?php endif; ?>

		<?php submit_button( $edit_post ? __( 'Update Ad', 'govdata-ad-services' ) : __( 'Submit for Review', 'govdata-ad-services' ) ); ?>
	</form>
</div>
<?php if ( $html5_enabled ) : ?>
<script>
(function() {
	var sel = document.getElementById('ad_type');
	var imgRow = document.getElementById('row_image_id');
	var htmlRow = document.getElementById('row_html');
	if (!sel || !imgRow || !htmlRow) { return; }
	function sync() {
		imgRow.style.display = sel.value === 'image' ? '' : 'none';
		htmlRow.style.display = sel.value === 'html5' ? '' : 'none';
	}
	sel.addEventListener('change', sync);
	sync();
})();
</script>
<?php endif; ?>
