<?php

namespace TADL\PageCache;

const PROBE_FILE = '/.cache-test.json';

function probe_target_key( string $uri ): string {
	return hash( 'sha256', $uri );
}

function request_origin(): string {
	$secure = isset( $_SERVER['HTTPS'] ) ? in_array( strtolower( (string) $_SERVER['HTTPS'] ), array( 'on', '1' ), true ) : ( 443 === (int) ( $_SERVER['SERVER_PORT'] ?? 0 ) );
	return ( $secure ? 'https://' : 'http://' ) . strtolower( $_SERVER['HTTP_HOST'] ?? '' );
}

/** Let only one tester make loopback requests at a time. Cache reads and writes use a separate lock. */
function with_probe_lock( string $directory, callable $action ): ?array {
	$file = $directory . '/.cache-test.lock';
	$lock = is_link( $file ) ? false : @fopen( $file, 'c' );
	if ( false === $lock ) {
		return null;
	}
	try {
		return flock( $lock, LOCK_EX | LOCK_NB ) ? $action() : null;
	} finally {
		fclose( $lock );
	}
}

function read_probe( string $directory ): ?array {
	$file = $directory . PROBE_FILE;
	$raw  = is_link( $file ) ? false : @file_get_contents( $file, false, null, 0, 2049 );
	if ( false === $raw || strlen( $raw ) > 2048 ) {
		return null;
	}
	$probe = json_decode( $raw, true, 4 );
	return is_array( $probe ) && is_string( $probe['token'] ?? null ) && is_int( $probe['expires'] ?? null ) &&
		is_string( $probe['origin'] ?? null ) && is_string( $probe['target'] ?? null ) ? $probe : null;
}

function begin_probe( string $directory, string $origin, string $path ): ?string {
	try {
		$token = bin2hex( random_bytes( 16 ) );
	} catch ( \Exception $exception ) {
		return null;
	}
	$json = json_encode( array(
		'token'   => $token,
		'expires' => time() + 30,
		'origin'  => $origin,
		'target'  => probe_target_key( $path ),
	), JSON_UNESCAPED_SLASHES );
	if ( false === $json || strlen( $json ) > 1536 ) {
		return null;
	}
	return lock_cache( $directory, static function () use ( $directory, $json ): bool {
		return replace_file( $directory . PROBE_FILE, $json );
	} ) ? $token : null;
}

/** A test header affects diagnostics only when it matches an active, path-bound ticket. */
function probe_context(): ?array {
	$token = $_SERVER['HTTP_X_TADL_PAGE_CACHE_PROBE'] ?? null;
	if ( ! is_string( $token ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $token ) ) {
		return null;
	}
	$directory = cache_directory();
	$probe     = null === $directory ? null : read_probe( $directory );
	if ( null === $probe || ! hash_equals( $probe['token'], $token ) || $probe['expires'] <= time() ||
		$probe['origin'] !== request_origin() || ! hash_equals( $probe['target'], probe_target_key( $_SERVER['REQUEST_URI'] ?? '' ) ) ) {
		return null;
	}
	return array( 'directory' => $directory, 'token' => $token );
}

function report_probe( ?array $probe, string $code, string $detail = '' ): void {
	if ( null === $probe ) {
		return;
	}
	$detail    = preg_match( '/\A[a-zA-Z0-9_-]{1,64}\z/', $detail ) ? $detail : '';
	$directory = $probe['directory'];
	lock_cache( $directory, static function () use ( $directory, $probe, $code, $detail ): bool {
		$current = read_probe( $directory );
		if ( null === $current || $current['expires'] <= time() || ! hash_equals( $current['token'], $probe['token'] ) ) {
			return false;
		}
		$current['result'] = array( 'code' => $code, 'detail' => $detail );
		$json              = json_encode( $current, JSON_UNESCAPED_SLASHES );
		return false !== $json && replace_file( $directory . PROBE_FILE, $json );
	} );
}

function read_probe_result( string $directory, string $token ): ?array {
	$probe = read_probe( $directory );
	return null !== $probe && hash_equals( $probe['token'], $token ) &&
		is_string( $probe['result']['code'] ?? null ) && is_string( $probe['result']['detail'] ?? null ) ? $probe['result'] : null;
}

function end_probe( string $directory, string $token ): void {
	lock_cache( $directory, static function () use ( $directory, $token ): bool {
		$probe = read_probe( $directory );
		return null !== $probe && hash_equals( $probe['token'], $token ) && @unlink( $directory . PROBE_FILE );
	} );
}
