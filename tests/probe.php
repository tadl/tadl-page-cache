<?php

use function TADL\PageCache\begin_probe;
use function TADL\PageCache\cache_directory;
use function TADL\PageCache\end_probe;
use function TADL\PageCache\probe_context;
use function TADL\PageCache\read_probe_result;
use function TADL\PageCache\report_probe;
use function TADL\PageCache\with_probe_lock;

require __DIR__ . '/../includes/store.php';
require __DIR__ . '/../includes/probe.php';

function check_probe( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

$fixture = sys_get_temp_dir() . '/tadl-cache-probe-' . bin2hex( random_bytes( 12 ) );
mkdir( $fixture, 0700 );
mkdir( $fixture . '/wordpress' );
mkdir( $fixture . '/cache' );
define( 'ABSPATH', $fixture . '/wordpress/' );
define( 'TADL_PAGE_CACHE_DIR', $fixture . '/cache' );

try {
	$directory = cache_directory( true );
	check_probe( is_string( $directory ), 'The private cache directory should be created.' );
	$_SERVER = array( 'HTTPS' => 'on', 'HTTP_HOST' => 'example.org', 'REQUEST_URI' => '/books/', 'DOCUMENT_ROOT' => ABSPATH );
	check_probe( null === probe_context(), 'Ordinary requests must remain outside diagnostics.' );
	$result = with_probe_lock( $directory, static function () use ( $directory ): array {
		check_probe( null === with_probe_lock( $directory, static function (): array { return array(); } ), 'A simultaneous tester should not block or run.' );
		$token = begin_probe( $directory, 'https://example.org', '/books/' );
		check_probe( is_string( $token ), 'A test should issue a ticket.' );
		$_SERVER['HTTP_X_TADL_PAGE_CACHE_PROBE'] = str_repeat( '0', 32 );
		check_probe( null === probe_context(), 'A matching request with the wrong ticket cannot report.' );
		$_SERVER['HTTP_X_TADL_PAGE_CACHE_PROBE'] = $token;
		$_SERVER['REQUEST_URI']                   = '/other/';
		check_probe( null === probe_context(), 'The ticket must apply only to its selected path.' );
		$_SERVER['REQUEST_URI'] = '/books/';
		$_SERVER['HTTP_HOST']   = 'other.example.org';
		check_probe( null === probe_context(), 'The ticket must apply only to its canonical origin.' );
		$_SERVER['HTTP_HOST'] = 'example.org';
		$context              = probe_context();
		check_probe( is_array( $context ), 'The intended request should be identified.' );
		report_probe( $context, 'response_header', 'x-example-header' );
		check_probe( array( 'code' => 'response_header', 'detail' => 'x-example-header' ) === read_probe_result( $directory, $token ), 'The tester should read the reason and header name.' );
		report_probe( $context, 'response_header', 'x-example-header: synthetic value' );
		check_probe( '' === read_probe_result( $directory, $token )['detail'], 'A header value must never be written to diagnostics.' );

		$new = begin_probe( $directory, 'https://example.org', '/books/' );
		check_probe( is_string( $new ) && $new !== $token, 'Each request should use a distinct ticket.' );
		report_probe( $context, 'hit' );
		end_probe( $directory, $token );
		check_probe( null === read_probe_result( $directory, $new ), 'A late report must not modify a subsequent test.' );
		$_SERVER['HTTP_X_TADL_PAGE_CACHE_PROBE'] = $new;
		check_probe( is_array( probe_context() ), 'The new test ticket should still exist.' );
		end_probe( $directory, $new );
		check_probe( null === probe_context(), 'Finishing the test should remove the ticket.' );

		$variant = begin_probe( $directory, 'https://example.org', '/books/?view=synthetic-value' );
		$_SERVER['HTTP_X_TADL_PAGE_CACHE_PROBE'] = $variant;
		$_SERVER['REQUEST_URI'] = '/books/?view=other-value';
		check_probe( null === probe_context(), 'A ticket must not match a different query variant.' );
		$_SERVER['REQUEST_URI'] = '/books/?view=synthetic-value';
		check_probe( is_array( probe_context() ), 'The exact query variant should match its ticket.' );
		check_probe( false === strpos( file_get_contents( $directory . '/.cache-test.json' ), 'synthetic-value' ), 'Query values must not appear in the diagnostic file.' );
		end_probe( $directory, $variant );
		return array( 'passed' => true );
	} );
	check_probe( array( 'passed' => true ) === $result, 'The test should complete successfully.' );
} finally {
	if ( is_string( $directory ?? null ) ) {
		foreach ( array( '.lock', '.cache-test.lock', '.cache-test.json', '.cache-test.json.tmp' ) as $file ) {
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

echo "Cache probe protocol checks passed.\n";
