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
	if ( ! is_array( $metadata ) || ! isset( $metadata['generation'], $metadata['expires'], $metadata['bytes'] ) ||
		! is_string( $metadata['generation'] ) || ! is_int( $metadata['expires'] ) ||
		! is_int( $metadata['bytes'] ) || $metadata['bytes'] < 1 || $metadata['bytes'] > MAX_BODY ||
		false === $stat || $stat['size'] !== strlen( $line ) + $metadata['bytes'] ) {
		return null;
	}
	if ( array_key_exists( 'mailchimp_timestamp', $metadata ) ) {
		$offset = $metadata['mailchimp_timestamp'];
		if ( isset( $metadata['headers'] ) || ! is_int( $offset ) || $offset < 1 || $offset > $metadata['bytes'] - 10 ) {
			return null;
		}
		$metadata['headers'] = $metadata['response_headers'] ?? null;
	}
	if ( ! is_array( $metadata['headers'] ?? null ) ) {
		return null;
	}
	if ( array_key_exists( 'key', $metadata ) && ( ! is_string( $metadata['key'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $metadata['key'] ) ||
		! is_string( $metadata['path'] ?? null ) || ! valid_path( $metadata['path'] ) || ! is_bool( $metadata['has_query'] ?? null ) ) ) {
		return null;
	}
	$metadata['mtime']     = $stat['mtime'];
	$metadata['file_size'] = $stat['size'];
	return $metadata;
}
