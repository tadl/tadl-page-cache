<?php

namespace TADL\PageCache;

/** Read and validate the metadata line, leaving the stream positioned at the HTML body. */
function read_entry_metadata( $stream ): ?array {
	$line = fgets( $stream, MAX_METADATA + 1 );
	if ( false === $line || "\n" !== substr( $line, -1 ) ) {
		return null;
	}
	$metadata = json_decode( $line, true, 8 );
	$stat     = fstat( $stream );
	if ( ! is_array( $metadata ) || ! isset( $metadata['generation'], $metadata['expires'], $metadata['bytes'], $metadata['headers'] ) ||
		! is_string( $metadata['generation'] ) || ! is_int( $metadata['expires'] ) ||
		! is_int( $metadata['bytes'] ) || $metadata['bytes'] < 1 || $metadata['bytes'] > MAX_BODY ||
		! is_array( $metadata['headers'] ) || false === $stat || $stat['size'] !== strlen( $line ) + $metadata['bytes'] ) {
		return null;
	}
	$metadata['mtime']     = $stat['mtime'];
	$metadata['file_size'] = $stat['size'];
	return $metadata;
}
