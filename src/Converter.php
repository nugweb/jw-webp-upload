<?php
/**
 * Converts uploaded images to WebP before WordPress creates the attachment.
 *
 * @package JW_WebP_Upload
 */

namespace JW\WebpUpload;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces an uploaded JPEG or PNG with a WebP copy and deletes the original.
 *
 * It hooks the upload result, so the attachment, its generated sizes and every later
 * lookup only ever see the WebP file.
 */
final class Converter {

	const TARGET_MIME = 'image/webp';

	const DEFAULT_QUALITY = 82;

	/**
	 * Longest side used when WordPress' own big-image threshold is switched off.
	 */
	const FALLBACK_MAX_DIMENSION = 2560;

	/**
	 * Register the upload hooks on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'wp_handle_upload', array( self::class, 'convert' ) );
		add_filter( 'wp_handle_sideload', array( self::class, 'convert' ) );
	}

	/**
	 * Swap the uploaded file for a WebP copy when that is possible and smaller.
	 *
	 * Any failure leaves the upload exactly as it came in.
	 *
	 * @param array $upload Result of wp_handle_upload(): file, url, type or error.
	 * @return array
	 */
	public static function convert( $upload ) {
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['url'] ) || empty( $upload['type'] ) ) {
			return $upload;
		}

		/**
		 * Filters the MIME types that get converted to WebP.
		 *
		 * GIF is left out on purpose: converting would drop the animation.
		 *
		 * @param string[] $types Source MIME types.
		 */
		$source_types = (array) apply_filters( 'jw_wu_source_types', array( 'image/jpeg', 'image/png' ) );

		if ( ! in_array( $upload['type'], $source_types, true ) ) {
			return $upload;
		}

		/**
		 * Filters whether one upload is converted. Return false to keep it as it is.
		 *
		 * @param bool  $convert Whether to convert.
		 * @param array $upload  Upload result: file, url, type.
		 */
		if ( ! apply_filters( 'jw_wu_should_convert', true, $upload ) ) {
			return $upload;
		}

		if ( ! wp_image_editor_supports( array( 'mime_type' => self::TARGET_MIME ) ) ) {
			return $upload;
		}

		$webp_path = self::to_webp( $upload['file'] );

		if ( null === $webp_path ) {
			return $upload;
		}

		wp_delete_file( $upload['file'] );

		$new_name = wp_basename( $webp_path );

		$upload['file'] = $webp_path;
		$upload['url']  = substr( $upload['url'], 0, -strlen( wp_basename( $upload['url'] ) ) ) . $new_name;
		$upload['type'] = self::TARGET_MIME;

		return $upload;
	}

	/**
	 * Write a WebP copy next to the source file. The source file is left in place.
	 *
	 * Also used by the Library class to convert images that are already in the media library.
	 *
	 * @param string $file Absolute path of the image.
	 * @return string|null Path of the WebP copy, or null when the original should stay.
	 */
	public static function to_webp( $file ) {
		wp_raise_memory_limit( 'image' );

		$editor = wp_get_image_editor( $file );

		if ( is_wp_error( $editor ) || self::is_gd_palette_png( $editor, $file ) ) {
			return null;
		}

		/*
		 * The WebP copy carries no EXIF data, so apply the camera's orientation now;
		 * otherwise phone photos would end up sideways.
		 */
		$editor->maybe_exif_rotate();

		$size = $editor->get_size();

		if ( ! is_array( $size ) || empty( $size['width'] ) || empty( $size['height'] ) ) {
			return null;
		}

		/*
		 * Fit the image inside WordPress' big-image threshold ourselves. Otherwise core would
		 * later create a "-scaled" copy and keep the unscaled file as an extra original.
		 */
		$max = self::max_dimension( $size, $file );

		if ( $size['width'] > $max || $size['height'] > $max ) {
			$editor->resize( $max, $max, false );
		}

		/**
		 * Filters the WebP quality, 1 to 100.
		 *
		 * @param int    $quality Quality.
		 * @param string $file    Absolute path of the uploaded image.
		 */
		$editor->set_quality( (int) apply_filters( 'jw_wu_quality', self::DEFAULT_QUALITY, $file ) );

		$dir = dirname( $file );

		// An image that core already scaled is named "photo-scaled"; the WebP keeps the plain name.
		$stem     = (string) preg_replace( '/-scaled$/', '', pathinfo( $file, PATHINFO_FILENAME ) );
		$new_name = wp_unique_filename( $dir, $stem . '.webp' );
		$saved    = $editor->save( trailingslashit( $dir ) . $new_name, self::TARGET_MIME );

		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_readable( $saved['path'] ) ) {
			return null;
		}

		$webp_size = filesize( $saved['path'] );
		$info      = $webp_size ? wp_getimagesize( $saved['path'] ) : false;

		/*
		 * Never trust a "successful" save: the original is deleted afterwards, so the copy must be
		 * a real WebP file. Keep the original too when WebP saves no space (for example flat-colour PNGs).
		 */
		if ( ! is_array( $info ) || self::TARGET_MIME !== $info['mime'] || $webp_size >= filesize( $file ) ) {
			wp_delete_file( $saved['path'] );
			return null;
		}

		return $saved['path'];
	}

	/**
	 * Whether GD would fail on this file: it cannot write WebP from a palette or greyscale PNG.
	 *
	 * Core still reports success in that case and leaves an empty file, so such PNGs are skipped
	 * when GD is the image editor. Imagick has no such limit.
	 *
	 * @param \WP_Image_Editor $editor Editor loaded with the upload.
	 * @param string           $file   Absolute path of the uploaded image.
	 * @return bool
	 */
	private static function is_gd_palette_png( $editor, $file ) {
		if ( ! $editor instanceof \WP_Image_Editor_GD ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads 26 bytes of a local file to find the PNG colour type.
		$head = file_get_contents( $file, false, null, 0, 26 );

		if ( false === $head || 26 !== strlen( $head ) || "\x89PNG" !== substr( $head, 0, 4 ) ) {
			return false;
		}

		// Byte 25 is the IHDR colour type: 0 greyscale, 3 palette.
		return in_array( ord( $head[25] ), array( 0, 3 ), true );
	}

	/**
	 * Longest side allowed for the stored image.
	 *
	 * @param array  $size Width and height of the uploaded image.
	 * @param string $file Absolute path of the uploaded image.
	 * @return int
	 */
	private static function max_dimension( array $size, $file ) {
		/** This filter is documented in wp-admin/includes/image.php */
		$threshold = apply_filters( 'big_image_size_threshold', self::FALLBACK_MAX_DIMENSION, $size, $file, 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, read to stay consistent with core.
		$default   = is_numeric( $threshold ) && (int) $threshold > 0 ? (int) $threshold : self::FALLBACK_MAX_DIMENSION;

		/**
		 * Filters the longest side, in pixels, of a converted image.
		 *
		 * Keep it at or below the big-image threshold, or core keeps an extra unscaled original.
		 *
		 * @param int    $max  Longest side in pixels.
		 * @param array  $size Width and height of the uploaded image.
		 * @param string $file Absolute path of the uploaded image.
		 */
		return max( 1, (int) apply_filters( 'jw_wu_max_dimension', $default, $size, $file ) );
	}
}
