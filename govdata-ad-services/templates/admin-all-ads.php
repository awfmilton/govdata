<?php
/**
 * Admin-only: ad moderation queue.
 *
 * Shows full creative details, policy attestation, and political term flags
 * before a moderator approves or rejects an ad via POST forms.
 *
 * @package GovAds
 */

defined( 'ABSPATH' ) || exit;

if ( ! current_user_can( 'edit_others_posts' ) ) {
	wp_die( esc_html__( 'Not allowed.', 'govdata-ad-services' ) );
}

$all_ads = get_posts(
	[
		'post_type'      => 'govads_ad',
		'post_status'    => 'any',
		'posts_per_page' => 100,
		'no_found_rows'  => true,
		'orderby'        => 'date',
		'order'          => 'DESC',
	]
);
?>
<div class="wrap govads-admin-wrap">
	<h1><?php esc_html_e( 'All Ads', 'govdata-ad-services' ); ?></h1>

	<?php if ( isset( $_GET['done'] ) ) : // phpcs:ignore WordPress.Security ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Action completed.', 'govdata-ad-services' ); ?></p></div>
	<?php endif; ?>
	<?php
	if ( isset( $_GET['blocked'] ) ) : // phpcs:ignore WordPress.Security
		$blocked_code = sanitize_key( (string) $_GET['blocked'] ); // phpcs:ignore WordPress.Security
		$blocked_msg  = match ( $blocked_code ) {
			'html5_disabled'  => __( 'Approval blocked: HTML5 ads cannot be approved while HTML5 creatives are disabled.', 'govdata-ad-services' ),
			'no_campaign'     => __( 'Approval blocked: this ad is not attached to a campaign owned by the advertiser.', 'govdata-ad-services' ),
			'no_image'        => __( 'Approval blocked: this image ad does not have a valid uploaded image on this site.', 'govdata-ad-services' ),
			'not_attested'    => __( 'Approval blocked: the advertiser has not confirmed that this ad follows the advertising policy.', 'govdata-ad-services' ),
			'ad_limit'        => __( 'Approval blocked: this campaign has reached its active ad limit. Pause an active ad first.', 'govdata-ad-services' ),
			'flagged'         => __( 'Approval blocked: this ad matched political or issue terms and requires override confirmation.', 'govdata-ad-services' ),
			'reason_required' => __( 'Please enter a reason before rejecting an ad.', 'govdata-ad-services' ),
			'not_found'       => __( 'That ad could not be found.', 'govdata-ad-services' ),
			default           => __( 'Approval blocked by advertising policy.', 'govdata-ad-services' ),
		};
		?>
		<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $blocked_msg ); ?></p></div>
	<?php endif; ?>

	<?php if ( empty( $all_ads ) ) : ?>
		<p><?php esc_html_e( 'No ads submitted yet.', 'govdata-ad-services' ); ?></p>
	<?php else : ?>
	<table class="widefat striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Ad and Creative', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Advertiser', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Policy Check', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Status', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Submitted', 'govdata-ad-services' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'govdata-ad-services' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $all_ads as $ad ) :
				$status        = (string) get_post_meta( $ad->ID, 'govads_ad_status', true );
				$type          = (string) ( get_post_meta( $ad->ID, 'govads_ad_type', true ) ?: 'image' );
				$image_id      = (int) get_post_meta( $ad->ID, 'govads_ad_image_id', true );
				$img           = $image_id > 0
					? (string) wp_get_attachment_url( $image_id )
					: (string) get_post_meta( $ad->ID, 'govads_ad_image_url', true );
				$alt           = (string) get_post_meta( $ad->ID, 'govads_ad_alt', true );
				$html          = (string) get_post_meta( $ad->ID, 'govads_ad_html', true );
				$target        = (string) get_post_meta( $ad->ID, 'govads_ad_target_url', true );
				$size          = (string) ( get_post_meta( $ad->ID, 'govads_ad_size', true ) ?: '300x250' );
				$dims          = GovAds\Renderer::SIZES[ $size ] ?? [ 300, 250 ];
				$attested_at   = (string) get_post_meta( $ad->ID, 'govads_ad_attested_at', true );
				$staff_conf_at = (string) get_post_meta( $ad->ID, 'govads_ad_staff_confirmed_at', true );
				$reject_reason = (string) get_post_meta( $ad->ID, 'govads_ad_reject_reason', true );
				$flags         = GovAds\Policy::ad_political_flags( $ad->ID );
				$block         = GovAds\Policy::approval_block( $ad->ID, false );
				$author        = get_user_by( 'id', (int) $ad->post_author );
				?>
			<tr>
				<td>
					<strong><?php echo esc_html( $ad->post_title ); ?></strong>
					(<?php echo esc_html( $type ); ?>, <?php echo esc_html( $size ); ?>)
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=govads-submit&edit=' . $ad->ID ) ); ?>" style="margin-left:6px">
						<?php esc_html_e( 'Edit', 'govdata-ad-services' ); ?>
					</a>

					<?php if ( 'html5' === $type ) : ?>
						<p style="margin:6px 0 2px"><strong><?php esc_html_e( 'HTML5 source (not rendered):', 'govdata-ad-services' ); ?></strong></p>
						<pre style="max-width:480px;max-height:180px;overflow:auto;white-space:pre-wrap;background:#f6f7f7;padding:8px;border:1px solid #ddd;margin:0 0 6px"><code><?php echo esc_html( $html ); ?></code></pre>
					<?php elseif ( $img ) : ?>
						<div style="margin:8px 0">
							<img src="<?php echo esc_url( $img ); ?>"
								width="<?php echo esc_attr( (string) $dims[0] ); ?>"
								height="<?php echo esc_attr( (string) $dims[1] ); ?>"
								style="max-width:100%;height:auto;display:block;border:1px solid #ddd;"
								alt="<?php echo esc_attr( $alt ); ?>">
						</div>
					<?php endif; ?>

					<p style="margin:4px 0;font-size:12px;word-break:break-all">
						<strong><?php esc_html_e( 'Alt text:', 'govdata-ad-services' ); ?></strong>
						<?php echo '' !== $alt ? esc_html( $alt ) : esc_html__( 'None', 'govdata-ad-services' ); ?>
					</p>
					<?php if ( $image_id > 0 ) : ?>
					<p style="margin:4px 0;font-size:12px">
						<strong><?php esc_html_e( 'Attachment ID:', 'govdata-ad-services' ); ?></strong>
						<?php echo esc_html( (string) $image_id ); ?>
					</p>
					<?php endif; ?>
					<?php if ( $img ) : ?>
					<p style="margin:4px 0;font-size:12px;word-break:break-all">
						<strong><?php esc_html_e( 'Image URL:', 'govdata-ad-services' ); ?></strong>
						<?php echo esc_html( $img ); ?>
					</p>
					<?php endif; ?>
					<?php if ( $target ) : ?>
					<p style="margin:4px 0;font-size:12px;word-break:break-all">
						<strong><?php esc_html_e( 'Destination URL:', 'govdata-ad-services' ); ?></strong>
						<a href="<?php echo esc_url( $target ); ?>" target="_blank" rel="noopener noreferrer nofollow"><?php echo esc_html( $target ); ?></a>
					</p>
					<?php endif; ?>
				</td>
				<td><?php echo $author ? esc_html( $author->display_name ) : esc_html__( 'Unknown', 'govdata-ad-services' ); ?></td>
				<td>
					<?php if ( '' !== $attested_at ) : ?>
						<p style="margin:0 0 6px;color:#1a7e31">
							<?php
							/* translators: %s: confirmation date and time in UTC */
							echo esc_html( sprintf( __( 'Policy confirmed by advertiser on %s', 'govdata-ad-services' ), $attested_at ) );
							?>
						</p>
					<?php else : ?>
						<p style="margin:0 0 6px;color:#b22222"><strong><?php esc_html_e( 'Not confirmed by advertiser', 'govdata-ad-services' ); ?></strong></p>
					<?php endif; ?>

					<?php if ( '' !== $staff_conf_at ) : ?>
						<p style="margin:0 0 6px;color:#555;font-size:12px">
							<?php
							/* translators: %s: confirmation date and time in UTC */
							echo esc_html( sprintf( __( 'Staff confirmation recorded on %s', 'govdata-ad-services' ), $staff_conf_at ) );
							?>
						</p>
					<?php endif; ?>

					<?php if ( ! empty( $flags ) ) : ?>
						<div style="background:#fff8e5;border-left:3px solid #dba617;padding:6px 8px;font-size:12px">
							<strong><?php esc_html_e( 'Matched political or issue terms:', 'govdata-ad-services' ); ?></strong>
							<ul style="margin:4px 0 0 16px;list-style:disc">
								<?php foreach ( $flags as $flag ) : ?>
									<li><?php echo esc_html( $flag ); ?></li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
				</td>
				<td>
					<span class="govads-status <?php echo esc_attr( $status ); ?>"><?php echo esc_html( $status ); ?></span>
					<?php if ( 'rejected' === $status && '' !== $reject_reason ) : ?>
						<p style="margin:6px 0 0;font-size:12px;color:#b22222"><?php echo esc_html( $reject_reason ); ?></p>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( get_the_date( 'Y-m-d', $ad ) ); ?></td>
				<td>
					<?php if ( 'approved' !== $status ) : ?>
						<?php if ( '' !== $block['code'] && 'flagged' !== $block['code'] ) : ?>
							<p style="margin:0 0 8px;color:#b22222;font-size:12px"><?php echo esc_html( $block['message'] ); ?></p>
						<?php else : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:8px">
								<?php wp_nonce_field( 'govads_moderate_' . $ad->ID ); ?>
								<input type="hidden" name="action" value="govads_moderate">
								<input type="hidden" name="ad_id" value="<?php echo esc_attr( (string) $ad->ID ); ?>">
								<input type="hidden" name="decision" value="approve">
								<?php if ( 'flagged' === $block['code'] ) : ?>
									<label style="display:block;font-size:12px;margin-bottom:4px">
										<input type="checkbox" name="override_flags" value="1" required>
										<?php esc_html_e( 'Approve despite political or issue term matches', 'govdata-ad-services' ); ?>
									</label>
								<?php endif; ?>
								<button type="submit" class="button button-primary button-small">
									<?php echo 'flagged' === $block['code'] ? esc_html__( 'Approve (override)', 'govdata-ad-services' ) : esc_html__( 'Approve', 'govdata-ad-services' ); ?>
								</button>
							</form>
						<?php endif; ?>
					<?php endif; ?>

					<?php if ( 'rejected' !== $status ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'govads_moderate_' . $ad->ID ); ?>
							<input type="hidden" name="action" value="govads_moderate">
							<input type="hidden" name="ad_id" value="<?php echo esc_attr( (string) $ad->ID ); ?>">
							<input type="hidden" name="decision" value="reject">
							<input type="text" name="reason" required
								placeholder="<?php esc_attr_e( 'Reason for rejection', 'govdata-ad-services' ); ?>"
								style="width:180px;margin-bottom:4px;font-size:12px">
							<button type="submit" class="button button-small">
								<?php esc_html_e( 'Reject', 'govdata-ad-services' ); ?>
							</button>
						</form>
					<?php endif; ?>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>
</div>
