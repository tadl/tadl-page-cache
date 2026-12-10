<?php

namespace TADL\PageCache;

require_once __DIR__ . '/store.php';
require_once __DIR__ . '/cache-policy.php';
require_once __DIR__ . '/entry-metadata.php';
require_once __DIR__ . '/events-calendar.php';
require_once __DIR__ . '/forms.php';
require_once __DIR__ . '/probe.php';

/** Return a cacheable request only when its path and origin match the saved settings. */
function request_to_cache( ?array &$reason = null ): ?array {
	$reason = request_bypass_reason();
	if ( null !== $reason ) {
		return null;
	}

	$directory = cache_directory();
	$state     = null === $directory ? null : read_state( $directory );
	if ( null === $state ) {
		$reason = array( 'code' => 'not_configured' );
		return null;
	}

	if ( $state['origin'] !== request_origin() ) {
		$reason = array( 'code' => 'origin' );
		return null;
	}
	$target = cache_request_target( $_SERVER['REQUEST_URI'] ?? '', $state, $reason );
	if ( null === $target ) {
		return null;
	}
	if ( $target['query'] !== ( $_SERVER['QUERY_STRING'] ?? '' ) ) {
		$reason = array( 'code' => 'query_unapproved' );
		return null;
	}
	return $target + array(
		'directory'  => $directory,
		'slot'       => $target['slots'][0],
		'generation' => $state['generation'],
		'ttl'        => $state['ttl'],
	);
}

function request_bypass_reason(): ?array {
	if ( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) {
		return array( 'code' => 'disabled' );
	}
	if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
		return array( 'code' => 'do_not_cache' );
	}
	if ( is_multisite() ) {
		return array( 'code' => 'multisite' );
	}
	if ( WP_DEBUG && WP_DEBUG_DISPLAY ) {
		return array( 'code' => 'debug_output' );
	}
	if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET' ) {
		return array( 'code' => 'method' );
	}
	if ( ( $_SERVER['HTTP_COOKIE'] ?? '' ) !== '' || ! empty( $_COOKIE ) ) {
		return array( 'code' => 'cookie' );
	}
	if ( headers_sent() ) {
		return array( 'code' => 'headers_sent' );
	}
	return has_private_request_headers( $_SERVER, $header ) ? array( 'code' => 'request_header', 'detail' => $header ) : null;
}

function public_path( string $path ): bool {
	return valid_path( $path ) && ! preg_match( '~(?:^|/)(?:wp-admin|wp-json|wp-content|wp-includes|feed)(?:/|$)~i', $path );
}

function has_private_request_headers( array $server, ?string &$name = null ): bool {
	$name = null;
	// WordPress's Apache rewrite can create these variables even when the request supplied no credentials.
	if ( '' !== ( $server['HTTP_AUTHORIZATION'] ?? '' ) || '' !== ( $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '' ) ) {
		$name = 'authorization';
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
			$name = 0 === strpos( $header, 'HTTP_' ) ? strtolower( str_replace( '_', '-', substr( $header, 5 ) ) ) : 'authorization';
			return true;
		}
	}
	foreach ( array( 'HTTP_CACHE_CONTROL' => 'cache-control', 'HTTP_PRAGMA' => 'pragma' ) as $header => $field ) {
		if ( preg_match( '/\b(?:no-cache|no-store|max-age\s*=\s*0)\b/i', $server[ $header ] ?? '' ) ) {
			$name = $field;
			return true;
		}
	}
	if ( isset( $server['CONTENT_LENGTH'] ) && (int) $server['CONTENT_LENGTH'] > 0 ) {
		$name = 'content-length';
		return true;
	}
	if ( isset( $server['HTTP_TRANSFER_ENCODING'] ) ) {
		$name = 'transfer-encoding';
		return true;
	}
	if ( isset( $server['HTTP_ACCEPT'] ) && ! preg_match( '~(?:^|,)\s*(?:text/html|\*/\*)(?=\s*(?:;|,|$))~i', $server['HTTP_ACCEPT'] ) ) {
		$name = 'accept';
		return true;
	}
	return false;
}

