<?php

use function TADL\PageCache\begin_probe;
use function TADL\PageCache\bootstrap_cache;
use function TADL\PageCache\cache_directory;
use function TADL\PageCache\cache_request_target;
use function TADL\PageCache\configured_paths;
use function TADL\PageCache\eligible_html;
use function TADL\PageCache\end_probe;
use function TADL\PageCache\entry_path;
use function TADL\PageCache\exclude_cached_path;
use function TADL\PageCache\lock_cache;
use function TADL\PageCache\purge;
use function TADL\PageCache\read_probe_result;
use function TADL\PageCache\read_state;
use function TADL\PageCache\replayable_headers;
use function TADL\PageCache\request_to_cache;
use function TADL\PageCache\save_state;
use function TADL\PageCache\serve_entry;
use function TADL\PageCache\stored_entry_metadata;
use function TADL\PageCache\write_entry;

function check( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

function is_multisite(): bool {
	return false;
}

function get_current_user_id(): int {
	return $GLOBALS['test_user_id'] ?? 0;
}

function has_filter( string $hook ): bool {
	return 'tec_events_views_v2_get_rest_nonces' === $hook && ! empty( $GLOBALS['test_customized_calendar_nonces'] );
}

function apply_filters( string $hook, $value, string $action ) {
	check( 'nonce_life' === $hook && '_view_rest' === $action, 'Read the nonce lifetime for the calendar action.' );
	return $GLOBALS['test_calendar_nonce_life'] ?? $value;
}

function wp_json_encode( array $data ): string {
	return json_encode( $data );
}

class Synthetic_Calendar_Endpoint {
	const NONCE_ACTION = '_view_rest';

	public static function get_rest_nonces(): array {
		return array( 'tvn1' => '12345abcde', 'tvn2' => '' );
	}
}

function cached_body( array $request ): ?string {
	ob_start();
	$hit  = serve_entry( $request );
	$body = ob_get_clean();
	return $hit ? $body : null;
}

$fixture = sys_get_temp_dir() . '/tadl-page-cache-' . bin2hex( random_bytes( 12 ) );
mkdir( $fixture, 0700 );
mkdir( $fixture . '/wordpress' );
mkdir( $fixture . '/cache' );
define( 'ABSPATH', $fixture . '/wordpress/' );
define( 'TADL_PAGE_CACHE_DIR', $fixture . '/cache' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DAY_IN_SECONDS', 86400 );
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
	check( eligible_html( '<!DOCTYPE html><style>input[type=password]{font:inherit}</style><p>Public page</p>' ), 'Theme CSS for password inputs must not block public pages.' );
	check( ! eligible_html( '<!DOCTYPE html><form method="get"></form>', $reason ) && 'page_form' === $reason['code'], 'Skip forms if the WordPress HTML API is unavailable.' );
	check( ! eligible_html( '<!DOCTYPE html><script>window.value={"nonce":"example"};</script>', $reason ) && array( 'code' => 'page_token' ) === $reason, 'Report that a security token is present without retaining its value.' );
	check( ! eligible_html( '{"value":"json"}' ), 'Non-HTML bodies must bypass caching.' );

	$body = '<!doctype html><title>Library</title>';
	$calendar_nonce = "<script data-js='tribe-events-view-nonce-data' type='application/json'>{\"tvn1\":\"12345abcde\",\"tvn2\":\"\"}</script>";
	check( ! eligible_html( $body . $calendar_nonce ), 'The calendar exception requires the upstream plugin.' );
	class_alias( Synthetic_Calendar_Endpoint::class, 'Tribe\Events\Views\V2\Rest_Endpoint' );
	$GLOBALS['test_calendar_nonce_life'] = 60;
	$before = time();
	check( eligible_html( $body . $calendar_nonce, $reason, $deadline ), 'The exact fresh guest calendar markup is eligible.' );
	check( $deadline >= $before + 29 && $deadline <= time() + 29, 'The cache deadline leaves a margin before the guest nonce can expire.' );
	foreach ( array(
		str_replace( '12345abcde', '12345abcdf', $calendar_nonce ),
		str_replace( '"tvn2":""', '"tvn2":"12345abcde"', $calendar_nonce ),
		str_replace( '"tvn2":""', '"tvn2":"","extra":true', $calendar_nonce ),
		str_replace( 'type=', 'nonce="example" type=', $calendar_nonce ),
		$calendar_nonce . '<input name="_wpnonce" value="synthetic">',
		$calendar_nonce . '<script>window.calendar={"tvn1":"private-nonce-example"};</script>',
		$calendar_nonce . '<form method="post"></form>',
	) as $uncacheable ) {
		check( ! eligible_html( $body . $uncacheable ), 'Only the known public calendar tag can pass the nonce check.' );
	}
	$GLOBALS['test_user_id'] = 1;
	check( ! eligible_html( $body . $calendar_nonce ), 'Do not reuse calendar tokens for signed-in users.' );
	unset( $GLOBALS['test_user_id'] );
	$GLOBALS['test_customized_calendar_nonces'] = true;
	check( ! eligible_html( $body . $calendar_nonce ), 'Do not cache calendar nonces supplied through a custom generator filter.' );
	unset( $GLOBALS['test_customized_calendar_nonces'] );

	$file = entry_path( $directory, $request['slot'] );
	check( 'stored' === write_entry( $request + array( 'expires_by' => $deadline ), $html, $body . $calendar_nonce ), 'A matching calendar payload should be stored intact.' );
	check( $deadline === stored_entry_metadata( $file )['expires'], 'The entry must expire before its calendar nonce regardless of configured TTL.' );
	check( $body . $calendar_nonce === cached_body( $request ), 'A hit should deliver the unchanged calendar markup and token.' );
	check( 'page_token' === write_entry( $request + array( 'expires_by' => time() - 1 ), $html, $body . $calendar_nonce ), 'A render past the deadline must remain uncached.' );
	check( 'stored' === write_entry( $request, $html, $body ), 'A successful write should report that the page was stored.' );
	$original = file_get_contents( $file );
	check( false !== strpos( $original, $body ), 'Rendered HTML should be stored as data.' );
	$timestamp    = (string) ( time() - 30 );
	$form_body    = $body . '<p>' . $timestamp . '</p><input name="_mctb_timestamp" value="' . $timestamp . '">';
	$form_offset  = strrpos( $form_body, $timestamp );
	$form_request = $request + array( 'mailchimp_timestamp' => $form_offset );
	check( 'stored' === write_entry( $form_request, $html, $form_body ), 'Store the position of the verified Mailchimp timestamp.' );
	$raw_metadata = json_decode( strtok( file_get_contents( $file ), "\n" ), true );
	check( ! isset( $raw_metadata['headers'] ), 'An older runtime must skip entries requiring a timestamp refresh.' );
	check( $form_offset === stored_entry_metadata( $file )['mailchimp_timestamp'], 'The timestamp offset must survive disk storage.' );
	$before = time();
	$served = cached_body( $request );
	$fresh  = (int) substr( $served ?? '', $form_offset, 10 );
	check( $fresh >= $before && $fresh <= time() && substr_replace( $served, $timestamp, $form_offset, 10 ) === $form_body,
		'The hit must refresh only the timestamp field.' );
	check( 'stored' === write_entry( $request + array( 'mailchimp_timestamp' => strlen( $form_body ) ), $html, $form_body ) &&
		null === cached_body( $request ), 'An entry with an invalid offset must be skipped.' );
	check( purge(), 'Purging should rotate the cache generation.' );
	check( read_state( $directory )['generation'] !== $request['generation'], 'The old entry must be invalidated.' );
	$updated = request_to_cache();
	write_entry( $updated, $html, $body . 'updated' );
	$latest = file_get_contents( $file );
	check( 'invalidated' === write_entry( $request, $html, $body . 'stale' ), 'A write from before a purge should report invalidation.' );
	check( $latest === file_get_contents( $file ), 'A render from before a purge must never replace a current entry.' );
	check( null !== request_to_cache(), 'The cache should remain enabled after a successful purge.' );
	check( $body . 'updated' === cached_body( request_to_cache() ), 'A 0.3-format cache file must still serve a hit.' );

	$all = array( 'origin' => 'https://example.org', 'paths' => array( '/books/' ), 'scope' => 'all', 'excluded' => array( '/private/' ), 'ttl' => 120 );
	check( save_state( $directory, $all ), 'All mode should save without enumerating every URL.' );
	$stored = json_decode( file_get_contents( $directory . '/settings.json' ), true );
	$state  = read_state( $directory );
	check( ! isset( $stored['paths'] ) && array() === $state['paths'] && array( '/books/' ) === configured_paths( $state ), 'Advanced settings must present no usable legacy slots while keeping the selection.' );
	check( null === cache_request_target( '/private/', $state, $reason ) && 'excluded' === $reason['code'], 'Excluded paths stay dynamic.' );
	check( null === cache_request_target( '/books/?view=list', $state, $reason ) && 'query' === $reason['code'], 'All mode bypasses query strings by default.' );
	check( null === cache_request_target( '/books/', array_replace( $state, array( 'root' => '/library/' ) ) ), 'All mode respects the home subdirectory.' );
	check( null !== cache_request_target( '/library/about/', array_replace( $state, array( 'root' => '/library/' ) ) ), 'All mode accepts public paths inside the home subdirectory.' );
	check( null !== request_to_cache(), 'All mode should allow a clean path.' );

	check( save_state( $directory, $all + array( 'cache_query' => true, 'query_names' => array( 'view', 'filter', 'preview', 'PHPSESSID', 'tvn1', 'tvn2' ) ) ), 'Public query name settings should be retained.' );
	$state = read_state( $directory );
	foreach ( array( 'preview=yes', 'PHPSESSID=synthetic', '_wpnonce=example', 's=library', 'tvn1=synthetic', 'tvn2=synthetic', 'filter=bad%0Dvalue', 'View=list', 'view=a&view=b', 'view[]=', 'view', 'view=a;unknown=b' ) as $query ) {
		check( null === cache_request_target( '/books/?' . $query, $state, $reason ) && 'query_unapproved' === $reason['code'], 'Sensitive, ambiguous, or unapproved queries stay dynamic.' );
	}
	$pages = array(
		'/books/'           => $body,
		'/about/'           => $body . 'about',
		'/books/?view=list' => $body . 'list',
		'/books/?view=grid' => $body . 'grid',
	);
	$requests = array();
	foreach ( $pages as $uri => $content ) {
		$parts = explode( '?', $uri, 2 );
		$_SERVER = array_replace( $server, array( 'REQUEST_URI' => $uri, 'QUERY_STRING' => $parts[1] ?? '' ) );
		$requests[ $uri ] = request_to_cache();
		check( null === cached_body( $requests[ $uri ] ), 'A different full URL must never receive an existing entry.' );
		check( 'stored' === write_entry( $requests[ $uri ], $html, $content ), 'An eligible new URL should store its own entry.' );
	}
	foreach ( $requests as $uri => $request_for_uri ) {
		check( $pages[ $uri ] === cached_body( $request_for_uri ), 'Cache hits should return the exact URL variant.' );
	}
	$_SERVER['QUERY_STRING'] = 'view=other';
	check( null === request_to_cache(), 'Disagreement between the request URI and server query must bypass caching.' );
	$_SERVER = $server;
	$generation = $state['generation'];
	check( 'excluded' === exclude_cached_path( '/books/' ), 'The Contents action should exclude a single path.' );
	check( $generation === read_state( $directory )['generation'], 'Excluding one path should preserve other entries.' );
	check( null === request_to_cache( $reason ) && 'excluded' === $reason['code'], 'The excluded base path should bypass the cache.' );
	check( null === cached_body( $requests['/books/?view=list'] ), 'Existing variants of the excluded path should be removed.' );
	check( 'excluded' === write_entry( $requests['/books/?view=grid'], $html, $body ), 'A response started before exclusion should not write an entry.' );
	check( $pages['/about/'] === cached_body( $requests['/about/'] ), 'Unrelated cache hits should survive the Contents action.' );

	$collisions = array();
	$bucket     = $requests['/about/']['slots'];
	for ( $index = 0; count( $collisions ) < 5 && $index < 1024; ++$index ) {
		$uri = '/fixture-' . $index . '/';
		$target = cache_request_target( $uri, $state );
		if ( $bucket === $target['slots'] ) {
			$collisions[] = $target + array( 'directory' => $directory, 'generation' => $generation, 'ttl' => 120 );
		}
	}
	check( 5 === count( $collisions ), 'A bounded search should find deliberate bucket collisions.' );
	foreach ( $collisions as $target ) {
		check( null === cached_body( $target ), 'A colliding slot must not serve an entry with a different key.' );
		check( 'stored' === write_entry( $target, $html, $body . $target['path'] ), 'Each colliding URL can replace a slot.' );
		check( $body . $target['path'] === cached_body( $target ), 'Only the exact colliding URL may hit that entry.' );
	}
	$keys = array();
	foreach ( $bucket as $slot ) {
		$metadata_for_slot = stored_entry_metadata( entry_path( $directory, $slot ) );
		$keys[] = $metadata_for_slot['key'];
	}
	check( 4 === count( array_unique( $keys ) ), 'A full bucket retains exactly four distinct entries.' );
} finally {
	if ( is_string( $directory ?? null ) ) {
		foreach ( array( '.lock', '.cache-test.json', 'settings.json', '0.cache' ) as $file ) {
			if ( is_file( $directory . '/' . $file ) ) {
				unlink( $directory . '/' . $file );
			}
		}
		foreach ( glob( $directory . '/*.cache' ) as $file ) {
			unlink( $file );
		}
		rmdir( $directory );
	}
	rmdir( $fixture . '/cache' );
	rmdir( $fixture . '/wordpress' );
	rmdir( $fixture );
}

echo "Page cache runtime checks passed.\n";
