<?php
/**
 * Rewrites image URLs stored in the database after files were converted.
 *
 * @package JW_WebP_Upload
 */

namespace JW\WebpUpload;

defined( 'ABSPATH' ) || exit;

/**
 * Serialization-aware search and replace for a known list of URL pairs.
 *
 * It only touches rows that contain one of the given needles, and only the columns where
 * WordPress and its plugins keep content: posts, post meta, options and term meta.
 */
final class Replacer {

	const PAGE = 200;

	/**
	 * Replace the pairs everywhere they occur.
	 *
	 * @param array<string,string> $pairs   Old string => new string.
	 * @param string[]             $needles Fragments shared by every old string of the images in this run.
	 * @return int Number of database rows changed.
	 */
	public static function replace( array $pairs, array $needles ) {
		global $wpdb;

		if ( empty( $pairs ) || empty( $needles ) ) {
			return 0;
		}

		// Page builders may store URLs as JSON, with escaped slashes.
		foreach ( $needles as $needle ) {
			$needles[] = str_replace( '/', '\/', $needle );
		}

		$needles = array_values( array_unique( $needles ) );

		$targets = array(
			array( $wpdb->posts, 'ID', array( 'post_content', 'post_excerpt', 'post_content_filtered' ) ),
			array( $wpdb->postmeta, 'meta_id', array( 'meta_value' ) ),
			array( $wpdb->options, 'option_id', array( 'option_value' ) ),
			array( $wpdb->termmeta, 'meta_id', array( 'meta_value' ) ),
		);

		$changed = 0;

		foreach ( $targets as $target ) {
			$changed += self::replace_in_table( $target[0], $target[1], $target[2], $pairs, $needles );
		}

		return $changed;
	}

	/**
	 * Walk one table page by page.
	 *
	 * @param string               $table   Table name.
	 * @param string               $key     Primary key column.
	 * @param string[]             $columns Columns to rewrite.
	 * @param array<string,string> $pairs   Old => new.
	 * @param string[]             $needles Fragments used to find candidate rows.
	 * @return int
	 */
	private static function replace_in_table( $table, $key, array $columns, array $pairs, array $needles ) {
		global $wpdb;

		$likes       = array();
		$like_params = array();

		foreach ( $columns as $column ) {
			foreach ( $needles as $needle ) {
				$likes[]       = '%i LIKE %s';
				$like_params[] = $column;
				$like_params[] = '%' . $wpdb->esc_like( $needle ) . '%';
			}
		}

		// Placeholders and parameters are generated together: table, key, last id, LIKE pairs, key, page size.
		$sql     = 'SELECT * FROM %i WHERE %i > %d AND (' . implode( ' OR ', $likes ) . ') ORDER BY %i LIMIT %d';
		$changed = 0;
		$last_id = 0;

		while ( true ) {
			$params = array_merge( array( $table, $key, $last_id ), $like_params, array( $key, self::PAGE ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One-off maintenance scan; the query is prepared with %i, %d and %s placeholders built together with their parameters.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$last_id = (int) $row[ $key ];
				$update  = array();

				foreach ( $columns as $column ) {
					if ( ! isset( $row[ $column ] ) || ! is_string( $row[ $column ] ) ) {
						continue;
					}

					$new = self::replace_value( $row[ $column ], $pairs );

					if ( null !== $new && $new !== $row[ $column ] ) {
						$update[ $column ] = $new;
					}
				}

				if ( $update ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rewrites stored URLs; core has no API for it.
					$wpdb->update( $table, $update, array( $key => $last_id ) );
					++$changed;
				}
			}
		}

		return $changed;
	}

	/**
	 * Replace inside one stored value, plain or serialized.
	 *
	 * @param string               $value Stored value.
	 * @param array<string,string> $pairs Old => new.
	 * @return string|null New value, or null when a serialized value cannot be read and is left alone.
	 */
	public static function replace_value( $value, array $pairs ) {
		if ( ! is_serialized( $value ) ) {
			return strtr( $value, $pairs );
		}

		// Classes are never instantiated: unknown objects round-trip as __PHP_Incomplete_Class.
		$data = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Needed to rewrite URLs inside serialized options; failure is handled below.

		if ( false === $data && 'b:0;' !== trim( $value ) ) {
			return null;
		}

		return serialize( self::walk( $data, $pairs ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Writes back the structure that was read above.
	}

	/**
	 * Apply the pairs to every string in a structure.
	 *
	 * @param mixed                $data  Array, object or scalar.
	 * @param array<string,string> $pairs Old => new.
	 * @return mixed
	 */
	private static function walk( $data, array $pairs ) {
		if ( is_string( $data ) ) {
			$nested = is_serialized( $data ) ? self::replace_value( $data, $pairs ) : null;

			return null !== $nested ? $nested : strtr( $data, $pairs );
		}

		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = self::walk( $v, $pairs );
			}

			return $data;
		}

		// An object of an unknown class cannot be read safely; it is written back untouched.
		if ( is_object( $data ) && ! $data instanceof \__PHP_Incomplete_Class ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = self::walk( $v, $pairs );
			}
		}

		return $data;
	}
}
