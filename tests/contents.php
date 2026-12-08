<?php

use function TADL\PageCache\cache_contents;
use function TADL\PageCache\cache_request_target;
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

	$wide_state = array(
		'generation'  => 'keyed',
		'scope'       => 'all',
		'root'        => '/',
		'paths'       => array(),
		'cache_query' => true,
		'query_names' => array( 'facet' ),
		'excluded'    => array( '/excluded/' ),
	);
	$used_slots = array();
	$write_keyed = static function ( string $uri, int $lifetime ) use ( $wide_state, $directory, $body, &$used_slots, &$fixtures ): void {
		$target = cache_request_target( $uri, array_replace( $wide_state, array( 'excluded' => array() ) ) );
		check_contents( null !== $target, 'The keyed test target must resolve to permitted slots.' );
		$unused = array_diff( $target['slots'], $used_slots );
		check_contents( ! empty( $unused ), 'The keyed test target must have a free slot.' );
		$slot         = reset( $unused );
		$used_slots[] = $slot;
		$file         = entry_path( $directory, $slot );
		$fixtures[]   = $file;
		$metadata     = json_encode( array(
			'generation' => $wide_state['generation'],
			'expires'    => time() + $lifetime,
			'bytes'      => strlen( $body ),
			'headers'    => array( 'Content-Type: text/html' ),
			'key'        => $target['key'],
			'path'       => $target['path'],
			'has_query'  => '' !== $target['query'],
		) );
		file_put_contents( $file, $metadata . "\n" . $body );
	};
	$write_keyed( '/hours/', 60 );
	$write_keyed( '/archived/', -60 );
	$write_keyed( '/hours/?facet=fixture-value-one', 60 );
	$write_keyed( '/hours/?facet=fixture-value-two', -60 );
	$write_keyed( '/variant-only/?facet=fixture-value-three', 60 );
	$write_keyed( '/excluded/', 60 );

	$contents = cache_contents( $directory, $wide_state );
	check_contents( 1 === $contents['cached'] && 2 === $contents['cached_variants'], 'Fresh base pages and fresh query variants are counted separately.' );
	check_contents( array( '/archived/', '/hours/', '/hours/', '/hours/', '/variant-only/' ) === array_column( $contents['entries'], 'path' ), 'All pages mode lists stored paths and variants without including excluded or old entries.' );
	check_contents( 'expired' === $contents['entries'][0]['status'] && 'cached' === $contents['entries'][1]['status'], 'All pages mode shows both expired and fresh entries.' );
	check_contents( 3 === count( array_filter( $contents['entries'], static function ( array $entry ): bool {
		return ! empty( $entry['variant'] );
	} ) ), 'Query variants are marked on fresh and expired entries.' );
	$serialized = json_encode( $contents );
	check_contents( false === strpos( $serialized, 'fixture-value' ) && false === strpos( $serialized, '"key"' ), 'Contents must not expose query text or key hashes.' );

	$selected = array_replace( $wide_state, array( 'scope' => 'selected', 'selected_paths' => array( '/hours/', '/never-visited/' ) ) );
	$contents = cache_contents( $directory, $selected );
	check_contents( 1 === $contents['cached'] && 1 === $contents['cached_variants'], 'Selected mode excludes variants belonging to unselected paths.' );
	check_contents( array( '/hours/', '/hours/', '/hours/', '/never-visited/' ) === array_column( $contents['entries'], 'path' ), 'Selected mode shows configured empty paths alongside current entries.' );
	check_contents( 'empty' === $contents['entries'][3]['status'], 'A configured path without an entry is not cached.' );
	printf( "Cache contents checks passed.\n" );
} finally {
	foreach ( array_unique( $fixtures ) as $file ) {
		unlink( $file );
	}
	rmdir( $directory );
}
