<?php

namespace TADL\PageCache;

require_once __DIR__ . '/cache-policy.php';
require_once __DIR__ . '/probe.php';

add_action( 'load-settings_page_tadl-page-cache', __NAMESPACE__ . '\\process_cache_test' );

/** Test only an exact public URL on the site's configured origin. */
function test_cache_path( string $uri ): array {
	if ( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) {
		return array( 'message' => __( 'The emergency bypass is enabled in wp-config.php.', 'tadl-page-cache' ) );
	}
	if ( ! WP_CACHE || is_multisite() || ! owns_drop_in() ) {
		return array( 'message' => __( 'Enable TADL Page Cache on this site before running the test.', 'tadl-page-cache' ) );
	}

	$directory = cache_directory();
	$state     = null === $directory ? null : read_state( $directory );
	if ( null === $state ) {
		return array( 'message' => __( 'The cache settings or storage directory could not be read.', 'tadl-page-cache' ) );
	}
	$target = cache_request_target( $uri, $state, $reason );
	if ( null === $target ) {
		$message = cache_test_skip_reason( $reason['code'] ?? '', $reason['detail'] ?? '' );
		return array( 'message' => $message ?? __( 'The cache could not test this URL.', 'tadl-page-cache' ) );
	}
	$canonical = settings_from_input( $target['path'], (string) DEFAULT_TTL );
	if ( null === $canonical || $canonical['origin'] !== $state['origin'] ) {
		return array( 'message' => __( 'The configured cache URL does not match the current site address. Save the cache settings again.', 'tadl-page-cache' ) );
	}

	$uri    = $target['path'] . ( '' === $target['query'] ? '' : '?' . $target['query'] );
	$origin = $canonical['origin'];
	$result = with_probe_lock( $directory, static function () use ( $directory, $origin, $uri ): array {
		$first  = test_cache_request( $directory, $origin, $uri );
		$second = test_cache_request( $directory, $origin, $uri );
		return array( 'requests' => array( $first, $second ) );
	} );
	return $result ?? array( 'message' => __( 'The tester could not open its lock. Try again after other tests finish and check the cache directory permissions if it persists.', 'tadl-page-cache' ) );
}

function test_cache_request( string $directory, string $origin, string $uri ): array {
	if ( false !== strpos( $uri, '?' ) && ! function_exists( __NAMESPACE__ . '\\probe_target_key' ) ) {
		// A probe implementation from an earlier release can still be in PHP's opcode cache.
		return array( 'label' => __( 'Unavailable', 'tadl-page-cache' ), 'message' => __( 'The query tester is still loading after the update. Try again shortly.', 'tadl-page-cache' ) );
	}
	$token = begin_probe( $directory, $origin, $uri );
	if ( null === $token ) {
		return array( 'label' => __( 'Unavailable', 'tadl-page-cache' ), 'message' => __( 'WordPress could not prepare the cache test in the cache directory.', 'tadl-page-cache' ) );
	}

	try {
		$response = wp_safe_remote_get( $origin . $uri, array(
			'timeout'             => 5,
			'redirection'         => 0,
			'cookies'             => array(),
			'sslverify'           => true,
			'decompress'          => false,
			'limit_response_size' => MAX_BODY + 1,
			'headers'             => array(
				'Accept'                 => 'text/html',
				'Accept-Encoding'        => 'identity',
				'X-TADL-Page-Cache-Probe' => $token,
			),
		) );
		return describe_cache_test_response( $response, read_probe_result( $directory, $token ) );
	} finally {
		end_probe( $directory, $token );
	}
}

