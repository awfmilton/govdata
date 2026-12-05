<?php
/**
 * Local image upload and validation for GovData Ad Services.
 *
 * Accepts PNG, JPEG, and WebP creatives via POST /govads/v1/me/media,
 * enforces file size and pixel dimension rules, re-encodes every upload with
 * GD to strip metadata, stores files under wp-content/uploads/govads/, and
 * creates a WordPress attachment tagged with _govads_upload and _govads_size.
 *
 * @package GovAds
 */

namespace GovAds;

defined( 'ABSPATH' ) || exit;

final class Media {

	private const ALLOWED_MIMES = [
		'image/png',
		'image/jpeg',
		'image/webp',
	];

	private const MAX_UPLOADS_PER_HOUR = 30;

	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register' ] );
	}

	public function register(): void {
		register_rest_route(
			GOVADS_REST_NS,
			'/me/media',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => [ $this, 'upload_permission' ],
				'callback'            => [ $this, 'handle_upload' ],
			]
		);
	}

	public function upload_permission(): bool {
		return current_user_can( 'govads_submit_ads' ) || current_user_can( 'edit_others_posts' );
	}

	/**
	 * Whether a MIME type is permitted for ad image uploads. Pure function.
	 */
	public static function allowed_mime( string $mime ): bool {
		return in_array( strtolower( trim( $mime ) ), self::ALLOWED_MIMES, true );
	}

	/**
	 * Whether pixel dimensions match an IAB size exactly or at 2x retina scale.
	 * Pure function.
	 */
	public static function size_matches( int $w, int $h, string $size ): bool {
		if ( $w <= 0 || $h <= 0 || ! isset( Renderer::SIZES[ $size ] ) ) {
			return false;
		}
		[ $req_w, $req_h ] = Renderer::SIZES[ $size ];
		return ( $w === $req_w && $h === $req_h ) || ( $w === $req_w * 2 && $h === $req_h * 2 );
	}

	/**
	 * Validate an attachment ID for use on an image ad.
	 *
	 * Checks that the attachment exists, is owned by $ad_owner_id, has
	 * _govads_upload = 1, has a valid local URL, and its _govads_size equals
	 * $size or is exactly double it.
	 *
	 * @return array{ id: int, url: string }|null
	 */
	public static function validate_ad_image( int $attachment_id, int $ad_owner_id, string $size ): ?array {
		if ( $attachment_id <= 0 || $ad_owner_id <= 0 || ! isset( Renderer::SIZES[ $size ] ) ) {
			return null;
		}
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type || (int) $post->post_author !== $ad_owner_id ) {
			return null;
		}
		if ( 1 !== (int) get_post_meta( $attachment_id, '_govads_upload', true ) ) {
			return null;
		}
		$stored_size = strtolower( trim( (string) get_post_meta( $attachment_id, '_govads_size', true ) ) );
		$parts       = explode( 'x', $stored_size );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! ctype_digit( $parts[1] ) ) {
			return null;
		}
		if ( ! self::size_matches( (int) $parts[0], (int) $parts[1], $size ) ) {
			return null;
		}
		$url = (string) wp_get_attachment_url( $attachment_id );
		if ( '' === $url ) {
			return null;
		}
		return [
			'id'  => $attachment_id,
			'url' => $url,
		];
	}

	public function handle_upload( \WP_REST_Request $req ): \WP_REST_Response {
		$uid = get_current_user_id();

		// Rate limit: max 30 uploads per user per hour.
		$rl_key = 'govads_media_rl_' . $uid;
		$hits   = (int) get_transient( $rl_key );
		if ( $hits >= self::MAX_UPLOADS_PER_HOUR ) {
			return $this->error( 'rate_limited', __( 'You have reached the upload limit of 30 images per hour. Please try again later.', 'govdata-ad-services' ) );
		}
		set_transient( $rl_key, $hits + 1, HOUR_IN_SECONDS );

		$size = strtolower( trim( sanitize_text_field( (string) $req->get_param( 'size' ) ) ) );
		if ( ! isset( Renderer::SIZES[ $size ] ) ) {
			return $this->error( 'bad_size', __( 'Please choose a valid ad size before uploading an image.', 'govdata-ad-services' ) );
		}

		$files = $req->get_file_params();
		$file  = $files['image'] ?? null;
		if ( ! is_array( $file ) ) {
			return $this->error( 'unreadable', __( 'Please choose an image file to upload.', 'govdata-ad-services' ) );
		}

		$upload_err = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_INI_SIZE === $upload_err || UPLOAD_ERR_FORM_SIZE === $upload_err ) {
			return $this->error( 'too_large', __( 'That image is too large. Maximum file size is 300 KB.', 'govdata-ad-services' ) );
		}
		if ( UPLOAD_ERR_OK !== $upload_err || empty( $file['tmp_name'] ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			return $this->error( 'unreadable', __( 'The uploaded image could not be read. Please try again.', 'govdata-ad-services' ) );
		}

		$tmp       = (string) $file['tmp_name'];
		$orig_name = (string) ( $file['name'] ?? '' );
		$max_bytes = (int) apply_filters( 'govads_max_upload_bytes', 300 * 1024 );
		$actual_sz = filesize( $tmp );
		if ( false === $actual_sz || $actual_sz <= 0 ) {
			return $this->error( 'unreadable', __( 'The uploaded image is empty or unreadable.', 'govdata-ad-services' ) );
		}
		if ( $actual_sz > $max_bytes ) {
			return $this->error(
				'too_large',
				sprintf(
					/* translators: %d: maximum file size in kilobytes */
					__( 'That image is too large. Maximum file size is %d KB.', 'govdata-ad-services' ),
					(int) round( $max_bytes / 1024 )
				)
			);
		}

		// Verify file extension and real MIME type match.
		$allowed_ext_mimes = [
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
		];
		$checked = wp_check_filetype_and_ext( $tmp, $orig_name, $allowed_ext_mimes );
		$info    = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencingOperator

		if ( false === $info || empty( $info[0] ) || empty( $info[1] ) || empty( $info['mime'] ) ) {
			return $this->error( 'unreadable', __( 'That file is not a valid image.', 'govdata-ad-services' ) );
		}

		$real_mime = strtolower( (string) $info['mime'] );
		$ext_mime  = strtolower( (string) ( $checked['type'] ?? '' ) );
		if ( ! self::allowed_mime( $real_mime ) || '' === $ext_mime || $real_mime !== $ext_mime ) {
			return $this->error( 'bad_type', __( 'Only PNG, JPEG, and WebP images are accepted, and the file extension must match the image type.', 'govdata-ad-services' ) );
		}

		$w = (int) $info[0];
		$h = (int) $info[1];
		if ( ! self::size_matches( $w, $h, $size ) ) {
			[ $req_w, $req_h ] = Renderer::SIZES[ $size ];
			return $this->error(
				'bad_size',
				sprintf(
					/* translators: 1: width 2: height 3: retina width 4: retina height */
					__( 'Image dimensions must be %1$dx%2$d or %3$dx%4$d pixels.', 'govdata-ad-services' ),
					$req_w,
					$req_h,
					$req_w * 2,
					$req_h * 2
				)
			);
		}

		// Always decode and re-encode with GD to strip EXIF, GPS, comments, and ICC profiles.
		$gd = $this->decode_with_gd( $tmp, $real_mime );
		if ( ! $gd ) {
			return $this->error( 'unreadable', __( 'We could not decode that image. Please export it again as PNG, JPEG, or WebP.', 'govdata-ad-services' ) );
		}

		$out_mime = $real_mime;
		$out_ext  = match ( $real_mime ) {
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => function_exists( 'imagewebp' ) ? 'webp' : 'png',
			default      => 'png',
		};
		if ( 'image/webp' === $real_mime && 'png' === $out_ext ) {
			$out_mime = 'image/png';
		}

		$filter_dir = static function ( array $dirs ): array {
			$dirs['subdir'] = '/govads';
			$dirs['path']   = $dirs['basedir'] . '/govads';
			$dirs['url']    = $dirs['baseurl'] . '/govads';
			return $dirs;
		};
		add_filter( 'upload_dir', $filter_dir );
		$upload_dir = wp_upload_dir();
		remove_filter( 'upload_dir', $filter_dir );

		if ( ! empty( $upload_dir['error'] ) || ! wp_mkdir_p( $upload_dir['path'] ) ) {
			imagedestroy( $gd );
			return $this->error( 'unreadable', __( 'Could not prepare the upload folder. Please try again later.', 'govdata-ad-services' ) );
		}

		$filename  = 'govads-' . bin2hex( random_bytes( 8 ) ) . '.' . $out_ext;
		$dest_path = trailingslashit( $upload_dir['path'] ) . $filename;
		$dest_url  = trailingslashit( $upload_dir['url'] ) . $filename;

		$encoded = $this->encode_with_gd( $gd, $dest_path, $out_mime );
		imagedestroy( $gd );

		if ( ! $encoded || ! is_file( $dest_path ) || ! filesize( $dest_path ) ) {
			if ( is_file( $dest_path ) ) {
				@unlink( $dest_path ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
			}
			return $this->error( 'unreadable', __( 'Could not save the processed image. Please try again.', 'govdata-ad-services' ) );
		}

		$attachment_id = wp_insert_attachment(
			[
				'post_mime_type' => $out_mime,
				'post_title'     => __( 'Ad image', 'govdata-ad-services' ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'post_author'    => $uid,
				'guid'           => $dest_url,
			],
			$dest_path
		);

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			@unlink( $dest_path ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
			return $this->error( 'unreadable', __( 'Could not record the uploaded image. Please try again.', 'govdata-ad-services' ) );
		}

		update_post_meta( $attachment_id, '_govads_upload', 1 );
		update_post_meta( $attachment_id, '_govads_size', $size );
		wp_update_attachment_metadata(
			$attachment_id,
			[
				'width'  => $w,
				'height' => $h,
				'file'   => 'govads/' . $filename,
			]
		);

		return new \WP_REST_Response(
			[
				'id'     => (int) $attachment_id,
				'url'    => (string) wp_get_attachment_url( $attachment_id ),
				'width'  => $w,
				'height' => $h,
				'size'   => $size,
			],
			201
		);
	}

	/** @return \GdImage|false */
	private function decode_with_gd( string $path, string $mime ) {
		if ( 'image/jpeg' === $mime && function_exists( 'imagecreatefromjpeg' ) ) {
			return @imagecreatefromjpeg( $path ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
		}
		if ( 'image/png' === $mime && function_exists( 'imagecreatefrompng' ) ) {
			return @imagecreatefrompng( $path ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
		}
		if ( 'image/webp' === $mime && function_exists( 'imagecreatefromwebp' ) ) {
			return @imagecreatefromwebp( $path ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
		}
		return false;
	}

	/** @param \GdImage $gd */
	private function encode_with_gd( $gd, string $dest_path, string $mime ): bool {
		if ( 'image/jpeg' === $mime && function_exists( 'imagejpeg' ) ) {
			return (bool) @imagejpeg( $gd, $dest_path, 88 ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
		}
		if ( 'image/webp' === $mime && function_exists( 'imagewebp' ) ) {
			imagealphablending( $gd, false );
			imagesavealpha( $gd, true );
			return (bool) @imagewebp( $gd, $dest_path, 85 ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
		}
		if ( function_exists( 'imagepng' ) ) {
			imagealphablending( $gd, false );
			imagesavealpha( $gd, true );
			return (bool) @imagepng( $gd, $dest_path, 6 ); // phpcs:ignore WordPress.PHP.NoSilencingOperator
		}
		return false;
	}

	private function error( string $code, string $message ): \WP_REST_Response {
		return new \WP_REST_Response(
			[
				'error'   => $code,
				'message' => $message,
			],
			400
		);
	}
}
