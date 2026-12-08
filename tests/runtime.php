<?php

use function TADL\PageCache\begin_probe;
use function TADL\PageCache\bootstrap_cache;
use function TADL\PageCache\cache_directory;
use function TADL\PageCache\eligible_html;
use function TADL\PageCache\end_probe;
use function TADL\PageCache\entry_path;
use function TADL\PageCache\lock_cache;
use function TADL\PageCache\purge;
use function TADL\PageCache\read_probe_result;
use function TADL\PageCache\read_state;
use function TADL\PageCache\replayable_headers;
use function TADL\PageCache\request_to_cache;
use function TADL\PageCache\save_state;
use function TADL\PageCache\write_entry;

function check( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

function is_multisite(): bool {
	return false;
}

$fixture = sys_get_temp_dir() . '/tadl-page-cache-' . bin2hex( random_bytes( 12 ) );
mkdir( $fixture, 0700 );
mkdir( $fixture . '/wordpress' );
mkdir( $fixture . '/cache' );
define( 'ABSPATH', $fixture . '/wordpress/' );
define( 'TADL_PAGE_CACHE_DIR', $fixture . '/cache' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
require __DIR__ . '/../includes/runtime.php';

try {
	$server = array(
		'DOCUMENT_ROOT'   => ABSPATH,
		'HTTPS'           => 'on',
		'HTTP_HOST'       => 'example.org',
		'REQUEST_METHOD'  => 'GET',
		'REQUEST_URI'     => '/books/',
		'QUERY_STRING'    => '',
		'HTTP_ACCEPT'     => 'text/html,application/xhtml+xml,*/*;q=0.8',
	);
	$_SERVER = $server;
	$_COOKIE = array();
	check( null === request_to_cache(), 'A cache with no settings must remain disabled.' );
	$directory = cache_directory( true );
	check( is_string( $directory ), 'The private site directory should be created.' );
	check( lock_cache( $directory, static function () use ( $directory ): bool {
		return save_state( $directory, array( 'origin' => 'https://example.org', 'paths' => array( '/books/', '/about/' ), 'ttl' => 120 ) );
	} ), 'The initial generation should be written.' );
	$request = request_to_cache();
	check( 0 === $request['slot'], 'Only the matching configured slot should be selected.' );
	$_SERVER = array_replace( $server, array( 'HTTP_AUTHORIZATION' => '', 'REDIRECT_HTTP_AUTHORIZATION' => '' ) );
	check( 0 === request_to_cache()['slot'], 'Empty Apache Authorization variables must allow anonymous caching.' );
	$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer synthetic-test-value';
	check( null === request_to_cache(), 'Forwarded credentials must bypass the cache.' );

	$token = begin_probe( $directory, 'https://example.org', '/books/' );
	check( is_string( $token ), 'A tester ticket should be written.' );
	check( null === bootstrap_cache(), 'The non-test request still bypasses the cache.' );
	check( null === read_probe_result( $directory, $token ), 'Normal traffic must not produce diagnostics.' );
	$_SERVER['HTTP_X_TADL_PAGE_CACHE_PROBE'] = $token;
	check( null === bootstrap_cache(), 'A tester ticket does not override bypass checks.' );
	check( array( 'code' => 'request_header', 'detail' => 'authorization' ) === read_probe_result( $directory, $token ), 'Report the header name, never the credential.' );
	end_probe( $directory, $token );

	foreach ( array(
		'REQUEST_METHOD'       => 'POST',
		'REQUEST_URI'          => '/books',
		'QUERY_STRING'         => 's=library',
		'HTTP_COOKIE'          => 'example=1',
		'HTTP_AUTHORIZATION'   => 'Basic synthetic-test-value',
		'HTTP_CACHE_CONTROL'   => 'no-cache',
		'HTTP_X_WP_NONCE'       => 'synthetic-test-value',
		'HTTP_RANGE'            => 'bytes=0-100',
		'HTTP_IF_NONE_MATCH'    => 'example',
		'HTTP_HOST'             => 'staging.example.org',
		'HTTP_ACCEPT'           => 'application/json',
		'HTTP_FORWARDED'        => 'proto=https',
		'HTTPS'                => 'off',
	) as $header => $value ) {
		$_SERVER = array_replace( $server, array( $header => $value ) );
		check( null === request_to_cache(), $header . ' must bypass the cache.' );
	}
	$_SERVER = $server;
	$_COOKIE = array( 'wordpress_logged_in_example' => 'synthetic' );
	check( null === request_to_cache(), 'WordPress cookies must bypass the cache.' );
	$_COOKIE = array();

	$html = array( 'Content-Type: text/html; charset=UTF-8' );
	check( $html === replayable_headers( $html ), 'HTML should be cacheable.' );
	foreach ( array( 'Set-Cookie: session=example', 'Vary: Cookie', 'Cache-Control: no-store', 'Cache-Control: private', 'Content-Encoding: gzip', 'Location: /other/', 'Content-Security-Policy: script-src \'nonce-example\'' ) as $header ) {
		check( null === replayable_headers( array_merge( $html, array( $header ) ) ), $header . ' must prevent caching.' );
	}
	$public_headers = array_merge( $html, array( 'Vary: Accept-Encoding', 'X-Frame-Options: SAMEORIGIN' ) );
	check( $public_headers === replayable_headers( $public_headers ), 'Compatible variants and security headers should be retained.' );
	$calendar_headers = array_merge( $public_headers, array(
		'X-TEC-API-VERSION: v1',
		'X-TEC-API-ROOT: https://example.org/wp-json/tribe/events/v1/',
		'X-TEC-API-ORIGIN: https://example.org',
	) );
	check( $calendar_headers === replayable_headers( $calendar_headers ), 'The Events Calendar discovery headers should be retained.' );
	check( null === replayable_headers( array_merge( $calendar_headers, array( 'Vary: Origin' ) ) ), 'Origin-specific responses must bypass the cache.' );
	check( null === replayable_headers( array_merge( $calendar_headers, array( 'X-Example-Unsafe: synthetic-test-value' ) ), true, false, $reason ), 'Unexpected headers must bypass the cache.' );
	check( array( 'code' => 'response_header', 'detail' => 'x-example-unsafe' ) === $reason, 'Report an unexpected header by name only.' );
	check( $public_headers === replayable_headers( array_merge( $public_headers, array( 'Content-Encoding: gzip' ) ), true, true ), 'PHP compression must not prevent storing decoded HTML.' );
	check( eligible_html( '<!DOCTYPE html><form role="search" method="get" action="/"></form>' ), 'Ordinary GET site search is allowed.' );
	check( eligible_html( '<!DOCTYPE html><style>input[type=password]{font:inherit}</style><p>Public page</p>' ), 'Theme CSS for password inputs must not block public pages.' );
	check( ! eligible_html( '<!DOCTYPE html><input name="secret" type=password>' ), 'Password input markup must bypass caching.' );
	check( ! eligible_html( '<!DOCTYPE html><form method="post" action="/"></form>', $reason ) && 'page_form' === $reason['code'], 'Report that a POST form prevents caching.' );
	check( ! eligible_html( '<!DOCTYPE html><script>window.value={"nonce":"example"};</script>', $reason ) && array( 'code' => 'page_token' ) === $reason, 'Report that a security token is present without retaining its value.' );
	check( ! eligible_html( '{"value":"json"}' ), 'Non-HTML bodies must bypass caching.' );

	$body = '<!doctype html><title>Library</title>';
	$file = entry_path( $directory, $request['slot'] );
	check( 'stored' === write_entry( $request, $html, $body ), 'A successful write should report that the page was stored.' );
	$original = file_get_contents( $file );
	check( false !== strpos( $original, $body ), 'Rendered HTML should be stored as data.' );
	check( purge(), 'Purging should rotate the cache generation.' );
	check( read_state( $directory )['generation'] !== $request['generation'], 'The old entry must be invalidated.' );
	$updated = request_to_cache();
	write_entry( $updated, $html, $body . 'updated' );
	$latest = file_get_contents( $file );
	check( 'invalidated' === write_entry( $request, $html, $body . 'stale' ), 'A write from before a purge should report invalidation.' );
	check( $latest === file_get_contents( $file ), 'A render from before a purge must never replace a current entry.' );
	check( null !== request_to_cache(), 'The cache should remain enabled after a successful purge.' );
} finally {
	if ( is_string( $directory ?? null ) ) {
		foreach ( array( '.lock', '.cache-test.json', 'settings.json', '0.cache' ) as $file ) {
			if ( is_file( $directory . '/' . $file ) ) {
				unlink( $directory . '/' . $file );
			}
		}
		rmdir( $directory );
	}
	rmdir( $fixture . '/cache' );
	rmdir( $fixture . '/wordpress' );
	rmdir( $fixture );
}

echo "Page cache runtime checks passed.\n";