function describe_cache_test_response( $response, ?array $diagnostic ): array {
	$code   = $diagnostic['code'] ?? '';
	$reason = cache_test_skip_reason( $code, $diagnostic['detail'] ?? '' );
	if ( is_wp_error( $response ) ) {
		if ( null !== $reason ) {
			return array( 'label' => __( 'Skipped', 'tadl-page-cache' ), 'message' => $reason );
		}
		return array( 'label' => __( 'Unavailable', 'tadl-page-cache' ), 'message' => __( 'WordPress could not reach the page. Check loopback requests and the site’s TLS configuration.', 'tadl-page-cache' ) );
	}

	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
		return array( 'label' => __( 'Skipped', 'tadl-page-cache' ), 'message' => __( 'The page redirects. Enter the final canonical path.', 'tadl-page-cache' ) );
	}

	if ( 200 === $status && 'hit' === $code ) {
		return array( 'label' => __( 'Hit', 'tadl-page-cache' ), 'message' => __( 'Served the HTML from the page cache.', 'tadl-page-cache' ) );
	}
	if ( 200 === $status && 'stored' === $code ) {
		return array( 'label' => __( 'Stored', 'tadl-page-cache' ), 'message' => __( 'Rendered the page and saved it to the cache.', 'tadl-page-cache' ) );
	}
	if ( null !== $reason ) {
		return array( 'label' => __( 'Skipped', 'tadl-page-cache' ), 'message' => $reason );
	}
	if ( $status >= 100 && $status <= 599 && 200 !== $status ) {
		return array(
			'label'   => __( 'Skipped', 'tadl-page-cache' ),
			/* translators: %d: HTTP status code. */
			'message' => sprintf( __( 'The page returned HTTP %d. The cache requires HTTP 200.', 'tadl-page-cache' ), $status ),
		);
	}

	$header  = wp_remote_retrieve_header( $response, 'x-tadl-page-cache' );
	$message = in_array( $header, array( 'HIT', 'MISS' ), true )
		/* translators: %s: cache header value, either HIT or MISS. */
		? sprintf( __( 'The response reported %s. The tester could not trace that request through WordPress.', 'tadl-page-cache' ), $header )
		: __( 'The request returned no cache test result. Check that the TADL drop-in is enabled and that a proxy or another cache forwards the test request to WordPress.', 'tadl-page-cache' );
	return array( 'label' => __( 'Inconclusive', 'tadl-page-cache' ), 'message' => $message );
}

function cache_test_skip_reason( string $code, string $detail ): ?string {
	if ( 'request_header' === $code || 'response_header' === $code ) {
		$name = preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $detail ) ? $detail : '';
		if ( 'request_header' === $code ) {
			$name = str_replace( '_', '-', preg_replace( '/\A(?:REDIRECT_)?HTTP_/', '', $name ) );
			return '' === $name
				? __( 'The request contained headers that prevent caching.', 'tadl-page-cache' )
				/* translators: %s: request header or server variable name. */
				: sprintf( __( 'The %s request header or server variable prevents caching.', 'tadl-page-cache' ), $name );
		}
		if ( 'set-cookie' === $name ) {
			return __( 'The page set a cookie while rendering.', 'tadl-page-cache' );
		}
		if ( 'vary' === $name ) {
			return __( 'The response varies by request headers other than Accept-Encoding.', 'tadl-page-cache' );
		}
		return '' === $name
			? __( 'The response included headers that cannot be replayed from the cache.', 'tadl-page-cache' )
			/* translators: %s: response header name. */
			: sprintf( __( 'The %s response header prevents caching.', 'tadl-page-cache' ), $name );
	}
	if ( 'wordpress_context' === $code ) {
		$contexts = array(
			'admin'     => __( 'WordPress admin pages stay dynamic.', 'tadl-page-cache' ),
			'not_found' => __( 'WordPress returned a page-not-found response.', 'tadl-page-cache' ),
			'feed'      => __( 'WordPress feeds stay dynamic.', 'tadl-page-cache' ),
			'search'    => __( 'WordPress search results stay dynamic.', 'tadl-page-cache' ),
			'preview'   => __( 'WordPress previews stay dynamic.', 'tadl-page-cache' ),
			'embed'     => __( 'WordPress embeds stay dynamic.', 'tadl-page-cache' ),
			'trackback' => __( 'WordPress trackbacks stay dynamic.', 'tadl-page-cache' ),
		);
		return $contexts[ $detail ] ?? __( 'WordPress identified a page type that stays dynamic.', 'tadl-page-cache' );
	}
	if ( 'status' === $code && preg_match( '/\A[1-5][0-9]{2}\z/', $detail ) ) {
		/* translators: %d: HTTP status code. */
		return sprintf( __( 'WordPress returned HTTP %d. The cache requires HTTP 200.', 'tadl-page-cache' ), (int) $detail );
	}

	$reasons = array(
		'disabled'               => __( 'The emergency cache bypass is enabled.', 'tadl-page-cache' ),
		'do_not_cache'           => __( 'WordPress or another plugin marked the page as uncacheable.', 'tadl-page-cache' ),
		'multisite'              => __( 'This cache is unavailable on WordPress multisite.', 'tadl-page-cache' ),
		'debug_output'           => __( 'WordPress debug output is enabled.', 'tadl-page-cache' ),
		'method'                 => __( 'The cache only serves GET requests.', 'tadl-page-cache' ),
		'query'                  => __( 'The setting to bypass URLs with GET parameters is enabled.', 'tadl-page-cache' ),
		'query_unapproved'       => __( 'This URL has an unapproved GET parameter or an unsupported query string.', 'tadl-page-cache' ),
		'cookie'                 => __( 'A cookie was present on the request.', 'tadl-page-cache' ),
		'headers_sent'           => __( 'WordPress began sending output before the cache could capture the response.', 'tadl-page-cache' ),
		'path'                   => __( 'Enter an exact page path on this site, such as /about/, with its canonical trailing slash.', 'tadl-page-cache' ),
		'excluded'               => __( 'This path is listed under Excluded paths.', 'tadl-page-cache' ),
		'not_configured'         => __( 'The cache settings or storage directory could not be read.', 'tadl-page-cache' ),
		'origin'                 => __( 'The request did not match the site’s canonical host and scheme.', 'tadl-page-cache' ),
		'not_selected'           => __( 'The requested path is not listed under Public paths.', 'tadl-page-cache' ),
		'logged_in'              => __( 'WordPress recognized a signed-in user.', 'tadl-page-cache' ),
		'password'               => __( 'The page is password protected.', 'tadl-page-cache' ),
		'status'                 => __( 'The page did not return HTTP 200.', 'tadl-page-cache' ),
		'response_content_type'  => __( 'The response did not have a supported HTML content type.', 'tadl-page-cache' ),
		'buffer'                 => __( 'Another component flushed or discarded part of the HTML during rendering.', 'tadl-page-cache' ),
		'body_size'              => __( 'The HTML exceeded the maximum cache entry size.', 'tadl-page-cache' ),
		'html'                   => __( 'The response body was not recognized as cacheable HTML.', 'tadl-page-cache' ),
		'page_form'              => __( 'The page contains a form the cache cannot reuse, such as an unsupported POST form.', 'tadl-page-cache' ),
		'page_token'             => __( 'The page contains a password input or a security token.', 'tadl-page-cache' ),
		'php_session'            => __( 'PHP opened a session while rendering this page.', 'tadl-page-cache' ),
		'php_error'              => __( 'A fatal PHP error interrupted rendering.', 'tadl-page-cache' ),
		'invalidated'            => __( 'The cache was cleared while WordPress rendered the page.', 'tadl-page-cache' ),
		'write_failed'           => __( 'WordPress could not write the cache entry. Check disk space and directory permissions.', 'tadl-page-cache' ),
	);
	return $reasons[ $code ] ?? null;
}

