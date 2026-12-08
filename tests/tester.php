<?php

use function TADL\PageCache\cache_directory;
use function TADL\PageCache\describe_cache_test_response;
use function TADL\PageCache\lock_cache;
use function TADL\PageCache\probe_context;
use function TADL\PageCache\report_probe;
use function TADL\PageCache\save_state;
use function TADL\PageCache\test_cache_path;

function check( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

function __( $text, $domain ): string {
	return $text;
}

function add_action( ...$args ): void {}

function is_multisite(): bool {
	return false;
}

function get_option( string $name ): string {
	check( 'home' === $name, 'Only the configured home URL is needed.' );
	return 'https://example.org:8443/library';
}

function wp_parse_url( string $url ) {
	return parse_url( $url );
}

function is_wp_error( $response ): bool {
	return $response instanceof RuntimeException;
}

function wp_remote_retrieve_response_code( array $response ): int {
	return $response['status'];
}

function wp_remote_retrieve_header( array $response, string $header ): string {
	return $response['headers'][ $header ] ?? '';
}

function wp_safe_remote_get( string $url, array $args ) {
	check( 'https://example.org:8443/library/about/' === $url, 'The tester must keep the canonical origin, port, and site subdirectory.' );
	check( 0 === $args['redirection'], 'A redirect must never cause another request.' );
	check( array() === $args['cookies'] && ! isset( $args['headers']['Cookie'] ) && ! isset( $args['headers']['Authorization'] ), 'Requests must be anonymous.' );
	check( true === $args['sslverify'] && 5 === $args['timeout'], 'TLS and bounded requests must remain enabled.' );
	check( 512 * 1024 + 1 === $args['limit_response_size'], 'Response reads must be bounded.' );
	$token = $args['headers']['X-TADL-Page-Cache-Probe'];
	check( ! in_array( $token, $GLOBALS['sent_tokens'], true ), 'Each request must use a fresh ticket.' );
	$GLOBALS['sent_tokens'][] = $token;

	$_SERVER['HTTP_X_TADL_PAGE_CACHE_PROBE'] = $token;
	$probe = probe_context();
	check( null !== $probe, 'Only the real, matching probe can report a result.' );
	report_probe( $probe, 1 === count( $GLOBALS['sent_tokens'] ) ? 'stored' : 'hit' );
	return array( 'status' => 200 );
}

$fixture = sys_get_temp_dir() . '/tadl-cache-tester-' . bin2hex( random_bytes( 12 ) );
mkdir( $fixture, 0700 );
mkdir( $fixture . '/wordpress' );
mkdir( $fixture . '/wordpress/wp-content' );
mkdir( $fixture . '/cache' );
define( 'ABSPATH', $fixture . '/wordpress/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'WP_CACHE', true );
define( 'TADL_PAGE_CACHE_DIR', $fixture . '/cache' );
require __DIR__ . '/../includes/runtime.php';
require __DIR__ . '/../includes/admin.php';

$directory = cache_directory( true );
try {
	check( is_string( $directory ), 'Use a private cache directory.' );
	copy( __DIR__ . '/../includes/advanced-cache.php', WP_CONTENT_DIR . '/advanced-cache.php' );
	check( lock_cache( $directory, static function () use ( $directory ): bool {
		return save_state( $directory, array(
			'origin' => 'https://example.org:8443',
			'paths'  => array( '/library/about/' ),
			'ttl'    => 120,
		) );
	} ), 'The test requires an active cache.' );
	$_SERVER = array(
		'DOCUMENT_ROOT'   => ABSPATH,
		'HTTPS'           => 'on',
		'HTTP_HOST'       => 'example.org:8443',
		'REQUEST_URI'     => '/library/about/',
		'REQUEST_METHOD'  => 'GET',
	);
	$GLOBALS['sent_tokens'] = array();
	foreach ( array( 'https://example.net/', '//example.net/', '/library/about/?different=1', '/library/wp-json/', '/library/other/' ) as $path ) {
		check( isset( test_cache_path( $path )['message'] ), 'Invalid, reserved, and unselected paths must be rejected.' );
	}
	check( array() === $GLOBALS['sent_tokens'], 'Rejected paths must not reach the HTTP transport.' );
	$test = test_cache_path( '/library/about/' );
	check( array( 'Stored', 'Hit' ) === array_column( $test['requests'], 'label' ), 'A test must report the two anonymous outcomes in order.' );
	check( null === probe_context(), 'The diagnostic ticket should be removed after the test.' );

	$unsafe = describe_cache_test_response( array( 'status' => 200 ), array( 'code' => 'response_header', 'detail' => "Cookie: synthetic-value" ) );
	check( 'Skipped' === $unsafe['label'] && false === strpos( $unsafe['message'], 'synthetic-value' ), 'The tester must not expose header values.' );
	$unknown = describe_cache_test_response( array( 'status' => 200, 'headers' => array( 'x-tadl-page-cache' => 'MISS' ) ), null );
	check( 'Inconclusive' === $unknown['label'], 'A MISS header alone does not reveal a bypass reason.' );
	$redirect = describe_cache_test_response( array( 'status' => 301 ), null );
	check( false !== strpos( $redirect['message'], 'canonical path' ), 'Redirect responses should tell the operator how to fix the path.' );
	$failed = describe_cache_test_response( new RuntimeException( 'synthetic internal transport detail' ), null );
	check( 'Unavailable' === $failed['label'] && false === strpos( $failed['message'], 'synthetic internal' ), 'Raw HTTP library errors must not be displayed.' );
} finally {
	if ( is_string( $directory ) ) {
		foreach ( array( '.lock', '.cache-test.lock', '.cache-test.json', 'settings.json' ) as $name ) {
			$file = $directory . '/' . $name;
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		rmdir( $directory );
	}
	if ( is_file( WP_CONTENT_DIR . '/advanced-cache.php' ) ) {
		unlink( WP_CONTENT_DIR . '/advanced-cache.php' );
	}
	rmdir( WP_CONTENT_DIR );
	rmdir( ABSPATH );
	rmdir( TADL_PAGE_CACHE_DIR );
	rmdir( $fixture );
}

echo "Cache tester checks passed.\n";
