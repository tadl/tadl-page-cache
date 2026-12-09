<?php

namespace TADL\PageCache {
	function realpath( string $path ) {
		$fixture = $GLOBALS['storage_fixture'];
		$bases   = array( '/var/cache/wordpress' => $fixture . '/preferred', '/var/tmp' => $fixture . '/fallback' );
		return '/' === $path || 0 === strpos( $path, $fixture ) || isset( $bases[ $path ] ) ? \realpath( $bases[ $path ] ?? $path ) : false;
	}

	function stat( string $path ) {
		$stat = \stat( $path );
		if ( false !== $stat && $path === ( $GLOBALS['storage_off_device'] ?? '' ) ) {
			++$stat['dev'];
		}
		return $stat;
	}
}

namespace {
	use function TADL\PageCache\automatic_cache_directory;
	use function TADL\PageCache\cache_base_directory;
	use function TADL\PageCache\cache_directory;

	require __DIR__ . '/../includes/store.php';

	function check_storage( bool $condition, string $description ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $description );
		}
	}

	$fixture = realpath( sys_get_temp_dir() ) . '/tadl-page-cache-storage-' . bin2hex( random_bytes( 8 ) );
	$parent  = $fixture . '/site';
	$web     = $parent . '/public';
	$root    = $web . '/wordpress';
	$first   = $fixture . '/preferred';
	$last    = $fixture . '/fallback';
	$manual  = $fixture . '/manual';
	$dirs    = array( $fixture, $parent, $web, $root, $first, $last, $manual );
	foreach ( $dirs as $dir ) {
		mkdir( $dir, 0700 );
	}
	define( 'ABSPATH', $root . '/' );
	$_SERVER['DOCUMENT_ROOT']    = $web;
	$GLOBALS['storage_fixture'] = $fixture;
	$site_key                    = substr( hash( 'sha256', $root ), 0, 24 );
	$auto_name                   = '/tadl-page-cache-' . $site_key;
	$manual_name                 = '/site-' . $site_key;
	$automatic                   = $parent . $auto_name;
	$explicit                    = $manual . $manual_name;

	try {
		check_storage( $first === cache_base_directory(), 'The existing system cache base takes precedence for first use.' );
		check_storage( null === cache_directory() && ! file_exists( $first . $auto_name ), 'Read and status calls must not create storage.' );

		$GLOBALS['storage_off_device'] = $first;
		clearstatcache();
		check_storage( $parent === cache_base_directory(), 'Automatic storage must be on the same filesystem as WordPress.' );
		unset( $GLOBALS['storage_off_device'] );
		chmod( $first, 0777 );
		clearstatcache();
		check_storage( $parent === cache_base_directory(), 'A nonsticky shared parent must be skipped for automatic storage.' );
		check_storage( $automatic === cache_directory( true ), 'The default child is created in the first eligible private ancestor.' );
		check_storage( 0700 === ( fileperms( $automatic ) & 0777 ), 'The child is private to its owner.' );

		chmod( $first, 01777 );
		clearstatcache();
		check_storage( $automatic === cache_directory() && $parent === cache_base_directory(), 'An existing child remains in use if a more preferred base later becomes available.' );
		check_storage( $manual === cache_base_directory( $manual ) && null === cache_directory( false, $manual ), 'A custom directory can be previewed without creating storage.' );
		check_storage( null === cache_base_directory( $web ) && null === cache_base_directory( '../manual' ), 'Document root and relative paths may not be selected.' );
		chmod( $manual, 0777 );
		clearstatcache();
		check_storage( null === cache_base_directory( $manual ), 'A custom base entered in settings must reject a nonsticky shared parent.' );
		chmod( $manual, 0700 );
		clearstatcache();
		check_storage( $explicit === cache_directory( true, $manual ), 'A custom directory uses the same child naming as a manual constant.' );

		$_SERVER['DOCUMENT_ROOT'] = $parent;
		symlink( $explicit, $first . $auto_name );
		chmod( $fixture, 0777 );
		clearstatcache();
		check_storage( null === cache_directory(), 'Never accept a symlink as an existing child or read an existing child inside the document root.' );
		check_storage( $last === cache_base_directory(), 'The temporary base is used when the earlier bases are unsafe.' );
		check_storage( $last . $auto_name === cache_directory( true ), 'The automatic fallback is created only on request.' );

		define( 'TADL_PAGE_CACHE_DIR', $manual );
		chmod( $manual, 0777 );
		clearstatcache();
		check_storage( $explicit === cache_directory( false, $last ) && $manual === cache_base_directory( $last ), 'A configured constant takes precedence over any requested path.' );
		check_storage( $last . $auto_name === automatic_cache_directory(), 'An old automatic directory remains discoverable for cleanup.' );
		chmod( $explicit, 0755 );
		clearstatcache();
		check_storage( null === cache_directory() && null === cache_base_directory(), 'Invalid explicit storage fails closed without using an automatic fallback.' );
		printf( "Cache storage checks passed.\n" );
	} finally {
		if ( is_link( $first . $auto_name ) ) {
			unlink( $first . $auto_name );
		}
		foreach ( array_merge( array( $automatic, $explicit, $last . $auto_name ), array_reverse( $dirs ) ) as $dir ) {
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
		}
	}
}
