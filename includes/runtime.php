<?php

namespace TADL\PageCache;

require_once __DIR__ . '/store.php';

/** Return a cacheable request only when its path and origin match the saved settings. */
function request_to_cache(): ?array {
	if ( ( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) ||
		( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ||
		is_multisite() ||
		( WP_DEBUG && WP_DEBUG_DISPLAY ) ||
		( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET' || ( $_SERVER['QUERY_STRING'] ?? '' ) !== '' ||
		( $_SERVER['HTTP_COOKIE'] ?? '' ) !== '' || ! empty( $_COOKIE ) ||
		headers_sent() || has_private_request_headers( $_SERVER ) ) {
		return null;
	}

	$path = $_SERVER['REQUEST_URI'] ?? '';
	if ( ! public_path( $path ) ) {
		return null;
	}
	$directory = cache_directory();
	$state     = null === $directory ? null : read_state( $directory );
	if ( null === $state ) {
		return null;
	}

	$secure = isset( $_SERVER['HTTPS'] ) ? in_array( strtolower( (string) $_SERVER['HTTPS'] ), array( 'on', '1' ), true ) : ( 443 === (int) ( $_SERVER['SERVER_PORT'] ?? 0 ) );
	$origin = ( $secure ? 'https://' : 'http://' ) . strtolower( $_SERVER['HTTP_HOST'] ?? '' );
	$slot   = array_search( $path, $state['paths'], true );
	if ( $state['origin'] !== $origin || ! is_int( $slot ) || $slot < 0 || $slot >= MAX_PATHS ) {
		return null;
	}
	return array(
		'directory'  => $directory,
		'slot'       => $slot,
		'path'       => $path,
		'generation' => $state['generation'],
		'ttl'        => $state['ttl'],
	);
}

function public_path( string $path ): bool {
	return valid_path( $path ) && ! preg_match( '~(?:^|/)(?:wp-admin|wp-json|wp-content|wp-includes|feed)(?:/|$)~i', $path );
}

function has_private_request_headers( array $server ): bool {
	// WordPress's Apache rewrite can create these variables even when the request supplied no credentials.
	if ( '' !== ( $server['HTTP_AUTHORIZATION'] ?? '' ) || '' !== ( $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '' ) ) {
		return true;
	}
	foreach ( array(
		'PHP_AUTH_USER', 'PHP_AUTH_PW',
		'PHP_AUTH_DIGEST', 'AUTH_TYPE', 'REMOTE_USER', 'REDIRECT_REMOTE_USER', 'HTTP_X_WP_NONCE', 'HTTP_X_REQUESTED_WITH',
		'HTTP_RANGE', 'HTTP_IF_MATCH', 'HTTP_IF_NONE_MATCH', 'HTTP_IF_MODIFIED_SINCE',
		'HTTP_IF_UNMODIFIED_SINCE', 'HTTP_IF_RANGE', 'HTTP_X_HTTP_METHOD_OVERRIDE',
		'HTTP_X_ORIGINAL_URL', 'HTTP_X_REWRITE_URL', 'HTTP_X_ORIGINAL_HOST',
		'HTTP_FORWARDED', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PREFIX', 'HTTP_X_FORWARDED_PROTO',
	) as $header ) {
		if ( isset( $server[ $header ] ) ) {
			return true;
		}
	}
	if ( preg_match( '/\b(?:no-cache|no-store|max-age\s*=\s*0)\b/i', ( $server['HTTP_CACHE_CONTROL'] ?? '' ) . ',' . ( $server['HTTP_PRAGMA'] ?? '' ) ) ) {
		return true;
	}
	if ( ( isset( $server['CONTENT_LENGTH'] ) && (int) $server['CONTENT_LENGTH'] > 0 ) || isset( $server['HTTP_TRANSFER_ENCODING'] ) ) {
		return true;
	}
	return isset( $server['HTTP_ACCEPT'] ) && ! preg_match( '~(?:^|,)\s*(?:text/html|\*/\*)(?=\s*(?:;|,|$))~i', $server['HTTP_ACCEPT'] );
}

/** Keep complete known headers and decline responses carrying unsafe or unknown metadata. */
function replayable_headers( array $headers, bool $require_html = true, bool $php_compresses_body = false ): ?array {
	$replay  = array();
	$is_html = false;
	foreach ( $headers as $header ) {
		if ( ! is_string( $header ) || false === strpos( $header, ':' ) || preg_match( '/[\x00-\x1f\x7f]/', $header ) ) {
			return null;
		}
		list( $name, $value ) = array_map( 'trim', explode( ':', $header, 2 ) );
		switch ( strtolower( $name ) ) {
			case 'content-type':
				if ( $is_html || ! preg_match( '~\Atext/html(?:\s*;|\z)~i', $value ) ) {
					return null;
				}
				$is_html = true;
				break;
			case 'cache-control':
				if ( 'public' !== strtolower( $value ) ) {
					return null;
				}
				continue 2;
			case 'vary':
				if ( 'accept-encoding' !== strtolower( $value ) ) {
					return null;
				}
				break;
			case 'content-encoding':
				if ( ! $php_compresses_body || ! in_array( strtolower( $value ), array( 'gzip', 'deflate' ), true ) ) {
					return null;
				}
				// PHP applies its compression handler again when serving a hit.
				continue 2;
			case 'content-security-policy':
			case 'content-security-policy-report-only':
				if ( false !== stripos( $value, 'nonce-' ) ) {
					return null;
				}
				break;
			case 'link':
			// The Events Calendar publishes REST API discovery headers on public HTML.
			case 'x-tec-api-version':
			case 'x-tec-api-root':
			case 'x-tec-api-origin':
			case 'x-pingback':
			case 'x-robots-tag':
			case 'x-frame-options':
			case 'x-content-type-options':
			case 'referrer-policy':
			case 'strict-transport-security':
			case 'permissions-policy':
			case 'cross-origin-embedder-policy':
			case 'cross-origin-opener-policy':
			case 'cross-origin-resource-policy':
				break;
			case 'x-powered-by':
			case 'x-tadl-page-cache':
				continue 2;
			default:
				return null;
		}
		$replay[] = $name . ': ' . $value;
	}
	return ! $require_html || $is_html ? $replay : null;
}

function serve_entry( array $request ): bool {
	if ( ! in_array( http_response_code(), array( 200, false ), true ) || null === replayable_headers( headers_list(), false ) ) {
		return false;
	}
	$stream = @fopen( entry_path( $request['directory'], $request['slot'] ), 'rb' );
	if ( false === $stream ) {
		return false;
	}
	try {
		$line     = fgets( $stream, MAX_METADATA + 1 );
		$metadata = is_string( $line ) ? json_decode( $line, true, 8 ) : null;
		$stat     = fstat( $stream );
		if ( ! is_array( $metadata ) || ! isset( $metadata['generation'], $metadata['expires'], $metadata['bytes'], $metadata['headers'] ) ||
			$request['generation'] !== $metadata['generation'] || ! is_int( $metadata['expires'] ) || $metadata['expires'] <= time() ||
			! is_int( $metadata['bytes'] ) || $metadata['bytes'] < 1 || $metadata['bytes'] > MAX_BODY ||
			! is_array( $metadata['headers'] ) || false === $stat || $stat['size'] !== strlen( $line ) + $metadata['bytes'] ) {
			return false;
		}
		$headers = replayable_headers( $metadata['headers'] );
		if ( null === $headers ) {
			return false;
		}
		$emitted = array();
		foreach ( $headers as $header ) {
			$name = strtolower( strtok( $header, ':' ) );
			header( $header, ! isset( $emitted[ $name ] ) );
			$emitted[ $name ] = true;
		}
		header( 'Cache-Control: no-cache' );
		header( 'X-TADL-Page-Cache: HIT' );
		fpassthru( $stream );
		return true;
	} finally {
		fclose( $stream );
	}
}

function eligible_html( string $body ): bool {
	if ( 1 !== preg_match( '/\A\s*<!doctype\s+html\b/i', $body ) ||
		preg_match( '/(?:_wpnonce|_ajax_nonce|csrf[_-]?token|\bnonce(?:-|["\']?\s*[:=]))/i', $body ) ||
		preg_match( '~<input\b[^<>]*\stype\s*=\s*(?:"password"|\'password\'|password(?=[\s/>]))~i', $body ) ) {
		return false;
	}
	// A plain site search is safe. Other forms can embed state or require a fresh token.
	if ( false === preg_match_all( '/<form\b[^>]*>/i', $body, $forms ) ) {
		return false;
	}
	foreach ( $forms[0] as $form ) {
		if ( ! preg_match( '/\srole\s*=\s*(?:"search"|\'search\'|search(?=[\s>]))/i', $form ) ||
			! preg_match( '/\smethod\s*=\s*(?:"get"|\'get\'|get(?=[\s>]))/i', $form ) ) {
			return false;
		}
	}
	return true;
}

function capture_response( array $request ): void {
	if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || is_user_logged_in() || is_admin() ||
		is_404() || is_feed() || is_search() || is_preview() || is_embed() || is_trackback() ||
		( is_singular() && post_password_required() ) || headers_sent() ) {
		return;
	}

	header( 'X-TADL-Page-Cache: MISS' );
	$body = '';
	$php_compresses_body = in_array( 'zlib output compression', ob_list_handlers(), true );
	ob_start( static function ( string $chunk, int $phase ) use ( $request, &$body, $php_compresses_body ): string {
		if ( null === $body || $phase & ( PHP_OUTPUT_HANDLER_CLEAN | PHP_OUTPUT_HANDLER_FLUSH ) || strlen( $body ) + strlen( $chunk ) > MAX_BODY ) {
			$body = null;
			return $chunk;
		}
		$body .= $chunk;
		if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
			$headers = replayable_headers( headers_list(), true, $php_compresses_body );
			$error   = error_get_last();
			if ( in_array( http_response_code(), array( 200, false ), true ) && null !== $headers &&
				! ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) &&
				! ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) &&
				! in_array( $error['type'] ?? 0, array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) &&
				eligible_html( $body ) ) {
				write_entry( $request, $headers, $body );
			}
		}
		return $chunk;
	}, 16384 );
}

function bootstrap_cache(): ?array {
	$request = request_to_cache();
	if ( null !== $request && serve_entry( $request ) ) {
		exit;
	}
	return $request;
}
