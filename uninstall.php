<?php
/**
 * Remove the plugin's own bookkeeping on uninstall. Nothing else is touched.
 *
 * @package JW_WebP_Upload
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'jw_wu_pending' );
