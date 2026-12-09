<?php

defined( 'WP_UNINSTALL_PLUGIN' ) && 'tadl-page-cache/tadl-page-cache.php' === WP_UNINSTALL_PLUGIN || exit;

if ( is_multisite() ) {
	return;
}

require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/lifecycle.php';

\TADL\PageCache\uninstall_site_cache();
