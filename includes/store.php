<?php

namespace TADL\PageCache;

require_once __DIR__ . '/cache-policy.php';
require_once __DIR__ . '/entry-metadata.php';

const DEFAULT_TTL  = 120;
const MAX_TTL      = 300;
const MAX_PATHS    = 64;
const MAX_BODY     = 512 * 1024;
const MAX_METADATA = 12 * 1024;
const MAX_SETTINGS = 80 * 1024;

function cache_base_directory( ?string $requested_base = null ): ?string {
	$location = cache_storage_location( true, $requested_base );
	return null === $location ? null : dirname( $location['directory'] );
}

function cache_directory( bool $create = false, ?string $requested_base = null ): ?string {
	$location = cache_storage_location( $create, $requested_base );
	if ( null === $location ) {
		return null;
	}
	$directory = $location['directory'];
	if ( $location['exists'] ) {
		return $directory;
	}
	@mkdir( $directory, 0700 );
	clearstatcache();
	return private_cache_directory( @lstat( $directory ), $location['device'] ) ? $directory : null;
}

/** Find the earlier automatic location after an administrator configures an explicit base. */
function automatic_cache_directory(): ?string {
	$location = cache_storage_location( false, null, true );
	return $location['directory'] ?? null;
}

/** Find an existing site directory before choosing where a new one could be created. */
function cache_storage_location( bool $allow_new, ?string $requested_base, bool $automatic_only = false ): ?array {
	$root = realpath( ABSPATH );
	if ( false === $root || '/' === $root || '/' !== $root[0] ) {
		return null;
	}
	$document_root = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( $_SERVER['DOCUMENT_ROOT'] ) : false;
	$web_roots     = array_filter( array( $root, $document_root ) );
	$configured    = ! $automatic_only && defined( 'TADL_PAGE_CACHE_DIR' );
	$explicit      = $configured ? TADL_PAGE_CACHE_DIR : $requested_base;
	$automatic     = $automatic_only || ( ! $configured && null === $explicit );
	$device        = null;
	if ( $automatic ) {
		$device = @stat( $root )['dev'] ?? null;
		if ( null === $device ) {
			return null;
		}
		$bases = array( '/var/cache/wordpress' );
		for ( $parent = dirname( $root ); '/' !== $parent; $parent = dirname( $parent ) ) {
			$bases[] = $parent;
		}
		$bases[] = '/var/tmp';
	} elseif ( is_string( $explicit ) && '/' === substr( $explicit, 0, 1 ) && false === strpos( $explicit, "\0" ) ) {
		$bases = array( $explicit );
	} else {
		return null;
	}

	$name      = ( $automatic ? 'tadl-page-cache-' : 'site-' ) . substr( hash( 'sha256', $root ), 0, 24 );
	$available = null;
	foreach ( $bases as $base ) {
		$base = @realpath( $base );
		if ( false === $base || '/' === $base ) {
			continue;
		}
		foreach ( $web_roots as $web_root ) {
			if ( 0 === strpos( $base . '/', rtrim( $web_root, '/' ) . '/' ) ) {
				continue 2;
			}
		}
		$stat = @stat( $base );
		if ( false === $stat || 0040000 !== ( $stat['mode'] & 0170000 ) ) {
			continue;
		}
		if ( ( $automatic && $device !== $stat['dev'] ) || ( ! $configured && ( $stat['mode'] & 0022 ) && ! ( $stat['mode'] & 01000 ) ) ) {
			continue;
		}
		$directory = $base . '/' . $name;
		$child     = @lstat( $directory );
		if ( private_cache_directory( $child, $device ) ) {
			return array( 'directory' => $directory, 'device' => $device, 'exists' => true );
		}
		if ( false === $child && $allow_new && null === $available && is_writable( $base ) ) {
			$available = array( 'directory' => $directory, 'device' => $device, 'exists' => false );
		}
	}
	return $available;
}

