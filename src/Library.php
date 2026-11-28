<?php
/**
 * Converts images that are already in the media library.
 *
 * @package JW_WebP_Upload
 */

namespace JW\WebpUpload;

defined( 'ABSPATH' ) || exit;

/**
 * Turns existing JPEG and PNG attachments into WebP and rewrites the URLs that point to them.
 *
 * Each batch follows the same order, so an interrupted run never leaves a broken image:
 * write the WebP and regenerate the sizes, rewrite the stored URLs, and only then delete the old files.
 * The list of old files is parked in an option until that last step is done, so the next run finishes it.
 */
final class Library {

	const BATCH = 20;

	const PENDING_OPTION = 'jw_wu_pending';

	/**
	 * Host name of this site, used to make sure a run happens on the intended site.
	 *
	 * @return string
	 */
	public static function host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * IDs of the attachments that are still JPEG or PNG.
	 *
	 * @param int[] $only  Restrict to these attachment IDs. Empty means the whole library.
	 * @param int   $limit Maximum number of IDs, 0 for no limit.
	 * @return int[]
	 */
	public static function candidates( array $only = array(), $limit = 0 ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'post_mime_type' => array( 'image/jpeg', 'image/png' ),
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'posts_per_page' => $limit > 0 ? $limit : -1,
			'no_found_rows'  => true,
		);

		if ( $only ) {
			$args['post__in'] = array_map( 'intval', $only );
		}

