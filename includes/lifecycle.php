<?php

namespace TADL\PageCache;

require_once __DIR__ . '/wp-config.php';

/** Config and the loader are shared even when the storage directory changes. */
function lock_cache_lifecycle( callable $action ): bool {
	$path = WP_CONTENT_DIR . '/.tadl-page-cache.lock';
	$lock = is_link( $path ) ? false : @fopen( $path, 'c' );
	if ( false === $lock ) {
		return false;
	}
	try {
		return flock( $lock, LOCK_EX ) && $action();
	} finally {
		fclose( $lock );
	}
}

function drop_in_path(): string {
	return WP_CONTENT_DIR . '/advanced-cache.php';
}

function owns_drop_in(): bool {
	$file = drop_in_path();
	return ! is_link( $file ) && is_file( $file ) &&
		@file_get_contents( $file, false, null, 0, 4096 ) === file_get_contents( __DIR__ . '/advanced-cache.php' );
}

function install_drop_in(): bool {
	$target = drop_in_path();
	if ( is_link( $target ) || file_exists( $target ) ) {
		return owns_drop_in();
	}
	$runtime = WP_PLUGIN_DIR . '/tadl-page-cache/includes/runtime.php';
	if ( realpath( $runtime ) !== realpath( __DIR__ . '/runtime.php' ) ) {
		return false;
	}
	$source = file_get_contents( __DIR__ . '/advanced-cache.php' );
	$staged = @tempnam( WP_CONTENT_DIR, '.tadl-page-cache-' );
	if ( false === $source || false === $staged ) {
		return false;
	}
	try {
		// A hard link publishes the complete file only if no other drop-in owns this path.
		return strlen( $source ) === @file_put_contents( $staged, $source ) &&
			@chmod( $staged, 0644 ) && @link( $staged, $target );
	} finally {
		@unlink( $staged );
	}
}

function remove_drop_in(): bool {
	return ! owns_drop_in() || @unlink( drop_in_path() );
}

function disable(): bool {
	return lock_cache_lifecycle( __NAMESPACE__ . '\\disable_site_cache' );
}

function disable_site_cache(): bool {
	$directory = cache_directory();
	if ( null === $directory ) {
		return remove_drop_in();
	}
	$disabled = lock_cache( $directory, static function () use ( $directory ): bool {
		$cleared = clear_cache_files( $directory );
		return remove_drop_in() && $cleared;
	} );
	if ( ! $disabled ) {
		remove_drop_in();
	}
	return $disabled;
}

function clear_cache_files( string $directory ): bool {
	$settings = $directory . '/settings.json';
	if ( ( is_file( $settings ) || is_link( $settings ) ) && ! @unlink( $settings ) ) {
		return false;
	}
	@unlink( $settings . '.tmp' );
	for ( $slot = 0; $slot < MAX_PATHS; ++$slot ) {
		@unlink( entry_path( $directory, $slot ) );
		@unlink( entry_path( $directory, $slot ) . '.tmp' );
	}
	return true;
}

function uninstall_site_cache(): void {
	if ( lock_cache_lifecycle( __NAMESPACE__ . '\\uninstall_site_cache_locked' ) ) {
		@unlink( WP_CONTENT_DIR . '/.tadl-page-cache.lock' );
	}
}

function uninstall_site_cache_locked(): bool {
	$directory = cache_directory();
	if ( ! disable_site_cache() ) {
		return false;
	}
	// If a directory was cleared separately, stage the config edit in a private directory again.
	if ( null === $directory && ( WP_CACHE || defined( 'TADL_PAGE_CACHE_DIR' ) ) ) {
		$directory = cache_directory( true );
	}
	if ( null !== $directory ) {
		remove_cache_directory( $directory, true );
	}
	$automatic = automatic_cache_directory();
	if ( null !== $automatic && $automatic !== $directory ) {
		remove_cache_directory( $automatic );
	}
	return true;
}

/** Unlink only files the plugin uses, then remove the site directory if it is empty. */
function remove_cache_directory( string $directory, bool $remove_config = false ): void {
	if ( ! lock_cache( $directory, static function () use ( $directory, $remove_config ): bool {
		if ( ! clear_cache_files( $directory ) ) {
			return false;
		}
		if ( $remove_config ) {
			$loader = drop_in_path();
			remove_managed_cache_config( $directory, ! is_link( $loader ) && ! file_exists( $loader ) );
		}
		foreach ( array( '.cache-test.json', '.cache-test.json.tmp', '.cache-test.lock' ) as $name ) {
			@unlink( $directory . '/' . $name );
		}
		foreach ( @scandir( $directory ) ?: array() as $name ) {
			if ( preg_match( '/\A\.tadl-wp-config-[A-Za-z0-9]+\z/', $name ) ) {
				@unlink( $directory . '/' . $name );
			}
		}
		return true;
	} ) ) {
		return;
	}
	@unlink( $directory . '/.lock' );
	@rmdir( $directory );
}
