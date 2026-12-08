<?php

use function TADL\PageCache\cache_contents;
use function TADL\PageCache\entry_path;
use function TADL\PageCache\read_entry_metadata;

require __DIR__ . '/../includes/runtime.php';
require __DIR__ . '/../includes/contents.php';

function check_contents( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

$directory = sys_get_temp_dir() . '/tadl-page-cache-contents-' . bin2hex( random_bytes( 8 ) );
mkdir( $directory, 0700 );
$fixtures = array();
$body     = '<!doctype html><p>Synthetic cache entry.</p>';
$state    = array(
	'generation' => 'current',
	'paths'      => array( '/', '/expired/', '/remapped/', '/missing/', '/truncated/', '/private/' ),
);

try {
	foreach ( array( 0, 1, 2, 4, 5, 6 ) as $slot ) {
		$file       = entry_path( $directory, $slot );
		$fixtures[] = $file;
		$headers    = array( 'Content-Type: text/html' );
		if ( 5 === $slot ) {
			$headers[] = 'Set-Cookie: test=synthetic';
		}
		$metadata = json_encode( array(
			'generation' => in_array( $slot, array( 2, 6 ), true ) ? 'old' : 'current',
			'expires'    => time() + ( 1 === $slot ? -60 : 60 ),
			'bytes'      => strlen( $body ),
			'headers'    => $headers,
		) );
		file_put_contents( $file, $metadata . "\n" . ( 4 === $slot ? substr( $body, 0, -1 ) : $body ) );
	}

	$stream   = fopen( entry_path( $directory, 0 ), 'rb' );
	$metadata = read_entry_metadata( $stream );
	check_contents( strlen( $body ) === $metadata['bytes'], 'Valid entry metadata was not recognized.' );
	check_contents( $body === stream_get_contents( $stream ), 'Reading metadata must leave the body available to the serving path.' );
	fclose( $stream );

	$contents = cache_contents( $directory, $state );
	check_contents( 1 === $contents['cached'], 'Only unexpired entries in the current generation count as cached.' );
	check_contents( array_sum( array_map( 'filesize', $fixtures ) ) === $contents['bytes'], 'Disk use includes stale and invalid files.' );
	check_contents( $state['paths'] === array_column( $contents['entries'], 'path' ), 'Only configured paths are displayed.' );
	check_contents( array( 'cached', 'expired', 'empty', 'empty', 'empty', 'empty' ) === array_column( $contents['entries'], 'status' ), 'An old generation, missing or truncated file, or private header was marked as cached.' );
	check_contents( null === $contents['entries'][2]['bytes'] && null === $contents['entries'][2]['expires'], 'A remapped path must not inherit an earlier generation’s metadata.' );
	check_contents( array( 'path', 'status', 'mtime', 'expires', 'bytes' ) === array_keys( $contents['entries'][0] ), 'Contents must not expose the stored response headers or body.' );
	printf( "Cache contents checks passed.\n" );
} finally {
	foreach ( $fixtures as $file ) {
		unlink( $file );
	}
	rmdir( $directory );
}