		return array_map( 'intval', get_posts( $args ) );
	}

	/**
	 * Absolute paths of every file that belongs to an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	public static function files_of( $id ) {
		$file = get_attached_file( $id );

		if ( ! $file ) {
			return array();
		}

		$dir   = dirname( $file );
		$files = array( $file );
		$meta  = wp_get_attachment_metadata( $id );

		if ( is_array( $meta ) ) {
			foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = $dir . '/' . $size['file'];
				}
			}

			if ( ! empty( $meta['original_image'] ) ) {
				$files[] = $dir . '/' . $meta['original_image'];
			}
		}

		$backup = get_post_meta( $id, '_wp_attachment_backup_sizes', true );

		foreach ( is_array( $backup ) ? $backup : array() as $item ) {
			if ( ! empty( $item['file'] ) ) {
				$files[] = $dir . '/' . $item['file'];
			}
		}

		return array_values( array_unique( $files ) );
	}

	/**
	 * Total size in bytes of the files that exist.
	 *
	 * @param string[] $files Absolute paths.
	 * @return int
	 */
	public static function bytes( array $files ) {
		$total = 0;

		foreach ( $files as $path ) {
			if ( is_file( $path ) ) {
				$total += (int) filesize( $path );
			}
		}

		return $total;
	}

	/**
	 * Convert a list of attachments in batches, rewriting URLs after each batch.
	 *
	 * @param int[]         $ids  Attachment IDs.
	 * @param callable|null $tick Called as ( $id, $result ) after each attachment.
	 * @return array{converted:int,skipped:array<int,string>,saved:int,rows:int}
	 */
	public static function convert( array $ids, $tick = null ) {
		$summary = array(
			'converted' => 0,
			'skipped'   => array(),
			'saved'     => 0,
			'rows'      => self::finish_pending(),
		);

		foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
			$map     = array();
			$delete  = array();
			$needles = array();

			foreach ( $chunk as $id ) {
				$result = self::convert_one( $id );

				if ( isset( $result['error'] ) ) {
					$summary['skipped'][ $id ] = $result['error'];
				} else {
					++$summary['converted'];
					$summary['saved'] += $result['saved'];
					$map               = array_merge( $map, $result['map'] );
					$delete            = array_merge( $delete, $result['delete'] );
					$needles[]         = $result['needle'];
				}

				if ( is_callable( $tick ) ) {
					call_user_func( $tick, $id, $result );
				}
			}

			if ( $map ) {
				update_option(
					self::PENDING_OPTION,
					array(
						'map'     => $map,
						'delete'  => $delete,
						'needles' => $needles,
					),
					false
				);

				$summary['rows'] += self::finish_pending();
			}
		}

		wp_cache_flush();

		return $summary;
	}

	/**
	 * Apply a parked batch: rewrite stored URLs, then delete the old files.
	 *
	 * @return int Database rows changed.
	 */
	public static function finish_pending() {
		$pending = get_option( self::PENDING_OPTION );

		if ( ! is_array( $pending ) || empty( $pending['map'] ) ) {
			delete_option( self::PENDING_OPTION );
			return 0;
		}

		$rows = Replacer::replace(
			self::url_pairs( $pending['map'] ),
			isset( $pending['needles'] ) && is_array( $pending['needles'] ) ? $pending['needles'] : array()
		);

		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( $uploads['basedir'] );

		foreach ( isset( $pending['delete'] ) && is_array( $pending['delete'] ) ? $pending['delete'] : array() as $path ) {
			// Only ever delete inside the uploads folder.
			if ( is_string( $path ) && 0 === strpos( $path, $base ) && false === strpos( $path, '..' ) ) {
				wp_delete_file( $path );
			}
		}

		delete_option( self::PENDING_OPTION );

		return $rows;
	}

	/**
	 * Convert one attachment: new WebP file, new sizes, new metadata. Old files are kept for now.
	 *
	 * @param int $id Attachment ID.
	 * @return array Either [ error ], or [ map, delete, needle, saved ].
	 */
	private static function convert_one( $id ) {
		$file = get_attached_file( $id );

		if ( ! $file || ! is_readable( $file ) ) {
			return array( 'error' => 'file is missing on disk' );
		}

		$old_files = self::files_of( $id );
		$old_meta  = wp_get_attachment_metadata( $id );
		$old_full  = _wp_relative_upload_path( $file );
		$old_back  = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$old_mime  = get_post_mime_type( $id );
		$before    = self::bytes( $old_files );

		$webp = Converter::to_webp( $file );

		if ( null === $webp ) {
			return array( 'error' => 'WebP would not be smaller, or the server could not write it' );
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		update_attached_file( $id, $webp );
		wp_update_post(
			array(
				'ID'             => $id,
				'post_mime_type' => Converter::TARGET_MIME,
			)
		);
		delete_post_meta( $id, '_wp_attachment_backup_sizes' );

		$new_meta = wp_generate_attachment_metadata( $id, $webp );

		if ( ! is_array( $new_meta ) || empty( $new_meta['file'] ) ) {
			// Put everything back the way it was; the original files were never touched.
			update_attached_file( $id, $file );
			wp_update_post(
				array(
					'ID'             => $id,
					'post_mime_type' => $old_mime,
				)
			);

			if ( is_array( $old_back ) ) {
				update_post_meta( $id, '_wp_attachment_backup_sizes', $old_back );
			}

			wp_delete_file( $webp );

			return array( 'error' => 'WordPress could not generate the WebP sizes' );
		}

		wp_update_attachment_metadata( $id, $new_meta );

		$new_full = _wp_relative_upload_path( $webp );
		$old_dir  = dirname( $old_full );
		$new_dir  = dirname( $new_full );
		$map      = array( $old_full => $new_full );

		if ( is_array( $old_meta ) ) {
			if ( ! empty( $old_meta['original_image'] ) ) {
				$map[ self::join( $old_dir, $old_meta['original_image'] ) ] = $new_full;
			}

			foreach ( isset( $old_meta['sizes'] ) && is_array( $old_meta['sizes'] ) ? $old_meta['sizes'] : array() as $name => $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}

				$map[ self::join( $old_dir, $size['file'] ) ] = ! empty( $new_meta['sizes'][ $name ]['file'] )
					? self::join( $new_dir, $new_meta['sizes'][ $name ]['file'] )
					: $new_full;
			}
		}

		foreach ( is_array( $old_back ) ? $old_back : array() as $item ) {
			if ( ! empty( $item['file'] ) ) {
				$map[ self::join( $old_dir, $item['file'] ) ] = $new_full;
			}
		}

		$new_files = self::files_of( $id );
		$delete    = array_values( array_diff( $old_files, $new_files ) );

		return array(
			'map'    => $map,
			'delete' => $delete,
			'needle' => self::join( $old_dir, preg_replace( '/(-scaled)?(-e\d+)?\.[^.]+$/', '', wp_basename( $old_full ) ) ),
			'saved'  => $before - self::bytes( $new_files ),
		);
	}

	/**
	 * Turn relative upload paths into the strings that appear in content and options.
	 *
	 * The host is left out on purpose, so http, https and protocol-relative URLs all match. The JSON
	 * form with escaped slashes is included for page builders that store URLs that way.
	 *
	 * @param array<string,string> $map Old relative path => new relative path.
	 * @return array<string,string>
	 */
	private static function url_pairs( array $map ) {
		$uploads = wp_get_upload_dir();
		$base    = untrailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
		$pairs   = array();

		foreach ( $map as $old => $new ) {
			$from = $base . '/' . $old;
			$to   = $base . '/' . $new;

			$pairs[ $from ] = $to;

			$pairs[ str_replace( '/', '\/', $from ) ] = str_replace( '/', '\/', $to );
		}

		return $pairs;
	}

	/**
	 * Join an upload sub-folder and a file name.
	 *
	 * @param string $dir  Folder relative to uploads, "." for none.
	 * @param string $file File name.
	 * @return string
	 */
	private static function join( $dir, $file ) {
		return '.' === $dir ? $file : $dir . '/' . $file;
	}
}
