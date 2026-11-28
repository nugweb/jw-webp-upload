<?php
/**
 * Plugin Name:       JW WebP Upload
 * Plugin URI:        https://github.com/nugweb/jw-webp-upload
 * Description:       Converts every JPEG and PNG upload to WebP and deletes the original file, so the media library takes less disk space. No settings screen.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            JogjaWeb
 * Author URI:        https://jogjaweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       jw-webp-upload
 * Update URI:        https://github.com/nugweb/jw-webp-upload
 *
 * Copyright (C) 2026 JogjaWeb
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License as published by the Free Software Foundation; either version 2 of
 * the License, or (at your option) any later version. It is distributed in the hope that it will
 * be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * @package JW_WebP_Upload
 */

defined( 'ABSPATH' ) || exit;

define( 'JW_WU_VERSION', '1.0.0' );
define( 'JW_WU_FILE', __FILE__ );
define( 'JW_WU_PATH', plugin_dir_path( __FILE__ ) );

/*
 * PSR-4 autoloader for the JW\WebpUpload namespace (src/). Kept inline so the plugin runs
 * without a Composer install; Composer is only used for development tooling.
 */
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'JW\\WebpUpload\\';

		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$file = JW_WU_PATH . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

add_action( 'plugins_loaded', array( \JW\WebpUpload\Converter::class, 'boot' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'jw-webp-upload', \JW\WebpUpload\Cli::class );
}