function process_cache_test(): void {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['tadl_page_cache_test_path'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot test the page cache.', 'tadl-page-cache' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'tadl_page_cache_test', '_tadl_page_cache_test_nonce' );
	$input = $_POST['tadl_page_cache_test_path'];
	$uri  = is_string( $input ) && strlen( $input ) <= MAX_REQUEST_URI ? trim( wp_unslash( $input ) ) : '';
	$GLOBALS['tadl_page_cache_test'] = array( 'path' => explode( '?', $uri, 2 )[0], 'result' => test_cache_path( $uri ) );
}

function render_cache_tester( string $default_path ): void {
	$test    = $GLOBALS['tadl_page_cache_test'] ?? array();
	$prefill = $_GET['tadl_page_cache_test_path'] ?? '';
	$prefill = is_string( $prefill ) ? wp_unslash( $prefill ) : '';
	$path    = $test['path'] ?? ( public_path( $prefill ) ? $prefill : $default_path );
	$result  = $test['result'] ?? null;
	?>
	<section aria-labelledby="tadl-page-cache-tester-heading">
		<h2 id="tadl-page-cache-tester-heading"><?php esc_html_e( 'Cache tester', 'tadl-page-cache' ); ?></h2>
		<form action="<?php echo esc_url( admin_url( 'options-general.php?page=tadl-page-cache&tab=tester' ) ); ?>" method="post">
			<?php wp_nonce_field( 'tadl_page_cache_test', '_tadl_page_cache_test_nonce', false ); ?>
			<label for="tadl-page-cache-test-path"><?php esc_html_e( 'Page path', 'tadl-page-cache' ); ?></label>
			<input type="text" name="tadl_page_cache_test_path" id="tadl-page-cache-test-path" class="regular-text code" maxlength="<?php echo esc_attr( MAX_REQUEST_URI ); ?>" required value="<?php echo esc_attr( $path ); ?>" aria-describedby="tadl-page-cache-test-help">
			<button type="submit" class="button"><?php esc_html_e( 'Test page', 'tadl-page-cache' ); ?></button>
			<p id="tadl-page-cache-test-help" class="description"><?php esc_html_e( 'Enter an exact path on this site, such as /about/. You can include GET parameters. The tester sends two signed-out requests and can warm the cache. Query values are cleared after testing.', 'tadl-page-cache' ); ?></p>
		</form>
		<?php if ( null !== $result ) : ?>
			<div role="status">
				<?php if ( isset( $result['message'] ) ) : ?>
					<p><?php echo esc_html( $result['message'] ); ?></p>
				<?php else : ?>
					<ol>
						<?php foreach ( $result['requests'] as $request ) : ?>
							<li><strong><?php echo esc_html( $request['label'] ); ?></strong> <?php echo esc_html( $request['message'] ); ?></li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</section>
	<?php
}
