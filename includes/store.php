<?php

namespace TADL\PageCache;

const DEFAULT_TTL  = 120;
const MAX_TTL      = 300;
const MAX_PATHS    = 64;
const MAX_BODY     = 512 * 1024;
const MAX_METADATA = 12 * 1024;
const MAX_SETTINGS = 40 * 1024;

function cache_directory( bool $create = false ): ?string {
	if ( ! defined( 'TADL_PAGE_CACHE_DIR' ) || ! is_string( TADL_PAGE_CACHE_DIR ) || '/' !== substr( TADL_PAGE_CACHE_DIR, 0, 1 ) ) {
		return null;
	}
	$root = realpath( ABSPATH );
	$base = realpath( TADL_PAGE_CACHE_DIR );
	if ( false === $root || false === $base || '/' === $base || ! is_dir( $base ) ) {
		return null;
	}
	$document_root = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( $_SERVER['DOCUMENT_ROOT'] ) : false;
	foreach ( array_filter( array( $root, $document_root ) ) as $web_root ) {
		if ( 0 === strpos( $base . '/', rtrim( $web_root, '/' ) . '/' ) ) {
			return null;
		}
	}

	$directory = $base . '/site-' . substr( hash( 'sha256', $root ), 0, 24 );
	if ( $create && ! is_dir( $directory ) ) {
		@mkdir( $directory, 0700 );
	}
	return ! is_link( $directory ) && is_dir( $directory ) && 0 === ( fileperms( $directory ) & 0077 ) ? $directory : null;
}

function valid_path( string $path ): bool {
	return strlen( $path ) <= 512 && 1 === preg_match( '~\A/(?:[a-z0-9_-]+(?:/[a-z0-9_-]+)*/?)?\z~iD', $path );
}

function read_state( string $directory ): ?array {
	$raw = @file_get_contents( $directory . '/settings.json', false, null, 0, MAX_SETTINGS + 1 );
	if ( false === $raw || strlen( $raw ) > MAX_SETTINGS ) {
		return null;
	}
	$state = json_decode( $raw, true, 8 );
	if ( ! is_array( $state ) || ! isset( $state['origin'], $state['generation'], $state['ttl'], $state['paths'] ) ||
		! is_string( $state['origin'] ) || ! is_string( $state['generation'] ) ||
		! is_int( $state['ttl'] ) || $state['ttl'] < 15 || $state['ttl'] > MAX_TTL ||
		! is_array( $state['paths'] ) || count( $state['paths'] ) > MAX_PATHS ) {
		return null;
	}
	return $state;
}

function lock_cache( string $directory, callable $update ): bool {
	$file = $directory . '/.lock';
	$lock = is_link( $file ) ? false : @fopen( $file, 'c' );
	if ( false === $lock ) {
		return false;
	}
	try {
		return flock( $lock, LOCK_EX ) && $update();
	} finally {
		fclose( $lock );
	}
}

/** Write a complete file before readers can open it. Call while holding the cache lock. */
function replace_file( string $file, string ...$parts ): bool {
	$temporary = $file . '.tmp';
	$stream    = is_link( $temporary ) ? false : @fopen( $temporary, 'wb' );
	if ( false === $stream ) {
		return false;
	}
	$success = @chmod( $temporary, 0600 );
	foreach ( $parts as $part ) {
		$success = $success && strlen( $part ) === @fwrite( $stream, $part );
	}
	$success = fclose( $stream ) && $success && @rename( $temporary, $file );
	if ( ! $success ) {
		@unlink( $temporary );
	}
	return $success;
}

function save_state( string $directory, array $state ): bool {
	try {
		$state['generation'] = bin2hex( random_bytes( 16 ) );
	} catch ( \Exception $exception ) {
		return false;
	}
	$json = json_encode( $state, JSON_UNESCAPED_SLASHES );
	return false !== $json && replace_file( $directory . '/settings.json', $json );
}

function purge(): bool {
	$directory = cache_directory();
	if ( null === $directory || ! is_file( $directory . '/settings.json' ) ) {
		return true;
	}
	return lock_cache( $directory, static function () use ( $directory ): bool {
		$state = read_state( $directory );
		if ( null === $state || save_state( $directory, $state ) ) {
			return true;
		}
		// Stop serving hits if the new generation cannot be written (for example, a full disk).
		@unlink( $directory . '/settings.json' );
		return false;
	} );
}

function entry_path( string $directory, int $slot ): string {
	return $directory . '/' . $slot . '.cache';
}

function write_entry( array $request, array $headers, string $body ): string {
	if ( '' === $body ) {
		return 'html';
	}
	if ( strlen( $body ) > MAX_BODY ) {
		return 'body_size';
	}
	$directory = $request['directory'];
	$metadata  = json_encode( array(
		'generation' => $request['generation'],
		'expires'    => time() + $request['ttl'],
		'bytes'      => strlen( $body ),
		'headers'    => $headers,
	), JSON_UNESCAPED_SLASHES );
	if ( false === $metadata || strlen( $metadata ) >= MAX_METADATA ) {
		return 'write_failed';
	}
	$outcome = 'write_failed';
	$saved   = lock_cache( $directory, static function () use ( $directory, $request, $metadata, $body, &$outcome ): bool {
		$state = read_state( $directory );
		if ( null === $state || $state['generation'] !== $request['generation'] ) {
			// An edit or a settings change overtook this render.
			$outcome = 'invalidated';
			return false;
		}
		return replace_file( entry_path( $directory, $request['slot'] ), $metadata . "\n", $body );
	} );
	return $saved ? 'stored' : $outcome;
}