/** lstat keeps symlinks from being accepted as private cache directories. */
function private_cache_directory( $stat, ?int $device ): bool {
	return false !== $stat && 0040700 === ( $stat['mode'] & 0170777 ) &&
		( null === $device || $device === $stat['dev'] ) &&
		( ! function_exists( 'posix_geteuid' ) || posix_geteuid() === $stat['uid'] );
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
	if ( ! is_array( $state ) || ! isset( $state['origin'], $state['generation'], $state['ttl'] ) ||
		! is_string( $state['origin'] ) || ! is_string( $state['generation'] ) ||
		! is_int( $state['ttl'] ) || $state['ttl'] < 15 || $state['ttl'] > MAX_TTL ) {
		return null;
	}
	$state += array( 'scope' => 'selected', 'excluded' => array(), 'root' => '/', 'cache_query' => false, 'query_names' => array() );
	$paths  = uses_hashed_entries( $state ) ? ( $state['selected_paths'] ?? null ) : ( $state['paths'] ?? null );
	if ( ! in_array( $state['scope'], array( 'all', 'selected' ), true ) || ! is_bool( $state['cache_query'] ) ||
		! is_string( $state['root'] ) || '/' !== substr( $state['root'], -1 ) || ! valid_path( $state['root'] ) ||
		! is_array( $paths ) || count( $paths ) > MAX_PATHS || ! is_array( $state['excluded'] ) || count( $state['excluded'] ) > MAX_PATHS ||
		! is_array( $state['query_names'] ) || count( $state['query_names'] ) > MAX_QUERY_NAMES ) {
		return null;
	}
	// An older runtime with this store in PHP's opcode cache must not look up hashed slots by list position.
	if ( uses_hashed_entries( $state ) ) {
		$state['paths'] = array();
	} else {
		unset( $state['selected_paths'] );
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
	return persist_state( $directory, $state );
}

/** Older stores reject advanced state because it has no legacy path list on disk. */
function persist_state( string $directory, array $state ): bool {
	if ( uses_hashed_entries( $state ) ) {
		$state['selected_paths'] = configured_paths( $state );
		unset( $state['paths'] );
	} else {
		unset( $state['selected_paths'] );
	}
	$json = json_encode( $state, JSON_UNESCAPED_SLASHES );
	return false !== $json && strlen( $json ) <= MAX_SETTINGS && replace_file( $directory . '/settings.json', $json );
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

/** Exclude one path without invalidating the other stored pages. */
function exclude_cached_path( string $path ): string {
	$directory = cache_directory();
	if ( null === $directory || ! public_path( $path ) ) {
		return 'error';
	}
	$notice = 'error';
	lock_cache( $directory, static function () use ( $directory, $path, &$notice ): bool {
		$state = read_state( $directory );
		if ( null === $state || 'all' !== $state['scope'] || 0 !== strpos( $path, $state['root'] ) ) {
			return false;
		}
		if ( in_array( $path, $state['excluded'], true ) ) {
			$notice = 'excluded';
			return true;
		}
		if ( count( $state['excluded'] ) >= MAX_PATHS ) {
			$notice = 'exclusion_limit';
			return false;
		}
		$state['excluded'][] = $path;
		if ( ! persist_state( $directory, $state ) ) {
			return false;
		}
		for ( $slot = 0; $slot < MAX_PATHS; ++$slot ) {
			$file     = entry_path( $directory, $slot );
			$metadata = stored_entry_metadata( $file );
			if ( $path === ( $metadata['path'] ?? null ) ) {
				@unlink( $file );
			}
		}
		$notice = 'excluded';
		return true;
	} );
	return $notice;
}

function stored_entry_metadata( string $file ): ?array {
	$stream = @fopen( $file, 'rb' );
	if ( false === $stream ) {
		return null;
	}
	try {
		return read_entry_metadata( $stream );
	} finally {
		fclose( $stream );
	}
}

/** Reuse an existing key or take the first free slot, then replace the entry expiring first. */
function replacement_slot( array $request ): int {
	$available     = null;
	$oldest        = $request['slots'][0];
	$oldest_expiry = PHP_INT_MAX;
	foreach ( $request['slots'] as $slot ) {
		$metadata = stored_entry_metadata( entry_path( $request['directory'], $slot ) );
		if ( null === $metadata || $request['generation'] !== $metadata['generation'] ) {
			$available = $available ?? $slot;
			continue;
		}
		if ( $request['key'] === ( $metadata['key'] ?? null ) ) {
			return $slot;
		}
		if ( $metadata['expires'] < $oldest_expiry ) {
			$oldest        = $slot;
			$oldest_expiry = $metadata['expires'];
		}
	}
	return $available ?? $oldest;
}

function write_entry( array $request, array $headers, string $body ): string {
	if ( '' === $body ) {
		return 'html';
	}
	if ( strlen( $body ) > MAX_BODY ) {
		return 'body_size';
	}
	$now     = time();
	$expires = min( $now + $request['ttl'], $request['expires_by'] ?? PHP_INT_MAX );
	if ( $expires <= $now ) {
		return 'page_token';
	}
	$directory = $request['directory'];
	$metadata  = array(
		'generation' => $request['generation'],
		'expires'    => $expires,
		'bytes'      => strlen( $body ),
		'headers'    => $headers,
	);
	if ( isset( $request['mailchimp_timestamp'] ) ) {
		// Older readers cannot refresh this field, so make the entry unreadable to them.
		unset( $metadata['headers'] );
		$metadata['response_headers']    = $headers;
		$metadata['mailchimp_timestamp'] = $request['mailchimp_timestamp'];
	}
	$keyed     = isset( $request['key'] );
	if ( $keyed ) {
		$metadata += array( 'key' => $request['key'], 'path' => $request['path'], 'has_query' => '' !== $request['query'] );
	}
	$metadata = json_encode( $metadata, JSON_UNESCAPED_SLASHES );
	if ( false === $metadata || strlen( $metadata ) >= MAX_METADATA ) {
		return 'write_failed';
	}
	$outcome = 'write_failed';
	$saved   = lock_cache( $directory, static function () use ( $directory, $request, $keyed, $metadata, $body, &$outcome ): bool {
		$state = read_state( $directory );
		if ( null === $state || $state['generation'] !== $request['generation'] ) {
			// An edit or a settings change overtook this render.
			$outcome = 'invalidated';
			return false;
		}
		if ( 'all' === $state['scope'] && in_array( $request['path'], $state['excluded'], true ) ) {
			// A Contents action can exclude this path without rotating the site's generation.
			$outcome = 'excluded';
			return false;
		}
		$slot = $keyed ? replacement_slot( $request ) : $request['slot'];
		return replace_file( entry_path( $directory, $slot ), $metadata . "\n", $body );
	} );
	return $saved ? 'stored' : $outcome;
}
