<?php
/**
 * WP-CLI front end for converting images that are already in the media library.
 *
 * @package JW_WebP_Upload
 */

namespace JW\WebpUpload;

defined( 'ABSPATH' ) || exit;

/**
 * Converts existing JPEG and PNG media to WebP from the command line.
 */
final class Cli {

	/**
	 * Show how many JPEG and PNG images are still in the media library and how much space they use.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jw-webp-upload status
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		unset( $args, $assoc_args );

		$ids   = Library::candidates();
		$files = 0;
		$bytes = 0;

		foreach ( $ids as $id ) {
			$list   = Library::files_of( $id );
			$files += count( $list );
			$bytes += Library::bytes( $list );
		}

		$counts = (array) wp_count_attachments( Converter::TARGET_MIME );

		\WP_CLI\Utils\format_items(
			'table',
			array(
				array(
					'what'  => 'JPEG/PNG images still to convert',
					'count' => count( $ids ),
				),
				array(
					'what'  => 'Files they use on disk (all sizes)',
					'count' => $files,
				),
				array(
					'what'  => 'Disk space they use',
					'count' => size_format( $bytes, 1 ),
				),
				array(
					'what'  => 'Images that are already WebP',
					'count' => isset( $counts[ Converter::TARGET_MIME ] ) ? (int) $counts[ Converter::TARGET_MIME ] : 0,
				),
			),
			array( 'what', 'count' )
		);

		\WP_CLI::log( 'Site: ' . Library::host() );
	}

	/**
	 * Convert existing JPEG and PNG images to WebP and delete the originals. Irreversible: back up first.
	 *
	 * Each image gets a WebP file and fresh sizes, the URLs stored in posts, post meta, options and term
	 * meta are rewritten, and then the old files are deleted. Run it again after an interruption and it
	 * carries on where it stopped. Purge page caches afterwards.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only list what would be converted. Nothing is changed.
	 *
	 * [--confirm=<host>]
	 * : The site address, exactly as `status` prints it. Required unless --dry-run is used. Stops a run against the wrong site.
	 *
	 * [--ids=<ids>]
	 * : Comma separated attachment IDs. Default: the whole library.
	 *
	 * [--limit=<n>]
	 * : Convert at most this many images in this run.
	 *
	 * [--yes]
	 * : Do not ask for a final confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jw-webp-upload convert --dry-run
	 *     wp jw-webp-upload convert --confirm=shop.example.com --limit=50
	 *     wp jw-webp-upload convert --confirm=shop.example.com --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public function convert( $args, $assoc_args ) {
		unset( $args );

		$dry_run = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$only    = array_filter( array_map( 'absint', explode( ',', (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'ids', '' ) ) ) );
		$limit   = absint( \WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', 0 ) );
		$ids     = Library::candidates( $only, $limit );

		if ( empty( $ids ) ) {
			\WP_CLI::success( 'Nothing to convert.' );
			return;
		}

		$bytes = 0;

		foreach ( $ids as $id ) {
			$bytes += Library::bytes( Library::files_of( $id ) );
		}

		\WP_CLI::log( sprintf( '%d images to convert, using %s on disk today.', count( $ids ), size_format( $bytes, 1 ) ) );

		if ( $dry_run ) {
			\WP_CLI::success( 'Dry run: nothing was changed.' );
			return;
		}

		$host = isset( $assoc_args['confirm'] ) ? strtolower( (string) $assoc_args['confirm'] ) : '';

		if ( Library::host() !== $host ) {
			\WP_CLI::error( sprintf( 'This site is %1$s. Pass --confirm=%1$s to convert its images.', Library::host() ) );
		}

		\WP_CLI::confirm( 'The original JPEG/PNG files will be deleted and cannot be recovered. Continue?', $assoc_args );

		$bar     = \WP_CLI\Utils\make_progress_bar( 'Converting', count( $ids ) );
		$summary = Library::convert(
			$ids,
			static function () use ( $bar ) {
				$bar->tick();
			}
		);
		$bar->finish();

		foreach ( $summary['skipped'] as $id => $reason ) {
			\WP_CLI::warning( sprintf( 'Attachment %d left as it was: %s.', $id, $reason ) );
		}

		\WP_CLI::success(
			sprintf(
				'%1$d converted, %2$d left as they were. %3$s of disk space freed. %4$d database rows updated. Purge page caches now.',
				$summary['converted'],
				count( $summary['skipped'] ),
				size_format( max( 0, $summary['saved'] ), 1 ),
				$summary['rows']
			)
		);
	}
}
