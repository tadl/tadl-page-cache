<?php
/**
 * TADL Page Cache drop-in.
 *
 * This file is installed as wp-content/advanced-cache.php.
 */

defined( 'ABSPATH' ) && defined( 'WP_CONTENT_DIR' ) || exit;

$tadl_page_cache_runtime = ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins' ) . '/tadl-page-cache/includes/runtime.php';
if ( is_readable( $tadl_page_cache_runtime ) ) {
	require_once $tadl_page_cache_runtime;
	$GLOBALS['tadl_page_cache_request'] = \TADL\PageCache\bootstrap_cache();
}
unset( $tadl_page_cache_runtime );