/** Keep complete known headers and decline responses carrying unsafe or unknown metadata. */
function replayable_headers( array $headers, bool $require_html = true, bool $php_compresses_body = false, ?array &$reason = null ): ?array {
	$reason  = null;
	$replay  = array();
	$is_html = false;
	foreach ( $headers as $header ) {
		if ( ! is_string( $header ) || false === strpos( $header, ':' ) || preg_match( '/[\x00-\x1f\x7f]/', $header ) ) {
			$reason = array( 'code' => 'response_header' );
			return null;
		}
		list( $name, $value ) = array_map( 'trim', explode( ':', $header, 2 ) );
		$field = strtolower( $name );
		switch ( $field ) {
			case 'content-type':
				if ( $is_html || ! preg_match( '~\Atext/html(?:\s*;|\z)~i', $value ) ) {
					$reason = array( 'code' => 'response_content_type' );
					return null;
				}
				$is_html = true;
				break;
			case 'cache-control':
				if ( 'public' !== strtolower( $value ) ) {
					return reject_response_header( $field, $reason );
				}
				continue 2;
			case 'vary':
				if ( 'accept-encoding' !== strtolower( $value ) ) {
					return reject_response_header( $field, $reason );
				}
				break;
			case 'content-encoding':
				if ( ! $php_compresses_body || ! in_array( strtolower( $value ), array( 'gzip', 'deflate' ), true ) ) {
					return reject_response_header( $field, $reason );
				}
				// PHP applies its compression handler again when serving a hit.
				continue 2;
			case 'content-security-policy':
			case 'content-security-policy-report-only':
				if ( false !== stripos( $value, 'nonce-' ) ) {
					return reject_response_header( $field, $reason );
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
				return reject_response_header( $field, $reason );
		}
		$replay[] = $name . ': ' . $value;
	}
	if ( $require_html && ! $is_html ) {
		$reason = array( 'code' => 'response_content_type' );
		return null;
	}
	return $replay;
}

/** Report only the field name; response values can carry private information. */
function reject_response_header( string $field, ?array &$reason ): ?array {
	$reason = array( 'code' => 'response_header' );
	if ( preg_match( '/\A[a-z0-9-]{1,64}\z/', $field ) ) {
		$reason['detail'] = $field;
	}
	return null;
}

function serve_entry( array $request ): bool {
	if ( ! in_array( http_response_code(), array( 200, false ), true ) || null === replayable_headers( headers_list(), false ) ) {
		return false;
	}
	foreach ( $request['slots'] as $slot ) {
		if ( serve_slot( $request, $slot ) ) {
			return true;
		}
	}
	return false;
}

function serve_slot( array $request, int $slot ): bool {
	$stream = @fopen( entry_path( $request['directory'], $slot ), 'rb' );
	if ( false === $stream ) {
		return false;
	}
	try {
		$metadata = read_entry_metadata( $stream );
		if ( null === $metadata || $request['generation'] !== $metadata['generation'] || $metadata['expires'] <= time() ||
			$request['key'] !== ( $metadata['key'] ?? null ) || ( isset( $metadata['path'] ) && $request['path'] !== $metadata['path'] ) ) {
			return false;
		}
		$headers = replayable_headers( $metadata['headers'] );
		if ( null === $headers ) {
			return false;
		}
		$body = null;
		if ( isset( $metadata['mailchimp_timestamp'] ) ) {
			$body   = stream_get_contents( $stream, $metadata['bytes'] );
			$offset = $metadata['mailchimp_timestamp'];
			if ( false === $body || strlen( $body ) !== $metadata['bytes'] ||
				1 !== preg_match( '/\A[0-9]{10}\z/', substr( $body, $offset, 10 ) ) ) {
				return false;
			}
			// Mailchimp measures a minimum delay from the time this form was served.
			$body = substr_replace( $body, (string) time(), $offset, 10 );
		}
		$emitted = array();
		foreach ( $headers as $header ) {
			$name = strtolower( strtok( $header, ':' ) );
			header( $header, ! isset( $emitted[ $name ] ) );
			$emitted[ $name ] = true;
		}
		header( 'Cache-Control: no-cache' );
		header( 'X-TADL-Page-Cache: HIT' );
		if ( null === $body ) {
			fpassthru( $stream );
		} else {
			echo $body;
		}
		return true;
	} finally {
		fclose( $stream );
	}
}

function eligible_html( string $body, ?array &$reason = null, ?int &$expires_by = null, ?int &$timestamp_offset = null ): bool {
	$reason           = null;
	$expires_by       = null;
	$timestamp_offset = null;
	if ( 1 !== preg_match( '/\A\s*<!doctype\s+html\b/i', $body ) ) {
		$reason = array( 'code' => 'html' );
		return false;
	}
	$tokens = '/(?:_wpnonce|_ajax_nonce|csrf[_-]?token|\bnonce-|\b(?:nonce|tvn[12])["\']?\s*[:=])/i';
	if ( 0 !== preg_match( $tokens, $body ) ) {
		$reason = array( 'code' => 'page_token' );
		$markup = false === strpos( $body, 'tribe-events-view-nonce-data' ) ? null : calendar_guest_nonce_markup( $expires_by );
		if ( null === $markup || 0 !== preg_match( $tokens, str_replace( $markup, "\n", $body ) ) ) {
			return false;
		}
		$reason = null;
	}
	$form_bypass = form_bypass_reason( $body, $timestamp_offset );
	if ( null !== $form_bypass ) {
		$reason = array( 'code' => $form_bypass );
		return false;
	}
	return true;
}

function page_bypass_reason(): ?array {
	if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
		return array( 'code' => 'do_not_cache' );
	}
	if ( is_user_logged_in() ) {
		return array( 'code' => 'logged_in' );
	}
	foreach ( array( 'admin' => 'is_admin', 'not_found' => 'is_404', 'feed' => 'is_feed', 'search' => 'is_search', 'preview' => 'is_preview', 'embed' => 'is_embed', 'trackback' => 'is_trackback' ) as $context => $check ) {
		if ( $check() ) {
			return array( 'code' => 'wordpress_context', 'detail' => $context );
		}
	}
	if ( is_singular() && post_password_required() ) {
		return array( 'code' => 'password' );
	}
	return headers_sent() ? array( 'code' => 'headers_sent' ) : null;
}

