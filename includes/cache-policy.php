<?php

namespace TADL\PageCache;

const MAX_QUERY_NAMES = 16;
const MAX_QUERY_BYTES = 512;
const MAX_REQUEST_URI = 1025;

function configured_paths( array $state ): array {
	return $state['selected_paths'] ?? $state['paths'] ?? array();
}

function uses_hashed_entries( array $state ): bool {
	return 'all' === ( $state['scope'] ?? 'selected' ) || true === ( $state['cache_query'] ?? false );
}

function public_query_name( string $name ): bool {
	return 1 === preg_match( '/\A[A-Za-z][A-Za-z0-9_-]{0,39}\z/', $name ) &&
		! in_array( strtolower( $name ), array( 's', 'rest_route', 'embed', 'feed', 'tb', 'add-to-cart', 'doing_wp_cron', 'wc-ajax', 'redirect_to', 'phpsessid', 'sid', 'tvn1', 'tvn2' ), true ) &&
		! preg_match( '/(?:preview|customiz|nonce|password|session|token|secret)|(?:^|[-_])(?:auth|key|code|pwd|login|logout|action|signature|verify|reset)(?:[-_]|$)/i', $name );
}

/** Keep the encoded query intact and accept only explicitly approved, unambiguous pairs. */
function approved_query( string $query, array $names ): bool {
	if ( strlen( $query ) > MAX_QUERY_BYTES || substr_count( $query, '&' ) >= 8 ) {
		return false;
	}
	$seen = array();
	foreach ( explode( '&', $query ) as $pair ) {
		list( $name, $value ) = array_pad( explode( '=', $pair, 2 ), 2, null );
		if ( null === $value || ! public_query_name( $name ) || ! in_array( $name, $names, true ) || isset( $seen[ strtolower( $name ) ] ) ||
			! preg_match( '/\A(?:[a-zA-Z0-9_.~+\-]|%[a-fA-F0-9]{2})*\z/', $value ) || preg_match( '/[\x00-\x1f\x7f]/', rawurldecode( $value ) ) ) {
			return false;
		}
		$seen[ strtolower( $name ) ] = true;
	}
	return true;
}

/** Four entries share each hash bucket, with a fixed total number of files. */
function cache_slots( string $key ): array {
	$first = ( hexdec( substr( $key, 0, 2 ) ) % intdiv( MAX_PATHS, 4 ) ) * 4;
	return range( $first, $first + 3 );
}

function cache_request_target( string $uri, array $state, ?array &$reason = null ): ?array {
	$reason = array( 'code' => 'path' );
	if ( strlen( $uri ) > MAX_REQUEST_URI ) {
		return null;
	}
	$parts = explode( '?', $uri, 2 );
	$path  = $parts[0];
	$query = $parts[1] ?? '';
	if ( ! public_path( $path ) || 0 !== strpos( $path, $state['root'] ?? '/' ) || ( isset( $parts[1] ) && '' === $query ) ) {
		return null;
	}
	if ( '' !== $query ) {
		if ( ! ( $state['cache_query'] ?? false ) ) {
			$reason = array( 'code' => 'query' );
			return null;
		}
		if ( ! approved_query( $query, $state['query_names'] ?? array() ) ) {
			$reason = array( 'code' => 'query_unapproved' );
			return null;
		}
	}
	$slot = null;
	if ( 'all' === ( $state['scope'] ?? 'selected' ) ) {
		if ( in_array( $path, $state['excluded'] ?? array(), true ) ) {
			$reason = array( 'code' => 'excluded' );
			return null;
		}
	} else {
		$slot = array_search( $path, configured_paths( $state ), true );
		if ( ! is_int( $slot ) || $slot < 0 || $slot >= MAX_PATHS ) {
			$reason = array( 'code' => 'not_selected' );
			return null;
		}
	}
	$key    = uses_hashed_entries( $state ) ? hash( 'sha256', $uri ) : null;
	$reason = null;
	return array( 'path' => $path, 'query' => $query, 'key' => $key, 'slots' => null === $key ? array( $slot ) : cache_slots( $key ) );
}