function store_rendered_page( array $request, string $body, bool $php_compresses_body ): array {
	$status = http_response_code();
	if ( ! in_array( $status, array( 200, false ), true ) ) {
		return array( 'code' => 'status', 'detail' => (string) $status );
	}
	$headers = replayable_headers( headers_list(), true, $php_compresses_body, $reason );
	if ( null === $headers ) {
		return $reason;
	}
	if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
		return array( 'code' => 'do_not_cache' );
	}
	if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
		return array( 'code' => 'php_session' );
	}
	$error = error_get_last();
	if ( in_array( $error['type'] ?? 0, array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
		return array( 'code' => 'php_error' );
	}
	if ( ! eligible_html( $body, $reason, $expires_by, $timestamp_offset ) ) {
		return $reason;
	}
	if ( null !== $timestamp_offset ) {
		$request['mailchimp_timestamp'] = $timestamp_offset;
	}
	if ( null !== $expires_by ) {
		$request['ttl'] = min( $request['ttl'], $expires_by - time() );
		if ( $request['ttl'] <= 0 ) {
			return array( 'code' => 'page_token' );
		}
		$request['expires_by'] = $expires_by;
	}
	// An older writer can still be in PHP's opcode cache during an upgrade.
	return array( 'code' => write_entry( $request, $headers, $body ) ?? 'unknown' );
}

function capture_response( array $request ): void {
	$probe  = $request['probe'] ?? null;
	$reason = page_bypass_reason();
	if ( null !== $reason ) {
		report_probe( $probe, $reason['code'], $reason['detail'] ?? '' );
		return;
	}

	header( 'X-TADL-Page-Cache: MISS' );
	$body = '';
	$php_compresses_body = in_array( 'zlib output compression', ob_list_handlers(), true );
	$started = ob_start( static function ( string $chunk, int $phase ) use ( $request, &$body, $php_compresses_body, $probe ): string {
		if ( null === $body ) {
			return $chunk;
		}
		if ( $phase & ( PHP_OUTPUT_HANDLER_CLEAN | PHP_OUTPUT_HANDLER_FLUSH ) ) {
			report_probe( $probe, 'buffer' );
			$body = null;
			return $chunk;
		}
		if ( strlen( $body ) + strlen( $chunk ) > MAX_BODY ) {
			report_probe( $probe, 'body_size' );
			$body = null;
			return $chunk;
		}
		$body .= $chunk;
		if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
			$reason = store_rendered_page( $request, $body, $php_compresses_body );
			report_probe( $probe, $reason['code'], $reason['detail'] ?? '' );
		}
		return $chunk;
	}, 16384 );
	if ( ! $started ) {
		report_probe( $probe, 'buffer' );
	}
}

function bootstrap_cache(): ?array {
	$probe   = probe_context();
	$request = request_to_cache( $reason );
	if ( null === $request ) {
		report_probe( $probe, $reason['code'], $reason['detail'] ?? '' );
		return null;
	}
	if ( serve_entry( $request ) ) {
		report_probe( $probe, 'hit' );
		exit;
	}
	if ( null !== $probe ) {
		$request['probe'] = $probe;
	}
	return $request;
}
